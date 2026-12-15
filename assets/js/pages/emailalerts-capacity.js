/* Read-only refresh; never replay a POST or discard policy edits. */
(() => {
  "use strict";
  const panel=document.getElementById("pra-capacity-panel");
  if(!panel)return;
  let dirty=false;
  panel.addEventListener("input",()=>{dirty=true;});
  setInterval(()=>{
    if(document.visibilityState!=="visible"||dirty||document.getElementById("pra-capacity-policy")?.open)return;
    const target=new URL(location.href);
    target.searchParams.set("tab","capacity");
    target.searchParams.delete("plan_run");
    target.searchParams.set("_refresh",String(Date.now()));
    target.hash="";
    location.replace(target.href);
  },60000);
})();
