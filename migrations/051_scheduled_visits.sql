-- Scheduled visits replace the ticket's single "Next visit scheduled" date.
-- A visit with a future date is scheduled (confirmed = 0) until someone confirms it after the trip
-- with who went, man-hours and parts. Only confirmed visits count in totals, reports and warranty cost.
-- plan: what the trip is for, written when it is scheduled.

ALTER TABLE service_visits ADD COLUMN confirmed INTEGER NOT NULL DEFAULT 1 CHECK (confirmed IN (0, 1));
ALTER TABLE service_visits ADD COLUMN plan TEXT;

-- Each open ticket's scheduled date becomes a scheduled visit, unless a visit on that date exists.
INSERT INTO service_visits (ticket_id, visit_date, trips, confirmed, created_by)
SELECT t.id, t.scheduled_on, 1, 0, t.created_by
FROM service_tickets t
WHERE t.scheduled_on IS NOT NULL AND t.completed_on IS NULL
	AND NOT EXISTS (SELECT 1 FROM service_visits v WHERE v.ticket_id = t.id AND v.visit_date = t.scheduled_on);

ALTER TABLE service_tickets DROP COLUMN scheduled_on;
