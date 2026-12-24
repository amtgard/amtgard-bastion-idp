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
        return ($_SESSION['approved'] ?? false) === true;
    }

    public function markApproved(): void
    {
        $_SESSION['approved'] = true;
    }

    public function clearApproval(): void
    {
        if (isset($_SESSION['approved'])) {
            unset($_SESSION['approved']);
        }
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
    public function markCompleted(?string $clientId = null, ?int $now = null): void
    {
        $_SESSION['oauth_completed'] = [
            'client_id' => $clientId,
            'completed_at' => $now ?? time(),
        ];
    }

    public function completedRecently(?int $now = null): bool
    {
        $tombstone = $_SESSION['oauth_completed'] ?? null;
        if (!is_array($tombstone) || !is_int($tombstone['completed_at'] ?? null)) {
            return false;
        }

        $age = ($now ?? time()) - $tombstone['completed_at'];

        return $age >= 0 && $age <= self::COMPLETED_WINDOW_SECONDS;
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
        if (!isset($_SESSION['user_id'])) {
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
