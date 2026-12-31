BEGIN ISOLATION LEVEL REPEATABLE READ READ ONLY;
SET LOCAL lock_timeout='1s';
SET LOCAL statement_timeout='8s';
SELECT json_build_object(
  'pg16',(current_setting('server_version_num')::integer/10000=16)::int,
  'read_only',(current_setting('transaction_read_only')='on')::int,
  'primary_server',(NOT pg_is_in_recovery())::int,
  'checksums',(current_setting('data_checksums')='on')::int,
  'archive_enabled',(current_setting('archive_mode')<>'off')::int,
  'archive_configured',(current_setting('archive_command') NOT IN ('','(disabled)') OR current_setting('archive_library')<>'')::int,
  'archive_files',archived_count,'archive_failures',failed_count,
  'last_archive_age_seconds',greatest(0,extract(epoch from now()-last_archived_time)::bigint) * (last_archived_time is not null)::int,
  'has_last_archive',(last_archived_time is not null)::int,
  'replication_senders',(SELECT count(*) FROM pg_stat_replication),
  'db_bytes',pg_database_size(current_database()),
  'local_wal_bytes',(SELECT coalesce(sum(size),0) FROM pg_ls_waldir()),
  'node_count',(SELECT count(*) FROM world_node),
  'active_world_rows',(SELECT count(*) FROM world_registry WHERE id=1 AND active_world_id IS NOT NULL),
  'active_world_nodes',(SELECT count(*) FROM world_node WHERE root_id=(SELECT active_world_id FROM world_registry WHERE id=1)),
  'camps',(SELECT count(*) FROM world_node WHERE plot_kind='campsite'),
  'badge_definition',(SELECT count(*) FROM achievement WHERE code='first_construction'),
  'queued_builds',(SELECT count(*) FROM game_outbox WHERE event_type='world.construction.finished' AND dispatched_at IS NULL),
  'old_install_pending',(SELECT count(*) FROM (SELECT unnest(ARRAY['m260924_120000_user_activity','m260920_190000_extend_classic_craft','m260921_100000_craft_credit_switch','m260924_160000_craft_storage','m260926_100000_craft_repair','m260926_110000_forum_privacy','m260930_120000_forum_theme_closed','m260930_130000_wall_description_approval']) EXCEPT SELECT version FROM migration) pending),
  'active_walks',(SELECT count(*) FROM world_presence WHERE walk_arrives_at > extract(epoch from now())),
  'channel_enabled',(SELECT count(*) FROM telegram_campaign WHERE enabled),
  'channel_receipts',(SELECT count(*) FROM telegram_channel_receipt),
  'channel_tables',(SELECT count(*) FROM pg_tables WHERE schemaname='public' AND tablename IN ('telegram_campaign','telegram_campaign_log','telegram_channel_check','telegram_channel_receipt')),
  'walk_col',(SELECT count(*) FROM information_schema.columns WHERE table_schema='public' AND table_name='world_presence' AND column_name='walk_path_json'),
  'walk_shape',(SELECT count(*) FROM information_schema.columns WHERE table_schema='public' AND table_name='world_presence' AND column_name='walk_path_json' AND is_nullable='YES' AND data_type='text' AND column_default IS NULL),
  'walk_applied',(SELECT count(*) FROM migration WHERE version='m261231_120000_walk_path'),
  'channel_applied',(SELECT count(*) FROM migration WHERE version='m261231_080000_telegram_channel')
) FROM pg_stat_archiver;
-- Process only geometry and entrance rules locally on the host. No identity or free-form fields.
SELECT json_build_object('position_x',position_x,'position_y',position_y,'map_width',map_width,'map_height',map_height,
 'map_origin_x',map_origin_x,'map_origin_y',map_origin_y,'footprint_json',footprint_json,
 'active',(status='active' AND root_id=(SELECT active_world_id FROM world_registry WHERE id=1))::int,
 'settings_json',CASE WHEN coalesce(settings_json,'')='' THEN '{}' WHEN settings_json IS JSON OBJECT THEN
    CASE WHEN settings_json::jsonb ? 'walk_entrances' THEN jsonb_build_object('walk_entrances',settings_json::jsonb->'walk_entrances')::text ELSE '{}' END ELSE 'null' END)
FROM world_node WHERE nullif(footprint_json,'') IS NOT NULL OR settings_json LIKE '%walk_entrances%';
ROLLBACK;
