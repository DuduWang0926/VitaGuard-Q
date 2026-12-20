'use strict';
const $ = s => document.querySelector(s);
let roles,tabs;
function translateLabels() {
  translatePage();
  roles={admin:t('管理员'),doctor:t('医生'),user:t('使用者')};
  tabs={dashboard:t('监护看板'),users:t('账号管理'), patients:t('医疗档案'),devices:t('监护设备'),patient_access:t('档案授权'),device_patients:t('设备绑定'),device_viewers:t('环境授权'),audit:t('操作记录')};
  const toggle=$('#signin .reveal');
  if(toggle)toggle.textContent=$('#signin input[name=password]').type==='password'?t('显示密码'):t('隐藏密码');
}
let csrf, user, tab, timer, generation=0;

function notice(text) {
  clearTimeout(timer);
  $('#notice').textContent=text;
  $('#notice').hidden=false;
  timer=setTimeout(()=>$('#notice').hidden=true,4500);
}
async function api(path,data,auto=false) {
  const response=await fetch('/api/v1/'+path, data ? {
    method:'POST',headers:{'Content-Type':'application/json','X-CSRF-Token':csrf}, body:JSON.stringify(data)
  } : {headers:auto?{'X-Auto-Refresh':'1'}:{},signal:AbortSignal.timeout(12000)});
  const result=await response.json();
  if(!response.ok) {
    if(response.status===401 && user) location.reload();
    throw Error(Object.hasOwn(english,result.error)?t(result.error):t('请求失败'));
  }
  return result;
}
function node(tag,text,attrs={}) {
  const el=document.createElement(tag);
  if(text!==null) el.textContent=text;
  return Object.assign(el,attrs);
}
async function run(btn,task) {
  btn.disabled=true;
  try { await task(); } catch(e) { notice(e instanceof TypeError || e instanceof SyntaxError?t('网络连接失败，请重试'):e.message); }
  finally { btn.disabled=false; }
}
function button(label,task) {
  const btn=node('button',label,{type:'button'});
  btn.onclick=()=>run(btn,task);
  return btn;
}
function reveal(input) {
  const toggle=button(t('显示密码'),()=>{
    input.type=input.type==='password'?'text':'password';
    toggle.textContent=input.type==='password'?t('显示密码'):t('隐藏密码');
  });
  toggle.className='reveal';
  input.before(toggle);
}
function actions(u) {
  if(u.id===user.id)return t('当前账号');
  const box=node('div',null,{className:'actions'});
  function command(label,action,message) {
    const b=button(label,async()=>{
      if(message&&!confirm(u.username+t('：')+message))return;
      const result=await api('admin/users',{id:u.id,action});
      if(result.temporary) {
        showSecret(result.temporary);
      } else notice(t('已保存'));
      await render(tab);
    });
    if(action==='delete') b.className='danger';
    box.append(b);
  }
  command(u.active?t('停用'):t('启用'),u.active?'disable':'enable');
  command(t('强制改密'),'force',t('将退出所有会话，下次登录须用原密码登录并修改。继续吗？'));
  command(t('重置密码'),'reset',t('原密码将失效，并生成一次展示的临时密码。继续吗？'));
  command(t('删除'),'delete',t('将删除账号并撤销其查看权限，同时归档本人档案、撤销该档案的授权与设备绑定，保留历史记录。确认删除？'));
  return box;
}
function showSecret(value,device=false) {
  const dialog=$('#secret');
  dialog.querySelector('h2').textContent=device?t('设备密钥'):t('临时密码');
  dialog.querySelector('p').textContent=device?t('仅显示一次，请安全保存到对应机器人。更换后旧密钥立即失效。'):t('仅在此处显示一次。请安全交给账号本人，登录后必须修改。');
  dialog.querySelector('code').textContent=value;
  dialog.onclose=()=>dialog.querySelector('code').textContent='';
  dialog.showModal();
}
function resourceActions(key,r) {
  const device=key==='devices';
  const id=r.id;
  const box=node('div',null,{className:'actions'});
  box.append(button(t('重命名'),()=>{
    const name=prompt(device?t('设备名称'):t('档案名'),r.name);
    if(name!==null && name!==r.name)return save(key,{action:'rename',id,name});
  }));
  if(device) {
    box.append(button(r.has_key?t('更换密钥'):t('生成密钥'),async()=>{
      if(r.has_key&&!confirm(t('更换后旧密钥立即失效。继续吗？')))return;
      const result=await api('admin/devices',{id,action:'rotate_key'});
      showSecret(result.temporary,true);
      await render(key);
    }));
    if(r.has_key)box.append(button(t('吊销密钥'),()=>{
      if(confirm(t('确认吊销此设备的密钥？')))return save(key,{action:'revoke_key',id});
    }));
  }
  const remove=button(t('删除'),()=>{
    const effect=device?t('密钥、档案绑定和环境授权将失效。'):t('该档案将被归档，查看权限及设备绑定将撤销。关联账号仍可登录。');
    if(confirm(t('确认删除「')+r.name+t('」 #')+id+t('？')+effect))return save(key,{action:'delete',id});
  });
  remove.className='danger';
  box.append(remove);
  return box;
}
function passwordPage() {
  generation++;
  tab='password';
  $('#heading').textContent=user.must_change?t('请先修改密码'):t('修改密码');
  const f=node('form',null,{className:'card'});
  for(const [name,title] of [['current',t('当前密码')],['password',t('新密码（10–128 位）')],['repeat',t('确认新密码')]]) {
    const label=node('label',title);
    const input=node('input',null,{type:'password',name,required:true,maxLength:128,autocomplete:name==='current'?'current-password':'new-password'});
    label.append(input);
    reveal(input);
    f.append(label);
  }
  const submit=node('button',t('保存新密码'));
  f.append(submit);
  f.onsubmit=e=>{
    e.preventDefault();
    run(submit,async()=>{
      const {current,password,repeat}=Object.fromEntries(new FormData(f));
      if(password!==repeat)throw Error(t('两次新密码输入不一致'));
      const session=await api('auth/password',{current,password});
      notice(t('密码已修改'));
      await start(session);
    });
  };
  $('#panel').replaceChildren(f);
}
function table(headers,rows) {
  const card=node('div',null,{className:'card'});
  const grid=node('table',null);
  const head=grid.createTHead().insertRow();
  const body=grid.createTBody();
  headers.forEach(h=>head.append(node('th',h)));
  for(const row of rows) {
    const tr=body.insertRow();
    row.forEach(v=>tr.insertCell().append(v));
  }
  card.append(rows.length?grid:t('暂无记录'));
  $('#panel').append(card);
}
function form(path,fields,extra={}) {
  const f=node('form',null,{className:'card'});
  for(const [name,title,options] of fields) {
    const label=node('label',title);
    const el=node(options?'select':'input',null,{name,required:true});
    if(options) {
      el.add(new Option(t('请选择'),''));
      for(const [key,val] of Object.entries(options)) el.add(new Option(val,key));
    } else if(name==='password') {
      Object.assign(el,{type:'password',minLength:10,maxLength:128,autocomplete:'new-password',placeholder:t('10–128 位')});
    } else if(name==='username') {
      Object.assign(el,{pattern:'[a-zA-Z0-9_.\\-]{3,48}',placeholder:t('字母、数字、_ . -'),title:t('3–48 位字母、数字、下划线、点或短横线')});
    } else el.maxLength=80;
    label.append(el);
    if(name==='password')reveal(el);
    f.append(label);
  }
  const submit=node('button',path==='grants'?t('建立关联'):t('新增'));
  f.append(submit);
  f.onsubmit=e=>{
    e.preventDefault();
    run(submit,()=>save(path,{...Object.fromEntries(new FormData(f)),...extra}));
  };
  $('#panel').append(f);
}
async function save(path,data) {
  await api('admin/'+path,data);
  notice(t('已保存'));
  await render(tab);
}
const list=async path=>(await api(path)).items;
async function render(key) {
  const seq=++generation;
  tab=key;
  $('#panel').replaceChildren();
  $('#heading').textContent=tabs[key];
  for(const b of $('nav').children) b.classList.toggle('active',b.textContent===tabs[key]);
  if(key==='dashboard')return dashboard(seq);
  if(key==='users') {
    const users=await list('admin/users');
    if(seq!==generation)return;
    form('users',[['name',t('姓名')],['username',t('登录账号')],['role',t('角色'),roles],['password',t('初始密码')]]);
    table([t('姓名'),t('账号'),t('角色'),t('状态'),t('操作')],users.map(u=>[u.name,u.username,roles[u.role],!u.active?t('已停用'):u.must_change?t('待改密'):t('正常'),actions(u)]));
  } else if(key==='patients'||key==='devices') {
    const items=await list(key);
    if(seq!==generation)return;
    const label=key==='patients'?t('档案名'):t('设备名称');
    const admin=user.role==='admin';
    if(admin) form(key,[['name',label]]);
    const headers=[t('编号'),label];
    if(admin && key==='devices') headers.push(t('设备 ID'),t('密钥状态'),t('最近上报 (UTC)'));
    headers.push(t('操作'));
    table(headers,items.map(r=>{
      const row=[r.id,r.name+(r.owner_id===user.id?t('（本人）'):'')];
      if(admin && key==='devices')row.push(r.device_uid,r.has_key?t('已生成'):t('未配置'),r.last_seen_at?.slice(0,19)??t('暂无上报'));
      const actions=admin?resourceActions(key,r):box('actions');
      actions.prepend(button(t('查看读数'),()=>dashboardChange({source:key,[key]:r.id,metric:0})));
      row.push(actions);
      return row;
    }));
  } else if(key==='audit') {
    const logs=await list('admin/audit');
    if(seq!==generation)return;
    table([t('时间 (UTC)'),t('账号 ID'),t('操作'),t('对象 ID')],logs.map(r=>[r.created_at,r.actor_id,auditLabel(r.action),r.target_id||t('列表')]));
  } else {
    const [users,patients,devices,links]=await Promise.all(['admin/users','patients','devices','admin/grants'].map(list));
    if(seq!==generation)return;
    const names=rows=>Object.fromEntries(rows.map(r=>[r.id,r.username?
      r.name+' · '+roles[r.role]+' ('+r.username+')':r.name+' #'+r.id]));
    const a=names(users),p=names(patients),d=names(devices);
    const binding=key==='device_patients', env=key==='device_viewers';
    const left=binding?'device_id':'user_id',right=env?'device_id':'patient_id';
    const first=binding?t('设备'):t('账号'),second=env?t('设备'):t('医疗档案');
    form('grants',[[left,first,binding?d:names(users.filter(u=>u.active&&u.role!=='admin'))],[right,second,env?d:p]],{type:key});
    table([first,second,t('操作')],links[key].map(r=>[(binding?d:a)[r[left]],(env?d:p)[r[right]],
      r.relation==='self'?t('本人'):button(t('撤销'),()=>save('grants',{type:key,id:r.id,action:'revoke'}))]));
  }
}
async function start(session,keepTab) {
  ({csrf,user}=session);
  $('#login').hidden=!!user;
  $('#home').hidden=!user;
  if(!user)return;
  $('#identity').replaceChildren(user.name+' · '+roles[user.role], button(t('退出'),async()=>{
    await api('auth/logout',{});
    location.reload();
  }));
  if(user.must_change) {
    $('nav').replaceChildren();
    return passwordPage();
  }
  $('#identity').append(button(t('修改密码'),passwordPage));
  const keys=user.role==='admin'?Object.keys(tabs):['dashboard','patients','devices'];
  $('nav').replaceChildren(...keys.map(k=>button(tabs[k],()=>render(k))));
  if(keepTab==='password')return passwordPage();
  await render(keys.includes(keepTab)?keepTab:keys[0]);
}
translateLabels();
reveal($('#signin input[type=password]'));

for(const switcher of document.querySelectorAll('[data-lang]')) {
  switcher.onclick=()=>run(switcher,async()=>{
    if(locale===switcher.dataset.lang)return;
    locale=switcher.dataset.lang;
    try { localStorage.setItem('vitaguard.locale',locale); } catch {}
    $('#notice').hidden=true;
    translateLabels();
    if(!user)return;
    // Rebuild only the current view. Keep drafts in memory, never in browser storage.
    const form=$('#panel form');
    const draft=form?new FormData(form):null;
    const current=tab;
    await start({csrf,user},current);
    const next=$('#panel form');
    if(draft && next && current===tab) {
      for(const [name,value] of draft) {
        const input=next.elements.namedItem(name);
        if(input)input.value=value;
      }
    }
  });
}
document.addEventListener('invalid',event=>{
  const input=event.target;
  if(input.validity.valueMissing)input.setCustomValidity(t('请填写此项'));
  else if(input.validity.tooShort)input.setCustomValidity(t('10–128 位'));
  else input.setCustomValidity(input.title||t('请检查输入格式'));
},true);
document.addEventListener('input',event=>event.target.setCustomValidity?.(''));
$('#signin').onsubmit=e=>{
  e.preventDefault();
  const f=e.target;
  run($('#signin > button'),async()=>{
    const data=Object.fromEntries(new FormData(f));
    f.elements.password.value='';
    await start(await api('auth/login',data));
  });
};
api('auth/me').then(start).catch(e=>notice(e instanceof TypeError || e instanceof SyntaxError?t('网络连接失败，请重试'):e.message));
