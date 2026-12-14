"""Render production Compose locally with synthetic settings; never start services."""

import json
import os
from pathlib import Path
import shutil
import subprocess
import tempfile

ROOT = Path(__file__).resolve().parents[1]
BUNDLE = ROOT / 'deploy/production'
PUBLIC = 'https://api.example.test'


def check(directory, overlay, origin):
    # Do not inherit the caller's Compose project, .env, profiles or secrets.
    env = {key: 'example' for key in (
        'DB_HOST POSTGRES_DB POSTGRES_USER REDIS_HOST TYPESENSE_HOST '
        'STOREFRONT_REVALIDATE_SECRET JEDU_API_IMAGE JEDU_SHOP_IMAGE '
        'JEDU_ADMIN_IMAGE CADDY_IMAGE POSTGRES_IMAGE REDIS_IMAGE TYPESENSE_IMAGE'
    ).split()}
    env.update(PATH=os.environ['PATH'], HOME=os.environ['HOME'], PUBLIC_SCHEME='https',
               API_DOMAIN='api.example.test', SHOP_DOMAIN='shop.example.test',
               ADMIN_DOMAIN='admin.example.test', CADDY_ADMIN_SITE='admin.example.test',
               COMPOSE_PROJECT_NAME='storefront-test', COMPOSE_FILE='docker-compose.yml')
    if overlay:
        env['COMPOSE_FILE'] += ':' + overlay
    if origin is not None:
        env['INTERNAL_API_ORIGIN'] = origin
    output = subprocess.check_output(
        ['docker', 'compose', '--profile', '*', 'config', '--format', 'json'],
        cwd=directory, env=env, text=True,
    )
    services = json.loads(output)['services']
    shop = services['shop']['environment']
    assert shop['INTERNAL_API_ORIGIN'] == (origin or '')
    for name, service in services.items():
        if name != 'shop':
            assert 'INTERNAL_API_ORIGIN' not in service.get('environment', {}), name
    assert shop['NEXT_PUBLIC_API_URL'] == PUBLIC + '/api/v1/shop'
    assert shop['NEXT_PUBLIC_AUTH_API_URL'] == PUBLIC + '/api/v1/auth'
    assert services['api']['environment']['APP_URL'] == PUBLIC
    assert services['admin']['environment']['VITE_API_URL'] == PUBLIC + '/api/v1/admin'


if __name__ == '__main__':
    (ROOT / '.tmp').mkdir(exist_ok=True)
    with tempfile.TemporaryDirectory(dir=ROOT / '.tmp') as directory:
        for template in BUNDLE.glob('docker-compose*.yml'):
            shutil.copy(template, directory)
        (Path(directory) / 'app.env').write_text('TRUSTED_PROXIES=*\n')
        for overlay in ['', 'docker-compose.caddy.yml', 'docker-compose.caddy-behind-edge.yml']:
            for origin in [None, '', 'http://api:8000', 'https://private.example.test:9443']:
                check(directory, overlay, origin)
            print(overlay or 'nginx', '4 scenarios passed')
