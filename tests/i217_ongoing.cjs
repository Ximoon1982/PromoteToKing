const assert=require('node:assert/strict'),fs=require('fs');
require('../assets/js/shared/ongoing-match-projection.js');
const M=globalThis.P2K_ONGOING_MATCH,elo=(a,b)=>1/(1+10**((b-a)/400)),fixture=require('./i217_ongoing_fixture.json');
const clone=x=>JSON.parse(JSON.stringify(x));
(async()=>{
 const data=M.build(fixture,'5000908');assert.deepEqual(data.issues,[]);assert.equal(data.finished,41);assert.equal(data.remaining,27);assert.equal(data.needed.size,30);assert.equal(data.boards.length,34);
 const now=Date.now(),needs=[...data.needed],live=[],cache=[],green=[],progress=[];
 const api={processPriority:async(items,worker,opts)=>{for(const n of items)try{await worker(n)}catch(_){}},jsonDetailed:async(url,opts)=>{
   const name=url.split('/').at(-2);
   if(opts.cacheMode==='cache-only'){cache.push(name);if(name===needs[1])return {fetchedAt:now,data:{chess_daily:{last:{rating:1600}}}};throw Error('cache miss');}
   live.push(name);assert.equal(opts.trafficClass,'foreground');if(name===needs[3])throw Error('429');
   return {fetchedAt:now,data:{chess_daily:{last:{rating:1700}}}};
 }};
 await M.hydrate(data,{now,api,fetchGreen:async(names,variant)=>{green.push(...names);assert.equal(variant,'chess');return {[needs[0]]:{rating:1800,rating_at:now/1000},[needs[2]]:{rating:1900,rating_at:now/1000-7200}}},progress:(n,t)=>progress.push([n,t])});
 assert.equal(green.length,30);assert.equal(cache.length,29);assert.equal(live.length,28);assert.equal(data.ratings.size,29);assert.deepEqual(progress.at(-1),[30,30]);
 let a=M.project(data,'team1',elo),b=M.project(data,'team2',elo);
 assert.deepEqual(a.scores,[5,36]);assert.deepEqual(b.scores,[36,5]);assert.deepEqual(a.probabilities,{win:0,loss:1,draw:0});assert.deepEqual(b.probabilities,{win:1,loss:0,draw:0});assert.deepEqual(b.mode,[...a.mode].reverse());assert.deepEqual(b.expected,[...a.expected].reverse());assert.deepEqual(b.interval,[...a.interval].reverse());assert.ok(a.neutral>0);assert.ok(Math.abs(a.expected[0]+a.expected[1]-68)<1e-10);
 const match={boards:1,settings:{rules:'chess960'},teams:{team1:{score:0,players:[{username:'a',board:'https://api.chess.com/pub/match/1/1'}]},team2:{score:0,players:[{username:'b',board:'https://api.chess.com/pub/match/1/1'}]}}};
 const d=M.build(match,'1');assert.equal(d.variant,'chess960');
 assert.equal(M.statRating({chess_daily:{last:{rating:2000}},chess960_daily:{last:{rating:1000}}},'chess960'),1000);
 assert.equal(M.statRating({chess960_daily:{last:{rating:0}}},'chess960'),null);
 assert.equal(M.statRating({chess960_daily:{last:{rating:null}}},'chess960'),null);
 a=M.project(d,'team1',elo);assert.equal(a.neutral,2);assert.equal(a.probabilities.win,.3125);assert.equal(a.probabilities.draw,.375);assert.equal(a.mode[0],1);
 d.ratings.set('a',{rating:1800,source:'API'});d.ratings.set('b',{rating:1400,source:'API'});a=M.project(d,'team1',elo);assert.ok(a.probabilities.win>.9);
 match.teams.team1.players[0].played_as_white='win';match.teams.team2.players[0].played_as_black='resigned';match.teams.team1.score=1;
 const partial=M.build(match,'1');assert.deepEqual(partial.issues,[]);assert.equal(partial.remaining,1);a=M.project(partial,'team1',elo);assert.equal(a.probabilities.loss,0);assert.equal(a.probabilities.draw,.25);assert.equal(a.probabilities.win,.75);
 const conflict=clone(match);conflict.teams.team2.players[0].played_as_black='win';const c=M.build(conflict,'1');assert.ok(c.issues.length);assert.equal(M.project(c,'team1',elo).probabilities,null);
 const invalid=clone(fixture);invalid.teams.team1.players[0].board='https://api.chess.com/pub/match/2/1';const x=M.build(invalid,'5000908');assert.ok(x.issues.length);a=M.project(x,'team2',elo);assert.equal(a.mode,undefined);assert.equal(a.probabilities.win,1);
 const reversed=clone(fixture);reversed.teams.team1.players.reverse();reversed.teams.team2.players.reverse();assert.deepEqual(M.build(reversed,'5000908').boards,data.boards);
 console.log('PASS I: anonymized actual match 34 boards/41 completed/27 remaining/30 players, clinch, mirror symmetry, cache/Green/live acquisition, missing ratings, Chess960, partial games, contradictory/missing boards, array order independence.');
})().catch(err=>{console.error(err);process.exitCode=1});
