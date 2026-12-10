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
})();
