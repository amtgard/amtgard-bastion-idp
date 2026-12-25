<?php

declare(strict_types=1);

namespace Amtgard\IdP\Controllers\Resource;

use Amtgard\IdP\Services\Host\PrimaryHome;
use Amtgard\IdP\Services\Username\UsernameRegistry;
use Amtgard\IdP\Utility\JsonResponseBody;
use Amtgard\IdP\Utility\Log\IdpLogging;
use Amtgard\IdP\Utility\Security\CurrentUserResolverInterface;
use Amtgard\IdP\Utility\Security\RedirectValidator;
use OpenApi\Attributes as OA;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Twig\Environment as TwigEnvironment;

/**
 * IDP-hosted canonical username claim (identity registry design §3.3).
 * Session auth via LocalIdpAuthMiddleware; CSRF on the POST. The claim
 * precedes provisioning on any host, so per-system wizards deep-link here
 * with a sanitized ?return= target that resumes after a successful claim.
 */
final class UsernameController
{
    /** Availability checks allowed per session per minute (abuse control). */
    private const AVAILABILITY_LIMIT = 30;
    private const AVAILABILITY_WINDOW_SECONDS = 60;

    public function __construct(
        private readonly TwigEnvironment $twig,
        private readonly CurrentUserResolverInterface $currentUserResolver,
        private readonly UsernameRegistry $usernameRegistry,
        private readonly IdpLogging $idpLogging,
        private readonly ?PrimaryHome $primaryHome = null,
    ) {
    }

    /**
     * Canonical identity page: username claim/display + primary home.
     * URL-addressable integration target:
     *   GET /resources/profile/identity?return=<sanitized internal target>
     * Unauthenticated deep links bounce through login and return here
     * (LocalIdpAuthMiddleware). Legacy /resources/profile/username
     * redirects here preserving query.
     */
    #[OA\Get(
        path: '/resources/profile/identity',
        operationId: 'profileIdentityPage',
        summary: 'Canonical username and primary home page',
        description: 'Secondary profile page holding the canonical username claim/display and '
            . 'the primary-home preference. Session auth required; unauthenticated requests '
            . 'redirect to login and return here after sign-in.',
        tags: ['Username Registry'],
        security: [['idpSession' => []]],
        responses: [new OA\Response(response: 200, description: 'Identity page HTML')],
    )]
    public function showIdentityPage(Request $request, Response $response): Response
    {
        $user = $this->currentUserResolver->resolve();
        if ($user === null) {
            $this->idpLogging->app()->notice('username claim page redirect unauthenticated');

            return $response
                ->withHeader('Location', '/auth/login?redirect=' . urlencode('/resources/profile/identity'))
                ->withStatus(302);
        }

        $params = $request->getQueryParams();
        $claimed = $this->usernameRegistry->claimedUsernameFor((string) $user->getUserId());
        $primaryHomeState = $this->primaryHome?->profileState((string) $user->getUserId()) ?? [
            'hosts' => [],
            'primaryHostId' => null,
            'visibility' => 'private',
            'primaryHost' => null,
        ];
        $this->idpLogging->app()->info('username claim page served', [
            'user_uuid' => $user->getUserId(),
            'claimed' => $claimed !== null,
        ]);

        $response->getBody()->write($this->twig->render('profile_identity.twig', [
            'claimedUsername' => $claimed,
            'error' => $params['error'] ?? null,
            'success' => $params['success'] ?? null,
            'returnTo' => RedirectValidator::sanitizeOrNull(
                isset($params['return']) && is_string($params['return']) ? $params['return'] : null,
            ),
            'primaryHomeHosts' => $primaryHomeState['hosts'],
            'primaryHostId' => $primaryHomeState['primaryHostId'],
            'primaryHomeVisibility' => $primaryHomeState['visibility'],
            'primaryHomeHost' => $primaryHomeState['primaryHost'],
        ]));

        return $response;
    }

    /** Legacy claim URL: permanent redirect to the identity page. */
    public function showClaimPage(Request $request, Response $response): Response
    {
        $query = $request->getUri()->getQuery();
        $location = '/resources/profile/identity' . ($query !== '' ? '?' . $query : '');

        return $response->withHeader('Location', $location)->withStatus(302);
    }

    #[OA\Get(
        path: '/resources/profile/username/availability',
        operationId: 'usernameAvailability',
        summary: 'Canonical username availability',
        description: 'Session-authenticated, per-session throttled. Claimed, reserved, and tombstoned '
            . 'names collapse into reason=unavailable.',
        tags: ['Username Registry'],
        security: [['idpSession' => []]],
        parameters: [
            new OA\QueryParameter(name: 'username', required: true, schema: new OA\Schema(type: 'string')),
        ],
        responses: [
            new OA\Response(response: 200, description: '{available, reason: ok|invalid|unavailable, username}'),
            new OA\Response(response: 401, description: 'Not signed in'),
            new OA\Response(response: 429, description: 'Throttled'),
        ],
    )]
    public function availability(Request $request, Response $response): Response
    {
        $user = $this->currentUserResolver->resolve();
        if ($user === null) {
            $this->idpLogging->security()->warning('username availability rejected', [
                'reason' => 'unauthenticated',
            ]);

            return JsonResponseBody::write($response, [
                'available' => false,
                'reason' => 'unauthenticated',
            ], 401);
        }

        if ($this->availabilityThrottled()) {
            $this->idpLogging->security()->warning('username availability throttled', [
                'user_uuid' => $user->getUserId(),
            ]);

            return JsonResponseBody::write($response, [
                'available' => false,
                'reason' => 'throttled',
            ], 429);
        }

        $candidate = $request->getQueryParams()['username'] ?? '';
        $result = $this->usernameRegistry->availability(
            is_string($candidate) ? $candidate : '',
            (string) $user->getUserId(),
        );

        return JsonResponseBody::write($response, [
            'available' => $result->available,
            'reason' => $result->reason,
            'username' => $result->username,
        ]);
    }

    #[OA\Post(
        path: '/resources/profile/username',
        operationId: 'usernameClaim',
        summary: 'Claim a canonical username',
        description: 'Validates, inserts the claim, mirrors users.username, audit-logs. Re-submitting the '
            . 'same name is idempotent; a different name is rejected (no self-service rename).',
        tags: ['Username Registry'],
        security: [['idpSession' => []]],
        responses: [new OA\Response(response: 302, description: 'Redirect to identity page, return target, or identity page with error')],
    )]
    public function claim(Request $request, Response $response): Response
    {
        $user = $this->currentUserResolver->resolve();
        if ($user === null) {
            $this->idpLogging->app()->notice('username claim redirect unauthenticated');

            return $response
                ->withHeader('Location', '/auth/login?redirect=' . urlencode('/resources/profile/identity'))
                ->withStatus(302);
        }

        $body = (array) $request->getParsedBody();
        $candidate = isset($body['username']) && is_string($body['username']) ? $body['username'] : '';
        $returnTo = RedirectValidator::sanitizeOrNull(
            isset($body['return_to']) && is_string($body['return_to']) ? $body['return_to'] : null,
        );

        $result = $this->usernameRegistry->claim((string) $user->getUserId(), $candidate);
        $this->idpLogging->app()->info('username claim submitted', [
            'user_uuid' => $user->getUserId(),
            'outcome' => $result->reason,
            'username' => $result->username,
        ]);

        if ($result->ok) {
            $location = $returnTo ?? '/resources/profile/identity?success=username_claimed';

            return $response->withHeader('Location', $location)->withStatus(302);
        }

        if ($result->reason === 'already_claimed') {
            return $response
                ->withHeader('Location', '/resources/profile/identity?error=username_already_claimed')
                ->withStatus(302);
        }

        $error = match ($result->reason) {
            'invalid' => 'username_invalid',
            'unavailable' => 'username_unavailable',
            default => 'username_claim_failed',
        };
        $location = '/resources/profile/identity?error=' . $error;
        if ($returnTo !== null) {
            $location .= '&return=' . rawurlencode($returnTo);
        }

        return $response->withHeader('Location', $location)->withStatus(302);
    }

    private function availabilityThrottled(): bool
    {
        $now = time();
        $windowStart = (int) ($_SESSION['username_availability_window'] ?? 0);
        $count = (int) ($_SESSION['username_availability_count'] ?? 0);
        if ($now - $windowStart >= self::AVAILABILITY_WINDOW_SECONDS) {
            $_SESSION['username_availability_window'] = $now;
            $_SESSION['username_availability_count'] = 1;

            return false;
        }
        if ($count >= self::AVAILABILITY_LIMIT) {
            return true;
        }
        $_SESSION['username_availability_count'] = $count + 1;

        return false;
    }
}
