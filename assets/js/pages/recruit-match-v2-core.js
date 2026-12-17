(function (root, factory) {
  const api = factory();
  if (typeof module === "object" && module.exports) module.exports = api;
  if (root) root.P2K_RECRUITMENT_V2 = api;
})(typeof globalThis !== "undefined" ? globalThis : this, function () {
  "use strict";
  const number = value => value === "" || value == null || !Number.isFinite(Number(value)) ? null : Number(value);
  function parseMatchReference(input, base = "https://www.promotetoking.org/") {
    const value = String(input || "").trim();
    if (!value) throw new Error("Enter a match URL, slug or numeric ID.");
    if (/^\d+$/.test(value)) return value;
    let decoded = value; try { decoded = decodeURIComponent(value); } catch (_) {}
    try {
      const url = new URL(decoded, base);
      const nested = url.searchParams.get("match") || url.searchParams.get("id");
      if (nested) return parseMatchReference(nested, base);
      const numbers = url.pathname.match(/\d+/g);
      if (numbers?.length) return numbers[numbers.length - 1];
    } catch (_) {}
    const numbers = decoded.match(/\d+/g);
    if (numbers?.length) return numbers[numbers.length - 1];
    throw new Error("That match slug does not contain a numeric Chess.com match ID.");
  }
  function ratingCategory(rules) { return String(rules || "").toLowerCase().replace(/[\s_-]+/g, "").includes("960") ? "daily_chess960" : "daily_standard"; }
  function preselect(rows, criteria) {
    const registered = criteria.registered || new Set(), opponent = criteria.opponent || new Set();
    const counts = { total: rows.length, unrated: 0, outsideRating: 0, registered: 0, opponent: 0 };
    const candidates = [];
    for (const row of rows) {
      const key = String(row.username_key || row.username || "").trim().toLowerCase(), rating = number(row.rating);
      if (!key) continue;
      if (registered.has(key)) { counts.registered++; continue; }
      if (criteria.greenReuse === true) {
        const g=row.green_facts||{}, now=criteria.nowSeconds??Date.now()/1000;
        const stored=number(g.rating);
        const fresh=stored!==null&&stored>0&&freshStamp(g.rating_at,now,259200);
        if(fresh&&(stored<criteria.min||stored>criteria.max)){counts.outsideRating++;continue;}
        if(opponent.has(key)){counts.opponent++;continue;}
        candidates.push({...row,username_key:key,rating:fresh?stored:rating,green_check:true,rating_check_required:!fresh,
          ...(fresh?{rating_source:"green_verified",rating_updated_at:new Date(Number(g.rating_at)*1000).toISOString()}:{} )});
        continue;
      }
      if (rating === null || rating <= 0) { counts.unrated++; continue; }
      if (rating < criteria.min || rating > criteria.max) { counts.outsideRating++; continue; }
      if (opponent.has(key)) { counts.opponent++; continue; }
      candidates.push({ ...row, username_key: key, rating });
    }
    return { candidates, counts };
  }
  function excludeOpponent(preselection, opponent) {
    const members = opponent || new Set(), candidates = [];
    let excluded = 0;
    for (const row of preselection.candidates) {
      if (members.has(row.username_key)) excluded++;
      else candidates.push(row);
    }
    return { candidates, counts: { ...preselection.counts, opponent: excluded } };
  }
  function verify(row, live, criteria, nowSeconds = Date.now() / 1000) {
    if (live?.error) return { ...row, decision: "unverified", reason: live.error, live };
    const lastOnline = number(live?.last_online), timeout = number(live?.timeout_percent);
    if (lastOnline === null) return { ...row, decision: "unverified", reason: "Last-online data unavailable.", live };
    if (timeout === null) return { ...row, decision: "unverified", reason: "Timeout rate unavailable.", live };
    const ageHours = Math.max(0, (nowSeconds - lastOnline) / 3600);
    if (ageHours > criteria.onlineDays * 24) return { ...row, decision: "excluded", reason: "Last online is outside the configured window.", last_online_age_hours: ageHours, live };
    if (timeout > criteria.maxTimeout) return { ...row, decision: "excluded", reason: "Timeout rate exceeds the configured threshold.", last_online_age_hours: ageHours, live };
    return { ...row, decision: "eligible", reason: "All hard eligibility filters passed.", last_online_age_hours: ageHours, live };
  }
  function freshStamp(value,now,maxAge){
    const stamp=number(value);return stamp!==null&&stamp>0&&stamp<=now+60&&stamp>=now-maxAge;
  }
  function freshFact(fact,now,maxAge,min,max){
    const v=number(fact?.value);return freshStamp(fact?.at,now,maxAge)&&v!==null&&v>=min&&v<=max?v:null;
  }

  /** Cache-only when evidence is sufficient, live checks only for unresolved
   * fields. A stale last-online timestamp is a lower bound, never proof that
   * a player remains offline. All live failures remain unverified. */
  async function prepareGreenCandidate(row,criteria,loadProfile,loadStats,now=Date.now()/1000) {
    const g=row.green_facts||{},live={current_match_load:null,current_match_load_error:"Current match load is loading."};
    const windowSeconds=criteria.onlineDays*86400;
    let last=freshFact(g.activity,now,259200,1,now+60);
    if(last!==null&&last>Number(g.activity.at)+60)last=null;
    const freshInactive=last!==null&&freshStamp(g.activity?.at,now,Math.min(3600,windowSeconds/4));
    if(last!==null&&(now-last<=windowSeconds||freshInactive)){
      live.activity_source="green";
    }else{
      const p=await loadProfile();
      last=number(p?.last_online);
      if(last===null||last<=0||last>now+60)return {...row,decision:"unverified",reason:"Last-online data unavailable.",live};
      live.activity_source="live";
    }
    live.last_online=last;
    const ageHours=Math.max(0,(now-last)/3600);
    if(ageHours>criteria.onlineDays*24)return {...row,decision:"excluded",reason:"Last online is outside the configured window.",last_online_age_hours:ageHours,live};
    let timeout=freshFact(g.timeout,now,86400,0,100);
    if(row.rating_check_required||timeout===null){
      const stats=await loadStats();
      const cat=criteria.ratingCategory==="daily_chess960"?(stats?.chess960_daily||stats?.chess960):stats?.chess_daily;
      const rating=number(cat?.last?.rating);
      if(rating===null||rating<=0)return {...row,decision:"unverified",reason:"Current rating unavailable.",live};
      row={...row,rating,rating_updated_at:new Date(now*1000).toISOString(),rating_source:"live_verified",rating_check_required:false};
      live.stats_source="live";
      timeout=number(stats?.chess_daily?.record?.timeout_percent);
      if(rating<criteria.min||rating>criteria.max)return {...row,decision:"excluded",reason:"Current rating is outside the configured range.",last_online_age_hours:ageHours,live};
    }else live.stats_source="green";
    if(timeout===null||timeout<0||timeout>100)return {...row,decision:"unverified",reason:"Timeout rate unavailable.",live};
    live.timeout_percent=timeout;
    const load=freshFact(g.load,now,3600,0,10000);
    if(load!==null&&Number.isInteger(load)){
      live.current_match_load=load;live.current_match_load_error="Green observation · "+new Date(Number(g.load.at)*1000).toISOString();
      live.load_source="green";
    }
    return verify(row,live,criteria,now);
  }
  function eta(completionTimes, remaining, elapsedMilliseconds) {
    if (remaining <= 0) return 0;
    const elapsed = Number(elapsedMilliseconds);
    const completed = completionTimes.filter(n => Number.isFinite(n) && n >= 0).sort((a, b) => a - b);
    if (completed.length < 2 || !Number.isFinite(elapsed) || elapsed <= 0) return null;
    const windowSize = Math.min(20, completed.length);
    const first = completed.length - windowSize;
    const anchor = first > 0 ? completed[first - 1] : 0;
    const throughput = windowSize / Math.max(1, elapsed - anchor);
    return Math.max(0, Math.ceil(remaining / throughput / 1000));
  }
  function smoothedEta(completionTimes,remaining,elapsed,previous=null){
    if(remaining<=0)return 0;
    if(completionTimes.length<20||!Number.isFinite(elapsed)||elapsed<3000)return null;
    const anchor=Math.max(0,elapsed-30000);
    // The scan's historical throughput dominates short Green/live bursts.
    const recent=completionTimes.filter(t=>Number.isFinite(t)&&t>anchor&&t<=elapsed).length;
    const rate=.65*completionTimes.length/elapsed+.35*recent/Math.max(1,elapsed-anchor);
    if(!(rate>0))return null;
    const raw=remaining/rate/1000;
    return Math.max(1,Math.round(previous==null?raw:.7*previous+.3*raw));
  }
  function csv(rows, match) {
    const fields = ["username","profile_url","rating","rating_category","rating_updated_at","last_online","last_online_age_hours","timeout_rate","current_match_load","match_id","match_name","rating_min","rating_max"];
    const quote = value => `"${String(value ?? "").replace(/"/g, '""')}"`;
    const lines = [fields.map(quote).join(",")];
    rows.forEach(row => lines.push([
      row.username, `https://www.chess.com/member/${encodeURIComponent(row.username)}`, row.rating, match.ratingCategory,
      row.rating_updated_at, row.live?.last_online ? new Date(row.live.last_online * 1000).toISOString() : "", row.last_online_age_hours,
      row.live?.timeout_percent, row.live?.current_match_load ?? "", match.id, match.name, match.min, Number.isFinite(match.max) ? match.max : ""
    ].map(quote).join(",")));
    return `\uFEFF${lines.join("\r\n")}\r\n`;
  }
  return { parseMatchReference, ratingCategory, preselect, excludeOpponent, verify, prepareGreenCandidate, freshStamp, eta, smoothedEta, csv };
});
