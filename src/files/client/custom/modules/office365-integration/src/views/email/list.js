/*
 * V5iD Office 365 Integration for EspoCRM
 * Copyright (C) 2026 V5iD
 * License: GNU AGPL v3 or later. See the LICENSE file.
 */

/**
 * EspoCRM's Email list, with two changes to the folder panel:
 * - the folders are shown as a collapsible tree (see views/email-folder/list-side);
 * - the panel scrolls on its own. EspoCRM pins the panel while the page scrolls and moves it with the page, so a
 *   folder list longer than the email list could not be scrolled to the end. Here the panel is as tall as the window
 *   below it and has its own scroll bar; it is still pinned while the email list scrolls.
 */
define('office365-integration:views/email/list', ['views/email/list'], (Dep) => {

    return class extends Dep {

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
