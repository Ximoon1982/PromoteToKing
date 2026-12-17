const fs=require('node:fs'),vm=require('node:vm'),assert=require('node:assert/strict');
const path=require('node:path');
const source=fs.readFileSync(path.join(__dirname,'../assets/js/shared/real-oauth.js'),'utf8');
class Element {
  constructor(tag){this.tag=tag;this.children=[];this.handlers={};this.textContent='';}
  append(...items){this.children.push(...items);}
  prepend(...items){this.children.unshift(...items);}
  appendChild(x){this.children.push(x);return x;}
  replaceChildren(...items){this.children=items;}
  setAttribute(){}
  addEventListener(name,fn){this.handlers[name]=fn;}
  get childElementCount(){return this.children.length;}
}
for(const ui of ['v3','v4'])for(const query of ['&name=stormy','&memberView=1','&name=stormy&memberView=1','']){
  const href='https://www.promotetoking.org/ui-v2.html?ui='+ui+query;
  let destination;
  const window={location:{href,search:new URL(href).search,assign:url=>{destination=url;}},P2K_ADMIN_MODE:false};
  const document={readyState:'loading',addEventListener(){},createElement:tag=>new Element(tag)};
  const code=source.replace(/\}\)\(\);\s*$/, 'window.testProfile = body => { session={username:"ximoon"}; renderProfile(body); }; })();');
  assert.notEqual(code,source);
  vm.runInNewContext(code,{window,document,URL,URLSearchParams,Intl,Date,Set,Promise,console});
  const body=new Element('div');window.testProfile(body);
  const flat=x=>[x,...x.children.filter(c=>c instanceof Element).flatMap(flat)];
  const exit=flat(body).find(x=>x.textContent==='Return to my own view');
  assert.equal(Boolean(exit),Boolean(query));
  if(exit){exit.handlers.click();const u=new URL(destination);assert.equal(u.searchParams.get('ui'),ui);assert.equal(u.searchParams.has('name'),false);assert.equal(u.searchParams.has('memberView'),false);}
  assert.equal(window.P2K_AUTH.getSession().username,'ximoon');
}
console.log('PASS G3.6 authenticated profile exit with suppressed admin UI, v3/v4, both preview parameters, unchanged real identity');
