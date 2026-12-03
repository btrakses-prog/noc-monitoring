(()=>{
 'use strict';
 const byId=id=>document.getElementById(id);
 const panel=byId('waDeviceConnect');
 if(!panel)return;
 const status=byId('waDeviceStatus');
 const message=byId('waPairingMessage');
 const qrPanel=byId('waQrPanel');
 const pairPanel=byId('waPairPanel');
 const buttons=[byId('waShowQr'),byId('waShowPair'),byId('waCheckStatus')].filter(Boolean);
 let busy=false;

 const setStatus=(label,kind='')=>{
   if(!status)return;
   status.textContent=label;
   status.className='status-pill'+(kind?' '+kind:'');
 };
 const setMessage=(text,kind='info')=>{
   if(!message)return;
   message.textContent=text||'';
   message.className='alert alert-'+kind+' py-2 small mb-3';
 };
 const hidePairing=()=>{
   qrPanel?.classList.add('d-none');
   pairPanel?.classList.add('d-none');
   const box=byId('waQrCanvas');
   if(box)box.replaceChildren();
 };
 const setBusy=value=>{
   busy=value;
   buttons.forEach(button=>button.disabled=value);
 };
 const api=async action=>{
   const response=await fetch('api/whatsapp-gateway.php',{
     method:'POST',
     credentials:'same-origin',
     cache:'no-store',
     headers:{'Content-Type':'application/json'},
     body:JSON.stringify({action,csrf:window.NOC_WA_CSRF||''})
   });
   const raw=await response.text();
   let data;
   try{data=JSON.parse(raw);}catch(_){throw Error('Respons server tidak valid (HTTP '+response.status+').');}
   if(!response.ok||data.ok===false)throw Error(data.error||('Permintaan gagal (HTTP '+response.status+').'));
   return data;
 };
 const showQr=data=>{
   const box=byId('waQrCanvas');
   if(!box)return false;
   const image=data.qr_image;
   const payload=data.qr_payload;
   if(image){
     const img=document.createElement('img');
     img.alt='QR Code WhatsApp';
     img.style.width='220px';img.style.height='220px';img.style.objectFit='contain';
     img.referrerPolicy='no-referrer';
     if(/^data:image\/(png|jpeg|jpg|webp);base64,/i.test(image)||/^https:\/\//i.test(image)||/^http:\/\//i.test(image)){
       img.src=image;
       box.replaceChildren(img);
       return true;
     }
   }
   if(payload){
     if(typeof window.QRCode==='function'){
       box.replaceChildren();
       try{
         new window.QRCode(box,{text:String(payload),width:220,height:220,colorDark:'#111827',colorLight:'#ffffff',correctLevel:window.QRCode.CorrectLevel?.M||0});
         return true;
       }catch(_){
         box.textContent='QR Code tidak dapat dirender oleh browser ini.';
         return false;
       }
     }
     box.textContent='Pustaka QR Code tidak termuat. Gunakan Pair Code sebagai alternatif.';
     return false;
   }
   return false;
 };
 const showPairCode=data=>{
   if(!data.paircode)return false;
   byId('waPairCode').textContent=String(data.paircode);
   const timeout=data.timeout?('Berlaku '+String(data.timeout)+' detik.'):'Masukkan kode segera sebelum kedaluwarsa.';
   byId('waPairTimeout').textContent=timeout;
   pairPanel?.classList.remove('d-none');
   return true;
 };
 const run=async(action)=>{
   if(busy)return;
   setBusy(true);hidePairing();
   setStatus('Menghubungkan');
   setMessage(action==='pair'?'Meminta Pair Code dari gateway...':action==='qr'?'Meminta QR Code dari gateway...':'Memeriksa status sesi WhatsApp...','info');
   try{
     const data=await api(action);
     if(data.connected){
       setStatus('Terhubung','online');
       setMessage(data.message||'WhatsApp Client sudah terhubung dan siap digunakan.','success');
       return;
     }
     let shown=false;
     if(action==='pair'||data.paircode){
       shown=showPairCode(data)||shown;
     }
     if(action!=='pair'||data.qr_image||data.qr_payload){
       const qrOk=showQr(data);
       if(qrOk){
       qrPanel?.classList.remove('d-none');
       byId('waQrTimeout').textContent=data.timeout?('QR berlaku '+String(data.timeout)+' detik.'):'Pindai QR sebelum masa berlakunya habis.';
       shown=true;
     }
     }
     if(shown){
       setStatus('Menunggu Scan / Pair','offline');
       setMessage(data.message||'Gateway mengirim data pairing. Selesaikan proses pada aplikasi WhatsApp di ponsel.','info');
     }else{
       setStatus('Belum Terhubung','offline');
       setMessage(data.message||'Gateway tidak mengembalikan QR Code atau Pair Code. Coba tombol Pair Code atau periksa konfigurasi gateway.','warning');
     }
   }catch(error){
     setStatus('Gagal','offline');
     setMessage(error.message,'danger');
   }finally{
     setBusy(false);
   }
 };
 byId('waShowQr')?.addEventListener('click',()=>run('qr'));
 byId('waShowPair')?.addEventListener('click',()=>run('pair'));
 byId('waCheckStatus')?.addEventListener('click',()=>run('status'));
 byId('waCopyPair')?.addEventListener('click',async()=>{
   const code=byId('waPairCode')?.textContent||'';
   if(!code)return;
   try{
     await navigator.clipboard.writeText(code);
     setMessage('Pair Code berhasil disalin. Masukkan kode pada menu Perangkat tertaut di WhatsApp.','success');
   }catch(_){
     setMessage('Salin Pair Code secara manual dari layar.','warning');
   }
 });
})();
