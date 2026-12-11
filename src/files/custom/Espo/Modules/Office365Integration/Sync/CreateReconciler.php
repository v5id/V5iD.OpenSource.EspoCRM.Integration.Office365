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

use Espo\Modules\Office365Integration\Entities\Office365SyncLink;
use Espo\Modules\Office365Integration\Graph\GraphClient;
use Espo\Modules\Office365Integration\Graph\GraphException;

/**
 * Makes creates in Microsoft 365 safe to retry.
 *
 * Every created item carries the link's create key in an extended property. If a create request fails after
 * Microsoft acted on it (lost response, gateway error), the item is found by that key instead of being created a
 * second time: before the create is retried, and when the item shows up in a delta before the retry succeeds.
 */
class CreateReconciler
{
    public const PROPERTY_ID = 'String {6c3f9d2a-1e47-4b8a-9f35-7d0a2e5c8b14} Name EspoCRMCreateKey';

    public function __construct(private LinkRepository $linkRepository) {}

    /**
     * @return array{id: string, value: string}
     */
    public static function marker(string $createKey): array
    {
        return ['id' => self::PROPERTY_ID, 'value' => $createKey];
    }

    public static function filter(string $createKey): string
    {
        return sprintf(
            "singleValueExtendedProperties/Any(ep: ep/id eq '%s' and ep/value eq '%s')",
            self::PROPERTY_ID,
            str_replace("'", "''", $createKey)
        );
    }

    /**
     * Find an item an earlier attempt already created.
     *
     * @param string $collectionPath Where the item was created, e.g. /me/events.
     * @return ?array<string, mixed>
     * @throws GraphException
     */
    public function findCreated(GraphClient $client, string $collectionPath, string $createKey): ?array
    {
        $page = $client->get($collectionPath, [
            '$filter' => self::filter($createKey),
            '$select' => 'id,changeKey',
            '$top' => 1,
        ]);

        $item = $page['value'][0] ?? null;

        return is_array($item) && !empty($item['id']) ? $item : null;
    }

    /**
     * For an item seen in a delta that no link knows: the link whose create produced it, if any.
     *
     * @param string $itemPath E.g. /me/contactFolders/{folderId}/contacts/{id}.
     * @throws GraphException
     */
    public function matchUnlinked(
        GraphClient $client,
        string $accountId,
        string $resource,
        string $itemPath,
    ): ?Office365SyncLink {
        if (!$this->linkRepository->hasUnconfirmedCreates($accountId, $resource)) {
            return null;
        }

        try {
            $item = $client->get($itemPath, [
                '$select' => 'id',
                '$expand' => "singleValueExtendedProperties(\$filter=id eq '" . self::PROPERTY_ID . "')",
            ]);
        } catch (GraphException $e) {
            if ($e->isNotFound()) {
                return null;
            }

            throw $e;
        }

        foreach ($item['singleValueExtendedProperties'] ?? [] as $property) {
            if (
                is_array($property) &&
                strcasecmp((string) ($property['id'] ?? ''), self::PROPERTY_ID) === 0 &&
                is_string($property['value'] ?? null) &&
                $property['value'] !== ''
            ) {
                return $this->linkRepository->findUnconfirmedCreate($accountId, $resource, $property['value']);
            }
        }

        return null;
    }
}
