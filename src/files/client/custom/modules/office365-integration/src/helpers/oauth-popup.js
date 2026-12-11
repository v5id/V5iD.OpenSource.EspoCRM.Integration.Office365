/*
 * V5iD Office 365 Integration for EspoCRM
 * Copyright (C) 2026 V5iD, Inc.
 *
 * This program is free software: you can redistribute it and/or modify it under the terms of the
 * GNU Affero General Public License as published by the Free Software Foundation, either version 3
 * of the License, or (at your option) any later version. See the LICENSE file for details.
 */

define('office365-integration:helpers/oauth-popup', [], () => {

    /**
     * Opens the Microsoft sign-in in a pop-up and waits until it lands on EspoCRM's own OAuth callback page
     * (same origin), then reads `code` and `state` from its URL.
     */
    return class OAuthPopup {

        /**
         * Must be called synchronously from a click handler, otherwise the pop-up is blocked.
         *
         * @return {?WindowProxy}
         */
        static open() {
            return window.open('about:blank', 'office365Connect', 'location=0,status=0,width=600,height=720');
        }

        /**
         * @param {WindowProxy} proxy
         * @param {string} url
         * @return {Promise<{code: string, state: string}>}
         */
        static run(proxy, url) {
            proxy.location.href = url;

            return new Promise((resolve, reject) => {
                const startedAt = Date.now();

                const finish = (fn, value) => {
                    window.clearInterval(interval);

                    if (!proxy.closed) {
                        proxy.close();
                    }

                    fn(value);
                };

                const interval = window.setInterval(() => {
                    if (proxy.closed) {
                        finish(reject, {reason: 'closed'});

                        return;
                    }

                    // Ten minutes, the server-side state lifetime.
                    if (Date.now() - startedAt > 600000) {
                        finish(reject, {reason: 'timeout'});

                        return;
                    }

                    let current;

                    try {
                        // Throws while the pop-up is on Microsoft's (cross-origin) pages.
                        current = proxy.location.href;
                    } catch (e) {
                        return;
                    }

                    if (!current || current === 'about:blank') {
                        return;
                    }

                    let parsed;

                    try {
                        parsed = new URL(current);
                    } catch (e) {
                        return;
                    }

                    if (parsed.origin !== window.location.origin) {
                        return;
                    }

                    const params = parsed.searchParams;
                    const error = params.get('error');

                    if (error) {
                        finish(reject, {
                            reason: 'error',
                            message: params.get('error_description') || params.get('errorDescription') || error,
                        });

                        return;
                    }

                    const code = params.get('code');
                    const state = params.get('state');

                    if (code && state) {
                        finish(resolve, {code: code, state: state});
                    }
                }, 300);
            });
        }
    };
});
