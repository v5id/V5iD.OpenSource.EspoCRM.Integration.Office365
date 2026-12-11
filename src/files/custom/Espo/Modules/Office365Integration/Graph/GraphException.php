<?php
/*
 * V5iD Office 365 Integration for EspoCRM
 * Copyright (C) 2026 V5iD, Inc.
 *
 * This program is free software: you can redistribute it and/or modify it under the terms of the
 * GNU Affero General Public License as published by the Free Software Foundation, either version 3
 * of the License, or (at your option) any later version. See the LICENSE file for details.
 */

namespace Espo\Modules\Office365Integration\Graph;

use RuntimeException;
use Throwable;

/**
 * An error returned by Microsoft Graph (or a transport failure talking to it).
 */
class GraphException extends RuntimeException
{
    public function __construct(
        string $message,
        private readonly int $status = 0,
        private readonly ?string $errorCode = null,
        ?Throwable $previous = null,
    ) {
        parent::__construct($message, $status, $previous);
    }

    public function getStatus(): int
    {
        return $this->status;
    }

    public function getErrorCode(): ?string
    {
        return $this->errorCode;
    }

    public function isNotFound(): bool
    {
        return $this->status === 404 || $this->errorCode === 'ErrorItemNotFound';
    }

    /**
     * The delta token is no longer valid; a full re-sync is required.
     */
    public function isSyncStateInvalid(): bool
    {
        if ($this->status === 410) {
            return true;
        }

        return in_array(
            strtolower((string) $this->errorCode),
            ['syncstatenotfound', 'syncstateinvalid', 'resyncrequired', 'invaliddeltatoken'],
            true
        );
    }

    public function isAuthError(): bool
    {
        return $this->status === 401;
    }

    /**
     * Graph could not be reached at all (no HTTP response).
     */
    public function isTransportError(): bool
    {
        return $this->status === 0;
    }

    /**
     * Errors that concern the whole account rather than one record: stop the current feature run.
     */
    public function isFatalForRun(): bool
    {
        return $this->isAuthError() || $this->isTransportError() || $this->status === 403 || $this->status === 429 ||
            $this->status >= 500;
    }
}
