<?php
/*
 * V5iD Office 365 Integration for EspoCRM
 * Copyright (C) 2026 V5iD
 *
 * This program is free software: you can redistribute it and/or modify it under the terms of the
 * GNU Affero General Public License as published by the Free Software Foundation, either version 3
 * of the License, or (at your option) any later version. See the LICENSE file for details.
 */

namespace Espo\Modules\Office365Integration\Graph;

use Espo\Core\Field\DateTime;
use Espo\Modules\Office365Integration\Entities\Office365Account;
use Espo\Tools\OAuth\Exceptions\OAuthException;
use Espo\Tools\OAuth\Tokens;
use Espo\Tools\OAuth\TokensProvider;

/**
 * Creates Graph clients that obtain tokens through EspoCRM's built-in OAuth token storage, which encrypts
 * tokens at rest and refreshes them under a row lock.
 */
class GraphClientFactory
{
    private const REUSE_LEAD_SECONDS = 120;

    public function __construct(
        private TokensProvider $tokensProvider,
    ) {}

    public function create(Office365Account $account): GraphClient
    {
        $oAuthAccountId = $account->getOAuthAccountId();

        if (!$oAuthAccountId) {
            throw new AuthException("Microsoft 365 account is not connected.");
        }

        return $this->createForOAuthAccount($oAuthAccountId);
    }

    public function createForOAuthAccount(string $oAuthAccountId): GraphClient
    {
        /** @var ?Tokens $tokens */
        $tokens = null;

        $provider = function () use ($oAuthAccountId, &$tokens): string {
            if ($tokens instanceof Tokens && !$this->isExpiring($tokens)) {
                return $tokens->getAccessToken();
            }

            try {
                $tokens = $this->tokensProvider->get($oAuthAccountId);
            } catch (OAuthException $e) {
                throw new AuthException(
                    "Could not obtain a Microsoft 365 access token: " . $e->getMessage(),
                    0,
                    $e
                );
            }

            return $tokens->getAccessToken();
        };

        return new GraphClient($provider);
    }

    private function isExpiring(Tokens $tokens): bool
    {
        $expiresAt = $tokens->getExpiresAt();

        if (!$expiresAt) {
            return false;
        }

        return $expiresAt->isLessThan(DateTime::createNow()->addSeconds(self::REUSE_LEAD_SECONDS));
    }
}
