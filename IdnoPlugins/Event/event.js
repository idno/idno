/*
 * An event's time in the reader's own time zone, under the time its author gave. Each [data-event-local] element holds the start
 * (and the end, for an event that ends the same day) with the event's own offset, and the sentence to put the time in. Nothing is
 * shown when the reader's clock reads the same as the event's.
 */
(function () {
    function offsetOf(iso) {
        var match = /([+-])(\d\d):(\d\d)$/.exec(iso);
        if (!match) {
            return 0;
        }
        return (match[1] === '-' ? -1 : 1) * (parseInt(match[2], 10) * 60 + parseInt(match[3], 10));
    }

    function fill(element) {
        if (element.dataset.eventLocalDone) {
            return;
        }
        element.dataset.eventLocalDone = '1';
        var start = new Date(element.dataset.start);
        if (isNaN(start.getTime()) || -start.getTimezoneOffset() === offsetOf(element.dataset.start)) {
            return;
        }
        var language = document.documentElement.lang || undefined;
        var text;
        try {
            var day = new Intl.DateTimeFormat(language, {weekday: 'short', month: 'short', day: 'numeric'}).format(start);
            var time = new Intl.DateTimeFormat(language, {hour: 'numeric', minute: '2-digit'});
            var zone = new Intl.DateTimeFormat(language, {hour: 'numeric', minute: '2-digit', timeZoneName: 'short'});
            var end = element.dataset.end ? new Date(element.dataset.end) : null;
            text = end && !isNaN(end.getTime()) ? day + ', ' + time.format(start) + ' – ' + zone.format(end) : day + ', ' + zone.format(start);
        } catch (e) {
            return;
        }
        element.textContent = (element.dataset.label || '%s').replace('%s', text);
        element.hidden = false;
    }

    /* A new event's time zone starts as the one of the browser it is written in, when the list has it */
    function defaultZone(field) {
        if (field.dataset.eventZoneDone) {
            return;
        }
        field.dataset.eventZoneDone = '1';
        var select = field.querySelector('select');
        var zone;
        try {
            zone = new Intl.DateTimeFormat().resolvedOptions().timeZone;
        } catch (e) {
            return;
        }
        if (select && zone && Array.prototype.some.call(select.options, function (option) { return option.value === zone; })) {
            select.value = zone;
        }
    }

    function run() {
        document.querySelectorAll('[data-event-zone-default]').forEach(defaultZone);
        document.querySelectorAll('[data-event-local]').forEach(fill);
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', run);
    } else {
        run();
    }
})();
