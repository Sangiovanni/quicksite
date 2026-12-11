/**
 * QuickSite Admin — where an address leads (QSAddress).
 *
 * The panel's twin of qs_address_form() and qs_address_outside() in <secure>/src/functions/siteSources.php: an
 * address is read once into its form, and every question the panel asks about where an address leads is asked of
 * that form. The two readers answer alike for every address: a change to one is a change to both.
 * The forms, read on the address as written (the caller trims it when it comes from an attribute):
 *   empty     ''
 *   fragment  it starts with `#`
 *   absolute  `http://…`, `https://…` (any letter case) or `//…`: `host` is its server, its ASCII letters in lower
 *             case, a port kept as written, a user part (up to the last `@`) and every closing dot left out
 *   scheme    any other scheme (`mailto:`, `tel:`, `data:`, …), and `http:` or `https:` not followed by `//`
 *   root      it starts with one `/`
 *   relative  anything else (`contact`, `./a.png`, `../a.png`, `?page=2`, a placeholder)
 */
window.QSAddress = (function () {
    'use strict';

    /** A scheme as the engine reads one: a letter, then letters, digits, `+`, `.` or `-`, then a colon. */
    var SCHEME = /^([a-z][a-z0-9+.-]*):/i;

    /** ASCII letters in lower case, every other character as it is (the engine's strtolower()). */
    function asciiLower(text) {
        return text.replace(/[A-Z]+/g, function (s) { return s.toLowerCase(); });
    }

    /** An address read into its form: {form, host}, host a string for an absolute address and null otherwise. */
    function form(address) {
        var s = String(address);
        if (s === '') return { form: 'empty', host: null };
        if (s.charAt(0) === '#') return { form: 'fragment', host: null };
        var rest = null;
        if (s.slice(0, 2) === '//') {
            rest = s.slice(2);
        } else {
            var m = SCHEME.exec(s);
            if (m) {
                var scheme = asciiLower(m[1]);
                var after = s.slice(m[0].length);
                if ((scheme !== 'http' && scheme !== 'https') || after.slice(0, 2) !== '//') return { form: 'scheme', host: null };
                rest = after.slice(2);
            }
        }
        if (rest !== null) {
            var end = rest.search(/[\/?#]/);
            var authority = end === -1 ? rest : rest.slice(0, end);
            var at = authority.lastIndexOf('@');
            if (at !== -1) authority = authority.slice(at + 1);
            return { form: 'absolute', host: asciiLower(authority).replace(/\.+$/, '') };
        }
        return { form: s.charAt(0) === '/' ? 'root' : 'relative', host: null };
    }

    /**
     * THE rule: an address leaves the site when it is absolute and its server is not one of the site's own
     * (siteHosts, in lower case; none when it is not a list).
     */
    function outside(address, siteHosts) {
        var f = form(address);
        var hosts = Array.isArray(siteHosts) ? siteHosts : [];
        return f.form === 'absolute' && hosts.indexOf(f.host) === -1;
    }

    /**
     * An attribute's address as a browser reads it: what its address reader leaves out at both ends, every
     * character from U+0000 to the space (the control characters and the space); a no-break space stays.
     */
    function trim(address) {
        return String(address).replace(/^[\x00-\x20]+|[\x00-\x20]+$/g, '');
    }

    return {
        form: form,
        outside: outside,
        trim: trim
    };
})();
