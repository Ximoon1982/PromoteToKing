(() => {
  'use strict';
  // Upcoming digest instants use the viewer's browser zone and date-specific DST.
  // Leave the explicit UTC fallback intact if Intl is unavailable.
  try{
    const fmt=new Intl.DateTimeFormat(undefined,{weekday:'short',year:'numeric',month:'short',day:'numeric',hour:'2-digit',minute:'2-digit',hourCycle:'h23',timeZoneName:'short'});
    const zone=fmt.resolvedOptions().timeZone;
    document.querySelectorAll('time[data-pra-viewer-time]').forEach(el=>{
      const date=new Date(el.dateTime);if(!Number.isNaN(date.getTime()))el.textContent=fmt.format(date);
    });
    document.querySelectorAll('[data-pra-viewer-zone]').forEach(el=>{el.textContent='(your local time · '+zone+')';});
  }catch(_){}
  const size = 10;
  // Preserve the tab bar's position when navigating, including when the page
  // is embedded in the same-origin dashboard's content-height iframe.
  const tabs=document.querySelector('#pra-tabs');
  if(tabs){
    const viewport=()=>{
      try{if(window.parent!==window&&window.frameElement)return {host:window.parent,top:window.frameElement.getBoundingClientRect().top+tabs.getBoundingClientRect().top};}catch(_){}
      return {host:window,top:tabs.getBoundingClientRect().top};
    };
    const storageKey='p2k.pra.tabPosition.v1';
    tabs.addEventListener('click',e=>{
      const link=e.target.closest('a[href]');
      if(!link||e.defaultPrevented||e.button!==0||e.ctrlKey||e.metaKey||e.shiftKey||e.altKey)return;
      try{const u=new URL(link.href,location.href);if(u.origin!==location.origin||u.pathname!==location.pathname)return;sessionStorage.setItem(storageKey,JSON.stringify({url:u.pathname+u.search,top:viewport().top,at:Date.now()}));}catch(_){}
    });
    let target=null;
    try{const raw=sessionStorage.getItem(storageKey);sessionStorage.removeItem(storageKey);if(raw){const v=JSON.parse(raw);if(v.url===location.pathname+location.search&&Number.isFinite(v.top)&&Date.now()-v.at<15000)target=v.top;}}catch(_){}
    const restore=()=>{
      const v=viewport();
      if(target!==null){
        const delta=v.top-target;
        if(Math.abs(delta)>2)v.host.scrollBy(0,delta);
      }else if(tabs.dataset.praReview==='1'&&(v.top<0||v.top+tabs.getBoundingClientRect().height>v.host.innerHeight)){
        // A form submitted from the bottom returns to the review workspace,
        // never to an unrelated folded detail or an anchor below the tabs.
        v.host.scrollBy(0,v.top-8);
      }
    };
    window.addEventListener('load',()=>requestAnimationFrame(()=>requestAnimationFrame(restore)),{once:true});
  }
  // Transient lists (e.g. a simulation or a single campaign form) retain their
  // original DOM and checked inputs. Paging never submits or recalculates.
  document.querySelectorAll('[data-pra-paginate]').forEach(list => {
    const rows = Array.from(list.children);
    let visibleRows = rows.slice();
    let total = visibleRows.length;
    let pages = Math.max(1, Math.ceil(total / size));
    let page = 1;
    const table = list.tagName === 'TBODY' ? list.closest('table') : null;
    const anchor = table ? (table.closest('.scroll') || table) : list;
    const name = list.dataset.praPaginate;
    const nav = document.createElement('nav');
    nav.className = 'pra-pager';
    nav.setAttribute('aria-label', name + ' pagination');
    const label = document.createElement('span');
    label.className = 'muted';
    label.setAttribute('aria-live', 'polite');
    nav.append(label);
    const make = text => {
      const button = document.createElement('button');
      button.type = 'button';
      button.className = 'secondary';
      button.textContent = text;
      nav.append(button);
      return button;
    };
    const previous = make('Previous'), next = make('Next');
    const show = () => {
      const start = (page - 1) * size, end = Math.min(start + size, total);
      const onPage = new Set(visibleRows.slice(start,end));
      rows.forEach(row => { row.hidden = !onPage.has(row); });
      nav.hidden = total <= size;
      label.textContent = (total ? 'Showing '+(start+1)+'–'+end+' of '+total : 'No entries')+' · Page '+page+' of '+pages;
      previous.disabled = page === 1;
      next.disabled = page === pages;
    };
    if (total > size || list.dataset.praMatchPicker === '1') {
      anchor.after(nav);
      previous.addEventListener('click', () => { if (page > 1) { page--; show(); } });
      next.addEventListener('click', () => { if (page < pages) { page++; show(); } });
    }
    show();
    if (name === 'Critical campaign matches') {
      const checks = Array.from(list.querySelectorAll('input[name="matches[]"]'));
      const count = document.createElement('p');
      count.className = 'pra-selection-count';
      count.setAttribute('aria-live','polite');
      anchor.before(count);
      const sync = () => {
        const n = checks.filter(c => c.checked).length;
        count.textContent = n+' / 10 matches selected across all pages';
      };
      list.addEventListener('change', event => {
        if (checks.includes(event.target) && checks.filter(c => c.checked).length > 10) event.target.checked = false;
        sync();
      });
      sync();
      if (list.dataset.praMatchPicker === '1') {
        const form = list.closest('form');
        const find = name => form.querySelector('[data-pra-'+name+']');
        const search = find('search'), category = find('category'), sort = find('sort'), variant = find('variant'), rating = find('rating'), control = find('control'), starts = find('start'), selectedOnly = find('selected-only'), showLocked=find('show-locked');
        const model = globalThis.P2K_MATCH_LINEUP_MODEL;
        const now = Number(list.dataset.now);
        const metrics = new Map();
        const norm = value => String(value || '').normalize('NFKD').replace(/[\u0300-\u036f]/g,'').toLowerCase();
        rows.forEach(row => {
          let win = null;
          if (model && row.dataset.model) try {
            const data = JSON.parse(row.dataset.model);
            const team = ratings => ({players: ratings.map(rating => ({rating}))});
            const result = model.pairedLineup(team(data.ours),team(data.other),model.ratingBounds(data),model.maximumTeamPlayers(data));
            if (result.boardCount > 0 && Number.isFinite(result.probabilities.p2kWin)) win = result.probabilities.p2kWin;
          } catch (_) {}
          metrics.set(row, win);
          const cell = row.querySelector('[data-pra-win]');
          if (win === null) cell.setAttribute('data-unavailable','');
          else cell.textContent = win>0.999?'>99.9%':win<0.001?'<0.1%':(100*win).toFixed(1)+'%';
          const time = row.querySelector('[data-pra-local-time]');
          if(time)try{time.textContent=new Intl.DateTimeFormat(undefined,{dateStyle:'medium',timeStyle:'short'}).format(new Date(time.dateTime));}catch(_){}
        });
        const resultCount = document.createElement('p');
        resultCount.className='muted';resultCount.setAttribute('aria-live','polite');anchor.before(resultCount);
        const refresh = () => {
          const words = norm(search.value).trim().split(/\s+/).filter(Boolean);
          visibleRows = rows.filter(row => {
            const d = row.dataset;
            return (d.locked!=='1'||showLocked.checked) && words.every(w=>norm(d.search).includes(w)) &&
              (category.value==='all'||d.category===category.value) &&
              (variant.value==='all'||d.variant===variant.value) &&
              (rating.value==='all'||d.rating===rating.value) &&
              (control.value==='all'||d.control===control.value||(control.value==='other'&&![86400,172800,259200,345600,432000,604800,864000,1209600].includes(Number(d.control)))) &&
              (starts.value==='all'||Number(d.start)<=now+Number(starts.value)*3600) &&
              (!selectedOnly.checked||row.querySelector('input[name="matches[]"]').checked);
          });
          visibleRows.sort((a,b)=>{
            const fallback=Number(a.dataset.start)-Number(b.dataset.start)||a.dataset.name.localeCompare(b.dataset.name)||a.querySelector('input').value.localeCompare(b.querySelector('input').value);
            if(sort.value==='name')return a.dataset.name.localeCompare(b.dataset.name)||fallback;
            if(sort.value==='shortage')return Number(b.dataset.shortage)-Number(a.dataset.shortage)||fallback;
            if(sort.value==='start')return fallback;
            const x=metrics.get(a),y=metrics.get(b);
            if(x===null||y===null)return x===y?fallback:x===null?1:-1;
            return (sort.value==='win-high'?y-x:x-y)||fallback;
          });
          // Move existing rows only: checked values and message remain intact.
          visibleRows.forEach(row=>list.append(row));
          total=visibleRows.length;pages=Math.max(1,Math.ceil(total/size));page=1;
          resultCount.textContent=total+' matching matches · '+rows.length+' available';
          show();
        };
        search.addEventListener('input',refresh);
        [category,sort,variant,rating,control,starts,selectedOnly,showLocked].forEach(el=>el.addEventListener('change',refresh));
        list.addEventListener('change',()=>{if(selectedOnly.checked)refresh();});
        form.addEventListener('submit',e=>{
          if(!checks.some(c=>c.checked)){e.preventDefault();resultCount.textContent='Select at least one match before previewing the audience.';search.focus();}
        });
        refresh();
      }
    }
  });
  document.querySelectorAll('[data-pra-confirm]').forEach(button=>button.addEventListener('click',event=>{if(!window.confirm(button.dataset.praConfirm))event.preventDefault();}));
})();
