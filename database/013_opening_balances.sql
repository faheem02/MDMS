-- database/013_opening_balances.sql
-- Add opening_balance columns to customer and supplier master tables to support historical tracking and ledger statements.

ALTER TABLE customers ADD COLUMN opening_balance DECIMAL(14,2) NOT NULL DEFAULT 0.00 AFTER credit_limit;
ALTER TABLE suppliers ADD COLUMN opening_balance DECIMAL(14,2) NOT NULL DEFAULT 0.00 AFTER address;
