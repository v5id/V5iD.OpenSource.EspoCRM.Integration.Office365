/*
 * V5iD Office 365 Integration for EspoCRM
 * Copyright (C) 2026 V5iD, Inc.
 *
 * This program is free software: you can redistribute it and/or modify it under the terms of the
 * GNU Affero General Public License as published by the Free Software Foundation, either version 3
 * of the License, or (at your option) any later version. See the LICENSE file for details.
 */

/**
 * EspoCRM's Email list, with three changes:
 * - the folders are shown as a collapsible tree (see views/email-folder/list-side);
 * - the folder panel scrolls on its own. EspoCRM pins the panel while the page scrolls and moves it with the page, so a
 *   folder list longer than the email list could not be scrolled to the end. Here the panel is as tall as the window
 *   below it and has its own scroll bar; it is still pinned while the email list scrolls;
 * - the page follows Outlook within seconds. Every POLL_SECONDS while the tab is visible it asks
 *   Office365/mailRevision?check=1, which checks the mailbox for changes in Outlook and, if there are any, runs the
 *   mail sync right away (see Api/GetMailRevision). When the sync changed the user's mail (imported, moved, deleted,
 *   read or unread), the list is reloaded in place (and with it the unread counts), and the folder panel when the
 *   folders changed. A refresh waits while emails are selected or a dialog is open, so it never gets in the user's
 *   way, and is recorded only once the list has reloaded, so a failed reload is retried. The first request only
 *   reads the baseline; if the mail changed after the page started loading, the list is reloaded once. Each check is
 *   logged to the browser console (verbose level) as "[Microsoft 365]".
 */
define('office365-integration:views/email/list', ['views/email/list'], (Dep) => {

    const POLL_SECONDS = 15;
    const LOG_PREFIX = '[Microsoft 365]';
    /** A change this close to the start of the page load may have come before or after the list was read. */
    const BASELINE_MARGIN_SECONDS = 2;

    return class extends Dep {

        setup() {
            // Before EspoCRM's setup starts loading the list: everything the sync changed earlier is in it.
            this.o365LoadStartedAt = Date.now();

            super.setup();

            /**
             * The revision the shown list reflects; null until the first answer (the baseline).
             * @type {?number}
             */
            this.o365Revision = null;
            /** @type {?string} */
            this.o365Folders = null;
            /** @type {?number} */
            this.o365Timer = null;
            this.o365Busy = false;
            this.o365Removed = false;

            this.o365OnVisibility = () => {
                if (document.visibilityState === 'visible') {
                    this.o365Poll();
                }
            };

            document.addEventListener('visibilitychange', this.o365OnVisibility);

            this.o365Timer = window.setInterval(() => this.o365Poll(), POLL_SECONDS * 1000);

            this.once('remove', () => {
                this.o365Removed = true;
                window.clearInterval(this.o365Timer);
                document.removeEventListener('visibilitychange', this.o365OnVisibility);
            });

            this.o365Poll();
        }

        /**
         * @private
         */
        o365Poll() {
            if (this.o365Busy || this.o365Removed || document.visibilityState !== 'visible') {
                return;
            }

            this.o365Busy = true;

            // The first request only reads the baseline: a check could sync, and the page could not tell whether its
            // list was read before or after that.
            const isBaseline = this.o365Revision === null;

            Espo.Ajax.getRequest('Office365/mailRevision', isBaseline ? {} : {check: 1})
                .then(data => {
                    data = data || {};

                    console.debug(LOG_PREFIX, 'mail check:', data.check, '· revision', data.revision,
                        '(page has', this.o365Revision + ')');

                    return this.o365Apply(data);
                })
                .catch(xhr => {
                    // Not worth a message: tried again at the next poll.
                    if (xhr) {
                        xhr.errorIsHandled = true;
                    }

                    console.debug(LOG_PREFIX, 'mail check failed:', xhr && xhr.status);
                })
                .finally(() => this.o365Busy = false);
        }

        /**
         * @private
         * @param {{revision?: ?number, changedAgo?: ?number, folders?: string}} data
         * @return {Promise|undefined}
         */
        o365Apply(data) {
            if (data.revision == null) {
                // No connection: nothing to follow.
                return;
            }

            if (this.o365Revision === null) {
                return this.o365ApplyBaseline(data);
            }

            const revisionChanged = data.revision !== this.o365Revision;
            const foldersChanged = !!data.folders && data.folders !== this.o365Folders;

            if (!revisionChanged && !foldersChanged) {
                return;
            }

            if (this.o365UserIsBusy()) {
                // Nothing is recorded, so the next poll tries again.
                console.debug(LOG_PREFIX, 'refresh waits: emails selected or a dialog is open');

                return;
            }

            console.info(LOG_PREFIX, 'mail changed in Outlook: refreshing the list');

            return this.o365Refresh(data, foldersChanged);
        }

        /**
         * The first answer. The list on screen was read after o365LoadStartedAt; if the revision last changed after that
         * (or so close to it that the order is unclear), the list may predate the change and is reloaded once. Both
         * durations are measured on one clock each (the server's age of the change, the browser's age of the page), so
         * clock differences between them do not matter.
         *
         * @private
         * @param {{revision: number, changedAgo?: ?number, folders?: string}} data
         * @return {Promise|undefined}
         */
        o365ApplyBaseline(data) {
            const pageAge = (Date.now() - this.o365LoadStartedAt) / 1000;
            const mayPredate = data.changedAgo != null && data.changedAgo <= pageAge + BASELINE_MARGIN_SECONDS;

            if (!mayPredate) {
                this.o365Revision = data.revision;
                this.o365Folders = data.folders ?? null;

                return;
            }

            if (this.o365UserIsBusy()) {
                // As for any other refresh. The baseline stays unrecorded, so the next poll asks again; both ages grow
                // by the same amount, so it still finds the list may be stale and refreshes once the user is done.
                console.debug(LOG_PREFIX, 'refresh waits: emails selected or a dialog is open');

                return;
            }

            console.debug(LOG_PREFIX, 'mail changed while the page was loading: refreshing the list');

            // Folders too: the panel may have been read before the change as well.
            return this.o365Refresh(data, this.hasView('folders'));
        }

        /**
         * Reload the list (and the folder panel), then record the revision. Recorded only after the list reloaded: if
         * it fails, the next poll still sees the change and tries again.
         *
         * @private
         * @param {{revision: number, folders?: string}} data
         * @param {boolean} reloadFolders
         * @return {Promise}
         */
        o365Refresh(data, reloadFolders) {
            if (reloadFolders && this.hasView('folders')) {
                this.clearView('folders');
                this.loadFolders();
            }

            return this.o365ReloadList()
                .then(() => {
                    this.o365Revision = data.revision;
                    this.o365Folders = data.folders ?? this.o365Folders;
                })
                .catch(() => {
                    console.debug(LOG_PREFIX, 'the list could not be reloaded: trying again at the next poll');
                });
        }

        /**
         * Emails selected or a dialog open: a refresh now would get in the way.
         *
         * @private
         * @return {boolean}
         */
        o365UserIsBusy() {
            const recordView = this.getRecordView && this.getRecordView();

            if (recordView && recordView.checkedList && recordView.checkedList.length) {
                return true;
            }

            return !!document.querySelector('.modal.in, .modal.show');
        }

        /**
         * Reload the list in place: same folder, filter and page, and as many emails as are shown (after "Show more").
         *
         * @private
         * @return {Promise}
         */
        o365ReloadList() {
            const collection = this.collection;
            const maxSize = collection.maxSize;
            const shown = Math.max(collection.length, maxSize);

            return collection.fetch({maxSize: shown})
                .then(
                    () => {
                        collection.maxSize = maxSize;
                    },
                    xhr => {
                        collection.maxSize = maxSize;

                        // EspoCRM would show an error; the reload is retried quietly instead.
                        if (xhr) {
                            xhr.errorIsHandled = true;
                        }

                        throw xhr;
                    }
                );
        }

        createView(key, viewName, options, callback) {
            if (key === 'folders' && viewName === 'views/email-folder/list-side') {
                viewName = 'office365-integration:views/email-folder/list-side';
            }

            return super.createView(key, viewName, options, callback);
        }

        initStickableFolders() {
            const $window = $(window);
            const $list = this.$el.find('.list-container');
            const $container = this.$el.find('.folders-container');
            const $left = this.$el.find('.left-container').first();

            if (!$container.length || !$list.length) {
                return;
            }

            const themeManager = this.getThemeManager();
            const factor = themeManager.getFontSizeFactor();

            const offset = themeManager.getParam('navbarHeight') * factor +
                (themeManager.getParam('buttonsContainerHeight') || 47) * factor;

            const content = document.getElementById('content');
            const bottomSpace = content ? parseInt(window.getComputedStyle(content).paddingBottom, 10) || 0 : 0;

            const isSmallScreen = () => $(window.document).width() < themeManager.getParam('screenWidthXs');

            const getOffsetTop = element => {
                let value = 0;

                for (let el = element; el; el = el.offsetParent) {
                    value += !isNaN(el.offsetTop) ? el.offsetTop : 0;
                }

                return value - offset;
            };

            const control = () => {
                if (isSmallScreen()) {
                    // Phones: the panel sits above the list, as in EspoCRM.
                    $container
                        .removeClass('sticked')
                        .width('')
                        .css({maxHeight: '', overflowY: '', overscrollBehavior: ''});

                    return;
                }

                if (this.stickableTop === null) {
                    this.stickableTop = getOffsetTop($list.get(0));
                }

                const sticked = $window.scrollTop() > this.stickableTop;

                $container
                    .toggleClass('sticked', sticked)
                    .width(sticked ? $left.outerWidth(true) : '');

                // From the panel's top to the bottom of the window. Scrolling inside the panel does not scroll the
                // page (overscroll-behavior), so the list stays where it is.
                const top = Math.max(0, $container.get(0).getBoundingClientRect().top);
                const maxHeight = Math.max(150, window.innerHeight - top - bottomSpace);

                $container.css({
                    maxHeight: maxHeight + 'px',
                    overflowY: 'auto',
                    overscrollBehavior: 'contain',
                });
            };

            this.stickableTop = null;

            $window.off('resize.email-folders').on('resize.email-folders', () => control());
            $window.off('scroll.email-folders').on('scroll.email-folders', () => control());

            control();
        }
    };
});
