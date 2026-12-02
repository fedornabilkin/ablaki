<?php

namespace common\modules\games\service;

use common\modules\games\models\GameOrel;
use common\modules\games\models\GameSaper;
use common\modules\games\models\GameDuel;
use common\modules\games\models\GameFive;
use common\services\user\PublicProfile;
use yii\db\Expression;
use yii\db\Query;
use yii\web\BadRequestHttpException;

class HomeRecentGames
{
    private const GAMES = ['orel' => GameOrel::class, 'saper' => GameSaper::class, 'duel' => GameDuel::class, 'five' => GameFive::class];

    public static function forKind($kind): array
    {
        if (!is_string($kind) || !isset(self::GAMES[$kind])) throw new BadRequestHttpException('Unknown game kind.');
        return array_map(static fn($game) => self::result($game, $kind) + [
            'creator' => PublicProfile::fromUser($game->user), 'player' => PublicProfile::fromUser($game->userGamer),
        ], self::recent($kind)->with(['user.person', 'userGamer.person'])->all());
    }

    public static function forCards(): array
    {
        $groups = $users = [];
        foreach (array_keys(self::GAMES) as $kind) {
            $groups[$kind] = self::recent($kind)->all();
            foreach ($groups[$kind] as $game) {
                $users[(int)$game->user_id] = true;
                $users[(int)$game->user_gamer] = true;
            }
        }
        $names = $users ? (new Query())->select(['id','username'])->from('{{%user}}')
            ->where(['id'=>array_keys($users)])->indexBy('id')->all() : [];
        foreach ($names as $id => $name) $names[$id]['id'] = (int)$name['id'];
        foreach ($groups as $kind => $games) {
            $groups[$kind] = array_map(static fn($game) => self::result($game, $kind) + [
                'creator' => $names[$game->user_id] ?? null, 'player' => $names[$game->user_gamer] ?? null,
            ], $games);
        }
        return $groups;
    }

    private static function recent(string $kind): \yii\db\ActiveQuery
    {
        $query = self::GAMES[$kind]::find()->andWhere(['>', 'user_gamer', 0]);
        if ($kind === 'orel' || $kind === 'saper') GameOverview::completed($query, $kind === 'saper');
        elseif ($kind === 'five') $query->andWhere(['in', new Expression('TRIM([[status]])'), ['user', 'gamer']]);
        else $query->andWhere(['u2' => [1, 2, 3]])->andWhere(['b2' => [1, 2, 3]]);
        $date = $kind === 'saper' ? 'time_over_at' : 'updated_at';
        $outcome = match ($kind) {
            'orel' => ['type','hod'], 'saper' => ['etap'], 'duel' => ['u1','u2','b1','b2'], 'five' => ['status'],
        };
        return $query->select(['id','user_id','user_gamer','kon',$date,...$outcome])
            ->andWhere(['>', $date, 0])->orderBy([$date => SORT_DESC, 'id' => SORT_DESC])->limit(3);
    }

    private static function result($game, string $kind): array
    {
        if ($kind === 'orel') $winner = $game->isWin() ? 'player' : 'creator';
        elseif ($kind === 'saper') $winner = (int)$game->etap === GameSaper::GAME_SAPER_ETAP_WIN ? 'player' : 'creator';
        else {
            $result = $kind === 'duel' ? $game->getWinnerStatus() : trim($game->status);
            $winner = ['user' => 'creator', 'gamer' => 'player', 'draw' => 'draw'][$result] ?? null;
        }
        return ['id' => (int)$game->id, 'kon' => $game->kon, 'completed_at' => (int)($kind === 'saper' ? $game->time_over_at : $game->updated_at), 'winner' => $winner];
    }
}
