import os,sys,subprocess,re,json
from pathlib import Path
assert Path.cwd()==Path('/var/code/ablaki')
sys.path.insert(0,'deploy/postgresql')
from inventory import TEST,psql,run,yii
def docker(*args):return run(['docker',*args])
def info(c):return json.loads(docker('inspect',c))[0]
def env(c):return dict(x.split('=',1) for x in c['Config']['Env'])
def mark(x):print('status='+x,flush=True)
mark('checkout')
assert run(['git','symbolic-ref','--quiet','--short','HEAD'])=='test'
mark('docker')
db=info(TEST)
e=env(db)
mark('labels')
assert e['PGDATA']=='/data/postgres' and db['Config']['Labels']['com.docker.compose.project']=='ablaki'
mark('volume')
vol=next(m['Name'] for m in db['Mounts'] if m['Destination']==e['PGDATA'])
mark('name')
name=e['POSTGRES_DB']
assert name!='ablaki_production'
mark('query')
data=psql(TEST,name,"""select current_setting('server_version_num'),current_setting('wal_level'),pg_database_size(current_database())/1048576,
(select count(*) from pg_database where not datistemplate and datname not in (current_database(),'postgres')),
(select count(*) from pg_roles where rolname !~ '^pg_' and rolname<>current_user),
(select count(*) from pg_extension where extname!='plpgsql'),
(select count(*) from pg_class where relkind='r' and relnamespace='public'::regnamespace),
(select count(*) from pg_stat_activity where backend_type='client backend' and pid<>pg_backend_pid()),
(select count(*) from pg_tablespace where spcname not in ('pg_default','pg_global')),
(select count(*) from pg_largeobject_metadata),
(select count(*) from pg_replication_slots),
(select count(*) from pg_prepared_xacts),
current_setting('lc_collate'),current_setting('server_encoding'),
current_user=(select pg_get_userbyid(datdba) from pg_database where datname=current_database()),
current_setting('archive_mode'),current_setting('data_checksums');""").split('|')
mark('metrics')
v,wal,mb,extra,roles,ext,tables,clients,spaces,lo,slots,prepared,loc,enc,owner,archive,checks=data
assert all(re.fullmatch('[a-zA-Z0-9._-]+',v) for v in data)
free=int(docker('exec',TEST,'sh','-ec',"df -Pk /data/postgres|tail -1").split()[3])//1024
pg='PG'+v+' '+wal+' '+mb+'MiB free'+str(free)+'MiB db'+extra+' roles'+roles+' ext'+ext+' tables'+tables+' sessions'+clients+' ts'+spaces+' lo'+lo+' slots'+slots+' tx'+prepared+' '+loc+' '+enc+' own'+owner+' arch'+archive+' crc'+checks
mark(pg)
apps=['ablaki_php_1','ablaki-world-worker-test','ablaki-world-socket-test']
c=info(apps[0])
flags=[vol=='ablaki_postgresdata', 'ablaki_default' in db['NetworkSettings']['Networks'],e['POSTGRES_USER']==env(c).get('PG_DB_USER'),name==env(c).get('PG_DB_NAME'),env(c).get('PG_DB_HOST')=='postgres',e['POSTGRES_PASSWORD']==env(c).get('PG_DB_PASSWORD'),os.path.isfile('docker-compose.override.yml'),db['HostConfig']['PortBindings'] is not None,os.path.exists('/opt/ablaki-backend-test/backups'),os.path.exists('/opt/ablaki-backend-test/world-activation.pending'), Path('/opt/ablaki-backend-test').is_dir()]
pg+=' env'+''.join(str(int(x)) for x in flags)+' net'+str(len(json.loads(docker('network','inspect','ablaki_default'))[0]['Containers']))
mark(pg)
for item in apps:
 try:
  r=yii(item,'api' if item==apps[0] else 'console')['database']
  pg+=' '+str(int(r['db']==name and r['role']==e['POSTGRES_USER'] and r['addr']==db['NetworkSettings']['Networks']['ablaki_default']['IPAddress']))
 except Exception:pg+=' x'
mark(pg+' sha'+run(['git','rev-parse','--short','HEAD']))
