"""Verify the production PostgreSQL installation and refresh application containers. Python 3.6+."""
import re
import subprocess
import sys
import time
from pathlib import Path

from inventory import ROOT, PRIMARY, dotenv, psql, run, yii

STATE = Path('/opt/ablaki-backend/postgresql')
PHP = 'apiablakinru_php_1'
WORKER = 'ablaki-world-worker-production'
SOCKET = 'ablaki-world-socket-production'


def require(condition, message):
    if not condition:
        raise RuntimeError(message)


def docker(*args):
    return run(['docker', *args], timeout=210)


def existing_names():
    return set(docker('ps', '-a', '--format', '{{.Names}}').splitlines())


def inspect(name, fmt):
    return docker('inspect', '-f', fmt, name)


IMAGE16 = 'postgres@sha256:dd2bf3ce2dc83a81674cf7f217fcfd8a5009a4b325dda5b843bfee82a06cff6f'
DATA11 = PRIMARY + '-data'
DATA16 = PRIMARY + '-16-data'


def production_volume(token):
    marker = STATE / 'active16'
    require(not marker.is_symlink(), 'Unexpected production PostgreSQL marker')
    if marker.exists():
        require(marker.is_file() and marker.read_text().strip() == token, 'Invalid PostgreSQL 16 admission')
        require(not docker('ps','-q','--filter','volume='+DATA11), 'Production PostgreSQL 11 still running')
        return DATA16, 16, IMAGE16
    require(DATA16 not in docker('volume','ls','-q').splitlines(),
            'PostgreSQL 16 volume exists without admission. Refusing automatic fallback')
    return DATA11, 11, 'postgres:11'


def start_existing(volume, major, image, token):
    require(not docker('ps','-aq','--filter','volume='+volume), 'Production volume already attached')
    # Never run initdb from the release runner, even on a correctly labelled but empty volume.
    docker('run','-d','--name',PRIMARY,'--network','apiablakinru_default','--restart','unless-stopped',
           '--label','ru.ablaki.pg-production='+token,'-v',volume+':/var/lib/postgresql/data',
           '-e','PGDATA=/var/lib/postgresql/data/pgdata','--user','postgres','--entrypoint','sh',image,
           '-ec','test "$(cat "$PGDATA/PG_VERSION")" = "$1" && exec postgres','pg-existing',str(major))


def check_primary():
    token = (STATE / 'id').read_text().strip()
    require(re.fullmatch('[0-9a-f]{64}', token), 'Invalid production ownership marker')
    label = '{{index .Labels "ru.ablaki.pg-production"}}'
    volume, major, image = production_volume(token)
    require(docker('volume','inspect','-f',label,volume) == token, 'Unexpected production PostgreSQL volume')
    if PRIMARY not in existing_names():
        start_existing(volume, major, image, token)
    require(inspect(PRIMARY, '{{index .Config.Labels "ru.ablaki.pg-production"}}') == token and
            inspect(PRIMARY,'{{range .Mounts}}{{if eq .Destination "/var/lib/postgresql/data"}}{{.Name}}{{end}}{{end}}') == volume,
            'Unexpected production PostgreSQL storage')
    require(inspect(PRIMARY,'{{.Image}}') == docker('image','inspect','--format','{{.Id}}',image),
            'Unexpected production PostgreSQL image')
    if inspect(PRIMARY, '{{.State.Running}}') != 'true':
        docker('start',PRIMARY)
    for _ in range(60):
        if subprocess.call(['docker','exec',PRIMARY,'pg_isready','-q','-h','127.0.0.1']) == 0:
            break
        time.sleep(1)
    else:
        raise RuntimeError('Production PostgreSQL not ready')
    version = psql(PRIMARY, 'ablaki_production', "SELECT current_setting('server_version_num')::int/10000;")
    require(version == str(major), 'Production PostgreSQL version mismatch')
    receipt = psql(PRIMARY, 'ablaki_production', 'SELECT release_sha FROM ablaki_cutover.receipt WHERE id=1;')
    require(receipt == '868d8aff5bdfc404f716141291f13ebaf09d942e', 'Production import receipt mismatch')
    env = dotenv()
    require(env.get('authenticated_in_production') and not env['enabled_mysql_keys'], 'Production .env did not authenticate')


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
    if WORKER in names and env_works(WORKER) and inspect(WORKER,'{{.Image}}') == inspect(PHP,'{{.Image}}'):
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
    require('postgres' not in run(['docker-compose','config','--services']).splitlines(), 'Obsolete Compose service reappeared')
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


def finish(sha):
    require(run(['git','-c','safe.directory='+str(ROOT),'rev-parse','HEAD']) == sha,'Production checkout changed')
    check_primary()
    require('postgres' not in run(['docker-compose','config','--services']).splitlines(), 'Old service still configured')
    require(inspect(WORKER,'{{.Image}}') == inspect(PHP,'{{.Image}}'), 'Worker image differs from PHP')
    for name, apps in [(PHP,['api','backend','frontend','console']), (WORKER,['console']), (SOCKET,['console'])]:
        require(env_works(name),'Stale environment on '+name)
        for app in apps:
            info = yii(name,app)
            require(info['driver']=='pgsql' and info['database']['db']=='ablaki_production'
                    and info['database']['role']=='ablaki_app' and info['database']['cutover_receipt'],
                    'Unexpected live route on '+name+'/'+app)


def verify_live(sha):
    # The release runner holds the operator lock. Never drain or recreate a service here.
    require((STATE / 'active16').is_file(), 'PostgreSQL 16 is not active')
    for name in (PRIMARY, PHP, WORKER, SOCKET):
        require(inspect(name, '{{.State.Running}}') == 'true', 'Service not running: ' + name)
    finish(sha)


if __name__ == '__main__':
    require(Path.cwd().resolve()==ROOT and sys.argv[1] in ('prepare','worker','finish','verify-live'),'Unexpected deployment context')
    if sys.argv[1]=='prepare':
        # The release runner already holds the operator lock.
        prepare()
    elif sys.argv[1]=='verify-live':
        verify_live(sys.argv[2])
    elif sys.argv[1]=='worker':
        refresh_worker()
    else:
        import fcntl
        with (ROOT / 'yii2/common/runtime/financial-maintenance/operator.lock').open() as lock:
            fcntl.flock(lock,fcntl.LOCK_EX | fcntl.LOCK_NB)
            finish(sys.argv[2])
