/*
 * V5iD Office 365 Integration for EspoCRM
 * Copyright (C) 2026 V5iD
 * License: GNU AGPL v3 or later. See the LICENSE file.
 */

define('office365-integration:controllers/office365', ['controller'], (Controller) => {

    return class extends Controller {

        defaultAction = 'index'

        checkAccess() {
            return !this.getUser().isPortal();
        }

        // noinspection JSUnusedGlobalSymbols
        actionIndex() {
            this.main('office365-integration:views/office365/index', {});
        }
    };
});
