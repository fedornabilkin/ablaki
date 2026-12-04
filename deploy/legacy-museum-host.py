"""Remote portion of legacy-museum.py. Runs on the host via SSH stdin (Python 3.6+)."""
import fcntl
import hashlib
import json
import os
import re
import secrets
import shutil
import stat
import subprocess
import sys
import tempfile
import time
from pathlib import Path
from urllib.parse import urlsplit


def require(condition, message):
    if not condition:
        raise ValueError(message)


def command(args, data=None, allowed=(0,)):
    result = subprocess.run(args, input=data, stdout=subprocess.PIPE, stderr=subprocess.PIPE,
                            env=dict(os.environ, LC_ALL='C'))
    # Tool diagnostics/SQL/cron lines can contain credentials. Never forward them to the terminal.
    require(result.returncode in allowed, '{} failed (exit {})'.format(args[0], result.returncode))
    return result


def digest(data):
    return hashlib.sha256(data).hexdigest()


def identifier(value):
    require(isinstance(value, str) and re.fullmatch(r'[A-Za-z0-9_]+', value), 'invalid SQL identifier')
    return value


def private_file(path):
    p = Path(path)
    st = p.lstat()
    require(p.is_absolute() and stat.S_ISREG(st.st_mode) and not st.st_mode & 0o077
            and st.st_uid == 0, 'expected a root-owned private client file')
    return str(p)


def install(path, data, mode=0o644):
    if path.exists() or path.is_symlink():
        st = path.lstat()
        require(stat.S_ISREG(st.st_mode) and st.st_nlink == 1, 'unsafe target: ' + str(path))
        mode = stat.S_IMODE(st.st_mode)
    else:
        st = None
    with tempfile.NamedTemporaryFile(dir=str(path.parent), delete=False) as handle:
        temp = Path(handle.name)
        try:
            if st:
                os.fchown(handle.fileno(), st.st_uid, st.st_gid)
            os.fchmod(handle.fileno(), mode)
            handle.write(data)
            handle.flush()
            os.fsync(handle.fileno())
            os.replace(str(temp), str(path))
        finally:
            if temp.exists():
                temp.unlink()


def save_once(path, data):
    if not path.exists():
        install(path, data, 0o600)


def cron_sources(extra_users):
    sources = {}
    files = [Path('/etc/crontab')] + sorted(Path('/etc/cron.d').glob('*'))
    for p in files:
        if p.is_file() and (p.name == 'crontab' or re.fullmatch(r'[\w-]+', p.name)):
            sources[str(p)] = p.read_bytes()
    users = set(extra_users)
    for folder in ('/var/spool/cron', '/var/spool/cron/crontabs'):
        users.update(p.name for p in Path(folder).glob('*') if p.is_file())
    for user in sorted(users):
        require(re.fullmatch(r'[\w.-]+', user) and not user.startswith('-'), 'invalid crontab user')
        result = command(['crontab', '-u', user, '-l'], allowed=(0, 1))
        if result.returncode:
            require(b'no crontab for' in result.stderr.lower(), 'unable to read user crontab')
        else:
            sources['user:' + user] = result.stdout
    return sources


CRON_TAG = b'# ablaki-museum-disabled '


SITE = Path('/var/www/ablaki.ru')


def refers_to_site(content):
    return bool(re.search(rb"""(?:/var/www/ablaki\.ru(?=[/\s"';&|]|$)|https?://(?:www\.)?ablaki\.ru(?=[:/\s"';&|]|$))""", content))


def jobs(sources):
    for name, body in sorted(sources.items()):
        for line_no, raw in enumerate(body.splitlines(), 1):
            line = raw[len(CRON_TAG):] if raw.startswith(CRON_TAG) else raw
            if (not line.strip() or line.lstrip().startswith(b'#')
                    or re.match(rb'^\s*[A-Za-z_]\w*\s*=', line)):
                continue
            key = name + ':' + digest(line)
            yield key, name, line_no, raw.startswith(CRON_TAG), refers_to_site(line)


def show_cron(sources):
    for key, name, number, disabled, related in jobs(sources):
        print('cron {} line={} {} {}'.format(key, number, 'disabled' if disabled else 'active',
                                            'matches site path' if related else 'review locally'))


def stop_jobs(sources, selected, state):
    entries = list(jobs(sources))
    known = {k for k, _, _, _, _ in entries}
    require(selected <= known, 'cron lines changed or disappeared; repeat inspect')
    require(all(k in selected for k, _, _, _, matched in entries if matched), 'unselected cron referencing site')
    for name, old in sources.items():
        new = b''.join(CRON_TAG + line if name + ':' + digest(line.rstrip(b'\r\n')) in selected else line
                       for line in old.splitlines(keepends=True))
        if old == new:
            continue
        label = 'cron-' + digest(name.encode())[:16]
        save_once(state / (label + '.before'), old)
        save_once(state / (label + '.source'), name.encode())
        current = cron_sources([name[5:]] if name.startswith('user:') else [])
        require(current.get(name) == old, 'crontab changed during apply')
        if name.startswith('user:'):
            command(['crontab', '-u', name[5:], '-'], new)
        else:
            install(Path(name), new)
        install(state / (label + '.after.sha256'), digest(new).encode(), 0o600)


def periodic_jobs():
    result = {}
    for period in ('hourly','daily','weekly','monthly'):
        for p in sorted(Path('/etc/cron.' + period).glob('*')):
            if not p.is_file() or not re.fullmatch(r'[A-Za-z0-9_-]+',p.name):
                continue
            content = p.read_bytes()
            key = str(p) + ':' + digest(content)
            result[key] = (p, bool(p.stat().st_mode & 0o111), refers_to_site(content))
    return result


def check_periodic(entries, chosen, state=None):
    require(chosen <= set(entries), 'selected periodic job is missing or changed')
    for key, (path, active, related) in entries.items():
        require(not (related and active and key not in chosen), 'unselected periodic job: ' + str(path))
        if key in chosen and active:
            require(state is not None, 'selected periodic job is still executable: ' + str(path))
            require(key.endswith(':' + digest(path.read_bytes())), 'periodic job changed during apply')
            st = path.lstat()
            require(stat.S_ISREG(st.st_mode) and st.st_nlink == 1, 'unsafe periodic job target')
            previous = state / ('periodic-' + digest(key.encode())[:16])
            save_once(previous, (str(path) + '\n' + oct(stat.S_IMODE(st.st_mode)) + '\n').encode())
            os.chmod(str(path), stat.S_IMODE(st.st_mode) & ~0o111)


def drain_legacy_jobs():
    # A job can be sleeping between two database calls when its crontab is disabled.
    # Let existing CLI work finish instead of killing a partially completed job.
    deadline = time.monotonic() + 60
    while True:
        running = []
        for proc in Path('/proc').glob('[0-9]*'):
            try:
                args = (proc / 'cmdline').read_bytes().rstrip(b'\0').split(b'\0')
                if not args[0]:
                    continue
                binary = os.path.basename(args[0])
                interpreter = re.fullmatch(rb'(?:php[0-9.]*|bash|dash|sh|perl|python[0-9.]*|curl|wget)', binary)
                if refers_to_site(args[0]) or (interpreter and any(refers_to_site(arg) for arg in args[1:])):
                    running.append(proc.name)
                elif interpreter and len(args) > 1 and not args[1].startswith(b'-'):
                    cwd = (proc / 'cwd').resolve()
                    if SITE == cwd or SITE in cwd.parents:
                        running.append(proc.name)
            except (FileNotFoundError, ProcessLookupError):
                continue
        if not running:
            return
        require(time.monotonic() < deadline, 'legacy jobs are still running (PIDs ' + ', '.join(running) + ')')
        time.sleep(1)


class Database:
    def __init__(self, cfg):
        self.db = identifier(cfg['database'])
        self.user = identifier(cfg['legacy_user'])
        other = identifier(cfg['new_site_user'])
        require(self.user != other and self.user.lower() not in ('root','mysql','mariadb','admin'),
                'old site requires its own non-administrative DB account')
        self.tables = sorted(set(identifier(t) for t in cfg['public_tables']))
        require(self.tables, 'list the public base tables used by the reviewed pages')
        self.cnf = [private_file(cfg[key]) for key in ('admin_cnf', 'legacy_cnf')]
        self.bin = shutil.which('mariadb') or shutil.which('mysql')
        require(self.bin, 'MariaDB client required on host')
        info = 'SELECT @@hostname, @@port, @@server_id, CURRENT_USER()'
        admin = self.sql(info).split('\t')
        # An interrupted REVOKE may leave the login with only USAGE. Connect without
        # selecting a default schema so that apply can still identify it and resume.
        legacy = self.sql(info, 1, use_database=False).split('\t')
        require(len(admin) == 4 and len(legacy) == 4 and admin[:-1] == legacy[:-1] and admin[-1] != legacy[-1],
                'admin and legacy client files must identify separate accounts on the same database server')
        admin_global = set()
        for row in self.sql('SHOW GRANTS').splitlines():
            match = re.match(r'^GRANT (.+) ON \*\.\* TO ', row)
            if match:
                admin_global.update(match[1].split(', '))
        require('ALL PRIVILEGES' in admin_global or
                ('PROCESS' in admin_global and {'SUPER','CONNECTION ADMIN'}.intersection(admin_global)),
                'admin must be able to see and drain other sessions')
        if self.sql("SELECT COUNT(*) FROM mysql.user WHERE BINARY User='PUBLIC'") != '0':
            public = self.sql('SHOW GRANTS FOR PUBLIC').splitlines()
            require(all(row.startswith('GRANT USAGE ON *.* TO ') for row in public),
                    'server-wide PUBLIC grants require a separate access review')
        user, _, host = legacy[-1].partition('@')
        require(user == self.user and re.fullmatch(r'[A-Za-z0-9.%_:/-]+',host), 'unexpected legacy DB identity')
        self.account = "'{}'@'{}'".format(user, host)
        require(self.sql("SELECT COUNT(*) FROM mysql.user WHERE User='{}'".format(user)) == '1',
                'multiple host variants of the legacy DB user; isolate the account first')
        require(self.sql("SELECT COUNT(*) FROM mysql.user WHERE User='{}'".format(other)) != '0',
                'new-site DB account not found on the source; verify its actual identity')
        require(self.sql("SELECT COUNT(*) FROM information_schema.EVENTS WHERE STATUS='ENABLED' AND "
                         "DEFINER=CONCAT('{}','@','{}')".format(user, host)) == '0',
                'enabled database event owned by the legacy account; review its schedule')
        self.identity = [admin[0], admin[1], admin[2], self.db, legacy[-1]]
        # Do not publish rows from schemas or SHOW GRANTS (the USAGE line can contain a password hash).
        for table in self.tables:
            require(self.sql("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=BINARY '{}' "
                             "AND TABLE_NAME=BINARY '{}' AND TABLE_TYPE='BASE TABLE'".format(self.db, table)) == '1',
                    'public table missing or not a base table: ' + table)

    def cli(self, role, use_database=True):
        args = [self.bin, '--defaults-file=' + self.cnf[role], '--batch', '--raw', '--skip-column-names',
                '--connect-timeout=5']
        if use_database:
            args.append('--database=' + self.db)
        return args

    def sql(self, stmt, role=0, use_database=True):
        return command(self.cli(role, use_database), stmt.encode()).stdout.decode().strip()

    def grants(self):
        rows = self.sql('SHOW GRANTS FOR ' + self.account).splitlines()
        result = set()
        usage = False
        for line in rows:
            m = re.fullmatch(r'GRANT (.+?) ON (.+?) TO (.+)', line)
            require(m and 'WITH GRANT OPTION' not in line.upper(), 'unexpected role, proxy or delegable grant')
            priv, scope, tail = m.groups()
            if priv == 'USAGE' and scope == '*.*':
                usage = True
                continue
            # Grants on database patterns with unescaped underscores can cover other databases.
            parts = re.fullmatch(r'`([A-Za-z0-9_\\]+)`\.(\*|`[A-Za-z0-9_]+`)', scope)
            require(parts and parts[1] == (self.db.replace('_', r'\_') if parts[2] == '*' else self.db)
                    and re.fullmatch('[A-Z ,]+', priv), 'account has grants outside the supported legacy schema')
            result.add('GRANT {} ON {} TO {}'.format(priv, scope, self.account))
        require(usage, 'missing direct USAGE grant')
        return result

    def expected(self):
        return {'GRANT SELECT ON `{}`.`{}` TO {}'.format(self.db,t,self.account) for t in self.tables}

    def fence(self, state):
        grants = self.grants()
        drained = state / 'sessions-drained'
        if grants == self.expected() and drained.exists():
            return
        if drained.exists():
            drained.unlink()
        # A sleeping connection may still have an open transaction. Give active jobs time
        # to finish before changing privileges or disconnecting cached credentials.
        active = ("SELECT COUNT(*) FROM information_schema.PROCESSLIST p LEFT JOIN "
                  "information_schema.INNODB_TRX t ON t.trx_mysql_thread_id=p.ID "
                  "WHERE p.USER='{}' AND (p.COMMAND <> 'Sleep' OR t.trx_id IS NOT NULL)").format(self.user)
        deadline = time.monotonic() + 60
        while self.sql(active) != '0':
            require(time.monotonic() < deadline, 'legacy work still running; wait for completion and rerun apply')
            time.sleep(1)
        if grants != self.expected():
            self.sql('REVOKE ALL PRIVILEGES, GRANT OPTION FROM ' + self.account)
            for grant in sorted(self.expected()):
                self.sql(grant)
        # Existing sessions can cache schema grants. Unique user above limits the scope.
        sessions = self.sql("SELECT ID FROM information_schema.PROCESSLIST WHERE USER='{}'".format(self.user))
        for sid in sessions.splitlines():
            require(sid.isdigit(), 'invalid MariaDB session ID')
            res = subprocess.run(self.cli(0), input=('KILL CONNECTION ' + sid).encode(),
                                 stdout=subprocess.PIPE, stderr=subprocess.PIPE)
            require(res.returncode == 0 or b'ERROR 1094 ' in res.stderr, 'cannot drain legacy DB session')

        install(drained, b'OK\n', 0o600)

    def verify(self):
        require(self.grants() == self.expected(), 'legacy account differs from SELECT-only grants')
        table = self.tables[0]
        self.sql('SELECT 1 FROM `{}` LIMIT 0'.format(table), 1)
        res = subprocess.run(self.cli(1), input=('DELETE FROM `{}` WHERE 1=0'.format(table)).encode(),
                             stdout=subprocess.PIPE, stderr=subprocess.PIPE)
        require(res.returncode and b'ERROR 1142 ' in res.stderr, 'expected denied DELETE for legacy login')


def site_root(value):
    root = Path(value)
    require(root.is_absolute() and root.is_dir() and root == root.resolve()
            and (root == SITE or SITE in root.parents), 'expected a canonical document root under /var/www/ablaki.ru')
    return root


def local_http(origin, path, method='GET'):
    u = urlsplit(origin)
    require(u.scheme in ('http','https') and u.path in ('','/') and not u.query and not u.fragment
            and not u.username and not u.password and u.hostname and re.fullmatch(r'[A-Za-z0-9.-]+', u.hostname),
            'origin must be the legacy virtual host with its local listening port')
    port = u.port or (443 if u.scheme == 'https' else 80)
    res = command(['curl', '-q', '--silent', '--show-error', '--max-time', '10', '--max-filesize', '4194304',
                   '--noproxy', '*', '--resolve', '{}:{}:127.0.0.1'.format(u.hostname, port),
                   '--request', method, '--write-out', '\n%{http_code}', '--', origin.rstrip('/') + path])
    body, status = res.stdout.rsplit(b'\n',1)
    return int(status), body


DENIED = 'Старый сайт работает только для чтения. Это действие недоступно.'

def pages_for(cfg):
    pages = cfg['public_pages']
    require(isinstance(pages, dict) and pages, 'public_pages must map reviewed public GET paths to visible text')
    for path, marker in pages.items():
        require(re.fullmatch(r'/[A-Za-z0-9_./?=&%-]*', path) and '//' not in path
                and '..' not in path and '%' not in path and isinstance(marker, str) and marker,
                'invalid public path or empty acceptance marker')
    return pages


# Only simple, explicit site/server blocks can be edited automatically. Token positions
# refer to the original string so unrelated virtual hosts and formatting are preserved.
TOKEN = re.compile(r"""\s+|\#[^\n]*|"(?:\\.|[^"\\])*"|'(?:\\.|[^'\\])*'|[{};]|(?:\\.|\$\{\w+\}|[^\s{};\#"'\\])+""")
LEGACY_NAMES = {'ablaki.ru', 'www.ablaki.ru'}


def server_blocks(conf):
    depth = 0
    block = None
    words = []
    for match in TOKEN.finditer(conf):
        token = match.group()
        if token.isspace() or token.startswith('#'):
            continue
        if token == '{':
            if block is None and words == ['server']:
                block = {'offset': match.end(), 'level': depth + 1, 'names': [], 'roots': [],
                         'default': False, 'server_roots': [], 'includes': [], 'returns': []}
            depth += 1
            words = []
        elif token == '}':
            if block and depth == block['level']:
                yield block
                block = None
            depth -= 1
            words = []
        elif token == ';':
            if block and words:
                if words[0] in ('root','alias'):
                    block['roots'].extend(words[1:])
                if depth == block['level']:
                    if words[0] == 'root':
                        block['server_roots'].extend(words[1:])
                    if words[0] == 'server_name':
                        block['names'].extend(words[1:])
                    if words[0] == 'listen' and {'default_server','default'}.intersection(words):
                        block['default'] = True
                    if words[0] == 'include':
                        block['includes'].extend(words[1:])
                    if words[0] == 'return':
                        block['returns'].append(words[1:])
            words = []
        else:
            words.append(token.strip('"\''))
    require(depth == 0, 'unrecognized nginx syntax; review virtual host manually')


def nginx_servers():
    dump = command(['nginx','-T']).stdout.decode()
    configs = {Path(p).resolve() for p in re.findall(r'^# configuration file (/.+):$', dump, re.M)}
    require(configs, 'no nginx configuration files discovered')
    for path in sorted(configs):
        for block in server_blocks(path.read_text(encoding='utf-8')):
            yield path, block


def vhosts(root):
    selected = {}
    content_hosts = set()
    for path, block in nginx_servers():
        names = set(block['names'])
        roots = {r.rstrip('/') for r in block['roots']}
        if not names.intersection(LEGACY_NAMES) and str(root) not in roots:
            continue
        require(names and names <= LEGACY_NAMES and not block['default'],
                'shared/default nginx server using the legacy site or root: ' + str(path))
        if str(root) not in roots:
            # Put the method gate before an HTTP redirect too, especially 307/308
            # which can carry the body on to another host.
            require(not roots and len(block['returns']) == 1 and block['returns'][0]
                    and block['returns'][0][0] in ('301','302','307','308'),
                    'cannot establish legacy document root for ' + str(path))
        else:
            require(roots == {str(root)} and [r.rstrip('/') for r in block['server_roots']] == [str(root)],
                    'mixed/inherited document roots in legacy virtual host: ' + str(path))
            content_hosts.update(names)
        require(path.stat().st_uid == 0 and not path.stat().st_mode & 0o022,
                'nginx config must be root-owned and protected: ' + str(path))
        selected.setdefault(path,[]).append(block)
    require('ablaki.ru' in content_hosts, 'no dedicated active nginx virtual host for ablaki.ru and the given root')
    return selected, content_hosts


def route_patterns(cfg, root):
    pages = pages_for(cfg)
    patterns = [re.escape(p) for p in sorted(pages)]
    for route in cfg.get('public_numbered_paths', []):
        require(route.count('{id}') == 1 and re.fullmatch(r'/[A-Za-z0-9_/-]*\{id\}[A-Za-z0-9_/-]*', route),
                'numbered path must contain one numeric {id}')
        prefix, suffix = route.split('{id}')
        pattern = re.escape(prefix) + '[0-9]+' + re.escape(suffix)
        require(any(re.fullmatch(pattern, p) for p in pages), 'include a tested example for ' + route)
        patterns.append(pattern)
    for folder in cfg.get('public_asset_dirs', []):
        require(re.fullmatch(r'/[A-Za-z0-9_-]+(?:/[A-Za-z0-9_-]+)*/', folder), 'invalid static directory')
        directory = root / folder.strip('/')
        require(directory.is_dir() and directory.resolve() == directory, 'static directory missing or symlinked')
        patterns.append(re.escape(folder) + r'(?:[A-Za-z0-9_-]+/)*[A-Za-z0-9_-]+(?:\.[A-Za-z0-9_-]+)*'
                        + r'\.(?:css|js|png|jpe?g|gif|webp|svg|ico|woff2?)(?:\?v=[A-Za-z0-9_.-]+)?')
    return patterns


def gate_config(patterns):
    # Nginx parses quoted strings before PCRE. Only allow the restricted public path alphabet.
    urls = '|'.join(patterns).replace('\\', '\\\\')
    return ("""# Managed by deploy/legacy-museum.py
error_page 418 = @ablaki_museum_readonly;
if ($request_method !~ "^(GET|HEAD)$") { return 418; }
if ($http_x_http_method_override != "") { return 418; }
if ($http_x_method_override != "") { return 418; }
if ($http_transfer_encoding != "") { return 418; }
if ($content_length ~ "[1-9]") { return 418; }
if ($request_uri !~ "^(?:%s)$") { return 418; }
location @ablaki_museum_readonly {
    default_type "text/plain; charset=utf-8";
    add_header Cache-Control no-store always;
    return 403 "%s\\n";
}
""" % (urls, DENIED)).encode('utf-8')


def origins_for(cfg, names):
    origins = cfg['origins']
    require(isinstance(origins, list) and origins and
            {urlsplit(u).hostname for u in origins} == names, 'list the local origins of every serving nginx host')
    return origins


def denied(origin):
    # All methods use a unique, nonexistent path, never a business action.
    path = '/.well-known/ablaki-museum-' + secrets.token_hex(12)
    for method in ('GET','POST'):
        status, body = local_http(origin,path,method)
        if status != 403 or body.strip() != DENIED.encode():
            return False
    return True


def web_gate(cfg, root, state):
    selected, names = vhosts(root)
    origins = origins_for(cfg,names)
    inc = state / 'gate.conf'
    directive = 'include ' + str(inc) + ';'
    desired = gate_config(route_patterns(cfg,root))
    require(not inc.exists() or inc.read_bytes() == desired, 'generated nginx include changed')
    install(inc, desired, 0o600)
    changed = {}
    for path, blocks in selected.items():
        key = 'nginx-' + digest(str(path).encode())[:16]
        conf = path.read_bytes()
        new = conf.decode('utf-8')
        for block in sorted(blocks,key=lambda b:b['offset'],reverse=True):
            if str(inc) not in block['includes']:
                pos = block['offset']
                new = new[:pos] + '\n    ' + directive + new[pos:]
        backup = state / (key + '.before')
        save_once(backup,conf)
        save_once(state / (key + '.path'),str(path).encode())
        expected = state / (key + '.after.sha256')
        if expected.exists():
            require(digest(conf) == expected.read_text() or conf == backup.read_bytes(),
                    'nginx configuration drift; review before resuming')
        install(expected,digest(new.encode()).encode(),0o600)
        if new.encode() != conf:
            changed[path] = (conf,new.encode())
    installed = []
    try:
        for path, (before, after) in changed.items():
            require(path.read_bytes() == before,'nginx configuration changed during apply')
            install(path,after)
            installed.append(path)
        command(['nginx','-t'])
    except (OSError,ValueError):
        for path in installed:
            if path.read_bytes() == changed[path][1]:
                install(path,changed[path][0])
        raise
    if not changed and all(denied(origin) for origin in origins):
        return
    # Also reload on resume after interruption between config test and reload.
    command(['nginx','-s','reload'])
    end = time.monotonic() + 15
    while time.monotonic() < end:
        if all(denied(origin) for origin in origins):
            return
        time.sleep(1)
    raise ValueError('nginx did not return the archive error; check local listener and aliases')


def verify_web(cfg,root,state):
    selected, names = vhosts(root)
    inc = state/'gate.conf'
    require(inc.read_bytes() == gate_config(route_patterns(cfg,root)), 'nginx gate changed')
    for blocks in selected.values():
        require(all(str(inc) in b['includes'] for b in blocks),'legacy virtual host lacks archive gate')
    for origin in origins_for(cfg,names):
        require(denied(origin), 'HTTP read-only error did not reach the client')
        for path, marker in pages_for(cfg).items():
            status, body = local_http(origin,path)
            require(status == 200 and marker.encode('utf-8') in body,'public page failed: ' + path)


def inventory(root):
    if root:
        print('Remote document root:', root)
        for path, block in nginx_servers():
            if LEGACY_NAMES.intersection(block['names']):
                print('nginx:', path, 'names:', ', '.join(block['names']), 'roots:', ', '.join(block['roots']) or '(inherited/redirect)')

        for p in sorted(root.glob('*')):
            if p.is_file() and p.suffix.lower() == '.php':
                print(' PHP:', p.name)
    show_cron(cron_sources([]))
    for key, (_, active, related) in periodic_jobs().items():
        print('periodic', key, 'active' if active else 'inactive', 'matches site path' if related else '')
    if shutil.which('systemctl') and Path('/run/systemd/system').is_dir():
        print(command(['systemctl','list-timers','--all','--no-pager','--no-legend']).stdout.decode())
    print('Review non-host schedulers, running jobs, all virtual hosts/PHP pools and DB credentials before apply.')


def remote_main(cfg):
    try:
        action = cfg['action']
        if action == 'discover':
            inventory(site_root(cfg['docroot']) if cfg.get('docroot') else None)
            return
        root = site_root(cfg['docroot'])
        updates = action == 'apply'
        for name, sha in cfg['hashes'].items():
            p = root / name
            require(p.resolve() == p and root in p.parents and digest(p.read_bytes()) == sha,
                    'local/VDS fingerprint mismatch: ' + name)
        patterns = route_patterns(cfg,root)
        selected_hosts, names = vhosts(root)
        origins_for(cfg,names)
        print('Nginx configs:', ', '.join(map(str,selected_hosts)))
        # No probe, file write, DML or privilege change during inspect.
        db = Database(cfg)
        grants = db.grants()
        sources = cron_sources(cfg.get('cron_users', []))
        show_cron(sources)
        selected = set(cfg['cron_jobs'])
        rows = list(jobs(sources))
        require(selected <= {k for k, _, _, _, _ in rows}, 'selected cron entry no longer exists')
        require(not any(cfg[key].startswith('REPLACE_') for key in ('database','legacy_user','new_site_user')),
                'fill in the local manifest before continuing')
        print('Matched local source, DB identity {} and {} direct grant(s).'.format(db.identity[-1],len(grants)))
        periodic = periodic_jobs()
        chosen_periodic = set(cfg.get('periodic_jobs', []))
        require(chosen_periodic <= set(periodic), 'selected periodic job is missing or changed')
        require(all(k in chosen_periodic for k, (_, active, related) in periodic.items() if active and related),
                'unselected periodic job belonging to the site')
        require(all(k in selected for k, _, _, _, matched in rows if matched), 'select all cron jobs referencing the site')
        if action == 'inspect':
            return
        state = Path('/var/lib/ablaki-legacy-museum') / digest(str(root).encode())[:16]
        if updates:
            state.parent.mkdir(mode=0o700, exist_ok=True)
            state.mkdir(mode=0o700, exist_ok=True)
        for folder in (state.parent,state):
            st = folder.lstat()
            require(stat.S_ISDIR(st.st_mode) and st.st_uid == 0 and not st.st_mode & 0o022, 'insecure state directory')
        require(stat.S_IMODE(state.stat().st_mode) == 0o700, 'state must be root-only')
        print('Recovery directory on VDS:', state, flush=True)
        with (state/'lock').open('a') as lock:
            fcntl.flock(lock,fcntl.LOCK_EX | fcntl.LOCK_NB)
            signature = json.dumps([db.identity, cfg['new_site_user'], cfg['origins'], cfg['hashes'], db.tables,
                                    pages_for(cfg), patterns, sorted(selected), sorted(chosen_periodic)], sort_keys=True).encode()
            if updates:
                save_once(state/'manifest', signature)
            require((state/'manifest').read_bytes() == signature, 'target or reviewed manifest changed')
            if updates:
                # Take the grant backup before changing either HTTP or cron.
                save_once(state/'original-grants.sql', (';\n'.join(sorted(grants)) + (';\n' if grants else '')).encode())
                web_gate(cfg,root,state)
                check_periodic(periodic, chosen_periodic, state)
                stop_jobs(sources, selected, state)
                drain_legacy_jobs()
                db.fence(state)
            require((state / 'sessions-drained').is_file(), 'connection drain incomplete; resume apply before migration')
            db.verify()
            check_periodic(periodic_jobs(),chosen_periodic)
            after = list(jobs(cron_sources(cfg.get('cron_users', []))))
            require(selected <= {k for k, _, _, disabled, _ in after if disabled}
                    and all(disabled for k, _, _, disabled, related in after if k in selected or related),
                    'legacy cron is active or changed')
            verify_web(cfg,root,state)
            print('Verified: public reads, HTTP 403, database SELECT only, selected cron jobs disabled.')
    except (OSError, ValueError, KeyError) as error:
        sys.exit('Legacy museum: ' + str(error))
