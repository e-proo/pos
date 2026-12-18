"use strict";
const catalog = [
  { code: "2000000000015", name: "حليب كامل الدسم", unit: "علبة", price: 200 },
  { code: "2000000000022", name: "أرز بسمتي", unit: "عبوة", price: 600 },
  { code: "2000000000039", name: "مياه شرب", unit: "قارورة", price: 150 }
];
const byId = (id) => document.getElementById(id);
const nf = new Intl.NumberFormat("ar-YE");
const money = (value) => nf.format(value) + " ر.ي";
const basket = new Map();
const digits = (value) => value.trim().replace(/[٠-٩۰-۹]/g, (n) => String(n.charCodeAt(0) & 15));
const bdi = (value) => Object.assign(document.createElement("bdi"), { textContent: value });
const toPay = () => catalog.reduce((sum, item) => sum + item.price * (basket.get(item.code) ?? 0), 0);
const search = byId("search");
const payment = byId("payment");
const cash = byId("cash");
const match = () => {
  const term = digits(search.value);
  return catalog.filter((item) => item.name.includes(term) || item.code.includes(term));
};
function makeRow(item, meta) {
  const row = byId("row-template").content.firstElementChild.cloneNode(true);
  row.querySelector(".name").textContent = item.name;
  row.querySelector(".meta").replaceChildren(bdi(meta));
  return row;
}
function change(item, delta, focus) {
  const qty = Math.max(0, Math.min(99, (basket.get(item.code) ?? 0) + delta));
  if (qty) basket.set(item.code, qty);
  else basket.delete(item.code);
  renderCart();
  if (focus) {
    const control = byId("cart").querySelector('[data-code="' + item.code + '"] .' + focus);
    (control && !control.disabled ? control : search).focus();
  }
  byId("cart-status").textContent = item.name + "، الكمية " + nf.format(qty);
}
function renderProducts() {
  const results = match();
  byId("search-status").textContent = results.length ? nf.format(results.length) + " أصناف" : "لم نجد صنفًا مطابقًا.";
  byId("products").replaceChildren(...results.map((item) => {
    const row = makeRow(item, money(item.price) + " / " + item.unit);
    const add = Object.assign(document.createElement("button"), { type: "button", className: "button secondary", textContent: "إضافة" });
    add.setAttribute("aria-label", "إضافة " + item.name);
    add.onclick = () => change(item, 1);
    row.querySelector(".row-actions").append(add);
    return row;
  }));
}
function renderCart() {
  byId("cart").replaceChildren(...catalog.filter((item) => basket.has(item.code)).map((item) => {
    const qty = basket.get(item.code);
    const row = makeRow(item, money(item.price * qty));
    row.dataset.code = item.code;
    const controls = byId("stepper-template").content.firstElementChild.cloneNode(true);
    controls.setAttribute("aria-label", "الكمية: " + item.name);
    controls.querySelector(".quantity").textContent = nf.format(qty);
    for (const [kind, delta, title] of [["plus", 1, "زيادة"], ["minus", -1, "تقليل"]]) {
      const button = controls.querySelector("." + kind);
      button.setAttribute("aria-label", title + " كمية " + item.name);
      button.disabled = kind === "plus" && qty === 99;
      button.onclick = () => change(item, delta, kind);
    }
    row.querySelector(".row-actions").append(controls);
    return row;
  }));
  byId("count").textContent = nf.format([...basket.values()].reduce((sum, qty) => sum + qty, 0));
  byId("total").replaceChildren(bdi(money(toPay())));
  byId("empty").hidden = basket.size > 0;
  byId("pay").disabled = basket.size === 0;
}
search.addEventListener("input", renderProducts);
byId("search-form").addEventListener("submit", (event) => {
  event.preventDefault();
  const result = catalog.find((item) => item.code === digits(search.value));
  if (result) {
    change(result, 1);
    search.value = "";
    renderProducts();
  }
});
byId("scan").onclick = () => {
  search.value = catalog[0].code;
  byId("search-form").requestSubmit();
  search.focus();
};
byId("pay").onclick = () => {
  cash.value = "";
  cash.removeAttribute("aria-invalid");
  byId("payment-error").textContent = "";
  byId("due").replaceChildren(bdi(money(toPay())));
  payment.showModal();
};
byId("payment-form").addEventListener("submit", (event) => {
  if (event.submitter?.value === "cancel") return;
  event.preventDefault();
  const raw = digits(cash.value);
  const paid = Number(raw);
  const total = toPay();
  if (!/^\d{1,9}$/.test(raw) || paid < total) {
    cash.setAttribute("aria-invalid", "true");
    byId("payment-error").textContent = "أدخل مبلغًا صحيحًا لا يقل عن الإجمالي.";
    cash.focus();
    return;
  }
  payment.close();
  byId("receipt-result").textContent = "الإجمالي: " + money(total) + " · الباقي: " + money(paid - total);
  basket.clear();
  renderCart();
  byId("receipt").showModal();
});
byId("receipt").addEventListener("close", () => search.focus());
renderProducts();
renderCart();
