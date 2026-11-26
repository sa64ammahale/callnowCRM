-- Optional one-time manual migration to shift historical UTC timestamps to IST (+05:30).
-- DO NOT auto-execute. Review and replace the cutoff timestamp in the WHERE clauses before running on production.

START TRANSACTION;

UPDATE leads_table
SET
    converted_at = CASE WHEN converted_at IS NOT NULL THEN converted_at + INTERVAL 330 MINUTE ELSE NULL END,
    created_at   = CASE WHEN created_at IS NOT NULL THEN created_at + INTERVAL 330 MINUTE ELSE NULL END,
    updated_at   = CASE WHEN updated_at IS NOT NULL THEN updated_at + INTERVAL 330 MINUTE ELSE NULL END
WHERE created_at < '2026-01-01 00:00:00'; -- TODO: replace with exact deployment cutoff (UTC)

UPDATE contact_lead_conversions
SET
    conversion_date = CASE WHEN conversion_date IS NOT NULL THEN conversion_date + INTERVAL 330 MINUTE ELSE NULL END,
    created_at      = CASE WHEN created_at IS NOT NULL THEN created_at + INTERVAL 330 MINUTE ELSE NULL END
WHERE created_at < '2026-01-01 00:00:00'; -- TODO: replace with exact deployment cutoff (UTC)

COMMIT;
