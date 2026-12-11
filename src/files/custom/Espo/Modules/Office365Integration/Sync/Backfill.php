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

use Espo\Modules\Office365Integration\Entities\Office365Account;
use Espo\Modules\Office365Integration\Entities\Office365SyncLink;
use Espo\ORM\EntityManager;

/**
 * The initial queueing of a user's existing records (when a feature is switched on or the account connects), done
 * as a resumable pass instead of one bounded query.
 *
 * A pass walks every eligible record in ID order and queues those without a link. Each call does at most one batch
 * and stores a cursor on the account; the sync run continues the pass until every record has been seen, then the
 * cursor is removed.
 *
 * The cursor has a column of its own (backfillState), read from the database and written with a single-column
 * update, not kept in syncState: a pass is started by a settings request while a sync run may be saving its own
 * copy of the account, and a stale syncState saved by one would erase the cursor written by the other. The batch size bounds the work per run, not how many records are synced. Records saved later
 * are linked by ChangeTracker; a link removed on purpose later (e.g. the contact was deleted in Outlook) is not
 * brought back, because a finished pass does not run again until the feature is switched on again.
 */
class Backfill
{
    public const BATCH_SIZE = 500;

    private const FIELD = 'backfillState';

    public function __construct(
        private EntityManager $entityManager,
        private LinkRepository $linkRepository,
    ) {}

    /**
     * Start (or restart) a pass and do its first batch.
     *
     * @param array<string, array<string, mixed>> $targets Entity type => where clause selecting the eligible records.
     * @return int Records queued in this batch.
     */
    public function start(Office365Account $account, string $resource, array $targets): int
    {
        $state = ['targets' => []];

        foreach ($targets as $entityType => $where) {
            $state['targets'][$entityType] = ['where' => $where, 'after' => ''];
        }

        $this->store($account->getId(), $resource, $state);

        return $this->continue($account, $resource);
    }

    /**
     * Continue a pass in progress by one batch (nothing if there is none).
     *
     * @return int Records queued in this batch.
     */
    public function continue(Office365Account $account, string $resource, int $batchSize = self::BATCH_SIZE): int
    {
        $state = $this->load($account->getId())[$resource] ?? null;

        if (!$state) {
            return 0;
        }

        [$state, $queued] = self::step(
            $state,
            $batchSize,
            fn (string $entityType, array $where, string $after, int $limit) =>
                $this->fetchIds($entityType, $where, $after, $limit),
            fn (string $entityType, string $id) => $this->queue($account, $resource, $entityType, $id)
        );

        $this->store($account->getId(), $resource, $state);

        return $queued;
    }

    public function isRunning(Office365Account $account, string $resource): bool
    {
        return !empty($this->load($account->getId())[$resource]);
    }

    /**
     * @return array<string, mixed>
     */
    private function load(string $accountId): array
    {
        $row = $this->entityManager
            ->getQueryExecutor()
            ->execute(
                $this->entityManager
                    ->getQueryBuilder()
                    ->select([self::FIELD])
                    ->from(Office365Account::ENTITY_TYPE)
                    ->where(['id' => $accountId])
                    ->build()
            )
            ->fetch();

        $raw = $row[self::FIELD] ?? null;
        $value = is_string($raw) && $raw !== '' ? json_decode($raw, true) : null;

        return is_array($value) ? $value : [];
    }

    /**
     * @param ?array<string, mixed> $state Null removes the pass.
     */
    private function store(string $accountId, string $resource, ?array $state): void
    {
        $this->entityManager->getTransactionManager()->run(function () use ($accountId, $resource, $state) {
            // Lock the row so passes of different resources (or a start and a continue) do not overwrite each other.
            $this->entityManager
                ->getQueryExecutor()
                ->execute(
                    $this->entityManager
                        ->getQueryBuilder()
                        ->select(['id'])
                        ->from(Office365Account::ENTITY_TYPE)
                        ->where(['id' => $accountId])
                        ->forUpdate()
                        ->build()
                );

            $all = $this->load($accountId);

            if ($state === null) {
                unset($all[$resource]);
            } else {
                $all[$resource] = $state;
            }

            $this->entityManager
                ->getQueryExecutor()
                ->execute(
                    $this->entityManager
                        ->getQueryBuilder()
                        ->update()
                        ->in(Office365Account::ENTITY_TYPE)
                        ->set([self::FIELD => $all === [] ? null : json_encode($all)])
                        ->where(['id' => $accountId])
                        ->build()
                );
        });
    }

    /**
     * One batch of a pass, without side effects of its own (testable).
     *
     * @param array{targets: array<string, array{where: array<string, mixed>, after: string}>} $state
     * @param callable(string, array<string, mixed>, string, int): string[] $fetchIds
     *     IDs of eligible records after the given ID, in ascending order, at most the given number.
     * @param callable(string, string): bool $queue Queue the record if it has no link; whether it was queued.
     * @return array{?array<string, mixed>, int} The new state (null when the pass is complete) and the number queued.
     */
    public static function step(array $state, int $batchSize, callable $fetchIds, callable $queue): array
    {
        $remaining = max(1, $batchSize);
        $queued = 0;

        foreach ($state['targets'] as $entityType => $target) {
            if ($remaining <= 0) {
                break;
            }

            $asked = $remaining;
            $ids = $fetchIds($entityType, $target['where'], $target['after'], $asked);

            foreach ($ids as $id) {
                if ($queue($entityType, $id)) {
                    $queued++;
                }

                $state['targets'][$entityType]['after'] = $id;
            }

            $remaining -= count($ids);

            if (count($ids) < $asked) {
                // Fewer than asked for: every eligible record of this type has been seen.
                unset($state['targets'][$entityType]);
            }
        }

        return [$state['targets'] === [] ? null : $state, $queued];
    }

    /**
     * @param array<string, mixed> $where
     * @return string[]
     */
    private function fetchIds(string $entityType, array $where, string $after, int $limit): array
    {
        $builder = $this->entityManager
            ->getRDBRepository($entityType)
            ->select(['id'])
            ->where($where);

        if ($after !== '') {
            $builder->where(['id>' => $after]);
        }

        $ids = [];

        foreach ($builder->order('id', 'ASC')->limit(0, $limit)->find() as $entity) {
            $ids[] = $entity->getId();
        }

        return $ids;
    }

    private function queue(Office365Account $account, string $resource, string $entityType, string $id): bool
    {
        if ($this->linkRepository->findForTarget($account->getId(), $entityType, $id)) {
            return false;
        }

        $this->linkRepository->create(
            $account->getId(),
            $resource,
            $entityType,
            $id,
            Office365SyncLink::ORIGIN_ESPO,
            Office365SyncLink::ACTION_PUSH
        );

        return true;
    }
}
