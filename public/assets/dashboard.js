(()=> {
 'use strict';
 const byId=id=>document.getElementById(id);
 const setText=(id,value)=>{const el=byId(id);if(el)el.textContent=String(value);};
 const fmt=value=>{
   let n=Math.max(0,Number(value)||0),index=0;
   const units=['bps','Kbps','Mbps','Gbps'];
   while(n>=1000&&index<3){n/=1000;index++;}
   return n.toFixed(index?2:0)+' '+units[index];
 };
 const body=document.body;
 const pollSeconds=Math.max(5,Number(body.dataset.pollSeconds||5));
 const trafficStatus=byId('dashboardTrafficStatus');
 const customerStatus=byId('dashboardCustomerStatus');
 let chart=null,timer=null,busy=false;

 if(window.Chart&&byId('dashboardTrafficChart')){
   chart=new Chart(byId('dashboardTrafficChart'),{
     type:'line',
     data:{labels:[],datasets:[
       {label:'Download RX',data:[],borderColor:'#3478f6',backgroundColor:'#3478f622',fill:true,tension:.25,pointRadius:0,borderWidth:2},
       {label:'Upload TX',data:[],borderColor:'#16a36a',backgroundColor:'#16a36a22',fill:true,tension:.25,pointRadius:0,borderWidth:2}
     ]},
     options:{
       responsive:true,maintainAspectRatio:false,animation:false,
       interaction:{mode:'index',intersect:false},
       plugins:{legend:{display:true,position:'bottom',labels:{boxWidth:16,font:{size:10}}}},
       scales:{
         x:{ticks:{maxTicksLimit:5,color:'#8794a8',font:{size:9}},grid:{display:false}},
         y:{beginAtZero:true,suggestedMax:1000,ticks:{maxTicksLimit:4,color:'#8794a8',font:{size:9},callback:value=>fmt(value)},grid:{color:'rgba(130,145,165,.14)'}}
       }
     }
   });
 }else{
   setText('dashboardTrafficUpdated','Chart.js tidak termuat; angka throughput tetap diperbarui.');
 }

 async function loadSummary(){
   if(busy)return;
   busy=true;
   if(trafficStatus){trafficStatus.textContent='Memperbarui';trafficStatus.className='status-pill';}
   if(customerStatus){customerStatus.textContent='Memperbarui';customerStatus.className='status-pill';}
   try{
     const url=new URL('api/dashboard-summary.php',location.href);
     const response=await fetch(url,{credentials:'same-origin',cache:'no-store'});
     const raw=await response.text();
     let data;
     try{data=JSON.parse(raw);}catch(_){throw Error('Respons dashboard bukan JSON (HTTP '+response.status+').');}
     if(!response.ok||data.ok===false)throw Error(data.error||('HTTP '+response.status));

     const counts=data.counts||{};
     const coverage=data.coverage||{};
     setText('dashboardPppOnline',counts.pppoe_online??0);
     setText('dashboardPppOffline',counts.pppoe_offline??0);
     setText('dashboardHotspotActive',counts.hotspot_active??0);
     setText('dashboardOnuTotal',Number(coverage.acs_total)>0?(counts.onu_total??0):'—');

     const pppComplete=!!coverage.pppoe_complete_all;
     const hotspotComplete=!!coverage.hotspot_complete_all;
     const acsTotal=Number(coverage.acs_total)||0;
     const acsReached=Number(coverage.acs_reached)||0;
     const customerWarnings=[];
     if(!pppComplete)customerWarnings.push('PPPoE terbaca dari '+(coverage.pppoe_complete||0)+'/'+(coverage.routers_total||0)+' router');
     if((data.warnings||[]).some(w=>String(w).includes('memakai cache lama')))customerWarnings.push('Sebagian data memakai cache terakhir');
     if(!hotspotComplete)customerWarnings.push('Hotspot terbaca dari '+(coverage.hotspot_complete||0)+'/'+(coverage.routers_total||0)+' router');
     if(acsTotal===0)customerWarnings.push('Belum ada server GenieACS yang dihubungkan ke router');
     else if(acsReached<acsTotal)customerWarnings.push('GenieACS tersambung '+acsReached+'/'+acsTotal);
     if(customerStatus){
       customerStatus.textContent=customerWarnings.length?'Sebagian data':'Semua sumber aktif';
       customerStatus.className='status-pill '+(customerWarnings.length?'offline':'online');
     }
     const warnings=(data.warnings||[]);
     let summaryText=customerWarnings.join(' · ')||'Jumlah pelanggan dijumlahkan dari seluruh router yang berhasil dibaca.';
     if(warnings.length)summaryText+=' · '+warnings.slice(0,2).join(' · ');
     setText('dashboardSummaryUpdated',summaryText+' · Update '+(data.sampled_at||new Date().toLocaleTimeString('id-ID')));

     const traffic=data.traffic||{};
     const rx=Number(traffic.rx_bps)||0;
     const tx=Number(traffic.tx_bps)||0;
     const selected=Number(coverage.traffic_selected)||0;
     const reached=Number(coverage.traffic_reached)||0;
     setText('dashboardTrafficRx',selected>0&&reached>0?fmt(rx):'—');
     setText('dashboardTrafficTx',selected>0&&reached>0?fmt(tx):'—');
     const configured=Number(coverage.traffic_configured)||0;
     const fallback=Number(coverage.traffic_fallback)||0;
     setText('dashboardTrafficCoverage',selected>0
       ?'Interface: '+configured+' tersimpan'+(fallback?' · '+fallback+' memakai sampel terakhir':'')+' · berhasil dibaca: '+reached
       :'Belum ada pilihan atau sampel. Atur interface pada Traffic Monitor.');
     const trafficWarnings=(traffic.results||[]).filter(item=>!item.ok);
     const trafficStale=(traffic.results||[]).filter(item=>item.ok&&item.stale);
     if(trafficStatus){
       if(selected===0){
         trafficStatus.textContent='Belum diatur';trafficStatus.className='status-pill';
       }else if(reached===selected&&trafficStale.length===0){
         trafficStatus.textContent=reached+' router Live';trafficStatus.className='status-pill online';
       }else if(reached>0&&trafficStale.length>0){
         trafficStatus.textContent=reached+'/'+selected+' cache';trafficStatus.className='status-pill';
       }else{
         trafficStatus.textContent=reached+'/'+selected+' berhasil';trafficStatus.className='status-pill offline';
       }
     }
     const trafficNote=trafficWarnings.map(item=>(item.router_name||('Router '+item.router_id))+': '+(item.error||'gagal dibaca'));
     if(selected===0){
       setText('dashboardTrafficUpdated','Belum ada interface tersimpan atau sampel sebelumnya. Buka Traffic Monitor, pilih interface pada setiap router, lalu klik Simpan atau Uji Traffic.');
     }else if(trafficNote.length){
       setText('dashboardTrafficUpdated','Tidak semua router berhasil dibaca: '+trafficNote.slice(0,2).join(' · '));
     }else if(trafficStale.length){
       setText('dashboardTrafficUpdated','Traffic memakai sampel terakhir; pembaruan router tertunda.');
     }else{
       setText('dashboardTrafficUpdated','Traffic gabungan diperbarui '+(data.sampled_at||new Date().toLocaleTimeString('id-ID')));
     }
     if(chart&&selected>0&&reached>0){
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
   }catch(error){
     if(trafficStatus){trafficStatus.textContent='Gagal';trafficStatus.className='status-pill offline';}
     if(customerStatus){customerStatus.textContent='Gagal';customerStatus.className='status-pill offline';}
     setText('dashboardTrafficUpdated',error.message);
     setText('dashboardSummaryUpdated','Tidak dapat mengambil ringkasan: '+error.message);
   }finally{
     busy=false;
   }
 }
 function schedule(){
   clearInterval(timer);
   loadSummary();
   timer=setInterval(loadSummary,pollSeconds*1000);
 }
 schedule();
 window.addEventListener('beforeunload',()=>clearInterval(timer));
})();