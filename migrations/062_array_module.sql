-- Each build sheet array's kind of panel (Layout::moduleKey of its module line), so a sheet with more
-- than one panel can be modeled a run per panel. Arrays drawn on the site layout take it from the
-- layout; until they are saved again, the production estimate reads it from the layout itself.
ALTER TABLE presales_design_arrays ADD COLUMN module_key TEXT;
