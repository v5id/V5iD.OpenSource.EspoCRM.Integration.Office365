<?php
/*
 * V5iD Office 365 Integration for EspoCRM
 * Copyright (C) 2026 V5iD, Inc.
 *
 * This program is free software: you can redistribute it and/or modify it under the terms of the
 * GNU Affero General Public License as published by the Free Software Foundation, either version 3
 * of the License, or (at your option) any later version. See the LICENSE file for details.
 */

namespace Espo\Modules\Office365Integration\Util;

use PDOException;
use Throwable;

/**
 * Recognizes a unique-index violation (MySQL/MariaDB 1062, PostgreSQL 23505) anywhere in an exception chain.
 */
final class DuplicateKey
{
    public static function is(Throwable $e): bool
    {
        for ($current = $e; $current; $current = $current->getPrevious()) {
            if ($current instanceof PDOException) {
                $state = (string) ($current->errorInfo[0] ?? $current->getCode());

                return $state === '23505' || ($state === '23000' && (int) ($current->errorInfo[1] ?? 1062) === 1062);
            }
        }

        return false;
    }
}
