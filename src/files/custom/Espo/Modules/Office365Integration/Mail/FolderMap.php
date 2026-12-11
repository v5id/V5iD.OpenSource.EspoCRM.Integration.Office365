<?php
/*
 * V5iD Office 365 Integration for EspoCRM
 * Copyright (C) 2026 V5iD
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
 */
class FolderMap
{
    public const INBOX = 'inbox';
    public const ARCHIVE = 'archive';
    public const TRASH = 'trash';
    public const KEEP = 'keep';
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
     * only out of the Inbox to where Outlook has it, never out of the user's Trash, and an email Outlook has in the
     * Inbox stays wherever it is in EspoCRM (e.g. placed by an EspoCRM email filter).
     *
     * @return ?string The placement to apply, or null to leave the email where it is.
     */
    public static function move(?string $recorded, string $current, string $target): ?string
    {
        if ($target === self::KEEP || $target === $current) {
            return null;
        }

        if ($recorded === null) {
            if ($current === self::TRASH || $target === self::INBOX) {
                return null;
            }

            return $target;
        }

        return $recorded === $current ? $target : null;
    }
}
