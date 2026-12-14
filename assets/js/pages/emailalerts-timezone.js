(() => {
  "use strict";
  const select=document.getElementById("praTimezone"),search=document.getElementById("praTimezoneSearch");
  if(!select||!search)return;
  const options=Array.from(select.options);
  if(document.getElementById("praNewSubscription")&&!select.value){
    const suggested=Intl.DateTimeFormat().resolvedOptions().timeZone;
    const match=options.find(o=>o.value===suggested);
    if(match)select.value=match.value;
  }
  search.addEventListener("input",()=>{
    const chosen=select.value,term=search.value.toLowerCase().trim().replaceAll(" ","_");
    select.replaceChildren(...options.filter(o=>!o.value||o.value===chosen||o.value.toLowerCase().includes(term)));
    select.value=chosen;
  });
})();
