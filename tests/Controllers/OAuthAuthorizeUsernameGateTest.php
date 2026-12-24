<?php

declare(strict_types=1);

namespace Amtgard\IdP\Tests\Controllers;

use Amtgard\IdP\Controllers\Server\OAuth\OAuthAuthorizeAction;
use Amtgard\IdP\Controllers\Server\OAuth\OAuthFlowErrorRenderer;
use Amtgard\IdP\Controllers\Server\OAuth\OAuthSessionAuthRequestStore;
use Amtgard\IdP\Models\AmtgardIdpJwt;
use Amtgard\IdP\Persistence\Client\Repositories\UserRepository;
use Amtgard\IdP\Persistence\Server\Entities\Repository\Client;
use Amtgard\IdP\Persistence\Server\Repositories\ClientRepository;
use Amtgard\IdP\Persistence\Server\Repositories\RedisCacheRepository;
use Amtgard\IdP\Persistence\Server\Repositories\UserClientAuthorizationRepository;
use Amtgard\IdP\Services\Username\UsernameRegistry;
use Amtgard\IdP\Tests\Support\CapturedIdpLogging;
use League\OAuth2\Server\AuthorizationServer;
use League\OAuth2\Server\Entities\ClientEntityInterface;
use League\OAuth2\Server\Entities\UserEntityInterface;
use League\OAuth2\Server\RequestTypes\AuthorizationRequest;
use Monolog\Level;
use PHPUnit\Framework\TestCase;
use Slim\Psr7\Factory\ResponseFactory;
use Slim\Psr7\Factory\ServerRequestFactory;
use Twig\Environment as TwigEnvironment;

/**
 * Identity registry M2: clients.requires_username_claim gate in
 * OAuthAuthorizeAction (design §3.3). Every gate decision branch logs
 * 'oauth authorize username claim gate' with an outcome and is asserted.
 */
final class OAuthAuthorizeUsernameGateTest extends TestCase
{
    private OAuthSessionAuthRequestStore $store;
    private AuthorizationServer $authorizationServer;
    private ClientRepository $clientRepository;
    private UserRepository $userRepository;
    private UserClientAuthorizationRepository $userClientAuthorizationRepository;
    private UsernameRegistry $usernameRegistry;
    private CapturedIdpLogging $capture;
    private OAuthAuthorizeAction $action;

    protected function setUp(): void
    {
        @session_start();
        $_SESSION = ['user_id' => 'user-uuid-1'];

        $this->store = new OAuthSessionAuthRequestStore();
        $this->authorizationServer = $this->createMock(AuthorizationServer::class);
        $this->clientRepository = $this->createMock(ClientRepository::class);
        $this->userRepository = $this->createMock(UserRepository::class);
        $this->userClientAuthorizationRepository = $this->createMock(UserClientAuthorizationRepository::class);
        $this->usernameRegistry = $this->createMock(UsernameRegistry::class);
        $this->capture = CapturedIdpLogging::create();

        $user = $this->createMock(UserEntityInterface::class);
        $user->method('getIdentifier')->willReturn('user-uuid-1');
        $this->userRepository->method('getUserEntityById')->willReturn($user);

        $this->action = OAuthAuthorizeAction::builder()
            ->authorizationServer($this->authorizationServer)
            ->clientRepository($this->clientRepository)
            ->userRepository($this->userRepository)
            ->userClientAuthorizationRepository($this->userClientAuthorizationRepository)
            ->authRequestStore($this->store)
            ->errorRenderer(OAuthFlowErrorRenderer::builder()
                ->idpLogging($this->capture->idpLogging)
                ->view($this->createStub(TwigEnvironment::class))
                ->build())
            ->idpLogging($this->capture->idpLogging)
            ->amtgardIdpJwt($this->createStub(AmtgardIdpJwt::class))
            ->redisCacheRepository($this->createStub(RedisCacheRepository::class))
            ->usernameRegistry($this->usernameRegistry)
            ->build();
    }

    public function testGatedClientRedirectsUnclaimedUserToClaimPagePreservingRequest(): void
    {
        $this->expectValidatedRequest();
        $this->clientRecordRequiresClaim(true);
        $this->usernameRegistry->expects($this->once())
            ->method('claimedUsernameFor')
            ->with('user-uuid-1')
            ->willReturn(null);
        $this->authorizationServer->expects($this->never())->method('completeAuthorizationRequest');

        $result = $this->handle([]);

        $this->assertSame(302, $result->getStatusCode());
        $this->assertSame(
            '/resources/profile/username?return=' . urlencode('/oauth/authorize'),
            $result->getHeaderLine('Location'),
        );
        // The serialized auth request survives so claiming resumes the flow.
        $this->assertTrue($this->store->hasAuthRequest());
        $this->assertGateLogged('redirect_claim', Level::Info);
    }

    public function testClaimResumesAuthorizeToApproveThenFinalizeWithCode(): void
    {
        $this->expectValidatedRequest();
        $this->clientRecordRequiresClaim(true);
        $claimed = null;
        $this->usernameRegistry->method('claimedUsernameFor')
            ->willReturnCallback(function () use (&$claimed): ?string {
                return $claimed;
            });
        $this->userClientAuthorizationRepository->method('hasAuthorization')->willReturn(false);
        $this->authorizationServer->expects($this->once())
            ->method('completeAuthorizationRequest')
            ->willReturn((new ResponseFactory())->createResponse(302)
                ->withHeader('Location', 'http://test-redirect?code=auth-code&state=test-state'));

        $gated = $this->handle([]);
        $this->assertSame(302, $gated->getStatusCode());
        $this->assertStringStartsWith('/resources/profile/username', $gated->getHeaderLine('Location'));

        // User claims on the claim page, which returns to /oauth/authorize
        // with no OAuth params; the stored request resumes.
        $claimed = 'ada-lovelace';
        $resumed = $this->handle([]);
        $this->assertSame(301, $resumed->getStatusCode());
        $this->assertStringStartsWith('/oauth/approve', $resumed->getHeaderLine('Location'));
        $this->assertGateLogged('claimed', Level::Debug);

        // Approve POST marks bound approval and returns to /oauth/authorize.
        $_SESSION['approved_binding'] = [
            'user_id' => 'user-uuid-1', 'client_id' => 'gated-client',
            'scopes' => [], 'redirect_uri' => 'http://test-redirect',
        ];
        $final = $this->handle([]);
        $this->assertSame(302, $final->getStatusCode());
        $this->assertSame(
            'http://test-redirect?code=auth-code&state=test-state',
            $final->getHeaderLine('Location'),
        );
        $this->assertFalse($this->store->hasAuthRequest());
    }

    public function testGatedClientPassesClaimedUserToFinalizeWhenApproved(): void
    {
        $_SESSION['approved_binding'] = [
            'user_id' => 'user-uuid-1', 'client_id' => 'gated-client',
            'scopes' => [], 'redirect_uri' => 'http://test-redirect',
        ];
        $this->expectValidatedRequest();
        $this->clientRecordRequiresClaim(true);
        $this->usernameRegistry->method('claimedUsernameFor')->willReturn('ada-lovelace');
        $this->authorizationServer->expects($this->once())
            ->method('completeAuthorizationRequest')
            ->willReturn((new ResponseFactory())->createResponse(200));

        $result = $this->handle([]);

        $this->assertSame(200, $result->getStatusCode());
        $this->assertGateLogged('claimed', Level::Debug);
    }

    public function testUnflaggedClientUnaffectedForUnclaimedUser(): void
    {
        $this->expectValidatedRequest();
        $this->clientRecordRequiresClaim(false);
        $this->usernameRegistry->expects($this->never())->method('claimedUsernameFor');
        $this->userClientAuthorizationRepository->method('hasAuthorization')->willReturn(false);

        $result = $this->handle([]);

        $this->assertSame(301, $result->getStatusCode());
        $this->assertStringStartsWith('/oauth/approve', $result->getHeaderLine('Location'));
        $this->assertGateLogged('not_required', Level::Debug);
    }

    public function testPromptNoneGatedUnclaimedRedirectsInteractionRequired(): void
    {
        $this->expectValidatedRequest();
        $this->clientRecordRequiresClaim(true);
        $this->usernameRegistry->method('claimedUsernameFor')->willReturn(null);
        $this->authorizationServer->expects($this->never())->method('completeAuthorizationRequest');

        $result = $this->handle(['prompt' => 'none']);

        $this->assertSame(302, $result->getStatusCode());
        $this->assertSame(
            'http://test-redirect?error=interaction_required&state=test-state',
            $result->getHeaderLine('Location'),
        );
        $this->assertStringNotContainsString('/resources/profile/username', $result->getHeaderLine('Location'));
        $this->assertFalse($this->store->hasAuthRequest());
        $this->assertFalse($this->store->hasPrompt());
        $this->assertGateLogged('interaction_required', Level::Info);
    }

    public function testPromptNoneGatePrecedesConsentAndApproval(): void
    {
        // Even with approval already recorded, an unclaimed user on a gated
        // client must not get a code under prompt=none.
        $_SESSION['approved'] = true;
        $this->expectValidatedRequest();
        $this->clientRecordRequiresClaim(true);
        $this->usernameRegistry->method('claimedUsernameFor')->willReturn(null);
        $this->authorizationServer->expects($this->never())->method('completeAuthorizationRequest');

        $result = $this->handle(['prompt' => 'none']);

        $this->assertSame(
            'http://test-redirect?error=interaction_required&state=test-state',
            $result->getHeaderLine('Location'),
        );
        $this->assertGateLogged('interaction_required', Level::Info);
    }

    public function testPromptNoneGatedClaimedWithConsentFinalizes(): void
    {
        $this->expectValidatedRequest();
        $this->clientRecordRequiresClaim(true);
        $this->usernameRegistry->method('claimedUsernameFor')->willReturn('ada-lovelace');
        $this->userClientAuthorizationRepository->method('hasAuthorization')->willReturn(true);
        $this->authorizationServer->expects($this->once())
            ->method('completeAuthorizationRequest')
            ->willReturn((new ResponseFactory())->createResponse(200));

        $result = $this->handle(['prompt' => 'none']);

        $this->assertSame(200, $result->getStatusCode());
        $this->assertGateLogged('claimed', Level::Debug);
    }

    public function testMissingClientRecordFallsThroughToConsentWithWarning(): void
    {
        $this->expectValidatedRequest();
        $this->clientRepository->method('fetchBy')->willReturn(null);
        $this->usernameRegistry->expects($this->never())->method('claimedUsernameFor');

        $result = $this->handle([]);

        $this->assertSame(301, $result->getStatusCode());
        $this->assertStringStartsWith('/oauth/approve', $result->getHeaderLine('Location'));
        $this->assertGateLogged('client_record_missing', Level::Warning);
    }

    private function expectValidatedRequest(): void
    {
        $client = $this->createMock(ClientEntityInterface::class);
        $client->method('getIdentifier')->willReturn('gated-client');

        $authRequest = new AuthorizationRequest();
        $authRequest->setClient($client);
        $authRequest->setScopes([]);
        $authRequest->setState('test-state');
        $authRequest->setRedirectUri('http://test-redirect');
        $authRequest->setCodeChallenge('test-challenge');
        $authRequest->setCodeChallengeMethod('S256');

        $this->authorizationServer->method('validateAuthorizationRequest')->willReturn($authRequest);
    }

    private function clientRecordRequiresClaim(bool $requires): void
    {
        $record = new class ($requires) extends Client {
            public function __construct(private readonly bool $requires)
            {
            }

            public function getId(): int
            {
                return 456;
            }

            public function getRequiresUsernameClaim(): bool
            {
                return $this->requires;
            }
        };

        $this->clientRepository->method('fetchBy')
            ->with('identifier', 'gated-client')
            ->willReturn($record);
    }

    /** @param array<string, string> $query */
    private function handle(array $query): \Psr\Http\Message\ResponseInterface
    {
        $request = (new ServerRequestFactory())->createServerRequest('GET', '/oauth/authorize')
            ->withQueryParams($query);

        return $this->action->handle($request, (new ResponseFactory())->createResponse());
    }

    private function assertGateLogged(string $outcome, Level $level): void
    {
        foreach ($this->capture->handler('oauth')->getRecords() as $record) {
            if ($record->message === 'oauth authorize username claim gate'
                && ($record->context['outcome'] ?? null) === $outcome) {
                $this->assertSame($level, $record->level, "gate outcome {$outcome} level");
                $this->assertSame('gated-client', $record->context['client_id'] ?? null);

                return;
            }
        }
        $this->fail("No gate decision log for outcome {$outcome}");
    }
}
