"""Headless Edge smoke test with synthetic records, no credentials or live API calls."""
from pathlib import Path
import os
import re
import subprocess
import tempfile

src = Path(__file__).resolve().parents[1] / 'src'
edge = Path(os.environ['ProgramFiles(x86)']) / 'Microsoft/Edge/Application/msedge.exe'
html = (src / 'views/portal.html').read_text(encoding='utf8')
html = re.sub(r'<(?:script defer|link rel=).*?\n', '', html)
assets = src/'public/assets'
css = (assets/'style.css').read_text(encoding='utf8')
script = '\n'.join((assets/file).read_text(encoding='utf8')
                   for file in ['i18n.js','dashboard.js','portal.js'])
mock = """
const stamp=new Date().toISOString();
const records=[{id:1,name:'Alpha',owner_id:1},{id:2,name:'Beta'}];
const rows=Array.from({length:11},(_,i)=>({id:i+1,device_id:1,measured_at:new Date(Date.now()-i*i*10000).toISOString(),
  received_at:stamp,heart_rate_bpm:70+i,body_temp_c:36.5,systolic_mmhg:120+i,diastolic_mmhg:80+i,spo2_pct:98,humidity_pct:50,ambient_temp_c:21}));
let bpm=70;
let revoked=false;
window.fetch=async path=>{
  const route=path.split('?')[0];
  const result={};
  if(route.endsWith('/auth/me'))result.user={id:1,name:'Test',role:'admin'};
  else if(route.endsWith('/patients'))result.items=revoked?[records[0]]:records;
  else if(route.endsWith('/devices'))result.items=[{id:1,name:'Device A'}];
  else if(route.endsWith('/latest')){
    result.latest={};
    for(const key of Object.keys(rows[0]))result.latest[key]={value:rows[0][key],measured_at:stamp,device_id:1};
    result.latest.heart_rate_bpm.value=route.includes('/2/')?90:bpm;
  } else {
    result.items=path.includes('before=')?rows.slice(10):rows.slice(0,10);
    result.next_before=result.items.length===10?10:null;
  }
  return {ok:true,json:async()=>result};
};
"""
checks = """
const wait=()=>new Promise(resolve=>setTimeout(resolve,50));
function check(ok,label){if(!ok)throw Error(label)}
(async()=>{
  await wait();
  check($('.metric-value').textContent==='70bpm','self');
  check($('.trend-chart').querySelectorAll('circle').length===10,'plot');
  check(document.documentElement.scrollWidth<=innerWidth,'overflow');
  document.querySelectorAll('.readings button')[2].click();
  await wait();
  check(document.querySelectorAll('polyline').length===2,'pressure');
  $('.history .choices button:last-child').click();
  await wait();
  check(document.querySelectorAll('tbody tr').length===1,'page');
  const selector=$('.board-controls select');
  selector.value='2';
  selector.dispatchEvent(new Event('change'));
  check(!$('.metric-value'),'stale');
  await wait();
  check($('.metric-value').textContent==='90bpm','second');
  revoked=true;
  await dashboard(generation,true);
  check(!$('.metric-value'),'revocation');
  $('.blank button').click();
  await wait();
  bpm=75;
  await dashboard(generation,true);
  check($('.metric-value').textContent==='75bpm','refresh');
  $('.board-controls .choices button:last-child').click();
  await wait();
  check($('.metric-value').textContent==='21°C','ambient');
  $('[data-lang=zh]').click();
  await wait();
  check($('#heading').textContent==='监护看板','language');
  check(document.documentElement.scrollWidth<=innerWidth,'Chinese overflow');
  document.body.dataset.test='PASS-'+innerWidth;
})().catch(e=>document.body.dataset.test='FAIL-'+e.message);
"""
with tempfile.TemporaryDirectory(ignore_cleanup_errors=True) as tmp:
    page = Path(tmp)/'dashboard.html'
    page.write_text(html.replace('</body>',f'<style>{css}</style><script>{mock}\n{script}\n{checks}</script></body>'),encoding='utf8')
    for width in [1360,390]:
        run = subprocess.run([str(edge),'--headless','--no-first-run','--disable-background-networking',
                              '--user-data-dir='+str(Path(tmp)/str(width)),f'--window-size={width},900',
                              '--virtual-time-budget=2000','--dump-dom',page.as_uri()],
                             stdout=subprocess.PIPE,stderr=subprocess.PIPE,timeout=30)
        result = re.search('data-test="([^"]+)"',run.stdout.decode('utf8','replace'))
        print(width,result[1] if result else 'No result')
        assert result and result[1].startswith('PASS')
