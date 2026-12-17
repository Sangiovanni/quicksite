(function () {
    'use strict';

    // The engine reads the same count and units in consentRetentionDuration().
    var min = 1;
    var max = 9999;
    var units = Object.freeze(['d', 'w', 'mo', 'y']);
    var stored = new RegExp('^([1-9][0-9]*)(' + units.join('|') + ')$');

    function validCount(count) {
        return count >= min && count <= max;
    }

    function parse(value) {
        var match = stored.exec(String(value || ''));
        var count = match ? Number(match[1]) : 0;
        return validCount(count) ? { count: count, unit: match[2] } : null;
    }

    function fromParts(value, unit) {
        var typed = String(value).trim();
        if (typed === '') return '';
        var count = /^[0-9]+$/.test(typed) ? Number(typed) : 0;
        return validCount(count) && units.includes(unit) ? count + unit : null;
    }

    function unitName(unit) {
        return QSPanelWords.t('storage.retentionUnitNames.' + unit);
    }

    function word(value) {
        var duration = parse(value);
        return duration ? QSPanelWords.count('storage.retentionUnits.' + duration.unit, duration.count) : value;
    }

    window.QSDuration = { min: min, max: max, units: units, parse: parse, fromParts: fromParts, unitName: unitName, word: word };
}());
