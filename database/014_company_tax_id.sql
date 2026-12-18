-- Add tax_id to companies
ALTER TABLE companies ADD COLUMN tax_id VARCHAR(50) DEFAULT NULL AFTER address;
