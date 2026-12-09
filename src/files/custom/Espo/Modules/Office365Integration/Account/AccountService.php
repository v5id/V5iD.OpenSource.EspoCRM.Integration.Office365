<?php
/*
 * V5iD Office 365 Integration for EspoCRM
 * Copyright (C) 2026 V5iD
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

    public function clearCache(): void
    {
        $this->connectedCache = [];
    }

    /**
     * Atomically take the per-account sync lock. Prevents a manual "Sync now" job and the scheduled job from
     * processing the same account concurrently.
     */
    public function acquireLock(string $id, int $minutes = 20): bool
    {
        $now = new DateTimeImmutable('now', new DateTimeZone('UTC'));
        $until = $now->add(new DateInterval('PT' . $minutes . 'M'));

        $query = $this->entityManager->getQueryBuilder()
            ->update()
            ->in(Office365Account::ENTITY_TYPE)
            ->set(['syncLockedUntil' => $until->format(DateTimeUtil::SYSTEM_DATE_TIME_FORMAT)])
            ->where([
                Attribute::ID => $id,
                'OR' => [
                    ['syncLockedUntil' => null],
                    ['syncLockedUntil<' => $now->format(DateTimeUtil::SYSTEM_DATE_TIME_FORMAT)],
                ],
            ])
            ->build();

        $statement = $this->entityManager->getQueryExecutor()->execute($query);

        return $statement->rowCount() === 1;
    }

    public function releaseLock(string $id): void
    {
        $query = $this->entityManager->getQueryBuilder()
            ->update()
            ->in(Office365Account::ENTITY_TYPE)
            ->set(['syncLockedUntil' => null])
            ->where([Attribute::ID => $id])
            ->build();

        $this->entityManager->getQueryExecutor()->execute($query);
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
