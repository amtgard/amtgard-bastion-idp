<?php

declare(strict_types=1);

namespace Amtgard\IdP\Controllers\Resource;

use Amtgard\ActiveRecordOrm\Repository\Database;
use Amtgard\IdP\Models\AmtgardIdpJwt;
use Amtgard\IdP\Persistence\Client\Entities\UserEntity;
use Amtgard\IdP\Persistence\Client\Repositories\UserLoginRepository;
use Amtgard\IdP\Persistence\Client\Repositories\UserOrkProfileRepository;
use Amtgard\IdP\Persistence\Client\Repositories\UserRepository;
use Amtgard\IdP\Persistence\Server\Repositories\ClientAccessRepository;
use Amtgard\IdP\Persistence\Server\Repositories\UserClientAuthorizationRepository;
use Amtgard\IdP\Services\Host\PrimaryHome;
use Amtgard\IdP\Services\IdpEmailMigrationService;
use Amtgard\IdP\Services\Mailbox\MailboxChallengePurpose;
use Amtgard\IdP\Services\Mailbox\OrkFlowAMailDiagnostics;
use Amtgard\IdP\Services\MailboxChallengeService;
use Amtgard\IdP\Services\Ork\OrkClaimMailViaOrkFeature;
use Amtgard\IdP\Services\Ork\OrkClaimSendNonceService;
use Amtgard\IdP\Services\OrkLinkTokenService;
use Amtgard\IdP\Services\OrkService;
use Amtgard\IdP\Services\ResourcesUserinfoService;
use Amtgard\IdP\Utility\Log\IdpLogging;
use Amtgard\IdP\Utility\PubSubQueueHandle;
use Amtgard\IdP\Utility\Security\CurrentUserResolverInterface;
use Amtgard\IdP\Utility\UserAuthority;
use Amtgard\SetQueue\PubSubQueue;
use Amtgard\IdP\Utility\Security\RedirectValidator;
use League\OAuth2\Server\Repositories\ClientRepositoryInterface;
use OpenApi\Attributes as OA;
use Optional\Optional;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Psr\Log\LoggerInterface;
use Twig\Environment as TwigEnvironment;

class ResourcesController
{
    private TwigEnvironment $twig;

    protected LoggerInterface $logger;
    private ClientRepositoryInterface $clientRepository;
    private Database $database;
    private PubSubQueue $redisPubSubQueue;
    private PubSubQueueHandle $pubSubQueueHandle;
    private OrkService $orkService;
    private UserOrkProfileRepository $orkProfileRepository;
    private UserRepository $userRepository;
    private UserClientAuthorizationRepository $userClientAuthorizationRepository;
    private UserLoginRepository $userLoginRepository;
    private AmtgardIdpJwt $amtgardIdpJwt;
    private UserAuthority $userAuthority;
    private CurrentUserResolverInterface $currentUserResolver;
    private ResourcesUserinfoService $userinfoService;
    private ClientAccessRepository $clientAccessRepository;
    private MailboxChallengeService $mailboxChallenges;
    private OrkLinkTokenService $orkLinkTokenService;
    private IdpEmailMigrationService $emailMigration;
    private OrkClaimSendNonceService $orkClaimSendNonces;
    private IdpLogging $idpLogging;
    private PrimaryHome $primaryHome;


    public function __construct(
        LoggerInterface $logger,
        IdpLogging $idpLogging,
        TwigEnvironment $twig,
        ClientRepositoryInterface $clientRepository,
        PubSubQueue $redisPubSubQueue,
        PubSubQueueHandle $pubSubQueueHandle,
        Database $database,
        OrkService $orkService,
        UserOrkProfileRepository $orkProfileRepository,
        UserRepository $userRepository,
        UserClientAuthorizationRepository $userClientAuthorizationRepository,
        UserLoginRepository $userLoginRepository,
        AmtgardIdpJwt $amtgardIdpJwt,
        UserAuthority $userAuthority,
        CurrentUserResolverInterface $currentUserResolver,
        ResourcesUserinfoService $userinfoService,
        ClientAccessRepository $clientAccessRepository,
        MailboxChallengeService $mailboxChallenges,
        OrkLinkTokenService $orkLinkTokenService,
        IdpEmailMigrationService $emailMigration,
        OrkClaimSendNonceService $orkClaimSendNonces,
        PrimaryHome $primaryHome,
    ) {
        $this->logger = $logger;
        $this->idpLogging = $idpLogging;
        $this->twig = $twig;
        $this->clientRepository = $clientRepository;
        $this->database = $database;
        $this->redisPubSubQueue = $redisPubSubQueue;
        $this->pubSubQueueHandle = $pubSubQueueHandle;
        $this->orkService = $orkService;
        $this->orkProfileRepository = $orkProfileRepository;
        $this->userRepository = $userRepository;
        $this->userClientAuthorizationRepository = $userClientAuthorizationRepository;
        $this->userLoginRepository = $userLoginRepository;
        $this->amtgardIdpJwt = $amtgardIdpJwt;
        $this->userAuthority = $userAuthority;
        $this->currentUserResolver = $currentUserResolver;
        $this->clientAccessRepository = $clientAccessRepository;
        $this->userinfoService = $userinfoService;
        $this->mailboxChallenges = $mailboxChallenges;
        $this->orkLinkTokenService = $orkLinkTokenService;
        $this->emailMigration = $emailMigration;
        $this->orkClaimSendNonces = $orkClaimSendNonces;
        $this->primaryHome = $primaryHome;
    }

    #[OA\Get(
        path: '/resources/jwt',
        operationId: 'getJwt',
        summary: 'Elevate to an authorization JWT',
        description: 'Remint well: exchange an OAuth access token (or browser session) for a signed ES256 '
            . 'authorization JWT containing IAM policy and optional client_metadata, plus a compact heartbeat JWT '
            . '(sub, aud, iss, exp, pvh). Does not accept authorization JWTs. Use jwt or compact_jwt as Bearer on GET '
            . '/resources/userinfo and GET /resources/validate.',
        security: [
            ['oauthAccessToken' => []],
        ],
        responses: [
            new OA\Response(
                response: 200,
                description: 'JWT response',
                content: new OA\MediaType(
                    mediaType: 'application/json',
                    schema: new OA\Schema(
                        properties: [
                            new OA\Property(property: 'jwt', type: 'string', description: 'Fat ES256 authorization '
                                . 'JWT (policy, identity, pvh). Integrator default.'),
                            new OA\Property(property: 'compact_jwt', type: 'string', description: 'Compact ES256 '
                                . 'heartbeat JWT (sub, aud, iss, exp, pvh). Same keys and exp as jwt.'),
                        ]
                    )
                )
            ),
            new OA\Response(response: 401, description: 'Unauthorized'),
        ]
    )]
    public function getJwt(Request $request, Response $response): Response
    {
        $user = $this->currentUserResolver->resolve();
        if (!$user) {
            $this->idpLogging->app()->error('resources request unauthorized', [
                'route' => 'resources.jwt',
            ]);

            return $response->withStatus(401);
        }

        $tokens = $this->amtgardIdpJwt->buildAuthorizationTokens($user);

        $this->idpLogging->app()->info('resources jwt reminted', [
            'user_uuid' => $user->getUserId(),
            'aud' => $this->audienceFromMintedJwt($tokens['jwt']),
        ]);

        $response->getBody()->write(json_encode($tokens));
        return $response->withHeader('Content-Type', 'application/json');
    }

    #[OA\Get(
        path: '/resources/userinfo',
        operationId: 'userinfo',
        summary: 'Get user information',
        description: 'Accepts an authorization JWT (pvh/policy) or a League OAuth access token. Authorization JWT '
            . 'cache miss seeds Redis for that aud; one generation behind is 409 stale_token. OAuth access tokens are '
            . 'validated by the resource server. Does not remint.',
        security: [['bearerAuth' => []]],
        responses: [
            new OA\Response(
                response: 200,
                description: 'User information response',
                content: new OA\MediaType(
                    mediaType: 'application/json',
                    schema: new OA\Schema(
                        properties: [
                            new OA\Property(property: 'id', type: 'string', description: 'IDP user UUID'),
                            new OA\Property(property: 'email', type: 'string'),
                            new OA\Property(
                                property: 'ork_profile',
                                type: 'object',
                                properties: [
                                    new OA\Property(property: 'mundane_id', type: 'integer'),
                                    new OA\Property(property: 'username', type: 'string'),
                                    new OA\Property(property: 'persona', type: 'string'),
                                    new OA\Property(property: 'suspended', type: 'boolean'),
                                    new OA\Property(property: 'suspended_at', type: 'string', format: 'date'),
                                    new OA\Property(property: 'suspended_until', type: 'string', format: 'date'),
                                    new OA\Property(property: 'park_id', type: 'integer'),
                                    new OA\Property(property: 'park_name', type: 'string'),
                                    new OA\Property(property: 'kingdom_id', type: 'integer'),
                                    new OA\Property(property: 'kingdom_name', type: 'string'),
                                    new OA\Property(property: 'image', type: 'string'),
                                    new OA\Property(property: 'heraldry', type: 'string'),
                                    new OA\Property(property: 'dues_through', type: 'string', format: 'date'),
                                ]
                            ),
                        ]
                    )
                )
            ),
            new OA\Response(
                response: 409,
                description: 'Presented pvh is one generation behind',
                content: new OA\JsonContent(
                    properties: [
                        new OA\Property(property: 'error', type: 'string', example: 'stale_token'),
                    ]
                )
            ),
            new OA\Response(response: 401, description: 'Unauthorized'),
        ]
    )]
    public function userinfo(Request $request, Response $response): Response
    {
        $user = $this->currentUserResolver->resolve();
        if (!$user) {
            $this->idpLogging->app()->error('resources request unauthorized', [
                'route' => 'resources.userinfo',
            ]);

            return $response->withStatus(401);
        }

        $payload = $this->userinfoService->buildPayload($user);
        $this->idpLogging->app()->info('resources userinfo served', [
            'user_uuid' => $user->getUserId(),
            'has_ork_profile' => array_key_exists('ork_profile', $payload),
        ]);

        $response->getBody()->write(json_encode($payload));
        return $response->withHeader('Content-Type', 'application/json');
    }

    #[OA\Get(
        path: '/resources/authorizations',
        operationId: 'authorizations',
        summary: 'Get user authorizations',
        security: [['bearerAuth' => []]],
        responses: [
            new OA\Response(
                response: 200,
                description: 'User authorizations response',
                content: new OA\MediaType(
                    mediaType: 'application/json',
                    schema: new OA\Schema(
                        type: 'array',
                        items: new OA\Items(
                            type: 'object',
                            properties: [
                                new OA\Property(property: 'id', type: 'integer'),
                                new OA\Property(property: 'name', type: 'string'),
                                new OA\Property(property: 'logo', type: 'string'),
                            ]
                        )
                    )
                )
            ),
            new OA\Response(response: 401, description: 'Unauthorized'),
        ]
    )]
    public function authorizations(Request $request, Response $response): Response
    {
        $user = $this->currentUserResolver->resolve();
        if (!$user) {
            $this->idpLogging->app()->error('resources request unauthorized', [
                'route' => 'resources.authorizations',
            ]);

            return $response->withStatus(401);
        }

        $clients = $this->clientRepository->findActiveClientsForUser($user->getId());

        $response->getBody()->write(json_encode(array_values($clients)));
        return $response->withHeader('Content-Type', 'application/json');
    }

    /**
     * Display the profile page.
     *
     * @param Request $request
     * @param Response $response
     * @return Response
     */
    public function profile(Request $request, Response $response): Response
    {
        $avatarUrl = $_SESSION['avatar_url'] ?? null;
        $params = $request->getQueryParams();
        $error = $params['error'] ?? null;
        $success = $params['success'] ?? null;

        $user = $this->currentUserResolver->resolve();

        $orkProfile = null;
        $userLogins = [];
        $isAdmin = false;
        $hasClientAccess = false;
        $clients = [];
        $canonicalUsername = null;
        $primaryHomeState = [
            'hosts' => [],
            'primaryHostId' => null,
            'visibility' => 'private',
            'primaryHost' => null,
        ];
        if ($user) {
            // Primary-home preference (design §5): active hosts to pick
            // from plus the current selection/visibility. Routing only.
            $primaryHomeState = $this->primaryHome->profileState((string) $user->getUserId());
            // users.username is the canonical-handle mirror (design §3.1);
            // empty means unclaimed.
            $mirror = $user->getUsername();
            $canonicalUsername = is_string($mirror) && trim($mirror) !== '' ? trim($mirror) : null;
            $this->idpLogging->app()->debug('profile canonical username', [
                'claimed' => $canonicalUsername !== null,
            ]);
            $isAdmin = $this->userAuthority->isAdmin($user);
            $hasClientAccess = $this->clientAccessRepository->userHasAnyAccess($user->getId());
            $clients = $this->clientRepository->findActiveClientsForUser($user->getId());
            $orkProfile = $this->orkProfileRepository->findByUserId($user->getId());
            $userLogins = $this->userLoginRepository->getAllLoginsForUser($user->getId());
        }

        $pendingRedirect = RedirectValidator::sanitizeOrNull($_SESSION['redirect'] ?? null);

        $orkClaimPending = null;
        if ($user !== null) {
            $orkClaimPending = $this->orkClaimSendNonces->findOpenPendingClaim($user->getUserId());
        }

        $response->getBody()->write($this->twig->render('profile.twig', [
            'avatarUrl' => $avatarUrl,
            'userLogins' => $userLogins,
            'authorizations' => array_values($clients ?? []),
            'orkProfile' => $orkProfile,
            'error' => $error,
            'success' => $success,
            'isAdmin' => $isAdmin,
            'hasClientAccess' => $hasClientAccess,
            'pendingRedirect' => $pendingRedirect !== null,
            'sessionUserId' => $_SESSION['user_id'] ?? null,
            'orkClaimPending' => $orkClaimPending,
            'canonicalUsername' => $canonicalUsername,
            'primaryHomeHosts' => $primaryHomeState['hosts'],
            'primaryHostId' => $primaryHomeState['primaryHostId'],
            'primaryHomeVisibility' => $primaryHomeState['visibility'],
            'primaryHomeHost' => $primaryHomeState['primaryHost'],
        ]));

        return $response;
    }


    #[OA\Post(
        path: '/resources/profile/link-ork',
        operationId: 'linkOrkAccount',
        summary: 'Link the signed-in IDP user to ORK with username and password',
        description: 'Current ORK contract. The profile form posts ORK username and password. The IDP calls ORK '
            . 'authorize and stores the profile. Possession claims use POST /resources/profile/link-ork-code instead.',
        tags: ['ORK Integration'],
        security: [['idpSession' => []]],
        requestBody: new OA\RequestBody(
            required: true,
            content: new OA\MediaType(
                mediaType: 'application/x-www-form-urlencoded',
                schema: new OA\Schema(
                    required: ['username', 'password', '_csrf_token'],
                    properties: [
                        new OA\Property(property: 'username', type: 'string'),
                        new OA\Property(property: 'password', type: 'string'),
                        new OA\Property(property: '_csrf_token', type: 'string'),
                    ]
                )
            )
        ),
        responses: [
            new OA\Response(response: 302, description: 'Redirect to the profile, or to a pending OAuth URL after a '
                . 'successful link. Unauthenticated requests redirect to /auth/login.'),
        ]
    )]
    public function linkOrkAccount(Request $request, Response $response): Response
    {
        $params = (array) $request->getParsedBody();
        $username = trim((string) ($params['username'] ?? ''));
        $password = (string) ($params['password'] ?? '');
        $code = trim((string) ($params['code'] ?? ''));

        $user = $this->currentUserResolver->resolve();
        if (!$user) {
            $this->idpLogging->app()->notice('link ork redirect unauthenticated', [
                'route' => 'linkOrk',
            ]);

            return $response->withHeader('Location', '/auth/login')->withStatus(302);
        }

        if ($password === '' && $code !== '') {
            return $this->linkOrkAccountByCode($user, $code, $response);
        }

        if ($password === '') {
            return $response->withHeader('Location', '/resources/profile?error=ork_credentials_required')
                ->withStatus(302);
        }

        $authData = $this->orkService->authorize($username, $password);
        if (!$authData) {
            $context = ['route' => 'linkOrk'];
            if (str_contains($username, '@')) {
                $context['email_sha256'] = hash('sha256', strtolower($username));
            }
            $this->idpLogging->app()->error('link ork authorization failed', $context);

            return $response->withHeader('Location', '/resources/profile?error=ork_auth_failed')->withStatus(302);
        }

        $token = $authData['Token'];
        $mundaneId = $authData['UserId'];

        $playerData = $this->orkService->getPlayer($token, $mundaneId);

        if (!$playerData) {
            $this->idpLogging->app()->error('link ork player fetch failed', [
                'mundane_id' => $mundaneId,
                'user_uuid' => $user->getUserId(),
            ]);

            return $response->withHeader('Location', '/resources/profile?error=ork_player_failed')->withStatus(302);
        }

        $parkData = $this->orkService->resolveParkDataFromPlayer($playerData, $user->getId(), 'LinkORK');

        try {
            $this->orkProfileRepository->saveOrUpdateProfile($playerData, $parkData, $token, $user->getId());
        } catch (\RuntimeException $e) {
            if (!str_contains($e->getMessage(), 'conflict')) {
                throw $e;
            }
            $this->logger->warning('ORK profile link rejected: mundane already linked', [
                'user_id' => $user->getId(),
                'mundane_id' => $mundaneId,
            ]);

            return $response
                ->withHeader('Location', '/resources/profile?error=ork_already_linked')
                ->withStatus(302);
        }

        return $this->redirectAfterOrkLink($user, $response);
    }

    #[OA\Get(
        path: '/resources/profile/ork-usernames',
        operationId: 'searchOrkUsernames',
        summary: 'Type-ahead ORK usernames',
        description: 'Returns persona, park, and kingdom for a username prefix. Does not return the ORK email.',
        tags: ['ORK Integration'],
        security: [['idpSession' => []]],
        parameters: [
            new OA\QueryParameter(name: 'q', required: true, schema: new OA\Schema(type: 'string')),
        ],
        responses: [
            new OA\Response(response: 200, description: 'JSON list of username matches. Fewer than two characters '
                . 'returns an empty list.'),
            new OA\Response(response: 401, description: 'Not signed in.'),
        ]
    )]
    public function searchOrkUsernames(Request $request, Response $response): Response
    {
        if ($this->currentUserResolver->resolve() === null) {
            $response->getBody()->write('[]');

            return $response->withHeader('Content-Type', 'application/json')->withStatus(401);
        }

        $term = trim((string) ($request->getQueryParams()['q'] ?? ''));
        $matches = $this->orkService->searchUsernames($term, 8);
        $response->getBody()->write((string) json_encode($matches));

        return $response->withHeader('Content-Type', 'application/json');
    }

    #[OA\Post(
        path: '/resources/profile/link-ork-code-mail',
        operationId: 'sendOrkLinkCode',
        summary: 'Mail a link code to the ORK address on record',
        description: 'Looks up the ORK username. When ORK_CLAIM_MAIL_VIA_ORK is enabled, ORK mails the code after '
            . 'validating a send nonce with POST /resources/ork/validate-send-nonce. Otherwise the IDP mails locally '
            . '(legacy). The redirect does not reveal whether the username or mailbox exists.',
        tags: ['ORK Integration'],
        security: [['idpSession' => []]],
        responses: [
            new OA\Response(response: 302, description: 'Redirect to the profile. success=ork_code_sent when the '
                . 'request was accepted.'),
        ]
    )]
    public function sendOrkLinkCode(Request $request, Response $response): Response
    {
        $user = $this->currentUserResolver->resolve();
        if ($user === null) {
            return $response->withHeader('Location', '/auth/login')->withStatus(302);
        }

        $username = trim((string) (((array) $request->getParsedBody())['username'] ?? ''));
        if ($username === '') {
            return $response->withHeader('Location', '/resources/profile?error=ork_username_required')->withStatus(302);
        }

        $this->logger->info('mailbox.flow_a.mail_requested', [
            'idp_user_id' => $user->getId(),
            'submitted_username' => $username,
        ]);

        $mailError = $this->mailOrkLinkCode($user, $username);
        if ($mailError !== null) {
            return $response
                ->withHeader('Location', '/resources/profile?error=' . rawurlencode($mailError))
                ->withStatus(302);
        }

        return $response->withHeader('Location', '/resources/profile?success=ork_code_sent')->withStatus(302);
    }

    #[OA\Get(
        path: '/resources/profile/link-ork/magic',
        operationId: 'completeOrkMagicLink',
        summary: 'Finish an ORK link from the mailed magic link',
        tags: ['ORK Integration'],
        security: [['idpSession' => []]],
        parameters: [
            new OA\QueryParameter(name: 't', required: true, schema: new OA\Schema(type: 'string')),
        ],
        responses: [
            new OA\Response(response: 302, description: 'Redirect to the profile after the link, or to login when '
                . 'signed out.'),
        ]
    )]
    public function completeOrkMagicLink(Request $request, Response $response): Response
    {
        $user = $this->currentUserResolver->resolve();
        if ($user === null) {
            return $response->withHeader('Location', '/auth/login')->withStatus(302);
        }

        $token = trim((string) ($request->getQueryParams()['t'] ?? ''));
        $claims = $token === '' ? null : $this->orkLinkTokenService->peekMailboxMagicLink($token);
        if (
            $claims === null || $claims['idp_user_id'] !== $user->getUserId()
            || !$this->orkLinkTokenService->consumeJti($claims['jti'])
        ) {
            return $response->withHeader('Location', '/resources/profile?error=ork_code_failed')->withStatus(302);
        }

        $challenge = $this->mailboxChallenges->findById($claims['challenge_id']);
        $matches = $challenge !== null
            && $challenge->getPurpose() === MailboxChallengePurpose::CLAIM_ORK
            && $challenge->getIdpUserId() === $user->getUserId()
            && (int) $challenge->getMundaneId() === $claims['mundane_id']
            && $challenge->getConsumedAt() === null
            && $challenge->getExpiresAt() >= new \DateTime();
        if (!$matches) {
            return $response->withHeader('Location', '/resources/profile?error=ork_code_failed')->withStatus(302);
        }

        return $this->finishOrkCodeLink($user, $claims['challenge_id'], $claims['mundane_id'], $response);
    }

    private function linkOrkAccountByCode(UserEntity $user, string $code, Response $response): Response
    {
        if (OrkClaimMailViaOrkFeature::enabled()) {
            return $this->linkOrkAccountByOrkMailedCode($user, $code, $response);
        }

        $challenge = $this->mailboxChallenges->findLatestOpenByUserAndPurpose(
            $user->getUserId(),
            MailboxChallengePurpose::CLAIM_ORK,
        );
        if ($challenge === null || $challenge->getIdpUserId() !== $user->getUserId()) {
            return $response->withHeader('Location', '/resources/profile?error=ork_code_failed')->withStatus(302);
        }

        $checked = $this->mailboxChallenges->check($challenge->getId(), $code);
        $mundaneId = (int) $challenge->getMundaneId();
        if (!$checked->ok() || $mundaneId <= 0) {
            return $response->withHeader('Location', '/resources/profile?error=ork_code_failed')->withStatus(302);
        }

        return $this->finishOrkCodeLink($user, $challenge->getId(), $mundaneId, $response);
    }

    private function linkOrkAccountByOrkMailedCode(UserEntity $user, string $code, Response $response): Response
    {
        $code = strtoupper(trim($code));
        $pending = $this->orkClaimSendNonces->findOpenPendingClaim($user->getUserId());
        if ($pending === null) {
            return $response->withHeader('Location', '/resources/profile?error=ork_code_failed')->withStatus(302);
        }

        $validated = $this->orkService->validateClaimOrkCode(
            $user->getUserId(),
            $pending['mundane_id'],
            $code,
        );
        if ($validated === null || $validated['mundaneId'] !== $pending['mundane_id']) {
            $this->logger->info('ork.claim.code_rejected', [
                'idp_user_id' => $user->getId(),
                'expected_mundane_id' => $pending['mundane_id'],
                'returned_mundane_id' => $validated['mundaneId'] ?? null,
            ]);

            return $response->withHeader('Location', '/resources/profile?error=ork_code_failed')->withStatus(302);
        }

        try {
            $this->orkProfileRepository->linkExistingUserToMundane(
                $user->getId(),
                $pending['mundane_id'],
                'claim_ork_code'
            );
        } catch (\RuntimeException $e) {
            if (str_contains($e->getMessage(), 'conflict')) {
                return $response->withHeader('Location', '/resources/profile?error=ork_link_conflict')->withStatus(302);
            }

            throw $e;
        }

        $this->orkClaimSendNonces->completePendingClaim($pending['id']);
        $this->logger->info('ork.claim.linked', [
            'idp_user_id' => $user->getId(),
            'mundane_id' => $pending['mundane_id'],
            'ork_email_length' => strlen($validated['email']),
        ]);

        $this->hydrateOrkProfileAfterClaim($user, $pending['mundane_id'], 'claim_ork_code');

        return $this->redirectAfterOrkLink($user, $response);
    }

    private function finishOrkCodeLink(
        UserEntity $user,
        string $challengeId,
        int $mundaneId,
        Response $response
    ): Response {
        try {
            $this->orkProfileRepository->linkExistingUserToMundane($user->getId(), $mundaneId, 'claim_ork_code');
        } catch (\RuntimeException $e) {
            if (str_contains($e->getMessage(), 'conflict')) {
                return $response->withHeader('Location', '/resources/profile?error=ork_link_conflict')->withStatus(302);
            }

            throw $e;
        }

        $this->mailboxChallenges->consume($challengeId);

        $this->hydrateOrkProfileAfterClaim($user, $mundaneId, 'claim_ork_code');

        return $this->redirectAfterOrkLink($user, $response);
    }

    /**
     * After a possession link, pull persona/park/kingdom from ORK (tokenless GetPlayer by mundane id).
     */
    private function hydrateOrkProfileAfterClaim(UserEntity $user, int $mundaneId, string $logContext): void
    {
        $playerData = $this->orkService->getPlayerByMundaneId($mundaneId);
        if ($playerData === null) {
            $this->logger->warning('ORK claim link: player hydrate skipped (GetPlayer failed)', [
                'user_id' => $user->getId(),
                'mundane_id' => $mundaneId,
                'context' => $logContext,
            ]);

            return;
        }

        $parkData = $this->orkService->resolveParkDataFromPlayer($playerData, $user->getId(), $logContext);
        $existing = $this->orkProfileRepository->findByUserId($user->getId());
        $token = $existing !== null ? $existing->getOrkToken() : '';

        try {
            $this->orkProfileRepository->saveOrUpdateProfile($playerData, $parkData, $token, $user->getId());
        } catch (\RuntimeException $e) {
            $this->logger->error('ORK claim link: profile hydrate failed', [
                'user_id' => $user->getId(),
                'mundane_id' => $mundaneId,
                'context' => $logContext,
                'exception' => $e->getMessage(),
            ]);
        }
    }

    private function mailOrkLinkCode(UserEntity $user, string $username): ?string
    {
        $match = null;
        foreach ($this->orkService->searchUsernames($username, 10) as $row) {
            if (strcasecmp($row['username'], $username) === 0) {
                $match = $row;
                break;
            }
        }
        if ($match === null) {
            $this->logger->info('mailbox.flow_a.mail_skipped', ['reason' => 'no_username']);

            return OrkFlowAMailDiagnostics::profileErrorForMailSkip('no_username', null, null);
        }

        $mundaneId = $match['mundaneId'];
        $existing = $this->orkProfileRepository->findByMundaneId($mundaneId);
        if ($existing !== null && (int) $existing->getUserId() !== $user->getId()) {
            $this->logger->info('mailbox.flow_a.mail_skipped', [
                'reason' => 'linked_elsewhere',
                'mundane_id' => $mundaneId,
            ]);

            return OrkFlowAMailDiagnostics::profileErrorForMailSkip('linked_elsewhere', null, null);
        }

        if (OrkClaimMailViaOrkFeature::enabled()) {
            return $this->mailOrkLinkCodeViaOrk($user, $username, $mundaneId);
        }

        $player = $this->orkService->getPlayerByMundaneId($mundaneId);
        $email = OrkFlowAMailDiagnostics::normalizeEmail($player);
        $evaluation = OrkFlowAMailDiagnostics::buildLogContext(
            $user->getId(),
            $username,
            $match,
            $player,
            $email,
        );
        $this->logger->info('mailbox.flow_a.mail_evaluated', $evaluation);

        $blockReason = OrkFlowAMailDiagnostics::blockReason($player, $email);
        if ($blockReason !== null) {
            $this->logger->info('mailbox.flow_a.mail_skipped', [
                'reason' => 'no_mailbox',
                'block_reason' => $blockReason,
                'mundane_id' => $mundaneId,
                'ork_email_fields' => $evaluation['ork_email_fields'],
                'ork_player' => $evaluation['ork_player'],
            ]);

            return OrkFlowAMailDiagnostics::profileErrorForMailSkip('no_mailbox', $player, $blockReason);
        }

        $this->logger->info('mailbox.flow_a.mail_dispatching', [
            'mundane_id' => $mundaneId,
            'idp_user_id' => $user->getId(),
            'ork_email_fields' => $evaluation['ork_email_fields'],
        ]);

        $appUrl = rtrim((string) ($_ENV['APP_URL'] ?? ''), '/');
        $issued = $this->mailboxChallenges->issue(
            MailboxChallengePurpose::CLAIM_ORK,
            $email,
            $user->getUserId(),
            $mundaneId,
            null,
            null,
            null,
            $appUrl === '' ? null : function (string $challengeId) use ($user, $mundaneId, $appUrl): string {
                $jwt = $this->orkLinkTokenService->mintMailboxMagicLink($user->getUserId(), $mundaneId, $challengeId);

                return $appUrl . '/resources/profile/link-ork/magic?t=' . rawurlencode($jwt);
            },
        );
        if (!$issued->mailed) {
            $this->logger->info('mailbox.flow_a.mail_skipped', [
                'reason' => 'throttled',
                'mundane_id' => $mundaneId,
            ]);

            return 'ork_mail_throttled';
        }

        return null;
    }

    private function mailOrkLinkCodeViaOrk(UserEntity $user, string $username, int $mundaneId): ?string
    {
        $issued = $this->orkClaimSendNonces->issueForClaim($user->getUserId(), $mundaneId, $username);
        $this->logger->info('mailbox.flow_a.ork_mail_dispatching', [
            'mundane_id' => $mundaneId,
            'idp_user_id' => $user->getId(),
        ]);

        if (!$this->orkService->beginClaimOrkMail($issued['send_nonce'])) {
            $this->logger->info('mailbox.flow_a.mail_skipped', [
                'reason' => 'ork_begin_failed',
                'mundane_id' => $mundaneId,
            ]);

            return 'ork_claim_mail_failed';
        }

        return null;
    }

    private function redirectAfterOrkLink(UserEntity $user, Response $response): Response
    {
        $storedRedirect = RedirectValidator::sanitizeOrNull($_SESSION['redirect'] ?? null);
        if ($storedRedirect !== null) {
            unset($_SESSION['redirect']);
            $jwt = $this->amtgardIdpJwt->buildAuthorizationJwt($user);

            return $response->withHeader('Location', $storedRedirect . "?jwt=$jwt")->withStatus(302);
        }

        return $response->withHeader('Location', '/resources/profile?success=linked')->withStatus(302);
    }

    /**
     * Future possession claim. ORK mails a code to the mundane address.
     * Not used by the profile form until Login/claim_ork exists.
     */
    #[OA\Post(
        path: '/resources/profile/link-ork-code',
        operationId: 'startOrkCodeClaim',
        summary: 'Start an IDP-claims-ORK possession flow',
        description: 'Reserves a claim_ork challenge and redirects to ORK Login/claim_ork with an IDP-signed handoff '
            . 'JWT. Does not accept an ORK password. Unused until ORK implements that route.',
        tags: ['ORK Integration'],
        security: [['idpSession' => []]],
        requestBody: new OA\RequestBody(
            required: true,
            content: new OA\MediaType(
                mediaType: 'application/x-www-form-urlencoded',
                schema: new OA\Schema(
                    required: ['username', '_csrf_token'],
                    properties: [
                        new OA\Property(property: 'username', type: 'string', description: 'ORK persona username. ORK '
                            . 'mails the code to that mundane.'),
                        new OA\Property(property: '_csrf_token', type: 'string'),
                    ]
                )
            )
        ),
        responses: [
            new OA\Response(response: 302, description: 'Redirect to ORK Login/claim_ork, back to the profile when '
                . 'username is empty, or to /auth/login when signed out.'),
        ]
    )]
    public function startOrkCodeClaim(Request $request, Response $response): Response
    {
        return Optional::ofNullable($this->currentUserResolver->resolve())
            ->map(function (UserEntity $user) use ($request, $response) {
                $username = trim((string) (((array) $request->getParsedBody())['username'] ?? ''));
                if ($username === '') {
                    return $response->withHeader('Location', '/resources/profile?error=ork_username_required')
                        ->withStatus(302);
                }

                $challenge = $this->mailboxChallenges->reserve(
                    MailboxChallengePurpose::CLAIM_ORK,
                    $user->getUserId(),
                );
                $jwt = $this->orkLinkTokenService->mintFlowAHandoff($user->getUserId(), $challenge->getId());
                $this->logger->info('mailbox.flow_a.started', [
                    'challenge_id' => $challenge->getId(),
                    'sent_to_hash' => $challenge->getSentToHash(),
                ]);

                return $response
                    ->withHeader('Location', $this->orkLinkTokenService->flowAClaimRedirectUrl($jwt, $username))
                    ->withStatus(302);
            })
            ->orElseGet(fn () => $response->withHeader('Location', '/auth/login')->withStatus(302));
    }

    #[OA\Get(
        path: '/auth/connect/complete',
        operationId: 'completeOrkClaim',
        summary: 'Finish an IDP-claims-ORK possession handoff',
        description: 'ORK redirects the signed-in browser here with a completion JWT (purpose claim_ork). The IDP '
            . 'links only when the JWT mundane id and idp user id match the consumed challenge row.',
        tags: ['ORK Integration'],
        security: [['idpSession' => []]],
        parameters: [
            new OA\QueryParameter(
                name: 't',
                required: true,
                schema: new OA\Schema(type: 'string'),
                description: 'ORK-signed completion JWT'
            ),
        ],
        responses: [
            new OA\Response(response: 302, description: 'Redirect to the profile or a pending OAuth URL. Failures use '
                . 'a profile error query. Signed-out requests redirect to /auth/login.'),
        ]
    )]
    public function completeOrkClaim(Request $request, Response $response): Response
    {
        return Optional::ofNullable($this->currentUserResolver->resolve())
            ->map(fn (UserEntity $user) => $this->finishFlowA($user, $request, $response))
            ->orElseGet(fn () => $response->withHeader('Location', '/auth/login')->withStatus(302));
    }

    #[OA\Post(
        path: '/resources/profile/email/start',
        operationId: 'startEmailMigration',
        summary: 'Mail a code to the current IDP address',
        description: 'First step of an IDP email change. The code goes to the address already stored on the user, not '
            . 'to new_email.',
        tags: ['ORK Integration'],
        security: [['idpSession' => []]],
        requestBody: new OA\RequestBody(
            required: true,
            content: new OA\MediaType(
                mediaType: 'application/x-www-form-urlencoded',
                schema: new OA\Schema(
                    required: ['new_email', '_csrf_token'],
                    properties: [
                        new OA\Property(property: 'new_email', type: 'string', format: 'email'),
                        new OA\Property(property: '_csrf_token', type: 'string'),
                    ]
                )
            )
        ),
        responses: [
            new OA\Response(response: 302, description: 'Redirect to the profile. success=email_code_sent or '
                . 'error=email_invalid.'),
        ]
    )]
    public function startEmailMigration(Request $request, Response $response): Response
    {
        return Optional::ofNullable($this->currentUserResolver->resolve())
            ->map(function (UserEntity $user) use ($request, $response) {
                $newEmail = trim((string) (((array) $request->getParsedBody())['new_email'] ?? ''));
                try {
                    $issued = $this->emailMigration->start($user, $newEmail);
                    $_SESSION['email_migration_challenge_id'] = $issued->challengeId;
                } catch (\InvalidArgumentException) {
                    return $response->withHeader('Location', '/resources/profile?error=email_invalid')->withStatus(302);
                }

                return $response->withHeader('Location', '/resources/profile?success=email_code_sent')->withStatus(302);
            })
            ->orElseGet(fn () => $response->withHeader('Location', '/auth/login')->withStatus(302));
    }

    #[OA\Post(
        path: '/resources/profile/email/confirm',
        operationId: 'confirmEmailMigration',
        summary: 'Confirm the current-address code and mail the new address',
        tags: ['ORK Integration'],
        security: [['idpSession' => []]],
        requestBody: new OA\RequestBody(
            required: true,
            content: new OA\MediaType(
                mediaType: 'application/x-www-form-urlencoded',
                schema: new OA\Schema(
                    required: ['code', '_csrf_token'],
                    properties: [
                        new OA\Property(property: 'code', type: 'string', description: '6-digit code sent to the '
                            . 'current IDP email'),
                        new OA\Property(property: '_csrf_token', type: 'string'),
                    ]
                )
            )
        ),
        responses: [
            new OA\Response(response: 302, description: 'Redirect to the profile. A valid code mails the proposed '
                . 'address.'),
        ]
    )]
    public function confirmEmailMigration(Request $request, Response $response): Response
    {
        return Optional::ofNullable($this->currentUserResolver->resolve())
            ->map(function (UserEntity $user) use ($request, $response) {
                $code = trim((string) (((array) $request->getParsedBody())['code'] ?? ''));
                $result = $this->emailMigration->confirm($user, $code);
                $location = $result->ok()
                    ? '/resources/profile?success=email_code_sent'
                    : '/resources/profile?error=email_code_failed';

                return $response->withHeader('Location', $location)->withStatus(302);
            })
            ->orElseGet(fn () => $response->withHeader('Location', '/auth/login')->withStatus(302));
    }

    #[OA\Post(
        path: '/resources/profile/email/commit',
        operationId: 'commitEmailMigration',
        summary: 'Confirm the new-address code and save the IDP email',
        tags: ['ORK Integration'],
        security: [['idpSession' => []]],
        requestBody: new OA\RequestBody(
            required: true,
            content: new OA\MediaType(
                mediaType: 'application/x-www-form-urlencoded',
                schema: new OA\Schema(
                    required: ['code', '_csrf_token'],
                    properties: [
                        new OA\Property(property: 'code', type: 'string', description: '6-digit code sent to the '
                            . 'proposed IDP email'),
                        new OA\Property(property: '_csrf_token', type: 'string'),
                    ]
                )
            )
        ),
        responses: [
            new OA\Response(response: 302, description: 'Redirect to the profile. users.email changes only after this '
                . 'code succeeds.'),
        ]
    )]
    public function commitEmailMigration(Request $request, Response $response): Response
    {
        return Optional::ofNullable($this->currentUserResolver->resolve())
            ->map(function (UserEntity $user) use ($request, $response) {
                $code = trim((string) (((array) $request->getParsedBody())['code'] ?? ''));
                $result = $this->emailMigration->commit($user, $code);
                $location = $result->ok()
                    ? '/resources/profile?success=email_updated'
                    : '/resources/profile?error=email_code_failed';

                return $response->withHeader('Location', $location)->withStatus(302);
            })
            ->orElseGet(fn () => $response->withHeader('Location', '/auth/login')->withStatus(302));
    }

    public function refreshOrkAccount(Request $request, Response $response): Response
    {
        $user = $this->currentUserResolver->resolve();
        if (!$user) {
            $this->idpLogging->app()->notice('refresh ork redirect unauthenticated', [
                'route' => 'refreshOrk',
            ]);

            return $response->withHeader('Location', '/auth/login')->withStatus(302);
        }

        $existing = $this->orkProfileRepository->findByUserId($user->getId());
        if (!$existing) {
            $this->idpLogging->app()->error('refresh ork rejected', [
                'user_uuid' => $user->getUserId(),
                'reason' => 'no_profile',
            ]);

            return $response->withHeader('Location', '/resources/profile?error=no_profile')->withStatus(302);
        }

        $token = $existing->getOrkToken();
        $mundaneId = $existing->getMundaneId();

        $this->idpLogging->app()->info('refresh ork starting', [
            'user_uuid' => $user->getUserId(),
            'mundane_id' => $mundaneId,
        ]);

        $playerData = $this->orkService->getPlayer($token, $mundaneId);

        if (!$playerData) {
            $this->idpLogging->app()->error('refresh ork player fetch failed', [
                'user_uuid' => $user->getUserId(),
                'mundane_id' => $mundaneId,
            ]);
            return $response->withHeader('Location', '/resources/profile?error=ork_refresh_failed')->withStatus(302);
        }

        $parkData = $this->orkService->resolveParkDataFromPlayer($playerData, $user->getId(), 'RefreshORK');

        $this->orkProfileRepository->saveOrUpdateProfile($playerData, $parkData, $token, $user->getId());

        $this->idpLogging->app()->info('refresh ork profile saved', [
            'user_uuid' => $user->getUserId(),
            'mundane_id' => $mundaneId,
            'park_data_resolved' => $parkData !== null,
        ]);

        return $response->withHeader('Location', '/resources/profile?success=refreshed')->withStatus(302);
    }

    /**
     * Server-to-server endpoint called by ORK to mirror a successful ORK-side
     * link-write back into the IDP. Behind ConfidentialClientBasicAuthMiddleware
     * so only the configured ORK confidential client can invoke it.
     *
     * Request:  { "idp_user_id": "<uuid string>", "mundane_id": 12345 }
     * Optional challenge_id must already be consumed. Omitting it keeps the current ORK mirror.
     * Response: 204 on success, 400/404/409 on failure (idempotent).
     */
    #[OA\Post(
        path: '/resources/link-ork-profile',
        operationId: 'linkOrkProfile',
        summary: 'Mirror an ORK account link into the IDP (ORK server-to-server)',
        description: 'ORK server-to-server mirror. `{idp_user_id, mundane_id}` is the current contract. When '
            . '`challenge_id` is sent it must be a consumed mailbox challenge. Restricted to confidential clients '
            . 'listed in `LINK_ORK_PROFILE_ALLOWED_CLIENT_IDS`.',
        tags: ['ORK Integration'],
        security: [['orkConfidentialClient' => []]],
        requestBody: new OA\RequestBody(
            required: true,
            content: new OA\MediaType(
                mediaType: 'application/json',
                schema: new OA\Schema(
                    required: ['idp_user_id', 'mundane_id'],
                    properties: [
                        new OA\Property(
                            property: 'idp_user_id',
                            type: 'string',
                            format: 'uuid',
                            description: 'IDP user UUID'
                        ),
                        new OA\Property(
                            property: 'mundane_id',
                            type: 'integer',
                            minimum: 1,
                            description: 'ORK mundane player ID'
                        ),
                        new OA\Property(
                            property: 'challenge_id',
                            type: 'string',
                            format: 'uuid',
                            description: 'Optional. When present, must be a consumed mailbox challenge. '
                                . 'Omitted by the current ORK mirror.'
                        ),
                    ]
                )
            )
        ),
        responses: [
            new OA\Response(response: 204, description: 'Link recorded (idempotent)'),
            new OA\Response(
                response: 400,
                description: 'Invalid request body',
                content: new OA\JsonContent(
                    properties: [new OA\Property(property: 'error', type: 'string')]
                )
            ),
            new OA\Response(
                response: 404,
                description: 'Unknown idp_user_id',
                content: new OA\JsonContent(
                    properties: [new OA\Property(property: 'error', type: 'string')]
                )
            ),
            new OA\Response(
                response: 409,
                description: 'This IDP user is already linked to another mundane, or this mundane is already linked to '
                    . 'a different Amtgard account.',
                content: new OA\JsonContent(
                    properties: [new OA\Property(property: 'error', type: 'string')]
                )
            ),
        ]
    )]
    public function linkOrkProfile(Request $request, Response $response): Response
    {
        $body = (array) $request->getParsedBody();
        $idpUserId = Optional::ofNullable($body['idp_user_id'] ?? null)
            ->map(fn($v) => trim((string)$v))
            ->filter(fn($v) => $v !== '')
            ->orElse(null);
        $mundaneId = Optional::ofNullable($body['mundane_id'] ?? null)
            ->map(fn($v) => (int)$v)
            ->filter(fn($v) => $v > 0)
            ->orElse(null);
        $challengeId = Optional::ofNullable($body['challenge_id'] ?? null)
            ->map(fn($v) => trim((string)$v))
            ->filter(fn($v) => $v !== '')
            ->orElse(null);

        $completeBody = Optional::ofNullable($idpUserId)
            ->filter(fn () => Optional::ofNullable($mundaneId)->isPresent());
        if (!$completeBody->isPresent()) {
            $this->idpLogging->app()->error('link ork profile rejected', [
                'reason' => 'invalid_body',
            ]);
            $response->getBody()->write(json_encode([
                'error' => 'idp_user_id (string) and mundane_id (positive int) are required',
            ]));
            return $response->withHeader('Content-Type', 'application/json')->withStatus(400);
        }

        $challengeReady = Optional::ofNullable($challengeId)
            ->map(fn (string $id) => $this->mailboxChallenges->isConsumedForUser($id, $idpUserId))
            ->orElse(true);
        if (!$challengeReady) {
            $this->logger->info('linkOrkProfile rejected challenge', [
                'challenge_id' => $challengeId,
                'idp_user_id' => $idpUserId,
            ]);
            $response->getBody()->write(json_encode([
                'error' => 'challenge_id is missing, unknown, expired, unconsumed, or for another user',
            ]));
            return $response->withHeader('Content-Type', 'application/json')->withStatus(400);
        }

        $userOpt = Optional::ofNullable($this->userRepository->findUserByUserId($idpUserId));
        if (!$userOpt->isPresent()) {
            $this->idpLogging->app()->error('link ork profile unknown user', [
                'idp_user_id' => $idpUserId,
            ]);
            $response->getBody()->write(json_encode(['error' => 'unknown idp_user_id']));
            return $response->withHeader('Content-Type', 'application/json')->withStatus(404);
        }
        $user = $userOpt->get();

        try {
            $this->orkProfileRepository->linkExistingUserToMundane($user->getId(), $mundaneId, 'mirror');
        } catch (\RuntimeException $e) {
            if (str_contains($e->getMessage(), 'conflict')) {
                $this->idpLogging->app()->error('link ork profile conflict', [
                    'idp_user_id' => $idpUserId,
                    'mundane_id' => $mundaneId,
                ]);
                $message = str_contains($e->getMessage(), 'different IDP user')
                    ? 'That ORK profile is already linked to a different Amtgard account.'
                    : 'idp_user_id already linked to a different mundane_id';
                $response->getBody()->write(json_encode(['error' => $message]));
                return $response->withHeader('Content-Type', 'application/json')->withStatus(409);
            }
            $this->idpLogging->app()->critical('link ork profile unexpected failure', [
                'exception_class' => $e::class,
            ]);
            throw $e;
        }

        $this->logger->info('linkOrkProfile success', ['idp_user_id' => $idpUserId, 'mundane_id' => $mundaneId]);
        return $response->withStatus(204);
    }

    private function finishFlowA(UserEntity $user, Request $request, Response $response): Response
    {
        $jwt = (string) (($request->getQueryParams()['t'] ?? ''));

        return Optional::ofNullable($this->orkLinkTokenService->peekFlowACompletion($jwt))
            ->filter(fn (array $claims) => $claims['idp_user_id'] === $user->getUserId())
            ->map(function (array $claims) use ($user, $response) {
                return Optional::ofNullable($this->mailboxChallenges->findById($claims['challenge_id']))
                    ->filter(fn ($row) => $row->getPurpose() === MailboxChallengePurpose::CLAIM_ORK)
                    ->filter(fn ($row) => $row->getIdpUserId() === $user->getUserId())
                    ->filter(fn ($row) => !Optional::ofNullable($row->getConsumedAt())->isPresent())
                    ->filter(fn ($row) => $row->getExpiresAt() >= new \DateTime())
                    ->map(function ($row) use ($claims, $user, $response) {
                        try {
                            $consumedJti = $this->orkLinkTokenService->consumeJti($claims['jti']);
                        } catch (\Throwable $e) {
                            $this->logger->error('completeOrkClaim consumeJti failed', [
                                'challenge_id' => $row->getId(),
                                'msg' => $e->getMessage(),
                            ]);

                            return $response
                                ->withHeader('Location', '/resources/profile?error=ork_complete_failed')
                                ->withStatus(302);
                        }
                        if (!$consumedJti) {
                            return $response
                                ->withHeader('Location', '/resources/profile?error=ork_complete_replay')
                                ->withStatus(302);
                        }

                        try {
                            $this->orkProfileRepository->linkExistingUserToMundane(
                                $user->getId(),
                                $claims['mundane_id'],
                                'ork_handoff'
                            );
                        } catch (\RuntimeException $e) {
                            if (str_contains($e->getMessage(), 'conflict')) {
                                $this->logger->warning('completeOrkClaim conflict', [
                                    'challenge_id' => $row->getId(),
                                    'msg' => $e->getMessage(),
                                ]);

                                return $response
                                    ->withHeader('Location', '/resources/profile?error=ork_link_conflict')
                                    ->withStatus(302);
                            }
                            throw $e;
                        }

                        $this->mailboxChallenges->consume($row->getId());
                        $this->logger->info('mailbox.flow_a.completed', [
                            'challenge_id' => $row->getId(),
                            'sent_to_hash' => $row->getSentToHash(),
                        ]);

                        $storedRedirect = RedirectValidator::sanitizeOrNull($_SESSION['redirect'] ?? null);
                        return Optional::ofNullable($storedRedirect)
                            ->map(function (string $redirect) use ($user, $response) {
                                unset($_SESSION['redirect']);
                                $jwt = $this->amtgardIdpJwt->buildAuthorizationJwt($user);

                                return $response->withHeader('Location', $redirect . "?jwt=$jwt")->withStatus(302);
                            })
                            ->orElseGet(fn () => $response
                                ->withHeader('Location', '/resources/profile?success=linked')
                                ->withStatus(302));
                    })
                    ->orElseGet(fn () => $response
                        ->withHeader('Location', '/resources/profile?error=ork_complete_failed')
                        ->withStatus(302));
            })
            ->orElseGet(fn () => $response
                ->withHeader('Location', '/resources/profile?error=ork_complete_failed')
                ->withStatus(302));
    }

    public function revokeAuthorization(Request $request, Response $response): Response
    {
        /** @var UserEntity $user */
        $user = $this->currentUserResolver->resolve();
        if (!$user) {
            $this->idpLogging->app()->notice('revoke authorization redirect unauthenticated', [
                'route' => 'revokeAuthorization',
            ]);

            return $response->withHeader('Location', '/auth/login')->withStatus(302);
        }

        $params = (array) $request->getParsedBody();
        $clientId = $this->resolveRevokeClientDbId($params['client_id'] ?? null);

        if ($clientId <= 0) {
            $this->idpLogging->app()->error('revoke authorization rejected', [
                'reason' => 'invalid_client',
            ]);

            return $response->withHeader('Location', '/resources/profile?error=invalid_client')->withStatus(302);
        }

        // We use the email/username as the identifier for authorization
        $this->userClientAuthorizationRepository->revokeAuthorization($user->getUserId(), $clientId);

        $this->idpLogging->app()->info('authorization revoked', [
            'user_uuid' => $user->getUserId(),
            'client_db_id' => $clientId,
        ]);

        // Also revoke access tokens for this client/user combo if needed,
        // but for now removing the authorization record prevents future token issuance.
        // Implementing full token revocation would require AccessTokenRepository method.

        return $response->withHeader('Location', '/resources/profile?success=revoked')->withStatus(302);
    }

    private function resolveRevokeClientDbId(mixed $raw): int
    {
        if (is_int($raw) && $raw > 0) {
            return $raw;
        }
        $asString = trim((string) ($raw ?? ''));
        if ($asString === '') {
            return 0;
        }
        if (ctype_digit($asString)) {
            return (int) $asString;
        }

        $client = $this->clientRepository->getClientEntity($asString);
        if ($client === null) {
            return 0;
        }

        return (int) $client->getClientEntity()->getId();
    }

    private function audienceFromMintedJwt(string $jwt): mixed
    {
        $parts = explode('.', $jwt);
        if (count($parts) < 2) {
            return null;
        }

        $payloadJson = base64_decode(strtr($parts[1], '-_', '+/'), true);
        if ($payloadJson === false) {
            return null;
        }

        $payload = json_decode($payloadJson, true);

        return is_array($payload) ? ($payload['aud'] ?? null) : null;
    }
}
