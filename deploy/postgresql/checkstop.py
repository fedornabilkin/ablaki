import re,json,time,secrets
from switch_test import NGINX, SHA
from test_cluster import SOCKET, WORKER, PHP, verify_cluster, context, inspect, routes, need, run
from rehearse16 import docker, mark
need(context() is None and run(['git','rev-parse','HEAD'])==SHA, 'Test checkout only')
routes(verify_cluster(None))
run(['python3','-B','deploy/tests/deployed_release_api.py','test',SHA],timeout=130)
mark('ready11')
summary=[]
for label, name in [('web',NGINX),('ws',SOCKET),('worker',WORKER),('php',PHP)]:
    sig = inspect(name)['Config'].get('StopSignal') or 'TERM'
    need(re.fullmatch('[a-zA-Z0-9]+',sig),'Bad signal')
    events = docker('events','--since','15m','--until',str(int(time.time())-1),'--filter','container='+name,'--filter','event=die','--format','{{index .Actor.Attributes "exitCode"}}')
    summary.append(label+'-'+sig+'-'+','.join(re.findall('[0-9]+',events)[-1:]))
summary.append('cli'+str(int('php ' in docker('top',PHP,'-eo','args'))))
summary.append('stopSig'+str(int('--signal' in docker('stop','--help'))))
mark('ready11 '+' '.join(summary))
name='pg16-sig-'+secrets.token_hex(8)
docker('run','--name',name,'--network','none','--rm','-d','--entrypoint','node',inspect(SOCKET)['Image'],'-e','setInterval(() => {}, 10000)')
time.sleep(1)
docker('stop','--signal','SIGTERM','--time','6',name)
mark('ready11 '+' '.join(summary)+' test-TERM-done')
