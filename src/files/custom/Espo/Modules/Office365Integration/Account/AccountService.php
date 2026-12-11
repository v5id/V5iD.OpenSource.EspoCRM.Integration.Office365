<?php
/*
 * V5iD Office 365 Integration for EspoCRM
 * Copyright (C) 2026 V5iD, Inc.
 *
 * This program is free software: you can redistribute it and/or modify it under the terms of the
 * GNU Affero General Public License as published by the Free Software Foundation, either version 3
 * of the License, or (at your option) any later version. See the LICENSE file for details.
 */

namespace Espo\Modules\Office365Integration\Account;

use DateInterval;
use DateTimeImmutable;
use DateTimeZone;
use Espo\Core\Utils\DateTime as DateTimeUtil;
use Espo\Entities\User;
use Espo\Modules\Office365Integration\Entities\Office365Account;
use Espo\ORM\EntityManager;
use Espo\ORM\Name\Attribute;

/**
 * Lookup, creation and locking of per-user Microsoft 365 connections.
 */
class AccountService
{
    public const LEASE_MINUTES = 10;

    /** @var array<string, ?Office365Account> */
    private array $connectedCache = [];

    public function __construct(
        private EntityManager $entityManager,
    ) {}

    public function getById(string $id): ?Office365Account
    {
        /** @var ?Office365Account */
        return $this->entityManager->getEntityById(Office365Account::ENTITY_TYPE, $id);
    }

    public function findByUserId(string $userId): ?Office365Account
    {
        /** @var ?Office365Account */
        return $this->entityManager
            ->getRDBRepository(Office365Account::ENTITY_TYPE)
            ->where(['userId' => $userId])
            ->findOne();
    }

    public function getOrCreateForUser(User $user): Office365Account
    {
        $account = $this->findByUserId($user->getId());

        if ($account) {
            return $account;
        }

        /** @var Office365Account $account */
        $account = $this->entityManager->getNewEntity(Office365Account::ENTITY_TYPE);

        $account->set([
            'name' => $user->getName() ?: $user->getUserName(),
            'userId' => $user->getId(),
            'status' => Office365Account::STATUS_DISCONNECTED,
            'syncMail' => false,
            'syncCalendar' => false,
            'syncContacts' => false,
        ]);

        $this->entityManager->saveEntity($account);

        return $account;
    }

    /**
     * Connected account of a user, cached for the request. Used by hooks, so it must be cheap.
     */
    public function findConnectedByUserId(string $userId): ?Office365Account
    {
        if (array_key_exists($userId, $this->connectedCache)) {
            return $this->connectedCache[$userId];
        }

        /** @var ?Office365Account $account */
        $account = $this->entityManager
            ->getRDBRepository(Office365Account::ENTITY_TYPE)
            ->where([
                'userId' => $userId,
                'status' => Office365Account::STATUS_CONNECTED,
            ])
            ->findOne();

        $this->connectedCache[$userId] = $account;

        return $account;
    }

    /** @var array<string, ?Office365Account> */
    private array $ownerCache = [];

    /**
     * The user's connection whatever its status (paused, disconnected, error), cached for the request. Change
     * tracking needs ownership independent of whether syncing is currently possible.
     */
    public function findByUserIdCached(string $userId): ?Office365Account
    {
        if (!array_key_exists($userId, $this->ownerCache)) {
            $this->ownerCache[$userId] = $this->findByUserId($userId);
        }

        return $this->ownerCache[$userId];
    }

    public function clearCache(): void
    {
        $this->connectedCache = [];
        $this->ownerCache = [];
    }

    /**
     * Atomically take the per-account sync lock (a lease). Prevents a manual "Sync now" job and the scheduled job
     * from processing the same account concurrently.
     *
     * @return ?string An ownership token, or null if another run holds an unexpired lease.
     */
    public function acquireLock(string $id, int $minutes = self::LEASE_MINUTES): ?string
    {
        $now = new DateTimeImmutable('now', new DateTimeZone('UTC'));
        $token = bin2hex(random_bytes(16));

        $query = $this->entityManager->getQueryBuilder()
            ->update()
            ->in(Office365Account::ENTITY_TYPE)
            ->set([
                'syncLockedUntil' => $this->until($minutes),
                'syncLockToken' => $token,
            ])
            ->where([
                Attribute::ID => $id,
                'OR' => [
                    ['syncLockedUntil' => null],
                    ['syncLockedUntil<' => $now->format(DateTimeUtil::SYSTEM_DATE_TIME_FORMAT)],
                ],
            ])
            ->build();

        return $this->entityManager->getQueryExecutor()->execute($query)->rowCount() === 1 ? $token : null;
    }

    /**
     * Extend the lease, only if this run still owns it.
     */
    public function renewLock(string $id, string $token, int $minutes = self::LEASE_MINUTES): bool
    {
        $query = $this->entityManager->getQueryBuilder()
            ->update()
            ->in(Office365Account::ENTITY_TYPE)
            ->set(['syncLockedUntil' => $this->until($minutes)])
            ->where([
                Attribute::ID => $id,
                'syncLockToken' => $token,
            ])
            ->build();

        $this->entityManager->getQueryExecutor()->execute($query);

        // Not rowCount(): MySQL counts only rows whose values changed, and a renewal within the same second writes
        // the same expiry. Ownership is what matters.
        return $this->entityManager
            ->getRDBRepository(Office365Account::ENTITY_TYPE)
            ->where([
                Attribute::ID => $id,
                'syncLockToken' => $token,
            ])
            ->count() === 1;
    }

    /**
     * Release the lease, only if this run still owns it, so a run whose lease expired cannot unlock a newer run.
     */
    public function releaseLock(string $id, string $token): void
    {
        $query = $this->entityManager->getQueryBuilder()
            ->update()
            ->in(Office365Account::ENTITY_TYPE)
            ->set([
                'syncLockedUntil' => null,
                'syncLockToken' => null,
            ])
            ->where([
                Attribute::ID => $id,
                'syncLockToken' => $token,
            ])
            ->build();

        $this->entityManager->getQueryExecutor()->execute($query);
    }

    private function until(int $minutes): string
    {
        return (new DateTimeImmutable('now', new DateTimeZone('UTC')))
            ->add(new DateInterval('PT' . $minutes . 'M'))
            ->format(DateTimeUtil::SYSTEM_DATE_TIME_FORMAT);
    }

    /**
     * @return array<string, mixed>
     */
    public function toClientData(?Office365Account $account): ?array
    {
        if (!$account) {
            return null;
        }

        return [
            'id' => $account->getId(),
            'status' => $account->getStatus(),
            'msEmail' => $account->getMsEmail(),
            'msDisplayName' => $account->get('msDisplayName'),
            'syncMail' => $account->syncMail(),
            'syncCalendar' => $account->syncCalendar(),
            'syncContacts' => $account->syncContacts(),
            'mailFetchSince' => $account->getMailFetchSince(),
            'lastSyncAt' => $account->get('lastSyncAt'),
            'lastError' => $account->get('lastError'),
            'connectedAt' => $account->get('connectedAt'),
        ];
    }
}
