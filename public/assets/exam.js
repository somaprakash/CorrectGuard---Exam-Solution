/* ExamGuard - locked exam screen (single page, no navigation after Start). */
(function () {
  'use strict';

  const CFG = JSON.parse(document.getElementById('cfg').textContent);
  const $ = (id) => document.getElementById(id);
  const pad = (n) => (n < 10 ? '0' : '') + n;
  const hms = (s) => { s = Math.max(0, Math.floor(s)); return pad(Math.floor(s / 3600)) + ':' + pad(Math.floor((s % 3600) / 60)) + ':' + pad(s % 60); };
  const uid = () => Date.now().toString(36) + '-' + Math.random().toString(36).slice(2, 10);
  function el(tag, cls, text) {
    const e = document.createElement(tag);
    if (cls) e.className = cls;
    if (text !== undefined && text !== null) e.textContent = text;
    return e;
  }

  /* ------------------------------------------------------------------ waiting room */
  if (CFG.mode === 'wait') {
    const t0 = performance.now();
    (function tick() {
      const left = CFG.opens_in - (performance.now() - t0) / 1000;
      $('waitClock').textContent = hms(Math.ceil(left));
      if (left <= 0) { location.reload(); return; }
      setTimeout(tick, 250);
    })();
    return;
  }

  /* ------------------------------------------------------------------ state */
  let S = null;                 // payload from api begin
  let secs = [];                // [{name, idx:[question indexes]}]
  let ans = {};                 // qid -> {r, m, v, seq}
  let pending = {};             // qid -> item not yet confirmed by server
  let lastSeq = 0;
  let cur = 0;
  let active = false;           // exam screen is live and protected
  let finished = false;
  let submitting = false;
  let flushing = false;
  let flushTimer = null;
  let endAt = 0;                // performance.now() value when time runs out
  let violations = 0;
  let episode = null;           // current unresolved violation episode
  const maxViol = CFG.maxViol || 0;
  const lastInfo = {};
  let warned5 = false, warned1 = false;
  let timers = [];

  /* ------------------------------------------------------------------ helpers */
  function fsEl() { return document.fullscreenElement || document.webkitFullscreenElement || null; }
  function reqFs() {
    const d = document.documentElement;
    const f = d.requestFullscreen || d.webkitRequestFullscreen;
    if (!f) return Promise.reject(new Error('unsupported'));
    try {
      const r = f.call(d, { navigationUI: 'hide' });
      return r && r.then ? r : Promise.resolve();
    } catch (e) { return Promise.reject(e); }
  }
  function exitFs() {
    try { const f = document.exitFullscreen || document.webkitExitFullscreen; if (f && fsEl()) { const r = f.call(document); if (r && r.catch) r.catch(() => {}); } } catch (e) { /* ignore */ }
  }
  function lockKeys() {
    try { if (navigator.keyboard && navigator.keyboard.lock) navigator.keyboard.lock(['Escape']).catch(() => {}); } catch (e) { /* ignore */ }
  }
  function toast(msg) {
    const t = $('toast');
    t.textContent = msg;
    t.classList.add('show');
    clearTimeout(toast._t);
    toast._t = setTimeout(() => t.classList.remove('show'), 3500);
  }
  function api(action, body) {
    body = body || {};
    body.exam_id = CFG.examId;
    return fetch(CFG.api + '?action=' + action, {
      method: 'POST', credentials: 'same-origin', cache: 'no-store',
      headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': CFG.csrf },
      body: JSON.stringify(body),
    }).then((res) => res.json().catch(() => ({ ok: false, error: 'bad_json' })));
  }
  function every(fn, ms) { const id = setInterval(fn, ms); timers.push(id); return id; }

  /* ------------------------------------------------------------------ intro / start / resume */
  const btnStart = $('btnStart');
  const agree = $('agree');
  function introMsg(msg) { const m = $('introMsg'); m.hidden = !msg; m.textContent = msg || ''; }

  if (CFG.mode === 'resume') {
    const e0 = performance.now();
    const upd = () => { const left = CFG.remaining - (performance.now() - e0) / 1000; $('resumeTimer').textContent = hms(Math.ceil(left)); if (left <= -2 && !active) location.reload(); };
    upd(); setInterval(upd, 500);
  }
  if (agree) agree.addEventListener('change', () => { btnStart.disabled = !agree.checked; });

  btnStart.addEventListener('click', () => {
    if (btnStart.disabled) return;
    introMsg('');
    btnStart.disabled = true;
    // Full screen must be requested directly inside the click handler.
    reqFs().then(() => {
      lockKeys();
      return api('begin').then(handleBegin);
    }, () => {
      introMsg('Full-screen mode is required for this exam. Please allow full screen (use Chrome, Edge or Firefox on a desktop/laptop) and try again.');
      btnStart.disabled = (agree && !agree.checked);
    }).catch(() => {
      exitFs();
      introMsg('Could not reach the server. Check your internet connection and try again.');
      btnStart.disabled = false;
    });
  });

  function handleBegin(j) {
    if (j.error === 'auth') { fatal(j.message); return; }
    if (!j.ok) { exitFs(); introMsg(j.message || 'Could not start the exam.'); btnStart.disabled = false; return; }
    if (j.finished) { handleFinished(j); return; }
    initExam(j);
  }

  /* ------------------------------------------------------------------ exam init */
  function initExam(j) {
    S = j;
    ans = {};
    const raw = j.answers || {};
    Object.keys(raw).forEach((k) => { ans[k] = { r: raw[k].r, m: raw[k].m, v: raw[k].v, seq: 0 }; });
    loadPending();
    violations = j.violations || 0;
    endAt = performance.now() + j.remaining * 1000;

    secs = [];
    S.questions.forEach((q, i) => {
      if (!secs.length || secs[secs.length - 1].name !== q.section) secs.push({ name: q.section, idx: [] });
      secs[secs.length - 1].idx.push(i);
    });

    $('xTitle').textContent = S.exam.title;
    $('xName').textContent = S.candidate.name;
    $('xId').textContent = S.candidate.id;
    $('stage-intro').hidden = true;
    $('stage-exam').hidden = false;
    document.body.classList.add('locked');

    active = true;
    installGuards();
    cur = 0;
    render();
    tick();
    every(tick, 250);
    every(() => { if (Object.keys(pending).length) flush(); }, 4000);
    every(ping, 12000);
    flush();

    if (!fsEl()) openEpisode('fullscreen_exit');
  }

  /* ------------------------------------------------------------------ answers & autosave */
  const key = () => 'eg_pending_' + (S ? S.attempt_id : '0');
  function persist() { try { localStorage.setItem(key(), JSON.stringify(pending)); } catch (e) { /* storage full / blocked */ } }
  function loadPending() {
    try {
      const p = JSON.parse(localStorage.getItem(key()) || '{}');
      Object.keys(p).forEach((qid) => {
        const it = p[qid];
        ans[qid] = { r: it.r, m: it.m, v: it.v, seq: it.seq };
        pending[qid] = it;
        lastSeq = Math.max(lastSeq, it.seq || 0);
      });
    } catch (e) { /* ignore */ }
  }
  function clearPending() { pending = {}; try { localStorage.removeItem(key()); } catch (e) { /* ignore */ } }

  function touch(qid, patch) {
    const k = String(qid);
    const a = ans[k] || (ans[k] = { r: null, m: 0, v: 0, seq: 0 });
    Object.keys(patch).forEach((p) => { a[p] = patch[p]; });
    lastSeq = Math.max(Date.now(), lastSeq + 1);
    a.seq = lastSeq;
    pending[k] = { qid: Number(qid), r: a.r, m: a.m ? 1 : 0, v: a.v ? 1 : 0, seq: a.seq };
    persist();
    setSave('saving');
    clearTimeout(flushTimer);
    flushTimer = setTimeout(flush, 500);
  }

  function setSave(state) {
    const s = $('xSave');
    s.className = 'x-save ' + state;
    if (state === 'saving') s.textContent = 'Saving...';
    else if (state === 'saved') s.textContent = 'All answers saved ✓ ' + new Date().toLocaleTimeString();
    else if (state === 'offline') s.textContent = 'Offline: answers are kept on this device and will be sent when the connection returns.';
    else s.textContent = 'Could not save. Retrying...';
  }

  function flush() {
    if (flushing || finished) return;
    const items = Object.keys(pending).map((k) => pending[k]);
    if (!items.length) { setSave('saved'); return; }
    flushing = true;
    api('save', { items: items }).then((j) => {
      if (j.error === 'auth') { fatal(j.message); return; }
      if (j.ok && j.finished) { handleFinished(j); return; }
      if (j.ok) {
        items.forEach((it) => { const p = pending[it.qid]; if (p && p.seq === it.seq) delete pending[it.qid]; });
        persist();
        syncRemaining(j.remaining);
        if (typeof j.violations === 'number') violations = Math.max(violations, j.violations);
        setSave(Object.keys(pending).length ? 'saving' : 'saved');
      } else {
        setSave('error');
      }
    }).catch(() => setSave('offline')).then(() => {
      flushing = false;
      if (!finished && Object.keys(pending).length) { clearTimeout(flushTimer); flushTimer = setTimeout(flush, 2500); }
    });
  }

  function ping() {
    if (!active || submitting) return;
    api('ping').then((j) => {
      if (j.error === 'auth') { fatal(j.message); return; }
      if (j.ok && j.finished) { handleFinished(j); return; }
      if (j.ok) { syncRemaining(j.remaining); violations = Math.max(violations, j.violations || 0); }
    }).catch(() => {});
  }

  /* ------------------------------------------------------------------ timer */
  function remaining() { return Math.max(0, Math.ceil((endAt - performance.now()) / 1000)); }
  function syncRemaining(serverRem) {
    if (typeof serverRem !== 'number') return;
    if (Math.abs(serverRem - remaining()) > 2) endAt = performance.now() + serverRem * 1000;
  }
  function tick() {
    if (!active) return;
    const r = remaining();
    const t = hms(r);
    $('xTimer').textContent = t;
    $('ovTimer').textContent = t;
    $('xTimer').parentNode.classList.toggle('low', r <= 300);
    if (r <= 300 && r > 60 && !warned5) { warned5 = true; toast('Only 5 minutes left.'); }
    if (r <= 60 && r > 0 && !warned1) { warned1 = true; toast('Only 1 minute left!'); }
    if (r <= 0 && !submitting) { doSubmit('time'); }
    // Still away from the exam: count another violation every 20 s.
    if (episode && Date.now() - episode.lastCount > 20000) {
      episode.lastCount = Date.now();
      reportViolation(episode.type, 'still away from exam');
    }
  }

  /* ------------------------------------------------------------------ rendering */
  function isAns(q, a) {
    if (!a || a.r === null || a.r === undefined) return false;
    if (Array.isArray(a.r)) return a.r.length > 0;
    return String(a.r).trim() !== '';
  }
  function status(i) {
    const q = S.questions[i];
    const a = ans[String(q.id)];
    const answered = isAns(q, a);
    if (a && a.m && answered) return 'am';
    if (a && a.m) return 'mk';
    if (answered) return 'an';
    if (a && a.v) return 'na';
    return 'nv';
  }
  const LEG = [['an', 'Answered'], ['na', 'Not answered'], ['nv', 'Not visited'], ['mk', 'Marked for review'], ['am', 'Answered & marked for review']];

  function curSection() { return secs.find((s) => s.idx.indexOf(cur) !== -1) || secs[0]; }

  function renderChrome() {
    // section tabs
    const nav = $('xSections');
    nav.textContent = '';
    const cs = curSection();
    secs.forEach((s) => {
      const b = el('button', 'x-tab' + (s === cs ? ' on' : ''), s.name);
      b.addEventListener('click', () => go(s.idx[0]));
      nav.appendChild(b);
    });
    // legend with counts
    const counts = { an: 0, na: 0, nv: 0, mk: 0, am: 0 };
    S.questions.forEach((q, i) => { counts[status(i)]++; });
    const lg = $('xLegend');
    lg.textContent = '';
    LEG.forEach((l) => {
      const row = el('div', 'x-leg');
      row.appendChild(el('span', 'pal pal-' + l[0], String(counts[l[0]])));
      row.appendChild(el('span', '', l[1]));
      lg.appendChild(row);
    });
    // palette of current section
    $('xPalName').textContent = cs.name;
    const g = $('xGrid');
    g.textContent = '';
    cs.idx.forEach((i, n) => {
      const b = el('button', 'pal pal-' + status(i) + (i === cur ? ' cur' : ''), String(n + 1));
      b.addEventListener('click', () => go(i));
      g.appendChild(b);
    });
    $('btnPrev').disabled = cur === 0;
    $('btnNext').disabled = cur === S.questions.length - 1;
  }

  function render() {
    const q = S.questions[cur];
    const cs = curSection();
    const a = ans[String(q.id)] || null;
    if (!a || !a.v) touch(q.id, { v: 1 });

    $('xQno').textContent = 'Question ' + (cs.idx.indexOf(cur) + 1) + ' of ' + cs.idx.length + '  ·  ' + cs.name;
    $('xMarks').textContent = 'Marks: +' + q.marks + (q.negative > 0 ? '  |  Negative: −' + q.negative : '');
    $('xQtext').textContent = q.text;
    const img = $('xQimg');
    if (q.image) { img.src = q.image; img.hidden = false; } else { img.hidden = true; img.removeAttribute('src'); }

    const hints = {
      single: 'Select ONE option.',
      multiple: 'Select ALL correct options. Marks are awarded only if your selection is exactly right.',
      numeric: 'Type your numerical answer.',
      text: 'Type your answer in the box.',
      descriptive: 'Write your answer in the box below. It will be evaluated manually.',
    };
    $('xHint').textContent = hints[q.type] || '';

    const box = $('xOpts');
    box.textContent = '';
    const cur_a = ans[String(q.id)];
    const val = cur_a ? cur_a.r : null;

    if (q.type === 'single' || q.type === 'multiple') {
      q.options.forEach((o) => {
        const lab = el('label', 'x-opt');
        const inp = document.createElement('input');
        inp.type = q.type === 'single' ? 'radio' : 'checkbox';
        inp.name = 'opt';
        inp.value = o.id;
        inp.checked = q.type === 'single' ? Number(val) === o.id : Array.isArray(val) && val.indexOf(o.id) !== -1;
        inp.addEventListener('change', () => {
          if (q.type === 'single') {
            touch(q.id, { r: o.id });
          } else {
            const ids = Array.prototype.slice.call(box.querySelectorAll('input:checked')).map((x) => Number(x.value)).sort((x, y) => x - y);
            touch(q.id, { r: ids.length ? ids : null });
          }
          renderChrome();
        });
        lab.appendChild(inp);
        lab.appendChild(el('span', '', o.text));
        box.appendChild(lab);
      });
    } else if (q.type === 'descriptive') {
      const ta = el('textarea', 'x-area');
      ta.rows = 10; ta.maxLength = 8000; ta.value = val || '';
      const cnt = el('div', 'x-count', (ta.value.length) + ' / 8000');
      ta.addEventListener('input', () => { cnt.textContent = ta.value.length + ' / 8000'; touch(q.id, { r: ta.value.trim() ? ta.value : null }); renderChromeSoon(); });
      box.appendChild(ta); box.appendChild(cnt);
    } else {
      const inp = el('input', 'x-input');
      inp.type = 'text'; inp.autocomplete = 'off'; inp.spellcheck = false;
      inp.value = val === null || val === undefined ? '' : val;
      if (q.type === 'numeric') { inp.inputMode = 'decimal'; inp.maxLength = 26; } else { inp.maxLength = 200; }
      inp.addEventListener('input', () => {
        if (q.type === 'numeric') { const c = inp.value.replace(/[^0-9.\-]/g, ''); if (c !== inp.value) inp.value = c; }
        touch(q.id, { r: inp.value.trim() === '' ? null : inp.value.trim() });
        renderChromeSoon();
      });
      box.appendChild(inp);
    }
    renderChrome();
    $('xQ').scrollTop = 0;
  }
  let chromeT = null;
  function renderChromeSoon() { clearTimeout(chromeT); chromeT = setTimeout(renderChrome, 250); }

  function go(i) {
    if (i < 0 || i >= S.questions.length) return;
    cur = i;
    render();
    flush();
  }
  function next(msgAtEnd) {
    if (cur < S.questions.length - 1) go(cur + 1);
    else { renderChrome(); if (msgAtEnd !== false) toast('This is the last question. Use Submit exam when you are done.'); }
  }

  $('btnSave').addEventListener('click', () => { const q = S.questions[cur]; touch(q.id, { m: 0 }); next(); });
  $('btnMark').addEventListener('click', () => { const q = S.questions[cur]; touch(q.id, { m: 1 }); next(); });
  $('btnClear').addEventListener('click', () => { const q = S.questions[cur]; touch(q.id, { r: null }); render(); });
  $('btnPrev').addEventListener('click', () => go(cur - 1));
  $('btnNext').addEventListener('click', () => next());

  /* ------------------------------------------------------------------ submit */
  $('btnSubmit').addEventListener('click', openSummary);
  $('sumNo').addEventListener('click', () => { $('modal').hidden = true; });
  $('sumYes').addEventListener('click', () => { $('modal').hidden = true; doSubmit('manual'); });

  function openSummary() {
    flush();
    const tbl = el('table', 'sumtbl');
    const head = el('tr');
    ['Section', 'Questions', 'Answered', 'Not answered', 'Marked for review', 'Answered & marked', 'Not visited'].forEach((h) => head.appendChild(el('th', '', h)));
    tbl.appendChild(head);
    secs.forEach((s) => {
      const c = { an: 0, na: 0, nv: 0, mk: 0, am: 0 };
      s.idx.forEach((i) => { c[status(i)]++; });
      const tr = el('tr');
      [s.name, s.idx.length, c.an, c.na, c.mk, c.am, c.nv].forEach((v) => tr.appendChild(el('td', '', String(v))));
      tbl.appendChild(tr);
    });
    const box = $('sumTable');
    box.textContent = '';
    box.appendChild(tbl);
    $('modal').hidden = false;
  }

  function doSubmit(reason) {
    if (submitting || finished) return;
    submitting = true;
    showOverlay(reason === 'time' ? "Time's up" : 'Submitting', reason === 'time' ? 'Your exam is being submitted automatically...' : 'Submitting your exam, please wait...', null);
    const items = Object.keys(pending).map((k) => pending[k]);
    (function attempt(n) {
      const retry = () => {
        if (reason === 'time' || n < 6) setTimeout(() => attempt(n + 1), 2000);
        else { submitting = false; hideOverlay(); toast('Could not reach the server. Check your connection and press Submit again.'); }
      };
      api('submit', { items: items, reason: reason }).then((j) => {
        if (j.ok && j.finished) handleFinished(j);
        else if (j.error === 'auth') fatal(j.message);
        else retry();
      }).catch(retry);
    })(0);
  }

  /* ------------------------------------------------------------------ overlay */
  function showOverlay(title, msg, btnText, onBtn) {
    $('ovTitle').textContent = title;
    $('ovMsg').textContent = msg;
    const b = $('ovBtn');
    b.hidden = !btnText;
    if (btnText) b.textContent = btnText;
    b.onclick = onBtn || null;
    $('overlay').hidden = false;
  }
  function hideOverlay() { $('overlay').hidden = true; }

  /* ------------------------------------------------------------------ violations */
  const EPI = {
    fullscreen_exit: 'You exited full-screen mode.',
    tab_switch: 'You switched to another tab or window.',
    window_blur: 'The exam window lost focus.',
  };
  function violationText() {
    const base = EPI[episode.type] || 'A violation was detected.';
    if (maxViol > 0) {
      if (violations > maxViol) return base + ' Your exam is being submitted.';
      if (violations === maxViol) return base + ' FINAL WARNING (' + violations + ' of ' + maxViol + '): the next violation will submit your exam automatically.';
      if (violations > 0) return base + ' Warning ' + violations + ' of ' + maxViol + '. This has been recorded.';
    }
    return base + ' This has been recorded.';
  }
  function openEpisode(type) {
    if (!active || submitting || finished || episode) return;
    episode = { type: type, lastCount: Date.now() };
    showOverlay('Warning: exam rules violated', 'Recording...', 'Return to exam (full screen)', onReturn);
    reportViolation(type, '');
  }
  function onReturn() {
    reqFs().then(() => { lockKeys(); window.focus(); setTimeout(checkResolved, 150); }, () => {
      $('ovMsg').textContent = violationText() + ' Full screen could not be entered: press F11 or allow full screen and click again.';
    });
  }
  function checkResolved() {
    if (!episode || submitting) return;
    if (!document.hidden && fsEl() && document.hasFocus()) { episode = null; hideOverlay(); }
  }
  function reportViolation(type, detail) {
    const body = { type: type, detail: detail || '', cid: uid() };
    const send = (n) => {
      api('violation', body).then((j) => {
        if (j.error === 'auth') { fatal(j.message); return; }
        if (j.ok && j.finished) { handleFinished(j); return; }
        if (j.ok) {
          syncRemaining(j.remaining);
          if (j.counted) { violations = j.violations; if (episode) $('ovMsg').textContent = violationText(); }
        }
      }).catch(() => { if (n < 20 && !finished) setTimeout(() => send(n + 1), 3000); });
    };
    send(0);
  }
  function info(type, detail) {
    if (!active) return;
    const now = Date.now();
    if (lastInfo[type] && now - lastInfo[type] < 5000) return;
    lastInfo[type] = now;
    reportViolation(type, detail);
  }

  /* ------------------------------------------------------------------ browser guards */
  let guardsOn = false;
  function installGuards() {
    if (guardsOn) return;
    guardsOn = true;

    // Tab switch / focus loss / leaving full screen
    document.addEventListener('visibilitychange', () => {
      if (!active) return;
      if (document.hidden) openEpisode('tab_switch'); else setTimeout(checkResolved, 100);
    });
    window.addEventListener('blur', () => { if (active) setTimeout(() => { if (!document.hasFocus()) openEpisode('window_blur'); }, 60); });
    window.addEventListener('focus', () => setTimeout(checkResolved, 100));
    ['fullscreenchange', 'webkitfullscreenchange'].forEach((ev) => document.addEventListener(ev, () => {
      if (!active) return;
      if (!fsEl()) openEpisode('fullscreen_exit'); else setTimeout(checkResolved, 100);
    }));

    // Back button trap
    try { history.replaceState({ eg: 1 }, '', location.href); history.pushState({ eg: 2 }, '', location.href); } catch (e) { /* ignore */ }
    window.addEventListener('popstate', () => {
      if (!active) return;
      try { history.pushState({ eg: 2 }, '', location.href); } catch (e) { /* ignore */ }
      info('back_navigation', 'Back button pressed');
      toast('You cannot go back during the exam.');
    });

    // Refresh / close prompt + beacon on real unload
    window.addEventListener('beforeunload', (e) => { if (active) { e.preventDefault(); e.returnValue = ''; } });
    window.addEventListener('pagehide', () => {
      if (!active || submitting) return;
      try {
        const items = Object.keys(pending).map((k) => pending[k]);
        if (items.length) navigator.sendBeacon(CFG.api + '?action=save', new Blob([JSON.stringify({ exam_id: CFG.examId, _csrf: CFG.csrf, items: items })], { type: 'application/json' }));
        navigator.sendBeacon(CFG.api + '?action=violation', new Blob([JSON.stringify({ exam_id: CFG.examId, _csrf: CFG.csrf, type: 'page_unload', detail: 'Page closed or reloaded', cid: uid() })], { type: 'application/json' }));
      } catch (e) { /* ignore */ }
    });

    // Clipboard / context menu / drag
    const block = (type, label) => (e) => {
      if (!active) return;
      e.preventDefault();
      info(type, label);
      toast('This action is disabled during the exam.');
    };
    document.addEventListener('copy', block('copy_attempt', 'copy'), true);
    document.addEventListener('cut', block('copy_attempt', 'cut'), true);
    document.addEventListener('paste', block('paste_attempt', 'paste'), true);
    document.addEventListener('contextmenu', block('context_menu', 'right-click'), true);
    document.addEventListener('dragstart', (e) => { if (active) e.preventDefault(); }, true);
    window.addEventListener('beforeprint', () => info('print_attempt', 'print'));

    // Keyboard shortcuts
    document.addEventListener('keydown', (e) => {
      if (!active) return;
      const k = e.key || '';
      const kl = k.toLowerCase();
      const ctrl = e.ctrlKey || e.metaKey;
      const tag = (e.target && e.target.tagName) || '';
      const editable = tag === 'INPUT' || tag === 'TEXTAREA';
      let type = null;

      if (k === 'F12' || (ctrl && e.shiftKey && ['i', 'j', 'c', 'k'].indexOf(kl) !== -1) || (e.metaKey && e.altKey && ['i', 'j', 'c', 'u'].indexOf(kl) !== -1) || (ctrl && kl === 'u')) type = 'devtools_key';
      else if (k === 'F5' || (ctrl && kl === 'r')) type = 'reload_attempt';
      else if (ctrl && kl === 'p') type = 'print_attempt';
      else if (ctrl && ['c', 'v', 'x'].indexOf(kl) !== -1) type = (kl === 'v') ? 'paste_attempt' : 'copy_attempt';
      else if (ctrl && ['s', 'f', 'g', 'h', 'j', 'l', 'o', 'd', 'e'].indexOf(kl) !== -1) type = 'blocked_key';
      else if (k === 'F11' || k === 'Escape' || k === 'ContextMenu' || k === 'PrintScreen' || k === 'BrowserBack' || k === 'BrowserForward' || k === 'F3' || k === 'F6') type = (k === 'PrintScreen') ? 'print_attempt' : 'blocked_key';
      else if (e.altKey && (k === 'ArrowLeft' || k === 'ArrowRight')) type = 'back_navigation';
      else if (k === 'Backspace' && !editable) type = 'back_navigation';
      else if (e.metaKey && e.shiftKey && kl === 's') type = 'print_attempt';

      if (type) {
        e.preventDefault();
        e.stopPropagation();
        if (k === 'PrintScreen') { try { navigator.clipboard.writeText(''); } catch (err) { /* ignore */ } }
        if (k !== 'Escape') info(type, (ctrl ? 'Ctrl+' : '') + (e.shiftKey ? 'Shift+' : '') + k);
      }
    }, true);
    document.addEventListener('keyup', (e) => {
      if (active && e.key === 'PrintScreen') { try { navigator.clipboard.writeText(''); } catch (err) { /* ignore */ } info('print_attempt', 'PrintScreen'); }
    }, true);
  }

  /* ------------------------------------------------------------------ finish */
  function stopAll() { timers.forEach(clearInterval); timers = []; clearTimeout(flushTimer); }

  function handleFinished(j) {
    if (finished) return;
    finished = true;
    active = false;
    submitting = false;
    stopAll();
    clearPending();
    hideOverlay();
    exitFs();
    document.body.classList.remove('locked');
    $('modal').hidden = true;
    $('stage-exam').hidden = true;
    $('stage-intro').hidden = true;
    $('stage-done').hidden = false;

    const titles = { submitted: 'Exam submitted', auto_submitted: "Time's up: exam submitted", terminated: 'Exam ended', admin_submitted: 'Exam submitted' };
    $('doneTitle').textContent = titles[j.status] || 'Exam ended';
    $('doneMsg').textContent = j.message || '';
    const rb = $('doneResult');
    rb.textContent = '';
    const r = j.result;
    if (r && r.pending) {
      rb.appendChild(el('p', 'muted', 'Your result will be published after the evaluator reviews your answers.'));
    } else if (r) {
      rb.appendChild(el('div', 'bigscore', r.score + ' / ' + r.max));
      rb.appendChild(el('p', '', 'Correct: ' + r.correct + '  ·  Wrong: ' + r.wrong + '  ·  Not attempted: ' + r.unattempted));
      if (r.pass !== null && r.pass !== undefined) rb.appendChild(el('p', r.pass ? 'ok-t' : 'bad-t', r.pass ? 'Result: PASS' : 'Result: FAIL'));
    } else {
      rb.appendChild(el('p', 'muted', 'Your responses have been recorded. You will be informed of the result by the organiser.'));
    }
  }

  function fatal(msg) {
    active = false;
    stopAll();
    exitFs();
    document.body.classList.remove('locked');
    $('stage-exam').hidden = true;
    $('modal').hidden = true;
    showOverlay('Session ended', (msg || 'Your session has ended.') + ' Please log in again; your timer is still running on the server.', 'Log in again', () => { location.href = CFG.dashboard; });
  }
})();
