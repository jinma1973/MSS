/*
 * The day edit form: selection of rows and the shared hours, minutes and payment (section 7).
 *
 * The script repeats the v2 one (edit_day.php): it wires the form up and draws what the markup
 * does not carry - the checkbox cell of every row, the "all" checkbox in the header and the
 * bottom row with the common hours, minutes and payment. With the script off the form still
 * works: what is left is an ordinary table of fields, so the reader sees a form and not an empty
 * place. In v2 the row checkbox stood in the markup and the bottom row was drawn here; now both
 * are drawn, because a checkbox on its own means nothing - selecting a row is about setting the
 * selected rows something.
 *
 * There is not one Russian letter here, and that is not a matter of taste. The server does not
 * report the encoding of a .js file, and the phone guesses windows-1251 (architecture/01): a
 * Russian word inside a selector would not match the UTF-8 attribute of the page, and the script
 * would silently do nothing. So the words come from the markup: the bottom row takes them from
 * data-word-*, and the lists of hours and minutes are copied from a row of the form, where the
 * server printed them with their words (Format::hoursWord, Format::minutesWord).
 *
 * Every rule of the form lives in one place. Here it is refreshRow: "24 hours leave no minutes"
 * and "a row whose status is not OK leaves with zero time and without payment". In v2 the first
 * sat in the script and the second was split between the script and the markup. The server
 * checks the same rules itself (DayInput, DayDraft::writeRows): the script is a convenience,
 * and a form sent without it is still saved or refused by the rules, not by the script.
 *
 * The money limit of the payment field is not a rule like those: it is a setting, and the page
 * prints it into data-money-limit (decision 122). The bottom row takes it from there, and takes
 * it as it is: a number here would be the second place for one number, and the setting would be
 * changed while the script stayed behind.
 *
 * The payment is copied to the selected rows one second after the last keystroke, as in v2:
 * a sum is typed digit by digit, and rewriting every selected row after each digit is pointless.
 *
 * The payment column and the norm field are not always there: for a group without a norm they
 * are absent from the page (decision 123), and the payment field of the bottom row goes with
 * them. So the script asks the row for the field instead of taking its presence for granted -
 * where there is no payment field the rules of the hours and of the status still hold, and the
 * bottom row is drawn without one. No column is addressed by its number here: the columns before
 * the hours are the same with the payment column and without it, and the payment cell is the
 * last one in the row (decision 123).
 */
(function () {
    'use strict';

    var MAX_HOURS = 24;
    var PAYMENT_DELAY = 1000;

    var table = document.getElementById('tbl');

    // The script belongs to the day edit form, and that form always has this table: there is
    // nothing to select and nothing to fill in without it. The name is the v2 one ('tbl'), and
    // DayEditChecks reads it in both files - the page and this one - so that they cannot drift
    // apart (journal 109).
    if (table === null) {
        return;
    }

    var OK_STATUS = table.getAttribute('data-ok-status');
    // The money limit of the payment field (the bottom row draws one of its own): it comes from
    // the page, where it is printed from the setting "input.money_limit" (decision 122). A number
    // written here would be a second place for the same one and would drift from the setting on
    // its first change. When the page prints no limit, the field is drawn without one, as before.
    var MONEY_LIMIT = table.getAttribute('data-money-limit');
    var rows = [];
    var bottomRow = null;
    var bottomHours = null;
    var bottomMinutes = null;
    var bottomPayment = null;
    var selectAll = null;
    var counter = null;
    var paymentTimer = 0;

    function word(name, fallback) {
        var value = table.getAttribute('data-word-' + name);

        return value === null ? fallback : value;
    }

    function field(row, name) {
        return row.querySelector('[data-field="' + name + '"]');
    }

    function checkbox(row) {
        return row.querySelector('input[type="checkbox"]');
    }

    // The payment column may be absent (decision 123): the rules that only concern the hours and
    // the status still apply there, and the bottom row is drawn without a payment field.
    function hasPayment() {
        var i;

        for (i = 0; i < rows.length; i++) {
            if (field(rows[i], 'payment') !== null) {
                return true;
            }
        }

        return false;
    }

    function isIgnored(row) {
        return row.classList.contains('ignore');
    }

    function isSelected(row) {
        return row.getAttribute('data-selected') === '1';
    }

    // The status word is compared with the one the page printed (data-ok-status). If the page does
    // not carry it, the rule is off and only the rule of the hours remains: to leave the fields
    // alone is better than to zero the work of a whole group.
    function isOk(row) {
        var status = field(row, 'status');

        return OK_STATUS === null || status === null || status.value === OK_STATUS;
    }

    function paint(row) {
        row.classList.remove('selected');
        row.classList.remove('selectedignore');

        if (isSelected(row)) {
            row.classList.add(isIgnored(row) ? 'selectedignore' : 'selected');
        }
    }

    function count() {
        var number = 0;
        var i;

        for (i = 0; i < rows.length; i++) {
            if (isSelected(rows[i])) {
                number++;
            }
        }

        if (counter !== null) {
            counter.nodeValue = ' - ' + number;
        }

        if (selectAll !== null) {
            selectAll.checked = rows.length > 0 && number === rows.length;
        }
    }

    function selectRow(row, on) {
        var box = checkbox(row);

        // A row of another status cannot be selected: its time is not entered by hand, it follows
        // from the status. v2 did the same in select_row.
        on = isOk(row) && on;
        row.setAttribute('data-selected', on ? '1' : '0');

        if (box !== null) {
            box.checked = on;
        }

        paint(row);
        count();
    }

    // The minutes of a row belong to its hours: 24 hours leave only the zero word, and that is how
    // the server builds the lists (DayInput::minutesFor). The bottom row carries the fullest list,
    // so a row whose hours changed takes its list from there - otherwise a row that had 24 hours
    // would keep a single minute for the rest of the session.
    function fillMinutes(row) {
        var minutes = field(row, 'minutes');
        var hours = field(row, 'hours');
        var full;
        var want;
        var i;

        if (minutes === null || hours === null || bottomMinutes === null
            || bottomMinutes.options.length < 2) {
            return;
        }

        full = Number(hours.value) === MAX_HOURS;
        want = full ? '0' : minutes.value;

        while (minutes.firstChild !== null) {
            minutes.removeChild(minutes.firstChild);
        }

        for (i = 1; i < bottomMinutes.options.length; i++) {
            if (full && bottomMinutes.options[i].value !== '0') {
                continue;
            }

            minutes.appendChild(bottomMinutes.options[i].cloneNode(true));
        }

        minutes.value = want;

        if (minutes.value === '') {
            minutes.value = '0';
        }
    }

    function refreshRow(row) {
        var hours = field(row, 'hours');
        var minutes = field(row, 'minutes');
        var payment = field(row, 'payment');
        var box = checkbox(row);
        var ok = isOk(row);
        var full;

        // The payment field is allowed to be absent (decision 123): a row of a group without a
        // norm has hours and minutes and nothing to pay. Returning here would leave its hours
        // and its checkbox untouched, so the rule is cut to the two fields the row always has.
        if (hours === null || minutes === null) {
            return;
        }

        // A row of another status leaves with zero time and without payment: that is what v2
        // wrote and what the server writes now (DayDraft::writeRows). To show hours in such a row
        // is to promise something that is not going to be saved.
        if (!ok) {
            hours.value = '0';

            if (payment !== null) {
                payment.value = '';
            }
        }

        full = Number(hours.value) === MAX_HOURS;

        hours.disabled = !ok;
        minutes.disabled = !ok || full;

        if (payment !== null) {
            payment.disabled = !ok;
        }

        if (box !== null) {
            box.disabled = !ok;
        }

        fillMinutes(row);

        if (!ok || full) {
            minutes.value = '0';
        }
    }

    // The same hours, minutes or payment go to every selected row: v2 did this in
    // hours_set_handler, minutes_set_handler and payment_set.
    function setSelected(name, value) {
        var i;
        var row;
        var input;

        for (i = 0; i < rows.length; i++) {
            row = rows[i];

            if (!isSelected(row)) {
                continue;
            }

            input = field(row, name);

            if (input !== null && !input.disabled) {
                input.value = value;
            }

            refreshRow(row);
        }
    }

    // On load v2 selected the rows that already have time; if no row has any, it selected all of
    // them: a day that has not been filled in yet is filled in for the whole group at once.
    function selectDefault() {
        var any = false;
        var i;
        var row;
        var hours;
        var minutes;
        var worked;

        for (i = 0; i < rows.length; i++) {
            hours = field(rows[i], 'hours');
            minutes = field(rows[i], 'minutes');

            if ((hours !== null && Number(hours.value) > 0)
                || (minutes !== null && Number(minutes.value) > 0)) {
                any = true;
                break;
            }
        }

        for (i = 0; i < rows.length; i++) {
            row = rows[i];
            hours = field(row, 'hours');
            minutes = field(row, 'minutes');
            worked = (hours !== null && Number(hours.value) > 0)
                || (minutes !== null && Number(minutes.value) > 0);

            selectRow(row, any ? worked : true);
        }
    }

    // The words of the bottom row are pressed, not followed: a link on the page leads to the page
    // (journal 102), and these three words are actions inside the form, not addresses. They are
    // spans, and the page paints them like the links of v2 (.table_bottom span in main.css).
    function pick(text, handler) {
        var span = document.createElement('span');

        span.appendChild(document.createTextNode(text));
        span.addEventListener('click', handler);

        return span;
    }

    // The lists of the bottom row are copied from a row of the form: the words of the hours and
    // the minutes stand in the page, and the script invents no words of its own. The fullest list
    // is taken, because a row of full 24 hours carries the single zero word. The first option is
    // the name of the list itself, and the copies lose the choice of the row they came from.
    function list(hint, name) {
        var select = document.createElement('select');
        var option = document.createElement('option');
        var source = null;
        var candidate;
        var copy;
        var i;

        option.appendChild(document.createTextNode(hint));
        select.appendChild(option);

        for (i = 0; i < rows.length; i++) {
            candidate = field(rows[i], name);

            if (candidate !== null
                && (source === null || candidate.options.length > source.options.length)) {
                source = candidate;
            }
        }

        if (source !== null) {
            for (i = 0; i < source.options.length; i++) {
                copy = source.options[i].cloneNode(true);
                // The copy carries the choice of the row it was taken from: 'selected' stands in the
                // markup on the value of that row, and the browser would pick it here as well. Both
                // halves are cleared - the attribute and the choice itself, for a clone brings both.
                copy.removeAttribute('selected');
                copy.selected = false;
                select.appendChild(copy);
            }
        }

        // The name of the list is what the reader is to see before he picks anything: without this
        // line the list opens on '0 hours' or on the zero word instead of on 'hours' and 'minutes'.
        // v2 built these options afresh (edit_day.php) and had no choice to clear; here the words
        // come from the markup, so the list is copied - and the choice has to be cleared by hand.
        select.selectedIndex = 0;

        return select;
    }

    function drawHeaderCheckbox() {
        var head;
        var cell;
        var box;

        if (table.tHead === null || table.tHead.rows.length === 0) {
            return;
        }

        head = table.tHead.rows[0];
        cell = document.createElement('td');
        box = document.createElement('input');
        box.type = 'checkbox';
        box.addEventListener('change', function () {
            selectAllRows(box.checked);
        });

        cell.appendChild(box);
        head.insertBefore(cell, head.firstChild);
        selectAll = box;
    }

    function selectAllRows(on) {
        var i;

        for (i = 0; i < rows.length; i++) {
            selectRow(rows[i], on);
        }
    }

    function selectNoRows() {
        selectAllRows(false);
    }

    function invertRows() {
        var i;

        for (i = 0; i < rows.length; i++) {
            selectRow(rows[i], !isSelected(rows[i]));
        }
    }

    function applyBottomHours() {
        var index = bottomHours.selectedIndex;
        var value;

        if (index === 0) {
            return;
        }

        value = bottomHours.options[index].value;
        setSelected('hours', value);
        bottomHours.selectedIndex = 0;

        // Full hours leave no minutes, and the bottom row says what the rows it has just filled
        // say: right after 24 hours the list of minutes is of no use to anybody.
        bottomMinutes.disabled = value === String(MAX_HOURS);

        if (bottomMinutes.disabled) {
            bottomMinutes.value = '0';
        }
    }

    function applyBottomMinutes() {
        var index = bottomMinutes.selectedIndex;

        if (index === 0) {
            return;
        }

        setSelected('minutes', bottomMinutes.options[index].value);
        bottomMinutes.selectedIndex = 0;
    }

    function applyBottomPayment() {
        setSelected('payment', bottomPayment.value);
    }

    function schedulePayment() {
        if (paymentTimer !== 0) {
            window.clearTimeout(paymentTimer);
        }

        paymentTimer = window.setTimeout(function () {
            paymentTimer = 0;
            applyBottomPayment();
        }, PAYMENT_DELAY);
    }

    function drawBottomRow() {
        var body = table.tBodies.length === 0 ? null : table.tBodies[0];
        var words;
        var cell;
        var i;

        if (body === null) {
            return;
        }

        bottomRow = document.createElement('tr');
        bottomRow.className = 'table_bottom';

        // The word cell spans the four columns before the hours, the hours, the minutes and the
        // payment - the same count with the payment column and without it, because that column is
        // the last one (decision 123).
        words = document.createElement('td');
        words.colSpan = 4;
        words.appendChild(document.createTextNode(word('select', 'Select: ')));
        words.appendChild(pick(word('all', 'all'), function () {
            selectAllRows(true);
        }));
        words.appendChild(document.createTextNode(' | '));
        words.appendChild(pick(word('none', 'none'), function () {
            selectNoRows();
        }));
        words.appendChild(document.createTextNode(' | '));
        words.appendChild(pick(word('invert', 'invert'), function () {
            invertRows();
        }));
        counter = document.createTextNode(' - 0');
        words.appendChild(counter);
        bottomRow.appendChild(words);

        bottomHours = list(word('hours', 'hours'), 'hours');
        bottomHours.addEventListener('change', applyBottomHours);
        cell = document.createElement('td');
        cell.appendChild(bottomHours);
        bottomRow.appendChild(cell);

        bottomMinutes = list(word('minutes', 'minutes'), 'minutes');
        bottomMinutes.addEventListener('change', applyBottomMinutes);
        cell = document.createElement('td');
        cell.appendChild(bottomMinutes);
        bottomRow.appendChild(cell);

        // The payment field of the bottom row fills the payment column: there is no column for it
        // to fill when the group has no norm (decision 123), so the field is drawn only there.
        if (hasPayment()) {
            bottomPayment = document.createElement('input');
            bottomPayment.type = 'number';
            bottomPayment.min = '0';

            if (MONEY_LIMIT !== null) {
                bottomPayment.max = MONEY_LIMIT;
            }
            bottomPayment.addEventListener('change', applyBottomPayment);
            bottomPayment.addEventListener('input', schedulePayment);
            cell = document.createElement('td');
            cell.appendChild(bottomPayment);
            cell.appendChild(document.createTextNode(word('ruble', 'RUB')));
            bottomRow.appendChild(cell);
        }

        body.appendChild(bottomRow);

        // The bottom row is drawn after the rows of the form, so now every row can take the full
        // list of minutes from it.
        for (i = 0; i < rows.length; i++) {
            fillMinutes(rows[i]);
        }
    }

    function wireRow(row) {
        var cell = document.createElement('td');
        var box = document.createElement('input');
        var hours = field(row, 'hours');
        var status = field(row, 'status');

        box.type = 'checkbox';
        box.addEventListener('change', function () {
            selectRow(row, box.checked);
        });

        cell.appendChild(box);
        row.insertBefore(cell, row.firstChild);

        if (hours !== null) {
            hours.addEventListener('change', function () {
                refreshRow(row);
            });
        }

        if (status !== null) {
            status.addEventListener('change', function () {
                refreshRow(row);
            });
        }

        refreshRow(row);
    }

    function main() {
        var found = table.querySelectorAll('[data-day-row]');
        var i;

        for (i = 0; i < found.length; i++) {
            rows.push(found[i]);
            wireRow(found[i]);
        }

        drawHeaderCheckbox();
        drawBottomRow();
        selectDefault();
        count();
    }

    // Everything the script disabled is enabled again before the form goes away: a disabled field
    // is not sent at all, and the server would call the row incomplete (DaySave). The values are
    // already zero, and the rules - "24 hours leave no minutes", "a row of another status leaves
    // with zero time" - are checked by the server itself (DayInput, DayDraft::writeRows).
    document.addEventListener('submit', function (event) {
        var form = event.target;
        var disabled;
        var i;

        if (form === null || typeof form.querySelectorAll !== 'function') {
            return;
        }

        disabled = form.querySelectorAll('select[disabled], input[disabled]');

        for (i = 0; i < disabled.length; i++) {
            disabled[i].disabled = false;
        }
    });

    main();
})();
