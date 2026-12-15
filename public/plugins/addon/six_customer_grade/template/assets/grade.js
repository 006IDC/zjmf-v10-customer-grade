(() => {
  function start() {
    const box = document.querySelector('.grade-account');
    if (!box) return;
    const status = box.querySelector('[data-status]');
    const grade = box.querySelector('[data-grade]');
    const source = box.querySelector('[data-source]');
    const expiry = box.querySelector('[data-expiry]');
    if (typeof Axios === 'undefined') {
      status.textContent = '等级暂不可用，请刷新页面重试';
      return;
    }
    Axios.get('/customer-grade/me').then(response => {
      const body = response && response.data;
      if (!body || Number(body.status) !== 200 || !body.data)
        throw new Error(body && body.msg || '等级查询失败');
      const data = body.data;
      status.textContent = data.grade_id
        ? (Number(data.status) === 1 ? '当前等级' : '等级已停用')
        : '当前未分配等级';
      grade.hidden = !data.grade_id;
      source.hidden = !data.grade_id;
      expiry.hidden = !data.grade_id;
      if (data.grade_id) {
        grade.textContent = data.grade_name || ('等级 #' + data.grade_id);
        grade.style.color = /^#[0-9a-fA-F]{6}$/.test(data.color) ? data.color : '#2374c6';
        source.textContent = data.source === 'auto' ? '获得方式：消费自动升级' : '获得方式：管理员授予';
        expiry.textContent = Number(data.expires_at) > 0
          ? '有效至：' + new Date(Number(data.expires_at) * 1000).toLocaleDateString('zh-CN')
          : '有效期：长期';
      }
    }).catch(error => {
      status.textContent = error && error.message === '请先登录'
        ? '登录已失效，请重新登录后查看等级'
        : '等级查询失败，请刷新后重试';
      grade.hidden = true;
      source.hidden = true;
      expiry.hidden = true;
    });
  }
  if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', start);
  else start();
})();
