<?php

declare(strict_types=1);

namespace Amtgard\IdP\Controllers\Management;

use Amtgard\IdP\Services\Username\UsernameRegistry;
use Amtgard\IdP\Utility\Log\IdpLogging;
use Amtgard\IdP\Utility\Security\CurrentUserResolverInterface;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Twig\Environment as TwigEnvironment;

/**
 * Admin username registry management (design §3.3): searchable claims list,
 * rename (tombstone + claim), reserve/release. Gated by
 * LocalAdminUserMiddleware + CSRF, same pattern as /management/clients.
 * Admins see real statuses; the collapsed unavailable reason is only for
 * the self-service surface.
 */
final class UsernameManagementController
{
    public function __construct(
        private readonly TwigEnvironment $twig,
        private readonly CurrentUserResolverInterface $currentUserResolver,
        private readonly UsernameRegistry $usernameRegistry,
        private readonly IdpLogging $idpLogging,
    ) {
    }

    public function listUsernames(Request $request, Response $response): Response
    {
        $actor = $this->currentUserResolver->resolve();
        if ($actor === null) {
            $this->idpLogging->security()->warning('username management rejected', [
                'reason' => 'unauthenticated',
            ]);

            return $response->withHeader('Location', '/resources/profile')->withStatus(302);
        }

        $params = $request->getQueryParams();
        $query = isset($params['q']) && is_string($params['q']) ? $params['q'] : '';
        $claims = $this->usernameRegistry->search($query);
        $this->idpLogging->audit()->info('username management list served', [
            'actor_uuid' => $actor->getUserId(),
            'query' => $query,
            'count' => count($claims),
        ]);

        $response->getBody()->write($this->twig->render('management/usernames.twig', [
            'claims' => $claims,
            'query' => $query,
            'error' => $params['error'] ?? null,
            'success' => $params['success'] ?? null,
        ]));

        return $response;
    }

    public function rename(Request $request, Response $response, string $username): Response
    {
        $actor = $this->currentUserResolver->resolve();
        if ($actor === null) {
            $this->idpLogging->security()->warning('username rename rejected', [
                'reason' => 'unauthenticated',
            ]);

            return $response->withHeader('Location', '/resources/profile')->withStatus(302);
        }

        $body = (array) $request->getParsedBody();
        $result = $this->usernameRegistry->adminRename(
            (string) $actor->getUserId(),
            $username,
            self::bodyString($body, 'new_username'),
            self::bodyString($body, 'note'),
        );
        $this->idpLogging->audit()->info('username rename submitted', [
            'actor_uuid' => $actor->getUserId(),
            'outcome' => $result->reason,
            'username' => $result->username,
        ]);

        return $this->redirectToList($response, $result->ok, 'username_renamed', $result->reason);
    }

    public function reserve(Request $request, Response $response): Response
    {
        $actor = $this->currentUserResolver->resolve();
        if ($actor === null) {
            $this->idpLogging->security()->warning('username reserve rejected', [
                'reason' => 'unauthenticated',
            ]);

            return $response->withHeader('Location', '/resources/profile')->withStatus(302);
        }

        $body = (array) $request->getParsedBody();
        $result = $this->usernameRegistry->reserve(
            (string) $actor->getUserId(),
            self::bodyString($body, 'username'),
            self::bodyString($body, 'note'),
        );
        $this->idpLogging->audit()->info('username reserve submitted', [
            'actor_uuid' => $actor->getUserId(),
            'outcome' => $result->reason,
            'username' => $result->username,
        ]);

        return $this->redirectToList($response, $result->ok, 'username_reserved', $result->reason);
    }

    public function release(Request $request, Response $response, string $username): Response
    {
        $actor = $this->currentUserResolver->resolve();
        if ($actor === null) {
            $this->idpLogging->security()->warning('username release rejected', [
                'reason' => 'unauthenticated',
            ]);

            return $response->withHeader('Location', '/resources/profile')->withStatus(302);
        }

        $body = (array) $request->getParsedBody();
        $result = $this->usernameRegistry->release(
            (string) $actor->getUserId(),
            $username,
            self::bodyString($body, 'note'),
        );
        $this->idpLogging->audit()->info('username release submitted', [
            'actor_uuid' => $actor->getUserId(),
            'outcome' => $result->reason,
            'username' => $result->username,
        ]);

        return $this->redirectToList($response, $result->ok, 'username_released', $result->reason);
    }

    private function redirectToList(Response $response, bool $ok, string $success, string $reason): Response
    {
        $location = $ok
            ? '/management/usernames?success=' . $success
            : '/management/usernames?error=' . rawurlencode($reason);

        return $response->withHeader('Location', $location)->withStatus(302);
    }

    /** @param array<string, mixed> $body */
    private static function bodyString(array $body, string $key): string
    {
        return isset($body[$key]) && is_string($body[$key]) ? $body[$key] : '';
    }
}
