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

use Espo\Core\ORM\Repository\Option\SaveOption;

/**
 * Save/remove options for records written by the sync. The marker option tells this module's hooks not to queue
 * the change back to Microsoft 365 (loop prevention).
 */
final class WriteOptions
{
    public const MARKER = 'office365Sync';

    /**
     * @return array<string, mixed>
     */
    public static function forUser(string $userId, bool $isNew = false): array
    {
        $options = [
            self::MARKER => true,
            SaveOption::MODIFIED_BY_ID => $userId,
            SaveOption::NO_NOTIFICATIONS => true,
        ];

        if ($isNew) {
            $options[SaveOption::CREATED_BY_ID] = $userId;
        }

        return $options;
    }

    /**
     * @return array<string, mixed>
     */
    public static function marker(): array
    {
        return [self::MARKER => true];
    }
}
