/**
 * Shared HTML escaping for the admin scripts.
 *
 * Anything that is not a constant string and ends up inside markup built as a string
 * (`.html()`, `.append('<…>')`, template literals, innerHTML) goes through
 * PolyTransEscape.html() first: assistant, model, workflow and post names, user
 * names, AI output and error messages from AJAX responses. Building elements with
 * jQuery `.text()` / `.attr()` / `.val()` is the alternative and needs no escaping.
 *
 * The same function is safe for element content and for quoted attribute values,
 * because it escapes both quote characters.
 */
(function (window) {
    'use strict';

    var MAP = {
        '&': '&amp;',
        '<': '&lt;',
        '>': '&gt;',
        '"': '&quot;',
        "'": '&#039;'
    };

    function html(value) {
        if (value === null || value === undefined) {
            return '';
        }
        return String(value).replace(/[&<>"']/g, function (ch) {
            return MAP[ch];
        });
    }

    window.PolyTransEscape = {
        html: html,
        attr: html
    };
})(window);
