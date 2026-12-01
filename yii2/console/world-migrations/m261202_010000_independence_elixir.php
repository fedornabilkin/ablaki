<?php
use common\modules\world\models\domain\AutomationElixir;
use common\modules\world\support\{CanonicalJson, Locks, WorldMigration};
use yii\db\{Expression, Query};

class m261202_010000_independence_elixir extends WorldMigration
{
    public function safeUp()
    {
        $this->db->transaction(function () {
            $db = $this->db;
            $locks = new Locks($db);
            $locks->row('craft_meta',['id'=>1]);
            $locks->row('world_registry',['id'=>1]);
            $code = AutomationElixir::CODE;
            $old = 'Эликсир автоматизации';
            $name = 'Эликсир самостоятельности';
            $changed = 0;
            foreach (['name','label'] as $field) {
                $changed += $db->createCommand()->update('craft_item',[$field=>$name],['code'=>$code,$field=>$old])->execute();
            }
            $changed += $db->createCommand()->update('craft_recipe',['name'=>'Создать: '.$name],['code'=>$code,'name'=>'Создать: '.$old])->execute();
            if ($changed) $db->createCommand()->update('craft_meta',['revision'=>new Expression('[[revision]]+1')],['id'=>1])->execute();
            $id = (new Query())->select('profile_id')->from('world_economy_current')->where(['id'=>1])->scalar($db);
            $row = $id ? (new Query())->from('world_economy_profile')->where(['id'=>$id])->one($db) : null;
            $profile = $row ? json_decode($row['config_json'],true,512,JSON_THROW_ON_ERROR) : [];
            if (($profile['items'][$code]['name'] ?? null) === $old) {
                $profile['items'][$code]['name'] = $name;
                unset($row['id']);
                $row['config_json'] = CanonicalJson::encode($profile);
                $row['digest'] = hash('sha256',$row['config_json']);
                $row['version'] = 1+(int)(new Query())->from('world_economy_profile')->max('version',$db);
                $row['created_at'] = time();
                $row['reason'] = 'Переименование эликсира самостоятельности';
                $row['catalog_before_json'] = CanonicalJson::encode(['previous_profile_id'=>(int)$id,'previous_name'=>$old]);
                $db->createCommand()->insert('world_economy_profile',$row)->execute();
                $db->createCommand()->update('world_economy_current',['profile_id'=>(int)$db->getLastInsertID(),'revision'=>new Expression('[[revision]]+1')],['id'=>1,'profile_id'=>$id])->execute();
                $changed++;
            }
            $db->createCommand()->update('game_notification',['body'=>new Expression('REPLACE([[body]], :old, :new)',
                [':old'=>'эликсиры автоматизации',':new'=>'эликсиры самостоятельности'])],['and',['notification_type'=>'autonomy'],['like','body','эликсиры автоматизации']])->execute();
            if ($changed) $db->createCommand()->update('world_registry',['content_revision'=>new Expression('[[content_revision]]+1')],['id'=>1])->execute();
        });
    }
}
