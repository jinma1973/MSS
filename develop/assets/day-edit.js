/*
 * Форма правки дня: при 24 часах поле минут обнуляется и блокируется (записка, §7).
 *
 * Правило одно и то же на клиенте и на сервере: здесь оно оформлением, а на сервере — проверкой
 * (DayInput::isValidMinutes). Форма без этого скрипта всё равно рабочая: сервер отверг бы
 * «24 ч 30 мин» словами, но человек увидел бы ошибку только после сохранения — поэтому поле
 * блокируется сразу, как только выбраны полные сутки.
 *
 * Селекторы — по data-полям, а не по именам: имена полей форма получает только на шаге
 * сохранения (rows[N][...]), а этому скрипту имена не нужны вовсе.
 */
(function () {
    'use strict';

    var MAX_HOURS = 24;

    function syncRow(row) {
        var hours = row.querySelector('[data-field="Часы"]');
        var minutes = row.querySelector('[data-field="Минуты"]');

        if (!hours || !minutes) {
            return;
        }

        var full = Number(hours.value) === MAX_HOURS;

        minutes.disabled = full;

        if (full) {
            minutes.value = '0';
        }
    }

    Array.prototype.forEach.call(document.querySelectorAll('[data-day-row]'), function (row) {
        var hours = row.querySelector('[data-field="Часы"]');

        if (!hours) {
            return;
        }

        hours.addEventListener('change', function () {
            syncRow(row);
        });

        syncRow(row);
    });
})();