(function () {
  var KEY = 'agenda_sin_internet';
  var section = document.getElementById('agenda');
  var message = document.getElementById('mensaje');
  var list = document.getElementById('lista');

  function read(key) {
    try { return JSON.parse(localStorage.getItem(key) || 'null'); } catch (e) { return null; }
  }

  function wipe() {
    try { localStorage.removeItem(KEY); } catch (e) {}
  }

  function hide(text) {
    section.hidden = true;
    list.textContent = '';
    message.textContent = text;
  }

  function two(n) { return String(n).padStart(2, '0'); }

  function today() {
    var now = new Date();
    return now.getFullYear() + '-' + two(now.getMonth() + 1) + '-' + two(now.getDate());
  }

  function installed() {
    return window.matchMedia('(display-mode: standalone)').matches || navigator.standalone === true;
  }

  function valid() {
    var copy = read(KEY);
    if (!copy) return null;
    var user = read('user');
    var signed = false;
    try { signed = Boolean(localStorage.getItem('auth_token')) && !localStorage.getItem('platform_auth_token'); } catch (e) {}
    if (!signed || !user || user.id !== copy.owner || copy.day !== today() || !Array.isArray(copy.items)) {
      wipe();
      return null;
    }
    return copy;
  }

  function idle(copy) {
    var last = Number(localStorage.getItem('last_activity') || 0);
    return Date.now() - last > (Number(copy.idle_minutes) || 30) * 60000;
  }

  function line(parent, tag, text) {
    if (!text) return;
    var node = document.createElement(tag);
    node.textContent = text;
    parent.appendChild(node);
  }

  function show(copy) {
    message.textContent = 'Puedes mirar las citas de hoy. Para cambiarlas necesitas internet.';
    document.getElementById('titulo').textContent = 'Citas de hoy' + (copy.business ? ' en ' + copy.business : '');
    var saved = new Date(copy.saved_at);
    document.getElementById('hora').textContent = 'Última copia: ' + two(saved.getHours()) + ':' + two(saved.getMinutes()) + '. Puede haber cambios después de esa hora.';
    list.textContent = '';
    copy.items.forEach(function (row) {
      var item = document.createElement('li');
      line(item, 'b', row.time);
      var data = document.createElement('div');
      line(data, 'b', row.client);
      line(data, 'span', [row.service, row.pro, row.branch].filter(Boolean).join(' · '));
      var status = document.createElement('div');
      line(status, 'small', row.status);
      data.appendChild(status);
      item.appendChild(data);
      list.appendChild(item);
    });
    if (!copy.items.length) line(list, 'li', 'No había citas para hoy.');
    section.hidden = false;
  }

  function refresh() {
    var copy = valid();
    if (!copy || !installed()) return hide('Revisa tu conexión e inténtalo otra vez.');
    if (idle(copy)) return hide('Por seguridad ocultamos la agenda porque pasó un tiempo sin actividad. Vuelve a verla cuando tengas internet.');
    if (section.hidden) show(copy);
  }

  function active() {
    var copy = valid();
    if (!copy || idle(copy)) return refresh();
    try { localStorage.setItem('last_activity', String(Date.now())); } catch (e) {}
  }

  ['mousedown', 'keydown', 'touchstart', 'scroll'].forEach(function (name) { window.addEventListener(name, active, { passive: true }); });
  document.addEventListener('visibilitychange', refresh);
  document.getElementById('reintentar').addEventListener('click', function () { location.reload(); });
  window.addEventListener('online', function () { location.reload(); });
  setInterval(refresh, 5000);
  refresh();
})();
