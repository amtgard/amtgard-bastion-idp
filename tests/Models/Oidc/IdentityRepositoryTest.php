<?php

declare(strict_types=1);

namespace Amtgard\IdP\Tests\Models\Oidc;

use Amtgard\IdP\Tests\Support\PrimaryHomeTestFactory;

use Amtgard\IdP\Models\Oidc\IdentityRepository;
use Amtgard\IdP\Persistence\Client\Entities\UserEntity;
use Amtgard\IdP\Persistence\Client\Repositories\UserRepository;
use Amtgard\IdP\Persistence\Server\Entities\OAuth\OAuthUser;
use OpenIDConnectServer\Repositories\IdentityProviderInterface;
use PHPUnit\Framework\TestCase;

class IdentityRepositoryTest extends TestCase
{
    public function testImplementsIdentityProviderInterface(): void
    {
        $repository = new IdentityRepository($this->createStub(UserRepository::class), PrimaryHomeTestFactory::create());

        $this->assertInstanceOf(IdentityProviderInterface::class, $repository);
    }

    public function testGetUserEntityByIdentifierDelegatesToUserRepository(): void
    {
        $user = OAuthUser::builder()
            ->identifier('uuid-1')
            ->userEntity($this->user())
            ->build();

        $users = $this->createMock(UserRepository::class);
        $users->expects($this->once())
            ->method('getUserEntityById')
            ->with('uuid-1')
            ->willReturn($user);

        $this->assertSame($user, (new IdentityRepository($users, PrimaryHomeTestFactory::create()))->getUserEntityByIdentifier('uuid-1'));
    }

    public function testPublicPrimaryHomeDomainIsAttachedForIdTokenClaims(): void
    {
        $user = OAuthUser::builder()
            ->identifier('uuid-1')
            ->userEntity($this->user())
            ->build();
        $users = $this->createMock(UserRepository::class);
        $users->method('getUserEntityById')->with('uuid-1')->willReturn($user);

        $resolved = (new IdentityRepository(
            $users,
            PrimaryHomeTestFactory::create('rhorho.example.org'),
        ))->getUserEntityByIdentifier('uuid-1');

        $this->assertInstanceOf(OAuthUser::class, $resolved);
        $this->assertSame('rhorho.example.org', $resolved->getClaims()['amtgard_primary_home'] ?? null);
    }

    public function testPrivatePrimaryHomeIsNotAttached(): void
    {
        $user = OAuthUser::builder()
            ->identifier('uuid-1')
            ->userEntity($this->user())
            ->build();
        $users = $this->createMock(UserRepository::class);
        $users->method('getUserEntityById')->with('uuid-1')->willReturn($user);

        $resolved = (new IdentityRepository($users, PrimaryHomeTestFactory::create()))
            ->getUserEntityByIdentifier('uuid-1');

        $this->assertInstanceOf(OAuthUser::class, $resolved);
        $this->assertArrayNotHasKey('amtgard_primary_home', $resolved->getClaims());
    }

    public function testIdentifierIsCastToString(): void
    {
        $users = $this->createMock(UserRepository::class);
        $users->expects($this->once())
            ->method('getUserEntityById')
            ->with('42')
            ->willReturn(null);

        $this->assertNull((new IdentityRepository($users, PrimaryHomeTestFactory::create()))->getUserEntityByIdentifier(42));
    }

    public function testMissingUserReturnsNull(): void
    {
        $users = $this->createMock(UserRepository::class);
        $users->expects($this->once())
            ->method('getUserEntityById')
            ->with('missing')
            ->willReturn(null);

        $this->assertNull((new IdentityRepository($users, PrimaryHomeTestFactory::create()))->getUserEntityByIdentifier('missing'));
    }

    private function user(): UserEntity
    {
        return new class extends UserEntity {
            public function getUserId(): string
            {
                return 'uuid-1';
            }

            public function getEmail(): ?string
            {
                return null;
            }

            public function getFirstName(): ?string
            {
                return null;
            }

            public function getLastName(): ?string
            {
                return null;
            }

            public function getUsername(): ?string
            {
                return null;
            }

            public function getUpdatedAt(): ?\DateTime
            {
                return null;
            }
        };
    }
}
