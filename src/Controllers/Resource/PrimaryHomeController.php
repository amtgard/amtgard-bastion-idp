<?php

declare(strict_types=1);

namespace Amtgard\IdP\Controllers\Resource;

use Amtgard\IdP\Services\Host\PrimaryHome;
use Amtgard\IdP\Utility\Log\IdpLogging;
use Amtgard\IdP\Utility\Security\CurrentUserResolverInterface;
use Amtgard\IdP\Utility\Security\RedirectValidator;
use OpenApi\Attributes as OA;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

/**
 * Primary-home preference edit (identity registry design §5). Session
 * auth via LocalIdpAuthMiddleware; CSRF on the POST. Routing/discovery
 * only: this grants no membership or rights in the chosen host, and
 * the domain is emitted as a claim only when visibility is public.
 */
final class PrimaryHomeController
{
    public function __construct(
        private readonly CurrentUserResolverInterface $currentUserResolver,
        private readonly PrimaryHome $primaryHome,
        private readonly IdpLogging $idpLogging,
    ) {
    }

    #[OA\Post(
        path: '/resources/profile/primary-home',
        operationId: 'primaryHomeUpdate',
        summary: 'Set or clear the primary-home preference',
        description: 'Select an active host or clear the preference, with private/public visibility. '
            . 'Public emits the amtgard_primary_home claim (host domain) in id_token/userinfo; '
            . 'private is stored-only. No membership or rights are conferred.',
        tags: ['Host Registry'],
        security: [['idpSession' => []]],
        responses: [new OA\Response(response: 302, description: 'Redirect to identity page with success/error banner')],
    )]
    public function update(Request $request, Response $response): Response
    {
        $user = $this->currentUserResolver->resolve();
        if ($user === null) {
            $this->idpLogging->app()->notice('primary home update redirect unauthenticated');

            return $response->withHeader('Location', '/auth/login')->withStatus(302);
        }

        $body = (array) $request->getParsedBody();
        $returnTo = RedirectValidator::sanitizeOrNull(
            isset($body['return_to']) && is_string($body['return_to']) ? $body['return_to'] : null,
        );
        $rawHostId = $body['primary_host_id'] ?? '';
        if (!is_string($rawHostId) && !is_int($rawHostId)) {
            return $this->invalid($response, (string) $user->getUserId(), $returnTo);
        }
        $rawHostId = trim((string) $rawHostId);
        if ($rawHostId !== '' && !ctype_digit($rawHostId)) {
            return $this->invalid($response, (string) $user->getUserId(), $returnTo);
        }
        $primaryHostId = $rawHostId === '' ? null : (int) $rawHostId;
        $visibility = isset($body['primary_home_visibility']) && is_string($body['primary_home_visibility'])
            ? $body['primary_home_visibility']
            : '';

        $result = $this->primaryHome->update((string) $user->getUserId(), $primaryHostId, $visibility);
        $this->idpLogging->app()->info('primary home update submitted', [
            'user_uuid' => $user->getUserId(),
            'outcome' => $result->reason,
            'primary_host_id' => $result->primaryHostId,
            'visibility' => $result->visibility,
        ]);

        if ($result->ok) {
            return $response
                ->withHeader('Location', $this->identityLocation('success', 'primary_home_' . $result->reason, $returnTo))
                ->withStatus(302);
        }

        return $response
            ->withHeader('Location', $this->identityLocation('error', 'primary_home_' . $result->reason, $returnTo))
            ->withStatus(302);
    }

    private function invalid(Response $response, string $userUuid, ?string $returnTo = null): Response
    {
        $this->idpLogging->app()->warning('primary home update rejected', [
            'user_uuid' => $userUuid,
            'outcome' => 'invalid_host_id',
        ]);

        return $response
            ->withHeader('Location', $this->identityLocation('error', 'primary_home_invalid', $returnTo))
            ->withStatus(302);
    }

    private function identityLocation(string $kind, string $code, ?string $returnTo): string
    {
        $location = '/resources/profile/identity?' . $kind . '=' . $code;
        if ($returnTo !== null) {
            $location .= '&return=' . rawurlencode($returnTo);
        }

        return $location;
    }
}
