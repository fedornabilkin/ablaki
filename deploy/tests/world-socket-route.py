#!/usr/bin/env python3
import runpy
from pathlib import Path
from unittest import TestCase, main


installer = runpy.run_path(str(Path(__file__).resolve().parents[1] / 'install-world-socket-route.py'))
configure, location = installer['configure'], installer['LOCATION']


def vhost(name, listen):
    return f'server {{\n    listen {listen};\n    server_name {name};\n    location / {{ return 200; }}\n}}\n'


class ProductionRoute(TestCase):
    def test_only_the_https_spa_changes_and_retry_is_idempotent(self):
        tls = vhost('ablakin.ru', '[::]:443 ssl http2')
        others = vhost('ablakin.ru', '80') + vhost('api.ablakin.ru', '443 ssl')
        result = configure(others + tls)
        self.assertEqual(result, others + tls.replace('\n}\n', '\n\n' + location + '\n}\n'))
        self.assertEqual(configure(result), result)

    def test_ambiguous_or_conflicting_routes_require_review(self):
        tls = vhost('ablakin.ru', '443 ssl')
        for content in [vhost('ablakin.ru', '80'), tls + tls, tls.replace('location /', 'location = /world-socket')]:
            with self.subTest(content=content), self.assertRaises(ValueError):
                configure(content)


if __name__ == '__main__':
    main()
