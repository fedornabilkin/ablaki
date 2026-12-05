-- Snapshot the same active world, dose rules and queue keys as CharacterAutomation.
BEGIN ISOLATION LEVEL REPEATABLE READ READ ONLY;
SET LOCAL statement_timeout = '20s';
SET LOCAL lock_timeout = '1500ms';
SET LOCAL TIME ZONE 'Europe/Moscow';
SELECT active_world_id AS world, floor(extract(epoch FROM now()))::bigint AS ts
FROM world_registry WHERE id = 1
\gset

SELECT json_build_object('section', 'window', 'world', :world, 'from', to_timestamp(:ts - 36000),
                         'to', to_timestamp(:ts), 'profile_version', p.version,
                         'automation', p.config_json::json -> 'automation',
                         'restricted', p.config_json::json #> '{closed_test,restricted}',
                         'clock_segments', n.settings_json::json -> 'world_clock_segments')
FROM world_node n LEFT JOIN world_economy_current c ON c.id = 1
LEFT JOIN world_economy_profile p ON p.id = c.profile_id WHERE n.id = :world;

WITH doses AS (
    SELECT i.user_id, sum(i.item_quantity) AS backpack,
           sum(CASE WHEN i.slot <= least(50, greatest(20, least(50, coalesce(c.permanent_slots, 20)))
                                            + coalesce(l.slots, 0))
                    THEN greatest(0, i.item_quantity - coalesce(r.reserved, 0)) ELSE 0 END) AS usable
    FROM craft_item d JOIN craft_inventory i ON i.item_id = d.id
    JOIN craft_storage s ON s.id = i.storage_id AND s.owner_user_id = i.user_id
    LEFT JOIN craft_capacity c ON c.user_id = i.user_id
    LEFT JOIN LATERAL (SELECT sum(slots) AS slots FROM craft_slot_lease
                       WHERE user_id = i.user_id AND expires_at > :ts) l ON true
    LEFT JOIN LATERAL (SELECT sum(quantity) AS reserved FROM inventory_reservation
                       WHERE inventory_id = i.id AND released_at IS NULL) r ON true
    WHERE d.code = 'world-automation-elixir' AND d.active = 1 AND s.kind = 'backpack'
      AND s.status = 'active' AND i.item_quantity > 0 AND i.slot BETWEEN 1 AND s.capacity
    GROUP BY i.user_id
), members AS (
    SELECT user_id, joined_at FROM world_membership WHERE world_id = :world
)
SELECT json_build_object('section', 'character', 'kind', CASE WHEN u.username = 'bot' THEN 'npc' ELSE 'player' END,
    'member', m.user_id IS NOT NULL, 'player_actor', a.id IS NOT NULL,
    'block_marker', CASE WHEN u.blocked_at IS NULL THEN 'null' WHEN u.blocked_at = 0 THEN 'zero' ELSE 'set' END,
    'last_seen', to_timestamp(greatest(m.joined_at, extract(epoch FROM u.latest_activity::timestamp AT TIME ZONE 'Europe/Moscow'))),
    'phase', s.phase, 'tick', to_timestamp(nullif(s.tick_at, 0)), 'due', to_timestamp(nullif(s.due_at, 0)),
    'effect_until', to_timestamp(nullif(s.until_at, 0)), 'has_work_step', s.step_id IS NOT NULL,
    'backpack', coalesce(d.backpack, 0), 'usable', coalesce(d.usable, 0),
    'matching_job', j.id, 'status', j.status, 'attempts', j.attempts, 'error', j.last_error_code,
    'last_diary', last_log.kind, 'last_diary_time', to_timestamp(last_log.created_at))
FROM members m FULL JOIN doses d USING (user_id)
JOIN "user" u ON u.id = coalesce(m.user_id, d.user_id)
LEFT JOIN game_actor a ON a.user_id = u.id AND a.kind = 'player'
LEFT JOIN world_automation s ON s.user_id = u.id AND s.world_id = :world
LEFT JOIN game_job j ON j.type = 'world.automation.tick'
    AND j.business_key = concat_ws(':', :world, u.id, 'due', coalesce(s.tick_at, :ts / 30), coalesce(s.due_at, 0))
LEFT JOIN LATERAL (SELECT kind, created_at FROM world_automation_log
                   WHERE world_id = :world AND user_id = u.id ORDER BY id DESC LIMIT 1) last_log ON true
ORDER BY u.id;

SELECT json_build_object('section', 'queue', 'status', status, 'error', last_error_code, 'jobs', count(*),
    'created_10h', count(*) FILTER (WHERE created_at >= :ts - 36000),
    'finished_10h', count(*) FILTER (WHERE finished_at >= :ts - 36000),
    'owners', count(DISTINCT owner_user_id), 'last_created', to_timestamp(max(created_at)),
    'last_finished', to_timestamp(max(finished_at)))
FROM game_job WHERE type = 'world.automation.tick' AND split_part(business_key, ':', 1) = :'world'
GROUP BY status, last_error_code ORDER BY status, last_error_code;

SELECT json_build_object('section', 'diary', 'kind', l.kind,
    'actor', CASE WHEN u.username = 'bot' THEN 'npc' ELSE 'player' END,
    'reason', CASE WHEN l.kind IN ('needs_help','rest') THEN l.facts_json::json ->> 'reason' END,
    'entries_10h', count(*) FILTER (WHERE l.created_at >= :ts - 36000), 'entries_48h', count(*),
    'latest', to_timestamp(max(l.created_at)))
FROM world_automation_log l JOIN "user" u ON u.id = l.user_id
WHERE l.world_id = :world AND l.created_at BETWEEN :ts - 172800 AND :ts
GROUP BY  l.kind, (u.username = 'bot'),
          (CASE WHEN l.kind IN ('needs_help','rest') THEN l.facts_json::json ->> 'reason' END)
ORDER BY max(l.created_at) DESC;

SELECT json_build_object('section', 'npc_supply', 'enabled', enabled,
                         'last_delivery', to_timestamp(nullif(elixir_supplied_at, 0)))
FROM world_npc_policy WHERE world_id = :world;
COMMIT;
