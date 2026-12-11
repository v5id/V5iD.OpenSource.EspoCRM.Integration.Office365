/*
 * V5iD Office 365 Integration for EspoCRM
 * Copyright (C) 2026 V5iD, Inc.
 *
 * This program is free software: you can redistribute it and/or modify it under the terms of the
 * GNU Affero General Public License as published by the Free Software Foundation, either version 3
 * of the License, or (at your option) any later version. See the LICENSE file for details.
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
