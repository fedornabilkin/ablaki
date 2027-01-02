-- Only counts. PostgreSQL 16. No rows, IDs, account amounts, user names or environment values.
BEGIN ISOLATION LEVEL REPEATABLE READ READ ONLY;
SET LOCAL statement_timeout = '8s';
SET LOCAL lock_timeout = '1s';
-- BE release started 12:32:32 UTC, FE finished 12:37:34 UTC.
-- Require the original business deadline as well as successful completion after both deployments.
WITH jobs AS (
 SELECT type,status,attempts,available_at,finished_at,last_error_code,lease_until,
    CASE WHEN type='world.automation.tick' AND split_part(business_key,':',3)='due'
       AND split_part(business_key,':',5) ~ '^[0-9]{1,11}$'
       AND split_part(business_key,':',1)=(SELECT active_world_id::text FROM world_registry WHERE id=1)
         THEN split_part(business_key,':',5)::bigint END AS due
 FROM game_job
), counts AS (
 SELECT count(*) FILTER(WHERE status='done' AND available_at>1798893454 AND finished_at>=available_at) AS finished_due,
   count(*) FILTER(WHERE status='dead') AS dead_all,
   count(*) FILTER(WHERE status='dead' AND available_at>=1798893152) AS dead_possible,
   count(*) FILTER(WHERE last_error_code IS NOT NULL AND available_at>=1798893152) AS err_possible,
   count(*) FILTER(WHERE attempts>1 AND finished_at>=1798893152) AS retry_done,
   count(*) FILTER(WHERE (status='pending' AND available_at<extract(epoch FROM now())-120)
                 OR (status='running' AND lease_until<extract(epoch FROM now()))) AS stuck,
   coalesce(min(available_at) FILTER(WHERE status='pending' AND available_at>extract(epoch FROM now())),0) AS next_due
 FROM jobs
), ticks AS (
 SELECT count(*) AS ticks,coalesce(max(due),0) AS latest_due,coalesce(max(finished_at),0) AS latest_done,
   coalesce(max(finished_at-due),0) AS longest_delay
 FROM jobs WHERE status='done' AND due>1798893454 AND finished_at>=due AND available_at>=due
   AND attempts=1 AND last_error_code IS NULL
)
SELECT json_build_object(
 'ticks',ticks.ticks,'latest_due',latest_due,'latest_done',latest_done,'longest_delay',longest_delay,
 'finished_due',finished_due,'dead_all',dead_all,'dead_possible',dead_possible,'err_possible',err_possible,
 'retry_done',retry_done,'stuck',stuck,'next_due',next_due,
 'next_tick',coalesce((SELECT min(due_at) FROM world_automation WHERE due_at>extract(epoch FROM now())),0),
 'at',floor(extract(epoch from now()))::bigint,
 'read_only',(current_setting('transaction_read_only')='on')::int,
 'primary_server',(NOT pg_is_in_recovery())::int,
 'pg_major',current_setting('server_version_num')::int / 10000,
 'db_bytes',pg_database_size(current_database()),
 'ddl_waiting',(SELECT count(*) FROM pg_locks WHERE NOT granted AND mode='AccessExclusiveLock'),
 'new_versions',(SELECT count(*) FROM migration WHERE version IN ('m270101_160000_canteen_lots',
    'm270101_170000_canteen_trip',
    'm270101_180000_paid_root_units',
    'm270101_190000_dry_pantry',
    'm270101_200000_canteen_reserve',
    'm270101_210000_drying_cargo',
    'm270102_010000_district_freight',
    'm270102_020000_district_aid',
    'm270102_030000_estate_receipts')),
 'new_tables',(SELECT count(*) FROM pg_class WHERE relnamespace=current_schema()::regnamespace AND relname IN ('world_canteen_lot',
    'world_canteen_freight',
    'world_canteen_trip',
    'world_paid_root_unit',
    'world_pantry_job',
    'world_pantry_input',
    'world_pantry_portion',
    'world_reserve_entry',
    'world_reserve_pair',
    'world_drying_cargo',
    'world_pantry_trip',
    'world_pantry_fare',
    'world_aid_choice',
    'world_aid_entry',
    'world_estate_receipt')),
 'world_enabled',(SELECT count(*) FROM world_registry WHERE id=1 AND active_world_id IS NOT NULL),
 'nodes',(SELECT count(*) FROM world_node),
 'camps',(SELECT count(*) FROM world_node WHERE plot_kind='campsite'),
 'cells',(SELECT count(*) FROM world_map_cell),
 'members',(SELECT count(*) FROM world_membership),
 'invalid_reserves',(SELECT count(*) FROM economy_account WHERE reserved<0 OR reserved>amount),
 'negative_stock',(SELECT count(*) FROM craft_inventory WHERE item_quantity<0)
) FROM counts CROSS JOIN ticks;
ROLLBACK;
