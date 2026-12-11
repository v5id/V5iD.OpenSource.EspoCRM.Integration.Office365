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

use Espo\Entities\OAuthProvider;
use Espo\Modules\Office365Integration\Office365Config;
use Espo\ORM\EntityManager;

/**
 * Resolves the built-in OAuth provider record that holds the Entra ID app registration.
 */
class ProviderResolver
{
    public function __construct(
        private EntityManager $entityManager,
        private Office365Config $config,
    ) {}

    public function get(): ?OAuthProvider
    {
        $id = $this->config->getProviderId();

        if (!$id) {
            return null;
        }

        /** @var ?OAuthProvider */
        return $this->entityManager->getEntityById(OAuthProvider::ENTITY_TYPE, $id);
    }

    public function getActive(): ?OAuthProvider
    {
        $provider = $this->get();

        if (!$provider || !$provider->isActive()) {
            return null;
        }

        return $provider;
    }
}
