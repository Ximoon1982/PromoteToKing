#!/usr/bin/env python3
"""Generate the standalone route from the one real Match Assistant markup/engine."""
from pathlib import Path
import sys
ROOT=Path(__file__).resolve().parents[1]
def render(source, stamp="p2k-2.17.0-c-route-1"):
    assert source.count('<html lang="en">')==1 and '<base ' not in source
    anchor='<link href="assets/images/p2k-logo.jpg"'
    assert source.count(anchor)==1
    main='<main class="finder" id="p2kMatchAssistant">'
    assert source.count(main)==1
    nav='<nav aria-label="Website" style="display:flex;align-items:center;justify-content:space-between;gap:12px;flex-wrap:wrap;margin-bottom:12px"><a href="/app/" style="color:#ffd078">← Return to website</a><div id="p2kAuthHost" class="p2k-auth-host" aria-live="polite"></div></nav>'
    return source.replace(main,main+'\n'+nav,1).replace('<html lang="en">','<html lang="en" data-p2k-assistant-entry="standalone">',1).replace(anchor, '<base href="/">\n<script src="assets/js/pages/match-assistant-entry.js?v='+stamp+'"></script>\n'+anchor,1)
if __name__=='__main__':
    target=ROOT/'matchassistant/index.html'
    text=render((ROOT/'FindMatch.htm').read_text())
    if '--check' in sys.argv:
        assert target.read_text()==text,'Regenerate the assistant shell from FindMatch.htm'
        print('PASS generated standalone assistant matches shared source')
    else:
        target.parent.mkdir(exist_ok=True);target.write_text(text)
