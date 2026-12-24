<?php

declare(strict_types=1);

namespace Amtgard\IdP\Tests\Support;

use Amtgard\IdP\Persistence\Client\Repositories\HostRepositoryInterface;
use Amtgard\IdP\Persistence\Client\Repositories\PrimaryHomeRepositoryInterface;
use Amtgard\IdP\Services\Host\PrimaryHome;
use LogicException;

/**
 * PrimaryHome service backed by in-memory storage for tests that only
 * need the claim-resolution behaviour: pass a domain for a public,
 * active primary home, or null for no preference (claim omitted).
 */
final class PrimaryHomeTestFactory
{
    public static function create(?string $publicDomain = null): PrimaryHome
    {
        $preferences = new class ($publicDomain) implements PrimaryHomeRepositoryInterface {
            public function __construct(private readonly ?string $domain)
            {
            }

            public function preferenceForUser(string $userUuid): ?array
            {
                if ($this->domain === null) {
                    return [
                        'primary_host_id' => null,
                        'primary_home_visibility' => 'private',
                        'host_id' => null,
                        'domain' => null,
                        'display_name' => null,
                        'environment' => null,
                        'status' => null,
                    ];
                }

                return [
                    'primary_host_id' => 1,
                    'primary_home_visibility' => 'public',
                    'host_id' => 1,
                    'domain' => $this->domain,
                    'display_name' => 'Test Host',
                    'environment' => 'staging',
                    'status' => 'active',
                ];
            }

            public function updatePreference(string $userUuid, ?int $primaryHostId, string $visibility): void
            {
                throw new LogicException('PrimaryHomeTestFactory storage is read-only');
            }
        };

        $hosts = new class ($publicDomain) implements HostRepositoryInterface {
            public function __construct(private readonly ?string $domain)
            {
            }

            public function listHosts(): array
            {
                return $this->domain === null ? [] : [[
                    'id' => 1,
                    'domain' => $this->domain,
                    'display_name' => 'Test Host',
                    'environment' => 'staging',
                    'status' => 'active',
                ]];
            }

            public function findById(int $id): ?array
            {
                return $id === 1 ? ($this->listHosts()[0] ?? null) : null;
            }

            public function findByDomain(string $domain): ?array
            {
                return $domain === $this->domain ? ($this->listHosts()[0] ?? null) : null;
            }

            public function insertHost(array $row): void
            {
                throw new LogicException('PrimaryHomeTestFactory storage is read-only');
            }

            public function updateHost(int $id, array $row): void
            {
                throw new LogicException('PrimaryHomeTestFactory storage is read-only');
            }

            public function incrementSerial(string $updatedAt): int
            {
                throw new LogicException('PrimaryHomeTestFactory storage is read-only');
            }

            public function currentSerial(): int
            {
                return 0;
            }

            public function audit(?string $actorUserId, string $action, string $subject, array $details): void
            {
                throw new LogicException('PrimaryHomeTestFactory storage is read-only');
            }
        };

        return new PrimaryHome($preferences, $hosts, CapturedIdpLogging::create()->idpLogging);
    }
}
