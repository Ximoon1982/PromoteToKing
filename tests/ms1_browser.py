#!/usr/bin/env python3
"""Exercise the actual My Space controller, shared HTML and CSS in Chromium."""
import os,re,shutil
from pathlib import Path
from playwright.sync_api import sync_playwright,expect
ROOT=Path(__file__).resolve().parents[1]
HTML=re.sub(r'<script\b[^>]*>.*?</script>','',(ROOT/'ui-v2.html').read_text(),flags=re.S|re.I)
JS=(ROOT/'assets/js/pages/dashboard-v2.js').read_text()
BOOT=(ROOT/'assets/js/dashboard/dashboard-bootstrap.js').read_text()
# Test the production URL parser and writer in addition to the live controller.
parser=JS[JS.index('const query = '):JS.index('const initialNavigation = ')]
writer=JS[JS.index('function writeNavigationState('):JS.index('function renderSubtabs(')]
with sync_playwright() as pw:
 exe=os.environ.get('CHROMIUM') or shutil.which('chromium') or shutil.which('google-chrome')
 browser=pw.chromium.launch(executable_path=exe,headless=True,args=['--no-sandbox'])
 page=browser.new_page(bypass_csp=True,viewport={'width':1280,'height':900})
 fetches=[]
 def route(r):
  if '/emailalerts/' in r.request.url:
   fetches.append(r.request.url)
   r.fulfill(status=200,content_type='text/html',body='<main><header>Club banner</header><h1>Personal Recruitment Alerts</h1><a href="/api/guides/?guide=recruitment-alerts">Guide</a></main>')
  elif r.request.is_navigation_request():
   r.fulfill(status=200,content_type='text/html',body=HTML)
  else:r.abort()
 page.route('**/*',route)
 def load(ui,member='',tab='alerts',extra=''):
  page.goto(f'http://ms1.test/ui-v2.html?ui={ui}&page=my-space&tab={tab}{extra}')
  page.add_style_tag(path=str(ROOT/'assets/css/dashboard-v2.css'))
  page.add_script_tag(path=str(ROOT/'assets/js/dashboard/my-space.js'))
  page.evaluate('''() => {window.fixtureUser="";window.loginCount=0;window.P2K_AUTH={login(){loginCount++}};}''')
  page.evaluate('(u)=>{fixtureUser=u;document.documentElement.dataset.p2kDashboardAccess=u?"member":"guest"}',member)
  page.evaluate('''() => {'''+parser+'''
    window.nav= navigationFromURL();
    window.state={...nav,opponentsTableState:nav.opponentsTable,matchesTableState:nav.matchesTable,membersTableState:nav.membersTable,arenasTableState:nav.arenasTable};
    const byId=id=>document.getElementById(id);
    const writeTableState=()=>{};
    '''+writer+'''
    window.controller=P2K_DASHBOARD_MODULES.mySpace.create({state,byId,enabled:mySpaceEnabled,authenticated:()=>!!fixtureUser,identity:()=>fixtureUser,writeNavigationState});
    window.render=()=>controller.render(state.publicPage==="my-space");
    controller.bind();render();
    window.addEventListener("popstate",()=>{const n=navigationFromURL();state.publicPage=n.publicPage;state.mySpaceSubtab=n.mySpaceSubtab;render()});
  }''')
 def tab(key):return page.locator(f'[data-my-space-subtab="{key}"]')
 def panel(key):return page.locator(f'[data-my-space-panel="{key}"]')
 load('v3')
 expect(page.locator('#dashboardMySpaceTab')).to_be_visible()
 expect(page.locator('#mySpaceGuest')).to_be_visible()
 expect(page.locator('#mySpaceMember')).to_be_hidden()
 assert not fetches
 page.locator('#mySpaceSignIn').click();assert page.evaluate('loginCount')==1
 page.evaluate('fixtureUser="member";document.documentElement.dataset.p2kDashboardAccess="member";render()')
 expect(panel('alerts')).to_be_visible()
 expect(page.frame_locator('#mySpaceAlertsFrame').locator('h1')).to_have_text('Personal Recruitment Alerts')
 assert len(fetches)==1
 frame=page.locator('#mySpaceAlertsFrame').element_handle().content_frame()
 frame.add_script_tag(path=str(ROOT/'assets/js/pages/emailalerts-frame.js'))
 expect(frame.locator('html')).to_have_class('pra-in-my-space')
 expect(frame.locator('a')).to_have_attribute('target','_top')
 tab('recap').click();expect(panel('recap')).to_be_visible();expect(panel('recap').locator('a')).to_have_attribute('href','/recap2026/')
 tab('guides').click();expect(panel('guides')).to_be_visible();expect(panel('guides').locator('a')).to_have_attribute('href','/api/guides/?guide=recruitment-alerts')
 assert 'tab=guides' in page.url
 page.go_back();expect(panel('recap')).to_be_visible()
 tab('alerts').click();expect(panel('alerts')).to_be_visible();assert len(fetches)==1
 page.evaluate('fixtureUser="";render()');expect(page.locator('#mySpaceGuest')).to_be_visible()
 assert not page.locator('#mySpaceAlertsFrame').get_attribute('src')
 page.evaluate('fixtureUser="other";render()');expect(page.frame_locator('#mySpaceAlertsFrame').locator('h1')).to_have_text('Personal Recruitment Alerts')
 assert len(fetches)==2
 # Direct guide route must not initiate PRA.
 load('v3','member','guides');expect(panel('guides')).to_be_visible();assert len(fetches)==2
 page.set_viewport_size({'width':390,'height':844});expect(tab('guides')).to_be_visible()
 assert page.locator('#mySpacePage').evaluate('(el)=>el.scrollWidth<=el.clientWidth+1')
 for ui in ('v2','v4'):
  load(ui,'member');expect(page.locator('#dashboardMySpaceTab')).to_be_hidden();expect(page.locator('#mySpacePage')).to_be_hidden()
 load('v3','member',extra='&adminDetail=widgets-v3');expect(page.locator('#dashboardMySpaceTab')).to_be_hidden()
 assert len(fetches)==2
 # Confirm that production bootstrap binds the same module, handles iframe
 # height messages and restores subtab state from popstate.
 assert 'mySpace.bind();' in BOOT and 'state.mySpaceSubtab = navigation.mySpaceSubtab;' in BOOT
 assert 'byId("mySpaceAlertsFrame"), byId("teamInsightsFrame")' in BOOT
 assert 'mySpace.render(!showAdmin && state.publicPage === "my-space");' in JS
 browser.close()
 print('PASS MS1: guest, member, version gating, lazy PRA reuse, identity isolation, direct links, history, mobile, standalone frame protocol')
