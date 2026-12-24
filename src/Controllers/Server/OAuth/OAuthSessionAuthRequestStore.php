<?php

declare(strict_types=1);

namespace Amtgard\IdP\Controllers\Server\OAuth;

use League\OAuth2\Server\RequestTypes\AuthorizationRequest;

final class OAuthSessionAuthRequestStore
{
    /**
     * Identity registry M3 (design §6): how long a completion tombstone
     * makes duplicate authorize/approve replays idempotent instead of
     * surfacing a misleading grant error after the callback was delivered.
     */
    public const COMPLETED_WINDOW_SECONDS = 600;

    public function hasAuthRequest(): bool
    {
        return array_key_exists('authRequest', $_SESSION);
    }

    public function load(): ?AuthorizationRequest
    {
        if (!$this->hasAuthRequest()) {
            return null;
        }

        /** @var AuthorizationRequest $authRequest */
        $authRequest = unserialize($_SESSION['authRequest']);

        return $authRequest;
    }

    public function store(AuthorizationRequest $authRequest): void
    {
        // A different client/scope/redirect flow superseding the
        // stored one invalidates any earlier consent binding.
        $binding = $_SESSION['approved_binding'] ?? null;
        if (is_array($binding)) {
            $candidate = self::bindingFor($authRequest, $binding['user_id'] ?? null);
            if ($candidate['client_id'] !== ($binding['client_id'] ?? null)
                || $candidate['scopes'] !== ($binding['scopes'] ?? null)
                || $candidate['redirect_uri'] !== ($binding['redirect_uri'] ?? null)) {
                $this->clearApproval();
            }
        }
        $_SESSION['authRequest'] = serialize($authRequest);
        // A live flow supersedes any earlier completion: the tombstone is
        // only consulted when no request is stored, and a deny/error in
        // this flow must not resurrect a previous flow's "already
        // approved" notice.
        $this->clearCompleted();
    }

    public function clearAuthRequest(): void
    {
        if (isset($_SESSION['authRequest'])) {
            unset($_SESSION['authRequest']);
        }
    }

    public function isApproved(): bool
    {
        return ($_SESSION['approved'] ?? false) === true
            || is_array($_SESSION['approved_binding'] ?? null);
    }

    public function markApproved(): void
    {
        $_SESSION['approved'] = true;
    }

    /**
     * Consent binding (adversarial blocker 1): approval is recorded
     * for exactly one (user, client, scopes, redirect_uri) tuple
     * taken from the stored authorization request. Approving one
     * flow can never consent a different client/scope/user flow
     * that later occupies the session.
     */
    public function markApprovedForRequest(AuthorizationRequest $authRequest, ?string $userId): void
    {
        $_SESSION['approved_binding'] = self::bindingFor($authRequest, $userId);
        unset($_SESSION['approved']);
    }

    public function isApprovedForRequest(AuthorizationRequest $authRequest, ?string $userId): bool
    {
        $binding = $_SESSION['approved_binding'] ?? null;
        if (!is_array($binding) || $userId === null || $userId === '') {
            return false;
        }

        return hash_equals(
            (string) json_encode($binding),
            (string) json_encode(self::bindingFor($authRequest, $userId))
        );
    }

    /** @return array{user_id: string, client_id: string, scopes: list<string>, redirect_uri: string} */
    public static function bindingFor(AuthorizationRequest $authRequest, ?string $userId): array
    {
        $scopes = array_map(
            static fn ($scope): string => (string) $scope->getIdentifier(),
            $authRequest->getScopes()
        );
        sort($scopes);

        return [
            'user_id' => (string) $userId,
            'client_id' => (string) $authRequest->getClient()->getIdentifier(),
            'scopes' => array_values($scopes),
            'redirect_uri' => (string) $authRequest->getRedirectUri(),
        ];
    }

    public function clearApproval(): void
    {
        unset($_SESSION['approved'], $_SESSION['approved_binding']);
    }

    public function hasNonce(): bool
    {
        return array_key_exists('nonce', $_SESSION);
    }

    public function nonce(): ?string
    {
        if (!$this->hasNonce() || !is_string($_SESSION['nonce'])) {
            return null;
        }

        return $_SESSION['nonce'];
    }

    public function storeNonce(string $nonce): void
    {
        $_SESSION['nonce'] = $nonce;
    }

    public function clearNonce(): void
    {
        if (isset($_SESSION['nonce'])) {
            unset($_SESSION['nonce']);
        }
    }

    public function hasPrompt(): bool
    {
        return array_key_exists('prompt', $_SESSION);
    }

    public function prompt(): ?string
    {
        if (!$this->hasPrompt() || !is_string($_SESSION['prompt'])) {
            return null;
        }

        return $_SESSION['prompt'];
    }

    public function storePrompt(string $prompt): void
    {
        $_SESSION['prompt'] = $prompt;
    }

    public function clearPrompt(): void
    {
        if (isset($_SESSION['prompt'])) {
            unset($_SESSION['prompt']);
        }
    }

    /**
     * Record that an authorization flow completed (code minted and the
     * callback delivered) so duplicate resumes/replays within the window
     * are recognized as already-approved instead of erroring.
     */
    public function markCompleted(?string $clientId = null, ?int $now = null, ?string $userId = null): void
    {
        $_SESSION['oauth_completed'] = [
            'client_id' => $clientId,
            'user_id' => $userId ?? $this->sessionUserId(),
            'completed_at' => $now ?? time(),
        ];
    }

    /** Tombstone belongs to the current session user (blocker 2). */
    public function completedForSessionUser(): bool
    {
        $tombstone = $_SESSION['oauth_completed'] ?? null;
        if (!is_array($tombstone)) {
            return false;
        }
        $userId = $tombstone['user_id'] ?? null;

        return $userId === null || $userId === $this->sessionUserId();
    }

    public function completedRecently(?int $now = null): bool
    {
        $tombstone = $_SESSION['oauth_completed'] ?? null;
        if (!is_array($tombstone) || !is_int($tombstone['completed_at'] ?? null)) {
            return false;
        }

        $age = ($now ?? time()) - $tombstone['completed_at'];

        return $age >= 0 && $age <= self::COMPLETED_WINDOW_SECONDS
            && $this->completedForSessionUser();
    }

    public function completedClientId(): ?string
    {
        $tombstone = $_SESSION['oauth_completed'] ?? null;
        if (!is_array($tombstone) || !is_string($tombstone['client_id'] ?? null)) {
            return null;
        }

        return $tombstone['client_id'];
    }

    public function clearCompleted(): void
    {
        if (isset($_SESSION['oauth_completed'])) {
            unset($_SESSION['oauth_completed']);
        }
    }

    /**
     * Clears the live flow only. The completion tombstone deliberately
     * survives: finalize marks it before clearing, and duplicate replays
     * afterwards are exactly what it exists to absorb. Storing a new
     * request (a new flow) clears it instead.
     */
    public function clearAuthorizationState(): void
    {
        $this->clearAuthRequest();
        $this->clearApproval();
        $this->clearNonce();
        $this->clearPrompt();
    }

    public function sessionUserId(): ?string
    {
        if (!isset($_SESSION['user_id']) || (string) $_SESSION['user_id'] === '') {
            return null;
        }

        return (string) $_SESSION['user_id'];
    }

    public function clearSessionUserId(): void
    {
        if (isset($_SESSION['user_id'])) {
            unset($_SESSION['user_id']);
        }
    }
}
