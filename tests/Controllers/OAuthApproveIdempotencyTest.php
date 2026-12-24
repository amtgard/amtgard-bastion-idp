<?php

declare(strict_types=1);

namespace Amtgard\IdP\Tests\Controllers;

use Amtgard\IdP\Controllers\Server\OAuth\OAuthApproveAction;
use Amtgard\IdP\Controllers\Server\OAuth\OAuthAuthorizeAction;
use Amtgard\IdP\Controllers\Server\OAuth\OAuthFlowErrorRenderer;
use Amtgard\IdP\Controllers\Server\OAuth\OAuthSessionAuthRequestStore;
use Amtgard\IdP\Models\AmtgardIdpJwt;
use Amtgard\IdP\Persistence\Client\Repositories\UserRepository;
use Amtgard\IdP\Persistence\Server\Entities\OAuth\OAuthClient;
use Amtgard\IdP\Persistence\Server\Entities\Repository\Client;
use Amtgard\IdP\Persistence\Server\Repositories\ClientRepository;
use Amtgard\IdP\Persistence\Server\Repositories\RedisCacheRepository;
use Amtgard\IdP\Persistence\Server\Repositories\UserClientAuthorizationRepository;
use Amtgard\IdP\Services\Username\UsernameRegistry;
use Amtgard\IdP\Tests\Support\CapturedIdpLogging;
use League\OAuth2\Server\AuthorizationServer;
use League\OAuth2\Server\Entities\UserEntityInterface;
use League\OAuth2\Server\Exception\OAuthServerException;
use League\OAuth2\Server\RequestTypes\AuthorizationRequest;
use Monolog\Level;
use Monolog\LogRecord;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Slim\Psr7\Factory\ResponseFactory;
use Slim\Psr7\Factory\ServerRequestFactory;
use Twig\Environment as TwigEnvironment;

/**
 * Identity registry M3 (design §6): approve double-submit / replay
 * idempotency. Every decision branch logs and is asserted here.
 */
final class OAuthApproveIdempotencyTest extends TestCase
{
    private OAuthSessionAuthRequestStore $store;
    private AuthorizationServer $authorizationServer;
    private ClientRepository $clientRepository;
    private UserRepository $userRepository;
    private UserClientAuthorizationRepository $userClientAuthorizationRepository;
    private CapturedIdpLogging $capture;
    private OAuthAuthorizeAction $authorizeAction;
    private OAuthApproveAction $approveAction;

    protected function setUp(): void
    {
        @session_start();
        $_SESSION = ['user_id' => 'user-uuid-1'];

        $this->store = new OAuthSessionAuthRequestStore();
        $this->authorizationServer = $this->createMock(AuthorizationServer::class);
        $this->clientRepository = $this->createMock(ClientRepository::class);
        $this->userRepository = $this->createMock(UserRepository::class);
        $this->userClientAuthorizationRepository = $this->createMock(UserClientAuthorizationRepository::class);
        $this->capture = CapturedIdpLogging::create();

        $user = $this->createMock(UserEntityInterface::class);
        $user->method('getIdentifier')->willReturn('user-uuid-1');
        $this->userRepository->method('getUserEntityById')->willReturn($user);

        $errorRenderer = OAuthFlowErrorRenderer::builder()
            ->idpLogging($this->capture->idpLogging)
            ->view($this->createStub(TwigEnvironment::class))
            ->build();

        $this->authorizeAction = OAuthAuthorizeAction::builder()
            ->authorizationServer($this->authorizationServer)
            ->clientRepository($this->clientRepository)
            ->userRepository($this->userRepository)
            ->userClientAuthorizationRepository($this->userClientAuthorizationRepository)
            ->authRequestStore($this->store)
            ->errorRenderer($errorRenderer)
            ->idpLogging($this->capture->idpLogging)
            ->amtgardIdpJwt($this->createStub(AmtgardIdpJwt::class))
            ->redisCacheRepository($this->createStub(RedisCacheRepository::class))
            ->usernameRegistry($this->createStub(UsernameRegistry::class))
            ->build();

        $this->approveAction = OAuthApproveAction::builder()
            ->clientRepository($this->clientRepository)
            ->userClientAuthorizationRepository($this->userClientAuthorizationRepository)
            ->authRequestStore($this->store)
            ->errorRenderer($errorRenderer)
            ->view($this->createStub(TwigEnvironment::class))
            ->idpLogging($this->capture->idpLogging)
            ->build();
    }

    public function testDuplicateAuthorizeResumeAfterCompletionRedirectsToProfileNotice(): void
    {
        $this->store->markCompleted('client-1');
        $this->authorizationServer->expects($this->never())->method('validateAuthorizationRequest');
        $this->authorizationServer->expects($this->never())->method('completeAuthorizationRequest');

        $result = $this->authorize([]);

        $this->assertSame(302, $result->getStatusCode());
        $this->assertSame('/resources/profile?success=already_approved', $result->getHeaderLine('Location'));
        $record = $this->assertLogged('oauth authorize duplicate replay', Level::Info);
        $this->assertSame('already_approved', $record->context['outcome'] ?? null);
        $this->assertSame('client-1', $record->context['client_id'] ?? null);
    }

    public function testAuthorizeWithOauthParamsAfterCompletionIsANewFlow(): void
    {
        $this->store->markCompleted('client-1');
        $this->authorizationServer->expects($this->once())
            ->method('validateAuthorizationRequest')
            ->willReturn($this->authRequest());
        $this->clientRecord();

        $result = $this->authorize(['client_id' => 'client-1', 'response_type' => 'code']);

        // New flow: stored request, consent check sends it to approve.
        $this->assertSame(301, $result->getStatusCode());
        $this->assertSame('/oauth/approve', $result->getHeaderLine('Location'));
        $this->assertTrue($this->store->hasAuthRequest());
        // Storing the new flow cleared the old tombstone.
        $this->assertFalse($this->store->completedRecently());
    }

    public function testAuthorizeBareResumeAfterTombstoneExpiryStillValidates(): void
    {
        $this->store->markCompleted('client-1', time() - OAuthSessionAuthRequestStore::COMPLETED_WINDOW_SECONDS - 1);
        $this->authorizationServer->expects($this->once())
            ->method('validateAuthorizationRequest')
            ->willThrowException(OAuthServerException::invalidRequest('client_id'));

        $result = $this->authorize([]);

        $this->assertSame(400, $result->getStatusCode());
    }

    public function testFinalizeMarksTombstoneAndDuplicateResumeMintsNoSecondCode(): void
    {
        $request = $this->authRequest();
        $this->store->store($request);
        $this->store->markApprovedForRequest($request, 'user-uuid-1');
        $this->clientRecord();
        $this->authorizationServer->expects($this->once())
            ->method('completeAuthorizationRequest')
            ->willReturn((new ResponseFactory())->createResponse(302)
                ->withHeader('Location', 'http://test-redirect?code=only-code&state=test-state'));
        $this->authorizationServer->expects($this->never())->method('validateAuthorizationRequest');

        $final = $this->authorize([]);
        $this->assertSame('http://test-redirect?code=only-code&state=test-state', $final->getHeaderLine('Location'));
        $this->assertFalse($this->store->hasAuthRequest());
        $this->assertTrue($this->store->completedRecently());
        $this->assertSame('client-1', $this->store->completedClientId());

        $duplicate = $this->authorize([]);
        $this->assertSame(302, $duplicate->getStatusCode());
        $this->assertSame('/resources/profile?success=already_approved', $duplicate->getHeaderLine('Location'));
        $this->assertStringNotContainsString('code=', $duplicate->getHeaderLine('Location'));
    }

    public function testDoubleAllowBeforeFinalizeIsIdempotent(): void
    {
        $this->store->store($this->authRequest());
        $this->clientRecord();
        $this->userClientAuthorizationRepository->expects($this->exactly(2))
            ->method('authorize')
            ->with('user-uuid-1', 456);

        $first = $this->approvePost('allow', '/oauth/authorize');
        $second = $this->approvePost('allow', '/oauth/authorize');

        $this->assertSame(302, $first->getStatusCode());
        $this->assertSame('/oauth/authorize', $first->getHeaderLine('Location'));
        $this->assertSame(302, $second->getStatusCode());
        $this->assertSame('/oauth/authorize', $second->getHeaderLine('Location'));
        $this->assertTrue($this->store->isApproved());
        $this->assertTrue($this->store->hasAuthRequest());

        $replays = array_values(array_filter(
            $this->capture->handler('oauth')->getRecords(),
            fn (LogRecord $record): bool => $record->message === 'oauth approve allowed'
        ));
        $this->assertCount(2, $replays);
        $this->assertFalse($replays[0]->context['replay'] ?? null);
        $this->assertTrue($replays[1]->context['replay'] ?? null);
    }

    public function testAllowReplayAfterCompletionRedirectsToSanitizedCallback(): void
    {
        $this->store->markCompleted('client-1');
        $_SESSION['approved'] = true;
        $this->userClientAuthorizationRepository->expects($this->never())->method('authorize');

        $result = $this->approvePost('allow', '/oauth/authorize');

        $this->assertSame(302, $result->getStatusCode());
        $this->assertSame('/oauth/authorize', $result->getHeaderLine('Location'));
        // Approval flag consumed (cannot leak into a later flow);
        // tombstone preserved for the duplicate authorize resume.
        $this->assertFalse($this->store->isApproved());
        $this->assertTrue($this->store->completedRecently());
        $record = $this->assertLogged('oauth approve allow replay', Level::Info);
        $this->assertSame('already_approved', $record->context['outcome'] ?? null);
        $this->assertSame('client-1', $record->context['client_id'] ?? null);
    }

    public function testAllowReplayWithOnlyApprovedFlagRedirectsAndConsumesFlag(): void
    {
        $_SESSION['approved'] = true;
        $this->userClientAuthorizationRepository->expects($this->never())->method('authorize');

        $result = $this->approvePost('allow', 'https://evil.example/callback');

        $this->assertSame(302, $result->getStatusCode());
        // Request-supplied callback is ignored (blocker 1): the
        // fixed internal callback is used, never evil.example.
        $this->assertSame('/oauth/authorize', $result->getHeaderLine('Location'));
        $this->assertFalse($this->store->isApproved());
        $this->assertLogged('oauth approve allow replay', Level::Info);
    }

    public function testAllowWithNoFlowNeverSetsApprovedFlag(): void
    {
        $this->userClientAuthorizationRepository->expects($this->never())->method('authorize');

        $result = $this->approvePost('allow', '/oauth/authorize');

        $this->assertSame(302, $result->getStatusCode());
        $this->assertSame('/oauth/authorize', $result->getHeaderLine('Location'));
        $this->assertFalse($this->store->isApproved());
        $record = $this->assertLogged('oauth approve allow incomplete', Level::Warning);
        $this->assertSame('no_auth_request', $record->context['outcome'] ?? null);
    }

    public function testDenyAfterCompletionIsNoopAndPreservesTombstone(): void
    {
        $this->store->markCompleted('client-1');
        $_SESSION['approved'] = true;

        $result = $this->approvePost('deny', '/oauth/authorize');

        $this->assertSame(302, $result->getStatusCode());
        $this->assertSame('/resources/profile?success=already_approved', $result->getHeaderLine('Location'));
        $this->assertTrue($this->store->completedRecently());
        $this->assertFalse($this->store->isApproved());
        $record = $this->assertLogged('oauth approve deny after complete', Level::Info);
        $this->assertSame('noop_already_approved', $record->context['outcome'] ?? null);
    }

    public function testDenyInLiveFlowClearsStateAndRedirectsHome(): void
    {
        $request = $this->authRequest();
        $this->store->store($request);
        $this->store->markApprovedForRequest($request, 'user-uuid-1');

        $result = $this->approvePost('deny', '/oauth/authorize');

        $this->assertSame(302, $result->getStatusCode());
        $this->assertSame('/', $result->getHeaderLine('Location'));
        $this->assertFalse($this->store->hasAuthRequest());
        $this->assertFalse($this->store->isApproved());
        $this->assertLogged('oauth approve denied', Level::Notice);
    }

    public function testApproveFormGetReplayAfterCompletionRedirectsToProfileNotice(): void
    {
        $this->store->markCompleted('client-1');
        $this->clientRepository->expects($this->never())->method('getClientEntity');

        $request = (new ServerRequestFactory())->createServerRequest('GET', '/oauth/approve')
            ->withQueryParams(['client_id' => 'client-1', 'callback' => '/oauth/authorize']);
        $result = $this->approveAction->handle($request, (new ResponseFactory())->createResponse());

        $this->assertSame(302, $result->getStatusCode());
        $this->assertSame('/resources/profile?success=already_approved', $result->getHeaderLine('Location'));
        $record = $this->assertLogged('oauth approve form replay', Level::Info);
        $this->assertSame('already_approved', $record->context['outcome'] ?? null);
    }

    private function authRequest(): AuthorizationRequest
    {
        $authRequest = new AuthorizationRequest();
        $authRequest->setClient(OAuthClient::builder()->identifier('client-1')->build());
        $authUser = $this->createMock(UserEntityInterface::class);
        $authUser->method('getIdentifier')->willReturn('user-uuid-1');
        $authRequest->setUser($authUser);
        $authRequest->setScopes([]);
        $authRequest->setState('test-state');
        $authRequest->setRedirectUri('http://test-redirect');
        $authRequest->setCodeChallenge('test-challenge');
        $authRequest->setCodeChallengeMethod('S256');

        return $authRequest;
    }

    private function clientRecord(): void
    {
        $record = new class extends Client {
            public function getId(): int
            {
                return 456;
            }

            public function getRequiresUsernameClaim(): bool
            {
                return false;
            }
        };

        $this->clientRepository->method('fetchBy')
            ->with('identifier', 'client-1')
            ->willReturn($record);
    }

    /** @param array<string, string> $query */
    private function authorize(array $query): ResponseInterface
    {
        $request = (new ServerRequestFactory())->createServerRequest('GET', '/oauth/authorize')
            ->withQueryParams($query);

        return $this->authorizeAction->handle($request, (new ResponseFactory())->createResponse());
    }

    private function approvePost(string $action, string $callback): ResponseInterface
    {
        $request = (new ServerRequestFactory())->createServerRequest('POST', '/oauth/approve')
            ->withParsedBody(['action' => $action, 'callback' => $callback]);

        return $this->approveAction->handle($request, (new ResponseFactory())->createResponse());
    }

    private function assertLogged(string $message, Level $level): LogRecord
    {
        foreach ($this->capture->handler('oauth')->getRecords() as $record) {
            if ($record->message === $message) {
                $this->assertSame($level, $record->level, "{$message} level");

                return $record;
            }
        }
        $this->fail("No oauth log record for {$message}");
    }
}
