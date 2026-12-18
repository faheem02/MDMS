SET @cid = 6;
INSERT INTO journal_entries (company_id, entry_date, reference_type, reference_id, memo, created_by)
VALUES (@cid, CURDATE(), 'test', 999, 'Tier 3 Behavioral Test', 1);

SET @je = LAST_INSERT_ID();

-- 1. Dr Sales Returns (6100) 100.00 (Normal expense debit behavior)
INSERT INTO journal_entry_lines (journal_entry_id, company_id, account_id, debit, credit)
SELECT @je, @cid, id, 100.00, 0.00 FROM chart_of_accounts WHERE company_id = @cid AND account_code = '6100';

-- 2. Cr Purchase Returns (6200) 50.00 (Credit reduces recognized cost)
INSERT INTO journal_entry_lines (journal_entry_id, company_id, account_id, debit, credit)
SELECT @je, @cid, id, 0.00, 50.00 FROM chart_of_accounts WHERE company_id = @cid AND account_code = '6200';

-- 3. Cr Cash Short/Over (6900) 25.00 (Testing an Overage -> credit balance on an expense)
INSERT INTO journal_entry_lines (journal_entry_id, company_id, account_id, debit, credit)
SELECT @je, @cid, id, 0.00, 25.00 FROM chart_of_accounts WHERE company_id = @cid AND account_code = '6900';

-- 4. Cr Cash in Transit (1015) 25.00 (Asset reduction to balance: 100 DR = 100 CR)
INSERT INTO journal_entry_lines (journal_entry_id, company_id, account_id, debit, credit)
SELECT @je, @cid, id, 0.00, 25.00 FROM chart_of_accounts WHERE company_id = @cid AND account_code = '1015';
