(()=>{

'use strict';
const icons={crown:'<path d="M3 7l4 4 5-7 5 7 4-4-2 12H5z"/><path d="M5 22h14"/>',swords:'<path d="M3 3l4 1 11 11-3 3L4 7zM21 3l-4 1L6 15l3 3L20 7zM3 21l4-4M17 17l4 4M2 16l6 6M16 22l6-6"/>',trophy:'<path d="M7 3h10v7c0 3-2 5-5 5s-5-2-5-5zM7 5H3v3c0 3 2 4 4 4M17 5h4v3c0 3-2 4-4 4M12 15v5M7 21h10"/>',bolt:'<path d="M13 2L4 14h7l-1 8 10-13h-7z"/>',knight:'<path d="M5 21h15M6 17c0-6 7-7 8-11L8 9l-3-3 5-4c7 0 11 5 10 12l-2 3zM10 6h.1"/>',flag:'<path d="M5 22V3M5 4c5-4 9 4 15 0v12c-6 4-10-4-15 0"/>',people:'<circle cx="9" cy="7" r="3"/><path d="M2 21v-3c0-4 3-6 7-6s7 2 7 6v3M16 4c5 0 5 7 1 7M22 21v-3c0-3-2-5-5-5"/>',globe:'<circle cx="12" cy="12" r="9"/><ellipse cx="12" cy="12" rx="4" ry="9"/><path d="M3 12h18"/>',chart:'<path d="M3 21h18M5 19v-7h4v7M10 19V7h4v12M15 19V3h4v16"/>',calendar:'<rect x="3" y="5" width="18" height="16" rx="2"/><path d="M7 3v4M17 3v4M3 10h18M7 14h2M12 14h2M17 14h1M7 17h2M12 17h2"/>',medal:'<circle cx="12" cy="9" r="6"/><path d="M8 14l-2 8 6-4 6 4-2-8M12 6l1 2 2 .3-1.5 1.5.4 2.2-1.9-1-2 1 .5-2.2L9 8.3l2-.3z"/>',sun:'<circle cx="12" cy="12" r="4"/><path d="M12 2v3M12 19v3M2 12h3M19 12h3M5 5l2 2M17 17l2 2M19 5l-2 2M7 17l-2 2"/>',moon:'<path d="M20 15a9 9 0 0 1-11-11A9 9 0 1 0 20 15z"/>',board:'<rect x="3" y="3" width="18" height="18" rx="1"/><path d="M9 3v18M15 3v18M3 9h18M3 15h18"/>'};
const icon=k=>`<svg class="ico" viewBox="0 0 24 24" aria-hidden="true">${icons[k]||icons.medal}</svg>`;const fmt=x=>Number(x).toLocaleString('en-GB',{maximumFractionDigits:1});const pc=(a,b)=>b?(a/b*100).toFixed(1)+'%':'—';
const heading=(ic,k,title,sub='')=>`<div class="heading"><div class="ornament">${icon(ic)}</div><p class="eyebrow">${k}</p><h2>${title}</h2>${sub?`<p class="lead">${sub}</p>`:''}</div>`;const sec=s=>`<p class="section">${s}</p>`;const tile=(n,l,ic='')=>`<div class="tile">${ic?icon(ic):''}<b>${n}</b><span>${l}</span></div>`;const tiles=(arr,c='')=>`<div class="tiles ${c}">${arr.map(x=>tile(...x)).join('')}</div>`;const stats=arr=>`<div class="participation">${arr.map(([k,v])=>`<div class="statline"><span>${k}</span><b>${v}</b></div>`).join('')}</div>`;const call=(ic,num,label,right='',rightlabel='')=>`<div class="callout">${icon(ic)}<div><b>${num}</b><small>${label}</small></div>${right?`<div class="side"><b>${right}</b><small>${rightlabel}</small></div>`:''}</div>`;
const cols=['#b58a41','#79543d','#75916f','#b16c58','#65778e','#9a7393','#397c79','#ca9b64','#8f9b6b'];const wdl=['var(--win)','var(--draw)','var(--loss)'];
function donut(data,center,sub){const total=data.reduce((a,b)=>a+b[1],0);let off=0;let paths=data.map(([label,val,color],i)=>{const pct=total?100*val/total:0;const p=`<circle cx="75" cy="75" r="54" pathLength="100" stroke="${color}" stroke-width="25" fill="none" stroke-dasharray="${Math.max(0,pct-.6)} ${100-Math.max(0,pct-.6)}" stroke-dashoffset="${-off}" transform="rotate(-90 75 75)"><title>${label}: ${val} (${pc(val,total)})</title></circle>`;off+=pct;return p;}).join('');return `<svg class="donut" viewBox="0 0 150 150" role="img" aria-label="${data.map(x=>x[0]+' '+x[1]).join(', ')}"><circle cx="75" cy="75" r="68" fill="none" stroke="var(--line)" opacity=".55"/>${paths}<circle cx="75" cy="75" r="40" fill="#39251a" stroke="#d5a755" stroke-width="1"/><text x="75" y="77" text-anchor="middle" font-size="25" fill="#ffe3a3" font-weight="bold" class="svg-serif">${center}</text><text x="75" y="91" text-anchor="middle" font-size="9" fill="#f2d9a9">${sub}</text></svg>`}
function legend(data,compact=false){let total=data.reduce((a,b)=>a+b[1],0);return `<div class="legend">${data.map(([l,n,c])=>`<div class="legendrow"><i style="--c:${c}"></i><span>${l}</span><span class="right"><b>${fmt(n)}</b> <small>${pc(n,total)}</small></span></div>`).join('')}</div>`}
const esc=s=>String(s??'').replace(/[&<>"']/g,c=>({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]));
const number=v=>v==null?'—':fmt(v),date=v=>v?new Date(v+'T00:00:00Z').toLocaleDateString('en-GB',{day:'numeric',month:'short',year:'numeric',timeZone:'UTC'}):'—',ordinal=v=>{if(v==null)return '—';const n=Number(v),last=n%100;return n+([11,12,13].includes(last)?'th':({1:'st',2:'nd',3:'rd'}[n%10]||'th'))};
const monthNames=['Jan','Feb','Mar','Apr','May','Jun','Jul','Aug','Sep','Oct','Nov','Dec'];
const monthLabel=v=>v?monthNames[Number(v.slice(5,7))-1]:'—';
const wdlData=r=>[['Wins',r.wins||0,wdl[0]],['Draws',r.draws||0,wdl[1]],['Losses',r.losses||0,wdl[2]]];
const teamData=r=>[['Won',r.league_team_wins||0,wdl[0]],['Drawn',r.league_team_draws||0,wdl[1]],['Lost',r.league_team_losses||0,wdl[2]],['Unknown',r.league_team_unknown||0,cols[4]]];
const distributions=obj=>Object.entries(obj||{}).filter(([,n])=>n>0).map(([label,n],i)=>[esc(label),n,(label==='Unknown'||label==='Other')?'#a8a39c':cols[i%cols.length]]);
function boundedDistribution(obj,rating=false){
  const standard=new Set(['Open','U1800','U1600','U1400','U1200','U1000']),counts=new Map();
  for(const [raw,value] of Object.entries(obj||{})){const n=Number(value);if(!Number.isFinite(n)||n<=0)continue;let key=raw;if(rating)key=raw==='Unknown'?'Open':standard.has(raw)?raw:'Other';else if(/^others?$/i.test(raw))key='Other';counts.set(key,(counts.get(key)||0)+n);}
  const sorted=[...counts].filter(([k])=>k!=='Other').sort((a,b)=>b[1]-a[1]||a[0].localeCompare(b[0]));
  const limit=counts.size>5||counts.has('Other')?4:5,other=(counts.get('Other')||0)+sorted.slice(limit).reduce((n,x)=>n+x[1],0);
  return Object.fromEntries([...sorted.slice(0,limit),...(other>0?[['Other',other]]:[])]);
}
function mini(label,data){const total=data.reduce((n,x)=>n+x[1],0);return `<div class="mini-chart"><h3>${label}</h3>${donut(data,fmt(total),'started')}${legend(data,true)}</div>`}
const rates=(r,score)=>`<div class="rates"><div class="rate"><b>${pc(score,r.games)}</b><small>Scoring percentage</small></div><div class="rate"><b>${pc(r.wins,r.games)}</b><small>Win rate</small></div></div>`;
const rankImg=r=>{const src=r?.image;if(typeof src!=='string'||!/^\/assets\/images\/(?:ranks|live-ranks)\/[A-Za-z0-9_%.-]+\.png$/.test(src))return icon('crown');return `<img src="${esc(src)}" data-rank-src="${esc(src)}" alt="">`};
function rankPiece(m){
  const key=(String(m.name||'')+' '+String(m.image||'')).toLowerCase();
  const shapes={
    pawn:'M12 3a3 3 0 1 1 0 6 3 3 0 0 1 0-6ZM9 10h6l-1 3 3 5H7l3-5Zm-3 9h12v2H6Z',
    knight:'M5 18c0-5 3-7 7-10l-2 1-3 2-3-3 6-5 2 2c5-1 8 3 8 9v4ZM4 19h16v2H4Z M13 6l-1 1 1 1 1-1Z',
    bishop:'M12 2c2 2 5 5 5 8 0 3-2 5-5 5s-5-2-5-5c0-2 2-5 5-8ZM12 5l-3 5 2 1 3-5ZM9 15h6l2 3H7ZM5 19h14v2H5Z',
    rook:'M4 3h4v4h2V3h4v4h2V3h4v7l-3 2v5H7v-5l-3-2ZM5 18h14v3H5Z',
    queen:'M3 5a2 2 0 1 1 0 4 2 2 0 0 1 0-4Zm9-3a2 2 0 1 1 0 4 2 2 0 0 1 0-4Zm9 3a2 2 0 1 1 0 4 2 2 0 0 1 0-4ZM3 10l5 3 4-6 4 6 5-3-3 8H6ZM5 19h14v2H5Z',
    king:'M11 2h2v3h3v2h-3v3h-2V7H8V5h3ZM12 10c-4-4-10-1-8 4l3 4h10l3-4c2-5-4-8-8-4ZM5 19h14v2H5Z'
  };
  const piece=Object.keys(shapes).find(p=>new RegExp('(?:^|[^a-z])'+p+'(?:[^a-z]|$)').test(key));
  return shapes[piece]||'M12 3l8 9-8 9-8-9Z';
}
function rankMarkerLayout(ms,x,y,begin,finish){
  const markers=[];
  for(const m of ms){
    if(!m.date)continue;
    const time=Date.parse(m.date+'T00:00:00Z'),v=Number(m.minimum);
    if(!Number.isFinite(time)||time<begin||time>finish||!Number.isFinite(v))continue;
    const px=x(time),py=y(v);
    if(py<8||py>108)continue;
    const candidates=[];
    for(const dy of [0,-19,19,-38,38,-57,57,-76,76])for(const dx of [0,-19,19,-38,38,-57,57,-76,76,-95,95]){
      const cx=Math.max(42,Math.min(309,px+dx)),cy=Math.max(12,Math.min(105,py+dy));
      candidates.push({cx,cy,d:(cx-px)**2+(cy-py)**2});
    }
    candidates.sort((a,b)=>a.d-b.d);
    const pos=candidates.find(p=>markers.every(q=>Math.hypot(p.cx-q.cx,p.cy-q.cy)>=19))||candidates[candidates.length-1];
    markers.push({m,px,py,cx:pos.cx,cy:pos.cy});
  }
  return markers;
}
function renderRankMarkers(ms,x,y,begin,finish){
  return rankMarkerLayout(ms,x,y,begin,finish).map(({m,px,py,cx,cy})=>{
    const label=esc(m.name)+' · '+date(m.date)+' · '+fmt(m.minimum)+' pts'+(/estimated|interpolated|fallback/i.test(m.precision||'')?' (estimated)':'');
    return `<g class="rank-marker" tabindex="0" role="button" aria-label="${label}" data-rank-detail="${label}"><title>${label}</title>${Math.hypot(cx-px,cy-py)>1?`<line x1="${px}" y1="${py}" x2="${cx}" y2="${cy}" class="rank-marker-link"/><circle cx="${px}" cy="${py}" r="2" fill="var(--gold)"/>`:''}<circle cx="${cx}" cy="${cy}" r="9" class="rank-marker-bg"/><path d="${rankPiece(m)}" fill-rule="evenodd" transform="translate(${cx-7},${cy-7}) scale(.5833)" class="rank-marker-piece"/></g>`;
  }).join('');
}
function rankChart(r,key){const begin=Date.UTC(2026,0,1),finish=Date.UTC(2026,11,10),start=Number(r.rank_start.points),end=Number(r.rank_end.points),lo=Math.min(start,end),hi=Math.max(lo+1,end),x=t=>40+(t-begin)/(finish-begin)*270,y=v=>106-(v-lo)/(hi-lo)*92,colour=key==='daily'?'#b88638':'var(--arena)',vals=[[begin,start],...(r.progression||[]).filter(p=>/^2026-\d\d-\d\d$/.test(p.date)).map(p=>[Date.parse(p.date+'T00:00:00Z'),Number(p.points)]),[finish,end]],path=vals.map(([t,v])=>`${x(t)},${y(v)}`).join(' '),ms=r.milestones||[];
let body=[0,.5,1].map(f=>{let v=lo+f*(hi-lo);return `<line x1="40" x2="310" y1="${y(v)}" y2="${y(v)}" stroke="var(--line)" opacity=".4"/><text x="34" y="${y(v)+3}" text-anchor="end" font-size="9" class="svg-sub">${fmt(v)}</text>`}).join('');body+=`<polygon points="40,106 ${path} 310,106" fill="${colour}" opacity=".16"/><polyline points="${path}" fill="none" stroke="${colour}" stroke-width="2.6" stroke-linejoin="round"/>`;
for(const m of ms){const yy=y(m.minimum);if(yy<8||yy>108)continue;body+=`<line x1="40" x2="310" y1="${yy}" y2="${yy}" stroke="var(--gold)" stroke-dasharray="3 3" opacity=".8"/>`;}body+=renderRankMarkers(ms,x,y,begin,finish);body+=[begin,Date.UTC(2026,3,1),Date.UTC(2026,6,1),Date.UTC(2026,9,1),finish].map((t,i)=>`<text x="${x(t)}" y="124" text-anchor="${i===0?'start':i===4?'end':'middle'}" font-size="9" class="svg-sub">${['Jan','Apr','Jul','Oct','Dec 10'][i]}</text>`).join('');return `<svg class="rank-graph" viewBox="0 0 320 132" role="img" aria-label="Career points ${fmt(start)} to ${fmt(end)}">${body}</svg>`}
function rankBlock(name,r,key){const start=r.rank_start,end=r.rank_end,rankPart=(rk,label)=>`<div><span class="rank-medal">${rankImg(rk)}</span><span><strong>${esc(rk.name)}</strong>${fmt(rk.points)} pts${rk.estimated?'*':''} · ${label}</span></div>`;return `<div class="wide-rank">${sec(name)}<div class="rank-header">${rankPart(start,'Jan 1')}<span style="color:var(--gold);font-size:18px">→</span>${rankPart(end,'Dec 10')}</div>${rankChart(r,key)}<div class="milestones">${(r.milestones||[]).map(m=>`<span class="milestone"><strong>${esc(m.name)}</strong> · ${date(m.date)}${/estimated|interpolated|fallback/i.test(m.precision||'')?'*':''}</span>`).join('')}</div><output class="rank-selection" aria-live="polite" hidden></output></div>`}
function activity(dp,ap,show){
  const dscale=Math.ceil(Math.max(1,...dp)/4)*4,ascale=Math.ceil(Math.max(1,...ap)/4)*4,both=show.daily&&show.arena;
  let lines='';for(let i=0;i<12;i++){
    const x=35+i*23,bw=both?8:16;
    if(show.daily)lines+=`<rect x="${x+(both?0:1)}" y="${104-dp[i]/dscale*82}" width="${bw}" height="${dp[i]/dscale*82}" rx="2" fill="#b88638"><title>${monthNames[i]} daily points: ${dp[i]}</title></rect>`;
    if(show.arena)lines+=`<rect x="${x+(both?9:1)}" y="${104-ap[i]/ascale*82}" width="${bw}" height="${ap[i]/ascale*82}" rx="2" fill="var(--arena)"><title>${monthNames[i]} arena points: ${ap[i]}</title></rect>`;
    lines+=`<text x="${x+8.5}" y="117" text-anchor="middle" font-size="8" class="svg-sub">${monthNames[i]}</text>`;
  }
  return `<svg class="activitychart" viewBox="0 0 333 133" role="img" aria-label="Monthly points scored">${[0,1,2,3,4].map(i=>`<line x1="32" y1="${104-i*20.5}" x2="309" y2="${104-i*20.5}" stroke="var(--line)" opacity=".4"/>${show.daily?`<text x="27" y="${107-i*20.5}" font-size="8" text-anchor="end" fill="var(--gold)">${fmt(i*dscale/4)}</text>`:''}${show.arena?`<text x="${both?313:27}" y="${107-i*20.5}" text-anchor="${both?'start':'end'}" font-size="8" fill="var(--arena)">${fmt(i*ascale/4)}</text>`:''}`).join('')}${lines}${show.daily?'<text x="32" y="11" font-size="9" fill="var(--gold)">Daily pts</text>':''}${show.arena?`<text x="${both?310:32}" y="11" font-size="9" text-anchor="${both?'end':'start'}" fill="var(--arena)">Arena pts</text>`:''}</svg>`;
}
function calendar(activity,show){let cells='';for(let i=0;i<344;i++){const week=Math.floor((i+3)/7),day=(i+3)%7;const dayKey=new Date(Date.UTC(2026,0,i+1)).toISOString().slice(0,10),d=activity.daily?.[dayKey]||0,a=activity.arena?.[dayKey]||0,colour=d&&a?'#79624b':d?'#b68a40':a?'var(--arena)':'var(--line)';const opacity=(d||a)?.85:.22;cells+=`<rect x="${7+week*6.45}" y="${12+day*8.6}" width="5.4" height="7.1" rx="1" fill="${colour}" opacity="${opacity}"><title>${new Date(Date.UTC(2026,0,i+1)).toISOString().slice(0,10)} · ${[...(show.daily?[d+' daily games']:[]),...(show.arena?[a+' verified arenas']:[])].join(', ')}</title></rect>`}return `<svg class="calendar" viewBox="0 0 334 76" role="img" aria-label="344-day completed-game and verified arena activity">${cells}${monthNames.map((m,i)=>`<text x="${7+i*27.1}" y="8" font-size="7.3" class="svg-sub">${m}</text>`).join('')}</svg>`}
function radarKeys(show){return [...(show.daily?['activity','daily_points']:[]),...(show.league?['league']:[]),...((show.daily||show.arena)?['consistency']:[]),...(show.arena?['arenas','arena']:[])];}
function radar(comp,show){
  const keys=radarKeys(show),axes=comp?.axes||{},names={activity:'Daily games',daily_points:'Daily points',league:'League games',consistency:'Active days',arenas:'Arenas',arena:'Arena points'},labels=keys.map(k=>names[k]),values=keys.map(k=>axes[k]?.percentile??null),n=keys.length,color=k=>k==='arena'||k==='arenas'?'var(--arena)':k==='consistency'?'var(--ink)':'var(--gold)';
  if(n<3)return `<div class="signature-bars">${keys.map((k,i)=>`<div class="statline"><span>${labels[i]} percentile</span><b>${number(values[i])}</b></div>${values[i]==null?'':`<div class="track"><i style="--w:${values[i]}%"></i></div>`}`).join('')}</div>`;
  const cx=165,cy=106,r=70,xy=(i,v=1)=>[cx+Math.sin(i*2*Math.PI/n)*r*v,cy-Math.cos(i*2*Math.PI/n)*r*v],pts=v=>keys.map((_,i)=>xy(i,v).join(',')).join(' ');
  return `<svg class="radar" viewBox="0 0 330 230" role="img" aria-label="${n} active-member percentile axes">${[.25,.5,.75,1].map(v=>`<polygon points="${pts(v)}" stroke="var(--line)" fill="none" opacity=".8"/>`).join('')}${keys.map((_,i)=>`<line x1="${cx}" y1="${cy}" x2="${xy(i)[0]}" y2="${xy(i)[1]}" stroke="var(--line)"/>`).join('')}${values.every(v=>v!=null)?`<polygon points="${values.map((v,i)=>xy(i,v/100).join(',')).join(' ')}" fill="#bc8434" fill-opacity=".32" stroke="#b68535" stroke-width="2.2"/>`:values.map((v,i)=>v!=null&&values[(i+1)%n]!=null?`<line x1="${xy(i,v/100)[0]}" y1="${xy(i,v/100)[1]}" x2="${xy((i+1)%n,values[(i+1)%n]/100)[0]}" y2="${xy((i+1)%n,values[(i+1)%n]/100)[1]}" stroke="#b68535" stroke-width="2"/>`:'').join('')}${values.map((v,i)=>{const [x,y]=xy(i,(v??0)/100),[lx,ly]=xy(i,1.43);return `${v==null?'':`<circle cx="${x}" cy="${y}" r="4" fill="${color(keys[i])}" stroke="var(--paper)"/>`}<text x="${lx}" y="${Math.max(11,ly-3)}" text-anchor="middle" font-size="10" class="svg-ink">${labels[i]}</text><text x="${lx}" y="${Math.max(25,ly+11)}" text-anchor="middle" font-size="14" font-weight="bold" class="svg-serif" fill="${color(keys[i])}">${v==null?'—':fmt(v)+(axes[keys[i]]?.estimated?'*':'')}</text>`}).join('')}</svg>`;
}
function percentile(axis,label){const cohort=label==='Daily Points'?'daily scorers':'arena scorers';const p=axis?.percentile;return `<div class="percent"><svg viewBox="0 0 100 100" role="img" aria-label="${p==null?'Unavailable':fmt(p)+' percentile'}"><circle cx="50" cy="50" r="43" stroke="#88683c" stroke-width="5" fill="none"/>${p==null?'':`<circle cx="50" cy="50" r="43" pathLength="100" stroke="#e9c36e" stroke-width="5" fill="none" stroke-dasharray="${p} ${100-p}" stroke-linecap="round" transform="rotate(-90 50 50)"/>`}<text x="50" y="49" text-anchor="middle" fill="#ffe3a1" class="svg-serif" font-size="27" font-weight="bold">${p==null?'—':fmt(p)}</text><text x="50" y="62" text-anchor="middle" fill="#efd5a2" font-size="9">percentile</text></svg><b>${label}${axis?.estimated?'*':''}</b><small>${fmt(axis?.members||0)} eligible ${cohort}${p==null?' · unavailable':''}</small></div>`}
const mark='/assets/recap/p2k-watermark.webp';
function participation(x){
  const a=x.daily,b=x.arena,positive=(...v)=>v.some(n=>Number(n)>0);
  const daily=positive(a.games,a.points,a.matches_played,a.matches_started,a.matches_finished,a.games_started_recorded,a.ongoing_at_cutoff,a.carried_in),arena=positive(b.arenas,b.games,b.points,b.undated_arenas,b.approximate_arenas);
  return {daily,arena,league:daily&&positive(a.league_matches,a.league_started,a.league_finished,a.league_games,a.league_points),across:daily&&positive(a.matches_started)};
}
function makeChapters(x){const show=participation(x);const a=x.daily,b=x.arena,comp=x.comparison||{},sen=x.seniority||{},d=wdlData(a),ar=wdlData(b),t=teamData(a),dp=Object.values(x.months).map(m=>m.daily_points),ap=Object.values(x.months).map(m=>m.arena_points),leagueEntries=Object.entries(a.league_starts||{}),mx=Math.max(1,...leagueEntries.map(([,v])=>v));const avatar=typeof x.avatar==='string'&&/^https:\/\/(?:images\.chesscomfiles\.com|images\.chess\.com|www\.chess\.com)\//i.test(x.avatar)?x.avatar:null;
const seniority=`<div class="seniority"><div class="joined">Member since <b>${date(sen.joined)}</b></div>${sen.years!=null?`<div class="age">${[['years','Years'],['months','Months'],['days','Days']].map(([k,l])=>`<div><b>${number(sen[k])}</b><small>${l}</small></div>`).join('')}</div>`:''}<div class="rankline">${sen.rank!=null?`You are currently the ${ordinal(sen.rank)} longest-serving member.`:sen.known_rank!=null?`${ordinal(sen.known_rank)} among ${number(sen.known_members)} members with known joining dates.`:'Complete seniority ranking unavailable.'}</div></div>`;
const largest=a.largest_started_match;const large=largest?call('trophy',fmt(largest.boards)+' boards',`Largest match · <a href="${/^https:\/\/www\.chess\.com\/club\/matches\/\d+$/.test(largest.url)?largest.url:'#'}" target="_blank" rel="noopener">${esc(largest.name)}</a>`):call('trophy','—','Largest match not recorded');
const result=[
['Your 2026','cover',heading('crown','Personal year in review','Your 2026 in<br>Promote to King')+`<div class="ribbon">${avatar?`<img class="avatar" src="${esc(avatar)}" alt="">`:''}@${esc(x.member)}</div><div class="period">1 January – 10 December 2026 · UTC</div>${seniority}`+tiles([...(show.daily?[[fmt(a.points),'Daily points earned','trophy']]:[]),...(show.arena?[[fmt(b.points)+(b.approximate_arenas?'*':''),'Arena points earned','bolt']]:[]),...(show.daily?[[fmt(a.games),'Daily games finished','knight'],[fmt(a.matches_started),'Daily matches started','flag']]:[]),...(!show.daily&&show.arena?[[fmt(b.arenas),'Arenas played','flag']]:[])])+`<div class="cover-art"><span class="piece">♞</span><span class="piece">♟</span><img src="${mark}" alt=""><span class="piece">♟</span><span class="piece">♜</span></div><p class="motto">Every game counts. Every player matters.</p>`],
['Your daily battles','daily',heading('swords','Daily team matches','Your daily battles','Completed results and participation, separately.')+(a.games>0?sec('Games finished during the period')+`<div class="chartpair animate">${donut(d,fmt(a.games),'games finished')}${legend(d)}</div>`+call('trophy',fmt(a.points),'Daily points earned from completed games')+rates(a,a.points):'')+sec('Match and game participation')+stats([['Matches started',fmt(a.matches_started)],['Matches finished',fmt(a.matches_finished)],['Recorded games started',number(a.games_started_recorded)],['Matches ongoing at cutoff',number(a.ongoing_at_cutoff)],['Matches carried in',number(a.carried_in)],['Matches played in period',fmt(a.matches_played)]])],
['Defending our colours','league',heading('flag','League competition','Defending our colours','Participation by match start; results by completion.')+sec('Matches started during the period')+tiles([[number(a.league_started),'League matches started','trophy'],[number(a.friendly_started),'Friendly matches started','flag']])+`<div class="bars animate${leagueEntries.length>4?' dense':''}">${leagueEntries.map(([l,v])=>`<div class="barrow"><span>${esc(l)}</span><div class="track"><i style="--w:${100*v/mx}%"></i></div><b>${fmt(v)}</b></div>`).join('')||'<p class="note">No league starts recorded.</p>'}${a.unclassified_started?`<p class="note">${fmt(a.unclassified_started)} unclassified starts.</p>`:''}</div>`+sec('Individual league games finished')+tiles([[fmt(a.league_games),'Games finished'],[fmt(a.league_points),'League points earned']])+sec('Team league matches finished · '+number(a.league_finished))+`<div class="chartpair animate">${donut(t,number(a.league_finished),'team matches')}${legend(t)}</div>`],
['The arena','arena',heading('bolt','Multi-club arenas','The arena is yours','Arena events dated within the reference period.')+sec('Arena participation and scoring')+call('bolt',fmt(b.points)+(b.approximate_arenas?'*':''),'Arena points earned',fmt(b.arenas),'Arenas played')+(b.games>0?`<div class="chartpair animate">${donut(ar,fmt(b.games),'covered games')}${legend(ar)}</div>`+rates(b,b.wins+b.draws/2):'')+(b.undated_arenas?`<p class="note">${fmt(b.undated_arenas)} arena results have no verified edition date.</p>`:'')+sec('Your arena highlights')+tiles([[number(b.best_streak),'Best reported win streak','bolt'],[number(b.best_score),'Best arena points','trophy'],[ordinal(b.best_finish),'Best finish','medal'],[fmt(b.podiums),'Podium finishes','crown']])],
['Your rise through the ranks','rank',heading('medal','Career progression','Your rise through the ranks','Career points at the start and end of the edition.')+(show.daily?rankBlock('Daily team points',a,'daily'):'')+(show.arena?rankBlock('Live arena points',b,'arena'):'')],
['Across the chessboard','across',heading('globe','Breadth of participation','Across the chessboard',`Based on ${fmt(a.matches_started)} daily matches started during the period.`)+`<div class="opponent-hero"><div>${icon('people')}<b>${number(a.started_opponents)}</b><span>Known unique opponents</span></div><div>${icon('globe')}<b>${number(a.started_clubs)}</b><span>Opposing clubs</span></div></div>`+large+sec('Match formats · '+fmt(a.matches_started)+' starts')+`<div class="duo-donut animate">${mini('Time control',distributions(boundedDistribution(a.formats?.time_control)))}${mini('Rating limit',distributions(boundedDistribution(a.formats?.rating_limit,true)))}</div>`+`<div class="statline"><span>Standard / Chess960${(Number(a.formats?.rules?.Standard||0)+Number(a.formats?.rules?.Chess960||0))!==Number(a.matches_started)?` · ${fmt((a.formats?.rules?.Standard||0)+(a.formats?.rules?.Chess960||0))} of ${fmt(a.matches_started)} classified`:""}</span><b>${fmt(a.formats?.rules?.Standard||0)} / ${fmt(a.formats?.rules?.Chess960||0)}</b></div>`],
['A year of activity','activity',heading('calendar','Your 2026 timeline','A year of activity','When you scored your points throughout 2026.')+sec('Points earned by month')+`<div class="animate">${activity(dp,ap,show)}</div><div class="key">${show.daily?'<span><i style="--c:#b88638"></i>Daily points</span>':''}${show.arena?`<span><i style="--c:var(--arena)"></i>Arena points${b.approximate_arenas?'*':''}</span>`:''}${show.daily&&show.arena?'<span>Separate scales</span>':''}</div><div class="month-table">${monthNames.map((m,i)=>`<span>${m}${show.daily?`<b>${fmt(dp[i])}</b>`:''}${show.arena?`<em>${fmt(ap[i])}</em>`:''}</span>`).join('')}</div><div class="monthly-summary">${show.daily?tile(a.best_month?fmt(x.months[a.best_month].daily_points)+' pts':'—','Best daily month · '+monthLabel(a.best_month)):''}${show.arena?tile(b.best_month?fmt(x.months[b.best_month].arena_points)+' pts':'—','Best arena month · '+monthLabel(b.best_month)):''}</div>`+sec(show.daily&&show.arena?'Completed-game and arena activity':show.daily?'Completed-game activity':'Verified arena activity')+`<div class="animate">${calendar({daily:show.daily?x.activity?.daily:{},arena:show.arena?x.activity?.arena:{}},show)}</div><div class="key">${show.daily?'<span><i style="--c:#b68a40"></i>Daily result</span>':''}${show.arena?'<span><i style="--c:var(--arena)"></i>Arena</span>':''}${show.daily&&show.arena?'<span><i style="--c:#79624b"></i>Both</span>':''}</div>`],
['Your player signature','signature',heading('chart','Your contribution','Your player signature','How your annual activity compares with active club members.')+`<div class="animate">${radar(comp,show)}</div><div class="percentiles animate">${show.daily?percentile(comp.axes?.daily_points,'Daily Points'):''}${show.arena?percentile(comp.axes?.arena,'Arena Points'):''}</div>`]
];return result.filter(([,cls])=>cls==='cover'||(cls==='daily'&&show.daily)||(cls==='league'&&show.league)||(cls==='arena'&&show.arena)||(cls==='across'&&show.across)||(['rank','activity','signature'].includes(cls)&&(show.daily||show.arena)));}
function fitRecapCards(deck){
  for(const card of deck.querySelectorAll('.slide:not(.welcome)')){
    card.classList.remove('fit-tight','fit-compact','fit-scroll');
    if(card.scrollHeight>card.clientHeight+1)card.classList.add('fit-tight');
    if(card.scrollHeight>card.clientHeight+1)card.classList.add('fit-compact');
    if(card.scrollHeight>card.clientHeight+1)card.classList.add('fit-scroll');
  }
}
function selectRankMarker(marker){
  const rank=marker.closest('.wide-rank'),out=rank.querySelector('.rank-selection');
  // An overlay keeps the full chart and all milestone dates in view.
  rank.querySelectorAll('.rank-marker').forEach(m=>m.classList.toggle('selected',m===marker));
  out.textContent=marker.dataset.rankDetail;out.hidden=false;
}
function render(x){const chapters=makeChapters(x);const deck=document.getElementById('deck'),dots=document.getElementById('dots'),index=document.getElementById('index'),pos=document.getElementById('position'),prev=document.getElementById('prev'),next=document.getElementById('next');let current=0;deck.innerHTML=chapters.map(([name,cls,body],i)=>`<article class="slide ${cls}" role="group" aria-roledescription="card" aria-label="${i+1} of ${chapters.length}: ${name}">${body}</article>`).join('');dots.innerHTML=chapters.map(([name],i)=>`<button aria-label="Card ${i+1}: ${name}" data-i="${i}"></button>`).join('');index.innerHTML=chapters.map(([name],i)=>`<button data-i="${i}"><span>${String(i+1).padStart(2,'0')}</span>${name}</button>`).join('');function update(i){current=Math.max(0,Math.min(chapters.length-1,i));[...dots.children,...index.children].forEach(b=>b.setAttribute('aria-current',String(+b.dataset.i===current)));[...deck.children].forEach((el,j)=>el.classList.toggle('active',j===current));pos.textContent=`${current+1} / ${chapters.length}`;prev.disabled=current===0;next.disabled=current===chapters.length-1}let target=null;function go(i){i=Math.max(0,Math.min(chapters.length-1,i));target=i;update(i);deck.scrollTo({left:i*deck.clientWidth,behavior:matchMedia('(prefers-reduced-motion: reduce)').matches?'auto':'smooth'});setTimeout(()=>{if(target===i)target=null},400)};for(const b of [...dots.children,...index.children])b.onclick=()=>go(+b.dataset.i);prev.onclick=()=>go(current-1);next.onclick=()=>go(current+1);deck.addEventListener('scroll',()=>{if(target===null)update(Math.round(deck.scrollLeft/deck.clientWidth))},{passive:true});deck.addEventListener('pointerdown',()=>{target=null},{passive:true});window.addEventListener('resize',()=>{fitRecapCards(deck);deck.scrollLeft=current*deck.clientWidth;update(current)});window.addEventListener('keydown',e=>{if(e.altKey||e.ctrlKey||e.metaKey||/INPUT|TEXTAREA|SELECT/.test(e.target.tagName)||e.target.isContentEditable)return;if(e.key==='ArrowRight'||e.key==='ArrowLeft'){e.preventDefault();go(current+(e.key==='ArrowRight'?1:-1))}else if(e.key==='Home'||e.key==='End'){e.preventDefault();go(e.key==='Home'?0:chapters.length-1)}});document.getElementById('nav').hidden=chapters.length===1;pos.hidden=chapters.length===1;update(0);deck.querySelectorAll('.rank-marker').forEach(marker=>{marker.addEventListener('click',()=>selectRankMarker(marker));marker.addEventListener('keydown',e=>{if(e.key==='Enter'||e.key===' '){e.preventDefault();selectRankMarker(marker)}else if(e.key==='Escape'){const rank=marker.closest('.wide-rank');rank.querySelector('.rank-selection').hidden=true;marker.classList.remove('selected')}})});deck.addEventListener('click',e=>{if(!e.target.closest('.rank-marker'))deck.querySelectorAll('.rank-selection').forEach(o=>o.hidden=true)});fitRecapCards(deck);if(document.fonts?.ready)document.fonts.ready.then(()=>fitRecapCards(deck));deck.querySelectorAll('img[data-rank-src]').forEach(img=>{const fallback=img.dataset.rankSrc,src=fallback.replace(/\/([^/]+)\.png$/,'/thumbs/192/$1.webp');if(window.P2K_RANK_LADDER)window.P2K_RANK_LADDER.setImage(img,{src,fallback,size:192});});}
const theme=document.getElementById('theme');function setTheme(t){document.body.dataset.theme=t;theme.innerHTML=icon(t==='dark'?'sun':'moon');theme.title=t==='dark'?'Switch to light theme':'Switch to dark theme'}setTheme(matchMedia('(prefers-color-scheme: dark)').matches?'dark':'light');theme.onclick=()=>setTheme(document.body.dataset.theme==='dark'?'light':'dark');

const params=new URLSearchParams(location.search),route=location.pathname.match(/^\/recap2026(?:\/([a-z0-9_-]{1,80}))?\/?$/i),member=route?route[1]||'':params.get('member')||'',year=route?'2026':params.get('y')||'2026',preview=params.get('preview')==='1';
function welcome(message,login=false){const status=document.getElementById('pyrStatus');status.textContent=login?'Chess.com authentication required':'Personal Year in Review';document.getElementById('deck').innerHTML=`<article class="slide welcome"><img src="${mark}" alt="Promote to King">${heading('crown','Personal year in review','Your 2026 in Promote to King')}<p>${esc(message)}</p>${login?`<a class="signin" href="/server/team-points/public/oauth.php?action=login&amp;return=${encodeURIComponent(location.pathname+location.search+location.hash)}">Sign in with Chess.com</a>`:'<a class="signin" href="/app/">Return to Promote to King</a>'}</article>`;}
async function jsonRequest(url,options={}){
    const response=await fetch(url,{credentials:'same-origin',cache:'no-store',referrerPolicy:'same-origin',...options,headers:{Accept:'application/json',...options.headers}});
    const data=await response.json();return {response,data};
}
async function reconnectPreview(){
    document.getElementById('pyrStatus').textContent='Checking your existing Chess.com session…';
    const session=await jsonRequest('/server/team-points/public/oauth.php?action=session');
    if(!session.response.ok||session.data.ok===false||typeof session.data.authenticated!=='boolean')throw Error(session.data.error?.message||'Unable to verify your Chess.com session. Please retry.');
    if(!session.data.authenticated)return false;
    document.getElementById('pyrStatus').textContent='Reconnecting administrator preview…';
    const connection=await jsonRequest('/server/team-points/public/session.php',{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify({bootstrap_assertion:String(session.data.admin_bootstrap||'')})});
    if(!connection.response.ok||!connection.data.ok)throw Error(connection.data.error?.message||'Unable to reconnect the administrator session.');
    return true;
}
function signIn(){welcome(params.get('oauth_result')==='fail'?'Sign-in was not completed. Try again to discover your recap.':'Sign in with Chess.com to discover your personal Year in Review.',true);}
function configureSharing(info){
    if(!info||!/^\/recap2026\/[a-z0-9_-]{1,80}$/i.test(info.url||''))return;
    const share=document.getElementById('share'),settings=document.getElementById('sharing'),status=document.getElementById('pyrStatus');
    if(!share||!settings)return;
    const link=new URL(info.url,location.origin).href;
    share.hidden=!info.public;share.textContent=info.owner?'Share my recap':'Share';share.title=link;
    share.onclick=async()=>{try{await navigator.clipboard.writeText(link);status.textContent='Public recap link copied.';}catch(_){window.prompt('Copy the public recap link:',link);}};
    settings.hidden=!info.owner;settings.textContent=info.public?'Public':'Private';settings.title=info.public?'Disable public sharing':'Enable public sharing';settings.setAttribute('aria-pressed',String(info.public));
    settings.onclick=async()=>{
        const next=!info.public;if(!confirm(next?'Allow anyone with your recap link to view your annual review?':'Disable public sharing? You can still view your recap when signed in.'))return;
        settings.disabled=true;
        try{
            const session=await jsonRequest('/server/team-points/public/oauth.php?action=session');
            if(!session.response.ok||!session.data.authenticated||!session.data.csrf)throw Error('Sign in with Chess.com to manage sharing.');
            const p=await jsonRequest('/server/team-points/public/personal-recap.php?action=sharing&y=2026',{method:'POST',headers:{'Content-Type':'application/json','X-Club-Tools-Request':'personal-recap-sharing'},body:JSON.stringify({public:next,csrf:session.data.csrf})});
            if(!p.response.ok||!p.data.ok)throw Error(p.data.error?.message||'Sharing could not be updated.');
            configureSharing(p.data.sharing);status.textContent=next?'Public sharing enabled.':'Public sharing disabled.';
        }catch(e){status.textContent=e.message||'Sharing update failed.';}finally{settings.disabled=false;}
    };
}
async function run(){
    const p=new URLSearchParams({action:preview?'preview':'view',y:year});if(member)p.set('member',member);
    const url='/server/team-points/public/personal-recap.php?'+p;
    let {response:r,data:d}=await jsonRequest(url);
    // OAuth identity and Team Points admin authorization have independent lifetimes.
    // Only the explicit recoverable admin-session error triggers one secure bootstrap.
    if(preview&&r.status===401&&d.error?.code==='ADMIN_SESSION_REQUIRED'){
        if(!await reconnectPreview()){signIn();return;}
        ({response:r,data:d}=await jsonRequest(url));
    }
    if(!r.ok||!d.ok){
        if(r.status===401&&(d.error?.code==='LOGIN_REQUIRED'||d.error?.code==='CANDIDATE_PREVIEW_REAUTH_REQUIRED')){signIn();return;}
        welcome(d.error?.message||'Your recap is not available yet.');return;
    }
    const x=d.recap;if(x?.schema!==4)throw Error('Recap needs regeneration for revision 4.');document.getElementById('pyrStatus').textContent=(d.preview?'Administrator preview · ':'')+(x.provisional?'Provisional · ':'')+'Generated '+x.generated_at.slice(0,10)+' UTC';render(x);if(!preview&&d.sharing)configureSharing(d.sharing);
}
run().catch(e=>welcome(e.message||'Recap unavailable.'));

})();
