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
use Espo\Modules\Office365Integration\Graph\AuthException;
use Espo\Modules\Office365Integration\Graph\GraphClient;
use Espo\Modules\Office365Integration\Graph\GraphException;
use Espo\Modules\Office365Integration\Office365Config;
use Espo\Modules\Office365Integration\Sync\Lease;
use Espo\Modules\Office365Integration\Sync\LeaseLostException;
use Espo\ORM\EntityManager;
use PDOException;
use Throwable;

/**
 * Pulls mail from the user's Inbox / Sent Items into EspoCRM using Graph delta queries.
 *
 * Per folder the state holds the delta cursor (nextLink / deltaLink), the initial cut-off (`since`) and a watermark
 * (newest received time of a completed page). When Graph invalidates the cursor, a new round starts from the
 * watermark rather than from "today minus N days", so mail received during a long pause is not skipped.
 *
 * Deletions in Outlook are not propagated: EspoCRM keeps its archived copy.
 */
class MailSync
{
    private const PAGE_SIZE = 50;

    /** Re-read this much before the watermark when rebuilding a cursor; duplicates are recognized by Message-ID. */
    private const WATERMARK_OVERLAP_HOURS = 24;

    private const SELECT = 'id,internetMessageId,isDraft,receivedDateTime,sentDateTime,subject,from';

    public function __construct(
        private EntityManager $entityManager,
        private MailImporter $importer,
        private Office365Config $config,
        private Log $log,
    ) {}

    /**
     * @return int Number of messages imported.
     * @throws AuthException
     * @throws LeaseLostException
     */
    public function pull(Office365Account $account, GraphClient $client, ?Lease $lease = null): int
    {
        // The budget limits work (messages examined), not only imports.
        $budget = $this->config->getMaxMessagesPerRun();
        $imported = 0;

        foreach ($this->config->getMailFolders() as $folder) {
            if ($budget <= 0) {
                break;
            }

            [$work, $count] = $this->pullFolder($account, $client, $folder, $budget, $lease);

            $budget -= $work;
            $imported += $count;
        }

        return $imported;
    }

    /**
     * @return array{int, int} [messages examined, messages imported]
     */
    private function pullFolder(
        Office365Account $account,
        GraphClient $client,
        string $folder,
        int $budget,
        ?Lease $lease,
    ): array {
        $key = 'mail.' . $folder;
        $state = $account->getSyncState($key);

        $url = $state['nextLink'] ?? $state['deltaLink'] ?? null;
        $query = [];

        if (!$url) {
            $since = $state['since'] ?? $this->getInitialSince($account);
            $state = ['since' => $since, 'watermark' => $state['watermark'] ?? null];

            $url = '/me/mailFolders/' . $folder . '/messages/delta';
            $query = [
                '$select' => self::SELECT,
                '$filter' => 'receivedDateTime ge ' . $since,
            ];
        }

        $work = 0;
        $imported = 0;

        while ($work < $budget) {
            $lease?->renew();

            // Never take a page larger than the remaining budget, so a page is always finished before stopping.
            $pageSize = max(1, min(self::PAGE_SIZE, $budget - $work));

            try {
                $page = $client->get($url, $query, ['Prefer' => 'odata.maxpagesize=' . $pageSize]);
            } catch (GraphException $e) {
                if ($e->isSyncStateInvalid()) {
                    $this->log->info("Office365: mail delta reset for account {$account->getId()} ($folder).");

                    // Keep the cut-off and watermark; only the cursor is dropped.
                    $account->setSyncState($key, array_filter([
                        'since' => $this->rebuildSince($state),
                        'watermark' => $state['watermark'] ?? null,
                    ]));
                    $this->entityManager->saveEntity($account);

                    return [$work, $imported];
                }

                throw $e;
            }

            $query = [];
            $newest = $state['watermark'] ?? null;

            foreach ($page['value'] ?? [] as $item) {
                if (!is_array($item) || isset($item['@removed'])) {
                    continue;
                }

                // Each message is a MIME download plus an import: keep the lease for the whole page.
                $lease?->renew();

                $work++;

                $received = $item['receivedDateTime'] ?? null;

                if (is_string($received) && ($newest === null || $received > $newest)) {
                    $newest = $received;
                }

                if (!empty($item['isDraft'])) {
                    continue;
                }

                if ($this->processMessage($account, $client, $item)) {
                    $imported++;
                }
            }

            // The page is complete: advance the cursor and the watermark together.
            $state['watermark'] = $newest;

            if (!empty($page['@odata.nextLink'])) {
                $url = (string) $page['@odata.nextLink'];
                $state['nextLink'] = $url;

                $account->setSyncState($key, $state);
                $this->entityManager->saveEntity($account);

                continue;
            }

            if (!empty($page['@odata.deltaLink'])) {
                unset($state['nextLink']);
                $state['deltaLink'] = (string) $page['@odata.deltaLink'];

                $account->setSyncState($key, $state);
                $this->entityManager->saveEntity($account);
            }

            break;
        }

        return [$work, $imported];
    }

    private function logMismatch(Office365Account $account, string $id): void
    {
        $this->log->warning(
            "Office365: message $id not imported for account {$account->getId()}: its Message-ID belongs to an " .
            "email in EspoCRM that the user may not see and whose content differs."
        );
    }

    /**
     * @param array<string, mixed> $item
     * @return bool Whether a message was imported.
     * @throws AuthException
     */
    private function processMessage(Office365Account $account, GraphClient $client, array $item): bool
    {
        $id = (string) ($item['id'] ?? '');

        if ($id === '') {
            return false;
        }

        $internetMessageId = (string) ($item['internetMessageId'] ?? '');
        $verify = false;

        if ($internetMessageId !== '') {
            $existing = $this->importer->resolveExisting($internetMessageId, $account->getUserId(), [
                'subject' => $item['subject'] ?? null,
                'from' => $item['from']['emailAddress']['address'] ?? null,
                'sentDateTime' => $item['sentDateTime'] ?? null,
            ]);

            if ($existing === MailImporter::EXISTING_MISMATCH) {
                $this->logMismatch($account, $id);

                return false;
            }

            $verify = $existing === MailImporter::EXISTING_VERIFY;

            if (!$verify && $existing !== MailImporter::EXISTING_NONE) {
                return false;
            }
        }

        try {
            $mime = $client->getRaw('/me/messages/' . rawurlencode($id) . '/$value');

            if ($verify) {
                // Share the existing email only if this copy has the same content (see MailImporter).
                $result = $this->importer->linkIfSameContent($internetMessageId, $account->getUserId(), $mime);

                if ($result === MailImporter::EXISTING_MISMATCH) {
                    $this->logMismatch($account, $id);
                }

                if ($result !== MailImporter::EXISTING_NONE) {
                    return false;
                }
            }

            $this->importer->import($mime, $account->getUserId());
        } catch (AuthException $e) {
            // No token: stop before the page is marked done, so these messages are retried after reconnecting.
            throw $e;
        } catch (GraphException $e) {
            if ($e->isNotFound()) {
                return false;
            }

            throw $e;
        } catch (PDOException $e) {
            // A database problem (lost connection, deadlock) is not the message's fault: stop before the page is
            // marked done, so the message is retried on the next run.
            throw $e;
        } catch (Throwable $e) {
            // One malformed message must not block the mailbox.
            $this->log->warning("Office365: could not import message $id: " . $e->getMessage());

            return false;
        }

        return true;
    }

    private function getInitialSince(Office365Account $account): string
    {
        $since = $account->getMailFetchSince();

        if ($since) {
            return $since . 'T00:00:00Z';
        }

        $date = (new DateTimeImmutable('now', new DateTimeZone('UTC')))
            ->sub(new DateInterval('P' . $this->config->getMailInitialDays() . 'D'));

        return $date->format('Y-m-d') . 'T00:00:00Z';
    }

    /**
     * @param array<string, mixed> $state
     */
    private function rebuildSince(array $state): ?string
    {
        $watermark = $state['watermark'] ?? null;

        if (is_string($watermark) && ($time = strtotime($watermark)) !== false) {
            return gmdate('Y-m-d\TH:i:s\Z', $time - self::WATERMARK_OVERLAP_HOURS * 3600);
        }

        // No completed page yet: restart from the original cut-off (null = compute it again).
        $since = $state['since'] ?? null;

        return is_string($since) && $since !== '' ? $since : null;
    }
}
