<?php
/*
 * V5iD Office 365 Integration for EspoCRM
 * Copyright (C) 2026 V5iD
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
use Espo\Modules\Office365Integration\Sync\LinkRepository;
use Espo\ORM\EntityManager;
use Espo\ORM\Name\Attribute;
use Throwable;

/**
 * Carries deletions in Outlook over to EspoCRM.
 *
 * An email deleted in Outlook is moved to the user's Trash in EspoCRM, exactly as the user's own "Move to Trash"
 * would: only that user's view changes (email_user.inTrash). The Email record stays, with its links to accounts,
 * contacts and cases and its visibility for other users, and the user can retrieve it from Trash. Group-folder emails
 * are shared and are never touched.
 *
 * Signals, both checked against the mailbox before acting (see decide()):
 * - a message appears in Deleted Items: its email is trashed. This needs nothing recorded earlier, so it also covers
 *   mail deleted before this version;
 * - a message tracked by a mail link is reported `@removed` from Inbox or Sent Items: it was deleted (moved to
 *   Deleted Items, or Shift+Delete) or moved to another folder. Only a deletion trashes; after a move the link follows
 *   the copy.
 * A message moved back out of Deleted Items is imported again as already known: the email comes back out of Trash,
 * but only if the sync put it there (the link's `mailTrashed`), so a trash done in EspoCRM is never undone.
 */
class MailRemovals
{
    public const DECISION_KEEP = 'keep';
    public const DECISION_TRASH = 'trash';
    public const DECISION_UNKNOWN = 'unknown';

    /** @var array<string, string> Account ID => ID of its Deleted Items folder. */
    private array $deletedFolderIds = [];

    public function __construct(
        private EntityManager $entityManager,
        private LinkRepository $linkRepository,
        private MailImporter $importer,
        private Log $log,
    ) {}

    /**
     * Whether an email is deleted in the mailbox, given every copy of its Message-ID found there.
     *
     * - A copy in any folder other than Deleted Items: the message is still kept (moved, or a second copy): keep.
     * - Only copies in Deleted Items, or none at all: deleted.
     *   No copy at all means permanently deleted, when the caller knows the message was in the mailbox (a tracked
     *   link, or a message just seen in Deleted Items).
     *
     * @param array<int, mixed> $copies Graph messages with id and parentFolderId.
     * @return array{string, ?string} [DECISION_*, ID of a surviving copy outside Deleted Items]
     */
    public static function decide(array $copies, string $deletedFolderId): array
    {
        foreach ($copies as $copy) {
            if (!is_array($copy) || empty($copy['id'])) {
                continue;
            }

            if (($copy['parentFolderId'] ?? null) !== $deletedFolderId) {
                return [self::DECISION_KEEP, (string) $copy['id']];
            }
        }

        return [self::DECISION_TRASH, null];
    }

    /**
     * An OData string literal for a $filter: single quotes are doubled.
     */
    public static function odataString(string $value): string
    {
        return "'" . str_replace("'", "''", $value) . "'";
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
     * A message from Inbox / Sent Items is in EspoCRM as the given email: remember which Graph item it is. If the sync
     * had trashed the email (the message was deleted and is now back), retrieve it from Trash.
     */
    public function recordCopy(Office365Account $account, string $emailId, string $remoteId): void
    {
        $link = $this->linkRepository->findForTarget($account->getId(), Email::ENTITY_TYPE, $emailId)
            ?? $this->linkRepository->create(
                $account->getId(),
                Office365SyncLink::RESOURCE_MAIL,
                Email::ENTITY_TYPE,
                $emailId,
                Office365SyncLink::ORIGIN_OFFICE365
            );

        if ($link->isMailTrashed()) {
            $this->setInTrash($emailId, $account->getUserId(), false);
        }

        $this->updateLink($link, $remoteId, false);
    }

    /**
     * A message reported in the Deleted Items delta (added, or changed while there).
     *
     * @param array<string, mixed> $item
     * @return bool Whether an email was trashed.
     * @throws AuthException
     * @throws GraphException
     */
    public function onDeletedItem(Office365Account $account, GraphClient $client, array $item): bool
    {
        $remoteId = (string) ($item['id'] ?? '');
        $messageId = self::normalizeMessageId((string) ($item['internetMessageId'] ?? ''));

        if ($remoteId === '' || $messageId === '') {
            return false;
        }

        $emailId = $this->importer->findIdByMessageId($messageId);

        if (!$emailId) {
            return false;
        }

        $link = $this->linkRepository->findForTarget($account->getId(), Email::ENTITY_TYPE, $emailId);

        // Already handled for this copy. Graph reports a message again when it changes (e.g. read), and a user who
        // took the email out of Trash in EspoCRM must not see it go back.
        if ($link && $link->isMailTrashed() && $link->getRemoteId() === $remoteId) {
            return false;
        }

        // Only emails this user has in their mailbox in EspoCRM.
        if (!$this->isInUserMailbox($emailId, $account->getUserId())) {
            return false;
        }

        [$decision, $surviving] = $this->decideRemotely($account, $client, $messageId);

        if ($decision === self::DECISION_KEEP) {
            // Another copy is still in a mail folder (e.g. a duplicate was deleted): track that copy.
            if ($link && $surviving) {
                $this->updateLink($link, $surviving, false);
            }

            return false;
        }

        if ($decision !== self::DECISION_TRASH) {
            return false;
        }

        return $this->trash($account, $emailId, $link, $remoteId);
    }

    /**
     * A message tracked by a mail link was reported `@removed` from Inbox or Sent Items.
     *
     * @return bool Whether an email was trashed.
     * @throws AuthException
     * @throws GraphException
     */
    public function onRemoved(Office365Account $account, GraphClient $client, string $remoteId): bool
    {
        if ($remoteId === '') {
            return false;
        }

        $link = $this->linkRepository->findByRemoteId($account->getId(), Office365SyncLink::RESOURCE_MAIL, $remoteId);

        if (!$link || $link->isMailTrashed()) {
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
            // Without a Message-ID a move cannot be told from a deletion: keep the email.
            return false;
        }

        [$decision, $surviving] = $this->decideRemotely($account, $client, $messageId);

        if ($decision === self::DECISION_KEEP) {
            // Moved to another folder (e.g. Archive): the email stays where it is in EspoCRM.
            if ($surviving) {
                $this->updateLink($link, $surviving, false);
            }

            return false;
        }

        if ($decision !== self::DECISION_TRASH || !$this->isInUserMailbox($email->getId(), $account->getUserId())) {
            return false;
        }

        return $this->trash($account, $email->getId(), $link, null);
    }

    /**
     * @return array{string, ?string}
     * @throws AuthException
     * @throws GraphException
     */
    private function decideRemotely(Office365Account $account, GraphClient $client, string $messageId): array
    {
        try {
            $deletedFolderId = $this->getDeletedFolderId($account, $client);

            $page = $client->get('/me/messages', [
                '$filter' => 'internetMessageId eq ' . self::odataString($messageId),
                '$select' => 'id,parentFolderId',
                '$top' => '25',
            ]);
        } catch (GraphException $e) {
            // A Message-ID that Graph will not accept in a filter: leave the email alone rather than block the folder.
            if ($e->getStatus() === 400) {
                $this->log->info(
                    "Office365: cannot look up message $messageId for account {$account->getId()}: " . $e->getMessage()
                );

                return [self::DECISION_UNKNOWN, null];
            }

            throw $e;
        }

        $copies = $page['value'] ?? [];

        return self::decide(is_array($copies) ? $copies : [], $deletedFolderId);
    }

    /**
     * @throws AuthException
     * @throws GraphException
     */
    private function getDeletedFolderId(Office365Account $account, GraphClient $client): string
    {
        if (!isset($this->deletedFolderIds[$account->getId()])) {
            $folder = $client->get('/me/mailFolders/deleteditems', ['$select' => 'id']);
            $id = (string) ($folder['id'] ?? '');

            if ($id === '') {
                throw new GraphException('The Deleted Items folder has no ID.');
            }

            $this->deletedFolderIds[$account->getId()] = $id;
        }

        return $this->deletedFolderIds[$account->getId()];
    }

    private function trash(Office365Account $account, string $emailId, ?Office365SyncLink $link, ?string $remoteId): bool
    {
        $this->setInTrash($emailId, $account->getUserId(), true);

        $link ??= $this->linkRepository->create(
            $account->getId(),
            Office365SyncLink::RESOURCE_MAIL,
            Email::ENTITY_TYPE,
            $emailId,
            Office365SyncLink::ORIGIN_OFFICE365
        );

        $this->updateLink($link, $remoteId, true);

        return true;
    }

    /**
     * Whether the email is in the user's own mailbox in EspoCRM (not a group folder email) and not in their Trash.
     */
    private function isInUserMailbox(string $emailId, string $userId): bool
    {
        /** @var ?Email $email */
        $email = $this->entityManager->getEntityById(Email::ENTITY_TYPE, $emailId);

        if (!$email || $email->get('groupFolderId')) {
            return false;
        }

        $select = $this->entityManager->getPDO()->prepare(
            'SELECT in_trash FROM email_user WHERE email_id = ? AND user_id = ? AND deleted = 0'
        );
        $select->execute([$emailId, $userId]);
        $inTrash = $select->fetchColumn();

        return $inTrash !== false && !$inTrash;
    }

    /**
     * The same change as EspoCRM's InboxService::moveToTrash() / retrieveFromTrash() for a personal email.
     */
    private function setInTrash(string $emailId, string $userId, bool $inTrash): void
    {
        $update = $this->entityManager->getQueryBuilder()
            ->update()
            ->in(Email::RELATIONSHIP_EMAIL_USER)
            ->set(['inTrash' => $inTrash])
            ->where([
                Attribute::DELETED => false,
                'userId' => $userId,
                'emailId' => $emailId,
            ])
            ->build();

        $this->entityManager->getQueryExecutor()->execute($update);
    }

    private function updateLink(Office365SyncLink $link, ?string $remoteId, bool $trashed): void
    {
        $values = [
            'remoteId' => $remoteId ?? $link->getRemoteId(),
            'mailTrashed' => $trashed,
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
