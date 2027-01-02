BEGIN ISOLATION LEVEL REPEATABLE READ READ ONLY;
SET LOCAL statement_timeout='8s';
SET LOCAL lock_timeout='1s';
-- Только прямые продажи из мини-складов воды и луга. Окно продаж за 24 часа.
-- Отсутствие строгого совпадения не доказывает отсутствие торговли через другие каналы.
WITH sales AS (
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
    WHERE g.id=1 AND r.created_at>=floor(extract(epoch FROM transaction_timestamp()))::bigint-86400 AND r.eligible_cr>0 AND r.buyer_id<>p.bot_user_id
      AND n.code IN ('npc-bot-water','npc-bot-meadow')
), receipts AS (
    SELECT s.*, f.id AS run, f.operation_id, f.created_at AS invested_at,
           (f.allocations_json::jsonb->>s.node::text)::numeric AS invested
    FROM sales s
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
SELECT (SELECT count(*) FROM sales) AS direct_sales, (SELECT count(*) FROM funded) AS matched_lots,
       count(*) AS fully_funded, coalesce(sum(w.amount),0) AS paid
FROM wages w
WHERE NOT EXISTS (
    SELECT FROM economy_transfer x WHERE x.destination_account_id=w.account AND x.id BETWEEN w.first_sale AND w.id
      AND NOT EXISTS (SELECT FROM economy_funding_lot l JOIN funded f ON f.lot=l.id WHERE l.transfer_id=x.id)
);
ROLLBACK;
