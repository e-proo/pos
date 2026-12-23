/**
 * Build-time Bootstrap 3.4.1 security backports.
 * Source: Debian twitter-bootstrap3 3.4.1+dfsg-6, patches
 * 0003-CVE-2024-6485.patch and CVE-2025-1647.patch, with compatibility
 * adaptations for input values and restoring the original button markup.
 * Bootstrap remains MIT licensed; upstream source is taken from package-lock.
 */
import { createHash } from 'node:crypto';

export const BOOTSTRAP3_VERSION = '3.4.1';
export const BOOTSTRAP3_SOURCE_SHA256 = 'dbd2a35e72edc7d6bde483481a912f1c38aa57fab2747d9b071d317339ee03a2';

function replaceOnce(source, before, after, label) {
    const offset = source.indexOf(before);
    if (offset < 0 || source.indexOf(before, offset + before.length) >= 0) {
        throw new Error('Bootstrap security backport requires exactly one ' + label);
    }
    return source.slice(0, offset) + after + source.slice(offset + before.length);
}

export function patchBootstrap3(source, version) {
    const hash = createHash('sha256').update(source).digest('hex');
    if (version !== BOOTSTRAP3_VERSION || hash !== BOOTSTRAP3_SOURCE_SHA256) {
        throw new Error('Bootstrap source or version changed; review security backports before building.');
    }

    // CVE-2024-6485: data-derived button state labels must be text, not HTML.
    // The cached default markup originates in the existing button DOM rather
    // than a data-* attribute. Preserve it when resetting, including icons.
    source = replaceOnce(source,
        "    if (data.resetText == null) $el.data('resetText', $el[val]())\n\n    // push to event loop to allow forms to submit\n    setTimeout($.proxy(function () {\n      $el[val](data[state] == null ? this.options[state] : data[state])",
        `    if (data.resetText == null) {
      this.originalResetText = $el[val]()
      this.originalResetContents = val === 'html' ? $el.contents().clone(true, true) : null
      $el.data('resetText', this.originalResetText)
    }

    // push to event loop to allow forms to submit
    setTimeout($.proxy(function () {
      if (state === 'resetText' && this.originalResetText != null &&
          data[state] === this.originalResetText) {
        if (this.originalResetContents) {
          $el.empty().append(this.originalResetContents.clone(true, true))
        } else {
          $el.val(this.originalResetText)
        }
      } else if (data[state] == null) {
        // Options supplied by trusted JavaScript retain their existing behavior.
        $el[val](this.options[state])
      } else {
        // Input.value is already non-HTML; text() also handles numeric/boolean labels.
        $el[val === 'val' ? 'val' : 'text'](String(data[state]))
      }`,
        'button state');

    // CVE-2025-1647: never return unsanitized markup if a named DOM element
    // shadows document.implementation. Prefer an inert native DOMParser and
    // validate the type of the fallback. Fail closed if parsing is unavailable.
    source = replaceOnce(source,
        `    // IE 8 and below don't support createHTMLDocument
    if (!document.implementation || !document.implementation.createHTMLDocument) {
      return unsafeHtml
    }

    var createdDocument = document.implementation.createHTMLDocument('sanitization')
    createdDocument.body.innerHTML = unsafeHtml

    var whitelistKeys = $.map(whiteList, function (el, i) { return i })
    var elements = $(createdDocument.body).find('*')`,
        `    var createdDocument = null
    try {
      createdDocument = new DOMParser().parseFromString(unsafeHtml, 'text/html')
    } catch (_) {}

    if (!createdDocument || !createdDocument.body) {
      var implementation = document.implementation
      if (typeof DOMImplementation === 'undefined' ||
          !(implementation instanceof DOMImplementation) ||
          typeof implementation.createHTMLDocument !== 'function') {
        return ''
      }
      try {
        createdDocument = implementation.createHTMLDocument('sanitization')
        createdDocument.body.innerHTML = unsafeHtml
      } catch (_) {
        return ''
      }
    }

    var whitelistKeys = $.map(whiteList, function (el, i) { return i })
    var elements = $(createdDocument.body).find('*')`,
        'tooltip/popover sanitizer');

    return '/*! POS Bootstrap 3.4.1 security backports: CVE-2024-6485, CVE-2025-1647 (Debian) */\n' + source;
}
