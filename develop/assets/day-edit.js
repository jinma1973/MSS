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

    /*
     * Перед отправкой поля минут включаются обратно: выключенное поле в запрос не попадает,
     * и строку с полными сутками сервер счёл бы неполной («не хватает полей»). Значение в таком
     * поле уже ноль, а правило «при 24 часах минут нет» сервер проверит сам.
     */
    document.addEventListener('submit', function (event) {
        var form = event.target;

        if (!form || typeof form.querySelectorAll !== 'function') {
            return;
        }

        Array.prototype.forEach.call(form.querySelectorAll('[data-field="Минуты"]'), function (minutes) {
            minutes.disabled = false;
        });
    });
})();