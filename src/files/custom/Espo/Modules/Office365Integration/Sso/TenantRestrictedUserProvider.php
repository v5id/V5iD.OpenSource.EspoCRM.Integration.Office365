<?php
/*
 * V5iD Office 365 Integration for EspoCRM
 * Copyright (C) 2026 V5iD, Inc.
 *
 * This program is free software: you can redistribute it and/or modify it under the terms of the
 * GNU Affero General Public License as published by the Free Software Foundation, either version 3
 * of the License, or (at your option) any later version. See the LICENSE file for details.
 */

namespace Espo\Modules\Office365Integration\Sso;

use Espo\Core\Authentication\Oidc\UserProvider;
use Espo\Core\Authentication\Oidc\UserProvider\DefaultUserProvider;
use Espo\Core\Authentication\Oidc\UserProvider\UserInfo;
use Espo\Core\Utils\Config;
use Espo\Core\Utils\Log;
use Espo\Entities\User;
use Espo\Modules\Office365Integration\Office365Config;

/**
 * Decorates EspoCRM's OIDC user provider. When OIDC is configured with this module's Entra ID app registration,
 * a sign-in is rejected unless the token's `tid` and `iss` match the configured tenant.
 */
class TenantRestrictedUserProvider implements UserProvider
{
    public function __construct(
        private DefaultUserProvider $inner,
        private Office365Config $office365Config,
        private Config $config,
        private Log $log,
    ) {}

    public function get(UserInfo $userInfo): ?User
    {
        if ($this->appliesToCurrentOidcConfig()) {
            $tenantId = (string) $this->office365Config->getTenantId();

            $tid = $userInfo->get('tid');
            $iss = $userInfo->get('iss');

            if (!TenantValidator::isValid($tenantId, $tid, $iss)) {
                $this->log->warning("Office365 SSO: rejected sign-in from another tenant.", [
                    'tid' => is_string($tid) ? $tid : null,
                    'iss' => is_string($iss) ? $iss : null,
                ]);

                return null;
            }
        }

        return $this->inner->get($userInfo);
    }

    /**
     * Only enforce when OIDC uses this module's app registration, so another identity provider is unaffected.
     */
    private function appliesToCurrentOidcConfig(): bool
    {
        if (!$this->office365Config->isSsoTenantRestrictionEnabled()) {
            return false;
        }

        $clientId = $this->office365Config->getClientId();

        if (!$clientId || !$this->office365Config->getTenantId()) {
            return false;
        }

        return strcasecmp((string) $this->config->get('oidcClientId'), $clientId) === 0;
    }
}
