<?php
/**
 * Created by PhpStorm.
 * User: TOSHIBA-PC
 * Date: 13.05.2018
 * Time: 19:31
 */

namespace common\models\user;

use common\models\core\ModelQueryTrait;
use common\models\Todo;
use common\services\cookies\CookieService;
use Yii;
use yii\base\InvalidConfigException;

/**
 * Class User
 * @package common\models\user
 *
 * @property Person $person
 * @property Todo $todo
 */
class User extends \dektrium\user\models\User
{
    use UserRelations;
    use ModelQueryTrait;

    public $cookieParams;
    private $person;

    public function beforeSave($insert)
    {
        if ($insert) \common\modules\world\modules\economy\models\domain\WalletMaintenance::writable(static::getDb());
        if (!parent::beforeSave($insert)) return false;
        if ($insert && $this->hasAttribute('latest_activity') && !$this->getAttribute('latest_activity')) {
            $this->setAttribute('latest_activity', \common\services\user\UserActivity::date(time()));
        }
        return true;
    }

    /**
     * @param $insert
     * @param $changedAttributes
     * @throws InvalidConfigException
     */
    public function afterSave($insert, $changedAttributes)
    {
        parent::afterSave($insert, $changedAttributes);
        if ($insert) {
            if (!$this->person) {
                $this->person = Yii::createObject(Person::class);
            }

            if (Yii::$app->id === 'app-frontend') {
                $this->cookieParams = Yii::$app->params['cookies'];
                if (!static::getDb()->getTableSchema('referral_visit')) $this->setRefovod();
                $this->setReferrer();
            }

            $this->person->link('user', $this);
            if (Yii::$app->id === 'app-frontend' && static::getDb()->getTransaction()) {
                (new \common\services\referral\Invitations(static::getDb()))->attach((int)$this->id,Yii::$app->request->cookies->getValue('wall_visit_token'));
            }
        }
    }

    public function beforeDelete()
    {
        if (!parent::beforeDelete()) {
            return false;
        }

        return $this->person->rating < 1;
    }

    /**
     * Устанавливает рефовода
     * @inheritdoc
     */
    public function setRefovod(): void
    {
        $service = new CookieService([
            'name' => $this->cookieParams['refovod']['name'],
        ]);

        $this->person->refovod = $service->getValue();
    }

    /**
     * Устанавливает реферрер
     * @inheritdoc
     */
    public function setReferrer(): void
    {
        $service = new CookieService([
            'name' => $this->cookieParams['referrer']['name'],
        ]);
        $this->person->referrer = $service->getValue();
    }

    public static function findIdentityByAccessToken($token, $type = null)
    {
        return static::findOne(['auth_key' => $token]);
    }
}
