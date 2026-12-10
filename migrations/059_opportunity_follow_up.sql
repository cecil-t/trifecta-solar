-- Follow-ups on sales opportunities: the date to get back to the customer, a note, and whether the
-- opportunity waits on the On hold tab until then (set when the date was more than 30 days out)
ALTER TABLE presales_opportunities ADD COLUMN follow_up_on TEXT;
ALTER TABLE presales_opportunities ADD COLUMN follow_up_note TEXT;
ALTER TABLE presales_opportunities ADD COLUMN follow_up_parked INTEGER NOT NULL DEFAULT 0;
