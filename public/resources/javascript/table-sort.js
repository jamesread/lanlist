/**
 * Click-to-sort for every <table class="sortable"> with a <thead>: click a heading to sort by that column,
 * click again to reverse. Loaded on every page (footer.tpl).
 *
 * - A cell sorts by its data-sort-value attribute when it has one (e.g. a raw timestamp behind a
 *   "3 days ago" label), else by its text. Numbers sort as numbers, text case-insensitively.
 * - Empty values always go last, whichever way the column is sorted.
 * - <th data-sort-default="asc|desc"> marks the order the server already sorted the rows in.
 * - <th data-sort="none"> is not sortable.
 */
(function () {
    'use strict';

    function cellValue(row, index) {
        var cell = row.cells[index];
        if (!cell) {
            return '';
        }
        var value = cell.hasAttribute('data-sort-value') ? cell.getAttribute('data-sort-value') : cell.textContent;
        return value.trim();
    }

    function asNumber(value) {
        return /^-?\d+(\.\d+)?$/.test(value) ? parseFloat(value) : null;
    }

    function compare(a, b) {
        var na = asNumber(a);
        var nb = asNumber(b);
        if (na !== null && nb !== null) {
            return na - nb;
        }
        return a.localeCompare(b, undefined, { numeric: true, sensitivity: 'base' });
    }

    function sortBy(table, headings, index, direction) {
        var body = table.tBodies[0];
        if (!body) {
            return;
        }

        var rows = Array.prototype.slice.call(body.rows);
        var sign = direction === 'asc' ? 1 : -1;

        rows.sort(function (r1, r2) {
            var a = cellValue(r1, index);
            var b = cellValue(r2, index);
            if (a === '' || b === '') {
                return (a === '') - (b === ''); // empty last either way
            }
            return sign * compare(a, b);
        });
        rows.forEach(function (row) {
            body.appendChild(row);
        });

        headings.forEach(function (th, i) {
            th.setAttribute('aria-sort', i === index ? (direction === 'asc' ? 'ascending' : 'descending') : 'none');
        });
    }

    function attach(table) {
        var head = table.tHead;
        if (!head || !head.rows.length) {
            return;
        }

        var headings = Array.prototype.slice.call(head.rows[head.rows.length - 1].cells);

        headings.forEach(function (th, index) {
            if (th.getAttribute('data-sort') === 'none' || th.colSpan > 1) {
                return;
            }

            th.classList.add('sortable-heading');
            th.tabIndex = 0;
            th.setAttribute('aria-sort', 'none');
            th.title = 'Sort by ' + th.textContent.trim();

            var preset = th.getAttribute('data-sort-default');
            if (preset === 'asc' || preset === 'desc') {
                th.setAttribute('aria-sort', preset === 'asc' ? 'ascending' : 'descending');
            }

            function activate() {
                // Ascending first; a column already sorted ascending reverses.
                var direction = th.getAttribute('aria-sort') === 'ascending' ? 'desc' : 'asc';
                sortBy(table, headings, index, direction);
            }

            th.addEventListener('click', activate);
            th.addEventListener('keydown', function (e) {
                if (e.key === 'Enter' || e.key === ' ') {
                    e.preventDefault();
                    activate();
                }
            });
        });
    }

    function init() {
        Array.prototype.forEach.call(document.querySelectorAll('table.sortable'), attach);
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', init);
    } else {
        init();
    }
})();
