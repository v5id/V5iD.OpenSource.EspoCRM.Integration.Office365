<?php
/*
 * V5iD Office 365 Integration for EspoCRM
 * Copyright (C) 2026 V5iD
 *
 * This program is free software: you can redistribute it and/or modify it under the terms of the
 * GNU Affero General Public License as published by the Free Software Foundation, either version 3
 * of the License, or (at your option) any later version. See the LICENSE file for details.
 */

namespace Espo\Modules\Office365Integration\Sync;

use Espo\Core\Field\DateTime;
use Espo\Modules\Office365Integration\Entities\Office365SyncLink;
use Espo\ORM\EntityManager;

/**
 * Persistence for EspoCRM record <-> Microsoft 365 item mappings.
 */
class LinkRepository
{
    public function __construct(private EntityManager $entityManager) {}

    public function findByRemoteId(string $accountId, string $resource, string $remoteId): ?Office365SyncLink
    {
        /** @var ?Office365SyncLink */
        return $this->entityManager
            ->getRDBRepository(Office365SyncLink::ENTITY_TYPE)
            ->where([
                'office365AccountId' => $accountId,
                'resource' => $resource,
                'remoteId' => $remoteId,
            ])
            ->findOne();
    }

    public function findForTarget(string $accountId, string $targetType, string $targetId): ?Office365SyncLink
    {
        /** @var ?Office365SyncLink */
        return $this->entityManager
            ->getRDBRepository(Office365SyncLink::ENTITY_TYPE)
            ->where([
                'office365AccountId' => $accountId,
                'targetType' => $targetType,
                'targetId' => $targetId,
            ])
            ->findOne();
    }

    /**
     * @return Office365SyncLink[]
     */
    public function findAllForTarget(string $targetType, string $targetId): array
    {
        /** @var iterable<Office365SyncLink> $collection */
        $collection = $this->entityManager
            ->getRDBRepository(Office365SyncLink::ENTITY_TYPE)
            ->where([
                'targetType' => $targetType,
                'targetId' => $targetId,
            ])
            ->find();

        return iterator_to_array($collection, false);
    }

    /**
     * @return Office365SyncLink[]
     */
    public function findPending(string $accountId, string $resource, int $limit): array
    {
        /** @var iterable<Office365SyncLink> $collection */
        $collection = $this->entityManager
            ->getRDBRepository(Office365SyncLink::ENTITY_TYPE)
            ->where([
                'office365AccountId' => $accountId,
                'resource' => $resource,
                'pendingAction' => [Office365SyncLink::ACTION_PUSH, Office365SyncLink::ACTION_DELETE],
            ])
            ->order('modifiedAt')
            ->limit(0, $limit)
            ->find();

        return iterator_to_array($collection, false);
    }

    public function countForTarget(string $targetType, string $targetId, ?string $excludeId = null): int
    {
        $where = [
            'targetType' => $targetType,
            'targetId' => $targetId,
        ];

        if ($excludeId) {
            $where['id!='] = $excludeId;
        }

        return $this->entityManager
            ->getRDBRepository(Office365SyncLink::ENTITY_TYPE)
            ->where($where)
            ->count();
    }

    public function create(
        string $accountId,
        string $resource,
        string $targetType,
        string $targetId,
        string $origin,
        string $pendingAction = Office365SyncLink::ACTION_NONE,
    ): Office365SyncLink {
        /** @var Office365SyncLink $link */
        $link = $this->entityManager->getNewEntity(Office365SyncLink::ENTITY_TYPE);

        $link->set([
            'office365AccountId' => $accountId,
            'resource' => $resource,
            'targetType' => $targetType,
            'targetId' => $targetId,
            'origin' => $origin,
            'pendingAction' => $pendingAction,
        ]);

        $this->entityManager->saveEntity($link);

        return $link;
    }

    public function markPending(Office365SyncLink $link, string $action): void
    {
        if ($link->getPendingAction() === $action) {
            return;
        }

        $link->set('pendingAction', $action);
        $this->entityManager->saveEntity($link);
    }

    public function markSynced(Office365SyncLink $link, ?string $remoteId, ?string $changeKey): void
    {
        $link->set([
            'remoteId' => $remoteId,
            'remoteChangeKey' => $changeKey,
            'pendingAction' => Office365SyncLink::ACTION_NONE,
            'lastSyncedAt' => DateTime::createNow()->toString(),
            'lastError' => null,
        ]);

        $this->entityManager->saveEntity($link);
    }

    public function markError(Office365SyncLink $link, string $error): void
    {
        $link->set([
            'lastError' => mb_substr($error, 0, 1000),
            'errorCount' => ((int) $link->get('errorCount')) + 1,
        ]);

        // Stop retrying a record that keeps failing; it is retried when it changes again.
        if ((int) $link->get('errorCount') >= 5) {
            $link->set('pendingAction', Office365SyncLink::ACTION_NONE);
        }

        $this->entityManager->saveEntity($link);
    }

    public function remove(Office365SyncLink $link): void
    {
        $this->entityManager->getRDBRepository(Office365SyncLink::ENTITY_TYPE)->deleteFromDb($link->getId());
    }

    /**
     * Forget every remote ID of an account/resource (e.g. the remote folder was recreated) and queue a push.
     */
    public function resetRemote(string $accountId, string $resource): void
    {
        $where = [
            'office365AccountId' => $accountId,
            'resource' => $resource,
        ];

        if ($resource === Office365SyncLink::RESOURCE_CALENDAR) {
            $where['origin'] = Office365SyncLink::ORIGIN_ESPO;
        }

        $query = $this->entityManager->getQueryBuilder()
            ->update()
            ->in(Office365SyncLink::ENTITY_TYPE)
            ->set([
                'remoteId' => null,
                'remoteChangeKey' => null,
                'pendingAction' => Office365SyncLink::ACTION_PUSH,
                'errorCount' => 0,
            ])
            ->where($where)
            ->build();

        $this->entityManager->getQueryExecutor()->execute($query);

        if ($resource !== Office365SyncLink::RESOURCE_CALENDAR) {
            return;
        }

        $delete = $this->entityManager->getQueryBuilder()
            ->delete()
            ->from(Office365SyncLink::ENTITY_TYPE)
            ->where([
                'office365AccountId' => $accountId,
                'resource' => $resource,
                'origin' => Office365SyncLink::ORIGIN_OFFICE365,
            ])
            ->build();

        $this->entityManager->getQueryExecutor()->execute($delete);
    }

    /**
     * Remove the links of an account/resource (feature switched off).
     */
    public function removeAll(string $accountId, string $resource): void
    {
        $delete = $this->entityManager->getQueryBuilder()
            ->delete()
            ->from(Office365SyncLink::ENTITY_TYPE)
            ->where([
                'office365AccountId' => $accountId,
                'resource' => $resource,
            ])
            ->build();

        $this->entityManager->getQueryExecutor()->execute($delete);
    }
}
