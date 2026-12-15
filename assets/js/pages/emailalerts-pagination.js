(() => {
  'use strict';
  const size = 10;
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
        const search = find('search'), category = find('category'), sort = find('sort'), variant = find('variant'), rating = find('rating'), control = find('control'), starts = find('start'), selectedOnly = find('selected-only');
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
          else cell.textContent = (100*win).toFixed(1)+'%';
          const time = row.querySelector('[data-pra-local-time]');
          if(time)try{time.textContent=new Intl.DateTimeFormat(undefined,{dateStyle:'medium',timeStyle:'short'}).format(new Date(time.dateTime));}catch(_){}
        });
        const resultCount = document.createElement('p');
        resultCount.className='muted';resultCount.setAttribute('aria-live','polite');anchor.before(resultCount);
        const refresh = () => {
          const words = norm(search.value).trim().split(/\s+/).filter(Boolean);
          visibleRows = rows.filter(row => {
            const d = row.dataset;
            return words.every(w=>norm(d.search).includes(w)) &&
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
        [category,sort,variant,rating,control,starts,selectedOnly].forEach(el=>el.addEventListener('change',refresh));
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
