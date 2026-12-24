<?php

declare(strict_types=1);

namespace Amtgard\IdP\Controllers;

use Amtgard\IdP\Services\Host\HostRegistryDocument;
use Amtgard\IdP\Utility\Log\IdpLogging;
use OpenApi\Attributes as OA;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

/**
 * Public signed host-registry document (identity registry design
 * §4.3). No auth: it is a directory, and admin contacts in it are
 * role addresses. The body is a JWS compact
 * (Content-Type: application/jose); there is no unsigned variant, so
 * consumers cannot skip verification. ETag is the registry serial;
 * If-None-Match with the current serial answers 304. Because exp is
 * iat+24h while the ETag tracks only the serial, consumers must
 * refetch unconditionally once their cached copy nears exp (see
 * docs/host-registry-consumer.md).
 */
final class HostRegistryDocumentController
{
    private const CACHE_CONTROL = 'public, max-age=300';

    public function __construct(
        private readonly HostRegistryDocument $document,
        private readonly IdpLogging $logging,
    ) {
    }

    #[OA\Get(
        path: '/.well-known/amtgard-host-registry.json',
        operationId: 'amtgardHostRegistry',
        tags: ['Host Registry'],
        summary: 'Signed host registry document',
        description: 'Public JWS compact (typ amtgard-host-registry+jwt, '
            . 'aud amtgard-host-registry) signed with the IDP key; verify '
            . 'against /.well-known/jwks.json. Payload: iss, aud, serial, '
            . 'iat, exp (iat+24h), hosts[] with active/suspended/removed '
            . 'entries (pending excluded). ETag is the quoted serial; '
            . 'If-None-Match answers 304. No unsigned variant.',
        responses: [
            new OA\Response(
                response: 200,
                description: 'JWS compact signed registry document',
                headers: [
                    new OA\Header(
                        header: 'Cache-Control',
                        schema: new OA\Schema(type: 'string', example: 'public, max-age=300')
                    ),
                    new OA\Header(
                        header: 'ETag',
                        schema: new OA\Schema(type: 'string', example: '"42"')
                    ),
                ],
                content: new OA\MediaType(mediaType: 'application/jose')
            ),
            new OA\Response(response: 304, description: 'Serial unchanged (If-None-Match)'),
        ]
    )]
    public function show(Request $request, Response $response): Response
    {
        $built = $this->document->build();
        $etag = $built['etag'];

        if ($this->ifNoneMatchMatches($request->getHeaderLine('If-None-Match'), $etag)) {
            $this->logging->audit()->info('host registry document decision', [
                'action' => 'serve',
                'outcome' => 'not_modified',
                'serial' => $built['serial'],
            ]);

            return $response
                ->withStatus(304)
                ->withHeader('Cache-Control', self::CACHE_CONTROL)
                ->withHeader('ETag', $etag);
        }

        $this->logging->audit()->info('host registry document decision', [
            'action' => 'serve',
            'outcome' => 'served',
            'serial' => $built['serial'],
            'conditional' => $request->getHeaderLine('If-None-Match') !== '',
        ]);

        $response->getBody()->write($built['jws']);

        return $response
            ->withHeader('Content-Type', 'application/jose')
            ->withHeader('Cache-Control', self::CACHE_CONTROL)
            ->withHeader('ETag', $etag);
    }

    /**
     * RFC 9110 If-None-Match for GET: a comma list of entity tags
     * (weak validators compare equal) or "*" matches any current
     * representation.
     */
    private function ifNoneMatchMatches(string $header, string $etag): bool
    {
        if (trim($header) === '') {
            return false;
        }
        foreach (explode(',', $header) as $candidate) {
            $candidate = trim($candidate);
            if ($candidate === '*') {
                return true;
            }
            if (str_starts_with($candidate, 'W/')) {
                $candidate = substr($candidate, 2);
            }
            if ($candidate === $etag) {
                return true;
            }
        }

        return false;
    }
}
