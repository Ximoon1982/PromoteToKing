(() => {
  const form=document.getElementById('packageUploadForm');
  if(!form || !window.XMLHttpRequest) return;
  const wrap=document.getElementById('packageUploadProgress');
  const status=document.getElementById('packageUploadStatus');
  const percent=document.getElementById('packageUploadPercent');
  const bar=document.getElementById('packageUploadProgressBar');
  const fill=document.getElementById('packageUploadProgressFill');
  const submit=document.getElementById('packageUploadSubmit');
  const installWrap=document.getElementById('packageInstallProgress');
  const installStatus=document.getElementById('packageInstallStatus');
  const installCount=document.getElementById('packageInstallCount');
  const installBar=document.getElementById('packageInstallProgressBar');
  const installFill=document.getElementById('packageInstallProgressFill');
  const stages={
    staging:'Staging uploaded ZIP…',
    extracting:'Checking archive paths and extracting ZIP…',
    verifying:'Verifying package hashes and recovery files…',
    candidate:'Materializing and registering candidate…',
    preview:'Preparing candidate preview…',
    backup:'Backing up and staging recovery files…',
    activation:'Activating recovery files…',
    cleanup:'Removing temporary installation files…'
  };
  const total=Object.keys(stages).length;
  let active=false;
  const setProgress=(value,label)=>{
    const pct=Math.max(0,Math.min(100,Math.round(value)));
    if(fill) fill.style.width=pct+'%';
    if(percent) percent.textContent=pct+'%';
    if(bar) bar.setAttribute('aria-valuenow',String(pct));
    if(status && label) status.textContent=label;
  };
  const setInstall=(completed,label)=>{
    if(installCount) installCount.textContent=completed+' of '+total+' stages complete';
    if(installFill) installFill.style.width=(100*completed/total)+'%';
    if(installBar) installBar.setAttribute('aria-valuenow',String(completed));
    if(installStatus) installStatus.textContent=label;
  };

  form.addEventListener('submit',(event)=>{
    if(active){event.preventDefault();return;}
    if(!form.reportValidity()) return;
    event.preventDefault();
    active=true;
    if(wrap) wrap.hidden=false;
    if(installWrap) installWrap.hidden=true;
    if(submit){submit.disabled=true;submit.textContent='Uploading…';}
    setProgress(0,'Uploading release ZIP…');
    setInstall(0,'Waiting for server installation…');

    const xhr=new XMLHttpRequest();
    // Read the literal HTML attribute; form.action is shadowed by the action input.
    const uploadUrl=new URL(form.getAttribute('action') || '/ReleaseControl.php',document.baseURI);
    const data=new FormData(form);
    let id='';
    try {
      id=Array.from(window.crypto.getRandomValues(new Uint8Array(16)),b=>b.toString(16).padStart(2,'0')).join('');
      data.set('progress_id',id);
    } catch (_) {} // Keep normal upload available if progress correlation is unsupported.

    let uploadComplete=false, stopped=false, timer=null, poll=null, misses=0, completed=0, lastLabel='';
    const stopPolling=()=>{
      stopped=true;
      if(timer!==null) clearTimeout(timer);
      if(poll) poll.abort();
    };
    const pollProgress=()=>{
      if(stopped || !id) return;
      if(poll) return;
      const request=new XMLHttpRequest();
      poll=request;
      const url=new URL(uploadUrl.href);
      url.searchParams.set('package_progress',id);
      url.hash='';
      const next=()=>{
        if(poll!==request) return;
        poll=null;
        if(!stopped) timer=setTimeout(pollProgress,1000);
      };
      const missing=()=>{
        if(stopped) return;
        misses++;
        if(misses>=3 && installStatus) installStatus.textContent=(lastLabel?lastLabel+' · ':'')+'Waiting for server progress update…';
        next();
      };
      request.open('GET',url.href,true);
      request.timeout=5000;
      request.addEventListener('load',()=>{
        if(stopped) return;
        try {
          if(request.status!==200) throw new Error('Progress unavailable');
          const info=JSON.parse(request.responseText);
          const n=info.completed;
          if(info.total!==total || !Number.isInteger(n) || n<completed || n>total) throw new Error('Invalid progress');
          let label='';
          if(info.state==='complete' && n===total) label='Installation stages complete. Waiting for result…';
          else if(n<total && stages[info.stage] && info.state==='running') label=stages[info.stage];
          else if(n<total && stages[info.stage] && info.state==='failed') label='Installation failed during '+stages[info.stage].replace(/…$/,'').toLowerCase()+'. Waiting for result…';
          else throw new Error('Invalid stage');
          misses=0; completed=n; lastLabel=label;
          setInstall(n,label);
          if(info.state==='complete' || info.state==='failed'){poll=null;return;}
          next();
        } catch (_) { missing(); }
      });
      request.addEventListener('error',missing);
      request.addEventListener('timeout',missing);
      request.send();
    };

    xhr.open('POST',uploadUrl.href,true);
    xhr.upload.addEventListener('progress',(e)=>{
      if(e.lengthComputable && !uploadComplete) setProgress((e.loaded/e.total)*100,'Uploading release ZIP…');
    });
    xhr.upload.addEventListener('load',()=>{
      uploadComplete=true;
      setProgress(100,'Upload complete');
      if(installWrap) installWrap.hidden=false;
      if(submit) submit.textContent='Installing…';
      if(id) pollProgress();
      else setInstall(0,'Live server progress unavailable. Waiting for installation result…');
    });
    xhr.addEventListener('load',()=>{
      stopPolling();
      if(xhr.status>=200 && xhr.status<400){
        const resultUrl=new URL(xhr.responseURL || uploadUrl.href,document.baseURI);
        const result=resultUrl.searchParams.get('package_result');
        if(result==='installed') setInstall(total,'Installation complete.');
        else if(result==='error') setInstall(Math.min(completed,total-1),'Installation failed. Loading result…');
        if(status) status.textContent='Installation response received. Loading result…';
        window.location.href=xhr.responseURL || '/ReleaseControl.php#package-upload';
        return;
      }
      if(installStatus) installStatus.textContent='Installation result unavailable (HTTP '+xhr.status+'). Reload Release Control to check the candidate before retrying.';
      if(status) status.textContent='Request failed with HTTP '+xhr.status+'.';
      if(!uploadComplete){active=false;if(submit){submit.disabled=false;submit.textContent='Upload and install candidate ZIP';}}
    });
    const connectionLost=()=>{
      stopPolling();
      if(uploadComplete){
        if(status) status.textContent='Upload complete · connection lost';
        if(installStatus) installStatus.textContent='Installation result unknown. Reload Release Control to verify the candidate before retrying.';
      } else {
        if(status) status.textContent='Upload interrupted. Reload Release Control to check its status before retrying.';
      }
    };
    xhr.addEventListener('error',connectionLost);
    xhr.addEventListener('abort',connectionLost);
    xhr.send(data);
  });
})();
