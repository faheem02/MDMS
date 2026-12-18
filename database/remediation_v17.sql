-- ============================================================================
-- database/remediation_v17.sql — Build v13.4.2 Cash Book Label Cleanup
-- Renames "Cash Book (Roznaamcha)" -> "Cash Book" in feature_flags & defaults.
-- Idempotent, MariaDB 10.4+ & MySQL 8 compatible, NO DEFINER clauses.
-- ============================================================================

UPDATE feature_flags
   SET name = 'Cash Book'
 WHERE feature_key = 'cash_book';

UPDATE feature_flags
   SET default_value = 'Cash Book'
 WHERE feature_key = 'cashbook_title_label';

UPDATE company_features
   SET custom_value = 'Cash Book'
 WHERE feature_key = 'cashbook_title_label'
   AND custom_value = 'Cash Book (Roznaamcha)';
