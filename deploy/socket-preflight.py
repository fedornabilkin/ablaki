#!/usr/bin/env python3
"""Check the public route used by each environment before the CI database jobs."""
import base64
import hashlib
import http.client
import os
import sys


def probe(target):
    if target == 'production':
        conn = http.client.HTTPSConnection('ablakin.ru', timeout=8)
        try:
            conn.request('GET', '/world-socket')
            status = conn.getresponse().status
            if status != 426:
                raise RuntimeError(f'Production proxy expected HTTP 426, received {status}')
        finally:
            conn.close()
    elif target == 'test':
        # The test nginx forwards an ordinary GET to a gateway that returns 404.
        # A real Upgrade checks the route and the allowed browser Origin.
        key = base64.b64encode(os.urandom(16)).decode()
        expected = base64.b64encode(hashlib.sha1((key+'258EAFA5-E914-47DA-95CA-C5AB0DC85B11').encode()).digest()).decode()
        conn = http.client.HTTPConnection('94.250.251.94', 3180, timeout=8)
        try:
            conn.request('GET', '/world-socket', headers={'Upgrade': 'websocket', 'Connection': 'Upgrade',
                         'Sec-WebSocket-Key': key, 'Sec-WebSocket-Version': '13', 'Origin': 'http://94.250.251.94:3181'})
            response = conn.getresponse()
            if response.status != 101 or response.getheader('Sec-WebSocket-Accept') != expected:
                raise RuntimeError(f'Test gateway did not accept the WebSocket upgrade (HTTP {response.status})')
        finally:
            conn.close()
    else:
        raise ValueError('Unknown deployment environment')


if __name__ == '__main__':
    probe(sys.argv[1])
