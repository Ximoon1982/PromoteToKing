(() => {
  'use strict';
  const size = 10;
  // Transient lists (e.g. a simulation or a single campaign form) retain their
  // original DOM and checked inputs. Paging never submits or recalculates.
  document.querySelectorAll('[data-pra-paginate]').forEach(list => {
    const rows = Array.from(list.children);
    const total = rows.length;
    const pages = Math.max(1, Math.ceil(total / size));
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
      rows.forEach((row, i) => { row.hidden = i < start || i >= end; });
      label.textContent = (total ? 'Showing '+(start+1)+'–'+end+' of '+total : 'No entries')+' · Page '+page+' of '+pages;
      previous.disabled = page === 1;
      next.disabled = page === pages;
    };
    if (total > size) {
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
    }
  });
})();
