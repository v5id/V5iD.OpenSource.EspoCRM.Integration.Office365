<?php
/*
 * V5iD Office 365 Integration for EspoCRM
 * Copyright (C) 2026 V5iD
 *
 * This program is free software: you can redistribute it and/or modify it under the terms of the
 * GNU Affero General Public License as published by the Free Software Foundation, either version 3
 * of the License, or (at your option) any later version. See the LICENSE file for details.
 */

namespace Espo\Modules\Office365Integration\Entities;

use Espo\Core\ORM\Entity;

/**
 * Maps one EspoCRM record to one Microsoft 365 item for one connected account.
 */
class Office365SyncLink extends Entity
{
    public const ENTITY_TYPE = 'Office365SyncLink';

    public const RESOURCE_CALENDAR = 'calendar';
    public const RESOURCE_CONTACTS = 'contacts';
    /** One link per account and email: the Graph ID of the user's copy (see Mail\MailRemovals). */
    public const RESOURCE_MAIL = 'mail';

    public const ORIGIN_ESPO = 'espo';
    public const ORIGIN_OFFICE365 = 'office365';

    public const ACTION_NONE = '';
    public const ACTION_PUSH = 'push';
    public const ACTION_DELETE = 'delete';

    public function getAccountId(): string
    {
        return (string) $this->get('office365AccountId');
    }

    public function getResource(): string
    {
        return (string) $this->get('resource');
    }

    public function getTargetType(): string
    {
        return (string) $this->get('targetType');
    }

    public function getTargetId(): string
    {
        return (string) $this->get('targetId');
    }

    public function getRemoteId(): ?string
    {
        return $this->get('remoteId') ?: null;
    }

    public function getRemoteChangeKey(): ?string
    {
        return $this->get('remoteChangeKey') ?: null;
    }

    public function getOrigin(): string
    {
        return (string) ($this->get('origin') ?: self::ORIGIN_ESPO);
    }

    public function isRemoteOrganizer(): bool
    {
        return (bool) $this->get('remoteIsOrganizer');
    }

    /**
     * Mail: the sync moved the email to the user's Trash because the message was deleted in Outlook.
     */
    public function isMailTrashed(): bool
    {
        return (bool) $this->get('mailTrashed');
    }

    public function getPendingAction(): string
    {
        return (string) ($this->get('pendingAction') ?? '');
    }

    /**
     * Whether EspoCRM changes to the record should be written to Microsoft 365 through this link.
     */
    /**
     * Whether a remote item may exist: a known remote ID, or a create whose response was lost.
     */
    public function mayExistRemotely(): bool
    {
        return (bool) $this->getRemoteId() || (bool) $this->get('createKey');
    }

    public function isPushable(): bool
    {
        // Contacts live in a dedicated folder owned by the integration: always two-way.
        if ($this->getResource() === self::RESOURCE_CONTACTS) {
            return true;
        }

        // An attendee's copy of someone else's meeting cannot be meaningfully edited.
        return $this->getOrigin() === self::ORIGIN_ESPO || $this->isRemoteOrganizer();
    }
}
