(()=> {
 const routers=window.NOC_HOTSPOT_ROUTERS||[], rows=document.getElementById('hotspotRows');
 const total=document.getElementById('hotspotTotal'), online=document.getElementById('hotspotRoutersOnline');
 const updated=document.getElementById('hotspotUpdated'), search=document.getElementById('hotspotSearch'), filter=document.getElementById('routerFilter');
 const info=document.getElementById('hotspotResultInfo');let cache=[],busy=false,timer=null;
 const bytes=n=>{n=Number(n)||0;if(n<1024)return n+' B';const u=['KB','MB','GB','TB'];let i=-1;do{n/=1024;i++}while(n>=1024&&i<u.length-1);return n.toFixed(2)+' '+u[i]};
 async function getRouter(r){const u=new URL('api/hotspot.php',location.href);u.searchParams.set('router_id',r.id);const res=await fetch(u,{credentials:'same-origin'});return res.json()}
 function cell(tr,value,cls){const td=document.createElement('td');td.textContent=value??'—';if(cls)td.className=cls;tr.appendChild(td)}
 function render(){const q=(search.value||'').toLowerCase(),rid=filter.value;const data=cache.filter(x=>(!rid||String(x.router_id)===rid)&&[x.router_name,x.username,x.ip_address,x.mac_address,x.server].join(' ').toLowerCase().includes(q));rows.replaceChildren();
  if(!data.length){const tr=document.createElement('tr'),td=document.createElement('td');td.colSpan=8;td.className='text-center text-secondary py-5';td.textContent=cache.length?'Tidak ada data yang cocok dengan pencarian.':'Tidak ada pengguna Hotspot aktif pada router yang berhasil diperiksa.';tr.appendChild(td);rows.appendChild(tr)}
  data.forEach(x=>{const tr=document.createElement('tr');cell(tr,x.router_name);const user=document.createElement('td');const b=document.createElement('b');b.textContent=x.username;user.appendChild(b);tr.appendChild(user);cell(tr,x.ip_address);cell(tr,x.mac_address,'small text-secondary');cell(tr,x.server);cell(tr,x.uptime);cell(tr,bytes(x.bytes_out));cell(tr,bytes(x.bytes_in));rows.appendChild(tr)});
  info.textContent=`Menampilkan ${data.length} dari ${cache.length} sesi aktif`;
 }
 async function refresh(){if(busy)return;busy=true;const all=[];let ok=0,errors=[];
  await Promise.all(routers.map(async r=>{try{const d=await getRouter(r);if(!d.ok)throw Error(d.error||'Koneksi gagal');ok++;(d.sessions||[]).forEach(s=>all.push({...s,router_id:r.id,router_name:r.name}))}catch(e){errors.push(r.name+': '+e.message)}}));
  cache=all;total.textContent=String(all.length);online.textContent=String(ok);updated.textContent=new Date().toLocaleTimeString('id-ID');render();
  if(errors.length){info.textContent+=` · ${errors.length} router gagal dihubungi`;info.title=errors.join('\n')}else info.title='';
  if(!routers.length){rows.innerHTML='<tr><td colspan="8" class="text-center text-secondary py-5">Belum ada router. Tambahkan router terlebih dahulu.</td></tr>';info.textContent='Belum ada router terdaftar.'}
  busy=false;
 }
 search.addEventListener('input',render);filter.addEventListener('change',render);
 document.getElementById('refreshHotspot').addEventListener('click',refresh);
 refresh();timer=setInterval(refresh,Math.max(5,Number(document.body.dataset.pollSeconds||5))*1000);window.addEventListener('beforeunload',()=>clearInterval(timer));
})();