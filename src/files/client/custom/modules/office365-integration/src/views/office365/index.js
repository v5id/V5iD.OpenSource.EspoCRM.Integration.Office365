/*
 * V5iD Office 365 Integration for EspoCRM
 * Copyright (C) 2026 V5iD, Inc.
 *
 * This program is free software: you can redistribute it and/or modify it under the terms of the
 * GNU Affero General Public License as published by the Free Software Foundation, either version 3
 * of the License, or (at your option) any later version. See the LICENSE file for details.
 */

define('office365-integration:views/office365/index', ['view', 'office365-integration:helpers/oauth-popup'],
(View, OAuthPopup) => {

    return class extends View {

        // language=Handlebars
        templateContent = `
            <div class="page-header"><h3>{{translate 'Microsoft 365' scope='Office365'}}</h3></div>

            {{#if isLoading}}
                <div class="panel panel-default"><div class="panel-body">{{translate 'Loading...'}}</div></div>
            {{else}}
            {{#unless isConfigured}}
                <div class="panel panel-default"><div class="panel-body">
                    {{translate 'notConfigured' category='messages' scope='Office365'}}
                    {{#if hasConnection}}
                        <p style="margin-top: 12px;">
                            <button class="btn btn-danger" data-action="disconnect">{{translate 'Disconnect' scope='Office365'}}</button>
                        </p>
                    {{/if}}
                </div></div>
            {{else}}
                <div class="panel panel-default">
                    <div class="panel-heading"><h4 class="panel-title">{{translate 'Status' scope='Office365'}}</h4></div>
                    <div class="panel-body">
                        {{#if isConnected}}
                            <p>
                                <span class="label label-success label-md">{{statusText}}</span>
                                &nbsp;{{translate 'Connected as' scope='Office365'}} <strong>{{msEmail}}</strong>
                                {{#if msDisplayName}}({{msDisplayName}}){{/if}}
                            </p>
                        {{else}}
                            {{#if isError}}
                                <p><span class="label label-danger label-md">{{statusText}}</span>
                                &nbsp;{{translate 'reconnectRequired' category='messages' scope='Office365'}}</p>
                            {{else}}
                                <p><span class="label label-default label-md">{{translate 'Not connected' scope='Office365'}}</span></p>
                            {{/if}}
                        {{/if}}

                        <p class="text-muted">
                            {{translate 'Last sync' scope='Office365'}}: {{#if lastSyncAt}}{{lastSyncAt}}{{else}}{{translate 'Never' scope='Office365'}}{{/if}}
                        </p>

                        {{#if lastError}}
                            <pre class="text-danger" style="white-space: pre-wrap;">{{lastError}}</pre>
                        {{/if}}

                        <div class="btn-group">
                            {{#if isConnected}}
                                <button class="btn btn-default" data-action="syncNow">{{translate 'Sync Now' scope='Office365'}}</button>
                                <button class="btn btn-default" data-action="connect">{{translate 'Reconnect' scope='Office365'}}</button>
                            {{else}}
                                <button class="btn btn-primary" data-action="connect">{{translate 'Connect' scope='Office365'}}</button>
                            {{/if}}
                            {{#if hasConnection}}
                                <button class="btn btn-danger" data-action="disconnect">{{translate 'Disconnect' scope='Office365'}}</button>
                            {{/if}}
                        </div>
                    </div>
                </div>

                <div class="panel panel-default">
                    <div class="panel-heading"><h4 class="panel-title">{{translate 'What to sync' scope='Office365'}}</h4></div>
                    <div class="panel-body">
                        {{#each features}}
                            <div class="checkbox">
                                <label>
                                    <input type="checkbox" data-feature="{{attribute}}" {{#if checked}}checked{{/if}}>
                                    <strong>{{label}}</strong>
                                </label>
                                <div class="text-muted small" style="margin-left: 20px;">{{help}}</div>
                            </div>
                        {{/each}}

                        {{#if mailAllowed}}
                            <div class="form-group" style="max-width: 260px; margin-top: 12px;">
                                <label class="control-label">{{translate 'Import mail since' scope='Office365'}}</label>
                                <input type="date" class="form-control" data-name="mailFetchSince" value="{{mailFetchSince}}">
                            </div>
                        {{/if}}

                        <button class="btn btn-primary" data-action="save">{{translate 'Save' scope='Office365'}}</button>
                    </div>
                </div>
            {{/unless}}
            {{/if}}
        `

        isLoading = true

        /** @type {Record|null} */
        payload = null

        data() {
            if (this.isLoading || !this.payload) {
                return {isLoading: true};
            }

            const p = this.payload;
            const account = p.account || {};
            const allowed = p.allowedFeatures || [];

            const featureDefs = [
                ['syncMail', 'Mail', 'mailHelp'],
                ['syncCalendar', 'Calendar', 'calendarHelp'],
                ['syncContacts', 'Contacts', 'contactsHelp'],
            ];

            const features = featureDefs
                .filter(([, feature]) => allowed.includes(feature))
                .map(([attribute, feature, help]) => ({
                    attribute: attribute,
                    label: this.translate(feature, 'labels', 'Office365'),
                    help: this.translate(help, 'messages', 'Office365')
                        .replace('{folder}', p.contactFolderName || 'EspoCRM'),
                    checked: !!account[attribute],
                }));

            return {
                isLoading: false,
                isConfigured: p.isConfigured,
                isConnected: account.status === 'Connected',
                // Any stored connection (also one in Error) can be removed, even if sync cannot run.
                hasConnection: !!account.status && account.status !== 'Disconnected',
                isError: account.status === 'Error',
                statusText: account.status ?
                    this.getLanguage().translateOption(account.status, 'status', 'Office365Account') : '',
                msEmail: account.msEmail,
                msDisplayName: account.msDisplayName,
                lastSyncAt: account.lastSyncAt ? this.getDateTime().toDisplay(account.lastSyncAt) : null,
                lastError: account.lastError,
                features: features,
                mailAllowed: allowed.includes('Mail'),
                mailFetchSince: account.mailFetchSince || '',
            };
        }

        setup() {
            this.addActionHandler('connect', () => this.actionConnect());
            this.addActionHandler('disconnect', () => this.actionDisconnect());
            this.addActionHandler('syncNow', () => this.actionSyncNow());
            this.addActionHandler('save', () => this.actionSave());

            this.wait(this.load());
        }

        async load() {
            this.payload = await Espo.Ajax.getRequest('Office365/account');
            this.isLoading = false;
        }

        async reload() {
            await this.load();
            await this.reRender();
        }

        async actionConnect() {
            // Open synchronously in the click handler so that the browser does not block it.
            const proxy = OAuthPopup.open();

            if (!proxy) {
                Espo.Ui.error(this.translate('popupBlocked', 'messages', 'Office365'));

                return;
            }

            let url;

            try {
                url = (await Espo.Ajax.postRequest('Office365/authorize')).url;
            } catch (e) {
                proxy.close();

                return;
            }

            let result;

            try {
                result = await OAuthPopup.run(proxy, url);
            } catch (e) {
                if (e && e.reason === 'error') {
                    Espo.Ui.error(e.message, true);
                }

                return;
            }

            Espo.Ui.notifyWait();

            try {
                await Espo.Ajax.postRequest('Office365/connect', result);
            } catch (e) {
                return;
            }

            Espo.Ui.success(this.translate('connected', 'messages', 'Office365'));

            await this.reload();
        }

        actionDisconnect() {
            this.confirm(this.translate('confirmDisconnect', 'messages', 'Office365'), async () => {
                Espo.Ui.notifyWait();

                await Espo.Ajax.deleteRequest('Office365/connect');

                Espo.Ui.success(this.translate('disconnected', 'messages', 'Office365'));

                await this.reload();
            });
        }

        async actionSyncNow() {
            await Espo.Ajax.postRequest('Office365/sync');

            Espo.Ui.success(this.translate('syncQueued', 'messages', 'Office365'));
        }

        async actionSave() {
            const data = {};

            this.element.querySelectorAll('input[data-feature]').forEach(input => {
                data[input.dataset.feature] = input.checked;
            });

            const since = this.element.querySelector('input[data-name="mailFetchSince"]');

            if (since) {
                data.mailFetchSince = since.value || null;
            }

            Espo.Ui.notifyWait();

            const account = await Espo.Ajax.putRequest('Office365/account', data);

            this.payload.account = account;

            Espo.Ui.success(this.translate('Saved'));

            await this.reRender();
        }
    };
});
