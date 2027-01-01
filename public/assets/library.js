(() => {
const libraryPageSize=20;
let libraryPage=0;
let libraryRestored=false;
const librarySearch=document.getElementById('library-search');
const librarySort=document.getElementById('library-sort');
function libraryCollection(){
 return typeof selectedCollection==='function'?selectedCollection():'';
}
function libraryMemoryKey(){
 return 'tsugi-video-library:v2:'+libraryCollection();
}
function restoreLibrary(){
 if(libraryRestored) return;
 libraryRestored=true;
 try{
  const saved=JSON.parse(sessionStorage.getItem(libraryMemoryKey())||'null');
  if(!saved||typeof saved!=='object') return;
  libraryPage=Number(saved.page)||0;
  if(typeof saved.q==='string'&&librarySearch) librarySearch.value=saved.q;
  if(typeof saved.sort==='string'&&librarySort&&[...librarySort.options].some(option=>option.value===saved.sort)) librarySort.value=saved.sort;
 }catch(e){}
}
function rememberLibrary(){
 try{
  sessionStorage.setItem(libraryMemoryKey(), JSON.stringify({
   page:libraryPage,
   q:librarySearch?librarySearch.value:'',
   sort:librarySort?librarySort.value:'',
  }));
 }catch(e){}
}
function libraryHref(page, id, key){
 const params=new URLSearchParams({id});
 const collection=libraryCollection();
 if(collection) params.set('collection', collection);
 if(key) params.set('key', key);
 return api('/'+page+'?'+params.toString());
}
function libraryCaptionKey(j){
 const collection=libraryCollection();
 if(!collection) return '';
 const slots=(j.placements||[]).filter(slot=>!slot.pending && String(slot.collection||'').toLowerCase()===collection.toLowerCase());
 return slots.length===1 ? slots[0].logical_key : '';
}
function showLibraryCount(counts){
 const el=document.getElementById('library-count');
 if(!el) return;
 if(!counts){el.textContent='Videos';return;}
 const n=['queued','processing','completed','failed'].reduce((sum,key)=>sum+(Number(counts[key])||0),0);
 el.textContent=n.toLocaleString()+(n===1?' video':' videos');
}
function libraryEmpty(message){
 showLibraryCount(null);
 const tbody=document.getElementById('library');
 if(!tbody) return;
 tbody.replaceChildren();
 const tr=document.createElement('tr');
 const td=document.createElement('td');
 td.colSpan=6;td.className='muted';td.textContent=message;
 tr.append(td);tbody.append(tr);
 const page=document.getElementById('library-page');
 if(page) page.textContent='';
 const prev=document.getElementById('library-prev');
 const next=document.getElementById('library-next');
 if(prev) prev.disabled=true;
 if(next) next.disabled=true;
}
async function loadLibrary(){
 const tbody=document.getElementById('library');
 if(!tbody||!librarySearch||!librarySort) return;
 restoreLibrary();
 const collection=libraryCollection();
 if(!collection){
  libraryEmpty('Choose a collection.');
  return;
 }
 try{
  const [sort,dir]=(librarySort.value||'key:asc').split(':');
  const params=new URLSearchParams({limit:String(libraryPageSize),offset:String(libraryPage*libraryPageSize),sort,dir,q:librarySearch.value.trim(),collection});
  const r=await fetch(api('/api/jobs?'+params),{cache:'no-store'});
  if(!r.ok){libraryEmpty('Could not load videos.');return;}
  const data=await r.json();
  const jobs=data.jobs||[];
  const total=data.total||0;
  showLibraryCount(data.counts);
  const tbody=document.getElementById('library');
  tbody.replaceChildren();
  if(!jobs.length && libraryPage>0 && total>0){libraryPage=Math.max(0,Math.ceil(total/libraryPageSize)-1);return loadLibrary();}
  if(!jobs.length){
   const tr=document.createElement('tr');
   const td=document.createElement('td');
   td.colSpan=6;td.className='muted';td.textContent='No videos';
   tr.append(td);tbody.append(tr);
  }
  for(const j of jobs){
   const tr=document.createElement('tr');
   const title=document.createElement('td');
   const titleLink=document.createElement('a');titleLink.href=libraryHref('job.php', j.id);titleLink.textContent=j.display_title||j.title;title.append(titleLink);
   if((j.display_title||j.title)!==j.original_name){const small=document.createElement('small');small.textContent=j.original_name;title.append(small);}
   const sha=document.createElement('small');sha.className='sha';sha.textContent=j.id;title.append(sha);
   const where=document.createElement('td');
   if(!(j.placements||[]).length) where.textContent='—';
   else slotLines(where,j);
   const status=document.createElement('td');status.textContent=j.status;if(j.status==='failed')status.className='status-failed';
   const views=document.createElement('td');views.className='nowrap';views.textContent=Number(j.views||0).toLocaleString();
   if(j.last_viewed_at){const seen=document.createElement('small');seen.textContent=ago(j.last_viewed_at);views.append(seen);}
   const completed=document.createElement('td');
   completed.className='nowrap';
   completed.textContent=j.status==='completed'?when(j.finished_at):'—';
   const took=elapsed(j.started_at,j.finished_at);
   if(took){const line=document.createElement('small');line.textContent='Encode '+took;completed.append(line);}
   const actions=document.createElement('td');
   const details=document.createElement('a');details.href=libraryHref('job.php', j.id);details.textContent='Details';
   actions.append(details,' · ');
   if(j.status==='completed'){
    const watch=document.createElement('a');watch.href=j.watch_url;watch.target='_blank';watch.rel='noopener';watch.textContent='Watch';
    const embed=document.createElement('a');embed.href=j.embed_url;embed.target='_blank';embed.rel='noopener';embed.textContent='Embed';
    const pair=document.createElement('span');pair.className='nowrap';pair.append(embed,copyEmbedButton(j.embed_url));
    const caps=document.createElement('a');caps.href=libraryHref('captions.php', j.id, libraryCaptionKey(j));caps.textContent='Captions';
    actions.append(watch,' · ',pair,' · ',caps,' · ');
   }
   const del=document.createElement('button');del.textContent='Delete';del.dataset.delete=j.id;del.dataset.title=j.display_title||j.title;del.dataset.views=String(Number(j.views||0));del.dataset.lastViewed=j.last_viewed_at||'';
   const owner=typeof j.owner_collection==='string'?j.owner_collection:'';
   const owns=owner!==''&&owner.toLowerCase()===collection.toLowerCase();
   if(j.status==='processing'||(!owns&&!window.VIDEO_SUPER)){
    del.disabled=true;
    if(j.status!=='processing') del.title=owner?('Owned by '+owner):'This video has no owner';
   }
   actions.append(del);
   tr.append(title,where,status,views,completed,actions);tbody.append(tr);
  }
  const start=total?libraryPage*libraryPageSize+1:0;
  document.getElementById('library-page').textContent=total?start+'–'+Math.min(total,start+jobs.length-1)+' of '+total:'0 videos';
  document.getElementById('library-prev').disabled=libraryPage<=0;
  document.getElementById('library-next').disabled=(libraryPage+1)*libraryPageSize>=total;
  rememberLibrary();
 }catch(e){console.warn('Could not load library',e);libraryEmpty('Could not load videos.');}
}
let libraryTimer=null;
function libraryChanged(){libraryPage=0;loadLibrary();}
if(librarySort) librarySort.addEventListener('change',libraryChanged);
if(librarySearch) librarySearch.addEventListener('input',()=>{clearTimeout(libraryTimer);libraryTimer=setTimeout(libraryChanged,200);});
const libraryPrev=document.getElementById('library-prev');
const libraryNext=document.getElementById('library-next');
if(libraryPrev) libraryPrev.addEventListener('click',()=>{if(libraryPage>0){libraryPage-=1;loadLibrary();}});
if(libraryNext) libraryNext.addEventListener('click',()=>{libraryPage+=1;loadLibrary();});
document.querySelector('main').addEventListener('click', async (event) => {
  const button = event.target.closest('#panel-library button[data-delete]');
  if (!button) return;
  if (!(await confirmVideoDelete(button, 'This removes the original, the published files, the job, and any collection key that points at it.'))) return;
  button.disabled = true;
  try {
    const r = await fetch(api('/api/jobs/' + button.dataset.delete), {method:'DELETE', headers:{'Content-Type':'application/json'}, body:JSON.stringify({collection: libraryCollection()})});
    const text = await r.text();
    let data = {};
    try { data = JSON.parse(text); } catch { throw new Error((text || 'Delete failed').replace(/<[^>]+>/g, ' ').replace(/\s+/g, ' ').trim().slice(0, 240)); }
    if (!r.ok) throw new Error(data.error || 'Delete failed');
    loadLibrary();
  } catch (err) {
    button.disabled = false;
    alert(err.message);
  }
});
if(document.getElementById('library')) loadLibrary();
})();
