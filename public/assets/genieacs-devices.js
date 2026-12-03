(()=> {
 'use strict';
 const byId=id=>document.getElementById(id);
 const rows=byId('genieDeviceRows');
 const alertBox=byId('genieDeviceAlert');
 const search=byId('genieSearch');
 const statusFilter=byId('genieStatusFilter');
 let devices=[],busy=false,cacheLabel='';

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
 function render(){
   if(!rows)return;
   const query=(search?.value||'').trim().toLowerCase();
   const status=statusFilter?.value||'';
   const filtered=devices.filter(item=>{
     if(status&&item.connection_status!==status)return false;
     const haystack=[
       item.serial_number,item.manufacturer,item.model,item.product_class,
       (item.ppp_usernames||[]).join(' '),item.device_id,item.rx_power,item.last_inform
     ].join(' ').toLowerCase();
     return !query||haystack.includes(query);
   });
   rows.replaceChildren();
   if(!filtered.length){
     const tr=document.createElement('tr'),td=document.createElement('td');
     td.colSpan=7;td.className='text-center text-secondary py-5';
     td.textContent=devices.length?'Tidak ada perangkat yang cocok dengan pencarian.':'Belum ada perangkat dari server GenieACS ini.';
     tr.appendChild(td);rows.appendChild(tr);
   }
   filtered.forEach(item=>{
     const tr=document.createElement('tr');
     const state=cell(tr,item.connection_status);
     state.className=item.connection_status==='Online'?'text-success fw-semibold':'text-secondary';
     const sn=cell(tr,item.serial_number,'font-monospace small fw-semibold');
     const model=cell(tr,[item.manufacturer,item.model||item.product_class].filter(Boolean).join(' · '));
     const usernames=(item.ppp_usernames||[]).join(', ');
     cell(tr,usernames);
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
   byId('genieDeviceInfo').textContent='Menampilkan '+filtered.length+' dari '+devices.length+' perangkat'+(cacheLabel?' · '+cacheLabel:'');
 }
 async function load(force=false){
   if(busy)return;
   busy=true;
   const button=byId('refreshGenieDevices');
   const old=button.innerHTML;
   button.disabled=true;
   button.innerHTML='<span class="spinner-border spinner-border-sm me-1"></span>Memuat';
   showAlert('Mengambil daftar perangkat dari GenieACS NBI...','info');
   try{
     const url=new URL('api/genieacs.php',location.href);
     url.searchParams.set('action','devices');
     url.searchParams.set('server_id',String(window.NOC_GENIEACS_SERVER_ID||0));
     if(force)url.searchParams.set('refresh','1');
     const response=await fetch(url,{credentials:'same-origin',cache:'no-store'});
     const raw=await response.text();let data;
     try{data=JSON.parse(raw);}catch(_){throw Error('Respons server bukan JSON (HTTP '+response.status+').');}
     if(!response.ok||!data.ok)throw Error(data.error||('HTTP '+response.status));
     devices=data.devices||[];
     cacheLabel=data.cached?'cache 30 detik':'data baru';
     byId('genieTotal').textContent=data.total??devices.length;
     byId('genieOnline').textContent=data.online??0;
     byId('genieInactive').textContent=data.inactive??0;
     byId('genieRxCount').textContent=data.with_rx_power??0;
     showAlert('Koneksi berhasil ke '+data.server_name+'. '+(data.total??devices.length)+' perangkat ditemukan · '+(data.sampled_at||''),'success');
     render();
   }catch(error){
     devices=[];
     render();
     showAlert('Gagal mengambil perangkat GenieACS: '+error.message,'danger');
     byId('genieDeviceInfo').textContent='Periksa endpoint NBI, port, autentikasi, dan koneksi server.';
   }finally{
     button.innerHTML=old;
     button.disabled=false;
     busy=false;
   }
 }
 search?.addEventListener('input',render);
 statusFilter?.addEventListener('change',render);
 byId('refreshGenieDevices')?.addEventListener('click',()=>load(true));
 load(false);
})();