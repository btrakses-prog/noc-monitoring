(()=> {
 'use strict';
 document.querySelectorAll('.test-genieacs').forEach(button=>{
   button.addEventListener('click',async()=>{
     const id=button.dataset.serverId;
     const target=document.querySelector('[data-test-status="'+id+'"]');
     const old=button.innerHTML;
     button.disabled=true;
     button.innerHTML='<span class="spinner-border spinner-border-sm me-1"></span>Menguji';
     if(target)target.textContent='Memeriksa NBI...';
     try{
       const url=new URL('api/genieacs.php',location.href);
       url.searchParams.set('action','test');
       url.searchParams.set('server_id',id);
       const response=await fetch(url,{credentials:'same-origin',cache:'no-store'});
       const raw=await response.text();
       let data;
       try{data=JSON.parse(raw);}catch(_){throw Error('Respons server tidak valid (HTTP '+response.status+').');}
       if(!response.ok||!data.ok)throw Error(data.error||('HTTP '+response.status));
       if(target){target.textContent='NBI OK · '+data.device_count+' perangkat';target.className='small ms-1 text-success test-status';}
       button.innerHTML='<i class="bi bi-check-circle me-1"></i>Terhubung';
       button.classList.remove('btn-outline-success');button.classList.add('btn-success');
     }catch(error){
       if(target){target.textContent=error.message;target.className='small ms-1 text-danger test-status';}
       button.innerHTML=old;
     }finally{
       button.disabled=false;
     }
   });
 });
})();