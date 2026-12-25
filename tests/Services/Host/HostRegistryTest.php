<?php

declare(strict_types=1);

namespace Amtgard\IdP\Tests\Services\Host;

use Amtgard\IdP\Persistence\Client\Repositories\HostRepositoryInterface;
use Amtgard\IdP\Services\Host\HostConflict;
use Amtgard\IdP\Services\Host\HostRegistry;
use Amtgard\IdP\Tests\Support\CapturedIdpLogging;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/** In-memory host storage with the same uniqueness/serial rules as the schema. */
final class FakeHostRepository implements HostRepositoryInterface
{
    /** @var array<int, array<string, string|int|null>> */
    public array $rows = [];
    public int $serial = 0;
    private int $nextId = 1;
    /** @var list<array{actor: string|null, action: string, subject: string, details: array<string, mixed>}> */
    public array $audits = [];
    public bool $failAudit = false;
    /** Simulate a concurrent create landing between check and insert. */
    public bool $raceInsert = false;

    public function listHosts(): array
    {
        $rows = array_values($this->rows);
        usort($rows, static fn (array $a, array $b): int =>
            [$a['environment'], $a['domain']] <=> [$b['environment'], $b['domain']]);

        return $rows;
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
        if ($this->raceInsert) {
            $this->raceInsert = false;
            $this->insertHost($row);
            throw new HostConflict('race');
        }
        if ($this->findByDomain((string) $row['domain']) !== null) {
            throw new HostConflict('duplicate domain');
        }
        $row['id'] = $this->nextId++;
        $this->rows[(int) $row['id']] = $row;
    }

    public function updateHost(int $id, array $row): void
    {
        foreach ($row as $key => $value) {
            if ($key !== 'domain' && $key !== 'environment' && $key !== 'created_at') {
                $this->rows[$id][$key] = $value;
            }
        }
    }

    public function incrementSerial(string $updatedAt): int
    {
        return ++$this->serial;
    }

    public function currentSerial(): int
    {
        return $this->serial;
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
}

final class HostRegistryTest extends TestCase
{
    private FakeHostRepository $repo;
    private CapturedIdpLogging $capture;
    private HostRegistry $registry;

    protected function setUp(): void
    {
        $this->repo = new FakeHostRepository();
        $this->capture = CapturedIdpLogging::create();
        $this->registry = new HostRegistry($this->repo, $this->capture->idpLogging);
    }

    /** @param array<string, mixed> $overrides @return array<string, mixed> */
    private function input(array $overrides = []): array
    {
        return array_merge([
            'domain' => 'Rhorho-Staging.Example.org.',
            'display_name' => 'Rhorho (staging)',
            'community' => 'national',
            'environment' => 'staging',
            'status' => 'pending',
            'status_reason' => 'seeded pending federation review',
            'join_policy' => 'approval',
            'flarum_url' => 'https://rhorho-staging.example.org',
            'matrix_server_name' => 'Matrix-Staging.Example.org',
            'matrix_homeserver_url' => 'https://matrix-staging.example.org',
            'mas_issuer' => 'https://mas-staging.example.org',
            'element_url' => 'https://element-staging.example.org',
            'admin_contact' => 'admin@example.org',
            'client_ids' => 'rhorho_flarum_staging, rhorho_mas_staging',
            'signing_key_fingerprint' => 'SHA256:abc',
        ], $overrides);
    }

    private function assertDecisionLogged(string $action, string $outcome): void
    {
        foreach ($this->capture->handler('audit')->getRecords() as $record) {
            if ($record->message === 'host registry decision'
                && ($record->context['action'] ?? null) === $action
                && ($record->context['outcome'] ?? null) === $outcome) {
                $this->addToAssertionCount(1);

                return;
            }
        }
        $this->fail("No host registry decision log {$action}/{$outcome}");
    }

    public function testCreateNormalizesIncrementsSerialAndAudits(): void
    {
        $result = $this->registry->create('admin-1', $this->input());

        $this->assertTrue($result->ok);
        $this->assertSame('created', $result->reason);
        $this->assertSame(1, $result->serial);
        $this->assertSame('rhorho-staging.example.org', $result->host['domain']);
        $this->assertSame('matrix-staging.example.org', $result->host['matrix_server_name']);
        $this->assertSame(['rhorho_flarum_staging', 'rhorho_mas_staging'], $result->host['client_ids']);
        $this->assertSame(
            'rhorho_flarum_staging, rhorho_mas_staging',
            $result->host['client_ids_text'],
        );
        $this->assertNotNull($result->host['status_changed_at']);
        $this->assertCount(1, $this->repo->audits);
        $this->assertSame('host_created', $this->repo->audits[0]['action']);
        $this->assertSame('admin-1', $this->repo->audits[0]['actor']);
        $this->assertSame(1, $this->repo->audits[0]['details']['serial']);
        $this->assertDecisionLogged('create', 'created');
    }

    public function testCreateDefaultsPendingApprovalAndEmptyClientIds(): void
    {
        $result = $this->registry->create(null, [
            'domain' => 'swordknight-staging.example.org',
            'display_name' => 'SwordKnight (staging)',
            'environment' => 'staging',
        ]);

        $this->assertTrue($result->ok);
        $this->assertSame('pending', $result->host['status']);
        $this->assertSame('approval', $result->host['join_policy']);
        $this->assertSame([], $result->host['client_ids']);
        $this->assertNull($result->host['admin_contact']);
        $this->assertDecisionLogged('create', 'created');
    }

    /** @return iterable<string, array{array<string, mixed>, string}> */
    public static function invalidInputs(): iterable
    {
        yield 'scheme in domain' => [['domain' => 'https://example.org'], 'invalid_domain'];
        yield 'port in domain' => [['domain' => 'example.org:8448'], 'invalid_domain'];
        yield 'no dot' => [['domain' => 'localhost'], 'invalid_domain'];
        yield 'leading hyphen label' => [['domain' => '-bad.example.org'], 'invalid_domain'];
        yield 'empty domain' => [['domain' => ''], 'invalid_domain'];
        yield 'missing display name' => [['display_name' => '  '], 'display_name_required'];
        yield 'long display name' => [['display_name' => str_repeat('a', 256)], 'invalid_display_name'];
        yield 'bad environment' => [['environment' => 'gamma'], 'invalid_environment'];
        yield 'missing environment' => [['environment' => ''], 'invalid_environment'];
        yield 'bad status' => [['status' => 'live'], 'invalid_status'];
        yield 'bad join policy' => [['join_policy' => 'anyone'], 'invalid_join_policy'];
        yield 'bad flarum url' => [['flarum_url' => 'not a url'], 'invalid_flarum_url'];
        yield 'ftp element url' => [['element_url' => 'ftp://example.org'], 'invalid_element_url'];
        yield 'bad mas issuer' => [['mas_issuer' => 'mas.example.org'], 'invalid_mas_issuer'];
        yield 'bad homeserver url' => [['matrix_homeserver_url' => '://x'], 'invalid_matrix_homeserver_url'];
        yield 'bad server name' => [['matrix_server_name' => 'bad name'], 'invalid_matrix_server_name'];
        yield 'bad server port' => [['matrix_server_name' => 'matrix.example.org:99999'], 'invalid_matrix_server_name'];
        yield 'bad admin contact' => [['admin_contact' => 'not-an-email'], 'invalid_admin_contact'];
        yield 'bad client id' => [['client_ids' => ['ok_id', 'bad id!']], 'invalid_client_ids'];
        yield 'long community' => [['community' => str_repeat('a', 256)], 'invalid_community'];
        yield 'long status reason' => [['status_reason' => str_repeat('a', 256)], 'invalid_status_reason'];
        yield 'long fingerprint' => [['signing_key_fingerprint' => str_repeat('a', 256)], 'invalid_signing_key_fingerprint'];
    }

    /** @param array<string, mixed> $overrides */
    #[DataProvider('invalidInputs')]
    public function testCreateValidationRejects(array $overrides, string $reason): void
    {
        $result = $this->registry->create('admin-1', $this->input($overrides));

        $this->assertFalse($result->ok);
        $this->assertSame($reason, $result->reason);
        $this->assertSame(0, $result->serial);
        $this->assertSame([], $this->repo->rows);
        $this->assertSame([], $this->repo->audits);
        $this->assertDecisionLogged('create', $reason);
    }

    public function testCreateDuplicateDomainAndRaceConflict(): void
    {
        $this->registry->create('admin-1', $this->input());
        $dupe = $this->registry->create('admin-1', $this->input());
        $this->assertFalse($dupe->ok);
        $this->assertSame('domain_taken', $dupe->reason);
        $this->assertSame(1, $dupe->serial);
        $this->assertDecisionLogged('create', 'domain_taken');

        $this->repo->raceInsert = true;
        $race = $this->registry->create('admin-1', $this->input([
            'domain' => 'other.example.org',
        ]));
        $this->assertFalse($race->ok);
        $this->assertSame('domain_taken', $race->reason);
        $this->assertDecisionLogged('create', 'domain_taken_conflict');
    }

    public function testCreateNonPendingRequiresStatusReason(): void
    {
        $refused = $this->registry->create('admin-1', $this->input([
            'status' => 'active',
            'status_reason' => '',
        ]));
        $this->assertFalse($refused->ok);
        $this->assertSame('status_reason_required', $refused->reason);
        $this->assertDecisionLogged('create', 'status_reason_required');

        $created = $this->registry->create('admin-1', $this->input([
            'status' => 'active',
            'status_reason' => 'admitted after review',
        ]));
        $this->assertTrue($created->ok);
        $audit = $this->repo->audits[0];
        $this->assertSame('host_created', $audit['action']);
        $this->assertSame('admitted after review', $audit['details']['status_reason']);
    }

    public function testUpdateStatusTransitionRequiresReasonAndBumpsSerial(): void
    {
        $created = $this->registry->create('admin-1', $this->input());
        $id = (int) $created->host['id'];

        $noReason = $this->registry->update('admin-1', $id, $this->input([
            'status' => 'active',
            'status_reason' => '',
        ]));
        $this->assertFalse($noReason->ok);
        $this->assertSame('status_reason_required', $noReason->reason);
        $this->assertSame(1, $noReason->serial);
        $this->assertDecisionLogged('update', 'status_reason_required');

        $activated = $this->registry->update('admin-1', $id, $this->input([
            'status' => 'active',
            'status_reason' => 'federation review passed',
            'join_policy' => 'open',
        ]));
        $this->assertTrue($activated->ok);
        $this->assertSame('updated', $activated->reason);
        $this->assertSame(2, $activated->serial);
        $this->assertSame('active', $activated->host['status']);
        $this->assertSame('federation review passed', $activated->host['status_reason']);
        $this->assertSame('open', $activated->host['join_policy']);
        $audit = $this->repo->audits[1];
        $this->assertSame('host_updated', $audit['action']);
        $this->assertContains('status', $audit['details']['changed_fields']);
        $this->assertContains('join_policy', $audit['details']['changed_fields']);
        $this->assertSame('pending', $audit['details']['from_status']);
        $this->assertSame('active', $audit['details']['to_status']);
        $this->assertDecisionLogged('update', 'updated');
    }

    public function testUpdateNoOpDoesNotBumpSerialOrAudit(): void
    {
        $created = $this->registry->create('admin-1', $this->input());
        $id = (int) $created->host['id'];

        $result = $this->registry->update('admin-1', $id, $this->input());
        $this->assertTrue($result->ok);
        $this->assertSame('unchanged', $result->reason);
        $this->assertSame(1, $result->serial);
        $this->assertCount(1, $this->repo->audits);
        $this->assertDecisionLogged('update', 'unchanged');
    }

    public function testUpdateRejectsDomainAndEnvironmentChangesAndMissingHost(): void
    {
        $created = $this->registry->create('admin-1', $this->input());
        $id = (int) $created->host['id'];

        $domain = $this->registry->update('admin-1', $id, $this->input([
            'domain' => 'renamed.example.org',
        ]));
        $this->assertSame('domain_immutable', $domain->reason);
        $this->assertDecisionLogged('update', 'domain_immutable');

        $env = $this->registry->update('admin-1', $id, $this->input([
            'environment' => 'prod',
        ]));
        $this->assertSame('environment_immutable', $env->reason);
        $this->assertDecisionLogged('update', 'environment_immutable');

        $missing = $this->registry->update('admin-1', 999, $this->input());
        $this->assertFalse($missing->ok);
        $this->assertSame('not_found', $missing->reason);
        $this->assertDecisionLogged('update', 'not_found');
        $this->assertSame(1, $this->repo->serial);
    }

    public function testUpdateValidationRejectsAndPreservesReasonWithoutTransition(): void
    {
        $created = $this->registry->create('admin-1', $this->input());
        $id = (int) $created->host['id'];

        $invalid = $this->registry->update('admin-1', $id, $this->input([
            'admin_contact' => 'nope',
        ]));
        $this->assertSame('invalid_admin_contact', $invalid->reason);
        $this->assertDecisionLogged('update', 'invalid_admin_contact');

        // Endpoint edit without a status transition keeps the recorded
        // status reason even if the form submits a different one.
        $edited = $this->registry->update('admin-1', $id, $this->input([
            'element_url' => 'https://element2.example.org',
            'status_reason' => 'drive-by reason edit',
        ]));
        $this->assertTrue($edited->ok);
        $this->assertSame('seeded pending federation review', $edited->host['status_reason']);
        $this->assertSame('https://element2.example.org', $edited->host['element_url']);
        $this->assertDecisionLogged('update', 'updated');
    }

    public function testSeedUpsertIsIdempotentAndMergesOmittedKeys(): void
    {
        $seed = $this->input();
        $first = $this->registry->upsertSeed(null, $seed);
        $this->assertSame('created', $first->reason);
        $this->assertSame(1, $first->serial);
        $this->assertDecisionLogged('seed_upsert', 'created');

        $second = $this->registry->upsertSeed(null, $seed);
        $this->assertTrue($second->ok);
        $this->assertSame('unchanged', $second->reason);
        $this->assertSame(1, $second->serial);
        $this->assertCount(1, $this->repo->audits);
        $this->assertDecisionLogged('seed_upsert', 'unchanged');

        // Partial seed entry merges over the existing row.
        $partial = $this->registry->upsertSeed(null, [
            'domain' => 'rhorho-staging.example.org',
            'admin_contact' => 'ops@example.org',
        ]);
        $this->assertSame('updated', $partial->reason);
        $this->assertSame(2, $partial->serial);
        $this->assertSame('ops@example.org', $partial->host['admin_contact']);
        $this->assertSame('Rhorho (staging)', $partial->host['display_name']);
        $this->assertDecisionLogged('seed_upsert', 'updated');
    }

    public function testSeedStatusChangeWithoutReasonIsRejected(): void
    {
        $this->registry->upsertSeed(null, $this->input());
        $result = $this->registry->upsertSeed(null, [
            'domain' => 'rhorho-staging.example.org',
            'status' => 'active',
        ]);
        $this->assertFalse($result->ok);
        $this->assertSame('status_reason_required', $result->reason);
        $this->assertSame(1, $result->serial);
        $this->assertDecisionLogged('seed_upsert', 'status_reason_required');

        $withReason = $this->registry->upsertSeed(null, [
            'domain' => 'rhorho-staging.example.org',
            'status' => 'active',
            'status_reason' => 'operator activated at deploy',
        ]);
        $this->assertTrue($withReason->ok);
        $this->assertSame('active', $withReason->host['status']);
        $this->assertSame(2, $withReason->serial);
    }

    public function testSeedInvalidEntryRejected(): void
    {
        $result = $this->registry->upsertSeed(null, ['domain' => 'bad domain']);
        $this->assertFalse($result->ok);
        $this->assertSame('invalid_domain', $result->reason);
        $this->assertDecisionLogged('seed_upsert', 'invalid_domain');
    }

    public function testListReturnsHostsAndSerialAndAuditFailureIsNonFatal(): void
    {
        $this->repo->failAudit = true;
        $created = $this->registry->create('admin-1', $this->input());
        $this->assertTrue($created->ok);
        $this->assertSame([], $this->repo->audits);
        $found = false;
        foreach ($this->capture->handler('audit')->getRecords() as $record) {
            if ($record->message === 'host registry audit write failed') {
                $found = true;
            }
        }
        $this->assertTrue($found, 'audit failure must be logged');

        $this->registry->create('admin-1', $this->input([
            'domain' => 'swordknight.example.org',
            'display_name' => 'SwordKnight',
            'environment' => 'prod',
            'status' => 'active',
            'status_reason' => 'live host',
        ]));
        $listing = $this->registry->list();
        $this->assertSame(2, $listing['serial']);
        $this->assertSame(2, $this->registry->currentSerial());
        $this->assertCount(2, $listing['hosts']);
        // prod sorts before staging in the fake, mirroring the SQL order.
        $this->assertSame('swordknight.example.org', $listing['hosts'][0]['domain']);
        $this->assertDecisionLogged('list', 'listed');
    }

    public function testClientIdsAcceptListAndDedupe(): void
    {
        $result = $this->registry->create('admin-1', $this->input([
            'client_ids' => ['a_client', 'b.client', 'a_client'],
        ]));
        $this->assertTrue($result->ok);
        $this->assertSame(['a_client', 'b.client'], $result->host['client_ids']);
    }

    public function testServerNameWithPortAccepted(): void
    {
        $result = $this->registry->create('admin-1', $this->input([
            'matrix_server_name' => 'matrix.example.org:8448',
        ]));
        $this->assertTrue($result->ok);
        $this->assertSame('matrix.example.org:8448', $result->host['matrix_server_name']);
    }
}
