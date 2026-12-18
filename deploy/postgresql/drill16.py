"""Isolated Docker-only drill. No access to networks or existing data."""
import os,secrets,json,tempfile
from pathlib import Path

import switch_test as s
import rehearse16 as u
import test_cluster as t


def main():
    os.umask(0o077)
    with tempfile.TemporaryDirectory(dir=os.getcwd()) as tmp:
        work=Path(tmp)
        s.CONTROL=u.CONTROL=work
        s.ACTIVE=work/'active'
        s.OVERRIDE=work/'docker-compose.override.yml'
        token=secrets.token_hex(16)
        v=u.volume(token)
        project='sandbox'+token[:12]
        s.TEST=u.TEST=project+'-db'
        s.SOURCE=project+'_pg11'
        base=work/'docker-compose.yml'
        base.write_text("""services:
  postgres:
    image: postgres:11
    container_name: """+s.TEST+"""
    network_mode: none
    volumes:
      - pg11:/data/postgres
    environment:
      PGDATA: /data/postgres
      POSTGRES_USER: demo
      POSTGRES_DB: demo
      POSTGRES_PASSWORD: fixture-pg-only
volumes:
  pg11:
""")
        def compose(*args):
            return u.run(['docker','compose','-p',project,'-f',str(base)]+(['-f',str(s.OVERRIDE)] if s.OVERRIDE.exists() else [])+list(args))
        def service():
            compose('up','--no-deps','-d','postgres')
        def assert_db(name,major):
            info=u.inspect(name)
            assert info['HostConfig']['NetworkMode']=='none'
            state=u.psql(name,'demo',"SELECT current_setting('server_version_num')::int/10000,count(*),sum(balance) FROM world_node;")
            assert state==str(major)+'|2|55.500',state
            assert u.psql(name,'demo','SELECT last_value,is_called FROM migration_id_seq;')=='1|f'
            print('checked PG'+str(major),flush=True)
        s.service=service
        s.verify_cluster=lambda marker:assert_db(s.TEST,16 if marker else 11)
        u.application_probe=lambda name,e:assert_db(name,16)
        s.context=lambda:None if not s.OVERRIDE.exists() and not s.ACTIVE.exists() else s.ACTIVE.read_text()
        s.resume=lambda:None
        s.routes=lambda db:None
        try:
            service()
            source=u.inspect(s.TEST)
            e=u.env(source)
            s.wait_pg(s.TEST,e)
            u.run(u.sqlcmd(s.TEST,'demo','demo'),"""
                CREATE TABLE world_node(id bigserial PRIMARY KEY, balance numeric(16,3), value text, stamp timestamptz);
                CREATE TABLE migration(id serial PRIMARY KEY, value text);
                INSERT INTO world_node(balance, value, stamp) VALUES (10,'Карта',now()),(45.50,NULL,now());
            """)
            assert_db(s.TEST,11)
            u.docker('stop','--time','45',s.TEST)
            s.stopped_snapshot(source, work, token)
            print(u.restore(work,e,token,True,probe=s.close_target))
            for mode in ('rollback','admit'):
                s.OVERRIDE.write_text(t.override(token))
                s.ACTIVE.write_text(token)
                service()
                s.wait_pg(s.TEST,e)
                assert_db(s.TEST,16)
                assert not u.docker('ps','-q','--filter','volume='+s.SOURCE)
                assert u.psql(s.TEST,'demo',"""SELECT count(*) FROM pg_hba_file_rules WHERE error IS NOT NULL
                  OR (type <> 'local' AND address IS DISTINCT FROM '127.0.0.1');""")=='0'
                if mode=='rollback':
                    s.rollback(token,e)
                    assert_db(s.TEST,11)
                    u.docker('stop','--time','45',s.TEST)
                else:
                    s.open_target(e)
                    assert u.docker("exec",s.TEST,"sh","-ec",'PGPASSWORD="$POSTGRES_PASSWORD" psql -h 127.0.0.1 -U demo -d demo -wqAtc "SHOW server_version_num"')=="160016"
                    assert u.psql(s.TEST,'demo',"""SELECT count(*) FROM pg_hba_file_rules
                      WHERE type='host' AND address='all' AND auth_method='scram-sha-256';""")=='1'
                    inserted=u.docker("exec",s.TEST,"sh","-ec",'PGPASSWORD="$POSTGRES_PASSWORD" psql -h 127.0.0.1 -U demo -d demo -wqAtc "INSERT INTO world_node(balance) VALUES(20) RETURNING id"')
                    assert inserted=='3'
                    compose('up','--force-recreate','--no-deps','-d','postgres')
                    s.wait_pg(s.TEST,e)
                    assert u.psql(s.TEST,'demo','SELECT count(*),sum(balance) FROM world_node;')=='3|75.500'
                    print('Confirmed 16 after second boot and new writes')
        finally:
            compose('down','--volumes')
            if v in u.docker('volume','ls','-q').splitlines() and json.loads(u.docker('volume','inspect',v))[0]['Labels'].get(u.LABEL)==token:
                u.docker('volume','rm',v)


if __name__ == "__main__":
    main()
