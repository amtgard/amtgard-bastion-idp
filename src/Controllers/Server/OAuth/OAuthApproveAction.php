<?php

declare(strict_types=1);

namespace Amtgard\IdP\Controllers\Server\OAuth;

use Amtgard\IdP\Persistence\Server\Repositories\UserClientAuthorizationRepository;
use Amtgard\IdP\Utility\Log\IdpLogging;
use Amtgard\Traits\Builder\Builder;
use Amtgard\Traits\Builder\Getter;
use League\OAuth2\Server\Exception\OAuthServerException;
use League\OAuth2\Server\Repositories\ClientRepositoryInterface;
use League\OAuth2\Server\RequestTypes\AuthorizationRequest;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Twig\Environment as TwigEnvironment;

final class OAuthApproveAction
{
    use Builder;
    use Getter;

    private const STEP_APPROVAL = 'Client approval (/oauth/approve)';

    protected ClientRepositoryInterface $clientRepository;

    protected UserClientAuthorizationRepository $userClientAuthorizationRepository;

    protected OAuthSessionAuthRequestStore $authRequestStore;

    protected OAuthFlowErrorRenderer $errorRenderer;

    protected TwigEnvironment $view;

    protected IdpLogging $idpLogging;

    public function handle(Request $request, Response $response): Response
    {
        try {
            if ($request->getMethod() === 'POST') {
                return $this->handlePost($request, $response);
            }

            return $this->renderApprovalForm($request, $response);
        } catch (OAuthServerException $exception) {
            $this->idpLogging->oauth()->error('oauth approve rejected', [
                'oauth_step' => 'approve',
                'http_status' => $exception->getHttpStatusCode(),
            ]);

            return $this->errorRenderer->renderOAuthFlowError(
                $response,
                self::STEP_APPROVAL,
                $exception->getMessage(),
                true,
                $exception->getHint(),
                $exception->getHttpStatusCode()
            );
        } catch (\Throwable $exception) {
            return $this->errorRenderer->renderOAuthFlowError(
                $response,
                self::STEP_APPROVAL,
                'We could not complete client approval. Please try again or contact an administrator.',
                false,
                null,
                500,
                $exception
            );
        }
    }

    private function handlePost(Request $request, Response $response): Response
    {
        $data = (array) $request->getParsedBody();
        $action = $data['action'] ?? null;
        // Callback is never request-supplied (blocker 1): consent
        // always resumes the stored flow at the fixed path.
        $callback = '/oauth/authorize';

        if ($action === 'allow') {
            return $this->handleAllow($response, $callback);
        }

        // Identity registry M3 (design §6): deny after the flow already
        // completed (double-submit, back button) is a no-op. The callback
        // was delivered; clearing state here would only destroy the
        // tombstone that absorbs the duplicate authorize resume.
        if (!$this->authRequestStore->hasAuthRequest() && $this->authRequestStore->completedRecently()) {
            $this->authRequestStore->clearApproval();
            $this->idpLogging->oauth()->info('oauth approve deny after complete', [
                'client_id' => $this->authRequestStore->completedClientId(),
                'action' => 'deny',
                'outcome' => 'noop_already_approved',
            ]);

            return $response
                ->withStatus(302)
                ->withHeader('Location', '/resources/profile?success=already_approved');
        }

        $this->authRequestStore->clearAuthorizationState();
        $this->idpLogging->oauth()->notice('oauth approve denied', [
            'action' => 'deny',
        ]);

        return $response
            ->withStatus(302)
            ->withHeader('Location', '/');
    }

    private function handleAllow(Response $response, string $callback): Response
    {
        $authRequest = $this->authRequestStore->load();

        if ($authRequest === null) {
            // Identity registry M3 (design §6): allow replayed after the
            // flow finalized (tombstone) or after approval was recorded
            // is idempotent — same sanitized callback, no state change.
            // The approval flag is consumed so it can never leak consent
            // into a later flow; the tombstone stays for the duplicate
            // authorize resume that follows the callback.
            if ($this->authRequestStore->completedRecently() || $this->authRequestStore->isApproved()) {
                $this->authRequestStore->clearApproval();
                $this->idpLogging->oauth()->info('oauth approve allow replay', [
                    'client_id' => $this->authRequestStore->completedClientId(),
                    'action' => 'allow',
                    'outcome' => 'already_approved',
                ]);

                return $response
                    ->withStatus(302)
                    ->withHeader('Location', $callback);
            }

            // No live flow and nothing completed: never set the approved
            // flag (it would bypass consent on the next flow).
            $this->idpLogging->oauth()->warning('oauth approve allow incomplete', [
                'client_id' => null,
                'has_session' => $this->authRequestStore->sessionUserId() !== null,
                'outcome' => 'no_auth_request',
            ]);

            return $response
                ->withStatus(302)
                ->withHeader('Location', $callback);
        }

        $sessionUserId = $this->authRequestStore->sessionUserId();
        $requestUserId = $authRequest->getUser()?->getIdentifier();
        if ($sessionUserId === null || $requestUserId === null
                || (string) $requestUserId !== $sessionUserId) {
            // Session user != request user (blocker 2): never record
            // consent; resume authorize, which rebinds to the
            // session user and re-runs claim/consent gates.
            $this->authRequestStore->clearApproval();
            $this->idpLogging->oauth()->warning('oauth approve user mismatch', [
                'client_id' => $authRequest->getClient()->getIdentifier(),
                'outcome' => 'session_user_mismatch',
            ]);

            return $response->withStatus(302)->withHeader('Location', $callback);
        }
        $replay = $this->authRequestStore->isApprovedForRequest($authRequest, $sessionUserId);
        $this->authRequestStore->markApprovedForRequest($authRequest, $sessionUserId);

        $clientId = $authRequest->getClient()->getIdentifier();

        /** @var \Amtgard\IdP\Persistence\Server\Entities\Repository\Client $clientEntity */
        $clientEntity = $this->clientRepository->fetchBy('identifier', $clientId);

        if ($clientEntity) {
            // Insert-ignore semantics in authorize() make a double-allow
            // (or concurrent allows) safe against the unique index.
            $this->userClientAuthorizationRepository->authorize($sessionUserId, $clientEntity->getId());
            $this->idpLogging->oauth()->info('oauth approve allowed', [
                'client_id' => $clientId,
                'user_uuid' => $sessionUserId,
                'action' => 'allow',
                'replay' => $replay,
            ]);
        } else {
            $this->idpLogging->oauth()->warning('oauth approve allow incomplete', [
                'client_id' => $clientId,
                'has_session' => $sessionUserId !== null,
                'replay' => $replay,
            ]);
        }

        return $response
            ->withStatus(302)
            ->withHeader('Location', $callback);
    }

    private function renderApprovalForm(Request $request, Response $response): Response
    {
        // Back-button/retry GET of the approve page after completion:
        // the flow already succeeded, so show the notice instead of
        // re-rendering a consent form for a delivered callback.
        if (!$this->authRequestStore->hasAuthRequest() && $this->authRequestStore->completedRecently()) {
            $this->idpLogging->oauth()->info('oauth approve form replay', [
                'client_id' => $this->authRequestStore->completedClientId(),
                'outcome' => 'already_approved',
            ]);

            return $response
                ->withStatus(302)
                ->withHeader('Location', '/resources/profile?success=already_approved');
        }

        // Render consent from the stored authorization request
        // only (blocker 1): request-supplied client_id/scope/
        // callback must never describe a different flow than the
        // one Allow will consent.
        $authRequest = $this->authRequestStore->load();
        if ($authRequest === null) {
            throw OAuthServerException::invalidRequest('auth_request');
        }
        $sessionUserId = $this->authRequestStore->sessionUserId();
        $requestUserId = $authRequest->getUser()?->getIdentifier();
        if ($sessionUserId === null || $requestUserId === null
                || (string) $requestUserId !== $sessionUserId) {
            return $response->withStatus(302)
                ->withHeader('Location', '/oauth/authorize');
        }
        $clientId = (string) $authRequest->getClient()->getIdentifier();
        $client = $this->clientRepository->getClientEntity($clientId);
        if ($client === null) {
            $this->idpLogging->oauth()->error('oauth approve unknown client', [
                'client_id' => $clientId,
            ]);

            throw OAuthServerException::invalidClient($request);
        }
        $scopes = array_map(
            static fn ($scope): string => (string) $scope->getIdentifier(),
            $authRequest->getScopes()
        );

        $response->getBody()->write(
            $this->view->render('oauth_approve.twig', [
                'client_name' => $client->getName(),
                'scopes' => $scopes,
                'callback' => '/oauth/authorize',
            ])
        );

        return $response;
    }
}
