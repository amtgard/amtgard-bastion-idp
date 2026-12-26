<?php
declare(strict_types=1);

use Amtgard\IdP\Controllers\Api\ApiController;
use Amtgard\IdP\Controllers\Client\AuthController;
use Amtgard\IdP\Controllers\Client\ConnectController;
use Amtgard\IdP\Controllers\Client\AppleAuthController;
use Amtgard\IdP\Controllers\Client\FacebookAuthController;
use Amtgard\IdP\Utility\AppleLoginFeature;
use Amtgard\IdP\Controllers\Client\GoogleAuthController;
use Amtgard\IdP\Controllers\HomeController;
use Amtgard\IdP\Controllers\HostRegistryDocumentController;
use Amtgard\IdP\Controllers\PolicyController;
use Amtgard\IdP\Controllers\Resource\ClientPolicyClaimsController;
use Amtgard\IdP\Controllers\Resource\ClientServiceFormatController;
use Amtgard\IdP\Controllers\Resource\ClientUserLookupController;
use Amtgard\IdP\Controllers\Resource\ClientUsernameSearchController;
use Amtgard\IdP\Controllers\Resource\ClientUserMetadataController;
use Amtgard\IdP\Controllers\Resource\LogsController;
use Amtgard\IdP\Controllers\Resource\LowLatencyController;
use Amtgard\IdP\Controllers\Server\OAuth\DiscoveryController;
use Amtgard\IdP\Controllers\Server\OAuth\OidcUserInfoController;
use Amtgard\IdP\Controllers\Server\OAuth2ServerController;
use Amtgard\IdP\Controllers\Management\ClientAccessController;
use Amtgard\IdP\Controllers\Management\ManagementController;
use Amtgard\IdP\Controllers\Management\HostManagementController;
use Amtgard\IdP\Controllers\Management\UsernameManagementController;
use Amtgard\IdP\Controllers\Resource\PrimaryHomeController;
use Amtgard\IdP\Controllers\Resource\UsernameController;
use Amtgard\IdP\Controllers\Resource\OrkAccountUnlinkController;
use Amtgard\IdP\Controllers\Resource\OrkIntegrationController;
use Amtgard\IdP\Controllers\Resource\ResourcesController;
use Amtgard\IdP\Controllers\SwaggerController;
use Amtgard\IdP\Controllers\VersionController;
use Amtgard\IdP\Middleware\LocalAdminUserMiddleware;
use Amtgard\IdP\Middleware\LocalIdpAuthMiddleware;
use Amtgard\IdP\Middleware\ClientRestrictedAuthMiddleware;
use Amtgard\IdP\Middleware\ConfidentialClientAuthMiddleware;
use Amtgard\IdP\Middleware\ConfidentialClientCredentialMiddleware;
use Amtgard\IdP\Middleware\ConfidentialClientBasicAuthMiddleware;
use Amtgard\IdP\Middleware\OAuthAccessTokenElevationMiddleware;
use Amtgard\IdP\Middleware\CsrfMiddleware;
use Amtgard\IdP\Middleware\ManagementMiddleware;
use Amtgard\IdP\Middleware\CachedJwtLocalIdpAuthMiddleware;
use Amtgard\IdP\Middleware\LogReaderAuthorizationMiddleware;
use Slim\App;
use Slim\Routing\RouteCollectorProxy;

return function (App $app) {
    // Home page
    $app->get('/', [HomeController::class, 'index'])->setName('home');
    $app->get('/version', [VersionController::class, 'index'])->setName('version');

    // Policy pages
    $app->get('/privacy-policy', [PolicyController::class, 'privacyPolicy'])->setName('policy.privacy');
    $app->get('/data-deletion', [PolicyController::class, 'dataDeletion'])->setName('policy.data_deletion');
    $app->get('/terms-of-service', [PolicyController::class, 'termsOfService'])->setName('policy.terms');

    $app->get('/.well-known/openid-configuration', [DiscoveryController::class, 'openidConfiguration'])
        ->setName('oidc.discovery');
    $app->get('/.well-known/jwks.json', [DiscoveryController::class, 'jwks'])
        ->setName('oidc.jwks');
    // Public signed host registry (design §4.3): JWS compact, no auth,
    // no unsigned variant. ETag is the registry serial.
    $app->get('/.well-known/amtgard-host-registry.json', [HostRegistryDocumentController::class, 'show'])
        ->setName('host_registry.document');

    // Swagger
    $app->get('/swagger', [SwaggerController::class, 'documentation'])->setName('swagger.documentation');
    $app->get('/openapi.json', [SwaggerController::class, 'openapi'])->setName('swagger.openapi');

    // Docsify
    $app->get('/docs[/]', [SwaggerController::class, 'docsify'])->setName('swagger.docsify');
    $app->get('/docs/readme.md', [SwaggerController::class, 'docsifyContent'])->setName('swagger.docsify_content');
    $app->get('/docs/README.md', [SwaggerController::class, 'docsifyContent'])->setName('swagger.docsify_content_upper');

    $app->group('/api', function (RouteCollectorProxy $group) {
        $group->post('/is_authorized', [ApiController::class, 'isAuthorized'])->setName('api.is_authorized');
    });

    $app->group('/resources', function (RouteCollectorProxy $group) {
        $group->get('/validate', [LowLatencyController::class, 'validate'])
            ->setName('resources.validate');

        // UserRepository info endpoint (protected by access access_token)
        $group->get('/userinfo', [ResourcesController::class, 'userInfo'])
            ->add(CachedJwtLocalIdpAuthMiddleware::class)
            ->setName('resources.userinfo');

        $group->get('/profile', [ResourcesController::class, 'profile'])
            ->add(LocalIdpAuthMiddleware::class)
            ->setName('resources.profile');

        $group->get('/clients', [ClientAccessController::class, 'listClients'])
            ->add(LocalIdpAuthMiddleware::class)
            ->setName('resources.clients');

        $group->post('/clients/{id}/redirect', [ClientAccessController::class, 'updateRedirect'])
            ->add(CsrfMiddleware::class)
            ->add(LocalIdpAuthMiddleware::class)
            ->setName('resources.clients.redirect');

        $group->get('/authorizations', [ResourcesController::class, 'authorizations'])
            ->add(ClientRestrictedAuthMiddleware::class)
            ->setName('resources.authorizations');

        $group->get('/profile/ork-usernames', [ResourcesController::class, 'searchOrkUsernames'])
            ->add(LocalIdpAuthMiddleware::class)
            ->setName('resources.profile.ork_usernames');

        // Canonical username + primary home secondary page; the
        // URL-addressable integration target (deep-link with
        // ?return=<internal target> to resume after a claim).
        $group->get('/profile/identity', [UsernameController::class, 'showIdentityPage'])
            ->add(LocalIdpAuthMiddleware::class)
            ->setName('resources.profile.identity');

        $group->get('/profile/username', [UsernameController::class, 'showClaimPage'])
            ->add(LocalIdpAuthMiddleware::class)
            ->setName('resources.profile.username');

        $group->get('/profile/username/availability', [UsernameController::class, 'availability'])
            ->add(LocalIdpAuthMiddleware::class)
            ->setName('resources.profile.username.availability');

        $group->post('/profile/username', [UsernameController::class, 'claim'])
            ->add(CsrfMiddleware::class)
            ->add(LocalIdpAuthMiddleware::class)
            ->setName('resources.profile.username.claim');

        $group->post('/profile/primary-home', [PrimaryHomeController::class, 'update'])
            ->add(CsrfMiddleware::class)
            ->add(LocalIdpAuthMiddleware::class)
            ->setName('resources.profile.primary_home');

        $group->post('/profile/link-ork', [ResourcesController::class, 'linkOrkAccount'])
            ->add(CsrfMiddleware::class)
            ->add(ClientRestrictedAuthMiddleware::class)
            ->setName('resources.profile.link_ork');

        $group->post('/profile/link-ork-code-mail', [ResourcesController::class, 'sendOrkLinkCode'])
            ->add(CsrfMiddleware::class)
            ->add(ClientRestrictedAuthMiddleware::class)
            ->setName('resources.profile.link_ork_code_mail');

        $group->get('/profile/link-ork/magic', [ResourcesController::class, 'completeOrkMagicLink'])
            ->add(LocalIdpAuthMiddleware::class)
            ->setName('resources.profile.link_ork_magic');

        // Future ORK possession flow. Today's profile form still posts username
        // and password to link-ork. ORK calls this once Login/claim_ork exists.
        $group->post('/profile/link-ork-code', [ResourcesController::class, 'startOrkCodeClaim'])
            ->add(CsrfMiddleware::class)
            ->add(ClientRestrictedAuthMiddleware::class)
            ->setName('resources.profile.link_ork_code');

        $group->post('/profile/email/start', [ResourcesController::class, 'startEmailMigration'])
            ->add(CsrfMiddleware::class)
            ->add(LocalIdpAuthMiddleware::class)
            ->setName('resources.profile.email.start');

        $group->post('/profile/email/confirm', [ResourcesController::class, 'confirmEmailMigration'])
            ->add(CsrfMiddleware::class)
            ->add(LocalIdpAuthMiddleware::class)
            ->setName('resources.profile.email.confirm');

        $group->post('/profile/email/commit', [ResourcesController::class, 'commitEmailMigration'])
            ->add(CsrfMiddleware::class)
            ->add(LocalIdpAuthMiddleware::class)
            ->setName('resources.profile.email.commit');

        $group->post('/profile/refresh-ork', [ResourcesController::class, 'refreshOrkAccount'])
            ->add(CsrfMiddleware::class)
            ->add(ClientRestrictedAuthMiddleware::class)
            ->setName('resources.profile.refresh_ork');

        $group->post('/profile/unlink-ork', [OrkAccountUnlinkController::class, 'unlinkFromProfile'])
            ->add(CsrfMiddleware::class)
            ->add(ClientRestrictedAuthMiddleware::class)
            ->setName('resources.profile.unlink_ork');

        $group->post('/profile/revoke', [ResourcesController::class, 'revokeAuthorization'])
            ->add(CsrfMiddleware::class)
            ->add(ClientRestrictedAuthMiddleware::class)
            ->setName('resources.profile.revoke');

        // Server-to-server: ORK calls this to mirror a successful local link write
        // into the IDP. Basic auth against the confidential-client credentials.
        $group->post('/ork/validate-send-nonce', [OrkIntegrationController::class, 'validateSendNonce'])
            ->add(ConfidentialClientBasicAuthMiddleware::class)
            ->setName('resources.ork.validate_send_nonce');

        $group->post('/link-ork-profile', [ResourcesController::class, 'linkOrkProfile'])
            ->add(ConfidentialClientBasicAuthMiddleware::class)
            ->setName('resources.link_ork_profile');

        $group->post('/unlink-ork-profile', [OrkAccountUnlinkController::class, 'unlinkOrkProfile'])
            ->add(ConfidentialClientBasicAuthMiddleware::class)
            ->setName('resources.unlink_ork_profile');
            
        $group->get('/jwt', [ResourcesController::class, 'getJwt'])
            ->add(OAuthAccessTokenElevationMiddleware::class)
            ->setName('resources.jwt');

        $group->post('/client/policy-claims', [ClientPolicyClaimsController::class, 'addPolicyClaim'])
            ->add(ConfidentialClientAuthMiddleware::class)
            ->setName('resources.client.policy_claims.add');

        $group->delete('/client/policy-claims', [ClientPolicyClaimsController::class, 'deletePolicyClaim'])
            ->add(ConfidentialClientAuthMiddleware::class)
            ->setName('resources.client.policy_claims.delete');

        $group->get('/client/policy-claims/{idp_user_id}', [ClientPolicyClaimsController::class, 'listPolicyClaims'])
            ->add(ConfidentialClientAuthMiddleware::class)
            ->setName('resources.client.policy_claims.list');

        $group->get('/client/users/by-email', [ClientUserLookupController::class, 'resolveUserByEmail'])
            ->add(ConfidentialClientAuthMiddleware::class)
            ->setName('resources.client.users.by_email');

        // Global canonical-username prefix search for host tagging:
        // confidential-client credentials only (no iam_service), claimed
        // names + public primary host, no PII. See
        // docs/username-search-api.md.
        $group->get('/client/usernames/search', [ClientUsernameSearchController::class, 'search'])
            ->add(ConfidentialClientCredentialMiddleware::class)
            ->setName('resources.client.usernames.search');

        $group->put('/client/user-metadata', [ClientUserMetadataController::class, 'upsertUserMetadata'])
            ->add(ConfidentialClientAuthMiddleware::class)
            ->setName('resources.client.user_metadata.upsert');

        $group->get('/client/user-metadata/{idp_user_id}', [ClientUserMetadataController::class, 'getUserMetadata'])
            ->add(ConfidentialClientAuthMiddleware::class)
            ->setName('resources.client.user_metadata.get');

        $group->delete('/client/user-metadata/{idp_user_id}', [ClientUserMetadataController::class, 'deleteUserMetadata'])
            ->add(ConfidentialClientAuthMiddleware::class)
            ->setName('resources.client.user_metadata.delete');

        $group->get('/client/service-format', [ClientServiceFormatController::class, 'getServiceFormat'])
            ->add(ConfidentialClientCredentialMiddleware::class)
            ->setName('resources.client.service_format.get');

        $group->post('/client/service-format', [ClientServiceFormatController::class, 'createServiceFormat'])
            ->add(ConfidentialClientAuthMiddleware::class)
            ->setName('resources.client.service_format.create');

        $group->put('/client/service-format', [ClientServiceFormatController::class, 'replaceServiceFormat'])
            ->add(ConfidentialClientAuthMiddleware::class)
            ->setName('resources.client.service_format.replace');

        $group->get('/logs/trace', [LogsController::class, 'traceSearch'])
            ->add(LogReaderAuthorizationMiddleware::class)
            ->add(CachedJwtLocalIdpAuthMiddleware::class)
            ->setName('resources.logs.trace');

        $group->get('/logs/trace/{request_id}', [LogsController::class, 'traceByRequestId'])
            ->add(LogReaderAuthorizationMiddleware::class)
            ->add(CachedJwtLocalIdpAuthMiddleware::class)
            ->setName('resources.logs.trace.request');

        $group->get('/logs/errors', [LogsController::class, 'errorSearch'])
            ->add(LogReaderAuthorizationMiddleware::class)
            ->add(CachedJwtLocalIdpAuthMiddleware::class)
            ->setName('resources.logs.errors');

        $group->get('/logs/stats', [LogsController::class, 'stats'])
            ->add(LogReaderAuthorizationMiddleware::class)
            ->add(CachedJwtLocalIdpAuthMiddleware::class)
            ->setName('resources.logs.stats');

        $group->post('/logs/analyze', [LogsController::class, 'analyze'])
            ->add(LogReaderAuthorizationMiddleware::class)
            ->add(CachedJwtLocalIdpAuthMiddleware::class)
            ->setName('resources.logs.analyze');
    });

    // Authentication routes
    $app->group('/auth', function (RouteCollectorProxy $group) {
        // Login form
        $group->get('/login', [AuthController::class, 'loginForm'])->setName('auth.login');
        $group->post('/login', [AuthController::class, 'login'])->add(CsrfMiddleware::class);

        // Registration form
        $group->get('/register', [AuthController::class, 'registerForm'])->setName('auth.register');
        $group->post('/register', [AuthController::class, 'register'])->add(CsrfMiddleware::class);

        // Logout
        $group->get('/logout', [AuthController::class, 'logout'])->setName('auth.logout');

        // Social login routes
        $group->get('/google', [GoogleAuthController::class, 'redirectToGoogle'])->setName('auth.google');
        $group->get('/google/callback', [GoogleAuthController::class, 'handleGoogleCallback'])->setName('auth.google.callback');

        $group->get('/facebook', [FacebookAuthController::class, 'redirectToFacebook'])->setName('auth.facebook');
        $group->get('/facebook/callback', [FacebookAuthController::class, 'handleFacebookCallback'])->setName('auth.facebook.callback');

        $group->get('/discord', [\Amtgard\IdP\Controllers\Client\DiscordAuthController::class, 'redirectToDiscord'])->setName('auth.discord');
        $group->get('/discord/callback', [\Amtgard\IdP\Controllers\Client\DiscordAuthController::class, 'handleDiscordCallback'])->setName('auth.discord.callback');

        if (AppleLoginFeature::isEnabled()) {
            $group->get('/apple', [AppleAuthController::class, 'redirectToApple'])->setName('auth.apple');
            $group->post('/apple/callback', [AppleAuthController::class, 'handleAppleCallback'])->setName('auth.apple.callback');
        }

        // Current ORK handoff: login/register. A JWT that also carries challenge_id
        // uses the possession-code form and POST /connect/code.
        $group->get('/connect', [ConnectController::class, 'showConnect'])->setName('auth.connect.show');
        $group->post('/connect/login', [ConnectController::class, 'submitConnectLogin'])->add(CsrfMiddleware::class)->setName('auth.connect.login');
        $group->post('/connect/register', [ConnectController::class, 'submitConnectRegister'])->add(CsrfMiddleware::class)->setName('auth.connect.register');
        $group->post('/connect/code', [ConnectController::class, 'submitConnectCode'])->add(CsrfMiddleware::class)->setName('auth.connect.code');
        $group->get('/connect/complete', [ResourcesController::class, 'completeOrkClaim'])
            ->add(LocalIdpAuthMiddleware::class)
            ->setName('auth.connect.complete');
    });

    // Management routes
    $app->group('/management', function (RouteCollectorProxy $group) {
        $group->get('/cleantokens', [ManagementController::class, 'cleanTokens'])
            ->add(ManagementMiddleware::class)
            ->setName('management.cleantokens');

        $group->get('/clients', [ManagementController::class, 'listClients'])
            ->add(LocalIdpAuthMiddleware::class)
            ->add(LocalAdminUserMiddleware::class)
            ->setName('management.clients');
            
        $group->post('/clients', [ManagementController::class, 'createClient'])
            ->add(CsrfMiddleware::class)
            ->add(LocalIdpAuthMiddleware::class)
            ->add(LocalAdminUserMiddleware::class)
            ->setName('management.clients.create');

        $group->post('/clients/{id}', [ManagementController::class, 'updateClient'])
            ->add(CsrfMiddleware::class)
            ->add(LocalIdpAuthMiddleware::class)
            ->add(LocalAdminUserMiddleware::class)
            ->setName('management.clients.update');

        $group->get('/users/search', [ManagementController::class, 'searchUsers'])
            ->add(LocalIdpAuthMiddleware::class)
            ->add(LocalAdminUserMiddleware::class)
            ->setName('management.users.search');

        $group->post('/clients/{id}/access', [ManagementController::class, 'addClientAccess'])
            ->add(CsrfMiddleware::class)
            ->add(LocalIdpAuthMiddleware::class)
            ->add(LocalAdminUserMiddleware::class)
            ->setName('management.clients.access.add');

        $group->post('/clients/{id}/access/{userId}/delete', [ManagementController::class, 'removeClientAccess'])
            ->add(CsrfMiddleware::class)
            ->add(LocalIdpAuthMiddleware::class)
            ->add(LocalAdminUserMiddleware::class)
            ->setName('management.clients.access.remove');

        $group->get('/usernames', [UsernameManagementController::class, 'listUsernames'])
            ->add(LocalIdpAuthMiddleware::class)
            ->add(LocalAdminUserMiddleware::class)
            ->setName('management.usernames');

        $group->post('/usernames/reserve', [UsernameManagementController::class, 'reserve'])
            ->add(CsrfMiddleware::class)
            ->add(LocalIdpAuthMiddleware::class)
            ->add(LocalAdminUserMiddleware::class)
            ->setName('management.usernames.reserve');

        $group->post('/usernames/{username}/rename', [UsernameManagementController::class, 'rename'])
            ->add(CsrfMiddleware::class)
            ->add(LocalIdpAuthMiddleware::class)
            ->add(LocalAdminUserMiddleware::class)
            ->setName('management.usernames.rename');

        $group->post('/usernames/{username}/release', [UsernameManagementController::class, 'release'])
            ->add(CsrfMiddleware::class)
            ->add(LocalIdpAuthMiddleware::class)
            ->add(LocalAdminUserMiddleware::class)
            ->setName('management.usernames.release');

        $group->get('/hosts', [HostManagementController::class, 'listHosts'])
            ->add(LocalIdpAuthMiddleware::class)
            ->add(LocalAdminUserMiddleware::class)
            ->setName('management.hosts');

        $group->post('/hosts', [HostManagementController::class, 'createHost'])
            ->add(CsrfMiddleware::class)
            ->add(LocalIdpAuthMiddleware::class)
            ->add(LocalAdminUserMiddleware::class)
            ->setName('management.hosts.create');

        $group->post('/hosts/{id:[0-9]+}', [HostManagementController::class, 'updateHost'])
            ->add(CsrfMiddleware::class)
            ->add(LocalIdpAuthMiddleware::class)
            ->add(LocalAdminUserMiddleware::class)
            ->setName('management.hosts.update');
    });

    // OAuth2 server routes
    $app->group('/oauth', function (RouteCollectorProxy $group) {
        // Authorization endpoint
        $group->get('/authorize', [OAuth2ServerController::class, 'authorize'])->setName('oauth.authorize');
        $group->post('/authorize', [OAuth2ServerController::class, 'authorizePost']);

        // access_token endpoint
        $group->post('/token', [OAuth2ServerController::class, 'token'])->setName('oauth.token');

        $group->map(['GET', 'POST'], '/userinfo', [OidcUserInfoController::class, 'userinfo'])
            ->setName('oauth.userinfo');

        // access_token endpoint
        $group->map(['GET', 'POST'], '/approve', [OAuth2ServerController::class, 'approve'])->add(CsrfMiddleware::class)->setName('oauth.approve');

    });
};