<?php
/*
 * V5iD Office 365 Integration for EspoCRM
 * Copyright (C) 2026 V5iD, Inc.
 *
 * This program is free software: you can redistribute it and/or modify it under the terms of the
 * GNU Affero General Public License as published by the Free Software Foundation, either version 3
 * of the License, or (at your option) any later version. See the LICENSE file for details.
 */

namespace Espo\Modules\Office365Integration\Sync;

use Espo\Core\Field\DateTime;
use Espo\Core\Utils\Log;
use Espo\Entities\User;
use Espo\Modules\Office365Integration\Account\AccountService;
use Espo\Modules\Office365Integration\Account\UserAccess;
use Espo\Modules\Office365Integration\Calendar\CalendarSync;
use Espo\Modules\Office365Integration\Contacts\ContactSync;
use Espo\Modules\Office365Integration\Entities\Office365Account;
use Espo\Modules\Office365Integration\Entities\Office365SyncLink;
use Espo\Modules\Office365Integration\Graph\AuthException;
use Espo\Modules\Office365Integration\Graph\GraphClientFactory;
use Espo\Modules\Office365Integration\Graph\GraphException;
use Espo\Modules\Office365Integration\Mail\EmailAccountManager;
use Espo\Modules\Office365Integration\Mail\MailSync;
use Espo\Modules\Office365Integration\OAuth\ProviderResolver;
use Espo\Modules\Office365Integration\Office365Config;
use Espo\ORM\EntityManager;
use Throwable;

/**
 * Runs one sync pass for one account. Each feature is isolated: a failing calendar does not stop mail.
 */
class SyncService
{
    public function __construct(
        private EntityManager $entityManager,
        private AccountService $accountService,
        private ProviderResolver $providerResolver,
        private GraphClientFactory $graphClientFactory,
        private MailSync $mailSync,
        private CalendarSync $calendarSync,
        private ContactSync $contactSync,
        private EmailAccountManager $emailAccountManager,
        private Backfill $backfill,
        private Office365Config $config,
        private Log $log,
    ) {}

    /**
     * @return array<string, int|string> Summary for logging.
     */
    public function sync(string $accountId): array
    {
        if (!$this->providerResolver->getActive()) {
            return ['skipped' => 'not configured'];
        }

        $token = $this->accountService->acquireLock($accountId);

        if ($token === null) {
            return ['skipped' => 'locked'];
        }

        $lease = new Lease($this->accountService, $accountId, $token);

        try {
            return $this->syncLocked($accountId, $lease);
        } catch (LeaseLostException $e) {
            // Another run took over after this lease expired; it owns the account now.
            $this->log->warning($e->getMessage());

            return ['skipped' => 'lease lost'];
        } finally {
            $lease->release();
        }
    }

    public const QUICK_UNCHANGED = 'unchanged';
    public const QUICK_SYNCED = 'synced';
    public const QUICK_LOCKED = 'locked';
    public const QUICK_OFF = 'off';
    public const QUICK_ERROR = 'error';

    /**
     * A quick mail-only check for an open Email page (see Api\GetMailRevision): if Outlook reports changes since the
     * last run, the mail sync runs now, for at most $maxSeconds; otherwise it costs two small Graph requests. Calendar
     * and contacts are left to the scheduled run. Never throws: a failure is logged and left to the scheduled run, which
     * also handles a token that needs reconnecting.
     *
     * @return self::QUICK_* constant
     */
    public function quickMailSync(string $accountId, int $maxSeconds): string
    {
        if (!$this->providerResolver->getActive() || !$this->config->isFeatureAllowed(Office365Config::FEATURE_MAIL)) {
            return self::QUICK_OFF;
        }

        $token = $this->accountService->acquireLock($accountId);

        if ($token === null) {
            // The scheduled run (or another tab) is syncing right now.
            return self::QUICK_LOCKED;
        }

        $lease = new Lease($this->accountService, $accountId, $token);

        try {
            $account = $this->accountService->getById($accountId);

            if (!$account || !$account->isConnected() || !$account->syncMail()) {
                return self::QUICK_OFF;
            }

            $user = $this->entityManager->getEntityById('User', $account->getUserId());

            if (!$user instanceof User || !$user->get('isActive') || !UserAccess::canConnect($user)) {
                return self::QUICK_OFF;
            }

            $client = $this->graphClientFactory->create($account);

            if (!$this->mailSync->hasChanges($account, $client)) {
                return self::QUICK_UNCHANGED;
            }

            $this->mailSync->pull($account, $client, $lease, $maxSeconds);

            return self::QUICK_SYNCED;
        } catch (Throwable $e) {
            $this->log->info("Office365: quick mail check for account $accountId failed: " . $e->getMessage());

            return self::QUICK_ERROR;
        } finally {
            $lease->release();
        }
    }

    /**
     * @return array<string, int|string>
     */
    private function syncLocked(string $accountId, Lease $lease): array
    {
        $account = $this->accountService->getById($accountId);

        if (!$account || !$account->isConnected()) {
            return ['skipped' => 'not connected'];
        }

        $user = $this->entityManager->getEntityById('User', $account->getUserId());

        if (!$user || !$user->get('isActive')) {
            return ['skipped' => 'user inactive'];
        }

        if (!$user instanceof User || !UserAccess::canConnect($user)) {
            // E.g. a connection made by a portal user before 0.1.8, or a user since changed to a portal user.
            return ['skipped' => 'not an internal user'];
        }

        $summary = [];
        $errors = [];

        try {
            $client = $this->graphClientFactory->create($account);

            if ($account->syncMail() && $this->config->isFeatureAllowed(Office365Config::FEATURE_MAIL)) {
                $lease->renew(true);

                $this->run('mail', $errors, function () use ($account, $client, $lease, &$summary) {
                    // Self-heal the sending account (e.g. after an extension upgrade switched it off).
                    $this->emailAccountManager->ensure($account);

                    $summary['mailImported'] = $this->mailSync->pull($account, $client, $lease);
                });
            }

            if ($account->syncCalendar() && $this->config->isFeatureAllowed(Office365Config::FEATURE_CALENDAR)) {
                $lease->renew(true);

                $this->run('calendar', $errors, function () use ($account, $client, $lease, &$summary) {
                    // Queue the next batch of a pass over existing records, if one is in progress.
                    $summary['calendarQueued'] = $this->backfill->continue(
                        $account,
                        Office365SyncLink::RESOURCE_CALENDAR
                    );
                    $summary['calendarPushed'] = $this->calendarSync->push($account, $client, $lease);
                    $summary['calendarPulled'] = $this->calendarSync->pull($account, $client, $lease);
                });
            }

            if ($account->syncContacts() && $this->config->isFeatureAllowed(Office365Config::FEATURE_CONTACTS)) {
                $lease->renew(true);

                $this->run('contacts', $errors, function () use ($account, $client, $lease, &$summary) {
                    $folderId = $this->contactSync->ensureFolder($account, $client);
                    $summary['contactsQueued'] = $this->backfill->continue(
                        $account,
                        Office365SyncLink::RESOURCE_CONTACTS
                    );
                    $summary['contactsPushed'] = $this->contactSync->push($account, $client, $folderId, $lease);
                    $summary['contactsPulled'] = $this->contactSync->pull($account, $client, $folderId, $lease);
                });
            }
        } catch (AuthException $e) {
            $this->markAuthFailure($account, $e->getMessage());

            return ['error' => 'auth'];
        }

        $lease->renew(true);
        $this->entityManager->refreshEntity($account);

        $account->set([
            'lastSyncAt' => DateTime::createNow()->toString(),
            'lastError' => $errors ? mb_substr(implode("\n", $errors), 0, 4000) : null,
            'errorCount' => $errors ? ((int) $account->get('errorCount')) + 1 : 0,
        ]);

        $this->entityManager->saveEntity($account);

        return $summary;
    }

    /**
     * @param string[] $errors
     */
    private function run(string $feature, array &$errors, callable $fn): void
    {
        try {
            $fn();
        } catch (AuthException|LeaseLostException $e) {
            throw $e;
        } catch (GraphException $e) {
            if ($e->isAuthError()) {
                throw new AuthException($e->getMessage(), 0, $e);
            }

            $errors[] = ucfirst($feature) . ': ' . $e->getMessage();
            $this->log->warning("Office365: $feature sync failed: " . $e->getMessage());
        } catch (Throwable $e) {
            $errors[] = ucfirst($feature) . ': ' . $e->getMessage();
            $this->log->error("Office365: $feature sync failed: " . $e->getMessage(), ['exception' => $e]);
        }
    }

    private function markAuthFailure(Office365Account $account, string $message): void
    {
        $this->log->warning("Office365: account {$account->getId()} needs to reconnect: $message");

        $this->entityManager->refreshEntity($account);

        $account->set([
            'status' => Office365Account::STATUS_ERROR,
            'lastError' => 'Reconnect required: ' . mb_substr($message, 0, 1000),
            'lastSyncAt' => DateTime::createNow()->toString(),
        ]);

        $this->entityManager->saveEntity($account);
    }
}
