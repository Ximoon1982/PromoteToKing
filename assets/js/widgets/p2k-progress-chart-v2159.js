/* P2K 2.15.9 Club Progress: square, read-only points history and goal-aligned linear forecast.
   Self-contained within the embed iframe; no host script, external chart library, or invented scores. */
(function(root){"use strict";
 const MS=86400000;
 const xml=value=>String(value??"").replace(/[&<>"']/g,c=>({"&":"&amp;","<":"&lt;",">":"&gt;",'"':"&quot;","'":"&#39;"}[c]));
 const format=new Intl.NumberFormat("en-GB",{maximumFractionDigits:1});
 const pointsValue=value=>Number.isFinite(Number(value))?format.format(Number(value)):"—";
 function normalize(raw){
   const sorted=(Array.isArray(raw)?raw:[]).map(item=>{
     const stamp=String(item?.date||"").slice(0,10);
     const time=Date.parse(stamp+"T00:00:00Z"),value=Number(item?.value);
     return {day:time/MS,value,stamp};
   }).filter(p=>Number.isFinite(p.day)&&Number.isFinite(p.value)&&p.value>=0).sort((a,b)=>a.day-b.day);
   const unique=[];for(const p of sorted){if(unique.length&&unique.at(-1).day===p.day)unique[unique.length-1]=p;else unique.push(p)}
   return unique;
 }
 function slopeOf(points){
   if(points.length<7||points.at(-1).day-points[0].day<7)return null;
   const zero=points[0].day,meanX=points.reduce((s,p)=>s+p.day-zero,0)/points.length;
   const meanY=points.reduce((s,p)=>s+p.value,0)/points.length;
   let numer=0,denom=0;
   for(const p of points){const x=p.day-zero-meanX;numer+=x*(p.value-meanY);denom+=x*x}
   const slope=denom?numer/denom:0;
   return slope>0&&Number.isFinite(slope)?slope:null;
 }
 function dateOf(day){return new Date(Math.round(day)*MS).toISOString().slice(0,10)}
 function formatDate(day){return new Intl.DateTimeFormat("en-GB",{day:"numeric",month:"short",year:"numeric",timeZone:"UTC"}).format(new Date(day*MS))}
 // Daily history uses calendar dates encoded as UTC-midnight day coordinates.
 // Derive today's calendar date in the viewer's timezone (including DST).
 function todayMarker(settings,now,start,end,x,top,bottom){
   if(settings.showTodayLine!==true)return "";
   const today=Date.UTC(now.getFullYear(),now.getMonth(),now.getDate())/MS;
   if(!Number.isFinite(today)||today<start||today>end)return "";
   const px=x(today).toFixed(2);
   return '<path class="p2kw-progress-today" d="M'+px+' '+top+'V'+bottom+'" stroke="var(--muted)" stroke-width=".65" opacity=".8" fill="none" pointer-events="none"/>';
 }
 // Optional calibrated graduations. Keep every minor tick at its true value;
 // thin only labels when the fixed 256px plot cannot accommodate them.
 function pointsAxis(settings,min,max,x1,x2,top,bottom){
   if(settings.showPointsAxis!==true)return null;
   const step=10000,span=max-min;
   if(!Number.isFinite(span)||span<=0)return "";
   const y=v=>bottom-(v-min)/span*(bottom-top),first=Math.ceil(min/step)*step,last=Math.floor(max/step)*step;
   const count=Math.max(0,Math.floor((last-first)/step)+1),spacing=step/span*(bottom-top);
   const labelStride=Math.max(1,Math.ceil(13/spacing)),labelStep=step*labelStride;
   let grid='',labels='';
   if(count<=200){
     for(let v=first;v<=last;v+=step){
       const py=y(v).toFixed(3);
       grid+='<path data-points-tick="'+v+'" d="M'+(x1-3)+' '+py+'H'+x2+'" stroke="var(--muted)" stroke-width=".45" opacity=".42"/>';
     }
   }else{
     // Exact 10k spacing without generating tens of thousands of SVG nodes.
     // At subpixel spacing the minor rules fade rather than obscure the data.
     const opacity=Math.min(.42,spacing*.15);
     grid='<defs><pattern id="p2kw-points-grid" data-points-step="10000" patternUnits="userSpaceOnUse" x="'+(x1-3)+'" y="'+y(last).toFixed(8)+'" width="'+(x2-x1+3)+'" height="'+spacing.toFixed(8)+'"><path d="M0 0H'+(x2-x1+3)+'" stroke="var(--muted)" stroke-width=".45" opacity="'+opacity+'"/></pattern></defs><rect x="'+(x1-3)+'" y="'+top+'" width="'+(x2-x1+3)+'" height="'+(bottom-top)+'" fill="url(#p2kw-points-grid)"/>';
   }
   for(let v=Math.ceil(min/labelStep)*labelStep;v<=last;v+=labelStep){
     const py=y(v),label=v>=10000000?new Intl.NumberFormat('en-GB',{maximumFractionDigits:2}).format(v/1000000)+'M':format.format(v/1000)+'k';
     labels+='<text data-points-label="'+v+'" x="'+(x1-5)+'" y="'+(py+3).toFixed(2)+'" text-anchor="end" fill="var(--muted)" font-size="8.5" paint-order="stroke" stroke="var(--card)" stroke-width="1.5">'+xml(label)+'</text>';
   }
   return '<g class="p2kw-points-axis" pointer-events="none">'+grid+'<path d="M'+x1+' '+top+'V'+bottom+'" stroke="var(--muted)" stroke-width=".7" opacity=".85"/>'+labels+'</g>';
 }
 function endLabels(start,end,x1,x2){
   return '<text x="'+x1+'" y="244" fill="var(--muted)" font-size="9" paint-order="stroke" stroke="var(--card)" stroke-width="2">'+xml(formatDate(start))+'</text><text x="'+x2+'" y="244" text-anchor="end" fill="var(--muted)" font-size="9" paint-order="stroke" stroke="var(--card)" stroke-width="2">'+xml(formatDate(end))+'</text>';
 }
 function monthlyAxis(settings,start,end,x,x1,x2,top,bottom){
   if(settings.showMonthlyAxis!==true)return null;
   if(!Number.isFinite(start)||!Number.isFinite(end)||end<=start)return "";
   const d=new Date(start*MS);
   let year=d.getUTCFullYear(),month=d.getUTCMonth();
   let day=Date.UTC(year,month,1)/MS;
   if(day<start){month++;day=Date.UTC(year,month,1)/MS;}
   const months=[];
   // Existing forecast horizons are bounded to 5/10 years.
   for(let i=0;day<=end&&i<240;i++,month++,day=Date.UTC(year,month,1)/MS)months.push({day,px:x(day),stamp:dateOf(day)});
   let grid='',labels='',right=-Infinity;
   for(const m of months){
     const px=m.px.toFixed(3),d=new Date(m.day*MS);
     grid+='<path data-month-tick="'+m.stamp+'" d="M'+px+' '+top+'V'+(bottom+3)+'" stroke="var(--muted)" stroke-width=".45" opacity=".42"/>';
     const cx=Math.max(x1+16,Math.min(x2-16,m.px));
     if(cx-16<right+3)continue;
     right=cx+16;
     const label=['Jan','Feb','Mar','Apr','May','Jun','Jul','Aug','Sep','Oct','Nov','Dec'][d.getUTCMonth()]+' '+String(d.getUTCFullYear()).slice(-2);
     labels+='<text data-month-label="'+m.stamp+'" x="'+cx.toFixed(2)+'" y="239" text-anchor="middle" fill="var(--muted)" font-size="8.5" paint-order="stroke" stroke="var(--card)" stroke-width="1.5">'+xml(label)+'</text>';
   }
   if(!months.length)labels=endLabels(start,end,x1,x2);
   return '<g class="p2kw-month-axis" pointer-events="none">'+grid+'<path d="M'+x1+' '+bottom+'H'+x2+'" stroke="var(--muted)" stroke-width=".7" opacity=".85"/>'+labels+'</g>';
 }
 function render(raw,settings={},logoUrl="",now=new Date()){
   const all=normalize(raw);
   if(all.length<2)return {svg:"",message:"Historical club points are not yet available.",last:null,forecast:null};
   const current=all.at(-1),history=all.filter(p=>p.day>=current.day-89);
   if(history.length<2)return {svg:"",message:"Not enough historical points for a progression chart.",last:current.value,forecast:null};
   const amount=name=>{
     const rawValue=String(settings[name]??"").trim();
     return rawValue!==""&&Number.isFinite(Number(rawValue))&&Number(rawValue)>0?Number(rawValue):null;
   };
   const lower=amount("lowerReferencePoints"),upper=amount("upperReferencePoints");
   const lowerLabel=String(settings.lowerReferenceLabel||"").trim(),upperLabel=String(settings.upperReferenceLabel||"").trim();
   const recent=all.filter(p=>p.day>=current.day-30);
   const slope=slopeOf(recent),toUpper=upper!==null&&upper>current.value&&slope!==null?(upper-current.value)/slope:null;
   const forecastDay=toUpper!==null&&toUpper<=3650?current.day+toUpper:null;
   // End the time axis just beyond the estimated crossing of the upper goal.
   // The projection stays tied to the observed 30-day slope, not invented points.
   const endValue=forecastDay===null?null:upper+Math.max(1,(upper-current.value)*.04);
   const futureEnd=endValue===null?current.day:current.day+(endValue-current.value)/slope;
   const visibleStart=history[0].day,xEnd=Math.max(current.day+.5,futureEnd);
   let yMin=lower,yMax=upper;
   const lows=history.map(p=>p.value),smallest=Math.min(...lows),largest=Math.max(...lows);
   const baseSpan=Math.max(1,largest-smallest);
   if(yMin===null)yMin=Math.max(0,smallest-baseSpan*.16);
   if(yMax===null)yMax=largest+baseSpan*.16;
   if(endValue!==null)yMax=Math.max(yMax,endValue+Math.max(1,(endValue-yMin)*.08));
   if(yMax<=yMin){yMin=Math.max(0,smallest-baseSpan*.15);yMax=largest+baseSpan*.15+1}
   // Keep at least one integer point visible on very narrow reference ranges.
   if(yMax-yMin<1){yMin=Math.max(0,Math.floor(yMin));yMax=Math.max(yMin+1,Math.ceil(yMax));}
   const x1=42,x2=246,top=14,bottom=223,span=yMax-yMin;
   const x=p=>x1+(p-visibleStart)/Math.max(1,xEnd-visibleStart)*(x2-x1);
   const y=p=>Math.max(top,Math.min(bottom,bottom-(p-yMin)/span*(bottom-top)));
   const ppath=history.map((p,i)=>(i?"L":"M")+x(p.day).toFixed(2)+" "+y(p.value).toFixed(2)).join(" ");
   // Axis tick values are whole Club Points; preserve full precision in graph/projection math.
   // The step is at least 1, preventing duplicate integer labels for narrow ranges.
   const tickStep=Math.max(1,Math.ceil(span/4));
   const firstTick=Math.ceil(yMin/tickStep)*tickStep;
   const ticks=Array.from({length:Math.min(6,Math.max(0,Math.floor((yMax-firstTick)/tickStep)+1))},(_,i)=>{
     const val=firstTick+i*tickStep,py=y(val);
     return '<path d="M'+x1+' '+py.toFixed(1)+'H'+x2+'" stroke="var(--border)" stroke-width=".65"/>'+
       '<text x="2" y="'+(py+3).toFixed(1)+'" fill="var(--muted)" font-size="8.5" paint-order="stroke" stroke="var(--card)" stroke-width="1.5">'+xml(Math.round(val).toLocaleString("en-GB"))+'</text>';
   }).join("");
   const refs=[[lower,lowerLabel],[upper,upperLabel]].filter(([val])=>val!==null).map(([val,label])=>{
     const py=y(val),short=label.length>14?label.slice(0,13)+"…":label;
     return '<g><title>'+xml((label||"Reference")+" · "+Math.round(val).toLocaleString("en-GB"))+'</title>'+
       '<path d="M'+x1+' '+py.toFixed(1)+'H'+x2+'" stroke="var(--gold)" stroke-width="1.25" opacity=".9"/>'+
       (short?'<text x="'+(x2-1)+'" y="'+(py<=top+6?py+12:py-4).toFixed(1)+'" text-anchor="end" fill="var(--gold)" font-size="10" font-weight="800" paint-order="stroke" stroke="var(--card)" stroke-width="2">'+xml(short)+'</text>':"")+
       '</g>';
   }).join("");
   let futureLine="";
   if(forecastDay!==null){
     const projected=current.value+slope*(xEnd-current.day);
     const segment='M'+x(current.day).toFixed(1)+' '+y(current.value).toFixed(1)+
       'L'+x(xEnd).toFixed(1)+' '+y(projected).toFixed(1);
     futureLine='<path d="'+segment+'" stroke="var(--card)" stroke-width="4.5" stroke-dasharray="5 4" fill="none"/>'+
       '<path d="'+segment+'" stroke="var(--blue)" stroke-width="2.6" stroke-dasharray="5 4" stroke-linecap="round" fill="none"/>';
   }
   // Keep the original club artwork full-size and full-color beneath the chart data.
   // The chart frame is square; the SVG viewport clips overflow automatically.
   const logo=logoUrl?'<image href="'+xml(logoUrl)+'" x="0" y="0" width="256" height="256" opacity="1" preserveAspectRatio="xMidYMid meet"/>':"";
   const svg='<svg class="p2kw-progress-chart" viewBox="0 0 256 256" role="img" aria-label="Historical club points with distinct blue projection and reference targets" xmlns="http://www.w3.org/2000/svg">'+
     '<rect x="0.75" y="0.75" width="254.5" height="254.5" fill="var(--card)"/>'+logo+
     (pointsAxis(settings,yMin,yMax,x1,x2,top,bottom)??ticks)+(monthlyAxis(settings,visibleStart,xEnd,x,x1,x2,top,bottom)??'')+refs+todayMarker(settings,now,visibleStart,xEnd,x,top,bottom)+
     '<path d="'+ppath+'" fill="none" stroke="var(--card)" stroke-width="5.4" opacity=".85" stroke-linecap="round" stroke-linejoin="round"/>'+
     '<path d="'+ppath+'" fill="none" stroke="var(--gold)" stroke-width="2.6" stroke-linecap="round" stroke-linejoin="round"/>'+
     futureLine+
     '<circle cx="'+x(current.day).toFixed(1)+'" cy="'+y(current.value).toFixed(1)+'" r="2.9" fill="var(--gold)"/>'+
     (settings.showMonthlyAxis===true?'':endLabels(visibleStart,xEnd,x1,x2))+
     '<rect x="0.75" y="0.75" width="254.5" height="254.5" fill="none" stroke="var(--border)" stroke-width="1.5" pointer-events="none"/></svg>';
   let message="";
   if(upper!==null&&upper<=current.value)message=(upperLabel||"Upper reference")+" reached";
   else if(forecastDay!==null)message=(upperLabel||"Upper reference")+" · estimated "+formatDate(forecastDay)+" (recent 30-day trend)";
   // The absence of positive recent growth is not presented as a fake forecast.
   return {svg,message,last:current.value,forecast:forecastDay?dateOf(forecastDay):null,historyCount:history.length};
 }
 function renderLppm(raw,settings,logoUrl,model,now=new Date()){
   const all=normalize(raw),own=model?.own,next=model?.next;
   if(!own||!next||!Number.isFinite(own.rate)||!Number.isFinite(next.days)||next.days<=0||all.length<2)return null;
   const start=model.start/MS*1000,anchor=model.anchor/MS*1000,end=anchor+next.days*1.04;
   const history=all.filter(p=>p.day>=Math.floor(start)&&p.day<=end);
   if(history.length<2||!Number.isFinite(start)||!Number.isFinite(end))return null;
   const v0=history.map(p=>p.value),lower=Number(settings.lowerReferencePoints);
   const min=lower>0?lower:Math.max(0,Math.min(...v0)-Math.max(1,(Math.max(...v0)-Math.min(...v0))*.16));
   const max=next.points+Math.max(1,(next.points-min)*.075,own.rate*next.days*.04);
   if(!Number.isFinite(max)||max<=min||next.points<=min)return null;
   const x1=42,x2=246,top=14,bottom=223;
   const x=t=>x1+(t-start)/(end-start)*(x2-x1),y=v=>bottom-(v-min)/(max-min)*(bottom-top);
   const coord=p=>[x(p[0]),y(p[1])];
   const path=ps=>ps.map((p,i)=>(i?'L':'M')+coord(p).map(v=>v.toFixed(2)).join(' ')).join('');
   const rgb=['#91c5a1','#c49bdc','#e9a6b0','#77b6da','#d2a96c','#b2b9ec','#c0c6a0','#d3a8df'];
   const slugOk=s=>/^[a-z0-9_-]{1,160}$/.test(s);
   // Clip in data coordinates. Never clamp out-of-range values onto the boundary.
   function firstVisible(ps){
     for(let i=0;i<ps.length;i++){
       const p=ps[i];if(p[0]>=start&&p[0]<=end&&p[1]>=min&&p[1]<=max)return p;
       if(i+1===ps.length)continue;
       const q=ps[i+1],dx=q[0]-p[0],dy=q[1]-p[1];let a=0,b=1;
       for(const [z,d,lo,hi] of [[p[0],dx,start,end],[p[1],dy,min,max]]){
         if(d===0){if(z<lo||z>hi){a=2;break;}continue;}
         const s=(lo-z)/d,t=(hi-z)/d;a=Math.max(a,Math.min(s,t));b=Math.min(b,Math.max(s,t));
       }
       if(a<=b)return[p[0]+a*dx,p[1]+a*dy];
     }return null;
   }
   const lines=[];
   for(const c of model.clubs||[]){
     if(!slugOk(c.slug)||c.slug===own.slug||!(Number(c.rank)<Number(own.rank)))continue;
     const segments=[];
     for(const [key,dash] of [['reconstructed',''],['observed','']]){
       const ps=(c[key]||[]).filter(p=>Array.isArray(p)&&Number.isFinite(p[0])&&Number.isFinite(p[1])).map(p=>[p[0]/86400,p[1]]);
       // Split actual observations on gaps rather than interpolate across missing samples.
       if(key==='observed'){let chunk=[];for(const p of ps){if(chunk.length&&p[0]-chunk.at(-1)[0]>.501){segments.push({ps:chunk,dash,phase:key});chunk=[];}chunk.push(p);}if(chunk.length)segments.push({ps:chunk,dash,phase:key});}
       else if(ps.length)segments.push({ps,dash,phase:key});
     }
     if(Number.isFinite(c.rate))segments.push({ps:[[anchor,c.points],[end,c.points+c.rate*(end-anchor)]],dash:'5 4',phase:'forecast'});
     else segments.push({ps:[[anchor,c.points]],dash:'',phase:'observed'});
     const visible=segments.map(s=>firstVisible(s.ps)).filter(Boolean).sort((a,b)=>a[0]-b[0])[0];
     if(!visible)continue;
     const objective=c.slug===next.slug,color=objective?'var(--green)':rgb[(c.rank-1)%rgb.length];
     lines.push({club:c,segments,visible,objective,color});
   }
   const ownSegments=[{ps:history.map(p=>[p.day,p.value]),dash:'',color:'var(--gold)',phase:'actual'},{ps:[[anchor,own.points],[end,own.points+own.rate*(end-anchor)]],dash:'5 4',color:'var(--blue)',phase:'forecast'}];
   const ownVisible=firstVisible(ownSegments[0].ps)||firstVisible(ownSegments[1].ps);
   if(ownVisible)lines.push({club:own,segments:ownSegments,visible:ownVisible,objective:false,own:true,color:'var(--gold)'});
   // The original logo is unchanged. Data lines remain clipped to the square plot.
   const logo=logoUrl?'<image href="'+xml(logoUrl)+'" x="0" y="0" width="256" height="256" opacity="1" preserveAspectRatio="xMidYMid meet"/>':'';
   const tickStep=Math.max(1,Math.ceil((max-min)/4)),firstTick=Math.ceil(min/tickStep)*tickStep;
   let ticks='';for(let v=firstTick;v<=max;v+=tickStep)ticks+='<path d="M'+x1+' '+y(v).toFixed(1)+'H'+x2+'" stroke="var(--border)" stroke-width=".65"/><text x="2" y="'+(y(v)+3).toFixed(1)+'" fill="var(--muted)" font-size="8.5" paint-order="stroke" stroke="var(--card)" stroke-width="1.5">'+xml(Math.round(v).toLocaleString('en-GB'))+'</text>';
   const ref=lower>0?'<path d="M'+x1+' '+y(lower).toFixed(1)+'H'+x2+'" stroke="var(--gold)" stroke-width="1.25"/><text x="'+(x2-1)+'" y="'+(y(lower)-4).toFixed(1)+'" text-anchor="end" fill="var(--gold)" font-size="9">'+xml(String(settings.lowerReferenceLabel||'').slice(0,14))+'</text>':'';
   const draw=(l,s)=>{if(s.ps.length===1){const p=s.ps[0];return '<circle cx="'+x(p[0]).toFixed(2)+'" cy="'+y(p[1]).toFixed(2)+'" r="2" fill="'+l.color+'" data-lppm-club="'+xml(l.club.slug)+'"/>';}
     const color=s.color||l.color,w=l.own?2.6:l.objective?2:1.15,d=path(s.ps),dash=s.dash?' stroke-dasharray="'+s.dash+'"':'';
     return '<path d="'+d+'" stroke="var(--card)" stroke-width="'+(w+1.6)+'"'+dash+' opacity=".65" fill="none" pointer-events="none"/><path data-lppm-series="'+xml(l.club.slug)+'" data-lppm-phase="'+s.phase+'" d="'+d+'" stroke="'+color+'" stroke-width="'+w+'"'+dash+' fill="none" stroke-linecap="round" stroke-linejoin="round" pointer-events="none"/><path d="'+d+'" stroke="transparent" stroke-width="9" fill="none" tabindex="0" data-lppm-club="'+xml(l.club.slug)+'" aria-label="'+xml(l.club.name)+'"/>';
   };
   const ordered=lines.sort((a,b)=>Number(a.own||a.objective)-Number(b.own||b.objective));
   const trajectories=ordered.map(l=>'<g>'+l.segments.map(s=>draw(l,s)).join('')+'</g>').join('');
   const markers=[];const occupied=[];
   for(const l of [...lines].sort((a,b)=>Number(b.objective||b.own)-Number(a.objective||a.own)||y(a.visible[1])-y(b.visible[1]))){
     const [px,py]=coord(l.visible);let best=null;
     // Keep 16px avatars non-overlapping, preferring left of the first visible point.
     for(const dx of [-11,11,30,-30,49,-49,68,-68]){
       for(const dy of [0,-19,19,-38,38,-57,57,-76,76]){
         const cx=Math.max(x1+8,Math.min(x2-8,px+dx)),cy=Math.max(top+8,Math.min(bottom-8,py+dy));
         if(occupied.every(p=>Math.hypot(p[0]-cx,p[1]-cy)>=18)){const score=Math.hypot(px-cx,py-cy)+Math.abs(dx)*.1;if(!best||score<best.score)best={cx,cy,score};}
       }
     }
     if(!best)continue;
     const {cx,cy}=best;occupied.push([cx,cy]);const c=l.club,id='lppm-avatar-'+c.rank;
     const avatar=typeof c.avatar==='string'&&/^https:\/\/(?:images\.chesscomfiles\.com|(?:www\.)?chess\.com)\//i.test(c.avatar)?c.avatar:l.own?logoUrl:'';
     const initial=xml(c.name.trim().split(/\s+/).slice(0,2).map(s=>s[0]||'').join('').toUpperCase());
     const icon=avatar?'<clipPath id="'+id+'"><circle cx="'+cx+'" cy="'+cy+'" r="7.5"/></clipPath><image href="'+xml(avatar)+'" x="'+(cx-7.5)+'" y="'+(cy-7.5)+'" width="15" height="15" preserveAspectRatio="xMidYMid slice" clip-path="url(#'+id+')"/>' : '';
     markers.push('<path d="M'+px.toFixed(1)+' '+py.toFixed(1)+'L'+cx.toFixed(1)+' '+cy.toFixed(1)+'" stroke="'+l.color+'" stroke-width=".65" opacity=".8" pointer-events="none"/><a href="https://www.chess.com/club/'+xml(c.slug)+'" target="_blank" rel="noopener noreferrer" data-lppm-club="'+xml(c.slug)+'" aria-label="'+xml('Open '+c.name)+'"><circle cx="'+cx+'" cy="'+cy+'" r="8" fill="var(--card)" stroke="'+l.color+'" stroke-width="1.2"/><text x="'+cx+'" y="'+(cy+2.6)+'" text-anchor="middle" fill="'+l.color+'" font-size="7.5" font-weight="800">'+initial+'</text>'+icon+'<circle cx="'+cx+'" cy="'+cy+'" r="9" fill="transparent"/></a>');
   }
   const crossing='<circle cx="'+x(anchor+next.days).toFixed(2)+'" cy="'+y(next.points).toFixed(2)+'" r="3.6" fill="var(--green)" stroke="var(--card)" stroke-width="1.2" data-lppm-club="'+xml(next.slug)+'" tabindex="0"/>';
   const svg='<svg class="p2kw-progress-chart" viewBox="0 0 256 256" role="img" aria-label="Club Points and moving leaderboard objectives" xmlns="http://www.w3.org/2000/svg"><defs><clipPath id="p2kw-lppm-plot"><rect x="'+x1+'" y="'+top+'" width="'+(x2-x1)+'" height="'+(bottom-top)+'"/></clipPath></defs><rect x=".75" y=".75" width="254.5" height="254.5" fill="var(--card)"/>'+logo+(pointsAxis(settings,min,max,x1,x2,top,bottom)??ticks)+(monthlyAxis(settings,start,end,x,x1,x2,top,bottom)??'')+ref+todayMarker(settings,now,start,end,x,top,bottom)+'<g clip-path="url(#p2kw-lppm-plot)">'+trajectories+crossing+'</g>'+markers.join('')+(settings.showMonthlyAxis===true?'':endLabels(start,end,x1,x2))+'<rect x=".75" y=".75" width="254.5" height="254.5" fill="none" stroke="var(--border)" stroke-width="1.5" pointer-events="none"/></svg>';
   return {svg,model,visible:lines.map(l=>l.club.slug),forecast:dateOf(anchor+next.days)};
 }
 function bindLppm(host,result){
   const svg=host.querySelector('svg');if(!svg)return;
   host.classList.add('p2kw-lppm-host');
   const tip=document.createElement('div');tip.className='p2kw-lppm-tooltip';tip.hidden=true;tip.setAttribute('role','tooltip');host.append(tip);
   const clubs=new Map(result.model.clubs.map(c=>[c.slug,c]));
   const hide=()=>{tip.hidden=true;};
   function show(el,event){
     const c=clubs.get(el.dataset.lppmClub);if(!c)return;
     const cross=result.model.crossings?.[c.slug]||(c.slug===result.model.own.slug?result.model.next:null);
     const eta=cross?new Intl.DateTimeFormat('en-GB',{day:'numeric',month:'short',year:'numeric'}).format(new Date(cross.at*1000)):null;
     const labels=[c.name,'Current rank: #'+c.rank,eta?'Est. overtake: '+eta:'No estimated overtake'];
     tip.replaceChildren(...labels.map((v,i)=>{const d=document.createElement(i===0?'strong':'div');d.textContent=v;return d;}));
     tip.hidden=false;
     const r=svg.getBoundingClientRect(),h=host.getBoundingClientRect(),e=el.getBoundingClientRect(),w=tip.offsetWidth,ht=tip.offsetHeight;
     let px=Number.isFinite(event?.clientX)&&event.clientX!==0?event.clientX:(e.left+e.right)/2;
     let py=Number.isFinite(event?.clientY)&&event.clientY!==0?event.clientY:(e.top+e.bottom)/2;
     const left=Math.max(r.left+3,Math.min(r.right-w-3,px+7));
     const above=py-ht-7,top=Math.max(r.top+3,Math.min(r.bottom-ht-3,above>=r.top+3?above:py+7));
     tip.style.left=(left-h.left+host.scrollLeft)+'px';tip.style.top=(top-h.top+host.scrollTop)+'px';
   }
   svg.querySelectorAll('[data-lppm-club]').forEach(el=>{
     el.addEventListener('pointerenter',e=>show(el,e));el.addEventListener('pointermove',e=>{if(e.pointerType!=='touch')show(el,e);});el.addEventListener('pointerleave',hide);
     el.addEventListener('focus',e=>show(el,e));el.addEventListener('blur',hide);
     if(el.tagName.toLowerCase()!=='a')el.addEventListener('click',e=>{e.stopPropagation();show(el,e);});
     el.addEventListener('keydown',e=>{if(e.key==='Escape')hide();});
   });
   svg.addEventListener('click',e=>{if(!e.target.closest('[data-lppm-club]'))hide();});
   host.addEventListener('scroll',hide,{passive:true});
   document.addEventListener('pointerdown',e=>{if(!e.target.closest?.('[data-lppm-club]'))hide();});
 }
 root.P2K_PROGRESS_CHART={render,normalize,slopeOf,renderLppm,bindLppm};
})(window);
