<?php
/*
 * V5iD Office 365 Integration for EspoCRM
 * Copyright (C) 2026 V5iD, Inc.
 *
 * This program is free software: you can redistribute it and/or modify it under the terms of the
 * GNU Affero General Public License as published by the Free Software Foundation, either version 3
 * of the License, or (at your option) any later version. See the LICENSE file for details.
 */

namespace Espo\Modules\Office365Integration\Api;

use Espo\Core\Api\Action;
use Espo\Core\Api\Request;
use Espo\Core\Api\Response;
use Espo\Core\Api\ResponseComposer;
use Espo\Core\Utils\Log;
use Espo\Entities\User;
use Espo\Modules\Office365Integration\Sync\SyncService;
use Espo\ORM\EntityManager;
use Throwable;

/**
 * GET Office365/mailRevision[?check=1] – polled by an open Email page so it shows Outlook's changes within seconds.
 *
 * With check=1 the user's mailbox is checked for changes in Outlook (two small Graph requests) and, if there are any,
 * the mail sync runs now for at most CHECK_SECONDS (SyncService::quickMailSync()). At most one check per account runs
 * every CHECK_INTERVAL seconds, however many pages are open.
 *
 * Returns:
 * - revision: increases whenever a sync run changed the user's mailbox in EspoCRM; null without a connection;
 * - changedAgo: seconds since it last increased, by the server's clock (null if never), so a page that just loaded can
 *   tell whether the change may have come after its list was read;
 * - folders: a signature of the user's email folders (IDs and names), to rebuild the folder panel when they change;
 * - check: what the check did (unchanged, synced, locked, off, error), or throttled / null.
 *
 * Never fails for a user without Microsoft 365 or when the check fails: an error would be shown on every poll.
 */
class GetMailRevision implements Action
{
    private const CHECK_INTERVAL = 15;
    private const CHECK_SECONDS = 10;

    public function __construct(
        private User $user,
        private EntityManager $entityManager,
        private SyncService $syncService,
        private Log $log,
    ) {}

    public function process(Request $request): Response
    {
        $pdo = $this->entityManager->getPDO();
        $check = null;

        $accountId = $this->findAccountId();

        if ($accountId && $request->getQueryParam('check')) {
            try {
                $check = $this->claimCheck($accountId) ?
                    $this->syncService->quickMailSync($accountId, self::CHECK_SECONDS) :
                    'throttled';
            } catch (Throwable $e) {
                $this->log->info("Office365: mail check failed: " . $e->getMessage());
                $check = SyncService::QUICK_ERROR;
            }
        }

        $revision = null;
        $changedAgo = null;

        if ($accountId) {
            $select = $pdo->prepare('SELECT mail_revision, mail_changed_at FROM office365_account WHERE id = ?');
            $select->execute([$accountId]);
            [$revision, $changedAt] = $select->fetch(\PDO::FETCH_NUM) ?: [0, null];
            $revision = (int) $revision;

            if ($changedAt && ($time = strtotime($changedAt . ' UTC')) !== false) {
                $changedAgo = max(0, time() - $time);
            }
        }

        $folders = $pdo->prepare(
            'SELECT id, name FROM email_folder WHERE assigned_user_id = ? AND deleted = 0 ORDER BY id'
        );
        $folders->execute([$this->user->getId()]);

        $signature = '';

        foreach ($folders->fetchAll(\PDO::FETCH_NUM) as [$id, $name]) {
            $signature .= $id . "\x1f" . $name . "\x1e";
        }

        return ResponseComposer::json([
            'revision' => $revision,
            'changedAgo' => $changedAgo,
            'folders' => sha1($signature),
            'check' => $check,
        ]);
    }

    private function findAccountId(): ?string
    {
        $select = $this->entityManager->getPDO()->prepare(
            "SELECT id FROM office365_account " .
            "WHERE user_id = ? AND deleted = 0 AND status = 'Connected' LIMIT 1"
        );
        $select->execute([$this->user->getId()]);
        $id = $select->fetchColumn();

        return $id === false ? null : (string) $id;
    }

    /**
     * Take this account's check slot: one statement, so two pages polling at once cannot both run a check.
     */
    private function claimCheck(string $accountId): bool
    {
        $now = gmdate('Y-m-d H:i:s');
        $threshold = gmdate('Y-m-d H:i:s', time() - self::CHECK_INTERVAL);

        $update = $this->entityManager->getPDO()->prepare(
            'UPDATE office365_account SET mail_checked_at = ? ' .
            'WHERE id = ? AND (mail_checked_at IS NULL OR mail_checked_at <= ?)'
        );
        $update->execute([$now, $accountId, $threshold]);

        return $update->rowCount() === 1;
    }
}
