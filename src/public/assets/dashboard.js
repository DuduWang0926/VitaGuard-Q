'use strict';

// Selection lives only in this tab. Never persist medical data in browser storage.
const board={source:'patients',patients:null,devices:null,metric:0,hours:168,cursors:[],timer:null};
function metricsFor(source) {
  return source==='patients'?[
    [t('心率'),'bpm',['heart_rate_bpm'],'M2 12h5l3-8 4 16 3-8h5'],
    [t('血氧饱和度'),'%',['spo2_pct'],'M12 2C8 8 5 11 5 15a7 7 0 0 0 14 0c0-4-3-7-7-13ZM9 15l2 2'],
    [t('血压'),'mmHg',['systolic_mmhg','diastolic_mmhg'],'M4 18a10 10 0 1 1 16 0H4Zm8-4 5-6M7 10l1 1'],
    [t('体温'),'°C',['body_temp_c'],'M9 13V5a3 3 0 0 1 6 0v8a5 5 0 1 1-6 0Zm3-5v10']
  ]:[
    [t('环境温度'),'°C',['ambient_temp_c'],'M9 13V5a3 3 0 0 1 6 0v8a5 5 0 1 1-6 0Zm3-5v10'],
    [t('相对湿度'),'%',['humidity_pct'],'M12 2C8 8 5 11 5 15a7 7 0 0 0 14 0c0-4-3-7-7-13ZM9 15l2 2']
  ];
}
function localTime(value) {
  return new Date(value).toLocaleString(locale==='zh'?'zh-CN':'en-GB',{hour12:false});
}
function box(cls,...parts) {
  const el=node('div',null,{className:cls});
  el.append(...parts);
  return el;
}
function choice(text,active,task) {
  const b=button(text,task);
  b.setAttribute('aria-pressed',String(active));
  return b;
}
function dashboardChange(data) {
  Object.assign(board,{cursors:[]},data);
  return render('dashboard');
}
function svg(tag,attrs,text) {
  const el=document.createElementNS('http://www.w3.org/2000/svg',tag);
  for(const [key,value] of Object.entries(attrs))el.setAttribute(key,value);
  if(text!==undefined)el.textContent=text;
  return el;
}
function readingCards(metrics,latest) {
  const cards=box('readings');
  metrics.forEach(([name,unit,keys,path],i)=>{
    const b=choice('',board.metric===i,()=>dashboardChange({metric:i}));
    const icon=svg('svg',{viewBox:'0 0 24 24','aria-hidden':true});
    icon.append(svg('path',{d:path}));
    const item=latest[keys[0]];
    const value=keys.map(k=>latest[k]?.value??'—').join(' / ');
    b.append(box('metric-title',icon,name),box('metric-value',value,node('span',unit)),
      node('time',item?localTime(item.measured_at):t('暂无记录')));
    if(item)b.title=t('设备')+' #'+item.device_id;
    cards.append(b);
  });
  return cards;
}

// Scale time by the observation timestamps rather than by row number.
function plot(rows,keys,unit) {
  const narrow=document.documentElement.clientWidth<650;
  const width=narrow?340:940, height=235;
  const chart=svg('svg',{viewBox:'0 0 '+width+' '+height,class:'trend-chart',role:'img','aria-label':t('测量趋势')+' ('+unit+')'});
  const times=rows.map(r=>Date.parse(r.measured_at));
  const start=Math.min(...times),end=Math.max(...times);
  const values=rows.flatMap(row=>keys.map(k=>row[k]));
  const min=Math.min(...values),max=Math.max(...values);
  const pad=Math.max((max-min)*.12,max===min?1:.01);
  const x=time=>48+(end===start ? 0.5 : (time-start)/(end-start))*(width-70);
  const y=v=>14+174*(max+pad-v)/(max-min+2*pad);
  for(let i=0;i<=4;i++) {
    const v=min-pad+(max-min+2*pad)*i/4;
    chart.append(svg('line',{x1:48,x2:width-22,y1:y(v),y2:y(v),stroke:'#dfebe9'}),
      svg('text',{x:41,y:y(v)+4,'text-anchor':'end'},Number(v.toFixed(2))));
  }
  const ticks=start===end?1:narrow?3:5;
  for(let i=0;i<ticks;i++) {
    const time=ticks===1?start:start+(end-start)*i/(ticks-1);
    const date=new Date(time);
    const label=end-start>=86400000?(date.getMonth()+1)+'/'+date.getDate()+' '+date.toTimeString().slice(0,5):
      date.toTimeString().slice(0,end-start<600000?8:5);
    chart.append(svg('text',{x:x(time),y:217,'text-anchor':ticks===1?'middle':i===0?'start':i===ticks-1?'end':'middle'},label));
  }
  keys.forEach((key,k)=>{
    const color=k?'#b76a27':'#087f73';
    const points=rows.map((r,i)=>[x(times[i]),y(r[key])]);
    chart.append(svg('polyline',{points:points.join(' '),fill:'none',stroke:color,'stroke-width':2.5,'stroke-linejoin':'round'}));
    points.forEach(([cx,cy],i)=>{
      const dot=svg('circle',{cx,cy,r:rows.length>60?2.4:4,fill:color,stroke:'white','stroke-width':1});
      dot.append(svg('title',{},localTime(times[i])+' · '+rows[i][key]+' '+unit));
      chart.append(dot);
    });
  });
  return chart;
}
function trend([name,unit,keys],data) {
  const card=box('card trend',box('row',node('h3',name+' · '+unit),node('span',t('测量趋势'))));
  const rows=data.items;
  if(!rows.length) {
    card.append(box('blank',t('此时段暂无读数')));
    return card;
  }
  const summary=box('summary');
  keys.forEach((key,k)=>{
    const values=rows.map(r=>r[key]);
    const avg=Number((values.reduce((a,b)=>a+b,0)/values.length).toFixed(2));
    const series=keys.length===2?(k?t('舒张压'):t('收缩压'))+' · ':'';
    summary.append(node('span',series+t('平均值')+' '+avg+'   ·   '+t('范围')+' '+Math.min(...values)+' – '+Math.max(...values)));
  });
  card.append(summary,plot(rows,keys,unit),node('small',(data.next_before?t('仅展示最近 200 条'):t('读数数量')+' '+rows.length)+' · '+localTime(rows.at(-1).measured_at)+' → '+localTime(rows[0].measured_at)));
  return card;
}
function historyCard(metrics,page) {
  const card=box('card history');
  const older=button(t('更早'),()=>dashboardChange({cursors:[...board.cursors,page.next_before]}));
  older.disabled=!page.next_before;
  const newer=button(t('更新记录'),()=>dashboardChange({cursors:board.cursors.slice(0,-1)}));
  newer.disabled=!board.cursors.length;
  card.append(box('row',node('h3',t('测量历史')),box('choices',newer,older)));
  if(!page.items.length) {
    card.append(box('blank',t('此时段暂无读数')));
    return card;
  }
  const grid=node('table',null);
  const head=grid.createTHead().insertRow();
  for(const title of [t('测量时间'),...metrics.map(([name,unit])=>name+' ('+unit+')'),t('设备')+' #',t('接收时间')])head.append(node('th',title));
  const body=grid.createTBody();
  for(const row of page.items) {
    const tr=body.insertRow();
    const vals=metrics.map(([, ,keys])=>keys.map(k=>row[k]??'—').join(' / '));
    for(const v of [localTime(row.measured_at),...vals,'#'+row.device_id,localTime(row.received_at)])tr.insertCell().textContent=v;
  }
  card.append(box('scroll',grid));
  return card;
}
function controls(options,source,selected) {
  const select=node('select',null);
  for(const item of options) {
    const label=item.name+' #'+item.id+(item.owner_id===user.id?t('（本人）'):'');
    select.add(new Option(label,item.id,false,item.id===selected));
  }
  select.disabled=!options.length;
  select.onchange=()=>dashboardChange({[source]:Number(select.value)});
  const label=node('label',source==='patients'?t('医疗档案'):t('设备'));
  label.append(select);
  const views=box('choices');
  for(const [key,title] of [['patients',t('生命体征')],['devices',t('环境监测')]]) {
    views.append(choice(title,key===source,()=>dashboardChange({source:key,metric:0})));
  }
  const ranges=box('choices');
  for(const [hours,title] of [[24,t('24 小时')],[168,t('7 天')],[720,t('30 天')],[0,t('全部时间')]]) {
    ranges.append(choice(title,hours===board.hours,()=>dashboardChange({hours})));
  }
  return box('board-controls',views,label,ranges);
}

async function dashboard(seq,auto=false) {
  clearTimeout(board.timer);
  const live=()=>generation===seq && tab==='dashboard';
  const panel=$('#panel');
  const {source,hours,metric,cursors}=board;
  const metrics=metricsFor(source);
  const reload=()=>render('dashboard');
  const previousFocus=document.activeElement;
  if(!auto)panel.replaceChildren(box('card blank',t('正在加载')));
  try {
    const fetchBoard=path=>api(path,undefined,auto);
    const options=(await fetchBoard(source)).items;
    if(!live())return;
    const preferred=options.find(r=>r.owner_id===user.id)??options[0];
    const id=board[source]??preferred?.id;
    if(id && !options.some(r=>r.id===id)) {
      board[source]=null;
      board.cursors=[];
      throw Error(t('无权访问或记录不存在'));
    }
    board[source]=id;
    const bar=controls(options,source,id);
    if(!id) {
      panel.replaceChildren(bar,box('card blank',t('没有可查看的对象'),button(t('刷新'),reload)));
      return;
    }
    const root=source+'/'+id+'/';
    const path=root+(source==='patients'?'measurements':'environment');
    const from=hours?'&from='+new Date(Date.now()-hours*3600000).toISOString():'';
    const before=cursors.length?'&before='+cursors.at(-1):'';
    const [{latest},series,page]=await Promise.all([
      fetchBoard(root+'latest'),
      fetchBoard(path+'?limit=200&metric='+metrics[metric][2][0]+from),
      fetchBoard(path+'?limit=10'+from+before)
    ]);
    if(!live())return;
    const status=box('row board-status',node('h3',t('最新读数')),
      node('span',t('本地时间')+' · '+new Date().toLocaleTimeString(locale==='zh'?'zh-CN':'en-GB')+' · '+t('每 15 秒刷新')),
      button(t('刷新'),reload));
    const parts=[bar,status,readingCards(metrics,latest),trend(metrics[metric],series),historyCard(metrics,page)];
    const scroll=panel.querySelector('.scroll')?.scrollLeft||0;
    const focused=auto?[...panel.querySelectorAll('button,select')].indexOf(previousFocus):-1;
    const currentBar=panel.querySelector('.board-controls');
    if(auto && currentBar && currentBar.isEqualNode(bar)){
      while(currentBar.nextSibling)currentBar.nextSibling.remove();
      panel.append(...parts.slice(1));
    } else panel.replaceChildren(...parts);
    if(auto && panel.querySelector('.scroll'))panel.querySelector('.scroll').scrollLeft=scroll;
    if(focused>=0 && previousFocus && !previousFocus.isConnected)panel.querySelectorAll('button,select')[focused]?.focus({preventScroll:true});
  } catch(e) {
    if(!live())return;
    panel.replaceChildren(box('card blank',e instanceof TypeError||e instanceof SyntaxError?t('网络连接失败，请重试'):e.message,button(t('重试'),reload)));
  } finally {
    if(live())board.timer=setTimeout(()=>pollDashboard(seq),15000);
  }
}
function pollDashboard(seq) {
  if(seq!==generation||tab!=='dashboard')return;
  if(document.hidden) {
    board.timer=setTimeout(()=>pollDashboard(seq),15000);
    return;
  }
  dashboard(seq,true);
}
document.addEventListener('visibilitychange',()=>{
  if(tab==='dashboard'&&!document.hidden)render('dashboard');
});
