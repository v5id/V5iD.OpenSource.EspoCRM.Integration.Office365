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

use Espo\Modules\Office365Integration\Mail\FolderMap;
use Espo\Modules\Office365Integration\Mail\MailFolders;
use Espo\Modules\Office365Integration\Mail\MailPlacement;
use PHPUnit\Framework\TestCase;

class MailPlacementTest extends TestCase
{
    private static function map(): FolderMap
    {
        return new FolderMap(
            [
                'inbox' => 'G-INBOX',
                'sentitems' => 'G-SENT',
                'drafts' => 'G-DRAFTS',
                'deleteditems' => 'G-DELETED',
                'junkemail' => 'G-JUNK',
            ],
            ['G-CORPORATE' => 'E-CORPORATE', 'G-CLIENTS-ACME' => 'E-ACME']
        );
    }

    private static function copy(string $id, string $folder): array
    {
        return ['id' => $id, 'parentFolderId' => $folder];
    }

    public function testFoldersAreClassified(): void
    {
        $map = self::map();

        $this->assertSame(FolderMap::INBOX, $map->classify('G-INBOX'));
        $this->assertSame('folder:E-CORPORATE', $map->classify('G-CORPORATE'));
        $this->assertSame(FolderMap::TRASH, $map->classify('G-DELETED'));
        $this->assertSame(FolderMap::TRASH, $map->classify('G-JUNK'));
        $this->assertSame(FolderMap::KEEP, $map->classify('G-SENT'));
        $this->assertSame(FolderMap::KEEP, $map->classify('G-DRAFTS'));
        $this->assertSame(FolderMap::ARCHIVE, $map->classify('G-ARCHIVE'));
        $this->assertSame(FolderMap::KEEP, $map->classify(null));
    }

    public function testOnlyInDeletedItemsOrJunkIsTrash(): void
    {
        $this->assertSame([FolderMap::TRASH, 'm1'], self::map()->target([self::copy('m1', 'G-DELETED')], true));
        $this->assertSame([FolderMap::TRASH, 'm1'], self::map()->target([self::copy('m1', 'G-JUNK')], true));
    }

    public function testNoCopyIsTrashOnlyWhenKnownToHaveBeenThere(): void
    {
        $this->assertSame([FolderMap::TRASH, null], self::map()->target([], true));
        $this->assertSame([FolderMap::KEEP, null], self::map()->target([], false));
    }

    public function testInboxWinsOverOtherCopies(): void
    {
        $copies = [self::copy('m1', 'G-DELETED'), self::copy('m2', 'G-CORPORATE'), self::copy('m3', 'G-INBOX')];

        $this->assertSame([FolderMap::INBOX, 'm3'], self::map()->target($copies, true));
    }

    public function testSubfolderOutranksSentAndArchive(): void
    {
        $copies = [self::copy('m1', 'G-SENT'), self::copy('m2', 'G-ARCHIVE'), self::copy('m3', 'G-CLIENTS-ACME')];

        $this->assertSame(['folder:E-ACME', 'm3'], self::map()->target($copies, true));
    }

    public function testSentCopyKeepsTheEmailWhereItIs(): void
    {
        $copies = [self::copy('m1', 'G-SENT'), self::copy('m2', 'G-DELETED')];

        $this->assertSame([FolderMap::KEEP, 'm1'], self::map()->target($copies, true));
    }

    public function testOtherFolderIsArchive(): void
    {
        $this->assertSame([FolderMap::ARCHIVE, 'm1'], self::map()->target([self::copy('m1', 'G-ARCHIVE')], true));
    }

    public function testMalformedCopiesAreIgnored(): void
    {
        $copies = [null, 'x', ['parentFolderId' => 'G-INBOX'], ['id' => '', 'parentFolderId' => 'G-INBOX']];

        $this->assertSame([FolderMap::TRASH, null], self::map()->target($copies, true));
    }

    public function testSyncMovesFromWhereItPutTheEmail(): void
    {
        $this->assertSame(FolderMap::TRASH, FolderMap::move(FolderMap::INBOX, FolderMap::INBOX, FolderMap::TRASH));
        $this->assertSame(FolderMap::INBOX, FolderMap::move(FolderMap::TRASH, FolderMap::TRASH, FolderMap::INBOX));
        $this->assertSame('folder:E-ACME', FolderMap::move(FolderMap::INBOX, FolderMap::INBOX, 'folder:E-ACME'));
    }

    public function testAMoveInEspoWins(): void
    {
        // The sync put it in the Inbox; the user filed it in EspoCRM since.
        $this->assertNull(FolderMap::move(FolderMap::INBOX, 'folder:E-MINE', FolderMap::TRASH));
        // The sync trashed it; the user took it back out of Trash.
        $this->assertNull(FolderMap::move(FolderMap::TRASH, FolderMap::INBOX, FolderMap::TRASH));
    }

    public function testFirstSight(): void
    {
        // Outlook has it in a subfolder, Junk or elsewhere: it leaves the EspoCRM Inbox.
        $this->assertSame('folder:E-CORPORATE', FolderMap::move(null, FolderMap::INBOX, 'folder:E-CORPORATE'));
        $this->assertSame(FolderMap::TRASH, FolderMap::move(null, FolderMap::INBOX, FolderMap::TRASH));
        $this->assertSame(FolderMap::ARCHIVE, FolderMap::move(null, FolderMap::INBOX, FolderMap::ARCHIVE));
        // Already filed in EspoCRM (by the user or an EspoCRM filter), archived or trashed: it stays, wherever Outlook
        // has it.
        $this->assertNull(FolderMap::move(null, 'folder:CRM-FILTER', 'folder:OUTLOOK'));
        $this->assertNull(FolderMap::move(null, 'folder:CRM-FILTER', FolderMap::TRASH));
        $this->assertNull(FolderMap::move(null, 'folder:CRM-FILTER', FolderMap::INBOX));
        $this->assertNull(FolderMap::move(null, FolderMap::ARCHIVE, 'folder:E-CORPORATE'));
        $this->assertNull(FolderMap::move(null, FolderMap::TRASH, 'folder:E-CORPORATE'));
    }

    public function testKeepAndSamePlaceDoNothing(): void
    {
        $this->assertNull(FolderMap::move(FolderMap::INBOX, FolderMap::INBOX, FolderMap::KEEP));
        $this->assertNull(FolderMap::move(null, FolderMap::INBOX, FolderMap::KEEP));
        $this->assertNull(FolderMap::move(FolderMap::ARCHIVE, FolderMap::ARCHIVE, FolderMap::ARCHIVE));
    }

    public function testFolderNames(): void
    {
        $this->assertSame('Corporate', MailFolders::folderName(['Corporate']));
        $this->assertSame('Clients / Acme', MailFolders::folderName(['Clients', 'Acme']));
        $this->assertSame('a b', MailFolders::folderName(['<a> =b']));
        $this->assertSame('Outlook folder', MailFolders::folderName(['<>']));
        $this->assertSame(64, mb_strlen(MailFolders::folderName([str_repeat('x', 100)])));
    }

    public function testSubfolderIsPolledOnlyWhenItMayHaveChanged(): void
    {
        $now = 10_000_000;
        $done = ['deltaLink' => 'https://graph/delta?token'];
        $polled = ['sig' => '9/1', 'polledSig' => '9/1', 'polledAt' => $now - 60];

        // Never read, or a round in progress.
        $this->assertSame(true, MailFolders::due($polled, [], $now));
        $this->assertSame(true, MailFolders::due($polled, $done + ['nextLink' => 'https://graph/next'], $now));
        // Read, and the counts have not changed since.
        $this->assertSame(false, MailFolders::due($polled, $done, $now));
        // A message arrived, left, or was read.
        $this->assertSame(true, MailFolders::due(['sig' => '10/1'] + $polled, $done, $now));
        // Counts unknown.
        $this->assertSame(true, MailFolders::due(['sig' => null] + $polled, $done, $now));
        // Unchanged, but not read for 30 minutes (a move in and a move out leave the counts as they were).
        $this->assertSame(true, MailFolders::due(['polledAt' => $now - 1800] + $polled, $done, $now));
    }

    public function testReadStateFromOutlookOnlyWhenOutlookChanged(): void
    {
        // Never synced: Outlook's state is taken.
        $this->assertSame(true, MailPlacement::readChange(null, true));
        $this->assertSame(true, MailPlacement::readChange('', false));
        // Read or unread in Outlook since the last sync.
        $this->assertSame(true, MailPlacement::readChange('0', true));
        $this->assertSame(true, MailPlacement::readChange('1', false));
        // Unchanged in Outlook (the message was re-sent for another change): a change in EspoCRM is kept.
        $this->assertSame(false, MailPlacement::readChange('1', true));
        $this->assertSame(false, MailPlacement::readChange('0', false));
    }

    public function testODataStringAndMessageId(): void
    {
        $this->assertSame("'<o''brien@example.com>'", MailPlacement::odataString("<o'brien@example.com>"));
        $this->assertSame('<abc@example.com>', MailPlacement::normalizeMessageId(' abc@example.com '));
        $this->assertSame('<abc@example.com>', MailPlacement::normalizeMessageId('<abc@example.com>'));
        $this->assertSame('', MailPlacement::normalizeMessageId('<>'));
    }
}
