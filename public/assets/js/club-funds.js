(() => {
    const page = document.querySelector('[data-club-funds]');
    if (!page) return;
    page.querySelectorAll('[data-cf-open]').forEach(button => {
        const dialog = document.getElementById(button.dataset.cfOpen);
        if (!(dialog instanceof HTMLDialogElement)) return;
        button.addEventListener('click', () => {
            if (dialog.open) return;
            dialog.querySelector('form')?.reset();
            dialog.querySelectorAll('input, textarea').forEach(field => field.setCustomValidity(''));
            dialog.showModal();
        });
        dialog.querySelectorAll('[data-cf-close]').forEach(close => close.addEventListener('click', () => dialog.close()));
        dialog.addEventListener('close', () => button.focus());
    });
    // The server remains authoritative for amounts, authorization and all ledger changes.
    page.querySelectorAll('form').forEach(form => {
        const textFields = form.querySelectorAll('input[type="text"][required], input:not([type])[required], textarea[required]');
        textFields.forEach(field => field.addEventListener('input', () => field.setCustomValidity('')));
        form.addEventListener('submit', event => {
            for (const field of textFields) {
                if (!field.value.trim()) {
                    field.setCustomValidity('Please enter a value, not just spaces.');
                    field.reportValidity();
                    event.preventDefault();
                    return;
                }
            }
        });
    });
    // Request & allocation history client-side search + status filter.
    const histBody = document.getElementById('cf-history-body');
    const histSearch = document.getElementById('cf-history-search');
    const histStatus = document.getElementById('cf-history-status');
    const histCount = document.querySelector('[data-cf-history-count]');
    if (histBody) {
        const histEmpty = histBody.closest('section')?.querySelector('[data-empty-state]');
        const applyHistFilters = () => {
            const q = histSearch ? histSearch.value.trim().toLowerCase() : '';
            const s = histStatus ? histStatus.value.toLowerCase() : '';
            let visible = 0;
            histBody.querySelectorAll('tr').forEach(row => {
                const okQ = !q || (row.getAttribute('data-search') || '').includes(q);
                const okS = !s || (row.getAttribute('data-status') || '') === s;
                const show = okQ && okS;
                row.dataset.filterMatch = show ? 'true' : 'false';
                row.hidden = !show;
                if (show) visible += 1;
            });
            if (histEmpty) histEmpty.classList.toggle('is-visible', visible === 0);
            if (histCount) histCount.textContent = visible + (visible === 1 ? ' record' : ' records');
            if (window.ynPager && typeof window.ynPager.update === 'function') {
                window.ynPager.update();
            }
        };
        if (histSearch) histSearch.addEventListener('input', applyHistFilters);
        if (histStatus) histStatus.addEventListener('change', applyHistFilters);
        document.querySelector('[data-cf-history-reset]')?.addEventListener('click', () => {
            if (histSearch) histSearch.value = '';
            if (histStatus) histStatus.value = '';
            applyHistFilters();
        });
        applyHistFilters();
    }
})();
