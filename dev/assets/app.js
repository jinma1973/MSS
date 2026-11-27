/* Таймер сессии. Файл только ASCII: сервер не сообщает кодировку для .js,
   поэтому любые не-ASCII символы здесь рискуют превратиться в мусор.
   Все тексты приходят из HTML через data-атрибуты. */
(function () {
  'use strict';

  var body = document.querySelector('[data-session-idle]');
  if (!body) {
    return;
  }

  var idle = parseInt(body.getAttribute('data-session-idle'), 10);
  if (!idle || idle <= 0) {
    return;
  }

  var timer = document.getElementById('session-timer');
  var warning = document.getElementById('session-warning');
  var deadline = Date.now() + idle * 1000;
  var warned = false;

  function pad(value) {
    return value < 10 ? '0' + value : '' + value;
  }

  function tick() {
    var left = Math.max(0, Math.round((deadline - Date.now()) / 1000));

    if (timer) {
      timer.textContent = pad(Math.floor(left / 60)) + ':' + pad(left % 60);
    }

    if (!warned && warning && left <= 300) {
      warned = true;
      warning.hidden = false;
    }

    if (left <= 0) {
      window.location.reload();
      return;
    }

    window.setTimeout(tick, 1000);
  }

  tick();
})();
