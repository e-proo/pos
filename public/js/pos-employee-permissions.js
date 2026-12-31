(function () {
    'use strict';

    function init(panel) {
        const groups = [...panel.querySelectorAll('[data-ep-group]')];
        const cards = [...panel.querySelectorAll('[data-ep-card]')];
        const search = panel.querySelector('[data-ep-search]');
        const selectedOnly = panel.querySelector('[data-ep-selected-only]');
        const empty = panel.querySelector('[data-ep-empty]');
        const error = panel.querySelector('[data-ep-error]');
        const checked = (container) => [...container.querySelectorAll('input[data-ep-managed]:checked')];
        const snapshot = new WeakMap();
        const initialOpen = new Map();
        let filtering = false;

        function synchronize(card, changed) {
            const parent = card.querySelector('.ep-module-toggle');
            const children = [...card.querySelectorAll('.ep-child-toggle')];
            const menu = card.querySelector('select');
            const details = card.querySelector('[data-ep-details]');
            const childCount = card.querySelector('[data-ep-child-count]');
            const orphan = card.querySelector('[data-ep-orphan]');
            const orphanSummary = card.querySelector('[data-ep-orphan-summary]');
            const noSpecific = card.querySelector('[data-ep-no-specific]');
            const status = card.querySelector('[data-ep-status]');

            if (changed && !parent.checked) {
                snapshot.set(card, children.filter(child => child.checked && child.dataset.epFixed !== '1'));
                children.forEach(child => {
                    if (child.dataset.epFixed !== '1') {
                        child.checked = false;
                    }
                });
            } else if (changed && parent.checked) {
                (snapshot.get(card) || []).forEach(child => { child.checked = true; });
                snapshot.delete(card);
                if (children.length) {
                    details.open = true;
                }
            }

            children.forEach(child => {
                child.disabled = child.dataset.epFixed === '1' || (!parent.checked && !child.checked);
            });
            if (menu.dataset.epFixed !== '1') {
                menu.disabled = !parent.checked;
            }
            const selected = children.filter(child => child.checked).length;
            if (childCount) {
                childCount.textContent = selected + ' / ' + children.length;
            }
            if (noSpecific) {
                noSpecific.hidden = !parent.checked || selected > 0;
            }
            if (orphan) {
                orphan.hidden = parent.checked || selected === 0;
            }
            orphanSummary.hidden = parent.checked || selected === 0;
            status.textContent = parent.checked ? status.dataset.on : status.dataset.off;
            card.classList.toggle('is-selected', parent.checked || selected > 0);
        }

        function update() {
            panel.querySelector('[data-ep-total]').textContent = String(checked(panel).length);
            groups.forEach(group => {
                const localCards = [...group.querySelectorAll('[data-ep-card]')];
                const enabled = localCards.filter(card => checked(card).length > 0).length;
                group.querySelector('[data-ep-group-count]').textContent = enabled + ' / ' + localCards.length;
            });
            if (valid()) {
                error.hidden = true;
            }
        }

        function filter() {
            const query = search.value.trim().toLocaleLowerCase();
            const only = selectedOnly.checked;
            const active = query !== '' || only;
            if (active && !filtering) {
                [...groups, ...cards.map(card => card.querySelector('[data-ep-details]'))].forEach(node => {
                    initialOpen.set(node, node.open);
                });
            }
            for (const card of cards) {
                const match = !query || card.textContent.toLocaleLowerCase().includes(query);
                card.hidden = !match || (only && checked(card).length === 0);
                if (active && !card.hidden && query) {
                    card.querySelector('[data-ep-details]').open = true;
                }
            }
            let visible = 0;
            groups.forEach(group => {
                const hasVisible = [...group.querySelectorAll('[data-ep-card]')].some(card => !card.hidden);
                group.hidden = !hasVisible;
                if (hasVisible) {
                    visible++;
                    if (active) {
                        group.open = true;
                    }
                }
            });
            if (!active && filtering) {
                initialOpen.forEach((open, node) => { node.open = open; });
                initialOpen.clear();
            }
            filtering = active;
            empty.hidden = visible > 0;
        }

        function valid() {
            return panel.dataset.required !== '1' || checked(panel).length > 0;
        }

        function showError() {
            error.hidden = false;
            search.value = '';
            selectedOnly.checked = false;
            filter();
            if (groups[0]) {
                groups[0].open = true;
            }
            error.scrollIntoView({block: 'nearest'});
        }

        cards.forEach(card => {
            const parent = card.querySelector('.ep-module-toggle');
            const menu = card.querySelector('select');
            menu.dataset.epFixed = menu.disabled ? '1' : '0';
            synchronize(card, false);
            parent.addEventListener('change', () => {
                synchronize(card, true);
                update();
                filter();
            });
            card.querySelectorAll('.ep-child-toggle').forEach(child => {
                child.addEventListener('change', () => {
                    synchronize(card, false);
                    update();
                    filter();
                });
            });
        });
        search.addEventListener('input', filter);
        selectedOnly.addEventListener('change', filter);
        update();
        return {valid, showError};
    }

    window.posEmployeePermissions = {init};
}());
