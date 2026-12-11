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
use Espo\ORM\EntityManager;

/**
 * Removes the scheduled job and switches off the managed email accounts, whose SMTP handler class is about to be
 * removed. OAuth tokens, providers and sync records are left in place (an administrator can delete them), so a
 * reinstall resumes where it stopped.
 */
class BeforeUninstall
{
    private const SMTP_HANDLER = 'Espo\\Modules\\Office365Integration\\Mail\\SmtpHandler';

    public function run(Container $container, mixed $params = null): void
    {
        /** @var EntityManager $entityManager */
        $entityManager = $container->getByClass(EntityManager::class);

        $jobs = $entityManager
            ->getRDBRepository('ScheduledJob')
            ->where(['job' => 'Office365Sync'])
            ->find();

        foreach ($jobs as $job) {
            $entityManager->removeEntity($job);
        }

        $accounts = $entityManager
            ->getRDBRepository('EmailAccount')
            ->where(['smtpHandler' => self::SMTP_HANDLER])
            ->find();

        foreach ($accounts as $account) {
            $account->set([
                'status' => 'Inactive',
                'useSmtp' => false,
                'smtpHandler' => null,
            ]);

            $entityManager->saveEntity($account);
        }
    }
}
