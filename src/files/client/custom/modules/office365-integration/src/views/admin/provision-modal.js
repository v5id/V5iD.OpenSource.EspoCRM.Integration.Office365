/*
 * V5iD Office 365 Integration for EspoCRM
 * Copyright (C) 2026 V5iD, Inc.
 *
 * This program is free software: you can redistribute it and/or modify it under the terms of the
 * GNU Affero General Public License as published by the Free Software Foundation, either version 3
 * of the License, or (at your option) any later version. See the LICENSE file for details.
 */

define('office365-integration:views/admin/provision-modal', ['views/modal'], (ModalView) => {

    return class extends ModalView {

        className = 'dialog dialog-record'

        // language=Handlebars
        templateContent = `
            <p class="text-muted">{{translate 'singleTenant' category='messages' scope='Office365'}}</p>

            <div class="form-group">
                <label class="control-label">{{translate 'Tenant' scope='Office365'}}</label>
                <input type="text" class="form-control" data-name="tenant" value="{{tenant}}"
                    autocomplete="off" spellcheck="false" placeholder="contoso.onmicrosoft.com">
            </div>

            <div class="form-group">
                <label class="control-label">{{translate 'Client ID' scope='Office365'}}</label>
                <input type="text" class="form-control" data-name="clientId" value="{{clientId}}"
                    autocomplete="off" spellcheck="false" placeholder="00000000-0000-0000-0000-000000000000">
            </div>

            <div class="form-group">
                <label class="control-label">{{translate 'Client Secret' scope='Office365'}}</label>
                <input type="password" class="form-control" data-name="clientSecret" autocomplete="new-password">
                {{#if hasClientSecret}}
                    <div class="text-muted small">{{translate 'secretKept' category='messages' scope='Office365'}}</div>
                {{/if}}
            </div>

            <div class="checkbox">
                <label>
                    <input type="checkbox" data-name="configureSso" {{#if ssoConfigured}}checked{{/if}}>
                    {{translate 'Configure Microsoft sign-in' scope='Office365'}}
                </label>
            </div>

            <div class="checkbox">
                <label>
                    <input type="checkbox" data-name="ssoCreateUser" {{#if ssoCreateUser}}checked{{/if}}>
                    {{translate 'Create users on first sign-in' scope='Office365'}}
                </label>
            </div>
        `

        setup() {
            this.headerText = this.translate('Configure provider', 'labels', 'Office365');

            this.buttonList = [
                {name: 'save', label: 'Save', style: 'primary', onClick: () => this.actionSave()},
                {name: 'cancel', label: 'Cancel'},
            ];
        }

        data() {
            const status = this.options.status || {};

            return {
                tenant: status.tenantId || '',
                clientId: status.clientId || '',
                hasClientSecret: !!status.hasClientSecret,
                ssoConfigured: !!status.ssoConfigured,
                ssoCreateUser: !!status.ssoCreateUser,
            };
        }

        async actionSave() {
            const value = name => this.element.querySelector(`[data-name="${name}"]`);

            const data = {
                tenant: value('tenant').value.trim(),
                clientId: value('clientId').value.trim(),
                clientSecret: value('clientSecret').value,
                configureSso: value('configureSso').checked,
                ssoCreateUser: value('ssoCreateUser').checked,
            };

            if (!data.tenant || !data.clientId) {
                Espo.Ui.error(this.translate('fieldIsRequired', 'messages').replace('{field}',
                    !data.tenant ?
                        this.translate('Tenant', 'labels', 'Office365') :
                        this.translate('Client ID', 'labels', 'Office365')
                ));

                return;
            }

            this.disableButton('save');
            Espo.Ui.notifyWait();

            let status;

            try {
                status = await Espo.Ajax.postRequest('Office365/admin/provision', data);
            } catch (e) {
                this.enableButton('save');

                return;
            }

            Espo.Ui.notify(false);

            this.trigger('done', status);
            this.close();
        }
    };
});
