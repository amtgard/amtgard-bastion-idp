<?php

declare(strict_types=1);


namespace Amtgard\IdP\Persistence\Client\Entities;

use Amtgard\ActiveRecordOrm\Attribute\EntityOf;
use Amtgard\ActiveRecordOrm\Attribute\Field;
use Amtgard\ActiveRecordOrm\Attribute\PrimaryKey;
use Amtgard\ActiveRecordOrm\Entity\Repository\RepositoryEntity;
use Amtgard\IdP\Persistence\Client\Repositories\UserRepository;
use Amtgard\Traits\Builder\Builder;
use Amtgard\Traits\Builder\Data;
use Amtgard\Traits\Builder\ToBuilder;
use DateTime;

#[EntityOf(UserRepository::class)]
class UserEntity extends RepositoryEntity
{
    use Builder, ToBuilder, Data;

    #[PrimaryKey]
    private int $id;

    #[Field('email')]
    private ?string $email;

    #[Field('first_name')]
    private ?string $firstName;

    #[Field('last_name')]
    private ?string $lastName;

    #[Field('created_at')]
    private ?DateTime $createdAt;

    #[Field('updated_at')]
    private ?DateTime $updatedAt;

    #[Field('username')]
    private ?string $username;

    /** Primary-home preference (design §5): nullable FK to hosts.id. */
    #[Field('primary_host_id')]
    private ?int $primaryHostId = null;

    /** Deprecated: primary home is always public when set; column pinned 'public', never read. */
    #[Field('primary_home_visibility')]
    private ?string $primaryHomeVisibility = 'public';

    #[Field('ork_user_id')]
    private ?int $orkUserId;

    #[Field('user_id')]
    private ?string $userId;

    public function getFullName(): string {
        return $this->firstName . ' ' . $this->lastName;
    }
}