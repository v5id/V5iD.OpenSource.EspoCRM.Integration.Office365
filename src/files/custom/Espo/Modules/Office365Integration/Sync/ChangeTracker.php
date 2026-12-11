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

use DateInterval;
use DateTimeImmutable;
use DateTimeZone;
use Espo\Core\Utils\Log;
use Espo\Modules\Office365Integration\Account\AccountService;
use Espo\Modules\Office365Integration\Entities\Office365Account;
use Espo\Modules\Office365Integration\Entities\Office365SyncLink;
use Espo\Modules\Office365Integration\Office365Config;
use Espo\ORM\Entity;
use Throwable;

/**
 * Called from entity hooks. Only records what must be pushed; the scheduled job does the Graph calls, so saving a
 * record in EspoCRM never waits on (or fails because of) Microsoft 365.
 */
class ChangeTracker
{
    private const CALENDAR_FIELDS = [
        'name', 'description', 'dateStart', 'dateEnd', 'dateStartDate', 'dateEndDate', 'isAllDay', 'status',
        'assignedUserId', 'joinUrl',
    ];

    private const CONTACT_FIELDS = [
        'salutationName', 'firstName', 'middleName', 'lastName', 'title', 'emailAddress', 'emailAddressData',
        'phoneNumber', 'phoneNumberData', 'addressStreet', 'addressCity', 'addressState', 'addressCountry',
        'addressPostalCode', 'accountId', 'assignedUserId',
    ];

    public function __construct(
        private AccountService $accountService,
        private LinkRepository $linkRepository,
        private Office365Config $config,
        private Log $log,
    ) {}

    /**
     * Queue the sync work for a saved calendar record.
     *
     * For an existing record this runs twice:
     * - before the write ($beforeSave): queuing on the links first serializes the local save with an incoming write
     *   from Outlook (LinkRepository::writeIncoming() skips a record with queued work, and waits for a local save in
     *   progress);
     * - after the write: queuing again advances the revision once the new values are stored. EspoCRM does not wrap a
     *   save in a transaction, so a push may run between the two and send the old values; its completion then
     *   either happens before this second queuing (which queues the edit again) or finds a newer revision and leaves
     *   the work queued. Either way the new values are sent.
     * A new record has no links before it is written (and needs its ID), so it is only handled after.
     */
    public function trackCalendarSave(Entity $entity, bool $fromSync, bool $beforeSave = false): void
    {
        if ($fromSync || !$this->isEnabled() || ($beforeSave && $entity->isNew())) {
            return;
        }

        if (!in_array($entity->getEntityType(), $this->config->getCalendarEntityTypes(), true)) {
            return;
        }

        if (!$entity->isNew() && !$this->anyChanged($entity, self::CALENDAR_FIELDS)) {
            return;
        }

        $this->safely(function () use ($entity) {
            $this->trackSave(
                $entity,
                Office365SyncLink::RESOURCE_CALENDAR,
                fn (Office365Account $a) => $a->syncCalendar() && $this->isCalendarRecent($entity)
            );
        });
    }

    /**
     * Queue the sync work for a saved contact: before and after the write for an existing one, after it for a new one
     * (see trackCalendarSave()).
     */
    public function trackContactSave(Entity $entity, bool $fromSync, bool $beforeSave = false): void
    {
        if ($fromSync || !$this->isEnabled() || ($beforeSave && $entity->isNew())) {
            return;
        }

        if (!$entity->isNew() && !$this->anyChanged($entity, self::CONTACT_FIELDS)) {
            return;
        }

        $this->safely(function () use ($entity) {
            $this->trackSave(
                $entity,
                Office365SyncLink::RESOURCE_CONTACTS,
                fn (Office365Account $a) => $a->syncContacts()
            );
        });
    }

    public function trackRemove(Entity $entity, bool $fromSync): void
    {
        if ($fromSync || !$this->isEnabled()) {
            return;
        }

        $this->safely(function () use ($entity) {
            foreach ($this->linkRepository->findAllForTarget($entity->getEntityType(), $entity->getId()) as $link) {
                if ($link->isPushable() && $link->mayExistRemotely()) {
                    $this->linkRepository->markPending($link, Office365SyncLink::ACTION_DELETE);

                    continue;
                }

                $this->linkRepository->remove($link);
            }
        });
    }

    /**
     * @param callable(Office365Account): bool $isWanted Whether the owner currently syncs this kind of record.
     */
    private function trackSave(Entity $entity, string $resource, callable $isWanted): void
    {
        $assignedUserId = $entity->get('assignedUserId');

        // The owner's connection, whatever its state. Pausing a feature, an auth error or a disconnect must not look
        // like a reassignment, or the owner's Outlook copy would be deleted.
        $ownerAccount = $assignedUserId ? $this->accountService->findByUserIdCached($assignedUserId) : null;

        $hasOwnerLink = false;

        foreach ($this->linkRepository->findAllForTarget($entity->getEntityType(), $entity->getId()) as $link) {
            $isOwnerLink = $ownerAccount && $link->getAccountId() === $ownerAccount->getId();

            if ($isOwnerLink) {
                $hasOwnerLink = true;

                // Queue the edit (it is sent once the owner's sync runs again). This also cancels a deletion queued by
                // an earlier reassignment away from this owner (A -> B -> A before the job ran).
                if ($link->isPushable()) {
                    $this->linkRepository->markPending($link, Office365SyncLink::ACTION_PUSH);
                }

                continue;
            }

            // Reassigned away from the user who received the EspoCRM-created copy: remove that copy.
            if ($link->getOrigin() === Office365SyncLink::ORIGIN_ESPO) {
                if ($link->mayExistRemotely()) {
                    $this->linkRepository->markPending($link, Office365SyncLink::ACTION_DELETE);
                } else {
                    $this->linkRepository->remove($link);
                }

                continue;
            }

            if ($link->isPushable() && $link->getPendingAction() !== Office365SyncLink::ACTION_DELETE) {
                $this->linkRepository->markPending($link, Office365SyncLink::ACTION_PUSH);
            }
        }

        // A new copy only for an owner who is connected and syncs this kind of record now.
        if (
            !$hasOwnerLink &&
            $ownerAccount &&
            $ownerAccount->getStatus() === Office365Account::STATUS_CONNECTED &&
            $isWanted($ownerAccount)
        ) {
            $this->linkRepository->create(
                $ownerAccount->getId(),
                $resource,
                $entity->getEntityType(),
                $entity->getId(),
                Office365SyncLink::ORIGIN_ESPO,
                Office365SyncLink::ACTION_PUSH
            );
        }
    }

    private function isCalendarRecent(Entity $entity): bool
    {
        $end = $entity->get('dateEnd') ?? $entity->get('dateStart');

        if (!$end && $entity->get('dateEndDate')) {
            $end = $entity->get('dateEndDate') . ' 23:59:59';
        }

        if (!is_string($end) || $end === '') {
            return false;
        }

        $threshold = (new DateTimeImmutable('now', new DateTimeZone('UTC')))
            ->sub(new DateInterval('P' . $this->config->getCalendarPastDays() . 'D'))
            ->format('Y-m-d H:i:s');

        return $end >= $threshold;
    }

    /**
     * @param string[] $fields
     */
    private function anyChanged(Entity $entity, array $fields): bool
    {
        foreach ($fields as $field) {
            if ($entity->hasAttribute($field) && $entity->isAttributeChanged($field)) {
                return true;
            }
        }

        return false;
    }

    private function isEnabled(): bool
    {
        return $this->config->getProviderId() !== null;
    }

    /**
     * Tracking must never break saving a record in EspoCRM.
     */
    private function safely(callable $fn): void
    {
        try {
            $fn();
        } catch (Throwable $e) {
            $this->log->error("Office365: change tracking failed: " . $e->getMessage());
        }
    }
}
