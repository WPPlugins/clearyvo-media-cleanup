(function () {
  'use strict';
  var $ = function (s, r) { return (r || document).querySelector(s); };
  var $$ = function (s, r) { return Array.prototype.slice.call((r || document).querySelectorAll(s)); };
  var T = (window.WPMC && WPMC.i18n) || {};

  /** sprintf for %s, %d and %1$s / %2$d style placeholders. */
  function f(str) {
    var args = Array.prototype.slice.call(arguments, 1), i = 0;
    return String(str || '').replace(/%(?:(\d+)\$)?([sd])/g, function (m, pos, type) {
      var v = pos ? args[parseInt(pos, 10) - 1] : args[i++];
      return type === 'd' ? String(parseInt(v, 10) || 0) : String(v);
    });
  }
  function fmt(b) {
    var u = ['B', 'KB', 'MB', 'GB', 'TB'], i = 0;
    while (b >= 1024 && i < 4) { b /= 1024; i++; }
    return b.toFixed(i ? 1 : 0).replace('.', '.') + ' ' + u[i];
  }
  function sleep(ms) { return new Promise(function (r) { setTimeout(r, ms); }); }

  function post(action, data, timeoutMs) {
    var body = new URLSearchParams(Object.assign({ action: action, nonce: WPMC.nonce }, data || {}));
    var opts = { method: 'POST', credentials: 'same-origin', body: body, keepalive: body.toString().length < 60000 };
    // A request the server never answers (worker killed, proxy holding the connection) must not
    // leave the page waiting forever: abort it and let the caller retry.
    var ctl = (timeoutMs && typeof AbortController !== 'undefined') ? new AbortController() : null, timer = null;
    if (ctl) { opts.signal = ctl.signal; timer = setTimeout(function () { ctl.abort(); }, timeoutMs); }
    var status = 0;
    function fail(msg, retry) { var er = new Error(msg); er.retry = retry; return er; }   // retry: a passing problem, worth repeating
    return fetch(WPMC.ajax, opts)
      .then(function (r) { status = r.status; return r.json().then(function (j) { if (j === -1 || j === 0) throw new Error('Your session has expired. Please reload the page and try again.'); return j; }, function () { throw fail(f(T.badResponse, r.status), true); }); },
            function (e) { throw fail(e && e.name === 'AbortError' ? f(T.noAnswer, Math.round(timeoutMs / 1000)) : T.network, true); })
      .then(function (j) {
        if (timer) clearTimeout(timer);
        if (!j.success) throw fail(typeof j.data === 'string' ? j.data : T.reqFailed, status === 429);
        return j.data;
      }, function (e) { if (timer) clearTimeout(timer); throw e; });
  }

  // ---- scan -----------------------------------------------------------------------
  var busy = false;
  // Status line and progress bar of the "Scan images" action bar (family UI kit).
  var UI = window.WPSiteCheckerUI || null;
  var bar = UI ? UI.progress('wpmc-progress') : null;
  function setStatus(t) { if (UI) UI.status('wpmc-status', t); else { var s = $('#wpmc-status'); if (s) s.textContent = t; } }
  function setBar(p) { if (bar) bar.update(Number(p) || 0, 100, ''); }
  async function step() {
    var err;
    for (var i = 0; i < 5; i++) {
      try { return await post('wpmc_scan_step', null, 120000); } catch (e) {
        err = e;
        setStatus(f(T.retrying, i + 1, e.message));
        await sleep(2000 * (i + 1));
      }
    }
    throw err;
  }
  async function runScan(fresh) {
    if (busy) return; busy = true;
    $$('#wpmc-scan-start,#wpmc-scan-resume,#wpmc-scan-cancel,[data-wpmc="run-safe"],button[data-wpmc^="scan-"]').forEach(function (b) { b.disabled = true; });
    var st = $('#wpmc-status'); if (st && st.scrollIntoView) st.scrollIntoView({ block: 'center' });   // the progress is in view
    try {
      if (fresh) { setStatus(T.starting); setBar(0); await post('wpmc_scan_start'); }
      var r;
      do {
        r = await step();
        setStatus(r.message); setBar(r.pct);
        if (r.wait) await sleep(3000);   // another step still holds the lock: do not hammer the server
      } while (!r.done);
      setStatus(T.finished); if (bar) bar.finish('');
      setTimeout(function () { location.reload(); }, 600);
    } catch (e) {
      setStatus(f(T.error, e.message));
      busy = false;
      $$('#wpmc-scan-start,#wpmc-scan-resume,#wpmc-scan-cancel,[data-wpmc="run-safe"],button[data-wpmc^="scan-"]').forEach(function (b) { b.disabled = false; });
    }
  }
  var el;
  if ((el = $('#wpmc-scan-start'))) el.addEventListener('click', function () { runScan(true); });
  if ((el = $('#wpmc-scan-resume'))) el.addEventListener('click', function () { runScan(false); });
  function cancelScan() {
    if (!confirm(T.cancelConfirm)) return;
    post('wpmc_scan_cancel').then(function () { location.reload(); }, function (e) { setStatus(f(T.error, e.message)); qStatus(f(T.error, e.message)); });
  }
  if ((el = $('#wpmc-scan-cancel'))) el.addEventListener('click', cancelScan);
  // 1.24.2: "Scan now" / "Resume the scan" of a list opens the Overview with the scan started at once (the page
  // checked the link's nonce and left this marker). The address loses the parameters, so a reload does not start it again.
  var auto = $('[data-wpmc-auto]');
  if (auto) {
    try { var u = new URL(location.href); u.searchParams.delete('wpmc_scan'); u.searchParams.delete('_wpnonce'); history.replaceState(null, '', u.toString()); } catch (e0) { /* old browser: the address keeps them */ }
    if ($('#wpmc-scan-resume')) runScan(false); else if ($('#wpmc-scan-start')) runScan(true);
  }

  // ---- selection --------------------------------------------------------------------
  function boxes() { return $$('.wpmc-cb'); }
  function selected() { return boxes().filter(function (b) { return b.checked; }); }
  function updateCount() {
    boxes().forEach(function (b) { var c = b.closest('.wpmc-card'); if (c) c.classList.toggle('sel', b.checked); });
    var c = $('#wpmc-count'); if (!c || c.dataset.cat) return;   // lists of proposed files show the server-side count
    c.textContent = '';
    if (ALL && ALL.on) {
      var ids = allIds(), bytesA = ALL.bytes;
      boxes().forEach(function (b) { if (!b.checked && ALL.ids.indexOf(b.value) >= 0) bytesA -= Number(b.dataset.size) || 0; });
      c.appendChild(document.createTextNode(f(T.selectedAll, ids.length) + ' (' + fmt(Math.max(0, bytesA)) + ') · '));
      c.appendChild(link(T.onlyThisPage, function () { ALL.on = false; updateCount(); }));
      return;
    }
    var sel = selected(), bytes = sel.reduce(function (v, b) { return v + (Number(b.dataset.size) || 0); }, 0);
    c.textContent = sel.length ? f(T.selected, sel.length) + (bytes ? ' (' + fmt(bytes) + ')' : '') + ' · ' : '';
    if (ALL) c.appendChild(link(f(T.selAllPages, ALL.ids.length), function () { ALL.on = true; boxes().forEach(function (x) { if (!x.disabled) x.checked = true; }); updateCount(); }));
  }
  // 1.26.6: the whole list (every page) as one selection: #wpmc-all holds its ids; unticked rows of this page are left out.
  var ALL = (function () {
    var d = $('#wpmc-all'); if (!d) return null;
    return { on: true, ids: (d.dataset.ids || '').split(',').filter(Boolean), bytes: Number(d.dataset.bytes) || 0 };
  })();
  function allIds() {
    var off = {}; boxes().forEach(function (b) { if (!b.checked) off[b.value] = 1; });
    return ALL.ids.filter(function (id) { return !off[id]; });
  }
  function link(text, fn) {
    var a = document.createElement('a'); a.href = '#'; a.textContent = text;
    a.addEventListener('click', function (ev) { ev.preventDefault(); fn(); });
    return a;
  }
  document.addEventListener('change', function (e) {
    if (!e.target.classList) return;
    // 1.26.2: "Select all on this page" in the header of a list
    if (e.target.classList.contains('wpmc-cb-all')) {
      var tbl = e.target.closest('table'), on = e.target.checked;
      if (tbl) tbl.querySelectorAll('.wpmc-cb').forEach(function (b) { if (!b.disabled) b.checked = on; });
      updateCount();
      return;
    }
    if (e.target.classList.contains('wpmc-cb')) {
      updateCount();
      var t = e.target.closest('table'), all = t && t.querySelector('.wpmc-cb-all');
      if (all) { var bs = Array.prototype.filter.call(t.querySelectorAll('.wpmc-cb'), function (b) { return !b.disabled; }); all.checked = bs.length > 0 && bs.every(function (b) { return b.checked; }); }
    }
  });

  // ---- live-page check (1.26.3) ------------------------------------------------------
  document.addEventListener('click', function (e) {
    var b = e.target.closest && e.target.closest('[data-wpmc-live]');
    if (!b) return;
    e.preventDefault();
    var box = b.closest('.wpmc-live'), st = box && box.querySelector('.wpmc-live-status'), pid = box ? Number(box.dataset.post || 0) : 0;
    b.disabled = true;
    function step(pos) {
      return post('wpmc_live_check', { post: pid, pos: pos }, 90000).then(function (d) {
        if (st) st.textContent = (d.total ? Math.min(d.pos, d.total) + ' / ' + d.total + ' · ' : '') + (d.notes && d.notes.length ? d.notes.join(' ') : '');
        if (!d.done) return step(d.pos);
        var u = new URL(location.href); u.searchParams.set('live', 'absent'); u.searchParams.delete('paged'); u.searchParams.delete('live_auto'); location.href = u.toString();
      });
    }
    if (st) st.textContent = '…';
    step(0).catch(function (er) { b.disabled = false; if (st) st.textContent = er.message; });
  });

  // 1.26.5: arriving from Heavy images ("Move these items to the quarantine"): the check starts by itself.
  (function () { var a = document.querySelector('.wpmc-live[data-auto="1"] [data-wpmc-live]'); if (a) setTimeout(function () { a.click(); }, 300); })();

  // ---- quarantine -------------------------------------------------------------------
  function qStatus(t, html) { var s = $('#wpmc-q-status'); if (!s) return; if (html) s.innerHTML = t; else s.textContent = t; }
  function showSkips(reasons) {
    var log = $('#wpmc-q-log'); if (!log) return;
    log.textContent = '';
    var keys = Object.keys(reasons);
    if (!keys.length) return;
    var p = document.createElement('p'); p.textContent = T.skippedHead; log.appendChild(p);
    var ul = document.createElement('ul'); ul.style.listStyle = 'disc'; ul.style.marginLeft = '20px';
    keys.forEach(function (k) {
      var li = document.createElement('li');
      li.textContent = k + ': ' + reasons[k].n + (reasons[k].example ? ' (' + T.eg + ' ' + reasons[k].example + ')' : '');
      ul.appendChild(li);
    });
    log.appendChild(ul);
  }

  /** A request that fails for a passing reason (busy lock, slow host, dropped connection) is repeated a few times before the whole run stops. */
  async function postRetry(action, data, timeoutMs) {
    for (var attempt = 0; ; attempt++) {
      try { return await post(action, data, timeoutMs); }
      catch (e) {
        if (attempt >= 4 || !e.retry) throw e;
        await sleep(3000 + attempt * 2000);
      }
    }
  }

  /** opts: {ids:[...]} or {cats:['exact','orphan']}; dry = check only. */
  async function pass(opts, dry, report) {
    var total = { moved: 0, bytes: 0, seen: 0, reasons: {} };
    function add(r) {
      total.moved += r.moved; total.bytes += r.bytes; total.seen += r.seen;
      (r.skipped || []).forEach(function (s) {
        var why = s[1]; var o = total.reasons[why] || (total.reasons[why] = { n: 0, example: s[0] }); o.n++;
      });
      var extra = (r.skipped_n || 0) - (r.skipped || []).length;
      if (extra > 0) { var o2 = total.reasons[T.more] || (total.reasons[T.more] = { n: 0, example: '' }); o2.n += extra; }
      report(total);
    }
    if (opts.cats) {
      for (var c = 0; c < opts.cats.length; c++) {
        var cursor = 0, r;
        do {
          r = await postRetry('wpmc_q_run', { cat: opts.cats[c], cursor: cursor, dry: dry ? 1 : 0 }, 120000);
          cursor = r.cursor; add(r);
        } while (!r.done);
      }
    } else {
      var queue = opts.ids.slice();
      while (queue.length) {
        var part = queue.splice(0, 10), rr = await postRetry('wpmc_q_run', { ids: part.join(','), dry: dry ? 1 : 0 }, 120000);
        if (rr.rest) queue = rr.rest.split(',').concat(queue);   // the server stopped at its time budget: continue with the rest
        add(rr);
      }
    }
    return total;
  }

  function lockButtons(on) { $$('.wpmc button, .wpmc-ret input').forEach(function (b) { b.disabled = on; }); }

  async function quarantine(opts) {
    if (busy) return; busy = true; lockButtons(true);
    // Whole Media Library items (1.24.0): the same flow, with wording about items instead of files.
    var att = opts.kind === 'att' || !!(opts.cats && opts.cats.length && ['unused', 'attached'].indexOf(opts.cats[0]) >= 0);
    var tx = function (k) { return (att && T[k + 'Att']) || T[k]; };
    try {
      qStatus(f(tx('checking'), 0, 0));
      var dry = await pass(opts, true, function (t) { qStatus(f(tx('checking'), t.seen, t.moved)); });
      showSkips(dry.reasons);
      if (!dry.moved) { qStatus(T.noneOk); busy = false; lockButtons(false); return; }
      if (!confirm(f(tx('confirmMove'), dry.moved, fmt(dry.bytes), WPMC.retention))) { qStatus(T.cancelled); busy = false; lockButtons(false); return; }
      var real = await pass(opts, false, function (t) { qStatus(f(tx('moving'), t.moved, fmt(t.bytes))); });
      showSkips(real.reasons);
      var msg = document.createElement('span');
      msg.textContent = f(tx('done'), real.moved, fmt(real.bytes), WPMC.retention) + ' ';
      var a = document.createElement('a'); a.href = WPMC.quarantineUrl; a.textContent = T.openQ;
      var box = $('#wpmc-q-status'); box.textContent = ''; box.appendChild(msg); box.appendChild(a);
      setTimeout(function () { location.reload(); }, 4000);
    } catch (e) {
      qStatus(f(T.error, e.message));
      busy = false; lockButtons(false);
    }
  }

  async function simple(action) {
    var ids = selected().map(function (b) { return b.value; });
    if (!ids.length) { qStatus(T.nothingSel); return; }
    if (action === 'wpmc_q_purge' && !confirm(f(T.purgeConfirm, ids.length))) return;
    if (busy) return; busy = true; lockButtons(true);
    try {
      var msgs = [];
      for (var i = 0; i < ids.length; i += 25) { msgs.push((await post(action, { ids: ids.slice(i, i + 25).join(',') }, 120000)).message); }
      qStatus(msgs.join(' '));
      try { sessionStorage.setItem('wpmcFlash', msgs.join(' ')); } catch (e2) {}   // 1.25.3: shown again after the reload
      setTimeout(function () { location.reload(); }, 1200);
    } catch (e) { qStatus(f(T.error, e.message)); busy = false; lockButtons(false); }
  }

  document.addEventListener('change', function (e) {
    var t = e.target;
    if (t.name === 'wpmc-ret') {
      lockButtons(true);
      post('wpmc_q_retention', { days: t.value }).then(function () { WPMC.retention = Number(t.value); location.reload(); },
        function (er) { lockButtons(false); qStatus(f(T.error, er.message)); });
    }
  });

  document.addEventListener('click', function (e) {
    var b = e.target.closest ? e.target.closest('[data-wpmc]') : null;
    if (!b) return;
    var a = b.dataset.wpmc;
    // 1.24.2: the buttons of the "you cannot remove files now" notice and selection bar. Where the scan bar is on the
    // page (Overview) the scan runs here; elsewhere the link opens the Overview, which starts it.
    if (a === 'scan-now' || a === 'scan-resume') {
      var resume = $('#wpmc-scan-resume'), start = $('#wpmc-scan-start');
      if (resume || (a === 'scan-now' && start)) { e.preventDefault(); runScan(!resume); }
      return;
    }
    if (a === 'scan-cancel') { e.preventDefault(); cancelScan(); return; }
    if (a === 'select-page') { boxes().forEach(function (x) { x.checked = true; }); updateCount(); }
    else if (a === 'clear') { if (ALL) ALL.on = false; boxes().forEach(function (x) { x.checked = false; }); updateCount(); }
    else if (a === 'run') {
      var ids = ALL && ALL.on ? allIds() : selected().map(function (x) { return x.value; });
      if (!ids.length) { qStatus(T.nothingSel); return; }
      quarantine({ ids: ids, kind: b.dataset.kind || '' });
    }
    else if (a === 'restore') { simple('wpmc_q_restore'); }
    else if (a === 'purge') { simple('wpmc_q_purge'); }
  });

  // Preview links of Clearyvo Pro wrap an image without text: give them a name for screen readers.
  $$('a > img.wpmc-thumb, a > img.wpmc-prev').forEach(function (img) {
    var a = img.parentNode; if (img.getAttribute('alt') || a.getAttribute('aria-label')) return;
    a.setAttribute('aria-label', T.openFull || 'Open in full size');
  });

  // Tables printed by Clearyvo Pro (heaviest images, reports): scroll inside their own box on phones, like the kit's tables.
  $$('table.wpmc-table:not(.cvf-table)').forEach(function (t) {
    if (t.parentNode.classList.contains('cvf-table-scroll')) return;
    var box = document.createElement('div'); box.className = 'cvf-table-scroll'; box.setAttribute('role', 'region'); box.tabIndex = 0;
    var h = t.previousElementSibling; box.setAttribute('aria-label', h && /^H[23]$/.test(h.tagName) ? h.textContent : (T.table || 'Table'));
    t.parentNode.insertBefore(box, t); box.appendChild(t); t.classList.add('cvf-table');
  });

  // Helpers for add-ons that add their own screens and buttons (Clearyvo Pro).
  window.WPMCX = {
    $: $, $$: $$, T: T, f: f, fmt: fmt, sleep: sleep, post: post, postRetry: postRetry,
    quarantine: quarantine, qStatus: qStatus, lockButtons: lockButtons, boxes: boxes, updateCount: updateCount,
    isBusy: function () { return busy; }, setBusy: function (v) { busy = !!v; }
  };
  updateCount();
  // 1.25.3: the result of a restore or delete stays visible after the page reloads, at the top of the list.
  (function () {
    var m = ''; try { m = sessionStorage.getItem('wpmcFlash') || ''; sessionStorage.removeItem('wpmcFlash'); } catch (e) {}
    if (!m) return;
    var n = document.createElement('div'); n.className = 'notice notice-success inline wpmc-flash'; n.setAttribute('role', 'status');
    var p = document.createElement('p'); p.textContent = m; n.appendChild(p);
    var at = document.querySelector('.cvf-subnav') || document.querySelector('.wrap h1');
    if (at && at.parentNode) at.parentNode.insertBefore(n, at.nextSibling); else return;
    try { n.scrollIntoView({ block: 'center' }); } catch (e) {}
  })();
})();
