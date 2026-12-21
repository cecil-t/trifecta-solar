-- Files uploaded on a project page: each goes to the project's Google Drive folder right away, and
-- Claude's reading of it waits here as a review card until someone applies or discards it. An
-- email (.eml) and its attachments share a batch. The file itself is never stored here.
CREATE TABLE project_uploads (
	id             INTEGER PRIMARY KEY,
	project_id     INTEGER NOT NULL REFERENCES projects(id) ON DELETE CASCADE,
	batch          TEXT    NOT NULL,
	source         TEXT    NOT NULL DEFAULT 'upload' CHECK (source IN ('upload', 'email', 'attachment')),
	file_name      TEXT    NOT NULL,
	mime           TEXT,
	drive_file_id  TEXT,
	note           TEXT,                     -- what the person said about it when uploading
	status         TEXT    NOT NULL DEFAULT 'pending' CHECK (status IN ('pending', 'applied', 'discarded')),
	suggestion     TEXT,                     -- JSON: Claude's reading, checked against the project
	error          TEXT,                     -- why it could not be read, when it couldn't
	cost_usd       REAL,
	created_by     INTEGER REFERENCES users(id),
	created_at     TEXT    NOT NULL DEFAULT (strftime('%Y-%m-%dT%H:%M:%SZ', 'now')),
	resolved_by    INTEGER REFERENCES users(id),
	resolved_at    TEXT
);
CREATE INDEX idx_project_uploads_project ON project_uploads(project_id, status);
