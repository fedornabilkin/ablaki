#!/bin/bash
# No inventory, file contents, configuration values or database rows leave this host.
set -euo pipefail
trap 'printf "FAILED_LINE %s\n" "$LINENO"' ERR
cd /var/www/api.ablakin.ru
[[ "$(pwd -P)" == /var/www/api.ablakin.ru ]]
[[ "$(git -c safe.directory="$PWD" rev-parse HEAD)" == c4d3c1ea0d43e4a4c0a04cdf67d7b00217a253a5 ]]
[[ "$(git -c safe.directory="$PWD" symbolic-ref --short HEAD)" == master ]]
[[ ! -e yii2/common/runtime/financial-maintenance/paused && ! -e yii2/common/runtime/financial-maintenance/world-release.pending ]]
python3 -B deploy/postgresql/environment.py verify-live c4d3c1ea0d43e4a4c0a04cdf67d7b00217a253a5 >/dev/null </dev/null
docker-compose exec -T php service cron status >/dev/null </dev/null
docker-compose exec -T nginx nginx -t >/dev/null </dev/null
python3 -B - <<'PY'
import os, json, shutil,sys
sys.path.insert(0,'deploy/postgresql')
from inventory import PRIMARY,psql,run
stats=json.loads(psql(PRIMARY,'ablaki_production',"""
BEGIN READ ONLY;
SELECT json_build_object(
'read_only', (current_setting('transaction_read_only') = 'on')::int,
'archive_enabled',(current_setting('archive_mode') <> 'off')::int,
'wal_archived',(SELECT (archived_count>0)::int FROM pg_stat_archiver),
'replication', (current_setting('wal_level') IN ('replica','logical'))::int,
'max_senders',current_setting('max_wal_senders')::int,
'data_mib',(SELECT ceil(sum(pg_database_size(datname))/1048576.0)::int FROM pg_database),
'wal_mib',(SELECT ceil(sum(size)/1048576.0)::int FROM pg_ls_waldir()),
'additional_spaces',(SELECT count(*) FROM pg_tablespace WHERE spcname NOT IN ('pg_default','pg_global')),
'other_databases',(SELECT count(*) FROM pg_database WHERE NOT datistemplate AND datname NOT IN ('postgres','ablaki_production')),
'db_major',current_setting('server_version_num')::int / 10000);
ROLLBACK;
"""))
stats.update(available_mib=shutil.disk_usage('/opt/ablaki-backend').free//1048576,
    docker_free_mib=int(run(['docker','exec',PRIMARY,'df','-Pk','/var/lib/postgresql/data']).splitlines()[-1].split()[3])//1024,
    ram_available_mib=int(next(l.split()[1] for l in open('/proc/meminfo') if l.startswith('MemAvailable:')))//1024,
    fpm_bind=int(run(['docker','inspect','--format','{{range .Mounts}}{{if eq .Destination "/web/yii2"}}{{.Source}}{{end}}{{end}}','apiablakinru_php_1'])==os.getcwd()+'/yii2'),
    old_cgi=int(os.path.isfile('yii2/api/web/index.php')),
    php_opcache=int(run(['docker','exec','apiablakinru_php_1','php','-r','echo (int)ini_get("opcache.enable");'])))
assert stats['read_only']==1 and stats['db_major']==16
assert all(type(x)==int and x>=0 for x in stats.values())
print('READINESS '+json.dumps(stats))
PY
