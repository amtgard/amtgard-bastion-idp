<?php

declare(strict_types=1);

namespace Amtgard\IdP\Controllers\Resource;

use Amtgard\IdP\Middleware\ConfidentialClientAuthMiddleware;
use Amtgard\IdP\Persistence\Server\Entities\Repository\Client;
use Amtgard\IdP\Services\Username\UsernameRegistry;
use Amtgard\IdP\Services\Username\UsernameSearchRateLimiter;
use Amtgard\IdP\Utility\JsonResponseBody;
use Amtgard\IdP\Utility\Log\IdpLogging;
use OpenApi\Attributes as OA;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

/**
 * Global people search for relying parties (hosts tagging
 * people who may not be local members yet), backed by the
 * denormalized user_search_index (key/username/name/email/
 * primary_home, trigger-kept, reconciled by
 * bin/reconcile-user-search-index.php). Server-to-server only:
 * confidential-client Basic credentials via
 * ConfidentialClientCredentialMiddleware (no iam_service
 * requirement; any registered host client may search). Partial
 * prefix match on username, name, or email — email is a search
 * key only and is never returned. Claimed usernames only, with
 * name and the public primary-host domain or null. Minimum
 * 2 chars, at most 10 results, per-client rate limited.
 */
final class ClientUsernameSearchController
{
    public function __construct(
        private readonly UsernameRegistry $usernameRegistry,
        private readonly UsernameSearchRateLimiter $rateLimiter,
        private readonly IdpLogging $logging,
    ) {
    }

    #[OA\Get(
        path: '/resources/client/usernames/search',
        operationId: 'clientSearchUsernames',
        summary: 'Partial-search people by username, name, or email prefix',
        description: 'Confidential-client Basic auth, backed by user_search_index. '
            . 'Claimed usernames only; primary_host is the primary-home '
            . 'domain (always public when set and the host is active) or null. '
            . 'Email is a search key only, never returned.',
        tags: ['Client'],
        security: [['clientBasicAuth' => []]],
        parameters: [
            new OA\Parameter(
                name: 'q',
                in: 'query',
                required: true,
                schema: new OA\Schema(type: 'string', minLength: 2, maxLength: 255)
            ),
        ],
        responses: [
            new OA\Response(response: 200, description: '{usernames: [{username, name, primary_host}]}'),
            new OA\Response(response: 400, description: 'Missing, too short, or invalid prefix'),
            new OA\Response(response: 401, description: 'Confidential client credentials required'),
            new OA\Response(response: 429, description: 'Rate limited'),
        ]
    )]
    public function search(Request $request, Response $response): Response
    {
        /** @var Client|null $client */
        $client = $request->getAttribute(
            ConfidentialClientAuthMiddleware::REQUEST_ATTRIBUTE);
        $clientId = $client?->getIdentifier() ?? 'unknown';

        if (!$this->rateLimiter->allow($clientId)) {
            $this->logging->security()->warning(
                'username search rate limited', ['client_id' => $clientId]);

            return JsonResponseBody::writeError($response, 'rate_limited', 429);
        }

        $q = $request->getQueryParams()['q'] ?? '';
        $rows = $this->usernameRegistry->searchPeople(
            is_string($q) ? $q : '');
        if ($rows === null) {
            return JsonResponseBody::writeError(
                $response, 'q must be a search prefix of at least 2 characters', 400);
        }

        $this->logging->app()->info('username search served', [
            'client_id' => $clientId,
            'count' => count($rows),
        ]);

        return JsonResponseBody::write($response, ['usernames' => $rows]);
    }
}
