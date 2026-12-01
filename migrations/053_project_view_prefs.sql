-- Which phase sections each person keeps open on a project page, so the choice follows them
-- to any browser or device. No row means the page uses its defaults.
-- open_phases: JSON array of phase keys, e.g. ["pre_install","payments"]; [] means all closed.
CREATE TABLE project_view_prefs (
	user_id     INTEGER NOT NULL REFERENCES users(id) ON DELETE CASCADE,
	project_id  INTEGER NOT NULL REFERENCES projects(id) ON DELETE CASCADE,
	open_phases TEXT    NOT NULL,
	updated_at  TEXT    NOT NULL DEFAULT (strftime('%Y-%m-%dT%H:%M:%SZ','now')),
	PRIMARY KEY (user_id, project_id)
);
