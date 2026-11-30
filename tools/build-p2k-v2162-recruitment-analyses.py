#!/usr/bin/env python3
"""Build the Recruitment stability overlay with checkpoint contention recovery and throughput averages."""
import argparse
from hashlib import sha256
import json
from pathlib import Path
import subprocess
import zipfile

ROOT = Path(__file__).resolve().parents[1]
BASE = '9f690b898f8cded6d76f5335ae577d1960d8db23'
STABILITY = 'f8d41df289a74480df5096d41ef0f147f0cfe3e3'
VERSION = '2.16.2'
BASE_SITE_CONFIG = b'assets/js/site-config.js?v=p2k-2.16.2-recruitment-averages-1'
SITE_CONFIG = b'assets/js/site-config.js?v=p2k-2.16.2-recruitment-checkpoint-1'
BASE_UI_SHA256 = 'd446864d3dc18f9924dfcd953c64e6bdbcd1bfd45af0172ae759e43313003876'


def checksum(data):
    return sha256(data).hexdigest()


def read_promoted_base(archive):
    with zipfile.ZipFile(archive) as package:
        metadata = json.loads(package.read('CANDIDATE_RELEASE.json'))
        assert metadata['version'] == VERSION and metadata['source_head'] == BASE
        ui = package.read('payload/ui-v2.html')
        assert checksum(ui) == BASE_UI_SHA256
        recovery = package.read('RECOVERY_PLANE.sha256')
        payload = {}
        for line in recovery.decode().splitlines():
            digest, relative = line.split(maxsplit=1)
            path = relative.removeprefix('./')
            data = package.read('payload/' + path)
            assert checksum(data) == digest and data == (ROOT / path).read_bytes(), path
            payload['payload/' + path] = data
        return metadata, ui, recovery, payload


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('promoted_recruitment_zip', type=Path)
    args = parser.parse_args()
    head = subprocess.check_output(['git', 'rev-parse', 'HEAD'], cwd=ROOT, text=True).strip()
    subprocess.run(['git', 'merge-base', '--is-ancestor', BASE, head], cwd=ROOT, check=True)
    metadata, ui, recovery, entries = read_promoted_base(args.promoted_recruitment_zip)
    old_key = metadata['cache_key'].encode()
    key = f'p2k-{VERSION}-{head[:12]}-{checksum((head + "|recruitment-checkpoint").encode())[:16]}'
    assert ui.count(old_key) == 1 and ui.count(BASE_SITE_CONFIG) == 1
    overlay = {
        'VERSION': (VERSION + '\n').encode(),
        'ui-v2.html': ui.replace(old_key, key.encode()).replace(BASE_SITE_CONFIG, SITE_CONFIG),
        'assets/js/site-config.js': (ROOT / 'assets/js/site-config.js').read_bytes(),
        'assets/js/pages/v2-11-0.js': (ROOT / 'assets/js/pages/v2-11-0.js').read_bytes(),
    }
    for path in ('server/team-points/public/recruitment-admin.php', 'server/team-points/src/RecruitmentAnalysisStore.php'):
        overlay[path] = (ROOT / path).read_bytes()
    manifest = ''.join(f'{checksum(data)}  ./{path}\n' for path, data in sorted(overlay.items())).encode()
    candidate = {
        'schema_version': 1,
        'version': VERSION,
        'source_head': head,
        'cache_key': key,
        'build_id': 'p2k-v2162-recruitment-checkpoint-' + head[:12],
        'qualification_workflow': 'p2k-v2162-recruitment-analyses.yml',
        'payload_manifest_sha256': checksum(manifest),
        'accepted_public_builds': [{'version': VERSION, 'source_head': base} for base in (STABILITY, BASE)],
    }
    entries.update({f'payload/{path}': data for path, data in overlay.items()})
    entries.update({
        'CANDIDATE_PAYLOAD.sha256': manifest,
        'RECOVERY_PLANE.sha256': recovery,
        'CANDIDATE_RELEASE.json': (json.dumps(candidate, indent=2) + '\n').encode(),
        'README.txt': (
            'P2K 2.16.2 Recruitment checkpoint recovery. Upload in Release Control, preview, then promote.\n'
            'Accepted public releases: 2.16.2-f8d41df289a7 and 2.16.2-9f690b898f8c.\n'
        ).encode(),
    })
    out = ROOT / 'dist'
    out.mkdir(exist_ok=True)
    archive = out / f'P2K_2.16.2_Recruitment_Checkpoint_RC_{head[:12]}.zip'
    with zipfile.ZipFile(archive, 'w', zipfile.ZIP_DEFLATED, compresslevel=9) as package:
        for path, data in sorted(entries.items()):
            package.writestr(path, data)
    with zipfile.ZipFile(archive) as package:
        assert package.testzip() is None
        for path, data in entries.items():
            assert package.read(path) == data, path
    print(archive)


if __name__ == '__main__':
    main()
