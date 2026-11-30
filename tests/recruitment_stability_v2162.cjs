const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');
const { setImmediate: tick } = require('node:timers/promises');

function deferred() {
  let resolve, reject;
  const promise = new Promise((done, fail) => { resolve = done; reject = fail; });
  return { promise, resolve, reject };
}

const run = { id:'fixture', name:'Saved analysis', status:'paused', summary:{total:650,checked:0,pending:650} };
const pending = Array.from({length:650}, (_, i) => 'candidate-' + i);
const detail = deferred();
const firstResults = deferred();
const checkpoint = deferred();
const requests = [];
const writes = [];
const nodes = new Map();
function node(id) {
  if (!nodes.has(id)) nodes.set(id, {textContent:'', style:{}, classList:{toggle(){}}, disabled:false});
  return nodes.get(id);
}
const openButton = {dataset:{recruitmentOpen:'fixture'}};
const location = new URL('https://fixture.invalid/ui-v2.html?view=admin&adminCategory=members&adminDetail=recruitment');
let heldRead = null;
let activeResults = 0, peakResults = 0;
let persisted = 0;
const timers = new Map();
let timerId = 0;
const context = {
  window: {
    location,
    setTimeout(callback, ms) { const id = ++timerId; timers.set(id, {callback, ms}); return id; },
    clearTimeout(id) { timers.delete(id); }
  },
  document: {readyState:'loading', addEventListener(){}, getElementById:node, querySelectorAll:()=>[openButton]},
  location, URL, AbortController, DOMException, setInterval, clearInterval,
  fetch: async (input, options) => {
    const params = new URL(input).searchParams;
    const action = params.get('action');
    const read = {action, candidates:params.get('candidates'), search:params.get('search')};
    requests.push(read);
    if (heldRead === action) {
      await new Promise((_, reject) => options.signal.addEventListener('abort', () => reject(new DOMException('Aborted','AbortError')), {once:true}));
    }
    let payload;
    if (action === 'detail') payload = {run: await detail.promise};
    else if (action === 'state') payload = {analyses:{items:[],page:1,pages:1,total:0}};
    else {
      activeResults++;
      peakResults = Math.max(peakResults, activeResults);
      if (requests.filter(item => item.action === 'results').length === 1) await firstResults.promise;
      activeResults--;
      payload = {results:{items:[],page:1,pages:1,total:0}};
    }
    return {ok:true, json:async()=>payload};
  }
};
context.window.P2K_TEAM_POINTS_CLIENT = { endpointRequest: async (_, options) => {
  writes.push(options);
  if (options.action === 'membership-batch') return {states:Object.fromEntries(pending.map(name => [name,'current']))};
  if (options.action === 'checkpoint') {
    await checkpoint.promise;
    persisted += options.body.results.length;
    return {run:{...run,status:'running',summary:{...run.summary,checked:persisted,pending:650-persisted}}};
  }
  return {run:{...run,summary:{...run.summary,checked:persisted,pending:650-persisted}}};
}};
context.window.P2K_API_CLIENT = {
  diagnostics:()=>({oauthBearerMode:true}),
  json:async()=>({}),
  processPriority:async(items, worker, {signal})=>{ for (const name of items) { if (signal.aborted) break; await worker(name); } }
};
const source = fs.readFileSync(path.join(__dirname,'../assets/js/pages/v2-11-0.js'),'utf8');
vm.runInNewContext(source.replace('  if(document.readyState===','  window.test={guarded,openAnalysis,server,loadResults,runScan,pauseScan,recordGatewayRate};\n  if(document.readyState==='),context);

async function check() {
  const {guarded,openAnalysis,server,loadResults,runScan,pauseScan} = context.window.test;
  const opening = guarded(()=>openAnalysis(run.id),{label:'Opening analysis…',openId:run.id});
  assert.equal(openButton.textContent,'Opening…');
  assert.equal(node('recruitmentStatus').textContent,'Opening analysis…');
  assert.equal(requests[0].candidates,null);
  detail.resolve(run);
  await opening;
  assert.equal(openButton.disabled,false,'Slow results do not hold the analysis controls');
  assert.equal(node('recruitmentDetailTitle').textContent,run.name);
  assert.equal(node('recruitmentLoadCandidates').hidden,false);
  node('recruitmentResultSearch').value = 'new filter';
  const results = loadResults();
  assert.equal(activeResults,1);
  firstResults.resolve();
  await results;
  assert.equal(peakResults,1);
  assert.equal(requests.at(-1).search,'new filter');

  heldRead = 'detail';
  const stuck = server('detail',{params:{id:run.id}});
  const timeout = [...timers.values()].find(timer => timer.ms === 15000);
  assert.ok(timeout);
  timeout.callback();
  await assert.rejects(stuck,/detail timed out/);
  heldRead = null;

  const scan = runScan({run:{...run,status:'running'},lease:'fixture',pending});
  await tick();
  assert.equal(writes.find(write => write.action === 'checkpoint').timeoutMs,25000);
  assert.match(node('recruitmentScanActivity').textContent,/Saving checkpoint · 0 saved/);
  pauseScan();
  assert.equal(node('recruitmentPause').textContent,'Pausing…');
  checkpoint.resolve();
  await scan;
  assert.equal(persisted,500);
  assert.match(node('recruitmentStatus').textContent,/Paused.*150 pending/);
  assert.equal(node('recruitmentScanActivity').textContent,'500 saved');
  console.log('PASS immediate opening status, metadata-first load, serial results, read timeout and checkpoint-aware pause');

  // A write can time out before its outcome is known. Only the server's
  // saved progress may be used to decide what will be checked on resume.
  const original = context.window.P2K_TEAM_POINTS_CLIENT.endpointRequest;
  context.window.P2K_TEAM_POINTS_CLIENT.endpointRequest = async (base, options) => {
    if (options.action === 'checkpoint') throw new Error('Synthetic timeout');
    return original(base, options);
  };
  await runScan({
    run:{...run,status:'running',summary:{...run.summary,checked:500,pending:150}},
    lease:'fixture',pending:pending.slice(500)
  });
  assert.match(node('recruitmentStatus').textContent,/Checkpoint save failed.*Saved checkpoints are retained/);
  assert.equal(node('recruitmentScanActivity').textContent,'500 saved');
  assert.equal(node('recruitmentStart').disabled,false);
  console.log('PASS failed checkpoint preserves the confirmed count and unlocks resume');

  let retries = 0;
  context.window.setTimeout = (callback, ms) => {
    if (ms === 500 || ms === 1000) { queueMicrotask(callback); return 0; }
    const id = ++timerId; timers.set(id,{callback,ms}); return id;
  };
  context.window.P2K_TEAM_POINTS_CLIENT.endpointRequest = async (base, options) => {
    if (options.action === 'checkpoint' && retries < 2) {
      retries++;
      throw Object.assign(new Error('Database busy'), {code:'RECRUITMENT_SQLITE_BUSY'});
    }
    return original(base,options);
  };
  await runScan({
    run:{...run,status:'running',summary:{...run.summary,checked:500,pending:150}},
    lease:'fixture',pending:pending.slice(500)
  });
  assert.equal(retries,2);
  assert.equal(persisted,650);
  console.log('PASS transient SQLite contention retries the same checkpoint');

  const telemetry = {gatewaySamples:[],gatewayStart:null};
  const sample = (count, at) => context.window.test.recordGatewayRate(telemetry, count, at);
  assert.equal(sample(1000, 0).rolling, null);
  assert.equal(sample(1020, 1000).rolling, 20);
  assert.equal(sample(1300, 30000).average, 10);
  const mixed = sample(1900, 31000);
  assert.equal(mixed.rolling, 880 / 30);
  assert.equal(mixed.average, 900 / 31);
  assert.equal(sample(0, 32000).average, null, 'A reset starts a new measurement');
  assert.equal(sample(0, 33000).rolling, 0, 'Idle gateway has measured zero throughput');
  assert.equal(sample(undefined, 34000), null);
  console.log('PASS rolling and acquisition-run gateway throughput across batches and counter reset');
}

check().catch(error => { console.error(error); process.exitCode = 1; });
