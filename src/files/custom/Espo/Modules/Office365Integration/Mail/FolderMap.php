<?php
/*
 * V5iD Office 365 Integration for EspoCRM
 * Copyright (C) 2026 V5iD, Inc.
 *
 * This program is free software: you can redistribute it and/or modify it under the terms of the
 * GNU Affero General Public License as published by the Free Software Foundation, either version 3
 * of the License, or (at your option) any later version. See the LICENSE file for details.
 */

namespace Espo\Modules\Office365Integration\Mail;

/**
 * The user's Outlook folders as the mail sync sees them, and where a message in each belongs in EspoCRM.
 *
 * Placements (stored on mail links as `mailPlacement`):
 * - `inbox`: the EspoCRM Inbox;
 * - `folder:<EmailFolder ID>`: the EspoCRM folder mirroring an Outlook Inbox subfolder;
 * - `archive`: any other Outlook folder (e.g. Archive, a folder outside the Inbox): out of the Inbox, still searchable;
 * - `trash`: Deleted Items or Junk Email, or no longer in the mailbox at all;
 * - `keep`: Sent Items, Drafts, Outbox: says nothing about where the email belongs.
 *
 * On a mail link, `mailPlacement` can also be `espo`: when the sync first saw the email it was already filed in EspoCRM
 * (by the user or an EspoCRM email filter), archived or in Trash, so its place belongs to EspoCRM and the sync never
 * moves it.
 */
class FolderMap
{
    public const INBOX = 'inbox';
    public const ARCHIVE = 'archive';
    public const TRASH = 'trash';
    public const KEEP = 'keep';
    /** Recorded only: the email's place belongs to EspoCRM (see decide()). */
    public const ESPO = 'espo';
    public const FOLDER_PREFIX = 'folder:';

    /** Well-known Outlook folders whose messages say nothing about placement. */
    private const NEUTRAL = ['sentitems', 'drafts', 'outbox'];

    /** Well-known Outlook folders that count as deleted. */
    private const DELETED = ['deleteditems', 'junkemail'];

    /**
     * @param array<string, string> $wellKnown Well-known name (inbox, sentitems, ...) => Graph folder ID.
     * @param array<string, string> $subfolders Graph folder ID of an Inbox subfolder => EmailFolder ID.
     * @param string[] $goneFolderIds EmailFolder IDs whose Outlook folder is gone but which still hold email.
     */
    public function __construct(
        private array $wellKnown,
        private array $subfolders,
        private array $goneFolderIds = [],
    ) {}

    /**
     * @return string[]
     */
    public function getGoneFolderIds(): array
    {
        return $this->goneFolderIds;
    }

    public function getId(string $wellKnownName): ?string
    {
        return $this->wellKnown[$wellKnownName] ?? null;
    }

    /**
     * @return array<string, string> Graph folder ID => EmailFolder ID.
     */
    public function getSubfolders(): array
    {
        return $this->subfolders;
    }

    public function classify(?string $parentFolderId): string
    {
        if ($parentFolderId === null || $parentFolderId === '') {
            return self::KEEP;
        }

        if ($parentFolderId === ($this->wellKnown['inbox'] ?? null)) {
            return self::INBOX;
        }

        if (isset($this->subfolders[$parentFolderId])) {
            return self::FOLDER_PREFIX . $this->subfolders[$parentFolderId];
        }

        foreach (self::DELETED as $name) {
            if ($parentFolderId === ($this->wellKnown[$name] ?? null)) {
                return self::TRASH;
            }
        }

        foreach (self::NEUTRAL as $name) {
            if ($parentFolderId === ($this->wellKnown[$name] ?? null)) {
                return self::KEEP;
            }
        }

        return self::ARCHIVE;
    }

    /**
     * Where an email belongs, given every copy of its Message-ID found in the mailbox. A copy in the Inbox wins, then
     * one in an Inbox subfolder, then a neutral one (no change), then any other folder (Archive); a message only in
     * Deleted Items / Junk Email, or in no folder at all, is deleted.
     *
     * @param array<int, mixed> $copies Graph messages with id and parentFolderId.
     * @param bool $knownInMailbox Whether the message is known to have been in this mailbox (a tracked copy, or one
     *   just seen in a folder). Otherwise finding no copy says nothing, and KEEP is returned.
     * @return array{string, ?string} [placement, Graph ID of the copy it is based on]
     */
    public function target(array $copies, bool $knownInMailbox): array
    {
        $rank = [self::INBOX => 0, 'folder' => 1, self::KEEP => 2, self::ARCHIVE => 3, self::TRASH => 4];
        $best = null;
        $bestRank = PHP_INT_MAX;
        $bestId = null;

        foreach ($copies as $copy) {
            if (!is_array($copy) || empty($copy['id'])) {
                continue;
            }

            $placement = $this->classify(isset($copy['parentFolderId']) ? (string) $copy['parentFolderId'] : null);
            $r = $rank[str_starts_with($placement, self::FOLDER_PREFIX) ? 'folder' : $placement];

            if ($r < $bestRank) {
                [$best, $bestRank, $bestId] = [$placement, $r, (string) $copy['id']];
            }
        }

        if ($best === null) {
            return [$knownInMailbox ? self::TRASH : self::KEEP, null];
        }

        return [$best, $bestId];
    }

    /**
     * Whether to move an email, and where.
     *
     * EspoCRM wins: the sync moves an email only from the place where it last put it ($recorded). If the user moved it
     * in EspoCRM since ($current differs), it stays. The first time the sync sees an email (no $recorded), it is moved
     * only if it is in the EspoCRM Inbox, where an import puts it: an email already filed in EspoCRM (by the user, or by
     * an EspoCRM email filter), archived or in Trash stays where it is, and keeps staying (ESPO is recorded, see
     * decide()).
     *
     * @return ?string The placement to apply, or null to leave the email where it is.
     */
    public static function move(?string $recorded, string $current, string $target): ?string
    {
        if ($recorded === self::ESPO || $target === self::KEEP || $target === $current) {
            return null;
        }

        if ($recorded === null) {
            return $current === self::INBOX ? $target : null;
        }

        return $recorded === $current ? $target : null;
    }

    /**
     * What to do when Outlook reports where a message is: the placement to apply (or null), and the placement to record
     * on the link for next time.
     *
     * Recorded is where the sync put the email (then it may move it again), or ESPO when the email's place belongs to
     * EspoCRM: at first sight it was not in the Inbox. Recording its current folder instead would make the next report
     * from Outlook (e.g. a read-state change) look like the sync's own placement and move it.
     *
     * @return array{?string, string} [placement to apply, placement to record]
     */
    public static function decide(?string $recorded, string $current, string $target): array
    {
        $move = self::move($recorded, $current, $target);

        if ($move !== null) {
            return [$move, $move];
        }

        if ($recorded !== null) {
            // ESPO stays ESPO; a sync placement the user changed in EspoCRM stays recorded, so the sync resumes only if
            // the user puts the email back there.
            return [null, $recorded];
        }

        // First sight, not moved: in the Inbox the email is where an import puts it, so the sync may move it later;
        // anywhere else EspoCRM placed it.
        return [null, $current === self::INBOX ? self::INBOX : self::ESPO];
    }
}
