BEGIN ISOLATION LEVEL REPEATABLE READ READ ONLY;
SET LOCAL statement_timeout='7s';
SET LOCAL lock_timeout='1s';
WITH placed AS (
 SELECT n.id,n.owner_user_id, CASE WHEN n.owner_user_id IS NULL THEN 'shared' WHEN u.username='bot' THEN 'bot' ELSE 'player' END actor,
  n.depth, n.node_type, n.visibility, coalesce(c.state,'missing') anchor,
  coalesce(p.visibility='public',false) visible_parent, n.position_x IS NOT NULL AND n.position_y IS NOT NULL has_pos
 FROM world_node n JOIN world_registry r ON r.active_world_id=n.root_id AND r.id=1
 JOIN world_node p ON p.id=n.parent_id LEFT JOIN "user" u ON u.id=n.owner_user_id
 LEFT JOIN world_map_cell c ON c.parent_id=p.id AND c.x=n.position_x AND c.y=n.position_y
 WHERE n.status<>'archived' AND p.status<>'archived'
), summary AS (
 SELECT actor,depth,node_type,visibility,anchor,visible_parent,has_pos,count(*) amount,count(distinct owner_user_id) owners
 FROM placed GROUP BY 1,2,3,4,5,6,7
)
SELECT json_agg(summary ORDER BY depth,actor,node_type) FROM summary;
ROLLBACK;
