(() => {
    const dialog = document.getElementById('fx-cost-source');
    const openButton = document.getElementById('fx-add-source');
    if (!dialog || !openButton) return;

    function open() {
        if (!dialog.open) dialog.showModal();
        const target = dialog.querySelector('[role="alert"]') ? '#fx-item'
            : dialog.querySelector('#fx-invoice-line option:checked')?.value ? '#fx-invoice-line' : '#fx-q';
        dialog.querySelector(target)?.focus();
    }

    openButton.addEventListener('click', open);
    dialog.addEventListener('close', () => openButton.focus());
    if (dialog.dataset.reopen === 'true' || location.hash === '#fx-cost-source') open();
})();
