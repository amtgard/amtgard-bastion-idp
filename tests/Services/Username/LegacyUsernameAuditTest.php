<?php

declare(strict_types=1);

namespace Amtgard\IdP\Tests\Services\Username;

use Amtgard\IdP\Services\Username\LegacyUsernameAudit;
use PHPUnit\Framework\TestCase;

final class LegacyUsernameAuditTest extends TestCase
{
    public function testEmptyAndBlankUsernamesAreIgnored(): void
    {
        $report = LegacyUsernameAudit::analyze([
            ['user_id' => 'u1', 'username' => null],
            ['user_id' => 'u2', 'username' => ''],
            ['user_id' => 'u3', 'username' => '   '],
        ]);

        $this->assertSame(3, $report['total_users']);
        $this->assertSame(0, $report['non_empty']);
        $this->assertSame([], $report['duplicates']);
        $this->assertSame([], $report['invalid']);
        $this->assertSame([], $report['reserved_collisions']);
        $this->assertSame([], $report['backfillable']);
        $this->assertSame([], $report['mirror_divergence']);
    }

    public function testDuplicatesInvalidReservedAndBackfillable(): void
    {
        $report = LegacyUsernameAudit::analyze([
            ['user_id' => 'u1', 'username' => 'Ada'],
            ['user_id' => 'u2', 'username' => 'ada'],
            ['user_id' => 'u3', 'username' => 'bad.name'],
            ['user_id' => 'u4', 'username' => 'Admin'],
            ['user_id' => 'u5', 'username' => ' Grace '],
            ['user_id' => null, 'username' => 'orphan-name'],
        ]);

        $this->assertSame(6, $report['non_empty']);
        $this->assertSame(['ada' => ['u1', 'u2']], $report['duplicates']);
        $this->assertSame([['user_id' => 'u3', 'username' => 'bad.name']], $report['invalid']);
        $this->assertSame([['user_id' => 'u4', 'username' => 'Admin']], $report['reserved_collisions']);
        $this->assertSame([['user_id' => 'u5', 'username' => 'grace']], $report['backfillable']);
    }

    public function testMirrorDivergenceAgainstRegistry(): void
    {
        $claims = [
            ['username' => 'ada', 'user_id' => 'u1', 'former_user_id' => null, 'status' => 'claimed',
                'source' => 'self', 'note' => null, 'claimed_at' => null, 'updated_at' => null],
            ['username' => 'admin', 'user_id' => null, 'former_user_id' => null, 'status' => 'reserved',
                'source' => 'seed', 'note' => null, 'claimed_at' => null, 'updated_at' => null],
            ['username' => 'ghost', 'user_id' => 'u9', 'former_user_id' => null, 'status' => 'claimed',
                'source' => 'self', 'note' => null, 'claimed_at' => null, 'updated_at' => null],
            ['username' => 'old-name', 'user_id' => null, 'former_user_id' => 'u2', 'status' => 'tombstoned',
                'source' => 'admin', 'note' => null, 'claimed_at' => null, 'updated_at' => null],
            ['username' => 'ownerless', 'user_id' => null, 'former_user_id' => null, 'status' => 'claimed',
                'source' => 'admin', 'note' => null, 'claimed_at' => null, 'updated_at' => null],
        ];

        $report = LegacyUsernameAudit::analyze([
            ['user_id' => 'u1', 'username' => 'ada'],
            ['user_id' => 'u2', 'username' => 'stale-mirror'],
            ['user_id' => null, 'username' => 'no-subject'],
        ], $claims);

        $this->assertSame([
            ['user_id' => 'u2', 'mirror' => 'stale-mirror', 'claimed' => null],
            ['user_id' => null, 'mirror' => 'no-subject', 'claimed' => null],
            ['user_id' => 'u9', 'mirror' => '', 'claimed' => 'ghost'],
        ], $report['mirror_divergence']);
    }

    public function testConsistentMirrorHasZeroDivergence(): void
    {
        $report = LegacyUsernameAudit::analyze(
            [['user_id' => 'u1', 'username' => 'ada'], ['user_id' => 'u2', 'username' => '']],
            [['username' => 'ada', 'user_id' => 'u1', 'former_user_id' => null, 'status' => 'claimed',
                'source' => 'legacy', 'note' => null, 'claimed_at' => null, 'updated_at' => null]],
        );

        $this->assertSame([], $report['mirror_divergence']);
        $this->assertSame([['user_id' => 'u1', 'username' => 'ada']], $report['backfillable']);
    }
}
