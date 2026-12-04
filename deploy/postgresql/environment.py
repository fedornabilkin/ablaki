"""Migrate the established production installation to its verified .env. Python 3.6+."""
import json
import os
import re
import stat
import subprocess
import sys
import tempfile
import time
from pathlib import Path

from inventory import ROOT, PRIMARY, OLD, database_inventory, dotenv, psql, run, volume_signature, yii

STATE = Path('/opt/ablaki-backend/postgresql')
PHP = 'apiablakinru_php_1'
WORKER = 'ablaki-world-worker-production'
SOCKET = 'ablaki-world-socket-production'
UNSTARTED = 'ablaki-production_postgres_1'
DETACHED = 'ablakin-back_postgresdata'
# The exact mounts checked in the production inventory on 2026-12-05.
MOUNTS = {
    OLD: {'/data/postgres': 'apiablakinru_postgresdata',
          '/var/lib/postgresql/data': '87f0ef7375aae96f81f3157b749e2188b075757274ad65992abc078c5b3777be'},
    UNSTARTED: {'/data/postgres': 'ablaki-production_postgresdata',
                '/var/lib/postgresql/data': '2765ad2949eaaa311f2fb8990b00b3b9dd1f1d887eec763f3ff8e63b5daa19c0'},
}
DONE = STATE / 'environment-cleanup-complete'


def require(condition, message):
    if not condition:
        raise RuntimeError(message)


def docker(*args):
    return run(['docker', *args], timeout=210)


def existing_names():
    return set(docker('ps', '-a', '--format', '{{.Names}}').splitlines())


def inspect(name, fmt):
    return docker('inspect', '-f', fmt, name)


def check_primary():
    token = (STATE / 'id').read_text().strip()
    require(re.fullmatch('[0-9a-f]{64}', token), 'Invalid production ownership marker')
    label = '{{index .Labels "ru.ablaki.pg-production"}}'
    volume = 'ablaki-pg-production-data'
    require(docker('volume','inspect','-f',label,volume) == token, 'Unexpected production PostgreSQL volume')
    if PRIMARY not in existing_names():
        owner = STATE / 'owner'
        require(owner.is_file() and owner.stat().st_size > 0, 'Production PostgreSQL owner secret missing')
        docker('run','-d','--name',PRIMARY,'--network','apiablakinru_default','--restart','unless-stopped',
               '--label','ru.ablaki.pg-production='+token,'-v',volume+':/var/lib/postgresql/data',
               '-e','PGDATA=/var/lib/postgresql/data/pgdata','-v',str(owner)+':/run/secrets/pg-owner:ro',
               '-e','POSTGRES_PASSWORD_FILE=/run/secrets/pg-owner','-e','POSTGRES_DB=ablaki_production','postgres:11')
    require(inspect(PRIMARY, '{{index .Config.Labels "ru.ablaki.pg-production"}}') == token and
            inspect(PRIMARY,'{{range .Mounts}}{{if eq .Destination "/var/lib/postgresql/data"}}{{.Name}}{{end}}{{end}}') == volume,
            'Unexpected production PostgreSQL storage')
    if inspect(PRIMARY, '{{.State.Running}}') != 'true':
        docker('start',PRIMARY)
    for _ in range(60):
        if subprocess.call(['docker','exec',PRIMARY,'pg_isready','-q','-h','127.0.0.1']) == 0:
            break
        time.sleep(1)
    receipt = psql(PRIMARY, 'ablaki_production', 'SELECT release_sha FROM ablaki_cutover.receipt WHERE id=1;')
    require(receipt == '868d8aff5bdfc404f716141291f13ebaf09d942e', 'Production import receipt mismatch')
    env = dotenv()
    require(env.get('authenticated_in_production') and not env['enabled_mysql_keys'], 'Production .env did not authenticate')


def omit_service(text):
    """Remove only services.postgres and volumes.postgresdata. Preserve server-specific overrides."""
    keep = []
    section, skip = '', False
    for line in text.splitlines(True):
        if not line.strip() or line.lstrip().startswith('#'):
            keep.append(line)
            continue
        if not line.startswith(' '):
            section = line.partition(':')[0]
            skip = False
        elif re.match(r'^  \S', line):
            key = line.strip().partition(':')[0]
            skip = (section, key) in [('services','postgres'), ('volumes','postgresdata')]
        if not skip:
            keep.append(line)
    return ''.join(keep)


def retire_compose_service():
    config = ROOT / 'docker-compose.yaml'
    require(not config.is_symlink() and config.is_file(), 'Unexpected production Compose file')
    before = config.read_bytes()
    after = omit_service(before.decode('utf-8')).encode('utf-8')
    expected_services = set(run(['docker-compose','config','--services']).splitlines()) - {'postgres'}
    require({'php','nginx','composer'} <= expected_services, 'Wrong Compose installation')
    if after != before:
        # Compare normalized effective configurations without printing secrets. Both use the same project directory.
        effective = run(['docker-compose','config'])
        fd, tmp = tempfile.mkstemp(prefix='.postgres-compose-', suffix='.yml', dir=str(ROOT))
        try:
            with os.fdopen(fd, 'wb') as f:
                f.write(after)
            candidate = run(['docker-compose','-f',tmp,'config'])
            require(omit_service(effective).strip() == candidate.strip(), 'Compose change affects other resources')
            require(set(run(['docker-compose','-f',tmp,'config','--services']).splitlines()) == expected_services,
                    'Unexpected resulting services')
            require(config.read_bytes() == before, 'Compose changed concurrently')
            os.chmod(tmp, stat.S_IMODE(config.stat().st_mode))
            os.replace(tmp, str(config))
        finally:
            if os.path.exists(tmp):
                os.unlink(tmp)
    require('postgres' not in run(['docker-compose','config','--services']).splitlines(), 'Obsolete service is still declared')


ENV_PROBE = r"""
set_exception_handler(static function(Throwable $e){exit(1);});
if (getenv('PG_DB_HOST')!=='ablaki-pg-production' || getenv('PG_DB_PORT')!=='5432' ||
    getenv('PG_DB_NAME')!=='ablaki_production' || getenv('PG_DB_USER')!=='ablaki_app' || getenv('MYSQL_DB_HOST')) exit(1);
$db=new PDO('pgsql:host='.getenv('PG_DB_HOST').';port='.getenv('PG_DB_PORT').';dbname='.getenv('PG_DB_NAME'),
    getenv('PG_DB_USER'),getenv('PG_DB_PASSWORD'));
exit($db->query('SELECT release_sha FROM ablaki_cutover.receipt WHERE id=1')->fetchColumn()==='868d8aff5bdfc404f716141291f13ebaf09d942e'?0:1);
"""


def env_works(name):
    return subprocess.call(['docker','exec','--user','www-data',name,'php','-d','display_errors=0','-r',ENV_PROBE],
                           stdout=subprocess.DEVNULL,stderr=subprocess.DEVNULL) == 0


def refresh_worker():
    previous = WORKER + '-before-environment'
    names = existing_names()
    for name in (WORKER,previous):
        if name in names:
            require(inspect(name,'{{index .Config.Labels "ablaki.world.worker"}}') == 'production', 'Wrong worker owner')
    if WORKER in names and env_works(WORKER):
        if previous in names:
            require(inspect(previous,'{{.State.Running}}') == 'false', 'Previous worker still running')
            docker('rm',previous)
        return
    if previous not in names:
        require(WORKER in names, 'Production worker missing')
        docker('stop','--time','180',WORKER)
        docker('rename',WORKER,previous)
    elif WORKER in names:
        docker('stop','--time','180',WORKER)
        docker('rm',WORKER)
    try:
        run(['docker-compose','run','-d','--no-deps','--name',WORKER,'--label','ablaki.world.worker=production',
             '-e','WORLD_WORKER=1','--entrypoint','/bin/sh','php','/web/yii2/console/world-worker-loop.sh'])
        require(env_works(WORKER), 'Worker .env connection failed')
        docker('update','--restart','unless-stopped',WORKER)
    except Exception:
        if WORKER in existing_names():
            require(inspect(WORKER,'{{index .Config.Labels "ablaki.world.worker"}}') == 'production','Wrong replacement worker')
            docker('stop','--time','180',WORKER)
            docker('rm',WORKER)
        docker('rename',previous,WORKER)
        docker('start',WORKER)
        raise
    docker('rm',previous)


def prepare():
    check_primary()
    if DONE.is_file():
        require('postgres' not in run(['docker-compose','config','--services']).splitlines(), 'Obsolete Compose service reappeared')
    else:
        retire_compose_service()
    if not env_works(PHP):
        print('Reloading production PHP and cron with .env', flush=True)
        docker('exec',PHP,'service','cron','stop')
        try:
            with (ROOT / 'deploy/php-drain.sh').open() as drain:
                subprocess.run(['docker','exec','-i',PHP,'sh'],stdin=drain,check=True)
            run(['docker-compose','up','-d','--no-deps','--force-recreate','php'])
            for _ in range(100):
                if env_works(PHP) and subprocess.call(['docker','exec',PHP,'php','-r',
                        "exit(@fsockopen('127.0.0.1',9000)?0:1);"],stderr=subprocess.DEVNULL) == 0:
                    break
                time.sleep(1)
            else:
                raise RuntimeError('PHP did not become ready')
            run(['docker-compose','exec','-T','nginx','nginx','-s','reload'])
        finally:
            if PHP in existing_names() and inspect(PHP,'{{.State.Running}}') == 'true':
                docker('exec',PHP,'service','cron','start')
    refresh_worker()
    print('PHP and worker authenticated with the production .env; obsolete Compose service absent',flush=True)


def confirm_empty_server():
    dbs = database_inventory(OLD)
    require({d['name'] for d in dbs} == {'postgres','ablaki'} and
            all(not (d['tables'] or d['views'] or d['receipt'] or d['other_clients']) for d in dbs),
            'Old PostgreSQL has data or client connections')
    for db in ['postgres','ablaki','template1']:
        objects = psql(OLD,db,"""SELECT (SELECT count(*) FROM pg_namespace WHERE nspname !~ '^pg_' AND nspname NOT IN ('information_schema','public'))
            + (SELECT count(*) FROM pg_class WHERE relnamespace='public'::regnamespace)
            + (SELECT count(*) FROM pg_type WHERE typnamespace='public'::regnamespace)
            + (SELECT count(*) FROM pg_proc WHERE pronamespace='public'::regnamespace)
            + (SELECT count(*) FROM pg_largeobject_metadata)
            + (SELECT count(*) FROM pg_extension WHERE extname <> 'plpgsql');""")
        require(objects == '0','Unexpected objects in obsolete database ' + db)


def attached(volume):
    return docker('ps','-a','--filter','volume='+volume,'--format','{{.Names}}').splitlines()


def volume_id(volume):
    return docker('volume','inspect','-f','{{.Driver}}/{{.Name}}/{{.CreatedAt}}',volume)


def remove_retired(name, image):
    expected = MOUNTS[name]
    proof = STATE / ('empty-' + name + '.json')
    volumes = set(docker('volume','ls','-q').splitlines())
    present = name in existing_names()
    if present:
        cid = inspect(name,'{{.Id}}')
        project = 'apiablakinru' if name == OLD else 'ablaki-production'
        require(inspect(cid,'{{index .Config.Labels "com.docker.compose.project"}}/{{index .Config.Labels "com.docker.compose.service"}}')
                == project+'/postgres', 'Wrong owner of ' + name)
        mounts = json.loads(inspect(cid,'{{json .Mounts}}'))
        require(len(mounts) == len(expected) and all(m['Type']=='volume' and expected.get(m['Destination'])==m['Name']
                for m in mounts), 'Unexpected storage on ' + name)
        require(all(attached(v)==[name] for v in expected.values()), 'Volume shared with another container')
        if name == OLD:
            if inspect(cid,'{{.State.Running}}') == 'true':
                networks = json.loads(inspect(cid,'{{json .NetworkSettings.Networks}}'))
                require(set(networks) <= {'apiablakinru_default'}, 'Unexpected old database network')
                confirm_empty_server()
                # Fence published TCP clients and recheck using the local Unix socket.
                for net in networks:
                    docker('network','disconnect',net,cid)
                try:
                    confirm_empty_server()
                    require(volume_signature(image,expected['/var/lib/postgresql/data'])=='empty','Unexpected anonymous data')
                    proof.write_text(json.dumps({v:volume_id(v) for v in expected.values()}))
                    docker('stop','--time','60',cid)
                except Exception:
                    for net, settings in networks.items():
                        aliases = [a for alias in (settings.get('Aliases') or []) for a in ('--alias',alias)]
                        docker('network','connect',*aliases,net,cid)
                    raise
            require(proof.is_file(), 'Stopped old cluster has no empty-catalog verification')
        else:
            require(inspect(cid,'{{.State.Status}}')=='created','Unexpected state on retired installation')
            require(all(volume_signature(image,v)=='empty' for v in expected.values()), 'Inactive volumes contain data')
        docker('rm',cid)
    for volume in expected.values():
        if volume not in volumes:
            continue
        require(not attached(volume),'Volume still attached: '+volume)
        if name == OLD and volume == expected['/data/postgres']:
            require(proof.is_file() and json.loads(proof.read_text()).get(volume)==volume_id(volume),
                    'Cannot verify identity of detached PostgreSQL data')
        else:
            require(volume_signature(image,volume)=='empty','Detached volume contains data: '+volume)
        docker('volume','rm',volume)
        print('Removed obsolete volume '+volume,flush=True)


def finish(sha):
    require(run(['git','-c','safe.directory='+str(ROOT),'rev-parse','HEAD']) == sha,'Production checkout changed')
    check_primary()
    require('postgres' not in run(['docker-compose','config','--services']).splitlines(), 'Old service still configured')
    for name, apps in [(PHP,['api','backend','frontend','console']), (WORKER,['console']), (SOCKET,['console'])]:
        require(env_works(name),'Stale environment on '+name)
        for app in apps:
            info = yii(name,app)
            require(info['driver']=='pgsql' and info['database']['db']=='ablaki_production'
                    and info['database']['role']=='ablaki_app' and info['database']['cutover_receipt'],
                    'Unexpected live route on '+name+'/'+app)
    if DONE.is_file():
        return
    docker('exec', PHP, 'rm', '-f', '--', '/web/yii2/common/config/postgresql-production.json',
           '/web/yii2/common/config/postgresql-production.tmp')
    # Re-open connections after removing the file, before retiring any database storage.
    for name, app in [(PHP,'api'),(WORKER,'console'),(SOCKET,'console')]:
        info = yii(name,app)
        require(not info['route_json'] and info['database']['cutover_receipt'],'Credentials still depend on file')
    image = inspect(PRIMARY,'{{.Image}}')
    for name in MOUNTS:
        remove_retired(name,image)
    if DETACHED in docker('volume','ls','-q').splitlines():
        require(not attached(DETACHED) and volume_signature(image,DETACHED)=='empty','Detached project volume changed')
        docker('volume','rm',DETACHED)
    removed = {v for mounts in MOUNTS.values() for v in mounts.values()} | {DETACHED}
    require(not (set(MOUNTS) & existing_names()), 'Obsolete PostgreSQL container still present')
    require(not (removed & set(docker('volume','ls','-q').splitlines())), 'Obsolete PostgreSQL volume still present')
    DONE.write_text(sha+'\n')
    print('Production uses PG_DB_*; two obsolete PostgreSQL containers and their audited volumes retired.',flush=True)


if __name__ == '__main__':
    require(Path.cwd().resolve()==ROOT and sys.argv[1] in ('prepare','finish'),'Unexpected deployment context')
    if sys.argv[1]=='prepare':
        # The release runner already holds the operator lock.
        prepare()
    else:
        import fcntl
        with (ROOT / 'yii2/common/runtime/financial-maintenance/operator.lock').open() as lock:
            fcntl.flock(lock,fcntl.LOCK_EX | fcntl.LOCK_NB)
            finish(sys.argv[2])
