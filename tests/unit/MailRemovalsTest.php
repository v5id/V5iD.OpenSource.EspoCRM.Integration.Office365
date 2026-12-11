<?php
/*
 * V5iD Office 365 Integration for EspoCRM
 * Copyright (C) 2026 V5iD
 *
 * This program is free software: you can redistribute it and/or modify it under the terms of the
 * GNU Affero General Public License as published by the Free Software Foundation, either version 3
 * of the License, or (at your option) any later version. See the LICENSE file for details.
 */

namespace Tests\Unit;

use Espo\Modules\Office365Integration\Mail\MailRemovals;
use PHPUnit\Framework\TestCase;

class MailRemovalsTest extends TestCase
{
    private const DELETED = 'AAMkDeletedItems';

    public function testOnlyCopyInDeletedItemsIsADeletion(): void
    {
        $this->assertSame(
            [MailRemovals::DECISION_TRASH, null],
            MailRemovals::decide([['id' => 'm1', 'parentFolderId' => self::DELETED]], self::DELETED)
        );
    }

    public function testNoCopyLeftIsAPermanentDeletion(): void
    {
        $this->assertSame([MailRemovals::DECISION_TRASH, null], MailRemovals::decide([], self::DELETED));
    }

    public function testMoveToAnotherFolderKeepsTheEmailAndFollowsTheCopy(): void
    {
        $this->assertSame(
            [MailRemovals::DECISION_KEEP, 'm2'],
            MailRemovals::decide([['id' => 'm2', 'parentFolderId' => 'AAMkArchive']], self::DELETED)
        );
    }

    public function testASurvivingCopyWinsOverADeletedDuplicate(): void
    {
        $copies = [
            ['id' => 'm1', 'parentFolderId' => self::DELETED],
            ['id' => 'm3', 'parentFolderId' => 'AAMkInbox'],
        ];

        $this->assertSame([MailRemovals::DECISION_KEEP, 'm3'], MailRemovals::decide($copies, self::DELETED));
    }

    public function testMalformedCopiesAreIgnored(): void
    {
        $copies = [null, 'x', ['parentFolderId' => 'AAMkInbox'], ['id' => '', 'parentFolderId' => 'AAMkInbox']];

        $this->assertSame([MailRemovals::DECISION_TRASH, null], MailRemovals::decide($copies, self::DELETED));
    }

    public function testODataStringEscapesQuotes(): void
    {
        $this->assertSame("'<o''brien@example.com>'", MailRemovals::odataString("<o'brien@example.com>"));
    }

    public function testMessageIdIsNormalizedToGraphForm(): void
    {
        $this->assertSame('<abc@example.com>', MailRemovals::normalizeMessageId('abc@example.com'));
        $this->assertSame('<abc@example.com>', MailRemovals::normalizeMessageId(' <abc@example.com> '));
        $this->assertSame('', MailRemovals::normalizeMessageId('<>'));
        $this->assertSame('', MailRemovals::normalizeMessageId(''));
    }
}
