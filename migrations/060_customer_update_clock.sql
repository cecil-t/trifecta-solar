-- A project comment can record that the customer was told. A project then flags "No customer update"
-- in its Notify customer card once 30 days pass with no notification (a checked comment or a cleared
-- card). Every existing project's clock starts now, recorded as a hidden 'stale' baseline row, so
-- nothing is flagged on the day this goes live.
ALTER TABLE activity_log ADD COLUMN customer_notified INTEGER NOT NULL DEFAULT 0;

INSERT INTO customer_notices (project_id, notify_on, body, cleared_at, outcome)
SELECT id, 'stale', 'Customer update clock started', strftime('%Y-%m-%dT%H:%M:%SZ', 'now'), 'baseline'
FROM projects WHERE COALESCE(hold_state, '') <> 'cancelled';
