<?php

declare(strict_types=1);

namespace Amtgard\IdP\Tests\Controllers;

use Amtgard\IdP\Controllers\Server\OAuth\OAuthSessionAuthRequestStore;
use League\OAuth2\Server\RequestTypes\AuthorizationRequest;
use PHPUnit\Framework\TestCase;

class OAuthSessionAuthRequestStoreTest extends TestCase
{
    private OAuthSessionAuthRequestStore $store;

    protected function setUp(): void
    {
        @session_start();
        $_SESSION = [];
        $this->store = new OAuthSessionAuthRequestStore();
    }

    public function testNonceRoundTripAndClear(): void
    {
        $this->assertFalse($this->store->hasNonce());
        $this->assertNull($this->store->nonce());

        $this->store->storeNonce('rp-nonce');

        $this->assertTrue($this->store->hasNonce());
        $this->assertSame('rp-nonce', $this->store->nonce());

        $this->store->clearNonce();

        $this->assertFalse($this->store->hasNonce());
        $this->assertNull($this->store->nonce());
    }

    public function testNonceReturnsNullWhenSessionValueIsNotAString(): void
    {
        $_SESSION['nonce'] = ['not-a-string'];

        $this->assertTrue($this->store->hasNonce());
        $this->assertNull($this->store->nonce());
    }

    public function testClearNonceIsIdempotentWhenMissing(): void
    {
        $this->store->clearNonce();

        $this->assertFalse($this->store->hasNonce());
    }

    public function testClearAuthorizationStateAlsoClearsNonce(): void
    {
        $this->store->storeNonce('rp-nonce');
        $_SESSION['authRequest'] = 'serialized';
        $_SESSION['approved'] = true;

        $this->store->clearAuthorizationState();

        $this->assertArrayNotHasKey('authRequest', $_SESSION);
        $this->assertArrayNotHasKey('approved', $_SESSION);
        $this->assertArrayNotHasKey('nonce', $_SESSION);
    }

    public function testPromptRoundTripAndClear(): void
    {
        $this->assertFalse($this->store->hasPrompt());
        $this->assertNull($this->store->prompt());

        $this->store->storePrompt('none');

        $this->assertTrue($this->store->hasPrompt());
        $this->assertSame('none', $this->store->prompt());

        $this->store->clearPrompt();

        $this->assertFalse($this->store->hasPrompt());
        $this->assertNull($this->store->prompt());
    }

    public function testPromptReturnsNullWhenSessionValueIsNotAString(): void
    {
        $_SESSION['prompt'] = ['not-a-string'];

        $this->assertTrue($this->store->hasPrompt());
        $this->assertNull($this->store->prompt());
    }

    public function testClearPromptIsIdempotentWhenMissing(): void
    {
        $this->store->clearPrompt();

        $this->assertFalse($this->store->hasPrompt());
    }

    public function testClearAuthorizationStateAlsoClearsPrompt(): void
    {
        $this->store->storePrompt('none');
        $_SESSION['authRequest'] = 'serialized';
        $_SESSION['approved'] = true;

        $this->store->clearAuthorizationState();

        $this->assertArrayNotHasKey('authRequest', $_SESSION);
        $this->assertArrayNotHasKey('approved', $_SESSION);
        $this->assertArrayNotHasKey('prompt', $_SESSION);
    }

    public function testCompletionTombstoneWindowBoundaries(): void
    {
        $this->assertFalse($this->store->completedRecently(1_000));
        $this->assertNull($this->store->completedClientId());

        $this->store->markCompleted('client-1', 1_000);

        $this->assertTrue($this->store->completedRecently(1_000));
        $this->assertTrue($this->store->completedRecently(1_000 + OAuthSessionAuthRequestStore::COMPLETED_WINDOW_SECONDS));
        $this->assertFalse($this->store->completedRecently(1_001 + OAuthSessionAuthRequestStore::COMPLETED_WINDOW_SECONDS));
        // A tombstone timestamped in the future is not trusted.
        $this->assertFalse($this->store->completedRecently(999));
        $this->assertSame('client-1', $this->store->completedClientId());
    }

    public function testCompletionTombstoneRejectsMalformedSessionValues(): void
    {
        $_SESSION['oauth_completed'] = 'not-an-array';
        $this->assertFalse($this->store->completedRecently(1_000));
        $this->assertNull($this->store->completedClientId());

        $_SESSION['oauth_completed'] = ['client_id' => 42, 'completed_at' => '1000'];
        $this->assertFalse($this->store->completedRecently(1_000));
        $this->assertNull($this->store->completedClientId());

        $_SESSION['oauth_completed'] = ['completed_at' => 1_000];
        $this->assertTrue($this->store->completedRecently(1_000));
        $this->assertNull($this->store->completedClientId());
    }

    public function testClearAuthorizationStatePreservesTombstoneButStoringNewFlowClearsIt(): void
    {
        $this->store->markCompleted('client-1', 1_000);
        $_SESSION['authRequest'] = 'serialized';
        $_SESSION['approved'] = true;

        $this->store->clearAuthorizationState();

        $this->assertTrue($this->store->completedRecently(1_000));

        $this->store->store(new AuthorizationRequest());

        $this->assertFalse($this->store->completedRecently(1_000));
        $this->assertNull($this->store->completedClientId());
    }

    public function testClearCompletedIsIdempotentWhenMissing(): void
    {
        $this->store->clearCompleted();

        $this->assertFalse($this->store->completedRecently(1_000));
    }
}
