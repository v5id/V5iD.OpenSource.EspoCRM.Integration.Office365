<?php
/*
 * V5iD Office 365 Integration for EspoCRM
 * Copyright (C) 2026 V5iD, Inc.
 *
 * This program is free software: you can redistribute it and/or modify it under the terms of the
 * GNU Affero General Public License as published by the Free Software Foundation, either version 3
 * of the License, or (at your option) any later version. See the LICENSE file for details.
 */

namespace Espo\Modules\Office365Integration\Api;

use Espo\Core\Api\Action;
use Espo\Core\Api\Request;
use Espo\Core\Api\Response;
use Espo\Core\Api\ResponseComposer;
use Espo\Entities\User;
use Espo\Modules\Office365Integration\Account\UserAccess;
use Espo\Modules\Office365Integration\OAuth\ConnectService;

/**
 * POST Office365/authorize – start the connect flow; returns the Microsoft authorization URL.
 */
class PostAuthorize implements Action
{
    public function __construct(
        private User $user,
        private ConnectService $connectService,
    ) {}

    public function process(Request $request): Response
    {
        UserAccess::assertCanConnect($this->user);

        return ResponseComposer::json(['url' => $this->connectService->startAuthorization($this->user)]);
    }
}
