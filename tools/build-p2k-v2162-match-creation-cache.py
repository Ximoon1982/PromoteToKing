#!/usr/bin/env python3
"""Build a Match Creation cache overlay on the promoted checkpoint release."""
import argparse
from hashlib import sha256
import json
from pathlib import Path
import subprocess
from zipfile import ZIP_DEFLATED, ZipFile

ROOT = Path(__file__).resolve().parents[1]
BASE = '9ba8c973edffdfd3c520ec1e9e84ce9cf3537ed1'
VERSION = '2.16.2'


def digest(data):
    return sha256(data).hexdigest()


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('checkpoint_archive', type=Path)
    args = parser.parse_args()
    head = subprocess.check_output(['git', 'rev-parse', 'HEAD'], cwd=ROOT, text=True).strip()
    subprocess.run(['git', 'merge-base', '--is-ancestor', BASE, head], cwd=ROOT, check=True)

    files = {}
    with ZipFile(args.checkpoint_archive) as base:
        meta = json.loads(base.read('CANDIDATE_RELEASE.json'))
        assert meta['source_head'] == BASE and meta['version'] == VERSION
        manifest = base.read('CANDIDATE_PAYLOAD.sha256')
        assert digest(manifest) == meta['payload_manifest_sha256']
        hashes = {path.removeprefix('./'): checksum for checksum, path in
                  (line.split(maxsplit=1) for line in manifest.decode().splitlines())}
        ui = base.read('payload/ui-v2.html')
        assert digest(ui) == hashes['ui-v2.html']
        recovery = base.read('RECOVERY_PLANE.sha256')
        for line in recovery.decode().splitlines():
            checksum, path = line.split(maxsplit=1)
            path = path.removeprefix('./')
            data = base.read('payload/' + path)
            assert digest(data) == checksum and data == (ROOT / path).read_bytes(), path
            files['payload/' + path] = data

    cache_key = f'p2k-{VERSION}-{head[:12]}-{digest((head + "|creation-cache").encode())[:16]}'
    previous_key = meta['cache_key'].encode()
    assert ui.count(previous_key) == 1
    overlay = {
        'VERSION': (VERSION + '\n').encode(),
        'ui-v2.html': ui.replace(previous_key, cache_key.encode()),
    }
    for path in ('MatchCreationAnalyzer.htm', 'assets/js/pages/match-creation-analyzer.js',
                 'assets/js/shared/api-client.js', 'assets/js/shared/api-request-coordinator.js'):
        overlay[path] = (ROOT / path).read_bytes()
    manifest = ''.join(f'{digest(data)}  ./{path}\n' for path, data in sorted(overlay.items())).encode()
    metadata = {
        'schema_version': 1,
        'version': VERSION,
        'source_head': head,
        'cache_key': cache_key,
        'build_id': 'p2k-v2162-match-creation-cache-' + head[:12],
        'qualification_workflow': 'p2k-v2162-oauth-performance-lab.yml',
        'payload_manifest_sha256': digest(manifest),
        'accepted_public_builds': [{'version': VERSION, 'source_head': BASE}],
    }
    files.update({f'payload/{path}': data for path, data in overlay.items()})
    files.update({
        'CANDIDATE_PAYLOAD.sha256': manifest,
        'RECOVERY_PLANE.sha256': recovery,
        'CANDIDATE_RELEASE.json': (json.dumps(metadata, indent=2) + '\n').encode(),
        'README.txt': (
            'P2K 2.16.2 Match Creation cache fix. Upload in Release Control, preview, then promote.\n'
            'Accepted public release: 2.16.2-9ba8c973edff.\n'
        ).encode(),
    })
    out = ROOT / 'dist'
    out.mkdir(exist_ok=True)
    archive = out / f'P2K_2.16.2_Match_Creation_Cache_RC_{head[:12]}.zip'
    with ZipFile(archive, 'w', ZIP_DEFLATED, compresslevel=9) as package:
        for path, data in sorted(files.items()):
            package.writestr(path, data)
    with ZipFile(archive) as package:
        assert package.testzip() is None
        for path, data in files.items():
            assert package.read(path) == data, path
    print(archive)


if __name__ == '__main__':
    main()
