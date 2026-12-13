#!/usr/bin/env python3
"""Real published Trophy Spotlight, three newest, seamless half-second crossfades."""
import hashlib, json, os, subprocess, tempfile, time
from pathlib import Path
from PIL import Image
from playwright.sync_api import sync_playwright
ROOT="https://www.promotetoking.org"
URL=ROOT+"/server/widgets/public/embed.php?widget=trophy-spotlight&theme=dark"
API=ROOT+"/server/trophy-gallery/public/api.php?action=list"
W,H=260,380
FPS=25
HOLD=112 # 4.48 seconds
FADE=13 # .52 seconds; 125 frames per trophy, 15 seconds for 3
LIMIT=2_000_000
OUT=Path(os.environ.get("VWE_OUTPUT","dist/trophy-spotlight.mp4"))

def run():
    start=time.monotonic();OUT.parent.mkdir(parents=True,exist_ok=True)
    with tempfile.TemporaryDirectory() as tmp,sync_playwright() as pw:
        d=Path(tmp);browser=pw.chromium.launch(args=["--no-sandbox"], **({"executable_path": os.environ["VWE_CHROMIUM_EXECUTABLE"]} if os.environ.get("VWE_CHROMIUM_EXECUTABLE") else {}))
        context=browser.new_context(viewport={"width":W,"height":H},device_scale_factor=2,color_scheme="dark",reduced_motion="reduce")
        response=context.request.get(API,timeout=30000)
        if not response.ok:raise RuntimeError("Public trophy catalogue unavailable")
        catalogue=response.json()
        rows=catalogue.get("records",[])
        # API already sorts descending by award date, title, then ID. Preserve
        # exact server tie-breaking and use only the public catalogue.
        if not catalogue.get("ok") or not rows:raise RuntimeError("No published trophies")
        selected=rows[:3]
        assert all((selected[i].get("award_date") or "") >= (selected[i+1].get("award_date") or "") for i in range(len(selected)-1))
        print("Selected trophies:",json.dumps([{"id":r["id"],"title":r["title"],"award_date":r.get("award_date")} for r in selected]),flush=True)
        page=context.new_page()
        page.route("**/traffic-analytics.js*",lambda route:route.abort())
        def trophy_route(route):
            route.fulfill(json={**catalogue,"records":selected})
        def config_route(route):
            res=route.fetch()
            data=res.json()
            if not res.ok or not data.get("settings",{}).get("enabled"):raise RuntimeError("Trophy Spotlight not published")
            data["settings"]["mode"]="latest"
            route.fulfill(response=res,json=data)
        page.route("**/server/trophy-gallery/public/api.php?action=list",trophy_route)
        page.route("**/server/widgets/public/api.php?action=config&widget=trophy-spotlight",config_route)
        page.goto(URL,wait_until="domcontentloaded",timeout=60000)
        page.wait_for_function("""() => document.querySelector('.p2kw-trophy-name') && document.querySelector('#p2kwStatus')?.textContent.trim()==='LIVE'""",timeout=60000)
        page.evaluate("document.fonts.ready")
        page.add_style_tag(content="""html{background:#262421}
          #p2kwStatus,.p2kw-toolbar{display:none!important}
          #p2kwContent{display:flex;flex-direction:column;overflow:hidden!important}
          #p2kwContent>.p2kw-label,#p2kwContent>.p2kw-trophy-name,#p2kwContent>.p2kw-small,#p2kwContent>.p2kw-center:last-child{flex:0 0 auto}
          #p2kwContent>.p2kw-trophy{flex:1 1 auto;min-height:0;aspect-ratio:auto;margin:5px 0}
          #p2kwContent>.p2kw-trophy img{width:100%;height:100%;object-fit:contain}
          """)
        shots=[];artwork=[]
        for i,row in enumerate(selected):
            if i:page.locator("[data-next]").evaluate("(el)=>el.click()")
            title=page.locator(".p2kw-trophy-name").inner_text()
            if title!=(row.get("title") or row.get("competition") or "Trophy"):raise RuntimeError("Unexpected trophy "+title)
            # Let the existing image fallback chain finish before capture.
            page.wait_for_function("""() => {const e=document.querySelector('[data-trophy-image]');return e&&e.complete&&e.naturalWidth>0}""",timeout=25000)
            img=page.locator("[data-trophy-image]")
            img.evaluate("async e=>{await e.decode()}")
            src=img.get_attribute("src")
            # Obtain actual displayed bytes through the browser; record animation
            # status. Static trophies are the POC scope; reject animated artwork
            # rather than silently freezing it.
            response=context.request.get(src,timeout=20000)
            if not response.ok:raise RuntimeError("Artwork unavailable")
            import io
            asset=Image.open(io.BytesIO(response.body()))
            if getattr(asset,"n_frames",1)>1:raise RuntimeError("Animated trophy artwork requires animation extension: "+row["id"])
            artwork.append(hashlib.sha256(response.body()).hexdigest())
            page.evaluate("""() => {const a=document.querySelector('#p2kwContent .p2kw-action');if(a){a.textContent='View trophy gallery ↗';a.href='/trophies/'}else{const d=document.createElement('div');d.className='p2kw-center';d.innerHTML='<a class="p2kw-action" href="/trophies/">View trophy gallery ↗</a>';document.querySelector('#p2kwContent').append(d)}}""")
            page.evaluate("()=>new Promise(r=>requestAnimationFrame(()=>requestAnimationFrame(r)))")
            layout=page.locator("#p2kwContent").evaluate("""e=>({height:e.clientHeight,scroll:e.scrollHeight,art:e.querySelector('.p2kw-trophy').getBoundingClientRect().height,cta:e.lastElementChild.getBoundingClientRect().bottom,panel:e.getBoundingClientRect().bottom})""")
            if layout["scroll"]>layout["height"]+1 or layout["cta"]>layout["panel"]+1 or layout["art"]<200:raise RuntimeError("Widget clipped: "+str(layout))
            png=d/f"trophy{i+1}.png";page.screenshot(path=str(png),animations="allow",omit_background=False)
            shots.append(Image.open(png).convert("RGB"));print(f"Rendered {i+1}/{len(selected)}: {title}; layout {layout}",flush=True)
        browser.close()
        # Crossfade only where necessary. Start on a fully visible trophy,
        # end on the same trophy for a seamless loop.
        for crf in (19,21,23):
            candidate=d/"video.mp4"
            proc=subprocess.Popen(["ffmpeg","-v","error","-y","-f","rawvideo","-pix_fmt","rgb24","-s",f"{W*2}x{H*2}","-r",str(FPS),"-i","-","-vf","scale=out_color_matrix=bt709:out_range=tv,format=yuv420p,setparams=range=limited:color_primaries=bt709:color_trc=bt709:colorspace=bt709","-colorspace","bt709","-color_primaries","bt709","-color_trc","bt709","-color_range","tv","-c:v","libx264","-preset","medium","-crf",str(crf),"-pix_fmt","yuv420p","-an","-movflags","+faststart",str(candidate)],stdin=subprocess.PIPE)
            try:
                for i,img in enumerate(shots):
                    for _ in range(HOLD):proc.stdin.write(img.tobytes())
                    for f in range(1,FADE+1):proc.stdin.write(Image.blend(img,shots[(i+1)%len(shots)],f/FADE).tobytes())
            finally:proc.stdin.close()
            if proc.wait()!=0:raise RuntimeError("ffmpeg failed")
            if candidate.stat().st_size<=LIMIT:break
        else:raise RuntimeError("Video exceeds 2 MB")
        info=json.loads(subprocess.check_output(["ffprobe","-v","error","-show_streams","-show_format","-of","json",str(candidate)]))
        streams=info["streams"];assert len(streams)==1 and streams[0]["codec_name"]=="h264" and (streams[0]["width"],streams[0]["height"])==(W*2,H*2)
        assert abs(float(info["format"]["duration"])-len(shots)*5)<.05
        OUT.write_bytes(candidate.read_bytes())
        meta={"bytes":OUT.stat().st_size,"duration_seconds":len(shots)*5,"trophies":[{"id":r["id"],"title":r["title"],"award_date":r.get("award_date"),"art_sha256":sha} for r,sha in zip(selected,artwork)],"width":W*2,"height":H*2,"fade_seconds":FADE/FPS,"generation_seconds":round(time.monotonic()-start,2),"theme":"dark","generated_at_utc":time.strftime("%Y-%m-%dT%H:%M:%SZ",time.gmtime())}
        OUT.with_suffix(".json").write_text(json.dumps(meta,indent=2)+"\n")
        for i in range(len(shots)):
            (OUT.parent/f"trophy-{i+1}.png").write_bytes((d/f"trophy{i+1}.png").read_bytes())
        print(json.dumps(meta),flush=True)
if __name__=="__main__":run()
