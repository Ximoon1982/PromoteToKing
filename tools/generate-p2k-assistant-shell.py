#!/usr/bin/env python3
"""Generate the standalone route from the one real Match Assistant markup/engine."""
from pathlib import Path
import sys
ROOT=Path(__file__).resolve().parents[1]
def render(source, stamp="p2k-2.17.0-e-route-1"):
    assert source.count('<html lang="en">')==1 and '<base ' not in source
    anchor='<link href="assets/images/p2k-logo.jpg"'
    assert source.count(anchor)==1
    main='<main class="finder" id="p2kMatchAssistant">'
    assert source.count(main)==1 and source.count('</main>')==1
    # Match the classic site's shell, branding and auth host. The original
    # engine header stays in the DOM for its avatar updater, but the normal
    # integrated-tool styling suppresses it just as the classic site does.
    header='''<div class="site-shell p2k-assistant-shell">
<header class="site-header">
<a aria-label="Open Promote to King on Chess.com" class="site-logo-link" href="https://www.chess.com/club/promote-to-king" id="siteClubLink" rel="noopener noreferrer" target="_blank"><img alt="Promote to King club logo" src="assets/images/p2k-logo.jpg"/></a>
<div class="p2k-assistant-brand">
<h1>Promote to King</h1>
<p class="site-subtitle">More than a game, more than a club.</p>
</div>
<div aria-live="polite" class="p2k-auth-host" id="p2kAuthHost"></div>
</header>
<div class="p2k-assistant-pagebar">
<h2 id="p2kAssistantPageTitle">Match Assistant</h2>
<nav aria-label="Website"><a href="/app/">← Return to website</a></nav>
</div>
<div class="tool-content p2k-tool-find">'''
    head='<base href="/">\n<script src="assets/js/pages/match-assistant-entry.js?v='+stamp+'"></script>\n<link href="assets/css/site.css?v='+stamp+'" rel="stylesheet">\n'
    styles='<link href="assets/css/match-assistant-standalone.css?v='+stamp+'" rel="stylesheet">\n'
    assert source.count('</head>')==1
    return (source.replace(main,header+'\n'+main,1)
            .replace('</main>','</main>\n</div>\n</div>',1)
            .replace('<html lang="en">','<html lang="en" data-p2k-assistant-entry="standalone">',1)
            .replace(anchor,head+anchor,1)
            .replace('</head>',styles+'</head>',1))
if __name__=='__main__':
    target=ROOT/'matchassistant/index.html'
    text=render((ROOT/'FindMatch.htm').read_text())
    if '--check' in sys.argv:
        assert target.read_text()==text,'Regenerate the assistant shell from FindMatch.htm'
        print('PASS generated standalone assistant matches shared source')
    else:
        target.parent.mkdir(exist_ok=True);target.write_text(text)
