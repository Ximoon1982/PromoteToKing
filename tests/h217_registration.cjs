"use strict";
const assert=require("node:assert/strict"),fs=require("node:fs"),vm=require("node:vm");
global.window=global;
for (const path of ["match-lineup-model","registration-forecast","recruitment-lineup-core"])
  vm.runInThisContext(fs.readFileSync("assets/js/shared/"+path+".js","utf8"));
const M=P2K_MATCH_LINEUP_MODEL,F=P2K_REGISTRATION_FORECAST,R=P2K_RECRUITMENT_LINEUP_CORE;
const team=ratings=>({players:ratings.map((rating,i)=>({username:"p"+i,rating}))});
const close=(a,b)=>assert.ok(Math.abs(a-b)<1e-8,a+" != "+b);
// Anonymized rating-only reproduction of 5016162, no Chess.com requests.
const [own,opponent]=[[1210,1290,1385,768,1210,1510,1556,1205,1134,1430,690,1159,1333,1457,1299,1197,1141,1556,1315,1206,1146,1293,1378,1135,1128,1403,1201,1226,1270,1211,1505,1484,878,1186,1251,1324,null,1493,1382,1351,1307,912,1234,1317,1301,1544,1310],[934,1556,1120,769,1339,1336,1480,1264,1572,1152,728,967,1005,955,1398,1276,1337,1470,1465,952,666,1202,1345,731,1082,1281,1187,845,1241,769,1137,1375,1120,1040,1128,963,1063,697,890,836,1327,1225,1132,1505,1280,1165,655,1080,1042,585,1380,893,1318,1392,995]];
const d={settings:{min_team_players:1,max_rating:1600}};
const a=F.analyze(d,team(own),team(opponent));
assert.equal(own.length,47);assert.equal(a.members,46);assert.equal(a.opponents,55);
assert.equal(a.ownUnknown,1);assert.equal(a.forecast.boards,46);
close(a.forecast.win,0.9928565906393577);close(a.forecast.expected,228.58614874510207);
assert.equal(a.forecast.projected,230);
const actual=F.analyze(d,team(own.map(v=>v===null?1607:v)),team(opponent));
assert.deepEqual(a.forecast,actual.forecast);
assert.equal(F.aggregate([{registrationForecast:a}]).unknown,0);
const missing=[undefined,null,"", " ",0,"0",false,true,NaN,Infinity,-100,{},[]];
const open={settings:{min_team_players:2}};
for(const [x,y] of [[missing,[]],[[],missing],[missing,missing]]) {
  const ours=team([1500,1400,...x]),other=team([1600,1300,...y]);
  const b=F.analyze(open,ours,other),base=F.analyze(open,team([1500,1400]),team([1600,1300]));
  assert.deepEqual(b.forecast,base.forecast);assert.equal(b.members,2);assert.equal(b.opponents,2);
  assert.deepEqual(R.teamRatings(ours,M.ratingBounds(open)),[1500,1400]);
}
assert.equal(F.analyze(open,team([1500,...missing]),team([1400,1300])).forecast.loss,1);
assert.equal(F.analyze(open,team(missing),team([1400])).forecast.boards,0);
assert.equal(F.analyze(open,team([1400]),{}).forecast,null);
assert.equal(F.analyze(open,{},team([1400])).forecast,null);
assert.equal(F.analyze(open,team(["1500",1400]),team([1400,1300])).members,2);
assert.equal(F.analyze({settings:{max_team_players:1,min_team_players:1}},team([1500,1400,null]),team([1400,1300,null])).forecast.boards,1);
console.log("PASS H: exact 5016162 lineup/forecast; missing, invalid, surplus, both sides, minimum, zero, capped and incomplete rosters; recruitment model parity");
