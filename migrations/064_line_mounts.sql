-- Each build sheet line keeps its catalog item's "Fits" mounts, so an automatic quantity (per module,
-- per two modules, per DC watt) counts only the panels on arrays the item fits: roof rapid shutdown
-- or roof racking on a tracker plus roof job. A save refreshes it from the catalog; sold sheets keep theirs.
ALTER TABLE presales_design_lines ADD COLUMN mounts TEXT;
UPDATE presales_design_lines SET mounts = (SELECT c.mounts FROM catalog_items c WHERE c.id = presales_design_lines.catalog_item_id)
	WHERE catalog_item_id IS NOT NULL;
