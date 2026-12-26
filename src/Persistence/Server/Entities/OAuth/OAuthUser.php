<?php

declare(strict_types=1);


namespace Amtgard\IdP\Persistence\Server\Entities\OAuth;

use Amtgard\IdP\Models\Oidc\OidcClaimFactory;
use Amtgard\IdP\Persistence\Client\Entities\UserEntity;
use Amtgard\IdP\Persistence\Server\Entities\SerializationTrait;
use Amtgard\Traits\Builder\Builder;
use Amtgard\Traits\Builder\Data;
use League\OAuth2\Server\Entities\Traits\EntityTrait;
use League\OAuth2\Server\Entities\UserEntityInterface;
use OpenIDConnectServer\Entities\ClaimSetInterface;
use Optional\Optional;
use ReflectionProperty;

class OAuthUser implements UserEntityInterface, ClaimSetInterface
{
    use EntityTrait;
    use Builder, Data;
    use SerializationTrait;

    private UserEntity $userEntity;

    /**
     * Resolved primary-home domain (design §5; always public when
     * set), set by IdentityRepository when a primary host is set
     * and active; null omits the amtgard_primary_home claim.
     */
    private ?string $primaryHomeDomain = null;

    public function attachedUserEntity(): ?UserEntity
    {
        return Optional::of($this)
            ->filter(
                fn (self $user): bool => (new ReflectionProperty(self::class, 'userEntity'))->isInitialized($user)
            )
            ->map(fn (self $user): UserEntity => $user->getUserEntity())
            ->orElse(null);
    }

    public function getClaims(): array
    {
        $user = $this->attachedUserEntity();
        if ($user === null) {
            return [];
        }

        return OidcClaimFactory::fromUser($user, $this->primaryHomeDomain);
    }
}
