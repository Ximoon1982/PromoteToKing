/* My Space preferences form. The actual OAuth identity, never view-as, owns it. */
(() => {
  "use strict";
  const service=window.P2K_MEMBER_PREFERENCES;
  window.P2K_DASHBOARD_MODULES=window.P2K_DASHBOARD_MODULES||{};
  window.P2K_DASHBOARD_MODULES.preferencesPanel={create(byId){
    const form=byId("mySpacePreferencesForm"),status=byId("mySpacePreferencesStatus"),fields=byId("mySpacePreferencesFields");
    const save=byId("mySpacePreferencesSave"),reset=byId("mySpacePreferencesReset"),retry=byId("mySpacePreferencesRetry");
    if(!form||!service)return {render(){}};
    let owner="",record=null,generation=0,busy=false;
    const zone=form.elements.namedItem("timezone");
    const zones=new Set(["UTC","Europe/Paris","Europe/Berlin","America/New_York","America/Los_Angeles","Asia/Kolkata","Asia/Tokyo","Australia/Sydney"]);
    try{for(const z of Intl.supportedValuesOf("timeZone"))zones.add(z);}catch(_){}
    try{zones.add(Intl.DateTimeFormat().resolvedOptions().timeZone);}catch(_){}
    for(const z of [...zones].filter(Boolean).sort())zone.add(new Option(z.replaceAll("_"," "),z));
    function paint(value) {
      const prefs=service.normalize(value);
      if(!Array.from(zone.options).some(o=>o.value===prefs.timezone))zone.add(new Option(prefs.timezone,prefs.timezone));
      for(const [key,val] of Object.entries(prefs))form.elements.namedItem(key).value=val;
    }
    function controls(){fields.disabled=!record||busy;save.disabled=!record||busy||record.preview;reset.disabled=!record||busy;retry.hidden=busy||!!record;}
    function clear(){generation++;owner="";record=null;busy=false;paint(service.defaults);status.textContent="";controls();}
    async function load(){
      const user=owner,run=++generation;busy=true;record=null;status.textContent="Loading your preferences…";controls();
      try{
        const data=await service.read(user);if(run!==generation||owner!==user)return;
        record=data;paint(data.preferences);
        status.textContent=data.preview?"Candidate preview — saving is disabled.":"";
      }catch(error){if(run===generation)status.textContent=error.message||"Unable to load preferences.";}
      finally{if(run===generation){busy=false;controls();}}
    }
    function render(user,visible){
      if(user!==owner){clear();owner=user;}
      if(visible&&user&&!record&&!busy&&!status.textContent)void load();
    }
    form.addEventListener("submit",async event=>{
      event.preventDefault();if(!record||record.preview||busy||service.identity()!==owner)return;
      const user=owner,run=++generation,preferences=Object.fromEntries(new FormData(form));busy=true;controls();status.textContent="Saving…";
      // Successful server reply is the only confirmation.
      try{
        const data=await service.save(user,record.revision,preferences);
        if(run!==generation||owner!==user)return;
        record=data;paint(data.preferences);status.textContent="Preferences saved.";
        window.dispatchEvent(new CustomEvent("p2k-member-preferences-saved",{detail:{username:user,preferences:data.preferences}}));
      }catch(error){
        if(run!==generation)return;
        status.textContent=error.message||"Unable to save preferences.";
        if(error.status===409)record=null;
      }finally{if(run===generation){busy=false;controls();}}
    });
    reset.addEventListener("click",()=>{if(record&&!busy){paint(service.defaults);status.textContent="Defaults selected. Save to apply them.";}});
    retry.addEventListener("click",()=>{if(owner&&!busy)void load();});
    clear();
    return {render};
  }};
})();
