(() => {
  "use strict";
  const model=globalThis.P2K_MATCH_LINEUP_MODEL;
  const DEFAULT_THRESHOLDS=Object.freeze({win:.8,loss:.8,draw:.8});
  const validRate=v=>typeof v==="number"&&Number.isFinite(v)&&v>=0&&v<=1;
  const isRated=p=>p?.rating!==null&&p?.rating!==undefined&&p?.rating!==""&&Number.isFinite(Number(p.rating));
  const unknownRatings=team=>Array.isArray(team?.players)?team.players.filter(p=>!isRated(p)).length:null;
  function forecast(boards,win,draw,loss,thresholds=DEFAULT_THRESHOLDS){
    if(!Number.isInteger(boards)||boards<0||![win,draw,loss].every(validRate)||Math.abs(win+draw+loss-1)>1e-6) return null;
    const expected=boards*(5*win+2*draw),maximum=5*boards;
    const t={...DEFAULT_THRESHOLDS,...thresholds};
    for(const k of ["win","draw","loss"])if(!validRate(t[k])||t[k]<=.5)throw Error("Invalid confidence threshold");
    const projected=win>=t.win-1e-12?maximum:loss>=t.loss-1e-12?0:draw>=t.draw-1e-12?2*boards:expected;
    return {boards,win,draw,loss,expected,maximum,projected,variance:Math.max(0,win*maximum**2+draw*(2*boards)**2-expected**2)};
  }
  function analyze(detail,ownTeam,opponentTeam,thresholds=DEFAULT_THRESHOLDS){
    if(!detail||!detail.settings||typeof detail.settings!=="object")return {members:null,opponents:null,forecast:null,reason:"Match settings unavailable"};
    const bounds=model.ratingBounds(detail),max=model.maximumTeamPlayers(detail),min=model.minimumTeamPlayers(detail);
    const ownUnknown=unknownRatings(ownTeam),opponentUnknown=unknownRatings(opponentTeam);
    const members=ownUnknown===null?null:model.ratedPlayers(ownTeam,bounds).length;
    const opponents=opponentUnknown===null?null:model.ratedPlayers(opponentTeam,bounds).length;
    if(members===null||opponents===null)return {members,opponents,forecast:null,reason:"Incomplete roster data"};
    const paired=model.pairedLineup(ownTeam,opponentTeam,bounds,max);
    const b=paired.boardCount;
    // Unrated registrations do not enter the modeled lineup if known eligible
    // players already cover every potentially pairable board. Do not assume a
    // rating, count an unrated player as eligible, or manufacture a result.
    const potentiallyPaired=Math.min(max,members+ownUnknown,opponents+opponentUnknown);
    const unknown=ownUnknown+opponentUnknown;
    const extra={ownUnknown,opponentUnknown,knownMembers:members,knownOpponents:opponents};
    const counts={members:ownUnknown?null:members,opponents:opponentUnknown?null:opponents};
    if(unknown&&(b<potentiallyPaired||(members<min&&members+ownUnknown>=min))){
      return {...counts,...extra,forecast:null,reason:"Missing ratings needed for projected lineup or minimum registration"};
    }
    // The existing detailed analyzer applies a P2K minimum-player forfeit.
    const shortfall=min>0&&members<min;
    const p=paired.probabilities;
    const total=p.p2kWin+p.draw+p.opponentWin;
    const probability=v=>Math.min(1,Math.max(0,v/total));
    const f=shortfall?forecast(b,0,0,1,thresholds):b===0?forecast(0,0,0,1,thresholds):forecast(b,probability(p.p2kWin),probability(p.draw),probability(p.opponentWin),thresholds);
    return {...counts,...extra,forecast:f,reason:shortfall?"Below P2K minimum registration requirement":b===0?"No pairable boards":unknown?"Current rated lineups; unmatched unrated registrations excluded":"Current rating-eligible lineups"};
  }
  function quantile(distribution,q){
    let sum=0,last=0;
    for(const [points,p] of [...distribution].sort((a,b)=>a[0]-b[0])){
      last=points;sum+=p;if(sum>=q-1e-12)return points;
    }
    return last;
  }
  function aggregate(records){
    let projected=0,expected=0,maximum=0,variance=0,known=0,members=0,knownMembers=0;
    let dist=new Map([[0,1]]);
    for(const record of records){
      const a=record?.registrationForecast;
      if(Number.isInteger(a?.members)&&a.members>=0){members+=a.members;knownMembers++;}
      const f=a?.forecast;if(!f)continue;
      known++;projected+=f.projected;expected+=f.expected;maximum+=f.maximum;variance+=f.variance;
      const next=new Map();
      for(const [points,p] of dist)for(const [v,prob] of [[0,f.loss],[2*f.boards,f.draw],[5*f.boards,f.win]]){
        if(prob<=0)continue;const k=points+v;next.set(k,(next.get(k)||0)+p*prob);
      }
      dist=next;
    }
    return {projected,expected,maximum,sd:Math.sqrt(variance),low:quantile(dist,.1),high:quantile(dist,.9),known,total:records.length,unknown:records.length-known,members,knownMembers,unknownMembers:records.length-knownMembers};
  }
  globalThis.P2K_REGISTRATION_FORECAST=Object.freeze({DEFAULT_THRESHOLDS,forecast,analyze,aggregate,quantile});
})();
