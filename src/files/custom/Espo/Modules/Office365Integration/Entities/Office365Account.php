<?php
/*
 * V5iD Office 365 Integration for EspoCRM
 * Copyright (C) 2026 V5iD, Inc.
 *
 * This program is free software: you can redistribute it and/or modify it under the terms of the
 * GNU Affero General Public License as published by the Free Software Foundation, either version 3
 * of the License, or (at your option) any later version. See the LICENSE file for details.
 */

namespace Espo\Modules\Office365Integration\Entities;

use Espo\Core\ORM\Entity;
use stdClass;

/**
 * Per-user Microsoft 365 connection: links an EspoCRM user to a built-in OAuthAccount and holds sync settings
 * and state.
 */
class Office365Account extends Entity
{
    public const ENTITY_TYPE = 'Office365Account';

    public const STATUS_DISCONNECTED = 'Disconnected';
    public const STATUS_CONNECTED = 'Connected';
    public const STATUS_ERROR = 'Error';

    public function getUserId(): string
    {
        return (string) $this->get('userId');
    }

    public function getOAuthAccountId(): ?string
    {
        return $this->get('oAuthAccountId');
    }

    public function getEmailAccountId(): ?string
    {
        return $this->get('emailAccountId');
    }

    public function getStatus(): string
    {
        return (string) ($this->get('status') ?? self::STATUS_DISCONNECTED);
    }

    public function isConnected(): bool
    {
        return $this->getStatus() === self::STATUS_CONNECTED && $this->getOAuthAccountId() !== null;
    }

    public function getMsUserId(): ?string
    {
        return $this->get('msUserId');
    }

    public function getMsEmail(): ?string
    {
        return $this->get('msEmail');
    }

    public function syncMail(): bool
    {
        return (bool) $this->get('syncMail');
    }

    public function syncCalendar(): bool
    {
        return (bool) $this->get('syncCalendar');
    }

    public function syncContacts(): bool
    {
        return (bool) $this->get('syncContacts');
    }

    public function getMailFetchSince(): ?string
    {
        return $this->get('mailFetchSince');
    }

    /**
     * @return array<string, mixed>
     */
    public function getSyncState(string $key): array
    {
        $state = $this->get('syncState');

        if ($state instanceof stdClass) {
            $state = json_decode(json_encode($state) ?: '{}', true);
        }

        if (!is_array($state)) {
            return [];
        }

        $value = $state[$key] ?? [];

        return is_array($value) ? $value : [];
    }

    /**
     * @param array<string, mixed>|null $value Null removes the key.
     */
    public function setSyncState(string $key, ?array $value): self
    {
        $state = $this->get('syncState');

        if ($state instanceof stdClass) {
            $state = json_decode(json_encode($state) ?: '{}', true);
        }

        if (!is_array($state)) {
            $state = [];
        }

        if ($value === null) {
            unset($state[$key]);
        } else {
            $state[$key] = $value;
        }

        $this->set('syncState', (object) $state);

        return $this;
    }

    public function resetSyncState(): self
    {
        $this->set('syncState', (object) []);

        return $this;
    }
}
