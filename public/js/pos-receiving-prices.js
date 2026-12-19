(() => {
    const form = document.getElementById('fx-preview-form');
    const count = form?.querySelector('.recv-price-count');
    const output = count?.querySelector('output');
    if (!form || !count || !output) return;

    const submit = form.querySelector('button[type="submit"]');
    const refresh = () => {
        const selected = form.querySelectorAll('input[type="checkbox"]:checked').length;
        output.value = selected;
        submit.disabled = selected === 0;
    };
    form.addEventListener('change', refresh);
    window.addEventListener('pageshow', refresh);
    count.hidden = false;
    refresh();
})();
