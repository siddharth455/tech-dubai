/* Partner panel: copy link / caption, native share sheet on phones. */
(() => {
  'use strict';
  const flashBtn = (btn, text) => {
    const old = btn.textContent;
    btn.textContent = text;
    btn.disabled = true;
    setTimeout(() => { btn.textContent = old; btn.disabled = false; }, 1600);
  };
  const copy = async (text) => {
    try { await navigator.clipboard.writeText(text); return true; } catch {
      const t = document.createElement('textarea');
      t.value = text; t.style.position = 'fixed'; t.style.opacity = '0';
      document.body.appendChild(t); t.select();
      const ok = document.execCommand('copy');
      t.remove();
      return ok;
    }
  };
  document.addEventListener('click', async (e) => {
    const c = e.target.closest('[data-copy]');
    if (c) { const ok = await copy(document.querySelector(c.dataset.copy).value); flashBtn(c, ok ? 'Copied ✓' : 'Copy failed'); }
    const ct = e.target.closest('[data-copytext]');
    if (ct) { const ok = await copy(ct.dataset.copytext); flashBtn(ct, ok ? 'Copied ✓' : 'Copy failed'); }
    const sh = e.target.closest('[data-share]');
    if (sh) {
      if (navigator.share) {
        try { await navigator.share({ title: 'Career Buddy College+', text: sh.dataset.text, url: sh.dataset.share }); } catch { /* cancelled */ }
      } else {
        const ok = await copy(sh.dataset.text);
        flashBtn(sh, ok ? 'Caption copied ✓' : 'Copy failed');
      }
    }
  });
})();
