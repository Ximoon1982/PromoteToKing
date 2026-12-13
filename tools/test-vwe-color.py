#!/usr/bin/env python3
"""Exercise the actual encoder color options on PNG and RGB input, then decode."""
import ast, importlib.util, json, subprocess, tempfile
from pathlib import Path
from PIL import Image, ImageDraw

TOOLS=Path(__file__).resolve().parent
spec=importlib.util.spec_from_file_location("vwe_generate",TOOLS/"vwe-generate.py")
g=importlib.util.module_from_spec(spec);spec.loader.exec_module(g)
PROFILE={"color_space":"bt709","color_primaries":"bt709","color_transfer":"bt709","color_range":"tv"}
FILTER="scale=out_color_matrix=bt709:out_range=tv,format=yuv420p,setparams=range=limited:color_primaries=bt709:color_trc=bt709:colorspace=bt709"
FLAGS=["-vf",FILTER,"-colorspace","bt709","-color_primaries","bt709","-color_trc","bt709","-color_range","tv"]
COLORS=[(255,0,0),(0,255,0),(0,0,255),(255,255,0),(0,255,255),(255,0,255),(0,0,0),(255,255,255),(38,36,33),(228,184,94),(145,224,154),(255,139,121)]
assert g.COLOR==PROFILE

def encoder_options(name):
    tree=ast.parse((TOOLS/f"generate-{name}-video.py").read_text())
    matches=[]
    for node in ast.walk(tree):
        if not isinstance(node,ast.List):continue
        literals=[v.value if isinstance(v,ast.Constant) else None for v in node.elts]
        if literals and literals[0]=="ffmpeg" and "libx264" in literals:
            i=literals.index("-vf")
            options=literals[i:i+len(FLAGS)]
            assert options==FLAGS,(name,options)
            assert literals[literals.index("-movflags")+1]=="+faststart"
            matches.append(options)
    assert len(matches)==1,name
    return matches[0]

with tempfile.TemporaryDirectory() as td:
    d=Path(td)
    for name,height,mode in [("club-progress",580,"concat"),("trophy-spotlight",760,"raw"),("hall-of-fame",1020,"still"),("competition",1280,"raw")]:
        width=520
        im=Image.new("RGB",(width,height)); draw=ImageDraw.Draw(im)
        for i,col in enumerate(COLORS):
            x=i%4;y=i//4
            draw.rectangle((x*width//4,y*height//3,(x+1)*width//4-1,(y+1)*height//3-1),fill=col)
        png=d/"source.png";im.save(png)
        mp4=d/(name+".mp4")
        prefix=["ffmpeg","-v","error","-y"]
        raw=None
        if mode=="concat":
            listing=d/"frames.txt"
            listing.write_text("file 'source.png'\nduration 0.04\n"*50+"file 'source.png'\n")
            args=["-f","concat","-safe","0","-i",str(listing),"-t","2","-r","25"]
        elif mode=="still":
            args=["-loop","1","-framerate","25","-i",str(png),"-t","2"]
        else:
            args=["-f","rawvideo","-pix_fmt","rgb24","-s",f"{width}x{height}","-r","25","-i","-"]
            raw=im.tobytes()*50
        subprocess.run(prefix+args+encoder_options(name)+["-c:v","libx264","-preset","medium","-crf","19","-pix_fmt","yuv420p","-an","-movflags","+faststart",str(mp4)],input=raw,check=True)
        video=g.validate_mp4(mp4,name)
        assert {k:video.get(k) for k in PROFILE}==PROFILE and abs(video["duration_seconds"]-2)<.05
        decoded=Image.frombytes("RGB",(width,height),subprocess.check_output(["ffmpeg","-v","error","-i",str(mp4),"-frames:v","1","-f","rawvideo","-pix_fmt","rgb24","-"]))
        source=Image.open(png).convert("RGB")
        errors=[]
        for i,col in enumerate(COLORS):
            x=(2*(i%4)+1)*width//8;y=(2*(i//4)+1)*height//6
            assert source.getpixel((x,y))==col
            errors.extend(abs(a-b) for a,b in zip(col,decoded.getpixel((x,y))))
        assert max(errors)<=6,(name,max(errors))
        # Negative case: old implicit conversion/absent tags must not qualify.
        bad=d/"bad.mp4"
        subprocess.run(prefix+["-loop","1","-framerate","25","-i",str(png),"-t","2","-c:v","libx264","-pix_fmt","yuv420p","-an","-movflags","+faststart",str(bad)],check=True)
        try:g.validate_mp4(bad,name)
        except ValueError as exc:assert "color profile" in str(exc),str(exc)
        else:raise AssertionError("Implicit color conversion qualified: "+name)
        print(f"PASS {name}: {mode}, BT.709/TV, maximum RGB channel error {max(errors)}, {mp4.stat().st_size} bytes",flush=True)
