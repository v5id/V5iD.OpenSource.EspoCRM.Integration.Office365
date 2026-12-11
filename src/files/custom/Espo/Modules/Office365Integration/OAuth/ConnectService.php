<?php
/*
 * V5iD Office 365 Integration for EspoCRM
 * Copyright (C) 2026 V5iD, Inc.
 *
 * This program is free software: you can redistribute it and/or modify it under the terms of the
 * GNU Affero General Public License as published by the Free Software Foundation, either version 3
 * of the License, or (at your option) any later version. See the LICENSE file for details.
 */

namespace Espo\Modules\Office365Integration\OAuth;

use Espo\Core\Exceptions\BadRequest;
use Espo\Core\Exceptions\Conflict;
use Espo\Core\Exceptions\Error;
use Espo\Core\Exceptions\Forbidden;
use Espo\Core\Field\DateTime;
use Espo\Core\Utils\Crypt;
use Espo\Core\Utils\Log;
use Espo\Entities\OAuthAccount;
use Espo\Entities\OAuthProvider;
use Espo\Entities\User;
use Espo\Modules\Office365Integration\Account\AccountService;
use Espo\Modules\Office365Integration\Account\UserAccess;
use Espo\Modules\Office365Integration\Entities\Office365Account;
use Espo\Modules\Office365Integration\Entities\Office365SyncLink;
use Espo\Modules\Office365Integration\Graph\AuthException;
use Espo\Modules\Office365Integration\Graph\GraphClientFactory;
use Espo\Modules\Office365Integration\Graph\GraphException;
use Espo\Modules\Office365Integration\Mail\EmailAccountManager;
use Espo\Modules\Office365Integration\Util\DuplicateKey;
use Espo\ORM\EntityManager;
use Espo\Tools\OAuth\ConfigDataProvider as OAuthConfigDataProvider;
use GuzzleHttp\Exception\GuzzleException;
use League\OAuth2\Client\Provider\Exception\IdentityProviderException;
use League\OAuth2\Client\Provider\GenericProvider;
use League\OAuth2\Client\Token\AccessTokenInterface;
use Throwable;

/**
 * Per-user authorization-code flow with `state` and PKCE.
 *
 * The built-in OAuthAccount connect panel is admin-only and sends neither `state` nor a PKCE challenge, so this
 * module runs its own flow but stores the resulting tokens in a built-in OAuthAccount record. Token refresh is
 * then handled by EspoCRM's TokensProvider.
 */
class ConnectService
{
    private const STATE_TTL_SECONDS = 600;

    public function __construct(
        private EntityManager $entityManager,
        private ProviderResolver $providerResolver,
        private AccountService $accountService,
        private OAuthConfigDataProvider $oAuthConfigDataProvider,
        private GraphClientFactory $graphClientFactory,
        private EmailAccountManager $emailAccountManager,
        private Crypt $crypt,
        private Log $log,
    ) {}

    /**
     * @throws Forbidden
     */
    public function startAuthorization(User $user): string
    {
        UserAccess::assertCanConnect($user);

        $provider = $this->requireProvider();
        $account = $this->accountService->getOrCreateForUser($user);

        $state = Pkce::createState();
        $verifier = Pkce::createVerifier();

        // Store the new state and advance the generation in one locked step: a new sign-in supersedes any still in
        // flight (see complete()).
        $this->storeState($account, Pkce::hashState($state), $this->crypt->encrypt($verifier));

        $params = [
            'client_id' => $provider->getClientId(),
            'response_type' => 'code',
            'response_mode' => 'query',
            'redirect_uri' => $this->oAuthConfigDataProvider->getRedirectUri(),
            'scope' => implode(' ', $provider->getScopes() ?: []),
            'state' => $state,
            'code_challenge' => Pkce::challenge($verifier),
            'code_challenge_method' => 'S256',
        ];

        $prompt = $provider->getAuthorizationPrompt();

        if ($prompt && $prompt !== 'none') {
            $params['prompt'] = $prompt;
        }

        $loginHint = $user->getEmailAddress();

        if ($loginHint) {
            $params['login_hint'] = $loginHint;
        }

        return $provider->getAuthorizationEndpoint() . '?' . http_build_query($params, '', '&', PHP_QUERY_RFC3986);
    }

    /**
     * @throws BadRequest
     * @throws Forbidden
     * @throws Conflict
     * @throws Error
     */
    public function complete(User $user, string $code, string $state): Office365Account
    {
        UserAccess::assertCanConnect($user);

        $provider = $this->requireProvider();
        $account = $this->accountService->findByUserId($user->getId());

        if (!$account) {
            throw new BadRequest("No authorization in progress.");
        }

        // State is single-use: check and consume it, and capture the generation this attempt runs under, in one
        // locked step, so neither a second callback nor a disconnect can slip in between. The generation is checked
        // again before anything is stored.
        [$generation, $verifier] = $this->consumeState($account, $state);

        $tokens = $this->exchangeCode($provider, $code, $verifier);

        // Verify with the new access token before storing anything: if this fails (another user's mailbox, profile
        // unreadable), the user's current connection and its tokens stay exactly as they were.
        $me = [];
        $msUserId = $this->verifyProfile($tokens->getToken(), $account, $me);

        // Store the tokens and switch the connection together: if any step fails, nothing of this attempt is kept
        // (no orphan token record, no half-switched account) and the previous connection stays as it was.
        $switch = function () use ($account, $provider, $user, $tokens, $msUserId, $me, $generation): void {
            // Fence: a disconnect or a newer sign-in since this attempt began bumps the generation. Checked under a
            // row lock, so neither can slip in between this check and the commit.
            if ($this->lockGeneration($account->getId()) !== $generation) {
                throw new Conflict(
                    "The connection was changed while signing in (disconnected or restarted). Try again."
                );
            }

            $oAuthAccount = $this->getOrCreateOAuthAccount($account, $provider, $user);
            $this->setTokens($oAuthAccount, $tokens);
            $this->entityManager->saveEntity($oAuthAccount);

            if ($account->getMsUserId() && $account->getMsUserId() !== $msUserId) {
                // A different mailbox: previous mappings and delta tokens are meaningless now.
                $this->resetMappings($account);
            }

            $account->set([
                'oAuthAccountId' => $oAuthAccount->getId(),
                'status' => Office365Account::STATUS_CONNECTED,
                'msUserId' => $msUserId,
                'msEmail' => strtolower((string) (($me['mail'] ?? null) ?: ($me['userPrincipalName'] ?? ''))) ?: null,
                'msDisplayName' => $me['displayName'] ?? null,
                'connectedAt' => DateTime::createNow()->toString(),
                'lastError' => null,
                'errorCount' => 0,
            ]);

            $this->entityManager->saveEntity($account);
        };

        try {
            $this->entityManager->getTransactionManager()->run($switch);
        } catch (Throwable $e) {
            if (DuplicateKey::is($e)) {
                // Another user connected the same mailbox meanwhile (unique activeMsUserId); nothing was kept.
                throw new Conflict("This Microsoft 365 account is already connected to another EspoCRM user.");
            }

            throw $e;
        }

        $this->accountService->clearCache();

        if ($account->syncMail()) {
            try {
                $this->emailAccountManager->ensure($account);
            } catch (Throwable $e) {
                // The connection itself is complete. The managed sending account is ensured again on every sync
                // run (SyncService), so this only delays sending until then.
                $this->log->warning(
                    "Office365: could not set up the sending account for {$account->getId()}: " . $e->getMessage()
                );
            }
        }

        return $account;
    }

    public function disconnect(User $user): void
    {
        $account = $this->accountService->findByUserId($user->getId());

        if (!$account) {
            return;
        }

        $accountId = $account->getId();

        // Under the account row lock, the same as the end of complete(): bump the generation first (so a sign-in
        // still in flight can no longer commit), then clear the tokens of the account as it is now.
        $this->entityManager->getTransactionManager()->run(function () use ($accountId): void {
            $this->lockGeneration($accountId);
            $this->bumpGeneration($accountId);

            /** @var ?Office365Account $current */
            $current = $this->entityManager->getEntityById(Office365Account::ENTITY_TYPE, $accountId);

            if (!$current) {
                return;
            }

            if ($current->getOAuthAccountId()) {
                /** @var ?OAuthAccount $oAuthAccount */
                $oAuthAccount = $this->entityManager
                    ->getEntityById(OAuthAccount::ENTITY_TYPE, $current->getOAuthAccountId());

                if ($oAuthAccount) {
                    $this->clearTokens($oAuthAccount);
                }
            }

            $current->set([
                'status' => Office365Account::STATUS_DISCONNECTED,
                'lastError' => null,
                'authStateHash' => null,
                'authVerifier' => null,
                'authStartedAt' => null,
            ]);

            $this->entityManager->saveEntity($current);
        });

        $this->accountService->clearCache();

        /** @var ?Office365Account $current */
        $current = $this->entityManager->getEntityById(Office365Account::ENTITY_TYPE, $accountId);

        if ($current) {
            $this->emailAccountManager->deactivate($current);
        }
    }

    /**
     * Store a new sign-in state and advance the generation, under the account row lock.
     */
    private function storeState(Office365Account $account, string $stateHash, string $encryptedVerifier): void
    {
        $startedAt = DateTime::createNow()->toString();

        $generation = $this->entityManager->getTransactionManager()->run(
            function () use ($account, $stateHash, $encryptedVerifier, $startedAt): int {
                $generation = $this->lockGeneration($account->getId()) + 1;

                $this->entityManager->getPDO()
                    ->prepare(
                        'UPDATE office365_account SET auth_state_hash = ?, auth_verifier = ?, auth_started_at = ?, ' .
                        'auth_generation = ? WHERE id = ?'
                    )
                    ->execute([$stateHash, $encryptedVerifier, $startedAt, $generation, $account->getId()]);

                return $generation;
            }
        );

        $this->setFetchedValues($account, [
            'authStateHash' => $stateHash,
            'authVerifier' => $encryptedVerifier,
            'authStartedAt' => $startedAt,
            'authGeneration' => $generation,
        ]);
    }

    /**
     * Check and consume the sign-in state, under the account row lock: the state must match and not be expired; it is
     * cleared and the generation advanced in the same transaction.
     *
     * @return array{int, string} The generation this sign-in attempt runs under, and the PKCE verifier.
     * @throws BadRequest If no matching sign-in is in progress, or it expired.
     */
    private function consumeState(Office365Account $account, string $state): array
    {
        $result = $this->entityManager->getTransactionManager()->run(function () use ($account, $state): array {
            $select = $this->entityManager->getPDO()->prepare(
                'SELECT auth_state_hash, auth_verifier, auth_started_at, auth_generation ' .
                'FROM office365_account WHERE id = ? FOR UPDATE'
            );

            $select->execute([$account->getId()]);
            $row = $select->fetch(\PDO::FETCH_ASSOC) ?: [];

            $expected = (string) ($row['auth_state_hash'] ?? '');
            $startedAt = $row['auth_started_at'] ?? null;

            if ($expected === '' || !$startedAt) {
                throw new BadRequest("No authorization in progress.");
            }

            if (!hash_equals($expected, Pkce::hashState($state))) {
                throw new BadRequest("State mismatch.");
            }

            if (
                DateTime::fromString((string) $startedAt)
                    ->addSeconds(self::STATE_TTL_SECONDS)
                    ->isLessThan(DateTime::createNow())
            ) {
                throw new BadRequest("Authorization expired. Please try again.");
            }

            $generation = (int) $row['auth_generation'] + 1;

            $this->entityManager->getPDO()
                ->prepare(
                    'UPDATE office365_account SET auth_state_hash = NULL, auth_verifier = NULL, ' .
                    'auth_started_at = NULL, auth_generation = ? WHERE id = ?'
                )
                ->execute([$generation, $account->getId()]);

            return [$generation, (string) $row['auth_verifier']];
        });

        $this->setFetchedValues($account, [
            'authStateHash' => null,
            'authVerifier' => null,
            'authStartedAt' => null,
            'authGeneration' => $result[0],
        ]);

        return [$result[0], $this->crypt->decrypt($result[1])];
    }

    private function bumpGeneration(string $accountId): void
    {
        $this->entityManager->getPDO()
            ->prepare('UPDATE office365_account SET auth_generation = auth_generation + 1 WHERE id = ?')
            ->execute([$accountId]);
    }

    /**
     * Values written with SQL above: keep the entity in step, so a later save does not write them back.
     *
     * @param array<string, mixed> $values
     */
    private function setFetchedValues(Office365Account $account, array $values): void
    {
        foreach ($values as $name => $value) {
            $account->set($name, $value);
            $account->setFetched($name, $value);
        }
    }

    /**
     * Lock the account row (inside a transaction) and read its generation.
     */
    private function lockGeneration(string $accountId): int
    {
        $select = $this->entityManager->getPDO()
            ->prepare('SELECT auth_generation FROM office365_account WHERE id = ? FOR UPDATE');

        $select->execute([$accountId]);

        return (int) $select->fetchColumn();
    }

    /**
     * @throws Forbidden
     */
    private function requireProvider(): OAuthProvider
    {
        $provider = $this->providerResolver->getActive();

        if (!$provider) {
            throw new Forbidden("Microsoft 365 integration is not configured by the administrator.");
        }

        return $provider;
    }


    /**
     * @throws Error
     */
    private function exchangeCode(OAuthProvider $provider, string $code, string $verifier): AccessTokenInterface
    {
        $secret = $provider->getClientSecret();

        $client = new GenericProvider([
            'clientId' => $provider->getClientId(),
            'clientSecret' => $secret ? $this->crypt->decrypt($secret) : null,
            'redirectUri' => $this->oAuthConfigDataProvider->getRedirectUri(),
            'urlAuthorize' => (string) $provider->getAuthorizationEndpoint(),
            'urlAccessToken' => (string) $provider->getTokenEndpoint(),
            'urlResourceOwnerDetails' => 'https://graph.microsoft.com/oidc/userinfo',
        ]);

        try {
            return $client->getAccessToken('authorization_code', [
                'code' => $code,
                'code_verifier' => $verifier,
            ]);
        } catch (IdentityProviderException $e) {
            $this->log->warning("Office365: token exchange rejected: " . $e->getMessage());

            throw new Error("Microsoft rejected the authorization code: " . $e->getMessage());
        } catch (GuzzleException $e) {
            throw new Error("Token request failed: " . $e->getMessage());
        }
    }

    private function getOrCreateOAuthAccount(
        Office365Account $account,
        OAuthProvider $provider,
        User $user
    ): OAuthAccount {
        if ($account->getOAuthAccountId()) {
            /** @var ?OAuthAccount $existing */
            $existing = $this->entityManager
                ->getEntityById(OAuthAccount::ENTITY_TYPE, $account->getOAuthAccountId());

            if ($existing && $existing->get('providerId') === $provider->getId()) {
                return $existing;
            }
        }

        /** @var OAuthAccount $oAuthAccount */
        $oAuthAccount = $this->entityManager->getNewEntity(OAuthAccount::ENTITY_TYPE);

        $oAuthAccount->set([
            'name' => 'Microsoft 365 - ' . ($user->getUserName() ?? $user->getId()),
            'providerId' => $provider->getId(),
            'userId' => $user->getId(),
            'description' => 'Managed by the Microsoft 365 integration. Do not edit.',
        ]);

        return $oAuthAccount;
    }

    /**
     * Mirrors EspoCRM's (internal) TokenSetter: tokens are encrypted at rest.
     */
    private function setTokens(OAuthAccount $oAuthAccount, AccessTokenInterface $tokens): void
    {
        $refreshToken = $tokens->getRefreshToken();

        $oAuthAccount->setAccessToken($this->crypt->encrypt($tokens->getToken()));
        $oAuthAccount->setRefreshToken($refreshToken ? $this->crypt->encrypt($refreshToken) : null);
        $oAuthAccount->setExpiresAt(
            $tokens->getExpires() !== null ? DateTime::fromTimestamp($tokens->getExpires()) : null
        );
    }

    private function clearTokens(OAuthAccount $oAuthAccount): void
    {
        $oAuthAccount->setAccessToken(null);
        $oAuthAccount->setRefreshToken(null);
        $oAuthAccount->setExpiresAt(null);

        $this->entityManager->saveEntity($oAuthAccount);
    }

    /**
     * Read the Microsoft 365 profile with the new access token and check the mailbox may be connected to this user.
     *
     * @param-out array<string, mixed> $me
     * @return string The Microsoft 365 user ID.
     * @throws Error
     * @throws Conflict
     */
    private function verifyProfile(string $accessToken, Office365Account $account, mixed &$me): string
    {
        try {
            $me = $this->graphClientFactory
                ->createForAccessToken($accessToken)
                ->get('/me', ['$select' => 'id,displayName,mail,userPrincipalName']);
        } catch (GraphException|AuthException $e) {
            throw new Error("Could not read the Microsoft 365 profile: " . $e->getMessage());
        }

        $msUserId = (string) ($me['id'] ?? '');

        if ($msUserId === '') {
            throw new Error("Microsoft 365 profile has no ID.");
        }

        $this->assertNotConnectedElsewhere($msUserId, $account);

        return $msUserId;
    }

    /**
     * @throws Conflict
     */
    private function assertNotConnectedElsewhere(string $msUserId, Office365Account $account): void
    {
        $other = $this->entityManager
            ->getRDBRepository(Office365Account::ENTITY_TYPE)
            ->where([
                'msUserId' => $msUserId,
                'id!=' => $account->getId(),
                'status!=' => Office365Account::STATUS_DISCONNECTED,
            ])
            ->findOne();

        if ($other) {
            throw new Conflict("This Microsoft 365 account is already connected to another EspoCRM user.");
        }
    }

    private function resetMappings(Office365Account $account): void
    {
        $delete = $this->entityManager->getQueryBuilder()
            ->delete()
            ->from(Office365SyncLink::ENTITY_TYPE)
            ->where(['office365AccountId' => $account->getId()])
            ->build();

        $this->entityManager->getQueryExecutor()->execute($delete);

        $account->resetSyncState();
        $account->set('contactFolderId', null);
    }
}
