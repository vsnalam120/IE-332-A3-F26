-- Optional SELECT-only checks. Run in the selected imported database.
-- Baseline expectations apply immediately after fresh import, before site actions.
SELECT 'users' AS entity, COUNT(*) AS rows_found FROM a3_users
UNION ALL SELECT 'locations',COUNT(*) FROM a3_locations
UNION ALL SELECT 'bicycles',COUNT(*) FROM a3_bicycles
UNION ALL SELECT 'riders',COUNT(*) FROM a3_riders
UNION ALL SELECT 'trips',COUNT(*) FROM a3_trips
UNION ALL SELECT 'parts',COUNT(*) FROM a3_parts
UNION ALL SELECT 'purchase_orders',COUNT(*) FROM a3_purchase_orders
UNION ALL SELECT 'maintenance',COUNT(*) FROM a3_maintenance
UNION ALL SELECT 'charge_sessions',COUNT(*) FROM a3_charge_sessions
UNION ALL SELECT 'transfers',COUNT(*) FROM a3_transfers;
-- Counts: 5,8,120,300,8126,12,60,70,44,60 in the order above.
SELECT status,COUNT(*) AS records_found FROM a3_trips GROUP BY status;
-- completed7774, canceled344, active8.
SELECT COUNT(*) AS completed_trips,COUNT(DISTINCT rider_id) AS active_riders
FROM a3_trips WHERE status='completed'
AND start_time>='2026-10-01 00:00:00' AND start_time<'2026-10-02 00:00:00';
-- 8 trips / 4 riders. Add AND start_location_id=1 for 4 / 3.
SELECT COUNT(*) AS completed_trips,COUNT(DISTINCT rider_id) AS active_riders
FROM a3_trips WHERE status='completed'
AND start_time>='2026-10-10 00:00:00' AND start_time<'2026-10-11 00:00:00';
-- 0 / 0. A daily chart must still display October10 as zero.
SELECT COUNT(*) AS service_ready FROM a3_bicycles b
WHERE b.status='available' AND b.battery_percent>=20 AND b.current_location_id IS NOT NULL
AND NOT EXISTS(SELECT 1 FROM a3_maintenance m WHERE m.bicycle_id=b.bicycle_id AND m.status<>'closed')
AND NOT EXISTS(SELECT 1 FROM a3_charge_sessions c WHERE c.bicycle_id=b.bicycle_id AND c.status='charging');
-- 80 initially; denominator115 (below), ready69.6%.
SELECT COUNT(*) AS managed_fleet FROM a3_bicycles WHERE status<>'retired';
SELECT u.user_id,u.username,u.role,u.rider_id FROM a3_users u ORDER BY u.user_id;
SELECT order_id,part_id,quantity,status,received_at FROM a3_purchase_orders WHERE order_id=11;
SELECT part_id,name,quantity_on_hand FROM a3_parts WHERE part_id=3;
SELECT request_id,bicycle_id,assigned_to,status,required_part_id,required_quantity FROM a3_maintenance WHERE request_id=8;
SELECT bicycle_id,label,status,current_location_id,battery_percent FROM a3_bicycles WHERE bicycle_id=17;
SELECT transfer_id,bicycle_id,from_location_id,to_location_id,status,allocation_plan_id FROM a3_transfers WHERE transfer_id=11;
-- B002 history: three ordered events, with two endpoint gaps.
SELECT * FROM (
SELECT 'ride' AS event_type,trip_id AS event_id,end_time AS completed_at,start_location_id AS from_location_id,end_location_id AS to_location_id
FROM a3_trips WHERE bicycle_id=2 AND status='completed'
UNION ALL
SELECT 'transfer',transfer_id,completed_at,from_location_id,to_location_id
FROM a3_transfers WHERE bicycle_id=2 AND status='completed'
) e WHERE completed_at>='2026-10-26 00:00:00' AND completed_at<'2026-10-30 00:00:00'
ORDER BY completed_at,event_type,event_id;
-- Generic inconsistency probes below should return zero rows at baseline.
SELECT bicycle_id,COUNT(*) AS active_rides FROM a3_trips WHERE status='active' GROUP BY bicycle_id HAVING COUNT(*)>1;
SELECT rider_id,COUNT(*) AS active_rides FROM a3_trips WHERE status='active' GROUP BY rider_id HAVING COUNT(*)>1;
SELECT b.bicycle_id FROM a3_bicycles b WHERE (b.status='in_use') <> EXISTS(SELECT 1 FROM a3_trips t WHERE t.bicycle_id=b.bicycle_id AND t.status='active');
SELECT l.location_id,l.parking_capacity,COUNT(b.bicycle_id) AS parked FROM a3_locations l LEFT JOIN a3_bicycles b ON b.current_location_id=l.location_id GROUP BY l.location_id,l.parking_capacity HAVING parked>l.parking_capacity;
