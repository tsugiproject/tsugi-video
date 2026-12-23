// Shared by the dashboard, library, job, and captions pages.
const base=(window.VIDEO_BASE||'').replace(/\/$/,'');
function api(path){return base+path;}
function when(value){
 if(!value) return '—';
 const d=new Date(String(value).replace(' ','T')+'Z');
 if(Number.isNaN(d.getTime())) return value;
 const p=n=>String(n).padStart(2,'0');
 return d.getFullYear()+'-'+p(d.getMonth()+1)+'-'+p(d.getDate())+' '+p(d.getHours())+':'+p(d.getMinutes())+':'+p(d.getSeconds());
}
function ago(value){
 if(!value) return '';
 const then=new Date(String(value).replace(' ','T')+'Z').getTime();
 if(Number.isNaN(then)) return '';
 const seconds=Math.round((Date.now()-then)/1000);
 if(seconds<45) return 'just now';
 const minutes=Math.round(seconds/60);
 if(minutes<60) return minutes===1?'1 minute ago':minutes+' minutes ago';
 const hours=Math.round(minutes/60);
 if(hours<24) return hours===1?'1 hour ago':hours+' hours ago';
 const days=Math.round(hours/24);
 if(days<30) return days===1?'1 day ago':days+' days ago';
 const months=Math.round(days/30);
 if(months<12) return months===1?'1 month ago':months+' months ago';
 const years=Math.round(months/12);
 return years<=1?'1 year ago':years+' years ago';
}
function viewStatsText(views, lastViewed){
 const n=Number(views)||0;
 const count=n.toLocaleString()+(n===1?' view':' views');
 if(!n) return 'This video has no views.';
 if(!lastViewed) return 'This video has '+count+'. The time of the most recent view was not recorded.';
 const relative=ago(lastViewed);
 const clock=when(lastViewed);
 return 'This video has '+count+'. The most recent view was '+relative+(clock&&clock!=='—'?' ('+clock+').':'.');
}
function serverOrigin(){
 return window.location.origin&&window.location.origin!=='null'?window.location.origin:(window.location.host||'');
}
function serverDomain(){
 return String(window.location.hostname||'').replace(/\.$/,'').toLowerCase();
}
function deletePhraseMatches(value){
 const domain=serverDomain();
 const typed=String(value||'').trim().replace(/\.$/,'').toLowerCase();
 return domain!==''&&typed===domain;
}
let deleteConfirmFinish=null;
async function refreshDeleteStats(button){
 const id=button.dataset.delete||(typeof window.JOB_ID==='string'?window.JOB_ID:'');
 if(!/^[a-f0-9]{64}$/.test(id)) return false;
 try{
  const r=await fetch(api('/api/jobs/'+id),{cache:'no-store'});
  if(!r.ok) return false;
  const job=await r.json();
  if(!job||typeof job!=='object') return false;
  button.dataset.views=String(Number(job.views)||0);
  button.dataset.lastViewed=job.last_viewed_at||'';
  return true;
 }catch(e){
  return false;
 }
}
async function confirmVideoDelete(button, consequence){
 if(!(await refreshDeleteStats(button))){
  alert('Could not load the current view count.');
  return false;
 }
 if(deleteConfirmFinish){
  const previous=deleteConfirmFinish;
  deleteConfirmFinish=null;
  previous(false);
 }
 return new Promise((resolve)=>{
  let dialog=document.getElementById('delete-dialog');
  if(!dialog){
   dialog=document.createElement('dialog');
   dialog.id='delete-dialog';
   dialog.innerHTML='<h3></h3><p class="delete-stats"></p><p class="muted delete-consequence"></p><p class="delete-type">This cannot be undone. This server is <code class="delete-server"></code>. Type its domain name to delete.</p><label>Domain name<input type="text" autocomplete="off" spellcheck="false" autocapitalize="off"></label><div class="form-row"><button type="button" class="texty" data-cancel>Cancel</button><button type="button" data-confirm disabled>Delete</button></div>';
   document.body.append(dialog);
  }
  const input=dialog.querySelector('input');
  const confirm=dialog.querySelector('[data-confirm]');
  let settled=false;
  const finish=(ok)=>{
   if(settled) return;
   settled=true;
   if(deleteConfirmFinish===finish) deleteConfirmFinish=null;
   if(dialog.open) dialog.close();
   resolve(ok);
  };
  deleteConfirmFinish=finish;
  dialog.querySelector('h3').textContent='Are you sure you want to delete "'+(button.dataset.title||'this video')+'"?';
  dialog.querySelector('.delete-stats').textContent=viewStatsText(button.dataset.views, button.dataset.lastViewed||'');
  dialog.querySelector('.delete-consequence').textContent=consequence;
  dialog.querySelector('.delete-server').textContent=serverOrigin();
  input.value='';
  confirm.disabled=true;
  input.oninput=()=>{confirm.disabled=!deletePhraseMatches(input.value);};
  input.onkeydown=(event)=>{
   if(event.key!=='Enter') return;
   event.preventDefault();
   if(deletePhraseMatches(input.value)) finish(true);
  };
  dialog.querySelector('[data-cancel]').onclick=()=>finish(false);
  confirm.onclick=()=>{if(deletePhraseMatches(input.value)) finish(true);};
  dialog.oncancel=(event)=>{event.preventDefault();finish(false);};
  if(dialog.open) dialog.close();
  dialog.showModal();
  input.focus();
 });
}
// An empty string means the clock never started. Callers that always show a cell use an em dash.
function elapsed(start,end){
 if(!start) return '';
 const a=new Date(String(start).replace(' ','T')+'Z').getTime();
 const b=end?new Date(String(end).replace(' ','T')+'Z').getTime():Date.now();
 if(Number.isNaN(a)||Number.isNaN(b)) return '';
 let seconds=Math.max(0,Math.round((b-a)/1000));
 const hours=Math.floor(seconds/3600);seconds%=3600;
 const minutes=Math.floor(seconds/60);seconds%=60;
 const pad=n=>String(n).padStart(2,'0');
 return hours?hours+':'+pad(minutes)+':'+pad(seconds):minutes+':'+pad(seconds);
}
function copyEmbedButton(url){
 const button=document.createElement('button');
 button.type='button';
 button.className='copy';
 button.dataset.copy=url;
 button.title='Copy embed link';
 button.setAttribute('aria-label','Copy embed link');
 button.innerHTML='<svg class="icon-copy" viewBox="0 0 16 16" aria-hidden="true"><path fill="currentColor" d="M4 1.5A1.5 1.5 0 0 1 5.5 0h6A1.5 1.5 0 0 1 13 1.5v8A1.5 1.5 0 0 1 11.5 11h-6A1.5 1.5 0 0 1 4 9.5v-8zM5.5 1a.5.5 0 0 0-.5.5v8a.5.5 0 0 0 .5.5h6a.5.5 0 0 0 .5-.5v-8a.5.5 0 0 0-.5-.5h-6z"/><path fill="currentColor" d="M2 4.5A1.5 1.5 0 0 1 3.5 3H4v1h-.5a.5.5 0 0 0-.5.5v8a.5.5 0 0 0 .5.5h6a.5.5 0 0 0 .5-.5V12h1v.5A1.5 1.5 0 0 1 9.5 14h-6A1.5 1.5 0 0 1 2 12.5v-8z"/></svg><svg class="icon-check" viewBox="0 0 16 16" aria-hidden="true"><path fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" d="M3 8.5 6.2 11.5 13 4.5"/></svg>';
 return button;
}
function slotLines(td, job){
 for(const slot of job.placements||[]){
  const small=document.createElement('small');
  small.className='nowrap';
  const link=document.createElement('a');
  link.href=slot.watch_url;link.target='_blank';link.rel='noopener';
  link.textContent=slot.collection+' / '+slot.logical_key+(slot.pending?' (waiting)':'');
  small.append(link, copyEmbedButton(slot.embed_url));td.append(small);
 }
}
document.querySelectorAll('time[data-utc]').forEach(el=>{el.textContent=when(el.dataset.utc);});
