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
  pg+=' '+''.join(str(int(o)) for o in [r['db']==name,r['role']==e['POSTGRES_USER'],r['addr'].split('/')[0]==db['NetworkSettings']['Networks']['ablaki_default']['IPAddress'],r['port']==5432])
 except Exception:pg+=' x'
mark(pg+' sha'+run(['git','rev-parse','--short','HEAD']))
from shutil import disk_usage
def df(path):return disk_usage(path).free//1048576
net=json.loads(docker('network','inspect','ablaki_default'))[0]['Containers']
known=apps+['ablaki_nginx_1',TEST]
safe=all(n['Name'] in known for n in net.values())
disk=df('/opt/ablaki-backend-test')
image=run(['docker','images','postgres','--format','{{.Tag}}']).split()
pin='postgres@sha256:dd2bf3ce2dc83a81674cf7f217fcfd8a5009a4b325dda5b843bfee82a06cff6f'
ready=any(pin in json.loads(docker('image','inspect','postgres:'+t))[0]['RepoDigests'] for t in image if t.startswith('16'))
defaults=psql(TEST,name,"""select count(*) filter(where datname!=current_database()),count(*) filter(where client_addr is not null and not (client_addr << '192.168.22.0/24'::cidr)) from pg_stat_activity where backend_type='client backend';
select count(*) from pg_db_role_setting;
select count(*) from pg_namespace where nspname !~ '^pg_' and nspname not in ('information_schema','public');
select count(*) from pg_class where relnamespace='public'::regnamespace and relkind in ('m','f','p');
select count(*) from pg_class where relnamespace='public'::regnamespace and relkind='r' and relpersistence != 'p';
select count(*) from pg_tables where schemaname='public' and tableowner<>current_user;
select count(*) from pg_default_acl;
select count(*) from pg_database where datname='postgres' and pg_database_size(datname)>20971520;
select count(*) from pg_stat_activity where backend_type='client backend' and current_user<>usename;
select count(*) from pg_roles where rolname=current_user and rolsuper;
select count(*) from pg_roles where rolname=current_user and rolname='postgres';
""")
assert re.fullmatch('[0-9|\n]+',defaults)
cb=Path('/opt/ablaki-backend-test/backups')
b=sum(1 for p in cb.iterdir() if p.is_file() and p.stat().st_size>10000) if cb.is_dir() else 0
ver=run(['docker-compose','version','--short'])
assert re.fullmatch('[0-9.]+',ver)
attrs=[safe, ready, '16' in image, Path('docker-compose.override.yaml').exists(), Path('docker-compose.yml').exists(), Path('/var/code/ablaki/.env').is_symlink(), name=='postgres',e['POSTGRES_USER']==name, Path('/opt/ablaki-backend-test').stat().st_dev==Path('/var/code/ablaki').stat().st_dev]
flags=''.join(str(int(x)) for x in attrs)
mark('routes'+pg.split(' net')[1]+' flags'+flags+' counts '+defaults.replace('\n','-')+' ctlFree'+str(disk)+'MiB backups'+str(b)+' compose'+ver+' docker'+docker('version','--format','{{.Server.Version}}')+' py'+str(sys.version_info[:2]))
assert flags[0]=='1' and all(x in pg for x in ('PG110016','1111')) and min(disk,free)>2000
addr=','.join(x['IPv4Address'].split('/')[0] for x in net.values())
assert re.fullmatch('[0-9.,]+',addr)
stats=psql(TEST,name,"""select count(*), count(*) filter(where client_addr::text = any(string_to_array('%s',','))),
count(*) filter(where backend_type='client backend' and not (client_addr::text=any(string_to_array('%s',',')))),
count(*) filter(where state='active'),count(*) filter(where xact_start is not null)
from pg_stat_activity where backend_type='client backend' and pid<>pg_backend_pid();
select count(*) from pg_authid where rolname=current_user and rolpassword like 'md5%%';
select count(*) from pg_class where relkind='S' and relnamespace='public'::regnamespace;
select count(*) from pg_catalog.pg_database where datname=current_database() and datacl is not null;
select count(*) from pg_collation where collprovider='i';"""%(addr,addr))
assert re.fullmatch('[0-9|\n]+',stats)
short='clients '+stats.replace('\n','-')
mark(short+' pull')
if not ready:
 item=subprocess.run(['docker','pull',pin],stdout=subprocess.PIPE,stderr=subprocess.STDOUT,timeout=240)
 if item.returncode:
  detail=item.stdout.decode().lower()
  mark(short+' pull '+next((k for k in ('rate limit','timeout','denied','not found','manifest unknown','no space','forbidden','network','certificate') if k in detail),'failed'))
  sys.exit(1)
mark(short+' image')
result=docker('run','--rm','--network','none','--entrypoint','sh',pin,'-ec','postgres -V; locale -a | grep -ix en_US.utf8')
assert '16.16' in result and 'en_us.utf8' in result.lower()
mark(short+' PG16.16 locale OK free'+str(df('/opt/ablaki-backend-test')))
