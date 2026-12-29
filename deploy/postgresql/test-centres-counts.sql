BEGIN TRANSACTION ISOLATION LEVEL REPEATABLE READ READ ONLY;
SET LOCAL lock_timeout='500ms';
SET LOCAL statement_timeout='5s';
WITH camps AS (
 SELECT id,root_id,owner_user_id FROM world_node WHERE node_type='PLOT' AND plot_kind='campsite' AND status='active'
), maps AS (
 SELECT n.*, (n.owner_user_id IS NOT NULL AND n.owner_user_id=c.owner_user_id) AS same_owner,
 (n.map_width=5 AND n.map_height=5 AND n.map_origin_x=-2 AND n.map_origin_y=-2) AS standard,
 (c.root_id=n.root_id AND EXISTS (SELECT 1 FROM world_node_closure h WHERE h.ancestor_id=c.id AND h.descendant_id=n.id AND h.distance=1)) AS linked,
 p.state AS source_state,z.state AS centre_state, z.price AS centre_price,
 EXISTS (SELECT 1 FROM craft_storage s JOIN craft_inventory i ON s.id=i.storage_id WHERE s.kind='placement' AND s.status='active' AND s.node_id=n.id AND i.item_quantity>0 AND i.slot=1-n.map_origin_x-n.map_width*n.map_origin_y) AS equipment
 FROM camps c JOIN world_node n ON n.parent_id=c.id AND n.status<>'archived'
 LEFT JOIN world_map_cell p ON p.parent_id=c.id AND p.x=n.position_x AND p.y=n.position_y
 LEFT JOIN world_map_cell z ON z.parent_id=n.id AND z.x=0 AND z.y=0
), occupants AS (
 SELECT d.node_type,d.status,d.unlocked,d.owner_user_id=m.owner_user_id AS same_owner,d.footprint_json IS NOT NULL AS polygon FROM maps m JOIN world_node d ON d.parent_id=m.id AND d.status<>'archived'
 WHERE d.position_x=0 AND d.position_y=0
)
SELECT json_build_object(
 'camps',(SELECT count(*) FROM camps),
 'objects',count(*),
 'active',count(*) FILTER(WHERE status='active'),
 'other_status',count(*) FILTER (WHERE status<>'active'),
 'nonstandard',count(*) FILTER(WHERE standard IS NOT TRUE),
 'not_linked',count(*) FILTER(WHERE linked IS NOT TRUE),
 'owner_review',count(*) FILTER(WHERE same_owner IS NOT TRUE),
 'no_source',count(*) FILTER(WHERE source_state IS NULL),
 'source_discovered',count(*) FILTER(WHERE source_state='discovered'),
 'centre_missing',count(*) FILTER(WHERE centre_state IS NULL),
 'centre_discovered',count(*) FILTER(WHERE centre_state='discovered'),
 'centre_open',count(*) FILTER(WHERE centre_state='open'),
 'centre_paid',count(*) FILTER(WHERE centre_price>0),
 'equipment',count(*) FILTER(WHERE equipment),
 'polygons',(SELECT count(*) FROM world_node d JOIN maps m ON d.parent_id=m.id WHERE d.footprint_json IS NOT NULL AND d.status<>'archived'),
 'anchor_occupants',(SELECT count(*) FROM occupants),
 'other_owner',(SELECT count(*) FROM occupants WHERE same_owner IS NOT TRUE),
 'beds',(SELECT count(*) FROM occupants WHERE node_type='BED'),
 'locked_beds',(SELECT count(*) FROM occupants WHERE node_type='BED' AND COALESCE(unlocked,0)=0),
 'rooms',(SELECT count(*) FROM occupants WHERE node_type='ROOM'),
 'inactive_occupants',(SELECT count(*) FROM occupants WHERE status<>'active'),
 'inactive_maps_with_occupants',(SELECT count(*) FROM maps m WHERE m.status<>'active' AND EXISTS (SELECT 1 FROM world_node d WHERE d.parent_id=m.id AND d.position_x=0 AND d.position_y=0 AND d.status<>'archived')),
 'placed_items',(SELECT count(*) FROM camps c JOIN craft_storage s ON s.node_id=c.id JOIN craft_inventory i ON i.storage_id=s.id WHERE s.kind='placement' AND s.status='active' AND i.item_quantity>0)
) FROM maps;
COMMIT;
