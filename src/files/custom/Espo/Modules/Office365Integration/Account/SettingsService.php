<?php
/*
 * V5iD Office 365 Integration for EspoCRM
 * Copyright (C) 2026 V5iD, Inc.
 *
 * This program is free software: you can redistribute it and/or modify it under the terms of the
 * GNU Affero General Public License as published by the Free Software Foundation, either version 3
 * of the License, or (at your option) any later version. See the LICENSE file for details.
 */

namespace Espo\Modules\Office365Integration\Account;

use Espo\Core\Exceptions\BadRequest;
use Espo\Core\Exceptions\Forbidden;
use Espo\Core\Job\Job\Data as JobData;
use Espo\Core\Job\JobSchedulerFactory;
use Espo\Entities\User;
use Espo\Modules\Office365Integration\Calendar\CalendarSync;
use Espo\Modules\Office365Integration\Contacts\ContactSync;
use Espo\Modules\Office365Integration\Entities\Office365Account;
use Espo\Modules\Office365Integration\Jobs\SyncAccount;
use Espo\Modules\Office365Integration\Mail\EmailAccountManager;
use Espo\Modules\Office365Integration\Office365Config;
use Espo\ORM\EntityManager;
use stdClass;

/**
 * The user's own sync preferences.
 */
class SettingsService
{
    public function __construct(
        private EntityManager $entityManager,
        private AccountService $accountService,
        private Office365Config $config,
        private EmailAccountManager $emailAccountManager,
        private CalendarSync $calendarSync,
        private ContactSync $contactSync,
        private JobSchedulerFactory $jobSchedulerFactory,
    ) {}

    /**
     * @throws BadRequest
     * @throws Forbidden
     */
    public function update(User $user, stdClass $data): Office365Account
    {
        $account = $this->accountService->getOrCreateForUser($user);

        $flags = [
            'syncMail' => Office365Config::FEATURE_MAIL,
            'syncCalendar' => Office365Config::FEATURE_CALENDAR,
            'syncContacts' => Office365Config::FEATURE_CONTACTS,
        ];

        $before = [
            'syncMail' => $account->syncMail(),
            'syncCalendar' => $account->syncCalendar(),
            'syncContacts' => $account->syncContacts(),
        ];

        foreach ($flags as $attribute => $feature) {
            if (!property_exists($data, $attribute)) {
                continue;
            }

            $value = (bool) $data->$attribute;

            if ($value && !$this->config->isFeatureAllowed($feature)) {
                throw new Forbidden("$feature sync is disabled by the administrator.");
            }

            $account->set($attribute, $value);
        }

        if (property_exists($data, 'mailFetchSince')) {
            $since = $data->mailFetchSince;

            if ($since !== null && $since !== '' && !preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) $since)) {
                throw new BadRequest("Invalid date.");
            }

            $since = $since ?: null;

            if ($since !== $account->getMailFetchSince()) {
                $account->set('mailFetchSince', $since);

                foreach (['inbox', 'sentitems'] as $folder) {
                    $account->setSyncState('mail.' . $folder, null);
                }
            }
        }

        $this->entityManager->saveEntity($account);
        $this->accountService->clearCache();

        $this->applyTransitions($account, $before);

        return $account;
    }

    /**
     * @param array<string, bool> $before
     */
    private function applyTransitions(Office365Account $account, array $before): void
    {
        if ($account->syncMail() && !$before['syncMail']) {
            $this->emailAccountManager->ensure($account);
        } else if (!$account->syncMail() && $before['syncMail']) {
            $this->emailAccountManager->deactivate($account);
        }

        // Switching calendar or contacts off only pauses them: the links are kept, so switching back on resumes
        // without creating duplicates on either side. queueExisting skips records that are already linked.
        if ($account->syncCalendar() && !$before['syncCalendar'] && $account->isConnected()) {
            $this->calendarSync->queueExisting($account);
        }

        if ($account->syncContacts() && !$before['syncContacts'] && $account->isConnected()) {
            $this->contactSync->queueExisting($account);
        }
    }

    /**
     * After connecting, queue what already exists for the enabled features.
     */
    public function onConnected(Office365Account $account): void
    {
        if ($account->syncCalendar()) {
            $this->calendarSync->queueExisting($account);
        }

        if ($account->syncContacts()) {
            $this->contactSync->queueExisting($account);
        }

        $this->scheduleSync($account);
    }

    public function scheduleSync(Office365Account $account): void
    {
        $this->jobSchedulerFactory
            ->create()
            ->setClassName(SyncAccount::class)
            ->setData(
                JobData::create(['accountId' => $account->getId()])
                    ->withTargetId($account->getId())
                    ->withTargetType(Office365Account::ENTITY_TYPE)
            )
            ->schedule();
    }
}
