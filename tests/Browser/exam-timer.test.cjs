const {test} = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const vm = require('node:vm');

const source = fs.readFileSync('public/js/services/ExamTimerService.js', 'utf8');
const epoch = Date.parse('2026-12-16T09:00:00Z');

// Deterministic browser clock and network, without production traffic.
function harness({endMs = 120000, random = 0.5, config = {}, respond} = {}) {
    let time = 0, nextId = 0, submissions = 0, extraTime = 0;
    const tasks = new Map(), calls = [], events = [];
    const timerElement = {innerHTML:'', classList:{add(){}, remove(){}}};
    const schedule = (fn, delay, interval = 0) => {
        const id = ++nextId;
        tasks.set(id, {fn, due:time+delay, interval});
        return id;
    };
    const clear = id => tasks.delete(id);
    const iso = ms => new Date(epoch + ms).toISOString();
    const reply = ({active = time < endMs, end = endMs, status = 200, extra = 0} = {}) => ({
        ok: status === 200, status, json: async () => ({isActive:active, serverTimeIso:iso(time), endTimeIso:iso(end), hasExtraTime:extra>0, extraTimeMinutes:extra})
    });
    const window = {dispatchEvent:event=>events.push(event.type), ExamClock:class {
        constructor(){this.offset=0;}
        sync(serverTime){this.offset=Date.parse(serverTime)-epoch-time;}
        now(){return epoch+time+this.offset;}
        date(){return new Date(this.now());}
    }};
    const context = vm.createContext({window, console:{log(){},error(){}}, Date, AbortController, CustomEvent:class {constructor(type){this.type=type;}},
        Math:Object.assign(Object.create(Math),{random:()=>random}),
        document:{getElementById:id=>id==='exam-countdown-timer'?timerElement:null, querySelector:()=>null},
        setTimeout:(fn,ms)=>schedule(fn,ms), clearTimeout:clear,
        setInterval:(fn,ms)=>schedule(fn,ms,ms), clearInterval:clear,
        fetch:(url,options)=>{calls.push({time,url,options});return respond ? respond({time,options,reply,calls}) : Promise.resolve(reply());}
    });
    vm.runInContext(source, context);
    const timer = new window.ExamTimerService({examSessionId:17, serverTimeIso:iso(0), endTimeIso:iso(endMs),
        submitCallback:()=>submissions++, extraTimeCallback:()=>extraTime++, ...config});
    timer.showNotification = () => {};
    async function flush(){for(let i=0;i<12;i++) await Promise.resolve();}
    async function advance(ms){
        const target=time+ms;
        while(true){
            const upcoming=[...tasks.entries()].filter(([,t])=>t.due<=target).sort((a,b)=>a[1].due-b[1].due||a[0]-b[0])[0];
            if(!upcoming)break;
            const [id,t]=upcoming;time=t.due;
            if(t.interval)t.due+=t.interval;else tasks.delete(id);
            t.fn();await flush();
        }
        time=target;await flush();
    }
    return {timer,calls,events,advance,flush,reply,timerElement, get submissions(){return submissions;},get extraTime(){return extraTime;},get pending(){return tasks.size;}};
}

test('initial and normal polling are staggered instead of synchronized', async () => {
    const h=harness();
    await h.advance(7499);assert.equal(h.calls.length,0);
    await h.advance(1);assert.equal(h.calls.length,1);
    await h.advance(52499);assert.equal(h.calls.length,1);
    await h.advance(1);assert.equal(h.calls.length,2);
    assert.equal(h.calls[1].time-h.calls[0].time,52500);
});

test('progress travels on the existing jittered status requests without a separate heartbeat', async () => {
    const h=harness({config:{endpoints:{checkStatus:'/exam-sessions/17/timer-status'},progressProvider:()=>({answered_count:120,pending_count:55,revision:4,sync_status:'pending',storage_unavailable:false})}});
    await h.advance(60000);
    assert.equal(h.calls.length,2);
    for (const call of h.calls) {
        assert.equal(call.url,'/exam-sessions/17/timer-status');
        assert.equal(JSON.parse(call.options.body).progress.pending_count,55);
    }
});

test('optional monitoring fallback preserves legacy timer status and does not send progress again', async () => {
    const h=harness({config:{endpoints:{checkStatus:'/exam-sessions/17/timer-status'},progressProvider:()=>({pending_count:1})},
        respond:({calls,reply})=>Promise.resolve(calls.length===1?reply({status:419}):reply())});
    await h.advance(60000);
    assert.equal(h.calls.length,3);
    assert.equal(h.calls[1].url,'/api/exam-timer/status');
    assert.deepEqual(JSON.parse(h.calls[1].options.body),{exam_session_id:17});
    assert.equal(h.calls[2].url,'/api/exam-timer/status');
    assert.equal(JSON.parse(h.calls[2].options.body).progress,undefined);
});

test('one outstanding expiry check is shared across every countdown tick and only one submission fires', async () => {
    let resolve;
    const h=harness({endMs:1000,respond:({reply})=>new Promise(r=>{resolve=()=>r(reply());})});
    await h.advance(8499);assert.equal(h.calls.length,0);
    assert.ok(h.events.includes('exam-timer-awaiting-confirmation'));
    await h.advance(1);assert.equal(h.calls.length,1);
    const first=h.timer.sync();assert.equal(h.timer.sync(),first);
    await h.advance(10000);assert.equal(h.calls.length,1);assert.equal(h.submissions,0);
    resolve();await h.flush();
    assert.equal(h.submissions,1);assert.equal(h.timer.hasSubmitted,true);
    assert.equal(h.pending,0);
    await h.advance(120000);assert.equal(h.calls.length,1);assert.equal(h.submissions,1);
});

test('server rejection of a confirmed expiry can resume an extended timer', async () => {
    let extended = false;
    const h = harness({endMs:1000, config:{pollJitter:0,expiryJitter:0}, respond:({reply})=>Promise.resolve(extended ? reply({active:true,end:121000,extra:2}) : reply())});
    await h.advance(1000);
    assert.equal(h.submissions,1);
    extended = true;
    h.timer.resumeAfterRejectedExpiration();
    await h.advance(1000);
    assert.equal(h.timer.hasSubmitted,false);
    assert.equal(h.timer.isTimerRunning,true);
    assert.ok(h.timer.timeLeft > 0);
    assert.equal(h.events.at(-1),'exam-timer-active');
    assert.equal(h.submissions,1);
});

test('an expired local countdown with failed responses backs off and cannot submit on its own', async () => {
    const h=harness({endMs:1000, config:{pollJitter:0,expiryJitter:0},respond:({calls,reply})=>
        calls.length<3 ? Promise.reject(new Error('network unavailable')) : Promise.resolve(reply())});
    // Initial page sync at zero fails; its scheduled retry must not be replaced by expiry ticks.
    await h.advance(9999);assert.equal(h.calls.length,1);assert.equal(h.submissions,0);
    await h.advance(1);assert.equal(h.calls.length,2);assert.equal(h.submissions,0);
    await h.advance(19999);assert.equal(h.calls.length,2);
    await h.advance(1);assert.equal(h.calls.length,3);assert.equal(h.submissions,1);
    assert.equal(h.pending,0);
});

test('a hung request is aborted and retried only after backoff', async () => {
    let aborted=0;
    const h=harness({endMs:1000, config:{pollJitter:0,expiryJitter:0},respond:({options,calls,reply})=>{
        if(calls.length>1)return Promise.resolve(reply());
        return new Promise((_,reject)=>options.signal.addEventListener('abort',()=>{aborted++;reject(new Error('aborted'));},{once:true}));
    }});
    await h.advance(14999);assert.equal(h.calls.length,1);assert.equal(aborted,0);
    await h.advance(1);assert.equal(aborted,1);assert.equal(h.submissions,0);
    await h.advance(9999);assert.equal(h.calls.length,1);
    await h.advance(1);assert.equal(h.calls.length,2);assert.equal(h.submissions,1);
});

test('server-granted extra time wins over the expired browser clock', async () => {
    const h=harness({endMs:1000,respond:({reply})=>Promise.resolve(reply({active:true,end:61000,extra:1}))});
    await h.advance(8500);
    assert.equal(h.submissions,0);assert.equal(h.extraTime,1);
    assert.equal(h.timer.isTimerRunning,true);assert.equal(h.timer.expiryPending,false);
    assert.equal(Date.parse(h.timer.endTimeIso),epoch+61000);
});

test('malformed or inconsistent server status does not trigger auto-submission', async () => {
    const h=harness({endMs:1000,respond:({reply})=>Promise.resolve(reply({active:false,end:90000}))});
    await h.advance(8500);
    assert.equal(h.submissions,0);assert.equal(h.timer.failedSyncs,1);assert.equal(h.timer.isTimerRunning,true);
});

test('preview never contacts the real timer endpoint or submits a real exam', async () => {
    const h=harness({endMs:1000,config:{preview:true}});
    await h.advance(120000);assert.equal(h.calls.length,0);assert.equal(h.submissions,0);assert.equal(h.pending,0);
});

test('a stopped timer cancels pending polls and an in-flight request', async () => {
    let aborted=0;
    const h=harness({config:{pollJitter:0},respond:({options})=>new Promise((_,reject)=>options.signal.addEventListener('abort',()=>{aborted++;reject(new Error('aborted'));},{once:true}))});
    await h.advance(0);assert.equal(h.calls.length,1);
    h.timer.stop();await h.flush();
    await h.advance(120000);assert.equal(aborted,1);assert.equal(h.calls.length,1);assert.equal(h.pending,0);
});

test('500 simulated candidates expiring together spread confirmation requests across 15 seconds', async () => {
    const seconds=new Map();let submitted=0;
    for(let i=0;i<500;i++){
        const h=harness({endMs:1000,random:(i+0.5)/500});
        await h.advance(17000);
        assert.equal(h.submissions,1);
        const confirmation=h.calls.at(-1);
        const second=Math.floor(confirmation.time/1000);
        seconds.set(second,(seconds.get(second)||0)+1);submitted+=h.submissions;
    }
    assert.equal(submitted,500);assert.equal(seconds.size,15);
    assert.ok(Math.max(...seconds.values())<=34);
});
