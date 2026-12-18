"""Verify the admitted test cluster and repeat a normal test release at that exact SHA."""
import http.client
import json
import os
import sys
import time
import traceback
import re
from pathlib import Path
from rehearse16 import mark, docker, verify_files
from switch_test import SHA, NGINX
from test_cluster import (ROOT, CONTROL, PHP, SOCKET, WORKER, TEST, SOURCE, context, inspect,
                          verify_cluster, need, env, run, routes, psql)

def active():
    need(run(['git','rev-parse','HEAD']) == SHA, 'Changed SHA')
    token = context()
    need(token and (CONTROL/'admit16').read_text().strip()==token, 'Missing admission')
    pg=verify_cluster(token)
    routes(pg)
    verify_files(CONTROL/('backup-'+token))
    docker('volume','inspect',SOURCE)
    need(not docker('ps','-q','--filter','volume='+SOURCE),'Source active')
    info=psql(TEST,env(pg)['POSTGRES_DB'],"""SELECT current_setting('server_version_num'),
             current_setting('data_checksums'), current_setting('transaction_read_only'),
             current_setting('default_transaction_read_only'), pg_is_in_recovery();""")
    # inventory.psql protects its own connection. Check the real writer separately.
    need(info=='160016|on|on|on|f','Version mismatch')
    return token,pg['Id']

def request(port,path,expected,body=None):
    con=http.client.HTTPConnection('127.0.0.1',port,timeout=10)
    try:
        con.request('GET' if body is None else 'POST',path,body,
                    headers={'Content-Type':'application/json','Accept':'application/json'})
        response=con.getresponse()
        mark('http'+str(response.status))
        need(response.status==expected,'Unexpected status')
        return json.loads(response.read().decode('utf-8'))
    finally:
        con.close()

def smoke():
    mark('worker')
    run(['python3','-B','deploy/tests/deployed_release_api.py','test',SHA],timeout=130)
    docker('exec',SOCKET,'node','check-chronicle.mjs','http://nginx','http://94.250.251.94:3181','http://nginx')
    mark('api')
    port=int(run(['docker-compose','port','nginx','80']).rsplit(':',1)[1])
    need('users' in request(port,'/v1/stat',200),'Stat failed')
    request(port,'/login',401,'{}')
    mark('auth401')
    square=request(port,'/v1/world/square',200)
    need(square['city_id'] and square['id'],'Missing public square')
    mark('square200')
    config=docker('exec','-e','WORLD_TEST_SETUP=confirmed-test-checkout',PHP,'php','/web/yii2/yii','release/test-state')
    state=json.loads(config)
    need(state['ready'] and state['npc_ready'] and state['wallet_ready'],'World not ready')
    mark('world')
    program=r"""
chdir('/web/yii2');
define('YII_DEBUG',false); define('YII_ENV','prod');
require 'vendor/autoload.php'; require 'vendor/yiisoft/yii2/Yii.php'; require 'common/config/bootstrap.php';
require 'console/config/bootstrap.php';
$config=yii\helpers\ArrayHelper::merge(require 'common/config/main.php',getLocalConfig('common/config/main-local.php'),
    require 'console/config/main.php',getLocalConfig('console/config/main-local.php'));
$app=new yii\console\Application(productionDatabaseConfig($config));
$db=$app->db;
if ($db->createCommand('SHOW transaction_read_only')->queryScalar()!=='off') exit(2);
$transaction=$db->beginTransaction();
try {
    $db->createCommand('CREATE TEMPORARY TABLE test_pg16_heartbeat (id integer primary key) ON COMMIT DROP')->execute();
    $db->createCommand('INSERT INTO test_pg16_heartbeat VALUES(16)')->execute();
    $got=(int)$db->createCommand('SELECT id FROM test_pg16_heartbeat')->queryScalar();
} finally {
    $transaction->rollBack();
}
if ($got!==16 || !$db->createCommand("SELECT to_regclass('pg_temp.test_pg16_heartbeat') IS NULL")->queryScalar()) exit(5);
$db->createCommand('SET default_transaction_read_only=on')->execute();
$id=\common\modules\world\models\Registry::worldId();
if (!$id) exit(3);
$query=new \common\modules\world\models\domain\WorldQuery($db, new \common\modules\world\models\domain\WorldAccessPolicy(0));
$root=$query->snapshot($id);
if ($root['id']!==$id || !is_array($root['children']) || !$root['children_loaded'] || !is_array($root['map']['cells'])) exit(4);
echo 'checked';
"""
    need(docker('exec','--user','www-data',PHP,'php','-d','display_errors=0','-r',program)=='checked','Map error')
    mark('write-rollback-map')
    data=psql(TEST,env(inspect(TEST))['POSTGRES_DB'],"""
        SELECT NOT EXISTS(SELECT 1 FROM world_node n LEFT JOIN world_node_closure c
          ON c.ancestor_id=n.id AND c.descendant_id=n.id AND c.distance=0 WHERE c.descendant_id IS NULL),
          NOT EXISTS(SELECT 1 FROM world_node n LEFT JOIN world_node_closure c ON c.ancestor_id=n.parent_id
          AND c.descendant_id=n.id AND c.distance=1 WHERE n.parent_id IS NOT NULL AND c.descendant_id IS NULL);
        """)
    need(data=='t|t','Broken hierarchy')
    need('cron' in docker('exec',PHP,'sh','-c','cat /proc/[0-9]*/comm').split(),'Cron missing')
    mark('cron-tree')

def main():
    os.umask(0o077)
    mark('start')
    before=active()
    if sys.argv[1:]==['--repeat-checked-test',SHA]:
        need(run(['git','ls-remote','origin','refs/heads/test']).split()[0]==SHA,'Test branch advanced')
        mark('release')
        run(['bash','deploy/backend-deploy.sh',str(ROOT),'test','test',SHA],timeout=400)
        mark('socket')
        run(['bash','deploy/world-socket.sh','test',SHA],timeout=160)
        need(active()==before,'Service or volume changed')
        mark('same-container')
    smoke()
    need(active()==before,'Cluster changed')
    mark('verified16.16')

if __name__=='__main__':
    try:
        main()
    except Exception as exc:
        frames=traceback.extract_tb(exc.__traceback__)
        mark('failed '+type(exc).__name__+' '+'-'.join(str(f.lineno) for f in frames))
        raise SystemExit(1)
