-- A build sheet line whose quantity is worked out (per module, per 2 modules, per DC watt) can take a
-- typed quantity with a reason, e.g. rapid shutdown only on the roof part of a roof plus tracker job.
ALTER TABLE presales_design_lines ADD COLUMN qty_override REAL;
ALTER TABLE presales_design_lines ADD COLUMN qty_reason TEXT;
