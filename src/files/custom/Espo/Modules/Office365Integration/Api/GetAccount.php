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
use Espo\Modules\Office365Integration\Contacts\ContactSync;
use Espo\Modules\Office365Integration\Account\AccountService;
use Espo\Modules\Office365Integration\OAuth\ProviderResolver;
use Espo\Modules\Office365Integration\Office365Config;

/**
 * GET Office365/account – the current user's connection.
 */
class GetAccount implements Action
{
    public function __construct(
        private User $user,
        private AccountService $accountService,
        private ProviderResolver $providerResolver,
        private Office365Config $config,
    ) {}

    public function process(Request $request): Response
    {
        UserAccess::assertCanConnect($this->user);

        $account = $this->accountService->findByUserId($this->user->getId());

        // The folder this account actually syncs (it can differ from the setting if a rename could not be applied).
        $folderName = $account?->getSyncState(ContactSync::FOLDER_STATE_KEY)['name'] ?? null;

        return ResponseComposer::json([
            'isConfigured' => $this->providerResolver->getActive() !== null,
            'allowedFeatures' => $this->config->getAllowedFeatures(),
            'contactFolderName' => is_string($folderName) && $folderName !== '' ?
                $folderName : $this->config->getContactFolderName(),
            'account' => $this->accountService->toClientData($account),
        ]);
    }
}
