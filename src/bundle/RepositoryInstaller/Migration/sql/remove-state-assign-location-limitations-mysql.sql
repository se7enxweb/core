DELETE lv
FROM ezpolicy_limitation_value lv
LEFT JOIN ezpolicy_limitation l ON l.id = lv.limitation_id
WHERE l.id IS NULL;
