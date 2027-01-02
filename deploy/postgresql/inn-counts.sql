BEGIN READ ONLY;
SET LOCAL statement_timeout='3s';
SELECT jsonb_build_object('readonly',(current_setting('transaction_read_only')='on')::int,
 'pg16',(current_setting('server_version_num')::integer/10000=16)::int,
 'operator_food_wait_since',(SELECT max(l.created_at) FROM world_registry w JOIN world_npc_policy p ON p.world_id=w.active_world_id
 JOIN world_automation_log l ON l.user_id=p.bot_user_id AND l.world_id=p.world_id WHERE w.id=1 AND l.kind='waiting_food'),
 'operator_meals_last_six_hours',(SELECT count(*) FROM world_registry w JOIN world_npc_policy p ON p.world_id=w.active_world_id JOIN world_health_event h ON h.user_id=p.bot_user_id AND h.world_id=p.world_id WHERE w.id=1 AND h.kind='food:world-cooked-carrot' AND h.created_at>extract(epoch from now())-21600));
ROLLBACK;
