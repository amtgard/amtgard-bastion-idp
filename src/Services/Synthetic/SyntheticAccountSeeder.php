<?php

declare(strict_types=1);

namespace Amtgard\IdP\Services\Synthetic;

use Amtgard\IdP\Persistence\Client\Repositories\SyntheticSeedStoreInterface;
use Amtgard\IdP\Services\Username\UsernameRegistry;
use Amtgard\IdP\Utility\Log\IdpLogging;

/**
 * Idempotent synthetic account seed (identity registry design §7).
 *
 * Creates (or converges) exactly three things on a dev/gamma IDP:
 * a local-password user with an example.invalid email, its canonical
 * username claim (source='synthetic'), and a dedicated confidential
 * is_dev client with requires_username_claim. No policy claims, no
 * admin, no test-login endpoint — the headless gate logs in through
 * the ordinary local login form.
 *
 * Fail-closed order: environment gate (flag + issuer allowlist +
 * not-prod) first, then config validation, then writes. Re-running
 * with a new password/secret rotates them; re-running unchanged is
 * a no-op. If the synthetic user somehow holds policy claims, or
 * the username is owned by someone else, the seed refuses rather
 * than converging a privileged or contested account. Every
 * decision branch logs and is asserted in tests.
 */
final class SyntheticAccountSeeder
{
    public function __construct(
        private readonly SyntheticSeedStoreInterface $store,
        private readonly UsernameRegistry $usernames,
        private readonly SyntheticEnvironmentGate $gate,
        private readonly IdpLogging $logging,
    ) {
    }

    public function seed(
        SyntheticSeedConfig $config,
        ?string $seedFlag,
        ?string $appUrl,
    ): SyntheticSeedResult {
        $decision = $this->gate->seedDecision($seedFlag, $appUrl);
        if (!$decision->ok) {
            return $this->refuse($decision->reason, ['host' => $decision->host]);
        }

        $invalid = $this->validateConfig($config);
        if ($invalid !== null) {
            return $this->refuse($invalid, ['host' => $decision->host]);
        }

        $username = UsernameRegistry::normalize($config->username);
        $existing = $this->store->findUserByEmail($config->email);
        $userState = 'existing';
        if ($existing === null) {
            $existing = $this->store->createUser($config->email, 'Synthetic', 'Gate');
            $userState = 'created';
        } elseif (!$this->usernames->syntheticClaimOwnedBy($existing['uuid'], $username)) {
            // Refuse existing non-synthetic user (blocker 4): never
            // converge/password-reset an account the seed did not
            // create, however synthetic its email looks.
            return $this->refuse('existing_user_not_synthetic', [
                'host' => $decision->host,
                'username' => $username,
            ]);
        }

        $existingClient = $this->store->findClient($config->clientId);
        if ($existingClient !== null
                && (($existingClient['name'] ?? null) !== SyntheticSeedConfig::CLIENT_NAME
                    || ($existingClient['is_dev'] ?? false) !== true
                    || ($existingClient['requires_username_claim'] ?? false) !== true
                    || ($existingClient['iam_service'] ?? null) !== null)) {
            // Refuse existing non-synthetic client: never rotate
            // another client's secret or redirect URI.
            return $this->refuse('existing_client_not_synthetic', [
                'host' => $decision->host,
                'client_id' => $config->clientId,
            ]);
        }

        if ($this->store->countPolicyClaims($existing['db_id']) > 0) {
            return $this->refuse('policy_claims_present', [
                'host' => $decision->host,
                'user' => $userState,
            ]);
        }

        $claim = $this->usernames->claimSynthetic($existing['uuid'], $username);
        if (!$claim->ok) {
            return $this->refuse('username_' . $claim->reason, [
                'host' => $decision->host,
                'user' => $userState,
                'username' => $username,
            ]);
        }

        $passwordState = $this->store->upsertLocalPassword($existing['db_id'], $config->password);
        $clientState = $this->convergeClient($config);

        $details = [
            'host' => $decision->host,
            'user' => $userState,
            'password' => $passwordState,
            'username' => $username,
            'claim' => $claim->reason,
            'client_id' => $config->clientId,
            'client' => $clientState,
        ];
        $this->logging->audit()->info('synthetic seed decision', array_merge(
            ['action' => 'seed', 'outcome' => 'seeded'],
            $details,
        ));

        return new SyntheticSeedResult(true, 'seeded', $details);
    }

    private function validateConfig(SyntheticSeedConfig $config): ?string
    {
        if ($config->password === '') {
            return 'password_missing';
        }
        // Sufficient entropy floors (blocker 4): the synthetic
        // account is a real local-login user on gamma, so its
        // password/secret must not be guessable placeholders.
        if (strlen($config->password) < 16) {
            return 'password_too_short';
        }
        if ($config->clientSecret === '') {
            return 'client_secret_missing';
        }
        if (strlen($config->clientSecret) < 32) {
            return 'client_secret_too_short';
        }
        if (hash_equals($config->password, $config->clientSecret)) {
            return 'password_equals_client_secret';
        }
        // League does not urldecode Basic credentials, so client
        // secrets must stay alphanumeric-only (design §1).
        if (preg_match('/^[A-Za-z0-9]+$/', $config->clientSecret) !== 1) {
            return 'client_secret_not_alphanumeric';
        }
        if (!UsernameRegistry::isValid(UsernameRegistry::normalize($config->username))) {
            return 'username_invalid';
        }
        if (!str_ends_with(strtolower($config->email), '@example.invalid')) {
            return 'email_not_synthetic';
        }
        if (preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]*$/', $config->clientId) !== 1) {
            return 'client_id_invalid';
        }
        if (!\Amtgard\IdP\Utility\Security\RedirectValidator::isValidClientRedirectUri(
                $config->redirectUri)) {
            return 'redirect_uri_invalid';
        }

        return null;
    }

    /** @return string 'created'|'updated'|'unchanged' */
    private function convergeClient(SyntheticSeedConfig $config): string
    {
        $desired = [
            'identifier' => $config->clientId,
            'secret' => $config->clientSecret,
            'name' => SyntheticSeedConfig::CLIENT_NAME,
            'redirect_uri' => $config->redirectUri,
            'is_confidential' => true,
            'is_dev' => true,
            'requires_username_claim' => true,
            'iam_service' => null,
        ];

        $existing = $this->store->findClient($config->clientId);
        if ($existing === $desired) {
            return 'unchanged';
        }

        $this->store->saveClient($desired);

        return $existing === null ? 'created' : 'updated';
    }

    /** @param array<string, string|bool|null> $details */
    private function refuse(string $reason, array $details): SyntheticSeedResult
    {
        $this->logging->security()->warning('synthetic seed decision', array_merge(
            ['action' => 'seed', 'outcome' => $reason],
            $details,
        ));

        return new SyntheticSeedResult(false, $reason, $details);
    }
}
