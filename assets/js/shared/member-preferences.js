/* Private, authenticated member preferences; no localStorage or PRA settings. */
(() => {
  "use strict";
  const defaults=Object.freeze({timezone:"automatic",variant:"all",category:"all",duration:"all",eligibility:"eligible"});
  const choices={variant:["all","classical","chess960"],category:["all","league","friendly"],duration:["all","short","long"],eligibility:["eligible","all"]};
  function normalize(value) {
    const result={...defaults};
    for(const [key,allowed] of Object.entries(choices))if(allowed.includes(value?.[key]))result[key]=value[key];
    if(typeof value?.timezone==="string"&&value.timezone!=="automatic"){
      try { new Intl.DateTimeFormat("en",{timeZone:value.timezone});result.timezone=value.timezone; } catch (_) {}
    }
    return result;
  }
  function auth() {
    // Embedded assistant uses the same verified identity as its parent.
    try { if(window.parent!==window&&window.parent.location.origin===window.location.origin&&window.parent.P2K_AUTH?.mode==="real-oauth")return window.parent.P2K_AUTH; }catch(_){}
    return window.P2K_AUTH?.mode==="real-oauth"?window.P2K_AUTH:null;
  }
  const identity=()=>String(auth()?.getSession?.()?.username||"").trim().toLowerCase();
  async function request(username,body) {
    const expected=String(username||"").toLowerCase();
    if(!expected||identity()!==expected)throw new Error("Sign in with Chess.com.");
    const headers={Accept:"application/json"};
    if(body){headers["Content-Type"]="application/json";headers["X-P2K-OAuth-CSRF"]=String(auth()?.getCsrf?.()||"");}
    const controller=new AbortController();const timer=setTimeout(()=>controller.abort(),8000);
    try{
      const response=await fetch("/api/member-preferences/",{method:body?"POST":"GET",credentials:"same-origin",cache:"no-store",headers,signal:controller.signal,...(body?{body:JSON.stringify(body)}:{})});
      const data=await response.json();
      if(!response.ok||data?.ok!==true){const error=new Error(data?.error?.message||"Unable to load preferences.");error.status=response.status;throw error;}
      if(identity()!==expected||String(data.username||"").toLowerCase()!==expected||!Number.isInteger(data.revision))throw new Error("Your signed-in account has changed.");
      return {...data,preferences:normalize(data.preferences)};
    }finally{clearTimeout(timer);}
  }
  function durationDays(match) {
    const raw=String(match?.settings?.time_control||match?.time_control||"");
    const m=/^1\/([1-9][0-9]*)$/.exec(raw);if(!m)return null;
    const days=Number(m[1])/86400;return Number.isFinite(days)&&days>0?days:null;
  }
  function matchesDuration(match,choice) {
    const days=durationDays(match);
    return choice==="all"||(days!==null&&(choice==="short"?days<=2:days>=3));
  }
  window.P2K_MEMBER_PREFERENCES=Object.freeze({defaults,normalize,identity,read:user=>request(user),save:(user,revision,preferences)=>request(user,{revision,preferences:normalize(preferences)}),durationDays,matchesDuration});
})();
