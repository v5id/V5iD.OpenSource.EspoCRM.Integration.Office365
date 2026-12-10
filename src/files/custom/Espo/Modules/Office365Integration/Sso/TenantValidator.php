<?php
/*
 * V5iD Office 365 Integration for EspoCRM
 * Copyright (C) 2026 V5iD
 *
 * This program is free software: you can redistribute it and/or modify it under the terms of the
 * GNU Affero General Public License as published by the Free Software Foundation, either version 3
 * of the License, or (at your option) any later version. See the LICENSE file for details.
 */

namespace Espo\Modules\Office365Integration\Sso;

/**
 * Checks that an Entra ID token was issued by the expected tenant.
 *
 * EspoCRM's OIDC login verifies the signature and `aud` but only requires `iss` to be present. Entra ID signs tokens
 * for all tenants with the same keys, so with a multi-tenant app registration a user from any tenant could sign
 * in. This closes that gap.
 */
final class TenantValidator
{
    private const GUID = '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i';

    public static function isGuid(string $value): bool
    {
        return (bool) preg_match(self::GUID, $value);
    }

    /**
     * @param string $expectedTenantId The directory (tenant) ID, a GUID.
     * @param mixed $tid The `tid` claim.
     * @param mixed $iss The `iss` claim.
     */
    public static function isValid(string $expectedTenantId, mixed $tid, mixed $iss): bool
    {
        if (!self::isGuid($expectedTenantId) || !is_string($tid) || !is_string($iss)) {
            return false;
        }

        if (strcasecmp($tid, $expectedTenantId) !== 0) {
            return false;
        }

        $issuerTenant = self::tenantFromIssuer($iss);

        return $issuerTenant !== null && strcasecmp($issuerTenant, $expectedTenantId) === 0;
    }

    /**
     * Issuer hosts and the path each uses after the tenant ID. The module signs users in through the global
     * Microsoft Entra authority (Office365Config::AUTHORITY), so only its issuers are accepted:
     * v2 "https://login.microsoftonline.com/{tid}/v2.0" and v1 "https://sts.windows.net/{tid}/".
     */
    private const ISSUERS = [
        'login.microsoftonline.com' => ['v2.0'],
        'sts.windows.net' => [],
    ];

    /**
     * The tenant ID of an Entra ID issuer, or null if the issuer is not exactly one of the expected forms.
     */
    public static function tenantFromIssuer(string $iss): ?string
    {
        $parts = parse_url($iss);

        if (
            !is_array($parts) ||
            strtolower($parts['scheme'] ?? '') !== 'https' ||
            isset($parts['port']) || isset($parts['user']) || isset($parts['pass']) ||
            isset($parts['query']) || isset($parts['fragment'])
        ) {
            return null;
        }

        $host = strtolower($parts['host'] ?? '');

        if (!array_key_exists($host, self::ISSUERS)) {
            return null;
        }

        $segments = array_values(array_filter(explode('/', $parts['path'] ?? ''), fn ($s) => $s !== ''));
        $candidate = array_shift($segments);

        if (!is_string($candidate) || !self::isGuid($candidate) || $segments !== self::ISSUERS[$host]) {
            return null;
        }

        return $candidate;
    }

    /**
     * Tenant values that must never be used for a single-tenant configuration.
     */
    public static function isMultiTenantAlias(string $tenant): bool
    {
        return in_array(strtolower(trim($tenant)), ['common', 'organizations', 'consumers'], true);
    }
}
