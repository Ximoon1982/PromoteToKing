/* Fixed public Dashboard v3. Existing personal, navigation and match DOM stay owned by v2. */
(() => {
  "use strict";
  if (new URLSearchParams(location.search).get("ui") !== "v3") return;
  function mount() {
    const panel = document.getElementById("publicDashboardPanel");
    const grid = panel?.querySelector(".dashboard-primary-grid");
    const profile = grid?.querySelector(".dashboard-personal-card");
    const team = grid?.querySelector(".dashboard-team-card");
    if (!profile || !team || grid.querySelector(".pdr-shell")) return;
    const theme = getComputedStyle(document.documentElement).colorScheme === "light" ? "light" : "dark";
    const definitions = [
      {key:"arenas", title:"⚔ Arenas ⚔", path:"server/events-showcase/public/embed-card.php", params:{section:"arenas"}},
      {key:"trophy", title:"Trophy Spotlight", path:"server/widgets/public/embed.php", params:{widget:"trophy-spotlight"}},
      {key:"progress", title:"Club Progress", path:"server/widgets/public/embed.php", params:{widget:"club-progress"}},
      {key:"hall", title:"Hall of Fame", path:"server/widgets/public/embed.php", params:{widget:"hall-of-fame"}}
    ];
    const shell=document.createElement("section");
    shell.className="pdr-shell";
    shell.setAttribute("aria-label","Club dashboard");
    const board=document.createElement("div");
    board.className="pdr-panel";
    shell.append(board);
    const pending=[];
    for(const spec of definitions){
      const card=document.createElement("article");
      card.className="dashboard-card pdr-card pdr-"+spec.key;
      card.setAttribute("aria-label",spec.title);
      if(spec.key!=="hall"){
        const heading=document.createElement("h3");
        heading.className="pdr-title";
        heading.textContent=spec.title;
        card.append(heading);
      }
      const frame=document.createElement("iframe");
      frame.className="pdr-frame";
      frame.title=spec.title;
      frame.dataset.pdrWidget=spec.key;
      frame.loading="lazy";
      frame.referrerPolicy="same-origin";
      const url=new URL(spec.path,location.href);
      url.searchParams.set("surface","public-dashboard");
      url.searchParams.set("theme",theme);
      for(const [key,value] of Object.entries(spec.params))url.searchParams.set(key,value);
      pending.push([frame,url.href]);
      card.append(frame);
      board.append(card);
    }
    grid.classList.add("pdr-primary");
    team.hidden=true; // Keep existing summary IDs available to the shared controller.
    grid.append(shell);
    const loadVisible=()=>{
      if(panel.hidden)return;
      for(const [frame,href] of pending.splice(0))frame.src=href;
      if(!pending.length)observer.disconnect();
    };
    const observer=new MutationObserver(loadVisible);
    observer.observe(panel,{attributes:true,attributeFilter:["hidden"]});
    requestAnimationFrame(loadVisible);
  }
  if(document.readyState==="loading")document.addEventListener("DOMContentLoaded",mount,{once:true});
  else mount();
})();
