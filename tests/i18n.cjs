// Run with node tests/i18n.cjs. No third-party packages required.
const fs=require('node:fs');
const vm=require('node:vm');
const assert=require('node:assert/strict');
const read=file=>fs.readFileSync(__dirname+'/../src/'+file,'utf8');
const portal=read('public/assets/dashboard.js')+'\n'+read('public/assets/portal.js');
const html=read('views/portal.html');
const translations=read('public/assets/i18n.js');
const errors=['Accounts','Portal','Access'].map(name=>read('app/'+name+'.php')).join('\n');
const keys=[
  ...portal.matchAll(/\bt\('([^']+)'\)/g),
  ...html.matchAll(/data-(?:text|placeholder)="([^"]+)"/g),
  ...errors.matchAll(/new ApiError\('([^']+)'/g)
].map(m=>m[1]);

class Element {
  children=[];
  dataset={};
  classList={toggle(){}};
  append(...parts){this.children.push(...parts)}
  replaceChildren(...parts){this.children=parts}
  setAttribute(k,v){this[k]=v}
  before(){}
  add(){}
  querySelector(){return null}
  querySelectorAll(){return []}
  appendChild(el){this.append(el)}
  setAttributeNS(ns,k,v){this[k]=v}
  insertRow(){return new Element()}
  createTHead(){return new Element()}
  createTBody(){return new Element()}
  insertCell(){return new Element()}
}
const storage=new Map();
const switches=['en','zh'].map(lang=>Object.assign(new Element(),{dataset:{lang}}));
const elements=new Map();
const document={
  documentElement:{},
  querySelector(key){
    if(!elements.has(key))elements.set(key,new Element());
    return elements.get(key);
  },
  querySelectorAll:key=>key==='[data-lang]'?switches:[],
  addEventListener(){},
  createElementNS:(_,tag)=>Object.assign(new Element(),{tag}),
  activeElement:{isConnected:false},
  createElement:()=>new Element()
};
function boot(){
  const ctx=vm.createContext({
    document,AbortSignal,Option:class {},FormData:class { *[Symbol.iterator](){} },
    localStorage:{getItem:k=>storage.get(k),setItem:(k,v)=>storage.set(k,v)},
    fetch:async path=>({ok:true,json:async()=>path.endsWith('/grants')?
      {items:{patient_access:[],device_patients:[],device_viewers:[]}}:{items:[]}}),
    setTimeout:(cb,ms)=>setTimeout(cb,ms).unref(),clearTimeout
  });
  vm.runInContext(translations+'\n'+portal,ctx);
  return s=>vm.runInContext(s,ctx);
}
(async()=>{
  const run=boot();
  for(const key of keys)assert.ok(run('t('+JSON.stringify(key)+')'),key);
  assert.equal(run('locale'),'en');
  assert.equal(run('tabs.users'),'Accounts');
  await new Promise(resolve=>setImmediate(resolve));
  for(const role of ['admin','doctor','user']){
    await run("start({user:{role:'"+role+"',name:'Test'}})");
    for(const key of role==='admin'?run('Object.keys(tabs)'):['patients','devices']){
      await run("render('"+key+"')");
      assert.equal(run("$('#heading').textContent"),run('tabs[tab]'));
      assert.equal(run("$('#panel').children.at(-1).children[0]"),key==='dashboard'?'No records available for this view':'No records yet');
    }
  }
  await switches[1].onclick();
  assert.equal(run("$('#heading').textContent"),'监护设备');
  assert.equal(run("auditLabel('users.create')"),'账号管理 · 创建');
  assert.equal(boot()('locale'),'zh');
  await switches[0].onclick();
  assert.equal(boot()('locale'),'en');
  await dashboardTests(run);
  console.log('English and Chinese UI tests passed');
})().catch(e=>{console.error(e);process.exitCode=1});

async function dashboardTests(run) {
  await run(`
    const stamp=new Date().toISOString();
    const records=[{id:2,name:'B'},{id:1,name:'A',owner_id:1}];
    let heart=67;
    const row={measured_at:stamp,received_at:stamp,heart_rate_bpm:67,body_temp_c:36,
      systolic_mmhg:115,diastolic_mmhg:77,spo2_pct:97,ambient_temp_c:22,humidity_pct:42,device_id:3};
    const requests=[];
    async function fake(path) {
      requests.push(path);
      if(path==='patients')return {items:records};
      if(path==='devices')return {items:[{id:3,name:'D'}]};
      if(path.endsWith('/latest')) {
        const latest={};
        for(const [key,value] of Object.entries(row)) latest[key]={value,measured_at:stamp};
        latest.heart_rate_bpm.value=path.includes('/2/')?99:heart;
        return {latest};
      }
      return {items:[row],next_before:7};
    }
    api=fake;
    user={id:1,name:'A',role:'user'};
    translateLabels();
    function reading(){return $('#panel').children[2].children[0].children[1].children[0]}
    render('dashboard')
  `);
  assert.equal(run('board.patients'),1);
  assert.equal(run('reading()'),'67');
  await run('dashboardChange({metric:2})');
  assert.equal(run("$('#panel').children[3].children[2].children.filter(e=>e.tag==='polyline').length"),2);
  await run('dashboardChange({cursors:[7]})');
  assert.ok(run('requests.at(-1).includes("before=7")'));
  const previous=run(`
    let resume;
    api=path=>path==='patients'?new Promise(resolve=>resume=()=>resolve(fake(path))):fake(path);
    render('dashboard')
  `);
  assert.equal(run("$('#panel').children.length"),1);
  await run("api=fake;dashboardChange({patients:2})");
  run('resume()');
  await previous;
  assert.equal(run('reading()'),'99');
  await run('records.shift();dashboard(generation,true)');
  assert.equal(run("$('#panel').children.length"),1);
  await run("render('dashboard')");
  await run('heart=80;dashboard(generation,true)');
  assert.equal(run('reading()'),'80');
  await run("dashboardChange({source:'devices',metric:0})");
  assert.equal(run('reading()'),'22');
  assert.ok(run("requests.at(-1).includes('devices/3/environment')"));
  console.log('Dashboard populated, pagination, stale response, revocation and refresh tests passed');
}
