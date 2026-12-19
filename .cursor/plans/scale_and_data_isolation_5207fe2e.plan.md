---
name: "Scale and data isolation"
overview: "The CRM will slow down first on every-page schema checks, lead-sheet scans, and the telecaller allocation lock. The same customer is also stored in three tables with overlapping stage columns, which is the main source of mixed or ambiguous data as volume grows."
todos:
  - id: "phase1-request-tax"
    content: "Stop per-request Back Office writes and per-lead-page SHOW COLUMNS; release the session lock after auth on read requests"
    status: pending
  - id: "phase1-indexes"
    content: "Add lead and call_log composite indexes and replace DATE()/COALESCE filters so those indexes are used"
    status: pending
  - id: "phase2-allocation"
    content: "Allocate on CLEAN_MOBILE, move lease sweep off the claim path, and scope the pool to the agent database"
    status: pending
  - id: "phase3-identity"
    content: "Collapse duplicate stage columns and phone copies, and refuse default-tenant fallback on authenticated requests"
    status: pending
isProject: false
---

# Scale and data-isolation plan

Interpretation: “data ambition/mixing” is treated as **data ambiguity and mixing** — the same person, phone, or lead appearing in more than one place, or one user’s view including another user’s rows. Tenant databases are already separate (`callnow_master` plus one database per company). Hierarchy filters on leads were tightened on 2026-12-08. The gaps below are what still grows with users and row counts.

## What is already in good shape

- One MySQL database per company, so companies do not share lead rows.
- Lead lists are role-scoped through `getLeadAccessCondition()` in [modules/leads/lead_common.php](modules/leads/lead_common.php), and [tests/test_lead_data_isolation.php](tests/test_lead_data_isolation.php) covers that.
- Calling tables already have allocation indexes in [database/hostinger_schema.sql](database/hostinger_schema.sql) (`idx_main_p0_alloc_v2`, `idx_temp_waterfall_p0`, `CLEAN_MOBILE`).
- Login schema repair runs once per tenant per day, not on every page.

## Where time goes today

```mermaid
flowchart TD
  req[Each authenticated page] --> auth[auth.php]
  auth --> hier[hierarchy_engine.php include]
  hier --> markers[Five app_settings lookups]
  hier --> boWrite["Back Office UPDATE on users every request"]
  auth --> userRow[Reload current user]
  leadPage[Lead sheet or API] --> heal["16 SHOW COLUMNS on leads_table"]
  leadPage --> scans["COUNT plus KPI plus tab totals with 4 joins"]
  claim[Telecaller claim] --> lock[One GET_LOCK for the whole company]
  claim --> regex["REGEXP_REPLACE on every candidate row"]
```

### 1. Work on every request

[php_scripts/auth.php](php_scripts/auth.php) loads [php_scripts/hierarchy_engine.php](php_scripts/hierarchy_engine.php), which runs five schema checks. Four stop after a marker lookup. `ensureBackOfficeManagerAccessSchema()` has **no marker**. Every page runs `CREATE TABLE IF NOT EXISTS`, an `INSERT … SELECT` from `users`, and:

```123:123:php_scripts/hierarchy_engine.php
@$link->query("UPDATE " . tn('TBL_USERS') . " SET TEAM_ID = NULL, supervisor_id = NULL WHERE ROLE = 'Back Office'");
```

That write locks `users` while telecallers and the web app are also reading it.

Every lead page calls `healLeadNullableColumns()` **before** the schema marker in `ensureLeadModuleSchema()`. That is 16 `SHOW COLUMNS` queries per request ([php_scripts/schema_null_heal.php](php_scripts/schema_null_heal.php) `crmLeadNullableColumnSpecs()`).

Every API call updates `api_tokens.last_used_at` ([php_scripts/api_auth.php](php_scripts/api_auth.php)). PHP also keeps the session file locked until the script ends, so one user’s lead sheet, notification poll, and filter save queue behind each other.

### 2. Lead sheets and dashboard

[modules/leads/lead_sheet.php](modules/leads/lead_sheet.php) calls `fetchLeadSheetDataset()` on first paint even for `length = 1`. That function in [modules/leads/lead_sheet_service.php](modules/leads/lead_sheet_service.php) still runs a full `COUNT`, a tab-count scan, and a KPI scan, each joining `leads_table`, `main_database`, `users`, and `teams`. Search uses `LIKE '%term%'` across 12 columns, which cannot use indexes.

[dashboard.php](dashboard.php) counts today’s calls with `COALESCE(cl.call_time, cl.created_at)`, so MySQL cannot use `idx_created`. The main-database grid wraps dates in `DATE(column)`, which has the same effect ([modules/database/maindatabase_ajax/datatable.php](modules/database/maindatabase_ajax/datatable.php)). Page size is allowed up to 2,000 rows.

`leads_table` has single-column indexes, but not the pair the sheet actually filters: `(assigned_to, login_case_status, updated_at)`.

### 3. Calling allocation (first real ceiling)

[php_scripts/lead_distribution_engine.php](php_scripts/lead_distribution_engine.php) takes one company-wide `GET_LOCK` for every claim. All telecallers in that company wait on one lock.

`queryWaterfallP0` / `P2` then, for each candidate, run `NOT EXISTS` against `lead_reservations` using `RIGHT(REGEXP_REPLACE(mobile, ...), 10)`. That expression ignores `CLEAN_MOBILE` and the allocation indexes. `isPhoneReservedOrDnd()` repeats a similar check per row. `ensureLeadEngineSchema()` and `sweepExpiredReservations()` run on the claim path, including a duplicate-reservation `UPDATE` and two `REGEXP_REPLACE` joins across the whole calling tables.

At low volume this is fine. At tens of thousands of numbers and many agents claiming together, this is the path that stalls first.

## Where data gets mixed or ambiguous

These are separate from speed, but they get worse as more users write at once.

- **Tenant fallback.** [php_scripts/tenant.php](php_scripts/tenant.php) `getTenantConnection()` uses session, then `X-Company-Code`, then POST, then cookie `callnow_company_code`, then `DEFAULT_COMPANY_CODE` (`incredit`). A missing session can attach the request to the default company. The cookie lives 30 days on path `/`.
- **Three copies of one customer.** `temporary_database`, `main_database`, and `leads_table` each have their own auto-increment `ID`. Call history already had `TEMP` / `0` collisions for that reason. Transfer copies rows instead of moving one identity.
- **Several stage columns on one lead.** `lead_stage`, `lead_stage_new`, `lead_status`, `lead_status_new`, `login_case_status`, and `login_status` can disagree. Sales vs login visibility is decided by whether `login_case_status` is blank.
- **Phone identity is computed at read time.** The same number can be `9876543210`, `+91 98765 43210`, or a 12-digit value. `CLEAN_MOBILE` exists, but allocation and DND checks recompute it, so two rows can be treated as different people or the same person depending on the query.
- **One calling pool per company.** Waterfall queries do not filter by team, campaign, or `api_database_assignments`. Any telecaller can be given any uncalled number. `queryWaterfallP1` also includes follow-ups where `user_id IS NULL`, so an unassigned follow-up is claimable by every agent.
- **Wide JSON on the lead row.** `stage_dates` and `custom_fields_json` are `LONGTEXT` on `leads_table`. Every sheet and allocation read pulls them even when the screen only needs name, stage, and phone. History for repeated stages is mixed into the live row.

## Recommended order

Do not rewrite the schema in one pass. The first slice removes per-request work without changing who can see which lead.

**Phase 1 — stop repeated work (largest gain, smallest behavior change)**

- Give `ensureBackOfficeManagerAccessSchema()` the same one-time marker as the other hierarchy checks. Keep the Back Office `TEAM_ID` clear on user save, not on every page.
- In `ensureLeadModuleSchema()`, run `healLeadNullableColumns()` only when today’s daily heal marker is missing, and keep the existing error-path heal in `execLeadStatement()`.
- After auth has read the user, call `session_write_close()` on GET and JSON read endpoints so notification polling does not block the lead sheet.
- Add composite indexes: `leads_table (assigned_to, login_case_status, updated_at)`, `call_logs (user_id, call_time)`, `call_logs (user_id, created_at)`. Rewrite dashboard and datatable date filters as `column >= ? AND column < ?` so those indexes are used.
- Cap main-database page length at 100. Search by exact `CLEAN_MOBILE` when the query is a phone number; keep `LIKE '%…%'` only for names.

**Phase 2 — calling pool under more agents**

- Allocate with `CLEAN_MOBILE = ?` and a small anti-join on `lead_reservations.phone_number_10`, not `REGEXP_REPLACE`.
- Move `sweepExpiredReservations()` and `ensureLeadEngineSchema()` off the claim request. The notification worker already runs per tenant; expired leases belong there.
- Shorten the company lock to the insert of `lead_reservations` only, or replace it with the existing unique keys `uniq_active_phone` and `uniq_active_lead`.
- Scope P0/P2 to the agent’s assigned database (`users.current_calling_db` / `api_database_assignments`) and stop claiming follow-ups with `user_id IS NULL`.

**Phase 3 — one identity per customer (reduces mixing)**

- Treat `CLEAN_MOBILE` as the only match key. Reject or merge uploads that normalize to a number already in temp, main, or leads.
- Keep one stage pair: `lead_stage_new` for sales and `login_case_status` for login. Stop writing the older `lead_stage` / `lead_status` / `lead_status_new` columns from new code paths after a read-only compatibility check.
- Store stage history in `lead_assignments` / a small stage-event table instead of appending to `stage_dates` on the lead row. Sheet queries should select only the columns the card shows.
- Refuse a tenant connection when session company code is empty. Do not fall through to `incredit` or the cookie alone on an authenticated request.

Phase 3 changes how duplicates and stages are stored. It should wait until Phase 1 and 2 are in place and checked against [tests/test_lead_data_isolation.php](tests/test_lead_data_isolation.php).

## What this plan does not change

Permission rules, sales vs login stage lists, and the daily NULL-column heal on login stay as they are. No new cache server is required for Phase 1. OPcache on the PHP host is worth turning on if it is off, but it does not fix the SQL above.
