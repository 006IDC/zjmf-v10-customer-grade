const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');

const source = fs.readFileSync(path.join(__dirname, '../public/plugins/addon/six_customer_grade/template/admin/js/index.js'), 'utf8');
const html = fs.readFileSync(path.join(__dirname, '../public/plugins/addon/six_customer_grade/template/admin/index.html'), 'utf8');
assert.match(html, /@input="invalidateClient"/, 'editing ID must invalidate loaded customer');
assert.match(html, /:disabled="competingProvider[^"]*"/, 'competing provider must disable grade assignment');

async function competingProvider() {
  let client;
  const writes = [];
  function VueState(options) {
    client = Object.assign({}, options.data(), options.methods);
    Object.defineProperty(client, 'activeGrades', {get: () => [{id: 3, status: 1}]});
    client.loadGrades = () => Promise.resolve();
    return {$mount() { return this; }};
  }
  const window = {};
  vm.runInNewContext(source, {window, document: {querySelector: () => ({})},
    Vue: VueState, Axios: {put: (...args) => {
      writes.push(args);
      return Promise.resolve({data: {status: 200, data: {}}});
    }}, comConfig: {}});
  window.onload();
  client.clientId = 11;
  client.client = {client_id: 11};
  client.selectedGradeId = 3;
  client.competingProvider = 'IdcsmartClientLevel';
  await client.assignClient();
  assert.equal(writes.length, 0, 'conflict must not send an assignment');
  assert.match(client.clientError, /停用|切换/, 'operator needs an actionable explanation');
  client.competingProvider = '';
  client.loadClient = () => Promise.resolve(true);
  await client.assignClient();
  assert.equal(writes.length, 1, 'assignment must work again after conflict clears');
}

async function scenario(action, changeDuringRequest, readFails, mismatch = false) {
  let client;
  const calls = [];
  const messages = [];
  let finishWrite;
  let written = false;
  function VueState(options) {
    client = Object.assign({}, options.data(), options.methods);
    Object.defineProperty(client, 'activeGrades', {get: () => [{id: 3, status: 1}]});
    client.$message = {success: text => messages.push(text)};
    client.loadGrades = () => Promise.resolve();
    return {$mount() { return this; }};
  }
  const AxiosState = {
    get(url) {
      calls.push(['get', url]);
      if (readFails && written) return Promise.reject(new Error('read failed'));
      const id = Number(url.split('/').pop());
      return Promise.resolve({data: {status: 200, data: {client_id: id, grade_id: (written && !mismatch ? action === 'assign' : action === 'revoke') ? 3 : 0}}});
    },
    put(url, payload) {
      calls.push(['put', url, payload]);
      return new Promise(resolve => { finishWrite = () => { written = true; resolve({data: {status: 200, data: {}}}); }; });
    },
    delete(url) {
      calls.push(['delete', url]);
      return new Promise(resolve => { finishWrite = () => { written = true; resolve({data: {status: 200, data: {}}}); }; });
    }
  };
  const window = {};
  vm.runInNewContext(source, {window, document: {querySelector: () => ({})},
    Vue: VueState, Axios: AxiosState, comConfig: {}});
  window.onload();
  client.clientId = 11;
  await client.loadClient();
  client.selectedGradeId = 3;
  client.clientId = 12;
  client.invalidateClient();
  await client[action === 'assign' ? 'assignClient' : 'revokeClient']();
  assert.equal(calls.filter(call => call[0] !== 'get').length, 0, 'stale customer must not be changed');
  assert.equal(client.client, null);
  client.clientId = 11;
  await client.loadClient();
  client.selectedGradeId = 3;
  const write = client[action === 'assign' ? 'assignClient' : 'revokeClient']();
  if (changeDuringRequest) {
    client.clientId = 12;
    client.invalidateClient();
  }
  finishWrite();
  await write;
  assert.equal(calls.filter(call => call[0] !== 'get').length, 1);
  assert.match(calls.find(call => call[0] !== 'get')[1], /\/11$/);
  if (mismatch) {
    assert.equal(messages.length, 0, 'conflicting readback must not report success');
    assert.match(client.clientError, /不一致|核对/);
    assert.equal(client.client.grade_id, action === 'revoke' ? 3 : 0);
  } else if (changeDuringRequest || readFails) {
    assert.equal(messages.length, 0, 'changed target or failed readback must not claim success');
    assert.equal(client.client, null);
  } else {
    assert.equal(messages.length, 1);
    assert.equal(client.client.client_id, 11);
  }
}

async function staleRead() {
  let client;
  const pending = [];
  function VueState(options) {
    client = Object.assign({}, options.data(), options.methods);
    client.loadGrades = () => Promise.resolve();
    return {$mount() { return this; }};
  }
  const AxiosState = {get(url) {
    return new Promise(resolve => pending.push({url, resolve}));
  }};
  const window = {};
  vm.runInNewContext(source, {window, document: {querySelector: () => ({})},
    Vue: VueState, Axios: AxiosState, comConfig: {}});
  window.onload();
  client.clientId = 11;
  const first = client.loadClient();
  client.clientId = 12;
  client.invalidateClient();
  const second = client.loadClient();
  pending[1].resolve({data: {status: 200, data: {client_id: 12, grade_id: null}}});
  assert.equal(await second, true);
  pending[0].resolve({data: {status: 200, data: {client_id: 11, grade_id: 3}}});
  assert.equal(await first, false);
  assert.equal(client.client.client_id, 12, 'late read for 11 must not replace 12');
}

async function toggleStatus() {
  let view, sent;
  function Vue(options) {
    view = Object.assign({}, options.data(), options.methods);
    view.loadGrades = async () => {};
    return {$mount() {}};
  }
  const window = {};
  const Axios = {put: async (url, body) => {sent = {url, body}; return {data:{status:200}};}};
  vm.runInNewContext(source, {window, document:{querySelector:()=>({})}, Vue, Axios, comConfig:{}});
  window.onload();
  for (const status of [0,1]) {
    view.confirmToggle({id:5, name:'Old grade', status, products:[{product_id:8,discount_percent:10}]});
    await view.saveToggle();
    assert.equal(sent.url, '/customer_grade/grade/5');
    assert.deepEqual(Object.keys(sent.body), ['status'], 'toggle must not overwrite another edit');
    assert.equal(sent.body.status, 1-status);
  }
}
async function confirmBatch() {
  let view;
  const writes = [], reads = [];
  function Vue(o) {
    view = Object.assign({activeGrades:[{id:5,name:'合作客户'}]},o.data(),o.methods);
    return {$mount() {}};
  }
  const window={}, Axios = {
    post: async (url, body) => {writes.push(body);return {data:{status:200,data:{count:2}}};},
    get: () => new Promise(resolve=>reads.push(ids=>resolve({data:{status:200,data:{ids}}})))
  };
  vm.runInNewContext(source,{window,document:{querySelector:()=>({})},Vue,Axios,comConfig:{}});
  window.onload();
  view.batchIds='1e2,8';view.batchGradeId=5;
  await view.batchApply(false);
  assert.equal(view.batchVisible,false);
  view.batchIds='10,20';
  await view.batchApply(false);
  assert.equal(writes.length,0);
  view.batchIds='2,3'; // the dialog snapshot remains authoritative
  await Promise.all([view.submitBatch(),view.submitBatch()]);
  assert.equal(writes.length,1);
  assert.equal(JSON.stringify(writes[0]),'{"client_ids":[10,20],"grade_id":5}');
  view.memberGradeId=1; const old=view.loadMembers(1);
  view.memberGradeId=2; const latest=view.loadMembers(1);
  reads[1]([10]); await latest;
  reads[0]([2]); await old;
  assert.deepEqual(view.memberIds,[10]);
}
Promise.all([
  confirmBatch(),
  toggleStatus(),
  scenario('assign', false, false, true), scenario('revoke', false, false, true),
  competingProvider(),
  staleRead(),
  scenario('assign', true, false), scenario('revoke', true, false),
  scenario('assign', false, true), scenario('revoke', false, true),
  scenario('assign', false, false), scenario('revoke', false, false)
]).then(() => console.log('Customer grade client interaction: PASS')).catch(error => {
  console.error(error); process.exitCode = 1;
});
