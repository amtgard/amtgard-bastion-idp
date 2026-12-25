<?php

declare(strict_types=1);

namespace Amtgard\IdP\Services\Host;

use Amtgard\IdP\Utility\JwksFactory;
use Amtgard\IdP\Utility\Log\IdpLogging;
use Amtgard\IdP\Utility\OAuthKeyMaterial;
use Firebase\JWT\JWT;
use Lcobucci\JWT\Signer;

/**
 * Signed host-registry document (identity registry design §4.3):
 * GET /.well-known/amtgard-host-registry.json serves a JWS compact
 * signed through the existing IDP token path — the same private key
 * (OAUTH_PRIVATE_KEY), the container-bound Signer algorithm (ES256 on
 * gamma/prod), and the RFC 7638 kid from JwksFactory that
 * AmtgardIdpJwt uses — so consumers verify against
 * /.well-known/jwks.json with no new key infrastructure. Key reuse
 * adds no blast radius in v1: that key already mints identities for
 * every host (design §4.3); a dedicated registry key is a follow-up.
 *
 * Separation from id_tokens / authorization JWTs is by header typ
 * (amtgard-host-registry+jwt) plus payload aud
 * (amtgard-host-registry): neither document can be replayed as the
 * other, and HostRegistryDocumentVerifier enforces both.
 *
 * The payload carries active, suspended, and removed hosts so
 * allowlist generators drop suspended/removed domains on the next
 * pull; pending hosts are excluded (not yet admitted, never
 * published). There is deliberately no unsigned variant.
 */
final class HostRegistryDocument
{
    public const AUDIENCE = 'amtgard-host-registry';
    public const TYPE = 'amtgard-host-registry+jwt';
    public const TTL_SECONDS = 86400;
    /** @var list<string> */
    public const PUBLISHED_STATUSES = ['active', 'suspended', 'removed'];

    /** Public fields per host entry, in published order. */
    private const HOST_FIELDS = [
        'domain', 'display_name', 'community', 'environment', 'status',
        'status_reason', 'status_changed_at', 'join_policy', 'flarum_url',
        'matrix_server_name', 'matrix_homeserver_url', 'mas_issuer',
        'element_url', 'admin_contact', 'client_ids',
        'signing_key_fingerprint', 'updated_at',
    ];

    public function __construct(
        private readonly HostRegistry $registry,
        private readonly IdpLogging $logging,
        private readonly Signer $signer,
        private readonly string $appUrl,
    ) {
    }

    public static function etagForSerial(int $serial): string
    {
        return '"' . $serial . '"';
    }

    /**
     * Build and sign the current document.
     *
     * @return array{serial: int, etag: string, jws: string, payload: array<string, mixed>}
     */
    public function build(?int $now = null): array
    {
        $issuedAt = $now ?? time();
        $listed = $this->registry->list();
        $serial = $listed['serial'];

        $hosts = [];
        $excludedPending = 0;
        foreach ($listed['hosts'] as $host) {
            if (!in_array($host['status'] ?? null, self::PUBLISHED_STATUSES, true)) {
                $excludedPending++;
                continue;
            }
            $entry = [];
            foreach (self::HOST_FIELDS as $field) {
                $entry[$field] = $host[$field] ?? null;
            }
            $hosts[] = $entry;
        }

        $payload = [
            'iss' => rtrim($this->appUrl, '/'),
            'aud' => self::AUDIENCE,
            'serial' => $serial,
            'iat' => $issuedAt,
            'exp' => $issuedAt + self::TTL_SECONDS,
            'hosts' => $hosts,
        ];

        $privateKey = OAuthKeyMaterial::readFromEnv('OAUTH_PRIVATE_KEY');
        $algorithm = $this->signer->algorithmId();
        $kid = JwksFactory::fromPublicKeyPem(
            OAuthKeyMaterial::readFromEnv('OAUTH_PUBLIC_KEY')
        )->kid();

        $jws = JWT::encode($payload, $privateKey, $algorithm, $kid, ['typ' => self::TYPE]);

        $this->logging->audit()->info('host registry document decision', [
            'action' => 'build',
            'outcome' => 'signed',
            'serial' => $serial,
            'alg' => $algorithm,
            'kid' => $kid,
            'published_hosts' => count($hosts),
            'excluded_pending' => $excludedPending,
        ]);

        return [
            'serial' => $serial,
            'etag' => self::etagForSerial($serial),
            'jws' => $jws,
            'payload' => $payload,
        ];
    }
}
