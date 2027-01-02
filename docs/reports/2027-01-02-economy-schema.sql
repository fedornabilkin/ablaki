-- PostgreSQL 16. Compare the nine ordered entries with the DDL actually built on the isolated fixture.
-- Only metadata and migration.version. No application rows. The global result is not permission to deploy.
-- Any query error, STOP, missing line or unexpected completed stage means stop before the next change.
BEGIN ISOLATION LEVEL REPEATABLE READ READ ONLY;
SET LOCAL statement_timeout='8s';
SET LOCAL lock_timeout='1s';

WITH wanted(n,version,tab,signature) AS (
 VALUES
  (1, 'm270101_160000_canteen_lots', 'world_canteen_lot', 'abbe40ba8c50cf370e56d8629f7b196ac500c5599a7757e5b8083ea12de01c3d'),
  (1, 'm270101_160000_canteen_lots', 'world_canteen_freight', '5e4c26e61edf4f225a276cb7303ca14d1bb5a1556e59907833bdbfc31d82b254'),
  (2, 'm270101_170000_canteen_trip', 'world_canteen_trip', '2948af70ec0c5a82a61504b9c702ac34d93a616f9efcc4b40eed94458746ce93'),
  (3, 'm270101_180000_paid_root_units', 'world_paid_root_unit', 'fcdec541c3bfe2926b61f930882d8672efe225e62f8aeb307f657c600375c0bd'),
  (4, 'm270101_190000_dry_pantry', 'world_pantry_job', '31bb9d95c0d1d394b9d097e070168454d3c20bebe41839cbe5cf06650b2516bb'),
  (4, 'm270101_190000_dry_pantry', 'world_pantry_input', 'df9a5986cf7463bb3193fd15f10a98f84789c04c8fb511ae77ece2252cba0815'),
  (4, 'm270101_190000_dry_pantry', 'world_pantry_portion', '1198ffcb8ba4aa74c4b3983eb8e79265dd61eef009e5f7dd9d14ec6c16b26688'),
  (5, 'm270101_200000_canteen_reserve', 'world_reserve_entry', '0bef13325790e03aa6ac27c4e956ff6c63e98d6de3aa3748b2c3c323a5f5ad95'),
  (5, 'm270101_200000_canteen_reserve', 'world_reserve_pair', 'ea810195d91e395ad175e0f61d24100c079240b0ebb69f7e4c1dbd431f869958'),
  (6, 'm270101_210000_drying_cargo', 'world_drying_cargo', 'ab6cb9c2001ad4f54e59687839964e944f315209609c2febf644d957383b1ec4'),
  (7, 'm270102_010000_district_freight', 'world_pantry_trip', '86172394c1128e235d262b2a15066d9df3d56c97328d964aa8037688c5afdae9'),
  (7, 'm270102_010000_district_freight', 'world_pantry_fare', '6e0353001d23b3405ed91b6d36a5d0e1c97fd5512ff6105889467267621d4e72'),
  (8, 'm270102_020000_district_aid', 'world_aid_choice', '604229cb75334935a3026796cb5a3ed9fe8932c6975fc1f031343fef497924cb'),
  (8, 'm270102_020000_district_aid', 'world_aid_entry', 'e7e53632ec9d4d8501c9c914972f067a96b8adaf0bf9ae85a9104ddc08b36982'),
  (9, 'm270102_030000_estate_receipts', 'world_estate_receipt', '3313f65d4983e06abc6fa87c4d1eab40e063df44e961157f2b8fc86edac985e6')
), actual AS (
 SELECT wanted.*,c.oid,
  EXISTS(SELECT FROM migration m WHERE m.version=wanted.version) AS recorded,
  encode(sha256(convert_to(jsonb_build_array(
    c.relkind,c.relpersistence,c.relrowsecurity,c.relforcerowsecurity,
    (SELECT jsonb_agg(jsonb_build_array(a.attname,format_type(a.atttypid,a.atttypmod),a.attnotnull,
       a.attidentity,a.attgenerated,pg_get_expr(d.adbin,d.adrelid)) ORDER BY a.attnum)
     FROM pg_attribute a LEFT JOIN pg_attrdef d ON d.adrelid=a.attrelid AND d.adnum=a.attnum
     WHERE a.attrelid=c.oid AND a.attnum>0 AND NOT a.attisdropped),
    (SELECT jsonb_agg(jsonb_build_array(replace(pg_get_indexdef(i.indexrelid),' ON '||quote_ident(current_schema())||'.',' ON '),
       i.indisvalid,i.indisready,i.indisunique,i.indisprimary) ORDER BY ix.relname COLLATE "C")
     FROM pg_index i JOIN pg_class ix ON ix.oid=i.indexrelid WHERE i.indrelid=c.oid),
    (SELECT jsonb_agg(jsonb_build_array(co.conname,co.convalidated,pg_get_constraintdef(co.oid)) ORDER BY co.conname COLLATE "C")
     FROM pg_constraint co WHERE co.conrelid=c.oid),
    (SELECT count(*) FROM pg_trigger t WHERE t.tgrelid=c.oid AND NOT t.tgisinternal)
  )::text,'UTF8')), 'hex') AS observed
 FROM wanted LEFT JOIN pg_class c ON c.relname=wanted.tab AND c.relnamespace=current_schema()::regnamespace
)
, stages AS (
 SELECT n,version,CASE WHEN bool_and(recorded AND oid IS NOT NULL AND observed=signature) THEN 'applied'
   WHEN bool_and(NOT recorded AND oid IS NULL) THEN 'pending'
   ELSE 'STOP_mismatch' END AS state
 FROM actual GROUP BY n,version
), checked AS (
 SELECT *,CASE WHEN state='applied' AND bool_or(state<>'applied') OVER (ORDER BY n)
   THEN 'STOP_gap' ELSE state END AS result FROM stages
)
SELECT n,version,result,
       CASE WHEN bool_or(result LIKE 'STOP%') OVER () THEN 'STOP'
            WHEN bool_and(result='applied') OVER () THEN 'schema_verified'
            ELSE 'check_next_step' END AS catalog_only
FROM checked ORDER BY n;
ROLLBACK;
