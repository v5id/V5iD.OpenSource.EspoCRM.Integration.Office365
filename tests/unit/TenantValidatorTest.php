<?php
/*
 * V5iD Office 365 Integration for EspoCRM
 * Copyright (C) 2026 V5iD, Inc.
 *
 * This program is free software: you can redistribute it and/or modify it under the terms of the
 * GNU Affero General Public License as published by the Free Software Foundation, either version 3
 * of the License, or (at your option) any later version. See the LICENSE file for details.
 */

namespace Tests\Unit;

use Espo\Modules\Office365Integration\Sso\TenantValidator;
use PHPUnit\Framework\TestCase;

class TenantValidatorTest extends TestCase
{
    private const TENANT = '72f988bf-86f1-41af-91ab-2d7cd011db47';
    private const OTHER = '11111111-2222-3333-4444-555555555555';

    public function testAcceptsMatchingV2Token(): void
    {
        $this->assertTrue(TenantValidator::isValid(
            self::TENANT,
            self::TENANT,
            'https://login.microsoftonline.com/' . self::TENANT . '/v2.0'
        ));
    }

    public function testAcceptsV1IssuerAndCaseDifferences(): void
    {
        $this->assertTrue(TenantValidator::isValid(
            strtoupper(self::TENANT),
            self::TENANT,
            'https://sts.windows.net/' . self::TENANT . '/'
        ));
    }

    public function testRejectsOtherTenant(): void
    {
        $this->assertFalse(TenantValidator::isValid(
            self::TENANT,
            self::OTHER,
            'https://login.microsoftonline.com/' . self::OTHER . '/v2.0'
        ));
    }

    public function testRejectsIssuerTidMismatch(): void
    {
        $this->assertFalse(TenantValidator::isValid(
            self::TENANT,
            self::TENANT,
            'https://login.microsoftonline.com/' . self::OTHER . '/v2.0'
        ));
    }

    public function testRejectsMissingOrMalformedClaims(): void
    {
        $this->assertFalse(TenantValidator::isValid(self::TENANT, null, 'https://login.microsoftonline.com/x/v2.0'));
        $this->assertFalse(TenantValidator::isValid(self::TENANT, self::TENANT, null));
        $this->assertFalse(TenantValidator::isValid(self::TENANT, self::TENANT, 'http://login.microsoftonline.com/' . self::TENANT . '/v2.0'));
        $this->assertFalse(TenantValidator::isValid('contoso.com', self::TENANT, 'https://login.microsoftonline.com/' . self::TENANT . '/v2.0'));
    }

    public function testMultiTenantAliases(): void
    {
        $this->assertTrue(TenantValidator::isMultiTenantAlias('common'));
        $this->assertTrue(TenantValidator::isMultiTenantAlias(' Organizations '));
        $this->assertTrue(TenantValidator::isMultiTenantAlias('consumers'));
        $this->assertFalse(TenantValidator::isMultiTenantAlias('contoso.onmicrosoft.com'));
    }

    public function testRejectsIssuerOnUntrustedHost(): void
    {
        foreach ([
            'https://untrusted.example/' . self::TENANT . '/v2.0',
            'https://login.microsoftonline.com.evil.test/' . self::TENANT . '/v2.0',
            'https://evil.test/login.microsoftonline.com/' . self::TENANT . '/v2.0',
            'http://login.microsoftonline.com/' . self::TENANT . '/v2.0',
            'https://login.microsoftonline.com:8443/' . self::TENANT . '/v2.0',
            'https://user@login.microsoftonline.com/' . self::TENANT . '/v2.0',
        ] as $iss) {
            $this->assertFalse(TenantValidator::isValid(self::TENANT, self::TENANT, $iss), $iss);
        }
    }

    public function testRejectsUnexpectedIssuerShape(): void
    {
        foreach ([
            'https://login.microsoftonline.com/' . self::TENANT . '/',
            'https://login.microsoftonline.com/' . self::TENANT . '/v2.0/extra',
            'https://login.microsoftonline.com/' . self::TENANT . '/v2.0?x=1',
            'https://sts.windows.net/' . self::TENANT . '/v2.0',
            'https://login.microsoftonline.com/' . self::TENANT . '/v2.0/',
            'https://login.microsoftonline.com//' . self::TENANT . '/v2.0',
            'https://login.microsoftonline.com/' . self::TENANT . '//v2.0',
            'https://sts.windows.net/' . self::TENANT,
            'https://sts.windows.net/' . self::TENANT . '//',
            'https://sts.windows.net//' . self::TENANT . '/',
            'https://login.microsoftonline.com/' . self::TENANT . '/v2.0?',
            'https://login.microsoftonline.com/' . self::TENANT . '/v2.0#',
            'HTTPS://login.microsoftonline.com/' . self::TENANT . '/v2.0',
            'https://LOGIN.microsoftonline.com/' . self::TENANT . '/v2.0',
            ' https://login.microsoftonline.com/' . self::TENANT . '/v2.0',
            'https://login.microsoftonline.com/' . self::TENANT . '/v2.0' . "\n",
        ] as $iss) {
            $this->assertFalse(TenantValidator::isValid(self::TENANT, self::TENANT, $iss), $iss);
        }
    }
}
