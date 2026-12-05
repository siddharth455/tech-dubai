/* ======================================================================
   CBC Proctor — in-browser AI invigilation for the CBCAT test

   Watches the candidate through the webcam + microphone and reports
   violations to the page:
     no_face        face not visible                       (sustained noFaceMs)
     multi_face     more than one person in frame          (sustained multiFaceMs)
     look_away      head turned / eyes off the screen      (sustained lookAwayMs)
     voice          a person talking (AI sound recognition) (speech in 3 of the last 8 half-second checks)
     music          music / TV / radio playing             (≈6 s)
     long_noise     any loud sound that goes on and on     (≈15 s; a passing car or horn is ignored)
     tab_switch     test tab hidden (other tab / app)
     focus_lost     browser window lost focus
     fullscreen_exit left full-screen mode
     camera_off     camera or microphone stopped

   Face tracking: Google MediaPipe Face Landmarker + object detector.
   Sound: Google YAMNet audio classifier (521 sound types: speech, vehicle,
   horn, music…). All models run locally in the browser, nothing is uploaded. Requires HTTPS or localhost.
   Thresholds are in DEFAULTS; tune them if you see false warnings.
   ====================================================================== */
(function () {
  'use strict';

  // All AI files are self-hosted (MediaPipe Tasks 0.10.35, Apache-2.0) — no outside servers are contacted.
  //   libraries: assets/vendor/mediapipe/{tasks-vision,tasks-audio}   models: assets/models
  const here = document.currentScript ? document.currentScript.src : document.baseURI; // …/assets/js/proctor.js
  const asset = (p) => new URL('../' + p, here).href;
  const MP_BASE = asset('vendor/mediapipe/tasks-vision');
  const MODEL_URL = asset('models/face_landmarker.task');
  // Whole-body person detector: catches people in the background whose faces are too small/turned for the face model
  const PERSON_MODEL_URL = asset('models/efficientdet_lite0.tflite');
  // Sound recogniser: tells human speech apart from cars, horns, fans, music…
  const AUDIO_BASE = asset('vendor/mediapipe/tasks-audio');
  const AUDIO_MODEL_URL = asset('models/yamnet.tflite');
  const SPEECH_RE = /speech|conversation|narration|monologue|whisper|babbling|shout|yell|chatter|crowd/i;
  const MUSIC_RE = /^(music|singing|song|television|radio)|musical instrument/i;

  const DEFAULTS = {
    intervalMs: 150,        // how often a frame is analysed
    noFaceMs: 3000,
    multiFaceMs: 1500,      // another person visible this long → violation
    lookAwayMs: 2500,
    yawLimit: 0.14,         // head turn: nose offset across face width vs. calibrated baseline
    pitchLimit: 0.12,       // head up/down: nose offset across face height vs. baseline
    gazeSideLimit: 0.62,    // eye-only sideways glance (MediaPipe blendshape score 0–1)
    gazeDownDelta: 0.38,    // eyes down (e.g. at a phone) vs. baseline
    personEveryMs: 400,     // person detector is heavier, run it less often
    personScore: 0.3,       // confidence needed to count a person
    personMinArea: 0.004,   // ignore boxes smaller than 0.4% of the frame
    // Sound — every 0.5 s the last 1 s of audio is classified by the YAMNet model.
    audioEveryMs: 500,
    speechScore: 0.4,       // model confidence that counts as "someone is talking"
    speechWindow: 8,        // look at the last 8 checks (4 s)…
    speechHits: 3,          // …talking in 3 of them (≈1.5 s of speech) → violation
    musicScore: 0.4,
    musicWindow: 12,        // music/TV in 10 of the last 12 checks (≈6 s) → violation
    musicHits: 10,
    longNoiseOverFloorDb: 12, // "loud" = this many dB above the room's normal level
    longNoiseMs: 15000,     // any loud sound non-stop this long → violation (cars/horns are much shorter)
    longNoiseFraction: 0.9,
    floorRiseDbPerSec: 0.2, // room level adapts slowly, so a long noise can't hide itself
    ambientMaxDb: -25,      // room louder than this fails the system check
  };

  const MESSAGES = {
    no_face: 'Your face was not visible to the camera.',
    multi_face: 'Another person was detected in the camera frame.',
    look_away: 'You looked away from the screen.',
    voice: 'Someone talking was detected.',
    music: 'Music or TV sound was detected.',
    long_noise: 'A loud sound continued for a long time.',
    tab_switch: 'You switched to another tab or application.',
    focus_lost: 'The test window lost focus.',
    fullscreen_exit: 'You exited full-screen mode.',
    camera_off: 'Your camera or microphone was turned off.',
    reload: 'You left or reloaded the test page.',
  };

  let landmarkerPromise = null;
  function loadLandmarker() {
    if (!landmarkerPromise) {
      landmarkerPromise = (async () => {
        const { FilesetResolver, FaceLandmarker } = await import(`${MP_BASE}/vision_bundle.mjs`);
        const files = await FilesetResolver.forVisionTasks(`${MP_BASE}/wasm`);
        const opts = (delegate) => ({
          baseOptions: { modelAssetPath: MODEL_URL, delegate },
          runningMode: 'VIDEO',
          numFaces: 3,
          outputFaceBlendshapes: true,
          minFaceDetectionConfidence: 0.4,
          minFacePresenceConfidence: 0.4,
        });
        try { return await FaceLandmarker.createFromOptions(files, opts('GPU')); }
        catch { return await FaceLandmarker.createFromOptions(files, opts('CPU')); }
      })();
      landmarkerPromise.catch(() => { landmarkerPromise = null; }); // allow retry
    }
    return landmarkerPromise;
  }

  let personPromise = null;
  function loadPersonDetector() {
    if (!personPromise) {
      personPromise = (async () => {
        const { FilesetResolver, ObjectDetector } = await import(`${MP_BASE}/vision_bundle.mjs`);
        const files = await FilesetResolver.forVisionTasks(`${MP_BASE}/wasm`);
        const opts = (delegate) => ({
          baseOptions: { modelAssetPath: PERSON_MODEL_URL, delegate },
          runningMode: 'VIDEO',
          categoryAllowlist: ['person'],
          scoreThreshold: 0.25,
          maxResults: 6,
        });
        try { return await ObjectDetector.createFromOptions(files, opts('GPU')); }
        catch { return await ObjectDetector.createFromOptions(files, opts('CPU')); }
      })();
      personPromise.catch(() => { personPromise = null; });
    }
    return personPromise;
  }

  let audioPromise = null;
  function loadAudioClassifier() {
    if (!audioPromise) {
      audioPromise = (async () => {
        const { FilesetResolver, AudioClassifier } = await import(`${AUDIO_BASE}/audio_bundle.mjs`);
        const files = await FilesetResolver.forAudioTasks(`${AUDIO_BASE}/wasm`);
        return AudioClassifier.createFromOptions(files, { baseOptions: { modelAssetPath: AUDIO_MODEL_URL }, maxResults: 8, scoreThreshold: 0.05 });
      })();
      audioPromise.catch(() => { audioPromise = null; });
    }
    return audioPromise;
  }

  const median = (arr) => {
    const a = arr.filter((x) => x != null && isFinite(x)).sort((x, y) => x - y);
    return a.length ? a[Math.floor(a.length / 2)] : null;
  };

  class Proctor {
    constructor(opts = {}) {
      this.cfg = { ...DEFAULTS, ...(opts.config || {}) };
      this.onViolation = opts.onViolation || (() => {});
      this.onStatus = opts.onStatus || (() => {});
      this.getMedia = opts.getMedia || (() => navigator.mediaDevices.getUserMedia({
        video: { width: { ideal: 640 }, height: { ideal: 480 }, facingMode: 'user' },
        // raw levels: browser noise-suppression/AGC would hide outside sounds
        audio: { echoCancellation: false, noiseSuppression: false, autoGainControl: false },
      }));
      this.video = document.createElement('video');
      this.video.muted = true;
      this.video.playsInline = true;
      this.video.autoplay = true;
      this.video.className = 'pc-video';
      this.running = false;
      this.paused = true;
      this.baseline = null;
      this.threshold = null;
      this._since = {};
      this._sound = [];
      this._face = { faces: 0, yaw: null, pitch: null, side: 0, down: 0 };
      this._lastT = -1;
      this._fsWasActive = false;
      this._onEnv = this._onEnv.bind(this);
    }

    static supported() {
      return !!(window.isSecureContext && navigator.mediaDevices?.getUserMedia && (window.AudioContext || window.webkitAudioContext));
    }

    /* ---------- setup ---------- */
    async startMedia() {
      this.stream = await this.getMedia();
      if (!this.stream.getVideoTracks().length) throw Object.assign(new Error('No camera found'), { name: 'NotFoundError' });
      if (!this.stream.getAudioTracks().length) throw Object.assign(new Error('No microphone found'), { name: 'NotFoundError' });
      this.video.srcObject = this.stream;
      await this.video.play().catch(() => {});
      this.stream.getTracks().forEach((t) => t.addEventListener('ended', () => this._fire('camera_off')));
      const AC = window.AudioContext || window.webkitAudioContext;
      this.audioCtx = new AC();
      const src = this.audioCtx.createMediaStreamSource(this.stream);
      this.analyser = this.audioCtx.createAnalyser();
      this.analyser.fftSize = 2048;
      src.connect(this.analyser);
      // keep the last ~1 s of raw audio for the sound classifier
      this._ring = new Float32Array(this.audioCtx.sampleRate);
      this._ringPos = 0;
      const tap = this.audioCtx.createScriptProcessor(4096, 1, 1);
      tap.onaudioprocess = (e) => {
        const d = e.inputBuffer.getChannelData(0), r = this._ring;
        for (let i = 0; i < d.length; i++) { r[this._ringPos] = d[i]; this._ringPos = (this._ringPos + 1) % r.length; }
      };
      const mute = this.audioCtx.createGain();
      mute.gain.value = 0;
      src.connect(tap);
      tap.connect(mute);
      mute.connect(this.audioCtx.destination);
      this._tap = tap;
      this._sound = [];
      clearInterval(this._audioTimer);
      this._audioTimer = setInterval(() => this._audioTick(), this.cfg.audioEveryMs);
      this._buf = new Float32Array(this.analyser.fftSize);
      if (this.audioCtx.state === 'suspended') await this.audioCtx.resume().catch(() => {});
    }

    async loadModel() {
      [this.landmarker, this.personDetector, this.audioClassifier] = await Promise.all([loadLandmarker(), loadPersonDetector(), loadAudioClassifier()]);
    }

    /* how many people are visible: whole-body detector, counted only if big enough */
    _countPersons(v) {
      if (!this.personDetector) return 0;
      const now = performance.now();
      if (now - (this._personAt || 0) < this.cfg.personEveryMs) return this._persons || 0;
      this._personAt = now;
      let r;
      try { r = this.personDetector.detectForVideo(v, now); } catch { return this._persons || 0; }
      const area = (v.videoWidth * v.videoHeight) || 1;
      this._persons = (r?.detections || []).filter((d) => {
        const score = d.categories?.[0]?.score || 0;
        const b = d.boundingBox;
        return score >= this.cfg.personScore && b && (b.width * b.height) / area >= this.cfg.personMinArea;
      }).length;
      return this._persons;
    }

    /* ---------- measurement ---------- */
    level() {
      if (!this.analyser) return -100;
      this.analyser.getFloatTimeDomainData(this._buf);
      let sum = 0;
      for (let i = 0; i < this._buf.length; i++) sum += this._buf[i] * this._buf[i];
      return 20 * Math.log10(Math.sqrt(sum / this._buf.length) + 1e-8);
    }

    sample() {
      const v = this.video;
      if (this.landmarker && v.readyState >= 2 && v.currentTime !== this._lastT) {
        this._lastT = v.currentTime;
        let r;
        try { r = this.landmarker.detectForVideo(v, performance.now()); } catch { r = null; }
        if (r) {
          const faces = r.faceLandmarks.length;
          const f = { faces, yaw: null, pitch: null, side: 0, down: 0 };
          if (faces) {
            const L = r.faceLandmarks[0];
            const nose = L[1], left = L[234], right = L[454], top = L[10], chin = L[152];
            const w = right.x - left.x, h = chin.y - top.y;
            if (Math.abs(w) > 1e-3) f.yaw = (nose.x - left.x) / w;
            if (Math.abs(h) > 1e-3) f.pitch = (nose.y - top.y) / h;
            const cats = r.faceBlendshapes?.[0]?.categories || [];
            const g = (n) => cats.find((c) => c.categoryName === n)?.score || 0;
            f.side = Math.max((g('eyeLookOutLeft') + g('eyeLookInRight')) / 2, (g('eyeLookInLeft') + g('eyeLookOutRight')) / 2);
            f.down = (g('eyeLookDownLeft') + g('eyeLookDownRight')) / 2;
          }
          this._face = f;
        }
        this._countPersons(v);
      }
      const persons = this._persons || 0;
      return { ...this._face, persons, people: Math.max(this._face.faces, persons), db: this.level() };
    }

    isLookingAway(s) {
      const b = this.baseline || { yaw: 0.5, pitch: 0.5, down: 0 };
      const c = this.cfg;
      if (s.yaw == null || s.pitch == null) return true;
      return Math.abs(s.yaw - b.yaw) > c.yawLimit
        || Math.abs(s.pitch - b.pitch) > c.pitchLimit
        || s.side > c.gazeSideLimit
        || s.down - b.down > c.gazeDownDelta;
    }

    /* Measure the candidate's normal head position and the room's quiet level. */
    async calibrate(ms = 3000, onTick) {
      const samples = [];
      const end = performance.now() + ms;
      while (performance.now() < end) {
        const s = this.sample();
        samples.push(s);
        onTick && onTick(s, 1 - (end - performance.now()) / ms);
        await new Promise((r) => setTimeout(r, this.cfg.intervalMs));
      }
      const single = samples.filter((s) => s.faces === 1 && s.people <= 1);
      const multi = samples.filter((s) => s.people > 1).length / samples.length;
      const faceRatio = single.length / samples.length;
      const dbs = samples.map((s) => s.db).filter(isFinite).sort((x, y) => x - y);
      const ambientDb = dbs.length ? dbs[Math.floor(dbs.length * 0.3)] : -70;
      const baseline = { yaw: median(single.map((s) => s.yaw)), pitch: median(single.map((s) => s.pitch)), down: median(single.map((s) => s.down)) || 0 };
      const issues = [];
      if (multi > 0.2) issues.push('multi');
      else if (faceRatio < 0.7) issues.push('face');
      else if (Math.abs(baseline.yaw - 0.5) > 0.18 || median(single.map((s) => s.side)) > this.cfg.gazeSideLimit) issues.push('center');
      const recent = (this._sound || []).filter((x) => x.t >= performance.now() - ms);
      const talkDuringCheck = recent.filter((x) => x.speech >= this.cfg.speechScore).length;
      if (ambientDb > this.cfg.ambientMaxDb || talkDuringCheck >= 2) issues.push('noise');
      if (talkDuringCheck >= 2) issues.push('talking');
      return { ok: !issues.length, issues, faceRatio, baseline, ambientDb };
    }

    /* ---------- live proctoring ---------- */
    start(calib) {
      this.baseline = calib.baseline;
      this.floor = calib.ambientDb; // quiet-room level from the system check; keeps adapting during the test
      this._sound = [];
      this.running = true;
      this.paused = false;
      this._reset();
      this._fsWasActive = !!document.fullscreenElement;
      clearInterval(this._timer);
      this._timer = setInterval(() => this._tick(), this.cfg.intervalMs);
      document.addEventListener('visibilitychange', this._onEnv);
      document.addEventListener('fullscreenchange', this._onEnv);
      window.addEventListener('blur', this._onEnv);
      window.addEventListener('beforeunload', this._onEnv);
      window.addEventListener('pagehide', this._onEnv);
      ['copy', 'cut', 'paste', 'contextmenu', 'selectstart', 'dragstart'].forEach((e) => document.addEventListener(e, Proctor._block, true));
      document.addEventListener('keydown', Proctor._keys, true);
    }

    pause() { this.paused = true; this._reset(); clearTimeout(this._resumeT); }

    resume(graceMs = 3000) {
      clearTimeout(this._resumeT);
      this._resumeT = setTimeout(() => {
        if (!this.running) return;
        this._fsWasActive = !!document.fullscreenElement;
        this._reset();
        this.paused = false;
      }, graceMs);
    }

    stop() {
      this.running = false;
      this.paused = true;
      clearInterval(this._timer);
      clearInterval(this._audioTimer);
      clearTimeout(this._resumeT);
      document.removeEventListener('visibilitychange', this._onEnv);
      document.removeEventListener('fullscreenchange', this._onEnv);
      window.removeEventListener('blur', this._onEnv);
      window.removeEventListener('beforeunload', this._onEnv);
      window.removeEventListener('pagehide', this._onEnv);
      ['copy', 'cut', 'paste', 'contextmenu', 'selectstart', 'dragstart'].forEach((e) => document.removeEventListener(e, Proctor._block, true));
      document.removeEventListener('keydown', Proctor._keys, true);
      this.stream?.getTracks().forEach((t) => t.stop());
      this.audioCtx?.close().catch(() => {});
      this.video.srcObject = null;
    }

    /* Small JPEG of the current camera frame, kept as evidence with each violation. */
    snapshot(width = 200) {
      const v = this.video;
      if (!v.videoWidth) return null;
      const c = document.createElement('canvas');
      c.width = width;
      c.height = Math.round(width * v.videoHeight / v.videoWidth);
      c.getContext('2d').drawImage(v, 0, 0, c.width, c.height);
      try { return c.toDataURL('image/jpeg', 0.6); } catch { return null; }
    }

    _reset() { this._since = {}; this._sound = []; this._loudSince = null; }

    /* every 0.5 s: what kind of sound is it, and how loud? */
    _audioTick() {
      if (!this._ring) return;
      const now = performance.now();
      // linear copy of the ring buffer (oldest → newest)
      const r = this._ring, p = this._ringPos;
      const clip = new Float32Array(r.length);
      clip.set(r.subarray(p));
      clip.set(r.subarray(0, p), r.length - p);
      let sum = 0;
      const tail = clip.subarray(clip.length - Math.floor(clip.length / 2));
      for (let i = 0; i < tail.length; i++) sum += tail[i] * tail[i];
      const db = 20 * Math.log10(Math.sqrt(sum / tail.length) + 1e-8);

      let speech = 0, music = 0, top = '';
      if (this.audioClassifier) {
        try {
          // the model may split the clip into several ~1 s windows (the last one zero-padded): use the strongest
          const res = this.audioClassifier.classify(clip, this.audioCtx.sampleRate) || [];
          let topScore = 0;
          res.forEach((part) => (part?.classifications?.[0]?.categories || []).forEach((c) => {
            if (SPEECH_RE.test(c.categoryName)) speech = Math.max(speech, c.score);
            else if (MUSIC_RE.test(c.categoryName)) music = Math.max(music, c.score);
            if (c.categoryName !== 'Silence' && c.score > topScore) { topScore = c.score; top = c.categoryName; }
          }));
          if (!top && res.length) top = 'Silence';
        } catch { /* skip this frame */ }
      }

      // room level: falls quickly, rises slowly
      const dt = Math.min(1, (now - (this._audioAt || now)) / 1000);
      this._audioAt = now;
      if (this.floor == null) this.floor = db;
      else if (db < this.floor) this.floor += (db - this.floor) * 0.3;
      else this.floor = Math.min(db, this.floor + this.cfg.floorRiseDbPerSec * dt);
      const loud = db > this.floor + this.cfg.longNoiseOverFloorDb;

      this._audio = { db, floor: this.floor, speech, music, top, talking: speech >= this.cfg.speechScore };
      this._sound.push({ t: now, speech, music, loud });
      while (this._sound.length > 40) this._sound.shift();
      if (!this.running || this.paused) return;

      const c = this.cfg, w = this._sound;
      const last = (n) => w.slice(-n);
      if (last(c.speechWindow).filter((x) => x.speech >= c.speechScore).length >= c.speechHits) return this._fire('voice');
      const m = last(c.musicWindow);
      if (m.length === c.musicWindow && m.filter((x) => x.music >= c.musicScore).length >= c.musicHits) return this._fire('music');
      // long continuous sound: since when has it been loud (allowing short dips)?
      if (loud) this._loudSince ??= now; else if (!w.slice(-4).some((x) => x.loud)) this._loudSince = null;
      if (this._loudSince != null && now - this._loudSince >= c.longNoiseMs) {
        const span = w.filter((x) => x.t >= this._loudSince);
        if (span.filter((x) => x.loud).length / span.length >= c.longNoiseFraction) return this._fire('long_noise');
      }
    }

    _tick() {
      if (!this.running) return;
      const s = this.sample();
      const a = this._audio || { db: s.db, floor: this.floor, talking: false, speech: 0, top: '' };
      const loud = a.talking;
      this.threshold = a.floor + this.cfg.longNoiseOverFloorDb;
      const hints = {
        noFace: s.faces === 0,
        multiFace: s.people > 1,
        lookAway: s.faces >= 1 && s.people <= 1 && this.isLookingAway(s),
        loud,
      };
      this.onStatus({ ...s, db: a.db, speech: a.speech, sound: a.top, hints, threshold: this.threshold, paused: this.paused });
      if (this.paused) return;

      // a live track can also die silently (unplugged / blocked by OS)
      if (this.stream && this.stream.getTracks().some((t) => t.readyState === 'ended')) return this._fire('camera_off');

      const now = performance.now();
      const checks = [['no_face', hints.noFace, this.cfg.noFaceMs], ['multi_face', hints.multiFace, this.cfg.multiFaceMs], ['look_away', hints.lookAway, this.cfg.lookAwayMs]];
      for (const [type, on, limit] of checks) {
        if (!on) { delete this._since[type]; continue; }
        this._since[type] ??= now;
        if (now - this._since[type] >= limit) return this._fire(type);
      }

    }

    _onEnv(e) {
      if (!this.running || this.paused) return;
      if (e.type === 'beforeunload' || e.type === 'pagehide') { this._leaving = Date.now(); return; }
      if (e.type === 'visibilitychange' && document.visibilityState === 'hidden') {
        // a reload/close also hides the page; that case is counted once as "reload" when the page comes back
        if (Date.now() - (this._leaving || 0) < 2000) return;
        setTimeout(() => { if (Date.now() - (this._leaving || 0) >= 2000) this._fire('tab_switch'); }, 300);
      }
      else if (e.type === 'blur') {
        // ignore blur caused by the tab being hidden (reported above) or focus moving into an iframe of ours
        setTimeout(() => { if (this.running && !this.paused && document.visibilityState === 'visible' && !document.hasFocus()) this._fire('focus_lost'); }, 250);
      } else if (e.type === 'fullscreenchange') {
        if (document.fullscreenElement) this._fsWasActive = true;
        else if (this._fsWasActive) this._fire('fullscreen_exit');
      }
    }

    _fire(type) {
      if (!this.running || this.paused) return;
      this.pause();
      this.onViolation({ type, message: MESSAGES[type] || type, at: new Date().toISOString() });
    }

    static _block(e) { e.preventDefault(); }
    static _keys(e) {
      const k = e.key.toLowerCase();
      if ((e.ctrlKey || e.metaKey) && ['c', 'v', 'x', 'p', 's', 'u', 'a'].includes(k)) e.preventDefault();
      if (k === 'f12' || ((e.ctrlKey || e.metaKey) && e.shiftKey && ['i', 'j', 'c'].includes(k))) e.preventDefault();
    }
  }

  Proctor.MESSAGES = MESSAGES;
  Proctor.DEFAULTS = DEFAULTS;
  Proctor.preload = loadLandmarker;
  window.CBCProctor = Proctor;
})();
