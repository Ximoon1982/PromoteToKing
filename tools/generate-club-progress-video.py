#!/usr/bin/env python3
"""Render the existing public widget with deterministic animated image timing."""
import base64, bisect, io, json, math, os, subprocess, tempfile, time
from pathlib import Path
from urllib.parse import urlparse
from PIL import Image
from playwright.sync_api import sync_playwright
URL="https://www.promotetoking.org/server/widgets/public/embed.php?widget=club-progress&theme=dark"
LIMIT=2_000_000
MAX_MS=15000
OUT=Path(os.environ.get("VWE_OUTPUT","dist/club-progress.mp4"))
def png(frame):
    buf=io.BytesIO()
    frame.save(buf,format="PNG")
    return "data:image/png;base64,"+base64.b64encode(buf.getvalue()).decode()
def decode(raw):
    im=Image.open(io.BytesIO(raw))
    if getattr(im,"n_frames",1)<=1:return None
    if im.n_frames>1000:raise ValueError("Animated asset exceeds 1000 frames")
    loop=im.info.get("loop",None)
    images=[]; ends=[]; total=0
    for i in range(im.n_frames):
        im.seek(i)
        total+=max(20,int(im.info.get("duration",100) or 100))
        images.append(png(im.convert("RGBA")))
        ends.append(total)
    return images,ends,total,loop
def state(asset,t):
    images,ends,total,loop=asset
    if loop is None and t>=total:return len(images)-1
    if loop not in (None,0) and t>=total*(loop+1):return len(images)-1
    return min(len(images)-1,bisect.bisect_right(ends,t%total))
def cycle(assets):
    if not assets:return 1000
    repeating=[a[2] for a in assets if a[3]==0]
    finite=[a[2]*(1+(a[3] or 0)) for a in assets if a[3]!=0]
    d=math.lcm(*repeating) if repeating else 0
    if finite:
        d=max(d,max(finite))
        if repeating:
            common=math.lcm(*repeating)
            d=((d+common-1)//common)*common
    return min(MAX_MS,max(1000,d))
def timeline(assets,duration,step):
    # At most 25 visual changes per second. Consecutive identical states merge.
    result=[]
    for t in range(0,duration,step):
        s=tuple(state(a,t) for a in assets)
        if not result or s!=result[-1][1]:result.append((t,s))
    return result
def run():
    started=time.monotonic();OUT.parent.mkdir(parents=True,exist_ok=True)
    with tempfile.TemporaryDirectory() as tmp,sync_playwright() as pw:
        d=Path(tmp);browser=pw.chromium.launch(args=["--no-sandbox"], **({"executable_path": os.environ["VWE_CHROMIUM_EXECUTABLE"]} if os.environ.get("VWE_CHROMIUM_EXECUTABLE") else {}))
        context=browser.new_context(viewport={"width":260,"height":290},device_scale_factor=2,color_scheme="dark",reduced_motion="reduce")
        page=context.new_page()
        page.route("**/traffic-analytics.js*",lambda route:route.abort())
        page.goto(URL,wait_until="domcontentloaded",timeout=60000)
        page.wait_for_function("""() => document.querySelector('.p2kw-progress-chart') && ['LIVE','LPPM stale','Manual fallback'].includes(document.querySelector('#p2kwStatus')?.textContent.trim())""",timeout=90000)
        page.evaluate("document.fonts.ready")
        # A cached snapshot must not falsely claim to be LIVE. Preserve the
        # existing header layout and use a timestamp as the freshness indicator.
        page.evaluate("""stamp=>{const el=document.querySelector('#p2kwStatus');el.textContent=(el.textContent.trim()==='LIVE'?'':el.textContent.trim()+' · ')+stamp;document.documentElement.style.backgroundColor='#262421'}""",time.strftime("%H:%M UTC",time.gmtime()))
        urls=page.locator(".p2kw-progress-chart image").evaluate_all("""els=>els.map(e=>new URL(e.getAttribute('href')||e.getAttributeNS('http://www.w3.org/1999/xlink','href'),location.href).href)""")
        animated={};fixed={}
        for url in dict.fromkeys(urls):
            host=urlparse(url).hostname
            if urlparse(url).scheme!="https" or host not in ("www.promotetoking.org","images.chesscomfiles.com","www.chess.com","chess.com"):
                raise ValueError("Unexpected chart asset host")
            response=context.request.get(url,timeout=20000,max_redirects=0)
            if not response.ok:raise RuntimeError("Cannot load chart image "+url)
            raw=response.body()
            if len(raw)>8_000_000:raise ValueError("Chart image exceeds 8 MB")
            a=decode(raw)
            if a:animated[url]=a
            else:
                im=Image.open(io.BytesIO(raw))
                fixed[url]=png(im.convert("RGBA"))
        # Preserve the real SVG geometry, CSS, title and data; substitute decoded
        # complete GIF/WebP frames, not a reconstruction of the chart.
        page.locator(".p2kw-progress-chart image").evaluate_all("""(els,urls)=>els.forEach((e,i)=>e.dataset.vweSource=urls[i])""",urls)
        def apply(mapping):
            page.locator(".p2kw-progress-chart image").evaluate_all("""(els,map)=>els.forEach(e=>{const src=map[e.dataset.vweSource];if(src)e.setAttribute('href',src)})""",mapping)
            page.evaluate("""async mapping=>{await Promise.all(Object.values(mapping).map(src=>{const i=new Image();i.src=src;return i.decode()}));await new Promise(r=>requestAnimationFrame(()=>requestAnimationFrame(r))) }""",mapping)
        apply(fixed)
        assets=list(animated.values());duration=cycle(assets)
        print(f"Detected {len(assets)} animated assets; cycle {duration} ms",flush=True)
        for step in (40,67,100,200):
            times=timeline(assets,duration,step)
            print(f"Render {len(times)} visual states at {step} ms sampling",flush=True)
            shots=[]
            for n,(t,indices) in enumerate(times):
                path=d/f"f{n:04d}.png"
                apply({url:asset[0][index] for (url,asset),index in zip(animated.items(),indices)})
                page.screenshot(path=str(path),animations="allow",omit_background=False)
                shots.append(path)
                if n%20==0 or n+1==len(times):print(f"Rendered {n+1}/{len(times)}",flush=True)
            concat=d/"frames.txt"
            with concat.open("w") as f:
                for n,(t,_) in enumerate(times):
                    end=times[n+1][0] if n+1<len(times) else duration
                    f.write(f"file '{shots[n]}'\nduration {(end-t)/1000:.6f}\n")
                f.write(f"file '{shots[-1]}'\n")
            candidate=d/"candidate.mp4"
            subprocess.run(["ffmpeg","-v","error","-y","-f","concat","-safe","0","-i",str(concat),"-t",str(duration/1000),"-r","25","-vf","scale=out_color_matrix=bt709:out_range=tv,format=yuv420p,setparams=range=limited:color_primaries=bt709:color_trc=bt709:colorspace=bt709","-colorspace","bt709","-color_primaries","bt709","-color_trc","bt709","-color_range","tv","-c:v","libx264","-preset","medium","-crf","19","-pix_fmt","yuv420p","-an","-movflags","+faststart",str(candidate)],check=True)
            if candidate.stat().st_size<=LIMIT:break
        else:raise RuntimeError("Cannot encode within 2 MB at target quality")
        info=json.loads(subprocess.check_output(["ffprobe","-v","error","-show_streams","-show_format","-of","json",str(candidate)]))
        streams=info["streams"]
        assert len(streams)==1 and streams[0]["codec_name"]=="h264" and (streams[0]["width"],streams[0]["height"])==(520,580)
        assert 0<float(info["format"]["duration"])<=15.1
        OUT.write_bytes(candidate.read_bytes())
        meta={"bytes":OUT.stat().st_size,"duration_ms":duration,"animated_assets":len(assets),"unique_visual_states":len(times),"sampling_ms":step,"generation_seconds":round(time.monotonic()-started,2),"theme":"dark","generated_at_utc":time.strftime("%Y-%m-%dT%H:%M:%SZ",time.gmtime())}
        OUT.with_suffix(".json").write_text(json.dumps(meta,indent=2)+"\n")
        print(json.dumps(meta),flush=True)
        browser.close()
if __name__=="__main__":run()
