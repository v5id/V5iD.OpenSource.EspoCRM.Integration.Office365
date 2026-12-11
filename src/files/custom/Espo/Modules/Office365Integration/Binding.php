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

use Espo\Core\Binding\Binder;
use Espo\Core\Binding\BindingProcessor;
use Espo\Modules\Office365Integration\Sso\TenantRestrictedUserProvider;

/**
 * Module bindings are loaded after core bindings, so this replaces the OIDC user provider used by the login.
 */
class Binding implements BindingProcessor
{
    public function process(Binder $binder): void
    {
        $binder
            ->for('Espo\\Core\\Authentication\\Oidc\\Login')
            ->bindImplementation(
                'Espo\\Core\\Authentication\\Oidc\\UserProvider',
                TenantRestrictedUserProvider::class
            );
    }
}
