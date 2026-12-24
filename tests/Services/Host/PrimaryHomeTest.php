<?php

declare(strict_types=1);

namespace Amtgard\IdP\Tests\Services\Host;

use Amtgard\IdP\Persistence\Client\Repositories\HostRepositoryInterface;
use Amtgard\IdP\Persistence\Client\Repositories\PrimaryHomeRepositoryInterface;
use Amtgard\IdP\Services\Host\PrimaryHome;
use Amtgard\IdP\Tests\Support\CapturedIdpLogging;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** In-memory primary-home preference storage keyed by user UUID. */
final class FakePrimaryHomeRepository implements PrimaryHomeRepositoryInterface
{
    /** @var array<string, array<string, string|int|null>> */
    public array $rows = [];
    public int $writes = 0;

    /** @param array<int, array<string, string|int|null>> $hosts */
    public function __construct(private readonly array $hosts = [])
    {
    }

    public function seed(string $userUuid, ?int $hostId, string $visibility): void
    {
        $host = $hostId === null ? null : ($this->hosts[$hostId] ?? null);
        $this->rows[$userUuid] = [
            'primary_host_id' => $hostId,
            'primary_home_visibility' => $visibility,
            'host_id' => $host['id'] ?? null,
            'domain' => $host['domain'] ?? null,
            'display_name' => $host['display_name'] ?? null,
            'environment' => $host['environment'] ?? null,
            'status' => $host['status'] ?? null,
        ];
    }

    public function preferenceForUser(string $userUuid): ?array
    {
        return $this->rows[$userUuid] ?? null;
    }

    public function updatePreference(string $userUuid, ?int $primaryHostId, string $visibility): void
    {
        $this->writes++;
        $this->seed($userUuid, $primaryHostId, $visibility);
    }
}

/** In-memory host storage for primary-home tests. */
final class FakePrimaryHomeHostRepository implements HostRepositoryInterface
{
    /** @param array<int, array<string, string|int|null>> $rows */
    public function __construct(public array $rows = [])
    {
    }

    public function listHosts(): array
    {
        return array_values($this->rows);
    }

    public function findById(int $id): ?array
    {
        return $this->rows[$id] ?? null;
    }

    public function findByDomain(string $domain): ?array
    {
        foreach ($this->rows as $row) {
            if ($row['domain'] === $domain) {
                return $row;
            }
        }

        return null;
    }

    public function insertHost(array $row): void
    {
    }

    public function updateHost(int $id, array $row): void
    {
    }

    public function incrementSerial(string $updatedAt): int
    {
        return 0;
    }

    public function currentSerial(): int
    {
        return 0;
    }

    public function audit(?string $actorUserId, string $action, string $subject, array $details): void
    {
    }
}

final class PrimaryHomeTest extends TestCase
{
    private const USER = 'user-1';

    private CapturedIdpLogging $capture;
    private FakePrimaryHomeRepository $preferences;
    private FakePrimaryHomeHostRepository $hosts;
    private PrimaryHome $primaryHome;

    /** @return array<int, array<string, string|int|null>> */
    private static function hostRows(): array
    {
        return [
            1 => ['id' => 1, 'domain' => 'rhorho.example.org', 'display_name' => 'Rhorho',
                'environment' => 'staging', 'status' => 'active'],
            2 => ['id' => 2, 'domain' => 'swordknight.example.org', 'display_name' => 'SwordKnight',
                'environment' => 'staging', 'status' => 'active'],
            3 => ['id' => 3, 'domain' => 'pending.example.org', 'display_name' => 'Pending',
                'environment' => 'staging', 'status' => 'pending'],
            4 => ['id' => 4, 'domain' => 'suspended.example.org', 'display_name' => 'Suspended',
                'environment' => 'staging', 'status' => 'suspended'],
            5 => ['id' => 5, 'domain' => 'removed.example.org', 'display_name' => 'Removed',
                'environment' => 'prod', 'status' => 'removed'],
        ];
    }

    protected function setUp(): void
    {
        $this->capture = CapturedIdpLogging::create();
        $this->hosts = new FakePrimaryHomeHostRepository(self::hostRows());
        $this->preferences = new FakePrimaryHomeRepository(self::hostRows());
        $this->preferences->seed(self::USER, null, 'private');
        $this->primaryHome = new PrimaryHome(
            $this->preferences,
            $this->hosts,
            $this->capture->idpLogging,
        );
    }

    private function assertDecisionLogged(string $action, string $outcome): void
    {
        foreach ($this->capture->handler('audit')->getRecords() as $record) {
            if ($record->message === 'primary home decision'
                && ($record->context['action'] ?? null) === $action
                && ($record->context['outcome'] ?? null) === $outcome) {
                $this->addToAssertionCount(1);

                return;
            }
        }
        $this->fail("No primary home decision log {$action}/{$outcome}");
    }

    private function assertClaimLogged(string $outcome): void
    {
        foreach ($this->capture->handler('app')->getRecords() as $record) {
            if ($record->message === 'primary home claim decision'
                && ($record->context['outcome'] ?? null) === $outcome) {
                $this->addToAssertionCount(1);

                return;
            }
        }
        $this->fail("No primary home claim decision log {$outcome}");
    }

    public function testProfileStateListsOnlyActiveHostsAndNoSelection(): void
    {
        $state = $this->primaryHome->profileState(self::USER);

        $this->assertSame([1, 2], array_map(
            static fn (array $host): int => (int) $host['id'],
            $state['hosts'],
        ));
        $this->assertNull($state['primaryHostId']);
        $this->assertSame('private', $state['visibility']);
        $this->assertNull($state['primaryHost']);
        $this->assertDecisionLogged('profile_state', 'none');
    }

    public function testProfileStateRetainsSuspendedSelection(): void
    {
        $this->preferences->seed(self::USER, 4, 'public');

        $state = $this->primaryHome->profileState(self::USER);

        $this->assertSame(4, $state['primaryHostId']);
        $this->assertSame('public', $state['visibility']);
        $this->assertSame('suspended.example.org', $state['primaryHost']['domain'] ?? null);
        $this->assertSame('suspended', $state['primaryHost']['status'] ?? null);
        $this->assertSame([1, 2], array_map(
            static fn (array $host): int => (int) $host['id'],
            $state['hosts'],
        ));
        $this->assertDecisionLogged('profile_state', 'selected');
    }

    public function testProfileStateForUnknownUserDefaultsPrivate(): void
    {
        $state = $this->primaryHome->profileState('missing-user');

        $this->assertNull($state['primaryHostId']);
        $this->assertSame('private', $state['visibility']);
        $this->assertNull($state['primaryHost']);
        $this->assertDecisionLogged('profile_state', 'none');
    }

    public function testSetActiveHostPublicThenClaimEmitted(): void
    {
        $result = $this->primaryHome->update(self::USER, 1, 'public');

        $this->assertTrue($result->ok);
        $this->assertSame('updated', $result->reason);
        $this->assertSame(1, $result->primaryHostId);
        $this->assertSame('public', $result->visibility);
        $this->assertSame(1, $this->preferences->writes);
        $this->assertSame('rhorho.example.org', $this->primaryHome->publicClaimDomain(self::USER));
        $this->assertDecisionLogged('update', 'updated');
        $this->assertClaimLogged('public');
    }

    public function testPrivatePreferenceIsStoredOnlyNeverEmitted(): void
    {
        $result = $this->primaryHome->update(self::USER, 1, 'private');

        $this->assertTrue($result->ok);
        $this->assertSame(1, $this->preferences->rows[self::USER]['primary_host_id']);
        $this->assertNull($this->primaryHome->publicClaimDomain(self::USER));
        $this->assertClaimLogged('private');
    }

    public function testClearPreference(): void
    {
        $this->preferences->seed(self::USER, 1, 'public');

        $result = $this->primaryHome->update(self::USER, null, 'private');

        $this->assertTrue($result->ok);
        $this->assertSame('cleared', $result->reason);
        $this->assertNull($result->primaryHostId);
        $this->assertNull($this->primaryHome->publicClaimDomain(self::USER));
        $this->assertDecisionLogged('update', 'cleared');
        $this->assertClaimLogged('no_preference');
    }

    public function testUnchangedUpdateDoesNotWrite(): void
    {
        $this->preferences->seed(self::USER, 1, 'public');

        $result = $this->primaryHome->update(self::USER, 1, 'public');

        $this->assertTrue($result->ok);
        $this->assertSame('unchanged', $result->reason);
        $this->assertSame(0, $this->preferences->writes);
        $this->assertDecisionLogged('update', 'unchanged');
    }

    public function testVisibilityToggleRetainsSuspendedHost(): void
    {
        $this->preferences->seed(self::USER, 4, 'public');

        $result = $this->primaryHome->update(self::USER, 4, 'private');

        $this->assertTrue($result->ok);
        $this->assertSame('updated', $result->reason);
        $this->assertSame(4, $result->primaryHostId);
        $this->assertSame('private', $result->visibility);
        $this->assertDecisionLogged('update', 'updated');
    }

    public function testSwitchBetweenActiveHosts(): void
    {
        $this->preferences->seed(self::USER, 1, 'public');

        $result = $this->primaryHome->update(self::USER, 2, 'public');

        $this->assertTrue($result->ok);
        $this->assertSame('swordknight.example.org', $this->primaryHome->publicClaimDomain(self::USER));
    }

    public function testInvalidVisibilityRejectedWithoutWrite(): void
    {
        $result = $this->primaryHome->update(self::USER, 1, 'friends');

        $this->assertFalse($result->ok);
        $this->assertSame('invalid_visibility', $result->reason);
        $this->assertSame(0, $this->preferences->writes);
        $this->assertDecisionLogged('update', 'invalid_visibility');
    }

    public function testUnknownHostRejectedWithoutWrite(): void
    {
        $this->preferences->seed(self::USER, 1, 'public');

        $result = $this->primaryHome->update(self::USER, 999, 'public');

        $this->assertFalse($result->ok);
        $this->assertSame('host_not_found', $result->reason);
        $this->assertSame(1, $result->primaryHostId);
        $this->assertSame('public', $result->visibility);
        $this->assertSame(0, $this->preferences->writes);
        $this->assertDecisionLogged('update', 'host_not_found');
    }

    /** @return iterable<string, array{int}> */
    public static function inactiveHostIds(): iterable
    {
        yield 'pending' => [3];
        yield 'suspended' => [4];
        yield 'removed' => [5];
    }

    #[DataProvider('inactiveHostIds')]
    public function testSelectingInactiveHostRejected(int $hostId): void
    {
        $result = $this->primaryHome->update(self::USER, $hostId, 'public');

        $this->assertFalse($result->ok);
        $this->assertSame('host_not_active', $result->reason);
        $this->assertNull($result->primaryHostId);
        $this->assertSame(0, $this->preferences->writes);
        $this->assertDecisionLogged('update', 'host_not_active');
    }

    #[DataProvider('inactiveHostIds')]
    public function testPublicClaimOmittedForInactiveHostPreferenceRetained(int $hostId): void
    {
        $this->preferences->seed(self::USER, $hostId, 'public');

        $this->assertNull($this->primaryHome->publicClaimDomain(self::USER));
        // Preference retained for reinstatement.
        $this->assertSame($hostId, $this->preferences->rows[self::USER]['primary_host_id']);
        $this->assertClaimLogged('host_inactive');
    }

    public function testPublicClaimOmittedWhenDomainMissing(): void
    {
        $this->preferences->rows[self::USER] = [
            'primary_host_id' => 1,
            'primary_home_visibility' => 'public',
            'host_id' => 1,
            'domain' => '',
            'display_name' => 'Rhorho',
            'environment' => 'staging',
            'status' => 'active',
        ];

        $this->assertNull($this->primaryHome->publicClaimDomain(self::USER));
        $this->assertClaimLogged('host_inactive');
    }

    public function testPublicClaimOmittedWithoutPreferenceOrUser(): void
    {
        $this->assertNull($this->primaryHome->publicClaimDomain(self::USER));
        $this->assertNull($this->primaryHome->publicClaimDomain('missing-user'));
        $this->assertNull($this->primaryHome->publicClaimDomain(null));
        $this->assertNull($this->primaryHome->publicClaimDomain(''));
        $this->assertNull($this->primaryHome->publicClaimDomain('   '));
        $this->assertClaimLogged('no_preference');
        $this->assertClaimLogged('missing_user');
    }

    public function testNonPublicVisibilityValuesNormalizeToPrivate(): void
    {
        $this->preferences->seed(self::USER, 1, 'PUBLIC');

        $this->assertNull($this->primaryHome->publicClaimDomain(self::USER));
        $this->assertSame('private', $this->primaryHome->profileState(self::USER)['visibility']);
        $this->assertClaimLogged('private');
    }
}
