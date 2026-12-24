<?php

declare(strict_types=1);

namespace Amtgard\IdP\Services\Host;

use Amtgard\IdP\Utility\Log\IdpLogging;
use Firebase\JWT\BeforeValidException;
use Firebase\JWT\ExpiredException;
use Firebase\JWT\JWK;
use Firebase\JWT\JWT;
use Firebase\JWT\SignatureInvalidException;
use Throwable;

/**
 * Consumer-side verification for the signed host-registry document
 * (identity registry design §4.3). This is the reference
 * implementation of the consumer contract in
 * docs/host-registry-consumer.md; host-side tooling in other
 * languages must enforce the same checks:
 *
 *  - JWS compact, header typ exactly amtgard-host-registry+jwt and
 *    alg ES256/RS256 naming a kid published in the issuer JWKS
 *    (an id_token or authorization JWT, typ JWT, is rejected here,
 *    and this document is rejected there by its aud);
 *  - signature verifies against that JWKS (tamper => reject);
 *  - payload aud exactly amtgard-host-registry, iss exactly the
 *    pinned issuer, exp in the future, iat not in the future,
 *    lifetime at most 24h;
 *  - serial is a non-negative integer and, when the consumer passes
 *    its last-seen serial, never goes backwards (rollback/replay);
 *  - every host entry has a domain, a known environment, and a
 *    published status (active/suspended/removed — a pending entry
 *    means the document is not from this registry).
 *
 * Any failure throws HostRegistryDocumentInvalid with a stable
 * reason code; consumers fail closed and keep their last verified
 * allowlist. Every decision branch logs and is asserted in tests.
 */
final class HostRegistryDocumentVerifier
{
    /** @var list<string> */
    private const ALGORITHMS = ['ES256', 'RS256'];
    /** Clock-skew allowance for iat, seconds. */
    private const IAT_LEEWAY_SECONDS = 300;

    public function __construct(
        private readonly IdpLogging $logging,
    ) {
    }

    /**
     * @param array<string, mixed> $jwks decoded /.well-known/jwks.json document
     * @return array<string, mixed> verified payload (hosts as list of entries)
     * @throws HostRegistryDocumentInvalid
     */
    public function verify(
        string $jws,
        array $jwks,
        string $expectedIssuer,
        ?int $minimumSerial = null,
        ?int $now = null,
    ): array {
        $checkedAt = $now ?? time();
        $header = $this->parseHeader($jws);
        $this->assertHeader($header, $jwks);

        try {
            $decoded = JWT::decode($jws, JWK::parseKeySet($jwks));
        } catch (SignatureInvalidException) {
            $this->reject('signature_invalid');
        } catch (ExpiredException) {
            $this->reject('expired');
        } catch (BeforeValidException) {
            $this->reject('not_yet_valid');
        } catch (Throwable) {
            $this->reject('decode_failed');
        }

        /** @var array<string, mixed> $payload */
        $payload = json_decode(
            (string) json_encode($decoded),
            true,
            512,
            JSON_THROW_ON_ERROR,
        );
        $this->assertPayload($payload, $expectedIssuer, $minimumSerial, $checkedAt);

        $this->logging->audit()->info('host registry document decision', [
            'action' => 'verify',
            'outcome' => 'verified',
            'serial' => $payload['serial'],
            'hosts' => count((array) $payload['hosts']),
            'kid' => $header['kid'],
            'alg' => $header['alg'],
        ]);

        return $payload;
    }

    /**
     * Federation allowlist derivation (design §4.3): domains of
     * active entries matching the consumer's environment, minus
     * local blocks. Local subtraction is sovereign; local addition
     * confers no registry standing. Suspended/removed entries are
     * published precisely so they drop out here on the next pull,
     * and staging hosts never enter a prod allowlist.
     *
     * @param array<string, mixed> $verifiedPayload payload from verify()
     * @param list<string> $localBlocks domains the host blocks locally
     * @return list<string> sorted unique domains
     */
    public function allowlistDomains(
        array $verifiedPayload,
        string $environment,
        array $localBlocks = [],
    ): array {
        $blocked = array_map(
            static fn (string $domain): string => HostRegistry::normalizeDomain($domain),
            $localBlocks,
        );
        $domains = [];
        foreach ((array) ($verifiedPayload['hosts'] ?? []) as $host) {
            if (!is_array($host)
                || ($host['status'] ?? null) !== 'active'
                || ($host['environment'] ?? null) !== $environment
                || !is_string($host['domain'] ?? null)) {
                continue;
            }
            $domain = HostRegistry::normalizeDomain($host['domain']);
            if (!in_array($domain, $blocked, true)) {
                $domains[] = $domain;
            }
        }
        $domains = array_values(array_unique($domains));
        sort($domains);

        $this->logging->audit()->info('host registry document decision', [
            'action' => 'allowlist',
            'outcome' => 'derived',
            'environment' => $environment,
            'domains' => count($domains),
            'local_blocks' => count($blocked),
        ]);

        return $domains;
    }

    /** @return array<string, mixed> */
    private function parseHeader(string $jws): array
    {
        $parts = explode('.', trim($jws));
        if (count($parts) !== 3 || $parts[0] === '' || $parts[1] === '' || $parts[2] === '') {
            $this->reject('malformed_jws');
        }
        $json = base64_decode(strtr($parts[0], '-_', '+/'), true);
        $header = $json === false ? null : json_decode($json, true);
        if (!is_array($header)) {
            $this->reject('malformed_header');
        }

        return $header;
    }

    /**
     * @param array<string, mixed> $header
     * @param array<string, mixed> $jwks
     */
    private function assertHeader(array $header, array $jwks): void
    {
        if (($header['typ'] ?? null) !== HostRegistryDocument::TYPE) {
            $this->reject('unexpected_typ');
        }
        if (!in_array($header['alg'] ?? null, self::ALGORITHMS, true)) {
            $this->reject('unexpected_alg');
        }
        $kid = $header['kid'] ?? null;
        if (!is_string($kid) || $kid === '') {
            $this->reject('missing_kid');
        }
        $publishedKids = [];
        foreach ((array) ($jwks['keys'] ?? []) as $key) {
            if (is_array($key) && is_string($key['kid'] ?? null)) {
                $publishedKids[] = $key['kid'];
            }
        }
        if (!in_array($kid, $publishedKids, true)) {
            $this->reject('unknown_kid');
        }
        // Strict header (blocker 7): no crit extensions we do not
        // understand, no key-location headers that could redirect
        // verification away from the pinned JWKS.
        foreach (['crit', 'jku', 'x5u', 'x5c'] as $forbidden) {
            if (array_key_exists($forbidden, $header)) {
                $this->reject('unexpected_header_' . $forbidden);
            }
        }
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function assertPayload(
        array $payload,
        string $expectedIssuer,
        ?int $minimumSerial,
        int $now,
    ): void {
        if (($payload['aud'] ?? null) !== HostRegistryDocument::AUDIENCE) {
            $this->reject('unexpected_aud');
        }
        if (($payload['iss'] ?? null) !== rtrim($expectedIssuer, '/')) {
            $this->reject('unexpected_iss');
        }
        $serial = $payload['serial'] ?? null;
        if (!is_int($serial) || $serial < 0) {
            $this->reject('invalid_serial');
        }
        if ($minimumSerial !== null && $serial < $minimumSerial) {
            $this->reject('serial_rollback');
        }
        $iat = $payload['iat'] ?? null;
        $exp = $payload['exp'] ?? null;
        if (!is_int($iat) || !is_int($exp)) {
            $this->reject('invalid_timestamps');
        }
        if ($exp <= $now) {
            $this->reject('expired');
        }
        if ($iat > $now + self::IAT_LEEWAY_SECONDS) {
            $this->reject('not_yet_valid');
        }
        if ($exp - $iat > HostRegistryDocument::TTL_SECONDS || $exp <= $iat) {
            $this->reject('invalid_lifetime');
        }
        $hosts = $payload['hosts'] ?? null;
        if (!is_array($hosts) || !array_is_list($hosts)) {
            $this->reject('invalid_hosts');
        }
        $seenDomains = [];
        foreach ($hosts as $host) {
            if (!is_array($host)
                || !is_string($host['domain'] ?? null)
                || !HostRegistry::isValidDomain(HostRegistry::normalizeDomain($host['domain']))
                || !in_array($host['environment'] ?? null, HostRegistry::ENVIRONMENTS, true)
                || !in_array($host['status'] ?? null, HostRegistryDocument::PUBLISHED_STATUSES, true)
                || !in_array($host['join_policy'] ?? null, HostRegistry::JOIN_POLICIES, true)
                || !$this->validClientIds($host['client_ids'] ?? null)) {
                $this->reject('invalid_host_entry');
            }
            $domain = HostRegistry::normalizeDomain($host['domain']);
            if (isset($seenDomains[$domain])) {
                $this->reject('duplicate_host_domain');
            }
            $seenDomains[$domain] = true;
            if (in_array($host['status'], ['suspended', 'removed'], true)
                    && (!is_string($host['status_reason'] ?? null)
                        || trim($host['status_reason']) === '')) {
                $this->reject('missing_status_reason');
            }
        }
    }

    private function validClientIds(mixed $clientIds): bool
    {
        if ($clientIds === null) {
            return true;
        }
        if (!is_array($clientIds)) {
            return false;
        }
        foreach ($clientIds as $clientId) {
            if (!is_string($clientId)) {
                return false;
            }
        }

        return true;
    }

    /** @throws HostRegistryDocumentInvalid always */
    private function reject(string $reason): never
    {
        $this->logging->audit()->warning('host registry document decision', [
            'action' => 'verify',
            'outcome' => 'rejected',
            'reason' => $reason,
        ]);

        throw new HostRegistryDocumentInvalid($reason);
    }
}
