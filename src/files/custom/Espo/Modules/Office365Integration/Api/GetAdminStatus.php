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
 * GET Office365/admin/status – administrator only.
 */
class GetAdminStatus implements Action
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

        return ResponseComposer::json($this->provisionService->getStatus());
    }
}
