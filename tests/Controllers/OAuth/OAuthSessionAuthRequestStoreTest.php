<?php

declare(strict_types=1);

namespace Amtgard\IdP\Tests\Controllers\OAuth;

use Amtgard\IdP\Controllers\Server\OAuth\OAuthSessionAuthRequestStore;
use Amtgard\IdP\Persistence\Server\Entities\OAuth\OAuthClient;
use League\OAuth2\Server\Entities\ScopeEntityInterface;
use League\OAuth2\Server\Entities\UserEntityInterface;
use League\OAuth2\Server\RequestTypes\AuthorizationRequest;
use PHPUnit\Framework\TestCase;

final class OAuthSessionAuthRequestStoreTest extends TestCase
{
    protected function setUp(): void
    {
        @session_start();
        $_SESSION = [];
    }

    public function testIsApprovedRequiresTrueSessionFlag(): void
    {
        $store = new OAuthSessionAuthRequestStore();

        $this->assertFalse($store->isApproved());

        $_SESSION['approved'] = false;
        $this->assertFalse($store->isApproved());

        $store->markApproved();
        $this->assertTrue($store->isApproved());
    }

    private function authRequest(string $user, string $client, array $scopes, string $redirect): AuthorizationRequest
    {
        $request = new AuthorizationRequest();
        $request->setClient(OAuthClient::builder()->identifier($client)->build());
        $userEntity = $this->createMock(UserEntityInterface::class);
        $userEntity->method('getIdentifier')->willReturn($user);
        $request->setUser($userEntity);
        $scopeEntities = [];
        foreach ($scopes as $scope) {
            $entity = $this->createMock(ScopeEntityInterface::class);
            $entity->method('getIdentifier')->willReturn($scope);
            $scopeEntities[] = $entity;
        }
        $request->setScopes($scopeEntities);
        $request->setRedirectUri($redirect);

        return $request;
    }

    public function testApprovalBoundToUserClientScopeRedirect(): void
    {
        $store = new OAuthSessionAuthRequestStore();
        $approved = $this->authRequest('user-1', 'client-1', ['openid', 'profile'], 'https://rhorho.net/auth/amtgard');
        $store->store($approved);
        $store->markApprovedForRequest($approved, 'user-1');
        $this->assertTrue($store->isApprovedForRequest($approved, 'user-1'));

        // Same flow, scope order differs: still the same consent.
        $this->assertTrue($store->isApprovedForRequest(
            $this->authRequest('user-1', 'client-1', ['profile', 'openid'], 'https://rhorho.net/auth/amtgard'),
            'user-1',
        ));
        // Any binding change is a different consent (blocker 1).
        foreach ([
            ['user-2', $this->authRequest('user-2', 'client-1', ['openid', 'profile'], 'https://rhorho.net/auth/amtgard')],
            ['user-1', $this->authRequest('user-1', 'client-2', ['openid', 'profile'], 'https://rhorho.net/auth/amtgard')],
            ['user-1', $this->authRequest('user-1', 'client-1', ['openid', 'profile', 'email'], 'https://rhorho.net/auth/amtgard')],
            ['user-1', $this->authRequest('user-1', 'client-1', ['openid', 'profile'], 'https://evil.example.org/cb')],
        ] as [$otherUser, $other]) {
            $this->assertFalse($store->isApprovedForRequest($other, $otherUser));
        }

        // Superseding the stored flow with a different client
        // clears the earlier approval entirely.
        $store->store($this->authRequest('user-1', 'client-2', ['openid'], 'https://example.org/cb'));
        $this->assertFalse($store->isApproved());
        $this->assertFalse($store->isApprovedForRequest($approved, 'user-1'));
    }

    public function testCompletedTombstoneBoundToSessionUser(): void
    {
        $_SESSION['user_id'] = 'user-1';
        $store = new OAuthSessionAuthRequestStore();
        $store->markCompleted('client-1', null, 'user-2');
        $this->assertFalse($store->completedForSessionUser());
        $store->markCompleted('client-1', null, 'user-1');
        $this->assertTrue($store->completedForSessionUser());
    }
}
