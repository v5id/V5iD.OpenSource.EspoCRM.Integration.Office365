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
use Espo\Entities\EmailFolder;
use Espo\Modules\Office365Integration\Entities\Office365Account;
use Espo\Modules\Office365Integration\Graph\AuthException;
use Espo\Modules\Office365Integration\Graph\GraphClient;
use Espo\Modules\Office365Integration\Graph\GraphException;
use Espo\ORM\EntityManager;

/**
 * Finds the user's Outlook folders and mirrors the Inbox subfolders as EspoCRM email folders of the user.
 *
 * Kept in the account's sync state under `mail.folders`:
 * - `wellKnown`: Graph IDs of inbox, sentitems, drafts, outbox, deleteditems, junkemail (they never change);
 * - `sub`: Graph ID of each Inbox subfolder => ['espo' => EmailFolder ID, 'name' => name in EspoCRM, 'sig' => item counts
 *   now, 'polledSig' / 'polledAt' => counts and time of the last complete poll]. A subfolder is polled only when its
 *   counts changed, its round is unfinished, or every FULL_POLL_SECONDS (isDue()).
 * EspoCRM folders are flat, so a nested folder is named by its path under the Inbox ("Clients / Acme"). A folder
 * renamed in Outlook is renamed in EspoCRM. A folder removed in Outlook loses its cursor; its EspoCRM folder is removed
 * once it holds no email (its messages moved in Outlook, and the sync moves them in EspoCRM).
 */
class MailFolders
{
    public const STATE_KEY = 'mail.folders';

    private const WELL_KNOWN = ['inbox', 'sentitems', 'drafts', 'outbox', 'deleteditems', 'junkemail'];

    /** EspoCRM lists at most `emailFolderMaxCount` folders per user (set to 250 on install, see AfterInstall). */
    private const MAX_FOLDERS = 200;

    /** An unchanged subfolder is still polled this often (a move in and a move out leave its counts unchanged). */
    private const FULL_POLL_SECONDS = 1800;
    private const MAX_DEPTH = 5;
    private const NAME_MAX_LENGTH = 64;

    /** EspoCRM folders created, renamed or removed since takeChanges() was last called. */
    private int $changes = 0;

    public function __construct(
        private EntityManager $entityManager,
        private Log $log,
    ) {}

    public function takeChanges(): int
    {
        [$count, $this->changes] = [$this->changes, 0];

        return $count;
    }

    /**
     * @throws AuthException
     * @throws GraphException
     */
    public function refresh(Office365Account $account, GraphClient $client, bool $mirrorSubfolders): FolderMap
    {
        $state = $account->getSyncState(self::STATE_KEY);
        $wellKnown = is_array($state['wellKnown'] ?? null) ? $state['wellKnown'] : [];
        $sub = is_array($state['sub'] ?? null) ? $state['sub'] : [];

        foreach (self::WELL_KNOWN as $name) {
            if (empty($wellKnown[$name])) {
                try {
                    $wellKnown[$name] = (string) ($client->get('/me/mailFolders/' . $name, ['$select' => 'id'])['id'] ?? '');
                } catch (GraphException $e) {
                    // A mailbox without e.g. an Outbox: the folder is simply unknown.
                    if (!$e->isNotFound()) {
                        throw $e;
                    }

                    $wellKnown[$name] = '';
                }
            }
        }

        if ($mirrorSubfolders && !empty($wellKnown['inbox'])) {
            $found = null;

            try {
                $found = $this->listSubfolders($client, $wellKnown['inbox']);
            } catch (GraphException $e) {
                if ($e->isFatalForRun()) {
                    throw $e;
                }

                // Keep the last known folders; try again next run.
                $this->log->warning(
                    "Office365: could not list the Inbox folders of account {$account->getId()}: " . $e->getMessage()
                );
            }

            if ($found !== null) {
                $sub = $this->apply($account, $sub, $found);
            }
        }

        $account->setSyncState(self::STATE_KEY, ['wellKnown' => $wellKnown, 'sub' => $sub]);
        $this->entityManager->saveEntity($account);

        $map = [];
        $gone = [];

        foreach ($sub as $graphId => $item) {
            if (empty($item['espo'])) {
                continue;
            }

            if (empty($item['gone'])) {
                $map[(string) $graphId] = (string) $item['espo'];
            } else {
                $gone[] = (string) $item['espo'];
            }
        }

        return new FolderMap(array_filter($wellKnown), $mirrorSubfolders ? $map : [], $gone);
    }

    /**
     * Whether an Inbox subfolder's messages need to be read this run.
     */
    public function isDue(Office365Account $account, string $graphFolderId): bool
    {
        $item = $account->getSyncState(self::STATE_KEY)['sub'][$graphFolderId] ?? null;
        $cursor = $account->getSyncState(self::cursorKey($graphFolderId));

        return self::due(is_array($item) ? $item : [], $cursor, time());
    }

    /**
     * @param array<string, mixed> $item The folder's entry in `sub`.
     * @param array<string, mixed> $cursor The folder's delta state.
     */
    public static function due(array $item, array $cursor, int $now): bool
    {
        if (empty($cursor['deltaLink']) || !empty($cursor['nextLink'])) {
            // Never read, or a round in progress.
            return true;
        }

        if (($item['sig'] ?? null) === null || ($item['polledSig'] ?? null) !== $item['sig']) {
            return true;
        }

        return $now - (int) ($item['polledAt'] ?? 0) >= self::FULL_POLL_SECONDS;
    }

    /**
     * A subfolder's round completed: remember the counts it was read at.
     */
    public function markPolled(Office365Account $account, string $graphFolderId): void
    {
        $state = $account->getSyncState(self::STATE_KEY);

        if (!isset($state['sub'][$graphFolderId])) {
            return;
        }

        $state['sub'][$graphFolderId]['polledSig'] = $state['sub'][$graphFolderId]['sig'] ?? null;
        $state['sub'][$graphFolderId]['polledAt'] = time();

        $account->setSyncState(self::STATE_KEY, $state);
    }

    /**
     * The sync state key of an Inbox subfolder's delta cursor.
     */
    public static function cursorKey(string $graphFolderId): string
    {
        return 'mail.folder.' . $graphFolderId;
    }

    /**
     * An EspoCRM folder name for a path of Outlook folder names.
     *
     * @param string[] $path
     */
    public static function folderName(array $path): string
    {
        $parts = array_map(fn ($p) => trim((string) preg_replace('/[<>=]+/u', '', (string) $p)), $path);
        $name = implode(' / ', array_filter($parts, fn ($p) => $p !== ''));

        $name = trim(mb_substr($name, 0, self::NAME_MAX_LENGTH));

        return $name !== '' ? $name : 'Outlook folder';
    }

    /**
     * @return array<string, array{name: string, sig: string}> Graph folder ID => EspoCRM folder name and item counts,
     *   in Outlook's order, parents first.
     * @throws AuthException
     * @throws GraphException
     */
    private function listSubfolders(GraphClient $client, string $inboxId): array
    {
        $result = [];
        $queue = [[$inboxId, []]];

        while ($queue && count($result) < self::MAX_FOLDERS) {
            [$parentId, $path] = array_shift($queue);

            $url = '/me/mailFolders/' . rawurlencode($parentId) . '/childFolders';
            $query = ['$select' => 'id,displayName,childFolderCount,totalItemCount,unreadItemCount', '$top' => '100'];

            while ($url && count($result) < self::MAX_FOLDERS) {
                $page = $client->get($url, $query);
                $query = [];

                foreach ($page['value'] ?? [] as $folder) {
                    if (!is_array($folder) || empty($folder['id']) || count($result) >= self::MAX_FOLDERS) {
                        continue;
                    }

                    $folderPath = [...$path, (string) ($folder['displayName'] ?? '')];
                    $result[(string) $folder['id']] = [
                        'name' => self::folderName($folderPath),
                        'sig' => ($folder['totalItemCount'] ?? '?') . '/' . ($folder['unreadItemCount'] ?? '?'),
                    ];

                    if (($folder['childFolderCount'] ?? 0) > 0 && count($folderPath) < self::MAX_DEPTH) {
                        $queue[] = [(string) $folder['id'], $folderPath];
                    }
                }

                $url = $page['@odata.nextLink'] ?? null;
            }
        }

        return $result;
    }

    /**
     * @param array<string, array<string, mixed>> $sub Current state.
     * @param array<string, array{name: string, sig: string}> $found
     * @return array<string, array<string, mixed>>
     */
    private function apply(Office365Account $account, array $sub, array $found): array
    {
        $userId = $account->getUserId();
        $result = [];

        foreach ($found as $graphId => ['name' => $name, 'sig' => $sig]) {
            $folder = null;
            $espoId = $sub[$graphId]['espo'] ?? null;

            if ($espoId) {
                $folder = $this->entityManager->getRDBRepositoryByClass(EmailFolder::class)
                    ->where(['id' => $espoId, 'assignedUserId' => $userId])
                    ->findOne();
            }

            // After a reconnect the mapping is gone: reuse the user's folder of the same name.
            $folder ??= $this->entityManager->getRDBRepositoryByClass(EmailFolder::class)
                ->where(['assignedUserId' => $userId, 'name' => $name])
                ->findOne();

            if (!$folder) {
                $folder = $this->entityManager->getRDBRepositoryByClass(EmailFolder::class)->getNew();
                $folder->set(['name' => $name, 'assignedUserId' => $userId]);
                $this->entityManager->saveEntity($folder);
                $this->changes++;
            } else if ($folder->get('name') !== $name && ($sub[$graphId]['name'] ?? null) !== $name) {
                // Renamed in Outlook.
                $folder->set('name', $name);
                $this->entityManager->saveEntity($folder);
                $this->changes++;
            }

            $result[$graphId] = array_filter([
                'espo' => $folder->getId(),
                'name' => $name,
                'sig' => $sig,
                'polledSig' => $sub[$graphId]['polledSig'] ?? null,
                'polledAt' => $sub[$graphId]['polledAt'] ?? null,
            ], fn ($v) => $v !== null);
        }

        // Folders no longer in Outlook (deleted, or moved out of the Inbox).
        foreach ($sub as $graphId => $item) {
            if (isset($result[$graphId])) {
                continue;
            }

            $account->setSyncState(self::cursorKey((string) $graphId), null);
            $espoId = (string) ($item['espo'] ?? '');

            if ($espoId === '' || $this->removeIfEmpty($espoId, $userId)) {
                continue;
            }

            // Still holds email: kept until the sync has moved it out.
            $result[$graphId] = ['espo' => $espoId, 'name' => $item['name'] ?? null, 'gone' => true];
        }

        return $result;
    }

    private function removeIfEmpty(string $espoId, string $userId): bool
    {
        $select = $this->entityManager->getPDO()->prepare(
            'SELECT 1 FROM email_user WHERE folder_id = ? AND user_id = ? AND deleted = 0 LIMIT 1'
        );
        $select->execute([$espoId, $userId]);

        if ($select->fetchColumn()) {
            return false;
        }

        $folder = $this->entityManager->getRDBRepositoryByClass(EmailFolder::class)
            ->where(['id' => $espoId, 'assignedUserId' => $userId])
            ->findOne();

        if ($folder) {
            $this->entityManager->removeEntity($folder);
            $this->changes++;
        }

        return true;
    }
}
