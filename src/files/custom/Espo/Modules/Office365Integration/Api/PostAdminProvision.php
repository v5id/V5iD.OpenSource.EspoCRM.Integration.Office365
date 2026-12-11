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
use Espo\Core\Exceptions\Forbidden;
use Espo\Entities\User;
use Espo\Modules\Office365Integration\Admin\ProvisionService;

/**
 * POST Office365/admin/provision – administrator only. Body: tenant, clientId, clientSecret?, configureSso?,
 * ssoCreateUser?.
 */
class PostAdminProvision implements Action
{
    public function __construct(
        private User $user,
        private ProvisionService $provisionService,
    ) {}

    public function process(Request $request): Response
    {
        if (!$this->user->isAdmin()) {
            throw new Forbidden();
        }

        $body = $request->getParsedBody();

        return ResponseComposer::json($this->provisionService->provision([
            'tenant' => $body->tenant ?? null,
            'clientId' => $body->clientId ?? null,
            'clientSecret' => $body->clientSecret ?? null,
            'configureSso' => $body->configureSso ?? false,
            'ssoCreateUser' => $body->ssoCreateUser ?? false,
        ]));
    }
}
