"""Runs on the test host. Only aggregate integers and an opaque preview checksum leave it."""
import hashlib
import json
import os
import re
import sys
import tempfile
from pathlib import Path

sys.path.insert(0, 'deploy/postgresql')
from test_cluster import context, verify_cluster, inspect, env, run, PHP, NETWORK, TEST, psql

base = '65b3b0afb134c6c5d7e557e54245f1c9de72e043'
stage = 'test-identity'
def require(ok):
    if not ok:
        raise RuntimeError()

def counts(label, row):
    require(row and all(re.fullmatch('[a-z_]+', key) and type(n) is int and n >= 0 for key,n in row.items()))
    print(label + ' ' + json.dumps(row,sort_keys=True), flush=True)

def save(path, text):
    with path.open('x') as out:
        out.write(text)
        out.flush()
        os.fsync(out.fileno())
    handle=os.open(str(path.parent),os.O_DIRECTORY)
    os.fsync(handle)
    os.close(handle)
    require(path.read_text()==text)

try:
    os.umask(0o077)
    token=context()
    require(token and run(['git','rev-parse','HEAD'])==base)
    db=verify_cluster(token)
    ip=db['NetworkSettings']['Networks'][NETWORK]['IPAddress']
    settings=env(db)
    require(set(inspect(PHP)['NetworkSettings']['Networks'])=={NETWORK})
    def command(mode, data=''):
        value=run(['docker','exec','-i','--user','www-data',PHP,'php','-d','display_errors=0','-d','log_errors=0','-r',
                    CODE,mode,ip,settings['POSTGRES_DB'],settings['POSTGRES_USER']],data,timeout=40)
        if re.fullmatch(r'ABORT( [a-zA-Z]+[.]php:[0-9]+){1,9}',value):
            print(value,flush=True)
            raise RuntimeError()
        require(value.startswith('{'))
        return value
    def independent():
        info=json.loads(psql(TEST,settings['POSTGRES_DB'],SQL))
        counts('PHYSICAL',info)
        return info
    stage='preview'
    before=command('preview')
    digest=hashlib.sha256(before.encode()).hexdigest()
    batch=json.loads(before)
    counts('PREVIEW',batch['counts'])
    print('SEAL '+digest,flush=True)
    stage='read-only-validation'
    physical=independent()
    visible=json.loads(command('verify','[]'))
    counts('BINDINGS',visible)
    if WRITE:
        stage='admission'
        require(digest==SEAL and batch['counts']['move']>0 and batch['counts']['exceptions']==0)
        stage='backup'
        c=batch['counts']
        require(physical['objects']==physical['active']==physical['centre_open']==visible['maps']==c['maps']==26
                and physical['anchor_occupants']==visible['move']==c['move']==15 and visible['hidden']==0
                and visible['entry_denied']<=1 and visible['bound']==visible['renderable']
                and visible['renderable']+visible['restricted_bound']==visible['physical_binding']==c['clear']
                and not physical['equipment'] and c['gift']==c['orthogonal']==15
                and not physical['other_owner'] and not physical['not_linked'] and not physical['owner_review'])
        path=Path(tempfile.mkdtemp(prefix='.ablaki-test-centres-'+digest+'-',dir=str(Path.home())))
        save(path/'before.json',before)
        save(path/'release.txt',base+'\n'+digest)
        print('BACKUP verified locally', flush=True)
        stage='apply-check-commit'
        receipt=command('apply',(path/'before.json').read_text())
        stage='receipt'
        save(path/'after.json',receipt)
        print('COMMIT confirmed',flush=True)
        stage='independent-checks'
        physical=independent()
        require(physical['active']==physical['objects']==physical['centre_open']==c['maps'] and not physical['anchor_occupants']
                and not physical['not_linked'] and not physical['owner_review'] and not physical['equipment'])
        check=json.loads(command('verify',json.dumps(batch['plans'])))
        counts('VERIFIED',check)
        require(check['entry_denied']==check['restricted_bound'] and not check['hidden']
                and check['bound']==check['renderable'] and check['bound']+check['entry_denied']==check['maps']==check['physical_binding']
                and check['checked_moves']==batch['counts']['move']
                and check['checked_gifts']==batch['counts']['gift'] and not check['move'] and not check['exceptions'])
        repeated=json.loads(command('preview'))['counts']
        counts('REPEAT',repeated)
        require(repeated['clear']==repeated['maps'] and repeated['gift']==repeated['move']==0)
except Exception as exc:
    msg=str(exc)
    allowed=msg if re.fullmatch(r'command failed, exit [0-9]+',msg) else 'guard failed'
    raise SystemExit('TEST CENTRES '+stage+': '+allowed)
