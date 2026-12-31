# No log text, statement parameters or file contents leave production.
import re,subprocess,json,collections,os
from pathlib import Path
def out(tag,value):print('LOCK47',tag,json.dumps(value,sort_keys=True))
def classify(line):
    names='user persone world_registry world_node world_presence craft_meta world_source_work world_job game_job game_outbox craft_inventory game_command world_activity world_mining_state world_mining_worker world_member economy_registry economy_account world_achievement user_achievement world_character world_event world_notification world_character_state world_food world_resource world_economy_usage craft_equipment_instance world_storage world_user achievement'.split()
    op=next((v for v in ['SELECT','UPDATE','DELETE','INSERT'] if v in line),'other')
    jobs=('outbox.delivery','world.automation.tick','world.automation.step','world.mining','world.night.resolve','world.equipment.wear','world.construction.finish')
    return [op,[v for v in names if re.search(r'(?<![a-z_])'+v+r'(?![a-z_])',line)], [v for v in jobs if v in line], 'owner_user_id' in line]
proc=subprocess.Popen(['docker','logs','--since','2026-12-31T14:04:11Z','--until','2026-12-31T14:04:20Z','--tail','15000','--timestamps','ablaki-pg-production'],stdout=subprocess.PIPE,stderr=subprocess.STDOUT)
eligible=False
facts=[]; found=0
for raw in proc.stdout:
    l=raw.decode(errors='ignore')
    if 'deadlock detected' in l:
        eligible=bool(re.search(r'\[(31242|31243)\]',l))
        if eligible:found+=1
    if 'transaction 1105750' in l or 'transaction 1105751' in l:eligible=True
    if eligible:
        side=re.search(r'Process (31242|31243): ',l)
        if side or ('STATEMENT:' in l or 'while locking tuple' in l) and re.search(r'\[(31242|31243)\]',l):
            facts.append([l[:19] if re.fullmatch(r'[0-9T:-]{19}',l[:19]) else '',('A' if side[1]=='31242' else 'B') if side else 'victim',classify(l)])
        if 'STATEMENT:' in l:eligible=False
out('postgres',[proc.wait(),found,facts[:6]])
known='CommandTransaction CommandBus CommandReplay WorldAchievements ProgressionAwards Outbox WorldActivity JobQueue WorldSources Mining WorldFinds WorldStorage MiningApiController CharacterAutomation WorldPresence WorldSourceWork Locks CraftStorage InventoryService WorldAbsence Crafting EconomyHierarchy WorldCommand GameController WorldWorkController AchievementListener Provisioning CommandPipeline WorldGround NpcMaintenance NodeController StorageApiController WorkerController WorldController'.split()
for area in ['api','console','backend']:
    files=0;matches=0;frames=set()
    for name in ['app.log','app.log.1','error.log']:
        try:
            f=Path('yii2/'+area+'/runtime/logs/'+name)
            if not f.is_file() or f.is_symlink():continue
            with f.open('rb') as stream:
                files+=1
                stream.seek(max(f.stat().st_size-4194304,0))
                data=stream.read(4194304).decode(errors='ignore')
            for m in re.finditer(r'(?:transaction 1105750|transaction 1105751)',data):
                matches+=1
                text=data[max(0,m.start()-700):m.end()+5500]
                for fn,num in re.findall(r'/([a-zA-Z]+)[.]php[:(]([0-9]{1,4})',text):
                    if fn in known:frames.add((fn,num))
        except OSError:pass
    out(area,[files,matches,sorted(frames)[:20]])
