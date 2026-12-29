-- Only counts. "Known" is a stored entry or one open side away from the initial centre.
BEGIN TRANSACTION ISOLATION LEVEL REPEATABLE READ READ ONLY;
SET LOCAL lock_timeout = '500ms';
SET LOCAL statement_timeout = '5s';
WITH camps AS (
    SELECT id, owner_user_id FROM world_node
    WHERE status = 'active' AND node_type = 'PLOT' AND plot_kind = 'campsite'
), plots AS (
    SELECT c.id AS site, c.owner_user_id AS owner, p.id, p.x, p.y,
           p.survey_json::jsonb->>'grid' AS grid, p.survey_json::jsonb->>'entry' AS entry
    FROM camps c JOIN world_map_cell p ON p.parent_id = c.id
    WHERE p.state IN ('open','discovered')
), children AS (
    SELECT p.id, n.id AS child,
           p.owner IS NOT NULL AND p.owner IS NOT DISTINCT FROM n.owner_user_id
           AND (n.node_type = 'PLOT' AND n.plot_kind = 'campsite') IS NOT TRUE AS same_site
    FROM plots p JOIN world_node n ON n.parent_id = p.site AND n.status = 'active'
        AND n.position_x = p.x AND n.position_y = p.y
), maps AS (
    SELECT p.*, c.child,
        EXISTS (SELECT 1 FROM world_build w WHERE w.node_id = c.child AND w.status = 'completed'
            AND w.job_kind = 'construction') OR EXISTS (SELECT 1 FROM world_construction w
            WHERE w.node_id = c.child AND w.status = 'completed') AS built
    FROM plots p LEFT JOIN children c ON p.id = c.id AND c.same_site
), directions AS (
    SELECT dx,dy,string_agg(CASE WHEN i IN (12,12+dx+5*dy,12+2*dx+10*dy)
                              THEN '2' ELSE '0' END,'' ORDER BY i) AS strip
    FROM (VALUES (1,0),(-1,0),(0,1),(0,-1)) a(dx,dy)
    CROSS JOIN generate_series(0,24) AS s(i) GROUP BY dx,dy
), sides AS (
    SELECT m.id,m.child,m.x,m.y,m.built,m.entry,d.dx,d.dy,
        bool_or(q.id IS NOT NULL) AS acquired, bool_or(m.entry=d.strip) AS recorded,
        count(*) FILTER (WHERE z.state='open') AS physical,
        count(*) FILTER (WHERE substr(m.grid,13+k*(d.dx+5*d.dy),1)='2') AS virtual,
        bool_or(k>0 AND z.state='open' AND z.price>0) AS paid_arm
    FROM maps m CROSS JOIN directions d CROSS JOIN generate_series(0,2) AS a(k)
    LEFT JOIN world_map_cell q ON q.parent_id=m.site AND q.x=m.x+d.dx AND q.y=m.y+d.dy AND q.state='open'
    LEFT JOIN world_map_cell z ON z.parent_id=m.child AND z.x=k*d.dx AND z.y=k*d.dy
    GROUP BY m.id,m.child,m.x,m.y,m.built,m.entry,d.dx,d.dy
), marked AS (
    SELECT s.*, coalesce(recorded, false) OR (entry IS NULL AND (x<>0 OR y<>0)
        AND acquired AND count(*) FILTER (WHERE acquired) OVER (PARTITION BY id,child)=1) AS expected
    FROM sides s
), audit AS (
    SELECT id,child,built,bool_or(entry IS NOT NULL) AS tracked, bool_or(expected) AS known,
        bool_or(expected AND NOT acquired) AS source_gone,
        bool_or(expected AND physical=3) AS correct, bool_or(expected AND virtual=3) AS projected,
        bool_or(physical=3) AS has_strip, bool_or(virtual=3) AS has_virtual,
        bool_or(NOT expected AND paid_arm) AS paid_elsewhere,
        bool_or(physical=3 AND NOT expected AND paid_arm) AS paid_other,
        bool_or(physical=3 AND virtual=3) AS same_strip,
        count(*) FILTER (WHERE physical=3) AS strip_count
    FROM marked GROUP BY id,child,built
)
SELECT json_build_object(
    'camps',(SELECT count(*) FROM camps),'plots',(SELECT count(*) FROM plots),
    'ownership_review',(SELECT count(*) FROM children WHERE NOT same_site),
    'duplicate_bases',(SELECT count(*) FROM (SELECT id FROM children GROUP BY id HAVING count(*)>1) AS d),
    'recorded',count(*) FILTER (WHERE tracked),'invalid_entry',count(*) FILTER (WHERE tracked AND NOT known),
    'source_unavailable',count(*) FILTER (WHERE source_gone),
    'virtual_missing',count(*) FILTER (WHERE NOT has_virtual),
    'virtual_wrong_known',count(*) FILTER (WHERE known AND NOT projected),
    'real',count(child),'real_no_strip',count(child) FILTER (WHERE NOT has_strip),
    'real_known',count(child) FILTER (WHERE known),'real_wrong_known',count(child) FILTER (WHERE known AND NOT correct),
    'real_wrong_other_paid',count(child) FILTER (WHERE known AND NOT correct AND paid_other),
    'real_missing_with_other_payments',count(child) FILTER (WHERE known AND NOT correct AND paid_elsewhere),
    'real_ambiguous',count(child) FILTER (WHERE NOT known),'real_virtual_disjoint',count(child) FILTER (WHERE NOT same_strip),
    'real_multiple_strips',count(child) FILTER (WHERE strip_count>1),
    'built',count(child) FILTER (WHERE built),'built_physical_three',count(child) FILTER (WHERE built AND has_strip),
    'built_known',count(child) FILTER (WHERE built AND known),'built_correct',count(child) FILTER (WHERE built AND correct)
) FROM audit;
ROLLBACK;
