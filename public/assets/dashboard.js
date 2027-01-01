function captionKeyQuery(j, collection){
 if(!collection) return '';
 const slots=(j.placements||[]).filter(slot=>!slot.pending && String(slot.collection||'').toLowerCase()===collection.toLowerCase());
 return slots.length===1 ? '&key='+encodeURIComponent(slots[0].logical_key) : '';
}
function datesCell(j){
 const td=document.createElement('td');td.className='dates';
 for(const [label,value] of [['Uploaded',j.created_at],['Started',j.started_at],['Ended',j.finished_at]]){
  const line=document.createElement('small');
  line.append(label+' ', document.createTextNode(when(value)));
  td.append(line);
 }
 const encode=document.createElement('small');
 encode.append('Encode ', document.createTextNode(elapsed(j.started_at,j.finished_at)||'—'));
 td.append(encode);
 return td;
}
function suggest(input, source){
 const list=input.parentElement.querySelector('.suggestions');
 let items=[];let active=0;let timer=null;let request=0;let closeTimer=null;
 function close(){list.hidden=true;list.replaceChildren();items=[];}
 function paint(){
  list.replaceChildren();
  items.forEach((name,i)=>{
   const li=document.createElement('li');
   const button=document.createElement('button');
   button.type='button';button.textContent=name;
   button.setAttribute('aria-selected',i===active?'true':'false');
   button.addEventListener('mousedown',event=>{event.preventDefault();input.value=name;input.dispatchEvent(new Event('input'));close();input.focus();});
   li.append(button);list.append(li);
  });
  list.hidden=items.length===0;
 }
 async function load(){
  const q=input.value.trim();
  if(q===''){close();return;}
  const token=++request;
  const next=await source(q);
  if(token!==request)return;
  items=next;active=0;paint();
 }
 input.addEventListener('input',()=>{clearTimeout(timer);timer=setTimeout(load,120);});
 input.addEventListener('focus',()=>{clearTimeout(closeTimer);if(input.value.trim()==='')close();else load();});
 input.addEventListener('keydown',event=>{
  if(list.hidden||!items.length)return;
  if(event.key==='ArrowDown'){event.preventDefault();active=(active+1)%items.length;paint();}
  else if(event.key==='ArrowUp'){event.preventDefault();active=(active-1+items.length)%items.length;paint();}
  else if(event.key==='Tab'||event.key==='Enter'){
   event.preventDefault();
   input.value=items[active];
   input.dispatchEvent(new Event('input'));
   close();
   if(event.key==='Tab') input.closest('label').nextElementSibling?.querySelector('input,textarea,select')?.focus();
  }else if(event.key==='Escape') close();
 });
 input.addEventListener('blur',()=>{closeTimer=setTimeout(close,150);});
}
// Only the collection bar reloads the page. The owner choice on Migrate uses the same field name.
const collectionField=document.querySelector('.collection-bar [name=collection]');
if(collectionField&&collectionField.tagName==='INPUT'){
 suggest(collectionField,async q=>{
  const r=await fetch(api('/api/collections?q='+encodeURIComponent(q)),{cache:'no-store'});
  if(!r.ok)return [];
  const data=await r.json();
  return data.collections||[];
 });
}
async function logicalKeys(q){
 const collection=collectionField?collectionField.value.trim():'';
 if(!collection)return [];
 const r=await fetch(api('/api/keys?collection='+encodeURIComponent(collection)+'&q='+encodeURIComponent(q)),{cache:'no-store'});
 if(!r.ok)return [];
 const data=await r.json();
 return data.keys||[];
}
function logicalKeyFromPath(path){
 let relative=String(path||'').replace(/\\/g,'/').replace(/^\/+|\/+$/g,'');
 const slash=relative.lastIndexOf('/');
 const dir=slash<0?'':relative.slice(0,slash);
 let base=slash<0?relative:relative.slice(slash+1);
 const dot=base.lastIndexOf('.');
 if(dot>0) base=base.slice(0,dot);
 const stem=dir?dir+'/'+base:base;
 return stem.replace(/[^A-Za-z0-9]/g,'_').replace(/^_+|_+$/g,'');
}
const logicalKeyField=document.querySelector('[name=logical_key]');
if(logicalKeyField) suggest(logicalKeyField, logicalKeys);
const enqueueKeyField=document.getElementById('enqueue-key');
if(enqueueKeyField) suggest(enqueueKeyField, logicalKeys);
function showCensus(data){
 const line=document.getElementById('yaml-census');
 if(!line) return;
 const census=data&&data.catalog?data.census:null;
 if(!census){line.textContent='';return;}
 const fresh=Number(census.new)||0;
 const missing=Number(census.missing)||0;
 let text=fresh===0?'No videos need processing.':fresh+' '+(fresh===1?'video needs processing.':'videos need processing.');
 if(missing) text+=' '+missing+' named '+(missing===1?'file is':'files are')+' not in the folder.';
 line.textContent=text;
}
function showMode(catalog){
 const yaml=document.getElementById('yaml-mode');
 const pick=document.getElementById('pick-collection');
 const elsewhere=document.getElementById('upload-elsewhere');
 if(!yaml||!pick) return;
 const chosen=!!(collectionField&&collectionField.value.trim());
 yaml.hidden=!chosen||!catalog;
 pick.hidden=chosen;
 if(elsewhere) elsewhere.hidden=!chosen||window.VIDEO_TUS===true;
}
function sizeLabel(bytes){
 const n=Number(bytes)||0;
 if(n<1024) return n+' B';
 const units=['KB','MB','GB','TB'];
 let size=n/1024, unit=0;
 while(size>=1024 && unit<units.length-1){size/=1024;unit++;}
 return (size>=10?size.toFixed(0):size.toFixed(1))+' '+units[unit];
}
let browsePath='';
let browseCollection='';
let browseTicket=0;
let mediaScan=null;
function savedFolder(collection){
 try{
  const saved=JSON.parse(sessionStorage.getItem('tsugi-video-folder')||'null');
  if(saved&&saved.collection===collection) return String(saved.path||'');
 }catch(e){}
 return '';
}
function rememberFolder(){
 try{sessionStorage.setItem('tsugi-video-folder', JSON.stringify({collection:browseCollection, path:browsePath}));}catch(e){}
}
function showCrumb(path, chosen){
 const crumb=document.getElementById('files-crumb');
 if(!crumb) return;
 crumb.hidden=!chosen;
 crumb.replaceChildren();
 if(!chosen) return;
 const parts=String(path||'').split('/').filter(Boolean);
 let built='';
 const root=document.createElement(parts.length?'button':'span');
 root.textContent=selectedCollection()||'Collection';
 if(parts.length){
  root.type='button';
  root.className='crumb-link';
  root.dataset.browse='';
 }
 crumb.append(root);
 parts.forEach((part, index)=>{
  built=built?built+'/'+part:part;
  const sep=document.createElement('span');
  sep.className='sep';
  sep.textContent='/';
  crumb.append(sep);
  const last=index===parts.length-1;
  const node=document.createElement(last?'span':'button');
  node.textContent=part;
  if(!last){
   node.type='button';
   node.className='crumb-link';
   node.dataset.browse=built;
  }
  crumb.append(node);
 });
}
function jobStatusLink(entry){
 const state=entry.job_state||'';
 if(state==='completed' && entry.job_id){
  const params=new URLSearchParams({id:entry.job_id});
  const collection=selectedCollection();
  if(collection) params.set('collection', collection);
  const link=document.createElement('a');
  link.href=api('/job.php?'+params.toString());
  link.textContent=entry.job;
  return link;
 }
 if(state==='queued' || state==='processing'){
  const link=document.createElement('a');
  const params=new URLSearchParams();
  const collection=selectedCollection();
  if(collection) params.set('collection', collection);
  link.href=api('/jobs.php'+(params.toString()?'?'+params.toString():''));
  link.textContent=entry.job;
  return link;
 }
 return null;
}
function showStored(folder, chosen){
 const entries=folder&&chosen?(folder.entries||[]):[];
 const path=folder&&chosen?String(folder.path||''):'';
 const pick=document.getElementById('files-pick');
 const empty=document.getElementById('files-empty');
 const table=document.getElementById('files-table');
 if(pick) pick.hidden=chosen;
 const tools=document.getElementById('files-bar');
 if(tools) tools.hidden=!chosen;
 window.VIDEO_FOLDER=chosen?path:'';
 document.dispatchEvent(new CustomEvent('folder-shown'));
 showCrumb(path, chosen);
 if(empty){
  empty.hidden=!chosen||entries.length>0;
  empty.textContent=path?'This folder is empty.':'No files in this collection yet.';
 }
 if(table) table.hidden=!chosen||entries.length===0;
 const body=document.getElementById('files');
 if(!body) return;
 body.replaceChildren();
 for(const entry of entries){
  const tr=document.createElement('tr');
  const name=document.createElement('td');
  const size=document.createElement('td');
  const job=document.createElement('td');
  const action=document.createElement('td');
  action.className='file-actions';
  const button=document.createElement('button');
  button.type='button';
  button.textContent='Delete';
  if(entry.kind==='dir'){
   const open=document.createElement('button');
   open.type='button';
   open.className='folder';
   open.textContent=entry.name;
   open.dataset.browse=entry.path;
   name.append(open);
   size.textContent='Folder';
   size.className='muted';
   if(entry.busy){
    button.disabled=true;
    button.title='A job is using a file in this folder';
   }else{
    button.dataset.removeFolder=entry.path;
   }
  }else{
   name.textContent=entry.name;
   size.textContent=sizeLabel(entry.bytes);
   if(entry.busy){
    button.disabled=true;
    button.title='A job is using this file';
   }else{
    button.dataset.removeFile=entry.path;
   }
  }
  if(entry.enqueue){
   const enqueue=document.createElement('button');
   enqueue.type='button';
   enqueue.className='texty';
   enqueue.textContent='Enqueue';
   if(entry.busy){
    enqueue.disabled=true;
    enqueue.title='A job is using this file';
   }else{
    enqueue.dataset.enqueue=entry.path;
    enqueue.dataset.enqueueName=entry.name;
   }
   action.append(enqueue,' · ');
  }
  if(entry.name==='media.yaml'){
   // Reattach the live button so polling keeps updating it after navigation.
   const running=mediaScan && mediaScan.collection===browseCollection && mediaScan.path===entry.path;
   const process=running?mediaScan.button:document.createElement('button');
   if(!running){
    process.type='button';
    process.className='texty';
    process.textContent='Process';
    process.dataset.process=entry.path;
    if(mediaScan){
     process.disabled=true;
     process.title='A media.yaml scan is already running';
    }
   }
   action.append(process,' · ');
  }
  if(entry.kind!=='dir'){
   const link=document.createElement('a');
   const download=entry.open!=='view';
   link.href=api('/api/collections/'+encodeURIComponent(selectedCollection())+'/file?path='+encodeURIComponent(entry.path)+(download?'&download=1':''));
   link.textContent=download?'Download':'View';
   if(!download){link.target='_blank';link.rel='noopener';}
   action.append(link,' · ');
  }
  if(entry.job){
   if(entry.job_state) job.className='job job-'+entry.job_state;
   const jobAnchor=jobStatusLink(entry);
   if(jobAnchor) job.append(jobAnchor);
   else job.textContent=entry.job;
  }
  action.append(button);
  tr.append(name,size,job,action);
  body.append(tr);
 }
}
async function refreshIncoming(){
 const ticket=++browseTicket;
 try{
  const collection=collectionField?collectionField.value.trim():'';
  if(!collection){
   if(ticket!==browseTicket) return;
   browseCollection='';
   browsePath='';
   showMode(false);
   showCensus(null);
   showStored(null, false);
   return;
  }
  if(collection!==browseCollection){
   browseCollection=collection;
   browsePath=savedFolder(collection);
  }
  window.VIDEO_FOLDER=browsePath;
  const query=browsePath?'?path='+encodeURIComponent(browsePath):'';
  const r=await fetch(api('/api/collections/'+encodeURIComponent(collection)+'/files'+query),{cache:'no-store'});
  if(ticket!==browseTicket) return;
  if(!r.ok)return;
  const data=await r.json();
  if(ticket!==browseTicket) return;
  showMode(!!data.catalog);
  showCensus(data);
  if(data.folder&&typeof data.folder.path==='string'){
   browsePath=data.folder.path;
   rememberFolder();
  }
  showStored(data.folder, true);
 }catch(e){console.warn('Could not read the collection',e)}
}
function selectedCollection(){
 return collectionField?collectionField.value.trim():'';
}
async function refreshJobs(){
 if(!document.getElementById('jobs')) return;
 try{
  const collection=selectedCollection();
  const query=collection?'&collection='+encodeURIComponent(collection):'';
  const r=await fetch(api('/api/jobs?queue=1'+query),{cache:'no-store'}); if(!r.ok)return;
  const data=await r.json();
  const jobs=data.jobs||[];
  const counts=data.counts||{};
  for(const [key,n] of Object.entries(counts)){const el=document.getElementById('count-'+key);if(el)el.textContent=n;}
  const note=document.getElementById('jobs-note');
  if(note) note.textContent=(collection?collection+' · oldest first, plus the latest finished video':'Choose a collection')+' · refreshes every 5 seconds';
  const empty=document.getElementById('jobs-empty');
  const table=document.getElementById('jobs-table');
  if(empty){
   empty.hidden=jobs.length>0;
   empty.textContent=collection?'No jobs in this collection yet.':'Choose a collection.';
  }
  if(table) table.hidden=jobs.length===0;
  const tbody=document.getElementById('jobs');tbody.replaceChildren();
  for(const j of jobs){
   const tr=document.createElement('tr');
   const kept=collection?'&collection='+encodeURIComponent(collection):'';
   const a=document.createElement('td');const titleLink=document.createElement('a');titleLink.href=api('/job.php')+'?id='+encodeURIComponent(j.id)+kept;titleLink.textContent=j.display_title||j.title;a.append(titleLink);const small=document.createElement('small');small.textContent=j.original_name;a.append(small);const sha=document.createElement('small');sha.className='sha';sha.textContent=j.id;a.append(sha);slotLines(a,j);
   const b=document.createElement('td');if(j.status==='failed')b.className='status-failed';b.textContent=j.status+' / '+j.stage;if(j.log_line){const line=document.createElement('small');line.className='log-line';line.textContent=j.log_line;b.append(line);}
   const c=document.createElement('td');c.textContent=j.progress.toFixed(1)+'%';const bar=document.createElement('div');bar.className='progress';const fill=document.createElement('span');fill.style.width=j.progress+'%';bar.append(fill);c.append(bar);
   const whenCell=datesCell(j);
   const d=document.createElement('td');
   if(j.status==='completed'){const watch=document.createElement('a');watch.href=j.watch_url;watch.target='_blank';watch.rel='noopener';watch.textContent='Watch';d.append(watch,' · ');const embed=document.createElement('a');embed.href=j.embed_url;embed.target='_blank';embed.rel='noopener';embed.textContent='Embed';const pair=document.createElement('span');pair.className='nowrap';pair.append(embed,copyEmbedButton(j.embed_url));d.append(pair,' · ');const caps=document.createElement('a');caps.href=api('/captions.php')+'?id='+encodeURIComponent(j.id)+kept+captionKeyQuery(j,collection);caps.textContent='Captions';d.append(caps,' · ');}
   if(j.status==='failed'){const msg=document.createElement('small');msg.textContent=j.error||'Unknown error';d.append(msg);const retry=document.createElement('button');retry.textContent='Retry';retry.onclick=async()=>{const response=await fetch(api('/api/jobs/'+j.id+'/retry'),{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify({collection:selectedCollection()})});if(!response.ok){const data=await response.json().catch(()=>({}));alert(data.error||'Retry failed');return;}refreshJobs()};d.append(retry,' ');}
   const details=document.createElement('a');details.href=api('/job.php')+'?id='+encodeURIComponent(j.id)+kept;details.textContent='Details';d.append(details,' · ');const log=document.createElement('a');log.href=api('/api/jobs/'+j.id+'/log');log.target='_blank';log.rel='noopener';log.textContent='Log';d.append(log);
   if(j.status!=='processing'){d.append(' · ');const del=document.createElement('button');del.textContent='Delete';del.dataset.delete=j.id;del.dataset.title=j.display_title||j.title;del.dataset.views=String(Number(j.views||0));del.dataset.lastViewed=j.last_viewed_at||'';d.append(del);}
   tr.append(a,b,c,whenCell,d);tbody.append(tr);
  }
 }catch(e){console.warn('Could not refresh status',e)}
}
function refresh(){
 if(document.getElementById('files')||document.getElementById('yaml-census')) refreshIncoming();
 if(document.getElementById('jobs')) refreshJobs();
}
function scanProgress(text){
 let last=null;
 for(const match of text.matchAll(/^progress (\d+)\/(\d+)$/gm)) last=match;
 if(!last) return '';
 return last[1]+' of '+last[2];
}
function scanMessage(text, running){
 if(running){
  const progress=scanProgress(text);
  const head=progress?('Scanning media.yaml, '+progress+'.'):'Scanning media.yaml.';
  return head+' Once the media.yaml scan process has started, you can close the browser.';
 }
 const queued=(text.match(/^Queued: (\d+)/m)||[])[1];
 const missing=(text.match(/^Missing files: (\d+)/m)||[])[1];
 const already=Number((text.match(/^Already queued: (\d+)/m)||[])[1]||0)+Number((text.match(/^Already processing: (\d+)/m)||[])[1]||0)+Number((text.match(/^Already completed: (\d+)/m)||[])[1]||0);
 const error=(text.match(/^ERROR: (.*)$/m)||[])[1];
 if(error) return error;
 if(queued==null) return text.trim()?'Scan finished.':'Scanning media.yaml…';
 let message='Queued '+queued+'.';
 if(missing && missing!=='0') message+=' '+missing+' named files are not in the folder.';
 if(already) message+=' '+already+' already had a job.';
 return message;
}
async function readScan(collection){
 const r=await fetch(api('/api/collections/'+encodeURIComponent(collection)+'/queue'),{cache:'no-store'});
 const text=await r.text();
 let data;
 try{data=JSON.parse(text);}catch{throw new Error((text||'Could not read the scan').replace(/<[^>]+>/g,' ').replace(/\s+/g,' ').trim().slice(0,240));}
 if(!r.ok) throw new Error(data.error||'Could not read the scan');
 return data;
}
function markMediaScan(activeButton, busyLabel){
 document.querySelectorAll('button[data-process]').forEach(el=>{
  el.disabled=true;
  if(el===activeButton){
   el.classList.add('busy');
   el.textContent=busyLabel;
   el.setAttribute('aria-busy','true');
  }else{
   el.title='A media.yaml scan is already running';
  }
 });
}
function clearMediaScan(activeButton, restoreLabel){
 document.querySelectorAll('button[data-process]').forEach(el=>{
  el.disabled=false;
  el.classList.remove('busy');
  el.textContent='Process';
  el.removeAttribute('aria-busy');
  el.removeAttribute('title');
 });
 if(activeButton && activeButton.id==='queue-yaml' && activeButton.isConnected){
  activeButton.disabled=false;
  activeButton.classList.remove('busy');
  activeButton.textContent=restoreLabel;
  activeButton.removeAttribute('aria-busy');
 }
}
async function runMediaScan(collection, path, button, statusEl, busyLabel){
 if(mediaScan!==null) return;
 if(!collection){ if(statusEl) statusEl.textContent='Choose a collection.'; return; }
 mediaScan={collection, path, button};
 const restoreLabel=button.textContent;
 button.disabled=true;
 button.classList.add('busy');
 button.textContent=busyLabel;
 button.setAttribute('aria-busy','true');
 markMediaScan(button, busyLabel);
 if(statusEl) statusEl.textContent=scanMessage('', true);
 try{
  const started=await fetch(api('/api/collections/'+encodeURIComponent(collection)+'/queue'),{
   method:'POST',
   headers:{'Content-Type':'application/json'},
   body:JSON.stringify(path?{path}:{}),
  });
  const startedText=await started.text();
  let data;
  try{data=JSON.parse(startedText);}catch{throw new Error((startedText||'Could not queue media.yaml').replace(/<[^>]+>/g,' ').replace(/\s+/g,' ').trim().slice(0,240));}
  if(!started.ok) throw new Error(data.error||'Could not queue media.yaml');
  while(data.running){
   await new Promise(resolve=>setTimeout(resolve,2000));
   data=await readScan(collection);
   const progress=scanProgress(data.output||'');
   if(progress) button.textContent=busyLabel+' · '+progress;
   if(statusEl) statusEl.textContent=scanMessage(data.output||'', true);
  }
  if(statusEl) statusEl.textContent=scanMessage(data.output||'', false);
 }catch(err){
  if(statusEl) statusEl.textContent=err.message;
 }finally{
  mediaScan=null;
  clearMediaScan(button, restoreLabel);
  refresh();
 }
}
const form=document.getElementById('upload');
if(form){
const fileInput=form.querySelector('input[type=file]');
const fileName=document.getElementById('file-name');
if(fileInput) fileInput.addEventListener('change',()=>{
 const chosen=fileInput.files[0];
 if(fileName) fileName.textContent=chosen?chosen.name:'No file chosen';
 uploadDerivedKey=chosen?logicalKeyFromPath(chosen.name):'';
 if(logicalKeyField) logicalKeyField.placeholder=uploadDerivedKey||'Optional';
 showDefaultKey(document.getElementById('logical-key-note'), uploadDerivedKey);
 watchLogicalKey(logicalKeyField, uploadDerivedKey, document.getElementById('logical-key-replace'));
});
const queueYaml=document.getElementById('queue-yaml');
if(queueYaml) queueYaml.addEventListener('click',()=>{
 runMediaScan(form.collection.value.trim(), '', queueYaml, document.getElementById('upload-status'), 'Processing media.yaml');
});
form.addEventListener('submit',async e=>{
 e.preventDefault();const output=document.getElementById('upload-status');
 if(e.submitter&&e.submitter.closest('#bulk-mode'))return;
 const fileMode=document.getElementById('file-mode');
 if(!fileInput||!fileMode||fileMode.hidden){return;}
 if(!fileInput.files.length){output.textContent='Choose a file to upload.';return;}
 if(!form.collection.value.trim()){output.textContent='Choose a collection.';return;}
 output.textContent='Uploading…';
 try{
  const r=await fetch(api('/api/uploads'),{method:'POST',body:new FormData(form)});
  const text=await r.text();
  let data;
  try{data=JSON.parse(text);}catch{throw new Error((text||'Upload failed').replace(/<[^>]+>/g,' ').replace(/\s+/g,' ').trim().slice(0,240));}
  if(!r.ok)throw new Error(data.error||'Upload failed');
  const slot=(data.placements||[])[0];
  const where=slot?slot.collection+'/'+slot.logical_key+' ':'';
  output.textContent=(data.status==='completed'?'Already available ':data.status==='queued'?'Queued ':'Saved ')+where+data.id;
  form.title.value='';
  form.logical_key.value='';
  fileInput.value='';
  fileName.textContent='No file chosen';
  refresh();
 }catch(err){output.textContent=err.message;}
});
}
function syncCollectionUrl(){
 if(!collectionField) return;
 const url=new URL(location.href);
 const slug=collectionField.value.trim();
 if((url.searchParams.get('collection')||'')===slug) return;
 if(slug) url.searchParams.set('collection', slug);
 else url.searchParams.delete('collection');
 history.replaceState(null, '', url);
}
if(collectionField){
 collectionField.addEventListener('change',()=>{
  syncCollectionUrl();
  location.assign(location.href);
 });
 syncCollectionUrl();
}
const storeFile=document.getElementById('store-file');
if(storeFile){
 const input=storeFile.querySelector('input[type=file]');
 const upload=storeFile.querySelector('button[type=submit]');
 if(input&&upload) input.addEventListener('change',()=>{ upload.disabled=!input.files.length; });
 storeFile.addEventListener('submit', async (event)=>{
  event.preventDefault();
  const collection=selectedCollection();
  const status=document.getElementById('files-status');
  if(!collection){ if(status) status.textContent='Choose a collection.'; return; }
  if(!input||!input.files.length){ if(status) status.textContent='Select a file.'; return; }
  const open=String(window.VIDEO_FOLDER||'').replace(/^\/+|\/+$/g,'');
  const body=new FormData();
  body.append('file', input.files[0]);
  if(open) body.append('path', open);
  const restore=upload?upload.textContent:'Upload file';
  if(upload){ upload.disabled=true; upload.textContent='Uploading…'; }
  if(status && status.textContent==='Collection does not match') status.textContent='';
  try{
   const r=await fetch(api('/api/collections/'+encodeURIComponent(collection)+'/files'),{method:'POST',body});
   const text=await r.text();
   let data={};
   try{data=JSON.parse(text);}catch{throw new Error((text||'Upload failed').replace(/<[^>]+>/g,' ').replace(/\s+/g,' ').trim().slice(0,240));}
   if(!r.ok) throw new Error(data.error||'Upload failed');
   input.value='';
   if(status) status.textContent='Stored '+(data.path||'file')+'.';
   refresh();
  }catch(err){
   if(status) status.textContent=err.message;
  }finally{
   if(upload){ upload.disabled=!input.files.length; upload.textContent=restore; }
  }
 });
}
const newFolder=document.getElementById('new-folder');
if(newFolder) newFolder.addEventListener('submit', async (event)=>{
 event.preventDefault();
 const collection=selectedCollection();
 const status=document.getElementById('files-status');
 const name=newFolder.name.value.trim();
 if(!collection){ if(status) status.textContent='Choose a collection.'; return; }
 if(!name || name.includes('/') || name.includes('\\') || name==='.' || name==='..' || name.startsWith('.')){
  if(status) status.textContent='Type a folder name.';
  return;
 }
 const open=String(window.VIDEO_FOLDER||'').replace(/^\/+|\/+$/g,'');
 const path=open?open+'/'+name:name;
 const button=newFolder.querySelector('button[type=submit]');
 if(button) button.disabled=true;
 try{
  const r=await fetch(api('/api/collections/'+encodeURIComponent(collection)+'/folders'),{
   method:'POST',
   headers:{'Content-Type':'application/json'},
   body:JSON.stringify({path}),
  });
  const text=await r.text();
  let data={};
  try{data=JSON.parse(text);}catch{throw new Error((text||'Could not create the folder').replace(/<[^>]+>/g,' ').replace(/\s+/g,' ').trim().slice(0,240));}
  if(!r.ok) throw new Error(data.error||'Could not create the folder');
  newFolder.name.value='';
  if(status) status.textContent='Created '+(data.path||path)+'.';
  refresh();
 }catch(err){
  if(status) status.textContent=err.message;
 }finally{
  if(button) button.disabled=false;
 }
});
document.querySelector('main').addEventListener('click', async (event) => {
  const copy = event.target.closest('button[data-copy]');
  if (copy) {
    const restoreTitle = copy.title || 'Copy embed link';
    const restoreLabel = copy.getAttribute('aria-label') || restoreTitle;
    const textButton = copy.classList.contains('texty');
    const restoreText = textButton ? copy.textContent : '';
    const restore = () => {
      copy.classList.remove('copied');
      copy.title = restoreTitle;
      copy.setAttribute('aria-label', restoreLabel);
      if (textButton) copy.textContent = restoreText;
    };
    try {
      await navigator.clipboard.writeText(copy.dataset.copy);
      copy.classList.add('copied');
      copy.title = 'Copied';
      copy.setAttribute('aria-label', 'Copied');
      if (textButton) copy.textContent = 'Copied';
      setTimeout(restore, 1200);
    } catch (err) {
      copy.title = 'Copy failed';
      setTimeout(restore, 1200);
    }
    return;
  }
  const processButton = event.target.closest('button[data-process]');
  if (processButton) {
    runMediaScan(selectedCollection(), processButton.dataset.process || '', processButton, document.getElementById('files-status'), 'Processing');
    return;
  }
  const enqueueButton = event.target.closest('button[data-enqueue]');
  if (enqueueButton) {
    openEnqueue(enqueueButton.dataset.enqueue || '', enqueueButton.dataset.enqueueName || '');
    return;
  }
  const fileButton = event.target.closest('button[data-remove-file],button[data-remove-folder]');
  if (fileButton) {
    const folder = fileButton.hasAttribute('data-remove-folder');
    const path = folder ? fileButton.dataset.removeFolder : fileButton.dataset.removeFile;
    const collection = selectedCollection();
    if (!path || !collection) return;
    const message = folder
      ? 'Delete the folder "' + path + '" and everything inside it? A published video stays until you delete its job.'
      : 'Delete "' + path + '" from this collection? A published video that came from it stays until you delete the job.';
    if (!confirm(message)) return;
    fileButton.disabled = true;
    try {
      const r = await fetch(api('/api/collections/' + encodeURIComponent(collection) + '/files'), {
        method: 'DELETE',
        headers: {'Content-Type': 'application/json'},
        body: JSON.stringify(folder ? {path, folder: true} : {path}),
      });
      const text = await r.text();
      let data = {};
      try { data = JSON.parse(text); } catch { throw new Error((text || 'Delete failed').replace(/<[^>]+>/g, ' ').replace(/\s+/g, ' ').trim().slice(0, 240)); }
      if (!r.ok) throw new Error(data.error || 'Delete failed');
      refresh();
    } catch (err) {
      fileButton.disabled = false;
      alert(err.message);
    }
    return;
  }
  const opener = event.target.closest('[data-browse]');
  if (opener) {
    browsePath = opener.getAttribute('data-browse') || '';
    browseCollection = selectedCollection();
    rememberFolder();
    refreshIncoming();
    return;
  }
  const button = event.target.closest('button[data-delete]');
  if (!button || button.closest('#panel-library')) return;
  if (!(await confirmVideoDelete(button, 'This removes the published video, the job, and any collection key that points at it. The file in the collection stays.'))) return;
  button.disabled = true;
  try {
    const r = await fetch(api('/api/jobs/' + button.dataset.delete), {method:'DELETE', headers:{'Content-Type':'application/json'}, body:JSON.stringify({collection:selectedCollection()})});
    const text = await r.text();
    let data = {};
    try { data = JSON.parse(text); } catch { throw new Error((text || 'Delete failed').replace(/<[^>]+>/g, ' ').replace(/\s+/g, ' ').trim().slice(0, 240)); }
    if (!r.ok) throw new Error(data.error || 'Delete failed');
    refresh();
  } catch (err) {
    button.disabled = false;
    alert(err.message);
  }
});
const enqueueDialog=document.getElementById('enqueue-dialog');
const enqueueForm=document.getElementById('enqueue-form');
let enqueuePath='';
let enqueueBusy=false;
if(enqueueDialog) enqueueDialog.addEventListener('cancel', event=>{
 if(enqueueBusy) event.preventDefault();
});
let uploadDerivedKey='';
let keyWatchTimer=null;
let keyWatchToken=0;
function watchLogicalKey(input, derived, note){
 clearTimeout(keyWatchTimer);
 const collection=typeof selectedCollection==='function'?selectedCollection():'';
 const typed=input&&input.value.trim();
 keyWatchTimer=setTimeout(()=>showLogicalKeyReplacement(note, collection, typed||derived||''), 150);
}
async function showLogicalKeyReplacement(note, collection, key){
 if(!note) return;
 const token=++keyWatchToken;
 note.hidden=true;
 note.replaceChildren();
 if(!collection||!key) return;
 try{
  const r=await fetch(api('/api/keys?collection='+encodeURIComponent(collection)+'&key='+encodeURIComponent(key)),{cache:'no-store'});
  if(!r.ok||token!==keyWatchToken) return;
  const data=await r.json();
  const place=data.placement;
  if(token!==keyWatchToken||!place) return;
  const title=place.display_title||place.title||'the current video';
  note.append('This logical key already points at '+title+'. Queuing this file will replace the video under ');
  const code=document.createElement('code');
  code.textContent=place.logical_key||key;
  note.append(code, '.');
  note.hidden=false;
 }catch(e){}
}
function showDefaultKey(note, key){
 if(!note) return;
 note.replaceChildren();
 if(!key){
  note.textContent='Choose a file. If you leave the logical key blank, we\'ll make one from its name.';
  return;
 }
 note.append('If you leave the logical key blank, we\'ll use ');
 const code=document.createElement('code');
 code.textContent=key;
 note.append(code, '.');
}
function openEnqueue(path, name){
 enqueuePath=path;
 const label=document.getElementById('enqueue-file');
 const key=document.getElementById('enqueue-key');
 const captions=document.getElementById('enqueue-captions');
 const error=document.getElementById('enqueue-error');
 if(label) label.textContent=name||path;
 const derived=logicalKeyFromPath(path);
 if(key){key.value='';key.placeholder=derived||'Optional';}
 const note=document.getElementById('enqueue-key-note');
 if(derived) showDefaultKey(note, derived);
 else if(note) note.textContent='Type a logical key. This file name cannot be turned into one.';
 watchLogicalKey(key, derived, document.getElementById('enqueue-key-replace'));
 if(captions) captions.checked=true;
 if(error){error.hidden=true;error.textContent='';}
 if(enqueueDialog) enqueueDialog.showModal();
 if(key) key.focus();
}
const enqueueKeyInput=document.getElementById('enqueue-key');
if(enqueueKeyInput) enqueueKeyInput.addEventListener('input',()=>watchLogicalKey(enqueueKeyInput, logicalKeyFromPath(enqueuePath), document.getElementById('enqueue-key-replace')));
if(logicalKeyField) logicalKeyField.addEventListener('input',()=>watchLogicalKey(logicalKeyField, uploadDerivedKey, document.getElementById('logical-key-replace')));
const enqueueCancel=document.getElementById('enqueue-cancel');
if(enqueueCancel&&enqueueDialog) enqueueCancel.addEventListener('click', ()=>enqueueDialog.close());
if(enqueueForm) enqueueForm.addEventListener('submit', async (event)=>{
 event.preventDefault();
 if(enqueueBusy) return;
 const collection=selectedCollection();
 const key=document.getElementById('enqueue-key');
 const captions=document.getElementById('enqueue-captions');
 const error=document.getElementById('enqueue-error');
 const submit=enqueueForm.querySelector('button[type=submit]');
 if(!collection||!enqueuePath) return;
 enqueueBusy=true;
 const controls=[...enqueueForm.querySelectorAll('input, button')];
 controls.forEach(el=>{el.disabled=true;});
 if(submit){
  submit.classList.add('busy');
  submit.textContent='Enqueueing…';
  submit.setAttribute('aria-busy','true');
 }
 try{
  const r=await fetch(api('/api/jobs'),{
   method:'POST',
   headers:{'Content-Type':'application/json'},
   body:JSON.stringify({
    collection,
    source:enqueuePath,
    logical_key:key?key.value.trim():'',
    captions:!captions||captions.checked,
   }),
  });
  const text=await r.text();
  let data={};
  try{data=JSON.parse(text);}catch{throw new Error((text||'Could not enqueue').replace(/<[^>]+>/g,' ').replace(/\s+/g,' ').trim().slice(0,240));}
  if(!r.ok) throw new Error(data.error||'Could not enqueue');
  const placed=(data.placements||[])[0];
  const used=(key&&key.value.trim())||(placed?placed.logical_key:'');
  const where=used?used+' ':'';
  const verb=data.status==='completed'?'Already available':data.status==='queued'?'Queued':'Saved';
  const statusLine=document.getElementById('files-status');
  if(statusLine) statusLine.textContent=verb+' '+(where||'')+(data.display_title||enqueuePath);
  if(enqueueDialog) enqueueDialog.close();
  refresh();
 }catch(err){
  if(error){error.hidden=false;error.textContent=err.message;}
 }finally{
  enqueueBusy=false;
  controls.forEach(el=>{el.disabled=false;});
  if(submit){
   submit.classList.remove('busy');
   submit.textContent='Enqueue';
   submit.removeAttribute('aria-busy');
  }
 }
});
document.addEventListener('collection-changed', refresh);
const tablist=document.querySelector('.tablist');
if(tablist){
 tablist.addEventListener('keydown', event=>{
  if(!['ArrowRight','ArrowLeft','Home','End'].includes(event.key)) return;
  const tabs=[...tablist.querySelectorAll('[role=tab]')];
  const current=tabs.findIndex(tab=>tab.getAttribute('aria-selected')==='true');
  let next=current<0?0:current;
  if(event.key==='ArrowRight') next=(next+1)%tabs.length;
  else if(event.key==='ArrowLeft') next=(next-1+tabs.length)%tabs.length;
  else if(event.key==='Home') next=0;
  else next=tabs.length-1;
  event.preventDefault();
  location.assign(tabs[next].href);
 });
}
if(document.getElementById('files')) refreshIncoming();
if(document.getElementById('jobs')){refreshJobs();setInterval(refreshJobs,5000);}
