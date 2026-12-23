#!/usr/bin/env python3
"""Build the official entry document from the shared dashboard markup."""
from pathlib import Path
import sys
ROOT=Path(__file__).resolve().parents[1]
def render(source):
    assert source.count('<html lang="en">')==1
    gate='<script src="assets/js/pages/ui-version-gate.js'
    assert source.count(gate)==1 and '<base ' not in source
    return source.replace('<html lang="en">','<html lang="en" data-p2k-app-entry="official">',1).replace(gate,'<base href="/">\n'+gate,1)
if __name__=='__main__':
    shell=render((ROOT/'ui-v2.html').read_text())
    target=ROOT/'app/index.html'
    if '--check' in sys.argv:
        assert target.read_text()==shell,'Regenerate app/index.html after editing shared dashboard markup'
        print('PASS generated official app shell matches shared markup')
    else:
        target.parent.mkdir(exist_ok=True);target.write_text(shell)
