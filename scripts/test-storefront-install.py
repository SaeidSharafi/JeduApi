"""Exercise installer env generation without Docker, network or host changes."""
import os
import shutil
import subprocess
import tempfile
from pathlib import Path

ROOT = Path(__file__).resolve().parents[1]
BUNDLE = ROOT / 'deploy/production'


def install(path, *args, fails=False):
    result = subprocess.run(['bash', 'install.sh', '--yes', '--domain', 'example.test', *args],
                            cwd=path, env={'PATH': os.environ['PATH'], 'HOME': str(path)},
                            capture_output=True, text=True)
    assert (result.returncode != 0) == fails, result.stderr[-400:]
    if fails:
        return
    def values(name):
        return dict(line.split('=', 1) for line in (path / name).read_text().splitlines()
                    if '=' in line and not line.startswith('#'))
    stack, api = values('.env'), values('app.env')
    secret = stack['STOREFRONT_API_SECRET']
    assert secret == api['SHOP_STOREFRONT_SECRET'] and len(secret) == 64
    assert secret not in result.stdout + result.stderr
    return stack['INTERNAL_API_ORIGIN'], secret


(ROOT / '.tmp').mkdir(exist_ok=True)
with tempfile.TemporaryDirectory(dir=ROOT / '.tmp') as tmp:
    path = Path(tmp)
    for name in ['.env.example', 'app.env.example', 'docker-compose.yml']:
        shutil.copy(BUNDLE / name, path)
    script = (BUNDLE / 'install.sh').read_text()
    stop = '\nprepare_data_directories\n'
    assert script.count(stop) == 1 and script.count('\npreflight_tools\n') == 1
    script = script.split(stop)[0].replace('\npreflight_tools\n', '''
require_port() { :; }
check_dns() { :; }
''')
    (path / 'install.sh').write_text(script)
    origin, secret = install(path, '--edge', 'caddy', '--email', 'ops@example.test')
    assert origin == 'http://api:8000'
    assert install(path) == (origin, secret)
    private = 'https://backend.example.test:9443'
    assert install(path, '--internal-api-origin', private) == (private, secret)
    assert install(path) == (private, secret)
    assert install(path, '--internal-api-origin=') == ('', secret)
    assert install(path) == ('', secret)
    install(path, '--internal-api-origin=http://example.test/path', fails=True)
    assert install(path) == ('', secret)
    origin, other = install(path, '--reset-env', '--edge', 'external', '--router', 'caddy', '--edge-proxies', '192.0.2.1')
    assert origin == 'http://api:8000' and other != secret
    env = path / '.env'
    env.write_text(env.read_text().replace('INTERNAL_API_ORIGIN=http://api:8000\n', ''))
    assert install(path) == ('', other)
    install(path, '--internal-api-origin=http://api:65536', fails=True)
    assert install(path) == ('', other)
    print('Storefront installer checks passed')
