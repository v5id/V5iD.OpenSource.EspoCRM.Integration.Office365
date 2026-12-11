<?php
/*
 * V5iD Office 365 Integration for EspoCRM
 * Copyright (C) 2026 V5iD, Inc.
 *
 * This program is free software: you can redistribute it and/or modify it under the terms of the
 * GNU Affero General Public License as published by the Free Software Foundation, either version 3
 * of the License, or (at your option) any later version. See the LICENSE file for details.
 */

namespace Espo\Modules\Office365Integration;

use Espo\Core\Utils\Config;

/**
 * Typed access to the module's configuration parameters (Administration > Microsoft 365).
 */
class Office365Config
{
    public const FEATURE_MAIL = 'Mail';
    public const FEATURE_CALENDAR = 'Calendar';
    public const FEATURE_CONTACTS = 'Contacts';

    /**
     * Delegated Microsoft Graph permissions requested from each user.
     */
    public const SCOPES = [
        'openid',
        'profile',
        'email',
        'offline_access',
        'User.Read',
        'Mail.ReadWrite',
        'Mail.Send',
        'Calendars.ReadWrite',
        'Contacts.ReadWrite',
    ];

    public const AUTHORITY = 'https://login.microsoftonline.com';

    public function __construct(private Config $config) {}

    public function getTenantId(): ?string
    {
        return $this->config->get('office365TenantId') ?: null;
    }

    public function getClientId(): ?string
    {
        return $this->config->get('office365ClientId') ?: null;
    }

    public function getProviderId(): ?string
    {
        return $this->config->get('office365OAuthProviderId') ?: null;
    }

    /**
     * @return string[]
     */
    public function getAllowedFeatures(): array
    {
        $value = $this->config->get('office365AllowedFeatures');

        if (!is_array($value)) {
            return [self::FEATURE_MAIL, self::FEATURE_CALENDAR, self::FEATURE_CONTACTS];
        }

        return array_values(array_filter($value, 'is_string'));
    }

    public function isFeatureAllowed(string $feature): bool
    {
        return in_array($feature, $this->getAllowedFeatures(), true);
    }

    /**
     * @return string[]
     */
    public function getCalendarEntityTypes(): array
    {
        $value = $this->config->get('office365CalendarEntityTypes');

        if (!is_array($value)) {
            return ['Meeting', 'Call'];
        }

        return array_values(array_intersect(['Meeting', 'Call'], $value));
    }

    public function getCalendarPastDays(): int
    {
        return max(0, min(365, (int) ($this->config->get('office365CalendarPastDays') ?? 30)));
    }

    public function getCalendarFutureDays(): int
    {
        return max(30, min(1825, (int) ($this->config->get('office365CalendarFutureDays') ?? 365)));
    }

    public function getContactFolderName(): string
    {
        $value = trim((string) ($this->config->get('office365ContactFolderName') ?? ''));

        return $value !== '' ? $value : 'EspoCRM';
    }

    /**
     * @return string[] Well-known Graph mail folder names.
     */
    public function getMailFolders(): array
    {
        $value = $this->config->get('office365MailFolders');

        if (!is_array($value)) {
            return ['inbox', 'sentitems'];
        }

        return array_values(array_intersect(['inbox', 'sentitems'], $value));
    }

    public function getMaxMessagesPerRun(): int
    {
        return max(10, min(2000, (int) ($this->config->get('office365MaxMessagesPerRun') ?? 200)));
    }

    /**
     * Whether Inbox subfolders are synchronized and emails are kept where the user has them in Outlook.
     */
    public function isMailFolderMirrorEnabled(): bool
    {
        return (bool) ($this->config->get('office365MailMirrorFolders') ?? true);
    }

    /**
     * Whether read / unread is kept the same in EspoCRM and Outlook.
     */
    public function isMailReadStateSyncEnabled(): bool
    {
        return (bool) ($this->config->get('office365MailSyncReadState') ?? true);
    }

    public function getMailInitialDays(): int
    {
        return max(0, min(365, (int) ($this->config->get('office365MailInitialDays') ?? 7)));
    }

    public function isSsoTenantRestrictionEnabled(): bool
    {
        return $this->config->get('office365SsoTenantRestriction') ?? true;
    }
}
