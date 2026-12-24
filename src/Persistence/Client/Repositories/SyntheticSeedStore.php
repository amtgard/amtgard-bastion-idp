<?php

declare(strict_types=1);

namespace Amtgard\IdP\Persistence\Client\Repositories;

use Amtgard\ActiveRecordOrm\EntityManager;
use Amtgard\ActiveRecordOrm\Repository\Database;
use Amtgard\IdP\Persistence\Client\Entities\UserEntity;
use Amtgard\IdP\Persistence\Server\Entities\Repository\Client;
use Amtgard\IdP\Persistence\Server\Repositories\ClientRepository;
use RuntimeException;

/**
 * Synthetic seed storage over the existing user/login/client
 * repositories (identity registry design §7) — the synthetic
 * account is an ordinary local-password user, so it is created
 * exactly the way registration creates one. The policy-claim count
 * is a raw query in the UsernameClaimRepository pattern.
 */
final class SyntheticSeedStore implements SyntheticSeedStoreInterface
{
    public function __construct(
        private readonly UserRepository $users,
        private readonly UserLoginRepository $logins,
        private readonly ClientRepository $clients,
        private readonly Database $database,
    ) {
    }

    #[\Override]
    public function findUserByEmail(string $email): ?array
    {
        $user = $this->users->getUserByEmail($email);

        return $user === null ? null : self::userShape($user);
    }

    #[\Override]
    public function createUser(string $email, string $firstName, string $lastName): array
    {
        return self::userShape($this->users->createLocalUser($email, $firstName, $lastName));
    }

    #[\Override]
    public function upsertLocalPassword(int $userDbId, string $password): string
    {
        $user = $this->users->findUserById($userDbId);
        if ($user === null) {
            throw new RuntimeException('synthetic user vanished during seed');
        }

        $login = $this->logins->getLoginByUser($user);
        if ($login === null) {
            $this->logins->createLocalLogin($user, $password);

            return 'created';
        }

        if (password_verify($password, (string) $login->getPassword())) {
            return 'unchanged';
        }

        $login->setPassword(password_hash($password, PASSWORD_DEFAULT));
        EntityManager::getManager()->persist($login);

        return 'rotated';
    }

    #[\Override]
    public function countPolicyClaims(int $userDbId): int
    {
        $this->database->clear();
        $this->database->__set('user_id', $userDbId);
        $recordSet = $this->database->execute(
            'SELECT COUNT(*) AS claim_count FROM user_policy_claims WHERE user_id = :user_id',
        );
        if (!$recordSet->next()) {
            return 0;
        }

        return (int) $recordSet->claim_count;
    }

    #[\Override]
    public function findClient(string $identifier): ?array
    {
        $client = $this->clients->findClientByIdentifier($identifier);

        return $client === null ? null : self::clientShape($client);
    }

    #[\Override]
    public function saveClient(array $fields): void
    {
        $client = $this->clients->findClientByIdentifier($fields['identifier']);
        if ($client === null) {
            $client = Client::builder()
                ->identifier($fields['identifier'])
                ->clientSecret($fields['secret'])
                ->name($fields['name'])
                ->redirectUri($fields['redirect_uri'])
                ->isConfidential($fields['is_confidential'])
                ->isDev($fields['is_dev'])
                ->requiresUsernameClaim($fields['requires_username_claim'])
                ->iamService($fields['iam_service'])
                ->iamServiceFormat(null)
                ->build();
        } else {
            $client->setClientSecret($fields['secret']);
            $client->setName($fields['name']);
            $client->setRedirectUri($fields['redirect_uri']);
            $client->setIsConfidential($fields['is_confidential']);
            $client->setIsDev($fields['is_dev']);
            $client->setRequiresUsernameClaim($fields['requires_username_claim']);
            $client->setIamService($fields['iam_service']);
            $client->setIamServiceFormat(null);
        }

        EntityManager::getManager()->persist($client);
    }

    /** @return array{db_id: int, uuid: string} */
    private static function userShape(UserEntity $user): array
    {
        return [
            'db_id' => (int) $user->getId(),
            'uuid' => (string) $user->getUserId(),
        ];
    }

    /**
     * @return array{identifier: string, secret: string, name: string,
     *     redirect_uri: string, is_confidential: bool, is_dev: bool,
     *     requires_username_claim: bool, iam_service: string|null}
     */
    private static function clientShape(Client $client): array
    {
        $iamService = $client->getIamService();

        return [
            'identifier' => (string) $client->getIdentifier(),
            'secret' => (string) $client->getClientSecret(),
            'name' => (string) $client->getName(),
            'redirect_uri' => (string) $client->getRedirectUri(),
            'is_confidential' => (bool) $client->getIsConfidential(),
            'is_dev' => (bool) $client->getIsDev(),
            'requires_username_claim' => (bool) $client->getRequiresUsernameClaim(),
            'iam_service' => is_string($iamService) && $iamService !== '' ? $iamService : null,
        ];
    }
}
