/*
 * V5iD Office 365 Integration for EspoCRM
 * Copyright (C) 2026 V5iD, Inc.
 *
 * This program is free software: you can redistribute it and/or modify it under the terms of the
 * GNU Affero General Public License as published by the Free Software Foundation, either version 3
 * of the License, or (at your option) any later version. See the LICENSE file for details.
 */

/**
 * EspoCRM's email folder panel, with the user's own folders shown as a tree that collapses and expands like Outlook's.
 *
 * EspoCRM folders are flat. A folder whose name is "Parent / Child" is shown under the folder named "Parent" (the
 * Microsoft 365 sync names mirrored Outlook subfolders that way, and creates every level), with only "Child" as its
 * label. Folders are collapsed by default; the folder being viewed and its parents are expanded. What a user expands is
 * remembered in their browser. A collapsed folder shows the unread count of everything inside it.
 *
 * Only the markup is rearranged after EspoCRM renders it, so selecting, unread counts and dragging emails onto
 * folders work as before. Folders without " / " in their name look exactly as before.
 */
define('office365-integration:views/email-folder/list-side', ['views/email-folder/list-side'], (Dep) => {

    const SEPARATOR = ' / ';
    const INDENT_PX = 14;
    const STORAGE_KEY = 'office365-integration:email-folder-tree:expanded';

    return class extends Dep {

        setup() {
            super.setup();

            /** @type {Set<string>} */
            this.expandedIds = new Set(this.loadExpanded());
            /** @type {Object<string, {id: string, parentId: ?string, childIds: string[], depth: number}>} */
            this.nodes = {};
        }

        afterRender() {
            super.afterRender && super.afterRender();

            this.buildTree();
        }

        renderCounts() {
            super.renderCounts();

            this.renderRolledUpCounts();
        }

        /**
         * @private
         * @return {string[]}
         */
        loadExpanded() {
            try {
                const value = JSON.parse(window.localStorage.getItem(this.storageKey()) || '[]');

                return Array.isArray(value) ? value : [];
            } catch (e) {
                return [];
            }
        }

        /**
         * @private
         */
        saveExpanded() {
            try {
                window.localStorage.setItem(this.storageKey(), JSON.stringify([...this.expandedIds]));
            } catch (e) {
                // Storage unavailable (e.g. private mode): expansion is kept for this page only.
            }
        }

        /**
         * @private
         */
        storageKey() {
            return STORAGE_KEY + ':' + this.getUser().id;
        }

        /**
         * The user's own folders (not the system folders, not group folders), in EspoCRM's order.
         *
         * @private
         * @return {{id: string, name: string}[]}
         */
        getOwnFolders() {
            const system = ['all', 'inbox', 'important', 'sent', 'drafts', 'archive', 'trash'];

            return this.collection.models
                .filter(model => !system.includes(model.id) && !model.id.startsWith('group:'))
                .map(model => ({id: model.id, name: String(model.get('name') || '')}));
        }

        /**
         * @private
         */
        buildTree() {
            const folders = this.getOwnFolders();
            const idByName = {};

            folders.forEach(folder => idByName[folder.name] = folder.id);

            this.nodes = {};

            folders.forEach(folder => {
                const cut = folder.name.lastIndexOf(SEPARATOR);
                const parentId = cut > 0 ? (idByName[folder.name.substring(0, cut)] || null) : null;

                this.nodes[folder.id] = {
                    id: folder.id,
                    parentId: parentId !== folder.id ? parentId : null,
                    childIds: [],
                    depth: 0,
                    label: cut > 0 && parentId ? folder.name.substring(cut + SEPARATOR.length) : folder.name,
                };
            });

            folders.forEach(folder => {
                const node = this.nodes[folder.id];

                if (node.parentId) {
                    this.nodes[node.parentId].childIds.push(folder.id);
                }
            });

            const roots = folders.map(f => this.nodes[f.id]).filter(node => !node.parentId);

            if (roots.length === folders.length) {
                // No nesting: leave EspoCRM's list exactly as it is.
                return;
            }

            // Depth-first order: each folder right after its parent.
            const ordered = [];
            const visit = (node, depth) => {
                node.depth = depth;
                ordered.push(node);
                node.childIds.forEach(id => visit(this.nodes[id], depth + 1));
            };

            roots.forEach(node => visit(node, 0));

            // The folder being viewed is always visible.
            for (let id = this.nodes[this.selectedFolderId]?.parentId; id; id = this.nodes[id].parentId) {
                this.expandedIds.add(id);
            }

            const $items = ordered.map(node => this.$el.find(`li.list-group-item[data-id="${node.id}"]`));

            if ($items.some($item => !$item.length)) {
                return;
            }

            // Re-insert the user's folders in tree order where the first of them was.
            const $anchor = $('<li>').insertBefore($items.reduce(($first, $item) =>
                $item.index() < $first.index() ? $item : $first));

            $items.forEach($item => $item.detach());
            $anchor.after($items.map($item => $item.get(0)));
            $anchor.remove();

            ordered.forEach((node, i) => this.decorate(node, $items[i]));

            this.applyVisibility();
            this.renderRolledUpCounts();
        }

        /**
         * @private
         * @param {Object} node
         * @param {JQuery} $item
         */
        decorate(node, $item) {
            const $link = $item.find('a.side-link').not('.count').first();
            const $label = $link.children('span').last();

            if (!$link.data('o365BasePadding')) {
                $link.data('o365BasePadding', parseInt($link.css('padding-left'), 10) || 0);
            }

            $link.css('padding-left', ($link.data('o365BasePadding') + node.depth * INDENT_PX) + 'px');
            $link.attr('title', this.collection.get(node.id).get('name'));
            $label.text(node.label);

            const $toggle = $('<span>')
                .addClass('o365-folder-toggle')
                .css({
                    display: 'inline-block',
                    width: '14px',
                    marginRight: '2px',
                    textAlign: 'center',
                    cursor: node.childIds.length ? 'pointer' : 'default',
                    opacity: 0.6,
                });

            if (node.childIds.length) {
                $toggle
                    .attr('role', 'button')
                    .attr('aria-label', this.translate('Expand'))
                    .append($('<span>').addClass('fas fa-fw small'));

                // Bound on the element itself and stopped here, so EspoCRM's selectFolder action does not run.
                $toggle.on('click', e => {
                    e.preventDefault();
                    e.stopPropagation();

                    this.toggle(node.id);
                });
            }

            $link.prepend($toggle);
        }

        /**
         * @private
         * @param {string} id
         */
        toggle(id) {
            this.expandedIds.has(id) ? this.expandedIds.delete(id) : this.expandedIds.add(id);

            this.saveExpanded();
            this.applyVisibility();
            this.renderRolledUpCounts();
        }

        /**
         * @private
         */
        applyVisibility() {
            Object.values(this.nodes).forEach(node => {
                let visible = true;

                for (let id = node.parentId; id; id = this.nodes[id].parentId) {
                    if (!this.expandedIds.has(id)) {
                        visible = false;

                        break;
                    }
                }

                const $item = this.$el.find(`li.list-group-item[data-id="${node.id}"]`);
                const expanded = this.expandedIds.has(node.id);

                $item.toggleClass('hidden', !visible);

                $item.find('.o365-folder-toggle > span')
                    .toggleClass('fa-chevron-down', expanded)
                    .toggleClass('fa-chevron-right', !expanded);

                $item.find('.o365-folder-toggle')
                    .attr('aria-expanded', node.childIds.length ? String(expanded) : null);
            });
        }

        /**
         * A collapsed folder shows its own unread count plus that of every folder inside it.
         *
         * @private
         */
        renderRolledUpCounts() {
            const counts = this.countsData || {};

            const total = id => (counts[id] || 0) +
                this.nodes[id].childIds.reduce((sum, childId) => sum + total(childId), 0);

            Object.values(this.nodes).forEach(node => {
                if (!node.childIds.length) {
                    return;
                }

                const value = this.expandedIds.has(node.id) ? (counts[node.id] || 0) : total(node.id);

                this.$el.find(`li a.count[data-id="${node.id}"]`).text(value ? String(value) : '');
            });
        }
    };
});
