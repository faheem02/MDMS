UPDATE packages 
SET module_keys = JSON_ARRAY_APPEND(module_keys, '$', 'procurement') 
WHERE id IN (2, 3) 
AND JSON_SEARCH(module_keys, 'one', 'procurement') IS NULL;

INSERT INTO company_modules (company_id, module_key, is_active) 
VALUES (1, 'procurement', 1) 
ON DUPLICATE KEY UPDATE is_active = 1;
