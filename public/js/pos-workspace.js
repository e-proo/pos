// Delegation also covers a register replaced by PosRegister after scanning an item.
(() => {
    if (document.documentElement.classList.contains('pw-interactive')) return;
    document.documentElement.classList.add('pw-interactive');
    document.addEventListener('click', event => {
        // The document has a base URL and the register is replaced by AJAX.
        // Jump within the current DOM without requesting another register.
        const link = event.target.closest('[data-pw-jump]');
        if (link && !event.ctrlKey && !event.metaKey && !event.shiftKey && !event.altKey) {
            const target = document.getElementById(link.dataset.pwJump);
            if (target) {
                event.preventDefault();
                target.focus({ preventScroll: true });
                target.scrollIntoView({ block: 'start' });
            }
        }
        const toggle = event.target.closest('.pw-switch');
        if (toggle) toggle.setAttribute('aria-expanded', String(toggle.getAttribute('aria-expanded') !== 'true'));
    });
    document.addEventListener('keydown', event => {
        if (event.key !== 'Escape') return;
        const toggle = event.target.closest('nav')?.querySelector('.pw-switch[aria-expanded=true]');
        if (toggle && toggle.getClientRects().length) {
            toggle.setAttribute('aria-expanded', 'false');
            toggle.focus();
        }
    });
})();
