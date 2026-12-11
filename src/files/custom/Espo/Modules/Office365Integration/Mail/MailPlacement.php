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

use Espo\Core\Utils\Log;
use Espo\Entities\Email;
use Espo\Modules\Office365Integration\Entities\Office365Account;
use Espo\Modules\Office365Integration\Entities\Office365SyncLink;
use Espo\Modules\Office365Integration\Graph\AuthException;
use Espo\Modules\Office365Integration\Graph\GraphClient;
use Espo\Modules\Office365Integration\Graph\GraphException;
use Espo\Modules\Office365Integration\Office365Config;
use Espo\Modules\Office365Integration\Sync\Lease;
use Espo\Modules\Office365Integration\Sync\LeaseLostException;
use Espo\Modules\Office365Integration\Sync\LinkRepository;
use Espo\ORM\EntityManager;
use Espo\ORM\Name\Attribute;
use Throwable;

/**
 * Keeps an email where the user has it in Outlook (see FolderMap for the placements), in the user's own view only
 * (email_user: folderId, inArchive, inTrash), exactly as EspoCRM's Move to Folder / Archive / Trash do. The Email record
 * itself, its links to accounts, contacts and cases, and other users' views are never changed, and nothing is deleted.
 * Group-folder emails are never touched.
 *
 * Signals:
 * - a message seen in Inbox, an Inbox subfolder or Sent Items (their deltas): placement known from the folder;
 * - a message seen in Deleted Items or Junk Email (deltas of their own, which also cover mail deleted before the
 *   integration tracked it), and a tracked message reported `@removed` from a synchronized folder: every copy of its
 *   Message-ID is looked up, so a move is told from a deletion and a duplicate elsewhere is not lost;
 * - once per account, emails in EspoCRM not tracked yet (imported by earlier versions), and emails left in the folder
 *   of an Outlook folder that is gone, are looked up the same way (reconcileStep()).
 * The place the sync last put an email is kept on its mail link; an email the user moved in EspoCRM since then stays
 * where they put it, and an email already filed in EspoCRM when the sync first saw it is marked as EspoCRM's
 * (`espo`) and never moved (FolderMap::decide()).
 *
 * Read / unread (setting **Sync Read / Unread**) is kept the same both ways. The link holds the state both sides last
 * agreed on (`mailRead`: '1', '0', or null before the first sync); only a side that changed since is copied to the
 * other (readChange()). Outlook's changes arrive with the folder deltas; EspoCRM's are found with one query per run and
 * sent with PATCH /me/messages/{id} (pushReadState()).
 */
class MailPlacement
{
    public const RECONCILE_KEY = 'mail.reconcile';

    /** Changes made to EspoCRM since takeChanges() was last called (for the Email page's refresh). */
    private int $changes = 0;

    public function __construct(
        private EntityManager $entityManager,
        private LinkRepository $linkRepository,
        private MailImporter $importer,
        private Office365Config $config,
        private Log $log,
    ) {}

    /**
     * Whether Outlook's read state should be written to EspoCRM: Outlook changed it since the last sync (or it was
     * never synced). An unchanged value, re-sent because something else about the message changed, never overwrites
     * a change made in EspoCRM.
     */
    public static function readChange(?string $recorded, bool $outlookIsRead): bool
    {
        return $recorded === null || $recorded === '' || $recorded !== ($outlookIsRead ? '1' : '0');
    }

    /**
     * How many emails were moved or had their read state changed in EspoCRM since the last call.
     */
    public function takeChanges(): int
    {
        [$count, $this->changes] = [$this->changes, 0];

        return $count;
    }

    /**
     * The Message-ID in the form Graph's internetMessageId uses (in angle brackets).
     */
    public static function normalizeMessageId(string $messageId): string
    {
        $bare = trim(trim($messageId), '<>');

        return $bare === '' ? '' : '<' . $bare . '>';
    }

    /**
     * An OData string literal for a $filter: single quotes are doubled.
     */
    public static function odataString(string $value): string
    {
        return "'" . str_replace("'", "''", $value) . "'";
    }

    /**
     * A message seen in a synchronized folder is the given email.
     *
     * @param string $target The folder's placement (FolderMap::KEEP for Sent Items, or when mirroring is off).
     * @param ?bool $isRead Outlook's read state of the message, if Graph sent it.
     */
    public function seen(
        Office365Account $account,
        string $emailId,
        string $remoteId,
        string $target,
        ?bool $isRead = null,
    ): void {
        $link = $this->place($account, $emailId, $this->findLink($account, $emailId), $target, $remoteId);

        if ($link && $isRead !== null && $this->config->isMailReadStateSyncEnabled()) {
            $this->readFromOutlook($link, $emailId, $account->getUserId(), $isRead);
        }
    }

    /**
     * Send read / unread changes made in EspoCRM to Outlook.
     *
     * Stops between messages once $deadline (a Unix time) has passed; the rest is sent next run.
     *
     * @return int Number of messages updated in Outlook.
     * @throws AuthException
     * @throws GraphException
     * @throws LeaseLostException
     */
    public function pushReadState(
        Office365Account $account,
        GraphClient $client,
        int $limit,
        int $deadline = PHP_INT_MAX,
        ?Lease $lease = null,
    ): int {
        $select = $this->entityManager->getPDO()->prepare(
            'SELECT l.id, l.remote_id, eu.is_read FROM office365_sync_link l ' .
            'JOIN email_user eu ON eu.email_id = l.target_id AND eu.user_id = ? AND eu.deleted = 0 ' .
            "WHERE l.office365_account_id = ? AND l.resource = 'mail' AND l.deleted = 0 " .
            "AND l.remote_id IS NOT NULL AND l.mail_read IN ('0', '1') " .
            "AND eu.is_read <> (l.mail_read = '1') " .
            'ORDER BY l.modified_at LIMIT ' . max(1, $limit)
        );
        $select->execute([$account->getUserId(), $account->getId()]);

        $count = 0;

        foreach ($select->fetchAll(\PDO::FETCH_NUM) as [$linkId, $remoteId, $isRead]) {
            if (time() >= $deadline) {
                break;
            }

            $lease?->renew();
            $isRead = (bool) $isRead;

            try {
                $client->patch('/me/messages/' . rawurlencode((string) $remoteId), ['isRead' => $isRead]);
                $count++;
            } catch (GraphException $e) {
                if ($e->isFatalForRun()) {
                    throw $e;
                }

                if (!$e->isNotFound()) {
                    // Tried again next run.
                    $this->log->warning("Office365: could not set read state of message $remoteId: " . $e->getMessage());

                    continue;
                }

                // This copy is gone (moved or deleted; a move is seen with the next delta): nothing to update.
            }

            $this->setLinkRead((string) $linkId, $isRead);
        }

        return $count;
    }

    /**
     * @throws Throwable
     */
    private function readFromOutlook(Office365SyncLink $link, string $emailId, string $userId, bool $isRead): void
    {
        $recorded = $link->get('mailRead');

        if (!self::readChange(is_string($recorded) ? $recorded : null, $isRead)) {
            return;
        }

        $update = $this->entityManager->getQueryBuilder()
            ->update()
            ->in(Email::RELATIONSHIP_EMAIL_USER)
            ->set(['isRead' => $isRead])
            ->where([
                Attribute::DELETED => false,
                'userId' => $userId,
                'emailId' => $emailId,
            ])
            ->build();

        $this->entityManager->getQueryExecutor()->execute($update);
        $this->changes++;

        if ($isRead) {
            // As EspoCRM's own Mark as Read: the "email received" notification is read too.
            $notifications = $this->entityManager->getQueryBuilder()
                ->update()
                ->in('Notification')
                ->set(['read' => true])
                ->where([
                    'userId' => $userId,
                    'relatedType' => Email::ENTITY_TYPE,
                    'relatedId' => $emailId,
                    'read' => false,
                    'type' => 'EmailReceived',
                ])
                ->build();

            $this->entityManager->getQueryExecutor()->execute($notifications);
        }

        $this->setLinkRead($link->getId(), $isRead);
        $link->set('mailRead', $isRead ? '1' : '0');
        $link->setFetched('mailRead', $isRead ? '1' : '0');
    }

    private function setLinkRead(string $linkId, bool $isRead): void
    {
        $update = $this->entityManager->getQueryBuilder()
            ->update()
            ->in(Office365SyncLink::ENTITY_TYPE)
            ->set(['mailRead' => $isRead ? '1' : '0'])
            ->where([Attribute::ID => $linkId])
            ->build();

        $this->entityManager->getQueryExecutor()->execute($update);
    }

    /**
     * A message reported in the Deleted Items or Junk Email delta (added, or changed while there).
     *
     * @param array<string, mixed> $item
     * @return bool Whether an email was moved.
     * @throws AuthException
     * @throws GraphException
     */
    public function onWatchedItem(Office365Account $account, GraphClient $client, FolderMap $map, array $item): bool
    {
        $remoteId = (string) ($item['id'] ?? '');
        $messageId = self::normalizeMessageId((string) ($item['internetMessageId'] ?? ''));

        if ($remoteId === '' || $messageId === '') {
            return false;
        }

        $emailId = $this->importer->findIdByMessageId($messageId);

        if (!$emailId || $this->getCurrent($emailId, $account->getUserId()) === null) {
            return false;
        }

        $link = $this->findLink($account, $emailId);
        $moved = false;

        // Placement already handled for this copy: Graph reports a message again whenever it changes (e.g. read).
        if (!$link || $link->getRemoteId() !== $remoteId || $link->get('mailPlacement') !== FolderMap::TRASH) {
            $moved = $this->check($account, $client, $map, $emailId, $messageId, $link, true);
            $link = $this->findLink($account, $emailId);
        }

        // Read / unread changed in Deleted Items or Junk Email, as in any other folder. Only from the copy the link
        // tracks: another copy elsewhere (e.g. in the Inbox) is the one that counts.
        if (
            $link &&
            $link->getRemoteId() === $remoteId &&
            isset($item['isRead']) &&
            $this->config->isMailReadStateSyncEnabled()
        ) {
            $this->readFromOutlook($link, $emailId, $account->getUserId(), (bool) $item['isRead']);
        }

        return $moved;
    }

    /**
     * A tracked message was reported `@removed` from a synchronized folder: moved or deleted.
     *
     * @return bool Whether an email was moved.
     * @throws AuthException
     * @throws GraphException
     */
    public function onRemoved(Office365Account $account, GraphClient $client, FolderMap $map, string $remoteId): bool
    {
        if ($remoteId === '') {
            return false;
        }

        $link = $this->linkRepository->findByRemoteId($account->getId(), Office365SyncLink::RESOURCE_MAIL, $remoteId);

        if (!$link) {
            return false;
        }

        /** @var ?Email $email */
        $email = $this->entityManager->getEntityById(Email::ENTITY_TYPE, $link->getTargetId());

        if (!$email) {
            $this->entityManager->removeEntity($link);

            return false;
        }

        $messageId = self::normalizeMessageId((string) $email->getMessageId());

        if ($messageId === '') {
            // Without a Message-ID a move cannot be told from a deletion: leave the email where it is.
            return false;
        }

        return $this->check($account, $client, $map, $email->getId(), $messageId, $link, true);
    }

    /**
     * One step of the pass over emails the sync does not track yet, and over emails left in the EspoCRM folder of an
     * Outlook folder that is gone. Resumable; each email costs one Graph request. Stops between emails once $deadline
     * (a Unix time) has passed.
     *
     * @return int Number of emails looked up.
     * @throws AuthException
     * @throws GraphException
     * @throws LeaseLostException
     */
    public function reconcileStep(
        Office365Account $account,
        GraphClient $client,
        FolderMap $map,
        string $since,
        int $limit,
        int $deadline = PHP_INT_MAX,
        ?Lease $lease = null,
    ): int {
        $work = 0;
        $pdo = $this->entityManager->getPDO();

        foreach ($map->getGoneFolderIds() as $folderId) {
            $select = $pdo->prepare(
                'SELECT e.id, e.message_id FROM email_user eu JOIN email e ON e.id = eu.email_id AND e.deleted = 0 ' .
                'WHERE eu.user_id = ? AND eu.deleted = 0 AND eu.folder_id = ? AND eu.in_trash = 0 ' .
                'ORDER BY e.id LIMIT ' . max(1, $limit - $work)
            );
            $select->execute([$account->getUserId(), $folderId]);

            foreach ($select->fetchAll(\PDO::FETCH_NUM) as [$emailId, $messageId]) {
                if (time() >= $deadline) {
                    return $work;
                }

                $lease?->renew();
                $work++;
                $messageId = self::normalizeMessageId((string) $messageId);

                if ($messageId !== '') {
                    $this->check($account, $client, $map, $emailId, $messageId, $this->findLink($account, $emailId), false);
                }

                // Still there (not found in Outlook, only in Sent Items, or moved there by the user): the folder is
                // going away, so the email goes to the Inbox.
                if ($this->getCurrent($emailId, $account->getUserId()) === FolderMap::FOLDER_PREFIX . $folderId) {
                    $this->place($account, $emailId, $this->findLink($account, $emailId), FolderMap::INBOX, null, true);
                }
            }

            if ($work >= $limit) {
                return $work;
            }
        }

        $state = $account->getSyncState(self::RECONCILE_KEY);

        if (!empty($state['done'])) {
            return $work;
        }

        $after = (string) ($state['after'] ?? '');
        $batch = max(1, $limit - $work);
        $sinceDb = gmdate('Y-m-d H:i:s', (int) strtotime($since));

        $select = $pdo->prepare(
            'SELECT e.id, e.message_id FROM email e ' .
            'JOIN email_user eu ON eu.email_id = e.id AND eu.deleted = 0 AND eu.user_id = ? AND eu.in_trash = 0 ' .
            'LEFT JOIN office365_sync_link l ON l.target_type = \'Email\' AND l.target_id = e.id ' .
            'AND l.office365_account_id = ? AND l.deleted = 0 ' .
            'WHERE e.deleted = 0 AND e.group_folder_id IS NULL AND e.date_sent >= ? AND e.id > ? ' .
            'AND e.message_id IS NOT NULL AND e.message_id <> \'\' AND l.id IS NULL ' .
            'ORDER BY e.id LIMIT ' . $batch
        );
        $select->execute([$account->getUserId(), $account->getId(), $sinceDb, $after]);
        $rows = $select->fetchAll(\PDO::FETCH_NUM);

        $processed = 0;

        foreach ($rows as [$emailId, $messageId]) {
            if (time() >= $deadline) {
                break;
            }

            $lease?->renew();
            $work++;
            $processed++;
            $this->check($account, $client, $map, $emailId, self::normalizeMessageId((string) $messageId), null, false);

            // Saved after each email: a lost lease or an error resumes here.
            $account->setSyncState(self::RECONCILE_KEY, ['after' => $emailId]);
            $this->entityManager->saveEntity($account);
        }

        // Done only when this batch was the last one and was processed to its end.
        if ($processed === count($rows) && count($rows) < $batch) {
            $account->setSyncState(self::RECONCILE_KEY, ['done' => true]);
        }

        $this->entityManager->saveEntity($account);

        return $work;
    }

    /**
     * Look the message up in the whole mailbox and place the email accordingly.
     *
     * @param bool $knownInMailbox See FolderMap::target().
     * @return bool Whether a copy was found or the email was moved.
     * @throws AuthException
     * @throws GraphException
     */
    private function check(
        Office365Account $account,
        GraphClient $client,
        FolderMap $map,
        string $emailId,
        string $messageId,
        ?Office365SyncLink $link,
        bool $knownInMailbox,
    ): bool {
        try {
            $page = $client->get('/me/messages', [
                '$filter' => 'internetMessageId eq ' . self::odataString($messageId),
                '$select' => 'id,parentFolderId',
                '$top' => '25',
            ]);
        } catch (GraphException $e) {
            // A Message-ID that Graph will not accept in a filter: leave the email alone rather than block the sync.
            if ($e->getStatus() === 400) {
                $this->log->info(
                    "Office365: cannot look up message $messageId for account {$account->getId()}: " . $e->getMessage()
                );

                return false;
            }

            throw $e;
        }

        $copies = $page['value'] ?? [];
        [$target, $copyId] = $map->target(is_array($copies) ? $copies : [], $knownInMailbox);

        if ($target === FolderMap::KEEP && !$copyId) {
            // Not found, and not known to have been here: nothing to say about this email.
            return false;
        }

        $this->place($account, $emailId, $link, $target, $copyId);

        return true;
    }

    /**
     * @param ?string $remoteId The Graph ID of the copy the placement is based on (kept on the link).
     * @param bool $force Move even if the user moved the email in EspoCRM (only out of a folder that is gone).
     */
    private function place(
        Office365Account $account,
        string $emailId,
        ?Office365SyncLink $link,
        string $target,
        ?string $remoteId,
        bool $force = false,
    ): ?Office365SyncLink {
        $current = $this->getCurrent($emailId, $account->getUserId());

        if ($current === null) {
            // Not in the user's own mailbox (or a group-folder email): only remember the copy.
            if ($link && $remoteId) {
                $this->updateLink($link, $remoteId, $link->get('mailPlacement'));
            }

            return null;
        }

        $recorded = $link?->get('mailPlacement');
        $recorded = is_string($recorded) && $recorded !== '' ? $recorded : null;

        if ($force) {
            // Out of the folder of an Outlook folder that is gone: the sync owns the email from here.
            $move = $target !== $current ? $target : null;
            $record = $target;
        } else {
            [$move, $record] = FolderMap::decide($recorded, $current, $target);
        }

        if ($move !== null) {
            $this->setPlacement($emailId, $account->getUserId(), $move);
        }

        $link ??= $this->linkRepository->create(
            $account->getId(),
            Office365SyncLink::RESOURCE_MAIL,
            Email::ENTITY_TYPE,
            $emailId,
            Office365SyncLink::ORIGIN_OFFICE365
        );

        $this->updateLink($link, $remoteId ?? $link->getRemoteId(), $record);

        return $link;
    }

    private function findLink(Office365Account $account, string $emailId): ?Office365SyncLink
    {
        return $this->linkRepository->findForTarget($account->getId(), Email::ENTITY_TYPE, $emailId);
    }

    /**
     * Where the email is in the user's mailbox in EspoCRM, or null if it is not in it (or is a group-folder email).
     */
    private function getCurrent(string $emailId, string $userId): ?string
    {
        $select = $this->entityManager->getPDO()->prepare(
            'SELECT eu.folder_id, eu.in_trash, eu.in_archive, e.group_folder_id FROM email_user eu ' .
            'JOIN email e ON e.id = eu.email_id ' .
            'WHERE eu.email_id = ? AND eu.user_id = ? AND eu.deleted = 0 AND e.deleted = 0'
        );
        $select->execute([$emailId, $userId]);
        $row = $select->fetch(\PDO::FETCH_NUM);

        if (!$row || $row[3]) {
            return null;
        }

        [$folderId, $inTrash, $inArchive] = $row;

        return match (true) {
            (bool) $inTrash => FolderMap::TRASH,
            (bool) $inArchive => FolderMap::ARCHIVE,
            (bool) $folderId => FolderMap::FOLDER_PREFIX . $folderId,
            default => FolderMap::INBOX,
        };
    }

    /**
     * The same change as EspoCRM's InboxService moveToFolder() / moveToArchive() / moveToTrash() for a personal email.
     */
    private function setPlacement(string $emailId, string $userId, string $placement): void
    {
        $values = match (true) {
            $placement === FolderMap::TRASH => ['inTrash' => true],
            $placement === FolderMap::ARCHIVE => ['folderId' => null, 'inArchive' => true, 'inTrash' => false],
            str_starts_with($placement, FolderMap::FOLDER_PREFIX) => [
                'folderId' => substr($placement, strlen(FolderMap::FOLDER_PREFIX)),
                'inArchive' => false,
                'inTrash' => false,
            ],
            default => ['folderId' => null, 'inArchive' => false, 'inTrash' => false],
        };

        $update = $this->entityManager->getQueryBuilder()
            ->update()
            ->in(Email::RELATIONSHIP_EMAIL_USER)
            ->set($values)
            ->where([
                Attribute::DELETED => false,
                'userId' => $userId,
                'emailId' => $emailId,
            ])
            ->build();

        $this->entityManager->getQueryExecutor()->execute($update);
        $this->changes++;
    }

    private function updateLink(Office365SyncLink $link, ?string $remoteId, mixed $placement): void
    {
        $values = [
            'remoteId' => $remoteId,
            'mailPlacement' => is_string($placement) && $placement !== '' ? $placement : null,
        ];

        try {
            $update = $this->entityManager->getQueryBuilder()
                ->update()
                ->in(Office365SyncLink::ENTITY_TYPE)
                ->set($values + ['lastSyncedAt' => gmdate('Y-m-d H:i:s')])
                ->where([Attribute::ID => $link->getId()])
                ->build();

            $this->entityManager->getQueryExecutor()->execute($update);
        } catch (Throwable $e) {
            $this->log->warning("Office365: could not update mail link {$link->getId()}: " . $e->getMessage());

            return;
        }

        foreach ($values as $name => $value) {
            $link->set($name, $value);
            $link->setFetched($name, $value);
        }
    }
}
