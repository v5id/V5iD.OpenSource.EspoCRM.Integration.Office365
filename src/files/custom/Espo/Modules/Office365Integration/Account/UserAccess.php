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

use Espo\Core\Exceptions\Forbidden;
use Espo\Entities\User;

/**
 * Who may have a personal Microsoft 365 connection: internal users (regular users and administrators).
 *
 * Enforced on the server for every user-facing action. Hiding the page in the client is not enough: the API is
 * also reachable through a portal's API (api/v1/portal-access/{portalId}/...), where a portal user is signed in.
 * API and system users have no mailbox of their own to connect either.
 */
final class UserAccess
{
    public static function canConnect(User $user): bool
    {
        if ($user->isPortal() || $user->isApi() || $user->isSystem()) {
            return false;
        }

        return $user->isRegular() || $user->isAdmin();
    }

    /**
     * @throws Forbidden
     */
    public static function assertCanConnect(User $user): void
    {
        if (!self::canConnect($user)) {
            throw new Forbidden("Microsoft 365 connections are available to internal users only.");
        }
    }
}
