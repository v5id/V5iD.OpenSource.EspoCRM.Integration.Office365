<?php
/*
 * V5iD Office 365 Integration for EspoCRM
 * Copyright (C) 2026 V5iD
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

        $this->restoreEmailAccounts($entityManager);
        $this->ensureScheduledJob($entityManager);
        $this->writeDefaultConfig($container);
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
            'office365ContactFolderName' => 'EspoCRM',
            'office365SsoTenantRestriction' => true,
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
