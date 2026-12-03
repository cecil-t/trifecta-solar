-- Retail rate typed over the one worked out from the bill (cents per kWh), with the reason, which
-- the proposal shows. When set, savings use it in place of the bill rate or the OpenEI rate.
ALTER TABLE presales_opportunities ADD COLUMN retail_rate_cents REAL;
ALTER TABLE presales_opportunities ADD COLUMN retail_rate_reason TEXT;
