<?php
/*
 * V5iD Office 365 Integration for EspoCRM
 * Copyright (C) 2026 V5iD, Inc.
 *
 * This program is free software: you can redistribute it and/or modify it under the terms of the
 * GNU Affero General Public License as published by the Free Software Foundation, either version 3
 * of the License, or (at your option) any later version. See the LICENSE file for details.
 */

namespace Espo\Modules\Office365Integration\Sync;

use Espo\Core\Field\DateTime;
use Espo\Modules\Office365Integration\Entities\Office365SyncLink;
use Espo\Modules\Office365Integration\Util\DuplicateKey;
use Espo\ORM\EntityManager;
use Espo\ORM\Name\Attribute;
use Espo\ORM\Query\Part\Expression;
use Throwable;

/**
 * Persistence for EspoCRM record <-> Microsoft 365 item mappings.
 */
class LinkRepository
{
    private const MAX_ATTEMPTS = 5;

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

        try {
            $this->entityManager->saveEntity($link);
        } catch (Throwable $e) {
            // One link per account and record (unique index). Another request created it first (two saves at once,
            // or a backfill racing a hook): use that link, with this request's work queued on it.
            $existing = DuplicateKey::is($e) ? $this->findForTarget($accountId, $targetType, $targetId) : null;

            if (!$existing) {
                throw $e;
            }

            if ($pendingAction !== Office365SyncLink::ACTION_NONE) {
                $this->markPending($existing, $pendingAction);
            }

            return $existing;
        }

        return $link;
    }

    /**
     * Queue work for a link. Every call is a new local change: the revision always advances (even when the action is
     * already queued) and the retry budget starts again.
     */
    public function markPending(Office365SyncLink $link, string $action): void
    {
        $query = $this->entityManager->getQueryBuilder()
            ->update()
            ->in(Office365SyncLink::ENTITY_TYPE)
            ->set([
                'pendingAction' => $action,
                'errorCount' => 0,
                'localRevision' => Expression::add(Expression::column('localRevision'), 1),
            ])
            ->where([Attribute::ID => $link->getId()])
            ->build();

        $this->entityManager->getQueryExecutor()->execute($query);

        $this->reloadState($link);
    }

    /**
     * Record a completed sync. Remote fields (and anything else set on the link) are always stored; the pending
     * work is cleared only if no newer local change was queued while the Graph request was running.
     *
     * @return bool Whether the pending work was cleared.
     */
    public function markSynced(Office365SyncLink $link, ?string $remoteId, ?string $changeKey): bool
    {
        $expectedRevision = (int) $link->getFetched('localRevision');

        $link->set([
            'remoteId' => $remoteId,
            'remoteChangeKey' => $changeKey,
            'lastSyncedAt' => DateTime::createNow()->toString(),
            'lastError' => null,
        ]);

        if ($remoteId) {
            // The create (if any) is confirmed; a later recreate gets a fresh key.
            $link->set('createKey', null);
        }

        // Only changed attributes are written, so this cannot overwrite pendingAction / localRevision.
        $link->clear('pendingAction');
        $link->clear('localRevision');
        $link->clear('errorCount');

        $this->entityManager->saveEntity($link);

        $query = $this->entityManager->getQueryBuilder()
            ->update()
            ->in(Office365SyncLink::ENTITY_TYPE)
            ->set([
                'pendingAction' => Office365SyncLink::ACTION_NONE,
                'errorCount' => 0,
            ])
            ->where([
                Attribute::ID => $link->getId(),
                'localRevision' => $expectedRevision,
            ])
            ->build();

        $cleared = $this->entityManager->getQueryExecutor()->execute($query)->rowCount() === 1;

        $this->reloadState($link);

        return $cleared || $link->getPendingAction() === Office365SyncLink::ACTION_NONE;
    }

    public function markError(Office365SyncLink $link, string $error): void
    {
        $expectedRevision = (int) $link->getFetched('localRevision');

        $query = $this->entityManager->getQueryBuilder()
            ->update()
            ->in(Office365SyncLink::ENTITY_TYPE)
            ->set([
                'lastError' => mb_substr($error, 0, 1000),
                'errorCount' => Expression::add(Expression::column('errorCount'), 1),
            ])
            ->where([
                Attribute::ID => $link->getId(),
                // A failure of a push started before a newer local change says nothing about that change: ignore
                // it, so it neither shows as its error nor uses up its retries.
                'localRevision' => $expectedRevision,
            ])
            ->build();

        $this->entityManager->getQueryExecutor()->execute($query);

        // Stop retrying a change that keeps failing; a newer change gets a fresh budget (see markPending).
        $giveUp = $this->entityManager->getQueryBuilder()
            ->update()
            ->in(Office365SyncLink::ENTITY_TYPE)
            ->set(['pendingAction' => Office365SyncLink::ACTION_NONE])
            ->where([
                Attribute::ID => $link->getId(),
                'localRevision' => $expectedRevision,
                'errorCount>=' => self::MAX_ATTEMPTS,
            ])
            ->build();

        $this->entityManager->getQueryExecutor()->execute($giveUp);

        $this->reloadState($link);
    }

    /**
     * Drop a link after its remote item was deleted, unless a newer local change arrived meanwhile (e.g. the record
     * was restored or reassigned back). In that case the link stays queued and its remote item is recreated.
     *
     * @return bool Whether the link was removed.
     */
    public function removeIfUnchanged(Office365SyncLink $link): bool
    {
        $expectedRevision = (int) $link->getFetched('localRevision');

        $delete = $this->entityManager->getQueryBuilder()
            ->delete()
            ->from(Office365SyncLink::ENTITY_TYPE)
            ->where([
                Attribute::ID => $link->getId(),
                'localRevision' => $expectedRevision,
            ])
            ->build();

        if ($this->entityManager->getQueryExecutor()->execute($delete)->rowCount() === 1) {
            return true;
        }

        $this->forgetRemote($link);

        return false;
    }

    /**
     * The remote item was deleted in Microsoft 365. A local change already queued for a pushable link wins: the
     * link is kept without its remote ID, so the next push recreates the item. Otherwise the link is dropped, unless
     * a newer local change arrives while this runs (see removeIfUnchanged).
     *
     * @return bool Whether the link was removed.
     */
    public function removeAfterRemoteDelete(Office365SyncLink $link): bool
    {
        if ($link->getPendingAction() === Office365SyncLink::ACTION_PUSH && $link->isPushable()) {
            $this->forgetRemote($link);

            return false;
        }

        return $this->removeIfUnchanged($link);
    }

    private function forgetRemote(Office365SyncLink $link): void
    {
        $forget = $this->entityManager->getQueryBuilder()
            ->update()
            ->in(Office365SyncLink::ENTITY_TYPE)
            ->set([
                'remoteId' => null,
                'remoteChangeKey' => null,
                'createKey' => null,
            ])
            ->where([Attribute::ID => $link->getId()])
            ->build();

        $this->entityManager->getQueryExecutor()->execute($forget);

        foreach (['remoteId', 'remoteChangeKey', 'createKey'] as $name) {
            $link->set($name, null);
            $link->setFetched($name, null);
        }
    }

    /**
     * Run an incoming write (Outlook data into a CRM record) only while no local change is queued for the record,
     * serialized with local saves.
     *
     * In one transaction the record's sync links are locked and checked: no link may have work queued (EspoCRM wins),
     * and the given link must still be at the revision it was read with. Local saves queue their push on these rows
     * before writing the record (ChangeTracker, beforeSave), so a local save that starts meanwhile waits for this
     * transaction and then writes its own changes on top; one that started earlier is seen here and the incoming
     * write is skipped. The write callback must load the record itself, inside, so it works on current data.
     *
     * @param callable(): void $write
     * @return bool Whether the write ran.
     */
    public function writeIncoming(
        string $targetType,
        string $targetId,
        ?Office365SyncLink $link,
        callable $write,
    ): bool {
        return $this->entityManager->getTransactionManager()->run(
            function () use ($targetType, $targetId, $link, $write): bool {
                $select = $this->entityManager->getPDO()->prepare(
                    'SELECT id, pending_action, local_revision FROM office365_sync_link ' .
                    'WHERE target_type = ? AND target_id = ? AND deleted = 0 FOR UPDATE'
                );

                $select->execute([$targetType, $targetId]);
                $linkFound = $link === null;

                foreach ($select->fetchAll(\PDO::FETCH_ASSOC) as $row) {
                    if ((string) $row['pending_action'] !== Office365SyncLink::ACTION_NONE) {
                        return false;
                    }

                    if ($link && $row['id'] === $link->getId()) {
                        if ((int) $row['local_revision'] !== (int) $link->getFetched('localRevision')) {
                            return false;
                        }

                        $linkFound = true;
                    }
                }

                if (!$linkFound) {
                    return false;
                }

                $write();

                return true;
            }
        );
    }

    /**
     * The key identifying this link's create request, stored before the request is sent so it survives a lost
     * response. Retries of the same create reuse it.
     *
     * @return array{string, bool} The key, and whether an earlier attempt may already have created the item.
     */
    public function prepareCreate(Office365SyncLink $link): array
    {
        $key = (string) $link->get('createKey');

        if ($key !== '') {
            return [$key, true];
        }

        $key = bin2hex(random_bytes(16));

        $query = $this->entityManager->getQueryBuilder()
            ->update()
            ->in(Office365SyncLink::ENTITY_TYPE)
            ->set(['createKey' => $key])
            ->where([Attribute::ID => $link->getId()])
            ->build();

        $this->entityManager->getQueryExecutor()->execute($query);

        $link->set('createKey', $key);
        $link->setFetched('createKey', $key);

        return [$key, false];
    }

    public function hasUnconfirmedCreates(string $accountId, string $resource): bool
    {
        return $this->entityManager
            ->getRDBRepository(Office365SyncLink::ENTITY_TYPE)
            ->where([
                'office365AccountId' => $accountId,
                'resource' => $resource,
                'createKey!=' => null,
                'remoteId' => null,
            ])
            ->count() > 0;
    }

    public function findUnconfirmedCreate(string $accountId, string $resource, string $createKey): ?Office365SyncLink
    {
        /** @var ?Office365SyncLink */
        return $this->entityManager
            ->getRDBRepository(Office365SyncLink::ENTITY_TYPE)
            ->where([
                'office365AccountId' => $accountId,
                'resource' => $resource,
                'createKey' => $createKey,
                'remoteId' => null,
            ])
            ->findOne();
    }

    /**
     * Follow a remote item that matched this link from the remote side (e.g. an event recreated in Outlook with the
     * same iCalUId, or a contact matched by email address). With nothing queued this is a completed sync. With local
     * work already queued (an edit or delete), only the remote ID is attached: the work stays queued and the next
     * push applies it to that item, so the local change still wins.
     *
     * @return bool Whether the link is in sync with the remote item (nothing queued).
     */
    public function adoptRemote(Office365SyncLink $link, string $remoteId, ?string $changeKey): bool
    {
        if ($link->getPendingAction() === Office365SyncLink::ACTION_NONE) {
            return $this->markSynced($link, $remoteId, $changeKey);
        }

        // Other fields set on the link (e.g. organizer flag) are stored; the queue attributes are not touched.
        $link->clear('pendingAction');
        $link->clear('localRevision');
        $link->clear('errorCount');
        $this->entityManager->saveEntity($link);

        $this->attachRemote($link, $remoteId);

        return false;
    }

    /**
     * Record the remote ID of an item whose create response was lost. Pending work stays queued, so the next push
     * updates the item with the current EspoCRM data.
     */
    public function attachRemote(Office365SyncLink $link, string $remoteId): void
    {
        $query = $this->entityManager->getQueryBuilder()
            ->update()
            ->in(Office365SyncLink::ENTITY_TYPE)
            ->set([
                'remoteId' => $remoteId,
                'createKey' => null,
            ])
            ->where([Attribute::ID => $link->getId()])
            ->build();

        $this->entityManager->getQueryExecutor()->execute($query);

        $this->reloadState($link);
    }

    /**
     * Refresh the queue-related attributes from the database (they are changed by atomic updates).
     */
    private function reloadState(Office365SyncLink $link): void
    {
        $row = $this->entityManager
            ->getRDBRepository(Office365SyncLink::ENTITY_TYPE)
            ->select(['id', 'pendingAction', 'localRevision', 'errorCount', 'remoteId', 'remoteChangeKey', 'lastError', 'createKey'])
            ->where([Attribute::ID => $link->getId()])
            ->findOne();

        if (!$row) {
            return;
        }

        foreach (
            ['pendingAction', 'localRevision', 'errorCount', 'remoteId', 'remoteChangeKey', 'lastError', 'createKey']
            as $name
        ) {
            $link->set($name, $row->get($name));
            $link->setFetched($name, $row->get($name));
        }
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
                'createKey' => null,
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
