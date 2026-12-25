<?php

declare(strict_types=1);

namespace Amtgard\IdP\Persistence\Client\Repositories;

/**
 * Storage port for the synthetic account seed (identity registry
 * design §7). Plain-array shapes keep SyntheticAccountSeeder
 * unit-testable without AARO; the implementation wraps the existing
 * user/login/client repositories. Client secrets pass through the
 * client shape for comparison only and must never be logged.
 */
interface SyntheticSeedStoreInterface
{
    /** @return array{db_id: int, uuid: string}|null */
    public function findUserByEmail(string $email): ?array;

    /** @return array{db_id: int, uuid: string} */
    public function createUser(string $email, string $firstName, string $lastName): array;

    /**
     * Create the local login, rotate its password, or leave it when
     * the password already matches (idempotent re-seed).
     *
     * @return string 'created'|'rotated'|'unchanged'
     */
    public function upsertLocalPassword(int $userDbId, string $password): string;

    /** Policy claims are how admin is granted; synthetic must hold none. */
    public function countPolicyClaims(int $userDbId): int;

    /**
     * @return array{identifier: string, secret: string, name: string,
     *     redirect_uri: string, is_confidential: bool, is_dev: bool,
     *     requires_username_claim: bool, iam_service: string|null}|null
     */
    public function findClient(string $identifier): ?array;

    /**
     * Create or update the client row to exactly these fields.
     *
     * @param array{identifier: string, secret: string, name: string,
     *     redirect_uri: string, is_confidential: bool, is_dev: bool,
     *     requires_username_claim: bool, iam_service: string|null} $fields
     */
    public function saveClient(array $fields): void;
}
