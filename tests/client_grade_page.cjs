const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');

const root = path.join(__dirname, '../public/plugins/addon/six_customer_grade/template');
const source = fs.readFileSync(path.join(root, 'assets/grade.js'), 'utf8');
for (const theme of ['pc', 'mobile']) {
  const html = fs.readFileSync(path.join(root, `clientarea/${theme}/default/grade.html`), 'utf8');
  assert.match(html, /grade\.js\?v=1\.0\.0/);
  assert.match(html, /grade\.css\?v=1\.0\.0/);
}

async function page(reply) {
  const nodes = Object.fromEntries(['status', 'grade', 'source', 'expiry'].map(key =>
    [key, {textContent: '', hidden: key !== 'status', style: {}}]));
  const box = {querySelector(selector) { return nodes[selector.slice(6, -1)]; }};
  let url;
  vm.runInNewContext(source, {
    document: {readyState: 'complete', querySelector: () => box},
    Axios: {get(value) { url = value; return Promise.resolve({data: reply}); }},
  });
  await new Promise(resolve => setImmediate(resolve));
  return {nodes, url};
}

(async () => {
  const ok = await page({status: 200, data: {grade_id: 3, status: 1, grade_name: '月度会员', color: '#123456', source: 'auto', expires_at: 0}});
  assert.equal(ok.url, '/customer-grade/me');
  assert.equal(ok.nodes.grade.textContent, '月度会员');
  assert.match(ok.nodes.source.textContent, /自动升级/);
  assert.match(ok.nodes.expiry.textContent, /长期/);
  const denied = await page({status: 401, msg: '请先登录'});
  assert.match(denied.nodes.status.textContent, /重新登录/);
  assert.equal(denied.nodes.grade.hidden, true);
  console.log('Customer grade PC/mobile authenticated page: PASS');
})().catch(error => {console.error(error); process.exitCode = 1;});
