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
 frame_html='<main><header>Club banner</header><h1>Personal Recruitment Alerts</h1><p class="pra-identity">Signed in as member · <a href="/">Return to dashboard</a></p><p class="pra-intro">Receive personalized recommendations. <a href="/api/guides/?guide=recruitment-alerts">Read the illustrated guide.</a></p><form><input type="email" aria-label="Email"></form></main>'
 def route(r):
  if '/emailalerts/' in r.request.url:
   fetches.append(r.request.url)
   r.fulfill(status=200,content_type='text/html',body=frame_html)
  elif '/assets/images/my-space/' in r.request.url:
   r.fulfill(status=200,content_type='image/webp',path=str(ROOT/'assets/images/my-space'/r.request.url.split('/')[-1]))
  elif r.request.is_navigation_request():
   r.fulfill(status=200,content_type='text/html',body=HTML)
  else:r.abort()
 page.route('**/*',route)
 def load(ui,member='',tab='',extra=''):
  page.goto(f'http://ms1.test/ui-v2.html?ui={ui}&page=my-space'+(f'&tab={tab}' if tab else '')+extra)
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
 expect(panel('home')).to_be_visible()
 expect(tab('home')).to_be_hidden()
 assert not fetches
 assert page.locator('.my-space-card').count()==3
 for img in page.locator('.my-space-card img').all():
  expect(img).to_be_visible()
  expect(img).to_have_js_property("naturalWidth",720)
  expect(img).to_have_js_property("naturalHeight",480)
 assert page.locator('.my-space-cards').evaluate('(el)=>getComputedStyle(el).gridTemplateColumns.split(" ").length')==3
 if os.getenv('MS2_SCREENSHOTS'):
  dest=Path(os.environ['MS2_SCREENSHOTS']);dest.mkdir(parents=True,exist_ok=True)
  page.locator('.my-space-cards').screenshot(path=str(dest/'my-space-desktop.png'))
 tab('alerts').click()
 expect(panel('alerts')).to_be_visible()
 expect(panel('home')).to_be_hidden()
 expect(tab('home')).to_be_visible()
 expect(page.frame_locator('#mySpaceAlertsFrame').locator('h1')).to_have_text('Personal Recruitment Alerts')
 assert len(fetches)==1
 frame=page.locator('#mySpaceAlertsFrame').element_handle().content_frame()
 frame.add_script_tag(path=str(ROOT/'assets/js/pages/emailalerts-frame.js'))
 expect(frame.locator('html')).to_have_class('pra-in-my-space')
 frame.add_style_tag(path=str(ROOT/'assets/css/emailalerts.css'))
 expect(frame.locator('.pra-identity')).to_be_hidden()
 expect(frame.locator('.pra-intro a')).to_be_hidden()
 expect(frame.locator('header')).to_be_hidden()
 expect(frame.locator('.pra-intro')).to_be_visible()
 expect(frame.locator('input')).to_be_visible()
 expect(frame.locator('.pra-intro a')).to_have_attribute('target','_top')
 assert panel('alerts').locator(':scope > a, :scope > .my-space-links').count()==0
 # The same stylesheet must preserve the standalone identity and guide links.
 standalone=browser.new_page()
 standalone.set_content(frame_html)
 standalone.add_style_tag(path=str(ROOT/'assets/css/emailalerts.css'))
 standalone.add_script_tag(path=str(ROOT/'assets/js/pages/emailalerts-frame.js'))
 expect(standalone.locator('.pra-identity')).to_be_visible()
 expect(standalone.locator('.pra-intro a')).to_be_visible()
 standalone.close()
 tab('home').click();expect(panel('home')).to_be_visible()
 assert 'tab=' not in page.url
 expect(tab('alerts')).to_be_focused()
 tab('recap').click();expect(panel('recap')).to_be_visible();expect(panel('recap').locator('a')).to_have_attribute('href','/recap2026/')
 tab('home').click();tab('guides').click();expect(panel('guides')).to_be_visible();expect(panel('guides').locator('a')).to_have_attribute('href','/api/guides/?guide=recruitment-alerts')
 assert 'tab=guides' in page.url
 page.go_back();expect(panel('home')).to_be_visible()
 page.go_back();expect(panel('recap')).to_be_visible()
 page.go_forward();expect(panel('home')).to_be_visible()
 tab('alerts').click();expect(panel('alerts')).to_be_visible();assert len(fetches)==1
 page.evaluate('fixtureUser="";render()');expect(page.locator('#mySpaceGuest')).to_be_visible()
 assert not page.locator('#mySpaceAlertsFrame').get_attribute('src')
 page.evaluate('fixtureUser="other";render()');expect(page.frame_locator('#mySpaceAlertsFrame').locator('h1')).to_have_text('Personal Recruitment Alerts')
 assert len(fetches)==2
 # Direct guide route must not initiate PRA.
 load('v3','member','guides');expect(panel('guides')).to_be_visible();assert len(fetches)==2
 page.set_viewport_size({'width':390,'height':844});expect(tab('home')).to_be_visible()
 tab('home').click();expect(tab('guides')).to_be_visible()
 assert page.locator('.my-space-cards').evaluate('(el)=>getComputedStyle(el).gridTemplateColumns.split(" ").length')==1
 assert page.locator('#mySpacePage').evaluate('(el)=>el.scrollWidth<=el.clientWidth+1')
 if os.getenv('MS2_SCREENSHOTS'):
  page.locator('.my-space-cards').screenshot(path=str(dest/'my-space-mobile.png'))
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
 print('PASS MS2: card hub and artwork, guest, member, back/focus/history, v3 gating, lazy PRA, scoped embedded cleanup, identity isolation, direct links, mobile, standalone frame protocol')
