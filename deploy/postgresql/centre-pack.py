"""Compose only the fixed operator and verifier. No shell inputs are evaluated."""
import os
import re
from pathlib import Path
src=Path(__file__).parent
def read(name):
    return (src/name).read_text()
def php(name):
    return read(name).split('<?php',1)[1]
seal=os.environ.get('SEAL','')
write=os.environ['MODE']=='apply'
if write and not re.fullmatch('[a-f0-9]{64}',seal):
    raise SystemExit("Required preview seal missing")
print('WRITE = '+repr(write))
print('SEAL = '+repr(seal))
print('SQL = '+repr(read('test-centres-counts.sql')))
print('CODE = '+repr(php('centre-batch.php')+'\n'+php('centre-test.php')))
print(read('centre-test.py'))
