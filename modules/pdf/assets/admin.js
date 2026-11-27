(function () {
  'use strict';
  var C = window.WPPDF || {}, T = C.i18n || {};

  function post(data) {
    var fd = new FormData();
    Object.keys(data).forEach(function (k) { fd.append(k, data[k]); });
    return fetch(C.ajax, { method: 'POST', credentials: 'same-origin', body: fd }).then(function (r) { return r.json().then(function (j) { if (j === -1 || j === 0) throw new Error('Your session has expired. Please reload the page and try again.'); return j; }, function () { throw new Error(T.failed + ' (HTTP ' + r.status + ')'); }); });
  }

  // ---- scan: one small step per request, until the server says it is done ----
  // Progress bar and status line of the "Scan PDFs" action bar (family UI kit).
  function runScan(btn, restart) {
    var UI = window.WPSiteCheckerUI, bar = UI ? UI.progress('wppdf-progress') : null;
    var say = function (t) { if (UI) { UI.status('wppdf-status', t); } };
    var btns = document.querySelectorAll('[data-wppdf="scan"]');
    var first = restart, last = '', stall = 0, busy = 0;
    btns.forEach(function (b) { b.disabled = true; });
    if (bar) { bar.update(1, 100, ''); } say(T.starting || '');

    function fail(text) {
      say(text || T.error); if (bar) { bar.hide(); }
      btns.forEach(function (b) { b.disabled = false; });
    }
    (function next() {
      post({ action: 'wppdf_scan', nonce: C.nonce, restart: first ? 1 : 0 }).then(function (j) {
        first = false;
        if (!j || !j.success) { return fail(j && typeof j.data === 'string' ? j.data : T.error); }
        var d = j.data || {};
        if (d.error) { return fail(d.error); }
        if (d.busy) { if (++busy > 20) { return fail(T.busy); } return setTimeout(next, 2000); }
        busy = 0;
        if (bar) { bar.update(d.pct || 1, 100, ''); }
        say((T.scanning || 'Scanning…') + ' ' + (d.label || '') + ' · ' + (d.pct || 0) + '%');
        if (d.done) { window.location.href = C.after; return; }
        var sig = d.phase + ':' + d.pos;            // the scan must move forward: same place too often means something is wrong
        if (sig === last) { if (++stall > 6) { return fail(T.stalled); } } else { stall = 0; last = sig; }
        setTimeout(next, 50);
      }).catch(function (e) { fail(e && /HTTP/.test(e.message) ? e.message : T.network); });
    })();
  }

  document.addEventListener('click', function (e) {
    var b = e.target.closest ? e.target.closest('[data-wppdf="scan"]') : null;
    if (!b || b.disabled) { return; }
    e.preventDefault();
    runScan(b, b.getAttribute('data-restart') === '1');
  });

  // ---- duplicate manager: choose the copy to keep ----
  function fmt(n) {
    if (n >= 1048576) { return (Math.round(n / 104857.6) / 10) + ' MB'; }
    if (n >= 1024) { return Math.round(n / 1024) + ' KB'; }
    return n + ' B';
  }
  document.addEventListener('change', function (e) {
    var r = e.target;
    if (!r || r.type !== 'radio' || !r.closest) { return; }
    var g = r.closest('.wppdf-group');
    if (!g) { return; }
    var kept = 0;
    g.querySelectorAll('.wppdf-card').forEach(function (c) {
      var on = c.querySelector('input').checked;
      c.className = 'wppdf-card ' + (on ? 'keep' : 'candidate');
      var b = c.querySelector('.wppdf-badge');
      b.className = 'wppdf-badge ' + (on ? 'keep' : 'candidate');
      b.textContent = on ? T.keep : T.review;
      if (on) { kept = parseInt(c.getAttribute('data-size'), 10) || 0; }
      var x = c.querySelector('.wppdf-del'), l = x && x.nextElementSibling, linked = x && parseInt(x.getAttribute('data-rc'), 10) > 0;
      if (x && !c.classList.contains('gone')) {
        x.disabled = on || linked; x.checked = !on && !linked;
        l.textContent = on ? T.kept : (linked ? T.linked : T.remove);
      }
    });
    update();
    var s = g.querySelector('.wppdf-save');
    if (s) { s.textContent = fmt((parseInt(g.getAttribute('data-total'), 10) || 0) - kept); }
  });

  // ---- cleanup: ticked files go to the quarantine ----
  function f(str) {
    var a = Array.prototype.slice.call(arguments, 1), i = 0;
    return String(str).replace(/%(?:(\d+)\$)?([sd])/g, function (m, p) { return String(p ? a[p - 1] : a[i++]); });
  }
  function ticked() { return Array.prototype.slice.call(document.querySelectorAll('.wppdf-del:checked:not(:disabled)')); }
  function update() {
    var sel = document.getElementById('wppdf-sel');
    if (!sel) { return; }
    var t = ticked(), sum = 0;
    t.forEach(function (x) { sum += parseInt(x.getAttribute('data-size'), 10) || 0; });
    sel.textContent = f(T.selected, t.length, fmt(sum));
    var b = document.querySelector('[data-wppdf="remove"]');
    if (b) { b.disabled = !t.length; }
    document.querySelectorAll('.wppdf-clean-group').forEach(function (g) {
      var all = g.querySelectorAll('.wppdf-del:not(:disabled)'), on = g.querySelectorAll('.wppdf-del:checked:not(:disabled)'), h = g.querySelector('.wppdf-all');
      if (h) { h.checked = all.length > 0 && on.length === all.length; h.indeterminate = on.length > 0 && on.length < all.length; h.disabled = !all.length; }
    });
  }
  document.addEventListener('change', function (e) {
    var x = e.target;
    if (!x || !x.classList) { return; }
    if (x.classList.contains('wppdf-all')) {
      x.closest('.wppdf-clean-group').querySelectorAll('.wppdf-del:not(:disabled)').forEach(function (c) { c.checked = x.checked; });
    }
    if (x.classList.contains('wppdf-qall')) {
      document.querySelectorAll('.wppdf-q').forEach(function (c) { c.checked = x.checked; });
    }
    if (x.classList.contains('wppdf-del') || x.classList.contains('wppdf-all')) { update(); }
  });
  update();

  function esc(t) { var d = document.createElement('div'); d.textContent = t; return d.innerHTML; }

  function remove(btn) {
    var t = ticked(), msg = document.getElementById('wppdf-act-msg'), sum = 0;
    if (!t.length) { msg.className = 'wppdf-msg err'; msg.textContent = T.nothing; return; }
    t.forEach(function (x) { sum += parseInt(x.getAttribute('data-size'), 10) || 0; });
    if (!window.confirm(f(T.confirm, t.length, fmt(sum)))) { return; }
    var data = { action: 'wppdf_remove', nonce: C.nonce, ids: t.map(function (x) { return x.value; }).join(',') };
    t.forEach(function (x) { data['reason_' + x.value] = x.getAttribute('data-reason') || ''; });
    btn.disabled = true; msg.className = 'wppdf-msg'; msg.textContent = T.moving;
    post(data).then(function (j) {
      if (!j || !j.success) { throw new Error(j && j.data && j.data.message ? j.data.message : (typeof (j && j.data) === 'string' ? j.data : T.error)); }
      var d = j.data, gone = {};
      (d.ids || []).forEach(function (id) { gone[id] = 1; });
      t.forEach(function (x) {
        if (!gone[x.value]) { return; }
        x.checked = false; x.disabled = true;
        var row = x.closest('tr'), card = x.closest('.wppdf-card');
        if (row) { row.classList.add('wppdf-gone'); }
        if (card) { card.classList.add('gone'); }
      });
      var h = '<span>' + esc(f(T.moved, d.moved, d.bytes)) + '</span>';
      if (d.skipped && d.skipped.length) {
        h += '<br><span>' + esc(T.skipped) + '</span><ul class="wppdf-skip">' + d.skipped.map(function (s) { return '<li><b>' + esc(s[0]) + '</b>: ' + esc(s[1]) + '</li>'; }).join('') + '</ul>';
      }
      h += ' <a href="' + esc(C.quarantine) + '">' + esc(T.toQuarantine) + '</a>';
      msg.className = 'wppdf-msg ' + (d.moved ? 'ok' : 'err'); msg.innerHTML = h;
      update();
    }).catch(function (err) {
      msg.className = 'wppdf-msg err'; msg.textContent = err.message || T.network; btn.disabled = false;
    });
  }

  function restore(ids, btn) {
    var msg = document.getElementById('wppdf-q-msg');
    if (!ids.length) { msg.className = 'wppdf-msg err'; msg.textContent = T.nothing; return; }
    if (btn) { btn.disabled = true; }
    msg.className = 'wppdf-msg'; msg.textContent = T.restoring;
    post({ action: 'wppdf_restore', nonce: C.nonce, ids: ids.join(',') }).then(function (j) {
      if (!j || !j.success) { throw new Error(j && j.data && j.data.message ? j.data.message : T.error); }
      var d = j.data, h = esc(f(T.restored, d.restored));
      if (d.skipped && d.skipped.length) {
        h += '<br>' + esc(T.notRestored) + '<ul class="wppdf-skip">' + d.skipped.map(function (s) { return '<li><b>' + esc(s[0]) + '</b>: ' + esc(s[1]) + '</li>'; }).join('') + '</ul>';
      }
      msg.className = 'wppdf-msg ' + (d.restored ? 'ok' : 'err'); msg.innerHTML = h;
      (d.ids || []).forEach(function (id) {
        var c = document.querySelector('.wppdf-q[value="' + id + '"]');
        if (c) { var tr = c.closest('tr'); tr.classList.add('wppdf-gone'); c.checked = false; c.disabled = true; tr.querySelectorAll('button').forEach(function (b) { b.remove(); }); }
      });
      if (btn) { btn.disabled = false; }
    }).catch(function (err) { msg.className = 'wppdf-msg err'; msg.textContent = err.message || T.network; if (btn) { btn.disabled = false; } });
  }

  document.addEventListener('click', function (e) {
    var b = e.target.closest ? e.target.closest('[data-wppdf]') : null;
    if (!b || b.disabled) { return; }
    var a = b.getAttribute('data-wppdf');
    if (a === 'remove') { e.preventDefault(); remove(b); }
    else if (a === 'restore') { e.preventDefault(); restore([b.getAttribute('data-id')], b); }
    else if (a === 'restore-sel') {
      e.preventDefault();
      restore(Array.prototype.slice.call(document.querySelectorAll('.wppdf-q:checked:not(:disabled)')).map(function (c) { return c.value; }), b);
    }
  });
})();
