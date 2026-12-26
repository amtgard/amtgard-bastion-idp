<?php

declare(strict_types=1);

namespace Amtgard\IdP\Tests\Services\Username;

use Amtgard\IdP\Services\Username\UserSearchIndexReconciler;
use PHPUnit\Framework\TestCase;

final class UserSearchIndexReconcilerTest extends TestCase
{
    /** @return array<string, string|null> */
    private function row(string $key, array $overrides = []): array
    {
        return array_merge([
            'search_key' => $key,
            'username' => 'ada',
            'name' => 'Ada Lovelace',
            'email' => 'ada@example.com',
            'primary_home' => 'staging.rhorho.net',
        ], $overrides);
    }

    public function testCleanWhenProjectionMatches(): void
    {
        $rows = [$this->row('user-1'), $this->row('user-2', ['username' => null, 'primary_home' => null])];
        $drift = UserSearchIndexReconciler::analyze($rows, $rows);
        $this->assertTrue(UserSearchIndexReconciler::isClean($drift));
    }

    public function testMissingExtraAndStaleAreReportedByKey(): void
    {
        $expected = [
            $this->row('user-1'),
            $this->row('user-2'),
            $this->row('user-3'),
        ];
        $actual = [
            $this->row('user-1'),
            $this->row('user-2', ['primary_home' => null]),
            $this->row('user-9'),
        ];
        $drift = UserSearchIndexReconciler::analyze($expected, $actual);
        $this->assertSame(['user-3'], $drift['missing']);
        $this->assertSame(['user-9'], $drift['extra']);
        $this->assertSame(['user-2'], $drift['stale']);
        $this->assertFalse(UserSearchIndexReconciler::isClean($drift));
    }

    public function testEmptyStringAndNullAreEquivalent(): void
    {
        $drift = UserSearchIndexReconciler::analyze(
            [$this->row('user-1', ['name' => null])],
            [$this->row('user-1', ['name' => ''])],
        );
        $this->assertTrue(UserSearchIndexReconciler::isClean($drift));
    }

    public function testExpectedSqlIgnoresVisibilityColumn(): void
    {
        // Always public when set: projection must not gate on the
        // deprecated visibility column.
        $this->assertStringNotContainsString(
            'primary_home_visibility',
            UserSearchIndexReconciler::EXPECTED_SQL,
        );
        $this->assertStringContainsString(
            "h.status = 'active'",
            UserSearchIndexReconciler::EXPECTED_SQL,
        );
    }
}
