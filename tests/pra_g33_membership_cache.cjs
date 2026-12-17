const fs=require('fs'),vm=require('vm'),assert=require('assert/strict');
const src=fs.readFileSync('assets/js/pages/find-match.js','utf8');
const start=src.indexOf('      async function loadPlayerMemberships('),end=src.indexOf('      function buildPlayerClubMembershipSet(',start);
assert(start>=0&&end>start);
let cache={fresh:true,clubs:[{'@id':'https://api.chess.com/pub/club/promote-to-king'}]},status=200,local=0,live=0,error=null;
const ctx=vm.createContext({encodeURIComponent,fetch:async()=>{local++;if(error)throw error;return {ok:status===200,json:async()=>cache}},loadJSON:async(url,signal,options)=>{live++;assert.equal(options.networkOnly,true);return {live:true}}});
vm.runInContext(src.slice(start,end),ctx);
(async()=>{
 const signal={aborted:false},url='https://api.chess.com/pub/player/alpha/clubs';
 assert.equal((await ctx.loadPlayerMemberships('alpha',url,signal)).fresh,true);assert.equal(local,1);assert.equal(live,0);
 cache={fresh:false,clubs:[]};assert.equal((await ctx.loadPlayerMemberships('alpha',url,signal)).live,true);assert.equal(live,1);
 cache={fresh:true};assert.equal((await ctx.loadPlayerMemberships('alpha',url,signal)).live,true);assert.equal(live,2);
 status=503;assert.equal((await ctx.loadPlayerMemberships('alpha',url,signal)).live,true);assert.equal(live,3);
 const oldLocal=local;assert.equal((await ctx.loadPlayerMemberships('alpha',url,signal,true)).live,true);assert.equal(local,oldLocal);assert.equal(live,4);
 error=Error('aborted');signal.aborted=true;await assert.rejects(ctx.loadPlayerMemberships('alpha',url,signal),/aborted/);assert.equal(live,4);
 console.log('PASS G3.3 Match Assistant and Find Match: fresh Green, stale/cold/unavailable fallback, explicit refresh, cancellation');
})().catch(e=>{console.error(e);process.exit(1)});
