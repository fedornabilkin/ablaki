"""Classify a single legacy file. Emit no memory or process contents."""
import json
import os
import stat
import struct
import subprocess as sp
import time
from pathlib import Path


def check():
    source = Path('/var/code/ablaki-front-source')
    file = source / 'code/core'
    if file.resolve() != file or not stat.S_ISREG(file.lstat().st_mode):
        raise ValueError('Wrong file')
    with os.fdopen(os.open(str(file), os.O_RDONLY | os.O_NOFOLLOW | os.O_NONBLOCK), 'rb', buffering=0) as f:
        meta = os.fstat(f.fileno())
        # Only the ELF signature, class, byte order and object type; no payload.
        ident = f.read(18)
    dump = (len(ident) == 18 and ident[:4] == b'\x7fELF' and ident[4] in (1, 2)
            and ident[5] in (1, 2) and struct.unpack('<H' if ident[5] == 1 else '>H', ident[16:18])[0] == 4)
    state = sp.run(['git', '--no-optional-locks', '-c', 'core.fsmonitor=false', '-C', str(source),
                    'ls-files', '--error-unmatch', '--', 'code/core'], stdout=sp.DEVNULL, stderr=sp.DEVNULL, timeout=15)
    p = sp.run(['/bin/fuser', '-s', str(file)], stdout=sp.DEVNULL, stderr=sp.DEVNULL, timeout=15)
    root = sp.run(['git', '--no-optional-locks', '-C', str(source), 'rev-parse', '--show-toplevel'],
                  stdout=sp.PIPE, stderr=sp.DEVNULL, timeout=15)
    def identity(st):
        return st.st_dev, st.st_ino, st.st_size, st.st_mtime_ns, st.st_ctime_ns, st.st_blocks
    return dict(checkout=(root.returncode==0 and root.stdout.strip()==os.fsencode(str(source))), elf_core=dump, size=meta.st_size, blocks=meta.st_blocks * 512, links=meta.st_nlink,
                mtime=int(meta.st_mtime), git=state.returncode, fuser=p.returncode, stable=identity(meta)==identity(file.lstat()))


if __name__ == '__main__':
    fs=os.statvfs('/')
    report={'root':fs.f_bavail*fs.f_frsize, 'time':int(time.time())}
    try:
        report['result']=check()
    except Exception as e:
        report['error']=type(e).__name__
    print(json.dumps(report))
