/* ======================================================================
   Career Buddy College+ — Application portal logic (application.php)

   All data lives on the server (MySQL) behind api/app.php:
   accounts (WhatsApp OTP), every application step, the CBCAT test
   (questions, answers, score, proctoring violations + snapshots).
   The answer key and scores never reach the browser.
   ====================================================================== */
(() => {
  'use strict';

  /* ------------------------------------------------------------ CONFIG (filled from the server at start-up) */
  let DEMO = false;               // demo-only controls — true only on the developer's computer
  let PAYMENT_MODE = 'manual';
  let PAYMENT_TEST = false;
  let APP_FEE = 2500;             // ₹ — application fee
  let REG_FEE = 50000;            // ₹ — registration fee (only after an offer of admission)
  let CBCAT_EXEMPT_PCT = 75;      // Class 12 % at/above which CBCAT is waived
  let CBCAT_MINUTES = 20;
  let CBCAT_TOTAL = 20;
  let MAX_WARNINGS = 2;           // proctoring: 2 warnings, the 3rd violation disqualifies
  let VIDEO_MAX_MB = 100;
  const VIDEO_MAX_SEC = 120;
  let CBCAT_QUESTIONS = [];       // this student's own paper, sent only while their test is running (no answers)
  let CBCAT_SECTIONS_META = [];   // [{key, name, from, count}] — section headings for the paper

  const PROGRAMS = {
    bsc: 'BSc in Nursing (Global Track)',
    gnm: 'General Nursing & Midwifery — GNM',
    bpt: 'Bachelor in Physiotherapy (Global Track)',
  };

  const STEPS = [
    { id: 'details',   title: 'Student Details',  sub: 'Personal & academic info' },
    { id: 'fee',       title: 'Application Fee',  sub: 'One-time fee' },
    { id: 'profiling', title: 'Profiling Form',   sub: 'Tell us about yourself' },
    { id: 'video',     title: 'Video Essay',      sub: 'Up to 2 minutes' },
    { id: 'cbcat',     title: 'CBCAT (Test)',     sub: 'Online aptitude test' },
    { id: 'interview', title: 'Interview',        sub: '1:1 online interview' },
    { id: 'result',    title: 'Admission Result', sub: 'Final decision' },
    { id: 'registration', title: 'Registration Fee', sub: 'Confirm your seat' },
  ];

  const applyConfig = (c) => {
    if (!c) return;
    DEMO = !!c.demo;
    PAYMENT_MODE = c.paymentMode || 'manual';
    PAYMENT_TEST = !!c.paymentTest;
    APP_FEE = c.fee ?? APP_FEE;
    REG_FEE = c.regFee ?? REG_FEE;
    CBCAT_EXEMPT_PCT = c.exemptPct ?? CBCAT_EXEMPT_PCT;
    CBCAT_MINUTES = c.cbcatMinutes ?? CBCAT_MINUTES;
    CBCAT_TOTAL = c.cbcatTotal ?? CBCAT_TOTAL;
    MAX_WARNINGS = c.maxWarnings ?? MAX_WARNINGS;
    VIDEO_MAX_MB = c.videoMaxMb ?? VIDEO_MAX_MB;
    STEPS[1].sub = '₹' + Number(APP_FEE).toLocaleString('en-IN') + ' one-time';
    STEPS[7].sub = '₹' + Number(REG_FEE).toLocaleString('en-IN') + ' to confirm seat';
  };

  /* ------------------------------------------------------------ HELPERS */
  const $ = (s, r = document) => r.querySelector(s);
  const $$ = (s, r = document) => Array.from(r.querySelectorAll(s));
  const esc = (v) => String(v ?? '').replace(/[&<>"']/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
  const rupee = (n) => '₹' + Number(n).toLocaleString('en-IN');
  const fmtDate = (iso, opts = { day: 'numeric', month: 'short', year: 'numeric' }) => new Date(iso).toLocaleDateString('en-IN', opts);
  const fmtDateTime = (iso) => new Date(iso).toLocaleString('en-IN', { weekday: 'short', day: 'numeric', month: 'short', hour: 'numeric', minute: '2-digit' });
  const formData = (form) => {
    const out = {};
    new FormData(form).forEach((v, k) => {
      if (k in out) out[k] = [].concat(out[k], v); else out[k] = v;
    });
    $$('input[type=checkbox][name]', form).forEach((cb) => { if (cb.dataset.multi && !(cb.name in out)) out[cb.name] = []; });
    $$('input[type=checkbox][data-multi]', form).forEach((cb) => { if (typeof out[cb.name] === 'string') out[cb.name] = [out[cb.name]]; });
    return out;
  };
  const fillForm = (form, data) => {
    if (!data) return;
    Object.entries(data).forEach(([k, v]) => {
      $$(`[name="${k}"]`, form).forEach((el) => {
        if (el.type === 'checkbox' || el.type === 'radio') el.checked = [].concat(v).includes(el.value);
        else if (el.type !== 'file') el.value = v ?? '';
      });
    });
  };
  const ICON = {
    check: '<svg viewBox="0 0 24 24"><path d="M5 12.5l4.5 4.5L19 7.5" fill="none" stroke="currentColor" stroke-width="2.8" stroke-linecap="round" stroke-linejoin="round"/></svg>',
    lock: '<svg viewBox="0 0 24 24"><rect x="5" y="11" width="14" height="9" rx="2" fill="none" stroke="currentColor" stroke-width="2"/><path d="M8 11V8a4 4 0 0 1 8 0v3" fill="none" stroke="currentColor" stroke-width="2"/></svg>',
    info: '<svg viewBox="0 0 24 24"><circle cx="12" cy="12" r="9" fill="none" stroke="currentColor" stroke-width="2"/><path d="M12 11v6M12 7.5v.5" stroke="currentColor" stroke-width="2.2" stroke-linecap="round"/></svg>',
    clock: '<svg viewBox="0 0 24 24"><circle cx="12" cy="12" r="9" fill="none" stroke="#8a6d00" stroke-width="2"/><path d="M12 7v5l3 2" fill="none" stroke="#8a6d00" stroke-width="2" stroke-linecap="round"/></svg>',
    star: '<svg viewBox="0 0 24 24"><path d="M12 3l2.7 5.6 6.1.9-4.4 4.3 1 6.1L12 17l-5.4 2.9 1-6.1-4.4-4.3 6.1-.9z" fill="#07111f"/></svg>',
  };

  let toastTimer;
  const toast = (msg) => {
    const t = $('#apToast');
    t.textContent = msg;
    t.classList.add('is-show');
    clearTimeout(toastTimer);
    toastTimer = setTimeout(() => t.classList.remove('is-show'), 3200);
  };

  /* ------------------------------------------------------------ SERVER API (api/app.php) */
  class ApiError extends Error {
    constructor(msg, status, data) { super(msg); this.status = status; this.data = data || {}; }
  }

  const call = async (action, body, opts = {}) => {
    const isForm = body instanceof FormData;
    let res;
    try {
      res = await fetch('api/app.php?action=' + encodeURIComponent(action), {
        method: body === undefined ? 'GET' : 'POST',
        credentials: 'same-origin',
        headers: { 'X-CBC-Request': '1', ...(body !== undefined && !isForm ? { 'Content-Type': 'application/json' } : {}) },
        body: body === undefined ? undefined : (isForm ? body : JSON.stringify(body)),
        keepalive: !!opts.keepalive,
      });
    } catch {
      throw new ApiError('You seem to be offline. Please check your internet connection and try again.', 0);
    }
    let j = null;
    try { j = await res.json(); } catch { /* not JSON */ }
    if (!j) throw new ApiError(res.status === 413 ? 'The file is too large.' : 'The server is not responding properly. Please try again in a moment.', res.status);
    if (res.status === 401 && action !== 'me') {
      toast('Your session has ended. Please log in again.');
      setTimeout(() => location.reload(), 1200);
    }
    if (!j.ok) throw new ApiError(j.error || 'Something went wrong. Please try again.', res.status, j);
    if (j.config) applyConfig(j.config);
    return j;
  };

  /**
   * Run an action that changes the application. Updates `user` from the server reply.
   * On failure shows the message (in the form if given, else as a toast) and returns null.
   */
  const act = async (action, body, msg, form) => {
    try {
      const j = await call(action, body);
      if (j.user) user = j.user;
      if (msg) toast(msg);
      return j;
    } catch (e) {
      if (form && $('[data-error]', form)) setError(form, e.message); else toast(e.message);
      return null;
    }
  };

  let statesPromise = null;
  const loadStates = () => {
    statesPromise = statesPromise || fetch('assets/data/states-and-districts.json')
      .then((r) => { if (!r.ok) throw new Error('states ' + r.status); return r.json(); })
      .then((j) => j.states || [])
      .catch((e) => { statesPromise = null; throw e; });
    return statesPromise;
  };

  /* ------------------------------------------------------------ STATE */
  let user = null;      // { profile, data }
  let view = null;      // current step id shown

  const isDone = (id, d = user.data) => {
    switch (id) {
      case 'details':   return !!d.details?.submitted;
      case 'fee':       return !!d.fee?.paid;
      case 'profiling': return !!d.profiling?.submitted;
      case 'video':     return !!d.video?.submitted;
      case 'cbcat':     return ['completed', 'exempt'].includes(d.cbcat?.status);
      case 'interview': return d.interview?.status === 'completed';
      case 'result':    return !!d.result?.decision;
      case 'registration': return !!d.registration?.paid;
      default:          return false;
    }
  };
  // the registration fee step exists only after an offer; any other decision ends the journey at the result
  const offerAccepted = (d = user.data) => d.result?.decision === 'accepted';
  const journeyClosed = (d = user.data) => !!d.result?.decision && !offerAccepted(d);
  const offerValidTill = (d = user.data) => new Date(new Date(d.result?.at || Date.now()).getTime() + 7 * 864e5).toISOString();
  const visibleSteps = () => (offerAccepted() ? STEPS : STEPS.filter((s) => s.id !== 'registration'));
  const firstOpenIndex = () => {
    if (journeyClosed()) return STEPS.findIndex((s) => s.id === 'result');
    const i = STEPS.findIndex((s) => !isDone(s.id));
    return i === -1 ? STEPS.length - 1 : i;
  };
  const isUnlocked = (id) => STEPS.findIndex((s) => s.id === id) <= firstOpenIndex();
  const stepStatus = (id) => {
    const d = user.data;
    if ((id === 'fee' && d.fee?.paid) || (id === 'registration' && d.registration?.paid)) return 'Paid';
    if (id === 'cbcat' && d.cbcat?.status === 'exempt') return 'Exempted';
    if (id === 'cbcat' && d.cbcat?.status === 'disqualified') return 'Disqualified';
    if (id === 'result' && d.result?.decision) return { accepted: 'Offer received', waitlist: 'Waitlisted', rejected: 'Decision out' }[d.result.decision];
    if (isDone(id)) return 'Completed';
    if (!isUnlocked(id)) return 'Locked';
    if (id === 'interview' && d.interview?.status === 'scheduled') return 'Scheduled';
    if (id === 'result') return 'Under review';
    if (id === 'registration') return 'Payment due';
    return 'In progress';
  };

  const goNext = () => {
    view = STEPS[firstOpenIndex()].id;
    renderApp();
  };

  /* ============================================================ AUTH
     Sign up: details + password → WhatsApp OTP → account created
     Log in:  mobile + password
     Forgot:  mobile → WhatsApp OTP + new password → logged in            */
  let pending = null; // { mode: 'signup'|'reset', phone, profile? }
  let resendTimer;
  const AUTH_FORMS = ['apSignup', 'apLogin', 'apForgot', 'apOtp'];

  const showAuthForm = (which) => {
    AUTH_FORMS.forEach((id) => { $('#' + id).hidden = id !== which; });
    $$('.ap-tab').forEach((t) => t.classList.toggle('is-active', (which === 'apSignup' && t.dataset.tab === 'signup') || (['apLogin', 'apForgot'].includes(which) && t.dataset.tab === 'login')));
    $('.ap-tabs').hidden = which === 'apOtp' || which === 'apForgot';
    const first = $('#' + which + ' input:not([type=hidden]):not(.ap-hp)');
    if (first) setTimeout(() => first.focus(), 30);
  };

  const setError = (form, msg) => { const el = $('[data-error]', form); if (el) el.textContent = msg || ''; };
  const validPhone = (p) => /^[6-9]\d{9}$/.test(p);
  const validEmail = (e) => /^[^\s@]+@[^\s@]+\.[^\s@]{2,}$/.test(e);
  const passwordProblem = (p) => {
    if (p.length < 8) return 'Password must be at least 8 characters.';
    if (p.length > 72) return 'Password is too long (max 72 characters).';
    if (!/[A-Za-z]/.test(p) || !/\d/.test(p)) return 'Password must contain at least one letter and one number.';
    return '';
  };
  const busyBtn = (form, on, label) => {
    const b = $('button[type=submit]', form);
    if (!b) return;
    if (on) { b.dataset.label = b.textContent; b.textContent = label || 'Please wait…'; b.disabled = true; }
    else { b.textContent = b.dataset.label || b.textContent; b.disabled = false; }
  };

  const startResendTimer = (secs) => {
    let left = secs;
    const btn = $('#apResend');
    btn.disabled = true;
    clearInterval(resendTimer);
    $('#apResendTimer').textContent = `in ${left}s`;
    resendTimer = setInterval(() => {
      left -= 1;
      $('#apResendTimer').textContent = left > 0 ? `in ${left}s` : '';
      if (left <= 0) { clearInterval(resendTimer); btn.disabled = false; }
    }, 1000);
  };

  /** ask the server to send a WhatsApp code; on success show the code screen */
  const requestOtp = async (showScreen) => {
    const j = await call('otp_send', { mode: pending.mode, phone: pending.phone, ...(pending.profile || {}) });
    const reset = pending.mode === 'reset';
    $('#apOtpTitle').textContent = reset ? 'Set a new password' : 'Verify your mobile number';
    $('#apOtpSubmit').textContent = reset ? 'Save new password & log in' : 'Verify & create account';
    $('#apOtpNewPw').hidden = !reset;
    $('#apOtpPhone').textContent = '+91 ' + pending.phone.replace(/(\d{5})(\d{5})/, '$1 $2');
    $('#apOtpVia').textContent = j.channel === 'whatsapp' ? 'on WhatsApp' : '';
    $('#apOtpDemo').textContent = j.demoOtp ? `Developer mode (WhatsApp not set up) — your code is ${j.demoOtp}` : '';
    if (showScreen) {
      $$('#apOtpBoxes input').forEach((i) => { i.value = ''; });
      $('#apOtp').newPassword.value = '';
      $('#apOtp').newPassword2.value = '';
      setError($('#apOtp'), '');
      showAuthForm('apOtp');
    }
    startResendTimer(j.resendIn || 30);
  };

  const initAuth = () => {
    $('#apAuthSteps').innerHTML = STEPS.filter((s) => s.id !== 'registration').map((s, i) => `<li><b>${i + 1}</b>${esc(s.title)}</li>`).join('');

    document.addEventListener('click', (e) => {
      if ($('#apAuth').hidden) return;
      const t = e.target.closest('[data-tab]');
      if (t) showAuthForm(t.dataset.tab === 'login' ? 'apLogin' : 'apSignup');
      const eye = e.target.closest('.ap-pw-eye');
      if (eye) {
        const inp = eye.previousElementSibling;
        const show = inp.type === 'password';
        inp.type = show ? 'text' : 'password';
        eye.textContent = show ? 'Hide' : 'Show';
        eye.setAttribute('aria-label', show ? 'Hide password' : 'Show password');
      }
      if (e.target.closest('[data-forgot]')) {
        const ph = $('#apLogin').phone.value.trim();
        if (validPhone(ph)) $('#apForgot').phone.value = ph;
        setError($('#apForgot'), '');
        showAuthForm('apForgot');
      }
    });

    $$('input[type=tel]').forEach((i) => i.addEventListener('input', () => { i.value = i.value.replace(/\D/g, '').slice(0, 10); }));

    // ---- sign up
    $('#apSignup').addEventListener('submit', async (e) => {
      e.preventDefault();
      const f = e.currentTarget;
      const v = formData(f);
      v.name = (v.name || '').trim();
      v.email = (v.email || '').trim().toLowerCase();
      if (v.name.length < 2) return setError(f, 'Please enter your full name.');
      if (!validEmail(v.email)) return setError(f, 'Please enter a valid email address.');
      if (!validPhone(v.phone)) return setError(f, 'Please enter a valid 10-digit Indian mobile number.');
      if (!v.program) return setError(f, 'Please choose a programme.');
      const pw = passwordProblem(v.password || '');
      if (pw) return setError(f, pw);
      if (v.password !== v.password2) return setError(f, 'The two passwords do not match.');
      if (!v.consent) return setError(f, 'Please accept the contact consent to continue.');
      setError(f, '');
      pending = { mode: 'signup', phone: v.phone, profile: { name: v.name, email: v.email, program: v.program, password: v.password, consent: true, website: v.website || '' } };
      busyBtn(f, true, 'Sending code on WhatsApp…');
      try { await requestOtp(true); } catch (err) {
        setError(f, err.message);
        if (err.data?.code === 'exists') $('#apLogin').phone.value = v.phone;
      } finally { busyBtn(f, false); }
    });

    // ---- log in with password
    $('#apLogin').addEventListener('submit', async (e) => {
      e.preventDefault();
      const f = e.currentTarget;
      const phone = f.phone.value.trim();
      if (!validPhone(phone)) return setError(f, 'Please enter a valid 10-digit mobile number.');
      if (!f.password.value) return setError(f, 'Please enter your password.');
      setError(f, '');
      busyBtn(f, true, 'Logging in…');
      try {
        const j = await call('login', { phone, password: f.password.value });
        f.password.value = '';
        user = j.user;
        startApp();
        toast('Welcome back!');
      } catch (err) {
        setError(f, err.message);
        f.password.select();
      } finally { busyBtn(f, false); }
    });

    // ---- forgot password
    $('#apForgot').addEventListener('submit', async (e) => {
      e.preventDefault();
      const f = e.currentTarget;
      const phone = f.phone.value.trim();
      if (!validPhone(phone)) return setError(f, 'Please enter a valid 10-digit mobile number.');
      setError(f, '');
      pending = { mode: 'reset', phone };
      busyBtn(f, true, 'Sending code on WhatsApp…');
      try { await requestOtp(true); } catch (err) { setError(f, err.message); } finally { busyBtn(f, false); }
    });

    // ---- 6-digit code boxes
    const boxes = $$('#apOtpBoxes input');
    const otpForm = $('#apOtp');
    boxes.forEach((b, i) => {
      b.addEventListener('input', () => {
        b.value = b.value.replace(/\D/g, '').slice(-1);
        if (b.value && boxes[i + 1]) boxes[i + 1].focus();
        if (boxes.every((x) => x.value)) {
          if (pending?.mode === 'signup') otpForm.requestSubmit();
          else otpForm.newPassword.focus();
        }
      });
      b.addEventListener('keydown', (e) => {
        if (e.key === 'Backspace' && !b.value && boxes[i - 1]) boxes[i - 1].focus();
      });
      b.addEventListener('paste', (e) => {
        const digits = (e.clipboardData.getData('text') || '').replace(/\D/g, '').slice(0, 6);
        if (!digits) return;
        e.preventDefault();
        boxes.forEach((x, j) => { x.value = digits[j] || ''; });
        (boxes[digits.length] || boxes[5]).focus();
        if (digits.length === 6) {
          if (pending?.mode === 'signup') otpForm.requestSubmit(); else otpForm.newPassword.focus();
        }
      });
    });

    let verifying = false;
    otpForm.addEventListener('submit', async (e) => {
      e.preventDefault();
      if (verifying || !pending) return;
      const f = e.currentTarget;
      const code = boxes.map((b) => b.value).join('');
      if (code.length !== 6) return setError(f, 'Enter all 6 digits of the code.');
      const body = { mode: pending.mode, phone: pending.phone, code };
      if (pending.mode === 'reset') {
        const pw = passwordProblem(f.newPassword.value);
        if (pw) return setError(f, pw);
        if (f.newPassword.value !== f.newPassword2.value) return setError(f, 'The two passwords do not match.');
        body.password = f.newPassword.value;
      }
      verifying = true;
      busyBtn(f, true, 'Verifying…');
      try {
        const j = await call('otp_verify', body);
        clearInterval(resendTimer);
        const wasReset = pending.mode === 'reset';
        pending = null;
        f.newPassword.value = '';
        f.newPassword2.value = '';
        $('#apSignup').password.value = '';
        $('#apSignup').password2.value = '';
        user = j.user;
        startApp();
        toast(wasReset ? 'Password changed — you are logged in.' : 'Welcome! Your mobile number is verified and your application is saved automatically.');
      } catch (err) {
        if (!/password/i.test(err.message)) { boxes.forEach((b) => { b.value = ''; }); boxes[0].focus(); }
        setError(f, err.message);
      } finally {
        verifying = false;
        busyBtn(f, false);
      }
    });

    $('#apOtpBack').addEventListener('click', () => showAuthForm(pending?.mode === 'reset' ? 'apForgot' : 'apSignup'));
    $('#apResend').addEventListener('click', async () => {
      if (!pending) return;
      try { await requestOtp(false); setError(otpForm, ''); toast('A new code has been sent.'); } catch (err) { setError(otpForm, err.message); }
    });

    $('#apLogout').addEventListener('click', async () => {
      try { await call('logout', {}); } catch { /* ignore */ }
      location.reload();
    });
  };

  /* ============================================================ APP SHELL */
  const renderSidebar = () => {
    const list = visibleSteps();
    const done = list.filter((s) => isDone(s.id)).length;
    $('#apSideProgram').textContent = PROGRAMS[user.data.details?.program || user.profile.program] || '';
    $('#apProgressBar').style.width = Math.round((done / list.length) * 100) + '%';
    $('#apProgressLabel').textContent = `${done} of ${list.length} steps completed`;
    const open = firstOpenIndex();
    $('#apSteps').innerHTML = list.map((s, i) => {
      const doneCls = isDone(s.id) ? 'is-done' : '';
      const locked = !isUnlocked(s.id);
      const cls = [doneCls, locked ? 'is-locked' : '', i === open && !isDone(s.id) ? 'is-current' : '', view === s.id ? 'is-active' : ''].join(' ');
      const dot = isDone(s.id) ? ICON.check : locked ? ICON.lock : i + 1;
      return `<li class="ap-step ${cls}">
        <button type="button" data-step="${s.id}" ${locked ? 'disabled aria-disabled="true"' : ''} ${view === s.id ? 'aria-current="step"' : ''}>
          <span class="ap-step-dot">${dot}</span>
          <span class="ap-step-txt"><b>${esc(s.title)}</b><small>${esc(stepStatus(s.id))}</small></span>
        </button></li>`;
    }).join('');
  };

  const head = (id, intro) => {
    const i = STEPS.findIndex((s) => s.id === id);
    return `<div class="ap-head"><p class="ap-eyebrow">Step ${i + 1} of ${visibleSteps().length}</p><h2>${esc(STEPS[i].title)}</h2>${intro ? `<p>${intro}</p>` : ''}</div>`;
  };
  const demoBar = (inner = '') => DEMO ? `<div class="ap-demo-bar"><b>Demo mode</b> ${inner}<button type="button" class="ap-btn ap-btn--ghost" data-demo-reset>Reset my application</button></div>` : '';

  let cleanup = null; // per-view teardown (camera, timers)

  const renderApp = () => {
    if (cleanup) { cleanup(); cleanup = null; }
    if (!isUnlocked(view)) view = STEPS[firstOpenIndex()].id;
    renderSidebar();
    const panel = $('#apPanel');
    panel.innerHTML = VIEWS[view]();
    panel.style.animation = 'none';
    void panel.offsetWidth;
    panel.style.animation = '';
    BIND[view]?.(panel);
    const r = $('[data-demo-reset]', panel);
    if (r) r.addEventListener('click', async () => {
      if (!confirm('Clear all progress for this application? (Demo only)')) return;
      if (!(await act('demo', { what: 'reset' }, 'Application reset.'))) return;
      testState = null;
      reloadCounted = false;
      cbcatPhase = null;
      view = 'details';
      renderApp();
    });
  };

  /* ============================================================ STEP VIEWS */
  const VIEWS = {};
  const BIND = {};

  /* ---------- 1. Student details ---------- */
  VIEWS.details = () => {
    const d = user.data.details;
    const locked = !!user.data.fee?.paid;
    const sel = (name, opts, ph) => `<select name="${name}" required ${locked ? 'disabled' : ''}><option value="">${ph}</option>${opts.map((o) => `<option>${esc(o)}</option>`).join('')}</select>`;
    const inp = (name, type, extra = '') => `<input name="${name}" type="${type}" required ${locked ? 'disabled' : ''} ${extra} />`;
    return `${head('details', 'Fill in your personal and academic details exactly as they appear on your Class 12 marksheet. You can save a draft and come back later.')}
      ${locked ? `<div class="ap-banner ap-banner--info" style="margin-bottom:18px">${ICON.info}<span>Your details are locked because the application fee has been paid. To change anything, call admissions on +91 74560 00100.</span></div>` : ''}
      <form class="ap-card ap-form" id="fDetails" novalidate>
        <fieldset class="ap-fieldset"><legend>Personal information</legend>
          <div class="ap-grid">
            <label class="ap-field ap-span"><span>Full name</span>${inp('name', 'text', 'autocomplete="name"')}</label>
            <label class="ap-field"><span>Date of birth</span>${inp('dob', 'date', `max="${new Date(Date.now() - 15 * 365.25 * 864e5).toISOString().slice(0, 10)}"`)}</label>
            <label class="ap-field"><span>Gender</span>${sel('gender', ['Female', 'Male', 'Other', 'Prefer not to say'], 'Select')}</label>
            <label class="ap-field"><span>Email</span>${inp('email', 'email', 'autocomplete="email"')}</label>
            <label class="ap-field"><span>Mobile</span><input type="tel" value="+91 ${esc(user.profile.phone)}" disabled /></label>
            <label class="ap-field"><span>State</span><select name="state" required ${locked ? 'disabled' : ''}><option value="">Loading states…</option></select></label>
            <label class="ap-field"><span>District</span><select name="district" required ${locked ? 'disabled' : ''}><option value="">Select state first</option></select></label>
            <label class="ap-field ap-span"><span>City / town</span>${inp('city', 'text', 'autocomplete="address-level2"')}</label>
          </div>
        </fieldset>
        <fieldset class="ap-fieldset"><legend>Parent / guardian</legend>
          <div class="ap-grid">
            <label class="ap-field"><span>Parent / guardian name</span>${inp('parentName', 'text')}</label>
            <label class="ap-field"><span>Relation</span>${sel('parentRelation', ['Father', 'Mother', 'Guardian'], 'Select')}</label>
            <label class="ap-field"><span>Parent mobile</span>${inp('parentPhone', 'tel', 'inputmode="numeric" maxlength="10" pattern="[6-9][0-9]{9}"')}</label>
            <label class="ap-field"><span>Parent email <small>(optional)</small></span><input name="parentEmail" type="email" ${locked ? 'disabled' : ''} /></label>
          </div>
        </fieldset>
        <fieldset class="ap-fieldset"><legend>Academics</legend>
          <div class="ap-grid">
            <label class="ap-field ap-span"><span>School name</span>${inp('school', 'text')}</label>
            <label class="ap-field"><span>Class 12 board</span>${sel('board', ['CBSE', 'CISCE (ICSE/ISC)', 'State Board', 'IB', 'NIOS', 'Other'], 'Select board')}</label>
            <label class="ap-field"><span>Class 12 stream / subjects</span>${sel('stream', ['PCB (Physics, Chemistry, Biology)', 'PCMB', 'PCM', 'Commerce', 'Arts / Humanities', 'Other'], 'Select stream')}</label>
            <label class="ap-field"><span>Year of passing Class 12</span>${sel('year12', ['2025', '2026', '2027 (appearing)'], 'Select year')}</label>
            <label class="ap-field"><span>Class 12 percentage <small>(expected, if appearing)</small></span>${inp('pct12', 'number', 'min="33" max="100" step="0.01"')}</label>
            <label class="ap-field"><span>Class 10 percentage</span>${inp('pct10', 'number', 'min="33" max="100" step="0.01"')}</label>
            <label class="ap-field"><span>Programme applying for</span>
              <select name="program" required ${locked ? 'disabled' : ''}>${Object.entries(PROGRAMS).map(([k, v]) => `<option value="${k}">${esc(v)}</option>`).join('')}</select></label>
          </div>
          <div class="ap-banner ap-banner--warn" id="eligWarn" hidden>${ICON.info}<span></span></div>
        </fieldset>
        ${locked ? '' : `<label class="ap-check"><input type="checkbox" name="declare" value="1" required /> <span>I declare that the information provided is true to the best of my knowledge.</span></label>`}
        <p class="ap-error" data-error></p>
        <div class="ap-actions">
          ${locked ? '' : '<button type="button" class="ap-btn ap-btn--ghost" data-draft>Save draft</button>'}
          <div class="ap-actions-right">
            ${locked ? '<button type="button" class="ap-btn ap-btn--primary" data-next>Continue →</button>' : `<button type="submit" class="ap-btn ap-btn--primary">${d?.submitted ? 'Save changes' : 'Save &amp; continue'} →</button>`}
          </div>
        </div>
      </form>${demoBar()}`;
  };
  BIND.details = (p) => {
    const f = $('#fDetails', p);
    fillForm(f, { name: user.profile.name, email: user.profile.email, program: user.profile.program, ...(user.data.details || {}) });
    $$('input[type=tel]', f).forEach((i) => i.addEventListener('input', () => { i.value = i.value.replace(/\D/g, '').slice(0, 10); }));

    // State → District lists (same list the CRM lead form uses)
    const saved = user.data.details || {};
    const fillDistricts = (states, keep) => {
      const st = states.find((s) => s.state === f.state.value);
      f.district.innerHTML = `<option value="">${st ? 'Select district' : 'Select state first'}</option>` +
        (st ? st.districts.map((d) => `<option>${esc(d)}</option>`).join('') : '');
      if (keep) f.district.value = keep;
    };
    loadStates().then((states) => {
      if (!f.isConnected) return;
      f.state.innerHTML = '<option value="">Select state</option>' + states.map((s) => `<option>${esc(s.state)}</option>`).join('');
      if (saved.state && !states.some((s) => s.state === saved.state)) f.state.insertAdjacentHTML('beforeend', `<option>${esc(saved.state)}</option>`);
      f.state.value = saved.state || '';
      fillDistricts(states, saved.district);
      f.state.addEventListener('change', () => fillDistricts(states));
    }).catch(() => {
      // list failed to load: fall back to typing
      f.state.outerHTML = `<input name="state" type="text" required value="${esc(saved.state || '')}" />`;
      f.district.outerHTML = `<input name="district" type="text" required value="${esc(saved.district || '')}" />`;
    });

    const checkElig = () => {
      const w = $('#eligWarn', f);
      const prog = f.program.value, stream = f.stream.value, pct = parseFloat(f.pct12.value);
      let msg = '';
      if ((prog === 'bsc' || prog === 'bpt') && stream && !stream.startsWith('PCB') && !stream.startsWith('PCMB')) msg = `${PROGRAMS[prog]} requires Class 12 with Physics, Chemistry, Biology & English. GNM is open to all streams.`;
      else if (pct && pct < 50) msg = 'Most programmes require at least 50% in Class 12. Our admissions team will review your eligibility.';
      w.hidden = !msg;
      $('span', w).textContent = msg;
    };
    ['program', 'stream', 'pct12'].forEach((n) => f[n]?.addEventListener('change', checkElig));
    checkElig();

    $('[data-next]', f)?.addEventListener('click', goNext);
    $('[data-draft]', f)?.addEventListener('click', async () => {
      const v = formData(f);
      delete v.declare;
      setError(f, '');
      if (await act('save_details', { fields: v, draft: true }, 'Draft saved', f)) renderSidebar();
    });
    f.addEventListener('submit', async (e) => {
      e.preventDefault();
      if (!f.reportValidity()) return;
      const v = formData(f);
      if (!validPhone(v.parentPhone)) { setError(f, 'Please enter a valid 10-digit parent mobile number.'); return; }
      if (v.parentPhone === user.profile.phone) { setError(f, 'Parent mobile should be different from your own number.'); return; }
      delete v.declare;
      setError(f, '');
      busyBtn(f, true, 'Saving…');
      const ok = await act('save_details', { fields: v, draft: false }, 'Student details saved', f);
      busyBtn(f, false);
      if (ok) goNext(); // the server also sends the full details to the CRM
    });
  };

  /* ---------- 2. Application fee ---------- */
  VIEWS.fee = () => {
    const fee = user.data.fee;
    if (fee?.paid) {
      return `${head('fee', 'Payment received — thank you! Keep this receipt for your records.')}
        <div class="ap-card">
          <span class="ap-status ap-status--done">${ICON.check.replace('<svg', '<svg width="14" height="14"')} Payment successful</span>
          <div style="margin-top:18px">
            ${fee.discount ? `<div class="ap-row"><span>Application fee</span><b>${rupee(fee.list)}</b></div>
            <div class="ap-row ap-row--disc"><span>Referral discount${fee.coupon ? ` (${esc(fee.coupon)})` : ''}</span><b>− ${rupee(fee.discount)}</b></div>` : ''}
            <div class="ap-row"><span>Amount paid</span><b>${rupee(fee.amount)}</b></div>
            <div class="ap-row"><span>Transaction ID</span><b>${esc(fee.txn)}</b></div>
            <div class="ap-row"><span>Date</span><b>${fmtDate(fee.at)}</b></div>
            <div class="ap-row"><span>Method</span><b>${esc(fee.method)}</b></div>
            <div class="ap-row"><span>Applicant</span><b>${esc(user.data.details?.name || user.profile.name)}</b></div>
          </div>
          <div class="ap-actions"><button type="button" class="ap-btn ap-btn--ghost" onclick="window.print()">Print receipt</button>
            <div class="ap-actions-right"><button type="button" class="ap-btn ap-btn--primary" data-next>Continue to profiling →</button></div></div>
        </div>${demoBar()}`;
    }
    const q = user.feeQuote || { list: APP_FEE, discount: 0, due: APP_FEE, code: null, linked: false };
    const due = q.due;
    const hasCode = !!(q.code || q.linked);
    const codeStatus = q.discount
      ? `<div class="ap-code ap-code--ok" data-codebox>
          <div class="ap-code-msg">${ICON.check.replace('<svg', '<svg width="16" height="16"')}<span>Referral code <b>${esc(q.code)}</b> applied — you save <b>${rupee(q.discount)}</b></span></div>
          <div class="ap-code-acts">
            <button type="button" class="ap-link-btn" data-changecode>Use another</button>
            <button type="button" class="ap-link-btn ap-link-btn--danger" data-removecode>Remove</button>
          </div>
        </div>`
      : hasCode
      ? `<div class="ap-code ap-code--muted" data-codebox>
          <div class="ap-code-msg">${ICON.info.replace('<svg', '<svg width="16" height="16"')}<span>${q.code ? `Referral code <b>${esc(q.code)}</b> added — no discount included` : 'A referral code is linked — no discount included'}</span></div>
          <div class="ap-code-acts">
            <button type="button" class="ap-link-btn" data-changecode>Use another</button>
            <button type="button" class="ap-link-btn ap-link-btn--danger" data-removecode>Remove</button>
          </div>
        </div>`
      : '';
    const codeBox = `${codeStatus}<form class="ap-code" data-codeform${hasCode ? ' hidden' : ''} novalidate>
          <label class="ap-field" style="flex:1 1 200px"><span>${hasCode ? 'Enter another referral code' : 'Have a referral code?'}</span>
            <input name="code" maxlength="20" autocomplete="off" placeholder="e.g. PRIYA27" style="text-transform:uppercase" /></label>
          <div class="ap-code-btns">
            <button type="submit" class="ap-btn ap-btn--ghost">Apply</button>
            ${hasCode ? '<button type="button" class="ap-btn ap-btn--ghost" data-cancelcode>Cancel</button>' : ''}
          </div>
        </form>`;
    return `${head('fee', 'A one-time, non-refundable fee to process your application. It covers your CBCAT test, video essay review and personal interview.')}
      <div class="ap-fee">
        <div class="ap-card">
          <h3 style="font-size:1.1rem;margin-bottom:16px">What's included</h3>
          <ul class="ap-list">
            <li>Evaluation of your profile and video essay by the admissions panel</li>
            <li>CBCAT — Career Buddy College Aptitude Test (online, from home)</li>
            <li>1:1 online interview with our faculty panel</li>
            <li>Scholarship consideration based on merit and need</li>
          </ul>
          <div style="margin-top:22px">
            <div class="ap-row"><span>Application fee</span><span>${rupee(q.list)}</span></div>
            ${q.discount ? `<div class="ap-row ap-row--disc"><span>Referral discount (${esc(q.code)})</span><span>− ${rupee(q.discount)}</span></div>` : ''}
            <div class="ap-row"><span>Taxes</span><span>Included</span></div>
            <div class="ap-row"><b>Total payable</b><b>${rupee(due)}</b></div>
          </div>
          ${codeBox}
        </div>
        <div class="ap-card ap-fee-total">
          <p class="ap-muted">Amount to pay</p>
          <p class="ap-amount">${q.discount ? `<s class="ap-amount-was">${rupee(q.list)}</s> ` : ''}${rupee(due)}</p>
          ${PAYMENT_MODE === 'demo' || PAYMENT_MODE === 'razorpay' || PAYMENT_MODE === 'atom' ? `
          <p class="ap-muted">UPI, cards, net banking and wallets accepted. Secure payment${PAYMENT_MODE === 'razorpay' ? ' by Razorpay' : PAYMENT_MODE === 'atom' ? ' by NTT Data Payment Services' : ''}.</p>
          <button type="button" class="ap-btn ap-btn--accent ap-btn--block" data-pay>Pay ${rupee(due)}</button>
          <p class="ap-muted" style="font-size:.8rem">By paying you agree that the application fee is non-refundable.</p>` : `
          <p class="ap-muted">Our admissions team will share the payment details with you on WhatsApp / phone. Once your payment is confirmed, this step unlocks automatically.</p>
          <a class="ap-btn ap-btn--accent ap-btn--block" href="tel:+917456000100">Call admissions: +91 74560 00100</a>
          <button type="button" class="ap-btn ap-btn--ghost ap-btn--block" data-refresh style="color:#fff;background:transparent;border-color:rgba(255,255,255,.3)">I have paid — check status</button>`}
        </div>
      </div>${demoBar(PAYMENT_MODE === 'demo' ? '— no real payment is taken; clicking Pay simulates a successful transaction.' : PAYMENT_TEST ? (PAYMENT_MODE === 'atom' ? '— NTT Data TEST (UAT) server: no real money is taken.' : '— Razorpay TEST mode: use Razorpay test cards / UPI success@razorpay; no real money is taken.') : '')}`;
  };

  // Razorpay's checkout script, loaded only when the student presses Pay
  let rzpScript = null;
  const loadRazorpay = () => {
    rzpScript = rzpScript || new Promise((res, rej) => {
      const s = document.createElement('script');
      s.src = 'https://checkout.razorpay.com/v1/checkout.js';
      s.onload = () => res(window.Razorpay);
      s.onerror = () => { rzpScript = null; rej(new Error('Could not load the payment window. Check your internet connection and try again.')); };
      document.head.appendChild(s);
    });
    return rzpScript;
  };

  /** open Razorpay's popup; resolves true once the server has confirmed the payment */
  const payWithRazorpay = async () => {
    const [Razorpay, j] = await Promise.all([loadRazorpay(), call('pay_order', {})]);
    if (j.user) { user = j.user; return true; } // already paid
    return new Promise((resolve) => {
      const rzp = new Razorpay({
        ...j.checkout,
        handler: async (r) => {
          toast('Confirming your payment…');
          resolve(!!(await act('pay_verify', r, 'Payment successful — thank you!')));
        },
        modal: { ondismiss: () => resolve(false), confirm_close: true },
      });
      rzp.on('payment.failed', (r) => toast(r?.error?.description || 'The payment did not go through. Please try again.'));
      rzp.open();
    });
  };

  // NTT Data (Atom) checkout script: reuse preloaded window.AtomPaynetz or inject once dynamically
  let atomScript = null;
  const loadAtom = (src) => {
    if (window.AtomPaynetz) return Promise.resolve(window.AtomPaynetz);
    atomScript = atomScript || new Promise((res, rej) => {
      const s = document.createElement('script');
      s.src = src;
      s.onload = () => (window.AtomPaynetz ? res(window.AtomPaynetz) : rej(new Error('The payment window did not load. Please try again.')));
      s.onerror = () => { atomScript = null; rej(new Error('Could not load the payment window. Check your internet connection and try again.')); };
      document.head.appendChild(s);
    });
    return atomScript;
  };

  /**
   * Open NTT Data's native checkout overlay (#atom_jiffy_pay iframe inside atomcheckout.js).
   * atomcheckout.js (04.8.26+) communicates with checkout-frame.jsp via window.parent.postMessage
   * ('cancelTransaction', 'sessionTimeout', 'hide', and { action: 'submitForm', merchId, encData }),
   * which requires the Atom-managed iframe on this page rather than a detached window.open popup.
   */
  const openAtomCheckout = (AtomPaynetz, atom) => new Promise((resolve) => {
    document.querySelectorAll('#atom_jiffy_pay, #iFrameAtomLoader, iframe[name="atom_insta_pay"]').forEach((el) => el.remove());
    const prevErr = document.getElementById('aipayErrorModal');
    if (prevErr) prevErr.style.display = 'none';

    let settled = false, errWatch = null;
    const cleanupDom = () => {
      document.getElementById('iFrameAtomLoader')?.remove();
      document.getElementById('atom_jiffy_pay')?.remove();
    };
    const finish = (val, keepErrorModal = false) => {
      if (settled) return;
      settled = true;
      clearInterval(errWatch);
      window.removeEventListener('message', onMsg);
      if (!keepErrorModal) cleanupDom();
      else {
        document.getElementById('iFrameAtomLoader')?.remove();
        document.getElementById('atom_jiffy_pay')?.remove();
      }
      resolve(val);
    };

    const onMsg = (e) => {
      if (e.data === 'cancelTransaction' || e.data === 'sessionTimeout' || e.data === 'badRequest') {
        toast(e.data === 'sessionTimeout' ? 'The payment session timed out. Please try again.'
          : e.data === 'badRequest' ? 'Could not open payment session. Please try again.'
          : 'Payment cancelled. You can try again any time.');
        finish(false);
        return;
      }
      if (e.data && typeof e.data === 'object' && e.data.action === 'submitForm') {
        // atomcheckout.js submits #resform to api/atom-return.php; keep button busy until navigation
        finish(null, true);
        return;
      }
      if (e.origin === location.origin && e.data && e.data.type === 'cbc-atom-return' && typeof e.data.url === 'string') {
        const u = new URL(e.data.url, location.href);
        if (u.origin === location.origin) location.href = u.href;
      }
    };
    window.addEventListener('message', onMsg);

    try {
      new AtomPaynetz(atom.options);
    } catch (e) {
      finish(false);
      toast(e?.message || 'Could not start the payment window. Please try again.');
      return;
    }

    // Watch for Atom's mConfig / validation error modal (#aipayErrorModal) so the Pay button re-enables cleanly
    let sawFrame = false;
    errWatch = setInterval(() => {
      const err = document.getElementById('aipayErrorModal');
      if (err && err.style.display && err.style.display !== 'none') {
        finish(false, true);
        return;
      }
      const frame = document.getElementById('atom_jiffy_pay');
      if (frame) sawFrame = true;
      else if (sawFrame && !document.getElementById('iFrameAtomLoader')) finish('closed');
    }, 500);
  });

  const payWithAtom = async (purpose = 'fee') => {
    const j = await call('pay_atom', purpose === 'registration' ? { for: 'registration' } : {});
    if (j.user) { user = j.user; return true; } // already paid
    const AtomPaynetz = await loadAtom(j.atom.script);
    const r = await openAtomCheckout(AtomPaynetz, j.atom);
    if (r === 'closed') {
      try { const s = await call('me'); if (s.user) user = s.user; } catch (e) { /* ignore */ }
      const paid = purpose === 'registration' ? user?.data?.registration?.paid : user?.data?.fee?.paid;
      if (paid) return true;
    }
    return r === null ? null : false;
  };

  BIND.fee = (p) => {
    $('[data-next]', p)?.addEventListener('click', goNext);
    const btn = $('[data-pay]', p);
    const payLabel = btn?.textContent || '';
    // referral code: the server checks it, links the consultant and returns the new price
    const codeBox = $('[data-codebox]', p);
    const codeForm = $('[data-codeform]', p);
    const cancelBtn = $('[data-cancelcode]', p);
    const showCodeBox = () => {
      if (codeForm) codeForm.hidden = true;
      if (codeBox) codeBox.hidden = false;
    };
    $('[data-changecode]', p)?.addEventListener('click', () => {
      if (codeBox) codeBox.hidden = true;
      if (codeForm) {
        codeForm.hidden = false;
        codeForm.elements.code.value = '';
        codeForm.elements.code.focus();
      }
    });
    cancelBtn?.addEventListener('click', showCodeBox);
    $('[data-removecode]', p)?.addEventListener('click', async (e) => {
      const rmBtn = e.currentTarget;
      const chgBtn = $('[data-changecode]', p);
      rmBtn.disabled = true;
      if (chgBtn) chgBtn.disabled = true;
      const j = await act('remove_code', {});
      if (j) { toast(j.message || 'Referral code removed.'); renderApp(); }
      else { rmBtn.disabled = false; if (chgBtn) chgBtn.disabled = false; }
    });
    codeForm?.addEventListener('submit', async (e) => {
      e.preventDefault();
      const input = codeForm.elements.code;
      const code = input.value.trim().toUpperCase();
      if (!/^[A-Z0-9]{3,20}$/.test(code)) { toast('Please enter a valid referral code.'); input.focus(); return; }
      if (user.feeQuote?.code && code === user.feeQuote.code) {
        toast(`Referral code ${code} is already applied.`);
        showCodeBox();
        return;
      }
      const sub = $('button[type="submit"]', codeForm);
      sub.disabled = true;
      if (cancelBtn) cancelBtn.disabled = true;
      const j = await act('apply_code', { code });
      sub.disabled = false;
      if (cancelBtn) cancelBtn.disabled = false;
      if (j) { toast(j.message || 'Referral code applied.'); renderApp(); }
    });
    btn?.addEventListener('click', async () => {
      btn.disabled = true;
      btn.textContent = PAYMENT_MODE === 'razorpay' || PAYMENT_MODE === 'atom' ? 'Opening secure payment…' : 'Processing payment…';
      let ok;
      if (PAYMENT_MODE === 'atom') {
        try { ok = await payWithAtom(); } catch (e) { toast(e.message); ok = false; }
        if (ok === null) { setTimeout(() => { btn.disabled = false; btn.textContent = payLabel; }, 15000); return; }
      } else if (PAYMENT_MODE === 'razorpay') {
        try { ok = await payWithRazorpay(); } catch (e) { toast(e.message); ok = false; }
      } else ok = await act('pay', {}, 'Payment successful');
      if (!ok) { btn.disabled = false; btn.textContent = payLabel; return; }
      renderApp();
    });
    $('[data-refresh]', p)?.addEventListener('click', async () => {
      const j = await act('me');
      if (!j) return;
      if (user.data.fee?.paid) { toast('Payment confirmed — thank you!'); renderApp(); } else toast('We have not received confirmation yet. Please check again a little later.');
    });
  };

  /* ---------- 3. Profiling form ---------- */
  const chips = (name, list) => `<div class="ap-chips">${list.map((x) => `<label class="ap-chip"><input type="checkbox" name="${name}" value="${esc(x)}" data-multi="1" /><span>${esc(x)}</span></label>`).join('')}</div>`;
  const MIN_CHARS = 100;
  VIEWS.profiling = () => `${head('profiling', 'Help us understand you beyond your marks. There are no right or wrong answers — be honest and specific. Please type your answers yourself — copy &amp; paste is disabled on this step.')}
    <form class="ap-card ap-form" id="fProfile" novalidate>
      <fieldset class="ap-fieldset"><legend>About you</legend>
        <label class="ap-field"><span>Why do you want to build a career in healthcare?</span>
          <textarea name="why" required minlength="${MIN_CHARS}" maxlength="1500" placeholder="A moment, person or experience that inspired you…"></textarea><span class="ap-count" data-count="why"></span></label>
        <label class="ap-field"><span>Tell us about an achievement you are proud of (academic or otherwise)</span>
          <textarea name="achievement" required minlength="${MIN_CHARS}" maxlength="1500"></textarea><span class="ap-count" data-count="achievement"></span></label>
        <div class="ap-field"><span>Activities you've been involved in</span>
          ${chips('activities', ['Sports', 'NSS / NCC / Volunteering', 'Health camps / First aid', 'Music / Dance / Arts', 'Debate / MUN', 'Science olympiads', 'Student leadership', 'Part-time work'])}</div>
      </fieldset>
      <fieldset class="ap-fieldset"><legend>Goals &amp; preferences</legend>
        <div class="ap-field"><span>Which international tracks interest you most?</span>
          ${chips('countries', ['Dubai (UAE)', 'Singapore', 'Japan', 'Germany', 'Australia'])}</div>
        <div class="ap-grid">
          <label class="ap-field"><span>Where do you see yourself after graduation?</span>
            <select name="goal" required><option value="">Select</option><option>Working abroad as a healthcare professional</option><option>Working at a top hospital in India</option><option>Higher studies abroad</option><option>Research / academia</option><option>Healthcare entrepreneurship</option><option>Not sure yet</option></select></label>
          <label class="ap-field"><span>Languages you speak</span><input name="languages" type="text" placeholder="e.g. English, Hindi, Punjabi" required /></label>
          <label class="ap-field"><span>Have you appeared for NEET?</span>
            <select name="neet" required><option value="">Select</option><option>Yes</option><option>No</option><option>Appearing this year</option></select></label>
          <label class="ap-field"><span>NEET score <small>(optional)</small></span><input name="neetScore" type="number" min="0" max="720" /></label>
          <label class="ap-field"><span>Who is helping you decide on college?</span>
            <select name="influence" required><option value="">Select</option><option>Myself</option><option>Parents / family</option><option>Teachers / school counsellor</option><option>Friends / seniors</option><option>Education consultant</option></select></label>
          <label class="ap-field"><span>How did you hear about us?</span>
            <select name="source" required><option value="">Select</option><option>Instagram / YouTube</option><option>Google search</option><option>Friend / family</option><option>School seminar</option><option>Newspaper / hoarding</option><option>Education fair</option><option>Other</option></select></label>
        </div>
      </fieldset>
      <p class="ap-error" data-error></p>
      <div class="ap-actions">
        <button type="button" class="ap-btn ap-btn--ghost" data-draft>Save draft</button>
        <div class="ap-actions-right"><button type="submit" class="ap-btn ap-btn--primary">${user.data.profiling?.submitted ? 'Save changes' : 'Submit &amp; continue'} →</button></div>
      </div>
    </form>${demoBar()}`;
  BIND.profiling = (p) => {
    const f = $('#fProfile', p);
    fillForm(f, user.data.profiling);
    // answers must be typed by the student: no copy, cut, paste, drag-drop or right-click in the text fields
    let lastWarn = 0;
    const noCopy = (e) => {
      if (!e.target.matches('textarea, input[type="text"]')) return;
      if (e.type === 'beforeinput' && !/^insertFrom(Paste|Drop)/.test(e.inputType || '')) return;
      e.preventDefault();
      if (Date.now() - lastWarn > 2500) { lastWarn = Date.now(); toast('Copy & paste is not allowed here — please type your answer.'); }
    };
    ['paste', 'copy', 'cut', 'drop', 'contextmenu', 'beforeinput'].forEach((ev) => f.addEventListener(ev, noCopy));
    f.addEventListener('dragstart', (e) => { if (e.target.matches?.('textarea, input')) e.preventDefault(); });
    $$('[data-count]', f).forEach((c) => {
      const ta = f[c.dataset.count];
      const upd = () => {
        const n = ta.value.trim().length;
        c.textContent = n < MIN_CHARS ? `${n}/${MIN_CHARS} characters minimum` : `${n} characters`;
        c.style.color = n >= MIN_CHARS ? 'var(--green)' : '';
      };
      ta.addEventListener('input', upd);
      upd();
    });
    $('[data-draft]', f).addEventListener('click', async () => {
      setError(f, '');
      await act('save_profiling', { fields: formData(f), draft: true }, 'Draft saved', f);
    });
    f.addEventListener('submit', async (e) => {
      e.preventDefault();
      const v = formData(f);
      if ((v.why || '').trim().length < MIN_CHARS || (v.achievement || '').trim().length < MIN_CHARS) {
        setError(f, `Please write at least ${MIN_CHARS} characters for each written answer.`);
        (((v.why || '').trim().length < MIN_CHARS) ? f.why : f.achievement).focus();
        return;
      }
      if (!f.reportValidity()) return;
      if (!v.countries?.length) { setError(f, 'Pick at least one international track you are interested in.'); return; }
      setError(f, '');
      busyBtn(f, true, 'Saving…');
      const ok = await act('save_profiling', { fields: v, draft: false }, 'Profiling form submitted', f);
      busyBtn(f, false);
      if (ok) goNext();
    });
  };

  /* ---------- 4. Video essay ---------- */
  const VIDEO_PROMPT = 'In under 2 minutes, introduce yourself and tell us why you want to build a career in healthcare. Share one real moment that shaped this decision.';
  VIEWS.video = () => {
    const v = user.data.video;
    if (v?.submitted) {
      return `${head('video', 'Your video essay has been submitted. The admissions panel will review it along with your profile.')}
        <div class="ap-card">
          <span class="ap-status ap-status--done">Submitted on ${fmtDate(v.at)}</span>
          <div class="ap-kv" style="margin-top:18px">
            <div><small>Method</small><b>${v.method === 'record' ? 'Recorded in browser' : 'Uploaded file'}</b></div>
            <div><small>${v.duration ? 'Duration' : 'File'}</small><b>${v.duration ? Math.round(v.duration) + ' sec' : esc(v.fileName)}</b></div>
            <div><small>Size</small><b>${(v.size / 1048576).toFixed(1)} MB</b></div>
          </div>
          <div class="ap-actions"><button type="button" class="ap-btn ap-btn--ghost" data-redo>Replace video</button>
            <div class="ap-actions-right"><button type="button" class="ap-btn ap-btn--primary" data-next>Continue to CBCAT →</button></div></div>
        </div>${demoBar()}`;
    }
    const canRecord = !!(navigator.mediaDevices?.getUserMedia && window.MediaRecorder && window.isSecureContext);
    return `${head('video', 'A short video helps us know the person behind the application. Record it right here or upload one you have made on your phone.')}
      <div class="ap-card">
        <p class="ap-eyebrow" style="margin-bottom:8px">Your prompt</p>
        <p class="ap-prompt">${esc(VIDEO_PROMPT)}</p>
        <ul class="ap-list" style="margin-top:18px">
          <li>Keep it under ${VIDEO_MAX_SEC / 60} minutes — be natural, no script reading</li>
          <li>Sit in a quiet, well-lit place facing the light; keep your face clearly visible</li>
          <li>Speak in English; you only need one take</li>
        </ul>
      </div>
      <div class="ap-video" style="margin-top:18px">
        <div class="ap-card">
          <h3 style="font-size:1.05rem;margin-bottom:12px">Record now</h3>
          <div class="ap-stage" id="vStage">${canRecord ? '<span>Camera preview will appear here</span>' : '<span style="padding:20px">In-browser recording needs a secure (HTTPS) connection and camera access.<br/>Please upload a video instead.</span>'}</div>
          <div class="ap-actions" style="margin-top:14px" id="vRecCtl">
            ${canRecord ? '<button type="button" class="ap-btn ap-btn--primary" data-cam>Turn on camera</button>' : ''}
          </div>
        </div>
        <div class="ap-card">
          <h3 style="font-size:1.05rem;margin-bottom:12px">Or upload a video</h3>
          <label class="ap-drop" id="vDrop">
            <input type="file" accept="video/mp4,video/quicktime,video/webm,video/*" />
            <b>Choose a video file</b>
            <span class="ap-muted">MP4, MOV or WEBM · up to ${VIDEO_MAX_MB} MB · max ${VIDEO_MAX_SEC / 60} min</span>
          </label>
          <div id="vFileInfo" style="margin-top:14px"></div>
        </div>
      </div>
      <div class="ap-upload" id="vUpload" hidden><div class="ap-progress"><span id="vUploadBar"></span></div><p class="ap-muted" id="vUploadTxt"></p></div>
      <p class="ap-error" data-error id="vErr" style="margin-top:12px"></p>
      ${demoBar()}`;
  };
  BIND.video = (p) => {
    $('[data-next]', p)?.addEventListener('click', goNext);
    $('[data-redo]', p)?.addEventListener('click', async () => {
      if (!confirm('Replace your submitted video?')) return;
      if (await act('video_reset', {})) renderApp();
    });
    if (user.data.video?.submitted) return;

    const err = (m) => { $('#vErr', p).textContent = m || ''; };
    const stage = $('#vStage', p), ctl = $('#vRecCtl', p);
    let stream = null, rec = null, chunks = [], blobUrl = null, tick = null, startedAt = 0, uploading = null;

    const stopStream = () => { stream?.getTracks().forEach((t) => t.stop()); stream = null; };
    cleanup = () => { clearInterval(tick); if (rec?.state === 'recording') rec.stop(); stopStream(); if (blobUrl) URL.revokeObjectURL(blobUrl); uploading?.abort(); };

    /* upload to the server with a progress bar (XHR gives upload progress; fetch doesn't) */
    const submit = (meta, fileOrBlob) => new Promise((resolve) => {
      err('');
      const box = $('#vUpload', p), bar = $('#vUploadBar', p), txt = $('#vUploadTxt', p);
      box.hidden = false;
      $$('[data-submit-rec],[data-submit-file],[data-cam]', p).forEach((b) => { b.disabled = true; });
      const fd = new FormData();
      const ext = (fileOrBlob.type || '').includes('mp4') ? 'mp4' : 'webm';
      fd.append('video', fileOrBlob, fileOrBlob.name || `recording.${ext}`);
      fd.append('method', meta.method);
      if (meta.duration) fd.append('duration', String(meta.duration));
      const x = new XMLHttpRequest();
      uploading = x;
      x.open('POST', 'api/app.php?action=video_upload');
      x.setRequestHeader('X-CBC-Request', '1');
      x.upload.onprogress = (e) => {
        if (!e.lengthComputable) return;
        const pct = Math.round((e.loaded / e.total) * 100);
        bar.style.width = pct + '%';
        txt.textContent = `Uploading… ${pct}% (${(e.loaded / 1048576).toFixed(1)} of ${(e.total / 1048576).toFixed(1)} MB)`;
      };
      const done = (msg) => {
        uploading = null;
        box.hidden = true;
        $$('[data-submit-rec],[data-submit-file],[data-cam]', p).forEach((b) => { b.disabled = false; });
        if (msg) err(msg);
        resolve();
      };
      x.onerror = () => done('Upload failed — please check your internet connection and try again.');
      x.onabort = () => done('');
      x.onload = () => {
        let j = null;
        try { j = JSON.parse(x.responseText); } catch { /* not JSON */ }
        if (!j || !j.ok) return done(j?.error || (x.status === 413 ? 'The video is too large.' : 'Upload failed. Please try again.'));
        user = j.user;
        uploading = null;
        cleanup(); cleanup = null;
        toast('Video essay submitted');
        goNext();
        resolve();
      };
      txt.textContent = 'Starting upload…';
      x.send(fd);
    });

    const setCtl = (html) => { ctl.innerHTML = html; };
    const turnOn = async () => {
      err('');
      try {
        stream = await navigator.mediaDevices.getUserMedia({ video: { width: 1280, height: 720 }, audio: true });
      } catch (e) {
        err('We could not access your camera/microphone. Allow access in your browser, or upload a video instead.');
        return;
      }
      stage.innerHTML = '<video autoplay muted playsinline></video>';
      $('video', stage).srcObject = stream;
      setCtl('<button type="button" class="ap-btn ap-btn--primary" data-rec>● Start recording</button><button type="button" class="ap-btn ap-btn--ghost" data-off>Turn off</button>');
    };
    const startRec = () => {
      chunks = [];
      const type = ['video/webm;codecs=vp9,opus', 'video/webm', 'video/mp4'].find((t) => MediaRecorder.isTypeSupported(t)) || '';
      rec = new MediaRecorder(stream, type ? { mimeType: type } : undefined);
      rec.ondataavailable = (e) => e.data.size && chunks.push(e.data);
      rec.onstop = () => {
        clearInterval(tick);
        const dur = (Date.now() - startedAt) / 1000;
        const blob = new Blob(chunks, { type: rec.mimeType || 'video/webm' });
        stopStream();
        blobUrl = URL.createObjectURL(blob);
        stage.innerHTML = `<video controls playsinline src="${blobUrl}"></video>`;
        if (dur < 15) {
          err('That was very short. Please record at least 15 seconds.');
          setCtl('<button type="button" class="ap-btn ap-btn--primary" data-cam>Record again</button>');
          return;
        }
        setCtl('<button type="button" class="ap-btn ap-btn--ghost" data-cam>Re-record</button><div class="ap-actions-right"><button type="button" class="ap-btn ap-btn--primary" data-submit-rec>Submit video →</button></div>');
        $('[data-submit-rec]', ctl).addEventListener('click', () => submit({ method: 'record', duration: dur }, blob));
      };
      rec.start(1000);
      startedAt = Date.now();
      stage.insertAdjacentHTML('beforeend', '<span class="ap-rec" id="vRecBadge">0:00</span>');
      tick = setInterval(() => {
        const s = Math.floor((Date.now() - startedAt) / 1000);
        const b = $('#vRecBadge', stage);
        if (b) b.textContent = `${Math.floor(s / 60)}:${String(s % 60).padStart(2, '0')} / 2:00`;
        if (s >= VIDEO_MAX_SEC) rec.stop();
      }, 250);
      setCtl('<button type="button" class="ap-btn ap-btn--primary" data-stop>■ Stop recording</button>');
    };

    ctl.addEventListener('click', (e) => {
      const b = e.target.closest('button');
      if (!b) return;
      if (b.hasAttribute('data-cam')) { if (blobUrl) { URL.revokeObjectURL(blobUrl); blobUrl = null; } turnOn(); }
      if (b.hasAttribute('data-rec')) startRec();
      if (b.hasAttribute('data-stop')) rec.stop();
      if (b.hasAttribute('data-off')) { stopStream(); stage.innerHTML = '<span>Camera preview will appear here</span>'; setCtl('<button type="button" class="ap-btn ap-btn--primary" data-cam>Turn on camera</button>'); }
    });

    const drop = $('#vDrop', p), input = $('input', drop), info = $('#vFileInfo', p);
    const handleFile = (file) => {
      err('');
      if (!file) return;
      if (!file.type.startsWith('video/')) return err('Please choose a video file (MP4, MOV or WEBM).');
      if (file.size > VIDEO_MAX_MB * 1048576) return err(`That file is ${(file.size / 1048576).toFixed(0)} MB. The limit is ${VIDEO_MAX_MB} MB.`);
      const url = URL.createObjectURL(file);
      const probe = document.createElement('video');
      probe.preload = 'metadata';
      probe.onloadedmetadata = () => {
        const dur = probe.duration;
        URL.revokeObjectURL(url);
        if (isFinite(dur) && dur > VIDEO_MAX_SEC + 5) return err(`Your video is ${Math.round(dur)} seconds. Please keep it under ${VIDEO_MAX_SEC} seconds.`);
        info.innerHTML = `<div class="ap-row"><span>${esc(file.name)}</span><b>${(file.size / 1048576).toFixed(1)} MB${isFinite(dur) ? ' · ' + Math.round(dur) + 's' : ''}</b></div>
          <div class="ap-actions"><div class="ap-actions-right"><button type="button" class="ap-btn ap-btn--primary" data-submit-file>Submit video →</button></div></div>`;
        $('[data-submit-file]', info).addEventListener('click', () => submit({ method: 'upload', duration: isFinite(dur) ? dur : null }, file));
      };
      probe.onerror = () => { URL.revokeObjectURL(url); err('We could not read that video. Try an MP4 file.'); };
      probe.src = url;
    };
    input.addEventListener('change', () => handleFile(input.files[0]));
    ['dragenter', 'dragover'].forEach((ev) => drop.addEventListener(ev, (e) => { e.preventDefault(); drop.classList.add('is-over'); }));
    ['dragleave', 'drop'].forEach((ev) => drop.addEventListener(ev, (e) => { e.preventDefault(); drop.classList.remove('is-over'); }));
    drop.addEventListener('drop', (e) => handleFile(e.dataTransfer.files[0]));
  };

  /* ---------- 5. CBCAT (AI-proctored) ---------- */
  let testState = null;   // live session { idx, answers, endsAt, violations[] } — mirrors user.data.cbcat.session
  let proctor = null;     // CBCProctor instance while the camera is on
  let calib = null;       // result of the last system check
  let cbcatPhase = null;  // 'check' while the system-check screen is showing
  let warnOpen = false;
  let reloadCounted = false;
  let finishing = false;

  const testing = () => !!(proctor && proctor.running && testState);
  const mmss = (ms) => { const s = Math.max(0, Math.floor(ms / 1000)); return `${String(Math.floor(s / 60)).padStart(2, '0')}:${String(s % 60).padStart(2, '0')}`; };
  const enterFullscreen = () => (document.fullscreenEnabled && !document.fullscreenElement ? document.documentElement.requestFullscreen().catch(() => {}) : Promise.resolve());
  const exitFullscreen = () => { if (document.fullscreenElement) document.exitFullscreen().catch(() => {}); };

  /** take the live test state (timer, answers, violations, questions) from the server's reply */
  const syncTest = () => {
    const c = user?.data?.cbcat;
    testState = c?.status === 'in_test' && c.session ? c.session : null;
    if (testState) {
      testState.answers = Object.assign({}, testState.answers || {}); // server may send [] for "no answers"
      if (!Array.isArray(testState.violations)) testState.violations = [];
      testState.idx = Math.min(testState.idx || 0, Math.max(0, (c.questions || CBCAT_QUESTIONS).length - 1));
    }
    if (c?.questions) CBCAT_QUESTIONS = c.questions;
    if (c?.sections) CBCAT_SECTIONS_META = c.sections;
  };

  /** call the server, retrying a few times if the connection drops (answers/violations must not be lost) */
  const callRetry = async (action, body, tries = 4) => {
    for (let i = 0; ; i++) {
      try { return await call(action, body); } catch (e) {
        if (e.status !== 0 && e.status < 500) throw e; // a real "no" from the server — don't retry
        if (i >= tries - 1) throw e;
        await new Promise((r) => setTimeout(r, 1500 * (i + 1)));
      }
    }
  };

  const stopProctor = () => {
    proctor?.stop();
    proctor = null;
    calib = null;
    $('#apProctor')?.remove();
    $('#apWarn')?.remove();
    warnOpen = false;
    document.body.classList.remove('ap-testing');
    exitFullscreen();
  };

  /* live camera tile shown in the corner during the test */
  const updateWarns = () => {
    const el = $('#pcWarns');
    if (!el) return;
    const n = testState?.violations.length || 0;
    el.innerHTML = `Warnings <b>${Math.min(n, MAX_WARNINGS)}/${MAX_WARNINGS}</b>`;
    el.classList.toggle('is-hot', n > 0);
  };
  const mountWidget = () => {
    let w = $('#apProctor');
    if (!w) {
      w = document.createElement('div');
      w.id = 'apProctor';
      w.className = 'pc-widget';
      w.innerHTML = `<div class="pc-cam"></div>
        <div class="pc-meta"><span class="pc-live">AI proctored</span><span class="pc-warns" id="pcWarns"></span></div>
        <div class="pc-meter" title="Microphone level"><span data-meter></span></div>
        <p class="pc-hint" id="pcHint" aria-live="assertive"></p>${DEMO ? '<p class="pc-debug" data-debug></p>' : ''}`;
      document.body.appendChild(w);
    }
    $('.pc-cam', w).appendChild(proctor.video);
    proctor.video.play().catch(() => {});
    updateWarns();
  };

  const onProctorStatus = (s) => {
    const pct = Math.max(0, Math.min(100, ((s.db + 70) / 60) * 100));
    $$('[data-meter]').forEach((m) => { m.style.width = pct + '%'; m.classList.toggle('is-loud', !!s.hints?.loud); });
    if (DEMO) $$('[data-debug]').forEach((d) => { d.textContent = `Speech ${s.speech != null ? s.speech.toFixed(2) : '–'}${s.sound ? ' · Hears: ' + s.sound : ''} · Level ${Math.round(s.db)} dB · People ${s.people ?? '–'}`; });
    const hint = $('#pcHint');
    if (!hint || !s.hints) return;
    const h = s.hints;
    const msg = h.multiFace ? 'Only you should be in the frame' : h.noFace ? 'Your face is not visible' : h.lookAway ? 'Please look at the screen' : h.loud ? 'Talking detected — please stay silent' : '';
    hint.textContent = msg;
    $('#apProctor')?.classList.toggle('is-alert', !!msg && !s.paused);
  };

  const onProctorViolation = async (v) => {
    if (!testing() || warnOpen || finishing) return;
    warnOpen = true;
    const snap = proctor.snapshot();
    testState.violations.push({ type: v.type, message: v.message, at: v.at, snap });
    updateWarns();
    let disq = testState.violations.length > MAX_WARNINGS;
    try {
      const j = await callRetry('cbcat_violation', { type: v.type, message: v.message, snap });
      user = j.user;
      disq = j.disqualified;
      if (!disq) {
        syncTest();
        const last = testState?.violations[testState.violations.length - 1];
        if (last) last.snap = snap; // show the picture we already have instead of downloading it again
      }
    } catch (e) {
      console.warn('violation not saved', e);
    }
    updateWarns();
    if (disq) return disqualify();
    showWarning();
  };

  /* ---- audible alerts: alarm beeps + spoken message ---- */
  let alarmCtx = null;
  const unlockAlarm = () => { // call inside a click so the browser allows sound later
    try {
      alarmCtx = alarmCtx || new (window.AudioContext || window.webkitAudioContext)();
      if (alarmCtx.state === 'suspended') alarmCtx.resume();
    } catch { alarmCtx = null; }
  };
  const playAlarm = (kind) => { // 'warning' | 'final' | 'disqualified'
    unlockAlarm();
    if (!alarmCtx) return;
    const t0 = alarmCtx.currentTime + 0.05;
    const pattern = kind === 'disqualified'
      ? [[440, 0, 0.35], [330, 0.4, 0.35], [220, 0.8, 0.8]]
      : Array.from({ length: kind === 'final' ? 5 : 3 }, (_, i) => [i % 2 ? 660 : 990, i * 0.22, 0.18]);
    pattern.forEach(([freq, at, dur]) => {
      const o = alarmCtx.createOscillator();
      const g = alarmCtx.createGain();
      o.type = 'square';
      o.frequency.value = freq;
      g.gain.setValueAtTime(0.0001, t0 + at);
      g.gain.exponentialRampToValueAtTime(0.25, t0 + at + 0.02);
      g.gain.exponentialRampToValueAtTime(0.0001, t0 + at + dur);
      o.connect(g).connect(alarmCtx.destination);
      o.start(t0 + at);
      o.stop(t0 + at + dur + 0.05);
    });
    return pattern.reduce((m, [, at, dur]) => Math.max(m, at + dur), 0) * 1000;
  };
  const speak = (text, delayMs = 0) => {
    if (!('speechSynthesis' in window)) return;
    window.speechSynthesis.cancel();
    setTimeout(() => {
      const u = new SpeechSynthesisUtterance(text);
      u.lang = 'en-IN';
      u.rate = 1;
      u.volume = 1;
      window.speechSynthesis.speak(u);
    }, delayMs);
  };
  const stopSpeaking = () => { if ('speechSynthesis' in window) window.speechSynthesis.cancel(); };

  const showWarning = () => {
    const n = testState.violations.length;
    const v = testState.violations[n - 1];
    const beepMs = playAlarm(n >= MAX_WARNINGS ? 'final' : 'warning') || 0;
    speak(n >= MAX_WARNINGS
      ? `Final warning. ${v.message} One more violation and your test will be disqualified.`
      : `Warning ${n}. ${v.message}`, beepMs + 150);
    const left = MAX_WARNINGS - n;
    const el = document.createElement('div');
    el.id = 'apWarn';
    el.className = 'pc-modal';
    el.setAttribute('role', 'alertdialog');
    el.setAttribute('aria-modal', 'true');
    el.innerHTML = `<div class="pc-modal-card">
        <div class="pc-modal-icon" aria-hidden="true">!</div>
        <p class="pc-modal-eyebrow">Proctoring warning ${n} of ${MAX_WARNINGS}</p>
        <h3>${esc(v.message)}</h3>
        ${v.snap ? `<img class="pc-modal-snap" src="${esc(v.snap)}" alt="Camera snapshot taken at the time of the warning" />` : ''}
        <p>${left > 0
          ? `You have <b>${left} warning left</b>. The ${MAX_WARNINGS + 1}rd violation will <b>disqualify</b> your test.`
          : '<b>This is your final warning.</b> One more violation and your test will be disqualified.'}</p>
        <p class="ap-muted">Keep your face in the frame, look at the screen, stay silent and do not leave this window. The timer is still running.</p>
        <button type="button" class="ap-btn ap-btn--primary ap-btn--block" data-ack>I understand — return to the test</button>
      </div>`;
    document.body.appendChild(el);
    const btn = $('[data-ack]', el);
    btn.focus();
    btn.addEventListener('click', () => {
      stopSpeaking(); // so the voice message isn't picked up by the microphone
      enterFullscreen();
      el.remove();
      warnOpen = false;
      proctor?.resume(3000);
    });
  };

  const disqualify = async () => {
    if (finishing) return;
    finishing = true;
    stopProctor();
    testState = null;
    const ms = playAlarm('disqualified') || 0;
    speak('Your test has been disqualified due to repeated violations.', ms + 150);
    toast('Test disqualified');
    // the server marks the attempt as disqualified when it records the violation; reload its view
    for (let i = 0; i < 4; i++) {
      try { const j = await call('me'); user = j.user; break; } catch { await new Promise((r) => setTimeout(r, 1500)); }
    }
    finishing = false;
    renderApp();
  };

  const finishTest = async (auto) => {
    if (finishing || !testState) return;
    finishing = true;
    stopProctor();
    testState = null;
    try {
      const j = await callRetry('cbcat_submit', { auto: !!auto }, 6);
      user = j.user;
      toast(auto ? 'Time is up — your test was submitted' : 'Test submitted');
    } catch (e) {
      // the server still submits it automatically when the time runs out
      toast('Could not reach the server. Your answers are saved and the test will be submitted automatically.');
      try { const j = await call('me'); user = j.user; } catch { /* offline */ }
    }
    finishing = false;
    renderApp();
  };

  const startTest = async () => {
    enterFullscreen(); // must run inside the click
    unlockAlarm();     // same: lets the warning sound play later
    let j;
    try { j = await call('cbcat_start', {}); } catch (e) { exitFullscreen(); throw e; }
    user = j.user;
    syncTest();
    if (!testState) { exitFullscreen(); throw new Error('The test could not be started.'); }
    cbcatPhase = null;
    document.body.classList.add('ap-testing');
    proctor.start(calib);
    mountWidget();
    renderApp();
    window.scrollTo(0, 0);
  };

  window.addEventListener('beforeunload', (e) => {
    if (testing()) { e.preventDefault(); e.returnValue = ''; }
  });

  const RULES = `<ul class="ap-list">
      <li>Keep your <b>face clearly visible</b> in the camera for the whole test, in good light</li>
      <li><b>Look at the screen</b> — turning your head or eyes away for more than a couple of seconds is flagged</li>
      <li><b>No other person</b> may be in the room or in the camera frame</li>
      <li><b>Stay silent</b> in a quiet room — talking, music or outside voices are flagged</li>
      <li>Stay in <b>full-screen</b>; do not switch tabs, open other apps or reload the page</li>
      <li>Copy, paste and right-click are disabled</li>
      <li>You get <b>${MAX_WARNINGS} warnings</b>. On the <b>${MAX_WARNINGS + 1}rd violation your test is disqualified</b> automatically</li>
    </ul>`;

  const checkView = (c, resuming) => {
    const supported = !!window.CBCProctor && window.CBCProctor.supported();
    const used = c.session?.violations?.length || 0;
    const item = (k, label) => `<li data-chk="${k}" class="is-wait"><span class="pc-dot"></span><div><b>${label}</b><small></small></div></li>`;
    return `${head('cbcat', resuming
        ? 'Your test was interrupted. Run the system check again to resume — the timer has kept running.'
        : 'This test is AI-proctored through your camera and microphone. Let\'s check your setup before you begin.')}
      ${resuming ? `<div class="ap-banner ap-banner--warn" style="margin-bottom:18px">${ICON.info}<span>Leaving the test page counted as a violation. Warnings used: <b>${used} of ${MAX_WARNINGS}</b> · Time left: <b>${mmss(c.session.endsAt - Date.now())}</b></span></div>` : ''}
      ${supported ? '' : `<div class="ap-banner ap-banner--warn" style="margin-bottom:18px">${ICON.info}<span><b>Proctoring can't run here.</b> The test needs camera and microphone access, which browsers only allow on a secure (https://) page. Please open the application on the secure website using the latest Chrome or Edge on a laptop or desktop.</span></div>`}
      <div class="pc-check">
        <div class="ap-card">
          <div class="ap-stage pc-stage" id="pcStage"><span>Camera preview</span></div>
          <div class="pc-meter pc-meter--lg" title="Microphone level"><span data-meter></span></div>
          <p class="ap-muted" style="font-size:.8rem;margin-top:6px">Microphone level</p>${DEMO ? '<p class="pc-debug pc-debug--light" data-debug></p>' : ''}
        </div>
        <div class="ap-card">
          <h3 style="font-size:1.05rem;margin-bottom:14px">System check</h3>
          <ul class="pc-checklist">
            ${item('cam', 'Camera access')}${item('mic', 'Microphone access')}${item('model', 'AI proctoring engine')}
            ${item('face', 'Only your face is visible')}${item('center', 'Looking at the screen')}${item('quiet', 'Quiet surroundings')}
          </ul>
          <p class="ap-error" id="pcErr" style="margin-top:10px"></p>
          <button type="button" class="ap-btn ap-btn--primary ap-btn--block" data-run ${supported ? '' : 'disabled'} style="margin-top:12px">Run system check</button>
        </div>
      </div>
      <div class="ap-card" style="margin-top:18px">
        <h3 style="font-size:1.05rem;margin-bottom:14px">Test rules</h3>
        ${RULES}
        <div class="ap-kv" style="margin-top:18px">
          <div><small>Questions</small><b>${CBCAT_TOTAL} MCQs</b></div>
          <div><small>Duration</small><b>${CBCAT_MINUTES} minutes</b></div>
          <div><small>Negative marking</small><b>None</b></div>
        </div>
        <label class="ap-check" style="margin-top:18px"><input type="checkbox" id="pcAgree" /> <span>I have read the rules. I understand that I am being monitored through my camera and microphone and that my test will be disqualified on the ${MAX_WARNINGS + 1}rd violation.</span></label>
        <div class="ap-actions">
          ${resuming ? '' : '<button type="button" class="ap-btn ap-btn--ghost" data-back>← Back</button>'}
          <div class="ap-actions-right"><button type="button" class="ap-btn ap-btn--accent" data-begin disabled>${resuming ? 'Resume test' : `Start test (${CBCAT_MINUTES} min)`} →</button></div>
        </div>
      </div>${demoBar()}`;
  };

  const bindCheck = (p) => {
    const set = (k, state, note) => {
      const li = $(`[data-chk="${k}"]`, p);
      if (!li) return;
      li.className = 'is-' + state;
      $('small', li).textContent = note || '';
    };
    const err = (m) => { $('#pcErr', p).textContent = m || ''; };
    const runBtn = $('[data-run]', p), begin = $('[data-begin]', p), agree = $('#pcAgree', p);
    let passed = false;
    const refresh = () => { begin.disabled = !(passed && agree.checked && proctor); };
    agree.addEventListener('change', refresh);
    $('[data-back]', p)?.addEventListener('click', () => { cbcatPhase = null; renderApp(); });
    cleanup = () => { if (!testing()) { proctor?.stop(); proctor = null; calib = null; } };
    if (!window.CBCProctor || !window.CBCProctor.supported()) return;
    window.CBCProctor.preload().catch(() => {}); // start downloading the face model early

    const fail = (msg) => {
      err(msg);
      runBtn.disabled = false;
      runBtn.textContent = 'Run check again';
      refresh();
    };

    runBtn.addEventListener('click', async () => {
      runBtn.disabled = true;
      passed = false;
      refresh();
      err('');
      ['cam', 'mic', 'model', 'face', 'center', 'quiet'].forEach((k) => set(k, 'wait'));
      proctor?.stop();
      const me = proctor = new window.CBCProctor({
        onViolation: onProctorViolation,
        onStatus: onProctorStatus,
        getMedia: (DEMO && window.__cbcFakeMedia) || undefined, // test hook
      });
      set('cam', 'run', 'Requesting access…');
      set('mic', 'run', 'Requesting access…');
      try {
        await me.startMedia();
      } catch (e) {
        const denied = e.name === 'NotAllowedError' || e.name === 'SecurityError';
        set('cam', 'bad', denied ? 'Permission denied' : 'Not found');
        set('mic', 'bad', denied ? 'Permission denied' : 'Not found');
        me.stop();
        if (proctor === me) proctor = null;
        return fail(denied
          ? 'Camera and microphone access was blocked. Click the camera icon in your browser\'s address bar, choose "Allow", then run the check again.'
          : 'We couldn\'t find a working camera and microphone. Connect them (or close other apps using them) and try again.');
      }
      if (proctor !== me) return;
      set('cam', 'ok', 'Connected');
      set('mic', 'ok', 'Connected');
      const stage = $('#pcStage', p);
      stage.innerHTML = '';
      stage.appendChild(me.video);
      me.video.play().catch(() => {});

      set('model', 'run', 'Loading (first time can take ~10 s)…');
      try { await me.loadModel(); } catch {
        set('model', 'bad', 'Failed to load');
        return fail('The AI proctoring engine could not load. Check your internet connection and try again.');
      }
      if (proctor !== me) return;
      set('model', 'ok', 'Ready');

      set('face', 'run', 'Sit still and look at the screen…');
      set('center', 'run', '');
      set('quiet', 'run', 'Stay silent for 3 seconds…');
      const r = await me.calibrate(3000, (s) => onProctorStatus({ db: s.db, people: s.people }));
      if (proctor !== me) return;
      calib = r;
      const faceBad = r.issues.includes('face') || r.issues.includes('multi');
      set('face', faceBad ? 'bad' : 'ok', r.issues.includes('multi') ? 'Another person detected — you must be alone in the room' : r.issues.includes('face') ? 'Face not detected — improve lighting and face the camera' : 'Face detected');
      set('center', faceBad || r.issues.includes('center') ? 'bad' : 'ok', faceBad ? 'Needs a clear view of your face' : r.issues.includes('center') ? 'Sit straight and face the screen' : 'Looking at the screen');
      set('quiet', r.issues.includes('noise') ? 'bad' : 'ok', r.issues.includes('talking') ? 'Someone is talking nearby — you must be alone and silent' : r.issues.includes('noise') ? 'Too noisy — move to a quiet room' : 'No talking detected');
      passed = r.ok;
      if (!passed) return fail('Fix the items marked in red and run the check again.');
      runBtn.disabled = false;
      runBtn.textContent = 'Run check again';
      refresh();
      toast('System check passed');
    });

    begin.addEventListener('click', async () => {
      if (!passed || !proctor || !calib) return fail('Please run the system check first.');
      begin.disabled = true;
      begin.textContent = 'Starting…';
      try {
        await startTest();
      } catch (e) {
        console.error('CBCAT start failed', e);
        document.body.classList.remove('ap-testing');
        $('#apProctor')?.remove();
        begin.disabled = false;
        begin.textContent = 'Start test →';
        err('The test could not start (' + (e && e.message ? e.message : 'unknown error') + '). Please run the system check again, or refresh the page with Ctrl + F5.');
      }
    });
  };

  VIEWS.cbcat = () => {
    const c = user.data.cbcat || {};
    const pct = parseFloat(user.data.details?.pct12);
    const exempt = pct >= CBCAT_EXEMPT_PCT;

    if (c.status === 'exempt') {
      return `${head('cbcat')}
        <div class="ap-card"><span class="ap-status ap-status--done">Exempted</span>
          <p style="margin-top:14px;line-height:1.6">You scored ${esc(pct)}% in Class 12, so you are exempt from the CBCAT. You can go straight to your interview.</p>
          <div class="ap-actions"><div class="ap-actions-right"><button type="button" class="ap-btn ap-btn--primary" data-next>Continue to interview →</button></div></div></div>${demoBar()}`;
    }
    if (c.status === 'completed') {
      return `${head('cbcat', 'Your test has been submitted. Your answers are evaluated by the admissions team as part of your application.')}
        <div class="ap-card"><span class="ap-status ap-status--done">Test submitted</span>
          <div class="ap-kv" style="margin-top:18px">
            <div><small>Submitted</small><b>${fmtDateTime(c.at)}</b></div>
            <div><small>Questions attempted</small><b>${c.answered} / ${c.total}</b></div>
            <div><small>Proctoring warnings</small><b>${c.violations?.length || 0} / ${MAX_WARNINGS}</b></div>
          </div>
          <div class="ap-actions"><div class="ap-actions-right"><button type="button" class="ap-btn ap-btn--primary" data-next>Continue to interview →</button></div></div></div>
        ${demoBar()}`;
    }
    if (c.status === 'disqualified') {
      const vs = c.violations || [];
      return `${head('cbcat')}
        <div class="ap-card ap-result">
          <div class="ap-result-icon" style="background:#fdeaea;color:#d14343;font-size:2rem;font-weight:700">✕</div>
          <h2>Test disqualified</h2>
          <p>Your CBCAT attempt was ended automatically after ${vs.length} proctoring violations. As per the test rules, candidates get ${MAX_WARNINGS} warnings and the ${MAX_WARNINGS + 1}rd violation disqualifies the attempt.</p>
          <p>If you believe this was a technical issue, please contact the admissions team.</p>
          <a class="ap-btn ap-btn--primary" href="tel:+917456000100">Contact admissions</a>
        </div>
        <div class="ap-card"><h3 style="font-size:1.05rem;margin-bottom:14px">Violation log</h3>
          <ol class="pc-log">${vs.map((v) => `<li>${v.snap ? `<img src="${esc(v.snap)}" alt="Snapshot" />` : '<span class="pc-log-nosnap">No image</span>'}<div><b>${esc(v.message)}</b><small>${new Date(v.at).toLocaleString('en-IN', { day: 'numeric', month: 'short', hour: 'numeric', minute: '2-digit', second: '2-digit' })}</small></div></li>`).join('')}</ol>
        </div>
        ${demoBar('<button type="button" class="ap-btn ap-btn--ghost" data-reattempt>Allow a re-attempt</button>')}`;
    }
    if (c.status === 'in_test') return testing() ? renderTest() : checkView(c, true);

    const info = `<div class="ap-card">
        <div class="ap-kv">
          <div><small>Questions</small><b>${CBCAT_TOTAL} MCQs</b></div>
          <div><small>Duration</small><b>${CBCAT_MINUTES} minutes</b></div>
          <div><small>Mode</small><b>Online · AI-proctored</b></div>
        </div>
        <table class="ap-blueprint">
          <thead><tr><th>Section</th><th>Area</th><th>Questions</th></tr></thead>
          <tbody>
            <tr><td>A</td><td>English &amp; Communication</td><td>15</td></tr>
            <tr><td>B</td><td>Logical Reasoning</td><td>15</td></tr>
            <tr><td>C</td><td>Biology &amp; Human Body Fundamentals</td><td>10</td></tr>
            <tr><td>D</td><td>Healthcare Aptitude &amp; Situational Judgement</td><td>15</td></tr>
            <tr><td>E</td><td>General Science &amp; Health Awareness</td><td>15</td></tr>
            <tr><td>F</td><td>${(user.data.details?.program || user.profile.program) === 'gnm' ? 'Open GNM Track' : 'PCB Track (B.Sc Nursing / BPT)'}</td><td>30</td></tr>
          </tbody>
          <tfoot><tr><td></td><td>Total · 1 mark each · no negative marking</td><td>${CBCAT_TOTAL}</td></tr></tfoot>
        </table>
        <div class="ap-banner ap-banner--info" style="margin-top:18px">${ICON.info}<span>Every candidate gets their own paper — questions and options appear in a different order for each student. You'll need a laptop or desktop with a <b>webcam and microphone</b>, a quiet room and a stable internet connection. The test is monitored by AI: ${MAX_WARNINGS} warnings, then disqualification.</span></div>
      </div>`;

    if (exempt) {
      return `${head('cbcat', 'The CBCAT is our online healthcare aptitude test.')}
        <div class="ap-banner" style="margin-bottom:18px">${ICON.check.replace('<svg', '<svg style="color:#249038"')}<span><b>Good news — you're exempt!</b> Students with ${CBCAT_EXEMPT_PCT}% or above in Class 12 skip the CBCAT. You scored ${esc(pct)}%.</span></div>
        ${info}
        <div class="ap-actions"><div class="ap-actions-right"><button type="button" class="ap-btn ap-btn--primary" data-exempt>Skip test &amp; continue →</button></div></div>${demoBar()}`;
    }

    // No slot booking: the test is available right away.
    if (cbcatPhase === 'check') return checkView(c, false);
    return `${head('cbcat', 'The CBCAT (Career Buddy College Aptitude Test) checks your aptitude and mindset for healthcare — not your NEET rank. You can take it right now.')}
      ${info}
      <div class="ap-card" style="margin-top:18px">
        <span class="ap-status ap-status--info">Ready when you are</span>
        <p class="ap-muted" style="margin-top:12px;line-height:1.6">Once you start, the ${CBCAT_MINUTES}-minute timer cannot be paused. Make sure you have time to finish in one sitting.</p>
        <div class="ap-actions"><div class="ap-actions-right"><button type="button" class="ap-btn ap-btn--primary" data-start>Start test →</button></div></div>
      </div>${demoBar()}`;
  };

  const sectionOf = (i) => CBCAT_SECTIONS_META.find((s) => i >= s.from && i < s.from + s.count) || null;

  const renderTest = () => {
    const { idx, answers } = testState;
    const q = CBCAT_QUESTIONS[idx];
    const answered = Object.keys(answers).length;
    const sec = sectionOf(idx);
    return `<div class="ap-card pc-test">
      <div class="ap-test-top">
        <div><p class="ap-eyebrow">${sec ? esc(sec.name) : 'CBCAT'}</p><b>Question ${idx + 1} of ${CBCAT_QUESTIONS.length}${sec ? ` <small class="ap-muted">(${idx - sec.from + 1} of ${sec.count} in this section)</small>` : ''}</b></div>
        <div class="ap-test-meta"><span class="ap-muted">${answered} answered</span><span class="ap-timer" id="tTimer">${mmss(testState.endsAt - Date.now())}</span></div>
      </div>
      <div class="ap-secnav">${CBCAT_SECTIONS_META.map((s) => {
        const done = Object.keys(answers).filter((k) => +k >= s.from && +k < s.from + s.count).length;
        return `<button type="button" data-jump="${s.from}" class="${sec && sec.key === s.key ? 'is-current' : ''}">${esc(s.key)} <small>${done}/${s.count}</small></button>`;
      }).join('')}</div>
      <p class="ap-q">${esc(q.q)}</p>
      <div class="ap-opts">${q.o.map((o, i) => `<label class="ap-opt"><input type="radio" name="ans" value="${i}" ${answers[idx] === i ? 'checked' : ''} /><span><i>${'ABCD'[i]}</i>${esc(o)}</span></label>`).join('')}</div>
      <div class="ap-actions">
        <button type="button" class="ap-btn ap-btn--ghost" data-prev ${idx === 0 ? 'disabled' : ''}>← Previous</button>
        <div class="ap-actions-right">
          ${idx < CBCAT_QUESTIONS.length - 1 ? '<button type="button" class="ap-btn ap-btn--primary" data-nextq>Save &amp; next →</button>' : ''}
          <button type="button" class="ap-btn ${idx === CBCAT_QUESTIONS.length - 1 ? 'ap-btn--accent' : 'ap-btn--ghost'}" data-submit-test>Submit test</button>
        </div>
      </div>
      <p class="ap-error" id="tConfirm"></p>
      <div class="ap-palette"><p class="ap-muted" style="margin-bottom:10px;font-size:.82rem">Question palette</p>
        ${(CBCAT_SECTIONS_META.length ? CBCAT_SECTIONS_META : [{ key: '', name: '', from: 0, count: CBCAT_QUESTIONS.length }]).map((s) => `
          <div class="ap-palette-sec"><p class="ap-palette-head">${esc(s.name)}</p>
          <div class="ap-qnav">${Array.from({ length: s.count }, (_, k) => s.from + k).map((i) => `<button type="button" data-jump="${i}" class="${answers[i] != null ? 'is-answered' : ''} ${i === idx ? 'is-current' : ''}">${i + 1}</button>`).join('')}</div></div>`).join('')}
      </div>
    </div>`;
  };

  BIND.cbcat = (p) => {
    const c = user.data.cbcat || {};
    $('[data-next]', p)?.addEventListener('click', goNext);
    $('[data-exempt]', p)?.addEventListener('click', async () => {
      if (await act('cbcat_exempt', {}, 'CBCAT exempted')) goNext();
    });
    $('[data-reattempt]', p)?.addEventListener('click', async () => {
      if (!(await act('demo', { what: 'reattempt' }, 'Re-attempt allowed'))) return;
      reloadCounted = false;
      cbcatPhase = null;
      renderApp();
    });
    $('[data-start]', p)?.addEventListener('click', () => { cbcatPhase = 'check'; renderApp(); });

    // Came back to an unfinished test (reload, closed tab, navigated away) → counts as a violation.
    if (c.status === 'in_test' && !testing()) {
      if (!c.session || Date.now() >= c.session.endsAt) {
        testState = c.session || {};
        finishTest(true);
        return;
      }
      if (!reloadCounted) {
        reloadCounted = true;
        callRetry('cbcat_violation', { type: 'reload', message: window.CBCProctor?.MESSAGES.reload || 'You left or reloaded the test page.' })
          .then((j) => { user = j.user; if (j.disqualified) { testState = {}; disqualify(); } else { testState = null; renderApp(); } })
          .catch((e) => { toast(e.message); renderApp(); });
        return;
      }
      bindCheck(p);
      return;
    }
    if (cbcatPhase === 'check' && (!c.status || c.status === 'booked')) { bindCheck(p); return; }

    if (testing()) {
      const tick = () => {
        const left = testState ? testState.endsAt - Date.now() : 0;
        const el = $('#tTimer', p);
        if (el) { el.textContent = mmss(left); el.classList.toggle('is-low', left < 60000); }
        if (testState && left <= 0) finishTest(true);
      };
      const timer = setInterval(tick, 500);
      tick();
      cleanup = () => clearInterval(timer);

      $$('input[name=ans]', p).forEach((r) => r.addEventListener('change', () => {
        const idx = testState.idx, choice = Number(r.value);
        testState.answers[idx] = choice;
        $(`.ap-qnav [data-jump="${idx}"]`, p)?.classList.add("is-answered");
        callRetry('cbcat_answer', { idx, choice }, 5).catch((e) => toast(e.status === 0 ? 'Connection problem — your answer was not saved. Please select it again when you are back online.' : e.message));
      }));
      const go = (i) => { testState.idx = i; renderApp(); };
      $('[data-prev]', p)?.addEventListener('click', () => go(testState.idx - 1));
      $('[data-nextq]', p)?.addEventListener('click', () => go(testState.idx + 1));
      $$('[data-jump]', p).forEach((b) => b.addEventListener('click', () => go(Number(b.dataset.jump))));
      const sub = $('[data-submit-test]', p);
      sub.addEventListener('click', () => {
        const left = CBCAT_QUESTIONS.length - Object.keys(testState.answers).length;
        if (left && !sub.dataset.armed) {
          sub.dataset.armed = '1';
          sub.textContent = 'Confirm submit';
          $('#tConfirm', p).textContent = `You have ${left} unanswered question${left > 1 ? 's' : ''}. Click "Confirm submit" to submit anyway.`;
          return;
        }
        finishTest(false);
      });
    }
  };

  /* ---------- 6. Interview ---------- */
  VIEWS.interview = () => {
    const iv = user.data.interview || {};
    if (iv.status === 'completed') {
      return `${head('interview', 'Thank you for speaking with us! The admissions committee will share a decision within 7–10 days.')}
        <div class="ap-card"><span class="ap-status ap-status--done">Interview completed</span>
          <p style="margin-top:14px" class="ap-muted">Held on ${fmtDateTime(iv.slot)}</p>
          <div class="ap-actions"><div class="ap-actions-right"><button type="button" class="ap-btn ap-btn--primary" data-next>View admission status →</button></div></div></div>${demoBar()}`;
    }
    const expect = `<div class="ap-card">
        <div class="ap-kv">
          <div><small>Format</small><b>1:1 video call</b></div>
          <div><small>Duration</small><b>30 minutes</b></div>
          <div><small>Panel</small><b>Faculty &amp; admissions</b></div>
        </div>
        <h3 style="font-size:1.02rem;margin:20px 0 12px">What we'll talk about</h3>
        <ul class="ap-list">
          <li>Your motivation for healthcare and the answers in your profiling form &amp; video essay</li>
          <li>How you handle real-life situations — communication, empathy and teamwork</li>
          <li>Your interest in international tracks and your career goals</li>
          <li>Any questions you or your parents have about the programme</li>
        </ul>
      </div>`;
    if (iv.status === 'scheduled') {
      const live = Date.now() >= new Date(iv.slot).getTime() - 15 * 60 * 1000;
      return `${head('interview', 'Your interview is scheduled. Join from a quiet place with a stable connection; parents are welcome to join for the last 5 minutes.')}
        <div class="ap-card">
          <span class="ap-status ap-status--info">Scheduled</span>
          <h3 style="font-size:1.4rem;margin:14px 0 4px">${fmtDateTime(iv.slot)}</h3>
          <p class="ap-muted">${iv.link
            ? (live ? 'Your interview room is open — join now.' : `This is an online interview on Google Meet. We have emailed the meeting link to ${esc(user.data.details?.email || user.profile.email)}. The Join button here unlocks 15 minutes before your slot.`)
            : `This is an online interview on Google Meet. The meeting link will be emailed to you (${esc(user.data.details?.email || user.profile.email)}) and will appear here before your slot.`}</p>
          ${iv.link ? `<p class="ap-muted" style="margin-top:6px;word-break:break-all">Meeting link: <a href="${esc(iv.link)}" target="_blank" rel="noopener">${esc(iv.link)}</a></p>` : ''}
          <div class="ap-actions"><button type="button" class="ap-btn ap-btn--ghost" data-resched>Reschedule</button>
            <div class="ap-actions-right">${iv.link && live
              ? `<a class="ap-btn ap-btn--primary" href="${esc(iv.link)}" target="_blank" rel="noopener">Join interview</a>`
              : '<button type="button" class="ap-btn ap-btn--primary" disabled data-join>Join interview</button>'}</div></div>
        </div>
        <div style="margin-top:18px">${expect}</div>
        ${demoBar('<button type="button" class="ap-btn ap-btn--ghost" data-demo-done>Mark interview as completed</button>')}`;
    }
    return `${head('interview', 'The final step before your admission decision: a friendly conversation to get to know you better.')}
      ${expect}
      <form class="ap-card ap-form" id="fIv" novalidate style="margin-top:18px">
        <h3 style="font-size:1.1rem">Choose your interview slot</h3>
        <p class="ap-muted" style="font-size:.86rem;margin-top:-6px">Each interview slot is 1 hour — from 10:00 AM to 5:00 PM (last slot 4:00 PM), every day this week. Slots already booked by other students are shown as “Booked”.</p>
        <div id="ivSlots" class="ap-ivslots"><p class="ap-muted">Loading available slots…</p></div>
        <p class="ap-error" data-error></p>
        <div class="ap-actions"><div class="ap-actions-right"><button type="submit" class="ap-btn ap-btn--primary">Confirm slot →</button></div></div>
      </form>${demoBar()}`;
  };
  BIND.interview = (p) => {
    $('[data-next]', p)?.addEventListener('click', goNext);
    const form = $('#fIv', p);
    if (form) {
      const box = $('#ivSlots', form);
      let activeDay = null;
      const timeOf = (iso) => new Date(iso).toLocaleTimeString('en-IN', { hour: 'numeric', minute: '2-digit' });
      const draw = (days) => {
        if (!days.length) { box.innerHTML = '<p class="ap-muted">No slots are open this week right now. Please check again later or call admissions.</p>'; return; }
        const picked = $('input[name=slot]:checked', box)?.value;
        if (!activeDay || !days.some((d) => d.date === activeDay)) activeDay = (days.find((d) => d.slots.some((s) => s.state === 'free')) || days[0]).date;
        const day = days.find((d) => d.date === activeDay);
        box.innerHTML = `<div class="ap-daytabs" role="tablist">${days.map((d) => {
            const free = d.slots.filter((s) => s.state === 'free').length;
            return `<button type="button" role="tab" data-day="${d.date}" class="${d.date === activeDay ? 'is-on' : ''}" ${free ? '' : 'data-full="1"'}>
              <b>${new Date(d.date + 'T00:00:00').toLocaleDateString('en-IN', { weekday: 'short' })}</b>
              <span>${new Date(d.date + 'T00:00:00').toLocaleDateString('en-IN', { day: 'numeric', month: 'short' })}</span>
              <small>${free ? free + ' free' : 'Full'}</small></button>`;
          }).join('')}</div>
          <div class="ap-slots">${day.slots.map((s) => `<label class="ap-slot ${s.state !== 'free' ? 'is-taken' : ''}">
              <input type="radio" name="slot" value="${s.at}" ${s.state !== 'free' ? 'disabled' : ''} ${picked === s.at ? 'checked' : ''} />
              <span><b>${timeOf(s.at)}</b><em>to ${s.end ? timeOf(s.end) : ""}</em>${s.state === "taken" ? "<small>Booked</small>" : s.state === "mine" ? "<small>Yours</small>" : ""}</span></label>`).join("")}</div>`;
        $$('[data-day]', box).forEach((b) => b.addEventListener('click', () => { activeDay = b.dataset.day; draw(days); }));
      };
      const load = async () => {
        try { const j = await call('interview_slots'); draw(j.days); } catch (err) { box.innerHTML = `<p class="ap-error">${esc(err.message)}</p>`; }
      };
      load();
      const refresher = setInterval(load, 45000); // keep "Booked" up to date while the student is choosing
      cleanup = () => clearInterval(refresher);
      form.addEventListener('submit', async (e) => {
        e.preventDefault();
        const slot = formData(form).slot;
        if (!slot) return setError(form, 'Please pick a slot.');
        setError(form, '');
        busyBtn(form, true, 'Booking…');
        try {
          const j = await call('interview_book', { slot });
          user = j.user;
          toast('Interview scheduled');
          renderApp();
        } catch (err) {
          busyBtn(form, false);
          setError(form, err.message);
          if (err.data?.code === 'slot_taken' || err.data?.code === 'slot_invalid') load(); // show the latest availability
        }
      });
    }
    $('[data-resched]', p)?.addEventListener('click', async () => { if (await act('interview_reschedule', {})) renderApp(); });
    $('[data-join]', p)?.addEventListener('click', () => toast('The meeting link will be shared by the admissions team.'));
    $('[data-demo-done]', p)?.addEventListener('click', async () => {
      if (await act('demo', { what: 'interview_done' }, 'Interview marked completed')) goNext();
    });
  };

  /* ---------- 7. Admission result ---------- */
  VIEWS.result = () => {
    const r = user.data.result;
    const name = esc((user.data.details?.name || user.profile.name).split(' ')[0]);
    const prog = esc(PROGRAMS[user.data.details?.program || user.profile.program]);
    const d = user.data;
    const timeline = `<ul class="ap-timeline">
        <li class="is-done"><div>Application submitted<small>${d.details?.at ? fmtDate(d.details.at) : ''}</small></div></li>
        <li class="is-done"><div>Application fee paid<small>${d.fee?.at ? fmtDate(d.fee.at) : ''}</small></div></li>
        <li class="is-done"><div>Profile &amp; video essay reviewed</div></li>
        <li class="is-done"><div>CBCAT ${d.cbcat?.status === 'exempt' ? 'exempted' : 'completed'}</div></li>
        <li class="is-done"><div>Interview completed<small>${d.interview?.slot ? fmtDate(d.interview.slot) : ''}</small></div></li>
        <li class="${r ? 'is-done' : 'is-now'}"><div>Admission decision<small>${r ? fmtDate(r.at) : 'Expected within 7–10 days of your interview'}</small></div></li>
      </ul>`;
    // CBCAT marks are never shown to students (they stay in the admin panel only)
    const scoreCard = '';

    if (!r) {
      return `${head('result')}
        <div class="ap-card ap-result">
          <div class="ap-result-icon">${ICON.clock}</div>
          <h2>Your application is under review</h2>
          <p>Hi ${name}, you've completed every step — well done! Our admissions committee is reviewing your application for <b>${prog}</b>. We'll notify you by SMS and email as soon as the decision is out.</p>
        </div>
        <div class="ap-card"><h3 style="font-size:1.05rem;margin-bottom:16px">Application timeline</h3>${timeline}</div>
        ${demoBar('Simulate decision: <button type="button" class="ap-btn ap-btn--ghost" data-sim="accepted">Accepted</button><button type="button" class="ap-btn ap-btn--ghost" data-sim="waitlist">Waitlisted</button><button type="button" class="ap-btn ap-btn--ghost" data-sim="rejected">Not selected</button>')}`;
    }
    if (r.decision === 'accepted') {
      return `${head('result')}
        <div class="ap-card ap-result ap-result--accepted">
          <div class="ap-result-icon">${ICON.star}</div>
          <p class="ap-eyebrow">Offer of admission · 2027 Cohort</p>
          <h2>Congratulations, <em>${name}!</em></h2>
          <p>We're delighted to offer you a seat in <b>${prog}</b> at Career Buddy College+. Welcome to the community!</p>
          ${d.registration?.paid ? '' : `<div class="ap-banner ap-banner--warn" style="margin:6px auto 10px;max-width:560px;text-align:left">${ICON.info}<span>This offer is valid for <b>one week</b> — please pay the registration fee by <b>${fmtDate(offerValidTill())}</b>, or your seat may be offered to another qualified student.</span></div>`}
          <div style="display:flex;gap:10px;flex-wrap:wrap;justify-content:center;margin-top:8px">
            <a class="ap-btn ap-btn--ghost" href="offer-letter.php?download=1" target="_blank" rel="noopener">Download offer letter</a>
            ${d.registration?.paid
              ? '<button type="button" class="ap-btn ap-btn--primary" data-goreg>View registration receipt →</button>'
              : `<button type="button" class="ap-btn ap-btn--primary" data-goreg>Pay registration fee · ${rupee(REG_FEE)} →</button>`}
          </div>
        </div>
        ${scoreCard}
        <div class="ap-card"><h3 style="font-size:1.05rem;margin-bottom:16px">Next steps to confirm your seat</h3>
          <ul class="ap-list">
            <li>Download your offer letter using the button above and keep it safe</li>
            <li>Pay the registration fee of ${rupee(REG_FEE)} to confirm your seat${d.registration?.paid ? ' — <b>done ✓</b>' : ''}</li>
            <li>Submit documents: Class 10 &amp; 12 marksheets, ID proof, photographs</li>
            <li>Our team will reach out about scholarships and education loans, if eligible</li>
          </ul></div>${demoBar()}`;
    }
    const wl = r.decision === 'waitlist';
    return `${head('result')}
      <div class="ap-card ap-result">
        <div class="ap-result-icon">${wl ? ICON.clock : ICON.info.replace('currentColor', '#5b6b82').replace('currentColor', '#5b6b82')}</div>
        <h2>${wl ? "You're on the waitlist" : 'Thank you for applying'}</h2>
        <p>${wl
          ? `Hi ${name}, your application for <b>${prog}</b> was strong and you've been placed on our waitlist. Seats open up regularly — we'll contact you as soon as one is available.`
          : `Hi ${name}, after careful review we're unable to offer you a seat in <b>${prog}</b> this cycle. This isn't a reflection of your potential — our counsellors can help you explore other programmes.`}</p>
        <div style="display:flex;gap:10px;flex-wrap:wrap;justify-content:center;margin-top:8px">
          <a class="ap-btn ap-btn--primary" href="index.php">← Back to home</a>
          <a class="ap-btn ap-btn--ghost" href="tel:+917456000100">Talk to a counsellor</a>
        </div>
      </div>
      ${scoreCard}
      <div class="ap-card"><h3 style="font-size:1.05rem;margin-bottom:16px">Application timeline</h3>${timeline}</div>${demoBar()}`;
  };
  BIND.result = (p) => {
    $('[data-goreg]', p)?.addEventListener('click', () => { view = 'registration'; renderApp(); });
    $$('[data-sim]', p).forEach((b) => b.addEventListener('click', async () => {
      if (await act('demo', { what: 'result', decision: b.dataset.sim }, 'Decision updated')) renderApp();
    }));
  };

  /* ---------- 8. Registration fee (only after an offer of admission) ---------- */
  VIEWS.registration = () => {
    const reg = user.data.registration;
    const prog = esc(PROGRAMS[user.data.details?.program || user.profile.program]);
    if (reg?.paid) {
      return `${head('registration', 'Registration fee received — your seat is confirmed. Keep this receipt for your records.')}
        <div class="ap-card">
          <span class="ap-status ap-status--done">${ICON.check.replace('<svg', '<svg width="14" height="14"')} Seat confirmed</span>
          <div style="margin-top:18px">
            <div class="ap-row"><span>Amount paid</span><b>${rupee(reg.amount)}</b></div>
            <div class="ap-row"><span>Transaction ID</span><b>${esc(reg.txn)}</b></div>
            <div class="ap-row"><span>Date</span><b>${fmtDate(reg.at)}</b></div>
            <div class="ap-row"><span>Method</span><b>${esc(reg.method)}</b></div>
            <div class="ap-row"><span>Programme</span><b>${prog}</b></div>
            <div class="ap-row"><span>Student</span><b>${esc(user.data.details?.name || user.profile.name)}</b></div>
          </div>
          <div class="ap-actions"><button type="button" class="ap-btn ap-btn--ghost" onclick="window.print()">Print receipt</button>
            <div class="ap-actions-right"><a class="ap-btn ap-btn--primary" href="offer-letter.php?download=1" target="_blank" rel="noopener">Download offer letter</a></div></div>
        </div>
        <div class="ap-card"><h3 style="font-size:1.05rem;margin-bottom:12px">What happens next</h3>
          <ul class="ap-list">
            <li>Our admissions team will contact you about enrollment formalities</li>
            <li>Keep your Class 10 &amp; 12 marksheets, ID proof and photographs ready</li>
            <li>Questions? Call admissions on <a href="tel:+917456000100">+91 74560 00100</a></li>
          </ul></div>${demoBar()}`;
    }
    const online = PAYMENT_MODE === 'demo' || PAYMENT_MODE === 'atom';
    return `${head('registration', `Congratulations on your offer for <b>${prog}</b>! Pay the registration fee to complete your enrollment and confirm your seat.`)}
      <div class="ap-fee">
        <div class="ap-card">
          <h3 style="font-size:1.1rem;margin-bottom:16px">Confirm your admission</h3>
          <ul class="ap-list">
            <li>Secures your seat in the 2027 cohort</li>
            <li>Completes your enrollment formalities</li>
            <li>Starts your onboarding with the admissions team</li>
          </ul>
          <div style="margin-top:22px">
            <div class="ap-row"><span>Registration fee</span><span>${rupee(REG_FEE)}</span></div>
            <div class="ap-row"><span>Taxes</span><span>Included</span></div>
            <div class="ap-row"><b>Total payable</b><b>${rupee(REG_FEE)}</b></div>
          </div>
          <div class="ap-banner ap-banner--warn" style="margin-top:16px">${ICON.info}<span>Your offer is valid for one week. Pay by <b>${fmtDate(offerValidTill())}</b>, or the seat may be offered to another qualified student.</span></div>
          <p style="margin-top:16px"><a class="ap-link-btn" href="offer-letter.php" target="_blank" rel="noopener">View your offer letter</a></p>
        </div>
        <div class="ap-card ap-fee-total">
          <p class="ap-muted">Amount to pay</p>
          <p class="ap-amount">${rupee(REG_FEE)}</p>
          ${online ? `
          <p class="ap-muted">UPI, cards, net banking and wallets accepted. Secure payment${PAYMENT_MODE === 'atom' ? ' by NTT Data Payment Services' : ''}.</p>
          <button type="button" class="ap-btn ap-btn--accent ap-btn--block" data-pay>Pay ${rupee(REG_FEE)}</button>` : `
          <p class="ap-muted">Our admissions team will share the payment details with you on WhatsApp / phone. Once your payment is confirmed, this step completes automatically.</p>
          <a class="ap-btn ap-btn--accent ap-btn--block" href="tel:+917456000100">Call admissions: +91 74560 00100</a>
          <button type="button" class="ap-btn ap-btn--ghost ap-btn--block" data-refresh style="color:#fff;background:transparent;border-color:rgba(255,255,255,.3)">I have paid — check status</button>`}
        </div>
      </div>${demoBar(PAYMENT_MODE === 'demo' ? '— no real payment is taken; clicking Pay simulates a successful transaction.' : PAYMENT_TEST && PAYMENT_MODE === 'atom' ? '— NTT Data TEST (UAT) server: no real money is taken.' : '')}`;
  };
  BIND.registration = (p) => {
    const btn = $('[data-pay]', p);
    const label = `Pay ${rupee(REG_FEE)}`;
    btn?.addEventListener('click', async () => {
      btn.disabled = true;
      btn.textContent = PAYMENT_MODE === 'atom' ? 'Opening secure payment…' : 'Processing payment…';
      let ok;
      if (PAYMENT_MODE === 'atom') {
        try { ok = await payWithAtom('registration'); } catch (e) { toast(e.message); ok = false; }
        if (ok === null) { setTimeout(() => { btn.disabled = false; btn.textContent = label; }, 15000); return; }
      } else ok = await act('pay_registration', {}, 'Payment successful — your seat is confirmed!');
      if (!ok) { btn.disabled = false; btn.textContent = label; return; }
      renderApp();
    });
    $('[data-refresh]', p)?.addEventListener('click', async () => {
      const j = await act('me');
      if (!j) return;
      if (user.data.registration?.paid) { toast('Payment confirmed — your seat is confirmed!'); renderApp(); } else toast('We have not received confirmation yet. Please check again a little later.');
    });
  };

  /* ============================================================ BOOT */
  const showLoading = (msg) => {
    $('#apAuth').hidden = true;
    $('#apApp').hidden = true;
    const l = $('#apLoading');
    l.hidden = false;
    l.innerHTML = msg || '<span class="ap-spinner"></span><p>Loading your application…</p>';
  };

  const boot = async () => {
    showLoading();
    let j;
    for (let i = 0; ; i++) {
      try { j = await call('me'); break; } catch (e) {
        if (i >= 2) {
          showLoading(`<p>${esc(e.message)}</p><button type="button" class="ap-btn ap-btn--primary" onclick="location.reload()">Try again</button>`);
          return;
        }
        await new Promise((r) => setTimeout(r, 1200));
      }
    }
    $('#apLoading').hidden = true;
    user = j.user;
    if (!user) {
      $('#apAuth').hidden = false;
      $('#apUser').hidden = true;
      showAuthForm(new URLSearchParams(location.search).get('mode') === 'login' ? 'apLogin' : 'apSignup');
      return;
    }
    startApp();
    // back from NTT Data's payment page (api/atom-return.php adds ?payment=…)
    const pay = new URLSearchParams(location.search).get('payment');
    if (pay) {
      const forReg = new URLSearchParams(location.search).get('for') === 'registration';
      history.replaceState(null, '', location.pathname + location.hash);
      if (forReg && offerAccepted()) { view = 'registration'; renderApp(); }
      toast((forReg ? user.data.registration?.paid : user.data.fee?.paid) ? 'Payment successful — thank you!'
        : pay === 'cancelled' ? 'Payment cancelled. You can try again any time.'
        : pay === 'pending' ?'Your payment is being processed by the bank. This step unlocks as soon as it is confirmed.'
        : pay === 'error' ? 'We could not confirm this payment. If money was deducted, please contact admissions with your transaction details.'
        : 'The payment did not go through. Please try again.');
    }
  };

  const startApp = () => {
    $('#apAuth').hidden = true;
    $('#apLoading').hidden = true;
    $('#apApp').hidden = false;
    $('#apUser').hidden = false;
    const nm = user.data.details?.name || user.profile.name;
    $('#apUserName').textContent = nm;
    $('#apAvatar').textContent = nm.split(/\s+/).map((w) => w[0]).slice(0, 2).join('').toUpperCase();
    view = STEPS[firstOpenIndex()].id;
    renderApp();
  };

  $('#apSteps').addEventListener('click', (e) => {
    const b = e.target.closest('[data-step]');
    if (!b || b.disabled) return;
    view = b.dataset.step;
    renderApp();
    if (window.innerWidth <= 1024) $('#apPanel').scrollIntoView({ behavior: 'smooth', block: 'start' });
  });

  initAuth();
  boot();
})();
