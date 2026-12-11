/*
 * V5iD Office 365 Integration for EspoCRM
 * Copyright (C) 2026 V5iD
 * License: GNU AGPL v3 or later. See the LICENSE file.
 */

/**
 * The Email list with the folder panel shown as a collapsible tree (see views/email-folder/list-side). Everything else
 * is EspoCRM's own list view.
 */
define('office365-integration:views/email/list', ['views/email/list'], (Dep) => {

    return class extends Dep {

        createView(key, viewName, options, callback) {
            if (key === 'folders' && viewName === 'views/email-folder/list-side') {
                viewName = 'office365-integration:views/email-folder/list-side';
            }

            return super.createView(key, viewName, options, callback);
        }
    };
});
