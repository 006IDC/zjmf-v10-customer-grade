(() => {
  'use strict';
  const {sixGradeId: id, page} = document.currentScript?.dataset || {};
  if (!/^[1-9]\d*$/.test(id || '') || !['home','account'].includes(page)) return;
  const home = page === 'home';
  if (home && !document.querySelector('script[src^="/home/template/pc/default/js/home.js"]')) return;
  const selector = home ? '.home-main .info-first .name-box > .hello' : '.box-top .right-name .name-text';
  async function mount() {
    if (!window.Axios || document.querySelector('[data-six-grade]')) return;
    const anchor = document.querySelector(selector);
    if (!anchor || anchor.querySelector('span')) return;
    try {
      const {data: body} = await window.Axios.get('/customer-grade/me');
      const grade = body?.data;
      if (Number(body?.status) !== 200 || !(Number(grade?.grade_id) > 0) ||
          Number(grade.status) !== 1 || !grade.grade_name || !anchor.isConnected ||
          anchor.querySelector('span') || document.querySelector('[data-six-grade]')) return;
      const badge = document.createElement('a');
      badge.dataset.sixGrade = page;
      const label = document.createElement('span');
      label.textContent = grade.grade_name;
      badge.appendChild(label);
      badge.title = '查看我的用户等级 · ' + grade.grade_name;
      badge.href = '/plugin/' + id + '/grade.htm';
      if (/^#[0-9a-f]{6}$/i.test(grade.color)) badge.style.setProperty('--grade-color', grade.color);
      badge.addEventListener('click', event => event.stopPropagation());
      anchor.after(badge);
    } catch (_) {
      // Account data and navigation must continue working without the addon.
    }
  }
  function start() {
    if (document.querySelector(selector)) return mount();
    const observer = new MutationObserver(() => {
      if (document.querySelector(selector)) {
        observer.disconnect();
        mount();
      }
    });
    observer.observe(document.body, {childList: true, subtree: true});
    setTimeout(() => observer.disconnect(), 10000);
  }
  if (document.readyState === 'complete') start();
  else window.addEventListener('load', () => setTimeout(start, 0), {once: true});
})();
