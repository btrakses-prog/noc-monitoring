(()=> {
 'use strict';
 const $=(selector,root=document)=>root.querySelector(selector);
 const byId=id=>document.getElementById(id);
 const safeText=(element,value)=>{if(element)element.textContent=String(value);};
 const safeClass=(element,value)=>{if(element)element.className=value;};
 const diagnostic=byId('trafficDiagnostic');
 const showDiagnostic=(message,isError=true)=>{
   safeText(diagnostic,message);
   if(diagnostic){
     diagnostic.classList.toggle('d-none',!message);
     diagnostic.classList.toggle('alert-warning',!!isError);
     diagnostic.classList.toggle('alert-info',!isError);
   }
 };
 const cards=[...document.querySelectorAll('[data-router-card]')];
 const totalRx=byId('totalRx'),totalTx=byId('totalTx');
 const count=byId('monitoredCount'),overviewStatus=byId('overviewStatus'),updated=byId('overviewUpdated');
 const reloadAll=byId('reloadAll');
 const preferenceKey='noc-traffic-preferences-v1';
 let timer=null,busy=false,chart=null;

 const fmt=value=>{
   let n=Math.max(0,Number(value)||0),i=0;
   const units=['bps','Kbps','Mbps','Gbps'];
   while(n>=1000&&i<3){n/=1000;i++;}
   return n.toFixed(i?2:0)+' '+units[i];
 };
 const apiGet=async params=>{
   const url=new URL('api/traffic.php',location.href);
   Object.entries(params).forEach(([key,value])=>url.searchParams.set(key,value));
   const response=await fetch(url,{credentials:'same-origin',cache:'no-store'});
   const raw=await response.text();let data;
   try{data=JSON.parse(raw);}catch(_){throw Error('Endpoint API mengembalikan non-JSON (HTTP '+response.status+').');}
   if(!response.ok||data.ok===false)throw Error(data.error||('HTTP '+response.status));
   return data;
 };
 const apiPost=async(mode,payload)=>{
   const response=await fetch('api/traffic.php?mode='+encodeURIComponent(mode),{
     method:'POST',credentials:'same-origin',cache:'no-store',
     headers:{'Content-Type':'application/json'},
     body:JSON.stringify(payload)
   });
   const raw=await response.text();let data;
   try{data=JSON.parse(raw);}catch(_){throw Error('Endpoint API mengembalikan non-JSON (HTTP '+response.status+').');}
   if(!response.ok||data.ok===false)throw Error(data.error||('HTTP '+response.status));
   return data;
 };
 const parts=card=>({
   toggle:$('.monitor-toggle',card),select:$('.interface-select',card),
   search:$('.interface-search',card),badge:$('.router-status',card),
   message:$('.router-message',card),rx:$('.router-rx',card),tx:$('.router-tx',card),
   reload:$('.reload-interface',card),save:$('.save-preference',card),
   test:$('.test-traffic',card)
 });
 const selectedCards=()=>cards.filter(card=>{
   const p=parts(card);
   return !!(p.toggle&&p.select&&p.toggle.checked&&p.select.value);
 });
 const updateCounts=()=>{
   const selected=selectedCards();
   safeText(count,selected.length);
   safeText(overviewStatus,selected.length+' interface dipilih');
   return selected;
 };

 const canvas=byId('overviewChart');
 if(window.Chart&&canvas){
   chart=new Chart(canvas,{
     type:'line',
     data:{labels:[],datasets:[
       {label:'Total Download RX',data:[],borderColor:'#3478f6',backgroundColor:'#3478f622',fill:false,tension:.2,pointRadius:2,pointHoverRadius:5,borderWidth:2},
       {label:'Total Upload TX',data:[],borderColor:'#16a36a',backgroundColor:'#16a36a22',fill:false,tension:.2,pointRadius:2,pointHoverRadius:5,borderWidth:2}
     ]},
     options:{
       responsive:true,maintainAspectRatio:false,animation:false,
       interaction:{mode:'index',intersect:false},
       plugins:{legend:{position:'bottom'}},
       scales:{
         x:{ticks:{maxTicksLimit:9,color:'#8794a8'},grid:{display:false}},
         y:{beginAtZero:true,suggestedMax:1000,ticks:{maxTicksLimit:6,color:'#8794a8',callback:value=>fmt(value)},grid:{color:'rgba(130,145,165,.14)'}}
       }
     }
   });
 }
 function addChartSample(rx,tx){
   if(!chart)return;
   chart.data.labels.push(new Date().toLocaleTimeString('id-ID'));
   chart.data.datasets[0].data.push(rx);
   chart.data.datasets[1].data.push(tx);
   if(chart.data.labels.length>60){
     chart.data.labels.shift();
     chart.data.datasets.forEach(dataset=>dataset.data.shift());
   }
   const peak=Math.max(0,...chart.data.datasets.flatMap(dataset=>dataset.data.map(value=>Number(value)||0)));
   chart.options.scales.y.suggestedMax=peak>0?Math.max(1000,peak*1.15):1000;
   chart.update('none');
 }

 async function loadInterfaces(card,preferred=''){
   const p=parts(card);
   if(!p.select||!p.search||!p.badge||!p.message){
     showDiagnostic('Struktur HTML kartu router tidak lengkap.',true);return false;
   }
   const previous=preferred||p.select.value;
   p.select.disabled=true;p.search.disabled=true;
   p.select.innerHTML='<option value="">Mengambil interface dari MikroTik...</option>';
   safeText(p.badge,'Menghubungkan');safeClass(p.badge,'status-pill');
   safeText(p.message,'Mengambil daftar interface...');
   try{
     const data=await apiGet({mode:'interfaces',router_id:card.dataset.routerCard});
     p.select.innerHTML='<option value="">-- Pilih interface --</option>';
     (data.interfaces||[]).forEach(item=>{
       const option=document.createElement('option');
       option.value=item.name;
       option.dataset.search=(item.name+' '+item.type).toLowerCase();
       option.textContent=item.name+' · '+item.type+' · '+(item.running?'running':'down');
       p.select.appendChild(option);
     });
     p.select.disabled=false;p.search.disabled=false;
     if(previous&&[...p.select.options].some(option=>option.value===previous))p.select.value=previous;
     safeText(p.badge,'Terhubung');safeClass(p.badge,'status-pill online');
     safeText(p.message,(data.interfaces||[]).length+' interface ditemukan. Pilih interface, lalu Simpan atau Uji Traffic.');
     return true;
   }catch(error){
     p.select.innerHTML='<option value="">Gagal mengambil interface</option>';
     safeText(p.badge,'Offline');safeClass(p.badge,'status-pill offline');
     safeText(p.message,'Gagal mengambil interface: '+error.message);
     return false;
   }
 }

 // Poll one router by itself, then update that router's RX/TX cards.
 async function sampleOne(card){
   const p=parts(card);
   const routerId=String(card.dataset.routerCard);
   const interfaceName=p.select?.value||'';
   if(!interfaceName)throw Error('Interface belum dipilih.');
   safeText(p.badge,'Mengambil traffic');safeClass(p.badge,'status-pill');
   safeText(p.message,'Meminta data RX/TX dari RouterOS untuk '+interfaceName+'...');
   try{
     const data=await apiGet({mode:'sample',router_id:routerId,interface:interfaceName});
     const rx=Math.max(0,Number(data.rx_bps)||0);
     const tx=Math.max(0,Number(data.tx_bps)||0);
     safeText(p.rx,fmt(rx));safeText(p.tx,fmt(tx));
     safeText(p.badge,'Live');safeClass(p.badge,'status-pill online');
     safeText(p.message,interfaceName+' · RX '+(data.raw_rx||fmt(rx))+' · TX '+(data.raw_tx||fmt(tx))+' · '+(data.sampled_at||new Date().toLocaleTimeString('id-ID')));
     return {ok:true,router_id:routerId,rx,tx};
   }catch(error){
     safeText(p.rx,'—');safeText(p.tx,'—');
     safeText(p.badge,'Gangguan');safeClass(p.badge,'status-pill offline');
     safeText(p.message,'Polling traffic gagal: '+error.message);
     return {ok:false,router_id:routerId,error:error.message};
   }
 }
 async function sampleAll(){
   if(busy)return;
   const selected=updateCounts();
   if(!selected.length){
     safeText(totalRx,'—');safeText(totalTx,'—');
     safeText(overviewStatus,'Pilih router dan interface');
     safeText(updated,'Belum ada interface yang dipilih.');
     showDiagnostic('Pilih router dan interface untuk mulai mengambil traffic.',false);
     return;
   }
   busy=true;
   try{
     const results=await Promise.all(selected.map(card=>sampleOne(card)));
     const successful=results.filter(result=>result.ok);
     const failed=results.filter(result=>!result.ok);
     if(!successful.length){
       safeText(totalRx,'—');safeText(totalTx,'—');
       safeText(overviewStatus,'Tidak ada router yang berhasil dibaca');
       const detail=failed.map(result=>'Router '+result.router_id+': '+result.error).join(' | ');
       safeText(updated,detail||'Periksa status router.');
       showDiagnostic('Semua pembacaan per-router gagal: '+(detail||'Tidak ada detail error.'),true);
       return;
     }
     const rx=successful.reduce((sum,result)=>sum+result.rx,0);
     const tx=successful.reduce((sum,result)=>sum+result.tx,0);
     safeText(totalRx,fmt(rx));safeText(totalTx,fmt(tx));
     safeText(overviewStatus,successful.length+'/'+selected.length+' router Live');
     safeText(updated,(rx===0&&tx===0)
       ?'Polling berhasil, trafik terukur 0 bps pada saat sampel.'
       :'Traffic terakhir diperbarui '+new Date().toLocaleTimeString('id-ID'));
     if(failed.length){
       const detail=failed.map(result=>'Router '+result.router_id+': '+result.error).join(' | ');
       showDiagnostic('Sebagian router gagal dibaca. Total hanya menghitung router Live: '+detail,true);
     }else{
       showDiagnostic('Traffic per-router berhasil dibaca; bandwidth gabungan menjumlahkan semua router Live.',false);
     }
     addChartSample(rx,tx);
   }finally{busy=false;}
 }
 function schedule(){
   clearInterval(timer);
   timer=setInterval(sampleAll,Math.max(5,Number(document.body.dataset.pollSeconds||5))*1000);
   sampleAll();
 }
 function saveLocalPreference(card){
   let all={};try{all=JSON.parse(localStorage.getItem(preferenceKey)||'{}');}catch(_){}
   const p=parts(card);
   all[card.dataset.routerCard]={interface:p.select?.value||'',enabled:!!p.toggle?.checked};
   localStorage.setItem(preferenceKey,JSON.stringify(all));
 }
 async function savePreference(card,button){
   const p=parts(card);
   if(!p.toggle||!p.select||!button)return;
   button.disabled=true;const original=button.innerHTML;
   button.innerHTML='<span class="spinner-border spinner-border-sm me-1"></span> Menyimpan';
   try{
     if(p.toggle.checked&&!p.select.value)throw Error('Pilih interface terlebih dahulu.');
     saveLocalPreference(card);
     const data=await apiPost('save_preference',{
       csrf:window.NOC_CSRF,router_id:Number(card.dataset.routerCard),
       interface:p.select.value,enabled:p.toggle.checked
     });
     button.innerHTML='<i class="bi bi-check2 me-1"></i> Tersimpan';
     safeText(p.message,data.message||'Preferensi berhasil disimpan.');
     updateCounts();schedule();
     setTimeout(()=>{button.innerHTML=original;button.disabled=false;},1500);
   }catch(error){
     button.innerHTML=original;button.disabled=false;
     safeText(p.message,'Gagal menyimpan preferensi database: '+error.message);
   }
 }
 cards.forEach(card=>{
   const p=parts(card);
   if(p.toggle)p.toggle.addEventListener('change',async()=>{
     if(p.toggle.checked){
       const ok=await loadInterfaces(card);
       if(ok&&p.select.value)saveLocalPreference(card);
     }
     updateCounts();schedule();
   });
   if(p.select)p.select.addEventListener('change',()=>{
     saveLocalPreference(card);updateCounts();schedule();
   });
   if(p.reload)p.reload.addEventListener('click',async()=>{
     const ok=await loadInterfaces(card);
     if(ok&&p.select.value)saveLocalPreference(card);
     updateCounts();schedule();
   });
   if(p.save)p.save.addEventListener('click',event=>savePreference(card,event.currentTarget));
   if(p.test)p.test.addEventListener('click',async()=>{
     if(!p.toggle.checked)p.toggle.checked=true;
     if(!p.select.value){
       const ok=await loadInterfaces(card);
       if(!ok)return;
     }
     const result=await sampleOne(card);
     if(result.ok){
       showDiagnostic('Uji traffic berhasil pada '+(card.querySelector('h6')?.textContent||('Router '+card.dataset.routerCard))+'. RX '+fmt(result.rx)+', TX '+fmt(result.tx)+'.',false);
     }else{
       showDiagnostic('Uji traffic gagal pada Router '+card.dataset.routerCard+': '+result.error,true);
     }
     updateCounts();
   });
   if(p.search&&p.select)p.search.addEventListener('input',()=>{
     const query=p.search.value.toLowerCase();
     [...p.select.options].forEach((option,index)=>{
       if(index===0)return;
       option.hidden=!!query&&!option.dataset.search.includes(query);
     });
   });
 });
 if(reloadAll)reloadAll.addEventListener('click',async()=>{
   const targets=cards.filter(card=>parts(card).toggle?.checked);
   await Promise.all(targets.map(async card=>{
     const ok=await loadInterfaces(card);
     if(ok&&parts(card).select.value)saveLocalPreference(card);
   }));
   updateCounts();schedule();
 });
 async function restorePreferences(){
   let saved={};try{saved=JSON.parse(localStorage.getItem(preferenceKey)||'{}');}catch(_){}
   try{
     const data=await apiGet({mode:'preferences'});
     (data.preferences||[]).forEach(item=>{
       saved[String(item.router_id)]={interface:item.interface_name,enabled:Number(item.is_enabled)===1};
     });
   }catch(error){
     showDiagnostic('Gagal membaca preferensi server: '+error.message,false);
   }
   await Promise.all(cards.map(async card=>{
     const preference=saved[card.dataset.routerCard];if(!preference)return;
     const p=parts(card);if(!p.toggle||!p.select)return;
     p.toggle.checked=!!preference.enabled;
     if(p.toggle.checked){
       const ok=await loadInterfaces(card,preference.interface||'');
       if(ok&&!p.select.value){
         p.toggle.checked=false;
         safeText(p.message,'Interface tersimpan tidak ditemukan. Pilih interface baru lalu Simpan.');
       }
     }
   }));
   updateCounts();schedule();
 }
 showDiagnostic('Memulai pemantauan traffic per-router...',false);
 restorePreferences();
 window.addEventListener('beforeunload',()=>clearInterval(timer));
})();