<?php

declare(strict_types=1);

namespace Amtgard\IdP\Services\Synthetic;

use Amtgard\IdP\Utility\Log\IdpLogging;

/**
 * Fail-closed environment gate for the synthetic account (identity
 * registry design §7). There is no test-login endpoint; the synthetic
 * account is an ordinary local-password user seeded by CLI, so the
 * seed must be impossible to run against prod by accident:
 *
 *  - explicit env flag IDP_SYNTHETIC_SEED=1, and
 *  - issuer (APP_URL) host on the allowlist (gamma idp-dev or
 *    localhost/loopback for the integ stack), and
 *  - never the prod issuer, even if the allowlist is edited later.
 *
 * ENVIRONMENT alone proves nothing because gamma may run the prod
 * image, so it is deliberately not consulted. The headless gate
 * script applies the same host rules to its target base URL (minus
 * the seed flag) so it can never be pointed at prod with synthetic
 * credentials. Every decision branch logs and is asserted in tests;
 * the logger is optional only so bin/seed-synthetic.php can refuse
 * before bootstrapping the container (and any DB connection).
 */
final class SyntheticEnvironmentGate
{
    public const PROD_HOST = 'idp.amtgard.com';

    /** @var list<string> */
    public const ALLOWLISTED_HOSTS = ['idp-dev.amtgard.com', 'localhost', '127.0.0.1'];

    public function __construct(
        private readonly ?IdpLogging $logging = null,
    ) {
    }

    public function seedDecision(?string $seedFlag, ?string $appUrl): SyntheticGateDecision
    {
        if ($seedFlag !== '1') {
            return $this->decide('seed', false, 'seed_flag_missing', null);
        }

        return $this->targetDecision($appUrl, 'seed');
    }

    public function targetDecision(?string $url, string $action = 'gate_target'): SyntheticGateDecision
    {
        $url = trim((string) $url);
        if ($url === '') {
            return $this->decide($action, false, 'issuer_missing', null);
        }

        $parts = parse_url($url);
        if ($parts === false) {
            return $this->decide($action, false, 'issuer_invalid', null);
        }
        $host = isset($parts['host']) ? strtolower($parts['host']) : null;
        $scheme = isset($parts['scheme']) ? strtolower($parts['scheme']) : null;
        $hasCredentials = isset($parts['user']) || isset($parts['pass']);
        if ($host === null || $host === '' || $scheme === null || $hasCredentials) {
            return $this->decide($action, false, 'issuer_invalid', $host);
        }

        if ($host === self::PROD_HOST) {
            return $this->decide($action, false, 'prod_issuer_forbidden', $host);
        }

        if (!in_array($host, self::ALLOWLISTED_HOSTS, true)) {
            return $this->decide($action, false, 'issuer_not_allowlisted', $host);
        }

        // Gamma is a real network host: https only. Loopback may use
        // http (the integ stack) or https.
        $schemeOk = $host === 'idp-dev.amtgard.com'
            ? $scheme === 'https'
            : in_array($scheme, ['http', 'https'], true);
        if (!$schemeOk) {
            return $this->decide($action, false, 'issuer_scheme_forbidden', $host);
        }

        return $this->decide($action, true, 'allowed', $host);
    }

    private function decide(string $action, bool $ok, string $reason, ?string $host): SyntheticGateDecision
    {
        $this->logging?->security()->info('synthetic environment gate decision', [
            'action' => $action,
            'outcome' => $reason,
            'host' => $host,
        ]);

        return new SyntheticGateDecision($ok, $reason, $host);
    }
}
