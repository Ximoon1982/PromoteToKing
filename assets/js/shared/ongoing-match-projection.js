/* Actual paired boards, fixed completed results and rating-based remaining games. */
(function(root) {
  "use strict";
  const validRating = n => (typeof n==="number" || (typeof n==="string"&&n.trim()!=="")) && Number.isFinite(Number(n)) && Number(n)>0 && Number(n)<=10000 ? Number(n) : null;
  const username = p => String(p?.username || "").toLowerCase();
  const validName = n => /^[a-z0-9_-]{1,80}$/.test(n);
  const win = new Set(["win"]);
  const draw = new Set(["agreed","repetition","stalemate","insufficient","50move","timevsinsufficient"]);
  const loss = new Set(["checkmated","timeout","resigned","lose","abandoned","kingofthehill","threecheck","bughousepartnerlose"]);
  function result(value) {
    const s = String(value ?? "").toLowerCase();
    return win.has(s)?1:draw.has(s)?.5:loss.has(s)?0:!s?null:undefined;
  }
  function game(a,b) {
    const x=result(a),y=result(b);
    if(x===undefined || y===undefined || (x!==null && y!==null && x+y!==1)) return undefined;
    return x!==null?x:y!==null?1-y:null;
  }
  // Only an explicit match-level removal establishes a score adjustment.
  // Account status alone is not evidence that this match has been adjusted.
  function reconcileFairPlay(match,keys,boards,official,counted,issues) {
    const removed=keys.map((key,i)=>{
      const team=match.teams[key],names=new Set();
      if(!Object.hasOwn(team,"fair_play_removals"))return names;
      const list=team.fair_play_removals;
      if(!Array.isArray(list)){issues.push("Invalid Fair Play removal list");return names;}
      for(const entry of list){
        const name=typeof entry==="string"?entry.toLowerCase():"";
        if(!validName(name)||names.has(name)||!boards.some(b=>b.names[i]===name)){
          issues.push("Unmatched, invalid or duplicate Fair Play removal");continue;
        }
        names.add(name);
      }
      return names;
    });
    if(issues.length)return null;
    const corrections=[];
    for(const b of boards){
      const sides=b.names.map((name,i)=>removed[i].has(name));
      if(!sides.some(Boolean))continue;
      // Do not guess double-removal scoring or award points for unfinished games.
      if(sides.every(Boolean)||b.remaining){
        issues.push("Board "+b.number+": Fair Play removal cannot be reconciled safely");continue;
      }
      const score=sides[0]?[0,2]:[2,0];
      if(score.some((v,i)=>v!==b.score[i]))corrections.push({board:b,score});
    }
    if(issues.length)return null;
    const delta=[0,0];
    for(const {board,score} of corrections)score.forEach((v,i)=>delta[i]+=v-board.score[i]);
    if(counted.some((v,i)=>v+delta[i]!==official[i]))return null;
    // Atomic: keep raw board evidence unless every correction is validated.
    for(const {board,score} of corrections){
      board.rawScore=board.score;
      board.score=score;
    }
    return {delta,adjustedBoards:corrections.length};
  }
  function build(match, id) {
    const keys=Object.keys(match?.teams || {}), total=Number(match?.boards)*2;
    const scores=keys.map(k=>match.teams[k].score).map(s=>s===null||s===undefined||s===""?NaN:Number(s));
    const validScores=keys.length===2 && Number.isSafeInteger(total) && total>0 && total<=20000 && scores.every(s=>Number.isFinite(s)&&s>=0&&Number.isInteger(2*s)) && Number.isInteger(total-scores[0]-scores[1]) && scores[0]+scores[1]<=total;
    const boards=[], issues=[], needed=new Set(), ratings=new Map(), starts=new Map();
    const maps=keys.map(k=>{
      const map=new Map(), names=new Set();
      for(const p of match.teams[k].players || []) {
        const m=String(p.board||"").match(/^https:\/\/api\.chess\.com\/pub\/match\/(\d+)\/(\d+)\/?$/i);
        const n=m && m[1]===String(id)?Number(m[2]):0;
        const name=username(p);
        if(!n || n>total/2 || map.has(n) || !validName(name) || names.has(name)){
          issues.push("Missing, invalid or duplicate board/player identity"); continue;
        }
        names.add(name); map.set(n,p);
      }
      return map;
    });
    let counted=[0,0], finished=0;
    if(validScores) for(let n=1;n<=total/2;n++){
      const a=maps[0].get(n), b=maps[1].get(n);
      if(!a || !b || username(a)===username(b)){issues.push("Board "+n+": missing/invalid pairing");continue;}
      const games=[game(a.played_as_white,b.played_as_black),game(a.played_as_black,b.played_as_white)];
      if(games.includes(undefined)){issues.push("Board "+n+": unrecognized or contradictory result");continue;}
      const observed=games.filter(g=>g!==null), remaining=2-observed.length;
      const score=observed.reduce((sum,g)=>sum+g,0);
      counted[0]+=score;counted[1]+=observed.length-score;finished+=observed.length;
      const names=[username(a),username(b)];
      boards.push({number:n,names,labels:[a.username,b.username],score:[score,observed.length-score],remaining});
      if(remaining) [a,b].forEach((p,i)=>{
        needed.add(names[i]);
        const rating=[p.rating,p.start_rating,p.rating_at_start,p.initial_rating].map(validRating).find(x=>x!==null);
        if(rating!==undefined) starts.set(names[i],rating);
      });
    }
    const remaining=validScores?total-scores[0]-scores[1]:null;
    // Pairing/termination integrity and completion counts must reconcile first.
    const fairPlay=validScores&&remaining===total-finished&&!issues.length
      ?reconcileFairPlay(match,keys,boards,scores,counted,issues):null;
    if(!fairPlay) issues.push("Official score and individual game results do not reconcile");
    return {match,keys,total,scores:validScores?scores:null,remaining,finished,boards,issues,needed,ratings,starts,fairPlay,variant:String(match?.settings?.rules||"chess").toLowerCase()==="chess960"?"chess960":"chess"};
  }
  const statURL = name => "https://api.chess.com/pub/player/"+encodeURIComponent(name)+"/stats";
  function statRating(payload,variant) {
    return validRating(payload?.[variant==="chess960"?"chess960_daily":"chess_daily"]?.last?.rating);
  }
  // Deferred requests have not failed: the shared controller has reserved a
  // not-before time. Bound local waiting, never bypass the controller.
  const pause = ms => new Promise(resolve=>setTimeout(resolve,ms));
  function deferUntil(error,now) {
    const deadline=Number(error?.notBeforeMs);
    if(Number.isFinite(deadline)&&deadline>0)return Math.max(now+1,deadline);
    return now+Math.max(1000,Number(error?.retryAfterMs)||0);
  }
  async function retryDeferred(request,{clock=Date.now,sleep=pause,waitBudgetMs=20000,maxPasses=3,onWait=()=>{}}={}) {
    const end=clock()+waitBudgetMs;
    for(let i=0;;i++) {
      try { return await request(); }
      catch(error) {
        if(!error?.deferred||i+1>=maxPasses)throw error;
        const until=deferUntil(error,clock());
        if(until>end)throw error;
        onWait(until);
        await sleep(Math.max(0,until-clock()));
      }
    }
  }
  function acquisition(data) {
    const counts={current:0,pending:0,failed:0,unavailable:0};
    for(const n of data.needed)counts[data.ratingAcquisition?.get(n)?.state||"pending"]++;
    return counts;
  }
  async function hydrate(data,{api,fetchGreen,progress=()=>{},now=Date.now(),clock=Date.now,sleep=pause,waitBudgetMs=20000,maxPasses=3}){
    if(data.issues.length || !data.remaining) return data;
    const names=[...data.needed], states=data.ratingAcquisition??=new Map();
    const fresh=stamp=>Number.isFinite(stamp)&&stamp>0&&stamp<=Math.max(now,clock())+120000&&stamp>=Math.max(now,clock())-3600000;
    const report=()=>{const c=acquisition(data);progress(names.length-c.pending,names.length,c);};
    const setState=(n,state,until=0)=>states.set(n,{state,until});
    const newNames=[];
    for(const name of names){
      const old=data.ratings.get(name);
      if(old?.source!=="Match start"&&fresh(old?.stamp)){setState(name,"current");continue;}
      if(old?.source!=="Match start")data.ratings.delete(name);
      const prev=states.get(name);
      if(!prev||prev.state==="current"){setState(name,"pending");newNames.push(name);}
      else if(prev.state==="failed")setState(name,"pending");
    }
    // Green only for new/stale current observations, not for successful or
    // already deferred names. Never starts new acquisition.
    for(let i=0;i<newNames.length;i+=40){
      try{
        const group=newNames.slice(i,i+40),rows=await fetchGreen(group,data.variant);
        for(const name of group){
          const r=rows?.[name],stamp=Number(r?.rating_at)*1000,rating=validRating(r?.rating);
          if(rating!==null&&fresh(stamp)){data.ratings.set(name,{rating,stamp,source:"Green"});setState(name,"current");}
        }
      }catch(_){}
    }
    const end=clock()+waitBudgetMs;
    const handleError=(name,error)=>{
      if(error?.deferred)setState(name,"pending",deferUntil(error,clock()));
      else setState(name,"failed");
      report();
    };
    report();
    for(let pass=0;pass<maxPasses;pass++){
      let pending=names.filter(n=>states.get(n)?.state==="pending");
      if(!pending.length)break;
      // Group eligible deferred entries at the latest deadline inside the
      // local budget. Otherwise staggered deadlines exhaust passes on just
      // one or two names, leaving the rest pending unnecessarily.
      const eligible=pending.filter(n=>states.get(n).until<=Math.max(end,clock()));
      if(!eligible.length)break;
      const next=Math.max(...eligible.map(n=>states.get(n).until));
      if(next>clock())await sleep(Math.max(0,next-clock()));
      pending=eligible.filter(n=>states.get(n).until<=clock());
      if(!pending.length)break;
      try{
        const result=await api.processPriority(pending,async name=>{
          try{
            let r;
            try{
              r=await api.jsonDetailed(statURL(name),{cacheMode:"cache-only",attempts:1});
              if(!fresh(Number(r.fetchedAt))||r.cacheState==="STALE_IF_ERROR")r=null;
            }catch(_){}
            let source="Browser cache";
            if(!r){
              r=await api.jsonDetailed(statURL(name),{cacheMode:"network-only",attempts:1,trafficClass:"foreground",priority:50,deferMode:"return"});
              source="API";
            }
            const stamp=Number(r?.fetchedAt),rating=statRating(r?.data,data.variant);
            if(rating!==null&&fresh(stamp)&&r?.cacheState!=="STALE_IF_ERROR"){
              data.ratings.set(name,{rating,stamp,source});setState(name,"current");
            }else setState(name,"unavailable");
            report();
            return rating;
          }catch(error){handleError(name,error);throw error;}
        },{getKey:statURL,getPriority:()=>50,onProgress:p=>{
          if(p.item!=null&&p.state==="deferred")handleError(p.item,p.error);
        }});
        // Unstarted/cancelled batch entries stay pending; do not mark as checked.
        for(const entry of result?.pending||[]){
          if(states.get(entry.item)?.state==="pending"&&!states.get(entry.item).until)
            setState(entry.item,"pending",clock()+1000);
        }
        for(const entry of result?.failures||[]){
          if(states.get(entry.item)?.state==="pending")handleError(entry.item,entry.error);
        }
        if(result?.cancelled)break;
      }catch(error){
        for(const name of pending)if(states.get(name)?.state==="pending")handleError(name,error);
        break;
      }
      if(clock()>=end)break;
    }
    for(const n of names)if(!data.ratings.has(n)&&data.starts.has(n))data.ratings.set(n,{rating:data.starts.get(n),stamp:null,source:"Match start"});
    report();
    return data;
  }
  function project(data,key,elo) {
    const reverse=key===data.keys[1], orient=a=>reverse?[a[1],a[0]]:a;
    const scores=data.scores?orient(data.scores):null,total=data.total,r=data.remaining;
    const rows=data.boards.map(b=>{
      const ratings=b.names.map(n=>b.remaining?data.ratings.get(n)||null:null);
      const e=ratings.every(Boolean)?elo(ratings[0].rating,ratings[1].rating):.5;
      return {...b,names:orient(b.names),labels:orient(b.labels),score:orient(b.score),...(b.rawScore?{rawScore:orient(b.rawScore)}:{}),ratings:orient(ratings),expected:b.remaining*(reverse?1-e:e),canonicalExpected:e};
    });
    const guaranteed=!scores?null:scores[0]>total/2?"win":scores[1]>total/2?"loss":r===0?"draw":null;
    const fairPlay=data.fairPlay?{...data.fairPlay,delta:orient(data.fairPlay.delta)}:null;
    const base={scores,total,remaining:r,rows,guaranteed,fairPlay,issues:data.issues,needed:data.needed.size,neutral:rows.reduce((s,b)=>s+(b.ratings.every(Boolean)?0:b.remaining),0),ratingSources:[...data.ratings.values()],acquisition:acquisition(data)};
    if(!scores || data.issues.length) return {...base,probabilities:guaranteed?{win:+(guaranteed==="win"),loss:+(guaranteed==="loss"),draw:+(guaranteed==="draw")}:null};
    const d=new Float64Array(2*r+1); d[0]=1;
    let length=0,expected=0;
    for(const b of rows)for(let g=0;g<b.remaining;g++){
      const p=b.canonicalExpected;expected+=p;
      for(let t=0;t<2;t++){length++;for(let j=length;j>=0;j--)d[j]=(j?d[j-1]*p:0)+d[j]*(1-p);}
    }
    let win=0,loss=0,draw=0,mode=0,lo=null,hi=null,cdf=0;
    const a=data.scores[0];
    for(let i=0;i<d.length;i++){
      const s=a+i/2; if(s>total/2)win+=d[i];else if(s<total/2)loss+=d[i];else draw+=d[i];
      if(d[i]>d[mode]+1e-14||(Math.abs(d[i]-d[mode])<=1e-14&&Math.abs(i/2-expected)<Math.abs(mode/2-expected)))mode=i;
      cdf+=d[i];if(lo===null&&cdf>=.1)lo=s;if(hi===null&&cdf>=.9)hi=s;
    }
    const pair=v=>orient([v,total-v]), low=lo??a,high=hi??a+r;
    return {...base,mode:pair(a+mode/2),expected:pair(a+expected),interval:orient([[low,high],[total-high,total-low]]),probabilities:guaranteed?{win:+(guaranteed==="win"),loss:+(guaranteed==="loss"),draw:+(guaranteed==="draw")}:{win:reverse?loss:win,draw,loss:reverse?win:loss}};
  }
  const module={build,hydrate,project,statRating,retryDeferred};
  root.P2K_ONGOING_MATCH=module;
})(globalThis);
