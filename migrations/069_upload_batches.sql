-- Files uploaded together on a project are one review: read together by one call, one comment and
-- one set of step changes, each file still filed into its own folder. The batch holds the combined
-- reading; project_uploads keeps each file's own (what it is, where it goes). An email's headers
-- and text are kept with its row, for reading it and for the as-sent comment.
CREATE TABLE project_upload_batches (
	id           INTEGER PRIMARY KEY,
	project_id   INTEGER NOT NULL REFERENCES projects(id) ON DELETE CASCADE,
	batch        TEXT    NOT NULL UNIQUE,
	note         TEXT,
	status       TEXT    NOT NULL DEFAULT 'staged' CHECK (status IN ('staged', 'pending', 'applied', 'discarded')),
	suggestion   TEXT,
	error        TEXT,
	cost_usd     REAL,
	created_by   INTEGER REFERENCES users(id),
	created_at   TEXT    NOT NULL DEFAULT (strftime('%Y-%m-%dT%H:%M:%SZ', 'now')),
	resolved_by  INTEGER REFERENCES users(id),
	resolved_at  TEXT
);
CREATE INDEX idx_upload_batches_project ON project_upload_batches(project_id, status);
ALTER TABLE project_uploads ADD COLUMN email_json TEXT;

-- Reviews waiting from before batches: one batch each, its changes taken from its files' readings
INSERT INTO project_upload_batches (project_id, batch, note, status, created_by, created_at)
	SELECT project_id, batch, MAX(note), 'pending', MIN(created_by), MIN(created_at)
	FROM project_uploads WHERE status = 'pending' GROUP BY project_id, batch;
