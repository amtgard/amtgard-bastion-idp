<?php

declare(strict_types=1);

namespace Amtgard\IdP\Services\Synthetic;

use Amtgard\IdP\Services\Host\HostRegistryDocumentInvalid;
use Amtgard\IdP\Services\Host\HostRegistryDocumentVerifier;
use Amtgard\IdP\Services\Username\UsernameRegistry;
use Amtgard\IdP\Utility\Log\IdpLogging;
use Firebase\JWT\JWK;
use Firebase\JWT\JWT;
use GuzzleHttp\Client;
use GuzzleHttp\ClientInterface;
use GuzzleHttp\Cookie\CookieJar;
use GuzzleHttp\Exception\GuzzleException;
use Psr\Http\Message\ResponseInterface;
use Throwable;

/**
 * Headless synthetic gate (identity registry design §7): drives the
 * real browser flow with the seeded synthetic account —
 * discovery/JWKS, signed registry document verification, local
 * login, authorize (claim gate on first run if unclaimed, approve
 * unless consent is already recorded), token exchange, id_token
 * signature + preferred_username via JWKS, and userinfo.
 *
 * Runnable against the integ stack and gamma; the target must pass
 * the same host allowlist as the seed (never prod). There is no
 * test-login backdoor anywhere in this path. Every step decision
 * logs (never credentials, codes, or tokens) and is asserted.
 */
final class SyntheticGateRunner
{
    private const MAX_AUTHORIZE_REDIRECTS = 6;

    private readonly ClientInterface $http;

    public function __construct(
        private readonly SyntheticEnvironmentGate $gate,
        private readonly HostRegistryDocumentVerifier $registryVerifier,
        private readonly IdpLogging $logging,
        ?ClientInterface $http = null,
    ) {
        $this->http = $http ?? new Client([
            'cookies' => new CookieJar(),
            'http_errors' => false,
            'allow_redirects' => false,
            'timeout' => 15,
        ]);
    }

    public function run(string $baseUrl, SyntheticSeedConfig $config): SyntheticGateResult
    {
        $baseUrl = rtrim(trim($baseUrl), '/');
        $decision = $this->gate->targetDecision($baseUrl);
        if (!$decision->ok) {
            return $this->fail($decision->reason, ['host' => $decision->host ?? '']);
        }
        $baseUrl = self::canonicalBaseUrl($baseUrl, (string) $decision->host);
        if ($config->password === '' || $config->clientSecret === '') {
            return $this->fail('credentials_missing', ['host' => (string) $decision->host]);
        }

        $checks = ['host' => (string) $decision->host];
        try {
            $jwks = $this->verifyDiscoveryAndRegistry($baseUrl, $checks);
            $this->login($baseUrl, $config, $checks);
            $code = $this->authorize($baseUrl, $config, $checks);
            $tokens = $this->exchangeCode($baseUrl, $config, $code, $checks);
            $this->verifyIdTokenAndUserinfo($baseUrl, $config, $tokens, $jwks, $checks);
        } catch (SyntheticGateFailure $failure) {
            return $this->fail($failure->reason, $checks);
        }

        $this->logging->audit()->info('synthetic gate decision', array_merge(
            ['action' => 'gate', 'outcome' => 'passed'],
            $checks,
        ));

        return new SyntheticGateResult(true, 'passed', $checks);
    }

    /**
     * @param array<string, string|int|bool> $checks
     * @return array<string, mixed> decoded JWKS
     * @throws SyntheticGateFailure
     */
    private function verifyDiscoveryAndRegistry(string $baseUrl, array &$checks): array
    {
        $discovery = $this->getJson($baseUrl . '/.well-known/openid-configuration', 'discovery');
        if (($discovery['issuer'] ?? null) !== $baseUrl) {
            $this->step('discovery', 'issuer_mismatch', ['issuer' => (string) ($discovery['issuer'] ?? '')]);
            throw new SyntheticGateFailure('discovery_issuer_mismatch');
        }
        $checks['discovery_issuer'] = $baseUrl;
        $this->step('discovery', 'ok', []);

        $jwks = $this->getJson($baseUrl . '/.well-known/jwks.json', 'jwks');
        if (!isset($jwks['keys']) || !is_array($jwks['keys']) || $jwks['keys'] === []) {
            $this->step('jwks', 'empty', []);
            throw new SyntheticGateFailure('jwks_empty');
        }
        $checks['jwks_keys'] = count($jwks['keys']);
        $this->step('jwks', 'ok', ['keys' => count($jwks['keys'])]);

        $document = $this->request('GET', $baseUrl . '/.well-known/amtgard-host-registry.json');
        if ($document->getStatusCode() !== 200) {
            $this->step('registry_document', 'http_' . $document->getStatusCode(), []);
            throw new SyntheticGateFailure('registry_document_http_error');
        }
        try {
            $payload = $this->registryVerifier->verify(
                trim((string) $document->getBody()),
                $jwks,
                $baseUrl,
            );
        } catch (HostRegistryDocumentInvalid $invalid) {
            $this->step('registry_document', $invalid->reason, []);
            throw new SyntheticGateFailure('registry_document_' . $invalid->reason);
        }
        $checks['registry_serial'] = (int) $payload['serial'];
        $checks['registry_hosts'] = count((array) $payload['hosts']);
        $this->step('registry_document', 'verified', ['serial' => (int) $payload['serial']]);

        return $jwks;
    }

    /**
     * @param array<string, string|int|bool> $checks
     * @throws SyntheticGateFailure
     */
    private function login(string $baseUrl, SyntheticSeedConfig $config, array &$checks): void
    {
        $page = $this->request('GET', $baseUrl . '/auth/login?expand=1');
        if ($page->getStatusCode() !== 200) {
            $this->step('login', 'page_http_' . $page->getStatusCode(), []);
            throw new SyntheticGateFailure('login_page_http_error');
        }
        $csrf = $this->hiddenField((string) $page->getBody(), '_csrf_token', 'login');

        $response = $this->request('POST', $baseUrl . '/auth/login', [
            'form_params' => [
                '_csrf_token' => $csrf,
                'email' => $config->email,
                'password' => $config->password,
            ],
        ]);
        if (!$this->isRedirectToPath($response, '/resources/profile')) {
            $this->step('login', 'rejected', ['status' => $response->getStatusCode()]);
            throw new SyntheticGateFailure('login_rejected');
        }
        $checks['login'] = 'ok';
        $this->step('login', 'ok', []);
    }

    /**
     * Walk authorize redirects: claim gate (first run, unclaimed),
     * approve (unless consent recorded), then the client callback
     * carrying code+state. The callback itself is never followed.
     *
     * @param array<string, string|int|bool> $checks
     * @throws SyntheticGateFailure
     */
    private function authorize(string $baseUrl, SyntheticSeedConfig $config, array &$checks): string
    {
        $state = 'synthetic-gate-' . bin2hex(random_bytes(8));
        $checks['claim_gate'] = 'not_encountered';
        $checks['approve'] = 'already_consented';

        $response = $this->request('GET', $baseUrl . '/oauth/authorize?' . http_build_query([
            'client_id' => $config->clientId,
            'redirect_uri' => $config->redirectUri,
            'response_type' => 'code',
            'scope' => 'openid',
            'state' => $state,
            'nonce' => $checks['nonce'] = 'synthetic-gate-' . bin2hex(random_bytes(8)),
        ]));

        for ($hop = 0; $hop < self::MAX_AUTHORIZE_REDIRECTS; $hop++) {
            $location = $response->getHeaderLine('Location');
            if ($location === '') {
                $this->step('authorize', 'no_redirect', ['status' => $response->getStatusCode()]);
                throw new SyntheticGateFailure('authorize_no_redirect');
            }

            // Interstitial pages are fetched from constructed URLs on
            // the allowlisted base, never by following a
            // server-supplied absolute Location.
            if ($this->locationPath($location) === '/resources/profile/username') {
                $checks['claim_gate'] = 'encountered';
                $response = $this->claimUsername($baseUrl, $config);
                continue;
            }
            if ($this->locationPath($location) === '/oauth/approve') {
                $checks['approve'] = 'encountered';
                $response = $this->approve($baseUrl, $config);
                continue;
            }
            if ($this->locationPath($location) === '/auth/login') {
                $this->step('authorize', 'not_authenticated', []);
                throw new SyntheticGateFailure('authorize_not_authenticated');
            }

            return $this->captureCode($config, $location, $state, $checks);
        }

        $this->step('authorize', 'redirect_loop', []);
        throw new SyntheticGateFailure('authorize_redirect_loop');
    }

    /** @throws SyntheticGateFailure */
    private function claimUsername(
        string $baseUrl,
        SyntheticSeedConfig $config,
    ): ResponseInterface {
        $page = $this->request(
            'GET',
            $baseUrl . '/resources/profile/username?return=' . urlencode('/oauth/authorize'),
        );
        if ($page->getStatusCode() !== 200) {
            $this->step('claim_gate', 'page_http_' . $page->getStatusCode(), []);
            throw new SyntheticGateFailure('claim_page_http_error');
        }
        $csrf = $this->hiddenField((string) $page->getBody(), '_csrf_token', 'claim_gate');
        $returnTo = $this->hiddenField((string) $page->getBody(), 'return_to', 'claim_gate');

        $response = $this->request('POST', $baseUrl . '/resources/profile/username', [
            'form_params' => [
                '_csrf_token' => $csrf,
                'username' => UsernameRegistry::normalize($config->username),
                'return_to' => $returnTo,
            ],
        ]);
        if (!$this->isRedirectToPath($response, '/oauth/authorize')) {
            $this->step('claim_gate', 'claim_rejected', ['status' => $response->getStatusCode()]);
            throw new SyntheticGateFailure('claim_rejected');
        }
        $this->step('claim_gate', 'claimed', [
            'username' => UsernameRegistry::normalize($config->username),
        ]);

        return $this->request('GET', $baseUrl . '/oauth/authorize');
    }

    /** @throws SyntheticGateFailure */
    private function approve(string $baseUrl, SyntheticSeedConfig $config): ResponseInterface
    {
        $page = $this->request('GET', $baseUrl . '/oauth/approve?' . http_build_query([
            'scope' => 'openid',
            'callback' => '/oauth/authorize',
            'client_id' => $config->clientId,
        ]));
        if ($page->getStatusCode() !== 200) {
            $this->step('approve', 'page_http_' . $page->getStatusCode(), []);
            throw new SyntheticGateFailure('approve_page_http_error');
        }
        $csrf = $this->hiddenField((string) $page->getBody(), '_csrf_token', 'approve');
        $callback = $this->hiddenField((string) $page->getBody(), 'callback', 'approve');

        $response = $this->request('POST', $baseUrl . '/oauth/approve', [
            'form_params' => [
                '_csrf_token' => $csrf,
                'callback' => $callback,
                'action' => 'allow',
            ],
        ]);
        if (!$this->isRedirectToPath($response, '/oauth/authorize')) {
            $this->step('approve', 'rejected', ['status' => $response->getStatusCode()]);
            throw new SyntheticGateFailure('approve_rejected');
        }
        $this->step('approve', 'allowed', []);

        return $this->request('GET', $baseUrl . '/oauth/authorize');
    }

    /**
     * @param array<string, string|int|bool> $checks
     * @throws SyntheticGateFailure
     */
    private function captureCode(
        SyntheticSeedConfig $config,
        string $location,
        string $state,
        array &$checks,
    ): string {
        if (!str_starts_with($location, $config->redirectUri)) {
            $this->step('authorize', 'unexpected_redirect', ['path' => $this->locationPath($location)]);
            throw new SyntheticGateFailure('authorize_unexpected_redirect');
        }
        parse_str((string) parse_url($location, PHP_URL_QUERY), $query);
        if (isset($query['error'])) {
            $this->step('authorize', 'error_redirect', ['error' => (string) $query['error']]);
            throw new SyntheticGateFailure('authorize_error_' . (string) $query['error']);
        }
        if (($query['state'] ?? null) !== $state) {
            $this->step('authorize', 'state_mismatch', []);
            throw new SyntheticGateFailure('authorize_state_mismatch');
        }
        $code = $query['code'] ?? null;
        if (!is_string($code) || $code === '') {
            $this->step('authorize', 'code_missing', []);
            throw new SyntheticGateFailure('authorize_code_missing');
        }
        $checks['code_state'] = 'ok';
        $this->step('authorize', 'code_captured', [
            'claim_gate' => (string) $checks['claim_gate'],
            'approve' => (string) $checks['approve'],
        ]);

        return $code;
    }

    /**
     * @param array<string, string|int|bool> $checks
     * @return array<string, mixed>
     * @throws SyntheticGateFailure
     */
    private function exchangeCode(
        string $baseUrl,
        SyntheticSeedConfig $config,
        string $code,
        array &$checks,
    ): array {
        $response = $this->request('POST', $baseUrl . '/oauth/token', [
            'auth' => [$config->clientId, $config->clientSecret],
            'form_params' => [
                'grant_type' => 'authorization_code',
                'code' => $code,
                'redirect_uri' => $config->redirectUri,
            ],
        ]);
        if ($response->getStatusCode() !== 200) {
            $this->step('token', 'http_' . $response->getStatusCode(), []);
            throw new SyntheticGateFailure('token_http_error');
        }
        $tokens = $this->decodeJson((string) $response->getBody(), 'token');
        foreach (['access_token', 'id_token'] as $field) {
            if (!is_string($tokens[$field] ?? null) || $tokens[$field] === '') {
                $this->step('token', $field . '_missing', []);
                throw new SyntheticGateFailure('token_' . $field . '_missing');
            }
        }
        $checks['token'] = 'ok';
        $this->step('token', 'ok', []);

        return $tokens;
    }

    /**
     * @param array<string, mixed> $tokens
     * @param array<string, mixed> $jwks
     * @param array<string, string|int|bool> $checks
     * @throws SyntheticGateFailure
     */
    private function verifyIdTokenAndUserinfo(
        string $baseUrl,
        SyntheticSeedConfig $config,
        array $tokens,
        array $jwks,
        array &$checks,
    ): void {
        try {
            $decoded = JWT::decode((string) $tokens['id_token'], JWK::parseKeySet($jwks));
        } catch (Throwable $e) {
            $this->step('id_token', 'signature_invalid', ['exception_class' => $e::class]);
            throw new SyntheticGateFailure('id_token_signature_invalid');
        }
        /** @var array<string, mixed> $claims */
        $claims = json_decode((string) json_encode($decoded), true, 512, JSON_THROW_ON_ERROR);

        $username = UsernameRegistry::normalize($config->username);
        $aud = $claims['aud'] ?? null;
        $aud = is_array($aud) && count($aud) === 1 ? $aud[0] : $aud;
        if (($claims['iss'] ?? null) !== $baseUrl
            || $aud !== $config->clientId
            || ($claims['nonce'] ?? null) !== ($checks['nonce'] ?? null)
            || ($claims['preferred_username'] ?? null) !== $username) {
            $this->step('id_token', 'claims_mismatch', [
                'preferred_username' => (string) ($claims['preferred_username'] ?? ''),
            ]);
            throw new SyntheticGateFailure('id_token_claims_mismatch');
        }
        unset($checks['nonce']);
        $checks['id_token_signature'] = 'verified';
        $checks['preferred_username'] = $username;
        $this->step('id_token', 'verified', ['preferred_username' => $username]);

        $response = $this->request('GET', $baseUrl . '/oauth/userinfo', [
            'headers' => ['Authorization' => 'Bearer ' . (string) $tokens['access_token']],
        ]);
        if ($response->getStatusCode() !== 200) {
            $this->step('userinfo', 'http_' . $response->getStatusCode(), []);
            throw new SyntheticGateFailure('userinfo_http_error');
        }
        $userinfo = $this->decodeJson((string) $response->getBody(), 'userinfo');
        if (($userinfo['preferred_username'] ?? null) !== $username
            || ($userinfo['sub'] ?? null) !== ($claims['sub'] ?? null)) {
            $this->step('userinfo', 'claims_mismatch', [
                'preferred_username' => (string) ($userinfo['preferred_username'] ?? ''),
            ]);
            throw new SyntheticGateFailure('userinfo_claims_mismatch');
        }
        $checks['userinfo'] = 'ok';
        $this->step('userinfo', 'ok', ['preferred_username' => $username]);
    }

    /**
     * @return array<string, mixed>
     * @throws SyntheticGateFailure
     */
    private function getJson(string $url, string $step): array
    {
        $response = $this->request('GET', $url);
        if ($response->getStatusCode() !== 200) {
            $this->step($step, 'http_' . $response->getStatusCode(), []);
            throw new SyntheticGateFailure($step . '_http_error');
        }

        return $this->decodeJson((string) $response->getBody(), $step);
    }

    /**
     * @return array<string, mixed>
     * @throws SyntheticGateFailure
     */
    private function decodeJson(string $body, string $step): array
    {
        $decoded = json_decode($body, true);
        if (!is_array($decoded)) {
            $this->step($step, 'invalid_json', []);
            throw new SyntheticGateFailure($step . '_invalid_json');
        }

        return $decoded;
    }

    /** @throws SyntheticGateFailure */
    private function hiddenField(string $html, string $name, string $step): string
    {
        $pattern = '/name="' . preg_quote($name, '/') . '"\s+value="([^"]+)"/';
        if (preg_match($pattern, $html, $matches) !== 1) {
            $this->step($step, 'field_missing', ['field' => $name]);
            throw new SyntheticGateFailure($step . '_field_missing');
        }

        return html_entity_decode($matches[1], ENT_QUOTES | ENT_HTML5);
    }

    /**
     * Every URL is constructed from the base URL that
     * SyntheticEnvironmentGate allowlisted before the first request
     * (gamma/localhost, never prod); server-supplied Locations are
     * matched by path only and never followed as absolute URLs.
     *
     * @param array<string, mixed> $options
     * @throws SyntheticGateFailure
     */
    private function request(string $method, string $url, array $options = []): ResponseInterface
    {
        try {
            return $this->http->request($method, $url, $options);
        } catch (GuzzleException $e) {
            $this->step('http', 'transport_error', ['exception_class' => $e::class]);
            throw new SyntheticGateFailure('http_transport_error');
        }
    }

    private function isRedirectToPath(ResponseInterface $response, string $path): bool
    {
        return in_array($response->getStatusCode(), [301, 302, 303], true)
            && $this->locationPath($response->getHeaderLine('Location')) === $path;
    }

    private function locationPath(string $location): string
    {
        $path = parse_url($location, PHP_URL_PATH);

        return is_string($path) ? $path : '';
    }

    /**
     * Rebuild the base URL from the allowlisted host constant plus
     * scheme/port, dropping any path/query the operator supplied —
     * requests only ever go to the validated issuer origin.
     */
    private static function canonicalBaseUrl(string $baseUrl, string $host): string
    {
        $canonicalHost = match ($host) {
            'idp-dev.amtgard.com' => 'idp-dev.amtgard.com',
            '127.0.0.1' => '127.0.0.1',
            default => 'localhost',
        };
        $scheme = parse_url($baseUrl, PHP_URL_SCHEME) === 'https' ? 'https' : 'http';
        $port = parse_url($baseUrl, PHP_URL_PORT);

        return $scheme . '://' . $canonicalHost
            . (is_int($port) ? ':' . $port : '');
    }

    /** @param array<string, string|int|bool> $context */
    private function step(string $action, string $outcome, array $context): void
    {
        $this->logging->audit()->info('synthetic gate decision', array_merge(
            ['action' => $action, 'outcome' => $outcome],
            $context,
        ));
    }

    /** @param array<string, string|int|bool> $checks */
    private function fail(string $reason, array $checks): SyntheticGateResult
    {
        unset($checks['nonce']);
        $this->logging->security()->warning('synthetic gate decision', array_merge(
            ['action' => 'gate', 'outcome' => $reason],
            $checks,
        ));

        return new SyntheticGateResult(false, $reason, $checks);
    }
}
