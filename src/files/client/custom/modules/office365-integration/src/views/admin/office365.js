/*
 * V5iD Office 365 Integration for EspoCRM
 * Copyright (C) 2026 V5iD, Inc.
 *
 * This program is free software: you can redistribute it and/or modify it under the terms of the
 * GNU Affero General Public License as published by the Free Software Foundation, either version 3
 * of the License, or (at your option) any later version. See the LICENSE file for details.
 */

define('office365-integration:views/admin/office365', ['views/settings/record/edit'], (SettingsEditRecordView) => {

    /**
     * Administration > Microsoft 365 Setup. Settings fields come from the 'office365' layout; the status panel
     * and the "Configure Microsoft 365" dialog talk to the module's admin API.
     */
    return class extends SettingsEditRecordView {

        layoutName = 'office365'

        /** @type {Record|null} */
        status = null

        setup() {
            super.setup();

            this.buttonList = [
                ...this.buttonList,
                {
                    name: 'office365Configure',
                    text: this.translate('Configure provider', 'labels', 'Office365'),
                    style: 'default',
                    onClick: () => this.actionOffice365Configure(),
                },
            ];

            this.wait(this.loadStatus());
        }

        async loadStatus() {
            this.status = await Espo.Ajax.getRequest('Office365/admin/status');
        }

        afterRender() {
            super.afterRender();

            this.renderStatus();
        }

        renderStatus() {
            if (!this.status || !this.element) {
                return;
            }

            this.element.querySelector('.office365-status')?.remove();

            const t = (label) => this.translate(label, 'labels', 'Office365');
            const s = this.status;

            const panel = document.createElement('div');
            panel.className = 'panel panel-default office365-status';

            const body = document.createElement('div');
            body.className = 'panel-body';
            panel.appendChild(body);

            const addRow = (label, value) => {
                const row = document.createElement('div');
                row.className = 'margin-bottom';

                const strong = document.createElement('strong');
                strong.textContent = label + ': ';
                row.appendChild(strong);

                const span = document.createElement('span');
                span.textContent = value === null || value === undefined || value === '' ? '—' : String(value);
                row.appendChild(span);

                body.appendChild(row);
            };

            addRow(t('Tenant'), s.tenantId);
            addRow(t('Client ID'), s.clientId);
            addRow(t('Status'), s.providerIsActive ? 'Active' : 'Not configured');
            addRow(t('Connected users'), s.connectedCount);
            addRow(t('Users needing reconnect'), s.errorCount);
            addRow(t('Scheduled job'), s.scheduledJobStatus);
            addRow('OIDC', s.ssoConfigured ?
                'Configured (authentication method: ' + (s.authenticationMethod || 'Espo') + ')' : 'Not configured');

            if (s.intlAvailable === false) {
                const warning = document.createElement('div');
                warning.className = 'alert alert-warning';
                warning.textContent = 'The PHP intl extension is not installed. Calendar sync still works, but ' +
                    'events are sent to Outlook with IANA time zone names and Outlook events in a Windows time zone ' +
                    'cannot be imported. Install php-intl and restart PHP.';
                body.appendChild(warning);
            }

            const uriTitle = document.createElement('div');
            uriTitle.innerHTML = '<strong></strong>';
            uriTitle.firstChild.textContent = t('Redirect URIs') + ' (Web platform):';
            body.appendChild(uriTitle);

            const uriList = document.createElement('ul');

            for (const uri of [s.redirectUris.connect, s.redirectUris.signIn]) {
                const li = document.createElement('li');
                const code = document.createElement('code');
                code.textContent = uri;
                li.appendChild(code);
                uriList.appendChild(li);
            }

            body.appendChild(uriList);

            const scopeTitle = document.createElement('div');
            scopeTitle.innerHTML = '<strong></strong>';
            scopeTitle.firstChild.textContent = t('Required permissions') + ':';
            body.appendChild(scopeTitle);

            const scopes = document.createElement('p');
            const scopeCode = document.createElement('code');
            scopeCode.textContent = (s.scopes || []).join(' ');
            scopes.appendChild(scopeCode);
            body.appendChild(scopes);

            const container = this.element.querySelector('.record') || this.element;
            const firstPanel = container.querySelector('.panel');

            if (firstPanel && firstPanel.parentNode) {
                firstPanel.parentNode.insertBefore(panel, firstPanel);
            } else {
                container.appendChild(panel);
            }
        }

        async actionOffice365Configure() {
            const view = await this.createView('office365Provision', 'office365-integration:views/admin/provision-modal', {
                status: this.status,
            });

            this.listenToOnce(view, 'done', async status => {
                this.status = status;
                this.renderStatus();

                Espo.Ui.success(this.translate('provisioned', 'messages', 'Office365'));

                if (status.ssoConfigured) {
                    Espo.Ui.notify(this.translate('ssoNext', 'messages', 'Office365'), 'info', 12000, {closeButton: true});
                }
            });

            await view.render();
        }
    };
});
