(()=> {
 'use strict';
 const byId=id=>document.getElementById(id);
 const rows=byId('genieDeviceRows');
 const alertBox=byId('genieDeviceAlert');
 const search=byId('genieSearch');
 const statusFilter=byId('genieStatusFilter');
 const pageSizeSelect=byId('geniePageSize');
 let devices=[],busy=false,currentPage=1,pageSize=20,hasMore=false,cacheLabel='',searchTimer=null,activeController=null;

 const text=(value,fallback='—')=>{
   if(value===null||value===undefined||value==='')return fallback;
   return String(value);
 };
 const showAlert=(message,type='info')=>{
   alertBox.className='alert alert-'+type;
   alertBox.textContent=message;
 };
 const cell=(tr,value,cls='')=>{
   const td=document.createElement('td');
   td.textContent=text(value);
   if(cls)td.className=cls;
   tr.appendChild(td);
   return td;
 };
 function updatePager(){
   const prev=byId('geniePrevPage'),next=byId('genieNextPage'),label=byId('geniePageStatus');
   if(prev)prev.disabled=busy||currentPage<=1;
   if(next)next.disabled=busy||!hasMore;
   if(label)label.textContent='Halaman '+currentPage;
 }
 function render(){
   if(!rows)return;
   rows.replaceChildren();
   if(!devices.length){
     const tr=document.createElement('tr'),td=document.createElement('td');
     td.colSpan=7;td.className='text-center text-secondary py-5';
     td.textContent='Tidak ada perangkat pada halaman/filter ini.';
     tr.appendChild(td);rows.appendChild(tr);
   }
   devices.forEach(item=>{
     const tr=document.createElement('tr');
     const state=cell(tr,item.connection_status);
     state.className=item.connection_status==='Online'?'text-success fw-semibold':'text-secondary';
     cell(tr,item.serial_number,'font-monospace small fw-semibold');
     cell(tr,[item.manufacturer,item.model||item.product_class].filter(Boolean).join(' · '));
     cell(tr,(item.ppp_usernames||[]).join(', '));
     const rx=item.rx_power===null||item.rx_power===undefined?'Belum tersedia':Number(item.rx_power).toFixed(2)+' dBm';
     const rxCell=cell(tr,rx);
     if(item.rx_power!==null&&item.rx_power!==undefined){
       rxCell.className=Number(item.rx_power)<-27?'text-danger fw-semibold':'fw-semibold';
       rxCell.title=item.rx_path||'Parameter RX Power';
     }
     cell(tr,item.last_inform);
     cell(tr,item.device_id,'font-monospace small');
     rows.appendChild(tr);
   });
   const from=devices.length?((currentPage-1)*pageSize+1):0;
   const to=(currentPage-1)*pageSize+devices.length;
   byId('genieDeviceInfo').textContent='Menampilkan '+from+'–'+to+' perangkat pada halaman ini'+(cacheLabel?' · '+cacheLabel:'');
   updatePager();
 }
 async function load(force=false){
   if(activeController)activeController.abort();
   const controller=new AbortController();activeController=controller;
   busy=true;
   const button=byId('refreshGenieDevices');
   const old=button.innerHTML;
   button.disabled=true;
   button.innerHTML='<span class="spinner-border spinner-border-sm me-1"></span>Memuat';
   updatePager();
   if(!devices.length)showAlert('Mengambil halaman perangkat dari GenieACS NBI...','info');
   try{
     const url=new URL('api/genieacs.php',location.href);
     url.searchParams.set('action','devices');
     url.searchParams.set('server_id',String(window.NOC_GENIEACS_SERVER_ID||0));
     url.searchParams.set('page',String(currentPage));
     url.searchParams.set('per_page',String(pageSize));
     url.searchParams.set('q',(search?.value||'').trim());
     url.searchParams.set('status',statusFilter?.value||'');
     if(force)url.searchParams.set('refresh','1');
     const response=await fetch(url,{credentials:'same-origin',cache:'no-store',signal:controller.signal});
     const raw=await response.text();let data;
     try{data=JSON.parse(raw);}catch(_){const ct=response.headers.get('content-type')||'tidak diketahui';throw Error('Endpoint NOC mengembalikan respons non-JSON (HTTP '+response.status+', Content-Type '+ct+'). Periksa PHP error log dan koneksi GenieACS.');}
     if(!response.ok||!data.ok)throw Error(data.error||('HTTP '+response.status));
     devices=data.devices||[];
     hasMore=!!data.has_more;
     cacheLabel=(data.stale?'cache lama (fallback)':(data.cache_age_seconds>0?'cache '+data.cache_age_seconds+' detik':'data baru'))+(data.cache_chunk_size?' · kelompok '+data.cache_chunk_number+' ('+data.cache_chunk_size+' ONT)':'');
     byId('genieRxCount').textContent=data.with_rx_power??'—';
     showAlert('Halaman perangkat berhasil dimuat dari '+data.server_name+'.','success');
     render();
   }catch(error){
     if(error.name==='AbortError')return;
     render();
     showAlert('Gagal memuat perangkat GenieACS: '+error.message+(devices.length?' Data halaman terakhir tetap ditampilkan.':''),'danger');
     byId('genieDeviceInfo').textContent=devices.length?'Menampilkan data halaman terakhir yang berhasil dimuat.':'Periksa endpoint NBI, port, autentikasi, izin API, koneksi server, dan PHP error log.';
   }finally{
     if(activeController===controller){
       button.innerHTML=old;
       button.disabled=false;
       busy=false;
       updatePager();
     }
   }
 }
 async function loadSummary(force=false){
   const info=byId('genieSummaryInfo');
   try{
     const url=new URL('api/genieacs.php',location.href);
     url.searchParams.set('action','summary');
     url.searchParams.set('server_id',String(window.NOC_GENIEACS_SERVER_ID||0));
     if(force)url.searchParams.set('refresh','1');
     const response=await fetch(url,{credentials:'same-origin',cache:'no-store'});
     const raw=await response.text();let data;
     try{data=JSON.parse(raw);}catch(_){throw Error('Ringkasan server tidak mengembalikan JSON (HTTP '+response.status+').');}
     if(!response.ok||!data.ok)throw Error(data.error||('HTTP '+response.status));
     byId('genieTotal').textContent=data.total??'—';
     byId('genieOnline').textContent=data.online??'—';
     byId('genieInactive').textContent=data.inactive??'—';
     if(info)info.textContent=data.warning||('Statistik global diperbarui '+(data.sampled_at||'')+(data.cache_age_seconds?' · cache '+data.cache_age_seconds+' detik':''));
   }catch(error){
     if(info)info.textContent='Ringkasan belum tersedia: '+error.message+' Daftar ONT tetap dapat dibuka per halaman.';
   }
 }
 function resetAndLoad(){currentPage=1;load(false);}
 search?.addEventListener('input',()=>{
   clearTimeout(searchTimer);
   searchTimer=setTimeout(resetAndLoad,450);
 });
 statusFilter?.addEventListener('change',resetAndLoad);
 pageSizeSelect?.addEventListener('change',()=>{
   pageSize=Math.max(10,Math.min(100,Number(pageSizeSelect.value)||20));
   currentPage=1;load(false);
 });
 byId('geniePrevPage')?.addEventListener('click',()=>{if(currentPage>1){currentPage--;load(false);}});
 byId('genieNextPage')?.addEventListener('click',()=>{if(hasMore){currentPage++;load(false);}});
 byId('refreshGenieDevices')?.addEventListener('click',()=>{load(true);loadSummary(true);});
 load(false);
 loadSummary(false);
})();
