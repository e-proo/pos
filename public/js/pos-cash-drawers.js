"use strict";
(() => {
    const root = document.querySelector(".pos-drawers");
    if (!root) return;

    const filter = root.querySelector("[data-filter]");
    if (filter) {
        const rows = [...root.querySelectorAll("[data-row]")];
        const normal = text => text.trim().toLowerCase().replace(/[٠-٩]/g, digit => String(digit.charCodeAt(0) - 1632));
        const terms = rows.map(row => normal(row.innerText));
        const refresh = () => {
            const query = normal(filter.value);
            rows.forEach((row, i) => { row.hidden = !terms[i].includes(query); });
            root.querySelector("[data-empty]").hidden = rows.some(row => !row.hidden);
        };
        filter.hidden = false;
        filter.addEventListener("input", refresh);
        refresh();
    }

    const form = root.querySelector("[data-reconcile]");
    if (form && typeof BigInt === "function") {
        const fields = [...form.querySelectorAll("[data-expected]")];
        const label = form.querySelector("[data-variance-note]");
        const optional = label.textContent;
        const note = form.elements.namedItem("note");
        // Use the same four decimal places as CashDrawer::close. Never submit a computed amount.
        const units = value => {
            const [integer, fraction = ""] = value.split(".");
            return BigInt(integer + fraction.padEnd(4, "0"));
        };
        const update = () => {
            let variance = false;
            for (const field of fields) {
                const value = field.value.trim().replace(/[٠-٩]/g, digit => String(digit.charCodeAt(0) - 1632)).replace(/٫/g, ".");
                const status = field.nextElementSibling;
                status.textContent = "";
                field.setCustomValidity("");
                if (!field.value) continue;
                const pattern = field.hasAttribute("data-signed") ? /^-?\d{1,13}(?:\.\d{1,4})?$/ : /^\d{1,13}(?:\.\d{1,4})?$/;
                if (!pattern.test(value)) {
                    field.setCustomValidity(form.dataset.invalid);
                    status.textContent = form.dataset.invalid;
                    status.classList.add("cd-short");
                    continue;
                }
                const delta = units(value) - units(field.dataset.expected);
                status.classList.toggle("cd-short", delta !== 0n);
                if (delta === 0n) {
                    status.textContent = form.dataset.matched;
                    continue;
                }
                variance = true;
                const digits = (delta < 0n ? -delta : delta).toString().padStart(5, "0");
                const amount = digits.slice(0, -4).replace(/\B(?=(\d{3})+(?!\d))/g, ",");
                const fraction = digits.slice(-4).replace(/0+$/, "");
                status.textContent = (delta < 0n ? form.dataset.short : form.dataset.over) + " " + amount + (fraction ? "." + fraction : "");
            }
            note.required = variance;
            label.textContent = variance ? label.dataset.varianceNote : optional;
            note.setCustomValidity(variance && !note.value.trim() ? label.dataset.varianceNote : "");
        };
        form.addEventListener("input", update);
        form.addEventListener("invalid", event => {
            const optionalCounts = event.target.closest(".cd-optional");
            if (optionalCounts) optionalCounts.open = true;
        }, true);
        update();
    }

    // Keep server-rendered disclosures usable without dialog support or JavaScript.
    if (typeof HTMLDialogElement === "undefined" || !HTMLDialogElement.prototype.showModal) return;
    root.querySelectorAll(".cd-task").forEach((task, index) => {
        const summary = task.querySelector("summary");
        const content = task.querySelector("form");
        const title = content.querySelector("h2");
        const button = document.createElement("button");
        button.type = "button";
        button.className = summary.className;
        button.title = summary.title;
        button.setAttribute("aria-haspopup", "dialog");
        button.append(...summary.childNodes);
        const dialog = document.createElement("dialog");
        dialog.className = "cd-dialog";
        title.id = "cd-dialog-title-" + index;
        dialog.setAttribute("aria-labelledby", title.id);
        const cancel = document.createElement("button");
        cancel.type = "button";
        cancel.className = "cd-btn cd-secondary pw-btn pw-secondary";
        cancel.textContent = root.dataset.cancel;
        cancel.addEventListener("click", () => dialog.close());
        const actions = document.createElement("div");
        actions.className = "cd-dialog-actions";
        actions.append(content.querySelector('[type="submit"]'), cancel);
        content.append(actions);
        dialog.append(content);
        root.append(dialog);
        const auto = task.open;
        if (task.id) button.id = task.id;
        task.replaceWith(button);
        button.addEventListener("click", () => dialog.showModal());
        dialog.addEventListener("close", () => {
            const error = dialog.querySelector(".cd-flash--error");
            if (error) error.remove();
            button.focus();
        });
        if (auto) {
            const error = root.querySelector(".cd-flash--error");
            if (error) title.after(error);
            dialog.showModal();
        }
    });
})();
