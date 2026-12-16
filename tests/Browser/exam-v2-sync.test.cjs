const {test} = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const source = fs.readFileSync('resources/views/livewire/online-examination-v2.blade.php', 'utf8');
const method = source.slice(source.indexOf('                async syncNow('), source.indexOf('                forceSyncNow() {')).trim().replace(/,$/, '').replace('@this.syncResponsesBatch', 'preview');
function reply(result, status = 200) {
    return {ok: status === 200, status, json: async () => result};
}
function manager(fetch) {
    const syncNow = new Function('fetch', 'preview', 'queueMicrotask', 'return ({' + method + '}).syncNow')(fetch, () => {throw new Error('unexpected preview');}, () => {});
    return {syncNow, pendingSync:{1:10}, responses:{1:10}, pendingSyncCount:1, isOnline:true, syncInFlight:false, writable:true, syncRevision:0, retryBatch:null, savedCount:0, answerUrl:'/exam-sessions/1/answers', csrfToken:'test', updateAnsweredCount(){}, saveToLocalStorage(){},
        retryTimers:{}, nextSyncAt:0, nextSubmissionAt:0, syncFailures:0, submissionFailures:0, scheduled:[],
        retryLater(kind){this.scheduled.push(kind);},
        async requestJson(url, payload){const response=await fetch(url,{body:JSON.stringify(payload)});return {response,result:await response.json()};}};
}

test('monitoring snapshots contain counts only and do not double count retry batches', () => {
    const method = source.slice(source.indexOf('                monitoringSnapshot()'), source.indexOf('                // Initialization')).trim().replace(/,$/,'');
    const snapshot = new Function('return ({'+method+'}).monitoringSnapshot')();
    const m=manager(()=>{throw new Error('must not make separate request');});
    Object.assign(m,{responses:{1:10,2:20,3:null},pendingSync:{1:10,3:null},retryBatch:{answers:{1:10,2:20}},syncRevision:3,syncStatus:'pending',storageUnavailable:false});
    assert.deepEqual(snapshot.call(m),{answered_count:2,pending_count:3,revision:3,sync_status:'pending',storage_unavailable:false});
    m.syncBlocked=true;
    assert.equal(snapshot.call(m).sync_status,'blocked');
    m.isPreview=true;
    assert.equal(snapshot.call(m),null);
});
test('newer selection survives acknowledgement of older answer; overlapping sync blocked', async () => {
    let finish, calls = 0;
    const m = manager(() => { calls++; return new Promise(resolve => finish = resolve); });
    const first = m.syncNow();
    m.pendingSync[1] = 11;
    m.responses[1] = 11;
    await m.syncNow();
    assert.equal(calls, 1);
    finish(reply({success:true,synced_count:1,revision:1,saved_count:1}));
    await first;
    assert.equal(m.pendingSync[1], 11);
    assert.equal(m.responses[1], 11);
    assert.equal(m.pendingSyncCount, 1);
    assert.equal(m.syncInFlight, false);
    assert.equal(m.savedCount, 1);
});
test('partial acknowledgement retains exact pending batch', async () => {
    const m = manager(async () => reply({success:true,synced_count:0,revision:1,saved_count:0}));
    await m.syncNow();
    assert.equal(m.pendingSync[1], 10);
    assert.equal(m.pendingSyncCount, 1);
    assert.equal(m.syncStatus, 'error');
    assert.deepEqual(m.retryBatch, {revision:1, answers:{1:10}});
});
test('complete acknowledgement clears pending answers and uses server count', async () => {
    const m = manager(async () => reply({success:true,synced_count:1,revision:1,saved_count:4}));
    assert.equal(await m.syncNow(), true);
    assert.deepEqual(m.pendingSync, {});
    assert.equal(m.pendingSyncCount, 0);
    assert.equal(m.savedCount, 4);
    assert.equal(m.retryBatch, null);
});
test('offline sync retains pending answers', async () => {
    const m = manager(async () => {throw new Error('unexpected request');});
    m.isOnline = false;
    await m.syncNow();
    assert.equal(m.pendingSync[1], 10);
    assert.equal(m.syncStatus, 'offline');
});
test('lost acknowledgement retries identical payload, then syncs newer change', async () => {
    const sent = [];
    const m = manager(async (_, request) => {
        sent.push(JSON.parse(request.body));
        if (sent.length === 1) throw new Error('lost response');
        return reply({success:true,synced_count:1,revision:sent.at(-1).revision,saved_count:1});
    });
    assert.equal(await m.syncNow(), false);
    assert.deepEqual(m.scheduled, ['sync']);
    m.pendingSync[1] = 11;
    assert.equal(await m.syncNow(), true);
    assert.deepEqual(sent[0], sent[1]);
    assert.equal(m.pendingSync[1], 11);
    assert.equal(await m.syncNow(), true);
    assert.deepEqual(sent[2], {revision:2,answers:{1:11}});
    assert.equal(m.pendingSyncCount, 0);
});
test('authorization or revision conflict blocks further automatic writes', async () => {
    let calls = 0;
    const m = manager(async () => {calls++; return reply({}, 409);});
    assert.equal(await m.syncNow(), false);
    assert.equal(await m.syncNow(), false);
    assert.equal(calls, 1);
    assert.equal(m.syncBlocked, true);
    assert.equal(m.pendingSyncCount, 1);
});

const submissionMethod = source.slice(source.indexOf('                async submitWithSync('), source.indexOf('                async syncNow(')).trim().replace(/,$/, '').replace("@this.call('submitExam')", 'preview()');
function submissionManager(fetch) {
    const m = manager(fetch);
    const alerts = [], routes = [];
    const document = {getElementById:() => null, querySelectorAll:() => []};
    const bootstrap = {Modal:{getInstance:()=>null}};
    const window = {location:{assign:path=>routes.push(path)}};
    const submitWithSync = new Function('fetch', 'preview', 'document', 'bootstrap', 'window', 'alert', 'return ({' + submissionMethod + '}).submitWithSync')(fetch, ()=>{throw new Error('unexpected preview')}, document, bootstrap, window, msg=>alerts.push(msg));
    return Object.assign(m, {submitWithSync, finalRequest:null, submitting:false, expired:false, routes, alerts,
        submissionUrl:'/exam-sessions/1/submit', loginUrl:'/take-exam', cleared:0, clearLocalStorage(){this.cleared++;}});
}
test('final request sends remaining changes and full snapshot together, then redirects only on receipt', async () => {
    const sent = [];
    const m = submissionManager(async (url, request) => {sent.push([url,JSON.parse(request.body)]); return reply({success:true,reference:'receipt-1',saved_count:1,review_required:false});});
    m.responses[2] = null;
    await m.submitWithSync();
    assert.deepEqual(sent, [['/exam-sessions/1/submit',{revision:0,automatic:false,snapshot:{1:10,2:null},changes:{1:10}}]]);
    assert.equal(m.cleared, 1);
    assert.deepEqual(m.routes, ['/take-exam']);
});
test('lost final acknowledgement preserves exact retry and prevents background writes', async () => {
    const sent = [];
    const m = submissionManager(async (url, request) => {sent.push([url, JSON.parse(request.body)]); if(sent.length===1) throw new Error('lost final receipt'); return reply({success:true,reference:'receipt-1',saved_count:1,review_required:false});});
    await m.submitWithSync();
    assert.equal(m.cleared, 0);
    assert.deepEqual(m.routes, []);
    assert.ok(m.finalRequest);
    assert.deepEqual(m.scheduled, ['submission']);
    assert.equal(await m.syncNow(), false);
    await m.submitWithSync();
    assert.deepEqual(sent[0], sent[1]);
    assert.equal(m.cleared, 1);
    assert.deepEqual(m.routes, ['/take-exam']);
});
test('late mismatch receipt preserves local evidence after server confirmation', async () => {
    const m = submissionManager(async () => reply({success:true,reference:'receipt-2',saved_count:0,review_required:true}));
    await m.submitWithSync(true);
    assert.equal(m.cleared, 0);
    assert.deepEqual(m.routes, ['/take-exam']);
    assert.ok(m.expired);
});
test('offline and rejected submissions do not redirect or discard answers', async () => {
    let calls = 0;
    const m = submissionManager(async () => {calls++; return reply({success:false,message:'conflict'},409);});
    m.isOnline = false;
    await m.submitWithSync();
    assert.equal(calls, 0);
    m.isOnline = true;
    await m.submitWithSync();
    assert.equal(calls, 1);
    assert.equal(m.cleared, 0);
    assert.deepEqual(m.routes, []);
    assert.equal(m.pendingSync[1], 10);
});
test('early timer rejection allows continued editing without discarding pending answers', async () => {
    const m = submissionManager(async () => reply({success:false,code:'exam_not_expired',message:'More time remains'},409));
    await m.submitWithSync(true);
    assert.equal(m.expired, false);
    assert.equal(m.finalRequest, null);
    assert.equal(m.writable, true);
    assert.equal(m.pendingSync[1], 10);
    assert.deepEqual(m.routes, []);
});

test('backoff blocks new answer requests even when more selections arrive', async () => {
    let calls = 0;
    const m = manager(async () => {calls++; throw new Error('network down');});
    await m.syncNow();
    m.nextSyncAt = Date.now() + 10000;
    m.pendingSync[2] = 12;
    m.pendingSyncCount = 2;
    assert.equal(await m.syncNow(), false);
    assert.equal(calls, 1);
    assert.deepEqual(m.pendingSync, {1:10,2:12});
});

test('retry scheduling uses bounded exponential backoff with jitter and one timeout', () => {
    const code = source.slice(source.indexOf('                retryLater(kind)'), source.indexOf('                setupAutoSync()')).trim().replace(/,$/, '');
    let now = 1000, id = 0;
    const active = new Map();
    const retryLater = new Function('Date','Math','setTimeout','clearTimeout','return ({'+code+'}).retryLater')(
        {now:()=>now}, {min:Math.min, floor:Math.floor, random:()=>0.5},
        (callback, delay)=>{active.set(++id,{callback,delay});return id;}, key=>active.delete(key));
    const m = {retryLater, syncFailures:0, submissionFailures:0, retryTimers:{}, isOnline:true, syncNow(){}};
    m.retryLater('sync');
    assert.equal(m.nextSyncAt, 8500);
    assert.equal(active.size, 1);
    m.retryLater('sync');
    assert.equal(m.nextSyncAt, 13500);
    assert.equal(active.size, 1);
    for(let i=0;i<8;i++) m.retryLater('sync');
    assert.equal(m.nextSyncAt, 63500);
    assert.equal(active.size, 1);
});
