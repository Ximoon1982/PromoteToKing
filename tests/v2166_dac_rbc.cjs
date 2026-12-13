const fs=require('fs'),vm=require('vm'),assert=require('assert');
const get=p=>fs.readFileSync(p,'utf8');
global.window=global;vm.runInThisContext(get('assets/js/shared/recruitment-lineup-core.js'));
const core=global.P2K_RECRUITMENT_LINEUP_CORE;
for(const bounds of [{minimum:0,maximum:1400},{minimum:1250,maximum:1550},{minimum:1327,maximum:1351},{minimum:1400,maximum:1400},{minimum:2001,maximum:Infinity},{minimum:0,maximum:Infinity}]){
  const buckets=core.recruitmentBuckets(bounds);assert(buckets.length);
  for(const b of buckets){
    assert(b.rep>=bounds.minimum&&b.rep<=bounds.maximum);
    assert(b.lower===null?bounds.minimum===0:b.lower>=bounds.minimum);
    assert(b.upper===null?!Number.isFinite(bounds.maximum):b.upper<=bounds.maximum);
    assert(b.lower===null||b.upper===null||b.lower<=b.upper);
  }
  for(const p of core.portfolioCandidates(3,buckets)){
    const d=core.portfolioDisplay(p);
    assert(d.lower===null?bounds.minimum===0:d.lower>=bounds.minimum);
    assert(d.upper===null?!Number.isFinite(bounds.maximum):d.upper<=bounds.maximum);
  }
}
assert.deepStrictEqual(core.recruitmentBuckets({minimum:1400,maximum:1400}).map(b=>[b.lower,b.upper,b.rep]),[[1400,1400,1400],[1400,1400,1400]]);
const upcoming=get('assets/js/shared/upcoming-analysis-core.js');
// Execute the real browser-core functions without triggering acquisition.
function extract(src,name){const start=src.indexOf('  function '+name+'(');assert(start>=0,name);const next=src.indexOf('\n  function ',start+3);assert(next>start,name);return src.slice(start,next).trim();}
const ctx={};vm.createContext(ctx);
vm.runInContext(['recruitmentBuckets','portfolioDisplayBounds','roundedRecruitmentRatingBounds','recruitmentRatingPhrase'].map(n=>extract(upcoming,n)).join('\n'),ctx);
for(const bounds of [{minimum:0,maximum:1400},{minimum:1250,maximum:1550},{minimum:1327,maximum:1351},{minimum:1400,maximum:1400}]){
  const b=ctx.recruitmentBuckets(bounds);assert.deepStrictEqual(JSON.parse(JSON.stringify(b)),core.recruitmentBuckets(bounds));
  const result=ctx.portfolioDisplayBounds({buckets:b});
  assert(result.upper<=bounds.maximum&&(!bounds.minimum||result.lower>=bounds.minimum));
  const phrase=ctx.roundedRecruitmentRatingBounds({minimumRating:result.lower,maximumRating:result.upper});
  assert(phrase.upper<=bounds.maximum&&(!bounds.minimum||phrase.lower>=bounds.minimum));
}
assert.equal(ctx.recruitmentRatingPhrase({minimumRating:1400,maximumRating:1400}),'rated 1400');
const finder=get('assets/js/pages/find-match.js'),assistant=get('assets/js/dashboard/match-assistant.js');
assert.equal((finder.match(/const opponentExcluded = userBelongsToTeamClub/g)||[]).length,2);
assert(!finder.includes('return { opponentExcluded: true }'));
assert(finder.includes('.filter(entry => !entry.opponentExcluded)'));
assert(finder.includes('version: 2')&&finder.includes('snapshot.version !== 2'));
assert(finder.includes('dashboardAdminQueue(processedCache?.entries || matches)'));
assert(finder.includes('dashboardTeamIndicators(processedCache?.entries || matches)'));
assert(assistant.includes('{ adminError: false }'));
for(const path of ['assets/js/pages/analyze-match.js','TeamFrance/MatchAnalyzer/assets/analyze-match.js','TGP/MatchAnalyzer/assets/analyze-match.js']){
  const s=get(path);assert(s.includes('for (const candidateRating of candidateRatings)'));
  assert(s.includes('Math.min(bounds.maximum, solution.candidateRating + 99)'));
  assert(s.includes(': String(solution.candidateRating);'));
}
console.log('PASS DAC initial/retry coverage and cache guards; RBC bounded portfolio, exact endpoints, no rounding, all three Open Analyzer variants');
