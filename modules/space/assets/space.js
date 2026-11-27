/* Disk Space: drives the scan (start / step / cancel) and the database measurement through the family UI kit's
 * progress bar and status line. The results are drawn on the server: the page reloads when a scan is done. */
(function () {
    'use strict';
    var B = window.CVDS_BOOT || {}, T = B.i18n || {}, UI = window.WPSiteCheckerUI;
    var btn = document.getElementById('cvds_scan'), cancel = document.getElementById('cvds_cancel');
    var bar = UI ? UI.progress('cvds_progress') : null, busy = false;
    function say(t) { if (UI) { UI.status('cvds_status', t); } }
    function sleep(ms) { return new Promise(function (r) { setTimeout(r, ms); }); }
    function request(action) {
        var body = new URLSearchParams({ action: action, nonce: B.nonce });
        return fetch(B.ajax || window.ajaxurl, { method: 'POST', credentials: 'same-origin', body: body }).then(function (r) {
            return r.json().catch(function () { throw new Error('HTTP ' + r.status); });
        }).then(function (j) {
            if (j === -1 || j === 0) { throw new Error('Your session has expired. Please reload the page and try again.'); }
            if (!j || !j.success) { throw new Error(j && typeof j.data === 'string' ? j.data : 'Operation failed'); }
            return j.data;
        });
    }
    function lock(on) { if (btn) { btn.disabled = on; } if (cancel) { cancel.hidden = !on; } }
    async function runDb() {
        say(T.db); if (bar) { bar.busy(T.db); }
        try { await request('cvds_db'); location.reload(); }
        catch (e) { say(T.dbFailed + ' ' + e.message); if (bar) { bar.hide(); } lock(false); }
    }
    async function drive(first) {
        if (busy) { return; } busy = true; lock(true);
        try {
            var r = first ? await request('cvds_start') : { done: false, percent: 1, details: T.continuing };
            while (true) {
                if (bar) { bar.update(Math.max(1, r.percent || 1), 100, ''); }
                say((T.scanning || '') + ' ' + (r.details || ''));
                if (r.done) { break; }
                if (r.busy) { await sleep(3000); }
                var err = null;
                for (var i = 0; i < 4; i++) { try { r = await request('cvds_step'); err = null; break; } catch (e) { err = e; await sleep(2000 * (i + 1)); } }
                if (err) { throw err; }
            }
            say(T.done); busy = false; await runDb();
        } catch (e) { say(T.error + ' ' + e.message); if (bar) { bar.hide(); } busy = false; lock(false); }
    }
    if (btn) { btn.addEventListener('click', function () { drive(true); }); }
    if (cancel) {
        cancel.addEventListener('click', function () {
            request('cvds_cancel').then(function () { location.reload(); }, function (e) { say(T.error + ' ' + e.message); });
        });
    }
    if (B.running) { drive(false); } else if (B.needDb && btn) { lock(true); runDb(); }
})();
