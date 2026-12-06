/**
 * QSSitemapTree — what the Dashboard's sitemap card (dashboard.js) and the Sitemap page (sitemap.js) both draw a site's
 * routes with, in one copy:
 *
 *   coverageClass(percent)  the coverage badge's class for a translation coverage percent
 *   flagEmoji(code)         the flag shown beside a language, or 🌐 for a language with none here (and for no code)
 *   buildRouteTree(routes)  the routes (each with its `name`, "blog/post") as a tree: each segment a key, the route itself
 *                           under `_route` at its last segment
 *
 * Loaded by the two pages' templates, before their own script.
 */
window.QSSitemapTree = (function () {
    'use strict';

    function coverageClass(percent) {
        if (percent >= 95) return 'sitemap__coverage--excellent';
        if (percent >= 80) return 'sitemap__coverage--good';
        if (percent >= 50) return 'sitemap__coverage--warning';
        return 'sitemap__coverage--poor';
    }

    const FLAGS = {
        'en': '🇬🇧', 'fr': '🇫🇷', 'es': '🇪🇸', 'de': '🇩🇪', 'it': '🇮🇹',
        'pt': '🇵🇹', 'nl': '🇳🇱', 'ru': '🇷🇺', 'zh': '🇨🇳', 'ja': '🇯🇵',
        'ko': '🇰🇷', 'ar': '🇸🇦', 'hi': '🇮🇳', 'tr': '🇹🇷', 'pl': '🇵🇱',
        'sv': '🇸🇪', 'da': '🇩🇰', 'fi': '🇫🇮', 'no': '🇳🇴', 'cs': '🇨🇿',
        'el': '🇬🇷', 'he': '🇮🇱', 'th': '🇹🇭', 'vi': '🇻🇳', 'id': '🇮🇩',
        'ms': '🇲🇾', 'uk': '🇺🇦', 'ro': '🇷🇴', 'hu': '🇭🇺', 'bg': '🇧🇬',
        'sk': '🇸🇰', 'hr': '🇭🇷', 'sl': '🇸🇮', 'et': '🇪🇪', 'lv': '🇱🇻',
        'lt': '🇱🇹'
    };

    function flagEmoji(code) {
        return FLAGS[String(code || '').toLowerCase()] || '🌐';
    }

    function buildRouteTree(routes) {
        const tree = {};
        (routes || []).forEach(function (route) {
            const parts = String(route.name).split('/');
            let current = tree;
            parts.forEach(function (part, index) {
                if (!current[part]) current[part] = {};
                if (index === parts.length - 1) current[part]._route = route;
                current = current[part];
            });
        });
        return tree;
    }

    return { coverageClass: coverageClass, flagEmoji: flagEmoji, buildRouteTree: buildRouteTree };
})();
