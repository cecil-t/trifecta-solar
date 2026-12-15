-- A build sheet whose financing pays the company directly (a finance program that covers the whole
-- net cost): the proposal leaves out the customer's payment schedule.
ALTER TABLE presales_designs ADD COLUMN finance_direct INTEGER NOT NULL DEFAULT 0;
