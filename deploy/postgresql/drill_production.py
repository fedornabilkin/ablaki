"""Local-only fixture. All containers run without network access and use unique names."""
import os
import secrets
import sys
import tempfile
from pathlib import Path
import production16 as p
if os.getenv('FIXTURE_PG_HELPER'):
    sys.path.insert(0,os.environ['FIXTURE_PG_HELPER'])
import inventory
import environment

p.iv = inventory
p.env = environment
os.umask(0o077)
prefix = 'ablaki-fixture-'+secrets.token_hex(8)
p.PRIMARY = environment.PRIMARY = prefix+'-db'
p.SOURCE = environment.DATA11 = prefix+'-11-data'
p.V16 = environment.DATA16 = prefix+'-16-data'
p.NET = 'none'
p.NETWORK_SERVICES=()
environment.docker=lambda *args: p.docker(*['none' if arg=='apiablakinru_default' else arg for arg in args])
p.PHP = prefix+'-php'
password='test_password_1'
original = p.info
p.info = lambda n: {'Config':{'Env':['PG_DB_PASSWORD='+password]}} if n==p.PHP else original(n)
p.space = lambda: 16000
p.isolated_probe = lambda name:p.validate16(name)
token = secrets.token_hex(32)
p.token = lambda:token


def fixture(work):
    p.STATE = environment.STATE = p.BACKUPS = work
    p.ACTIVE=work/'active16'
    p.OWNER=work/'owner'
    p.OWNER.write_text('fixture_admin\n')
    p.docker('volume','create','--label',p.LABEL+'='+token,p.SOURCE)
    p.docker('run','-d','--name',p.PRIMARY,'--label',p.LABEL+'='+token,'--network','none',
             '-e','PGDATA='+p.PGDATA,'-e','POSTGRES_PASSWORD=fixture_admin',
             '-v',p.SOURCE+':/var/lib/postgresql/data','-e','POSTGRES_DB='+p.DB,'postgres:11')
    p.pgready(p.PRIMARY)
    inventory.run(p.sqlcmd(p.PRIMARY),"""
        CREATE ROLE ablaki_app LOGIN PASSWORD 'test_password_1';
        ALTER ROLE ablaki_app IN DATABASE ablaki_production SET search_path TO public,ablaki_types;
        GRANT CREATE ON DATABASE ablaki_production TO ablaki_app;
        REVOKE CREATE ON SCHEMA public FROM PUBLIC;
        GRANT ALL ON SCHEMA public TO ablaki_app;
        CREATE SCHEMA ablaki_types;
        GRANT USAGE ON SCHEMA ablaki_types TO ablaki_app;
        CREATE EXTENSION citext WITH SCHEMA ablaki_types;
        SET ROLE ablaki_app;
        CREATE SCHEMA ablaki_cutover;
        CREATE TABLE ablaki_cutover.receipt(id int primary key,release_sha text);
        INSERT INTO ablaki_cutover.receipt VALUES (1,'"""+p.RECEIPT+"""');
        CREATE TABLE public.world_node(id serial primary key, amount numeric(12,2), name ablaki_types.citext);
        CREATE TABLE public.migration(id serial primary key);
        INSERT INTO public.world_node(amount,name) VALUES (10,'1'),(20,'Два');
        CREATE VIEW public.world_list AS SELECT * FROM public.world_node;
        """)
    p.capture(p.PRIMARY,p.create_work('online11'),False)
    p.restore(work/p.report['backup'])
    print('Online snapshot, PG16 and sequence comparison passed',flush=True)


def drill():
    # Stop the fixture, then take the final snapshot from the original PG11 image with no app network.
    source = original(p.PRIMARY)
    p.docker('stop',p.PRIMARY)
    work=p.create_work('final11')
    nonce=secrets.token_hex(12)
    p.stopped_capture(source,work,nonce)
    target=p.restore(work,True)
    p.docker('rename',p.PRIMARY,p.PRIMARY+'-11-retired')
    environment.start_existing(p.V16,16,p.IMAGE,token)
    p.pgready(p.PRIMARY)
    p.validate16(p.PRIMARY)
    p.undo(source,nonce)
    assert original(p.PRIMARY)['Id']==source['Id']
    print('Failure before admission recovered the original PG11 container',flush=True)
    p.docker('stop',p.PRIMARY)
    p.activate(source,work,target)
    try:
        p.undo(source,nonce)
    except RuntimeError:
        pass
    else:
        raise AssertionError('Undo allowed after admission')
    assert environment.production_volume(token)[1]==16
    cmd=['docker','exec','-i','--user','postgres',p.PRIMARY,'sh','-ec',
        'IFS= read -r PGPASSWORD; export PGPASSWORD; exec psql -X -qAtw -h 127.0.0.1 -U ablaki_app -d ablaki_production -v ON_ERROR_STOP=1']
    assert inventory.run(cmd,password+"\nINSERT INTO world_node(amount) VALUES (30) RETURNING id;\n")=='3'
    p.docker('stop',p.PRIMARY)
    p.docker('rm',p.PRIMARY)
    environment.start_existing(p.V16,16,p.IMAGE,token)
    p.pgready(p.PRIMARY)
    assert inventory.run(cmd,password+"\nSELECT sum(amount) FROM world_node;\n")=='60.00'
    check_active=p.current16()
    assert p.report['source_offline'] and p.report['pg16_writable']
    backup=p.create_work('online16')
    p.capture(p.PRIMARY,backup,False)
    p.restore(backup)
    assert p.current16()==check_active
    print('Online PG16 snapshot restored with the original service running',flush=True)
    print('Admission, SCRAM auth, next sequence, refused rollback and persistent PG16 data verified',flush=True)


def workflow_checks(td):
    """Simulate both error paths with no actual writers or release commands."""
    from unittest.mock import patch, Mock
    from contextlib import nullcontext
    import time, json
    rehearsal=td/'online11-20261218T000000Z-00000000'
    rehearsal.mkdir()
    (rehearsal/'roles.sql').touch()
    os.utime(rehearsal/'roles.sql',(time.time()-125,)*2)
    (rehearsal/'sha256.json').touch()
    (rehearsal/'rehearsal.json').write_text(json.dumps({'phase':'verified','app_probe':True,'sha256':'fixture','times':{'verified':295}}))
    def fail_before(*args):
        raise RuntimeError('simulated before')
    def fail_after(*args):
        p.ACTIVE.write_text('fixture')
        raise RuntimeError('simulated after')
    original={'HostConfig':{'RestartPolicy':{'Name':'unless-stopped'}}}
    p.report['sha256']='fixture'
    with patch.multiple(p,lock=nullcontext,exclusive=lambda path:nullcontext(),preflight=lambda:original,
                        verify_files=Mock(),smoke=Mock(),drain=Mock(),activate=Mock(),
                        stopped_capture=Mock(),restore=Mock(),undo=Mock(),resume=Mock(),discard_unadmitted=Mock()), \
            patch.object(environment,'finish'),patch.object(sys,'argv',['pg','--check-window',p.SHA,rehearsal.name,'600']):
        p.preparation()
        p.drain.assert_not_called()
        sys.argv[1]='--switch'
        for failure in (fail_before,fail_after):
            p.activate.side_effect=failure
            try:
                p.preparation()
            except RuntimeError as err:
                assert 'simulated' in str(err)
            else:
                raise AssertionError('Expected simulated error')
        assert p.undo.call_count==1 and p.resume.call_count==2
        p.ACTIVE.unlink()
    print('Window check did not stop services. Only pre-admission failure allowed fallback.',flush=True)


def cleanup():
    for name in p.env.existing_names():
        if name.startswith(prefix) and original(name)['Config']['Labels'].get(p.LABEL)==token:
            p.docker('rm','-f',name)
    for v in (p.V16,p.SOURCE):
        if v in p.docker('volume','ls','-q').splitlines() and p.docker('volume','inspect','-f','{{index .Labels "ru.ablaki.pg-production"}}',v)==token:
            p.docker('volume','rm',v)


with tempfile.TemporaryDirectory() as td:
    try:
        p.BACKUPS=Path(td)
        p.ACTIVE=Path(td)/'active16'
        workflow_checks(Path(td))
        fixture(Path(td))
        drill()
    finally:
        print(p.report)
        cleanup()
