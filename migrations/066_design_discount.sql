-- A discount the company gives off its own price (a family or promotional discount). It comes off
-- the rounded price, so commission, margin, the payment schedule and the amount financed all follow.
-- Program discounts paid by someone else stay incentives ("Discount at sale").
ALTER TABLE presales_designs ADD COLUMN discount_amount REAL;
ALTER TABLE presales_designs ADD COLUMN discount_label TEXT;
