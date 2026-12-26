<?php

declare(strict_types=1);

namespace Amtgard\IdP\Models\Oidc;

use Amtgard\IdP\Persistence\Client\Repositories\UserRepository;
use Amtgard\IdP\Persistence\Server\Entities\OAuth\OAuthUser;
use Amtgard\IdP\Services\Host\PrimaryHome;
use OpenIDConnectServer\Repositories\IdentityProviderInterface;

final class IdentityRepository implements IdentityProviderInterface
{
    public function __construct(
        private readonly UserRepository $userRepository,
        private readonly PrimaryHome $primaryHome,
    ) {
    }

    #[\Override]
    public function getUserEntityByIdentifier($identifier)
    {
        $user = $this->userRepository->getUserEntityById((string) $identifier);
        if ($user instanceof OAuthUser) {
            // Primary-home claim (design §5): always public when
            // set; resolved fresh at token time and attached when a
            // primary host is set + active, so an unset preference
            // or suspended host never reaches the id_token.
            $user->setPrimaryHomeDomain(
                $this->primaryHome->publicClaimDomain((string) $identifier),
            );
        }

        return $user;
    }
}
