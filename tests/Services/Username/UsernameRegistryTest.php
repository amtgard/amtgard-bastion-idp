<?php

declare(strict_types=1);

namespace Amtgard\IdP\Tests\Services\Username;

use Amtgard\IdP\Persistence\Client\Repositories\UsernameClaimRepositoryInterface;
use Amtgard\IdP\Services\Username\UsernameClaimConflict;
use Amtgard\IdP\Services\Username\UsernameRegistry;
use Amtgard\IdP\Tests\Support\CapturedIdpLogging;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/** In-memory registry storage with the same uniqueness rules as the schema. */
final class FakeUsernameClaimRepository implements UsernameClaimRepositoryInterface
{
    /** @var array<string, array<string, string|null>> */
    public array $rows = [];
    /** @var array<string, string> user_id => mirror */
    public array $mirrors = [];
    /** @var list<array{actor: string|null, action: string, subject: string, details: array<string, mixed>}> */
    public array $audits = [];
    public bool $failMirror = false;
    /** Fail the mirror write only for this username (compensation succeeds). */
    public ?string $failMirrorFor = null;
    public bool $failDelete = false;
    public bool $failAudit = false;
    public bool $failRestore = false;
    /** @var array<string, string> username => public primary host */
    public array $primaryHosts = [];
    /** @var array<string, array{name: string, email: string}> username => index fields */
    public array $indexFields = [];
    /** Simulate a concurrent claim landing between check and insert. */
    public ?array $raceInsertRow = null;

    public function findByUsername(string $username): ?array
    {
        return $this->rows[$username] ?? null;
    }

    public function findClaimedByUserId(string $userId): ?array
    {
        foreach ($this->rows as $row) {
            if ($row['status'] === 'claimed' && $row['user_id'] === $userId) {
                return $row;
            }
        }

        return null;
    }

    public function insertClaim(array $row): void
    {
        if ($this->raceInsertRow !== null) {
            $race = $this->raceInsertRow;
            $this->raceInsertRow = null;
            $this->rows[(string) $race['username']] = $race;
            throw new UsernameClaimConflict('race');
        }
        if (isset($this->rows[(string) $row['username']])) {
            throw new UsernameClaimConflict('duplicate username');
        }
        if ($row['user_id'] !== null && $this->findClaimedByUserId((string) $row['user_id']) !== null) {
            throw new UsernameClaimConflict('duplicate user_id');
        }
        $this->rows[(string) $row['username']] = $row;
    }

    public function deleteClaim(string $username): void
    {
        if ($this->failDelete) {
            throw new RuntimeException('delete failed');
        }
        unset($this->rows[$username]);
    }

    public function deleteClaimIfOwned(string $username, ?string $userId, string $status): void
    {
        if ($this->failDelete) {
            throw new RuntimeException('delete failed');
        }
        $row = $this->rows[$username] ?? null;
        if ($row !== null && $row['status'] === $status && $row['user_id'] === $userId) {
            unset($this->rows[$username]);
        }
    }

    public function mirrorUsername(string $userId): ?string
    {
        return $this->mirrors[$userId] ?? null;
    }

    public function tombstoneClaim(string $username, string $note, string $updatedAt): void
    {
        $row = $this->rows[$username];
        $row['status'] = 'tombstoned';
        $row['former_user_id'] = $row['user_id'];
        $row['user_id'] = null;
        $row['note'] = $note;
        $row['updated_at'] = $updatedAt;
        $this->rows[$username] = $row;
    }

    public function restoreClaim(string $username, string $userId, string $updatedAt): void
    {
        if ($this->failRestore) {
            throw new RuntimeException('restore failed');
        }
        $row = $this->rows[$username];
        $row['status'] = 'claimed';
        $row['user_id'] = $userId;
        $row['former_user_id'] = null;
        $row['updated_at'] = $updatedAt;
        $this->rows[$username] = $row;
    }

    public function updateMirror(string $userId, string $username): void
    {
        if ($this->failMirror || $this->failMirrorFor === $username) {
            throw new RuntimeException('mirror failed');
        }
        $this->mirrors[$userId] = $username;
    }

    public function searchClaims(string $query, int $limit): array
    {
        $matches = [];
        foreach ($this->rows as $row) {
            if (str_contains((string) $row['username'], $query)) {
                $matches[] = $row;
            }
        }
        usort($matches, static fn (array $a, array $b): int => strcmp((string) $a['username'], (string) $b['username']));

        return array_slice($matches, 0, $limit);
    }

    public function searchIndexByPrefix(string $prefix, int $limit): array
    {
        $matches = [];
        foreach ($this->rows as $row) {
            if ($row['status'] !== 'claimed') {
                continue;
            }
            $username = (string) $row['username'];
            $fields = $this->indexFields[$username] ?? ['name' => '', 'email' => ''];
            $name = strtolower($fields['name']);
            $hit = str_starts_with($username, $prefix)
                || str_starts_with($name, $prefix)
                || str_contains($name, ' ' . $prefix)
                || str_starts_with(strtolower($fields['email']), $prefix);
            if ($hit) {
                $matches[] = [
                    'username' => $username,
                    'name' => $fields['name'] !== '' ? $fields['name'] : null,
                    'primary_host' => $this->primaryHosts[$username] ?? null,
                ];
            }
        }
        usort($matches, static fn (array $a, array $b): int => strcmp($a['username'], $b['username']));

        return array_slice($matches, 0, $limit);
    }

    public function audit(?string $actorUserId, string $action, string $subject, array $details): void
    {
        if ($this->failAudit) {
            throw new RuntimeException('audit failed');
        }
        $this->audits[] = [
            'actor' => $actorUserId,
            'action' => $action,
            'subject' => $subject,
            'details' => $details,
        ];
    }

    public function seed(string $username, string $status, ?string $userId = null, string $source = 'seed'): void
    {
        $this->rows[$username] = [
            'username' => $username,
            'user_id' => $userId,
            'former_user_id' => $status === 'tombstoned' ? 'former-user' : null,
            'status' => $status,
            'source' => $source,
            'note' => null,
            'claimed_at' => '2026-12-24 00:00:00',
            'updated_at' => '2026-12-24 00:00:00',
        ];
    }
}

final class UsernameRegistryTest extends TestCase
{
    private FakeUsernameClaimRepository $repo;
    private CapturedIdpLogging $capture;
    private UsernameRegistry $registry;

    protected function setUp(): void
    {
        $this->repo = new FakeUsernameClaimRepository();
        $this->capture = CapturedIdpLogging::create();
        $this->registry = new UsernameRegistry($this->repo, $this->capture->idpLogging);
    }

    /** @return list<array<string, mixed>> */
    private function decisions(): array
    {
        $out = [];
        foreach ($this->capture->handler('audit')->getRecords() as $record) {
            if ($record->message === 'username registry decision') {
                $out[] = $record->context;
            }
        }

        return $out;
    }

    private function assertDecisionLogged(string $action, string $outcome): void
    {
        foreach ($this->decisions() as $decision) {
            if ($decision['action'] === $action && $decision['outcome'] === $outcome) {
                $this->addToAssertionCount(1);

                return;
            }
        }
        $this->fail("No decision log for {$action}/{$outcome}: " . json_encode($this->decisions()));
    }

    public function testNormalizeAndValidationMatrix(): void
    {
        $this->assertSame('ada_lovelace-1', UsernameRegistry::normalize('  Ada_Lovelace-1 '));
        foreach (['abc', 'a1b', 'ada-lovelace', 'ada_lovelace', str_repeat('a', 30), '9lives'] as $valid) {
            $this->assertTrue(UsernameRegistry::isValid($valid), $valid);
        }
        foreach (['ab', str_repeat('a', 31), '-abc', 'abc-', '_abc', 'abc_', 'a.b', 'a b', 'Ada', '', 'a!b'] as $invalid) {
            $this->assertFalse(UsernameRegistry::isValid($invalid), $invalid);
        }
        $this->assertContains('admin', UsernameRegistry::RESERVED_NAMES);
        $this->assertContains('no-reply', UsernameRegistry::RESERVED_NAMES);
        $this->assertCount(32, UsernameRegistry::RESERVED_NAMES);
    }

    public function testAvailabilityBranchesCollapseUnavailable(): void
    {
        $this->repo->seed('taken-name', 'claimed', 'other-user', 'self');
        $this->repo->seed('admin', 'reserved');
        $this->repo->seed('old-name', 'tombstoned', null, 'admin');

        $ok = $this->registry->availability(' Free-Name ');
        $this->assertTrue($ok->available);
        $this->assertSame('ok', $ok->reason);
        $this->assertSame('free-name', $ok->username);

        $invalid = $this->registry->availability('x');
        $this->assertFalse($invalid->available);
        $this->assertSame('invalid', $invalid->reason);

        foreach (['taken-name', 'admin', 'old-name'] as $name) {
            $result = $this->registry->availability($name, 'some-user');
            $this->assertFalse($result->available, $name);
            $this->assertSame('unavailable', $result->reason, $name);
        }

        $own = $this->registry->availability('taken-name', 'other-user');
        $this->assertTrue($own->available);
        $this->assertSame('ok', $own->reason);

        $this->assertDecisionLogged('availability', 'ok');
        $this->assertDecisionLogged('availability', 'invalid');
        $this->assertDecisionLogged('availability', 'unavailable');
        $this->assertDecisionLogged('availability', 'ok_own_claim');
    }

    public function testClaimSuccessMirrorsAndAudits(): void
    {
        $result = $this->registry->claim('user-1', ' Ada_Lovelace ');

        $this->assertTrue($result->ok);
        $this->assertSame('claimed', $result->reason);
        $this->assertSame('ada_lovelace', $result->username);
        $row = $this->repo->rows['ada_lovelace'];
        $this->assertSame('claimed', $row['status']);
        $this->assertSame('user-1', $row['user_id']);
        $this->assertSame('self', $row['source']);
        $this->assertSame('ada_lovelace', $this->repo->mirrors['user-1']);
        $this->assertSame('username_claimed', $this->repo->audits[0]['action']);
        $this->assertSame('user-1', $this->repo->audits[0]['actor']);
        $this->assertSame('ada_lovelace', $this->registry->claimedUsernameFor('user-1'));
        $this->assertNull($this->registry->claimedUsernameFor('nobody'));
        $this->assertDecisionLogged('claim', 'claimed');
        $this->assertDecisionLogged('claimed_lookup', 'claimed');
        $this->assertDecisionLogged('claimed_lookup', 'unclaimed');
    }

    public function testClaimSyntheticRecordsSyntheticSource(): void
    {
        $result = $this->registry->claimSynthetic('synthetic-user', ' Synthetic-Gate ');

        $this->assertTrue($result->ok);
        $this->assertSame('claimed', $result->reason);
        $row = $this->repo->rows['synthetic-gate'];
        $this->assertSame('claimed', $row['status']);
        $this->assertSame('synthetic-user', $row['user_id']);
        $this->assertSame('synthetic', $row['source']);
        $this->assertSame('Synthetic gate account (M7)', $row['note']);
        $this->assertSame('synthetic-gate', $this->repo->mirrors['synthetic-user']);
        $this->assertSame('synthetic', $this->repo->audits[0]['details']['source']);
        $this->assertDecisionLogged('claim', 'claimed');

        $again = $this->registry->claimSynthetic('synthetic-user', 'synthetic-gate');
        $this->assertTrue($again->ok);
        $this->assertSame('already_claimed', $again->reason);
    }

    public function testClaimInvalidAndUnavailable(): void
    {
        $this->repo->seed('admin', 'reserved');
        $invalid = $this->registry->claim('user-1', 'a.b');
        $this->assertFalse($invalid->ok);
        $this->assertSame('invalid', $invalid->reason);

        $unavailable = $this->registry->claim('user-1', 'admin');
        $this->assertFalse($unavailable->ok);
        $this->assertSame('unavailable', $unavailable->reason);
        $this->assertArrayNotHasKey('user-1', $this->repo->mirrors);
        $this->assertDecisionLogged('claim', 'invalid');
        $this->assertDecisionLogged('claim', 'unavailable');
    }

    public function testClaimIdempotentSameNameAndRejectsDifferentName(): void
    {
        $this->registry->claim('user-1', 'ada');
        $this->repo->mirrors['user-1'] = 'stale-mirror';

        $again = $this->registry->claim('user-1', 'ADA');
        $this->assertTrue($again->ok);
        $this->assertSame('already_claimed', $again->reason);
        $this->assertSame('ada', $this->repo->mirrors['user-1'], 'mirror re-asserted');

        $different = $this->registry->claim('user-1', 'grace');
        $this->assertFalse($different->ok);
        $this->assertSame('already_claimed', $different->reason);
        $this->assertSame('ada', $different->username);
        $this->assertArrayNotHasKey('grace', $this->repo->rows);
        $this->assertDecisionLogged('claim', 'already_claimed_same');
        $this->assertDecisionLogged('claim', 'already_claimed_other');
    }

    public function testClaimRaceConflictWithOtherUserIsUnavailable(): void
    {
        $this->repo->raceInsertRow = [
            'username' => 'raced', 'user_id' => 'other-user', 'former_user_id' => null,
            'status' => 'claimed', 'source' => 'self', 'note' => null,
            'claimed_at' => '2026-12-24 00:00:00', 'updated_at' => '2026-12-24 00:00:00',
        ];

        $result = $this->registry->claim('user-1', 'raced');
        $this->assertFalse($result->ok);
        $this->assertSame('unavailable', $result->reason);
        $this->assertDecisionLogged('claim', 'unavailable_conflict');
    }

    public function testClaimRaceConflictWithOwnOtherClaimIsAlreadyClaimed(): void
    {
        $this->repo->raceInsertRow = [
            'username' => 'first-name', 'user_id' => 'user-1', 'former_user_id' => null,
            'status' => 'claimed', 'source' => 'self', 'note' => null,
            'claimed_at' => '2026-12-24 00:00:00', 'updated_at' => '2026-12-24 00:00:00',
        ];

        $result = $this->registry->claim('user-1', 'second-name');
        $this->assertFalse($result->ok);
        $this->assertSame('already_claimed', $result->reason);
        $this->assertSame('first-name', $result->username);
        $this->assertDecisionLogged('claim', 'conflict_own_claim');
    }

    public function testClaimMirrorFailureCompensatesRegistryRow(): void
    {
        $this->repo->failMirror = true;

        $result = $this->registry->claim('user-1', 'ada');
        $this->assertFalse($result->ok);
        $this->assertSame('mirror_failed', $result->reason);
        $this->assertArrayNotHasKey('ada', $this->repo->rows, 'compensating delete removed the claim');
        $this->assertSame('username_claim_compensated', $this->repo->audits[0]['action']);
        $this->assertDecisionLogged('claim', 'mirror_failed_compensated');
    }

    public function testClaimCompensationFailureLogsCritical(): void
    {
        $this->repo->failMirror = true;
        $this->repo->failDelete = true;

        $result = $this->registry->claim('user-1', 'ada');
        $this->assertFalse($result->ok);
        $this->assertSame('mirror_failed', $result->reason);
        $criticals = array_filter(
            $this->capture->handler('audit')->getRecords(),
            static fn ($record): bool => $record->message === 'username registry compensation failed',
        );
        $this->assertCount(1, $criticals);
    }

    public function testClaimAuditFailureDoesNotFailClaim(): void
    {
        $this->repo->failAudit = true;

        $result = $this->registry->claim('user-1', 'ada');
        $this->assertTrue($result->ok);
        $this->assertSame('ada', $this->repo->mirrors['user-1']);
        $errors = array_filter(
            $this->capture->handler('audit')->getRecords(),
            static fn ($record): bool => $record->message === 'username registry audit write failed',
        );
        $this->assertCount(1, $errors);
    }

    public function testAdminRenameTombstonesOldAndClaimsNew(): void
    {
        $this->registry->claim('user-1', 'ada');

        $result = $this->registry->adminRename('admin-1', 'ada', 'ada-lovelace', 'married name');
        $this->assertTrue($result->ok);
        $this->assertSame('renamed', $result->reason);
        $this->assertSame('ada-lovelace', $result->username);

        $old = $this->repo->rows['ada'];
        $this->assertSame('tombstoned', $old['status']);
        $this->assertNull($old['user_id']);
        $this->assertSame('user-1', $old['former_user_id']);
        $new = $this->repo->rows['ada-lovelace'];
        $this->assertSame('claimed', $new['status']);
        $this->assertSame('admin', $new['source']);
        $this->assertSame('ada-lovelace', $this->repo->mirrors['user-1']);
        $actions = array_column($this->repo->audits, 'action');
        $this->assertContains('username_tombstoned', $actions);
        $this->assertContains('username_claimed', $actions);

        // Tombstoned name can never be re-claimed.
        $reclaim = $this->registry->claim('user-2', 'ada');
        $this->assertFalse($reclaim->ok);
        $this->assertSame('unavailable', $reclaim->reason);
        $this->assertDecisionLogged('rename', 'renamed');
    }

    public function testAdminRenameRejectionBranches(): void
    {
        $this->registry->claim('user-1', 'ada');
        $this->repo->seed('admin', 'reserved');

        $this->assertSame('note_required', $this->registry->adminRename('a', 'ada', 'grace', '  ')->reason);
        $this->assertSame('invalid', $this->registry->adminRename('a', 'ada', 'x', 'note')->reason);
        $this->assertSame('same_name', $this->registry->adminRename('a', 'ada', 'ADA', 'note')->reason);
        $this->assertSame('not_claimed', $this->registry->adminRename('a', 'missing', 'grace', 'note')->reason);
        $this->assertSame('not_claimed', $this->registry->adminRename('a', 'admin', 'grace', 'note')->reason);
        $this->assertSame('unavailable', $this->registry->adminRename('a', 'ada', 'admin', 'note')->reason);
        $this->assertSame('claimed', $this->repo->rows['ada']['status']);
        foreach (['note_required', 'invalid', 'same_name', 'not_claimed', 'unavailable'] as $outcome) {
            $this->assertDecisionLogged('rename', $outcome);
        }
    }

    public function testAdminRenameRaceConflictRestoresOldClaim(): void
    {
        $this->registry->claim('user-1', 'ada');
        $this->repo->raceInsertRow = [
            'username' => 'grace', 'user_id' => 'other-user', 'former_user_id' => null,
            'status' => 'claimed', 'source' => 'self', 'note' => null,
            'claimed_at' => '2026-12-24 00:00:00', 'updated_at' => '2026-12-24 00:00:00',
        ];

        $result = $this->registry->adminRename('admin-1', 'ada', 'grace', 'note');
        $this->assertFalse($result->ok);
        $this->assertSame('unavailable', $result->reason);
        $this->assertSame('claimed', $this->repo->rows['ada']['status']);
        $this->assertSame('user-1', $this->repo->rows['ada']['user_id']);
        $this->assertDecisionLogged('rename', 'unavailable_conflict');
    }

    public function testAdminRenameMirrorFailureCompensates(): void
    {
        $this->registry->claim('user-1', 'ada');
        $this->repo->failMirrorFor = 'grace';

        $result = $this->registry->adminRename('admin-1', 'ada', 'grace', 'note');
        $this->assertFalse($result->ok);
        $this->assertSame('rename_failed', $result->reason);
        $this->assertArrayNotHasKey('grace', $this->repo->rows);
        $this->assertSame('claimed', $this->repo->rows['ada']['status']);
        $this->assertSame('ada', $this->repo->mirrors['user-1']);
        $this->assertContains(
            'username_rename_compensated',
            array_column($this->repo->audits, 'action'),
        );
        $this->assertDecisionLogged('rename', 'rename_failed');
    }

    public function testAdminRenameCompensationFailureLogsCritical(): void
    {
        $this->registry->claim('user-1', 'ada');
        $this->repo->failMirror = true;
        $this->repo->failDelete = true;

        $result = $this->registry->adminRename('admin-1', 'ada', 'grace', 'note');
        $this->assertFalse($result->ok);
        $criticals = array_filter(
            $this->capture->handler('audit')->getRecords(),
            static fn ($record): bool => $record->message === 'username registry compensation failed',
        );
        $this->assertNotEmpty($criticals);
    }

    public function testAdminRenameRestoreFailureLogsCritical(): void
    {
        $this->registry->claim('user-1', 'ada');
        $this->repo->failRestore = true;
        $this->repo->raceInsertRow = [
            'username' => 'grace', 'user_id' => 'other-user', 'former_user_id' => null,
            'status' => 'claimed', 'source' => 'self', 'note' => null,
            'claimed_at' => '2026-12-24 00:00:00', 'updated_at' => '2026-12-24 00:00:00',
        ];

        $result = $this->registry->adminRename('admin-1', 'ada', 'grace', 'note');
        $this->assertFalse($result->ok);
        $criticals = array_filter(
            $this->capture->handler('audit')->getRecords(),
            static fn ($record): bool => $record->message === 'username registry compensation failed'
                && ($record->context['action'] ?? null) === 'rename_restore',
        );
        $this->assertCount(1, $criticals);
    }

    public function testReserveAndRelease(): void
    {
        $reserved = $this->registry->reserve('admin-1', 'Polaris', 'kingdom name');
        $this->assertTrue($reserved->ok);
        $this->assertSame('reserved', $reserved->reason);
        $this->assertSame('reserved', $this->repo->rows['polaris']['status']);
        $this->assertNull($this->repo->rows['polaris']['user_id']);

        $claim = $this->registry->claim('user-1', 'polaris');
        $this->assertFalse($claim->ok);

        $released = $this->registry->release('admin-1', 'polaris', 'no longer needed');
        $this->assertTrue($released->ok);
        $this->assertSame('released', $released->reason);
        $this->assertArrayNotHasKey('polaris', $this->repo->rows);

        $claimAfter = $this->registry->claim('user-1', 'polaris');
        $this->assertTrue($claimAfter->ok);
        $actions = array_column($this->repo->audits, 'action');
        $this->assertContains('username_reserved', $actions);
        $this->assertContains('username_released', $actions);
        $this->assertDecisionLogged('reserve', 'reserved');
        $this->assertDecisionLogged('release', 'released');
    }

    public function testReserveRejectionBranches(): void
    {
        $this->registry->claim('user-1', 'ada');
        $this->assertSame('note_required', $this->registry->reserve('a', 'grace', '')->reason);
        $this->assertSame('invalid', $this->registry->reserve('a', 'x', 'note')->reason);
        $this->assertSame('unavailable', $this->registry->reserve('a', 'ada', 'note')->reason);

        $this->repo->raceInsertRow = [
            'username' => 'raced', 'user_id' => null, 'former_user_id' => null,
            'status' => 'reserved', 'source' => 'admin', 'note' => 'race',
            'claimed_at' => '2026-12-24 00:00:00', 'updated_at' => '2026-12-24 00:00:00',
        ];
        $this->assertSame('unavailable', $this->registry->reserve('a', 'raced', 'note')->reason);
        foreach (['note_required', 'invalid', 'unavailable', 'unavailable_conflict'] as $outcome) {
            $this->assertDecisionLogged('reserve', $outcome);
        }
    }

    public function testReleaseRejectionBranches(): void
    {
        $this->registry->claim('user-1', 'ada');
        $this->repo->seed('old-name', 'tombstoned');
        $this->assertSame('note_required', $this->registry->release('a', 'ada', '')->reason);
        $this->assertSame('not_found', $this->registry->release('a', 'missing', 'note')->reason);
        $this->assertSame('not_reserved', $this->registry->release('a', 'ada', 'note')->reason);
        $this->assertSame('not_reserved', $this->registry->release('a', 'old-name', 'note')->reason);
        foreach (['note_required', 'not_found', 'not_reserved'] as $outcome) {
            $this->assertDecisionLogged('release', $outcome);
        }
    }

    public function testAdminRenameRevokesRefreshTokens(): void
    {
        $this->repo->seed('oldname', 'claimed', 'user-1');
        $this->repo->mirrors['user-1'] = 'oldname';
        $revoked = [];
        $registry = new UsernameRegistry(
            $this->repo,
            $this->capture->idpLogging,
            static function (string $userId) use (&$revoked): void {
                $revoked[] = $userId;
            },
        );
        $result = $registry->adminRename('admin-1', 'oldname', 'newname', 'test rename');
        $this->assertTrue($result->ok);
        $this->assertSame(['user-1'], $revoked);
    }

    public function testSearchClampsLimitAndNormalizes(): void
    {
        $this->repo->seed('ada', 'claimed', 'user-1', 'self');
        $this->repo->seed('adam', 'claimed', 'user-2', 'self');
        $this->repo->seed('grace', 'claimed', 'user-3', 'self');

        $rows = $this->registry->search(' ADA ', 0);
        $this->assertCount(1, $rows, 'limit clamped to at least 1');
        $this->assertSame('ada', $rows[0]['username']);

        $all = $this->registry->search('', 500);
        $this->assertCount(3, $all);
        $this->assertDecisionLogged('search', 'listed');
    }

    public function testSearchPeopleReturnsClaimedOnlyWithPrimaryHost(): void
    {
        $this->repo->seed('megiddo', 'claimed', 'user-1', 'self');
        $this->repo->seed('megatron', 'claimed', 'user-2', 'self');
        $this->repo->seed('mega-reserved', 'reserved');
        $this->repo->seed('mega-old', 'tombstoned');
        $this->repo->seed('grace', 'claimed', 'user-3', 'self');
        $this->repo->primaryHosts['megiddo'] = 'staging.rhorho.net';

        $rows = $this->registry->searchPeople(' MEG ');
        $this->assertSame([
            ['username' => 'megatron', 'name' => null, 'primary_host' => null],
            ['username' => 'megiddo', 'name' => null, 'primary_host' => 'staging.rhorho.net'],
        ], $rows);
        $this->assertDecisionLogged('search_people', 'listed');
    }

    public function testSearchPeopleRejectsShortAndInvalid(): void
    {
        $this->repo->seed('ada', 'claimed', 'user-1', 'self');
        foreach (['', 'a', '%_', '-ada', 'a%b', str_repeat('a', 256)] as $bad) {
            $this->assertNull($this->registry->searchPeople($bad), $bad);
        }
        $this->assertDecisionLogged('search_people', 'invalid');
    }

    public function testSearchPeopleClampsLimit(): void
    {
        foreach (range(1, 15) as $i) {
            $this->repo->seed('ada' . $i, 'claimed', 'user-' . $i, 'self');
        }
        $this->assertCount(10, $this->registry->searchPeople('ada', 500) ?? []);
        $this->assertCount(1, $this->registry->searchPeople('ada', 0) ?? []);
    }

    public function testSearchPeopleByNameWordAndEmailPrefixWithoutLeakingEmail(): void
    {
        $this->repo->seed('megiddo', 'claimed', 'user-1', 'self');
        $this->repo->indexFields['megiddo'] = [
            'name' => 'Noah Scarborough', 'email' => 'noah@example.com',
        ];
        $byName = $this->registry->searchPeople('scar');
        $this->assertSame('megiddo', $byName[0]['username'] ?? null);
        $this->assertSame('Noah Scarborough', $byName[0]['name'] ?? null);
        $byEmail = $this->registry->searchPeople('noah@exa');
        $this->assertSame('megiddo', $byEmail[0]['username'] ?? null);
        $this->assertArrayNotHasKey('email', $byEmail[0]);
    }
}
