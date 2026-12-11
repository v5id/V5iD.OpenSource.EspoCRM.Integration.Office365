<?php
/*
 * V5iD Office 365 Integration for EspoCRM
 * Copyright (C) 2026 V5iD, Inc.
 *
 * This program is free software: you can redistribute it and/or modify it under the terms of the
 * GNU Affero General Public License as published by the Free Software Foundation, either version 3
 * of the License, or (at your option) any later version. See the LICENSE file for details.
 */

namespace Espo\Modules\Office365Integration\Mail;

use DateInterval;
use DateTimeImmutable;
use DateTimeZone;
use Espo\Core\Utils\Log;
use Espo\Modules\Office365Integration\Entities\Office365Account;
use Espo\Modules\Office365Integration\Graph\AuthException;
use Espo\Modules\Office365Integration\Graph\GraphClient;
use Espo\Modules\Office365Integration\Graph\GraphException;
use Espo\Modules\Office365Integration\Office365Config;
use Espo\Modules\Office365Integration\Sync\Lease;
use Espo\Modules\Office365Integration\Sync\LeaseLostException;
use Espo\ORM\EntityManager;
use PDOException;
use Throwable;

/**
 * Pulls mail from the user's Inbox / Sent Items into EspoCRM using Graph delta queries.
 *
 * Per folder the state holds the delta cursor (nextLink / deltaLink), the initial cut-off (`since`) and a watermark
 * (newest received time of a completed page). When Graph invalidates the cursor, a new round starts from the
 * watermark rather than from "today minus N days", so mail received during a long pause is not skipped.
 *
 * With **Mirror Outlook Folders** on (the default), the Inbox subfolders are synchronized too (each into an EspoCRM
 * folder, see MailFolders), and every email is kept where the user has it in Outlook (see MailPlacement): Deleted Items
 * and Junk Email are watched with deltas of their own, and messages leaving a synchronized folder (`@removed`) are
 * looked up.
 */
class MailSync
{
    private const PAGE_SIZE = 50;

    /** Re-read this much before the watermark when rebuilding a cursor; duplicates are recognized by Message-ID. */
    private const WATERMARK_OVERLAP_HOURS = 24;

    private const SELECT = 'id,internetMessageId,isDraft,isRead,receivedDateTime,sentDateTime,subject,from';

    /** Folders watched for deletions; never imported. */
    private const WATCHED = ['deleteditems', 'junkemail'];

    private const KIND_IMPORT = 'import';
    private const KIND_WATCH = 'watch';

    /** Emails looked up per run by the one-time pass over untracked emails (one Graph request each). */
    private const RECONCILE_PER_RUN = 100;

    /**
     * Time for the mail part of a run. EspoCRM runs jobs one after another and marks a job that waited more than a
     * minute as failed, so a run stops here and the next one continues (cursors are saved after every page).
     */
    private const MAX_SECONDS = 30;

    /** Messages imported in the current run, counted as they are imported (see pull()). */
    private int $importedThisRun = 0;

    /**
     * Cursor format. 2: an unfiltered delta with the import cut-off applied here. Earlier cursors were built with a
     * receivedDateTime $filter, for which Graph returns at most 5,000 messages in total, so they are rebuilt once.
     * 3: `isRead` is selected; older cursors are rebuilt once so the read state of mail already imported is read
     * (metadata only: known messages are not downloaded again).
     */
    private const STATE_VERSION = 3;

    /** Read / unread changes made in EspoCRM sent to Outlook per run (one request each). */
    private const READ_PUSH_PER_RUN = 50;

    /**
     * Messages older than the cut-off cost only their metadata (no download, no import); they do not count against
     * the per-run budget but are capped separately, so a large old folder is walked over several runs.
     */
    private const MAX_SKIPPED_PER_RUN = 2000;

    public function __construct(
        private EntityManager $entityManager,
        private MailImporter $importer,
        private MailFolders $folders,
        private MailPlacement $placement,
        private Office365Config $config,
        private Log $log,
    ) {}

    /**
     * @return int Number of messages imported.
     * @throws AuthException
     * @throws LeaseLostException
     */
    public function pull(
        Office365Account $account,
        GraphClient $client,
        ?Lease $lease = null,
        ?int $maxSeconds = null,
    ): int {
        $this->importedThisRun = 0;
        $this->placement->takeChanges();
        $this->folders->takeChanges();

        try {
            return $this->pullAll($account, $client, $lease, $maxSeconds ?? self::MAX_SECONDS);
        } finally {
            // Also after an error: what was changed before it is in EspoCRM.
            $changes = $this->importedThisRun + $this->placement->takeChanges() + $this->folders->takeChanges();

            if ($changes > 0) {
                $this->bumpRevision($account);
            }
        }
    }

    /**
     * Whether Outlook has mail changes the sync has not taken in: a new, moved, deleted or re-read message in the Inbox,
     * or a change in Deleted Items. Reads one item from each folder's saved delta link, which is not used up (the sync
     * reads it again). Costs two small requests; a folder without a finished round counts as changed.
     *
     * @throws AuthException
     * @throws GraphException
     */
    public function hasChanges(Office365Account $account, GraphClient $client): bool
    {
        $folders = ['inbox'];

        if ($this->config->isMailFolderMirrorEnabled()) {
            $folders[] = 'deleteditems';
        }

        foreach ($folders as $folder) {
            $state = $account->getSyncState('mail.' . $folder);

            if (
                ($state['v'] ?? 1) < self::STATE_VERSION ||
                !empty($state['nextLink']) ||
                empty($state['deltaLink'])
            ) {
                return true;
            }

            try {
                $page = $client->get((string) $state['deltaLink'], [], ['Prefer' => 'odata.maxpagesize=1']);
            } catch (GraphException $e) {
                if ($e->isSyncStateInvalid()) {
                    return true;
                }

                throw $e;
            }

            if (!empty($page['value']) || !empty($page['@odata.nextLink'])) {
                return true;
            }
        }

        return false;
    }

    /**
     * Tell open Email pages that the user's mailbox in EspoCRM changed (see Api\GetMailRevision). A column of its own,
     * written with a single statement, so the run's own save of the account cannot overwrite it.
     */
    private function bumpRevision(Office365Account $account): void
    {
        try {
            $this->entityManager->getPDO()
                ->prepare(
                    'UPDATE office365_account SET mail_revision = COALESCE(mail_revision, 0) + 1, mail_changed_at = ? ' .
                    'WHERE id = ?'
                )
                ->execute([gmdate('Y-m-d H:i:s'), $account->getId()]);
        } catch (Throwable $e) {
            $this->log->warning("Office365: could not update the mail revision of {$account->getId()}: " . $e->getMessage());
        }
    }

    /**
     * @throws AuthException
     * @throws LeaseLostException
     */
    private function pullAll(Office365Account $account, GraphClient $client, ?Lease $lease, int $maxSeconds): int
    {
        // The budget limits work (messages examined), not only imports.
        $budget = $this->config->getMaxMessagesPerRun();
        $deadline = time() + $maxSeconds;
        $imported = 0;
        $mirror = $this->config->isMailFolderMirrorEnabled();
        $folders = $this->config->getMailFolders();

        $map = $this->folders->refresh($account, $client, $mirror && in_array('inbox', $folders, true));

        // [cursor key, Graph folder, kind, placement of its messages]. Deleted Items and Junk Email come before the
        // subfolders: a move is resolved by looking up every copy, so the order does not change the result.
        $plan = [];

        foreach ($folders as $folder) {
            $plan[] = ['mail.' . $folder, $folder, self::KIND_IMPORT, $folder === 'inbox' ? FolderMap::INBOX : FolderMap::KEEP];
        }

        if ($mirror) {
            foreach (self::WATCHED as $folder) {
                $plan[] = ['mail.' . $folder, $folder, self::KIND_WATCH, FolderMap::TRASH];
            }
        }

        foreach ($map->getSubfolders() as $graphId => $espoFolderId) {
            // Unchanged folders are skipped (their item counts come with the folder list).
            if ($this->folders->isDue($account, $graphId)) {
                $plan[] = [MailFolders::cursorKey($graphId), $graphId, self::KIND_IMPORT, FolderMap::FOLDER_PREFIX . $espoFolderId];
            }
        }

        foreach ($plan as [$key, $folder, $kind, $target]) {
            if ($budget <= 0 || time() >= $deadline) {
                break;
            }

            if (!$mirror) {
                $target = FolderMap::KEEP;
            }

            [$work, $count, $completed] = $this->pullFolder(
                $account, $client, $map, $key, $folder, $kind, $target, $budget, $lease, $deadline
            );

            $budget -= $work;
            $imported += $count;

            if ($completed && str_starts_with($key, 'mail.folder.')) {
                $this->folders->markPolled($account, $folder);
                $this->entityManager->saveEntity($account);
            }
        }

        // EspoCRM's read / unread changes, after Outlook's were taken in above.
        if ($this->config->isMailReadStateSyncEnabled() && time() < $deadline) {
            $lease?->renew();

            $this->placement->pushReadState($account, $client, self::READ_PUSH_PER_RUN, $deadline, $lease);
        }

        if ($mirror && $budget > 0 && time() < $deadline) {
            $lease?->renew();

            $since = $account->getSyncState('mail.inbox')['since'] ?? $this->getInitialSince($account);

            $this->placement->reconcileStep(
                $account,
                $client,
                $map,
                (string) $since,
                min($budget, self::RECONCILE_PER_RUN),
                $deadline,
                $lease
            );
        }

        return $imported;
    }

    /**
     * @return array{int, int, bool} [messages examined, messages imported, whether a round was completed]
     */
    private function pullFolder(
        Office365Account $account,
        GraphClient $client,
        FolderMap $map,
        string $key,
        string $folder,
        string $kind,
        string $target,
        int $budget,
        ?Lease $lease,
        int $deadline = PHP_INT_MAX,
    ): array {
        $state = $account->getSyncState($key);

        if ($state && ($state['v'] ?? 1) < self::STATE_VERSION) {
            // An older cursor (see STATE_VERSION): walk the folder again from the original cut-off. Messages already
            // imported are recognized by Message-ID.
            $this->log->info("Office365: rebuilding the mail cursor for account {$account->getId()} ($folder).");

            $state = array_filter(['since' => $state['since'] ?? null]);
        }

        $url = $state['nextLink'] ?? $state['deltaLink'] ?? null;
        $query = [];

        if (!$url) {
            $since = $state['since'] ?? $this->getInitialSince($account);
            $state = array_filter([
                'v' => self::STATE_VERSION,
                'since' => $since,
                'completedWatermark' => $state['completedWatermark'] ?? null,
            ]);

            // No $filter: a filtered delta returns at most 5,000 messages. The cut-off is applied below instead.
            $url = '/me/mailFolders/' . rawurlencode($folder) . '/messages/delta';
            $query = ['$select' => self::SELECT];
        }

        $since = (string) $state['since'];
        $isWatched = $kind === self::KIND_WATCH;
        // A message leaving a synchronized folder or Deleted Items / Junk Email is looked up in the whole mailbox: Graph
        // reports a move as a removal from the source folder, and the destination may not be synchronized (e.g.
        // restored from Deleted Items into Archive). Sent Items (KEEP) says nothing about placement.
        $watchRemovals = $isWatched || $target !== FolderMap::KEEP;
        $work = 0;
        $skipped = 0;
        $imported = 0;
        $completed = false;

        while ($work < $budget && $skipped < self::MAX_SKIPPED_PER_RUN && time() < $deadline) {
            $lease?->renew();

            // Never take a page larger than the remaining budget, so a page is always finished before stopping.
            $pageSize = max(1, min(self::PAGE_SIZE, $budget - $work));

            try {
                $page = $client->get($url, $query, ['Prefer' => 'odata.maxpagesize=' . $pageSize]);
            } catch (GraphException $e) {
                if ($e->isSyncStateInvalid()) {
                    $this->log->info("Office365: mail delta reset for account {$account->getId()} ($folder).");

                    // Only the cursor is dropped; the walk restarts from the last completed round (see rebuildSince()).
                    $account->setSyncState($key, array_filter([
                        'v' => self::STATE_VERSION,
                        'since' => $this->rebuildSince($state),
                        'completedWatermark' => $state['completedWatermark'] ?? null,
                    ]));
                    $this->entityManager->saveEntity($account);

                    return [$work, $imported, $completed];
                }

                if ($e->isNotFound() && str_starts_with($key, 'mail.folder.')) {
                    // The subfolder was removed in Outlook since the folder list was read: MailFolders drops it.
                    $account->setSyncState($key, null);
                    $this->entityManager->saveEntity($account);

                    return [$work, $imported, $completed];
                }

                throw $e;
            }

            $query = [];
            $newest = $state['watermark'] ?? null;

            foreach ($page['value'] ?? [] as $item) {
                if (!is_array($item)) {
                    continue;
                }

                if (isset($item['@removed'])) {
                    // Left the folder: deleted, or moved elsewhere. Only messages tracked by a link are looked up.
                    if ($watchRemovals) {
                        $lease?->renew();

                        if ($this->placement->onRemoved($account, $client, $map, (string) ($item['id'] ?? ''))) {
                            $work++;
                        }
                    }

                    continue;
                }

                $received = $item['receivedDateTime'] ?? null;

                // The import cut-off, applied here because the delta is unfiltered.
                if (!is_string($received) || self::isBefore($received, $since)) {
                    $skipped++;

                    continue;
                }

                // Each message is a MIME download plus an import: keep the lease for the whole page.
                $lease?->renew();

                $work++;

                if ($newest === null || $received > $newest) {
                    $newest = $received;
                }

                if (!empty($item['isDraft'])) {
                    continue;
                }

                if ($isWatched) {
                    $this->placement->onWatchedItem($account, $client, $map, $item);

                    continue;
                }

                if ($this->processMessage($account, $client, $item, $target)) {
                    $imported++;
                    $this->importedThisRun++;
                }
            }

            // The page is complete: advance the cursor and the watermark together.
            $state['watermark'] = $newest;

            if (!empty($page['@odata.nextLink'])) {
                $url = (string) $page['@odata.nextLink'];
                $state['nextLink'] = $url;

                $account->setSyncState($key, $state);
                $this->entityManager->saveEntity($account);

                continue;
            }

            if (!empty($page['@odata.deltaLink'])) {
                unset($state['nextLink']);
                $state['deltaLink'] = (string) $page['@odata.deltaLink'];
                $completed = true;

                // The round is complete: everything received up to the newest message seen has been processed.
                $state['completedWatermark'] = $newest;

                $account->setSyncState($key, $state);
                $this->entityManager->saveEntity($account);
            }

            break;
        }

        return [$work, $imported, $completed];
    }

    private function logMismatch(Office365Account $account, string $id): void
    {
        $this->log->warning(
            "Office365: message $id not imported for account {$account->getId()}: its Message-ID belongs to an " .
            "email in EspoCRM that the user may not see and whose content differs."
        );
    }

    /**
     * @param array<string, mixed> $item
     * @return bool Whether a message was imported.
     * @throws AuthException
     */
    private function processMessage(Office365Account $account, GraphClient $client, array $item, string $target): bool
    {
        $id = (string) ($item['id'] ?? '');

        if ($id === '') {
            return false;
        }

        $internetMessageId = (string) ($item['internetMessageId'] ?? '');
        $isRead = isset($item['isRead']) ? (bool) $item['isRead'] : null;
        $verify = false;

        if ($internetMessageId !== '') {
            $existing = $this->importer->resolveExisting($internetMessageId, $account->getUserId(), [
                'subject' => $item['subject'] ?? null,
                'from' => $item['from']['emailAddress']['address'] ?? null,
                'sentDateTime' => $item['sentDateTime'] ?? null,
            ]);

            if ($existing === MailImporter::EXISTING_MISMATCH) {
                $this->logMismatch($account, $id);

                return false;
            }

            $verify = $existing === MailImporter::EXISTING_VERIFY;

            if (!$verify && $existing !== MailImporter::EXISTING_NONE) {
                // Already in the user's mailbox in EspoCRM (or just shared with them).
                $this->recordCopy($account, $internetMessageId, $id, $target, $isRead);

                return false;
            }
        }

        try {
            $mime = $client->getRaw('/me/messages/' . rawurlencode($id) . '/$value');

            if ($verify) {
                // Share the existing email only if this copy has the same content (see MailImporter).
                $result = $this->importer->linkIfSameContent($internetMessageId, $account->getUserId(), $mime);

                if ($result === MailImporter::EXISTING_MISMATCH) {
                    $this->logMismatch($account, $id);
                }

                if ($result === MailImporter::EXISTING_LINKED) {
                    $this->recordCopy($account, $internetMessageId, $id, $target, $isRead);
                }

                if ($result !== MailImporter::EXISTING_NONE) {
                    return false;
                }
            }

            $email = $this->importer->import($mime, $account->getUserId());

            $this->recordCopy($account, $internetMessageId, $id, $target, $isRead, $email?->getId());
        } catch (AuthException $e) {
            // No token: stop before the page is marked done, so these messages are retried after reconnecting.
            throw $e;
        } catch (GraphException $e) {
            if ($e->isNotFound()) {
                return false;
            }

            throw $e;
        } catch (PDOException $e) {
            // A database problem (lost connection, deadlock) is not the message's fault: stop before the page is
            // marked done, so the message is retried on the next run.
            throw $e;
        } catch (Throwable $e) {
            // One malformed message must not block the mailbox.
            $this->log->warning("Office365: could not import message $id: " . $e->getMessage());

            return false;
        }

        return true;
    }

    /**
     * Remember which Graph item an email came from (so a move or deletion in Outlook can be traced back to it), and
     * put the email in the folder's place. A failure here must not fail the import (the message would be downloaded
     * again next run).
     */
    private function recordCopy(
        Office365Account $account,
        string $internetMessageId,
        string $remoteId,
        string $target,
        ?bool $isRead,
        ?string $emailId = null,
    ): void {
        try {
            $emailId ??= $internetMessageId !== '' ? $this->importer->findIdByMessageId($internetMessageId) : null;

            if ($emailId) {
                $this->placement->seen($account, $emailId, $remoteId, $target, $isRead);
            }
        } catch (PDOException $e) {
            throw $e;
        } catch (Throwable $e) {
            $this->log->warning("Office365: could not track message $remoteId: " . $e->getMessage());
        }
    }

    private function getInitialSince(Office365Account $account): string
    {
        $since = $account->getMailFetchSince();

        if ($since) {
            return $since . 'T00:00:00Z';
        }

        $date = (new DateTimeImmutable('now', new DateTimeZone('UTC')))
            ->sub(new DateInterval('P' . $this->config->getMailInitialDays() . 'D'));

        return $date->format('Y-m-d') . 'T00:00:00Z';
    }

    /**
     * @param array<string, mixed> $state
     */
    private function rebuildSince(array $state): ?string
    {
        // Pages arrive in no particular order, so the newest message seen says nothing about older ones until a round
        // has completed. Only a completed round moves the restart point forward (with an overlap).
        $watermark = $state['completedWatermark'] ?? null;

        if (is_string($watermark) && ($time = strtotime($watermark)) !== false) {
            $candidate = gmdate('Y-m-d\TH:i:s\Z', $time - self::WATERMARK_OVERLAP_HOURS * 3600);
            $since = $state['since'] ?? null;

            return is_string($since) && self::isBefore($candidate, $since) ? $since : $candidate;
        }

        // No completed round yet: restart from the original cut-off (null = compute it again).
        $since = $state['since'] ?? null;

        return is_string($since) && $since !== '' ? $since : null;
    }

    /**
     * Compare two ISO 8601 UTC times (Graph sends e.g. 2026-12-01T10:00:00Z).
     */
    private static function isBefore(string $time, string $reference): bool
    {
        $a = strtotime($time);
        $b = strtotime($reference);

        return $a !== false && $b !== false && $a < $b;
    }
}
