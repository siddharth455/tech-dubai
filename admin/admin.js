/* Admin panel: hover/focus tooltips for chart marks, clickable table rows. */
(() => {
  'use strict';
  const tip = document.getElementById('cpTip');

  const show = (el) => {
    const text = el.getAttribute('data-tip');
    if (!text || !tip) return;
    tip.textContent = text;
    tip.hidden = false;
    const r = el.getBoundingClientRect();
    const t = tip.getBoundingClientRect();
    let left = r.left + r.width / 2 - t.width / 2;
    left = Math.max(8, Math.min(left, window.innerWidth - t.width - 8));
    let top = r.top - t.height - 8;
    if (top < 8) top = r.bottom + 8;
    tip.style.left = left + window.scrollX + 'px';
    tip.style.top = top + window.scrollY + 'px';
  };
  const hide = () => { if (tip) tip.hidden = true; };

  document.addEventListener('mouseover', (e) => { const el = e.target.closest('[data-tip]'); if (el) show(el); });
  document.addEventListener('mouseout', (e) => { if (e.target.closest('[data-tip]')) hide(); });
  document.addEventListener('focusin', (e) => { const el = e.target.closest('[data-tip]'); if (el) show(el); });
  document.addEventListener('focusout', hide);
  window.addEventListener('scroll', hide, { passive: true });

  // whole table row opens the applicant (links and buttons inside still work normally)
  document.addEventListener('click', (e) => {
    const row = e.target.closest('tr[data-href]');
    if (!row || e.target.closest('a,button,input,select,label')) return;
    if (e.ctrlKey || e.metaKey) window.open(row.dataset.href, '_blank'); else location.href = row.dataset.href;
  });
})();

// activity filter chips on the applicant page
document.querySelectorAll('[data-logfilter]').forEach(box => {
  const list = box.parentElement.querySelector('[data-loglist]');
  box.addEventListener('click', e => {
    const a = e.target.closest('a[data-f]'); if (!a) return;
    e.preventDefault();
    box.querySelectorAll('a').forEach(x => x.classList.toggle('is-on', x === a));
    list.querySelectorAll('li').forEach(li => { li.hidden = !!a.dataset.f && li.dataset.kind !== a.dataset.f; });
  });
});
