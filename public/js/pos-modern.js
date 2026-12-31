"use strict";
(() => {
    const shell = document.querySelector(".pos-modern");
    if (!shell) return;
    // Some pages do not initialize table dialogs; the account action belongs to the shared header.
    if (window.dialog_support && shell.querySelector(".pos-app-user a.modal-dlg")) {
        window.dialog_support.init(".pos-app-user a.modal-dlg");
    }
    const menu = shell.querySelector(".pos-nav-more");
    if (menu) {
        document.addEventListener("keydown", (event) => {
            if (event.key === "Escape" && menu.open && menu.contains(document.activeElement)) {
                menu.open = false;
                menu.querySelector("summary").focus();
            }
        });
        document.addEventListener("click", (event) => {
            if (menu.open && !menu.contains(event.target)) menu.open = false;
        });
    }
    const main = document.getElementById("pos-main");
    const skip = shell.querySelector(".pos-skip");
    if (main && skip) {
        // Do not navigate away from the current URL or discard query-string filters.
        skip.addEventListener("click", (event) => { event.preventDefault(); main.focus(); main.scrollIntoView(); });
    }
})();
