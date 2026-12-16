from pathlib import Path
import hashlib
import json
import zipfile

base = Path(__file__).resolve().parent.parent
relative_files = ['kps-lead-connector.php', 'includes/class-connector.php', 'includes/class-admin.php', 'assets/admin.css', 'README.txt']
files = []
for relative in relative_files:
    data = (base / relative).read_bytes()
    files.append({'file': relative, 'bytes': len(data), 'sha256': hashlib.sha256(data).hexdigest()})
dist = base / 'dist'
dist.mkdir(exist_ok=True)
archive = dist / 'kps-lead-connector-staging.zip'
with zipfile.ZipFile(archive, 'w', compression=zipfile.ZIP_DEFLATED, compresslevel=9) as z:
    for item in files:
        z.write(base / item['file'], 'kps-lead-connector/' + item['file'])
with zipfile.ZipFile(archive) as z:
    assert z.testzip() is None
    assert len(z.namelist()) == len(files)
    for item in files:
        assert hashlib.sha256(z.read('kps-lead-connector/' + item['file'])).hexdigest() == item['sha256']
report = {'status': 'passed', 'archive': str(archive), 'archive_sha256': hashlib.sha256(archive.read_bytes()).hexdigest(), 'archive_bytes': archive.stat().st_size, 'files': files, 'runtime_only_no_tests_or_credentials': True, 'deployed': False}
(dist / 'manifest.json').write_text(json.dumps(report, indent=2) + '\n', encoding='utf-8')
print(json.dumps(report, indent=2))
