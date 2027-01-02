BEGIN ISOLATION LEVEL REPEATABLE READ READ ONLY;
SET LOCAL statement_timeout='8s';
SET LOCAL lock_timeout='1s';
SET LOCAL TIME ZONE 'Europe/Moscow';
SELECT active_world_id AS w, floor(extract(epoch FROM now()))::bigint AS t FROM world_registry WHERE id=1
\gset
WITH RECURSIVE cfg AS (
 SELECT n.settings_json::jsonb AS settings, p.config_json::jsonb->'automation' AS rules
 FROM world_node n JOIN world_economy_current c ON c.id=1
 JOIN world_economy_profile p ON p.id=c.profile_id WHERE n.id=:w
), clock AS (
 SELECT coalesce((seg->>'game_at')::bigint+(:t-(seg->>'real_at')::bigint)*(seg->>'rate')::int,:t) AS game,
 coalesce((seg->>'rate')::int,1) speed, rules,settings FROM cfg LEFT JOIN LATERAL (
 SELECT seg FROM jsonb_array_elements(settings->'world_clock_segments') WITH ORDINALITY q(seg,k)
 WHERE (seg->>'real_at')::bigint<=:t ORDER BY k DESC LIMIT 1
 ) a ON true
), nights AS (
 SELECT coalesce((ns->>'started_at')::bigint,np.activated_at+np.night_offset) AS first,
 coalesce((ns->>'night_seconds')::int,np.night_seconds) AS duration,
 coalesce((ns->>'day_seconds')::int,np.day_seconds) AS period
 FROM clock JOIN world_night_policy np ON np.world_id=:w AND np.version=1
 LEFT JOIN LATERAL (SELECT ns FROM jsonb_array_elements(settings->'world_night_segments') WITH ORDINALITY q(ns,k)
 WHERE (ns->>'started_at')::bigint<=:t ORDER BY k DESC LIMIT 1) a ON true
), actors AS (
 SELECT m.user_id, m.starter_site_id, u.username='bot' bot, m.starter_site_id IS NOT NULL has_site,
 greatest(m.joined_at,extract(epoch from u.latest_activity::timestamp AT TIME ZONE 'Europe/Moscow'))+
 (rules->>'absence_seconds')::int > :t recent,
 coalesce(p.walk_arrives_at>:t,false) moving,coalesce(n.code='npc-bot-inn',false) inn,
 p.node_id=m.starter_site_id own_site, p.walk_started_at, p.walk_arrives_at, s.phase,s.tick_at,s.due_at,s.step_id,
 s.until_at, j.status,j.attempts,j.last_error_code, coalesce(tn.code='npc-bot-inn',false) target_inn,
 coalesce(u.blocked_at,0)=0 AND a.id IS NOT NULL eligible
 FROM world_membership m JOIN "user" u ON u.id=m.user_id CROSS JOIN cfg
 LEFT JOIN game_actor a ON a.user_id=m.user_id AND a.kind='player'
 LEFT JOIN world_automation s ON s.user_id=m.user_id AND s.world_id=m.world_id
 LEFT JOIN world_presence p ON p.user_id=m.user_id
 LEFT JOIN world_node n ON n.id=p.node_id AND n.root_id=:w
 LEFT JOIN world_node tn ON tn.id=s.target_id AND tn.root_id=:w
 LEFT JOIN game_job j ON j.type='world.automation.tick'
   AND j.business_key=concat_ws(':',:w,u.id,'due',coalesce(s.tick_at,:t/30),coalesce(s.due_at,0))
 WHERE m.world_id=:w
), history AS (
 SELECT l.id,l.kind,l.user_id,l.created_at,l.facts_json::jsonb->>'reason' reason,n.code='npc-bot-inn' inn
 FROM world_automation_log l LEFT JOIN world_node n ON n.id=l.node_id
 WHERE l.world_id=:w AND l.created_at BETWEEN :t-86400 AND :t
), acts AS (
 SELECT event_type,occurred_at FROM world_activity a JOIN world_node n ON a.node_id=n.id
 WHERE a.world_id=:w AND a.scope='object' AND n.code='npc-bot-inn' AND occurred_at BETWEEN :t-86400 AND :t
), waiting AS (
 SELECT a.user_id, a.phase, a.tick_at, a.step_id, a.bot,
 (SELECT CASE WHEN z.kind='needs_help' AND z.reason ~ '^[a-z_+]{2,62}$' THEN replace(z.reason,'+','_') END
   FROM history z WHERE z.user_id=a.user_id AND z.kind IN ('needs_help','resumed','manual')
   ORDER BY z.id DESC LIMIT 1) AS help
 FROM actors a WHERE eligible AND NOT recent
), camp AS (
 SELECT w.user_id, n.id node, n.status, t.code FROM waiting w
 JOIN world_node n ON n.owner_user_id=w.user_id AND n.root_id=:w
 JOIN world_template t ON t.id=n.template_id
 WHERE w.bot AND n.status='active'
), supplies AS (
 SELECT d.code, bool_or(s.kind='backpack') bag, bool_or(s.kind='stockpile') store, bool_or(coalesce(e.durability,0)>0) good
 FROM waiting w JOIN craft_storage s ON s.owner_user_id=w.user_id
 JOIN craft_inventory i ON i.storage_id=s.id AND i.item_quantity>0 AND i.user_id=w.user_id
 JOIN craft_item d ON d.id=i.item_id AND d.active=1
 LEFT JOIN craft_equipment_instance e ON e.inventory_id=i.id AND e.status='active'
 WHERE w.bot AND s.status='active' AND s.kind IN ('stockpile','backpack') AND d.code IN ('world-shovel','world-carrot','world-carrot-seed','classic-water','world-cooked-carrot')
 GROUP BY d.code
), seed_offers AS (
 SELECT DISTINCT i.id
 FROM world_membership m JOIN "user" u ON u.id=m.user_id AND u.username='bot'
 JOIN world_node home ON home.id=m.starter_site_id
 JOIN world_node_closure area ON area.ancestor_id=home.parent_id
 JOIN world_node n ON n.id=area.descendant_id AND n.status='active' AND n.visibility='public'
 JOIN craft_storage s ON s.node_id=n.id AND s.kind='stockpile' AND s.status='active' AND s.owner_user_id<>m.user_id
 JOIN craft_inventory i ON i.storage_id=s.id AND i.item_quantity>0
 JOIN craft_item d ON d.id=i.item_id AND d.active=1 AND d.code IN ('world-carrot-seed','world-carrot')
 JOIN world_harvest_lot l ON l.inventory_id=i.id AND l.price>0
 WHERE m.world_id=:w AND coalesce(n.settings_json::jsonb->>'allow_sales','false')='true'
), paid_meals AS (
 SELECT g.id, w.bot, g.user_id, g.created_at,
    (SELECT count(*) FROM economy_transfer t WHERE t.operation_id=g.id AND t.kind='meal_purchase'
      AND t.source_user_id=g.user_id AND t.amount>0) receipts
 FROM game_operation g JOIN waiting w ON w.user_id=g.user_id
 JOIN world_health_event h ON h.operation_id=g.id AND h.user_id=g.user_id AND h.world_id=:w
 WHERE h.kind='food:kitchen:dinner' AND g.type='world.automation.step'
 AND g.created_at BETWEEN :t-900 AND :t
), paid_stays AS (
 SELECT i.operation_id, w.bot, w.user_id, i.checked_in_at,
    (SELECT count(*) FROM economy_transfer t WHERE t.operation_id=i.operation_id AND t.kind='inn_purchase'
      AND t.source_user_id=g.user_id AND t.amount=i.price_cr AND t.amount>0) receipts
 FROM world_inn_stay i JOIN game_operation g ON g.id=i.operation_id
 JOIN game_actor a ON a.id=i.actor_id AND a.user_id=g.user_id JOIN waiting w ON w.user_id=g.user_id
 JOIN world_node n ON n.id=i.inn_id AND n.root_id=:w
 WHERE i.checked_in_at BETWEEN :t-900 AND :t AND g.type='world.inn.check-in'
), shelter_assignments AS (
 SELECT a.user_id, count(*) assigned
 FROM actors a JOIN game_actor g ON g.user_id=a.user_id AND g.kind='player'
 JOIN (SELECT active_actor_id FROM world_lodging_interval UNION ALL SELECT active_actor_id FROM world_housing_interval) l
 ON l.active_actor_id=g.id
 WHERE a.eligible GROUP BY a.user_id
), local_canteen AS (
 SELECT count(n.id) kitchens
 FROM world_npc_policy p JOIN world_node n ON n.root_id=p.world_id AND n.parent_id=p.site_node_id AND n.owner_user_id=p.bot_user_id
 JOIN world_template t ON t.id=n.template_id AND t.code='field-kitchen'
 WHERE p.enabled=1 AND p.world_id=:w AND n.status='active' AND n.condition>0 AND n.visibility='public'
), terms AS (
 SELECT (p.config_json::jsonb#>>'{items,world-cooked-carrot,sale_price_cr}')::numeric dinner,
   (p.config_json::jsonb#>>'{recipes,world-cooked-carrot,ingredients,world-carrot}')::int roots,
   (p.config_json::jsonb#>>'{recipes,starter-carrot-seeds,ingredients,world-carrot}')::int seed_roots
 FROM world_economy_current c JOIN world_economy_profile p ON p.id=c.profile_id WHERE c.id=1
), sowing AS (
 SELECT coalesce((r.config_json::jsonb#>>'{fees,sow}')::numeric,0) sow,
    coalesce((r.config_json::jsonb#>>'{fees,water}')::numeric,0) water,
    coalesce((r.config_json::jsonb#>>'{fees,harvest}')::numeric,0) harvest,
    coalesce((r.config_json::jsonb#>>'{fees,dig}')::numeric,0) dig
 FROM world_crop_revision r JOIN craft_item i ON i.id=r.yield_item_id AND i.code='world-carrot'
 WHERE r.status='published' ORDER BY r.id DESC LIMIT 1
), supply_money AS (
 SELECT greatest(0, a.amount-a.reserved) AS free, s.*
 FROM world_npc_policy p JOIN world_node n ON n.parent_id=p.site_node_id AND n.code='npc-bot-garden' AND n.owner_user_id=p.bot_user_id
 JOIN economy_subject b ON b.node_id=n.id JOIN economy_account a ON a.subject_id=b.id AND a.role='budget' AND a.currency='Cr'
 CROSS JOIN sowing s WHERE p.world_id=:w AND p.enabled=1 AND n.status='active'
), public_supply AS (
 -- Public, active stockpiles only. This is an upper bound before any walk,
 -- reservation or personal purchase. Never equate a price with physical food.
 SELECT d.code, i.item_quantity - CASE WHEN l.harvested_at IS NOT NULL
    AND l.spoiled_at IS NULL AND l.harvested_at<=:t-1209600
    THEN i.item_quantity::bigint*30/100 ELSE 0 END remaining,
    l.harvested_at IS NOT NULL dated, l.price>0 priced,
    coalesce((n.settings_json::jsonb->'allow_sales')='true'::jsonb,
      p.bot_user_id IS NOT NULL AND (n.node_type='CHEST' OR n.building_kind='warehouse'
         OR s.identity_key LIKE 'stockpile:object:%')) sales
 FROM world_node n JOIN craft_storage s ON s.node_id=n.id AND n.owner_user_id=s.owner_user_id
 JOIN craft_inventory i ON i.storage_id=s.id AND i.user_id=s.owner_user_id
 JOIN craft_item d ON d.id=i.item_id AND d.active=1
 LEFT JOIN world_harvest_lot l ON l.inventory_id=i.id
 LEFT JOIN world_npc_policy p ON p.bot_user_id=s.owner_user_id AND p.world_id=:w AND p.enabled=1
 WHERE n.root_id=:w AND s.kind='stockpile' AND s.status='active' AND n.status='active'
   AND n.visibility='public' AND i.item_quantity>0 AND d.code IN ('world-carrot','world-carrot-seed')
   AND NOT EXISTS (SELECT FROM world_node_closure x JOIN world_node z ON z.id=x.ancestor_id
      WHERE x.descendant_id=n.id AND (z.status<>'active' OR z.visibility<>'public' OR z.condition<1))
), local_allowance AS (
 -- Upper bound before access, travel and backpack checks. Preserve FiniteSupplies overrides.
 SELECT d.code,a.bot,
   coalesce((x.v->'daily'->'fixed_items'->>d.code)::int,prev.base_quantity,(x.v->'daily'->'items'->>d.code)::int,
     CASE WHEN (x.v->'items'->d.code) IS NULL THEN d.gather_quantity ELSE 0 END) AS base,
   (x.v->'daily'->'fixed_items'->d.code) IS NOT NULL fixed,
   coalesce((x.v->'daily'->>'minimum_quantity')::int,1) minimum,
   coalesce(prev.ordinal,0) < coalesce(prev.grant_limit,greatest(1,least(30,coalesce((x.v->'daily'->>'claim_limit')::int,5)))) credit_left,
   EXISTS (SELECT 1 FROM world_supply_claim h WHERE h.user_id=a.user_id AND h.world_id=:w AND h.item_id=d.id
     AND h.period_key::text=to_char(to_timestamp(c.game),'YYYYMMDD')) used_today
 FROM actors a CROSS JOIN clock c CROSS JOIN craft_item d
 CROSS JOIN (SELECT p.config_json::jsonb v FROM world_economy_current r JOIN world_economy_profile p ON p.id=r.profile_id WHERE r.id=1) x
 LEFT JOIN LATERAL (SELECT base_quantity,ordinal,grant_limit FROM world_supply_claim
   WHERE world_id=:w AND user_id=a.user_id AND item_id=d.id ORDER BY ordinal DESC LIMIT 1) prev ON true
 WHERE (a.bot OR (a.eligible AND NOT a.recent AND a.until_at>:t AND EXISTS (
    SELECT 1 FROM world_node home JOIN world_node camp ON camp.parent_id=home.parent_id
    JOIN world_npc_policy pol ON pol.world_id=:w AND pol.enabled=1 AND pol.site_node_id=camp.id
    WHERE home.id=a.starter_site_id AND home.owner_user_id=a.user_id AND home.root_id=:w AND home.status='active'
 ))) AND d.active=1 AND d.code IN ('world-carrot-seed','world-carrot')
), seed_allowance AS (
 SELECT * FROM local_allowance WHERE bot
), kitchen_cost AS (
 SELECT a.amount-a.reserved free, t.roots*(v#>>'{items,world-carrot,sale_price_cr}')::numeric AS raw,
   t.roots*ceil((v#>>'{items,world-carrot,reference_price_cr}')::numeric*(v#>>'{market,delivery_bps}')::numeric)/10000 AS haul,
   coalesce((SELECT sum(y.amount) FROM economy_transfer y WHERE y.source_account_id=a.id AND
     y.created_at>=coalesce((q.seg->>'real_at')::bigint,0)+ceil((c.game-604800-coalesce((q.seg->>'game_at')::bigint,0))::numeric/coalesce((q.seg->>'rate')::int,1))),0) AS spent
 FROM world_npc_policy p JOIN world_node n ON n.root_id=p.world_id AND n.parent_id=p.site_node_id AND n.owner_user_id=p.bot_user_id
 JOIN world_template r ON r.id=n.template_id AND r.code='field-kitchen'
 JOIN economy_subject b ON b.node_id=n.id JOIN economy_account a ON a.subject_id=b.id AND a.role='budget' AND a.currency='Cr'
 CROSS JOIN terms t CROSS JOIN clock c
 CROSS JOIN (SELECT x.config_json::jsonb v FROM world_economy_current e JOIN world_economy_profile x ON e.profile_id=x.id WHERE e.id=1) profile
 LEFT JOIN LATERAL (SELECT seg FROM jsonb_array_elements(c.settings->'world_clock_segments') WITH ORDINALITY j(seg,k)
   WHERE (seg->>'game_at')::bigint<=c.game-604800 ORDER BY k DESC LIMIT 1) q ON true
 WHERE p.enabled=1 AND p.world_id=:w AND n.status='active' AND n.condition>0 AND n.visibility='public'
 ORDER BY n.id LIMIT 1
), eligible_wages AS (
 SELECT t.id, floor(t.amount*25)::bigint AS ceiling_units
 FROM economy_transfer t
 JOIN world_membership m ON m.world_id=:w AND m.user_id=t.destination_user_id
 WHERE t.created_at BETWEEN :t-86400 AND :t AND t.kind='resource_wage' AND t.amount>0
 AND t.source_account_id IS NOT NULL AND t.destination_account_id IS NULL
 AND EXISTS (SELECT FROM world_npc_policy p JOIN world_node_closure c ON c.ancestor_id=p.city_node_id
   WHERE p.world_id=:w AND p.enabled=1 AND c.descendant_id=m.starter_site_id)
), district AS (
 SELECT count(*) AS residents FROM world_membership m
 WHERE m.world_id=:w AND EXISTS (
   SELECT FROM world_npc_policy p JOIN world_node_closure c ON c.ancestor_id=p.city_node_id
   WHERE p.world_id=:w AND p.enabled=1 AND c.descendant_id=m.starter_site_id
 )
), funding_room AS (
 SELECT f.share_bps, f.eligible_cr>0 AS had_revenue, f.enabled, f.site_id,
  greatest(0, f.daily_limit_cr - CASE WHEN f.day_key=to_char(to_timestamp(:t),'YYYY-MM-DD')
     THEN f.day_spent_cr ELSE 0 END) AS left_today,
  least(greatest(0,f.eligible_cr),greatest(0,p.credit)) AS liquid
 FROM world_npc_policy n JOIN world_npc_funding f ON f.site_id=n.site_node_id
 JOIN persone p ON p.user_id=n.bot_user_id WHERE n.world_id=:w AND n.enabled=1
), dry_receipts AS (
 SELECT j.finish_op, j.price,
  (SELECT count(*) FROM world_pantry_input i JOIN world_paid_root_unit u ON u.id=i.root_id
     WHERE i.receipt=j.finish_op AND u.world_id=:w AND u.active_inventory IS NULL) AS consumed,
  (SELECT sum(u.cost_cr) FROM world_pantry_input i JOIN world_paid_root_unit u ON u.id=i.root_id
     WHERE i.receipt=j.finish_op AND u.world_id=:w) AS paid,
  (SELECT count(*) FROM world_pantry_portion o WHERE o.receipt=j.finish_op AND o.world_id=:w) AS portions,
  (SELECT sum(o.cost) FROM world_pantry_portion o WHERE o.receipt=j.finish_op AND o.world_id=:w) AS stored_cost
 FROM world_pantry_job j WHERE j.world_id=:w AND j.intent='dry' AND j.state='done'
), seed_access AS (
 -- Aggregate readiness only. No action, transfer, disclosure of individual stores or accounts.
 SELECT a.user_id, bool_or(d.code='world-carrot-seed') has_seed,
   bool_or(d.code='world-carrot') has_root, bool_or(d.code='world-shovel' AND e.durability>0) has_tool,
   coalesce(sum(i.item_quantity) FILTER (WHERE d.code='classic-water'),0)>=2 has_water
 FROM actors a
 JOIN world_node home ON home.id=a.starter_site_id
 JOIN world_npc_policy p ON p.world_id=:w AND p.enabled=1
 JOIN world_node camp ON camp.id=p.site_node_id AND camp.parent_id=home.parent_id
 JOIN craft_storage s ON s.owner_user_id=a.user_id AND s.kind='backpack' AND s.status='active'
 JOIN craft_inventory i ON i.storage_id=s.id AND i.user_id=a.user_id AND i.item_quantity>0
 JOIN craft_item d ON d.id=i.item_id AND d.active=1
 LEFT JOIN craft_equipment_instance e ON e.inventory_id=i.id AND e.status='active'
 WHERE a.eligible AND NOT a.bot AND NOT a.recent AND a.until_at>:t
 GROUP BY a.user_id
), garden_hire AS (
 SELECT a.amount-a.reserved free, b.dug_at IS NOT NULL dug, coalesce(n.settings_json::jsonb->'hired_extraction'->>'enabled','true')='true' allowed,
   CASE WHEN n.settings_json::jsonb->'hired_extraction' IS NOT NULL OR b.dug_at IS NOT NULL THEN 0
     ELSE coalesce((x.v#>>'{crop,dig_wage_cr}')::numeric,1) END dig_rate,
   coalesce((n.settings_json::jsonb#>>'{hired_extraction,reward_cr}')::numeric,
     floor(coalesce((x.v#>>'{items,world-carrot,reference_price_cr}')::numeric,(x.v#>>'{items,world-carrot,sale_price_cr}')::numeric)
      *r.yield_quantity*5000)/10000,(x.v#>>'{npc,reward_cr}')::numeric,1) harvest_rate
 FROM world_npc_policy p JOIN world_node n ON n.parent_id=p.site_node_id AND n.code='npc-bot-garden' AND n.owner_user_id=p.bot_user_id
 JOIN world_node seat ON seat.parent_id=n.id AND seat.code='npc-bot-garden-bed' AND seat.status='active'
 JOIN world_bed b ON b.node_id=seat.id AND b.unlocked=1
 JOIN economy_subject j ON j.node_id=n.id JOIN economy_account a ON a.subject_id=j.id AND a.role='budget' AND a.currency='Cr'
 CROSS JOIN (SELECT w.config_json::jsonb v FROM world_economy_current c JOIN world_economy_profile w ON c.profile_id=w.id WHERE c.id=1) x
 CROSS JOIN (SELECT q.yield_quantity FROM world_crop_revision q JOIN craft_item d ON q.yield_item_id=d.id AND d.code='world-carrot'
     WHERE q.status='published' ORDER BY q.id DESC LIMIT 1) r
 WHERE p.enabled=1 AND p.world_id=:w AND n.status='active' AND NOT EXISTS (SELECT 1 FROM world_bed_active_cycle ac WHERE ac.bed_id=b.node_id)
), active_inns AS (
 SELECT n.id FROM world_npc_policy p JOIN world_node_closure c ON c.ancestor_id=p.site_node_id
 JOIN world_node n ON n.id=c.descendant_id AND n.root_id=p.world_id AND n.owner_user_id=p.bot_user_id
 WHERE p.world_id=:w AND p.enabled=1 AND n.code='npc-bot-inn' AND n.settings_json::jsonb->>'npc_role'='inn'
  AND n.status='active' AND n.visibility='public' AND n.condition>0 AND NOT EXISTS (
    SELECT FROM world_node_closure x JOIN world_node z ON z.id=x.ancestor_id
    WHERE x.descendant_id=n.id AND (z.status<>'active' OR z.condition<1 OR z.visibility<>'public'))
), inn_window AS (
 SELECT np.id,coalesce((s.ns->>'from_sequence')::int,0)
  +greatest(0,(:t-n.first+n.period-n.duration)/n.period) AS seq
 FROM nights n CROSS JOIN clock c JOIN world_night_policy np ON np.world_id=:w AND np.version=1
 LEFT JOIN LATERAL (SELECT ns FROM jsonb_array_elements(c.settings->'world_night_segments') WITH ORDINALITY q(ns,k)
   WHERE (ns->>'started_at')::bigint<=:t ORDER BY k DESC LIMIT 1) s ON true
), booked AS (
 SELECT h.bed,h.operation_id FROM world_inn_stay h JOIN active_inns i ON i.id=h.inn_id
 JOIN inn_window n ON n.id=h.policy_id AND n.seq=h.sequence
), prices AS (
 SELECT x.config_json::jsonb v FROM world_economy_current j JOIN world_economy_profile x ON x.id=j.profile_id WHERE j.id=1
), targets AS (
 -- Read-only equivalent of the eligible list in NpcFunding::refill. No balances leave the host.
 SELECT n.id,n.code='npc-bot-garden' garden,round(10000*(a.amount-a.reserved))::bigint free,
  round(f.target_cr*10000)::bigint target,
  round(10000*CASE WHEN n.settings_json::jsonb->>'npc_role'='garden' THEN coalesce((v#>>'{crop,dig_wage_cr}')::numeric,1)
    WHEN q.code='mine' AND v#>>'{source_equipment,drilling-rig,source}'='mine' AND EXISTS (
      SELECT FROM world_node z JOIN world_template zt ON zt.id=z.template_id
      WHERE z.parent_id=n.id AND z.owner_user_id=n.owner_user_id AND z.status='active' AND z.condition>0 AND zt.code='drilling-rig')
     THEN p.reward_cr*(v#>>'{source_equipment,drilling-rig,reward_multiplier}')::int
    ELSE p.reward_cr END)::bigint wage
 FROM world_npc_policy p JOIN world_npc_funding f ON f.site_id=p.site_node_id AND f.enabled
 JOIN world_node_closure c ON c.ancestor_id=p.site_node_id
 JOIN world_node n ON n.id=c.descendant_id AND n.root_id=p.world_id AND n.owner_user_id=p.bot_user_id
 LEFT JOIN world_template q ON q.id=n.template_id
 JOIN economy_subject j ON j.node_id=n.id JOIN economy_account a ON a.subject_id=j.id AND a.role='budget' AND a.currency='Cr'
 CROSS JOIN prices
 WHERE p.enabled=1 AND p.world_id=:w AND n.status='active' AND n.settings_json::jsonb->>'npc_role' IN ('garden','source')
  AND NOT EXISTS (SELECT FROM world_node_closure x JOIN world_node z ON z.id=x.ancestor_id
     WHERE x.descendant_id=n.id AND (z.status<>'active' OR z.condition<1))
), ranked AS (
 SELECT garden, row_number() OVER (ORDER BY free,id) pos, count(*) OVER (ORDER BY free DESC,id DESC) remaining,
  greatest(wage,free) available,greatest(0,target-greatest(wage,free)) room,greatest(wage-free,0) first_pass
 FROM targets
), inverse(pos,need) AS (
 -- Reverse the second pass from the garden. At each preceding target the cash
 -- remaining must cover the suffix even after min(room,floor(cash/remaining)).
 SELECT r.pos,greatest(0,round(10000*(g.dig_rate+g.harvest_rate))::bigint-r.available)*r.remaining
 FROM ranked r CROSS JOIN garden_hire g WHERE r.garden AND g.allowed AND r.available+r.room>=round(10000*(g.dig_rate+g.harvest_rate))
 UNION ALL
 SELECT r.pos,i.need+least(r.room,greatest(0,i.need-1)/(r.remaining-1)) FROM inverse i JOIN ranked r ON r.pos=i.pos-1
), threshold AS (
 SELECT CASE WHEN (SELECT bool_and(free>=dig_rate+harvest_rate) FROM garden_hire) THEN 0 ELSE need+(SELECT sum(first_pass)::bigint FROM ranked) END cost FROM inverse WHERE pos=1
), fundable AS (
 SELECT cost, cost<=10000*l.left_today same_day,
   greatest(0,cost-floor(10000*p.credit),
     ceil(((cost-10000*f.eligible_cr)*10000-f.carry)/nullif(f.share_bps,0)))::bigint incoming
 FROM threshold CROSS JOIN funding_room l JOIN world_npc_funding f ON f.site_id=l.site_id
 JOIN world_npc_policy n ON n.site_node_id=l.site_id JOIN persone p ON p.user_id=n.bot_user_id
 WHERE l.enabled AND f.share_bps>0
), raw_offer AS (
 SELECT d.code, (v#>>ARRAY['items',d.code,'reference_price_cr'])::numeric base,
   (v#>>'{market,owner_bps}')::int owner_rate,(v#>>'{market,city_bps}')::int city_rate,
   (v#>>'{market,delivery_bps}')::int delivery_rate,
   (m.owner_user_id=m.bot_user_id)::int own,least((v#>>'{market,max_quantity}')::int,
   sum(greatest(0,i.item_quantity-coalesce((SELECT sum(quantity) FROM inventory_reservation r
      WHERE r.inventory_id=i.id AND r.released_at IS NULL),0)))) available
 FROM world_npc_policy p JOIN world_npc_market m ON m.city_id=p.city_node_id AND m.bot_user_id=p.bot_user_id
 JOIN craft_storage s ON s.id=m.storage_id AND s.owner_user_id=p.bot_user_id
 JOIN world_node n ON n.id=s.node_id AND n.parent_id=m.city_id AND n.owner_user_id=m.bot_user_id
 JOIN world_node c ON c.id=m.city_id AND c.owner_user_id=m.bot_user_id AND c.node_type='SETTLEMENT' AND c.status='active'
 JOIN craft_inventory i ON i.storage_id=m.storage_id AND i.user_id=p.bot_user_id AND i.item_quantity>0
 JOIN craft_item d ON d.id=i.item_id AND d.active=1 AND d.kind='material' AND d.storage_kind='none'
 CROSS JOIN prices
 WHERE p.world_id=:w AND p.enabled=1 AND s.status='active' AND s.kind='stockpile' AND n.building_kind='market'
  AND n.node_type='BUILDING' AND n.status='active' AND n.operational_status='active'
  AND (d.code=v#>>'{crop,yield}' OR EXISTS (SELECT FROM jsonb_each(v->'actions') z
     WHERE z.value->>'quota'='extraction_daily' AND (z.value->'output') ? d.code))
  AND NOT EXISTS (SELECT FROM world_node_closure x JOIN world_node z ON z.id=x.ancestor_id
     WHERE x.descendant_id=n.id AND (z.status<>'active' OR z.condition<1))
 GROUP BY d.code,v,m.owner_user_id,m.bot_user_id
), purchases AS (
 SELECT code, available,ceil(incoming/(base*10000+own*ceil(base*owner_rate))) qty,
  (base*10000+ceil(base*owner_rate)+ceil(base*city_rate)+ceil(base*delivery_rate)) price
 FROM raw_offer CROSS JOIN fundable WHERE same_day AND base>0 AND available>0 AND incoming>0
), cheapest AS (
 SELECT code,qty,price*qty total FROM purchases WHERE available>=qty ORDER BY price*qty,code LIMIT 1
), npc_entry AS (
 SELECT n.code, coalesce(a.amount-a.reserved,0) free,
    coalesce((r.config_json::jsonb#>>'{npc,reward_cr}')::numeric,p.reward_cr) wage,
    n.owner_user_id=p.bot_user_id managed,n.id
 FROM world_npc_policy p JOIN world_node n ON n.root_id=p.world_id
 JOIN world_economy_current e ON e.id=1 JOIN world_economy_profile r ON r.id=e.profile_id
 LEFT JOIN economy_subject b ON b.node_id=n.id LEFT JOIN economy_account a ON a.subject_id=b.id AND a.role='budget' AND a.currency='Cr'
 WHERE p.world_id=:w AND p.enabled=1 AND n.status='active' AND n.condition>0
 AND (n.id=p.city_node_id OR (n.parent_id=p.site_node_id AND n.owner_user_id=p.bot_user_id
 AND n.settings_json::jsonb->>'npc_role'='source'))
), npc_entry_stock AS (
 SELECT d.code,coalesce(sum(i.item_quantity) FILTER (WHERE s.kind='stockpile' AND (n.node_type='CHEST' OR n.building_kind='warehouse'
 OR s.identity_key LIKE 'stockpile:object:%') AND n.status='active' AND s.status='active' AND n.condition>0
 AND NOT EXISTS (SELECT FROM world_npc_market m WHERE m.storage_id=s.id)),0) AS local,
 coalesce(sum(i.item_quantity) FILTER (WHERE EXISTS (SELECT FROM world_npc_market m WHERE m.storage_id=s.id)),0) AS market
 FROM world_npc_policy p JOIN craft_inventory i ON i.user_id=p.bot_user_id
 JOIN craft_item d ON d.id=i.item_id AND d.code IN ('classic-water','classic-herb','classic-fibre','world-magic-herb','world-carrot','world-carrot-seed')
 JOIN craft_storage s ON s.id=i.storage_id AND s.owner_user_id=i.user_id LEFT JOIN world_node n ON n.id=s.node_id
 WHERE p.enabled=1 AND p.world_id=:w AND i.item_quantity>0 GROUP BY d.code
), starter_completed AS (
 SELECT w.operation_id,w.action_code,w.target_storage_id,w.node_id,n.code,w.user_id,w.completed_at,w.definition_json::jsonb spec,
    (SELECT count(*) FROM economy_transfer t WHERE t.operation_id=w.operation_id AND t.kind='resource_wage') charges,
    (SELECT coalesce(sum(t.amount*10000),0)::bigint FROM economy_transfer t WHERE t.operation_id=w.operation_id
      AND t.kind='resource_wage' AND t.destination_user_id=w.user_id
      AND t.amount=(w.definition_json::jsonb#>>'{employment,reward_cr}')::numeric) exact_units,
    EXISTS (SELECT FROM history h WHERE h.user_id=w.user_id AND h.kind IN ('source','source_completed')
      AND h.created_at BETWEEN w.created_at-2 AND w.completed_at+3) auto
 FROM world_source_work w JOIN npc_entry n ON n.id=w.node_id
 WHERE w.completed_at BETWEEN :t-86400 AND :t AND w.status='completed'
 AND w.definition_json::jsonb ? 'employment'
 AND coalesce(w.definition_json::jsonb->>'tools','[]') IN ('{}','[]','')
), starter_sales AS (
 SELECT r.amount_cr,r.eligible_cr,r.created_at FROM world_npc_revenue r
 JOIN world_npc_policy p ON p.site_node_id=r.site_id
 WHERE p.world_id=:w AND r.created_at BETWEEN :t-86400 AND :t AND r.amount_cr>0
), starter_income AS (
 SELECT r.amount_cr,r.created_at,r.allocations_json::jsonb allocation FROM world_npc_funding_run r
 JOIN world_npc_policy p ON p.site_node_id=r.site_id
 WHERE p.world_id=:w AND r.created_at BETWEEN :t-86400 AND :t AND r.amount_cr>0
), horizon AS (
 SELECT days, coalesce((seg->>'real_at')::bigint+ceil((c.game-days*86400-(seg->>'game_at')::bigint)::numeric/(seg->>'rate')::numeric)::bigint,c.game-days*86400) since
 FROM clock c CROSS JOIN (VALUES (7),(100))q(days)
 LEFT JOIN LATERAL (
  SELECT seg FROM jsonb_array_elements(c.settings->'world_clock_segments') WITH ORDINALITY x(seg,k)
  WHERE (seg->>'game_at')::bigint<=c.game-days*86400 ORDER BY k DESC LIMIT 1
 ) v ON true
), district_accounts AS (
 SELECT a.id, n.id node, a.amount-a.reserved liquid,a.reserved,
   coalesce((SELECT sum(f.remaining_amount) FROM economy_funding_lot f WHERE f.budget_account_id=a.id AND f.remaining_amount>0),0) restricted
 FROM world_npc_policy p JOIN world_node_closure c ON c.ancestor_id=p.city_node_id
 JOIN world_node n ON n.id=c.descendant_id AND n.root_id=p.world_id AND n.status='active'
 JOIN economy_subject s ON s.node_id=n.id JOIN economy_account a ON a.subject_id=s.id AND a.role='budget' AND a.currency='Cr'
 WHERE p.world_id=:w AND p.enabled=1 AND n.owner_user_id=p.bot_user_id
), district_movements AS (
 SELECT t.id,t.kind,t.amount,t.source_account_id src,t.destination_account_id dest,t.created_at,
   t.created_at >= (SELECT since FROM horizon WHERE days=7) lastweek
 FROM economy_transfer t WHERE t.created_at BETWEEN (SELECT since FROM horizon WHERE days=100) AND :t
 AND (t.source_account_id IN (SELECT id FROM district_accounts) OR t.destination_account_id IN (SELECT id FROM district_accounts))
), district_cover AS (
 SELECT a.*,coalesce((SELECT sum(amount) FROM district_movements WHERE src=a.id AND lastweek),0) week
 FROM district_accounts a
), district_households AS (
 SELECT DISTINCT m.user_id FROM world_npc_policy p JOIN world_node_closure c ON c.ancestor_id=p.city_node_id
 JOIN world_membership m ON m.starter_site_id=c.descendant_id AND m.world_id=p.world_id
 WHERE p.world_id=:w AND p.enabled=1
), earned_window AS (
 SELECT t.id,t.kind,t.amount FROM economy_transfer t JOIN district_households h ON h.user_id=t.destination_user_id
 WHERE t.created_at BETWEEN (SELECT since FROM horizon WHERE days=100) AND :t
 AND (t.kind IN ('resource_wage','pantry_trip','pantry_sale') OR (t.kind='market_trade' AND t.line_code IN ('market-buyback','market-owner'))
  OR (t.kind='crop_purchase' AND t.line_code='market-pantry'))
 AND t.source_user_id IS DISTINCT FROM t.destination_user_id AND t.amount>0
), irrigation AS (
 SELECT a.created_at,r.water_quantity,r.water_item_id,a.operation_id FROM world_crop_action a JOIN world_crop_cycle c ON c.id=a.cycle_id
 JOIN world_crop_revision r ON r.id=c.crop_revision_id JOIN craft_item i ON i.id=r.water_item_id AND i.code='classic-water'
 JOIN world_node n ON n.id=c.bed_id AND n.root_id=:w
 WHERE a.kind='water' AND a.created_at BETWEEN (SELECT since FROM horizon WHERE days=100) AND :t
), farm_cycles AS (
 SELECT c.*, c.terms_json::jsonb terms FROM world_crop_cycle c
 JOIN world_npc_policy p ON c.owner_user_id=p.bot_user_id
 JOIN world_node b ON b.id=c.bed_id AND b.root_id=p.world_id
 WHERE p.enabled=1 AND p.world_id=:w AND c.planted_at BETWEEN :t-86400 AND :t
), farm_seed_listing AS (
 SELECT i.item_quantity q, round(l.price*10000)::bigint price_units FROM world_npc_policy p
 JOIN world_node n ON n.parent_id=p.site_node_id AND n.root_id=p.world_id AND n.owner_user_id=p.bot_user_id
 JOIN craft_storage s ON s.node_id=n.id AND s.owner_user_id=p.bot_user_id AND s.kind='stockpile' AND s.status='active'
 JOIN craft_inventory i ON i.storage_id=s.id AND i.user_id=p.bot_user_id AND i.item_quantity>0
 JOIN craft_item d ON d.id=i.item_id AND d.active=1 AND d.code='world-carrot-seed'
 JOIN world_harvest_lot l ON l.inventory_id=i.id AND l.price>0 AND l.harvested_at IS NOT NULL
 WHERE p.enabled=1 AND p.world_id=:w AND n.code='npc-bot-warehouse' AND n.status='active' AND n.condition>0
 AND (n.node_type='CHEST' OR n.building_kind='warehouse' OR s.identity_key LIKE 'stockpile:object:%')
 AND coalesce(n.settings_json::jsonb->>'allow_sales','true')='true' AND n.visibility='public'
 AND NOT EXISTS (SELECT FROM world_node_closure j JOIN world_node a ON a.id=j.ancestor_id
   WHERE j.descendant_id=n.id AND a.status<>'active')
), farm_window AS (
 SELECT coalesce((p.config_json::jsonb#>>'{items,world-cooked-carrot,repeat_limit}')::int,2) repeats,
 coalesce((p.config_json::jsonb#>>'{items,world-cooked-carrot,repeat_seconds}')::int,21600) horizon
 FROM world_economy_current c JOIN world_economy_profile p ON c.profile_id=p.id WHERE c.id=1
), farm_rates AS (
 SELECT DISTINCT coalesce((r.config_json::jsonb#>>'{fees,sow}')::numeric,0) sow,
 coalesce((r.config_json::jsonb#>>'{fees,water}')::numeric,0) water,
 coalesce((r.config_json::jsonb#>>'{fees,harvest}')::numeric,0) harvest,
 r.seed_quantity seeds
 FROM farm_cycles c JOIN world_crop_revision r ON r.id=c.crop_revision_id
 WHERE r.status='published' AND c.status='harvested'
), verify_window AS (
 SELECT extract(epoch FROM timestamptz '2027-01-02 05:59:22+00')::bigint a,
        extract(epoch FROM timestamptz '2027-01-02 05:59:27+00')::bigint b
), verify_trades AS (
 SELECT t.id,t.kind,t.created_at,t.operation_id
 FROM economy_transfer t CROSS JOIN verify_window z WHERE t.created_at BETWEEN z.a AND z.b
), verify_stays AS (
 SELECT s.operation_id,s.checked_in_at FROM world_inn_stay s CROSS JOIN verify_window z WHERE s.checked_in_at BETWEEN z.a AND z.b
), verify_moves AS (
 SELECT m.id,m.operation_id,m.created_at,d.code FROM inventory_movement m JOIN craft_item d ON m.item_id=d.id
 CROSS JOIN verify_window z WHERE m.created_at BETWEEN z.a AND z.b
), bot_actions AS (
 SELECT coalesce(h.hp,100)>15 as above_floor, a.due_at, a.tick_at, p.walk_arrives_at>:t in_transit,
        n.code='npc-bot-cookfire' at_kitchen, n.code IN ('npc-bot-garden','npc-bot-garden-bed') at_garden,
        n.id=a.starter_site_id at_home
 FROM actors a JOIN world_npc_policy pol ON pol.bot_user_id=a.user_id AND pol.world_id=:w AND pol.enabled=1
 LEFT JOIN world_player_health h ON h.user_id=a.user_id AND h.world_id=:w
 LEFT JOIN world_presence p ON p.user_id=a.user_id LEFT JOIN world_node n ON n.id=p.node_id
 WHERE a.bot AND a.eligible
), direct_proof AS (WITH source_sales AS (
    SELECT p.site_node_id, p.bot_user_id, n.id AS node, a.id AS account, r.created_at,
           r.eligible_cr, t.id AS receipt, k.code AS item
    FROM world_registry g
    JOIN world_npc_policy p ON p.world_id=g.active_world_id
    JOIN world_npc_revenue r ON r.site_id=p.site_node_id AND r.channel='source'
    JOIN world_node s ON s.id=r.node_id AND s.owner_user_id=p.bot_user_id AND s.node_type='CHEST'
    JOIN world_node n ON n.id=s.parent_id AND n.owner_user_id=p.bot_user_id AND n.parent_id=p.site_node_id
    JOIN economy_subject b ON b.node_id=n.id
    JOIN economy_account a ON a.subject_id=b.id AND a.role='budget' AND a.currency='Cr'
    JOIN economy_transfer t ON t.operation_id=r.operation_id AND t.kind='world_npc_sale'
        AND t.source_user_id=r.buyer_id AND t.destination_user_id=p.bot_user_id AND t.amount=r.amount_cr
    JOIN LATERAL (
        SELECT min(d.code) AS code
        FROM inventory_movement m JOIN craft_item d ON d.id=m.item_id
        LEFT JOIN craft_storage q ON q.id=m.source_storage_id
        WHERE m.operation_id=r.operation_id AND m.reason IN ('harvest.sold','harvest.buy.output')
        HAVING count(DISTINCT d.code)=1
          AND sum(m.quantity) FILTER (WHERE m.reason='harvest.sold' AND q.node_id=s.id)
             =sum(m.quantity) FILTER (WHERE m.reason='harvest.buy.output')
    ) k ON true
    WHERE g.id=1 AND r.created_at>=(:t-86400) AND r.eligible_cr>0 AND r.buyer_id<>p.bot_user_id
      AND n.code IN ('npc-bot-water','npc-bot-meadow')
), receipts AS (
    SELECT s.*, f.id AS run, f.operation_id, f.created_at AS invested_at,
           (f.allocations_json::jsonb->>s.node::text)::numeric AS invested
    FROM source_sales s
    JOIN LATERAL (
        SELECT * FROM world_npc_funding_run x WHERE x.site_id=s.site_node_id AND x.created_at>=s.created_at
        ORDER BY x.created_at,x.id LIMIT 1
    ) f ON true
    WHERE f.amount_cr>0
), funded AS (
    SELECT r.account, r.node, r.item, r.invested_at, r.receipt, l.id AS lot
    FROM receipts r
    JOIN economy_transfer t ON t.operation_id=r.operation_id AND t.kind='personal_investment'
        AND t.source_user_id=r.bot_user_id AND t.destination_account_id=r.account AND t.amount=r.invested
    JOIN economy_funding_lot l ON l.transfer_id=t.id AND l.budget_account_id=r.account
        AND l.investor_user_id=r.bot_user_id AND l.original_amount=t.amount
    WHERE t.id>r.receipt AND r.eligible_cr=r.invested
      AND (SELECT count(*) FROM receipts v WHERE v.run=r.run AND v.node=r.node)=1
), wages AS (
    SELECT t.id, t.amount, t.source_account_id AS account, min(f.receipt) AS first_sale
    FROM world_source_work w
    JOIN economy_transfer t ON t.operation_id=w.operation_id AND t.kind='resource_wage'
        AND t.destination_user_id=w.user_id AND t.amount=(w.definition_json::jsonb#>>'{employment,reward_cr}')::numeric
    JOIN economy_spending_allocation a ON a.transfer_id=t.id
    JOIN funded f ON f.lot=a.funding_lot_id AND f.node=w.node_id AND t.source_account_id=f.account
    WHERE w.status='completed' AND w.completed_at>=w.created_at AND w.created_at>=f.invested_at
      AND coalesce(w.definition_json::jsonb->>'tools','[]') IN ('{}','[]','')
      AND (SELECT count(*) FROM economy_transfer q WHERE q.operation_id=w.operation_id AND q.kind='resource_wage')=1
      AND (SELECT sum(m.quantity) FROM inventory_movement m JOIN craft_item d ON m.item_id=d.id
           WHERE m.operation_id=w.operation_id AND m.destination_storage_id=w.target_storage_id
             AND m.reason='source:'||w.action_code||'.output' AND d.code=f.item)
          =(w.definition_json::jsonb->'output'->>f.item)::integer
    GROUP BY t.id
    HAVING sum(a.amount)=t.amount AND (SELECT sum(b.amount) FROM economy_spending_allocation b WHERE b.transfer_id=t.id)=t.amount
)
SELECT (SELECT count(*) FROM source_sales) AS direct_sales, (SELECT count(*) FROM funded) AS matched_lots,
       count(*) AS fully_funded, coalesce(sum(w.amount),0) AS paid
FROM wages w
WHERE NOT EXISTS (
    SELECT FROM economy_transfer x WHERE x.destination_account_id=w.account AND x.id BETWEEN w.first_sale AND w.id
      AND NOT EXISTS (SELECT FROM economy_funding_lot l JOIN funded f ON f.lot=l.id WHERE l.transfer_id=x.id)
)
), water_since_shift AS (
 SELECT CASE WHEN a.owner_user_id=p.bot_user_id AND b.owner_user_id=p.bot_user_id THEN 'internal'
             WHEN a.owner_user_id=p.bot_user_id THEN 'out' ELSE 'in' END AS direction,
        CASE WHEN m.reason='cultivation.water.consume' THEN 'garden'
             WHEN m.reason='source:gather-water.output' THEN 'gather'
             WHEN m.reason LIKE '%find%' THEN 'find'
             WHEN m.reason LIKE '%ground%' THEN 'ground'
             WHEN m.reason LIKE '%suppl%' THEN 'supply'
             WHEN m.reason LIKE '%market%' THEN 'market'
             ELSE 'other' END AS channel,
        m.quantity
 FROM inventory_movement m JOIN craft_item i ON i.id=m.item_id AND i.code='classic-water'
 JOIN world_npc_policy p ON p.world_id=:w AND p.enabled=1
 LEFT JOIN craft_storage a ON a.id=m.source_storage_id LEFT JOIN craft_storage b ON b.id=m.destination_storage_id
 WHERE m.created_at>1798871760 AND m.created_at<=:t AND (a.owner_user_id=p.bot_user_id OR b.owner_user_id=p.bot_user_id)
), public_garden AS (
 SELECT n.id garden,p.bot_user_id operator_id,p.city_node_id city,p.site_node_id site,a.id budget,a.amount,a.reserved
 FROM world_npc_policy p JOIN world_node n ON n.parent_id=p.site_node_id AND n.owner_user_id=p.bot_user_id
 JOIN economy_subject j ON j.node_id=n.id JOIN economy_account a ON a.subject_id=j.id AND a.role='budget' AND a.currency='Cr'
 WHERE n.code='npc-bot-garden' AND p.world_id=:w AND p.enabled=1
), garden_crop_actions AS (
 SELECT c.id,c.owner_user_id<>g.operator_id hired, x.kind,x.operation_id, x.created_at, g.budget,
        t.id receipt,t.amount,t.kind payment, t.source_account_id=g.budget paid_by_plot,
        q.node_id=m.starter_site_id paid_by_workers_site, t.destination_user_id=c.owner_user_id paid_to_gardener
 FROM public_garden g JOIN world_bed b ON b.garden_node_id=g.garden
 JOIN world_crop_cycle c ON c.bed_id=b.node_id JOIN world_crop_action x ON x.cycle_id=c.id
 LEFT JOIN economy_transfer t ON t.operation_id=x.operation_id
 LEFT JOIN economy_account a ON a.id=t.source_account_id LEFT JOIN economy_subject q ON q.id=a.subject_id
 LEFT JOIN world_membership m ON m.world_id=:w AND m.user_id=c.owner_user_id
 WHERE x.created_at BETWEEN :t-86400 AND :t
), garden_ledger AS (
 SELECT t.id,t.kind,t.line_code,g.budget,t.destination_account_id=g.budget incoming,t.source_account_id=g.budget outgoing,
        t.amount,g.operator_id, t.operation_id,
        t.kind='personal_investment' AND t.source_user_id=g.operator_id AND EXISTS (
         SELECT FROM world_npc_funding_run f WHERE f.operation_id=t.operation_id AND f.site_id=g.site
           AND (f.allocations_json::jsonb->>g.garden::text)::numeric=t.amount) from_sales,
        s.node_id=g.city city_funded
 FROM public_garden g JOIN economy_transfer t ON (t.destination_account_id=g.budget OR t.source_account_id=g.budget)
 LEFT JOIN economy_account a ON t.source_account_id=a.id LEFT JOIN economy_subject s ON s.id=a.subject_id
 WHERE t.created_at BETWEEN :t-86400 AND :t
), metrics AS (
 SELECT 'players' k,count(*) v FROM actors WHERE NOT bot
 UNION ALL SELECT 'a4_accounts',count(*) FROM district_cover
 UNION ALL SELECT 'a4_households',count(*) FROM district_households
 UNION ALL SELECT 'a4_days_elapsed',least(100,greatest(0,((SELECT game FROM clock)-created_at)/86400))::bigint FROM world_node WHERE id=:w AND (SELECT speed FROM clock)=1 AND NOT EXISTS(SELECT FROM clock WHERE jsonb_array_length(settings->'world_clock_segments')>1)
 UNION ALL SELECT 'a4_held_units',coalesce(sum(reserved)*10000,0)::bigint FROM district_cover
 UNION ALL SELECT 'a4_seven_days_spent_units',coalesce(sum(week)*10000,0)::bigint FROM district_cover
 UNION ALL SELECT 'a4_seven_days_short',count(*) FROM district_cover WHERE liquid-restricted<week AND week>0
 UNION ALL SELECT 'a4_seven_days_no_spend',count(*) FROM district_cover WHERE week=0
 UNION ALL SELECT 'a4_internal_units',coalesce(sum(amount)*10000,0)::bigint FROM district_movements WHERE src IN (SELECT id FROM district_accounts) AND dest IN (SELECT id FROM district_accounts)
 UNION ALL SELECT 'a4_sales_units',coalesce(sum(amount)*10000,0)::bigint FROM district_movements WHERE src IS NULL AND dest IS NOT NULL AND kind IN ('meal_purchase','inn_purchase','elixir_purchase','market_trade')
 UNION ALL SELECT 'a4_other_in_units',coalesce(sum(amount)*10000,0)::bigint FROM district_movements WHERE dest IN (SELECT id FROM district_accounts) AND NOT EXISTS (SELECT FROM district_accounts WHERE id=src) AND NOT(src IS NULL AND kind IN ('meal_purchase','inn_purchase','elixir_purchase','market_trade'))
 UNION ALL SELECT 'a4_out_units',coalesce(sum(amount)*10000,0)::bigint FROM district_movements WHERE src IN (SELECT id FROM district_accounts) AND NOT EXISTS (SELECT FROM district_accounts WHERE id=dest)
 UNION ALL SELECT 'a4_earnings_receipts',count(*) FROM earned_window
 UNION ALL SELECT 'a4_shadow_max_units',coalesce(sum(floor(amount*25)),0)::bigint FROM earned_window
 UNION ALL SELECT 'a4_hunger_events',count(*) FROM world_health_event WHERE world_id=:w AND kind='hunger' AND created_at BETWEEN (SELECT since FROM horizon WHERE days=100) AND :t
 UNION ALL SELECT 'a4_unprotected_nights',count(*) FROM world_health_event WHERE world_id=:w AND kind='unprotected_night' AND created_at BETWEEN (SELECT since FROM horizon WHERE days=100) AND :t
 UNION ALL SELECT 'a4_equipment_wear',coalesce(sum(greatest(0,durability_before-durability_after)),0)::bigint FROM craft_equipment_wear_history WHERE owner_user_id IN (SELECT user_id FROM district_households) AND created_at BETWEEN (SELECT since FROM horizon WHERE days=100) AND :t
 UNION ALL SELECT 'a4_damaged_sites',count(*) FROM world_node WHERE root_id=:w AND status='active' AND condition<max_condition
 UNION ALL SELECT 'farm_cycles',count(*) FROM farm_cycles
 UNION ALL SELECT 'farm_age',coalesce(max(:t-planted_at),0) FROM farm_cycles WHERE closed_at IS NULL
 UNION ALL SELECT 'farm_duration',coalesce(max(ready_at-planted_at),0) FROM farm_cycles
 UNION ALL SELECT 'farm_water_open',count(*) FROM farm_cycles WHERE closed_at IS NULL AND water_due_at IS NOT NULL
 UNION ALL SELECT 'farm_overdue',count(*) FROM farm_cycles WHERE closed_at IS NULL AND water_due_at IS NOT NULL AND :t>=least(ready_at,water_due_at+(terms->>'water_window_seconds')::int)
 UNION ALL SELECT 'farm_ripe',count(*) FROM farm_cycles WHERE closed_at IS NULL AND ready_at<=:t AND ready_at+(terms->>'harvest_window_seconds')::int>:t
 UNION ALL SELECT 'farm_expired',count(*) FROM farm_cycles WHERE closed_at IS NULL AND ready_at+(terms->>'harvest_window_seconds')::int<=:t
 UNION ALL SELECT 'farm_closed',count(*) FROM farm_cycles WHERE closed_at IS NOT NULL
 UNION ALL SELECT 'farm_'||a.kind,count(*) FROM farm_cycles c JOIN world_crop_action a ON a.cycle_id=c.id
  WHERE a.kind IN ('water','harvest','mulch','cancel','sow') GROUP BY a.kind
 UNION ALL SELECT 'farm_pantry_water',coalesce(sum(i.item_quantity),0)::bigint FROM world_npc_policy p JOIN craft_inventory i ON i.user_id=p.bot_user_id JOIN craft_storage s ON s.id=i.storage_id AND s.kind='backpack' JOIN craft_item d ON d.id=i.item_id AND d.code='classic-water' WHERE p.enabled=1 AND p.world_id=:w AND i.item_quantity>0
 UNION ALL SELECT 'farm_bag_seeds',coalesce(sum(i.item_quantity),0)::bigint FROM world_npc_policy p JOIN craft_inventory i ON i.user_id=p.bot_user_id JOIN craft_storage s ON s.id=i.storage_id AND s.kind='backpack' JOIN craft_item d ON d.id=i.item_id AND d.code='world-carrot-seed' WHERE p.enabled=1 AND p.world_id=:w AND i.item_quantity>0
 UNION ALL SELECT 'farm_output_qty',coalesce(sum(m.quantity),0)::bigint FROM farm_cycles c
  JOIN world_harvest_result h ON c.id=h.cycle_id JOIN craft_item d ON d.id=h.item_id AND d.code='world-carrot'
  JOIN inventory_movement m ON m.operation_id=h.operation_id AND m.destination_storage_id=h.storage_id
   AND m.item_id=h.item_id AND m.reason='cultivation.harvest.output' AND m.source_storage_id IS NULL
 UNION ALL SELECT 'farm_accepted_yield',coalesce(sum(r.yield_quantity),0) FROM farm_cycles c
  JOIN world_crop_revision r ON c.crop_revision_id=r.id WHERE c.status='harvested'
 UNION ALL SELECT 'farm_bag_roots',coalesce(sum(i.item_quantity),0)::bigint FROM world_npc_policy p JOIN craft_inventory i ON i.user_id=p.bot_user_id JOIN craft_storage s ON s.id=i.storage_id AND s.kind='backpack' JOIN craft_item d ON d.id=i.item_id AND d.code='world-carrot' WHERE p.enabled=1 AND p.world_id=:w AND i.item_quantity>0
 UNION ALL SELECT 'farm_bot_'||h.kind,count(*) FROM history h JOIN actors a ON h.user_id=a.user_id WHERE a.bot AND h.kind IN ('cook','stock_kitchen','buy_supplies','eating','fetch_harvest','stock_seeds','make_seeds','sow','water','mulch','dig','harvest') GROUP BY h.kind
 UNION ALL SELECT 'farm_store_quantity',coalesce(sum(q),0) FROM farm_seed_listing
 UNION ALL SELECT 'farm_store_min_price_units',coalesce(min(price_units),0) FROM farm_seed_listing
 UNION ALL SELECT 'farm_dish_window',max(horizon) FROM farm_window
 UNION ALL SELECT 'farm_dish_limit',max(repeats) FROM farm_window
 UNION ALL SELECT 'farm_dishes_in_window',count(*) FROM world_health_event h JOIN world_npc_policy p ON h.world_id=p.world_id AND h.user_id=p.bot_user_id
 CROSS JOIN farm_window CROSS JOIN clock WHERE p.enabled=1 AND p.world_id=:w AND h.kind IN ('food:world-cooked-carrot','food:disorder:world-cooked-carrot') AND clock.speed=1 AND h.created_at>:t-horizon
 UNION ALL SELECT 'farm_full_fee',min(round(10000*(sow+water+harvest)))::bigint FROM farm_rates
 UNION ALL SELECT 'farm_sow_fee',min(round(10000*sow))::bigint FROM farm_rates
 UNION ALL SELECT 'farm_water_fee',min(round(10000*water))::bigint FROM farm_rates
 UNION ALL SELECT 'farm_harvest_fee',min(round(10000*harvest))::bigint FROM farm_rates
 UNION ALL SELECT 'farm_required_seeds',min(seeds) FROM farm_rates
 UNION ALL SELECT 'farm_garden_available',max(round(10000*free))::bigint FROM supply_money
 UNION ALL SELECT 'farm_fee_gap',min(round(10000*greatest(0,r.sow+r.water+r.harvest-s.free)))::bigint FROM farm_rates r CROSS JOIN supply_money s
 UNION ALL SELECT 'operator_can_plan',count(*) FROM bot_actions WHERE above_floor
 UNION ALL SELECT 'operator_in_transit',count(*) FROM bot_actions WHERE in_transit
 UNION ALL SELECT 'operator_at_kitchen',count(*) FROM bot_actions WHERE at_kitchen
 UNION ALL SELECT 'operator_at_garden',count(*) FROM bot_actions WHERE at_garden
 UNION ALL SELECT 'operator_at_site',count(*) FROM bot_actions WHERE at_home
 UNION ALL SELECT 'operator_next_in_s',coalesce(max(greatest(0,due_at-:t)),0) FROM bot_actions
 UNION ALL SELECT 'operator_last_s',coalesce(max(greatest(0,:t-tick_at)),0) FROM bot_actions
 UNION ALL SELECT 'current_watering_in_s',min(greatest(0,water_due_at-:t)) FROM farm_cycles WHERE closed_at IS NULL AND water_due_at IS NOT NULL
 UNION ALL SELECT 'current_harvest_in_s',min(greatest(0,ready_at-:t)) FROM farm_cycles WHERE closed_at IS NULL
 UNION ALL SELECT 'current_plot_yield',max((terms->>'yield_quantity')::int) FROM farm_cycles WHERE closed_at IS NULL
 UNION ALL SELECT 'current_water_'||direction||'_'||channel,coalesce(sum(quantity),0)::bigint FROM water_since_shift GROUP BY direction,channel
 UNION ALL SELECT 'ledger_balance',round(sum(amount)*10000)::bigint FROM public_garden
 UNION ALL SELECT 'ledger_reserved',round(sum(reserved)*10000)::bigint FROM public_garden
 UNION ALL SELECT 'ledger_free',round(sum(amount-reserved)*10000)::bigint FROM public_garden
 UNION ALL SELECT 'ledger_all_in',coalesce(round(sum(amount)*10000),0)::bigint FROM garden_ledger WHERE incoming
 UNION ALL SELECT 'ledger_all_out',coalesce(round(sum(amount)*10000),0)::bigint FROM garden_ledger WHERE outgoing
 UNION ALL SELECT 'ledger_city',coalesce(round(sum(amount)*10000),0)::bigint FROM garden_ledger WHERE incoming AND city_funded AND kind='npc_entry_funding'
 UNION ALL SELECT 'ledger_sales',coalesce(round(sum(amount)*10000),0)::bigint FROM garden_ledger WHERE incoming AND from_sales
 UNION ALL SELECT 'ledger_dig_pay',coalesce(round(sum(amount)*10000),0)::bigint FROM garden_ledger WHERE outgoing AND kind='resource_wage' AND line_code LIKE 'dig-%'
 UNION ALL SELECT 'ledger_wages',coalesce(round(sum(amount)*10000),0)::bigint FROM garden_ledger WHERE outgoing AND kind='resource_wage'
 UNION ALL SELECT 'ledger_harvest_pay',coalesce(round(sum(amount)*10000),0)::bigint FROM garden_crop_actions WHERE paid_by_plot AND paid_to_gardener AND hired AND kind='harvest' AND payment='resource_wage'
 UNION ALL SELECT 'ledger_worker_plot_fees',coalesce(round(sum(amount)*10000),0)::bigint FROM garden_crop_actions WHERE hired AND paid_by_workers_site AND payment='mandatory_fee'
 UNION ALL SELECT 'ledger_owner_water',coalesce(round(sum(amount)*10000),0)::bigint FROM garden_crop_actions WHERE NOT hired AND paid_by_plot AND kind='water' AND payment='mandatory_fee'
 UNION ALL SELECT 'ledger_all_plot_fees',coalesce(round(sum(amount)*10000),0)::bigint FROM garden_ledger WHERE outgoing AND kind='mandatory_fee'
 UNION ALL SELECT 'ledger_hired_work',count(distinct id) FROM garden_crop_actions WHERE hired
 UNION ALL SELECT 'ledger_self_work',count(distinct id) FROM garden_crop_actions WHERE NOT hired
 UNION ALL SELECT 'ledger_current_water_due',coalesce(sum(round(10000*(r.config_json::jsonb#>>'{fees,water}')::numeric)),0)::bigint
  FROM farm_cycles c JOIN world_crop_revision r ON r.id=c.crop_revision_id JOIN world_bed b ON b.node_id=c.bed_id
  JOIN public_garden g ON g.garden=b.garden_node_id WHERE c.closed_at IS NULL AND c.water_due_at IS NOT NULL
 UNION ALL SELECT 'operator_dug',count(*) FROM world_bed b JOIN world_node n ON n.id=b.node_id JOIN world_npc_policy p ON p.bot_user_id=n.owner_user_id AND p.world_id=:w WHERE b.dug_at IS NOT NULL AND n.code='npc-bot-garden-bed'
 UNION ALL SELECT 'flow_sales',direct_sales FROM direct_proof
 UNION ALL SELECT 'flow_lots',matched_lots FROM direct_proof
 UNION ALL SELECT 'flow_payroll',fully_funded FROM direct_proof
 UNION ALL SELECT 'flow_wage_units',(paid*10000)::bigint FROM direct_proof
 UNION ALL SELECT 'farm_free_beds',count(*) FROM world_bed b JOIN world_node n ON n.id=b.node_id JOIN world_node g ON g.id=b.garden_node_id
 JOIN world_npc_policy p ON g.owner_user_id=p.bot_user_id AND g.parent_id=p.site_node_id
 WHERE p.enabled=1 AND p.world_id=:w AND n.status='active' AND g.status='active' AND b.unlocked=1 AND b.dug_at IS NULL
 AND NOT EXISTS (SELECT FROM world_bed_active_cycle ac WHERE ac.bed_id=b.node_id)
 UNION ALL SELECT 'irrigation_events',count(*) FROM irrigation
 UNION ALL SELECT 'irrigation_debited',coalesce(sum(m.quantity),0)::bigint FROM irrigation c JOIN inventory_movement m
  ON m.operation_id=c.operation_id AND m.item_id=c.water_item_id
   AND m.source_storage_id IS NOT NULL AND m.destination_storage_id IS NULL AND m.reason='cultivation.water.consume'
 UNION ALL SELECT 'irrigation_debited_24h',coalesce(sum(m.quantity),0)::bigint FROM irrigation c JOIN inventory_movement m
  ON m.operation_id=c.operation_id AND m.item_id=c.water_item_id
   AND m.source_storage_id IS NOT NULL AND m.destination_storage_id IS NULL AND m.reason='cultivation.water.consume'
  WHERE c.created_at BETWEEN :t-86400 AND :t
 UNION ALL SELECT 'shift_proven_auto',count(*) FROM starter_completed w
  WHERE charges=1 AND exact_units>0 AND auto AND EXISTS (SELECT 1 FROM jsonb_each_text(w.spec->'output'))
  AND NOT EXISTS (
    SELECT 1 FROM jsonb_each_text(w.spec->'output') product WHERE product.value::integer IS DISTINCT FROM
     (SELECT sum(m.quantity) FROM inventory_movement m JOIN craft_item i ON i.id=m.item_id AND i.code=product.key
       WHERE m.operation_id=w.operation_id AND m.reason='source:'||w.action_code||'.output'
        AND m.destination_storage_id=w.target_storage_id))
 UNION ALL SELECT 'shift_water_produced',coalesce(sum(m.quantity),0) FROM starter_completed w
  JOIN inventory_movement m ON m.operation_id=w.operation_id AND m.reason='source:gather-water.output'
  JOIN craft_item i ON i.id=m.item_id AND i.code='classic-water'
  WHERE m.destination_storage_id=w.target_storage_id AND charges=1 AND exact_units>0 AND auto
 UNION ALL SELECT 'shift_root_issued',coalesce(sum(s.quantity),0) FROM world_supply_claim s JOIN world_npc_policy p ON s.world_id=p.world_id
  AND s.user_id=p.bot_user_id WHERE s.world_id=:w AND s.item_code='world-carrot' AND s.created_at BETWEEN :t-86400 AND :t
 UNION ALL SELECT 'shift_bot_planted',count(*) FROM world_crop_cycle c JOIN world_crop_action a ON a.cycle_id=c.id AND a.kind='sow'
   JOIN world_npc_policy p ON p.bot_user_id=c.owner_user_id WHERE p.world_id=:w AND a.created_at BETWEEN :t-86400 AND :t
 UNION ALL SELECT 'shift_bot_harvest_roots',coalesce(sum(h.quantity),0) FROM world_crop_cycle c JOIN world_harvest_result h ON h.cycle_id=c.id
   JOIN craft_item i ON i.id=h.item_id AND i.code='world-carrot' JOIN world_npc_policy p ON p.bot_user_id=c.owner_user_id
   WHERE p.world_id=:w AND h.created_at BETWEEN :t-86400 AND :t
 UNION ALL SELECT 'a4_water_used',coalesce(sum(water_quantity),0)::bigint FROM irrigation
 UNION ALL SELECT 'a4_water_used_24h',coalesce(sum(water_quantity),0)::bigint FROM irrigation WHERE created_at>=:t-86400
 UNION ALL SELECT 'a4_irrigation_ops',count(*) FROM irrigation
 UNION ALL SELECT 'shift_completed',count(*) FROM starter_completed
 UNION ALL SELECT 'shift_paid_exactly_once',count(*) FROM starter_completed WHERE charges=1 AND exact_units>0
 UNION ALL SELECT 'shift_autonomous',count(*) FROM starter_completed WHERE auto
 UNION ALL SELECT 'shift_wage_units',coalesce(sum(exact_units),0) FROM starter_completed
 UNION ALL SELECT 'shift_water',count(*) FROM starter_completed WHERE code='npc-bot-water'
 UNION ALL SELECT 'shift_meadow',count(*) FROM starter_completed WHERE code='npc-bot-meadow'
 UNION ALL SELECT 'shift_sales_units',coalesce(sum(amount_cr*10000),0)::bigint FROM starter_sales
 UNION ALL SELECT 'shift_eligible_units',coalesce(sum(eligible_cr*10000),0)::bigint FROM starter_sales
 UNION ALL SELECT 'shift_invested_units',coalesce(sum(amount_cr*10000),0)::bigint FROM starter_income
 UNION ALL SELECT 'shift_water_revenue_units',coalesce(sum((allocation->>n.id::text)::numeric*10000),0)::bigint FROM starter_income CROSS JOIN npc_entry n WHERE n.code='npc-bot-water'
 UNION ALL SELECT 'shift_meadow_revenue_units',coalesce(sum((allocation->>n.id::text)::numeric*10000),0)::bigint FROM starter_income CROSS JOIN npc_entry n WHERE n.code='npc-bot-meadow'
 UNION ALL SELECT 'entry_local_'||replace(code,'-','_'),local FROM npc_entry_stock
 UNION ALL SELECT 'entry_market_'||replace(code,'-','_'),market FROM npc_entry_stock
 UNION ALL SELECT 'entry_salestarget',coalesce((p.config_json::jsonb#>>'{market,stock_per_item}')::integer,0) FROM world_economy_current c JOIN world_economy_profile p ON p.id=c.profile_id
 UNION ALL SELECT 'entry_bot_root_used',count(*) FROM world_supply_claim h JOIN world_npc_policy p ON h.world_id=p.world_id AND h.user_id=p.bot_user_id JOIN craft_item d ON h.item_id=d.id WHERE p.world_id=:w AND p.enabled=1 AND d.code='world-carrot'
 UNION ALL SELECT 'entry_city_net',coalesce(sum(greatest(n.free-coalesce((SELECT sum(l.remaining_amount) FROM economy_funding_lot l WHERE l.budget_account_id=a.id AND l.remaining_amount>0),0),0)*10000),0)::bigint FROM npc_entry n JOIN world_npc_policy p ON p.city_node_id=n.id JOIN economy_subject s ON s.node_id=n.id JOIN economy_account a ON a.subject_id=s.id AND a.role='budget' AND a.currency='Cr' WHERE n.managed
 UNION ALL SELECT 'entry_refill_in_s',coalesce(max(greatest(f.last_refill_at+greatest(f.interval_seconds,3600)-:t,0)),0) FROM world_npc_funding f JOIN world_npc_policy p ON f.site_id=p.site_node_id WHERE f.enabled AND p.enabled=1 AND p.world_id=:w
 UNION ALL SELECT 'entry_sweep_in_s',coalesce(max(greatest(p.last_refill_at+p.refill_interval_seconds-:t,0)),0) FROM world_npc_policy p WHERE p.enabled=1 AND p.world_id=:w
 UNION ALL SELECT 'verify_transfers',count(*) FROM verify_trades
 UNION ALL SELECT 'verify_stays',count(*) FROM verify_stays
 UNION ALL SELECT 'verify_inn_transfers',count(*) FROM verify_trades t JOIN verify_stays s USING(operation_id)
 UNION ALL SELECT 'verify_builds',count(*) FROM world_build b CROSS JOIN verify_window z WHERE b.finished_at BETWEEN z.a AND z.b OR b.created_at BETWEEN z.a AND z.b
 UNION ALL SELECT 'verify_build_work',count(*) FROM world_build_work b CROSS JOIN verify_window z WHERE b.accounted_at BETWEEN z.a AND z.b
 UNION ALL SELECT 'verify_reserves',count(*) FROM world_starter_reserve s CROSS JOIN verify_window z WHERE s.updated_at BETWEEN z.a AND z.b
 UNION ALL SELECT 'verify_holds',count(*) FROM economy_spending_commitment s CROSS JOIN verify_window z WHERE s.closed_at BETWEEN z.a AND z.b OR s.created_at BETWEEN z.a AND z.b
 UNION ALL SELECT 'verify_moves',count(*) FROM verify_moves
 UNION ALL SELECT 'verify_stock_moves',count(*) FROM verify_moves WHERE code IN ('classic-herb','classic-water')
 UNION ALL SELECT 'verify_movements_second',min(m.created_at)-min(z.a) FROM verify_moves m CROSS JOIN verify_window z
 UNION ALL SELECT 'verify_automation',count(*) FROM history h CROSS JOIN verify_window z WHERE h.created_at BETWEEN z.a AND z.b
 UNION ALL SELECT 'verify_market_transfers',count(*) FROM verify_trades t WHERE EXISTS(SELECT FROM world_market_trade w WHERE w.operation_id=t.operation_id)
 UNION ALL SELECT 'verify_operations',count(*) FROM game_operation o CROSS JOIN verify_window z WHERE o.created_at BETWEEN z.a AND z.b
 UNION ALL SELECT 'verify_release_ops',count(*) FROM game_operation o CROSS JOIN verify_window z WHERE o.created_at BETWEEN z.a AND z.b AND o.type LIKE '%release%'
 UNION ALL SELECT 'verify_worker_ops',count(*) FROM game_operation o CROSS JOIN verify_window z WHERE o.created_at BETWEEN z.a AND z.b AND (o.type LIKE '%automation%' OR o.type LIKE '%npc%' OR o.type LIKE '%system%')
 UNION ALL SELECT 'verify_worker_moves',count(*) FROM verify_moves m JOIN game_operation o ON m.operation_id=o.id WHERE o.type LIKE '%automation%' OR o.type LIKE '%npc%' OR o.type LIKE '%system%'
 UNION ALL SELECT 'verify_nearby_moves',count(*) FROM inventory_movement m CROSS JOIN verify_window z WHERE m.created_at BETWEEN z.a-15 AND z.b+15
 UNION ALL SELECT 'verify_nearby_transfers',count(*) FROM economy_transfer t CROSS JOIN verify_window z WHERE t.created_at BETWEEN z.a-15 AND z.b+15
 UNION ALL SELECT 'verify_nearby_stays',count(*) FROM world_inn_stay s CROSS JOIN verify_window z WHERE s.checked_in_at BETWEEN z.a-15 AND z.b+15
 UNION ALL SELECT 'verify_worker_payments',count(*) FROM verify_trades m JOIN game_operation o ON m.operation_id=o.id WHERE o.type LIKE '%automation%' OR o.type LIKE '%npc%' OR o.type LIKE '%system%'
 UNION ALL SELECT 'entry_garden_refill',COALESCE(sum(t.amount*10000),0)::bigint FROM economy_transfer t JOIN economy_account a ON t.destination_account_id=a.id JOIN economy_subject e ON e.id=a.subject_id JOIN world_node n ON n.id=e.node_id WHERE n.code='npc-bot-garden' AND t.kind='npc_entry_funding' AND t.created_at>=:t-86400
 UNION ALL SELECT 'shift_garden_revenue_units',coalesce(sum((allocation->>n.id::text)::numeric*10000),0)::bigint FROM starter_income CROSS JOIN world_node n WHERE n.code='npc-bot-garden'
 UNION ALL SELECT 'entry_grants_sum',coalesce(sum(t.amount*10000),0)::bigint FROM economy_transfer t WHERE t.kind='npc_entry_funding' AND t.created_at>=:t-86400
 UNION ALL SELECT 'entry_seed_cycle_'||h.kind,count(*) FROM history h JOIN actors a ON h.user_id=a.user_id WHERE a.bot AND h.kind IN ('gather','stock_seeds','make_seeds','sow','harvest','water','stock_kitchen') GROUP BY h.kind
 UNION ALL SELECT 'entry_cargo_open',count(*) FROM world_drying_cargo c WHERE c.active_root IS NOT NULL AND c.expires_at>:t
 UNION ALL SELECT 'entry_worker_wages',count(*) FROM economy_transfer t JOIN economy_account a ON t.source_account_id=a.id JOIN economy_subject b ON b.id=a.subject_id JOIN npc_entry n ON n.id=b.node_id WHERE t.kind='resource_wage' AND t.created_at>=:t-86400
 UNION ALL SELECT 'entry_city_free',coalesce(sum(free*10000),0)::bigint FROM npc_entry n JOIN world_npc_policy p ON n.id=p.city_node_id WHERE managed
 UNION ALL SELECT 'entry_wage',coalesce(max(wage*10000),0)::bigint FROM npc_entry
 UNION ALL SELECT 'entry_sources_paid',count(*) FROM npc_entry n WHERE managed AND free>=wage AND code LIKE 'npc-bot-%' AND NOT EXISTS (SELECT FROM world_npc_policy WHERE city_node_id=n.id)
 UNION ALL SELECT 'entry_water_free',coalesce(sum(free*10000),0)::bigint FROM npc_entry WHERE code='npc-bot-water'
 UNION ALL SELECT 'entry_meadow_free',coalesce(sum(free*10000),0)::bigint FROM npc_entry WHERE code='npc-bot-meadow'
 UNION ALL SELECT 'entry_water_stock',coalesce(sum(i.item_quantity),0)::bigint FROM world_npc_policy p JOIN craft_inventory i ON i.user_id=p.bot_user_id JOIN craft_item d ON d.id=i.item_id AND d.code='classic-water' WHERE p.enabled=1 AND p.world_id=:w AND i.item_quantity>0
 UNION ALL SELECT 'entry_water_wages',count(*) FROM economy_transfer t JOIN economy_account a ON t.source_account_id=a.id JOIN economy_subject b ON b.id=a.subject_id JOIN npc_entry n ON n.id=b.node_id AND n.code='npc-bot-water' WHERE t.kind='resource_wage' AND t.created_at>=:t-86400
 UNION ALL SELECT 'entry_bot_carrot_claims_24h',count(*) FROM world_supply_claim c JOIN craft_item d ON d.id=c.item_id JOIN world_npc_policy p ON p.world_id=c.world_id AND c.user_id=p.bot_user_id WHERE p.world_id=:w AND p.enabled=1 AND d.code='world-carrot' AND c.created_at>=:t-86400
 UNION ALL SELECT 'entry_new_funding',count(*) FROM economy_transfer t WHERE t.kind='npc_entry_funding' AND t.created_at>=:t-86400
 UNION ALL SELECT 'dinners_worker_15m',count(*) FROM paid_meals
 UNION ALL SELECT 'dinners_single_receipt_15m',count(*) FROM paid_meals WHERE receipts=1
 UNION ALL SELECT 'dinners_bot_receipt_15m',count(*) FROM paid_meals WHERE bot AND receipts=1
 UNION ALL SELECT 'dinners_after_travel_15m',count(*) FROM paid_meals p WHERE receipts=1
    AND EXISTS (SELECT FROM history h WHERE h.user_id=p.user_id AND h.kind='food_travel' AND h.created_at BETWEEN p.created_at-240 AND p.created_at-1)
 UNION ALL SELECT 'lodging_offline_15m',count(*) FROM paid_stays
 UNION ALL SELECT 'lodging_single_receipt_15m',count(*) FROM paid_stays WHERE receipts=1
 UNION ALL SELECT 'lodging_bot_receipt_15m',count(*) FROM paid_stays WHERE receipts=1 AND bot
 UNION ALL SELECT 'bot_shift_15m',count(*) FROM history h JOIN waiting w ON h.user_id=w.user_id
    WHERE w.bot AND h.created_at>:t-900 AND h.kind IN ('source','source_completed','repair','build','cook','harvest','sow','dig','water')
 UNION ALL SELECT 'bot_travel_15m',count(*) FROM history h JOIN waiting w ON h.user_id=w.user_id
    WHERE w.bot AND h.created_at>:t-900 AND h.kind IN ('travel','food_travel','supply_travel')
 UNION ALL SELECT 'lodging_after_autonomous_trip_15m',count(*) FROM paid_stays p WHERE receipts=1
   AND EXISTS(SELECT FROM history h WHERE h.user_id=p.user_id AND h.kind='travel' AND h.inn AND h.created_at BETWEEN p.checked_in_at-300 AND p.checked_in_at-1)
 UNION ALL SELECT 'housing_assigned',count(*) FROM shelter_assignments WHERE assigned=1
 UNION ALL SELECT 'housing_conflicting',count(*) FROM shelter_assignments WHERE assigned>1
 UNION ALL SELECT 'resident_count',count(*) FROM actors WHERE eligible
 UNION ALL SELECT 'no_assigned_lodging',count(*) FROM actors a LEFT JOIN shelter_assignments s ON s.user_id=a.user_id WHERE a.eligible AND s.assigned IS NULL
 UNION ALL SELECT 'canteen_objects',kitchens FROM local_canteen
 UNION ALL SELECT 'npc_meal_deficit_units',coalesce(sum(greatest(0,round((t.dinner-p.credit)*10000))),0)
   FROM waiting w JOIN persone p ON p.user_id=w.user_id CROSS JOIN terms t WHERE w.bot AND t.dinner>0
 UNION ALL SELECT 'npc_night_deficit_units',coalesce(sum(greatest(0,round((1-p.credit)*10000))),0)
   FROM waiting w JOIN persone p ON p.user_id=w.user_id WHERE w.bot
 UNION ALL SELECT 'recipe_roots',coalesce(max(roots),0) FROM terms
 UNION ALL SELECT 'recipe_seed_roots',coalesce(max(seed_roots),0) FROM terms
 UNION ALL SELECT 'crop_'||kind,value FROM (
   SELECT r.seed_quantity seeds,r.water_quantity water,r.yield_quantity harvest,r.grow_seconds grow,r.water_interval_seconds gap
   FROM world_crop_revision r JOIN craft_item i ON i.id=r.yield_item_id AND i.code='world-carrot'
   WHERE r.status='published' ORDER BY r.id DESC LIMIT 1
 ) z CROSS JOIN LATERAL (VALUES ('seeds',seeds),('water',water),('harvest',harvest),('grow',grow),('gap',gap)) a(kind,value)
 UNION ALL SELECT 'kitchen_available',count(*) FROM world_canteen_lot l CROSS JOIN clock c
   WHERE l.world_id=:w AND l.state='ready' AND l.remaining=1 AND l.expires_game_at>c.game
 UNION ALL SELECT 'kitchen_in_transit',count(*) FROM world_canteen_lot l CROSS JOIN clock c
   WHERE l.world_id=:w AND l.state='carried' AND l.remaining=1 AND l.expires_game_at>c.game
 UNION ALL SELECT 'kitchen_paid',count(*) FROM world_canteen_lot l JOIN economy_transfer t ON t.id=l.transfer_id
   AND t.operation_id=l.sale_op AND t.kind='meal_purchase' AND t.amount=l.paid_cr WHERE l.world_id=:w AND l.state='eaten' AND l.remaining=0
 UNION ALL SELECT 'freight_paid',count(*) FROM world_canteen_freight f JOIN world_canteen_trip t ON t.freight_id=f.id
   WHERE f.world_id=:w AND f.state='paid' AND t.paid_op IS NOT NULL
 UNION ALL SELECT 'freight_active',count(*) FROM world_canteen_trip WHERE world_id=:w AND active_worker IS NOT NULL
 UNION ALL SELECT 'seed_profile_has_seed',count(*) FROM seed_allowance WHERE code='world-carrot-seed' AND base>0
 UNION ALL SELECT 'seed_profile_has_root',count(*) FROM seed_allowance WHERE code='world-carrot' AND base>0
 UNION ALL SELECT 'seed_other_workers_upper',count(*) FROM seed_access WHERE has_seed OR has_root
 UNION ALL SELECT 'seed_other_workers_supplied_upper',count(*) FROM seed_access WHERE has_seed AND has_tool AND has_water
 UNION ALL SELECT 'garden_hire_possible_upper',count(*) FROM garden_hire WHERE allowed AND free>=harvest_rate+dig_rate
 UNION ALL SELECT 'garden_hire_harvest_units',coalesce(max(round(harvest_rate*10000)),0) FROM garden_hire WHERE allowed
 UNION ALL SELECT 'garden_hire_dig_units',coalesce(max(round(dig_rate*10000)),0) FROM garden_hire WHERE allowed
 UNION ALL SELECT 'garden_hire_short_units',coalesce(max(round(greatest(0,harvest_rate+dig_rate-free)*10000)),0) FROM garden_hire WHERE allowed
 UNION ALL SELECT 'seed_autonomous_today_upper',count(*) FROM local_allowance
   WHERE NOT bot AND base>0 AND (credit_left OR fixed OR minimum>0) AND NOT used_today
 UNION ALL SELECT 'seed_autonomous_claimed',count(*) FROM local_allowance WHERE NOT bot AND used_today
 UNION ALL SELECT 'seed_autonomous_future_upper',count(*) FROM local_allowance
   WHERE NOT bot AND base>0 AND (credit_left OR fixed OR minimum>0)
 UNION ALL SELECT 'seed_daily_possible',count(*) FROM seed_allowance WHERE base>0 AND (credit_left OR fixed OR minimum>0)
 UNION ALL SELECT 'seed_daily_now',count(*) FROM seed_allowance WHERE base>0 AND (credit_left OR fixed OR minimum>0) AND NOT used_today
 UNION ALL SELECT 'seed_public_ground',count(*) FROM world_ground_item g
   JOIN world_node n ON n.id=g.node_id AND n.root_id=:w AND n.visibility='public' AND n.status='active'
   JOIN craft_inventory i ON i.id=g.inventory_id AND i.item_quantity>0
   JOIN craft_item d ON d.id=i.item_id AND d.active=1 AND d.code IN ('world-carrot-seed','world-carrot')
 UNION ALL SELECT 'district_inn_places_upper',least(count(*),1)*50 FROM active_inns
 UNION ALL SELECT 'district_inn_calendar',count(*) FROM inn_window
 UNION ALL SELECT 'district_inn_paid_beds',count(DISTINCT b.bed) FROM booked b WHERE b.bed BETWEEN 1 AND 50
 UNION ALL SELECT 'district_inn_unmatched',count(*) FROM booked b WHERE NOT EXISTS (SELECT FROM economy_transfer t
   WHERE t.operation_id=b.operation_id AND t.kind='inn_purchase' AND t.amount=1)
 UNION ALL SELECT 'funding_targets',count(*) FROM targets
 UNION ALL SELECT 'funding_open_gap_units',coalesce(sum(first_pass),0) FROM ranked
 UNION ALL SELECT 'funding_garden_rank',coalesce(max(pos),0) FROM ranked WHERE garden
 UNION ALL SELECT 'funding_required_units',coalesce(max(cost),0) FROM fundable
 UNION ALL SELECT 'funding_within_day',count(*) FROM fundable WHERE same_day
 UNION ALL SELECT 'funding_new_receipts_needed_units',coalesce(max(incoming),0) FROM fundable
 UNION ALL SELECT 'funding_market_lines_sufficient',count(*) FROM purchases WHERE available>=qty
 UNION ALL SELECT 'funding_single_offer_cost_units',coalesce(max(total),0)::bigint FROM cheapest
 UNION ALL SELECT 'funding_single_offer_quantity',coalesce(max(qty),0)::bigint FROM cheapest
 UNION ALL SELECT 'funding_single_offer_'||replace(code,'-','_'),1 FROM cheapest WHERE code ~ '^[a-z][a-z0-9-]{1,49}$'
 UNION ALL SELECT 'garden_stale_slots',count(*) FROM craft_inventory i JOIN craft_storage s ON s.id=i.storage_id
   JOIN world_node n ON n.id=s.node_id AND n.root_id=:w
   WHERE s.kind='stockpile' AND s.status='active' AND i.slot IS NOT NULL AND i.item_quantity<=0
 UNION ALL SELECT 'reserve_decisions',count(*) FROM world_reserve_entry WHERE world_id=:w AND kind='fund'
 UNION ALL SELECT 'reserve_funded_units',coalesce(sum(amount)*10000,0)::bigint FROM world_reserve_entry WHERE world_id=:w AND kind='fund'
 UNION ALL SELECT 'reserve_arrivals',count(*) FROM world_reserve_entry WHERE world_id=:w AND kind='delivery'
 UNION ALL SELECT 'reserve_served',count(*) FROM world_reserve_entry WHERE world_id=:w AND kind='return'
 UNION ALL SELECT 'reserve_expired',count(*) FROM world_reserve_entry WHERE world_id=:w AND kind='loss'
 UNION ALL SELECT 'reserve_ready_pairs',count(*) FROM world_reserve_pair WHERE world_id=:w AND state='stock' AND expires_at>:t
 UNION ALL SELECT 'reserve_unmatched_pairs',count(*) FROM world_reserve_pair p WHERE world_id=:w AND NOT EXISTS (
   SELECT FROM world_reserve_entry e JOIN economy_transfer t ON t.id=e.transfer_id
   WHERE e.world_id=p.world_id AND e.node_id=p.node_id AND e.operation=p.order_op AND e.kind='delivery')
 UNION ALL SELECT 'funding_enabled',count(*) FROM funding_room WHERE enabled
 UNION ALL SELECT 'funding_share_bps',coalesce(max(share_bps),0) FROM funding_room WHERE enabled
 UNION ALL SELECT 'funding_unspent_revenue',count(*) FROM funding_room WHERE enabled AND had_revenue
 UNION ALL SELECT 'funding_day_open',count(*) FROM funding_room WHERE enabled AND left_today>0
 UNION ALL SELECT 'funding_now_upper_units',coalesce(round(sum(least(liquid,left_today))*10000),0)
   FROM funding_room WHERE enabled
 UNION ALL SELECT 'funding_new_sales_24h',count(*) FROM world_npc_revenue t
   JOIN funding_room f ON f.site_id=t.site_id WHERE t.created_at>:t-86400 AND t.amount_cr>0
 UNION ALL SELECT 'district_active_settlements',count(*) FROM world_node n
   WHERE n.root_id=:w AND n.node_type='SETTLEMENT' AND n.status='active'
 UNION ALL SELECT 'district_occupied_settlements',count(DISTINCT n.id) FROM world_node n
   JOIN world_node_closure c ON c.ancestor_id=n.id JOIN world_membership m ON m.world_id=:w AND m.starter_site_id=c.descendant_id
   WHERE n.root_id=:w AND n.node_type='SETTLEMENT' AND n.status='active'
 UNION ALL SELECT 'district_active_operators',count(DISTINCT city_node_id) FROM world_npc_policy WHERE enabled=1 AND world_id=:w
 UNION ALL SELECT 'district_public_kitchens',kitchens FROM local_canteen
 UNION ALL SELECT 'district_stocked_sites',count(DISTINCT o.node_id) FROM world_pantry_portion o CROSS JOIN clock c
   WHERE o.world_id=:w AND o.state='stored' AND o.expires>c.game
 UNION ALL SELECT 'district_wage_receipts_24h',count(*) FROM eligible_wages
 UNION ALL SELECT 'district_wage_levy_upper_units',coalesce(sum(ceiling_units),0)::bigint FROM eligible_wages
 UNION ALL SELECT 'district_residents',residents FROM district
 UNION ALL SELECT 'district_inn_sites_upper',count(*) FROM world_node n WHERE n.root_id=:w
   AND n.code='npc-bot-inn' AND n.status='active' AND n.condition>0 AND NOT EXISTS (
     SELECT FROM world_node_closure r JOIN world_node a ON a.id=r.ancestor_id
     WHERE r.descendant_id=n.id AND (a.status<>'active' OR a.condition<1))
 UNION ALL SELECT 'district_reserve_cash_short_units',round(greatest(0,64*residents-free)*10000)::bigint
   FROM kitchen_cost CROSS JOIN district
 UNION ALL SELECT 'district_reserve_room_upper_units',round(greatest(0,free-greatest(64*residents,raw*21,spent))*10000)::bigint
   FROM kitchen_cost CROSS JOIN district
 UNION ALL SELECT 'dry_active_roots_upper',count(*) FROM world_paid_root_unit WHERE world_id=:w AND active_inventory IS NOT NULL
 UNION ALL SELECT 'dry_pending',count(*) FROM world_pantry_job WHERE world_id=:w AND state='pending'
 UNION ALL SELECT 'dry_finished',count(*) FROM dry_receipts
 UNION ALL SELECT 'dry_mismatch',count(*) FROM dry_receipts WHERE consumed<>10 OR portions<>4
   OR paid IS DISTINCT FROM price OR stored_cost IS DISTINCT FROM paid
 UNION ALL SELECT 'dry_stock',count(*) FROM world_pantry_portion o CROSS JOIN clock c
   WHERE o.world_id=:w AND o.state='stored' AND o.expires>c.game
 UNION ALL SELECT 'dry_sold',count(*) FROM world_pantry_portion WHERE world_id=:w AND sale_op IS NOT NULL
 UNION ALL SELECT 'kitchen_priced',count(*) FROM kitchen_cost WHERE raw>0 AND haul>0
 UNION ALL SELECT 'kitchen_trip_units',round(haul*10000)::bigint FROM kitchen_cost
 UNION ALL SELECT 'kitchen_min_net_units',round((raw+haul)*10000)::bigint FROM kitchen_cost
 UNION ALL SELECT 'kitchen_hold_floor_units',round((greatest(raw*21,spent)+haul)*10000)::bigint FROM kitchen_cost
 UNION ALL SELECT 'kitchen_pre_sale_short_units',greatest(0,round((greatest(raw*21,spent)+haul-free)*10000))::bigint FROM kitchen_cost
 UNION ALL SELECT 'root_drying_recipes',count(*) FROM world_economy_current c JOIN world_economy_profile x ON c.profile_id=x.id
   CROSS JOIN LATERAL jsonb_each(x.config_json::jsonb->'recipes') r WHERE c.id=1 AND r.value#>>'{ingredients,world-carrot}'='10'
 UNION ALL SELECT 'freight_open',count(*) FROM world_canteen_freight WHERE world_id=:w AND state='open'
 UNION ALL SELECT 'garden_checked',count(*) FROM supply_money
 UNION ALL SELECT 'garden_cycle_units',coalesce(max(round((sow+water+harvest+dig)*10000)),0) FROM supply_money
 UNION ALL SELECT 'garden_shortfall_units',coalesce(max(greatest(0,round((sow+water+harvest+dig-free)*10000))),0) FROM supply_money
 UNION ALL SELECT 'garden_two_water',count(*) FROM (
    SELECT w.user_id FROM waiting w JOIN craft_storage s ON s.owner_user_id=w.user_id AND s.status='active' AND s.kind IN ('backpack','stockpile')
    JOIN craft_inventory i ON i.storage_id=s.id AND i.user_id=w.user_id AND i.item_quantity>0
    JOIN craft_item d ON d.id=i.item_id AND d.active=1 AND d.code='classic-water' WHERE w.bot GROUP BY w.user_id HAVING sum(i.item_quantity)>=2
 ) wet
 UNION ALL SELECT 'dinner_priced',count(*) FROM terms WHERE dinner>0
 UNION ALL SELECT 'npc_dinner_budget_block',count(*) FROM waiting w JOIN persone p ON p.user_id=w.user_id CROSS JOIN terms t
   WHERE w.bot AND t.dinner>0 AND p.credit<t.dinner
 UNION ALL SELECT 'npc_inn_budget_block',count(*) FROM waiting w JOIN persone p ON p.user_id=w.user_id WHERE w.bot AND p.credit<1
 UNION ALL SELECT 'listed_roots_upper_bound',coalesce(sum(remaining),0) FROM public_supply WHERE code='world-carrot' AND sales AND priced AND dated
 UNION ALL SELECT 'listed_seeds_upper_bound',coalesce(sum(remaining),0) FROM public_supply WHERE code='world-carrot-seed' AND sales AND priced AND dated
 UNION ALL SELECT 'active_plantings',count(*) FROM world_crop_cycle c JOIN world_node n ON n.id=c.bed_id AND n.root_id=:w AND n.status='active' WHERE c.closed_at IS NULL
 UNION ALL SELECT 'incoming_starts_10m',count(*) FROM history h WHERE kind='source' AND h.created_at>:t-600 AND EXISTS (SELECT FROM waiting w WHERE w.user_id=h.user_id)
 UNION ALL SELECT 'inn_returns_after_rest_10m',count(*) FROM waiting w WHERE EXISTS(SELECT FROM history h WHERE h.user_id=w.user_id AND h.kind='rest' AND h.inn AND h.created_at BETWEEN :t-1500 AND :t)
   AND NOT EXISTS (SELECT FROM actors a WHERE a.user_id=w.user_id AND (a.inn OR a.target_inn))
 UNION ALL SELECT 'accepted_by_bot',count(*) FROM waiting w JOIN world_source_work r ON r.user_id=w.user_id AND r.active_key IS NOT NULL WHERE w.bot
 UNION ALL SELECT 'inn_players',count(*) FROM actors WHERE inn AND NOT moving AND NOT bot
 UNION ALL SELECT 'inn_bot',count(*) FROM actors WHERE inn AND NOT moving AND bot
 UNION ALL SELECT 'inn_nonmembers',count(*) FROM world_presence p JOIN world_node n ON n.id=p.node_id
 WHERE n.root_id=:w AND n.code='npc-bot-inn' AND coalesce(p.walk_arrives_at,0)<=:t AND NOT EXISTS (SELECT FROM actors a WHERE a.user_id=p.user_id)
 UNION ALL SELECT 'inn_walking',count(*) FROM actors WHERE inn AND moving
 UNION ALL SELECT 'walking',count(*) FROM actors WHERE moving
 UNION ALL SELECT 'inn_recent',count(*) FROM actors WHERE inn AND NOT moving AND recent
 UNION ALL SELECT 'inn_with_site',count(*) FROM actors WHERE inn AND NOT moving AND has_site
 UNION ALL SELECT 'inn_offline_site',count(*) FROM actors a JOIN world_node z ON z.id=a.starter_site_id
 WHERE a.inn AND NOT a.moving AND NOT a.recent AND a.eligible
 AND z.owner_user_id=a.user_id AND z.root_id=:w AND z.node_type='PLOT' AND z.status='active'
 AND NOT EXISTS (SELECT FROM world_node_closure c JOIN world_node p ON p.id=c.ancestor_id
 WHERE c.descendant_id=z.id AND (p.status<>'active' OR p.condition<1 OR (p.visibility='private' AND p.owner_user_id IS DISTINCT FROM a.user_id)))
 UNION ALL SELECT 'inn_nonrest_offline',count(*) FROM actors WHERE inn AND NOT moving AND NOT recent AND phase IN ('idle','lunch','waiting_food','waiting_materials','missing_tool','blocked','crop_growing','food_recovery')
 UNION ALL SELECT 'inn_fresh',count(*) FROM actors WHERE inn AND NOT moving AND tick_at>:t-120
 UNION ALL SELECT 'inn_target',count(*) FROM actors WHERE target_inn
 UNION ALL SELECT 'inn_arrived_1h',count(*) FROM actors WHERE inn AND walk_arrives_at BETWEEN :t-3600 AND :t
 UNION ALL SELECT 'inn_stationary_6h',count(*) FROM actors WHERE inn AND walk_arrives_at<:t-21600
 UNION ALL SELECT 'inn_work',count(*) FROM actors WHERE inn AND NOT moving AND step_id IS NOT NULL
 UNION ALL SELECT 'offline_phase_'||phase,count(*) FROM waiting WHERE phase ~ '^[a-z_]{2,35}$' GROUP BY phase
 UNION ALL SELECT 'offline_help_'||help,count(*) FROM waiting WHERE help IS NOT NULL GROUP BY help
 UNION ALL SELECT 'bot_kitchen',count(*) FROM camp WHERE code='cookfire'
 UNION ALL SELECT 'bot_beds',count(*) FROM camp c JOIN world_bed b ON b.node_id=c.node AND b.unlocked=1
 UNION ALL SELECT 'bot_growing',count(*) FROM camp c JOIN world_bed_active_cycle b ON b.bed_id=c.node
 UNION ALL SELECT 'bot_bag_'||replace(code,'-','_'),1 FROM supplies WHERE bag
 UNION ALL SELECT 'bot_store_'||replace(code,'-','_'),1 FROM supplies WHERE store
 UNION ALL SELECT 'bot_has_shovel',count(*) FROM supplies WHERE good AND bag AND code='world-shovel'
 UNION ALL SELECT 'accepted_at_'||w.phase,count(*) FROM waiting w JOIN world_source_work r ON r.user_id=w.user_id AND r.active_key IS NOT NULL WHERE w.phase ~ '^[a-z_]{2,20}$' GROUP BY w.phase
 UNION ALL SELECT 'accepted_own',count(*) FROM waiting w JOIN world_source_work r ON r.user_id=w.user_id AND r.active_key IS NOT NULL JOIN world_node n ON n.id=r.node_id WHERE n.owner_user_id=w.user_id
 UNION ALL SELECT 'accepted_inactive',count(*) FROM waiting w JOIN world_source_work r ON r.user_id=w.user_id AND r.active_key IS NOT NULL JOIN world_node n ON n.id=r.node_id WHERE n.status<>'active'
 UNION ALL SELECT 'local_seed_or_crop_offer_exists',exists(SELECT 1 FROM seed_offers)::int
 UNION ALL SELECT 'offline_fixed_job',count(*) FROM waiting w JOIN world_automation a ON a.user_id=w.user_id AND a.world_id=:w WHERE a.job_node IS NOT NULL
 UNION ALL SELECT 'waiting_bot_'||phase,count(*) FROM waiting WHERE bot AND phase ~ '^[a-z_]{2,35}$' GROUP BY phase
 UNION ALL SELECT 'offline_source_'||lower(coalesce(r.blocked_code,'accepted')),count(*) FROM waiting w JOIN world_source_work r ON r.user_id=w.user_id AND r.active_key IS NOT NULL
   WHERE coalesce(r.blocked_code,'ACCEPTED') ~ '^[A-Z_]{2,52}$' GROUP BY r.blocked_code
 UNION ALL SELECT 'offline_completions_24h',count(*) FROM waiting w JOIN history h ON h.user_id=w.user_id WHERE h.kind='source_completed'
 UNION ALL SELECT 'offline_held_slots',count(*) FROM waiting w JOIN world_mining_worker r ON r.user_id=w.user_id
 UNION ALL SELECT 'offline_held_build',count(*) FROM waiting w JOIN world_builder r ON r.user_id=w.user_id
 UNION ALL SELECT 'offline_step',count(*) FROM waiting WHERE step_id IS NOT NULL
 UNION ALL SELECT 'offline_tick_4m',count(*) FROM waiting WHERE tick_at>:t-240
 UNION ALL SELECT 'autonomous_starts_1h',count(*) FROM history WHERE kind IN ('source','build','repair') AND created_at>:t-3600
 UNION ALL SELECT 'autonomous_results_1h',count(*) FROM history WHERE kind IN ('source_completed','build_completed','harvest','cook','eating') AND created_at>:t-3600
 UNION ALL SELECT 'eligible_offline',count(*) FROM actors WHERE eligible AND NOT recent
 UNION ALL SELECT 'offline_overdue_2m',count(*) FROM actors WHERE eligible AND NOT recent AND coalesce(due_at,0)<:t-120
 UNION ALL SELECT 'offline_overdue_10m',count(*) FROM actors WHERE eligible AND NOT recent AND coalesce(due_at,0)<:t-600
 UNION ALL SELECT 'offline_tick_2m',count(*) FROM actors WHERE eligible AND NOT recent AND tick_at>:t-120
 UNION ALL SELECT 'matching_dead',count(*) FROM actors WHERE status='dead'
 UNION ALL SELECT 'matching_done_overdue',count(*) FROM actors WHERE status='done' AND due_at<=:t AND NOT recent
 UNION ALL SELECT 'matching_max_attempts',coalesce(max(attempts),0) FROM actors
 UNION ALL SELECT 'error_'||lower(last_error_code),count(*) FROM actors WHERE last_error_code ~ '^[A-Z_]{2,60}$' GROUP BY last_error_code
 UNION ALL SELECT 'phase_'||phase,count(*) FROM actors WHERE phase ~ '^[a-z_]{2,42}$' GROUP BY phase
 UNION ALL SELECT 'inn_'||phase,count(*) FROM actors WHERE inn AND NOT moving AND phase ~ '^[a-z_]{2,42}$' GROUP BY phase
 UNION ALL SELECT 'diary_'||kind,count(*) FROM history WHERE kind ~ '^[a-z_]{2,42}$' GROUP BY kind
 UNION ALL SELECT 'help_'||replace(reason,'+','_'),count(*) FROM history WHERE kind='needs_help' AND reason ~ '^[a-z_+]{2,62}$' GROUP BY reason
 UNION ALL SELECT 'moved_1h',count(distinct user_id) FROM history WHERE kind IN ('travel','supply_travel','food_travel') AND created_at>:t-3600
 UNION ALL SELECT 'inn_checkins_24h',count(*) FROM history WHERE kind='inn_stay' AND inn
 UNION ALL SELECT 'inn_day_wait_24h',count(*) FROM history WHERE inn AND kind IN ('idle','lunch','blocked','waiting_food','waiting_materials','missing_tool','crop_growing')
 UNION ALL SELECT 'inn_left_10m',count(*) FROM acts WHERE event_type='world.character.departed' AND occurred_at>:t-600
 UNION ALL SELECT 'own_site_arrived_10m',count(*) FROM actors WHERE own_site AND walk_arrives_at BETWEEN :t-600 AND :t
 UNION ALL SELECT 'own_site_en_route',count(*) FROM actors WHERE own_site AND moving
 UNION ALL SELECT 'own_site_blocked',count(*) FROM actors WHERE own_site AND NOT moving AND phase IN ('blocked','missing_tool')
 UNION ALL SELECT 'inn_booking_10m',count(*) FROM history WHERE inn AND kind='inn_stay' AND created_at>:t-600
 UNION ALL SELECT 'inn_left_24h',count(*) FROM acts WHERE event_type='world.character.departed'
 UNION ALL SELECT 'inn_came_24h',count(*) FROM acts WHERE event_type='world.character.arrived'
 UNION ALL SELECT 'jobs_done_10m',count(*) FROM game_job WHERE type='world.automation.tick' AND status='done' AND finished_at>:t-600
 UNION ALL SELECT 'jobs_dead_24h',count(*) FROM game_job WHERE type='world.automation.tick' AND status='dead' AND created_at>:t-86400
 UNION ALL SELECT 'jobs_last_hour_minutes',count(distinct finished_at/60) FROM game_job WHERE type='world.automation.tick' AND status='done' AND finished_at>:t-3600
 UNION ALL SELECT 'measured_epoch',:t
 UNION ALL SELECT 'last_success_epoch',coalesce(max(finished_at),0) FROM game_job WHERE type='world.automation.tick' AND status='done'
 UNION ALL SELECT 'waiting_vacancies',count(*) FROM game_job WHERE type='world.work.vacancy' AND status IN ('pending','running') AND available_at<:t-120
 UNION ALL SELECT 'released_vacancies',count(*) FROM game_job WHERE type='world.work.vacancy' AND status='done' AND finished_at>:t-600
 UNION ALL SELECT 'dead_vacancies',count(*) FROM game_job WHERE type='world.work.vacancy' AND status='dead'
 UNION ALL SELECT 'travel_10m',count(*) FROM history WHERE kind IN ('travel','supply_travel','food_travel') AND created_at>:t-600
 UNION ALL SELECT 'results_10m',count(*) FROM history WHERE kind IN ('source_completed','build_completed','repair_paid','tool_repaired','harvest','dig','sow','water','cook','gather','eating') AND created_at>:t-600
 UNION ALL SELECT 'work_started_10m',count(*) FROM history WHERE kind IN ('source','build','repair') AND created_at>:t-600
 UNION ALL SELECT 'active_seconds',coalesce(sum(worked_seconds),0) FROM world_source_work WHERE active_key IS NOT NULL
 UNION ALL SELECT 'completed_batches',count(*) FROM world_source_work WHERE status='completed'
 UNION ALL SELECT 'arrival_followed_by_work_10m',count(*) FROM history h WHERE kind IN ('source','build','repair','tool_repaired','cook','dig','harvest') AND h.created_at>:t-600 AND EXISTS (SELECT 1 FROM history z WHERE z.user_id=h.user_id AND z.kind IN ('travel','food_travel') AND z.created_at BETWEEN h.created_at-240 AND h.created_at-1)
 UNION ALL SELECT 'cook_then_blocked_24h',count(*) FROM history h WHERE kind='blocked' AND (SELECT z.kind FROM history z WHERE z.user_id=h.user_id AND z.created_at<h.created_at AND z.kind NOT IN ('dose','needs_help','resumed') ORDER BY z.created_at DESC LIMIT 1)='cook'
 UNION ALL SELECT 'estate_enabled_'||t.code::text,count(*) FROM world_template t JOIN world_economy_current r ON r.id=1
   JOIN world_economy_profile p ON p.id=r.profile_id
   WHERE t.code IN ('house','estate') AND t.enabled=1 AND t.player_buildable=1
    AND p.config_json::jsonb->'objects'->t.code IS NOT NULL GROUP BY t.code
 UNION ALL SELECT 'estate_active_sites', count(*) FROM world_membership m JOIN world_node s ON m.starter_site_id=s.id
    JOIN world_template t ON t.id=s.template_id AND t.code='starter-site'
    WHERE m.world_id=:w AND s.root_id=m.world_id AND s.status='active' AND m.user_id=s.owner_user_id
 UNION ALL SELECT 'estate_owned_houses',count(*) FROM world_membership m
    JOIN world_node h ON h.parent_id=m.starter_site_id AND h.owner_user_id=m.user_id
    JOIN world_template t ON t.id=h.template_id AND t.code='house'
    WHERE m.world_id=:w AND h.status='active'
 UNION ALL SELECT 'estate_prior_house_charges',count(DISTINCT h.id) FROM world_membership m
    JOIN world_node h ON h.parent_id=m.starter_site_id AND h.owner_user_id=m.user_id
    JOIN world_template t ON t.id=h.template_id AND t.code='house'
    JOIN world_build b ON b.node_id=h.id AND b.parent_id=h.parent_id AND b.job_kind='construction' AND b.status='completed' AND b.owner_user_id=m.user_id
    JOIN game_operation o ON h.code='build-'||o.id AND o.type='world.build.create' AND o.user_id=m.user_id
    JOIN economy_transfer f ON f.operation_id=o.id AND f.kind='mandatory_fee' AND f.amount>0
    WHERE m.world_id=:w AND h.status='active'
 UNION ALL SELECT 'estate_incompatible_sites',count(DISTINCT s.id) FROM world_membership m JOIN world_node s ON s.id=m.starter_site_id
    JOIN world_template st ON st.id=s.template_id AND st.code='starter-site'
    JOIN world_node h ON h.parent_id=m.starter_site_id AND h.status<>'archived'
    JOIN world_template t ON t.code='estate'
    WHERE m.world_id=:w AND s.status='active' AND NOT EXISTS
     (SELECT 1 FROM world_template_parent p WHERE p.template_id=h.template_id AND p.parent_template_id=t.id)
 UNION ALL SELECT 'readonly', (current_setting('transaction_read_only')='on')::int
 UNION ALL SELECT 'pg16', (current_setting('server_version_num')::int/10000=16)::int
 UNION ALL SELECT 'game_hour',extract(hour from to_timestamp(game))::int FROM clock
 UNION ALL SELECT 'game_minute',extract(minute from to_timestamp(game))::int FROM clock
 UNION ALL SELECT 'rate',speed FROM clock
 UNION ALL SELECT 'shift_start',(rules->>'shift_start_hour')::int FROM clock
 UNION ALL SELECT 'shift_end',(rules->>'shift_end_hour')::int FROM clock
 UNION ALL SELECT 'lunch_minutes',(rules->>'lunch_minutes')::int FROM clock
 UNION ALL SELECT 'absence_seconds',(rules->>'absence_seconds')::int FROM clock
 UNION ALL SELECT 'calendar_period_s',period FROM nights
 UNION ALL SELECT 'calendar_night_s',duration FROM nights
 UNION ALL SELECT 'calendar_until_next_s',case when first>:t then first-:t else period-(:t-first)%period end FROM nights
 UNION ALL SELECT 'scheduled_shift',count(*) FROM clock WHERE extract(hour from to_timestamp(game))::int >= (rules->>'shift_start_hour')::int AND extract(hour from to_timestamp(game))::int < (rules->>'shift_end_hour')::int
 UNION ALL SELECT 'night',count(*) FROM nights WHERE :t>=first AND (:t-first)%period <duration
 UNION ALL SELECT 'night_left_s',coalesce(max(duration-(:t-first)%period),0) FROM nights WHERE :t>=first AND (:t-first)%period<duration
)
SELECT json_object_agg(k, v ORDER BY k) FROM metrics;
ROLLBACK;
