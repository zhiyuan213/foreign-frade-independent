const test=require('node:test');const assert=require('node:assert/strict');
const {createMonitor}=require('../mu-plugins/oz-sales-dashboard/live.js');
function setup({visible=true,focused=true,reply}={}) {
 const listeners={},winListeners={},timers=new Map();let seq=0,calls=0;
 const nodes=Object.fromEntries(['count','status','updated'].map(k=>[k,{textContent:''}]));
 const card={dataset:{},querySelector:s=>nodes[s.match(/data-live-(\w+)/)[1]]};
 const document={visibilityState:visible?'visible':'hidden',hasFocus:()=>focused,querySelector:()=>card,addEventListener:(k,f)=>listeners[k]=f};
 const window={navigator:{onLine:true},addEventListener:(k,f)=>winListeners[k]=f};
 const fetch=async(...args)=>{calls++;return reply?reply(...args):{ok:true,status:200,json:async()=>({success:true,data:{visitors:3,updated_at:'12:00:00'}})}};
 const monitor=createMonitor({document,window,fetch,config:{url:'/ajax',nonce:'n'},setTimeout:(f,ms)=>{assert.equal(ms,30000);timers.set(++seq,f);return seq},clearTimeout:id=>timers.delete(id)});
 return {monitor,nodes,card,timers,document,window,calls:()=>calls,visibility(v){document.visibilityState=v;listeners.visibilitychange()},focus(v){focused=v;winListeners[v?'focus':'blur']()},tick(){const [id,f]=timers.entries().next().value;timers.delete(id);f()}};
}
const settle=()=>new Promise(resolve=>setImmediate(resolve));
test('visible focused page refreshes immediately and then every30 seconds',async()=>{const h=setup();h.monitor.start();await settle();assert.equal(h.calls(),1);assert.equal(h.nodes.count.textContent,'3');assert.equal(h.timers.size,1);h.tick();await settle();assert.equal(h.calls(),2)});
test('hidden page makes no requests and resumes on visibility',async()=>{const h=setup({visible:false});h.monitor.start();await settle();assert.equal(h.calls(),0);h.visibility('visible');await settle();assert.equal(h.calls(),1);h.visibility('hidden');assert.equal(h.timers.size,0);assert.equal(h.card.dataset.state,'paused')});
test('window blur pauses, focus resumes without duplicate timers',async()=>{const h=setup();h.monitor.start();await settle();h.focus(false);assert.equal(h.timers.size,0);h.focus(true);h.focus(true);await settle();assert.equal(h.calls(),2);assert.equal(h.timers.size,1)});
test('hiding aborts pending request and late response does not render',async()=>{let release,signal;const h=setup({reply:(_url,opts)=>{signal=opts.signal;return new Promise(r=>release=r)}});h.monitor.start();h.visibility('hidden');assert.equal(signal.aborted,true);release({ok:true,json:async()=>({success:true,data:{visitors:99,updated_at:'late'}})});await settle();assert.notEqual(h.nodes.count.textContent,'99');assert.equal(h.timers.size,0)});
test('failure never changes last valid count to zero; keeps retrying while live',async()=>{let fail=false;const h=setup({reply:async()=>{if(fail)throw Error('offline');return {ok:true,json:async()=>({success:true,data:{visitors:4,updated_at:'12:01'}})}}});h.monitor.start();await settle();fail=true;h.tick();await settle();assert.equal(h.nodes.count.textContent,'4');assert.match(h.nodes.status.textContent,/失败/);assert.equal(h.timers.size,1)});
test('expired auth stops polling until reload',async()=>{const h=setup({reply:async()=>({ok:false,status:403})});h.monitor.start();await settle();assert.equal(h.timers.size,0);h.focus(false);h.focus(true);await settle();assert.equal(h.calls(),1);assert.match(h.nodes.status.textContent,/刷新页面/)});
