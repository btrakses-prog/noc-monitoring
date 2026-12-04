(()=> {
 'use strict';
 const routers=window.NOC_PPPOE_ROUTERS||[],mode=window.NOC_PPPOE_MODE||'online';
 const rowsEl=document.getElementById('pppRows');
 const totalEl=document.getElementById('pppTotal');
 const connectedEl=document.getElementById('pppRoutersOnline');
 const updatedEl=document.getElementById('pppUpdated');
 const searchEl=document.getElementById('pppSearch');
 const filterEl=document.getElementById('pppRouterFilter');
 const infoEl=document.getElementById('pppInfo');
 const pageInfoEl=document.getElementById('pppPageInfo');
 const pageLabelEl=document.getElementById('pppPageLabel');
 const pageButtonsEl=document.getElementById('pppPageButtons');
 const prevEl=document.getElementById('pppPrev');
 const nextEl=document.getElementById('pppNext');
 const perPageEl=document.getElementById('pppPerPage');
 const paginationEl=document.getElementById('pppPagination');
 let page=1,perPage=20,pages=1,total=0,currentRows=[];
 let busy=false,listBusy=false,searchTimer=null,refreshTimer=null;
 const enrichCache=new Map();
 const sourceState=new Map();
 const enrichStatusByRouter=new Map();
 function enrichmentStatusText(){return [...enrichStatusByRouter.values()].filter(Boolean).join(' ; ')}

 function apiUrl(file){return new URL('api/'+file,location.href)}
 async function getJson(url,options={},timeoutMs=25000){
  const controller=new AbortController();
  const timer=setTimeout(()=>controller.abort(),timeoutMs);
  try{
   const res=await fetch(url,{credentials:'same-origin',cache:'no-store',signal:controller.signal,...options});
   const raw=await res.text();let data;
   try{data=JSON.parse(raw)}catch(_){throw Error('Respons server bukan JSON (HTTP '+res.status+').')}
   if(!res.ok||!data.ok)throw Error(data.error||('HTTP '+res.status));
   return data;
  }finally{clearTimeout(timer)}
 }
 function addCell(tr,value,cls){
  const td=document.createElement('td');
  td.textContent=(value===null||value===undefined||value==='')?'—':String(value);
  if(cls)td.className=cls;tr.appendChild(td);return td;
 }
 function addLinkCell(tr,label,url){
  const td=document.createElement('td');
  if(url){
   const a=document.createElement('a');a.href=url;a.target='_blank';a.rel='noopener';a.textContent=label;a.title='Buka alamat IP pelanggan';td.appendChild(a);
   const cp=document.createElement('button');cp.className='btn btn-sm btn-link p-0 ms-2';cp.innerHTML='<i class="bi bi-copy"></i>';cp.title='Salin IP';cp.addEventListener('click',()=>navigator.clipboard?.writeText(label));td.appendChild(cp);
  }else td.textContent='—';
  tr.appendChild(td);
 }
 function showEmpty(message){
  rowsEl.replaceChildren();const tr=document.createElement('tr'),td=document.createElement('td');
  td.colSpan=mode==='online'?9:7;td.className='text-center text-secondary py-5';td.textContent=message;tr.appendChild(td);rowsEl.appendChild(tr);
 }
 function renderRows(){
  rowsEl.replaceChildren();
  if(!currentRows.length){showEmpty(total?'Tidak ada data pada halaman ini.':(mode==='online'?'Tidak ada sesi PPPoE aktif.':'Tidak ada akun PPPoE offline.'));return}
  currentRows.forEach(x=>{
   const tr=document.createElement('tr');
   if(x._stale){tr.title='Data cache terakhir; pembaruan router sedang tertunda.';tr.classList.add('table-warning')}
   if(mode==='online'){
    addCell(tr,x.router_name);
    addCell(tr,x.username,'fw-semibold');
    addLinkCell(tr,x.ip_address,x.ip_address&&x.ip_address!=='—'?'http://'+x.ip_address:null);
    addCell(tr,x.caller_id,'font-monospace small');
    addCell(tr,x.uptime);
    addCell(tr,x.ont_serial,'font-monospace small');
    addCell(tr,[x.ont_manufacturer,x.ont_model].filter(Boolean).join(' · '));
    const rx=addCell(tr,x.rx_power===null||x.rx_power===''?'Belum tersedia':Number(x.rx_power).toFixed(2)+' dBm');
    if(x.rx_power!==null&&x.rx_power!=='')rx.className=Number(x.rx_power)<-27?'text-danger fw-semibold':'fw-semibold';
    const acs=addCell(tr,x.acs_found?(x._acs_stale?'Cache':'Tersedia'):'Belum dicocokkan');
    acs.className=x.acs_found?'text-success':'text-secondary';
   }else{
    addCell(tr,x.router_name);addCell(tr,x.username,'fw-semibold');addCell(tr,x.profile);addCell(tr,x.service);addCell(tr,x.last_logged_out);addCell(tr,x.last_caller_id,'font-monospace small');
    const st=addCell(tr,x.disabled?'Disabled':'Aktif, sedang offline');st.className=x.disabled?'text-danger':'text-secondary';
   }
   rowsEl.appendChild(tr);
  });
 }
 function renderPager(){
  const start=total===0?0:((page-1)*perPage)+1;
  const end=Math.min(total,page*perPage);
  pageInfoEl.textContent=`Menampilkan ${start}–${end} dari ${total} akun`;
  pageLabelEl.textContent=`Halaman ${page} dari ${pages}`;
  prevEl.disabled=page<=1;nextEl.disabled=page>=pages;
  pageButtonsEl.replaceChildren();
  const first=Math.max(1,Math.min(page-2,Math.max(1,pages-4)));
  const last=Math.min(pages,first+4);
  if(first>1){addPageButton(1);if(first>2){const dots=document.createElement('span');dots.className='px-1 text-secondary';dots.textContent='…';pageButtonsEl.appendChild(dots)}}
  for(let p=first;p<=last;p++)addPageButton(p);
  if(last<pages){if(last<pages-1){const dots=document.createElement('span');dots.className='px-1 text-secondary';dots.textContent='…';pageButtonsEl.appendChild(dots)}addPageButton(pages)}
  paginationEl.hidden=routers.length===0;
 }
 function addPageButton(value){
  const b=document.createElement('button');b.type='button';b.className='btn btn-sm '+(value===page?'btn-primary':'btn-outline-secondary');b.textContent=String(value);b.disabled=value===page;b.addEventListener('click',()=>{page=value;loadPage()});pageButtonsEl.appendChild(b);
 }
 function applyAcsEnrichment(){
  if(mode!=='online')return;
  let changed=false;
  currentRows.forEach(row=>{
   const key=String(row.router_id)+':'+String(row.username).toLowerCase();
   const item=enrichCache.get(key);
   if(item){Object.assign(row,item.data);row._acs_stale=item.stale;changed=true}
  });
  if(changed)renderRows();
 }
 async function enrichCurrentPage(){
  if(mode!=='online'||!currentRows.length)return;
  applyAcsEnrichment();
  const groups=new Map(),now=Date.now();
  currentRows.forEach(row=>{
   const key=String(row.router_id)+':'+String(row.username).toLowerCase();
   const cached=enrichCache.get(key);
   if(cached&&now-cached.at<60000)return;
   if(!groups.has(String(row.router_id)))groups.set(String(row.router_id),[]);
   groups.get(String(row.router_id)).push(row.username);
  });
  await Promise.all([...groups.entries()].map(async ([routerId,usernames])=>{
   const body=new URLSearchParams();body.set('router_id',routerId);usernames.forEach(u=>body.append('usernames[]',u));
   try{
    const data=await getJson(apiUrl('pppoe-enrich.php'),{method:'POST',headers:{'Content-Type':'application/x-www-form-urlencoded;charset=UTF-8'},body},45000);
    usernames.forEach(username=>{
     const item=data.items?.[username]||{ont_serial:'',ont_manufacturer:'',ont_model:'',rx_power:null,rx_path:'',acs_found:false};
     enrichCache.set(routerId+':'+username.toLowerCase(),{data:item,stale:!!data.stale,at:Date.now()});
    });
    const matched=Number(data.matched_count||0),requested=Number(data.requested_count||usernames.length);
    let statusText=data.status||`cocok ${matched}/${requested} username`;
    statusText+=` (${matched}/${requested})`;
    if(matched===0&&Number(data.index_entries||0)>0)statusText+=' · parameter PPP username ONT belum cocok';
    if(data.stale)statusText+=' · menggunakan cache lama';
    if(data.warning)statusText+=' · '+data.warning;
    enrichStatusByRouter.set(String(routerId),statusText);
   }catch(error){
    // Keep the PPPoE table visible, but surface the enrichment failure to the operator.
    enrichStatusByRouter.set(String(routerId),'gagal: '+error.message);
    console.warn('GenieACS enrichment:',error.message);
   }
  }));
  applyAcsEnrichment();
  const enrichStatus=enrichmentStatusText();
  if(enrichStatus){const base=infoEl.textContent.split(/(?:^| · )GenieACS:/)[0].trim();infoEl.textContent=(base?base+' · ':'')+'GenieACS: '+enrichStatus;}
 }
 async function loadPage(){
  if(listBusy)return;listBusy=true;
  try{
   const u=apiUrl('pppoe-list.php');
   u.searchParams.set('mode',mode);u.searchParams.set('page',String(page));u.searchParams.set('per_page',String(perPage));
   u.searchParams.set('router_id',filterEl.value||'');u.searchParams.set('q',searchEl.value||'');
   const data=await getJson(u,{},20000);
   page=data.page;pages=data.pages;total=data.total;currentRows=Array.isArray(data.items)?data.items:[];
   const count=mode==='online'?data.counts.online:data.counts.offline;
   totalEl.textContent=String(count??total);
   connectedEl.textContent=String(data.routers_connected??0);
   updatedEl.textContent=data.updated_at?new Date(data.updated_at.replace(' ','T')).toLocaleTimeString('id-ID'):'—';
   renderRows();renderPager();
   const notes=[];
   const enrichStatus=enrichmentStatusText();
   if(enrichStatus)notes.push('GenieACS: '+enrichStatus);
   if(Array.isArray(data.stale_routers)&&data.stale_routers.length)notes.push('Cache tertunda: '+data.stale_routers.join(', '));
   if(Array.isArray(data.errors)&&data.errors.length)notes.push(data.errors.length+' peringatan: '+data.errors[0]);
   infoEl.textContent=notes.length?notes.join(' · '):`Data tersimpan di cache · ${data.routers_total} router dipantau`;
   infoEl.title=(data.errors||[]).join('\n');
   enrichCurrentPage();
  }catch(error){
   infoEl.textContent='Gagal memuat daftar: '+error.message;
   if(!currentRows.length)showEmpty('Tidak dapat mengambil data. Periksa koneksi router dan log server.');
  }finally{listBusy=false}
 }
 async function refreshSources(force=false){
  if(busy)return;busy=true;
  const failures=[];
  try{
   await Promise.all(routers.map(async router=>{
    const u=apiUrl('pppoe-source.php');u.searchParams.set('router_id',router.id);if(force)u.searchParams.set('force','1');
    try{
     const data=await getJson(u,{},35000);
     sourceState.set(String(router.id),data);
    }catch(error){failures.push(router.name+': '+error.message)}
   }));
   await loadPage();
   if(failures.length){infoEl.textContent=failures.length+' router gagal diperbarui: '+failures[0]+' · data cache tetap ditampilkan bila tersedia';infoEl.title=failures.join('\n')}
   else if(!routers.length){infoEl.textContent='Belum ada router terdaftar.';showEmpty('Belum ada router. Tambahkan router terlebih dahulu.');}
  }finally{busy=false}
 }
 searchEl.addEventListener('input',()=>{clearTimeout(searchTimer);searchTimer=setTimeout(()=>{page=1;loadPage()},300)});
 filterEl.addEventListener('change',()=>{page=1;loadPage()});
 perPageEl.addEventListener('change',()=>{perPage=Math.max(20,Math.min(100,Number(perPageEl.value)||20));page=1;loadPage()});
 prevEl.addEventListener('click',()=>{if(page>1){page--;loadPage()}});
 nextEl.addEventListener('click',()=>{if(page<pages){page++;loadPage()}});
 document.getElementById('refreshPppoe').addEventListener('click',()=>refreshSources(true));
 perPage=Number(perPageEl.value)||20;
 refreshSources(false);
 const pollSeconds=Math.max(5,Number(document.body.dataset.pollSeconds||5));
 refreshTimer=setInterval(()=>refreshSources(false),pollSeconds*1000);
 window.addEventListener('beforeunload',()=>{clearInterval(refreshTimer);clearTimeout(searchTimer)});
})();
