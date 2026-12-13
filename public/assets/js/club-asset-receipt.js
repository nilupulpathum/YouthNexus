(() => {
    'use strict';
    const page = document.querySelector('[data-car-page]');
    // Progressive enhancement: the same forms remain available in details
    // when JavaScript or native dialogs are unavailable.
    if (!page || typeof HTMLDialogElement === 'undefined' ||
        typeof HTMLDialogElement.prototype.showModal !== 'function') return;

    page.querySelectorAll('details[data-car-action]').forEach(details => {
        const summary = details.querySelector('summary');
        const content = details.querySelector('.car-dialog-content');
        const heading = content?.querySelector('h2');
        const header = content?.querySelector('.car-dialog-header');
        const footer = content?.querySelector('.car-dialog-actions');
        if (!summary || !content || !heading || !header || !footer) return;

        const trigger = document.createElement('button');
        trigger.type = 'button';
        trigger.className = summary.className;
        trigger.append(...Array.from(summary.childNodes).map(node => node.cloneNode(true)));
        trigger.setAttribute('aria-haspopup', 'dialog');

        const dialog = document.createElement('dialog');
        dialog.className = 'car-dialog';
        dialog.id = 'car-dialog-' + details.dataset.carAction;
        dialog.setAttribute('aria-labelledby', heading.id);
        trigger.setAttribute('aria-controls', dialog.id);
        heading.tabIndex = -1;

        function closeButton(label, className) {
            const button = document.createElement('button');
            button.type = 'button';
            button.className = className;
            button.textContent = label;
            button.addEventListener('click', () => dialog.close());
            return button;
        }
        const close = closeButton('×', 'dw-button dw-button--secondary car-close');
        close.setAttribute('aria-label', 'Close dialog');
        header.append(close);
        footer.prepend(closeButton('Cancel', 'dw-button dw-button--secondary'));

        // Move (do not clone) the original form. No changes to fields, routes,
        // CSRF/version data, browser validation, submission or server logic.
        dialog.append(content);
        details.replaceWith(trigger, dialog);
        trigger.addEventListener('click', () => {
            if (dialog.open) return;
            dialog.showModal();
            heading.focus();
        });
        dialog.addEventListener('close', () => trigger.focus());
        // Escape uses native dialog cancellation. Unsaved inputs are retained
        // until the page reloads; neither Cancel nor Close submits anything.
    });
})();
