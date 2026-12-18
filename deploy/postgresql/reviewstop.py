import re,json,time,secrets,traceback
from switch_test import NGINX,SHA
from test_cluster import SOCKET, WORKER, PHP, verify_cluster, context, inspect, routes, need, run, CONTROL
from rehearse16 import docker, mark
need(context() is None and run(['git','rev-parse','HEAD'])==SHA, 'Test checkout only')
routes(verify_cluster(None))
summary=[]
for path in CONTROL.parent.glob('pg16-tools.*/progress'):
    if not path.is_symlink() and (path.parent/'checkstop.py').is_file():
        data=path.read_text()
        summary.append('check'+ '-'.join(re.findall('checkstop.py", line ([0-9]+)',data))+'-'+ '-'.join(re.findall('command failed, exit ([0-9]+)',data)))
for label,name in [('web',NGINX),('ws',SOCKET),('worker',WORKER),('php',PHP)]:
    sig=inspect(name)['Config'].get('StopSignal') or 'TERM'
    need(re.fullmatch('[a-zA-Z0-9]+',sig),'Bad signal')
    try:
        events=docker('events','--since','15m','--until','1s','--filter','container='+name,'--filter','event=die','--format','{{json .}}')
        exits=[json.loads(line)['Actor']['Attributes'].get('exitCode','none') for line in events.splitlines()]
        summary.append(label+'-'+sig+'-'+(exits[-1] if exits else 'empty'))
    except Exception:
        summary.append(label+'-'+sig+'-unknown')
mark(' '.join(summary))
for label,cmd in [('top',['top',PHP,'-eo','args']),('help',['stop','--help']),('ps',['exec',PHP,'sh','-c','cat /proc/[0-9]*/comm']),('ws',['exec',SOCKET,'sh','-c','cat /proc/[0-9]*/comm'])]:
    try:
        out=docker(*cmd)
        summary.append(label+'ok'+str(int('--signal' in out))+str(int('php ' in out))+str(int('php' in out.splitlines())))
    except Exception:
        summary.append(label+'err')
mark(' '.join(summary))
