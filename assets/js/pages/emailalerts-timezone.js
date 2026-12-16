/* Progressive enhancement: the native IANA select is the only submitted value. */
(() => {
  "use strict";
  const select=document.getElementById("praTimezone");
  if(!select)return;
  const form=select.form,host=select.parentElement;
  const norm=s=>String(s).normalize("NFD").replace(/[\u0300-\u036f]/g,"").toLowerCase().replace(/_/g," ").replace(/\u2212/g,"-").trim();
  let names=null;try{names=new Intl.DisplayNames(["en"],{type:"region"});}catch(_){}
  const country=code=>{try{return code&&code!=="??"&&names?names.of(code):code;}catch(_){return code;}};
  const countryAliases={US:"USA America United States",GB:"UK Britain United Kingdom",KR:"South Korea",KP:"North Korea",CZ:"Czech Republic Czechia",AE:"UAE",TW:"Taiwan",RU:"Russia",VN:"Vietnam",CI:"Ivory Coast"};
  const aliases={"Asia/Tokyo":"Japan JST","Asia/Seoul":"South Korea KST","Europe/London":"UK United Kingdom GMT BST","America/Los_Angeles":"USA United States California PST PDT","America/Chicago":"USA United States CST CDT","Asia/Kolkata":"India IST","Europe/Dublin":"Ireland IST GMT","Asia/Jerusalem":"Israel IST IDT","Europe/Luxembourg":"CET CEST","Europe/Paris":"CET CEST"};
  const zones=Array.from(select.options).map(o=>{
    const id=o.value, name=id?id.replaceAll("_"," "):"No preference — UTC", c=country(o.dataset.country||"");
    const offset=Number(o.dataset.offset);const sign=offset<0?"−":"+";
    const label="UTC"+sign+String(Math.floor(Math.abs(offset)/60)).padStart(2,"0")+":"+String(Math.abs(offset)%60).padStart(2,"0");
    return {id,name,c,offset,label,search:norm([id,name,c,o.dataset.country,countryAliases[o.dataset.country]||"",o.dataset.aliases,aliases[id]||"",label].join(" "))};
  });
  const create=(tag,attrs={})=>{const el=document.createElement(tag);for(const [k,v] of Object.entries(attrs))el.setAttribute(k,v);return el;};
  const wrap=create("div",{class:"pra-tz-combo"}),line=create("div",{class:"pra-tz-line"});
  const input=create("input",{id:"praTimezoneSearch",type:"text",role:"combobox","aria-autocomplete":"list","aria-expanded":"false","aria-controls":"praTimezoneResults",autocomplete:"off",placeholder:"City, country, CET, +9…"});
  const offsetText=create("span",{class:"pra-tz-offset"}),toggle=create("button",{type:"button",class:"secondary pra-tz-toggle","aria-label":"Open time zones",tabindex:"-1"});toggle.textContent="▾";
  const list=create("div",{id:"praTimezoneResults",class:"pra-tz-results",role:"listbox","aria-label":"Time zones"});list.hidden=true;
  line.append(input,offsetText,toggle);wrap.append(line,list);host.append(wrap);
  const label=host.querySelector("label");label.htmlFor=input.id;
  select.hidden=true;select.tabIndex=-1;
  let open=false,active=-1,filtered=[];
  function selected(){return zones.find(z=>z.id===select.value)||zones[0];}
  function sync(){const z=selected();input.value=z.name;offsetText.textContent=z.label;}
  function parseOffset(q){
    q=norm(q).replace(/^(utc|gmt)\s*/,"").replace(/\s/g,"");
    const m=/^([+-]?)(\d{1,2})(?::?(\d{2}))?$/.exec(q);
    if(!m)return null;const h=Number(m[2]),n=Number(m[3]||0);
    return h<=14&&n<60&&(h<14||n===0)?(m[1]==="-"?-1:1)*(h*60+n):null;
  }
  function mark(i,scroll=true){
    if(!filtered.length)return;
    active=Math.max(0,Math.min(filtered.length-1,i));
    for(const child of list.children)child.removeAttribute("data-active");
    const row=list.children[active];row.dataset.active="1";input.setAttribute("aria-activedescendant",row.id);
    if(scroll)row.scrollIntoView({block:"nearest"});
  }
  function choose(z){const changed=select.value!==z.id;select.value=z.id;close();if(changed)select.dispatchEvent(new Event("input",{bubbles:true}));input.focus({preventScroll:true});}
  function render(q){
    const term=norm(q),offset=parseOffset(term);
    filtered=!term?zones:offset!==null?zones.filter(z=>z.offset===offset):zones.filter(z=>term.split(/\s+/).every(t=>z.search.includes(t)));
    list.replaceChildren();active=-1;input.removeAttribute("aria-activedescendant");
    if(!filtered.length){const empty=create("p",{class:"muted"});empty.textContent="No matching time zones";list.append(empty);return;}
    filtered.forEach((z,i)=>{
      const row=create("div",{id:"praTzOption"+i,role:"option","aria-selected":String(z.id===select.value),class:"pra-tz-option"});
      const left=create("div"),title=create("strong"),sub=create("small"),right=create("span");
      title.textContent=z.name;sub.textContent=z.c;left.append(title,sub);right.textContent=z.label+(z.id===select.value?" ✓":"");
      row.append(left,right);row.addEventListener("pointerdown",e=>e.preventDefault());row.addEventListener("click",()=>choose(z));list.append(row);
    });
    const index=filtered.findIndex(z=>z.id===select.value);mark(index>=0?index:0,false);
    list.scrollTop=0;
  }
  function show(q=""){open=true;list.hidden=false;input.setAttribute("aria-expanded","true");input.value=q;render(q);}
  function close(){open=false;list.hidden=true;input.setAttribute("aria-expanded","false");input.removeAttribute("aria-activedescendant");sync();}
  input.addEventListener("focus",()=>{if(!open)show();});
  input.addEventListener("click",()=>{if(!open)show();});
  input.addEventListener("input",()=>{if(!open)show(input.value);else render(input.value);});
  toggle.addEventListener("click",()=>{if(open)close();else{input.focus();if(!open)show();}});
  input.addEventListener("keydown",e=>{
    if(e.key==="Escape"){e.preventDefault();close();return;}
    if(e.key==="ArrowDown"||e.key==="ArrowUp"){e.preventDefault();if(!open)show();else mark(active+(e.key==="ArrowDown"?1:-1));return;}
    if(e.key==="Enter"&&open){e.preventDefault();if(active>=0)choose(filtered[active]);}
    if(e.key==="Tab"&&open)close();
  });
  document.addEventListener("pointerdown",e=>{if(open&&!wrap.contains(e.target))close();});
  form.addEventListener("submit",()=>{if(open)close();});
  sync();
  const advanced=document.getElementById("praAdvancedSchedule"),summary=document.getElementById("praScheduleSummary"),controls=document.getElementById("praTimeControls");
  const frequency=()=>form.querySelector('input[name="frequency"]:checked')?.value;
  const days=Array.from(form.querySelectorAll('input[name="digest_days[]"]'));
  const hour=document.getElementById("praDigestHour");
  const custom=form.querySelector('input[name="frequency"][value="custom"]');
  function scheduleSummary(){
    const f=frequency();if(f==="critical"){summary.textContent="Critical only";return;}
    const picked=days.filter(d=>d.checked).map(d=>["","Mon","Tue","Wed","Thu","Fri","Sat","Sun"][Number(d.value)]);
    summary.textContent=(f==="daily"?"Daily":f==="weekly"?"Mon":picked.join(", ")||"Select days")+" · "+String(f==="custom"?hour.value:8).padStart(2,"0")+":00";
    hour.setCustomValidity(f==="custom"&&!picked.length?"Select at least one digest day.":"");
  }
  form.addEventListener("change",e=>{
    if(e.target.name==="frequency"){
      if(frequency()==="daily"||frequency()==="weekly"){for(const d of days)d.checked=frequency()==="daily"||d.value==="1";hour.value="8";}
      if(frequency()==="critical")advanced.open=false;
    }
    if(e.target.name==="digest_days[]"||e.target===hour){custom.checked=true;custom.dispatchEvent(new Event("input",{bubbles:true}));}
    if(e.target.name==="all_times"&&controls)controls.open=!e.target.checked;
    if(e.target.name==="time_controls[]")form.querySelector('input[name="all_times"]').checked=false;
    scheduleSummary();
  });
  if(advanced&&summary&&hour){hour.addEventListener("invalid",()=>{advanced.open=true;});scheduleSummary();}
})();
