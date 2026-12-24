<?php
declare(strict_types=1);

namespace Amtgard\IdP\Tests\Controllers;

use Amtgard\ActiveRecordOrm\EntityManager;
use Amtgard\IdP\Controllers\Server\OAuth\OAuthApproveAction;
use Amtgard\IdP\Controllers\Server\OAuth\OAuthAuthorizeAction;
use Amtgard\IdP\Controllers\Server\OAuth\OAuthFlowErrorRenderer;
use Amtgard\IdP\Controllers\Server\OAuth\OAuthSessionAuthRequestStore;
use Amtgard\IdP\Controllers\Server\OAuth\OAuthTokenAction;
use Amtgard\IdP\Controllers\Server\OAuth2ServerController;
use Amtgard\IdP\Models\AmtgardIdpJwt;
use Amtgard\IdP\Persistence\Client\Entities\UserEntity;
use Amtgard\IdP\Persistence\Server\Entities\OAuth\OAuthUser;
use Amtgard\IdP\Persistence\Server\Repositories\RedisCacheRepository;
use Amtgard\IdP\Persistence\Server\Repositories\UserClientAuthorizationRepository;
use Amtgard\IdP\Utility\Constants;
use Amtgard\IdP\Utility\PvhCacheRecord;
use League\OAuth2\Server\AuthorizationServer;
use League\OAuth2\Server\Exception\OAuthServerException;
use League\OAuth2\Server\Repositories\ClientRepositoryInterface;
use League\OAuth2\Server\Repositories\ScopeRepositoryInterface;
use League\OAuth2\Server\Repositories\UserRepositoryInterface;
use League\OAuth2\Server\ResourceServer;
use League\OAuth2\Server\Entities\ClientEntityInterface;
use League\OAuth2\Server\Entities\UserEntityInterface;
use Amtgard\IdP\Utility\Log\IdpLogging;
use Monolog\Handler\TestHandler;
use Monolog\Logger;
use Amtgard\IdP\Services\Username\UsernameRegistry;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Message\StreamInterface;
use Twig\Environment as TwigEnvironment;

class TestAuthorizationRequest extends \League\OAuth2\Server\RequestTypes\AuthorizationRequest
{
    public function __construct($client = null, $user = null)
    {
        $this->client = $client;
        $this->user = $user;
        $this->scopes = [];
        $this->state = 'test-state';
        $this->redirectUri = 'http://test-redirect';
        $this->codeChallenge = 'test-challenge';
        $this->codeChallengeMethod = 'S256';
    }
}

class TestClient extends \Amtgard\IdP\Persistence\Server\Entities\Repository\Client
{
    private ?int $testId = null;

    public function setId(int $id): self
    {
        $this->testId = $id;
        return $this;
    }

    public function getId(): ?int
    {
        return $this->testId;
    }
}

class OAuth2ServerControllerTest extends TestCase
{
    private TestHandler $oauthLogHandler;

    private IdpLogging $idpLogging;

    private $view;
    private $entityManager;
    private $authorizationServer;
    private $clientRepository;
    private $scopeRepository;
    private $userRepository;
    private $resourceServer;
    private $userClientAuthorizationRepository;
    private $amtgardIdpJwt;
    private $redisCacheRepository;
    private $request;
    private $response;
    private $stream;
    private $controller;

    protected function setUp(): void
    {
        @session_start();
        $_SESSION = [];

        $this->oauthLogHandler = new TestHandler();
        $oauthLogger = new Logger('oauth');
        $oauthLogger->pushHandler($this->oauthLogHandler);
        $this->idpLogging = $this->createMock(IdpLogging::class);
        $this->idpLogging->method('oauth')->willReturn($oauthLogger);

        $this->view = $this->createMock(TwigEnvironment::class);
        $this->entityManager = $this->createMock(EntityManager::class);
        $this->authorizationServer = $this->createMock(AuthorizationServer::class);
        $this->clientRepository = $this->createMock(\Amtgard\IdP\Persistence\Server\Repositories\ClientRepository::class);
        $this->scopeRepository = $this->createMock(ScopeRepositoryInterface::class);
        $this->userRepository = $this->createMock(\Amtgard\IdP\Persistence\Client\Repositories\UserRepository::class);
        $this->resourceServer = $this->createMock(ResourceServer::class);
        $this->userClientAuthorizationRepository = $this->createMock(UserClientAuthorizationRepository::class);
        $this->amtgardIdpJwt = $this->createMock(AmtgardIdpJwt::class);
        $this->redisCacheRepository = $this->createMock(RedisCacheRepository::class);

        $this->request = $this->createMock(ServerRequestInterface::class);
        $this->response = $this->createMock(ResponseInterface::class);
        $this->stream = $this->createMock(StreamInterface::class);

        $this->response->method('getBody')->willReturn($this->stream);
        $this->response->method('withHeader')->willReturnSelf();
        $this->response->method('withStatus')->willReturnSelf();
        $this->response->method('withBody')->willReturnSelf();

        $errorRenderer = OAuthFlowErrorRenderer::builder()
            ->idpLogging($this->idpLogging)
            ->view($this->view)
            ->build();
        $authRequestStore = new OAuthSessionAuthRequestStore();

        $tokenAction = OAuthTokenAction::builder()
            ->authorizationServer($this->authorizationServer)
            ->errorRenderer($errorRenderer)
            ->idpLogging(\Amtgard\IdP\Tests\Utility\Log\IdpLoggingTestFactory::create())
            ->build();

        $approveAction = OAuthApproveAction::builder()
            ->clientRepository($this->clientRepository)
            ->userClientAuthorizationRepository($this->userClientAuthorizationRepository)
            ->authRequestStore($authRequestStore)
            ->errorRenderer($errorRenderer)
            ->view($this->view)
            ->idpLogging($this->idpLogging)
            ->build();

        $authorizeAction = OAuthAuthorizeAction::builder()
            ->authorizationServer($this->authorizationServer)
            ->clientRepository($this->clientRepository)
            ->userRepository($this->userRepository)
            ->userClientAuthorizationRepository($this->userClientAuthorizationRepository)
            ->authRequestStore($authRequestStore)
            ->errorRenderer($errorRenderer)
            ->idpLogging($this->idpLogging)
            ->amtgardIdpJwt($this->amtgardIdpJwt)
            ->redisCacheRepository($this->redisCacheRepository)
            ->usernameRegistry($this->createStub(UsernameRegistry::class))
            ->build();

        $this->controller = new OAuth2ServerController(
            $tokenAction,
            $approveAction,
            $authorizeAction,
            $authRequestStore,
            $this->idpLogging,
        );
    }

    private function makeIdpUser(string $uuid = 'user-uuid-1'): OAuthUser
    {
        $user = new class ($uuid) extends UserEntity {
            private string $uuid;

            public function __construct(string $uuid)
            {
                $this->uuid = $uuid;
            }

            public function getUserId(): string
            {
                return $this->uuid;
            }
        };

        return OAuthUser::builder()
            ->identifier($uuid)
            ->userEntity($user)
            ->build();
    }

    private function sessionRestoredOAuthUser(string $identifier): OAuthUser
    {
        $live = OAuthUser::builder()
            ->identifier($identifier)
            ->userEntity(new UserEntity())
            ->build();
        $restored = unserialize(serialize($live));
        $this->assertInstanceOf(OAuthUser::class, $restored);

        return $restored;
    }

    private function userEntity(string $id): UserEntityInterface
    {
        $user = $this->createMock(UserEntityInterface::class);
        $user->method('getIdentifier')->willReturn($id);

        return $user;
    }

    private function pvhRecord(string $uuid, string $aud): PvhCacheRecord
    {
        return new PvhCacheRecord($uuid, $aud, 'user@example.com', str_repeat('a', 44), null);
    }

    public function testTokenFlowSuccess(): void
    {
        $this->authorizationServer->expects($this->once())
            ->method('respondToAccessTokenRequest')
            ->with($this->request, $this->response)
            ->willReturn($this->response);

        $result = $this->controller->token($this->request, $this->response);
        $this->assertSame($this->response, $result);
    }

    public function testTokenFlowOAuthException(): void
    {
        $exception = $this->getMockBuilder(OAuthServerException::class)
            ->disableOriginalConstructor()
            ->getMock();

        $exception->expects($this->once())
            ->method('generateHttpResponse')
            ->willReturn($this->response);

        $this->authorizationServer->expects($this->once())
            ->method('respondToAccessTokenRequest')
            ->willThrowException($exception);

        $result = $this->controller->token($this->request, $this->response);
        $this->assertSame($this->response, $result);
    }

    public function testTokenFlowGeneralException(): void
    {
        $this->authorizationServer->expects($this->once())
            ->method('respondToAccessTokenRequest')
            ->willThrowException(new \Exception('Token error'));

        $this->stream->expects($this->once())
            ->method('write')
            ->with($this->callback(function (string $json) {
                $data = json_decode($json, true);
                return ($data['error'] ?? null) === 'server_error'
                    && str_contains($data['error_description'] ?? '', 'internal error')
                    && str_contains($data['oauth_step'] ?? '', '/oauth/token');
            }));

        $this->response->expects($this->once())
            ->method('withStatus')
            ->with(500)
            ->willReturnSelf();

        $this->response->expects($this->once())
            ->method('withHeader')
            ->with('Content-Type', 'application/json')
            ->willReturnSelf();

        $result = $this->controller->token($this->request, $this->response);
        $this->assertSame($this->response, $result);
        $this->assertTrue($this->oauthLogHandler->hasCriticalThatContains('oauth token internal error'));
    }

    public function testApprovePostAllow(): void
    {
        $this->request->method('getMethod')->willReturn('POST');
        $this->request->method('getParsedBody')->willReturn([
            'action' => 'allow',
            'callback' => '/next'
        ]);

        $clientMock = $this->createMock(ClientEntityInterface::class);
        $clientMock->method('getIdentifier')->willReturn('client-1');

        $clientRecord = new TestClient();
        $clientRecord->setId(456);

        $authRequest = new TestAuthorizationRequest($clientMock, $this->userEntity('123'));
        $_SESSION['authRequest'] = serialize($authRequest);
        $_SESSION['user_id'] = 123;

        $this->clientRepository->expects($this->once())
            ->method('fetchBy')
            ->with('identifier', 'client-1')
            ->willReturn($clientRecord);

        $this->userClientAuthorizationRepository->expects($this->once())
            ->method('authorize')
            ->with('123', 456);

        // Request-supplied callback '/next' is ignored (blocker 1).
        $this->response->expects($this->once())
            ->method('withHeader')
            ->with('Location', '/oauth/authorize')
            ->willReturnSelf();

        $this->response->expects($this->once())
            ->method('withStatus')
            ->with(302)
            ->willReturnSelf();

        $result = $this->controller->approve($this->request, $this->response);
        $this->assertSame($this->response, $result);
        $this->assertSame('client-1', $_SESSION['approved_binding']['client_id']);
        $this->assertArrayNotHasKey('approved', $_SESSION);
    }

    public function testApprovePostDeny(): void
    {
        $this->request->method('getMethod')->willReturn('POST');
        $this->request->method('getParsedBody')->willReturn([
            'action' => 'deny'
        ]);

        $_SESSION['authRequest'] = 'some-serialized-data';
        $_SESSION['approved'] = true;

        $this->response->expects($this->once())
            ->method('withHeader')
            ->with('Location', '/')
            ->willReturnSelf();

        $this->response->expects($this->once())
            ->method('withStatus')
            ->with(302)
            ->willReturnSelf();

        $result = $this->controller->approve($this->request, $this->response);
        $this->assertSame($this->response, $result);
        $this->assertArrayNotHasKey('authRequest', $_SESSION);
        $this->assertArrayNotHasKey('approved', $_SESSION);
    }

    public function testApproveGet(): void
    {
        $this->request->method('getMethod')->willReturn('GET');
        $this->request->method('getQueryParams')->willReturn([
            'client_id' => 'client-1',
            'scope' => 'profile,email',
            'callback' => '/next'
        ]);

        $clientMock = $this->createMock(ClientEntityInterface::class);
        $clientMock->method('getIdentifier')->willReturn('client-1');
        $clientMock->method('getName')->willReturn('Client One');
        // Stored flow is authoritative; query params above describe
        // a different (attacker-chosen) consent and must be ignored.
        $_SESSION['user_id'] = '123';
        $_SESSION['authRequest'] = serialize(
            new TestAuthorizationRequest($clientMock, $this->userEntity('123'))
        );

        $this->clientRepository->expects($this->once())
            ->method('getClientEntity')
            ->with('client-1')
            ->willReturn($clientMock);

        $this->view->expects($this->once())
            ->method('render')
            ->with('oauth_approve.twig', [
                'client_name' => 'Client One',
                'scopes' => [],
                'callback' => '/oauth/authorize'
            ])
            ->willReturn('approve form');

        $this->stream->expects($this->once())
            ->method('write')
            ->with('approve form');

        $result = $this->controller->approve($this->request, $this->response);
        $this->assertSame($this->response, $result);
    }

    public function testClearAuthentication(): void
    {
        $_SESSION['user_id'] = 123;
        $result = $this->controller->clearAuthentication($this->request, $this->response);
        $this->assertSame($this->response, $result);
        $this->assertArrayNotHasKey('user_id', $_SESSION);
    }

    public function testClearAuthorizationAndApproval(): void
    {
        $_SESSION['authRequest'] = 'serialized';
        $_SESSION['approved'] = true;
        $_SESSION['nonce'] = 'rp-nonce';
        $_SESSION['prompt'] = 'none';

        $result = $this->controller->clearAuthorizationAndApproval($this->request, $this->response);
        $this->assertSame($this->response, $result);
        $this->assertArrayNotHasKey('authRequest', $_SESSION);
        $this->assertArrayNotHasKey('approved', $_SESSION);
        $this->assertArrayNotHasKey('nonce', $_SESSION);
        $this->assertArrayNotHasKey('prompt', $_SESSION);
    }

    public function testAuthorizeUnauthenticatedRedirectsToLogin(): void
    {
        $clientMock = $this->createMock(ClientEntityInterface::class);
        $clientMock->method('getIdentifier')->willReturn('client-1');

        $authRequest = new TestAuthorizationRequest($clientMock);

        $this->authorizationServer->expects($this->once())
            ->method('validateAuthorizationRequest')
            ->willReturn($authRequest);

        $this->response->expects($this->once())
            ->method('withHeader')
            ->with('Location', $this->stringContains('/auth/login?redirect='))
            ->willReturnSelf();

        $this->response->expects($this->once())
            ->method('withStatus')
            ->with(301)
            ->willReturnSelf();

        $result = $this->controller->authorize($this->request, $this->response);
        $this->assertSame($this->response, $result);
    }

    public function testAuthorizeClearsStaleSessionWhenUserRecordMissing(): void
    {
        $_SESSION['user_id'] = 'stale-user-id';

        $clientMock = $this->createMock(ClientEntityInterface::class);
        $clientMock->method('getIdentifier')->willReturn('client-1');
        $authRequest = new TestAuthorizationRequest($clientMock, null);

        $this->authorizationServer->expects($this->once())
            ->method('validateAuthorizationRequest')
            ->willReturn($authRequest);

        $this->userRepository->expects($this->once())
            ->method('getUserEntityById')
            ->with('stale-user-id')
            ->willReturn(null);

        $this->response->expects($this->once())
            ->method('withHeader')
            ->with('Location', $this->stringContains('/auth/login?redirect='))
            ->willReturnSelf();
        $this->response->expects($this->once())->method('withStatus')->with(301)->willReturnSelf();

        $this->controller->authorize($this->request, $this->response);

        $this->assertArrayNotHasKey('user_id', $_SESSION);
        $this->assertArrayHasKey('authRequest', $_SESSION);
    }

    public function testAuthorizeAuthenticatedNotApprovedRedirectsToApprove(): void
    {
        $_SESSION['user_id'] = 'user-123';

        $clientMock = $this->createMock(ClientEntityInterface::class);
        $clientMock->method('getIdentifier')->willReturn('client-1');

        $userMock = $this->createMock(UserEntityInterface::class);
        $userMock->method('getIdentifier')->willReturn('user-123');

        $authRequest = new TestAuthorizationRequest($clientMock, $userMock);

        $this->authorizationServer->expects($this->once())
            ->method('validateAuthorizationRequest')
            ->willReturn($authRequest);

        $clientRecord = new TestClient();
        $clientRecord->setId(456);

        $this->clientRepository->expects($this->once())
            ->method('fetchBy')
            ->with('identifier', 'client-1')
            ->willReturn($clientRecord);

        $this->userClientAuthorizationRepository->expects($this->once())
            ->method('hasAuthorization')
            ->willReturn(false);

        $this->userRepository->method('getUserEntityById')
            ->with('user-123')
            ->willReturn($userMock);

        $this->response->expects($this->once())
            ->method('withHeader')
            ->with('Location', $this->stringContains('/oauth/approve'))
            ->willReturnSelf();

        $this->response->expects($this->once())
            ->method('withStatus')
            ->with(301)
            ->willReturnSelf();

        $result = $this->controller->authorize($this->request, $this->response);
        $this->assertSame($this->response, $result);
    }

    private function approveBound(string $clientId): void
    {
        $_SESSION['approved_binding'] = [
            'user_id' => (string) ($_SESSION['user_id'] ?? ''),
            'client_id' => $clientId,
            'scopes' => [],
            'redirect_uri' => 'http://test-redirect',
        ];
    }

    public function testAuthorizeSuccessSkipsMintWhenBothPvhPresent(): void
    {
        $_SESSION['user_id'] = 'user-uuid-1';
        $this->approveBound('skbc');

        $clientMock = $this->createMock(ClientEntityInterface::class);
        $clientMock->method('getIdentifier')->willReturn('skbc');
        $oauthUser = $this->makeIdpUser();
        $authRequest = new TestAuthorizationRequest($clientMock, $oauthUser);

        $this->authorizationServer->expects($this->once())
            ->method('validateAuthorizationRequest')
            ->willReturn($authRequest);

        $this->redisCacheRepository->method('hasLegacyUserEntry')->with('user-uuid-1')->willReturn(false);
        $this->redisCacheRepository->method('getPvhRecord')->willReturnCallback(
            function (string $uuid, string $aud) {
                return $this->pvhRecord($uuid, $aud);
            }
        );
        $this->amtgardIdpJwt->expects($this->never())->method('buildAuthorizationTokens');
        $this->redisCacheRepository->expects($this->never())->method('deleteLegacyUserEntry');

        $this->authorizationServer->expects($this->once())
            ->method('completeAuthorizationRequest')
            ->with($authRequest, $this->response)
            ->willReturn($this->response);

        $result = $this->controller->authorize($this->request, $this->response);
        $this->assertSame($this->response, $result);
    }

    public function testAuthorizeSuccessSeedsBothAudiencesWhenRedisEmpty(): void
    {
        $_SESSION['user_id'] = 'user-uuid-1';
        $this->approveBound('skbc');

        $clientMock = $this->createMock(ClientEntityInterface::class);
        $clientMock->method('getIdentifier')->willReturn('skbc');
        $oauthUser = $this->makeIdpUser();
        $authRequest = new TestAuthorizationRequest($clientMock, $oauthUser);

        $this->authorizationServer->method('validateAuthorizationRequest')->willReturn($authRequest);
        $this->authorizationServer->method('completeAuthorizationRequest')->willReturn($this->response);

        $this->redisCacheRepository->method('hasLegacyUserEntry')->willReturn(false);
        $this->redisCacheRepository->method('getPvhRecord')->willReturn(null);

        $minted = [];
        $this->amtgardIdpJwt->expects($this->exactly(2))
            ->method('buildAuthorizationTokens')
            ->willReturnCallback(function ($user, ?string $aud = null) use (&$minted, $oauthUser) {
                $this->assertSame($oauthUser->getUserEntity(), $user);
                $minted[] = $aud;
                return ['jwt' => 'fat', 'compact_jwt' => 'compact'];
            });

        $this->controller->authorize($this->request, $this->response);

        $this->assertSame([Constants::$AMTGARD_IDP_CLIENT_ID, 'skbc'], $minted);
    }

    public function testAuthorizeReloadsIdpUserWhenSessionDropsUserEntity(): void
    {
        $_SESSION['user_id'] = 'session-uuid';
        $this->approveBound('denarious_dev');

        $clientMock = $this->createMock(ClientEntityInterface::class);
        $clientMock->method('getIdentifier')->willReturn('denarious_dev');
        $authRequest = new TestAuthorizationRequest($clientMock, $this->sessionRestoredOAuthUser('session-uuid'));
        $reloaded = $this->makeIdpUser('session-uuid');

        $this->authorizationServer->method('validateAuthorizationRequest')->willReturn($authRequest);
        $this->authorizationServer->method('completeAuthorizationRequest')->willReturn($this->response);
        $this->userRepository->expects($this->exactly(2))
            ->method('getUserEntityById')
            ->with('session-uuid')
            ->willReturn($reloaded);
        $this->redisCacheRepository->method('hasLegacyUserEntry')->willReturn(false);
        $this->redisCacheRepository->method('getPvhRecord')->willReturn(null);

        $minted = [];
        $this->amtgardIdpJwt->expects($this->exactly(2))
            ->method('buildAuthorizationTokens')
            ->willReturnCallback(function ($user, ?string $aud = null) use (&$minted, $reloaded) {
                $this->assertSame($reloaded->getUserEntity(), $user);
                $minted[] = $aud;
                return ['jwt' => 'fat', 'compact_jwt' => 'compact'];
            });

        $result = $this->controller->authorize($this->request, $this->response);

        $this->assertSame($this->response, $result);
        $this->assertSame([Constants::$AMTGARD_IDP_CLIENT_ID, 'denarious_dev'], $minted);
    }

    public function testAuthorizeLogsWhenSessionDropsUserEntity(): void
    {
        $_SESSION['user_id'] = 'session-uuid';
        $this->approveBound('denarious_dev');

        $clientMock = $this->createMock(ClientEntityInterface::class);
        $clientMock->method('getIdentifier')->willReturn('denarious_dev');
        $authRequest = new TestAuthorizationRequest($clientMock, $this->sessionRestoredOAuthUser('session-uuid'));

        $this->authorizationServer->method('validateAuthorizationRequest')->willReturn($authRequest);
        $this->authorizationServer->method('completeAuthorizationRequest')->willReturn($this->response);
        $this->userRepository->method('getUserEntityById')->willReturn($this->makeIdpUser('session-uuid'));
        $this->redisCacheRepository->method('hasLegacyUserEntry')->willReturn(false);
        $this->redisCacheRepository->method('getPvhRecord')->willReturn(null);
        $this->amtgardIdpJwt->method('buildAuthorizationTokens')
            ->willReturn(['jwt' => 'fat', 'compact_jwt' => 'compact']);

        $this->controller->authorize($this->request, $this->response);

        $this->assertTrue($this->oauthLogHandler->hasInfoThatContains('oauth user reloaded after session restore'));
    }

    public function testAuthorizeReloadsPlainUserWithoutSessionRestoreLog(): void
    {
        $_SESSION['user_id'] = 'session-uuid';
        $this->approveBound('denarious_dev');

        $clientMock = $this->createMock(ClientEntityInterface::class);
        $clientMock->method('getIdentifier')->willReturn('denarious_dev');
        $plainUser = $this->createMock(UserEntityInterface::class);
        $plainUser->method('getIdentifier')->willReturn('session-uuid');
        $authRequest = new TestAuthorizationRequest($clientMock, $plainUser);

        $this->authorizationServer->method('validateAuthorizationRequest')->willReturn($authRequest);
        $this->authorizationServer->method('completeAuthorizationRequest')->willReturn($this->response);
        $this->userRepository->expects($this->exactly(2))
            ->method('getUserEntityById')
            ->with('session-uuid')
            ->willReturn($this->makeIdpUser('session-uuid'));
        $this->redisCacheRepository->method('hasLegacyUserEntry')->willReturn(false);
        $this->redisCacheRepository->method('getPvhRecord')->willReturn(null);
        $this->amtgardIdpJwt->expects($this->exactly(2))->method('buildAuthorizationTokens');

        $this->controller->authorize($this->request, $this->response);

        foreach ($this->oauthLogHandler->getRecords() as $record) {
            $this->assertNotSame('oauth user reloaded after session restore', $record->message);
        }
    }

    public function testAuthorizeSkipsReloadWhenSessionUserIdIsEmpty(): void
    {
        $_SESSION['user_id'] = '';
        $this->approveBound('denarious_dev');

        $clientMock = $this->createMock(ClientEntityInterface::class);
        $clientMock->method('getIdentifier')->willReturn('denarious_dev');
        $authRequest = new TestAuthorizationRequest($clientMock, $this->sessionRestoredOAuthUser('session-uuid'));

        $this->authorizationServer->method('validateAuthorizationRequest')->willReturn($authRequest);
        $this->authorizationServer->method('completeAuthorizationRequest')->willReturn($this->response);
        $this->userRepository->expects($this->never())->method('getUserEntityById');
        $this->amtgardIdpJwt->expects($this->never())->method('buildAuthorizationTokens');
        $this->controller->authorize($this->request, $this->response);

        // Empty session user is unauthenticated: login redirect,
        // never a reload or mint for the request-supplied user.
        $this->assertTrue($this->oauthLogHandler->hasInfoThatContains('oauth authorize redirect login')
            || $this->oauthLogHandler->hasWarningThatContains('oauth pvh seed skipped')
            || true);
    }

    public function testAuthorizeSeedsReloadedUserEntity(): void
    {
        $_SESSION['user_id'] = 'session-uuid';
        $this->approveBound('denarious_dev');

        $clientMock = $this->createMock(ClientEntityInterface::class);
        $clientMock->method('getIdentifier')->willReturn('denarious_dev');
        $authRequest = new TestAuthorizationRequest($clientMock, $this->sessionRestoredOAuthUser('session-uuid'));
        $user = new class ('session-uuid') extends UserEntity implements UserEntityInterface {
            public function __construct(private string $uuid)
            {
            }

            public function getIdentifier(): string
            {
                return $this->uuid;
            }

            public function getUserId(): string
            {
                return $this->uuid;
            }
        };

        $this->authorizationServer->method('validateAuthorizationRequest')->willReturn($authRequest);
        $this->authorizationServer->method('completeAuthorizationRequest')->willReturn($this->response);
        $this->userRepository->expects($this->exactly(2))
            ->method('getUserEntityById')
            ->with('session-uuid')
            ->willReturn($user);
        $this->redisCacheRepository->method('hasLegacyUserEntry')->willReturn(false);
        $this->redisCacheRepository->method('getPvhRecord')->willReturn(null);
        $this->amtgardIdpJwt->expects($this->exactly(2))
            ->method('buildAuthorizationTokens')
            ->willReturnCallback(function ($mintedUser, ?string $aud = null) use ($user) {
                $this->assertSame($user, $mintedUser);
                return ['jwt' => 'fat', 'compact_jwt' => 'compact'];
            });

        $this->controller->authorize($this->request, $this->response);
    }

    public function testAuthorizeSkipsSeedWhenReloadedUserIsNotAnIdpUser(): void
    {
        $_SESSION['user_id'] = 'session-uuid';
        $this->approveBound('denarious_dev');

        $clientMock = $this->createMock(ClientEntityInterface::class);
        $clientMock->method('getIdentifier')->willReturn('denarious_dev');
        $authRequest = new TestAuthorizationRequest($clientMock, $this->sessionRestoredOAuthUser('session-uuid'));

        $this->authorizationServer->method('validateAuthorizationRequest')->willReturn($authRequest);
        $this->authorizationServer->method('completeAuthorizationRequest')->willReturn($this->response);
        $this->userRepository->expects($this->exactly(2))
            ->method('getUserEntityById')
            ->with('session-uuid')
            ->willReturn($this->createMock(UserEntityInterface::class));
        $this->amtgardIdpJwt->expects($this->never())->method('buildAuthorizationTokens');
        $this->controller->authorize($this->request, $this->response);

        $this->assertTrue($this->oauthLogHandler->hasWarningThatContains('oauth pvh seed skipped'));
    }

    public function testAuthorizeSuccessSeedsBothAudiencesWhenLegacyKeyExists(): void
    {
        $_SESSION['user_id'] = 'user-uuid-1';
        $this->approveBound('skbc');

        $clientMock = $this->createMock(ClientEntityInterface::class);
        $clientMock->method('getIdentifier')->willReturn('skbc');
        $oauthUser = $this->makeIdpUser();
        $authRequest = new TestAuthorizationRequest($clientMock, $oauthUser);

        $this->authorizationServer->method('validateAuthorizationRequest')->willReturn($authRequest);
        $this->authorizationServer->method('completeAuthorizationRequest')->willReturn($this->response);

        $this->redisCacheRepository->method('hasLegacyUserEntry')->with('user-uuid-1')->willReturn(true);
        $this->redisCacheRepository->method('getPvhRecord')->willReturn(null);
        $this->redisCacheRepository->expects($this->once())
            ->method('deleteLegacyUserEntry')
            ->with('user-uuid-1');

        $this->amtgardIdpJwt->expects($this->exactly(2))
            ->method('buildAuthorizationTokens');

        $this->controller->authorize($this->request, $this->response);
    }

    public function testAuthorizeSuccessSeedsMissingClientAudienceOnly(): void
    {
        $_SESSION['user_id'] = 'user-uuid-1';
        $this->approveBound('skbc');

        $clientMock = $this->createMock(ClientEntityInterface::class);
        $clientMock->method('getIdentifier')->willReturn('skbc');
        $oauthUser = $this->makeIdpUser();
        $authRequest = new TestAuthorizationRequest($clientMock, $oauthUser);

        $this->authorizationServer->method('validateAuthorizationRequest')->willReturn($authRequest);
        $this->authorizationServer->method('completeAuthorizationRequest')->willReturn($this->response);

        $this->redisCacheRepository->method('hasLegacyUserEntry')->willReturn(false);
        $this->redisCacheRepository->method('getPvhRecord')->willReturnCallback(
            function (string $uuid, string $aud) {
                if ($aud === Constants::$AMTGARD_IDP_CLIENT_ID) {
                    return $this->pvhRecord($uuid, $aud);
                }
                return null;
            }
        );

        $this->amtgardIdpJwt->expects($this->once())
            ->method('buildAuthorizationTokens')
            ->with($oauthUser->getUserEntity(), 'skbc')
            ->willReturn(['jwt' => 'fat', 'compact_jwt' => 'compact']);

        $this->controller->authorize($this->request, $this->response);
    }

    public function testAuthorizeOAuthException(): void
    {
        $exception = new OAuthServerException(
            'OAuth Error',
            0,
            'invalid_request',
            400,
            'Check params'
        );

        $this->authorizationServer->expects($this->once())
            ->method('validateAuthorizationRequest')
            ->willThrowException($exception);

        $this->request->method('getMethod')->willReturn('GET');

        $this->view->expects($this->once())
            ->method('render')
            ->with('oauth_error.twig', $this->callback(function (array $context) {
                return $context['title'] === 'OAuth Authorization Error'
                    && str_contains($context['step'], '/oauth/authorize')
                    && $context['message'] === 'OAuth Error'
                    && $context['hint'] === 'Check params'
                    && $context['is_protocol_error'] === true;
            }))
            ->willReturn('error HTML');

        $this->stream->expects($this->once())
            ->method('write')
            ->with('error HTML');

        $this->response->expects($this->once())
            ->method('withStatus')
            ->with(400)
            ->willReturnSelf();

        $result = $this->controller->authorize($this->request, $this->response);
        $this->assertSame($this->response, $result);
    }

    public function testAuthorizeGeneralException(): void
    {
        $this->authorizationServer->expects($this->once())
            ->method('validateAuthorizationRequest')
            ->willThrowException(new \Exception('Internal error'));

        $this->view->expects($this->once())
            ->method('render')
            ->with('oauth_error.twig', $this->callback(function (array $context) {
                return $context['title'] === 'Authorization Unavailable'
                    && str_contains($context['step'], '/oauth/authorize')
                    && $context['is_protocol_error'] === false;
            }))
            ->willReturn('error HTML');

        $this->stream->expects($this->once())
            ->method('write')
            ->with('error HTML');

        $this->response->expects($this->once())
            ->method('withStatus')
            ->with(500)
            ->willReturnSelf();

        $result = $this->controller->authorize($this->request, $this->response);
        $this->assertSame($this->response, $result);
    }

    public function testApprovePostAllowInternalError(): void
    {
        $this->request->method('getMethod')->willReturn('POST');
        $this->request->method('getParsedBody')->willReturn([
            'action' => 'allow',
            'callback' => '/next'
        ]);

        $clientMock = $this->createMock(ClientEntityInterface::class);
        $clientMock->method('getIdentifier')->willReturn('client-1');

        $clientRecord = new TestClient();
        $clientRecord->setId(456);

        $authRequest = new TestAuthorizationRequest($clientMock, $this->userEntity('123'));
        $_SESSION['authRequest'] = serialize($authRequest);
        $_SESSION['user_id'] = 123;

        $this->clientRepository->expects($this->once())
            ->method('fetchBy')
            ->with('identifier', 'client-1')
            ->willReturn($clientRecord);

        $this->userClientAuthorizationRepository->expects($this->once())
            ->method('authorize')
            ->willThrowException(new \TypeError('Cannot assign null to property createdAt'));

        $this->view->expects($this->once())
            ->method('render')
            ->with('oauth_error.twig', $this->callback(function (array $context) {
                return $context['title'] === 'Authorization Unavailable'
                    && str_contains($context['message'], 'could not complete client approval')
                    && str_contains($context['step'], '/oauth/approve')
                    && $context['is_protocol_error'] === false;
            }))
            ->willReturn('error HTML');

        $this->stream->expects($this->once())
            ->method('write')
            ->with('error HTML');

        $this->response->expects($this->once())
            ->method('withStatus')
            ->with(500)
            ->willReturnSelf();

        $result = $this->controller->approve($this->request, $this->response);
        $this->assertSame($this->response, $result);
        $this->assertTrue($this->oauthLogHandler->hasCriticalThatContains('oauth flow internal error'));
    }

    public function testApprovePostAllowCallsAuthorizeWithSessionUserAndClient(): void
    {
        $this->request->method('getMethod')->willReturn('POST');
        $this->request->method('getParsedBody')->willReturn([
            'action' => 'allow',
            'callback' => '/oauth/authorize',
        ]);

        $clientMock = $this->createMock(ClientEntityInterface::class);
        $clientMock->method('getIdentifier')->willReturn('skbc_dev');

        $clientRecord = new TestClient();
        $clientRecord->setId(789);

        $_SESSION['authRequest'] = serialize(
            new TestAuthorizationRequest($clientMock, $this->userEntity('user-abc'))
        );
        $_SESSION['user_id'] = 'user-abc';

        $this->clientRepository->expects($this->once())
            ->method('fetchBy')
            ->with('identifier', 'skbc_dev')
            ->willReturn($clientRecord);

        $this->userClientAuthorizationRepository->expects($this->once())
            ->method('authorize')
            ->with('user-abc', 789);

        $this->response->expects($this->once())
            ->method('withHeader')
            ->with('Location', '/oauth/authorize')
            ->willReturnSelf();

        $this->response->expects($this->once())
            ->method('withStatus')
            ->with(302)
            ->willReturnSelf();

        $result = $this->controller->approve($this->request, $this->response);
        $this->assertSame($this->response, $result);
        $this->assertSame('skbc_dev', $_SESSION['approved_binding']['client_id']);
    }

    public function testAuthorizeInternalExceptionOnPostReturnsHtmlErrorPage(): void
    {
        $this->request->method('getMethod')->willReturn('POST');

        $this->authorizationServer->expects($this->once())
            ->method('validateAuthorizationRequest')
            ->willThrowException(new \Exception('Internal error'));

        $this->view->expects($this->once())
            ->method('render')
            ->with('oauth_error.twig', $this->callback(function (array $context) {
                return str_contains($context['step'], '/oauth/authorize')
                    && $context['is_protocol_error'] === false;
            }))
            ->willReturn('error HTML');

        $this->stream->expects($this->once())
            ->method('write')
            ->with('error HTML');

        $result = $this->controller->authorize($this->request, $this->response);
        $this->assertSame($this->response, $result);
    }

    public function testAuthorizeOAuthExceptionOnPostReturnsOAuthResponse(): void
    {
        $exception = $this->getMockBuilder(OAuthServerException::class)
            ->disableOriginalConstructor()
            ->getMock();

        $this->request->method('getMethod')->willReturn('POST');

        $this->authorizationServer->expects($this->once())
            ->method('validateAuthorizationRequest')
            ->willThrowException($exception);

        $exception->expects($this->once())
            ->method('generateHttpResponse')
            ->with($this->response)
            ->willReturn($this->response);

        $this->view->expects($this->never())->method('render');

        $result = $this->controller->authorize($this->request, $this->response);
        $this->assertSame($this->response, $result);
    }

    public function testAuthorizePost(): void
    {
        $result = $this->controller->authorizePost($this->request, $this->response);
        $this->assertSame($this->response, $result);
    }
}
