"""Atomically exchange the live vendor with a staged sibling on the same filesystem."""
import ctypes
import os
from pathlib import Path
import sys


def exchange(staged):
    root = Path.cwd()
    live = root / 'yii2/vendor'
    if staged.name != 'staged-vendor' or staged.parent.parent != root / '.php-runtime-upgrade':
        raise ValueError('Unexpected staging path')
    for path in (live, staged):
        if path.resolve() != path or not (path / 'autoload.php').is_file():
            raise ValueError('Expected two complete vendor directories without symlinks')

    libc = ctypes.CDLL(None, use_errno=True)
    # AT_FDCWD, RENAME_EXCHANGE. Never fall back to two non-atomic renames.
    args = (-100, os.fsencode(live), -100, os.fsencode(staged), 2)
    if hasattr(libc, 'renameat2'):
        result = libc.renameat2(*args)
    elif os.uname().machine == 'x86_64':  # Linux x86-64 on glibc before 2.28
        result = libc.syscall(316, *args)
    else:
        raise RuntimeError('No atomic directory exchange on this host')
    if result:
        err = ctypes.get_errno()
        raise OSError(err, os.strerror(err))


if __name__ == '__main__':
    exchange(Path(sys.argv[1]))
