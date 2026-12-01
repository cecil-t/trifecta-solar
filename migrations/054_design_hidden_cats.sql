-- Line item categories someone removed from a build sheet with the row's x, so a category that
-- normally always shows (modules, racking, structural on rooftop jobs and so on) stays folded
-- under "Add a line for" until it is added back. JSON array of category keys; [] means none.
ALTER TABLE presales_designs ADD COLUMN hidden_cats TEXT NOT NULL DEFAULT '[]';
