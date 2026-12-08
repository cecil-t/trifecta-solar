-- Catalog items added to every new build sheet (quantity 1), such as a fee every job carries.
-- The salesperson can still remove the line.
ALTER TABLE catalog_items ADD COLUMN auto_add INTEGER NOT NULL DEFAULT 0;
