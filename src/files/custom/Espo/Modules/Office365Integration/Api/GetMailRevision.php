<?php
/*
 * V5iD Office 365 Integration for EspoCRM
 * Copyright (C) 2026 V5iD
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
use Espo\Entities\User;
use Espo\ORM\EntityManager;

/**
 * GET Office365/mailRevision – for the Email list page to refresh itself when the mail sync changed something.
 *
 * - revision: increases whenever a sync run changed the current user's mailbox in EspoCRM (mail imported, moved,
 *   trashed, archived, marked read or unread, folders created, renamed or removed); null without a connection;
 * - folders: a signature of the user's email folders (IDs and names), so the folder panel is rebuilt only when they
 *   changed.
 *
 * Polled every few seconds by the page, so it never fails for a user without Microsoft 365 (an error would be shown on
 * every poll) and costs two indexed queries.
 */
class GetMailRevision implements Action
{
    public function __construct(
        private User $user,
        private EntityManager $entityManager,
    ) {}

    public function process(Request $request): Response
    {
        $pdo = $this->entityManager->getPDO();

        $select = $pdo->prepare(
            "SELECT mail_revision FROM office365_account " .
            "WHERE user_id = ? AND deleted = 0 AND status <> 'Disconnected' LIMIT 1"
        );
        $select->execute([$this->user->getId()]);
        $revision = $select->fetchColumn();

        $folders = $pdo->prepare(
            'SELECT id, name FROM email_folder WHERE assigned_user_id = ? AND deleted = 0 ORDER BY id'
        );
        $folders->execute([$this->user->getId()]);

        $signature = '';

        foreach ($folders->fetchAll(\PDO::FETCH_NUM) as [$id, $name]) {
            $signature .= $id . "\x1f" . $name . "\x1e";
        }

        return ResponseComposer::json([
            'revision' => $revision === false ? null : (int) $revision,
            'folders' => sha1($signature),
        ]);
    }
}
