-- An upload identical to a file already in the project's Drive folder (same content fingerprint)
-- is not saved again: this holds the existing file (JSON: id, name, where) and the card says so.
ALTER TABLE project_uploads ADD COLUMN duplicate_of TEXT;
