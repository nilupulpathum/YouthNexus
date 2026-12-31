(() => {
    'use strict';
    // Use the shared divisional pager and tab events, just like Manage Assets.
    const search = document.querySelector('[data-qi-search]');
    if (search) {
        const filter = () => {
            const query = search.value.trim().toLocaleLowerCase();
            document.querySelectorAll('.qi-page [role="tabpanel"]').forEach(panel => {
                let matches = 0;
                panel.querySelectorAll('[data-qi-search-row]').forEach(row => {
                    const text = (row.dataset.qiSearchRow + " " + row.textContent).toLocaleLowerCase();
                    const match = query.split(/\s+/).every(term => text.includes(term));
                    row.dataset.filterMatch = String(match);
                    row.hidden = !match;
                    if (match) matches++;
                });
                panel.querySelector('[data-qi-list-table]').hidden = matches === 0;
                panel.querySelector('[data-qi-empty]').hidden = matches !== 0;
                panel.querySelector('[data-qi-count-label]').textContent = `${matches} ${matches === 1 ? 'record' : 'records'}`;
                const badge = document.querySelector('[data-tab-count="' + panel.dataset.tab + '"]');
                if (badge) badge.textContent = String(matches);
            });
            if (window.ynPager) window.ynPager.update();
            document.dispatchEvent(new Event('divisional:filtered'));
        };
        search.addEventListener('input', filter);
        filter();
    }
    // A validation dialog saves one asset atomically: physical count and notes.
    document.querySelectorAll('[data-qi-validation-form]').forEach(form => {
        const count = form.querySelector('[data-qi-count]');
        const preview = form.querySelector('[data-qi-preview]');
        const confirmed = form.querySelector('[name="validated"]');
        const notes = form.querySelector('[name="additional_notes"]');
        const update = () => {
            const value = count.value;
            if (!/^(0|[1-9][0-9]{0,9})$/.test(value) || Number(value) > 2147483647) {
                preview.textContent = 'Enter a valid whole number';
                return;
            }
            const difference = Number(form.dataset.book) - Number(value);
            preview.textContent = difference > 0 ? `${difference} shortage` : difference < 0 ? `${-difference} excess (no action)` : 'Matched';
        };
        count.addEventListener('input', () => { confirmed.checked = false; update(); });
        notes.addEventListener('input', () => { confirmed.checked = false; });
        // Discard unsaved changes when the modal closes rather than leaving hidden edits.
        const modal = form.closest('.dw-modal');
        new MutationObserver(() => { if (modal.hidden) { form.reset(); update(); } }).observe(modal, { attributes: true, attributeFilter: ['hidden'] });
        update();
    });
})();
