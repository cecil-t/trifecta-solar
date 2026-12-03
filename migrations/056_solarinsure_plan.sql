-- Which Solar Insure plan a SolarInsure project is under. Solar Insure sold one 30-year program
-- until late 2026, then split it into residential and commercial programs with different terms.
--   NULL        the single 30-year program from before the split (30 years from installation)
--   residential the residential program (30 years from installation)
--   commercial  the commercial program (from PTO: 30 years on panels and standard racking,
--               20 years on inverters, optimizers and batteries)
ALTER TABLE projects ADD COLUMN solarinsure_plan TEXT CHECK (solarinsure_plan IN ('residential', 'commercial'));
