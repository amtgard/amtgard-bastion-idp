<?php

declare(strict_types=1);

namespace Amtgard\IdP\Tests\Persistence;

use Amtgard\ActiveRecordOrm\Entity\Policy\RepositoryPolicy;
use Amtgard\ActiveRecordOrm\EntityManager;
use Amtgard\ActiveRecordOrm\Interface\DataAccessPolicy;
use Amtgard\ActiveRecordOrm\RecordSet;
use Amtgard\ActiveRecordOrm\Repository\Database;
use Amtgard\ActiveRecordOrm\Schema\FieldDefinition;
use Amtgard\ActiveRecordOrm\Schema\FieldType;
use Amtgard\ActiveRecordOrm\Schema\TableSchema;
use Amtgard\IdP\Persistence\Client\Entities\UserEntity;
use Amtgard\IdP\Persistence\Client\Entities\UserLoginEntity;
use Amtgard\IdP\Persistence\Client\Repositories\SyntheticSeedStore;
use Amtgard\IdP\Persistence\Client\Repositories\UserLoginRepository;
use Amtgard\IdP\Persistence\Client\Repositories\UserRepository;
use Amtgard\IdP\Persistence\Server\Entities\Repository\Client;
use Amtgard\IdP\Persistence\Server\Repositories\ClientRepository;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * Identity registry M7: synthetic seed storage over the existing
 * repositories (design §7) — user lookup/create, password
 * create/rotate/unchanged, policy-claim count, client shape/save.
 */
final class SyntheticSeedStoreTest extends TestCase
{
    private UserRepository $users;
    private UserLoginRepository $logins;
    private ClientRepository $clients;
    private Database $database;
    private SyntheticSeedStore $store;

    protected function setUp(): void
    {
        // Real EM over mocked storage, as in ManagementControllerTest:
        // entity builders need a registered table mapper.
        $dataAccessPolicy = $this->createMock(DataAccessPolicy::class);
        $dataAccessPolicy->method('applyTableSchemaPolicy')->willReturn(new class extends TableSchema {
            public function __construct()
            {
                $this->tableName = 'clients';
                $string = static fn (string $name): FieldDefinition =>
                    FieldDefinition::builder()->name($name)->type(FieldType::STRING)->build();
                $bool = static fn (string $name): FieldDefinition =>
                    FieldDefinition::builder()->name($name)->type(FieldType::BOOL)->build();
                $this->fields = [
                    'id' => FieldDefinition::builder()->name('id')->type(FieldType::INTEGER)->build(),
                    'client_id' => $string('client_id'),
                    'client_secret' => $string('client_secret'),
                    'name' => $string('name'),
                    'redirect_uri' => $string('redirect_uri'),
                    'is_confidential' => $bool('is_confidential'),
                    'is_dev' => $bool('is_dev'),
                    'requires_username_claim' => $bool('requires_username_claim'),
                    'iam_service' => $string('iam_service'),
                    'iam_service_format' => $string('iam_service_format'),
                    'email' => $string('email'),
                    'first_name' => $string('first_name'),
                    'last_name' => $string('last_name'),
                    'username' => $string('username'),
                    'user_id' => $string('user_id'),
                    'password' => $string('password'),
                    'provider_id' => $string('provider_id'),
                    'type' => $string('type'),
                    'avatar_url' => $string('avatar_url'),
                    'refresh_token' => $string('refresh_token'),
                    'primary_home_visibility' => $string('primary_home_visibility'),
                ];
                $this->primaryKey = FieldDefinition::builder()
                    ->name('id')->type(FieldType::INTEGER)->build();
            }
        });
        EntityManager::configure(
            EntityManager::builder()
                ->database($this->createMock(Database::class))
                ->dataAccessPolicy($dataAccessPolicy)
                ->repositoryPolicy($this->createMock(RepositoryPolicy::class))
                ->build(),
            true,
        );

        $this->users = $this->createMock(UserRepository::class);
        $this->logins = $this->createMock(UserLoginRepository::class);
        $this->clients = $this->createMock(ClientRepository::class);
        $this->database = $this->createMock(Database::class);
        $this->store = new SyntheticSeedStore(
            $this->users,
            $this->logins,
            $this->clients,
            $this->database,
        );
    }

    private function userEntity(): UserEntity
    {
        return UserEntity::builder()
            ->id(42)
            ->email('synthetic@example.invalid')
            ->firstName('Synthetic')
            ->lastName('Gate')
            ->userId('synthetic-uuid')
            ->build();
    }

    public function testFindAndCreateUserShapes(): void
    {
        $this->users->method('getUserByEmail')
            ->willReturnOnConsecutiveCalls(null, $this->userEntity());
        $this->assertNull($this->store->findUserByEmail('synthetic@example.invalid'));
        $this->assertSame(
            ['db_id' => 42, 'uuid' => 'synthetic-uuid'],
            $this->store->findUserByEmail('synthetic@example.invalid'),
        );

        $this->users->expects($this->once())
            ->method('createLocalUser')
            ->with('synthetic@example.invalid', 'Synthetic', 'Gate')
            ->willReturn($this->userEntity());
        $this->assertSame(
            ['db_id' => 42, 'uuid' => 'synthetic-uuid'],
            $this->store->createUser('synthetic@example.invalid', 'Synthetic', 'Gate'),
        );
    }

    public function testUpsertPasswordCreatedUnchangedRotated(): void
    {
        $user = $this->userEntity();
        $this->users->method('findUserById')->with(42)->willReturn($user);

        $login = UserLoginEntity::builder()
            ->password(password_hash('gate-password', PASSWORD_DEFAULT))
            ->type('local')
            ->build();
        $this->logins->method('getLoginByUser')
            ->willReturnOnConsecutiveCalls(null, $login, $login);
        $this->logins->expects($this->once())
            ->method('createLocalLogin')
            ->with($user, 'gate-password')
            ->willReturn($login);

        $this->assertSame('created', $this->store->upsertLocalPassword(42, 'gate-password'));
        $this->assertSame('unchanged', $this->store->upsertLocalPassword(42, 'gate-password'));
        $this->assertSame('rotated', $this->store->upsertLocalPassword(42, 'new-password'));
        $this->assertTrue(password_verify('new-password', (string) $login->getPassword()));
    }

    public function testUpsertPasswordMissingUserThrows(): void
    {
        $this->users->method('findUserById')->willReturn(null);
        $this->expectException(RuntimeException::class);
        $this->store->upsertLocalPassword(42, 'gate-password');
    }

    public function testCountPolicyClaims(): void
    {
        $recordSet = $this->createMock(RecordSet::class);
        $recordSet->method('next')->willReturnOnConsecutiveCalls(true, false);
        $recordSet->method('__get')->willReturn('3');
        $this->database->method('execute')->willReturn($recordSet);

        $this->assertSame(3, $this->store->countPolicyClaims(42));
        $this->assertSame(0, $this->store->countPolicyClaims(42));
    }

    public function testFindClientShapeAndMissing(): void
    {
        $client = Client::builder()
            ->identifier('synthetic_gate')
            ->clientSecret('gateSecret123')
            ->name('Synthetic gate (dev only)')
            ->redirectUri('https://idp-dev.amtgard.com/synthetic-gate/callback')
            ->isConfidential(true)
            ->isDev(true)
            ->requiresUsernameClaim(true)
            ->iamService(null)
            ->build();
        $this->clients->method('findClientByIdentifier')
            ->willReturnOnConsecutiveCalls(null, $client);

        $this->assertNull($this->store->findClient('synthetic_gate'));
        $this->assertSame([
            'identifier' => 'synthetic_gate',
            'secret' => 'gateSecret123',
            'name' => 'Synthetic gate (dev only)',
            'redirect_uri' => 'https://idp-dev.amtgard.com/synthetic-gate/callback',
            'is_confidential' => true,
            'is_dev' => true,
            'requires_username_claim' => true,
            'iam_service' => null,
        ], $this->store->findClient('synthetic_gate'));

    }

    public function testFindClientIamServiceNormalization(): void
    {
        // Empty-string IAM service from the DB normalizes to null;
        // a real namespace passes through.
        $client = Client::builder()
            ->identifier('synthetic_gate')
            ->clientSecret('gateSecret123')
            ->name('Synthetic gate (dev only)')
            ->redirectUri('https://idp-dev.amtgard.com/synthetic-gate/callback')
            ->isConfidential(true)
            ->isDev(true)
            ->requiresUsernameClaim(true)
            ->iamService('')
            ->build();
        $this->clients->method('findClientByIdentifier')->willReturn($client);
        $this->assertNull($this->store->findClient('synthetic_gate')['iam_service']);
        $client->setIamService('SomeService');
        $this->assertSame('SomeService', $this->store->findClient('synthetic_gate')['iam_service']);
    }

    public function testSaveClientCreatesAndUpdates(): void
    {
        $fields = [
            'identifier' => 'synthetic_gate',
            'secret' => 'gateSecret123',
            'name' => 'Synthetic gate (dev only)',
            'redirect_uri' => 'https://idp-dev.amtgard.com/synthetic-gate/callback',
            'is_confidential' => true,
            'is_dev' => true,
            'requires_username_claim' => true,
            'iam_service' => null,
        ];
        $existing = Client::builder()
            ->identifier('synthetic_gate')
            ->clientSecret('oldSecret')
            ->name('Old name')
            ->redirectUri('https://idp-dev.amtgard.com/old')
            ->isConfidential(false)
            ->isDev(false)
            ->requiresUsernameClaim(false)
            ->iamService('SomeService')
            ->build();
        $this->clients->method('findClientByIdentifier')
            ->willReturnOnConsecutiveCalls(null, $existing);

        $this->store->saveClient($fields);
        $this->store->saveClient($fields);

        $this->assertSame('gateSecret123', $existing->getClientSecret());
        $this->assertSame('Synthetic gate (dev only)', $existing->getName());
        $this->assertSame(
            'https://idp-dev.amtgard.com/synthetic-gate/callback',
            $existing->getRedirectUri(),
        );
        $this->assertNull($existing->getIamServiceFormat());
        $this->assertTrue($existing->getIsConfidential());
        $this->assertTrue($existing->getIsDev());
        $this->assertTrue($existing->getRequiresUsernameClaim());
        $this->assertNull($existing->getIamService());
    }
}
