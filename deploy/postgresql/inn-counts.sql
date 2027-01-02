-- The bot's second planting seen on ordinary test, 02 Jan 2027 06:46:08 UTC.
-- Only aggregates for this garden. No identifiers or names leave the server.
BEGIN ISOLATION LEVEL REPEATABLE READ READ ONLY;
SET LOCAL statement_timeout = '8s';
SET LOCAL lock_timeout = '1s';
WITH bot AS (
 SELECT p.world_id,p.site_node_id site,p.bot_user_id owner,n.id garden,a.id budget
 FROM world_registry w JOIN world_npc_policy p ON p.world_id=w.active_world_id AND p.enabled=1
 JOIN world_node n ON n.parent_id=p.site_node_id AND n.owner_user_id=p.bot_user_id AND n.code='npc-bot-garden'
 JOIN economy_subject s ON s.node_id=n.id JOIN economy_account a ON a.subject_id=s.id AND a.role='budget' AND a.currency='Cr'
 WHERE w.id=1
), cycle AS (
 SELECT c.id,c.planted_at,c.ready_at,c.water_missed,c.closed_at,c.status,r.yield_quantity
 FROM bot b JOIN world_bed bed ON bed.garden_node_id=b.garden
 JOIN world_crop_cycle c ON c.bed_id=bed.node_id AND c.owner_user_id=b.owner
 JOIN world_crop_revision r ON r.id=c.crop_revision_id
 WHERE c.planted_at BETWEEN 1798872308 AND 1798872428
), actions AS (
 SELECT a.* FROM cycle c JOIN world_crop_action a ON a.cycle_id=c.id
), water AS (
 SELECT a.operation_id FROM actions a WHERE a.kind='water'
), harvest AS (
 SELECT h.operation_id,h.quantity,h.storage_id,h.created_at,h.item_id
 FROM actions a JOIN world_harvest_result h ON h.cycle_id=a.cycle_id AND h.operation_id=a.operation_id
 JOIN craft_item i ON i.id=h.item_id AND i.code='world-carrot' WHERE a.kind='harvest'
), after_crop AS (
 SELECT m.reason,m.quantity,m.created_at,i.code,s.kind,d.node_id
 FROM bot b JOIN inventory_movement m ON m.created_at>=(SELECT min(created_at) FROM harvest)
 JOIN craft_item i ON i.id=m.item_id AND i.code IN ('world-carrot','world-carrot-seed')
 JOIN craft_storage s ON s.id=m.source_storage_id AND s.owner_user_id=b.owner
 LEFT JOIN craft_storage d ON d.id=m.destination_storage_id AND d.owner_user_id=b.owner
), sales AS (
 SELECT r.operation_id,r.amount_cr,r.eligible_cr,t.id receipt,r.created_at
 FROM bot b JOIN world_npc_revenue r ON r.site_id=b.site AND r.buyer_id<>b.owner AND r.channel='warehouse'
 JOIN world_node n ON n.id=r.node_id AND n.owner_user_id=b.owner AND n.code='npc-bot-warehouse' AND n.parent_id=b.site
 JOIN economy_transfer t ON t.operation_id=r.operation_id AND t.kind='world_npc_sale' AND t.source_user_id=r.buyer_id
     AND t.destination_user_id=b.owner AND t.amount=r.amount_cr AND t.amount>0
 WHERE r.created_at>=(SELECT min(created_at) FROM harvest)
 AND (SELECT count(*) FROM economy_transfer d WHERE d.operation_id=t.operation_id AND d.kind=t.kind)=1
 AND EXISTS (
 SELECT 1 FROM inventory_movement m JOIN craft_item i ON i.id=m.item_id
 LEFT JOIN craft_storage s ON s.id=m.source_storage_id LEFT JOIN craft_storage d ON d.id=m.destination_storage_id
 WHERE m.operation_id=r.operation_id AND m.reason IN ('harvest.sold','harvest.buy.output')
 HAVING min(i.code)=max(i.code) AND min(i.code)='world-carrot-seed'
   AND sum(m.quantity) FILTER (WHERE m.reason='harvest.sold' AND s.node_id=n.id AND s.owner_user_id=b.owner)>0
   AND sum(m.quantity) FILTER (WHERE m.reason='harvest.sold' AND s.node_id=n.id AND s.owner_user_id=b.owner)
     =sum(m.quantity) FILTER (WHERE m.reason='harvest.buy.output' AND d.owner_user_id=r.buyer_id))
), matches AS (
 SELECT s.*,f.operation_id transfer_op,f.created_at invested_at
 FROM sales s CROSS JOIN bot b
 JOIN LATERAL (SELECT * FROM world_npc_funding_run j WHERE j.site_id=b.site AND j.created_at>=s.created_at
       ORDER BY j.created_at,j.id LIMIT 1) f ON true
 WHERE s.eligible_cr>0 AND (f.allocations_json::jsonb->>b.garden::text)::numeric=s.eligible_cr
 -- Require exactly one sale in this complete refill window.
 AND (SELECT count(*) FROM world_npc_revenue v WHERE v.site_id=b.site AND v.created_at<=f.created_at AND v.created_at>
     coalesce((SELECT max(k.created_at) FROM world_npc_funding_run k WHERE k.site_id=b.site AND k.created_at<f.created_at),0))=1
), funded AS (
 SELECT l.id lot,s.receipt,s.invested_at,t.amount,t.id credit_id
 FROM matches s CROSS JOIN bot b
 JOIN economy_transfer t ON t.destination_account_id=b.budget AND t.kind='personal_investment' AND t.source_user_id=b.owner
 JOIN economy_funding_lot l ON l.transfer_id=t.id AND l.budget_account_id=b.budget AND l.investor_user_id=b.owner AND l.original_amount=t.amount
 WHERE t.operation_id=s.transfer_op AND t.amount=s.eligible_cr AND t.id>s.receipt
), paid AS (
 SELECT t.id,t.amount,min(f.receipt) first_sale
 FROM bot b JOIN economy_transfer t ON t.source_account_id=b.budget AND t.kind='resource_wage'
 JOIN economy_spending_allocation a ON a.transfer_id=t.id JOIN funded f ON f.lot=a.funding_lot_id
 JOIN world_crop_action ac ON ac.operation_id=t.operation_id AND ac.kind='harvest'
 JOIN world_crop_cycle c ON c.id=ac.cycle_id AND c.status='harvested' AND c.owner_user_id=t.destination_user_id
 JOIN world_bed bed ON bed.node_id=c.bed_id AND bed.garden_node_id=b.garden
 WHERE c.owner_user_id<>b.owner AND c.planted_at>=f.invested_at AND t.id>f.credit_id
 AND (SELECT count(*) FROM economy_transfer q WHERE q.operation_id=t.operation_id AND q.kind=t.kind)=1
 AND EXISTS (SELECT FROM world_harvest_result h WHERE h.cycle_id=c.id AND h.operation_id=t.operation_id AND h.quantity>0
   AND h.quantity=(SELECT sum(m.quantity) FROM inventory_movement m WHERE m.operation_id=h.operation_id
       AND m.item_id=h.item_id AND m.destination_storage_id=h.storage_id AND m.reason='cultivation.harvest.output'))
 GROUP BY t.id HAVING sum(a.amount)=t.amount AND (SELECT sum(x.amount) FROM economy_spending_allocation x WHERE x.transfer_id=t.id)=t.amount
), anchor AS (
 SELECT b.*,h.created_at cutoff,c.id city FROM bot b
 JOIN world_npc_policy p ON p.world_id=b.world_id AND p.site_node_id=b.site AND p.enabled=1
 JOIN economy_subject s ON s.node_id=p.city_node_id
 JOIN economy_account c ON c.subject_id=s.id AND c.role='budget' AND c.currency='Cr'
 CROSS JOIN harvest h
 WHERE (SELECT count(*) FROM harvest)=1 AND (SELECT count(*) FROM bot)=1
), revenue AS (
 SELECT r.channel, r.amount_cr,r.eligible_cr,
   (SELECT min(f.id) FROM world_npc_funding_run f WHERE f.site_id=b.site AND f.created_at>=r.created_at) next_run
 FROM anchor b JOIN world_npc_revenue r ON r.site_id=b.site AND r.amount_cr>0 AND r.created_at>=b.cutoff
), jobs AS (
 SELECT w.operation_id,t.id receipt,n.code,t.amount,t.created_at paid_at,t.source_after,t.source_account_id account,b.city,b.cutoff,
   (SELECT sum(m.quantity) FROM inventory_movement m JOIN craft_item i ON i.id=m.item_id AND i.code='classic-water'
     WHERE m.operation_id=w.operation_id AND m.destination_storage_id=w.target_storage_id
       AND m.reason='source:gather-water.output') water
 FROM anchor b
 JOIN world_node n ON n.root_id=b.world_id AND n.owner_user_id=b.owner AND n.parent_id=b.site
   AND n.code IN ('npc-bot-water','npc-bot-meadow')
 JOIN economy_subject s ON s.node_id=n.id JOIN economy_account a ON a.subject_id=s.id AND a.role='budget' AND a.currency='Cr'
 JOIN world_source_work w ON w.node_id=n.id AND w.created_at>=b.cutoff AND w.status='completed' AND w.completed_at>=w.created_at
 JOIN economy_transfer t ON t.operation_id=w.operation_id AND t.kind='resource_wage' AND t.amount>0
   AND t.destination_user_id=w.user_id AND t.source_account_id=a.id AND t.created_at>=w.created_at
   AND t.amount=(w.definition_json::jsonb#>>'{employment,reward_cr}')::numeric
 WHERE coalesce(w.definition_json::jsonb->>'tools','[]') IN ('{}','[]','')
   AND EXISTS (SELECT FROM world_automation_log l WHERE l.world_id=b.world_id AND l.user_id=w.user_id
       AND l.created_at BETWEEN w.created_at-2 AND w.completed_at+3 AND l.kind IN ('source','source_completed'))
   AND (SELECT count(*) FROM economy_transfer d WHERE d.operation_id=w.operation_id AND d.kind='resource_wage')=1
   AND EXISTS (SELECT FROM jsonb_each_text(w.definition_json::jsonb->'output'))
   AND NOT EXISTS (SELECT FROM jsonb_each_text(w.definition_json::jsonb->'output') x
        WHERE x.value::integer IS DISTINCT FROM (SELECT sum(m.quantity) FROM inventory_movement m
          JOIN craft_item i ON i.id=m.item_id AND i.code=x.key WHERE m.operation_id=w.operation_id
          AND m.reason='source:'||w.action_code||'.output' AND m.destination_storage_id=w.target_storage_id))
), city_paid AS (
 -- Require a complete zero -> city credit -> zero chain. Partial or co-funded jobs are NOT attributed.
 SELECT j.receipt,t.created_at credited_at FROM jobs j
 JOIN economy_transfer t ON t.destination_account_id=j.account AND t.source_account_id=j.city
    AND t.created_at>=j.cutoff AND t.id<j.receipt AND t.kind='npc_entry_funding'
    AND t.amount=j.amount AND t.destination_after=j.amount
 WHERE j.source_after=0 AND NOT EXISTS (SELECT FROM economy_transfer x
   WHERE x.id>t.id AND x.id<j.receipt AND (x.source_account_id=j.account OR x.destination_account_id=j.account))
 AND NOT EXISTS (SELECT FROM economy_spending_allocation x WHERE x.transfer_id=j.receipt AND x.amount>0)
), hired_cycles AS (
 SELECT c.id,c.planted_at,c.ready_at,c.closed_at,c.status,c.water_missed,r.yield_quantity,
   c.terms_json::jsonb terms,k.code='starter-carrot' AS intro,c.owner_user_id gardener,b.budget,b.owner,
   (SELECT count(*) FROM world_crop_action a WHERE a.cycle_id=c.id AND a.kind='water') watered,
   (SELECT count(*) FROM world_crop_action a WHERE a.cycle_id=c.id AND a.kind='harvest') reaped
 FROM anchor b JOIN world_bed bed ON bed.garden_node_id=b.garden
 JOIN world_crop_cycle c ON c.bed_id=bed.node_id AND c.owner_user_id<>b.owner AND c.planted_at>=b.cutoff
 JOIN world_crop_revision r ON r.id=c.crop_revision_id JOIN world_crop k ON k.id=r.crop_id
), settlement AS (
 SELECT h.*,r.quantity,t.amount,t.source_after,sc.original_amount,sc.remaining_amount,sc.closed_at released_at,
   (h.terms->>'harvest_unit_price_cr')::numeric unit_price,
   (h.terms->>'harvest_reward_cr')::numeric accepted,
   (SELECT sum(m.quantity) FROM inventory_movement m
     WHERE m.operation_id=r.operation_id AND m.item_id=r.item_id AND m.source_storage_id IS NULL
       AND m.destination_storage_id=r.storage_id AND m.reason='cultivation.harvest.output') received
 FROM hired_cycles h JOIN world_harvest_result r ON r.cycle_id=h.id
 JOIN craft_storage s ON s.id=r.storage_id AND s.owner_user_id=h.owner
 JOIN craft_item i ON i.id=r.item_id AND i.code='world-carrot'
 JOIN world_crop_action a ON a.cycle_id=h.id AND a.kind='harvest' AND a.operation_id=r.operation_id AND a.quantity=r.quantity
 JOIN economy_transfer t ON t.operation_id=r.operation_id AND t.source_account_id=h.budget
   AND t.kind='resource_wage' AND t.destination_user_id=h.gardener
 JOIN economy_spending_commitment sc ON sc.id=(h.terms->>'harvest_commitment_id')::int AND sc.account_id=h.budget
 WHERE h.status='harvested' AND r.quantity>0 AND t.amount>0 AND h.reaped=1
   AND (SELECT count(*) FROM economy_transfer tx WHERE tx.operation_id=t.operation_id AND tx.kind=t.kind)=1
)
SELECT jsonb_build_object(
 'post_targets',(SELECT count(*) FROM anchor),
 'post_market',(SELECT count(*) FROM revenue WHERE channel='market'),
 'post_warehouse',(SELECT count(*) FROM revenue WHERE channel='warehouse'),
 'post_source',(SELECT count(*) FROM revenue WHERE channel='source'),
 'post_sales',(SELECT count(*) FROM revenue),
 'post_mixed_runs',(SELECT count(*) FROM (SELECT next_run FROM revenue WHERE next_run IS NOT NULL GROUP BY 1 HAVING count(*)>1) r),
 'post_gross',(SELECT coalesce(sum(amount_cr*10000),0)::bigint FROM revenue),
 'post_eligible',(SELECT coalesce(sum(eligible_cr*10000),0)::bigint FROM revenue),
 'post_water_jobs',(SELECT count(*) FROM jobs WHERE code='npc-bot-water'),
 'post_meadow_jobs',(SELECT count(*) FROM jobs WHERE code='npc-bot-meadow'),
 'post_first_pay',(SELECT min(paid_at) FROM jobs),
 'post_last_pay',(SELECT max(paid_at) FROM jobs),
 'post_wages',(SELECT coalesce(sum(amount*10000),0)::bigint FROM jobs),
 'post_water_gained',(SELECT coalesce(sum(water),0)::bigint FROM jobs),
 'post_city_credited_at',(SELECT min(credited_at) FROM city_paid),
 'post_confirmed_city',(SELECT count(*) FROM city_paid),
 'post_garden_in',(SELECT coalesce(sum(t.amount*10000),0)::bigint FROM anchor b JOIN economy_transfer t
       ON t.destination_account_id=b.budget AND t.created_at>=b.cutoff),
 'post_hired_garden_pay',(SELECT coalesce(sum(t.amount*10000),0)::bigint FROM anchor b JOIN economy_transfer t
       ON t.source_account_id=b.budget AND t.kind='resource_wage' AND t.created_at>=b.cutoff),
 'post_irrigation',(SELECT coalesce(sum(m.quantity),0)::bigint FROM anchor b JOIN world_bed d ON d.garden_node_id=b.garden
   JOIN world_crop_cycle c ON c.bed_id=d.node_id JOIN world_crop_action ca ON ca.cycle_id=c.id AND ca.kind='water'
   JOIN inventory_movement m ON m.operation_id=ca.operation_id AND m.reason='cultivation.water.consume' AND m.created_at>b.cutoff
   JOIN craft_item i ON i.id=m.item_id AND i.code='classic-water'),
 'post_seed_stocked_at',(SELECT min(m.created_at) FROM after_crop m JOIN world_node n ON n.id=m.node_id
   AND n.code='npc-bot-warehouse' WHERE m.reason='transfer' AND m.kind='backpack' AND m.code='world-carrot-seed'),
 'post_sown_at',(SELECT min(created_at) FROM after_crop WHERE reason='cultivation.sow.consume' AND code='world-carrot-seed'),
 'pg16',(current_setting('server_version_num')::int/10000=16)::int,
 'readonly',(current_setting('transaction_read_only')='on')::int,
 'measured_epoch',floor(extract(epoch FROM now()))::bigint,
 'gardens',(SELECT count(*) FROM bot),
 'cycles',(SELECT count(*) FROM cycle),
 'sown',(SELECT min(planted_at) FROM cycle),
 'ready',(SELECT min(ready_at) FROM cycle),
 'water_count',(SELECT count(*) FROM water),
 'water_first',(SELECT min(created_at) FROM actions WHERE kind='water'),
 'water_last',(SELECT max(created_at) FROM actions WHERE kind='water'),
 'water_units',(SELECT sum(m.quantity) FROM water w JOIN inventory_movement m USING(operation_id) JOIN craft_item i ON i.id=m.item_id
     WHERE i.code='classic-water' AND m.reason='cultivation.water.consume'),
 'water_charges',(SELECT count(*) FROM water w JOIN economy_transfer t USING(operation_id) JOIN bot b ON t.source_account_id=b.budget AND t.kind='mandatory_fee'),
 'water_paid',(SELECT sum(t.amount*10000)::bigint FROM water w JOIN economy_transfer t USING(operation_id) JOIN bot b ON t.source_account_id=b.budget AND t.kind='mandatory_fee'),
 'harvest_count',(SELECT count(*) FROM harvest),
 'harvest_action',(SELECT sum(quantity) FROM actions WHERE kind='harvest'),
 'harvest_at',(SELECT max(created_at) FROM harvest),
 'harvest_potential',(SELECT sum(yield_quantity) FROM cycle),
 'harvest_result',(SELECT sum(quantity) FROM harvest),
 'harvest_receipt',(SELECT sum(m.quantity) FROM harvest h JOIN inventory_movement m USING(operation_id)
    WHERE m.reason='cultivation.harvest.output' AND m.source_storage_id IS NULL AND m.item_id=h.item_id AND m.destination_storage_id=h.storage_id),
 'root_withdrawn',(SELECT sum(quantity) FROM after_crop WHERE reason='harvest.withdrawn' AND code='world-carrot'),
 'root_crafted',(SELECT sum(quantity) FROM after_crop WHERE reason='craft.consume' AND code='world-carrot'),
 'seed_to_store',(SELECT sum(m.quantity) FROM after_crop m JOIN world_node n ON n.id=m.node_id AND n.code='npc-bot-warehouse'
    WHERE m.reason='transfer' AND m.kind='backpack' AND m.code='world-carrot-seed'),
 'seed_to_bed',(SELECT sum(quantity) FROM after_crop WHERE reason='cultivation.sow.consume' AND code='world-carrot-seed'),
 'sale_receipts',(SELECT count(*) FROM sales),
 'sale_units',(SELECT sum(amount_cr*10000)::bigint FROM sales),
 'eligible_units',(SELECT sum(eligible_cr*10000)::bigint FROM sales),
 'source_credits',(SELECT count(*) FROM funded),
 'payroll',(SELECT count(*) FROM paid w CROSS JOIN bot b WHERE NOT EXISTS (
   SELECT FROM economy_transfer t WHERE t.destination_account_id=b.budget AND t.id BETWEEN w.first_sale AND w.id
   AND NOT EXISTS (SELECT FROM funded f WHERE f.credit_id=t.id)))
) || jsonb_build_object(
 'hire_cycles',(SELECT count(*) FROM hired_cycles),
 'hire_intro',(SELECT count(*) FROM hired_cycles WHERE intro),
 'hire_closed',(SELECT count(*) FROM hired_cycles WHERE status='harvested'),
 'hire_watered',(SELECT sum(watered) FROM hired_cycles),
 'hire_missed',(SELECT count(*) FROM hired_cycles WHERE water_missed),
 'hire_potential',(SELECT sum(yield_quantity) FROM hired_cycles),
 'hire_seconds',(SELECT min(ready_at-planted_at) FROM hired_cycles),
 'hire_before_ready',(SELECT count(*) FROM hired_cycles WHERE status='harvested' AND closed_at<ready_at),
 'hire_wage_count',(SELECT count(*) FROM settlement),
 'hire_yield',(SELECT sum(quantity) FROM settlement),
 'hire_received',(SELECT sum(received) FROM settlement),
 'hire_checked',(SELECT count(*) FROM settlement WHERE received=quantity AND closed_at>=ready_at AND original_amount=accepted
   AND amount=least(accepted,floor(unit_price*quantity*5000)/10000) AND unit_price>0
   AND terms->>'agreed_harvest_cr' IS NULL AND released_at IS NOT NULL AND remaining_amount=0),
 'hire_unit',(SELECT min(unit_price*10000)::bigint FROM settlement),
 'hire_paid',(SELECT sum(amount*10000)::bigint FROM settlement),
 'hire_hold',(SELECT sum(original_amount*10000)::bigint FROM settlement),
 'hire_open',(SELECT sum(remaining_amount*10000)::bigint FROM settlement),
 'hire_returned',(SELECT sum((original_amount-amount)*10000)::bigint FROM settlement WHERE released_at IS NOT NULL AND remaining_amount=0),
 'hire_after',(SELECT min(source_after*10000)::bigint FROM settlement),
 'hire_finished',(SELECT max(closed_at) FROM settlement)
);
ROLLBACK;
