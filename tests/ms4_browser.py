#!/usr/bin/env python3
"""Capture actual UI v3 surfaces, with deterministic non-production data."""
import os,re,json,shutil,tempfile,subprocess
from datetime import datetime,timedelta,timezone
from pathlib import Path
from urllib.parse import urlparse,parse_qs
from playwright.sync_api import sync_playwright,expect
ROOT=Path(__file__).resolve().parents[1]
OUT=Path(os.environ.get('MS4_SCREENSHOTS','generated-guides'))
for d in ('dashboard','ms4','review'): (OUT/d).mkdir(parents=True,exist_ok=True)
HTML=re.sub(r'<script\b[^>]*>.*?</script>',lambda m:m[0] if 'ui-version-gate.js' in m[0] else '',(ROOT/'ui-v2.html').read_text(),flags=re.S|re.I)
JS=(ROOT/'assets/js/pages/dashboard-v2.js').read_text()
RANKS=JS[JS.index('const unrankedRank ='):JS.index('function setRankImage(')]
now=datetime.now(timezone.utc)
players=['SamplePromoter','BoardFriend','ExampleKnight','ChessCompanion','DailyPartner']
daily_names=['BoardFriend','ExampleKnight','ChessCompanion','DailyPartner','GoldenPromoter']
daily_leaders=[dict(username=n,rank=i+1,points=pt) for i,(n,pt) in enumerate(zip(daily_names,[10250,8525,7025,5525,4025]))]
arena_leaders=[dict(username=n,rank=i+1,points=pt) for i,(n,pt) in enumerate(zip(['RapidFriend','LiveKnight','ArenaCompanion','BlitzPartner','SpeedPromoter'],[3050,2780,2510,2240,1970]))]
rank=dict(key='rook',name='Rook',image='04_Rook.png',framed_image='04_Rook_100_points.png')
months=[dict(month=f'2026-{i+6:02d}',points=v,cumulative_points=sum([12,23,19,29,42][:i+1])) for i,v in enumerate([12,23,19,29,42])]
# Use actual catalog definition where available (no database or live account).
catalog=[]
for path in ROOT.glob('server/team-points/src/**/*AchievementCatalog.php'):
    try:
        out=subprocess.check_output(['php','-r','require "server/team-points/src/bootstrap.php"; echo json_encode(\\P2K\\TeamPoints\\AchievementCatalog::all());'],cwd=ROOT,text=True,stderr=subprocess.DEVNULL)
        candidate=json.loads(out)
        if isinstance(candidate,dict): candidate=list(candidate.values())
        if isinstance(candidate,list) and candidate and isinstance(candidate[0],dict):catalog=candidate;break
    except Exception: pass
if not catalog:
    # Illustrative subset of the genuine daily rank thresholds; the real
    # catalogue renderer, grouping, artwork fallback and progress are used.
    catalog=[dict(key='daily-'+k.lower(),label=k+' rank',description=f'Reach {n} Daily Team Points.',family='daily',family_label='Daily chess',category='ranks',category_label='Team ranks',icon=f'assets/images/ranks/{im}') for k,n,im in [('Pawn',10,'01_Pawn.png'),('Knight',20,'02_Knight.png'),('Bishop',50,'03_Bishop.png'),('Rook',100,'04_Rook.png'),('Queen',150,'05_Queen.png'),('King',250,'06_King.png')]]
# Coherent sample: 125 team points, 103 matches, 206 completed games.
earned_keys={'first-match','first-point','team-points-day-2','team-points-month-25','team-points-year-100','matches-10','matches-50','matches-100','games-100','wins-50','daily-pawn','daily-knight','daily-bishop','daily-rook','live-rank-pawn','live-rank-knight','tournament-first-medal','tournament-first-gold'}
earned=[{**a,'earned_at':'2026-10-12 00:00:00'} for a in catalog if a['key'] in earned_keys]
progress_values={'daily-queen':(125,150,'Team Points'),'matches-250':(103,250,'Matches'),'team-points-year-250':(125,250,'Team Points'),'team-points-day-5':(2,5,'Team Points'),'team-points-week-10':(7,10,'Team Points'),'team-points-month-50':(42,50,'Team Points')}
progress=[dict(key=a['key'],label=a['label'],current=cur,target=target,remaining=target-cur,progress_percent=round(100*cur/target,1),progress_metric=metric,criteria=a['description']) for a in catalog if a['key'] in progress_values for cur,target,metric in [progress_values[a['key']]]]
progress.sort(key=lambda c:-c['progress_percent'])
profile=dict(username=players[0],current_member=True,points=125,wins=110,draws=30,losses=66,matches=103,games=206,team_position=247,rank=rank,monthly=months,daily_career=dict(reconciled=True,monthly=months,milestones=[]),live=dict(points=250,rank_name='Live Knight',rank=dict(key='live-knight',name='Live Knight',framed_image='02_Live_Knight_150_points.png'),arenas=22,top3=3),live_career=dict(reconciled=True,monthly=[dict(month=x['month'],points=x['points']*2,cumulative_points=x['cumulative_points']*2) for x in months],milestones=[]),achievements=earned)
match_rows=[dict(match_id=5000000+i,name=n,opponent_name=o,opponent_slug=o.lower().replace(' ','-'),status=s,start_time=f'2026-12-{12+i:02d} 12:00:00',boards=b,our_score=p,their_score=q,result=res,competition_points=p if res else 0,duration_days=12 if res else None) for i,(n,o,s,b,p,q,res) in enumerate([('League round 2','Example Club','finished',20,23,17,'win'),('Friendly match','Board Friends','finished',15,15,15,'draw'),('Winter challenge','Daily Knights','in_progress',25,11,9,''),('Open daily challenge','Chess Companions','registered',11,0,0,'')])]
arena_rows=[dict(active=True,name=f'Example {control} arena',link=f'https://www.chess.com/play/arena/{i+1}',startAt=(now+timedelta(minutes=30+i*90)).isoformat(),durationMinutes=60,duration='1 hour',timeControl=control) for i,control in enumerate(['Rapid 10+0','Blitz 5+0','Bullet 1+0','Rapid 15+10'])]
ranking=[dict(rank=i+1,name=n,gold=g,silver=si,bronze=b,podiums=g+si+b,total=g+si+b,tournaments=8+i) for i,(n,g,si,b) in enumerate([(players[1],3,2,1),(players[2],2,2,0),(players[3],2,1,1),(players[4],1,2,2),(players[0],1,1,0)])]
settings=dict(enabled=True,title='Promote to King',lowerReference=20000,upperReference=150000)
with tempfile.TemporaryDirectory() as td:
    stub=Path(td)
    for d in ('api','server/widgets/public','server/widgets/src'):(stub/d).mkdir(parents=True)
    shutil.copyfile(ROOT/'server/widgets/public/embed.php',stub/'server/widgets/public/embed.php')
    (stub/'api/_common.php').write_text('<?php function root_dir(){return __DIR__;}')
    (stub/'server/widgets/src/WidgetConfigStore.php').write_text("<?php namespace P2K\\Widgets; class WidgetConfigStore { const IDS=['hall-of-fame','club-progress','trophy-spotlight']; function __construct(...$args){} function get($id){return ['enabled'=>true,'title'=>$id];}}")
    def php(path,q):
        return subprocess.check_output(['php','-r','$_GET=json_decode($argv[1],true); require $argv[2];',json.dumps(q),str(path)],text=True)
    with sync_playwright() as pw:
        browser=pw.chromium.launch(executable_path=os.environ.get('CHROMIUM') or shutil.which('chromium') or shutil.which('google-chrome'), headless=True,args=['--no-sandbox'])
        page=browser.new_page(viewport={'width':1550,'height':1000},color_scheme='dark',bypass_csp=True, reduced_motion='reduce')
        page.add_init_script('window.P2K_AUTH={mode:"real-oauth",getSession:()=>({username:"SamplePromoter"})};window.P2K_REAL_OAUTH_READY=Promise.resolve();')
        page.on('pageerror',lambda e: print('browser:',e,flush=True))
        def route(r):
            u=urlparse(r.request.url)
            if u.hostname!='ms4.test':return r.abort()
            p=u.path.lstrip('/');q={k:v[0] for k,v in parse_qs(u.query).items()}
            if p in ('','index.html','ui-v2.html'):return r.fulfill(content_type='text/html',body=HTML)
            if p=='server/widgets/public/embed.php':return r.fulfill(content_type='text/html',body=php(stub/p,q))
            if p=='server/events-showcase/public/embed-card.php':return r.fulfill(content_type='text/html',body=php(ROOT/p,q))
            if p.endswith('api.php') and '/widgets/' in p:
                return r.fulfill(json={'ok':True,'settings':settings,'rows':arena_leaders if q.get('kind')=='arena' else daily_leaders,'pagination':{'page':1,'total_rows':5,'total_pages':1}})
            if '/trophy-gallery/' in p and p.endswith('api.php'):
                return r.fulfill(json={'ok':True,'records':[dict(id='owl-2024-swiss4all',title='Club trophy',award_date='2024-12-01')]})
            if '/events-showcase/' in p and p.endswith('.php'):return r.fulfill(json={'ok':True,'arenas':arena_rows})
            if p.endswith('team-insights.php'):
                return r.fulfill(json={'ok':True,'data':{'graphs':{'scoreProgression':{'actual':[dict(date=(now-timedelta(days=89-i)).date().isoformat(),value=65000+i*620,points=65000+i*620) for i in range(90)]}}}})
            if p.endswith('player-profile.php'):return r.fulfill(json={'ok':True,'player':profile,'meta':{'achievement_total':len(catalog),'source':'Illustrative data'}})
            if p.endswith('achievements.php'):return r.fulfill(json={'ok':True,'catalog':catalog})
            if p.endswith('member-intelligence.php'):return r.fulfill(json={'ok':True,'player':{'member':{'achievement_progress':progress}}})
            if p.endswith('matches-insights.php'):return r.fulfill(json={'ok':True,'summary':{},'rows':match_rows,'pagination':{'page':1,'total_rows':len(match_rows),'total_pages':1}})
            if p.endswith('tournaments/public/browse.php'):return r.fulfill(json={'ok':True,'summary':{'total':32,'finished':24,'in_progress':8,'medalists':42},'years':[2026],'rows':ranking,'pagination':{'page':1,'total_rows':len(ranking),'total_pages':1},'player':{'gold':1,'silver':1,'bronze':0,'tournaments':[]}})
            if (ROOT/p).is_file():return r.fulfill(path=str(ROOT/p))
            if p.endswith('.php'):return r.fulfill(json={'ok':True})
            return r.abort()
        page.route('**/*',route)
        def script(path):page.add_script_tag(url='http://ms4.test/'+path)
        def visible(id):page.locator(id).evaluate('(el)=>{el.hidden=false}')
        page.goto('http://ms4.test/ui-v2.html?ui=v3')
        expect(page.locator('.pdr-card')).to_have_count(4)
        expect(page.locator('.dashboard-team-card')).to_be_hidden()
        page.evaluate("""() => {document.querySelectorAll('#dashboardPublicTabs button:not(#dashboardAdministrationTab)').forEach(b=>{b.hidden=false;b.disabled=false});document.getElementById('personalGuest').hidden=true;document.getElementById('personalMember').hidden=false;document.getElementById('personalModeToggle').hidden=false;const values={personalStatsTitle:'SamplePromoter',personalCurrentGames:'24 games',personalCurrentMatches:'in 12 matches',personalRegisteredMatches:'3 matches',personalPlayedGames:'206 games',personalPlayedMatches:'103 matches'};for(const [id,v] of Object.entries(values))document.getElementById(id).textContent=v;}""")
        script('assets/js/dashboard/personal-home.js')
        script('assets/js/dashboard/insights-controller.js')
        script('assets/js/pages/dashboard-hall.js')
        script('assets/js/shared/rank-ladder.js')
        script('assets/js/shared/data-table.js')
        script('assets/js/dashboard/my-space.js')
        page.evaluate('() => {'+RANKS+"""
          const esc=s=>String(s??'').replace(/[&<>"']/g,c=>({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]));
          const state={view:'public',publicPage:'dashboard',hallSubtab:'daily',insightsSubtab:'matches',matchesTableState:{page:1,filter:'all',sort:'start_time',direction:'desc'},playerPoints:null};
          const loadJSON=async u=>{const r=await fetch(u);return r.json()};
          const number=n=>Number.isFinite(Number(n))?Number(n).toLocaleString('en-GB'):'—';
          """+JS[JS.index('function cellWithSub('):JS.index('const escapeHTML =')]+"""
          const ctx={state,byId,setText,ranks,unrankedRank,rankThumbnailAsset,originalRankAsset,number,escapeHTML:esc,viewed:()=>'SamplePromoter',adminEntryUsername:s=>String(s||'').toLowerCase(),loadJSON,loadPublicCachedJSON:loadJSON,writeNavigationState:()=>{},showPublicPage:()=>{},selectHallSubtab:()=>{},formatDateOnly:s=>new Date(s).toLocaleDateString('en-GB'),formatRelative:()=> 'from stored records',challengeProgress:m=>m?.achievement_progress||[],cellWithSub,statusChip,matchRulesLabel:s=>s,matchTimeControlLabel:s=>s,nativeLink:()=>document.createElement('a')};
          const insights=P2K_DASHBOARD_MODULES.insights.create(ctx);window.insights=insights;Object.assign(ctx,insights);window.hall=P2K_CREATE_DASHBOARD_HALL(ctx);window.context=ctx;
          window.personal=P2K_DASHBOARD_MODULES.personalHome.create(ctx);window.fixtureState=state;
          window.guides=P2K_DASHBOARD_MODULES.mySpace.create({state,byId,enabled:true,authenticated:()=>true,identity:()=>'SamplePromoter',writeNavigationState:()=>{}});
        }""")
        page.evaluate('(p)=>{fixtureState.playerPoints=p;personal.renderDailyPersonalCard(p);guides.render(false)}',profile)
        for key,sel in [('arenas','.pc-arena-card'),('trophy','.p2kw-trophy-slot'),('progress','.p2kw-progress-chart'),('hall','.p2kw-hof-list')]:
            expect(page.frame_locator(f'[data-pdr-widget="{key}"]').locator(sel).first).to_be_visible(timeout=20000)
        expect(page.locator('#personalizedHome')).to_be_visible()
        expect(page.locator('#personalizedHome .p2k-challenge-row')).to_have_count(3)
        page.locator('.dashboard-primary-grid').screenshot(path=str(OUT/'dashboard/01-dashboard.png'))
        print('PASS genuine v3 fixed showcase: all four production widget renderers populated',flush=True)
        page.evaluate("""() => {document.querySelector('#publicDashboardPanel').hidden=true;document.querySelector('#hallOfFamePage').hidden=false;document.querySelectorAll('[data-hall-panel]').forEach(x=>x.hidden=x.dataset.hallPanel!=='daily');document.querySelectorAll('[data-hall-subtab]').forEach(x=>{x.classList.toggle('is-active',x.dataset.hallSubtab==='daily');x.setAttribute('aria-selected',String(x.dataset.hallSubtab==='daily'))});fixtureState.publicPage='hall';guides.render(false);document.querySelector('#hallStatus').hidden=true;const r=context.ranks.slice().reverse().map((x,i)=>({...x,members:i<5?2+i:17+i*8,top_member: ['BoardFriend','ExampleKnight','ChessCompanion','DailyPartner','GoldenPromoter'][i] || 'RankPromoter'+i,top_points:x.minimum+(i===0?250:25)}));const h={total_members:4900,ranks:r,leader:{username:'BoardFriend',points:10250}};hall.renderHallSummary(h);hall.renderHallRanks(h)}""")
        expect(page.locator('[data-member-guide="hall:daily"]')).to_be_visible()
        expect(page.locator('[data-member-guide="hall:live"]')).to_be_hidden()
        expect(page.locator('#hallRankGrid')).to_contain_text('Diamond King')
        bounds=page.locator('#hallOfFamePage').bounding_box()
        page.screenshot(path=str(OUT/'ms4/hall-daily.png'),clip={'x':bounds['x'],'y':bounds['y'],'width':bounds['width'],'height':min(bounds['height'],680)})
        page.evaluate('()=>insights.openUnifiedPlayerProfile("SamplePromoter")')
        expect(page.locator('.p2k-profile-overview')).to_be_visible()
        expect(page.locator('[data-tournament-medals]')).to_contain_text('2')
        expect(page.locator('.p2k-profile-rank-pair img')).to_have_count(2)
        page.wait_for_function("Array.from(document.querySelectorAll('.p2k-profile-rank-pair img')).every(img=>img.complete&&img.naturalWidth>0)")
        page.locator('.p2k-profile-overview').screenshot(path=str(OUT/'ms4/profile.png'))
        page.evaluate('()=>insights.closeInsightsModal()')
        page.evaluate('()=>insights.openAchievementCatalog("SamplePromoter")')
        expect(page.locator('.p2k-achievement-family').first).to_be_visible()
        page.locator('.p2k-achievement-family summary').first.click()
        expect(page.locator('.p2k-achievement-card').first).to_be_visible()
        page.locator('.p2k-profile-modal-card').screenshot(path=str(OUT/'ms4/achievements.png'))
        page.evaluate("""()=>{insights.closeInsightsModal();document.querySelector('#hallOfFamePage').hidden=true;document.querySelector('#teamInsightsPage').hidden=false;document.querySelectorAll('[data-insights-panel]').forEach(x=>x.hidden=x.dataset.insightsPanel!=='matches');fixtureState.publicPage='insights';guides.render(false)}""")
        page.evaluate('()=>insights.loadMatchInsights()')
        page.locator('#matchesDataTable').scroll_into_view_if_needed()
        expect(page.locator('#matchesDataTable tbody')).to_contain_text('League round 2',timeout=20000)
        page.locator('.p2k-table-card').filter(has=page.locator('#matchesDataTable')).screenshot(path=str(OUT/'ms4/matches.png'))
        page.evaluate("""()=>{document.querySelector('#teamInsightsPage').hidden=true;document.querySelector('#hallOfFamePage').hidden=false;document.querySelectorAll('[data-hall-panel]').forEach(x=>x.hidden=x.dataset.hallPanel!=='tournaments');document.querySelectorAll('[data-hall-subtab]').forEach(x=>x.classList.toggle('is-active',x.dataset.hallSubtab==='tournaments'));fixtureState.publicPage='hall';fixtureState.hallSubtab='tournaments';guides.render(false);document.querySelector('#tournamentsFrame').src='Tournaments.html?embedded=1&panel=ranking';document.querySelector('#tournamentsFrame').style.height='650px';window.scrollTo(0,0)}""")
        expect(page.frame_locator('#tournamentsFrame').locator('#rBody')).to_contain_text('SamplePromoter')
        page.locator('#hallOfFamePage').screenshot(path=str(OUT/'ms4/tournaments.png'))
        page.evaluate("""()=>{document.querySelector('#hallOfFamePage').hidden=true;fixtureState.publicPage='my-space';fixtureState.mySpaceSubtab='guides';guides.render(true);window.scrollTo(0,0)}""")
        expect(page.locator('.my-space-guide-row')).to_have_count(10)
        expect(page.locator('.my-space-guides')).to_be_visible()
        page.locator('.my-space-guides').screenshot(path=str(OUT/'review/guide-catalogue.png'))
        page.set_viewport_size({'width':390,'height':844})
        assert page.locator('#mySpacePage').evaluate('(el)=>el.scrollWidth<=el.clientWidth+1')
        page.locator('.my-space-guides').screenshot(path=str(OUT/'review/guide-catalogue-mobile.png'))
        browser.close()
        print('PASS MS4: hall ranks, profile, achievement catalogue, match table, tournament ranking')
