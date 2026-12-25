<?php

declare(strict_types=1);

namespace Amtgard\IdP\Services\Synthetic;

/**
 * Synthetic account + gate client configuration (design §7).
 * Defaults name the one synthetic identity; the password and client
 * secret have no defaults and must come from env/vault at seed/gate
 * time, never from code. Validation lives in SyntheticAccountSeeder
 * (seed) and SyntheticGateRunner (gate) so every refusal branch
 * logs and is asserted.
 */
final class SyntheticSeedConfig
{
    public const DEFAULT_USERNAME = 'synthetic-gate';
    public const DEFAULT_EMAIL = 'synthetic@example.invalid';
    public const DEFAULT_CLIENT_ID = 'synthetic_gate';
    public const CLIENT_NAME = 'Synthetic gate (dev only)';

    public function __construct(
        public readonly string $username,
        public readonly string $email,
        public readonly string $password,
        public readonly string $clientId,
        public readonly string $clientSecret,
        public readonly string $redirectUri,
    ) {
    }

    /**
     * Build from IDP_SYNTHETIC_* env values. $appUrl supplies the
     * default redirect URI (a path on the issuer itself; the gate
     * captures the callback Location and never follows it).
     *
     * @param array<string, string|null> $env
     */
    public static function fromEnv(array $env, string $appUrl): self
    {
        $redirectUri = trim((string) ($env['IDP_SYNTHETIC_REDIRECT_URI'] ?? ''));
        if ($redirectUri === '') {
            $redirectUri = rtrim(trim($appUrl), '/') . '/synthetic-gate/callback';
        }

        return new self(
            username: self::valueOrDefault($env, 'IDP_SYNTHETIC_USERNAME', self::DEFAULT_USERNAME),
            email: self::valueOrDefault($env, 'IDP_SYNTHETIC_EMAIL', self::DEFAULT_EMAIL),
            password: (string) ($env['IDP_SYNTHETIC_PASSWORD'] ?? ''),
            clientId: self::valueOrDefault($env, 'IDP_SYNTHETIC_CLIENT_ID', self::DEFAULT_CLIENT_ID),
            clientSecret: (string) ($env['IDP_SYNTHETIC_CLIENT_SECRET'] ?? ''),
            redirectUri: $redirectUri,
        );
    }

    /** @param array<string, string|null> $env */
    private static function valueOrDefault(array $env, string $key, string $default): string
    {
        $value = trim((string) ($env[$key] ?? ''));

        return $value === '' ? $default : $value;
    }
}
