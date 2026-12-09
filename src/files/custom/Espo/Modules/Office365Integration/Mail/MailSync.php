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

use DateInterval;
use DateTimeImmutable;
use DateTimeZone;
use Espo\Core\Utils\Log;
use Espo\Modules\Office365Integration\Entities\Office365Account;
use Espo\Modules\Office365Integration\Graph\GraphClient;
use Espo\Modules\Office365Integration\Graph\GraphException;
use Espo\Modules\Office365Integration\Office365Config;
use Espo\ORM\EntityManager;
use Throwable;

/**
 * Pulls mail from the user's Inbox / Sent Items into EspoCRM using Graph delta queries.
 *
 * Deletions in Outlook are not propagated: EspoCRM keeps its archived copy.
 */
class MailSync
{
    private const PAGE_SIZE = 50;

    public function __construct(
        private EntityManager $entityManager,
        private MailImporter $importer,
        private Office365Config $config,
        private Log $log,
    ) {}

    /**
     * @return int Number of messages imported.
     */
    public function pull(Office365Account $account, GraphClient $client): int
    {
        $budget = $this->config->getMaxMessagesPerRun();
        $imported = 0;

        foreach ($this->config->getMailFolders() as $folder) {
            if ($budget <= 0) {
                break;
            }

            $count = $this->pullFolder($account, $client, $folder, $budget);

            $imported += $count;
            $budget -= $count;
        }

        return $imported;
    }

    private function pullFolder(Office365Account $account, GraphClient $client, string $folder, int $budget): int
    {
        $key = 'mail.' . $folder;
        $state = $account->getSyncState($key);

        $url = $state['nextLink'] ?? $state['deltaLink'] ?? null;
        $query = [];

        if (!$url) {
            $url = '/me/mailFolders/' . $folder . '/messages/delta';
            $query = [
                '$select' => 'id,internetMessageId,isDraft,receivedDateTime',
                '$filter' => 'receivedDateTime ge ' . $this->getSince($account),
            ];
        }

        $processed = 0;

        while ($processed < $budget) {
            try {
                $page = $client->get($url, $query, ['Prefer' => 'odata.maxpagesize=' . self::PAGE_SIZE]);
            } catch (GraphException $e) {
                if ($e->isSyncStateInvalid()) {
                    $this->log->info("Office365: mail delta reset for account {$account->getId()} ($folder).");

                    $account->setSyncState($key, null);
                    $this->entityManager->saveEntity($account);

                    return $processed;
                }

                throw $e;
            }

            $query = [];

            foreach ($page['value'] ?? [] as $item) {
                if (!is_array($item) || isset($item['@removed']) || !empty($item['isDraft'])) {
                    continue;
                }

                if ($this->processMessage($account, $client, $item)) {
                    $processed++;
                }
            }

            if (!empty($page['@odata.nextLink'])) {
                $url = (string) $page['@odata.nextLink'];
                $account->setSyncState($key, ['nextLink' => $url, 'deltaLink' => $state['deltaLink'] ?? null]);
                $this->entityManager->saveEntity($account);

                continue;
            }

            if (!empty($page['@odata.deltaLink'])) {
                $account->setSyncState($key, ['deltaLink' => (string) $page['@odata.deltaLink']]);
                $this->entityManager->saveEntity($account);
            }

            break;
        }

        return $processed;
    }

    /**
     * @param array<string, mixed> $item
     */
    private function processMessage(Office365Account $account, GraphClient $client, array $item): bool
    {
        $id = (string) ($item['id'] ?? '');

        if ($id === '') {
            return false;
        }

        $internetMessageId = (string) ($item['internetMessageId'] ?? '');

        if ($internetMessageId !== '' && $this->importer->linkExisting($internetMessageId, $account->getUserId())) {
            return false;
        }

        try {
            $mime = $client->getRaw('/me/messages/' . rawurlencode($id) . '/$value');

            $this->importer->import($mime, $account->getUserId());
        } catch (GraphException $e) {
            if ($e->isNotFound()) {
                return false;
            }

            throw $e;
        } catch (Throwable $e) {
            // One malformed message must not block the mailbox.
            $this->log->warning("Office365: could not import message $id: " . $e->getMessage());

            return false;
        }

        return true;
    }

    private function getSince(Office365Account $account): string
    {
        $since = $account->getMailFetchSince();

        if ($since) {
            return $since . 'T00:00:00Z';
        }

        $date = (new DateTimeImmutable('now', new DateTimeZone('UTC')))
            ->sub(new DateInterval('P' . $this->config->getMailInitialDays() . 'D'));

        return $date->format('Y-m-d') . 'T00:00:00Z';
    }
}
