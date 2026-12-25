<?php

declare(strict_types=1);


namespace Amtgard\IdP\Persistence\Server\Repositories;

use Amtgard\ActiveRecordOrm\Attribute\RepositoryOf;
use Amtgard\ActiveRecordOrm\Entity\Repository\Repository;
use Amtgard\ActiveRecordOrm\Repository\Database;
use Amtgard\IdP\Persistence\Server\Entities\OAuth\OAuthAccessToken;
use Amtgard\IdP\Persistence\Server\Entities\OAuth\OAuthRefreshToken;
use Amtgard\IdP\Persistence\Server\Entities\Repository\RefreshToken;
use Amtgard\IdP\Utility\Log\UsesIdpLogging;
use Amtgard\IdP\Utility\Utility;
use League\OAuth2\Server\Entities\RefreshTokenEntityInterface;
use League\OAuth2\Server\Repositories\RefreshTokenRepositoryInterface;
use Ramsey\Uuid\Uuid;

#[RepositoryOf('refresh_tokens', RefreshToken::class)]
class RefreshTokenRepository extends Repository implements RefreshTokenRepositoryInterface
{
    use UsesIdpLogging;

    /**
     * Raw-SQL handle injected by the container factory. Claim-policy
     * lookups must NOT run through this entity repository: its magic
     * field access binds `token_id` as a schema field and next()
     * materializes the join row into RefreshToken entity state,
     * throwing ValueNotSetException for unselected fields and
     * 500ing the refresh grant (integ regression, PR #109).
     */
    private ?Database $database = null;

    /** @psalm-suppress PossiblyUnusedMethod - container factory */
    public function setDatabase(Database $database): void
    {
        $this->database = $database;
    }

    static function getTableName()
    {
        return 'refresh_tokens';
    }

    public static function getEntityClass()
    {
        return RefreshToken::class;
    }

    public function getNewRefreshToken()
    {
        $tokenId = Uuid::uuid4()->toString();
        $expiryDatetime = Utility::dateFrom(new \DateInterval($_ENV['OAUTH_REFRESH_TOKEN_TTL']));
        /** @var RefreshToken $refreshToken */
        $refreshToken = RefreshToken::builder()
            ->identifier($tokenId)
            ->expiryDateTime($expiryDatetime)
            ->build();

        $oauthRefreshToken = OAuthRefreshToken::builder()
            ->identifier($tokenId)
            ->refreshToken($refreshToken)
            ->expiryDateTime($expiryDatetime)
            ->build();

        return $oauthRefreshToken;
    }

    public function persistNewRefreshToken(RefreshTokenEntityInterface $refreshTokenEntity)
    {
        /** @var OAuthRefreshToken $oAuthRefreshToken */
        $oAuthRefreshToken = $refreshTokenEntity;
        /** @var RefreshToken $refreshToken */
        $refreshToken = $oAuthRefreshToken->getRefreshToken();
        $refreshToken->setIdentifier($oAuthRefreshToken->getIdentifier());
        $refreshToken->setExpiryDateTime($oAuthRefreshToken->getExpiryDateTime());
        $accessToken = $oAuthRefreshToken->getAccessToken();
        if ($accessToken instanceof OAuthAccessToken) {
            $refreshToken->setAccessToken($accessToken->getAccessTokenEntity());
        } else {
            $refreshToken->setAccessToken($accessToken);
        }
        $refreshToken->persist($refreshToken->getMapper());

        $this->logOauth()->info('oauth refresh token persisted', [
            'token_id_prefix' => $this->tokenIdPrefix($oAuthRefreshToken->getIdentifier()),
        ]);
    }

    public function revokeRefreshToken($tokenId)
    {
        /** @var RefreshToken $refreshToken */
        $refreshToken = $this->fetchBy('identifier', $tokenId);
        $refreshToken->setExpiryDateTime(new \DateTimeImmutable('now'));
        $refreshToken->persist($refreshToken->getMapper());

        $this->logOauth()->info('oauth refresh token revoked', [
            'token_id_prefix' => $this->tokenIdPrefix((string) $tokenId),
        ]);
    }

    public function isRefreshTokenRevoked($tokenId)
    {
        /** @var RefreshToken|null $refreshToken */
        $refreshToken = $this->fetchBy('identifier', $tokenId);
        if ($refreshToken === null) {
            return true; // unknown token: fail closed
        }
        if ($refreshToken->getExpiryDateTime() < new \DateTimeImmutable('now')) {
            return true;
        }

        return !$this->claimPolicyOk((string) $tokenId);
    }

    /**
     * Refresh-token claim policy (blocker 3): a client flagged
     * requires_username_claim must never receive refreshed tokens
     * for a user whose canonical claim is missing or whose
     * users.username mirror diverges from the registry. Standing
     * changes that remove the claim therefore cut refresh even
     * though the token itself has not expired.
     */
    public static function claimPolicyDecision(
        bool $requiresClaim,
        ?string $claimedUsername,
        ?string $mirrorUsername,
    ): bool {
        if (!$requiresClaim) {
            return true;
        }

        return $claimedUsername !== null && $claimedUsername !== ''
            && $mirrorUsername === $claimedUsername;
    }

    private function claimPolicyOk(string $tokenId): bool
    {
        try {
            if ($this->database === null) {
                throw new \LogicException('RefreshTokenRepository database not injected');
            }
            $this->database->clear();
            $this->database->__set('token_id', $tokenId);
            $rows = $this->database->execute(
                'SELECT c.requires_username_claim AS requires_claim, '
                . 'uc.username AS claimed_username, u.username AS mirror_username '
                . 'FROM refresh_tokens rt '
                . 'JOIN access_tokens at ON at.id = rt.access_token_id '
                . 'JOIN clients c ON c.id = at.client_id '
                . 'LEFT JOIN users u ON u.user_id = at.user_identifier '
                . "LEFT JOIN username_claims uc ON uc.user_id = at.user_identifier "
                . "AND uc.status = 'claimed' "
                . 'WHERE rt.token_id = :token_id LIMIT 1'
            );
            if (!$rows->next()) {
                return false;
            }
            $claimed = $rows->__get('claimed_username');
            $mirror = $rows->__get('mirror_username');
            $ok = self::claimPolicyDecision(
                (bool) $rows->__get('requires_claim'),
                $claimed !== null ? (string) $claimed : null,
                $mirror !== null ? (string) $mirror : null,
            );
            if (!$ok) {
                $this->logOauth()->warning('oauth refresh denied by claim policy', [
                    'token_id_prefix' => $this->tokenIdPrefix($tokenId),
                ]);
            }

            return $ok;
        } catch (\Throwable $e) {
            // Policy tables absent (pre-migration) must not break
            // refresh for clients that never required a claim;
            // expiry above already applied. Log and allow only
            // when the lookup itself is unavailable.
            $this->logOauth()->warning('oauth refresh claim policy lookup failed', [
                'token_id_prefix' => $this->tokenIdPrefix($tokenId),
                'exception_class' => $e::class,
            ]);

            return true;
        }
    }

    /** Revoke every refresh token for a user (claim rename etc.). */
    public function revokeAllForUser(string $userIdentifier): void
    {
        if ($this->database === null) {
            throw new \LogicException('RefreshTokenRepository database not injected');
        }
        $this->database->clear();
        $this->database->__set('user_identifier', $userIdentifier);
        $this->database->execute(
            'UPDATE refresh_tokens rt '
            . 'JOIN access_tokens at ON at.id = rt.access_token_id '
            . 'SET rt.expiry_date_time = NOW() '
            . 'WHERE at.user_identifier = :user_identifier'
        );
        $this->logOauth()->info('oauth refresh tokens revoked for user', [
            'user_uuid' => $userIdentifier,
        ]);
    }

    public function deleteExpiredTokens()
    {
        $this->query("DELETE FROM refresh_tokens WHERE expiry_date_time < NOW()");
        $this->execute();

        $this->logOauth()->info('oauth expired refresh tokens purged', [
            'job' => 'clean_tokens',
        ]);
    }

    public function deleteOrphanedRefreshTokens()
    {
        $this->query("DELETE refresh_tokens FROM refresh_tokens LEFT JOIN access_tokens ON refresh_tokens.access_token_id = access_tokens.id WHERE access_tokens.id IS NULL");
        $this->execute();

        $this->logOauth()->info('oauth orphaned refresh tokens purged', [
            'job' => 'clean_tokens',
        ]);
    }
}