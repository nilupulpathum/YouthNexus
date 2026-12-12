(() => {
    const page = document.querySelector('.cfr-page');
    if (!page) return;
    const fmt = cents => 'LKR ' + (cents / 100).toLocaleString('en-LK', {minimumFractionDigits: 2, maximumFractionDigits: 2});
    function cents(value) {
        const m = /^(\d{1,13})(?:\.(\d{1,2}))?$/.exec(value);
        if (!m) return null;
        return Number(m[1]) * 100 + Number((m[2] || '').padEnd(2, '0'));
    }
    page.querySelectorAll('[data-cfr-amount]').forEach(input => {
        const form = input.form;
        const output = form.querySelector('[data-cfr-difference]');
        const expected = Number(input.dataset.cfrExpected);
        const action = form.elements.action.value;
        const reference = form.elements.reference;
        const reason = form.elements.reason;
        const update = () => {
            const actual = cents(input.value);
            input.setCustomValidity('');
            if (reference) reference.required = actual !== null && actual > 0;
            if (actual === null) { output.textContent = 'Enter the total received to calculate the difference.'; return; }
            const diff = expected - actual;
            output.textContent = diff === 0 ? 'Matches the approved amount.' : (diff > 0 ? 'Shortfall: ' : 'Excess: ') + fmt(Math.abs(diff));
            if ((action === 'receipt' || action === 'accept') && diff !== 0) input.setCustomValidity('The total must match the approved amount. Report or reject the discrepancy instead.');
        };
        input.addEventListener('input', () => {
            update();
            if (reason && (reason.value === '' || ['Underpayment','Overpayment','NotReceived'].includes(reason.value))) {
                const actual = cents(input.value);
                if (actual !== null && actual !== expected) reason.value = actual === 0 ? 'NotReceived' : actual < expected ? 'Underpayment' : 'Overpayment';
                else if (actual === expected) reason.value = '';
            }
        });
        update();
    });
})();
