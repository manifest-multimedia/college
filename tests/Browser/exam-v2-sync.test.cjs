const {test} = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const source = fs.readFileSync('resources/views/livewire/online-examination-v2.blade.php', 'utf8');
const method = source.slice(source.indexOf('                async syncNow() {'), source.indexOf('                forceSyncNow() {')).trim().replace(/,$/, '').replace('@this.syncResponsesBatch', 'send');
function manager(send) {
    const syncNow = new Function('send', 'setTimeout', 'return ({' + method + '}).syncNow')(send, () => {});
    return {syncNow, pendingSync:{1:10}, responses:{1:10}, pendingSyncCount:1, isOnline:true, syncInFlight:false, updateAnsweredCount(){}, updateTrackerUI(){}, saveToLocalStorage(){}};
}
test('newer answer survives acknowledgement of older answer; overlapping sync blocked', async () => {
    let finish, calls = 0;
    const m = manager(() => { calls++; return new Promise(resolve => finish = resolve); });
    const first = m.syncNow();
    m.pendingSync[1] = 11;
    m.responses[1] = 11;
    await m.syncNow();
    assert.equal(calls, 1);
    finish({success:true,synced_count:1});
    await first;
    assert.equal(m.pendingSync[1], 11);
    assert.equal(m.responses[1], 11);
    assert.equal(m.pendingSyncCount, 1);
    assert.equal(m.syncInFlight, false);
});
test('partial acknowledgement retains pending answers', async () => {
    const m = manager(async () => ({success:true,synced_count:0}));
    await m.syncNow();
    assert.equal(m.pendingSync[1], 10);
    assert.equal(m.pendingSyncCount, 1);
    assert.equal(m.syncStatus, 'error');
});
test('complete acknowledgement clears pending answers', async () => {
    const m = manager(async () => ({success:true,synced_count:1}));
    await m.syncNow();
    assert.deepEqual(m.pendingSync, {});
    assert.equal(m.pendingSyncCount, 0);
});
test('offline sync retains pending answers', async () => {
    const m = manager(async () => {throw new Error('unexpected request');});
    m.isOnline = false;
    await m.syncNow();
    assert.equal(m.pendingSync[1], 10);
    assert.equal(m.syncStatus, 'offline');
});
