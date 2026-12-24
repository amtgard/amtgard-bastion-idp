<?php

declare(strict_types=1);

namespace Amtgard\IdP\Tests\Services\Synthetic;

use Amtgard\IdP\Persistence\Client\Repositories\SyntheticSeedStoreInterface;
use Amtgard\IdP\Services\Synthetic\SyntheticAccountSeeder;
use Amtgard\IdP\Services\Synthetic\SyntheticEnvironmentGate;
use Amtgard\IdP\Services\Synthetic\SyntheticSeedConfig;
use Amtgard\IdP\Services\Username\UsernameClaimResult;
use Amtgard\IdP\Services\Username\UsernameRegistry;
use Amtgard\IdP\Tests\Support\CapturedIdpLogging;
use PHPUnit\Framework\TestCase;

/** In-memory synthetic seed store. */
final class FakeSyntheticSeedStore implements SyntheticSeedStoreInterface
{
    /** @var array{db_id: int, uuid: string}|null */
    public ?array $user = null;
    public string $passwordState = 'created';
    public int $policyClaims = 0;
    /** @var array<string, mixed>|null */
    public ?array $client = null;
    /** @var list<array<string, mixed>> */
    public array $savedClients = [];
    public int $passwordWrites = 0;

    public function findUserByEmail(string $email): ?array
    {
        return $this->user;
    }

    public function createUser(string $email, string $firstName, string $lastName): array
    {
        $this->user = ['db_id' => 42, 'uuid' => 'synthetic-uuid'];

        return $this->user;
    }

    public function upsertLocalPassword(int $userDbId, string $password): string
    {
        $this->passwordWrites++;

        return $this->passwordState;
    }

    public function countPolicyClaims(int $userDbId): int
    {
        return $this->policyClaims;
    }

    public function findClient(string $identifier): ?array
    {
        return $this->client;
    }

    public function saveClient(array $fields): void
    {
        $this->savedClients[] = $fields;
        $this->client = $fields;
    }
}

/**
 * Identity registry M7: synthetic seed convergence and refusals
 * (design §7). Every decision branch logs and is asserted; secrets
 * never appear in results or logs.
 */
final class SyntheticAccountSeederTest extends TestCase
{
    private FakeSyntheticSeedStore $store;
    private CapturedIdpLogging $capture;
    private UsernameRegistry $usernames;

    protected function setUp(): void
    {
        $this->store = new FakeSyntheticSeedStore();
        $this->capture = CapturedIdpLogging::create();
        $this->usernames = $this->createMock(UsernameRegistry::class);
        $this->usernames->method('claimSynthetic')
            ->willReturn(new UsernameClaimResult(true, 'claimed', 'synthetic-gate'));
        $this->usernames->method('syntheticClaimOwnedBy')->willReturn(true);
    }

    private function seeder(): SyntheticAccountSeeder
    {
        return new SyntheticAccountSeeder(
            $this->store,
            $this->usernames,
            new SyntheticEnvironmentGate($this->capture->idpLogging),
            $this->capture->idpLogging,
        );
    }

    private function config(array $overrides = []): SyntheticSeedConfig
    {
        $values = array_merge([
            'username' => 'synthetic-gate',
            'email' => 'synthetic@example.invalid',
            'password' => 'gate-password-0123456789',
            'clientId' => 'synthetic_gate',
            'clientSecret' => 'gateSecret0123456789ABCDEFGHIJ12',
            'redirectUri' => 'https://idp-dev.amtgard.com/synthetic-gate/callback',
        ], $overrides);

        return new SyntheticSeedConfig(
            $values['username'],
            $values['email'],
            $values['password'],
            $values['clientId'],
            $values['clientSecret'],
            $values['redirectUri'],
        );
    }

    private function assertDecisionLogged(string $channel, string $outcome): void
    {
        foreach ($this->capture->handler($channel)->getRecords() as $record) {
            if ($record->message === 'synthetic seed decision'
                && ($record->context['outcome'] ?? null) === $outcome) {
                $this->addToAssertionCount(1);

                return;
            }
        }
        $this->fail("Missing seed decision log channel={$channel} outcome={$outcome}");
    }

    public function testSeedCreatesUserClaimAndGatedDevClient(): void
    {
        $result = $this->seeder()->seed($this->config(), '1', 'https://idp-dev.amtgard.com');

        $this->assertTrue($result->ok);
        $this->assertSame('seeded', $result->reason);
        $this->assertSame('created', $result->details['user']);
        $this->assertSame('created', $result->details['password']);
        $this->assertSame('claimed', $result->details['claim']);
        $this->assertSame('created', $result->details['client']);
        $this->assertSame([[
            'identifier' => 'synthetic_gate',
            'secret' => 'gateSecret0123456789ABCDEFGHIJ12',
            'name' => 'Synthetic gate (dev only)',
            'redirect_uri' => 'https://idp-dev.amtgard.com/synthetic-gate/callback',
            'is_confidential' => true,
            'is_dev' => true,
            'requires_username_claim' => true,
            'iam_service' => null,
        ]], $this->store->savedClients);
        $this->assertDecisionLogged('audit', 'seeded');

        // Secrets never leak into the result.
        $encoded = (string) json_encode($result->details);
        $this->assertStringNotContainsString('gate-password-0123456789', $encoded);
        $this->assertStringNotContainsString('gateSecret0123456789ABCDEFGHIJ12', $encoded);
    }

    public function testReseedUnchangedIsNoOpAndRotationUpdates(): void
    {
        $this->store->user = ['db_id' => 42, 'uuid' => 'synthetic-uuid'];
        $this->store->passwordState = 'unchanged';
        $this->store->client = [
            'identifier' => 'synthetic_gate',
            'secret' => 'gateSecret0123456789ABCDEFGHIJ12',
            'name' => 'Synthetic gate (dev only)',
            'redirect_uri' => 'https://idp-dev.amtgard.com/synthetic-gate/callback',
            'is_confidential' => true,
            'is_dev' => true,
            'requires_username_claim' => true,
            'iam_service' => null,
        ];
        $usernames = $this->createMock(UsernameRegistry::class);
        $usernames->method('claimSynthetic')
            ->willReturn(new UsernameClaimResult(true, 'already_claimed', 'synthetic-gate'));
        $usernames->method('syntheticClaimOwnedBy')->willReturn(true);
        $this->usernames = $usernames;

        $result = $this->seeder()->seed($this->config(), '1', 'https://idp-dev.amtgard.com');
        $this->assertTrue($result->ok);
        $this->assertSame('existing', $result->details['user']);
        $this->assertSame('unchanged', $result->details['password']);
        $this->assertSame('already_claimed', $result->details['claim']);
        $this->assertSame('unchanged', $result->details['client']);
        $this->assertSame([], $this->store->savedClients);

        // Rotated secret + drifted flags converge via update.
        $this->store->passwordState = 'rotated';
        $rotated = $this->seeder()->seed(
            $this->config(['clientSecret' => 'rotatedSecret0123456789ABCDEFGH34']),
            '1',
            'https://idp-dev.amtgard.com',
        );
        $this->assertTrue($rotated->ok);
        $this->assertSame('rotated', $rotated->details['password']);
        $this->assertSame('updated', $rotated->details['client']);
        $this->assertCount(1, $this->store->savedClients);
    }

    public function testEnvironmentRefusalsWriteNothing(): void
    {
        $cases = [
            [null, 'https://idp-dev.amtgard.com', 'seed_flag_missing'],
            ['1', 'https://idp.amtgard.com', 'prod_issuer_forbidden'],
            ['1', 'https://example.org', 'issuer_not_allowlisted'],
        ];
        foreach ($cases as [$flag, $appUrl, $reason]) {
            $result = $this->seeder()->seed($this->config(), $flag, $appUrl);
            $this->assertFalse($result->ok);
            $this->assertSame($reason, $result->reason);
            $this->assertDecisionLogged('security', $reason);
        }
        $this->assertNull($this->store->user);
        $this->assertSame([], $this->store->savedClients);
        $this->assertSame(0, $this->store->passwordWrites);
    }

    public function testConfigValidationRefusals(): void
    {
        $cases = [
            [['password' => ''], 'password_missing'],
            [['password' => 'short-password'], 'password_too_short'],
            [['clientSecret' => 'shortSecret123'], 'client_secret_too_short'],
            [['clientSecret' => ''], 'client_secret_missing'],
            [['clientSecret' => 'has-dash-0123456789ABCDEFGHIJKLMNOPQR'], 'client_secret_not_alphanumeric'],
            [['clientSecret' => 'has space 0123456789ABCDEFGHIJKLMNOPQR'], 'client_secret_not_alphanumeric'],
            [['username' => 'x'], 'username_invalid'],
            [['username' => 'bad.name'], 'username_invalid'],
            [['email' => 'synthetic@example.com'], 'email_not_synthetic'],
            [['email' => 'synthetic@amtgard.com'], 'email_not_synthetic'],
            [['clientId' => '-bad'], 'client_id_invalid'],
            [['clientId' => 'bad id'], 'client_id_invalid'],
            [['redirectUri' => 'not-a-url'], 'redirect_uri_invalid'],
            [['redirectUri' => 'ftp://localhost/cb'], 'redirect_uri_invalid'],
        ];
        foreach ($cases as [$overrides, $reason]) {
            $result = $this->seeder()->seed(
                $this->config($overrides),
                '1',
                'https://idp-dev.amtgard.com',
            );
            $this->assertFalse($result->ok, $reason);
            $this->assertSame($reason, $result->reason);
            $this->assertDecisionLogged('security', $reason);
        }
        $this->assertNull($this->store->user);
    }

    public function testPolicyClaimsPresentRefusesBeforePasswordOrClient(): void
    {
        $this->store->user = ['db_id' => 42, 'uuid' => 'synthetic-uuid'];
        $this->store->policyClaims = 1;

        $result = $this->seeder()->seed($this->config(), '1', 'https://idp-dev.amtgard.com');

        $this->assertFalse($result->ok);
        $this->assertSame('policy_claims_present', $result->reason);
        $this->assertSame(0, $this->store->passwordWrites);
        $this->assertSame([], $this->store->savedClients);
        $this->assertDecisionLogged('security', 'policy_claims_present');
    }

    public function testExistingRealUserAndClientRefused(): void
    {
        // Existing user without a synthetic claim: never reset
        // their password or claim for them (blocker 4).
        $this->store->user = ['db_id' => 7, 'uuid' => 'real-user-uuid'];
        $usernames = $this->createMock(UsernameRegistry::class);
        $usernames->method('syntheticClaimOwnedBy')->willReturn(false);
        $usernames->expects($this->never())->method('claimSynthetic');
        $this->usernames = $usernames;
        $result = $this->seeder()->seed($this->config(), '1', 'https://idp-dev.amtgard.com');
        $this->assertFalse($result->ok);
        $this->assertSame('existing_user_not_synthetic', $result->reason);
        $this->assertSame(0, $this->store->passwordWrites);
        $this->assertDecisionLogged('security', 'existing_user_not_synthetic');

        // Existing non-synthetic client: never rotate its secret.
        $this->store->user = null;
        $this->store->client = [
            'identifier' => 'synthetic_gate', 'secret' => 'realSecret',
            'name' => 'Real client', 'redirect_uri' => 'https://example.org/cb',
            'is_confidential' => true, 'is_dev' => false,
            'requires_username_claim' => false, 'iam_service' => null,
        ];
        $usernames2 = $this->createMock(UsernameRegistry::class);
        $usernames2->method('claimSynthetic')
            ->willReturn(new UsernameClaimResult(true, 'claimed', 'synthetic-gate'));
        $this->usernames = $usernames2;
        $result = $this->seeder()->seed($this->config(), '1', 'https://idp-dev.amtgard.com');
        $this->assertFalse($result->ok);
        $this->assertSame('existing_client_not_synthetic', $result->reason);
        $this->assertSame([], $this->store->savedClients);
        $this->assertDecisionLogged('security', 'existing_client_not_synthetic');
    }

    public function testUsernameOwnedByAnotherRefuses(): void
    {
        $usernames = $this->createMock(UsernameRegistry::class);
        $usernames->method('claimSynthetic')
            ->willReturn(new UsernameClaimResult(false, 'unavailable', 'synthetic-gate'));
        $this->usernames = $usernames;

        $result = $this->seeder()->seed($this->config(), '1', 'https://idp-dev.amtgard.com');

        $this->assertFalse($result->ok);
        $this->assertSame('username_unavailable', $result->reason);
        $this->assertSame(0, $this->store->passwordWrites);
        $this->assertSame([], $this->store->savedClients);
        $this->assertDecisionLogged('security', 'username_unavailable');
    }
}
