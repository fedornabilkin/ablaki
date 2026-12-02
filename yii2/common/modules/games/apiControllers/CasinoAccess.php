<?php
namespace common\modules\games\apiControllers;

use common\modules\games\models\GameFive;
use common\modules\world\models\domain\{Casino, WorldFlags};
use common\modules\world\support\GameError;
use Yii;
use yii\base\ActionFilter;
use yii\web\HttpException;

final class CasinoAccess extends ActionFilter
{
    public function beforeAction($action)
    {
        try {
            $user = (int)Yii::$app->user->id;
            (new WorldFlags(Yii::$app->db, Yii::$app->getModule('world')))->requireFlag('world_read');
            $casino = new Casino(Yii::$app->db);
            $node = $casino->requireVisit($user);
            try {
                $casino->requireEntry($user, $node);
            } catch (GameError $error) {
                if (!$this->settlesExistingStake($action, $user)) throw $error;
            }
        } catch (GameError $error) {
            throw new HttpException($error->status, $error->getMessage(), 0, $error);
        }
        return true;
    }

    /** The last credit may already be reserved. Game services verify ownership again on settlement. */
    private function settlesExistingStake($action, int $user): bool
    {
        if (in_array($action->id, ['delete', 'remove'], true)) return true;
        if ($action->controller->id === 'saper' && $action->id === 'play') return true;
        if ($action->controller->id !== 'five' || !in_array($action->id, ['view', 'play'], true)) return false;
        $id = Yii::$app->request->get('id');
        if (!is_scalar($id) || !ctype_digit((string)$id)) return false;
        $game = GameFive::findOne((int)$id);
        return $game && $game->isActive() && ($game->isCreator($user) || $game->isGamer($user));
    }
}
