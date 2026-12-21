/**
 * Fuzzy date range parsing for event forms, e.g. "April 2–4, 2027".
 *
 * Supported (English month names or abbreviations, case-insensitive; ordinals, weekday names and
 * commas ignored; range separators "-", "–", "—", "to", "until", "through"):
 *   April 2–4, 2027        2–4 April 2027        Apr 2nd - 4th 2027
 *   April 30 – May 2, 2027 30 April – 2 May 2027
 *   Dec 30, 2026 – Jan 2, 2027 / Dec 30 – Jan 2, 2027 (start year inferred)
 *   April 2, 2027 (single day)          April 2–4 (no year: the next time those dates come round)
 *
 * lanlistParseFuzzyDateRange(text, now) returns
 *   {start: {year, month, day}, end: {year, month, day}} (month 1-12), or null if not understood.
 * lanlistAttachFuzzyDate(fuzzyInputId, startInputId, finishInputId) wires it to a form: preview while
 * typing, fill the datetime-local Start/Finish dates (keeping their times) on change or Enter.
 */
(function (root) {
    var MONTHS = {
        jan: 1, january: 1, feb: 2, february: 2, mar: 3, march: 3, apr: 4, april: 4, may: 5,
        jun: 6, june: 6, jul: 7, july: 7, aug: 8, august: 8, sep: 9, sept: 9, september: 9,
        oct: 10, october: 10, nov: 11, november: 11, dec: 12, december: 12,
    };
    var WEEKDAYS = /\b(mon|tue|tues|wed|thu|thur|thurs|fri|sat|sun)(day|nesday|sday|urday)?\b\.?/g;
    var MONTH_NAMES = ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'];
    var DAY_NAMES = ['Sun', 'Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat'];

    function parsePart(text) {
        var part = { month: null, day: null, year: null };
        var tokens = text.split(/[\s,.\/]+/).filter(Boolean);

        for (var i = 0; i < tokens.length; i++) {
            var tok = tokens[i];
            if (/^\d{4}$/.test(tok)) {
                if (part.year !== null) {
                    return null;
                }
                part.year = parseInt(tok, 10);
            } else if (/^\d{1,2}$/.test(tok)) {
                if (part.day !== null) {
                    return null;
                }
                part.day = parseInt(tok, 10);
            } else if (Object.prototype.hasOwnProperty.call(MONTHS, tok)) {
                if (part.month !== null) {
                    return null;
                }
                part.month = MONTHS[tok];
            } else {
                return null; // unknown word
            }
        }

        return part;
    }

    function isRealDate(y, m, d) {
        var dt = new Date(Date.UTC(y, m - 1, d));
        return dt.getUTCFullYear() === y && dt.getUTCMonth() === m - 1 && dt.getUTCDate() === d;
    }

    function toUtc(p) {
        return Date.UTC(p.year, p.month - 1, p.day);
    }

    function parseFuzzyDateRange(text, now) {
        if (typeof text !== 'string') {
            return null;
        }
        now = now || new Date();

        var s = text.toLowerCase()
            .replace(/[\u2012\u2013\u2014\u2015\u2212]/g, '-')
            .replace(/\b(to|until|till|through|thru)\b/g, '-')
            .replace(/(\d)(st|nd|rd|th)\b/g, '$1')
            .replace(WEEKDAYS, ' ')
            .trim();

        var halves = s.split(/\s*-+\s*/).filter(function (h) { return h !== ''; });
        if (halves.length < 1 || halves.length > 2 || /^-|-$/.test(s)) {
            return null;
        }

        var left = parsePart(halves[0]);
        var right = halves.length === 2 ? parsePart(halves[1]) : null;
        if (!left || (halves.length === 2 && !right) || left.day === null) {
            return null;
        }
        if (!right) {
            right = { month: null, day: left.day, year: null };
        }
        if (right.day === null) {
            return null;
        }

        var start = { month: left.month !== null ? left.month : right.month, day: left.day, year: null };
        var end = { month: right.month !== null ? right.month : start.month, day: right.day, year: null };
        if (start.month === null || end.month === null) {
            return null;
        }

        var explicitYear = right.year !== null ? right.year : left.year;
        if (explicitYear !== null) {
            end.year = right.year !== null ? right.year : left.year;
            start.year = left.year !== null ? left.year : end.year;
            var endBeforeStart = start.month > end.month || (start.month === end.month && start.day > end.day);
            if (endBeforeStart && left.year === null) {
                start.year = end.year - 1; // "Dec 30 – Jan 2, 2027"
            } else if (endBeforeStart && right.year === null) {
                end.year = start.year + 1; // "Dec 30, 2026 – Jan 2"
            }
        } else {
            // No year: the next occurrence, counting an event that started in the last week as current.
            var today = Date.UTC(now.getFullYear(), now.getMonth(), now.getDate());
            start.year = now.getFullYear();
            if (Date.UTC(start.year, start.month - 1, start.day) < today - 7 * 86400000) {
                start.year++;
            }
            end.year = (end.month < start.month || (end.month === start.month && end.day < start.day)) ? start.year + 1 : start.year;
        }

        if (!isRealDate(start.year, start.month, start.day) || !isRealDate(end.year, end.month, end.day)) {
            return null;
        }
        var days = (toUtc(end) - toUtc(start)) / 86400000;
        if (days < 0 || days > 31) {
            return null;
        }

        return { start: start, end: end };
    }

    function pad(n) {
        return (n < 10 ? '0' : '') + n;
    }

    function describe(p) {
        var dow = new Date(Date.UTC(p.year, p.month - 1, p.day)).getUTCDay();
        return DAY_NAMES[dow] + ' ' + p.day + ' ' + MONTH_NAMES[p.month - 1] + ' ' + p.year;
    }

    function timeOf(input, fallback) {
        var m = /[T ](\d{2}:\d{2})/.exec(input.value || '');
        return m ? m[1] : fallback;
    }

    function attach(fuzzyId, startId, finishId) {
        var fuzzy = document.getElementById(fuzzyId);
        var start = document.getElementById(startId);
        var finish = document.getElementById(finishId);
        if (!fuzzy || !start || !finish) {
            return;
        }

        var status = document.createElement('span');
        status.className = 'fuzzy-date__status';
        fuzzy.insertAdjacentElement('afterend', status);

        function preview() {
            var text = fuzzy.value.trim();
            var range = text === '' ? null : parseFuzzyDateRange(text);
            status.classList.toggle('fuzzy-date__status--error', text !== '' && !range);
            if (text === '') {
                status.textContent = '';
            } else if (!range) {
                status.textContent = 'Not understood, try e.g. "April 2–4, 2027"';
            } else {
                status.textContent = '\u2192 ' + describe(range.start)
                    + (toUtc(range.start) === toUtc(range.end) ? '' : ' \u2013 ' + describe(range.end));
            }
            return range;
        }

        function apply() {
            var range = preview();
            if (!range) {
                return;
            }
            var s = range.start;
            var e = range.end;
            start.value = s.year + '-' + pad(s.month) + '-' + pad(s.day) + 'T' + timeOf(start, '12:00');
            finish.value = e.year + '-' + pad(e.month) + '-' + pad(e.day) + 'T' + timeOf(finish, '12:00');
            status.textContent += ' (Start and Finish updated)';
        }

        fuzzy.addEventListener('input', preview);
        fuzzy.addEventListener('change', apply);
        fuzzy.addEventListener('keydown', function (ev) {
            if (ev.key === 'Enter') {
                ev.preventDefault(); // don't submit the form
                apply();
            }
        });
    }

    root.lanlistParseFuzzyDateRange = parseFuzzyDateRange;
    root.lanlistAttachFuzzyDate = attach;

    if (typeof module !== 'undefined' && module.exports) {
        module.exports = { parseFuzzyDateRange: parseFuzzyDateRange };
    }
})(typeof window !== 'undefined' ? window : this);
