/* Fixed Dashboard v3 and guest showcase for every shared dashboard shell. */
(() => {
  "use strict";
  const selected=window.P2K_APP_ENTRY?.ui || new URLSearchParams(location.search).get("ui");
  if(!["v2","v3","v4"].includes(selected))return;
  const fixed=selected==="v3";
  const authenticated=()=>window.P2K_AUTH?.mode==="real-oauth"&&Boolean(window.P2K_AUTH?.getSession?.()?.username);
  function mount() {
    const panel=document.getElementById("publicDashboardPanel");
    const grid=panel?.querySelector(".dashboard-primary-grid");
    const team=grid?.querySelector(".dashboard-team-card");
    if(!grid||!team)return;
    const definitions=[
      {key:"arenas",title:"⚔ Arenas ⚔",path:"server/events-showcase/public/embed-card.php",params:{section:"arenas"},restricted:true},
      {key:"trophy",title:"Trophy Spotlight",path:"server/widgets/public/embed.php",params:{widget:"trophy-spotlight"}},
      {key:"progress",title:"Club Progress",path:"server/widgets/public/embed.php",params:{widget:"club-progress"}},
      {key:"hall",title:"Hall of Fame",path:"server/widgets/public/embed.php",params:{widget:"hall-of-fame"},restricted:true}
    ];
    let shell=null,board=null;
    const cards=new Map();
    function createCard(spec){
      const card=document.createElement("article");
      card.className="dashboard-card pdr-card pdr-"+spec.key;
      card.setAttribute("aria-label",spec.title);
      if(spec.key!=="hall"){
        const heading=document.createElement("h3");
        heading.className="pdr-title";heading.textContent=spec.title;card.append(heading);
      }
      const frame=document.createElement("iframe");
      frame.className="pdr-frame";frame.title=spec.title;
      frame.dataset.pdrWidget=spec.key;frame.loading="lazy";frame.referrerPolicy="same-origin";
      const url=new URL(spec.path, window.P2K_APP_ENTRY?.siteBase || location.href);
      url.searchParams.set("surface","public-dashboard");
      url.searchParams.set("theme",getComputedStyle(document.documentElement).colorScheme==="light"?"light":"dark");
      for(const [key,value] of Object.entries(spec.params))url.searchParams.set(key,value);
      frame.dataset.pdrSrc=url.href;
      card.append(frame);cards.set(spec.key,card);
      // The DOM order is canonical, including when member-only cards are restored.
      const following=definitions.slice(definitions.indexOf(spec)+1).map(s=>cards.get(s.key)).find(Boolean);
      board.insertBefore(card,following||null);
    }
    function sync(){
      const member=authenticated();
      document.documentElement.dataset.p2kDashboardAccess=member?"member":"guest";
      if(!fixed&&member){
        shell?.remove();shell=null;board=null;cards.clear();
        grid.classList.remove("pdr-primary");
        team.hidden=false;
        return;
      }
      if(!shell){
        shell=document.createElement("section");shell.className="pdr-shell";
        shell.setAttribute("aria-label","Club dashboard");
        board=document.createElement("div");board.className="pdr-panel";shell.append(board);
        grid.append(shell);
      }
      shell.dataset.access=member?"member":"guest";
      grid.classList.add("pdr-primary");
      team.hidden=true;
      for(const spec of definitions){
        if(spec.restricted&&!member){cards.get(spec.key)?.remove();cards.delete(spec.key);continue;}
        if(!cards.has(spec.key))createCard(spec);
      }
      if(!panel.hidden&&!grid.hidden){
        for(const card of cards.values()){
          const frame=card.querySelector("iframe");
          if(!frame.hasAttribute("src"))frame.src=frame.dataset.pdrSrc;
        }
      }
    }
    new MutationObserver(sync).observe(panel,{attributes:true,attributeFilter:["hidden"]});
    window.addEventListener("p2k-auth-change",sync);
    sync();
    Promise.resolve(window.P2K_REAL_OAUTH_READY).then(sync,sync);
  }
  if(document.readyState==="loading")document.addEventListener("DOMContentLoaded",mount,{once:true});
  else mount();
})();
