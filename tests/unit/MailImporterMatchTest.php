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

use Espo\Modules\Office365Integration\Mail\MailImporter;
use PHPUnit\Framework\TestCase;

class MailImporterMatchTest extends TestCase
{
    private const REMOTE = [
        'subject' => 'Proposal  follow-up',
        'from' => 'Ann@Fabrikam.com',
        'sentDateTime' => '2026-12-09T10:00:30Z',
    ];

    public function testSameMessageMatches(): void
    {
        $this->assertTrue(MailImporter::matches(
            self::REMOTE, 'Proposal follow-up', 'Ann Lee <ann@fabrikam.com>', '2026-12-09 10:00:00'
        ));
    }

    public function testDifferentSenderDoesNotMatch(): void
    {
        $this->assertFalse(MailImporter::matches(
            ['from' => 'attacker@evil.example'] + self::REMOTE, 'Proposal follow-up', 'Ann Lee <ann@fabrikam.com>',
            '2026-12-09 10:00:00'
        ));
    }

    public function testDifferentSubjectDoesNotMatch(): void
    {
        $this->assertFalse(MailImporter::matches(
            self::REMOTE, 'Board minutes (confidential)', 'Ann Lee <ann@fabrikam.com>', '2026-12-09 10:00:00'
        ));
    }

    public function testDistantSentTimeDoesNotMatch(): void
    {
        $this->assertFalse(MailImporter::matches(
            self::REMOTE, 'Proposal follow-up', 'Ann Lee <ann@fabrikam.com>', '2026-12-08 10:00:00'
        ));
    }

    public function testMissingMetadataDoesNotMatch(): void
    {
        $this->assertFalse(MailImporter::matches([], 'Proposal follow-up', 'ann@fabrikam.com', '2026-12-09 10:00:00'));
        $this->assertFalse(MailImporter::matches(self::REMOTE, 'Proposal follow-up', 'ann@fabrikam.com', null));
    }

    public function testSenderMustMatchExactlyNotAsSubstring(): void
    {
        $this->assertFalse(MailImporter::matches(
            ['from' => 'ann@example.com'] + self::REMOTE, 'Proposal follow-up', 'Jo Ann <joann@example.com>',
            '2026-12-09 10:00:00'
        ));
        $this->assertFalse(MailImporter::matches(
            ['from' => 'ann@example.com'] + self::REMOTE, 'Proposal follow-up', 'ann@example.com.evil.test',
            '2026-12-09 10:00:00'
        ));
        $this->assertTrue(MailImporter::matches(
            ['from' => 'ann@example.com'] + self::REMOTE, 'Proposal follow-up', 'ann@example.com',
            '2026-12-09 10:00:00'
        ));
    }

    public function testSubjectsDifferingAfterCharacter250DoNotMatch(): void
    {
        $prefix = str_repeat('x', 250);

        $this->assertFalse(MailImporter::matches(
            ['subject' => $prefix . 'AAAAA'] + self::REMOTE, $prefix . 'BBBBB', 'ann@fabrikam.com', '2026-12-09 10:00:00'
        ));
    }

    public function testSubjectTruncatedByEspoStorageStillMatches(): void
    {
        $long = str_repeat('y', 300);

        $this->assertTrue(MailImporter::matches(
            ['subject' => $long] + self::REMOTE, mb_substr($long, 0, 255), 'ann@fabrikam.com', '2026-12-09 10:00:00'
        ));
    }

    public function testEmptySubjectMatchesEspoPlaceholder(): void
    {
        $this->assertTrue(MailImporter::matches(
            ['subject' => ''] + self::REMOTE, '(No Subject)', 'ann@fabrikam.com', '2026-12-09 10:00:00'
        ));
    }
}
