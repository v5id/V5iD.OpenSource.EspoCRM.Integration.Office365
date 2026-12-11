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

class MailFingerprintTest extends TestCase
{
    private static function message(string $boundary, string $html, string $attachment): string
    {
        $lines = [
            'Message-ID: <fp-1@fabrikam.test>',
            'From: Ann Lee <ann@fabrikam.test>',
            'Subject: Figures',
            'MIME-Version: 1.0',
            "Content-Type: multipart/mixed; boundary=\"$boundary\"",
            '',
            "--$boundary",
            'Content-Type: text/html; charset=utf-8',
            '',
            $html,
            "--$boundary",
            'Content-Type: application/pdf; name="f.pdf"',
            'Content-Disposition: attachment; filename="f.pdf"',
            'Content-Transfer-Encoding: base64',
            '',
            base64_encode($attachment),
            "--$boundary--",
            '',
        ];

        return implode("\r\n", $lines);
    }

    public function testSameContentInDifferentMimeStructureMatches(): void
    {
        $a = MailImporter::fingerprintMime(self::message('A1', '<p>Revenue is <b>4.2M</b>.</p>', 'pdf-bytes'));
        $b = MailImporter::fingerprintMime(self::message('Z9', '<p>Revenue is <b>4.2M</b>.</p>', 'pdf-bytes'));

        $this->assertSame($a, $b);
        $this->assertSame('<p>Revenue is <b>4.2M</b>.</p>', $a['html']);
        $this->assertCount(1, $a['attachments']);
    }

    public function testDifferentBodyOrAttachmentDiffers(): void
    {
        $original = MailImporter::fingerprintMime(self::message('A1', '<p>Revenue is 4.2M.</p>', 'pdf-bytes'));

        $this->assertNotSame(
            $original,
            MailImporter::fingerprintMime(self::message('A1', '<p>hello</p>', 'pdf-bytes'))
        );
        $this->assertNotSame(
            $original,
            MailImporter::fingerprintMime(self::message('A1', '<p>Revenue is 4.2M.</p>', 'pdf-bytez'))
        );
    }

    public function testLinkTargetsAreCompared(): void
    {
        $secret = MailImporter::fingerprintMime(
            self::message('A1', '<a href="https://example.com/reset?token=SECRET">your account</a>', 'x')
        );
        $guess = MailImporter::fingerprintMime(
            self::message('A1', '<a href="https://example.com/">your account</a>', 'x')
        );

        $this->assertNotSame($secret['html'], $guess['html']);
    }

    public function testImageSourcesAreCompared(): void
    {
        $a = MailImporter::fingerprintMime(self::message('A1', '<img src="https://track.example/p?id=1">', 'x'));
        $b = MailImporter::fingerprintMime(self::message('A1', '<img src="https://track.example/p?id=2">', 'x'));

        $this->assertNotSame($a, $b);
    }

    public function testRecipientsAreCompared(): void
    {
        $base = self::message('A1', '<p>Hi</p>', 'x');
        $withTo = "To: Bob <Bob@Fabrikam.test>, carol@fabrikam.test\r\n" . $base;

        $this->assertSame(['bob@fabrikam.test', 'carol@fabrikam.test'], MailImporter::fingerprintMime($withTo)['to']);
        $this->assertNotSame(MailImporter::fingerprintMime($base), MailImporter::fingerprintMime($withTo));
    }

    public function testBccIsReadFromTheMessage(): void
    {
        $sent = "Bcc: hidden@fabrikam.test\r\n" . self::message('A1', '<p>Hi</p>', 'x');

        $this->assertSame(['hidden@fabrikam.test'], MailImporter::fingerprintMime($sent)['bcc']);
    }

    public function testRecipientCopyMayNotBeLinkedToASenderRecordWithBcc(): void
    {
        $delivered = MailImporter::fingerprintMime(self::message('A1', '<p>Hi</p>', 'x'));
        $senderRecord = MailImporter::fingerprintMime(
            "Bcc: hidden@fabrikam.test\r\n" . self::message('A1', '<p>Hi</p>', 'x')
        );

        $this->assertFalse(MailImporter::mayShare($delivered, $senderRecord));
    }

    public function testSenderCopyMayBeLinkedToARecipientRecord(): void
    {
        $sent = MailImporter::fingerprintMime(
            "Bcc: hidden@fabrikam.test\r\n" . self::message('A1', '<p>Hi</p>', 'x')
        );
        $recipientRecord = MailImporter::fingerprintMime(self::message('A1', '<p>Hi</p>', 'x'));

        $this->assertTrue(MailImporter::mayShare($sent, $recipientRecord));
        $this->assertTrue(MailImporter::mayShare($sent, $sent));
    }
}
