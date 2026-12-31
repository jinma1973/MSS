/*
 * The animation of the login screen, copied from v2 (login.php).
 *
 * A table of 14 x 21 cells is drawn behind the form, and the cells are recoloured at random twenty
 * times a second. The strip carrying the words of the screen is hidden for two seconds while the
 * table is drawn, and then shown again. One cell of ten is painted "ill" - the same colour as the
 * rule .ill of main.css - and every other cell takes a pastel that tells how far the random number
 * is from zero: grey at zero, light green above it, pink below. The same scale runs over the whole
 * screen when the form is sent: the cells lose their colour, and the table is washed from grey up
 * and back down, this time through green and pink.
 *
 * There is not one Russian letter here, and that is not a matter of taste. The server does not
 * report the encoding of a .js file, and the phone guesses windows-1251 (architecture/01), so a
 * Russian word - in a selector or in a comment - arrives as garbage. The script therefore prints
 * nothing: every name it uses is an id of the markup (views/login/form.php), and AuthChecks reads
 * both files and checks that the names are the same. Markup and script drift apart in silence.
 *
 * What is not copied. v2 called set_focus() to put the caret into the password field; in v3 the
 * markup says autofocus, and the rule lives in the page, not in the script. The name password_div
 * and the two sizes (14 and 21) are kept as v2 wrote them: they are what the old screen looked
 * like, and a picture is not improved by redrawing it.
 *
 * One line is not copied literally. In v2 the layer of cells was a plain block, and its table
 * stretched to the window only because the login page had nothing to scroll: the strip with the
 * form stood out of the flow (position: absolute), so the page had no height at all. In v3 the
 * words of the screen are longer - a heading, and after a failed login a list of hints - so the
 * strip stands in the flow and may grow past the window. The layer is therefore pinned to the
 * window by the rule #color_table of main.css, and the table inside it stays where v2 put it: the
 * script still writes position: absolute; width: 100%; height: 100% on the table itself.
 *
 * The page without a database is the one place where v2 did not animate at all: there set_focus()
 * asked for a password field that the template had not printed, and the script died on its first
 * line. v3 repeats the visible half of that behaviour on purpose: the animation starts only when
 * the layer, the strip and the form are all printed, and the page saying "no database" stays still.
 */
(function () {
    'use strict';

    // The sizes of v2: fourteen cells in a row, twenty-one rows, and the table covers the window.
    var WIDTH = 14;
    var HEIGHT = 21;

    // Twenty cells a second (v2: setInterval(set_random_color, 50)). The table fills up in a few
    // seconds, and the eye sees separate cells instead of one flicker.
    var STEP_MS = 50;

    // How long the strip with the form stays hidden while the table is drawn. v2 kept the whole
    // style string of its strip, wrote display: none over it and put the string back after two
    // seconds; the same is done here, so that main.css stays the only place holding the rules of
    // the strip.
    var HIDE_MS = 2000;

    // One cell of ten: the colour of a day nobody worked, and the colour of the rule .ill.
    var ILL_COLOR = 'd8d8ff';

    // The wash of a sent form: from -2 to 2 by a tenth every step (v2: i = -2, then i += .1).
    var SWEEP_TO = 2;
    var SWEEP_STEP = 0.1;

    // v2 re-enabled the button three seconds after the wash - a guess at how long the answer takes.
    var SWEEP_PAUSE_MS = 3000;

    var cells = [];
    var table = null;
    var button = null;
    var timer = 0;
    var hue = -SWEEP_TO;

    // The scale of v2: 0xe0 is grey, and the value moves one channel by at most 0x1f. A value at or
    // above zero keeps the green channel, a value below zero keeps the red one - hence the pastel
    // green and the pastel pink of the screen.
    function valueToColor(value, limit) {
        var absolute = Math.abs(value);
        var delta = Math.ceil(Math.min(0x1f, absolute * 0x1f / limit));
        var plus = (0xe0 + delta).toString(16);
        var minus = (0xe0 - delta).toString(16);

        return value >= 0 ? minus + plus + minus : plus + minus + minus;
    }

    function pickRandomColor() {
        if (Math.random() < 0.1) {
            return ILL_COLOR;
        }

        return valueToColor(Math.random() * 2 - 1, 1);
    }

    function setCellColor(row, column, color) {
        cells[row][column].setAttribute('style', 'background-color: #' + color);
    }

    function setRandomColor() {
        setCellColor(
            Math.floor(Math.random() * HEIGHT),
            Math.floor(Math.random() * WIDTH),
            pickRandomColor()
        );
    }

    function drawTable(box) {
        var row;
        var column;
        var line;
        var cell;

        table = document.createElement('TABLE');
        cells = [];

        for (row = 0; row < HEIGHT; row++) {
            line = document.createElement('TR');
            cells[row] = [];

            for (column = 0; column < WIDTH; column++) {
                cell = document.createElement('TD');
                cells[row][column] = cell;
                line.appendChild(cell);
            }

            table.appendChild(line);
        }

        box.appendChild(table);
        table.setAttribute('style', 'position: absolute; width: 100%; height: 100%');
        timer = window.setInterval(setRandomColor, STEP_MS);
    }

    function release() {
        hue = -SWEEP_TO;

        if (button === null) {
            return;
        }

        button.removeAttribute('disabled');
        button.removeAttribute('style');
    }

    // The wash of a sent form: the whole table takes one colour, and the colour runs from grey
    // through green back to grey, then through pink to green again. The last step stops the timer
    // and re-enables the button after a pause: the answer to the form may still be on its way, and
    // a button disabled forever would be worse than a button pressed twice.
    function sweep() {
        if (hue >= SWEEP_TO) {
            window.clearInterval(timer);
            window.setTimeout(release, SWEEP_PAUSE_MS);

            return;
        }

        table.setAttribute(
            'style',
            'position: absolute; width: 100%; height: 100%; background-color: #' + valueToColor(hue, SWEEP_TO)
        );
        hue += SWEEP_STEP;
    }

    function sent() {
        var row;
        var column;

        if (button !== null) {
            button.setAttribute('disabled', 'disabled');
        }

        // The cells give their colour back before the wash: the wash is seen on the bare table,
        // which is what v2 did, and a table still holding random pastels would fight the wash.
        window.clearInterval(timer);

        for (row = 0; row < HEIGHT; row++) {
            for (column = 0; column < WIDTH; column++) {
                cells[row][column].removeAttribute('style');
            }
        }

        timer = window.setInterval(sweep, STEP_MS);
    }

    function initialize() {
        var box = document.getElementById('color_table');
        var strip = document.getElementById('password_div');
        var form = document.getElementById('login_form');
        var style;

        // All four ids are printed by views/login/form.php, and all four are looked for here. The
        // page that says the database is gone prints no form - there is nothing to fill in and
        // nothing to send - and the script leaves quietly, as the v2 one did by dying on its first
        // line: the visible result is the same, a still screen.
        if (box === null || strip === null || form === null) {
            return;
        }

        drawTable(box);
        button = document.getElementById('submit_button');
        style = strip.getAttribute('style');

        strip.setAttribute('style', 'display: none');
        window.setTimeout(function () {
            if (style === null) {
                strip.removeAttribute('style');

                return;
            }

            strip.setAttribute('style', style);
        }, HIDE_MS);

        form.addEventListener('submit', sent);
    }

    initialize();
})();
