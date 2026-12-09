-- Trees drawn on the site layout: each array's modeled share of sunlight lost to them (percent),
-- kept beside the typed shading, on build sheet arrays and on the project's arrays after a sale.
ALTER TABLE presales_design_arrays ADD COLUMN tree_shading_pct REAL;
ALTER TABLE project_roofs ADD COLUMN tree_shading_pct REAL;
