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
  link.textContent=slot.collection+' / '+slot.logical_key;
  small.append(link, copyEmbedButton(slot.embed_url));td.append(small);
 }
}
document.querySelectorAll('time[data-utc]').forEach(el=>{el.textContent=when(el.dataset.utc);});
