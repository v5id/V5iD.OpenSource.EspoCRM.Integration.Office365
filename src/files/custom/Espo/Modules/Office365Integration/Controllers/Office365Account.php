<?php
/*
 * V5iD Office 365 Integration for EspoCRM
 * Copyright (C) 2026 V5iD, Inc.
 *
 * This program is free software: you can redistribute it and/or modify it under the terms of the
 * GNU Affero General Public License as published by the Free Software Foundation, either version 3
 * of the License, or (at your option) any later version. See the LICENSE file for details.
 */

namespace Espo\Modules\Office365Integration\Controllers;

use Espo\Core\Api\Request;
use Espo\Core\Api\Response;
use Espo\Core\Controllers\Record;
use Espo\Core\Exceptions\Forbidden;
use stdClass;

/**
 * Read-only record API for administrators. Connections are changed only through the Office365/* actions, which
 * apply the side effects (backfill, cleanup, the managed email account).
 */
class Office365Account extends Record
{
    /**
     * Administrators only. The scope also has ACL disabled, which already denies regular users; this states it
     * explicitly so it does not depend on that default.
     */
    protected function checkAccess(): bool
    {
        return $this->user->isAdmin();
    }

    public function postActionCreate(Request $request, Response $response): stdClass
    {
        throw new Forbidden("Read-only.");
    }

    public function putActionUpdate(Request $request, Response $response): stdClass
    {
        throw new Forbidden("Read-only.");
    }

    public function patchActionUpdate(Request $request, Response $response): stdClass
    {
        throw new Forbidden("Read-only.");
    }

    public function deleteActionDelete(Request $request, Response $response): bool
    {
        throw new Forbidden("Read-only.");
    }

    public function postActionCreateLink(Request $request): bool
    {
        throw new Forbidden("Read-only.");
    }

    public function deleteActionRemoveLink(Request $request): bool
    {
        throw new Forbidden("Read-only.");
    }
}
