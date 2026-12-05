const fs=require('fs'),vm=require('vm'),assert=require('assert');
const code=fs.readFileSync('assets/js/admin/admin-shell.js','utf8');
for(const ui of ['v2','v3']){
 const location={href:'https://www.promotetoking.org/ui-v2.html?ui='+ui,search:'?ui='+ui};
 const elements={};const byId=id=>elements[id]??=( {hidden:false,dataset:{},style:{},removeAttribute(){},replaceChildren(){}} );
 const window={dispatchEvent(){}};
 const context={window,location,URL,URLSearchParams,document:{querySelectorAll:()=>[]},CustomEvent:class{}};
 vm.runInNewContext(code,context);
 const state={category:'team',adminDetail:'video-widget-engine',adminDetailTab:'queue',adminToolTab:'',admin:true};
 const shell=window.P2K_DASHBOARD_MODULES.adminShell.create({state,byId,escapeHTML:s=>String(s),number:String,setText(){},applyOAuthContext:u=>u,setIntegratedFrameActivity(){},ensureIntegratedFrame(){},writeNavigationState(){},tools:[]});
 assert(shell.adminDetailDefinition('team','video-widget-engine').tabs[0].src.startsWith('assets/admin/video-widget-engine.html?'));
 const markup=shell.adminPanelMarkup();
 assert(markup.includes('data-admin-shell-card="video-widget-engine"'));
 assert(markup.includes('data-admin-detail-category="team"'));
 assert(markup.includes('adminDetail=video-widget-engine'));
 shell.renderAdminShellDetail();
 assert(new URL(byId('adminShellDetailFrame').src).pathname==='/assets/admin/video-widget-engine.html');
 assert(byId('adminShellDetailFrame').hidden===false);
 assert(shell.adminDetailDefinition('team',ui==='v3'?'widgets-v3':'widgets').tabs.some(x=>x.key==='competition'));
 console.log('PASS '+ui+' Team card and real detail frame route');
}
