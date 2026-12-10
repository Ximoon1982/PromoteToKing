(()=>{
"use strict";
const $=id=>document.getElementById(id),q=new URLSearchParams(location.search),member=q.get("member")||"ximoon",year=q.get("y")||"2026",preview=q.get("preview")==="1";
const esc=s=>String(s??"").replace(/[&<>"']/g,c=>({"&":"&amp;","<":"&lt;",">":"&gt;",'"':"&quot;","'":"&#39;"}[c]));
const n=v=>v===null||v===undefined?"Unavailable":Number(v).toLocaleString("en-GB",{maximumFractionDigits:2});
const metric=(label,v)=>'<div class="pyr-metric"><strong>'+esc(v)+'</strong><span>'+esc(label)+'</span></div>';
const grid=values=>'<div class="pyr-grid">'+values.map(x=>metric(...x)).join("")+'</div>';
const section=(label,content)=>'<section><h2>'+esc(label)+'</h2>'+content+'</section>';
const ranks=(a,b)=>'<div class="pyr-ranks">'+[[a,"1 January"],[b,"10 December"]].map(([r,d])=>'<div><small>'+d+'</small>'+(r.image&&/^\/assets\/images\/(?:ranks|live-ranks)\/[a-zA-Z0-9_]+\.png$/.test(r.image)?'<img src="'+esc(r.image)+'" alt="">':"")+'<h3>'+esc(r.name)+'</h3>'+n(r.points)+' career points</div>').join("")+'</div>';
const chart=(months,key)=>{const a=Object.entries(months),max=Math.max(1,...a.map(([_,v])=>v[key]));return '<div class="pyr-chart" role="img" aria-label="Monthly '+esc(key.replace("_"," "))+'">'+a.map(([m,v])=>'<div class="pyr-month" title="'+esc(m+": "+n(v[key]))+'"><div class="pyr-bar" style="height:'+Math.round(100*v[key]/max)+'px"></div>'+esc(m.slice(5))+'</div>').join("")+'</div>'};
const month=m=>m?new Date(m+"-01T00:00:00Z").toLocaleString("en-GB",{month:"long",timeZone:"UTC"}):"—";
async function run(){
 const p=new URLSearchParams({action:preview?"preview":"view",y:year,member});
 // Candidate preview view is admin-authorized and computes directly without production writes.
 if(preview&&q.get("candidate")==="1")p.set("action","view");
 const r=await fetch("/server/team-points/public/personal-recap.php?"+p,{credentials:"same-origin",cache:"no-store"});
 const d=await r.json();if(!r.ok||!d.ok){if(r.status===401){$("pyrStatus").textContent="Sign in with Chess.com to view your recap. ";const a=document.createElement("a");a.href="/server/team-points/public/oauth.php?action=login&return="+encodeURIComponent(location.pathname+location.search);a.textContent="Sign in";$("pyrStatus").append(a);return;}throw Error(d.error?.message||"Recap unavailable");}
 const x=d.recap,a=x.daily,b=x.arena;
 $("pyrStatus").textContent=(d.preview?"Administrator preview · ":"")+"@"+x.member+" · Dataset generated "+x.generated_at.slice(0,10)+" UTC"+(x.provisional?" · PROVISIONAL: UTC cutoff not yet passed":"");
 let html=section("Your year at a glance",grid([["Daily points",n(a.points)],["Arena points",n(b.points)],["Daily games",n(a.games)],["Matches with completed games",n(a.matches)],["Matches started",n(a.matches_started)],["Arenas",n(b.arenas)],["Active daily dates",n(a.active_days)]]));
 if(a.games){html+=section("Daily competitions",grid([["Wins",n(a.wins)],["Draws",n(a.draws)],["Losses",n(a.losses)],["Score",n(100*a.points/a.games)+"%"],["League matches",n(a.league_matches)],["Friendly matches",n(a.friendly_matches)],["Chess960 games",n(a.chess960_games)],["League points",n(a.league_points)]]));
 html+=section("Your opponents and team",grid([["Known different opponents",n(a.unique_opponents)],["Known opposing clubs",n(a.opposing_clubs)],["Team match wins",n(a.team_wins)],["Team match draws",n(a.team_draws)],["Team match losses",n(a.team_losses)]])+'<p class="muted">Opponent coverage: '+n(a.opponent_boards_covered)+' / '+n(a.opponent_boards_total)+' boards.</p>'+(a.largest_match?'<p>Largest match: <a href="'+esc(a.largest_match.url)+'">'+esc(a.largest_match.name)+'</a> · '+n(a.largest_match.boards)+' boards</p>':""));
 if(a.leagues.length)html+=section("Your league journey",'<table class="pyr-table"><thead><tr><th>League</th><th>Matches</th><th>Games</th><th>Points</th></tr></thead><tbody>'+a.leagues.map(l=>'<tr><td>'+esc(l.name)+'</td><td>'+n(l.matches)+'</td><td>'+n(l.games)+'</td><td>'+n(l.points)+'</td></tr>').join("")+'</tbody></table>');
 html+=section("Daily rank progression",ranks(a.rank_start,a.rank_end)+chart(x.months,"daily_points")+'<p>Best daily month: <b>'+esc(month(a.best_month))+'</b></p>');}
 if(b.arenas||b.rank_end.points>0||b.approximate_excluded){html+=section("Live competitions",grid([["Arena points",n(b.points)],["Arenas",n(b.arenas)],["Best finish",n(b.best_finish)],["Podiums",n(b.podiums)],["Best arena score",n(b.best_score)],["Games (covered arenas)",b.results_covered?n(b.games):"Unavailable"],["Wins / draws / losses",b.results_covered?[b.wins,b.draws,b.losses].map(n).join(" / "):"Unavailable"]])+'<p class="muted">Game-result coverage: '+b.results_covered+' / '+b.arenas+' arenas. '+b.approximate_excluded+' source rows excluded because their dates are uncertain.</p>'+ranks(b.rank_start,b.rank_end)+chart(x.months,"arena_points")+'<p>Best arena month: <b>'+esc(month(b.best_month))+'</b></p>');}
 $("pyrRecap").innerHTML=html+section("About these figures",x.warnings.map(w=>'<p class="muted">'+esc(w)+'</p>').join(""));
}
run().catch(e=>{$("pyrStatus").textContent=e.message;});
})();