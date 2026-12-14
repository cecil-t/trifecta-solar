-- An install type can name more than one mount (a dual-axis tracker plus a roof array on one job). It is
-- stored as a comma list in Projects::INSTALL_TYPES order, e.g. "roof,tracker", and adds 'carport'.
-- The old columns' CHECK allowed one value and SQLite can't change a CHECK in place, so each column is
-- renamed, a plain one added under the old name, the values copied and the renamed one dropped.
-- No index, view or trigger uses these columns.
ALTER TABLE projects RENAME COLUMN install_type TO install_type_old;
ALTER TABLE projects ADD COLUMN install_type TEXT;
UPDATE projects SET install_type = install_type_old;
ALTER TABLE projects DROP COLUMN install_type_old;

ALTER TABLE presales_designs RENAME COLUMN install_type TO install_type_old;
ALTER TABLE presales_designs ADD COLUMN install_type TEXT;
UPDATE presales_designs SET install_type = install_type_old;
ALTER TABLE presales_designs DROP COLUMN install_type_old;

-- "Pole" was another name for a dual-axis tracker; arrays keep one name for it
UPDATE presales_design_arrays SET mount = 'tracker' WHERE mount = 'pole';
UPDATE project_roofs SET mount = 'tracker' WHERE mount = 'pole';
