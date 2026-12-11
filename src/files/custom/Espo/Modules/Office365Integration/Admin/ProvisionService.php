<?php
/*
 * V5iD Office 365 Integration for EspoCRM
 * Copyright (C) 2026 V5iD, Inc.
 *
 * This program is free software: you can redistribute it and/or modify it under the terms of the
 * GNU Affero General Public License as published by the Free Software Foundation, either version 3
 * of the License, or (at your option) any later version. See the LICENSE file for details.
 */

namespace Espo\Modules\Office365Integration\Admin;

use Espo\Core\Exceptions\BadRequest;
use Espo\Core\Exceptions\Error;
use Espo\Core\Utils\Config;
use Espo\Core\Utils\Config\ApplicationConfig;
use Espo\Core\Utils\Config\ConfigWriter;
use Espo\Core\Utils\Crypt;
use Espo\Entities\OAuthProvider;
use Espo\Entities\ScheduledJob;
use Espo\Modules\Office365Integration\Calendar\EventMapper;
use Espo\Modules\Office365Integration\Entities\Office365Account;
use Espo\Modules\Office365Integration\OAuth\ProviderResolver;
use Espo\Modules\Office365Integration\Office365Config;
use Espo\Modules\Office365Integration\Sso\TenantValidator;
use Espo\ORM\EntityManager;
use Espo\Tools\OAuth\ConfigDataProvider as OAuthConfigDataProvider;
use GuzzleHttp\Client;
use GuzzleHttp\Exception\GuzzleException;
use JsonException;

/**
 * Administrator setup: creates/updates the built-in OAuth provider for the Entra ID app registration and,
 * optionally, fills EspoCRM's OIDC settings for Microsoft sign-in.
 */
class ProvisionService
{
    public const SCHEDULED_JOB = 'Office365Sync';

    /**
     * Sign-in policy defaults, written only when Microsoft sign-in is first configured for an app registration.
     */
    private const SSO_POLICY_DEFAULTS = [
        'oidcScopes' => ['profile', 'email'],
        'oidcUsernameClaim' => 'preferred_username',
        'oidcSync' => false,
        'oidcFallback' => true,
        'oidcAllowAdminUser' => false,
        'oidcAuthorizationPrompt' => 'select_account',
        'office365SsoTenantRestriction' => true,
    ];

    public function __construct(
        private EntityManager $entityManager,
        private Config $config,
        private ConfigWriter $configWriter,
        private ApplicationConfig $applicationConfig,
        private Crypt $crypt,
        private ProviderResolver $providerResolver,
        private Office365Config $office365Config,
        private OAuthConfigDataProvider $oAuthConfigDataProvider,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function getStatus(): array
    {
        $provider = $this->providerResolver->get();
        $clientId = $this->office365Config->getClientId();

        /** @var ?ScheduledJob $job */
        $job = $this->entityManager
            ->getRDBRepository(ScheduledJob::ENTITY_TYPE)
            ->where(['job' => self::SCHEDULED_JOB])
            ->findOne();

        return [
            // Without intl, Windows time zone names from Outlook cannot be converted (see EventMapper).
            'intlAvailable' => EventMapper::hasIntl(),
            'tenantId' => $this->office365Config->getTenantId(),
            'clientId' => $clientId,
            'providerId' => $provider?->getId(),
            'providerIsActive' => $provider?->isActive() ?? false,
            'hasClientSecret' => (bool) $provider?->getClientSecret(),
            'redirectUris' => [
                'connect' => $this->oAuthConfigDataProvider->getRedirectUri(),
                'signIn' => $this->applicationConfig->getSiteUrl() . '/oauth-callback.php',
            ],
            'scopes' => Office365Config::SCOPES,
            'ssoConfigured' => $clientId !== null &&
                strcasecmp((string) $this->config->get('oidcClientId'), $clientId) === 0,
            'ssoCreateUser' => (bool) $this->config->get('oidcCreateUser'),
            'authenticationMethod' => $this->config->get('authenticationMethod'),
            'scheduledJobStatus' => $job?->get('status'),
            'scheduledJobId' => $job?->getId(),
            'connectedCount' => $this->entityManager
                ->getRDBRepository(Office365Account::ENTITY_TYPE)
                ->where(['status' => Office365Account::STATUS_CONNECTED])
                ->count(),
            'errorCount' => $this->entityManager
                ->getRDBRepository(Office365Account::ENTITY_TYPE)
                ->where(['status' => Office365Account::STATUS_ERROR])
                ->count(),
        ];
    }

    /**
     * @param array{
     *     tenant?: mixed,
     *     clientId?: mixed,
     *     clientSecret?: mixed,
     *     configureSso?: mixed,
     *     ssoCreateUser?: mixed,
     * } $data
     * @return array<string, mixed>
     * @throws BadRequest
     * @throws Error
     */
    public function provision(array $data): array
    {
        $tenant = trim((string) ($data['tenant'] ?? ''));
        $clientId = strtolower(trim((string) ($data['clientId'] ?? '')));
        $clientSecret = (string) ($data['clientSecret'] ?? '');
        $configureSso = !empty($data['configureSso']);

        if ($tenant === '' || TenantValidator::isMultiTenantAlias($tenant)) {
            throw new BadRequest(
                "Enter your directory (tenant) ID or primary domain. 'common', 'organizations' and 'consumers' " .
                "are not allowed: the app registration must be single-tenant."
            );
        }

        if (!preg_match('/^[a-z0-9.\-]+$/i', $tenant)) {
            throw new BadRequest("Invalid tenant.");
        }

        if (!TenantValidator::isGuid($clientId)) {
            throw new BadRequest("The application (client) ID must be a GUID.");
        }

        $provider = $this->providerResolver->get();

        if (!$provider) {
            /** @var OAuthProvider $provider */
            $provider = $this->entityManager->getNewEntity(OAuthProvider::ENTITY_TYPE);
        }

        if ($clientSecret === '' && !$provider->getClientSecret()) {
            throw new BadRequest("A client secret is required.");
        }

        // A stored secret belongs to the app registration it was entered for.
        $clientChanged = $provider->getClientId() && strcasecmp((string) $provider->getClientId(), $clientId) !== 0;

        if ($clientSecret === '' && $clientChanged) {
            throw new BadRequest("The application (client) ID changed: enter the client secret of the new app.");
        }

        // Validate everything before anything is saved, so a rejected request leaves the configuration untouched.
        if ($configureSso) {
            $this->validateSso($clientId, $clientSecret);
        }

        $discovery = $this->discover($tenant);

        $provider->set([
            'name' => 'Microsoft 365',
            'isActive' => true,
            'clientId' => $clientId,
            'authorizationEndpoint' => $discovery['authorization_endpoint'],
            'tokenEndpoint' => $discovery['token_endpoint'],
            'authorizationPrompt' => 'select_account',
            'scopes' => Office365Config::SCOPES,
            'scopeSeparator' => ' ',
            'description' => 'Managed by the Microsoft 365 integration (Administration > Microsoft 365).',
        ]);

        if ($clientSecret !== '') {
            $provider->set('clientSecret', $this->crypt->encrypt($clientSecret));
        }

        $this->entityManager->saveEntity($provider);

        $this->configWriter->setMultiple([
            'office365TenantId' => $discovery['tenantId'],
            'office365ClientId' => $clientId,
            'office365OAuthProviderId' => $provider->getId(),
        ]);

        if ($configureSso) {
            $this->configureSso($discovery, $clientId, $clientSecret, !empty($data['ssoCreateUser']));
        }

        $this->configWriter->save();

        $this->ensureScheduledJob();

        return $this->getStatus();
    }

    /**
     * Fills EspoCRM's built-in OIDC settings for Entra ID. The authentication method itself is not switched: the
     * administrator does that under Administration > Authentication after testing.
     *
     * @param array<string, string> $discovery
     * @throws BadRequest
     */
    private function configureSso(array $discovery, string $clientId, string $clientSecret, bool $createUser): void
    {
        $sameApp = strcasecmp((string) $this->config->get('oidcClientId'), $clientId) === 0;

        // Connection values: always derived from the tenant and the app registration.
        $params = [
            'oidcClientId' => $clientId,
            'oidcAuthorizationEndpoint' => $discovery['authorization_endpoint'],
            'oidcTokenEndpoint' => $discovery['token_endpoint'],
            'oidcJwksEndpoint' => $discovery['jwks_uri'],
            'oidcUserInfoEndpoint' => null,
            'oidcJwtSignatureAlgorithmList' => ['RS256'],
            'oidcAuthorizationPkce' => true,
            'oidcLogoutUrl' => $discovery['end_session_endpoint'] !== '' ?
                $discovery['end_session_endpoint'] . '?post_logout_redirect_uri={siteUrl}' : null,
            'oidcCreateUser' => $createUser,
        ];

        // Policy choices: safe defaults on first setup only. Re-running the setup for the same app registration
        // keeps whatever the administrator chose since (e.g. allowing admins to sign in with Microsoft).
        foreach (self::SSO_POLICY_DEFAULTS as $name => $default) {
            if (!$sameApp || $this->config->get($name) === null) {
                $params[$name] = $default;
            }
        }

        if ($clientSecret !== '') {
            $params['oidcClientSecret'] = $clientSecret;
        }

        $this->configWriter->setMultiple($params);
    }

    /**
     * @throws BadRequest
     */
    private function validateSso(string $clientId, string $clientSecret): void
    {
        $sameApp = strcasecmp((string) $this->config->get('oidcClientId'), $clientId) === 0;

        if ($clientSecret === '' && !($sameApp && $this->config->get('oidcClientSecret'))) {
            throw new BadRequest("Enter the client secret to configure Microsoft sign-in.");
        }
    }

    /**
     * Resolves the tenant (GUID or domain) through the public OpenID discovery document. The tenant GUID is taken
     * from the issuer, so a domain is stored as its GUID (required for the sign-in tenant check).
     *
     * @return array<string, string>
     * @throws BadRequest
     * @throws Error
     */
    private function discover(string $tenant): array
    {
        $url = Office365Config::AUTHORITY . '/' . rawurlencode($tenant) . '/v2.0/.well-known/openid-configuration';

        try {
            $response = (new Client(['timeout' => 15, 'http_errors' => false]))->get($url);
        } catch (GuzzleException $e) {
            throw new Error("Could not reach Microsoft Entra ID: " . $e->getMessage());
        }

        if ($response->getStatusCode() === 400 || $response->getStatusCode() === 404) {
            throw new BadRequest("Microsoft Entra ID does not know the tenant '$tenant'.");
        }

        if ($response->getStatusCode() !== 200) {
            throw new Error("Microsoft Entra ID discovery failed (HTTP {$response->getStatusCode()}).");
        }

        try {
            $data = json_decode((string) $response->getBody(), true, 32, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw new Error("Invalid discovery document.");
        }

        $tenantId = TenantValidator::tenantFromIssuer((string) ($data['issuer'] ?? ''));

        foreach (['authorization_endpoint', 'token_endpoint', 'jwks_uri'] as $key) {
            if (empty($data[$key]) || !is_string($data[$key]) || !str_starts_with($data[$key], 'https://')) {
                throw new Error("Discovery document has no '$key'.");
            }
        }

        if (!$tenantId) {
            throw new Error("Could not determine the tenant ID from the discovery document.");
        }

        return [
            'tenantId' => strtolower($tenantId),
            'authorization_endpoint' => $data['authorization_endpoint'],
            'token_endpoint' => $data['token_endpoint'],
            'jwks_uri' => $data['jwks_uri'],
            'end_session_endpoint' => is_string($data['end_session_endpoint'] ?? null) ?
                $data['end_session_endpoint'] : '',
        ];
    }

    /**
     * Makes sure the scheduled job record exists and is active.
     */
    public function ensureScheduledJob(): void
    {
        /** @var ?ScheduledJob $job */
        $job = $this->entityManager
            ->getRDBRepository(ScheduledJob::ENTITY_TYPE)
            ->where(['job' => self::SCHEDULED_JOB])
            ->findOne();

        if ($job) {
            return;
        }

        $job = $this->entityManager->getNewEntity(ScheduledJob::ENTITY_TYPE);

        $job->set([
            'name' => 'Microsoft 365 Sync',
            'job' => self::SCHEDULED_JOB,
            'status' => 'Active',
            'scheduling' => '*/5 * * * *',
        ]);

        $this->entityManager->saveEntity($job);
    }
}
