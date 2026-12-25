<?php

declare(strict_types=1);

namespace Amtgard\IdP\Controllers\Management;

use Amtgard\IdP\Services\Host\HostRegistry;
use Amtgard\IdP\Utility\Log\IdpLogging;
use Amtgard\IdP\Utility\Security\CurrentUserResolverInterface;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Twig\Environment as TwigEnvironment;

/**
 * Admin host registry management (design §4.2): list + create + update
 * incl. status transitions with reason. Gated by
 * LocalAdminUserMiddleware + CSRF, same pattern as /management/clients.
 * Join policy is declared by the host; the registry publishes, does
 * not set it, and grants nothing inside any host.
 */
final class HostManagementController
{
    /** @var list<string> */
    private const FIELDS = [
        'domain', 'display_name', 'community', 'environment', 'status',
        'status_reason', 'join_policy', 'flarum_url', 'matrix_server_name',
        'matrix_homeserver_url', 'mas_issuer', 'element_url',
        'admin_contact', 'client_ids', 'signing_key_fingerprint',
    ];

    public function __construct(
        private readonly TwigEnvironment $twig,
        private readonly CurrentUserResolverInterface $currentUserResolver,
        private readonly HostRegistry $hostRegistry,
        private readonly IdpLogging $idpLogging,
    ) {
    }

    public function listHosts(Request $request, Response $response): Response
    {
        $actor = $this->currentUserResolver->resolve();
        if ($actor === null) {
            $this->idpLogging->security()->warning('host management rejected', [
                'reason' => 'unauthenticated',
            ]);

            return $response->withHeader('Location', '/resources/profile')->withStatus(302);
        }

        $params = $request->getQueryParams();
        $listing = $this->hostRegistry->list();
        $this->idpLogging->audit()->info('host management list served', [
            'actor_uuid' => $actor->getUserId(),
            'count' => count($listing['hosts']),
            'serial' => $listing['serial'],
        ]);

        $response->getBody()->write($this->twig->render('management/hosts.twig', [
            'hosts' => $listing['hosts'],
            'serial' => $listing['serial'],
            'environments' => HostRegistry::ENVIRONMENTS,
            'statuses' => HostRegistry::STATUSES,
            'join_policies' => HostRegistry::JOIN_POLICIES,
            'error' => $params['error'] ?? null,
            'success' => $params['success'] ?? null,
        ]));

        return $response;
    }

    public function createHost(Request $request, Response $response): Response
    {
        $actor = $this->currentUserResolver->resolve();
        if ($actor === null) {
            $this->idpLogging->security()->warning('host create rejected', [
                'reason' => 'unauthenticated',
            ]);

            return $response->withHeader('Location', '/resources/profile')->withStatus(302);
        }

        $result = $this->hostRegistry->create(
            (string) $actor->getUserId(),
            self::bodyInput($request),
        );
        $this->idpLogging->audit()->info('host create submitted', [
            'actor_uuid' => $actor->getUserId(),
            'outcome' => $result->reason,
            'domain' => $result->host['domain'] ?? null,
            'serial' => $result->serial,
        ]);

        return $this->redirectToList($response, $result->ok, 'host_created', $result->reason);
    }

    public function updateHost(Request $request, Response $response, string $id): Response
    {
        $actor = $this->currentUserResolver->resolve();
        if ($actor === null) {
            $this->idpLogging->security()->warning('host update rejected', [
                'reason' => 'unauthenticated',
            ]);

            return $response->withHeader('Location', '/resources/profile')->withStatus(302);
        }

        $result = $this->hostRegistry->update(
            (string) $actor->getUserId(),
            (int) $id,
            self::bodyInput($request),
        );
        $this->idpLogging->audit()->info('host update submitted', [
            'actor_uuid' => $actor->getUserId(),
            'outcome' => $result->reason,
            'host_id' => (int) $id,
            'domain' => $result->host['domain'] ?? null,
            'serial' => $result->serial,
        ]);

        $success = $result->reason === 'unchanged' ? 'host_unchanged' : 'host_updated';

        return $this->redirectToList($response, $result->ok, $success, $result->reason);
    }

    private function redirectToList(Response $response, bool $ok, string $success, string $reason): Response
    {
        $location = $ok
            ? '/management/hosts?success=' . $success
            : '/management/hosts?error=' . rawurlencode($reason);

        return $response->withHeader('Location', $location)->withStatus(302);
    }

    /** @return array<string, string> */
    private static function bodyInput(Request $request): array
    {
        $body = (array) $request->getParsedBody();
        $input = [];
        foreach (self::FIELDS as $field) {
            $input[$field] = isset($body[$field]) && is_string($body[$field]) ? $body[$field] : '';
        }

        return $input;
    }
}
