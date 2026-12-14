#!/usr/bin/env python3
"""Exercise actual unified profile and native chart in a network-isolated browser."""
import json,os,re,sys
from pathlib import Path
from playwright.sync_api import sync_playwright
ROOT=Path(__file__).resolve().parents[1]
fixture=json.loads(Path(sys.argv[1]).read_text())
# Use distinct start years and trailing inactive months in the actual profile.
daily=fixture["player"]["daily_career"]
daily["monthly"]=[{"month":"2024-12","points":0,"cumulative_points":0}]+daily["monthly"]
# Fill intervening months, then current-period inactivity.
daily["monthly"]=[daily["monthly"][0]]+[{"month":f"2025-{i:02}","points":0,"cumulative_points":0} for i in range(1,13)]+daily["monthly"][1:]
for key in ("daily_career","live_career"):
    rows=fixture["player"][key]["monthly"]
    rows.append({"month":"2026-04","points":0,"cumulative_points":rows[-1]["cumulative_points"]})
recap=(ROOT/"assets/js/pages/personal-recap.js").read_text()
chart=(ROOT/"assets/js/pages/dashboard-insights-charts.js").read_text()
controller=(ROOT/"assets/js/dashboard/insights-controller.js").read_text()
def piece(src):
    start=src.index("function rankPiece(m){")
    end=src.index("\n}",start)+2
    return src[start:end]
assert piece(recap)==piece(chart),"Rank silhouettes must be identical to PYR recap"
css=(ROOT/"assets/css/dashboard-v2.css").read_text()
with sync_playwright() as pw:
    with pw.chromium.launch(args=["--no-sandbox"],**({"executable_path":os.environ["VWE_CHROMIUM_EXECUTABLE"]} if os.environ.get("VWE_CHROMIUM_EXECUTABLE") else {})) as browser:
        for width,touch in [(320,True),(390,True),(1024,False)]:
            page=browser.new_page(viewport={"width":width,"height":800},has_touch=touch,is_mobile=touch)
            errors=[];page.on("pageerror",lambda e:errors.append(str(e)))
            def route(r):
                path=r.request.url.split("?",1)[0].removeprefix("https://career.test")
                if path.startswith("/assets/images/"):
                    f=ROOT/path.lstrip("/")
                    if f.is_file():r.fulfill(path=f)
                    else:r.abort()
                elif path=="/":
                    r.fulfill(body='<meta name="viewport" content="width=device-width,initial-scale=1"><style>'+css+'</style><div id="insightsDetailModal" hidden><div class="p2k-profile-modal-card"><button id="insightsDetailClose">Close</button><div id="insightsDetailEyebrow"></div><div id="insightsDetailTitle"></div><div id="insightsDetailSubtitle"></div><div id="insightsDetailBody"></div></div></div>',content_type="text/html")
                else:r.abort()
            page.route("**/*",route);page.goto("https://career.test/")
            page.add_script_tag(content=chart);page.add_script_tag(content=controller)
            page.evaluate("""fixture=>{
                const byId=id=>document.getElementById(id),escapeHTML=s=>String(s??'').replace(/[&<>"']/g,c=>({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c])),number=n=>String(Number(n||0));
                const charts=window.P2K_CREATE_INSIGHTS_CHARTS({byId,number,escapeHTML});
                window.P2K_DASHBOARD_INSIGHTS={renderNativeBarLine:charts.renderNativeBarLine};
                const setText=(id,text)=>{if(byId(id))byId(id).textContent=text};
                window.testProfile=window.P2K_DASHBOARD_MODULES.insights.create({state:{},byId,escapeHTML,number,setText,
                    loadPublicCachedJSON:async url=>String(url).includes('player-profile.php')?fixture:{},
                    originalRankAsset:p=>'/assets/images/ranks/'+p,formatDateOnly:s=>String(s).slice(0,10),formatRelative:s=>String(s),challengeProgress:()=>[]});
                window.testCharts=charts;
                return window.testProfile.openUnifiedPlayerProfile('alpha');
            }""",fixture)
            daily=page.locator('[id^="playerCareer-daily-"]');live=page.locator('[id^="playerCareer-live-"]')
            daily.locator('svg').wait_for();live.locator('svg').wait_for()
            for graph,first,count in [(daily,"2024-12",17),(live,"2026-01",4)]:
                line=graph.locator("path.p2k-chart-line").get_attribute("d")
                assert " H" not in line and " V" not in line and line.count(" L")==count,line
                assert first in graph.locator("svg").text_content()
            assert daily.locator('.p2k-career-rank-marker').count()==1
            assert live.locator('.p2k-career-rank-marker').count()==2
            assert live.locator('svg image').count()==0 and daily.locator('svg image').count()==0
            knight=live.locator('[data-rank-key="live-rank-knight"]');knight.scroll_into_view_if_needed()
            if touch:knight.tap()
            else:knight.hover()
            tip=live.locator('.p2k-chart-tooltip')
            tip.wait_for(state="visible")
            assert 'Live Knight' in tip.inner_text() and '150' in tip.inner_text() and '158' in tip.inner_text() and '2026-03-15' in tip.inner_text()
            assert tip.locator('img').get_attribute('src').endswith('02_Live_Knight_150_points.png')
            if touch:page.locator('#insightsDetailTitle').tap()
            else:page.locator('#insightsDetailTitle').hover()
            # Verify daily badge on keyboard as well.
            pawn=daily.locator('[data-rank-key="daily-pawn"]');pawn.scroll_into_view_if_needed();pawn.focus()
            assert 'Threshold: 10 points' in daily.locator('.p2k-chart-tooltip').inner_text()
            pawn.press('Escape');assert not daily.locator('.p2k-chart-tooltip').is_visible()
            # Stress a narrow chart: all 16 career ranks on the same day/score.
            page.evaluate("""()=>{
                const h=document.createElement('div');h.id='playerCareer-stress';h.className='p2k-native-chart';h.style.width='min(100%, 300px)';document.getElementById('insightsDetailBody').appendChild(h);
                const ms=Array.from({length:16},(_,i)=>({key:'stress-'+i,name:i%2?'King':'Knight',minimum:i+1,points:100,at:'2026-01-10 12:00:00',date:'2026-01-10'}));
                window.testCharts.renderNativeBarLine(h.id,[{month:'2026-01',points:100,cumulative_points:100}],{history:[{at:'2026-01-10 12:00:00',points:100}],milestones:ms});
            }""")
            stress=page.locator('#playerCareer-stress .p2k-career-rank-marker')
            assert stress.count()==16
            circles=stress.locator('circle').evaluate_all("es=>es.map(e=>[+e.getAttribute('cx'),+e.getAttribute('cy'),+e.getAttribute('r')])")
            for i,(x,y,r) in enumerate(circles):
                for a,b,q in circles[:i]:assert (x-a)**2+(y-b)**2>=(r+q)**2-.01
            assert not errors,errors
            # Reset retains markers and chart data.
            page.locator('[data-career-reset]').first.click()
            assert daily.locator('.p2k-career-rank-marker').count()==1
            print('PASS actual unified profile dual charts, same recap pieces, hover/touch/keyboard badge and clustered markers',width,flush=True)
            page.close()
