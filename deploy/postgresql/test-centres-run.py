"""Sent over stdin. Refuse to operate outside the pinned, active test checkout."""
import json
import os
import sys

def audit():
    if os.getcwd() != '/var/code/ablaki':
        raise RuntimeError()
    sys.path.insert(0, 'deploy/postgresql')
    from test_cluster import context, env, verify_cluster, TEST, psql, run
    token = context()
    if not token or run(['git','rev-parse','HEAD']) != '15aafea4e76af99dc5b012db428660046a6a8610':
        raise RuntimeError()
    db = verify_cluster(token)
    data = json.loads(psql(TEST, env(db)['POSTGRES_DB'], SQL))
    if not data or any(type(n) is not int or n < 0 or not k.replace('_','').isalpha() for k,n in data.items()):
        raise RuntimeError()
    print('TEST_COUNTS ' + json.dumps(data, sort_keys=True))

try:
    audit()
except Exception:
    raise SystemExit('Test checkout, read-only query or PG16 guard failed.')
