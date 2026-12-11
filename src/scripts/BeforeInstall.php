<?php
/*
 * V5iD Office 365 Integration for EspoCRM
 * Copyright (C) 2026 V5iD, Inc.
 *
 * This program is free software: you can redistribute it and/or modify it under the terms of the
 * GNU Affero General Public License as published by the Free Software Foundation, either version 3
 * of the License, or (at your option) any later version. See the LICENSE file for details.
 */

use Espo\Core\Container;
use Espo\Core\Utils\Log;
use Espo\ORM\EntityManager;

/**
 * Runs before the files are copied and the database is rebuilt. From 0.1.6 a sync link is unique per account and
 * record (unique index). Duplicates left by earlier versions would make that index fail, so they are removed first:
 * per account and record the link that knows its remote item (then the oldest) is kept.
 */
class BeforeInstall
{
    public function run(Container $container, mixed $params = null): void
    {
        /** @var EntityManager $entityManager */
        $entityManager = $container->getByClass(EntityManager::class);
        $pdo = $entityManager->getPDO();

        try {
            $pdo->query('SELECT 1 FROM office365_sync_link WHERE 1 = 0');
        } catch (Throwable) {
            return; // First installation: no table yet.
        }

        // Links are removed for good when no longer needed; soft-deleted rows would only block the index.
        $pdo->exec('DELETE FROM office365_sync_link WHERE deleted = 1');

        $groups = $pdo->query(
            'SELECT office365_account_id, target_type, target_id FROM office365_sync_link ' .
            'GROUP BY office365_account_id, target_type, target_id HAVING COUNT(*) > 1'
        )->fetchAll(PDO::FETCH_NUM);

        if (!$groups) {
            return;
        }

        $select = $pdo->prepare(
            'SELECT id FROM office365_sync_link ' .
            'WHERE office365_account_id = ? AND target_type = ? AND target_id = ? ' .
            'ORDER BY CASE WHEN remote_id IS NULL THEN 1 ELSE 0 END, created_at, id'
        );

        $delete = $pdo->prepare('DELETE FROM office365_sync_link WHERE id = ?');
        $removed = 0;

        foreach ($groups as $group) {
            $select->execute($group);
            $ids = $select->fetchAll(PDO::FETCH_COLUMN);

            foreach (array_slice($ids, 1) as $id) {
                $delete->execute([$id]);
                $removed++;
            }
        }

        $container->getByClass(Log::class)->warning(
            "Office365: removed $removed duplicate sync link(s) before adding the unique index."
        );
    }
}
