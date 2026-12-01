-- Ordered date on steps of the Materials task: when the material was ordered from the supplier.
-- Completed means received there, and the target date is free for an ETA or delivery date.
ALTER TABLE project_tasks ADD COLUMN ordered_date TEXT;
