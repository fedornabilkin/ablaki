<?php
namespace common\modules\world\models\domain;

use yii\db\Connection;
use yii\db\Query;
use yii\db\Transaction;

/** Only invoked by the verified PostgreSQL test release or a disposable fixture. */
final class TestCampSurveyUpdate
{
    public const VERSION = 'm261229_080000_camp_survey';
    private const CAMP = ['node_type' => 'PLOT', 'plot_kind' => 'campsite', 'status' => 'active'];

    public function __construct(private Connection $db) {}

    /** Compare every pre-existing column, including operation, price and ownership. Never log rows. */
    private function snapshot(): array
    {
        return $this->db->createCommand("SELECT c.id, c.state, n.owner_user_id,
            n.node_type='PLOT' AND n.plot_kind='campsite' AND n.status='active' AS camp,
            to_jsonb(c) || jsonb_build_object('survey_json', to_jsonb(c)->'survey_json') AS data
            FROM world_map_cell c LEFT JOIN world_node n ON c.parent_id=n.id ORDER BY c.id")->queryAll();
    }

    private static function counts(array $rows): array
    {
        $result = ['total' => count($rows), 'open' => 0, 'discovered' => 0, 'camp_open' => 0, 'camp_discovered' => 0];
        foreach ($rows as $row) {
            if (!in_array($row['state'], ['open', 'discovered'], true)) continue;
            $result[$row['state']]++;
            if ($row['camp']) $result['camp_'.$row['state']]++;
        }
        return $result;
    }

    public function run(array $pending): array
    {
        $db = $this->db;
        if ($db->driverName !== 'pgsql' || ($pending && $pending !== [self::VERSION])) {
            throw new \RuntimeException('Expected only the camp survey migration.');
        }
        require_once dirname(__DIR__, 5).'/console/world-migrations/'.self::VERSION.'.php';
        $audit = $db->transaction(function () use ($db, $pending) {
            $db->createCommand("SET LOCAL lock_timeout='2s'")->execute();
            $db->createCommand("SET LOCAL statement_timeout='5s'")->execute();
            if ($pending) $db->createCommand('LOCK TABLE world_map_cell IN ACCESS EXCLUSIVE MODE')->execute();
            $before = $this->snapshot();
            if ($pending) {
                // safeUp and its history entry share the same transaction as the comparison.
                $migration = new \m261229_080000_camp_survey(['db' => $db, 'compact' => true]);
                if ($migration->safeUp() === false) throw new \RuntimeException('Camp survey migration failed.');
                $db->createCommand()->insert('{{%migration}}', ['version' => self::VERSION, 'apply_time' => time()])->execute();
            }
            $column = $db->schema->getTableSchema('world_map_cell', true)->getColumn('survey_json');
            if (!$column || !$column->allowNull || $column->dbType !== 'text') throw new \RuntimeException('Unexpected survey schema.');
            $after = $this->snapshot();
            if ($before !== $after) throw new \RuntimeException('Stored cells changed. Reverting the migration.');
            return ['applied' => (bool)$pending, 'before' => self::counts($before), 'after' => self::counts($after), 'changed' => 0];
        }, Transaction::REPEATABLE_READ);

        // Release the DDL lock before checking the actual read model for every active camp.
        return $audit + $db->transaction(function () use ($db) {
            $db->createCommand('SET TRANSACTION READ ONLY')->execute();
            $camps = (new Query())->from('world_node')->where(self::CAMP)->all($db);
            $checked = 0;
            foreach ($camps as $camp) {
                $cells = (new Query())->from('world_map_cell')->where(['parent_id' => $camp['id']])->orderBy('id')->all($db);
                $view = CampSurvey::forNode($db, $camp)->projection($cells);
                if ($view['level'] !== 5 || count($cells) !== count($view['maps'])) throw new \RuntimeException('Incomplete camp map.');
                foreach ($cells as $i => $cell) {
                    if ($view['maps'][$i]['x'] !== (int)$cell['x'] || $view['maps'][$i]['y'] !== (int)$cell['y']) {
                        throw new \RuntimeException('Camp cell coordinates changed.');
                    }
                    $checked++;
                }
            }
            return ['camps_checked' => count($camps), 'camp_cells_checked' => $checked];
        }, Transaction::REPEATABLE_READ);
    }
}
