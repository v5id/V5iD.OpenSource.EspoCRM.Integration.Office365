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
use Espo\Core\InjectableFactory;
use Espo\Core\Utils\Config;
use Espo\Core\Utils\Config\ConfigWriter;
use Espo\ORM\EntityManager;

/**
 * Creates the "Microsoft 365 Sync" scheduled job (every 5 minutes) if it does not exist, and re-enables the
 * managed sending accounts that BeforeUninstall switched off (an upgrade runs the previous version's uninstall).
 */
class AfterInstall
{
    private const SMTP_HANDLER = 'Espo\\Modules\\Office365Integration\\Mail\\SmtpHandler';

    public function run(Container $container, mixed $params = null): void
    {
        /** @var EntityManager $entityManager */
        $entityManager = $container->getByClass(EntityManager::class);

        $this->fillActiveIdentity($entityManager, $container);
        $this->migrateMailLinks($entityManager);
        $this->restoreEmailAccounts($entityManager);
        $this->ensureScheduledJob($entityManager);
        $this->writeDefaultConfig($container);
    }

    /**
     * 0.1.11 added `activeMsUserId` (unique; set by a hook on save). Fill it for existing connections, oldest first.
     * If an earlier version let two users connect the same mailbox, the later connection is disconnected, so the
     * mailbox stays connected to one EspoCRM user only.
     */
    private function fillActiveIdentity(EntityManager $entityManager, Container $container): void
    {
        $pdo = $entityManager->getPDO();

        $rows = $pdo->query(
            "SELECT id, ms_user_id FROM office365_account " .
            "WHERE deleted = 0 AND status <> 'Disconnected' AND ms_user_id IS NOT NULL AND ms_user_id <> '' " .
            "AND active_ms_user_id IS NULL ORDER BY connected_at, created_at, id"
        )->fetchAll(PDO::FETCH_NUM);

        $set = $pdo->prepare('UPDATE office365_account SET active_ms_user_id = ? WHERE id = ?');
        $disconnect = $pdo->prepare(
            "UPDATE office365_account SET status = 'Disconnected', last_error = ? WHERE id = ?"
        );

        foreach ($rows as [$id, $msUserId]) {
            try {
                $set->execute([$msUserId, $id]);
            } catch (PDOException $e) {
                if (!Espo\Modules\Office365Integration\Util\DuplicateKey::is($e)) {
                    throw $e;
                }

                $disconnect->execute([
                    'This Microsoft 365 mailbox is connected to another EspoCRM user. Connect your own mailbox.',
                    $id,
                ]);

                $container->getByClass(Espo\Core\Utils\Log::class)->warning(
                    "Office365: disconnected account $id: its mailbox is already connected to another user."
                );
            }
        }
    }

    /**
     * 1.1.0 marked emails it had trashed with `mailTrashed`; the sync now records where it put an email
     * in `mailPlacement`. The old column is left in place (EspoCRM's rebuild does not drop columns) and is unused.
     */
    private function migrateMailLinks(EntityManager $entityManager): void
    {
        try {
            $entityManager->getPDO()->exec(
                "UPDATE office365_sync_link SET mail_placement = 'trash' " .
                "WHERE mail_trashed = 1 AND mail_placement IS NULL AND resource = 'mail'"
            );
        } catch (PDOException) {
            // No mail_trashed column: nothing to migrate.
        }
    }

    /**
     * Settings defaults, so the administration page shows the effective values.
     */
    private function writeDefaultConfig(Container $container): void
    {
        /** @var Config $config */
        $config = $container->getByClass(Config::class);

        /** @var InjectableFactory $factory */
        $factory = $container->getByClass(InjectableFactory::class);

        $writer = $factory->create(ConfigWriter::class);

        $defaults = [
            'office365AllowedFeatures' => ['Mail', 'Calendar', 'Contacts'],
            'office365CalendarEntityTypes' => ['Meeting', 'Call'],
            'office365CalendarPastDays' => 30,
            'office365CalendarFutureDays' => 365,
            'office365MailFolders' => ['inbox', 'sentitems'],
            'office365MailInitialDays' => 7,
            'office365MaxMessagesPerRun' => 200,
            // 1.1.0 named this setting office365MailSyncDeletions.
            'office365MailMirrorFolders' => $config->get('office365MailSyncDeletions') ?? true,
            'office365MailSyncReadState' => true,
            'office365ContactFolderName' => 'EspoCRM',
            'office365SsoTenantRestriction' => true,
            // EspoCRM core: how many email folders a user's folder list shows (default 100). Mirrored Outlook Inbox
            // subfolders count against it (up to 200, see MailFolders). Only set when the administrator has not.
            'emailFolderMaxCount' => 250,
        ];

        $changed = false;

        foreach ($defaults as $name => $value) {
            if (!$config->has($name)) {
                $writer->set($name, $value);
                $changed = true;
            }
        }

        if ($changed) {
            $writer->save();
        }
    }

    private function restoreEmailAccounts(EntityManager $entityManager): void
    {
        $accounts = $entityManager
            ->getRDBRepository('Office365Account')
            ->where([
                'status' => 'Connected',
                'syncMail' => true,
                'emailAccountId!=' => null,
            ])
            ->find();

        foreach ($accounts as $account) {
            $emailAccount = $entityManager->getEntityById('EmailAccount', $account->get('emailAccountId'));

            if (!$emailAccount) {
                continue;
            }

            $emailAccount->set([
                'status' => 'Active',
                'useSmtp' => true,
                'smtpHandler' => self::SMTP_HANDLER,
            ]);

            $entityManager->saveEntity($emailAccount);
        }
    }

    private function ensureScheduledJob(EntityManager $entityManager): void
    {
        $existing = $entityManager
            ->getRDBRepository('ScheduledJob')
            ->where(['job' => 'Office365Sync'])
            ->findOne();

        if ($existing) {
            return;
        }

        $job = $entityManager->getNewEntity('ScheduledJob');

        $job->set([
            'name' => 'Microsoft 365 Sync',
            'job' => 'Office365Sync',
            'status' => 'Active',
            'scheduling' => '*/5 * * * *',
        ]);

        $entityManager->saveEntity($job);
    }
}
