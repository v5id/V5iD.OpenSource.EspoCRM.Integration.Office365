<?php
/*
 * V5iD Office 365 Integration for EspoCRM
 * Copyright (C) 2026 V5iD
 *
 * This program is free software: you can redistribute it and/or modify it under the terms of the
 * GNU Affero General Public License as published by the Free Software Foundation, either version 3
 * of the License, or (at your option) any later version. See the LICENSE file for details.
 */

namespace Espo\Modules\Office365Integration\Calendar;

use DateInterval;
use DateTimeImmutable;
use DateTimeZone;
use Espo\Core\Utils\Config;
use Espo\Core\Utils\Log;
use Espo\Entities\Preferences;
use Espo\Modules\Office365Integration\Entities\Office365Account;
use Espo\Modules\Office365Integration\Entities\Office365SyncLink;
use Espo\Modules\Office365Integration\Graph\GraphClient;
use Espo\Modules\Office365Integration\Graph\GraphException;
use Espo\Modules\Office365Integration\Office365Config;
use Espo\Modules\Office365Integration\Sync\Lease;
use Espo\Modules\Office365Integration\Sync\CreateReconciler;
use Espo\Modules\Office365Integration\Sync\LinkRepository;
use Espo\Modules\Office365Integration\Sync\RecordAccess;
use Espo\Modules\Office365Integration\Sync\WriteOptions;
use Espo\ORM\Entity;
use Espo\ORM\EntityManager;
use Espo\Modules\Office365Integration\Util\AddressBook;

/**
 * Two-way sync between EspoCRM Meetings/Calls and the user's default Outlook calendar.
 *
 * - EspoCRM -> Outlook: records assigned to the user (queued by hooks), pushed without attendees so Exchange
 *   sends no duplicate invitations.
 * - Outlook -> EspoCRM: calendarView delta over a rolling window; recurring series arrive as occurrences.
 *   Events are de-duplicated across users by iCalUId, so a meeting several users attend becomes one record.
 */
class CalendarSync
{
    public const STATE_KEY = 'calendar';

    /**
     * Bumped when a full re-sync is needed after an upgrade (2: recurring occurrences filled from their master).
     */
    private const STATE_VERSION = 2;

    private const MASTER_SELECT = 'id,type,subject,body,isAllDay,isCancelled,isOrganizer,iCalUId,onlineMeeting,' .
        'onlineMeetingUrl,attendees,organizer,responseStatus';

    /** Extended property tagging events created by EspoCRM (diagnostics / recovery). */
    public const EXTENDED_PROPERTY_ID = 'String {b2a8e3c0-54f0-4c6c-a8ad-d12fa36c44df} Name EspoCRMRecord';

    private const PUSH_BATCH = 200;
    private const PULL_BUDGET = 500;
    private const PAGE_SIZE = 50;
    private const MAX_PARTICIPANTS = 25;

    /** @var array<string, ?array<string, mixed>> Series masters seen or fetched in this run, by ID. */
    private array $masters = [];

    public function __construct(
        private EntityManager $entityManager,
        private LinkRepository $linkRepository,
        private Office365Config $config,
        private Config $espoConfig,
        private AddressBook $addressBook,
        private CreateReconciler $createReconciler,
        private RecordAccess $recordAccess,
        private Log $log,
    ) {}

    public function push(Office365Account $account, GraphClient $client, ?Lease $lease = null): int
    {
        $count = 0;

        foreach ($this->linkRepository->findPending(
            $account->getId(),
            Office365SyncLink::RESOURCE_CALENDAR,
            self::PUSH_BATCH
        ) as $link) {
            $lease?->renew();

            try {
                $this->pushLink($account, $client, $link);
                $count++;
            } catch (GraphException|MappingException $e) {
                if ($e instanceof GraphException && $e->isFatalForRun()) {
                    throw $e;
                }

                $this->log->warning("Office365: calendar push failed for link {$link->getId()}: {$e->getMessage()}");
                $this->linkRepository->markError($link, $e->getMessage());
            }
        }

        return $count;
    }

    private function pushLink(Office365Account $account, GraphClient $client, Office365SyncLink $link): void
    {
        $entity = $link->getPendingAction() === Office365SyncLink::ACTION_DELETE ? null :
            $this->entityManager->getEntityById($link->getTargetType(), $link->getTargetId());

        if (!$entity) {
            $this->deleteRemote($client, $link);
            $this->linkRepository->removeIfUnchanged($link);

            return;
        }

        if (!$link->isPushable()) {
            $this->linkRepository->markSynced($link, $link->getRemoteId(), $link->getRemoteChangeKey());

            return;
        }

        $userId = $account->getUserId();
        $forbidden = $this->recordAccess->forbiddenToRead($userId, $entity->getEntityType());

        if (
            !$this->recordAccess->canRead($userId, $entity) ||
            array_intersect($forbidden, ['dateStart', 'dateEnd', 'dateStartDate', 'dateEndDate', 'isAllDay'])
        ) {
            // The user may no longer see this record (or its dates): send nothing more to their mailbox. The
            // mapping is retired; their Outlook copy keeps what it already had.
            $this->linkRepository->removeIfUnchanged($link);

            return;
        }

        $attributes = $this->getAttributes($entity);
        $payload = EventMapper::toGraphEvent($attributes, $this->getUserTimeZone($account));

        // Fields the user may not read are not sent at all, so Outlook keeps whatever it had.
        if (in_array('name', $forbidden, true)) {
            unset($payload['subject']);
        }

        if (in_array('description', $forbidden, true)) {
            unset($payload['body']);
        }
        $descriptionHash = self::hashDescription($attributes['description'] ?? null);

        $result = null;
        $remoteId = $link->getRemoteId();

        if ($remoteId) {
            $patch = $payload;

            // Do not replace a rich Outlook body (e.g. Teams join details) unless the description really changed.
            if ($descriptionHash === $link->get('descriptionHash')) {
                unset($patch['body']);
            }

            try {
                $result = $client->patch('/me/events/' . rawurlencode($remoteId), $patch);
            } catch (GraphException $e) {
                if (!$e->isNotFound()) {
                    throw $e;
                }

                // Deleted in Outlook while changed in EspoCRM: EspoCRM wins, recreate.
                $result = null;
            }
        }

        if (!$result) {
            [$createKey, $isRetry] = $this->linkRepository->prepareCreate($link);

            // An earlier attempt may have created the event although its response was lost.
            $existing = $isRetry ? $this->createReconciler->findCreated($client, '/me/events', $createKey) : null;

            if ($existing) {
                $result = $client->patch('/me/events/' . rawurlencode((string) $existing['id']), $payload);
            } else {
                $payload['transactionId'] = $createKey;
                $payload['singleValueExtendedProperties'] = [
                    [
                        'id' => self::EXTENDED_PROPERTY_ID,
                        'value' => $entity->getEntityType() . ':' . $entity->getId(),
                    ],
                    CreateReconciler::marker($createKey),
                ];

                // The create key (transactionId and marker) makes this create safe to retry.
                $result = $client->post('/me/events', $payload, [], true);
            }
        }

        $link->set('descriptionHash', $descriptionHash);

        $this->linkRepository->markSynced(
            $link,
            (string) ($result['id'] ?? $remoteId),
            isset($result['changeKey']) ? (string) $result['changeKey'] : null
        );
    }

    private function deleteRemote(GraphClient $client, Office365SyncLink $link): void
    {
        if (!$link->isPushable()) {
            return;
        }

        $remoteId = $link->getRemoteId();

        if (!$remoteId && $link->get('createKey')) {
            // Deleted in EspoCRM before a lost create was confirmed: remove what that create made.
            $created = $this->createReconciler->findCreated($client, '/me/events', (string) $link->get('createKey'));
            $remoteId = $created ? (string) $created['id'] : null;
        }

        if (!$remoteId) {
            return;
        }

        try {
            $client->delete('/me/events/' . rawurlencode($remoteId));
        } catch (GraphException $e) {
            if (!$e->isNotFound()) {
                throw $e;
            }
        }
    }

    public function pull(Office365Account $account, GraphClient $client, ?Lease $lease = null): int
    {
        $state = $account->getSyncState(self::STATE_KEY);
        $this->masters = [];

        if ($this->needsReanchor($state) || ($state && ($state['v'] ?? 1) < self::STATE_VERSION)) {
            // Existing links are matched by remote ID, so a fresh round updates records instead of duplicating them.
            $state = [];
        }

        $url = $state['nextLink'] ?? $state['deltaLink'] ?? null;
        $query = [];

        if (!$url) {
            $now = new DateTimeImmutable('now', new DateTimeZone('UTC'));
            $start = $now->sub(new DateInterval('P' . $this->config->getCalendarPastDays() . 'D'));
            $end = $now->add(new DateInterval('P' . $this->config->getCalendarFutureDays() . 'D'));

            $state = [
                'v' => self::STATE_VERSION,
                'windowStart' => $start->format('Y-m-d H:i:s'),
                'windowEnd' => $end->format('Y-m-d H:i:s'),
            ];

            $url = '/me/calendarView/delta';
            $query = [
                'startDateTime' => $start->format('Y-m-d\TH:i:s\Z'),
                'endDateTime' => $end->format('Y-m-d\TH:i:s\Z'),
            ];
        }

        $headers = ['Prefer' => 'outlook.timezone="UTC", odata.maxpagesize=' . self::PAGE_SIZE];
        $processed = 0;

        while ($processed < self::PULL_BUDGET) {
            $lease?->renew();

            try {
                $page = $client->get($url, $query, $headers);
            } catch (GraphException $e) {
                if ($e->isSyncStateInvalid()) {
                    $account->setSyncState(self::STATE_KEY, null);
                    $this->entityManager->saveEntity($account);

                    return $processed;
                }

                throw $e;
            }

            $query = [];

            // Masters first: their occurrences on the same page are filled in from them.
            foreach ($page['value'] ?? [] as $event) {
                if (is_array($event) && ($event['type'] ?? null) === 'seriesMaster' && !isset($event['@removed'])) {
                    $this->masters[(string) $event['id']] = $event;
                }
            }

            foreach ($page['value'] ?? [] as $event) {
                if (!is_array($event)) {
                    continue;
                }

                // Completing an occurrence can take extra Graph requests: keep the lease for the whole page.
                $lease?->renew();

                try {
                    $this->processRemote($account, $client, $event, $state, $lease);
                } catch (MappingException $e) {
                    $this->log->warning("Office365: skipped event {$event['id']}: {$e->getMessage()}");
                }

                $processed++;
            }

            if (!empty($page['@odata.nextLink'])) {
                $url = (string) $page['@odata.nextLink'];
                $account->setSyncState(self::STATE_KEY, ['nextLink' => $url] + $state);
                $this->entityManager->saveEntity($account);

                continue;
            }

            if (!empty($page['@odata.deltaLink'])) {
                $state['deltaLink'] = (string) $page['@odata.deltaLink'];
                unset($state['nextLink']);

                $account->setSyncState(self::STATE_KEY, $state);
                $this->entityManager->saveEntity($account);
            }

            break;
        }

        return $processed;
    }

    /**
     * @param array<string, mixed> $event
     * @param array<string, mixed> $state
     */
    private function processRemote(
        Office365Account $account,
        GraphClient $client,
        array $event,
        array $state,
        ?Lease $lease = null,
    ): void
    {
        $remoteId = (string) ($event['id'] ?? '');

        if ($remoteId === '') {
            return;
        }

        $link = $this->linkRepository->findByRemoteId($account->getId(), Office365SyncLink::RESOURCE_CALENDAR, $remoteId);

        if (isset($event['@removed'])) {
            if (!$link) {
                return;
            }

            // A calendarView delta also reports "deleted" for an event that only left the synced date range (e.g.
            // moved beyond it). Only a missing event is a deletion; a surviving one is applied as an update.
            $current = $this->fetchEvent($client, $remoteId);

            if ($current === null) {
                $this->handleRemoteDelete($account, $link);
            } else {
                $this->handleRemoteUpdate($account, $link, $current);
            }

            return;
        }

        if (($event['type'] ?? null) === 'seriesMaster') {
            // The series itself is not a meeting; a change to it is passed on to its occurrences.
            $this->handleSeriesMaster($account, $event, $lease);

            return;
        }

        if (EventMapper::isPartial($event)) {
            $event = $this->complete($client, $event);

            if ($event === null) {
                return;
            }
        }

        if ($link) {
            $this->handleRemoteUpdate($account, $link, $event);

            return;
        }

        $ownCreate = $this->createReconciler->matchUnlinked(
            $client,
            $account->getId(),
            Office365SyncLink::RESOURCE_CALENDAR,
            '/me/events/' . rawurlencode($remoteId)
        );

        if ($ownCreate) {
            // Created by a push whose response was lost: not a new Outlook meeting. The queued push updates it.
            $this->linkRepository->attachRemote($ownCreate, $remoteId);

            return;
        }

        if (!empty($event['isCancelled'])) {
            return;
        }

        $end = EventMapper::endUtc($event);

        if ($end !== null && isset($state['windowStart']) && $end < $state['windowStart']) {
            return;
        }

        $this->handleRemoteCreate($account, $event);
    }

    /**
     * @param array<string, mixed> $event
     */
    private function handleRemoteUpdate(Office365Account $account, Office365SyncLink $link, array $event): void
    {
        $changeKey = isset($event['changeKey']) ? (string) $event['changeKey'] : null;

        // Our own write coming back, or a record with a local change waiting to be pushed (EspoCRM wins).
        if (
            ($changeKey !== null && $changeKey === $link->getRemoteChangeKey()) ||
            $link->getPendingAction() !== Office365SyncLink::ACTION_NONE
        ) {
            return;
        }

        $entity = $this->entityManager->getEntityById($link->getTargetType(), $link->getTargetId());

        if (!$entity) {
            $this->linkRepository->removeIfUnchanged($link);

            return;
        }

        $userId = $account->getUserId();

        if (!$this->recordAccess->canRead($userId, $entity)) {
            // The user may no longer see this meeting: drop the mapping and leave the CRM record alone.
            $this->linkRepository->removeIfUnchanged($link);

            return;
        }

        $attributes = EventMapper::toEspoAttributes($event);

        // Serialized with local saves: skipped if a CRM change is queued for the record (EspoCRM wins), including one
        // made after the check above. The record is re-read under the lock.
        $written = $this->linkRepository->writeIncoming(
            $link->getTargetType(),
            $link->getTargetId(),
            $link,
            function () use ($link, $userId, $attributes, $event): void {
                $entity = $this->entityManager->getEntityById($link->getTargetType(), $link->getTargetId());

                if (!$entity) {
                    return;
                }

                // Outlook data is written into the CRM record only if the user may edit it; their own response below
                // only needs read access (they are an attendee).
                if ($this->recordAccess->canEdit($userId, $entity)) {
                    $this->apply($entity, $attributes, $userId);
                    $this->entityManager->saveEntity($entity, WriteOptions::forUser($userId));
                }

                // The user may have accepted or declined in Outlook.
                if (isset($event['responseStatus']) && $entity->getEntityType() === 'Meeting') {
                    $relation = $this->entityManager->getRDBRepository('Meeting')->getRelation($entity, 'users');

                    if ($relation->isRelatedById($userId)) {
                        $relation->updateColumnsById($userId, ['status' => $this->mapResponse($event)]);
                    }
                }
            }
        );

        if (!$written) {
            return;
        }

        $link->set('remoteIsOrganizer', !empty($event['isOrganizer']));
        $link->set('remoteSeriesId', $event['seriesMasterId'] ?? null);

        if (array_key_exists('description', $attributes)) {
            $link->set('descriptionHash', self::hashDescription($attributes['description']));
        }

        $this->linkRepository->markSynced($link, $link->getRemoteId(), $changeKey);
    }

    /**
     * @param array<string, mixed> $event
     */
    private function handleRemoteCreate(Office365Account $account, array $event): void
    {
        $attributes = EventMapper::toEspoAttributes($event);
        $attributes['name'] ??= '(no subject)';
        $isOrganizer = !empty($event['isOrganizer']);
        $userId = $account->getUserId();

        // The same meeting in several connected users' calendars becomes one CRM record, matched by iCalUId. An
        // iCalUId can be chosen (e.g. by importing an .ics file), so only a meeting the user may already read is
        // matched; otherwise the Outlook event becomes a new meeting of the user's own.
        $entity = null;

        if (!empty($attributes['uid'])) {
            $candidates = $this->entityManager
                ->getRDBRepository('Meeting')
                ->where(['uid' => $attributes['uid']])
                ->limit(0, 20)
                ->find();

            foreach ($candidates as $candidate) {
                if ($this->recordAccess->canRead($userId, $candidate)) {
                    $entity = $candidate;

                    break;
                }
            }
        }

        if ($entity) {
            $existing = $this->linkRepository->findForTarget($account->getId(), 'Meeting', $entity->getId());

            if ($existing) {
                // The event was recreated in Outlook (new ID); follow it. A queued CRM change stays queued and is
                // applied to the new event by the next push.
                $existing->set('remoteIsOrganizer', $isOrganizer);
                $existing->set('remoteSeriesId', $event['seriesMasterId'] ?? null);
                $existing->set('descriptionHash', self::hashDescription($attributes['description'] ?? null));
                $this->linkRepository->adoptRemote($existing, (string) $event['id'], $event['changeKey'] ?? null);

                return;
            }

            if ($isOrganizer && $this->recordAccess->canEdit($userId, $entity)) {
                // Not over a CRM change queued for this meeting by another user's sync link (EspoCRM wins).
                $meetingId = $entity->getId();

                $this->linkRepository->writeIncoming(
                    'Meeting',
                    $meetingId,
                    null,
                    function () use ($meetingId, $attributes, $userId): void {
                        $fresh = $this->entityManager->getEntityById('Meeting', $meetingId);

                        if ($fresh) {
                            $this->apply($fresh, $attributes, $userId);
                            $this->entityManager->saveEntity($fresh, WriteOptions::forUser($userId));
                        }
                    }
                );
            }
        } else {
            if (!$this->recordAccess->canCreate($userId, 'Meeting')) {
                // The user may not create meetings in EspoCRM: their Outlook event is not imported.
                return;
            }

            $entity = $this->entityManager->getNewEntity('Meeting');

            $this->apply($entity, $attributes, $userId);

            $entity->set([
                'assignedUserId' => $userId,
                'status' => $attributes['status'] ?? 'Planned',
            ]);

            $this->entityManager->saveEntity($entity, WriteOptions::forUser($userId, true));

            $this->relateParticipants($entity, EventMapper::participantAddresses($event, $account->getMsEmail()));
        }

        $relation = $this->entityManager->getRDBRepository('Meeting')->getRelation($entity, 'users');
        $response = ['status' => $this->mapResponse($event)];

        // EspoCRM may already have added the assigned user as an attendee on save.
        if ($relation->isRelatedById($userId)) {
            $relation->updateColumnsById($userId, $response);
        } else {
            $relation->relateById($userId, $response);
        }

        $link = $this->linkRepository->create(
            $account->getId(),
            Office365SyncLink::RESOURCE_CALENDAR,
            'Meeting',
            $entity->getId(),
            Office365SyncLink::ORIGIN_OFFICE365
        );

        $link->set('remoteIsOrganizer', $isOrganizer);
        $link->set('remoteSeriesId', $event['seriesMasterId'] ?? null);
        $link->set('descriptionHash', self::hashDescription($entity->get('description')));

        // create() returns the existing link if another request created it first; keep any work queued on it.
        $this->linkRepository->adoptRemote($link, (string) $event['id'], $event['changeKey'] ?? null);
    }

    /**
     * Fill in an event the delta sent without its properties: an occurrence from its series master, anything else by
     * fetching it.
     *
     * @param array<string, mixed> $event
     * @return ?array<string, mixed>
     */
    private function complete(GraphClient $client, array $event): ?array
    {
        $masterId = $event['seriesMasterId'] ?? null;

        try {
            if (is_string($masterId) && $masterId !== '') {
                if (!array_key_exists($masterId, $this->masters)) {
                    $this->masters[$masterId] = $client->get(
                        '/me/events/' . rawurlencode($masterId),
                        ['$select' => self::MASTER_SELECT]
                    );
                }

                $master = $this->masters[$masterId];

                return $master ? EventMapper::hydrateFromMaster($event, $master) : null;
            }

            return $client->get(
                '/me/events/' . rawurlencode((string) $event['id']),
                [],
                ['Prefer' => 'outlook.timezone="UTC"']
            ) ?: null;
        } catch (GraphException $e) {
            if ($e->isNotFound()) {
                if (is_string($masterId)) {
                    $this->masters[$masterId] = null;
                }

                return null;
            }

            throw $e;
        }
    }

    /**
     * A changed series (e.g. renamed in Outlook) updates the meetings of its occurrences. Dates stay per occurrence.
     *
     * @param array<string, mixed> $master
     */
    private function handleSeriesMaster(Office365Account $account, array $master, ?Lease $lease = null): void
    {
        $links = $this->entityManager
            ->getRDBRepository(Office365SyncLink::ENTITY_TYPE)
            ->where([
                'office365AccountId' => $account->getId(),
                'resource' => Office365SyncLink::RESOURCE_CALENDAR,
                'remoteSeriesId' => (string) $master['id'],
            ])
            ->find();

        $attributes = array_intersect_key(
            EventMapper::toEspoAttributes(['start' => ['dateTime' => '2000-01-01T00:00:00', 'timeZone' => 'UTC']] + $master),
            array_flip(['name', 'description', 'joinUrl'])
        );

        $userId = $account->getUserId();

        foreach ($links as $link) {
            // One series can fan out to many occurrences, each a CRM save: keep the lease for all of them.
            $lease?->renew();

            /** @var Office365SyncLink $link */
            if ($link->getPendingAction() !== Office365SyncLink::ACTION_NONE) {
                continue;
            }

            $entity = $this->entityManager->getEntityById($link->getTargetType(), $link->getTargetId());

            if (!$entity) {
                continue;
            }

            // The same permission checks as for a single event (handleRemoteUpdate).
            if (!$this->recordAccess->canRead($userId, $entity)) {
                $this->linkRepository->removeIfUnchanged($link);

                continue;
            }

            if (!$this->recordAccess->canEdit($userId, $entity)) {
                continue;
            }

            // Serialized with local saves, as in handleRemoteUpdate(); the record is re-read under the lock.
            $this->linkRepository->writeIncoming(
                $link->getTargetType(),
                $link->getTargetId(),
                $link,
                function () use ($link, $userId, $attributes): void {
                    $entity = $this->entityManager->getEntityById($link->getTargetType(), $link->getTargetId());

                    if (!$entity) {
                        return;
                    }

                    $this->apply($entity, $attributes, $userId);

                    if (
                        !$entity->isAttributeChanged('name') &&
                        !$entity->isAttributeChanged('description') &&
                        !$entity->isAttributeChanged('joinUrl')
                    ) {
                        return;
                    }

                    $this->entityManager->saveEntity($entity, WriteOptions::forUser($userId));

                    if (array_key_exists('description', $attributes)) {
                        $link->set('descriptionHash', self::hashDescription($attributes['description']));
                        $this->entityManager->saveEntity($link);
                    }
                }
            );
        }
    }

    /**
     * The event as it is now in the mailbox, or null if it no longer exists.
     *
     * @return ?array<string, mixed>
     * @throws GraphException
     */
    private function fetchEvent(GraphClient $client, string $remoteId): ?array
    {
        try {
            $event = $client->get('/me/events/' . rawurlencode($remoteId), [], ['Prefer' => 'outlook.timezone="UTC"']);
        } catch (GraphException $e) {
            if ($e->isNotFound()) {
                return null;
            }

            throw $e;
        }

        return is_array($event) && !empty($event['id']) ? $event : null;
    }

    private function handleRemoteDelete(Office365Account $account, Office365SyncLink $link): void
    {
        if (!$this->linkRepository->removeAfterRemoteDelete($link)) {
            // A local change is queued (or arrived meanwhile): EspoCRM wins and the next push recreates the event.
            return;
        }

        $entity = $this->entityManager->getEntityById($link->getTargetType(), $link->getTargetId());

        if (!$entity) {
            return;
        }

        // Mirror the deletion only for a record that came from Outlook, that nobody else syncs, and that the user may
        // delete in EspoCRM. A link can exist to a meeting they may only read (matched by iCalUId), or permissions may
        // have changed since.
        $canDelete = $link->getOrigin() === Office365SyncLink::ORIGIN_OFFICE365 &&
            $this->linkRepository->countForTarget($entity->getEntityType(), $entity->getId()) === 0 &&
            $this->recordAccess->canDelete($account->getUserId(), $entity);

        if ($canDelete) {
            // Created from Outlook and nobody else syncs it: mirror the deletion.
            $this->entityManager->removeEntity($entity, WriteOptions::forUser($account->getUserId()));

            return;
        }

        // Records that originated in EspoCRM are never deleted from Outlook; only this user's copy goes away.
        if ($link->getOrigin() === Office365SyncLink::ORIGIN_OFFICE365) {
            $this->entityManager
                ->getRDBRepository($entity->getEntityType())
                ->getRelation($entity, 'users')
                ->unrelateById($account->getUserId());
        }
    }

    /**
     * Queue the user's upcoming and recent records (used when calendar sync is switched on).
     */
    public function queueExisting(Office365Account $account): int
    {
        $threshold = (new DateTimeImmutable('now', new DateTimeZone('UTC')))
            ->sub(new DateInterval('P' . $this->config->getCalendarPastDays() . 'D'))
            ->format('Y-m-d H:i:s');

        $count = 0;

        foreach ($this->config->getCalendarEntityTypes() as $entityType) {
            $collection = $this->entityManager
                ->getRDBRepository($entityType)
                ->select(['id'])
                ->where([
                    'assignedUserId' => $account->getUserId(),
                    'dateEnd>=' => $threshold,
                ])
                ->limit(0, 2000)
                ->find();

            foreach ($collection as $entity) {
                if ($this->linkRepository->findForTarget($account->getId(), $entityType, $entity->getId())) {
                    continue;
                }

                $this->linkRepository->create(
                    $account->getId(),
                    Office365SyncLink::RESOURCE_CALENDAR,
                    $entityType,
                    $entity->getId(),
                    Office365SyncLink::ORIGIN_ESPO,
                    Office365SyncLink::ACTION_PUSH
                );

                $count++;
            }
        }

        return $count;
    }

    /**
     * @param array<string, mixed> $state
     */
    private function needsReanchor(array $state): bool
    {
        if (empty($state['windowEnd']) || !empty($state['nextLink'])) {
            return false;
        }

        $remaining = (new DateTimeImmutable('now', new DateTimeZone('UTC')))
            ->add(new DateInterval('P' . intdiv($this->config->getCalendarFutureDays(), 2) . 'D'))
            ->format('Y-m-d H:i:s');

        // Half of the future window used up: start a new round so new dates come into range.
        return $state['windowEnd'] < $remaining;
    }

    /**
     * @param array<string, mixed> $attributes
     */
    private function apply(Entity $entity, array $attributes, string $userId): void
    {
        // Fields the user may not edit (field-level permissions) are never written from their mailbox.
        $forbidden = array_flip($this->recordAccess->forbiddenToEdit($userId, $entity->getEntityType()));

        foreach ($attributes as $name => $value) {
            if ($entity->hasAttribute($name) && !isset($forbidden[$name])) {
                $entity->set($name, $value);
            }
        }

        // Calls have no all-day mode: an all-day event becomes a call over the whole days, subject to the same
        // field restrictions as the loop above.
        if (!$entity->hasAttribute('isAllDay') && !empty($attributes['isAllDay'])) {
            if (!isset($forbidden['dateStart'])) {
                $entity->set('dateStart', $attributes['dateStartDate'] . ' 00:00:00');
            }

            if (!isset($forbidden['dateEnd'])) {
                $entity->set('dateEnd', $attributes['dateEndDate'] . ' 23:59:00');
            }
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function getAttributes(Entity $entity): array
    {
        $data = [];

        foreach (['name', 'description', 'isAllDay', 'dateStart', 'dateEnd', 'dateStartDate', 'dateEndDate'] as $name) {
            if ($entity->hasAttribute($name)) {
                $data[$name] = $entity->get($name);
            }
        }

        return $data;
    }

    /**
     * @param string[] $addresses
     */
    private function relateParticipants(Entity $entity, array $addresses): void
    {
        $meetingRepository = $this->entityManager->getRDBRepository($entity->getEntityType());

        foreach (array_slice($addresses, 0, self::MAX_PARTICIPANTS) as $address) {
            foreach (['User' => 'users', 'Contact' => 'contacts', 'Lead' => 'leads'] as $type => $relationName) {
                $participant = $this->addressBook->findByEmail($type, $address);

                if (!$participant) {
                    continue;
                }

                $relation = $meetingRepository->getRelation($entity, $relationName);

                if (!$relation->isRelatedById($participant->getId())) {
                    $relation->relateById($participant->getId());
                }

                break;
            }
        }
    }

    /**
     * @param array<string, mixed> $event
     */
    private function mapResponse(array $event): string
    {
        if (!empty($event['isOrganizer'])) {
            return 'Accepted';
        }

        return match ($event['responseStatus']['response'] ?? null) {
            'accepted', 'organizer' => 'Accepted',
            'tentativelyAccepted' => 'Tentative',
            'declined' => 'Declined',
            default => 'None',
        };
    }

    public static function hashDescription(mixed $description): string
    {
        return sha1(trim((string) $description));
    }

    private function getUserTimeZone(Office365Account $account): string
    {
        /** @var ?Preferences $preferences */
        $preferences = $this->entityManager->getEntityById(Preferences::ENTITY_TYPE, $account->getUserId());

        $zone = $preferences?->getTimeZone() ?: $this->espoConfig->get('timeZone') ?: 'UTC';

        return (string) $zone;
    }
}
