<?php
/*
 * V5iD Office 365 Integration for EspoCRM
 * Copyright (C) 2026 V5iD, Inc.
 *
 * This program is free software: you can redistribute it and/or modify it under the terms of the
 * GNU Affero General Public License as published by the Free Software Foundation, either version 3
 * of the License, or (at your option) any later version. See the LICENSE file for details.
 */

namespace Espo\Modules\Office365Integration\OAuth;

/**
 * RFC 7636 helpers.
 */
final class Pkce
{
    public static function createVerifier(): string
    {
        return self::base64Url(random_bytes(48));
    }

    public static function challenge(string $verifier): string
    {
        return self::base64Url(hash('sha256', $verifier, true));
    }

    public static function createState(): string
    {
        return bin2hex(random_bytes(24));
    }

    public static function hashState(string $state): string
    {
        return hash('sha256', $state);
    }

    private static function base64Url(string $bytes): string
    {
        return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
    }
}
