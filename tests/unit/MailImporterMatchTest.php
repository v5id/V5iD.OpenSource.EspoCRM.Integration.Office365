<?php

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
}
