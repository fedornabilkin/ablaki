import json, sys, os, re
try:
    if os.getcwd()!='/var/code/ablaki' or sys.argv[1]!='test':
        raise ValueError()
    sys.path.insert(0,'deploy/postgresql')
    from inventory import psql, TEST, run
    from test_cluster import context, env, verify_cluster
    if run(['git','-c','safe.directory=/var/code/ablaki','symbolic-ref','--short','HEAD'])!='test':
        raise ValueError()
    db=env(verify_cluster(context()))['POSTGRES_DB']
    for row in json.loads(psql(TEST,db,SQL)):
        if any(type(v) not in (int,bool) and not re.fullmatch('[a-zA-Z_]{1,32}',v) for v in row.values()):
            raise ValueError()
        print('COVERAGE',*[row[k] for k in ('actor','depth','node_type','visibility','anchor','visible_parent','has_pos','amount','owners')])
except Exception:
    raise SystemExit('No test aggregate')
