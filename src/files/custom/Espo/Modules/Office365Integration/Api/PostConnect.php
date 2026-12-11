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
use Espo\Core\Exceptions\BadRequest;
use Espo\Entities\User;
use Espo\Modules\Office365Integration\Account\UserAccess;
use Espo\Modules\Office365Integration\Account\AccountService;
use Espo\Modules\Office365Integration\Account\SettingsService;
use Espo\Modules\Office365Integration\OAuth\ConnectService;

/**
 * POST Office365/connect – finish the connect flow with the authorization code and state.
 */
class PostConnect implements Action
{
    public function __construct(
        private User $user,
        private ConnectService $connectService,
        private SettingsService $settingsService,
        private AccountService $accountService,
    ) {}

    public function process(Request $request): Response
    {
        UserAccess::assertCanConnect($this->user);

        $body = $request->getParsedBody();

        $code = $body->code ?? null;
        $state = $body->state ?? null;

        if (!is_string($code) || $code === '' || !is_string($state) || $state === '') {
            throw new BadRequest("Code and state are required.");
        }

        $account = $this->connectService->complete($this->user, $code, $state);

        $this->settingsService->onConnected($account);

        return ResponseComposer::json($this->accountService->toClientData($account));
    }
}
