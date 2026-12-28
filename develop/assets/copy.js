/*
 * The copy button of the issued password: the card of a person shows the password once, and the
 * button puts it into the clipboard (decision 129).
 *
 * There is not one Russian letter here, and that is not a matter of taste. The server does not
 * report the encoding of a .js file, and the phone guesses windows-1251 (architecture/01): a
 * Russian word inside a selector would not match the UTF-8 attribute of the page, and the script
 * would silently do nothing. So the words of the button come from the markup (data-word-*) and the
 * script keeps the label the page printed as its fallback.
 *
 * The password is taken from the page, not built here: the six signs are printed by the server, and
 * the script only carries them to the clipboard. It is a convenience, as everything on the client
 * side: with the script off the password is still on the card, and the card says so - the words
 * beside it ask the reader to write it down, and they do not promise a button that works.
 *
 * Two ways to the clipboard, and the second one is not a leftover. `navigator.clipboard` exists
 * only in a secure context: on a page served over http it is undefined, and a button that silently
 * does nothing would be worse than no button at all. The second way is the old one - a field with
 * the text, selected whole, and `document.execCommand('copy')`, which works without https. The
 * field is hidden and moved off the screen by the rule .clipboard of main.css, and that name is
 * checked in both files, so that the rule and the script cannot drift apart (journal 109).
 *
 * The button says what happened: the word of the markup for a moment, and the word asking to
 * select the password by hand when both ways failed. Silence would leave the reader guessing
 * whether the password is in the clipboard or not - and the password is shown once.
 */
(function () {
    'use strict';

    var FIELD_ID = 'password';
    var BUTTON_ID = 'password-copy';
    var COPIED_MS = 2000;

    var field = document.getElementById(FIELD_ID);
    var button = document.getElementById(BUTTON_ID);

    // The button belongs to a card whose password has just been issued: without the password on the
    // page there is nothing to copy, and without the button there is nothing to press. Both are
    // printed by the same markup, and the script leaves quietly when either of them is absent - it
    // is loaded by every card, and a card without a fresh password has neither (decision 129).
    if (field === null || button === null) {
        return;
    }

    var label = button.textContent;
    var timer = 0;

    function word(name, fallback) {
        var value = button.getAttribute('data-word-' + name);

        return value === null ? fallback : value;
    }

    function report(text) {
        button.textContent = text;

        window.clearTimeout(timer);
        timer = window.setTimeout(function () {
            button.textContent = label;
        }, COPIED_MS);
    }

    // The old way: a field carrying the text, selected whole. It is put into the document because
    // only what the document carries can be selected, and its appearance is the rule .clipboard
    // (main.css) - an invisible field off the screen, so that the card does not move.
    function legacy(text) {
        var box = document.createElement('textarea');
        var done = false;

        box.className = 'clipboard';
        box.value = text;
        box.setAttribute('readonly', '');
        document.body.appendChild(box);
        box.select();

        try {
            done = document.execCommand('copy');
        } catch (e) {
            done = false;
        }

        document.body.removeChild(box);

        return done;
    }

    function copied(ok) {
        report(ok ? word('copied', label) : word('failed', label));
    }

    button.addEventListener('click', function () {
        var text = field.textContent;

        if (navigator.clipboard && navigator.clipboard.writeText) {
            navigator.clipboard.writeText(text).then(
                function () {
                    copied(true);
                },
                function () {
                    copied(legacy(text));
                }
            );

            return;
        }

        copied(legacy(text));
    });
})();
