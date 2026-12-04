"""Read-only Ablaki database inventory. Run on the release host with Python 3.6+."""
import json
import re
import shutil
import subprocess
from pathlib import Path


ROOT = Path('/var/www/api.ablakin.ru')
PRIMARY = 'ablaki-pg-production'
OLD = 'apiablakinru_postgres_1'
TEST = 'ablaki_postgres_1'
PG_KEYS = ('PG_DB_HOST', 'PG_DB_PORT', 'PG_DB_NAME', 'PG_DB_USER', 'PG_DB_PASSWORD')


def run(args, data=None, cwd=None, timeout=100):
    child = subprocess.run(args, cwd=cwd, input=data, stdout=subprocess.PIPE,
                           stderr=subprocess.PIPE, timeout=timeout, universal_newlines=True)
    if child.returncode:
        # A driver failure can contain a DSN. Do not copy stderr to the report.
        raise RuntimeError('command failed, exit {}'.format(child.returncode))
    return child.stdout.strip()


def probe(fn, *args):
    try:
        return fn(*args)
    except (OSError, ValueError, RuntimeError, subprocess.TimeoutExpired) as exc:
        return {'unverified': type(exc).__name__}


def containers():
    template = ('{{.Name}}|{{.Config.Image}}|{{.State.Status}}|'
                '{{index .Config.Labels "com.docker.compose.project"}}|{{index .Config.Labels "com.docker.compose.service"}}|'
                '{{range .Mounts}}{{if eq .Type "volume"}}{{.Name}}={{.Destination}};{{end}}{{end}}|'
                '{{range $n,$v := .NetworkSettings.Networks}}{{$n}};{{end}}|{{json .NetworkSettings.Ports}}')
    names = run(['docker', 'ps', '-a', '--format', '{{.Names}}']).splitlines()
    result = []
    for name in sorted(n for n in names if n.startswith(('ablaki', 'apiablakinru'))):
        _, image, status, project, service, volumes, networks, ports = run(['docker', 'inspect', '-f', template, name]).split('|')
        result.append(dict(name=name, image=image, status=status, project=project, service=service,
                           volumes=volumes.strip(';').split(';') if volumes else [],
                           networks=networks.strip(';').split(';') if networks else [],
                           ports=json.loads(ports)))
    return result


def psql(container, database, sql):
    cmd = ['docker', 'exec', '-i', '--user', 'postgres', '-e',
           'PGOPTIONS=-c default_transaction_read_only=on -c statement_timeout=20000 -c lock_timeout=1500',
           container, 'sh', '-ec',
           'exec psql -X -w -qAt -v ON_ERROR_STOP=1 -U "${POSTGRES_USER:-postgres}" -d "$1"', 'sh', database]
    return run(cmd, sql)


def database_inventory(container):
    sql = """SELECT json_build_object('name',datname,'bytes',pg_database_size(datname),
              'other_clients',(SELECT count(*) FROM pg_stat_activity a WHERE a.datid=d.oid
                               AND a.backend_type='client backend' AND a.pid<>pg_backend_pid()))
             FROM pg_database d WHERE datallowconn AND NOT datistemplate ORDER BY datname;"""
    databases = [json.loads(row) for row in psql(container, 'postgres', sql).splitlines()]
    for db in databases:
        query = """SELECT json_build_object('tables',count(*) FILTER(WHERE c.relkind IN ('r','p')),
                 'views',count(*) FILTER(WHERE c.relkind IN ('v','m')),
                 'receipt',to_regclass('ablaki_cutover.receipt') IS NOT NULL)
                 FROM pg_class c JOIN pg_namespace n ON n.oid=c.relnamespace
                 WHERE n.nspname !~ '^pg_' AND n.nspname NOT IN ('information_schema','ablaki_cutover');"""
        db.update(json.loads(psql(container, db['name'], query)))
        if db['receipt']:
            db['cutover'] = json.loads(psql(container, db['name'],
                "SELECT row_to_json(r) FROM ablaki_cutover.receipt r WHERE id=1;"))
        if container == OLD and db['tables']:
            # Check for actual data without returning any row or relying on stale reltuples.
            counts = psql(container, db['name'], r"""
                SELECT format('SELECT EXISTS (SELECT FROM %I.%I LIMIT 1)::int;', n.nspname,c.relname)
                FROM pg_class c JOIN pg_namespace n ON n.oid=c.relnamespace
                WHERE c.relkind IN ('r','p') AND n.nspname !~ '^pg_' AND n.nspname <> 'information_schema'
                \gexec
            """)
            db['nonempty_tables'] = sum(int(line) for line in counts.splitlines())
    return databases


YII = r"""
chdir('/web/yii2'); define('YII_DEBUG',false); define('YII_ENV','prod');
require 'vendor/autoload.php'; require 'vendor/yiisoft/yii2/Yii.php'; require 'common/config/bootstrap.php';
$app=$argv[1]; require "$app/config/bootstrap.php";
$cfg=yii\helpers\ArrayHelper::merge(require 'common/config/main.php',getLocalConfig('common/config/main-local.php'),require "$app/config/main.php");
if ($app!=='api') $cfg=yii\helpers\ArrayHelper::merge($cfg,getLocalConfig("$app/config/main-local.php"));
$entry=$app==='console'?'yii':"$app/web/index.php";
$routed=strpos(file_get_contents($entry),'productionDatabaseConfig($config)')!==false;
$override=$routed && is_file('common/config/postgresql-production.json');
if ($routed) $cfg=productionDatabaseConfig($cfg);
$db=Yii::createObject($cfg['components']['db']); $db->open();
if ($db->driverName==='pgsql') {
    $db->createCommand('SET default_transaction_read_only=on')->execute();
    $info=$db->createCommand("SELECT current_database() db,current_user AS role,inet_server_addr()::text addr,
        inet_server_port() port,to_regclass('ablaki_cutover.receipt') IS NOT NULL AS cutover_receipt")->queryOne();
} elseif ($db->driverName==='mysql') {
    $db->createCommand('SET SESSION TRANSACTION READ ONLY')->execute();
    $info=$db->createCommand('SELECT DATABASE() db,CURRENT_USER() AS role,@@hostname addr,@@port port')->queryOne();
} else { exit(2); }
echo json_encode(['driver'=>$db->driverName,'database'=>$info,'route_json'=>$override,
   'pg_env_host'=>getenv('PG_DB_HOST'),'pg_env_port'=>getenv('PG_DB_PORT'),'mysql_env_set'=>(bool)getenv('MYSQL_DB_HOST')]);
"""


def yii(container, app):
    return json.loads(run(['docker', 'exec', '--user', 'www-data', container, 'php',
                           '-d', 'display_errors=0', '-r', YII, app]))


def dotenv():
    values = {}
    repeats = set()
    for line in (ROOT / '.env').read_text().splitlines():
        m = re.match(r'^\s*(?:export\s+)?((?:PG|MYSQL)_DB_[A-Z]+)\s*=\s*(.*)$', line)
        if not m:
            continue
        key, value = m.groups()
        if key in values:
            repeats.add(key)
        value = value.strip()
        if len(value) >= 2 and value[0] == value[-1] and value[0] in ('"', "'"):
            value = value[1:-1]
        else:
            value = re.split(r'\s+#', value, maxsplit=1)[0].strip()
        values[key] = value
    result = {k: values.get(k) for k in PG_KEYS if k != 'PG_DB_PASSWORD'}
    result.update(password_present=bool(values.get('PG_DB_PASSWORD')), duplicates=sorted(repeats),
                  enabled_mysql_keys=sorted(k for k in values if k.startswith('MYSQL_') and values[k]))
    expected = (PRIMARY, '5432', 'ablaki_production', 'ablaki_app')
    if tuple(result[k] for k in PG_KEYS[:4]) == expected and result['password_present'] and not repeats:
        # Only send to the known private production cluster, via stdin. Never log the password.
        check = """$p=new PDO('pgsql:host=ablaki-pg-production;port=5432;dbname=ablaki_production','ablaki_app',stream_get_contents(STDIN));
                  echo $p->query("SELECT current_database()||'/'||current_user WHERE to_regclass('ablaki_cutover.receipt') IS NOT NULL")->fetchColumn();"""
        result['authenticated_in_production'] = probe(run, ['docker','exec','-i','--user','www-data','apiablakinru_php_1',
            'php','-d','display_errors=0','-r',check], values['PG_DB_PASSWORD']) == 'ablaki_production/ablaki_app'
    return result


def legacy():
    php = """require 'root.php'; require 'app/init.php';
             echo json_encode((new Mysql())->super_query('SELECT DATABASE() db,CURRENT_USER() AS account,
                  @@hostname host,@@port port,@@session.tx_read_only AS session_read_only'));"""
    return json.loads(run(['php','-d','display_errors=0','-r',php], cwd='/var/www/ablaki.ru'))


def pg_volumes(rows):
    names = {v for v in run(['docker', 'volume', 'ls', '-q']).splitlines()
             if v.startswith(('ablaki', 'apiablakinru')) and ('postgres' in v or '-pg-' in v)}
    for row in rows:
        if row['service'] == 'postgres' or row['name'] == PRIMARY:
            names.update(v.split('=', 1)[0] for v in row['volumes'])
    result = {}
    for name in sorted(names):
        result[name] = run(['docker','ps','-a','--filter','volume='+name,'--format','{{.Names}}']).splitlines()
    return result


def volume_signature(image, volume):
    check = """cd /var/lib/postgresql/data && test -r . && test -x . || exit 1
for f in PG_VERSION pgdata/PG_VERSION; do
  if [ -f "$f" ]; then printf 'initialized PostgreSQL '; cat "$f"; exit; fi
done
if [ -z "$(ls -A .)" ]; then echo empty; else echo 'nonempty; no PG_VERSION at expected paths'; fi"""
    mount = 'type=volume,source={},target=/var/lib/postgresql/data,readonly,volume-nocopy'.format(volume)
    run(['docker','volume','inspect','-f','{{.Name}}',volume])
    return run(['docker','run','--rm','--read-only','--network','none','--cap-drop=ALL',
                '--security-opt','no-new-privileges','--user','postgres','--mount',mount,'--entrypoint','sh',
                image,'-ec',check])


def unstarted_storage(row):
    image = run(['docker','inspect','-f','{{.Image}}',row['name']])
    results = {}
    for item in row['volumes']:
        volume, dest = item.split('=',1)
        if dest not in ('/data/postgres','/var/lib/postgresql/data'):
            continue
        results[volume] = probe(volume_signature, image, volume)
    return results


def compose_postgres():
    # Inspect the resolved operator-owned Compose override. Never log the full configuration.
    config = run(['docker-compose','config'], cwd=str(ROOT))
    section = re.search(r'^  postgres:\s*\n(.*?)(?=^  [\w.-]+:\s*$|^\S|\Z)', config, re.M | re.S)
    if not section:
        return {'declared': False}
    ports = re.search(r'^    ports:\s*\n(.*?)(?=^    \w|\Z)', section.group(1), re.M | re.S)
    bindings = []
    for line in (ports.group(1).splitlines() if ports else []):
        if re.fullmatch(r"""[\s\-'"0-9.:/a-z]+""", line) and not re.search(r'[a-z]{6,}',line.strip('- ')):
            bindings.append(line.strip())
        elif re.fullmatch(r'\s*(?:-\s*)?(?:published|target|protocol|mode|host_ip):\s*[\w.\'"-]+\s*',line):
            bindings.append(line.strip())
    return {'declared': True, 'resolved_ports': bindings}


def main():
    report = {'containers': containers(), 'dotenv': probe(dotenv), 'legacy': probe(legacy),
              'production_compose_postgres': probe(compose_postgres)}
    names = {row['name'] for row in report['containers']}
    report['postgres'] = {name: probe(database_inventory, name) for name in [PRIMARY, OLD, TEST] if name in names}
    report['postgres_volumes'] = probe(pg_volumes, report['containers'])
    report['unstarted_storage'] = {r['name']: probe(unstarted_storage, r) for r in report['containers']
                                    if r['service'] == 'postgres' and r['status'] == 'created'}
    image = run(['docker','inspect','-f','{{.Image}}',PRIMARY])
    report['detached_storage'] = {name: probe(volume_signature, image, name)
                                  for name, clients in report['postgres_volumes'].items()
                                  if not clients and name.startswith(('ablaki', 'apiablakinru')) and name.endswith('_postgresdata')}
    report['routes'] = {}
    for row in report['containers']:
        if row['status'] != 'running':
            continue
        name = row['name']
        apps = ['api','backend','frontend','console'] if row['service'] == 'php' and 'worker' not in name else []
        if name.startswith(('ablaki-world-worker-', 'ablaki-world-socket-')):
            apps = ['console']
        if apps:
            report['routes'][name] = {app: probe(yii, name, app) for app in apps}
    report['host_services'] = {s: probe(run, ['systemctl','show','-p','Id','-p','LoadState','-p','ActiveState',s+'.service'])
                               for s in ['mariadb','mysql','postgresql']}
    if shutil.which('pg_lsclusters'):
        report['host_pg_clusters'] = probe(run, ['pg_lsclusters','-h'])
    print(json.dumps(report, ensure_ascii=False, indent=2))


if __name__ == '__main__':
    main()
