const assert=require('node:assert/strict');
require('../assets/js/shared/ongoing-match-projection.js');
const M=globalThis.P2K_ONGOING_MATCH,fixture=require('./i2217_fairplay_fixture.json');
const elo=(a,b)=>1/(1+10**((b-a)/400)), clone=structuredClone;
const totals=d=>d.boards.reduce((a,b)=>[a[0]+b.score[0],a[1]+b.score[1],a[2]+b.remaining],[0,0,0]);
const candidates=(a,b,id='1')=>({boards:2,settings:{rules:'chess'},teams:{
 team1:{score:a,players:[{username:'a',board:'https://api.chess.com/pub/match/'+id+'/1',played_as_white:'win',played_as_black:'agreed'},{username:'c',board:'https://api.chess.com/pub/match/'+id+'/2'}]},
 team2:{score:b,players:[{username:'b',board:'https://api.chess.com/pub/match/'+id+'/1',played_as_black:'resigned',played_as_white:'agreed'},{username:'d',board:'https://api.chess.com/pub/match/'+id+'/2'}]}}});
function blocked(m,id='1'){
 const d=M.build(m,id);assert.ok(d.issues.length);assert.equal(d.fairPlay,null);assert.ok(!d.boards.some(b=>b.rawScore));assert.equal(M.project(d,'team1',elo).expected,undefined);return d;
}
(async()=>{
 const saved=JSON.stringify(fixture),d=M.build(fixture,2017912);
 assert.deepEqual(d.issues,[]);assert.equal(d.boards.length,141);assert.equal(d.finished,210);assert.equal(d.remaining,72);assert.equal(d.needed.size,94);
 assert.deepEqual(d.scores,[113.5,96.5]);assert.deepEqual(totals(d),[113.5,96.5,72]);assert.deepEqual(d.fairPlay,{delta:[-1,1],adjustedBoards:1});
 assert.deepEqual(d.boards[4].rawScore,[1,1]);assert.deepEqual(d.boards[4].score,[0,2]);assert.equal(d.boards[4].remaining,0);
 assert.deepEqual(d.boards[11].score,[0,2]);assert.equal(d.boards[11].rawScore,undefined);
 assert.ok(!d.needed.has('t1b5')&&!d.needed.has('t1b12'));assert.equal(JSON.stringify(fixture),saved);
 const now=Date.now(),reads=[];
 await M.hydrate(d,{now,fetchGreen:async()=>({}),api:{processPriority:async(names,worker)=>{for(const n of names)await worker(n)},jsonDetailed:async(url,opts)=>{if(opts.cacheMode==='cache-only')throw Error('cache miss');reads.push(url);return {data:{chess_daily:{last:{rating:1600}}},fetchedAt:now}}}});
 assert.equal(reads.length,94);assert.equal(d.ratings.size,94);
 const a=M.project(d,'team1',elo),b=M.project(d,'team2',elo);
 assert.deepEqual(a.expected,[149.5,132.5]);assert.deepEqual(b.expected,[132.5,149.5]);assert.deepEqual(b.fairPlay.delta,[1,-1]);assert.deepEqual(b.rows[4].rawScore,[1,1]);assert.deepEqual(b.rows[4].score,[2,0]);assert.deepEqual(b.interval,[...a.interval].reverse());
 assert.ok(a.probabilities.win>.9 && Math.abs(a.probabilities.win+a.probabilities.draw+a.probabilities.loss-1)<1e-10);
 assert.equal(JSON.stringify(fixture),saved);
 let m=clone(fixture);m.teams.team1.players.reverse();m.teams.team2.players.reverse();assert.deepEqual(M.build(m,2017912).boards,d.boards);
 m=clone(fixture);delete m.teams.team1.fair_play_removals;blocked(m,2017912); // status alone
 m=clone(fixture);m.teams.team1.score-=.5;m.teams.team2.score+=.5;blocked(m,2017912); // unexplained remainder
 m=clone(fixture);m.teams.team1.fair_play_removals.push('unknown');blocked(m,2017912);
 m=clone(fixture);m.teams.team1.fair_play_removals.push(m.teams.team1.fair_play_removals[0].toLowerCase());blocked(m,2017912);
 m=clone(fixture);m.teams.team1.players[0].board='https://api.chess.com/pub/match/2017912/999';blocked(m,2017912);
 // Explicit adjustment from win plus draw; reverse side closure; already-lost board and status-only intact.
 m=candidates(0,2);m.teams.team1.fair_play_removals=['A'];let x=M.build(m,'1');assert.deepEqual(x.issues,[]);assert.deepEqual(x.fairPlay.delta,[-1.5,1.5]);
 m=candidates(2,0);m.teams.team2.fair_play_removals=['B'];x=M.build(m,'1');assert.deepEqual(x.issues,[]);assert.deepEqual(x.fairPlay.delta,[.5,-.5]);
 m=candidates(1.5,.5);m.teams.team1.players[0].status='closed:fair_play_violations';x=M.build(m,'1');assert.deepEqual(x.issues,[]);assert.equal(x.fairPlay.adjustedBoards,0);
 m=candidates(1.5,.5);m.teams.team1.fair_play_removals=['A'];blocked(m); // adjustment not yet reflected in official score
 m=candidates(0,2);m.teams.team1.fair_play_removals=['A'];m.teams.team2.fair_play_removals=['B'];blocked(m);
 m=candidates(1.5,.5);m.teams.team1.fair_play_removals=['C'];blocked(m); // pending unfinished closed player
 m=candidates(1.5,.5);m.teams.team1.fair_play_removals='A';blocked(m);
 m=candidates(0,2);m.teams.team1.fair_play_removals=['A'];m.teams.team2.players[0].played_as_black='win';blocked(m);
 // Offset corrections can cancel in aggregate, but corrected board totals still apply.
 m=candidates(2,2);
 Object.assign(m.teams.team1.players[1],{played_as_white:'resigned',played_as_black:'agreed'});
 Object.assign(m.teams.team2.players[1],{played_as_black:'win',played_as_white:'agreed'});
 m.teams.team1.fair_play_removals=['A'];m.teams.team2.fair_play_removals=['D'];x=M.build(m,'1');assert.deepEqual(x.issues,[]);assert.deepEqual(x.fairPlay,{delta:[0,0],adjustedBoards:2});assert.deepEqual(totals(x),[2,2,0]);
 console.log('PASS I2: exact anonymized 2017912 replay; 141 boards, 210 completed, 72 remaining, 94 rating reads, mirrored corrected scores; invalid/ambiguous/pending evidence fails closed; offsets, draws and status-only cases.');
})().catch(err=>{console.error(err);process.exitCode=1});
