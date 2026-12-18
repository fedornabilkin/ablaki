"""Read only private statistics if the migration is in progress."""
import json,shutil,subprocess as sp,sys
from pathlib import Path
sys.path.insert(0,'/var/www/api.ablakin.ru/deploy/postgresql')
import inventory as iv
state=Path('/opt/ablaki-backend/postgresql')
report={'root':'production','disk':shutil.disk_usage(str(state)).free//2**20,'admitted':(state/'active16').exists()}
try:
    dbs=iv.run(['docker','ps','--filter','volume=ablaki-pg-production-16-data','--format','{{.Names}}']).splitlines()
    report['active']=len(dbs)
    for name in dbs:
        if not (name.startswith('ablaki-restore-') or name==iv.PRIMARY):
            continue
        report['stage']=name!=iv.PRIMARY
        report['restore']='pg_restore' in iv.run(['docker','exec',name,'sh','-c','cat /proc/[0-9]*/comm 2>/dev/null || true']).splitlines()
        report['state']=iv.psql(name,'ablaki_production',"""SELECT current_setting('server_version_num'),pg_database_size(current_database()),
            (SELECT count(*) FROM pg_indexes WHERE schemaname='public'),
            (SELECT count(*) FROM pg_tables WHERE schemaname='public'),
            (SELECT count(*) FROM pg_stat_progress_create_index),
            (SELECT count(*) FROM pg_stat_progress_analyze),
            (SELECT count(*) FROM pg_stat_activity WHERE pid<>pg_backend_pid() AND wait_event_type='Lock'),
            (SELECT count(*) FROM pg_stat_activity WHERE pid<>pg_backend_pid() AND state='active' AND query LIKE '%md5(string_agg%');""")
except Exception as exc:
    report['pending']=type(exc).__name__
print(json.dumps(report))
