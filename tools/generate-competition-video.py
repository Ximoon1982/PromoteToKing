#!/usr/bin/env python3
"""Render real Showcase cards with a frozen UTC snapshot, deterministic logo timing and crossfades."""
import importlib.util, io, json, os, subprocess, tempfile, time
from pathlib import Path
from urllib.parse import urlparse
from PIL import Image
from playwright.sync_api import sync_playwright
ROOT="https://www.promotetoking.org"
URL=ROOT+"/server/events-showcase/public/embed-card.php?theme=dark&via=competition"
CONFIG=ROOT+"/server/widgets/public/api.php?action=config&widget=competition"
W,H=260,640
FPS=25
LIMIT=2_000_000
OUT=Path(os.environ.get("VWE_OUTPUT","dist/competition.mp4"))
spec=importlib.util.spec_from_file_location("progress_video",Path(__file__).with_name("generate-club-progress-video.py"))
anim=importlib.util.module_from_spec(spec);spec.loader.exec_module(anim)
CSS="""
html,body{background:#262421!important}
.pc-page{height:auto}
.pc-widget{gap:7px}
.pc-links,.pc-tabs,.pc-footer{display:none!important}
.pc-video-head{border:1px solid var(--pc-border);border-radius:10px;background:#211e1b;color:var(--pc-gold);font-size:13px;font-weight:900;padding:8px;margin-bottom:1px}
.pc-video-footer{font-size:9px;color:var(--pc-muted);text-align:center;line-height:1.3;padding:3px 0}
.pc-grid{align-items:stretch}
.pc-card{min-height:120px}
.pc-arena-card .pc-arena-start-line{color:var(--pc-gold)}
.pc-arena-card .pc-badge.upcoming{color:var(--pc-gold)}
.pc-match-card .pc-visual:has(.pc-priority) .pc-badge{display:block;max-width:calc(100% - 60px)}
"""
def render():
    started=time.monotonic();OUT.parent.mkdir(parents=True,exist_ok=True)
    with tempfile.TemporaryDirectory() as tmp,sync_playwright() as pw:
        d=Path(tmp);browser=pw.chromium.launch(args=["--no-sandbox"])
        context=browser.new_context(viewport={"width":W,"height":H},device_scale_factor=2,color_scheme="dark",timezone_id="UTC",reduced_motion="reduce")
        config=context.request.get(CONFIG,timeout=30000)
        if not config.ok or not config.json().get("settings",{}).get("enabled"):raise RuntimeError("Competition is not published")
        title=config.json()["settings"].get("title") or "Competition"
        page=context.new_page()
        page.route("**/traffic-analytics.js*",lambda route:route.abort())
        def patch(route):
            res=route.fetch();html=res.text()
            # Change only the isolated rendering page, never the served widget.
            replacements={
                "const arenaLimit=2;":"const arenaLimit=4;",
                "window.setInterval(tickArenaClock,1000);":"""window.vweSelect=async category=>{await selectFilter(category);await hydrateMissingLogos(category);renderDaily();return visibleMatches(category).map(m=>({id:m.matchId,name:m.name,opponent:m.opponentName,need:m.recruitment?.count??null,detail:!!m.detail,startTime:m.startTime}))};""",
                "count=Number.isFinite(Number(match.recruitment?.count))?Number(match.recruitment.count):null":"count=match.recruitment?.count!=null&&Number.isFinite(Number(match.recruitment.count))?Number(match.recruitment.count):null"
            }
            for old,new in replacements.items():
                if html.count(old)!=1:raise RuntimeError("Showcase source changed: "+old)
                html=html.replace(old,new)
            route.fulfill(response=res,body=html)
        page.route(URL,patch)
        page.goto(URL,wait_until="domcontentloaded",timeout=60000)
        page.wait_for_function("()=>document.documentElement.dataset.p2kwLoadState==='live' && typeof window.vweSelect==='function'",timeout=90000)
        page.evaluate("document.fonts.ready")
        page.add_style_tag(content=CSS)
        snapshot=time.strftime("%d %b %H:%M UTC",time.gmtime())
        arenas=page.evaluate("""({title,stamp})=>{
          const widget=document.querySelector('.pc-widget'),head=document.createElement('header');
          head.className='pc-video-head';head.textContent=title;widget.prepend(head);
          const footer=document.createElement('div');footer.className='pc-video-footer';footer.textContent='Updated '+stamp+' · All times UTC';widget.append(footer);
          const cards=[...document.querySelectorAll('.pc-arena-card')];
          const fmt=new Intl.DateTimeFormat('en-GB',{day:'numeric',month:'short',hour:'2-digit',minute:'2-digit',hour12:false,timeZone:'UTC'});
          return cards.map(c=>{
            const start=Number(c.dataset.arenaStart),end=Number(c.dataset.arenaEnd);
            const badge=c.querySelector('[data-arena-status]');badge.textContent='Scheduled';badge.className='pc-badge upcoming';
            const live=c.querySelector('[data-arena-live]');live.textContent=fmt.format(new Date(start)).replace(',',' ·');live.className='pc-arena-start-line upcoming';
            return {url:c.href,start_utc:new Date(start).toISOString(),end_utc:new Date(end).toISOString(),text:live.textContent};
          });
        }""",{"title":title,"stamp":snapshot})
        assert len(arenas)<=4
        phases={}
        for category in ("league","friendly"):
            print("Hydrating "+category+" matches",flush=True)
            data=page.evaluate("(category)=>window.vweSelect(category)",category)
            # Do not keep a previous day's started match if enrichment is unavailable.
            page.evaluate("""rows=>{document.querySelectorAll('.pc-match-card').forEach((c,i)=>{const m=rows[i];if(m?.startTime&&m.startTime*1000<=Date.now())c.remove()});const host=document.querySelector('[data-daily]');if(!host.querySelector('.pc-card'))host.innerHTML='<div class="pc-empty">No open priority match in this category.</div>'}""",data)
            data=[m for m in data if not m.get("startTime") or m["startTime"]*1000>time.time()*1000]
            page.evaluate("""cat=>{document.querySelector('[data-daily]').closest('.pc-section').querySelector('.pc-title').textContent=cat==='league'?'⚔️ League Matches ⚔️':'⚔️ Friendly Matches ⚔️'}""",category)
            # Explicitly wait for each image, using the existing logo fallback
            # if a public remote logo fails to decode.
            page.evaluate("""async()=>{await Promise.all([...document.querySelectorAll('[data-daily] img.pc-club-logo')].map(async e=>{try{await e.decode()}catch{const f=document.createElement('div');f.className='pc-logo-fallback';f.textContent=(e.alt||'?').replace(/ club logo$/,'').split(/\\s+/).slice(0,2).map(x=>x[0]||'').join('').toUpperCase()||'?';e.replaceWith(f)}}))}""")
            phase=page.evaluate("""()=>{const host=document.querySelector('[data-daily]');host.querySelectorAll('img').forEach(e=>e.dataset.vweSource=e.currentSrc||e.src);return {html:host.innerHTML,urls:[...host.querySelectorAll('img')].map(e=>e.dataset.vweSource),count:host.querySelectorAll('.pc-card').length,height:host.getBoundingClientRect().height}}""")
            assert phase["count"]==len(data)<=4,(phase["count"],data)
            phase["matches"]=data;phases[category]=phase
            print(f"{category}: {phase['count']} cards",flush=True)
        cats=[c for c in phases if phases[c]["count"]]
        if not cats:cats=["league"]
        # Keep the two category grids the same height so only their content
        # and heading fade. The arena area and freshness footer never move.
        grid_height=max(phases[c]["height"] for c in cats)
        page.locator("[data-daily]").evaluate("(e,h)=>{e.style.minHeight=h+'px';e.style.alignContent='start'}",grid_height)
        def select(cat):
            page.evaluate("""({html,cat})=>{const e=document.querySelector('[data-daily]');e.innerHTML=html;e.closest('.pc-section').querySelector('.pc-title').textContent=cat==='league'?'⚔️ League Matches ⚔️':'⚔️ Friendly Matches ⚔️'}""",{"html":phases[cat]["html"],"cat":cat})
        def layout():
            return page.locator(".pc-page").evaluate("""e=>({height:e.getBoundingClientRect().height,width:e.getBoundingClientRect().width,scrollWidth:e.scrollWidth,footer:e.querySelector('.pc-video-footer').getBoundingClientRect().bottom})""")
        def check(l):
            if l["height"]>H+0.5 or l["width"]>W or l["scrollWidth"]>W:raise RuntimeError("Clipped competition widget: "+str(l))
        # Stress the full 4+4 capacity even if the club has fewer real events.
        # These copies never enter the exported screenshots or video.
        select(cats[0])
        before=page.evaluate("""()=>{const a=document.querySelector('[data-arenas]'),m=document.querySelector('[data-daily]');const orig=[a.innerHTML,m.innerHTML];for(const g of [a,m]){let c=g.querySelector('.pc-card');if(!c){c=document.createElement('div');c.className='pc-card';c.innerHTML='<div class="pc-visual"></div><div class="pc-info"><div class="pc-primary">5 Dec · 20:00</div><div class="pc-secondary">60 min · 10+0</div></div>'}g.replaceChildren(...Array.from({length:4},()=>c.cloneNode(true)))}return orig}""")
        stress=layout();check(stress)
        page.evaluate("""([a,m])=>{document.querySelector('[data-arenas]').innerHTML=a;document.querySelector('[data-daily]').innerHTML=m}""",before)
        assets={};fixed={}
        for url in dict.fromkeys(u for c in cats for u in phases[c]["urls"]):
            p=urlparse(url)
            if p.scheme!="https" or p.hostname not in ("www.promotetoking.org","images.chesscomfiles.com","www.chess.com","chess.com"):
                raise RuntimeError("Unexpected logo host: "+str(p.hostname))
            response=context.request.get(url,timeout=25000,max_redirects=0)
            if not response.ok:raise RuntimeError("Logo fetch failed: "+url)
            raw=response.body()
            if len(raw)>8_000_000:raise RuntimeError("Logo exceeds 8 MB")
            a=anim.decode(raw)
            if a:assets[url]=a
            else:fixed[url]=anim.png(Image.open(io.BytesIO(raw)).convert("RGBA"))
        print(f"Detected {len(assets)} animated logos; {len(fixed)} static logos",flush=True)
        if len(cats)==2:frames=375
        elif assets:frames=max(25,min(375,round(anim.cycle(list(assets.values()))/40)))
        else:frames=50
        def plan(f):
            if len(cats)==1:return cats[0],None,0
            if f<175:return cats[0],None,0
            if f<187:return cats[0],cats[1],(f-174)/12
            if f<362:return cats[1],None,0
            return cats[1],cats[0],(f-361)/13
        def encode(step,crf):
            memo={};current=None
            candidate=d/"video.mp4"
            proc=subprocess.Popen(["ffmpeg","-v","error","-y","-f","rawvideo","-pix_fmt","rgb24","-s",f"{W*2}x{H*2}","-r",str(FPS),"-i","-","-c:v","libx264","-preset","medium","-crf",str(crf),"-pix_fmt","yuv420p","-an","-movflags","+faststart",str(candidate)],stdin=subprocess.PIPE)
            def capture(cat,f):
                nonlocal current
                t=(f//step)*step*40
                urls=phases[cat]["urls"]
                key=(cat,tuple(anim.state(assets[u],t) for u in urls if u in assets))
                if key in memo:return Image.open(memo[key]).convert("RGB")
                if current!=cat:select(cat);current=cat
                mapping={u:assets[u][0][anim.state(assets[u],t)] if u in assets else fixed[u] for u in urls}
                page.evaluate("""async mapping=>{const imgs=[...document.querySelectorAll('[data-daily] img')];await Promise.all(imgs.map(async e=>{e.src=mapping[e.dataset.vweSource];e.removeAttribute('srcset');await e.decode()}));await new Promise(r=>requestAnimationFrame(()=>requestAnimationFrame(r)))}""",mapping)
                check(layout())
                path=d/f"state-{step}-{len(memo):04}.png";page.screenshot(path=str(path),animations="allow",omit_background=False)
                memo[key]=path
                return Image.open(path).convert("RGB")
            try:
                for f in range(frames):
                    a,b,alpha=plan(f);im=capture(a,f)
                    if b:im=Image.blend(im,capture(b,f),alpha)
                    proc.stdin.write(im.tobytes())
                    if f%75==0 or f==frames-1:print(f"Encoded {f+1}/{frames} frames · {len(memo)} rendered states",flush=True)
            finally:proc.stdin.close()
            if proc.wait()!=0:raise RuntimeError("FFmpeg failed")
            return candidate,len(memo)
        for step,crf in ((1,19),(2,21),(3,23),(5,25)):
            candidate,unique=encode(step,crf)
            if candidate.stat().st_size<=LIMIT:break
        else:raise RuntimeError("Competition MP4 exceeds 2 MB")
        info=json.loads(subprocess.check_output(["ffprobe","-v","error","-show_streams","-show_format","-of","json",str(candidate)]))
        streams=info["streams"];assert len(streams)==1 and streams[0]["codec_name"]=="h264" and (streams[0]["width"],streams[0]["height"])==(W*2,H*2)
        assert abs(float(info["format"]["duration"])-frames/FPS)<.05
        OUT.write_bytes(candidate.read_bytes())
        for cat in cats:
            select(cat)
            page.evaluate("""async m=>{for(const e of document.querySelectorAll('[data-daily] img')){e.src=m[e.dataset.vweSource];await e.decode()}}""",{u:assets[u][0][0] if u in assets else fixed[u] for u in phases[cat]["urls"]})
            page.screenshot(path=str(OUT.parent/f"competition-{cat}.png"),animations="allow")
        meta={"bytes":OUT.stat().st_size,"duration_seconds":frames/FPS,"width":W*2,"height":H*2,"animated_logos":len(assets),"static_logos":len(fixed),"rendered_states":unique,"sampling_ms":step*40,"arenas":arenas,"phases":{c:phases[c]["matches"] for c in cats},"stress_layout":stress,"generation_seconds":round(time.monotonic()-started,2),"generated_at_utc":snapshot}
        OUT.with_suffix(".json").write_text(json.dumps(meta,indent=2,ensure_ascii=False)+"\n")
        print(json.dumps(meta,ensure_ascii=False),flush=True)
        browser.close()
if __name__=="__main__":render()
