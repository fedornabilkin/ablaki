-- Read-only preflight for the two test countries. Only aggregate figures for the seeded public territories.
WITH places AS (
    SELECT n.id, n.code, n.population, n.plot_limit, n.map_width*n.map_height AS cells,
           a.id AS account, a.amount, a.reserved,
           (SELECT count(*) FROM world_node p WHERE p.parent_id=n.id AND p.status='active' AND p.plot_kind='campsite') AS camps,
           (SELECT count(*) FROM world_membership m JOIN world_node p ON p.id=m.starter_site_id WHERE p.parent_id=n.id AND p.status='active') AS members
    FROM world_registry r JOIN world_node n ON n.root_id=r.active_world_id
    LEFT JOIN economy_subject s ON s.node_id=n.id
    LEFT JOIN economy_account a ON a.subject_id=s.id AND a.role='budget' AND a.currency='Cr'
    WHERE r.id=1 AND n.status='active' AND n.code IN ('ablaki','north','south','north-city','north-village','south-city','south-village','severia','yuzhnorechye')
), income AS (
    SELECT p.id,t.kind,count(*) AS entries, sum(t.amount) AS total, (array_agg(t.amount ORDER BY t.id))[1] AS first_cr,
           max(t.amount) AS largest_cr
    FROM places p JOIN economy_transfer t ON t.destination_account_id=p.account
    GROUP BY p.id,t.kind
)
SELECT 'territory_totals ' || json_build_object('place',p.code,'population',p.population,'slots',p.plot_limit,'cells',p.cells,
      'sites',p.camps,'starts',p.members,'balance',p.amount,'reserve',p.reserved,
      'inflows',(SELECT json_object_agg(kind,json_build_array(entries,total,first_cr,largest_cr)) FROM income WHERE id=p.id))
FROM places p ORDER BY p.id;
