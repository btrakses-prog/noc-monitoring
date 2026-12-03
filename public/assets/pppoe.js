(()=> {
 const routers=window.NOC_PPPOE_ROUTERS||[],mode=window.NOC_PPPOE_MODE;
 const rows=document.getElementById('pppRows'),total=document.getElementById('pppTotal'),online=document.getElementById('pppRoutersOnline'),updated=document.getElementById('pppUpdated'),search=document.getElementById('pppSearch'),filter=document.getElementById('pppRouterFilter'),info=document.getElementById('pppInfo');
 let cache=[],busy=false,timer=null;
 async function fetchRouter(r){const u=new URL('api/pppoe.php',location.href);u.searchParams.set('router_id',r.id);const res=await fetch(u,{credentials:'same-origin'});return res.json()}
 function addCell(tr,value,cls){const td=document.createElement('td');td.textContent=(value===null||value===undefined||value==='')?'—':String(value);if(cls)td.className=cls;tr.appendChild(td);return td}
 function addLinkCell(tr,label,url){const td=document.createElement('td');if(url){const a=document.createElement('a');a.href=url;a.target='_blank';a.rel='noopener';a.textContent=label;a.title='Buka alamat IP pelanggan';td.appendChild(a);const cp=document.createElement('button');cp.className='btn btn-sm btn-link p-0 ms-2';cp.innerHTML='<i class="bi bi-copy"></i>';cp.title='Salin IP';cp.addEventListener('click',()=>navigator.clipboard?.writeText(label));td.appendChild(cp)}else td.textContent='—';tr.appendChild(td)}
 function render(){const q=(search.value||'').toLowerCase(),rid=filter.value;const data=cache.filter(x=>(!rid||String(x.router_id)===rid)&&Object.values(x).join(' ').toLowerCase().includes(q));rows.replaceChildren();
  if(!data.length){const tr=document.createElement('tr'),td=document.createElement('td');td.colSpan=mode==='online'?9:7;td.className='text-center text-secondary py-5';td.textContent=cache.length?'Tidak ada data yang cocok dengan pencarian.':(mode==='online'?'Tidak ada sesi PPPoE aktif.':'Tidak ada akun PPPoE offline.');tr.appendChild(td);rows.appendChild(tr)}
  data.forEach(x=>{const tr=document.createElement('tr');
   if(mode==='online'){
    addCell(tr,x.router_name);const u=addCell(tr,x.username);u.className='fw-semibold';addLinkCell(tr,x.ip_address,x.ip_address&&x.ip_address!=='—'?'http://'+x.ip_address:null);addCell(tr,x.caller_id,'font-monospace small');addCell(tr,x.uptime);addCell(tr,x.ont_serial,'font-monospace small');addCell(tr,[x.ont_manufacturer,x.ont_model].filter(Boolean).join(' · '));
    const rx=addCell(tr,x.rx_power===null?'Belum tersedia':Number(x.rx_power).toFixed(2)+' dBm');if(x.rx_power!==null)rx.className=Number(x.rx_power)<-27?'text-danger fw-semibold':'fw-semibold';
    const acs=addCell(tr,x.acs_found?'Tersedia':'Tidak cocok');acs.className=x.acs_found?'text-success':'text-secondary';
   }else{
    addCell(tr,x.router_name);const u=addCell(tr,x.username);u.className='fw-semibold';addCell(tr,x.profile);addCell(tr,x.service);addCell(tr,x.last_logged_out);addCell(tr,x.last_caller_id,'font-monospace small');const st=addCell(tr,x.disabled?'Disabled':'Aktif, sedang offline');st.className=x.disabled?'text-danger':'text-secondary';
   }
   rows.appendChild(tr)
  });
  info.textContent=`Menampilkan ${data.length} dari ${cache.length} akun`; 
 }
 async function refresh(){if(busy)return;busy=true;const all=[];let ok=0,errors=[];
  await Promise.all(routers.map(async r=>{try{const d=await fetchRouter(r);if(!d.ok)throw Error(d.error||'Koneksi gagal');ok++;const list=mode==='online'?d.active:d.offline;(list||[]).forEach(x=>all.push({...x,router_id:r.id,router_name:r.name,acs_status:d.acs_status||''}))}catch(e){errors.push(r.name+': '+e.message)}}));
  cache=all;total.textContent=String(all.length);online.textContent=String(ok);updated.textContent=new Date().toLocaleTimeString('id-ID');render();
  if(errors.length){info.textContent+=` · ${errors.length} router gagal`;info.title=errors.join('\n')}else info.title='';
  if(!routers.length){rows.innerHTML=`<tr><td colspan="${mode==='online'?9:7}" class="text-center text-secondary py-5">Belum ada router. Tambahkan router terlebih dahulu.</td></tr>`;info.textContent='Belum ada router terdaftar.'}
  busy=false;
 }
 search.addEventListener('input',render);filter.addEventListener('change',render);document.getElementById('refreshPppoe').addEventListener('click',refresh);refresh();timer=setInterval(refresh,Math.max(5,Number(document.body.dataset.pollSeconds||5))*1000);window.addEventListener('beforeunload',()=>clearInterval(timer));
})();