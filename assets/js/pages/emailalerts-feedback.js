/* Native POST, no fetch, no storage, no optimistic success or changed form payload. */
(() => {
  "use strict";
  const main=document.querySelector("[data-pra-public]");
  if(!main)return;
  let active=null;
  function restore(){
    if(!active)return;
    const {button,form,text,disabled,busy}=active;
    button.textContent=text;
    button.removeAttribute("data-pra-pending");
    if(disabled===null)button.removeAttribute("aria-disabled");else button.setAttribute("aria-disabled",disabled);
    if(busy===null)form.removeAttribute("aria-busy");else form.setAttribute("aria-busy",busy);
    active=null;
  }
  main.addEventListener("submit",event=>{
    if(active){event.preventDefault();return;}
    const button=event.submitter;
    if(!button?.matches("button[data-pra-action]")||event.defaultPrevented)return;
    const form=event.target;
    active={button,form,text:button.textContent,disabled:button.getAttribute("aria-disabled"),busy:form.getAttribute("aria-busy")};
    // Do NOT disable a successful submitter: its name/value must reach PHP.
    button.setAttribute("aria-disabled","true");
    button.setAttribute("data-pra-pending","1");
    form.setAttribute("aria-busy","true");
    button.textContent=button.dataset.praBusy;
    queueMicrotask(()=>{if(event.defaultPrevented)restore();});
  });
  main.addEventListener("input",event=>{
    const form=event.target.closest("form");
    const button=form?.querySelector("button[data-pra-state=success]");
    if(!button||active)return;
    button.textContent=button.dataset.praLabel;
    button.removeAttribute("data-pra-state");
    button.removeAttribute("aria-describedby");
    const result=form.querySelector("[data-pra-result=success]");
    if(result)result.hidden=true;
  });
  window.addEventListener("pageshow",event=>{if(event.persisted)restore();});
  const result=main.querySelector("[data-pra-result]");
  if(result){
    // Native POST may return to the top, particularly in a tall mobile frame.
    // Focus and reveal the actual response, without moving focus on normal GETs.
    requestAnimationFrame(()=>{
      result.focus({preventScroll:true});
      result.scrollIntoView({block:"nearest",inline:"nearest",behavior:"instant"});
    });
  }
})();
