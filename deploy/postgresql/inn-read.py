"""Read-only checks on the release host. Never forward raw logs, rows or exception text."""
import json
import os
import re
import subprocess
import sys

def worker(target):
    container = 'ablaki-world-worker-' + target
    running = subprocess.check_output(['docker','inspect','-f','{{.State.Running}}',container],timeout=6).strip()
    stream = subprocess.check_output(['docker','logs','--since','5m','--tail','300',container],
                                     stderr=subprocess.STDOUT, timeout=8)
    cycles = failed = 0
    for line in stream.splitlines():
        try:
            row = json.loads(line.decode('utf8'))
        except (ValueError, UnicodeError):
            continue
        if isinstance(row,dict) and all(type(row.get(k)) is int for k in ('dispatched','completed','failed')):
            cycles += 1
            failed += row['failed']
    return dict(worker_running=int(running==b'true'), worker_cycles_5m=cycles, worker_failures_5m=failed)

def guest_test(psql, container, db):
    # Resolve this public building locally. Only counts may leave the test host.
    key = psql(container, db, "BEGIN READ ONLY; SELECT min(id) FROM world_node WHERE root_id=(SELECT active_world_id FROM world_registry WHERE id=1) AND code='npc-bot-inn' AND status='active' AND visibility='public' HAVING count(*)=1; ROLLBACK;").strip()
    if not re.fullmatch('[1-9][0-9]{0,15}', key):
        return {'guest_inn_visible': 0}
    sys.path.insert(0, 'deploy/tests')
    from http_fixture import request
    port = subprocess.check_output(['docker-compose','port','nginx','80'], timeout=8).decode().strip().rsplit(':',1)[1]
    info = request(int(port), 'GET', '/v1/world/atlas?id=' + key, 200)['path'][-1]
    if info['id'] != int(key) or type(info['presence_count']) is not int:
        raise ValueError()
    summary = dict(guest_inn_visible=1, guest_inn_occupancy=info['presence_count'])
    market = psql(container,db,"BEGIN READ ONLY; SELECT min(s.node_id) FROM world_npc_market m JOIN craft_storage s ON s.id=m.storage_id JOIN world_npc_policy p ON p.bot_user_id=m.bot_user_id AND p.city_node_id=m.city_id AND p.enabled=1 JOIN world_registry r ON r.active_world_id=p.world_id AND r.id=1 HAVING count(*)=1; ROLLBACK;").strip()
    if re.fullmatch('[1-9][0-9]{0,15}',market):
        goods=request(int(port),'GET','/v1/world/atlas?view=stalls&id='+market,200)['items']
        summary['catalogue_count']=len(goods)
        for code in ('classic-water','classic-fibre','world-carrot','world-carrot-seed','classic-herb'):
            summary['offer_'+code.replace('-','_')]=sum(g['quantity'] for g in goods if g['item_code']==code)
    return summary

def audit(target):
    base = '/var/code/ablaki'
    if target != 'test' or os.getcwd() != base:
        raise ValueError()
    sys.path.insert(0, 'deploy/postgresql')
    from inventory import run, psql, TEST
    if run(['git','-c','safe.directory='+base,'symbolic-ref','--short','HEAD']) != 'test':
        raise ValueError()
    if run(['git','-c','safe.directory='+base,'rev-parse','HEAD']) != '9ff554ea3adae5d236f16f4059ac09f8a7b1fae1':
        raise ValueError()
    from test_cluster import context, env, verify_cluster
    db = env(verify_cluster(context()))['POSTGRES_DB']
    value = psql(TEST,db,SQL)
    data = json.loads(value)
    if data.get('pg16') != 1 or data.get('readonly') != 1:
        raise ValueError()
    if target == 'test':
        try:
            report=subprocess.run(['docker-compose','exec','-T','-e',
                'PGOPTIONS=-c default_transaction_read_only=on -c statement_timeout=2500 -c lock_timeout=250',
                'php','php','-d','display_errors=0','-d','log_errors=0'],input=PHP.strip().encode(),stdout=subprocess.PIPE,
                stderr=subprocess.DEVNULL,timeout=16)
            if report.returncode:
                data['read_check_failed']=abs(report.returncode)
            else:
                data.update(json.loads(report.stdout))
        except Exception:
            data['read_check_unavailable']=1
        try:
            data.update(guest_test(psql, TEST, db))
        except Exception:
            data['guest_inn_unverified'] = 1
    try:
        data.update(worker(target))
    except Exception:
        data['worker_unknown'] = 1
    if any(not re.fullmatch('[a-z][a-z0-9_]{0,85}', k) or (v is not None and (type(v) is not int or v<0)) for k,v in data.items()):
        raise ValueError()
    print('INN_SUMMARY ' + json.dumps(data, sort_keys=True, separators=(',',':')))

try:
    audit(sys.argv[1])
except Exception:
    raise SystemExit('Read-only snapshot unavailable')
