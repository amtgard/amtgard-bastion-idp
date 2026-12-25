<?php

declare(strict_types=1);


namespace Amtgard\IdP\Persistence\Server\Repositories;

use Amtgard\ActiveRecordOrm\Attribute\RepositoryOf;
use Amtgard\ActiveRecordOrm\Entity\Repository\Repository;
use Amtgard\ActiveRecordOrm\EntityManager;
use Amtgard\ActiveRecordOrm\Interface\EntityRepositoryInterface;
use Amtgard\ActiveRecordOrm\Query\OrderBy;
use Amtgard\IdP\Persistence\Server\Entities\OAuth\OAuthClient;
use Amtgard\IdP\Persistence\Server\Entities\Repository\Client;
use Amtgard\IdP\Persistence\Server\Entities\Repository\ClientAccess;
use Amtgard\IdP\Utility\Log\UsesIdpLogging;
use Amtgard\IdP\Utility\Security\RedirectValidator;
use League\OAuth2\Server\Entities\ClientEntityInterface;
use League\OAuth2\Server\Repositories\ClientRepositoryInterface;
use Optional\Optional;

#[RepositoryOf('clients', Client::class)]
class ClientRepository extends Repository implements EntityRepositoryInterface, ClientRepositoryInterface
{
    use UsesIdpLogging;

    static function getTableName()
    {
        return 'clients';
    }

    public static function getEntityClass()
    {
        return Client::class;
    }

    public function getAllClients(): array
    {
        $this->clear();
        $this->find();
        $clients = [];
        while ($this->next()) {
            $clients[] = $this->getCurrent();
        }
        return $clients;
    }

    public function findClientByIdentifier(string $clientIdentifier): ?Client
    {
        /** @var Client|null $client */
        $client = $this->fetchBy('identifier', $clientIdentifier);
        if ($client === null) {
            $this->logOauth()->debug('oauth unknown client', ['client_id' => $clientIdentifier]);
        }

        return $client;
    }

    /**
     * Clients a user may administer (redirect URI, IAM service, IAM format) via client_access.
     *
     * @return Client[]
     */
    public function findClientsGrantedToUser(int $userId): array
    {
        $clientIds = array_map(
            fn (ClientAccess $row) => $row->getClientDbId(),
            $this->accessRepository()->findByUserId($userId)
        );
        if ($clientIds === []) {
            return [];
        }

        $this->clear();
        $this->getTable()->in('id', $clientIds);
        $this->orderBy('name', OrderBy::ASC);
        $this->find();

        $clients = [];
        while ($this->next()) {
            /** @var Client $client */
            $client = $this->getCurrent();
            $clients[] = $client;
        }

        return $clients;
    }

    protected function accessRepository(): ClientAccessRepository
    {
        /** @var ClientAccessRepository $access */
        $access = EntityManager::getManager()->getRepository(ClientAccessRepository::class);

        return $access;
    }

    public function findActiveClientsForUser($userId)
    {
        $this->clear();
        $this->query("SELECT c.id, c.name, c.client_id
                      FROM user_client_authorizations uca
                      LEFT JOIN clients c ON uca.client_id = c.id
                      INNER JOIN users u on uca.user_identifier = u.user_id
                      WHERE u.id = :user_id
                      GROUP by c.client_id");
        $this->user_id = $userId;
        $this->execute();

        $clients = [];
        while ($this->next()) {
            /** @var Client $client */
            $client = $this->getEntity();
            $clients[] = [
                'client_id' => $client->client_id,
                'client_name' => $client->name
            ];
        }
        return $clients;
    }

    public function getClientEntity($clientIdentifier): ?ClientEntityInterface
    {
        /** @var Client|null $client */
        $client = $this->fetchBy('identifier', $clientIdentifier);
        if ($client === null) {
            $this->logOauth()->debug('oauth client entity miss', ['client_id' => (string) $clientIdentifier]);

            return null;
        }

        return Optional::ofNullable($client)
            ->map(function (Client $client): OAuthClient {
                $redirectUris = json_decode($client->getRedirectUri());
                if (!is_array($redirectUris)) {
                    $redirectUris = [$client->getRedirectUri()];
                }
                // Defense in depth (blocker 5): a legacy/backslash
                // URI in the row never reaches League matching.
                $redirectUris = array_values(array_filter(
                    $redirectUris,
                    static fn ($uri): bool => is_string($uri)
                        && RedirectValidator::isValidClientRedirectUri($uri)
                ));

                return OAuthClient::builder()
                    ->clientEntity($client)
                    ->identifier($client->getIdentifier())
                    ->isConfidential($client->getIsConfidential())
                    ->name($client->getName())
                    ->redirectUri($redirectUris)
                    ->build();
            })
            ->orElse(null);
    }

    public function validateClient($clientIdentifier, $clientSecret, $grantType): bool
    {
        /** @var OAuthClient|null $client */
        $client = $this->getClientEntity($clientIdentifier);
        $self = $this;

        $valid = Optional::ofNullable($client)
            ->map(function ($client) use ($clientSecret, $grantType, $self) {
                $secretValid = hash_equals((string) $client->getClientEntity()->getClientSecret(), (string) $clientSecret);

                return $secretValid && $self->validateGrant($client, $grantType);
            })
            ->orElse(false);

        if (!$valid) {
            $this->logOauth()->warning('oauth client validation failed', [
                'client_id' => (string) $clientIdentifier,
                'grant_type' => (string) $grantType,
            ]);
        }

        return $valid;
    }

    private function validateGrant(OAuthClient $client, string $grantType): bool
    {
        return true;
    }
}
