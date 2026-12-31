"""Build a fixed read-only program on the runner. No inputs or environment values."""
import json
from pathlib import Path
path = Path('deploy/postgresql')
world = Path('yii2/common/modules/world')
sources = [world / (name+'.php') for name in ['support/GameError','support/CanonicalJson',
           'models/domain/WorldMapGeometry','models/domain/WorldLayout','models/domain/WalkGeometry']]
source = '\n'.join(p.read_text().split('<?php',1)[1] for p in sources)
source += '\nnamespace ReleaseCounters;\nuse Throwable;\n' + (path/'entrance-counts.php').read_text().split('<?php',1)[1]
expected = [p.stem for p in Path('yii2/console/world-migrations').glob('m*.php')] + [
    p.stem for p in Path('yii2/console/migrations').glob('m*telegram*.php')]
assert len(expected)==95
query = (path/'geometry-input.sql').read_text().replace("'walk_applied',",
    "'older_pending',(SELECT count(*) FROM (SELECT unnest(ARRAY["+
    ','.join("'"+x+"'" for x in sorted(expected) if not x.startswith('m261231_'))+
    "]) EXCEPT SELECT version FROM migration) missing), 'walk_applied',")
print('SQL = '+repr(query))
print('VALIDATOR = '+repr(source))
print((path/'release-counts.py').read_text())
