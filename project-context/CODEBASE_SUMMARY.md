# CallNow CRM V5.00 — Codebase Context Summary

## Fresh Pending and Calling Desk priority (2027-01-02)

- Fresh Pending counts valid, never-called Main Database rows in the dashboard's existing hierarchy scope. The dashboard and allocator share the fresh status, call count and dial timestamp rules. Both exclude rows with source-matched call logs. Missing counts and legacy zero timestamps are accepted when there is no other evidence of a call. Calling Desk also applies its existing availability checks.
- A new claim checks for fresh contacts before resuming a batch containing only idle retries. The original batch and tokens keep their existing lease. An exact claim replay, a batch with fresh contacts or due follow-ups, and a batch with a call in progress still resume. Fresh claims use Temporary before Main. The allocator checks call logs on each candidate page using the existing contact/source index.
- Isolated regression tests covered fresh priority, call history, legacy metadata, Do Not Call, duplicate phones, follow-ups, retry rules and active call continuity. Across two synthetic 58,019-record runs, 22 concurrent claims each received 15 distinct fresh numbers, with a maximum claim time of 2.4 seconds and no Do Not Call matches. The exact live eligibility count was unavailable.

## Lead sheet export totals (2027-01-01)

- Excel and CSV exports use the same decimal loan amounts as the lead sheet summary, including legacy amounts with currency symbols or Indian digit grouping. Excel receives numeric cells, and missing amounts remain blank.

## InCredit Calling Desk batch claims (2026-12-31)

- The previous allocator returned HTTP 503 for 20 of 22 concurrent claims on a local InCredit copy with about 58,000 Main records. New claims now page through candidates in priority order, use the existing normalized mobile indexes for phone lookups and assignment, and commit reservations and contact assignment in one transaction under the tenant allocation lock. Contact details are loaded in bulk after releasing the lock. All 22 authenticated callers received a batch of 15 on the first request in the final isolated run, with 330 distinct dial-ready numbers, no Do Not Call matches, and a maximum response time of 2.7 seconds. In a separate run with competing CPU load, eight callers received their batch after one retry.
- The heartbeat endpoint accepts a validated reservation token list for the caller's active batch. Android distinguishes a confirmed empty queue, an HTTP failure, and a network failure. Android makes one retry with the original claim ID when an allocation 503 includes Retry-After. The Calling Desk keeps a manual retry action after errors and can continue from an unexpired local batch.
- The original local snapshot returned `403 PLAN_EXPIRED` to staff. The test copy's trial was extended for authenticated verification. The source InCredit database was read only.

- **Incredit 503 & mobile Calling Desk fix (2026-12-31)**: Replaced per-candidate `getPhoneCallLogHistory()` and `isPhoneReservedOrDnd()` full-table scans inside `acquireTenantAllocLock($link, 5)` in `php_scripts/lead_distribution_engine.php` with batched helpers `batchLoadPhoneCallLogHistory()`, `batchCheckPhonesUnavailable()`, and pure-PHP `isPhoneEligibleFromHistory()`, cutting ~1,500+ scans per claim down to O(1) batched queries while preserving all retry rules (`tests/test_claim_batch_performance.php`, `tests/test_ringing_retry_rules.php`). In `E:\Projects\KotlinProjects\callnow-android-native-starter`, stopped `TelecallerRepository.claimCallBucket()` from falling back to `getBatchLeads()` on HTTP `503`/`429`, added `isServerBusyError()` in `CallingDeskViewModel` so server errors keep `isOfflineMode = false` and `isQueueEmptyState = false`, and scoped `PullToRefreshBox` `isRefreshing` to `uiState.isLoading && uiState.leads.isNotEmpty()` in `CallingDeskScreen`. Verified by full `testDebugUnitTest` (`BUILD SUCCESSFUL`).

- **Ringing & unanswered retry rule (2026-12-31)**: `claimLeadBatch()` in `php_scripts/lead_distribution_engine.php` now prioritizes `P0` (unused `TEMP` then `MAIN`, oldest first) strictly before `P1` (due follow-ups), `P2` (retries), and `P3` (90-day recycle). It enforces a 12-hour global gap across `P0`/`P2`/`P3` and `isPhoneReservedOrDnd()`, caps unanswered statuses (`Ringing`, `Busy`, `Switch Off`, `Not Reachable`, `call_duration = 0`) from `call_logs` at **3 per calendar month** globally (across `TEMP`/`MAIN` duplicates, on both `P2` and `P3`) and **3 per rolling 48-hour window** (preserving the 48-hour cooldown across month boundaries), then reassigns in a subsequent month only to other officers (excluding prior callers in the 90-day cycle) up to 6 total unanswered attempts before resting until `P3`. `P1` due follow-ups stay exempt; `Call Later` / `Callback / Busy` use only the 12-hour gap. `queryWaterfallP2()`/`queryWaterfallP3()` also scope `lead_followups` exclusions by `contact_source`. `startCallLock()` no longer overwrites status to `Ringing` or increments `CALL_COUNT`; `CALL_COUNT` increments once on non-replayed call submission in `api/v1/telecaller/submit_call.php` and `synchronizeMobileCallResult()` (`api/v1/telecaller/index.php`). Verified by `tests/test_ringing_retry_rules.php`.

- The account menu, sidebar, and dashboard submit web logout through a CSRF-protected POST and return the browser to sign-in after destroying the session. Mobile logout uses the bearer-authenticated API.
- Browser sign-in accepts either the login ID or the registered email and uses the shared activity writer before redirecting to the dashboard.
- Web reset links and mobile reset codes look up active accounts by login ID or registered email. Mail goes to the registered email, with the login ID as a fallback if it is an email address. Authenticated SMTP verifies TLS and records transport errors without including credentials. Failed sends remove the failed reset request so a previously emailed code can still be used.

## Temporary import and Main transfer
- Admin and Super Admin can review duplicate Temporary numbers during CSV upload and Add Single Number. Temporary keeps approved duplicate rows under independent IDs. Main keeps one normalized mobile per tenant. Both Databases checks both tables and asks before writing an overlapping number to Temporary. Direct Main skips a number already in Temporary and directs the uploader to transfer.
- Transfer Selected and Transfer All use the same transactional service. Existing Main details are preserved. Call, conversion, and follow-up references move to Main before the staged row is removed. Active reservations defer transfer, and transferred IDs remain usable for late call results with the original reservation.
- The transfer inserts the locked Temporary row with bound values so the duplicate-key clause references Main alone. Invalid legacy call dates become NULL on insertion and valid timestamps are copied as stored. Transfer Selected sends its IDs in one form field so a full page of 1,000 rows fits PHP's default input limit. The handler also accepts the original array field. Isolated HTTP checks covered the full selection, Transfer All, linked history, replay, reservation deferral and rollback.
- The December 30 rollback restored a reference to `call_logs.updated_at` that failed on older schemas. An isolated check reproduced that failure on the previously deployed revision and transferred the same contact with the repair. Transfer preserves the timestamp when the column exists. Legacy conversion and follow-up tables without `source_call_id` link Temporary references by source and contact ID. Both transfer actions check required statements before the first batch and report the failed operation and database error number. The admin-only `transfer_check` action prepares the same statements without executing them or running staging schema repair.
- A Temporary Android call can create a CRM lead without creating a Main contact. Call History and Lead Activity show the conversion event for the call that created it. The Main edit dialog links to the contact's Call History.
- Staging schema repair removes the Temporary single-column unique mobile indexes and creates a regular mobile index, a transfer reference table, and per-row CSV import receipts. Main retains its unique mobile index.
- Isolated MariaDB checks covered CSV and single-number confirmation, both destinations, role checks, two Android callers, partial and bulk transfers, reservation deferral, rollback and late calls, duplicate prevention under concurrent requests, and upgrading a legacy Temporary unique index.

## Feature schema heal
- The next web or API login, and any later signed-in page, creates the data-protection tables and the connector tables and lead columns when a company does not have them yet. The heal is skipped after `feature_schema_heal_20261214` is stored.

## Connector files
- A Connector is a login user outside the normal team tree. Admin and Super Admin see every connector. A Manager, Supervisor, Officer, or Back Office user sees a connector only from that connector's one seat for their role.
- Choosing a connector in the existing lead modal makes that lead the connector's file and stores a payout percent, default 1. The connector and Admin and above can see the rate. Only Admin and Super Admin can change it. No payable amount is stored.
- Sales Leads and the Login Entry Sheet show those leads to Admin and Super Admin, to the connector, to people who hold that connector's seat, and to the user the lead is assigned to or who created it. Company reports, the leads dashboard, calling, and company activity stay limited to company leads. The Connector role can open both sheets. Opening the editor uses the same ownership check, including a Back Office user assigned to the lead.
- Admin and Super Admin add and edit connector logins from Connector accounts. Those accounts are stored in `connector_users`, have no team, and the officer seat lists every active officer. The company user form does not create connectors.
- Admin and Super Admin keep full connector access. Back Office can manage the same Connectors section: accounts, add, edit, and every connector report. A Manager, Supervisor, or Officer still sees only the connector report for a seat they hold. The payout percent stays hidden from everyone except Admin and Super Admin.
- Connector mobile numbers stay hidden on the accounts directory and the edit form until View is clicked. Viewing a number is stored as PHONE_VIEW and includes that mobile number. Adding and editing a connector are also stored, including the mobile number.

## India DPDP core controls
- CSV upload and Add Single Number require a purpose notice and a stored consent row before customer name, mobile, and company are saved.
- Settings includes a Data Protection page for Supervisor, Back Office, Manager, Admin, and Super Admin. They can complete access, correction, and erasure requests. Admin and Super Admin save the grievance contact. Erasure blanks those customer fields and registers the mobile on the Do Not Call list. The same roles can file those requests from the Android app under Settings. The API is `GET /api/v1/telecaller/data-protection` and `POST /api/v1/telecaller/data-protection/requests`.

## Completed Fix (2026-12-14): Admin lead list was scoped to one assignee
- A company Admin now sees every lead in that company on the sales sheet, login sheet, reports, and mobile lead list. The list no longer drops leads assigned to the system account or to staff outside a broken admin-id link.
- The leads page opens on All Time. This Month remains available as a period pill. Officers still see only their own leads.

## Completed Fix (2026-12-14): Lead period filter and date formats
- Sales and login sheets, reports, and the mobile lead list now use one period date: the later of a real login date and the created time, except Login Queue rows which stay on the queue timestamp. A lead added or copied this month stays in This Month even when the copied login date is older, and `0000-00-00` login dates no longer hide the row.
- `normalizeLeadDate()` and `normalizeFollowupDate()` accept CRM `Y-m-d` values and Indian day-first values (`d/m/Y`, `d-m-Y`, `d.m.Y`) from the mobile app. Custom ranges no longer collapse an unparsed day-first date to 1 Jan 1970.
- The Android add-lead login date is a calendar picker. The field shows `DD/MM/YYYY` and the request sends `yyyy-MM-dd`.
- The daily schema repair clears impossible lead login dates and queue timestamps for every company on the next login.

## Role and Permission Hub

Authenticated web requests refresh the session name, role and team from the active user record. Permission checks load role grants and individual overrides together once per request and deny access if the lookup fails.

Super Admin can configure the ordinary Admin baseline. User overrides support inherit, allow and deny per capability. Hub changes run in a transaction. Deleting a custom feature removes its role and user grants.

## Tenant installation schema and workspace cleanup

The Hostinger tenant installer includes the user profile fields and calling database, lead locking and rework metadata, Leads Customizer tables and workflow indexes. Login repair preserves the Main unique mobile index used by import and transfer operations. The daily repair catalog covers the second additional-information field, custom-field JSON and the calling database enum. Fresh installation and upgrade were compared in isolated MariaDB databases across 40 tables and both notification triggers.

The remaining workspace tests cover login and daily schema repair and nullable columns. Older test paths below describe historical validation runs.

## Completed Fix (2026-12-11): Lead Activity tab completeness, history sync & 409 fix
- `modules/leads/lead_queue_service.php`: Removed the copy-pasted undefined `$overrides` duplicate check from `updateLeadSalesStage()`, `pushLeadToLoginQueue()`, `sendLeadToRework()`, `pushLeadToBankLogin()`, and `updateLeadCaseStatus()` (which previously caused HTTP `409` on any lead with `cust_id > 0 || MOBILE !== ''`); `createLeadFromPayload()` also writes initial `remarks` to `lead_notes`.
- `modules/leads/lead_editor.php`: Expanded **Activity, notes & calls** (`#lvSectionActivity`) to walk clone lineage (`parent_lead_id` and child clones) for Team Notes and Follow-up Tasks; fixed Customer Calling Journey (`call_logs`) to avoid `TEMP`/`0` ID collisions and match `MAIN`/`TEMP` calls by `client_contact_id`, `source='MAIN'` `record_id`, and normalized mobile; added inline **Schedule Follow-up** UI (`lead_followup_add.php`); and added an **Audit & Stage History** subsection rendering full `stage_dates`, `lead_assignments`, and `activity_log` events.
- `modules/leads/lead_update.php` & `modules/leads/php_scripts/lead_followup_done.php`: Preserved `next_followup_at` when omitted from inline sheet edits, recorded `remarks` updates into `lead_notes` and `assigned_to` changes into `lead_assignments`, and populated `completed_at`/`completed_by` when marking follow-ups done (including contact-level follow-ups).
- `modules/leads/php_scripts/lead_pipeline_ajax.php`, `modules/database/data_management_temporary.php`, `modules/logs/call_history_data.php`: Added `addLeadAuditNote()` on Kanban stage moves, migrated `call_logs` (`record_id`, `client_contact_id`, `source='MAIN'`) on both `transfer_selected` and `transfer_all`, and joined `leads_table` via `COALESCE(cl.lead_id, ...)` in call history.
- `php_scripts/api_auth.php` & `api/v1/telecaller/index.php`: Synced call notes into `lead_notes` in `syncCallToLeadsAndPipeline()`, added `GET/POST /leads/{id}/notes`, deduplicated `/leads/{id}/stage` follow-ups via `ensureOpenLeadFollowupIfDateProvided()`, logged `lead_id` on `POST /leads` and `PUT/POST /leads/{id}`, and aligned `DELETE /leads/{id}` cleanup and daily delete count check.

## Web and Android notifications
- The navbar bell and Workspace Notifications use one tenant inbox. Lead triggers enqueue successful stage and assignment changes. Profile and follow-up reminders are reconciled on authenticated reads. Urgent announcements support acknowledgement and defer-until-tomorrow.
- Android uses the bearer-authenticated telecaller/notifications and telecaller/notifications/action endpoints while foregrounded. Web and mobile share read, archive and acknowledgement state.
- Web and API login, notification access, and the scheduled worker automatically check each tenant against `database/notifications.sql` and restore missing notification tables, columns, indexes and lead triggers. Concurrent repairs use a database-specific advisory lock. Configure `php scripts/notification_worker.php COMPANY_CODE` every five minutes per active tenant for scheduled alerts. The optional `--install` flag runs schema repair alone. The job evaluates full-day dial and lead targets after 18:00 IST. Exhaustion requires both poor performance and no callable numbers, and is restricted to Admins with database access. The local Incredit worker uses Windows Task Scheduler.


## Login Queue visibility
- While a lead is in Login Queue, its queue-entry timestamp determines its period and displayed sheet date. The sheet supports tenants with and without the legacy login_submitted_at column.

## Back Office administration
- The User Directory stores role name and ID together and commits user details and Back Office manager assignments in one transaction. Clearing all selected managers clears the primary manager.
- Back Office accounts stay outside operational teams. Only the owning branch Admin can change their role, manager access, or individual permissions. The shared Back Office permission baseline is read-only in Access Control.
- A Back Office user can change the lead owner while editing, but only to a person in that Back Office hierarchy. The transfer is stored in the activity log with the previous owner and the new owner.
- Role changes into or out of Back Office in the hub clear the old manager, supervisor, team and Back Office grants. Saving the same role preserves branch assignments. Sales and login sheet permission seeding preserves existing grant values.

## Shared CRM typography and stage timeline
- The CRM interface uses Poppins. Expanded lead cards in both sheets use a connected timeline with a status pill, stage date, and earlier visits for repeated stages.

## Stage-specific required fields
- Configure system and custom fields in Leads Customizer under Sheet & Form Columns. Add and Edit Lead validate configured requirements for the destination sales or login stage, in addition to built-in requirements. The stage list is stored in lead_custom_columns.required_stages.

## Shared loan types and promo codes (2026-12-10)
- Leads Customizer keeps Loan Types under Dropdown Lists and provides a dedicated Promo Codes tab editable by Managers, Admins and Super Admins. Both lists use the tenant lead dropdown catalog and its active options are returned in telecaller metadata. Existing lead text is retained when an option is renamed, disabled or deleted.

## Lead editor (2026-12-10)
- Sales and login sheets open the shared lead editor in a modal. Legacy lead_view links open the modal by ID or in create mode. The editor includes workflow, customer, bank, notes, custom fields and activity.
- The lead editor requires a loan type and promo code. New loan type selections come from active Lead Settings options. Existing lead types can be retained. Promo codes support presets and custom text.
- Bank Login requires company name, net salary, salary account, DSA name, BT details, loan amount, tenure, loan type, bank name, application ID, RM name and valid login mode. The editor uses one Bank Name field and synchronizes both legacy bank columns on save. Earlier sales stages retain their existing requirements.

## Completed Fix (2026-12-16): Add-lead activity log no longer aborts create
- Creating a lead from the sheet modal failed with `mysqli_stmt_bind_param(): Argument #1 ($statement) must be of type mysqli_stmt, false given` when the activity-log insert could not be prepared. `logActivity()` now skips a failed prepare instead of throwing, and the lead is committed before the log is written.

## Completed Fix (2026-12-23): Upload CSV full visual & UX refresh (Option C)
- `modules/database/upload_data.php` (presentation/JS only; no backend PHP, SQL, CSRF, consent, batching, or duplicate-decision payload changes): added `[data-bs-theme="dark"]` color token overrides for the page and modals, compact single-line mobile stepper, Dry-Run Simulation visual mode and dynamic CTA label, context banners for all 3 target databases, smart CSV preview with client-side header-mapping pills, `All`/`Valid`/`Invalid` filter chips, normalization diffs, and sticky `#`/`Name` columns, stacked outcome distribution bar with metric pulses and live ETA/throughput, filterable/searchable/copyable/exportable activity logs, wider `modal-lg` duplicate review table with search and bulk actions, 4-stat post-import completion view with direct Staging/Main DB links, clickable readiness strip with inline CTA hint, full-page drag-and-drop overlay, `beforeunload` guard while uploading, and Cold Storage & Archive moved into a collapsed full-width bottom bar.

## Completed Fix (2026-12-09): Upload CSV page UX refresh
- `modules/database/upload_data.php`: Sticky import summary column on desktop, fixed step-4 completion bug, readiness checklist before import, mobile sticky **Start Import** bar, quick links to Staging/Main/single-number pages, keyboard-accessible dropzone and destination cards, toast-based validation feedback, example CSV layout moved into Instructions (removed duplicate card).

## Completed Fix (2026-12-09): UI/UX polish (tables, modals, mobile filters, toasts)
- `assets/css/app-theme.css`: DataTables “dark card” chrome is scoped to `[data-bs-theme="dark"]` so Activity Log and other light pages stay readable; modals allow overflowing dropdowns; sidebar count badges use light-theme contrast; mobile topbar exposes a search icon; lead sticky save bar leaves room above the footer.
- `php_scripts/topbar.php` + `php_scripts/footer.php`: Mobile search button opens Omni-Search; shared `crmShowToast()` stacks toast notifications.
- `modules/leads/lead_sheet.php`: Filter rows wrap on tablet; period/queue pills scroll horizontally on phones; column menu and quick-edit modal match light UI.
- `modules/leads/lead_view.php`: AJAX errors use toasts instead of blocking `alert()`.
- `assets/css/dashboard-premium.css`: Dashboard can scroll horizontally on narrow screens instead of clipping KPI rows.

## Completed Fix (2026-12-09): Lead delete for Supervisor and above
- Sales Leads, Login Entry Sheet, and lead view show a **Delete** action for Back Office, Supervisor, Manager, Admin, and Super Admin (`canDeleteLeadsByRole()`). Officers do not see it. The button opens a confirmation dialog before `modules/leads/php_scripts/lead_delete.php` removes the lead.
- The delete is written to `activity_log` with the customer name, stage, and the actor's name.
- `php_scripts/activity_log.php`: `actor_name` is stored on every activity row. Super Admin log text that still says `System Auto`, `System Admin`, or `System Administrator` is rewritten to the current Super Admin name, and that name is stored on the row. The rewrite runs again if the Super Admin account is renamed. Activity log page and its data endpoint use `activityLogUserNameExpr()`.

## Completed Fix (2026-12-09): Daily login schema self-heal
- Audit of both tenant databases found the same class of strict-mode failures: `activity_log.ACTION_TYPE` is a short ENUM, so `LEAD_ACCESS` (and other action names) insert as `Data truncated for column 'ACTION_TYPE'`. `callnow_incredit_v2.leads_table.lead_stage_new` is missing `REWORK`. Nullable workflow columns (`rework_stage`, lock fields, team ids, `BATCH_ASSIGNED_AT`, profile pictures, trial dates) are registered so a later `NOT NULL` definition is repaired before the next write.
- `php_scripts/schema_null_heal.php`: `crmDailyNullableCatalog()`, `crmDailyEnumAlignCatalog()`, `crmDailyRetypeCatalog()`, `crmRunSchemaNullHeal()`, and `ensureDailySchemaNullHeal()`. Marker `app_settings.schema_null_heal_day` stores `Y-m-d`. The heal runs once per tenant per day.
- Called after a successful password check for any user from `index.php` and `api/v1/auth/index.php`.
- `database/hostinger_schema.sql`: new tenants get `lead_stage_new` (including `REWORK`), nullable `login_case_status`, and `login_mode` with `''` and `EXPRESS`.
- Documented in `README.md` (Self-healing NULL columns) and `AGENTS.md`. Checked by `tests/test_daily_schema_null_heal.php`.

## Completed Fix (2026-12-09): Permanent NULL-column self-heal
- `php_scripts/schema_null_heal.php`: `crmHealColumnAllowsNull()`, `crmHealNullableColumns()`, `crmHealFromStatementError()`, and `crmExecPreparedHeal()` repair `Column '…' cannot be null`, missing defaults, unknown columns, and truncated values. A `NOT NULL` column is altered to `NULL` using its current type (ENUM members such as `''` are kept). Blank values are cleared only after the column accepts `NULL`. Primary keys, auto-increment columns, and `ON UPDATE` timestamps are skipped. Loaded from `config.php` on every request.
- `modules/leads/lead_common.php`: `leadNullableColumnSpecs()`, `healLeadNullableColumns()`, `healLeadSchemaOnError()`, and `execLeadStatement()`. `ensureLeadModuleSchema()` runs the nullable heal before the one-time schema marker, so a finished marker cannot leave `rework_stage` as `NOT NULL`.
- `modules/leads/lead_queue_service.php` and `modules/leads/php_scripts/lead_pipeline_ajax.php`: lead stage, Login Queue push, rework, bank login, case status, and clone writes use `execLeadStatement()` (heal once, then retry).
- `database/hostinger_schema.sql`: `rework_stage` and `login_status` are `NULL DEFAULT NULL` for new tenant databases.
- Documented in `README.md` (Self-healing NULL columns) and `AGENTS.md`.

## Completed Fix (2026-12-09): Self-healing nullable lead workflow columns
- Superseded by the permanent NULL-column self-heal above. The first version registered the same workflow columns, but it could skip healing after marker `lead_module_schema_ready_20261209_nullable_heal` and it tried to write `NULL` before `MODIFY COLUMN`.

## Completed Fix (2026-12-09): Strict-mode ENUM empty-string fix on lead create/update
- `modules/leads/lead_queue_service.php`, `modules/leads/lead_update.php`, `api/v1/telecaller/index.php`: `crmEnableStrictMode()` (`STRICT_TRANS_TABLES`) rejected `''` (empty string) for nullable ENUM columns (`login_mode`, `login_status`, `rework_stage`), causing `INSERT`/`UPDATE` into `leads` to fail while `api/v1/telecaller/index.php` (`POST /leads`) still returned HTTP 201 `"Lead created successfully"` after inserting only into `main_database`/`temporary_database`. Normalized empty ENUM values to `null` across all three files and made `POST /leads` return HTTP 500 if `$lStmt`/`$lUpd` prepare or execute fails.

## Completed Fix (2026-12-09): Sales Leads sales-only stages, edit scoping & Send to Login button
- `modules/leads/lead_sheet.php`: When `$isSalesMode` is true (`sales_leads.php`), the card **View** progress rail shows only Sales stages (`NEW`, `FOLLOWUP`, `DOC_PICKUP`, plus `REWORK`/`REJECT` when active); `#sheetQuickEditModal` hides `Login / case status` and `Login status` (preserving hidden values); and the expand panel footer renders a **Send to Login** (`push_to_login_queue`) button stacked above **Edit** once a lead reaches `DOC_PICKUP` (or `REWORK`).
- `modules/leads/lead_view.php`, `modules/leads/lead_update.php`: Opening a lead with `?mode=sales` (linked from Sales Leads cards) scopes the workflow stepper and stage form to Sales stages only (hiding `Login / Case Status` and `Login Status`) and preserves `mode=sales` across saves.

## Completed Fix (2026-12-09): Lead stage date history persistence & display
- `modules/leads/lead_common.php`: Added `stage_dates` (`LONGTEXT NULL`) to `leads` in `ensureLeadModuleSchema()` with one-time backfill from `created_at`, `pushed_to_login_at`, and `updated_at` (schema marker `lead_module_schema_ready_20261209_stage_dates`); added `resolveLeadActiveStageKey()`, `decodeLeadStageDates()`, and `appendLeadStageDate()`.
- `modules/leads/lead_queue_service.php`, `modules/leads/lead_update.php`, `modules/leads/php_scripts/lead_pipeline_ajax.php`, `api/v1/telecaller/index.php`: All lead creation, cloning, and stage transition paths append `{at, by}` entries per stage key to `stage_dates` without overwriting prior visits.
- `modules/leads/lead_sheet_service.php`, `modules/leads/lead_sheet.php`, `modules/leads/lead_view.php`: `stage_dates` is decoded into row payloads and rendered as stacked chronological dates below each stage in both the card **View** (eye) expand panel and the `lead_view.php` workflow stepper.

## Completed Fix (2026-12-09): Admin multi-manager visibility & Manager filter Admin exclusion
- `php_scripts/hierarchy_engine.php`: `getAdminAssignedManagerIds()` now includes Managers linked via `users.admin_id`, `teams.admin_id` (`t.MANAGER_ID`), or `teams.admin_id` (`ut.ID = u.TEAM_ID`) when `u.admin_id` is unset; `getAuthorizedUserIds()` for `Admin` includes all `getAdminAssignedManagerIds()` and their `manager_id` subordinates.
- `php_scripts/reporting_engine.php`: `getAdminPerformanceRows()` now returns the Admin and all of their assigned Managers (using Manager-scoped team/user rollups instead of Admin-only `admin_id` lookups), and `getEmployeePerformanceRows()` excludes `Admin` for Manager/Supervisor/Officer actors.
- `modules/users/users_view.php`, `modules/users/users_add.php`, `modules/settings/permissions_manager.php`: Admin Manager lists now use `getAdminAssignedManagerIds()`; `users_view.php` manager filter matches `u.manager_id`, `t.MANAGER_ID`, or `u.ID`; `users_view.php` and `modules/users/teams_dashboard.php` restrict the Admin filter/owner dropdowns to Super Admin only so Managers/Supervisors never see Admin names.
- `modules/logs/Reports.php`, `modules/logs/manage_activity.php`, `modules/leads/lead_common.php`, `modules/leads/leads_reports.php`: `Reports.php` Manager filter uses `getAuthorizedUserIds(..., 'Manager')` and excludes Admins from Manager supervisor dropdowns; `manage_activity.php` and `getLeadAssignableTBL_USERS()` exclude `Admin` for Manager/Supervisor/Back Office; `leads_reports.php` exposes a `Manager` multi-select filter for Super Admin and Admin via `getLeadAuthorizedManagerOptions()`.

## Completed Fix (2026-12-09): Login schema heal
- `php_scripts/login_schema_heal.php`: `ensureLoginSchemaHeal()` runs once per tenant after a successful web or API login. Marker `login_schema_heal_20261209` in `app_settings`. Widens `api_tokens.token` to `VARCHAR(128)` when shorter, deactivates `sha256:` tokens whose stored length is not 71, backfills `users.role_id` from `roles.role_name`, adds `leads_table.idx_leads_mobile` when `MOBILE` is unindexed, switches `activity_log_ibfk_1` from `ON DELETE CASCADE` to `ON DELETE RESTRICT`, and drops non-unique redundant indexes where present: `main_database.idx_mobile`, `main_database.idx_user`, the same two on `main_database_archive`, `temporary_database.idx_cust_mobile`, `idx_temp_mobile`, `idx_dial_status`, `users.idx_login_id`, `api_tokens.idx_token`, `call_logs.idx_user_id`, and `leads_table.idx_assigned_to`.
- `crmEnableStrictMode()` sets `STRICT_TRANS_TABLES` on the session from `getTenantConnection()` and the audit connect path.
- Called from `index.php` and `api/v1/auth/index.php` only after the password is accepted. A failed statement is logged and the marker stays unset.

## Completed Fix (2026-12-08): Leads reports filter dropdowns outside card clip
- Report **Quick Options** stay in a small card; **date/bank/team/officer/type** filters sit in a full-width `.lr-filter-open` strip with `overflow: visible`. Multi-select menus portal to `document.body` with fixed positioning so search and checklists are not cut off by horizontal scroll. Touched `modules/leads/leads_reports.php`.

## Completed Fix (2026-12-08): Leads reports filter toolbar alignment
- Leads Analytics toolbar: report tabs on a dedicated row; date + multi-select filters on one row; Apply / Reset / export grouped in `.lr-filter-actions` (no orphaned Reset or stacked export buttons). Touched `modules/leads/leads_reports.php`.

## Completed Fix (2026-12-08): Lead sheet edit modal UX + parity with lead view
- `sheetQuickEditModal` on Login/Sales sheets: tabbed layout (stage, customer, bank, notes, custom), purple header, fields aligned with `lead_view.php` (assignment, follow-up, login status, target + sanction bank, etc.). Expand-panel **Edit** opens this modal instead of navigating away. Row payload includes `next_followup_at` and `login_status`. Touched `modules/leads/lead_sheet.php`, `modules/leads/lead_sheet_service.php`.

## Completed Fix (2026-12-08): Lead view page UX refresh
- `lead_view.php` uses compact form density (`.lv-form-compact`), color-coded section cards with jump navigation, tinted quick-fact chips, an improved workflow stepper, collapsed-by-default activity panel, and a slimmer stage block (legacy pipeline as hint instead of a full row). Styles in `assets/css/leads-natural.css`.

## Completed Fix (2026-12-08): Lead card expand view (stage rail + details)
- On Login Entry Sheet and Sales Leads, the card **View** (eye) button toggles an in-place panel under the lead: horizontal workflow stepper from `LEAD_EXPAND_STEPS` (sales stages + login case statuses), read-only three-column detail grid from existing row payload, and **Edit** linking to `lead_view.php?id=…`. Accordion behavior (one open at a time); panel re-renders after card refresh if the lead is still on the page. Customer name link still opens full lead view.
- Touched `modules/leads/lead_sheet.php` only (PHP step JSON, scoped CSS, JS render/toggle).

## Completed Fix (2026-12-08): Lead card alternating styling
- Login and sales lead cards use alternating row tints plus a light status-accent wash so the list is easier to scan.
- Touched `modules/leads/lead_sheet.php`.

## Completed Fix (2026-12-08): Sidebar elevation
- Sidebar border uses a soft translucent stroke and layered shadow so the rail reads elevated without a heavy outline.
- Touched `assets/css/app-theme.css`.

## Completed Fix (2026-12-08): Main column gutter
- The main shell sits in its own rounded panel with margin on all sides so the topbar and page cards no longer line up flush with the sidebar border.
- Touched `assets/css/app-theme.css`.

## Completed Fix (2026-12-08): Sidebar brand animation and chrome
- Default brand mark uses an animated ringing-phone SVG; the rail has a dark rounded border, inset gap, and gradient dividers between menu groups.
- Touched `php_scripts/sidebar.php` and `assets/css/app-theme.css`.

## Completed Fix (2026-12-08): Light sidebar
- The navigation rail is white, with colored icons, sentence-case labels, a gray fill on the open group, and a mint fill on the current page. Menu targets and the collapse behavior are unchanged.
- Touched `assets/css/app-theme.css` and `php_scripts/sidebar.php`.

## Completed Fix (2026-12-08): Sidebar text contrast
- Sidebar section labels and links use 12px/13.5px white text at weight 700–800 so they stay readable on the dark rail. Icons and the footer logout label are brighter as well.
- Touched `assets/css/app-theme.css`.

## Completed Fix (2026-12-08): Remaining date filters
- Shared filter bars (call history, activity log, performance reports, main database) put the date controls on the same 34px row as the other filters and Apply/Reset. Custom from/to dates stay inline. Field names, ids, and submit handlers are unchanged.
- Touched `assets/css/app-theme.css`, `modules/logs/Reports.php`, `modules/leads/leads_dashboard.php`, and `modules/leads/lead_sheet.php`.

## Completed Fix (2026-12-08): Leads reports filter bar
- The reports toolbar is two rows: the view switcher on the first, and the date, bank, team, officer, type, Apply, Reset, and export buttons on one aligned row. Field names and the tab handler are unchanged.
- Touched `modules/leads/leads_reports.php`.

## Completed Fix (2026-12-08): Leads card list and Plus Jakarta Sans
- Sales Leads and Login Entry Sheet cards use a white row with a status rail, pastel status chip, loan amount, bank channel, and remarks. The app typeface is Plus Jakarta Sans.
- Touched `modules/leads/lead_sheet.php`, `assets/css/app-theme.css`, `php_scripts/header.php`, and the sign-in pages.

## Completed Fix (2026-12-08): Calling batch repeats
- New Batch releases every active batch for that telecaller, including a prefetched one, and the following claim asks for a new allocation instead of replaying reserved rows. P2 and P3 stay out of that agent's queue for 24 hours after a reservation, and for 4 hours after anyone dials the number. Those cards are labelled Retry. A dial increments `CALL_COUNT` once, when the call lock starts.
- Touched `php_scripts/lead_distribution_engine.php`, `api/v1/telecaller/index.php`, and `api/v1/telecaller/submit_call.php`. Saving an outcome no longer adds a second `CALL_COUNT`. The Android calling desk sends `fresh` on that claim and no longer auto-saves a default Ringing outcome when the batch is released.

## Completed Fix (2026-12-08): Lead KPI Cards
- Login and sales sheet cards show the stage loan amount in bold above the lead count. Both figures use the same date-scoped summary as the selected period. Matching pastel cards on the leads dashboard, lead reports, and other metric strips use the same left accent and type scale.
- Touched `modules/leads/lead_sheet.php`, `modules/leads/lead_sheet_service.php`, `modules/leads/leads_reports.php`, `assets/css/leads-natural.css`, `assets/css/app-theme.css`.

## Completed Fix (2026-12-08): Database Toolbar Layout
- Main and temporary database workbars (`.dm-workbar`) put the date controls on the same row as search, status, and page size, and quiet the refresh/export buttons so Assign, Transfer, and Delete stay readable. Control ids and handlers are unchanged.

## Completed Fix (2026-12-08): Filter Control UX
- Filter choice buttons (period pills, queue tabs, report quick options, pivot metrics) now sit in a single segmented track: 32px hit area, no per-option icon, flat selected state. Facet dropdowns that have a selection stay a tinted control instead of turning into another selected tab. Apply, Filter, Search, and Reset inside filter bars share one 34px action size. Query parameters, persistence, and click handlers are unchanged.
- Touched `assets/css/app-theme.css`, `modules/leads/lead_sheet.php`, `modules/leads/leads_reports.php`. Shared `.crm-filter-*` bars (reports, call history, activity, main database) and the leads dashboard date form pick up the same action-button sizing.

## Completed Fix (2026-12-08): Leads & Pipeline Card-Based UI, 80%-Scale Density & Mobile Optimization
- **`assets/css/app-theme.css`**: Scaled global layout tokens to ~80% zoom density at 100% browser zoom (`--sidebar-width: 218px`, `--sidebar-width-collapsed: 64px`, `--topbar-height: 52px`, `html, body { font-size: 12px; }`, tighter `.app-content` padding) and added mobile-viewport rules (`<=767.98px`) for module headers, topbar, cards, and modals.
- **`modules/leads/lead_sheet.php`** (also backing `sales_leads.php`): Replaced the `#leadSheetTable` DataTable with a single-column stacked card layout (`#leadCardsList`, `.ls-lead-card`) with alternating card backgrounds (`#ffffff` / `#f6f4ff` in light mode; `#151b28` / `#1c2235` in dark mode), compact action buttons positioned at the end of each card (`.ls-card-actions`), removed `APP #`/`LD-` code badges, streamlined the filter bar (removed redundant Date dropdown in favor of Period pills + custom date inputs, single-line Search + Reset row, horizontal-scrollable mobile pills, 2-column mobile filter dropdowns), and pagination capped at 50 leads per page (`10`, `25`, `50`). No backend or internal logic modified.

## Completed Fix (2026-12-08): Standardized 2x2 Filter Grid Architecture & Global State Persistence
- **Grid Architecture (`assets/css/app-theme.css`)**: Added `.crm-filter-card`, `.crm-filter-shell` (Column 1 dedicated to Date, Column 2+ for Quick Options + Filters), `.crm-quick-options-box`, `.crm-filters-box`, and `.crm-filter-2x2` (2x2 grid for subsequent filter controls), applied across `lead_sheet.php`, `leads_reports.php`, `call_history.php`, `manage_activity.php`, `Reports.php`, and `data_management_main.php`.
- **Global Per-User Filter Persistence (`php_scripts/filter_helpers.php`, `php_scripts/filter_state_ajax.php`)**: Promoted `user_page_filters` helpers (`resolvePersistedGetFilters()`, `getUserPageFilterPreference()`, `saveUserPageFilterPreference()`, `clearUserPageFilterPreference()`) into `auth.php` so all filter selections (including Quick Option tabs) persist across page reloads and re-logins.
- **Validation**: Verified via `tests/test_filter_architecture.php` and `tests/test_lead_data_isolation.php` (all assertions pass).

## Completed Fix (2026-12-08): Primary Date Filter Hierarchy & Login Sheet Quick Filters
- **Primary Date Filter Hierarchy**: Positioned the Date filter at the top as the primary parent filter with all subsequent filters below it across `modules/leads/lead_sheet.php` (above Queue Tabs & secondary filter bar), `modules/leads/leads_reports.php`, `modules/logs/call_history.php`, `modules/logs/manage_activity.php`, and `modules/database/data_management_main.php`.
- **Login Entry Sheet Quick Filters**: Added `Sanctioned` (`sanctioned`) and `Hold (A.B.N.D)` (`hold_abnd`) quick filter tabs after `Rejected` in `modules/leads/lead_sheet.php` and `modules/leads/lead_sheet_service.php`.

## Completed Fix (2026-12-08): Strict Lead & Hierarchy Data Isolation Audit
- **Root Causes Resolved**:
  - `modules/leads/lead_common.php`: Removed `userBelongsToTeam()` and `inLeadManagerChain()` bypasses in `canViewLead()` and `canEditLead()` (which previously allowed team-mate Officers to view/edit each other's leads and returned `true` when `getAccessibleUserIds()` was empty); added `getLeadAuthorizedTeamOptions()`; enforced server-side intersection of `officer_id`/`assigned_to` and `team_id` in `appendLeadMultiFilterClauses()`.
  - `modules/leads/lead_sheet.php` & `modules/leads/leads_reports.php`: Replaced unscoped `SELECT ... FROM TBL_TEAMS` filter dropdowns with `getLeadAuthorizedTeamOptions($link)`.
  - `modules/leads/leads_reports_service.php`: Added server-side validation of `manager_id` filters in `buildLeadsReportWhere()`.
  - `php_scripts/hierarchy_engine.php`: Scoped `getAdminManagedTeamIds()` so teams owned by another Admin cannot be pulled in; excluded peer Supervisors in `getSupervisorAssignedOfficerIds()`; added `Back Office` support to `getAuthorizedTeamIds()`; enforced `1 = 0` for unassigned Back Office in `getHierarchyUserFilterSQL()` / `getHierarchyLeadFilterSQL()`; removed hardcoded `bo.ROLE = 'Back Office'` in `getBackOfficeManagerIds()`.
  - `modules/leads/php_scripts/lead_assign.php`, `lead_delete.php`, `lead_ajax_check_mobile.php`: Enforced `getAuthorizedTeamIds()` on team assignment, `canViewLead()`/`canEditLead()` on deletion, and `getHierarchyContactFilterSQL()` on mobile duplicate PII lookup.
  - `tests/test_lead_data_isolation.php`: Added automated transaction-rolled-back hierarchy & isolation test suite (all assertions pass).

## Completed Fix (2026-12-07): RBAC Authorization Boundaries & Back Office Branch-Only Lead Assignment
- **`php_scripts/auth.php`**: Defined `ROLE_SUPER_ADMIN`, `ROLE_ADMIN`, `ROLE_MANAGER`, `ROLE_SUPERVISOR`, `ROLE_BACK_OFFICE`, `ROLE_OFFICER` constants; updated `can()` so only `ROLE_SUPER_ADMIN` / `USER_ID === 1` short-circuits while `ROLE_ADMIN` respects `role_permissions` and `user_permissions`; removed unreachable dead code in `getAccessibleUserIds()`.
- **`php_scripts/hierarchy_engine.php`**: Replaced `@`-suppressed typo-healing `UPDATE`s with `UPDATE IGNORE` + `DELETE` + verification log, added idempotent `Admin` baseline permission backfill (`INSERT IGNORE`) to prevent Admin lockouts, excluded `$superAdminIds` from the Super Admin branch in `getAuthorizedUserIds()`, and allowed `Back Office` target assignment for `Admin` in `canActorAssignRole()`.
- **`modules/users/users_add.php`**: Used role constants in guards and updated hierarchy level comparison so cross-role level-2 edits (e.g. `Supervisor` vs `Back Office`) are not blocked by peer equality while same-role peer edits remain blocked.
- **`modules/settings/permissions_manager.php`**: Removed hardcoded `$v = ($role === 'Admin') ? 1` override so Admin role checkboxes drive DB permissions; used role constants.
- **`modules/leads/lead_common.php`**: Removed `getAllActiveNonSuperAdminUsers()` bypass in `getLeadAssignableTBL_USERS()` so Back Office can assign newly created leads strictly to active non-Super-Admin users within their allowed manager branches (`getBackOfficeManagerIds()`), returning `[]` when unassigned.

## Completed Fix (2026-12-07): Telecaller Mobile Leads API Parity
- **`api/v1/telecaller/index.php`**:
  - Added `GET /leads/reports` backed by `modules/leads/leads_reports_service.php` (`fetchLeadsReportKpisAndGrowth`, `fetchLeadsReportStageCards`, `fetchLeadsReportPivot` for `bank` and `loan_type`, `fetchLeadsReportByDimension` for `user` and `team`) and expanded `apiBuildLeadsConfigPayload()` (`/leads/config`) with `priorities` and `temperatures`.
  - Updated `POST /leads` to persist all CRM create-lead fields (`bank_name` for all roles, `loan_tenure`, `promo_code`, `bt_details`, `login_date`, `net_salary`, `salary_account`, `other_info`, `other_info_2`, `remarks`, `next_followup_at`, `lead_stage_new` across valid sales stages, plus `login_bank_name`, `bank_rm_name`, `dsa_name`, `login_mode`, `login_location`, `loan_app_no` when `canEditBankLoginFields()` is true) and added `login_date` to `GET /leads`.
  - Updated `apiBuildLeadsConfigPayload()` (`/leads/config`) to return `dropdowns` as `Map<String, List<String>>` (including `'banks' => getActiveBankNames($link)`, `'loan_type'`, `'login_mode'`) plus top-level `'banks'` and `'dropdown_items'` so the Android app consumes Settings-configured Banks and Loan Types directly.
  - Updated `GET /leads` to return `COALESCE(NULLIF(t.NAME, ''), NULLIF(t.TEAM_NAME, ''), '') AS team_name`, include `loan_app_no`, `login_mode`, `login_location`, `bank_rm_name`, `dsa_name`, `bt_details`, `loan_tenure`, `promo_code`, `updated_at`, filter `status` against `lead_stage_new` and `login_case_status`, and search across `login_bank_name`, `bank_name`, `loan_app_no`, `dsa_name`, `bank_rm_name`, and `lead_id`.
  - Updated `POST /leads/{id}/stage` to allow Officers/Telecallers to move stages on their own leads (`assigned_to` or `created_by`) while preserving `isLeadLockedFinal` protection.

## Completed Fix (2026-12-04): Leads Filters, Settings-Only Lists, Search, Team Labels & Kanban Readability
- **Default Date Filter (`This Month`)**: Updated `modules/leads/lead_sheet.php`, `lead_sheet_service.php`, `php_scripts/lead_sheet_data.php`, `php_scripts/lead_sheet_export.php`, and `php_scripts/lead_list_filter_state.php` so the default and Reset date range is `'this_month'` instead of `'all'`.
- **Settings-Only Banks & Loan Types**: Removed `SELECT DISTINCT ... FROM leads` merging in `modules/leads/lead_sheet.php` and `modules/leads/leads_reports.php` so banks come strictly from `indianBankOptions()` (Settings Bank List) and loan types come strictly from `loanTypeOptions()` (Settings Loan Types).
- **Duplicate Rework Status**: Removed the redundant `'Rework'` group/item from the Sales Stage status filter in `modules/leads/lead_sheet.php` (since `'REWORK'` is already part of `leadSalesStageOptions()`).
- **Teams Visibility & Font Colors**: Updated team queries in `lead_sheet.php`, `lead_sheet_service.php`, `leads_reports.php`, `leads_reports_service.php`, and `lead_view.php` to use `COALESCE(NULLIF(t.NAME, ''), NULLIF(t.TEAM_NAME, ''), '')`, and added explicit light/dark theme text and background colors on `.ls-ms-menu` and `.ls-ms-item` in `lead_sheet.php`.
- **Search Fix**: Fixed `php_scripts/lead_sheet_data.php` and `php_scripts/lead_sheet_export.php` where DataTables' empty `search[value]=''` masked the `q` parameter from `#lsFilterSearch`.
- **Kanban Board Readability**: Added dark toolbar background/border and dark card/badge/detail text rules for `#lsKanbanContainer` in `modules/leads/lead_sheet.php` and `[data-bs-theme="dark"] .pl-toolbar` overrides in `assets/css/app-theme.css`.

## Completed Fix (2026-12-04): Pre-Login Rework Stage, Back Office Searchable Assignment & Light Leads Reports UI
- **Pre-Login Rework Workflow & Stage**: Added `'REWORK'` to `lead_stage_new` (`ENUM('NEW','FOLLOWUP','DOC_PICKUP','REWORK','REJECT')`), `leadSalesStageOptions()`, `leadSalesStageMeta()`, and `leadCustomizerDefaultStages()` (`board = 'sales'`). Updated `sendLeadToRework()` (`lead_queue_service.php`) and `lead_pipeline_ajax.php` so sending a case to Rework clears `login_case_status = NULL` and sets `lead_stage_new = 'REWORK'`, transitioning it out of **Login Entry Sheet** (`lead_sheet.php`) back into **Sales Leads** (Pre-Login) until re-pushed to Login Queue.
- **Back Office Searchable Lead Assignment (Add Leads)**: Added `getAllActiveNonSuperAdminUsers()` in `lead_common.php` and updated `getLeadAssignableTBL_USERS()`, `canAssignLeadToUserId()`, and `canEditLeadAssignment()` to accept `$isCreateMode = true` so Back Office users can search (by name, `LOGIN_ID` username, or role) and assign new leads to any active non-Super-Admin user in `lead_view.php` and `lead_insert.php`.
- **Leads Reports Light UI**: Replaced the dark/black surfaces in `modules/leads/leads_reports.php` with a clean light/natural theme (white cards, light filter bar, pill tabs, readable light tables) and updated `leads_reports_service.php` rework counts to include `lead_stage_new = 'REWORK'`.

## Completed Fix (2026-12-04): Unified Natural Leads Visual System
- **`assets/css/leads-natural.css`**: Added a Leads-only visual layer with natural lavender, sky, sage, sand, rose, mint, and slate card surfaces; high-contrast slate typography; refined module headers; and cohesive filter/tab styling. Applied to Sales/Login Sheets, Lead View, Dashboard, and Reports while retaining dark analytical tables.

## Completed Fix (2026-12-04): Natural Metric Card Palette for Leads Reports
- **`modules/leads/leads_reports.php`**: Replaced the uniform dark KPI-card treatment with a restrained natural palette—lavender, sky, sage, sand, mint, rose, and amber—with dark slate text and accessible muted labels. The detailed comparison and reporting tables remain dark for analytical focus.

## Completed Fix (2026-12-04): Persistent Lead Filters & Compact Sticky Case Column
- **`modules/leads/lead_sheet.php`**: Sales and Login Sheet filters now persist per user in `user_page_filters` and restore after page navigation or a new login. Only the compact customer/case-name column remains sticky during horizontal table scrolling; the mobile column now scrolls normally.

## Completed Fix (2026-12-04): Back Office Activity Privacy & User-Form Manager Assignment
- **Activity Trail**: Back Office users are now server-side restricted to their own activity records in both the rendered page and DataTables endpoint; the User filter is shown as “My Activity Only.”
- **User form**: When Admin or Super Admin creates or edits a Back Office user, the form hides team and direct-supervisor assignment and offers a multiple-select Manager Branch Access control. Saving replaces the user’s manager-branch mapping; other roles retain the existing team and manager process.

## Completed Fix (2026-12-04): Back Office Multi-Manager Lead Access
- **`back_office_manager_access`**: Added self-healing tenant table for assigning each Back Office user to multiple active Manager branches within the same Admin/company branch.
- **Lead authorization**: Back Office users now view and modify all sales and login leads assigned within their selected Manager branches. An unassigned Back Office user has no branch-lead access. Lead page visits are recorded as `LEAD_ACCESS` activities.
- **Access Control**: Admin and Super Admin can configure these manager assignments in the new **Back Office Branches** tab. Saving always clears the Back Office user’s team and supervisor membership.
- **User lifecycle**: Creating, editing, or role-assigning a Back Office account clears its team membership; a creation-time primary manager may be recorded only within the same company branch.

## Completed Fix (2026-12-04): Leads Reports Dark-Card Contrast & Direct Inline Editing
- **`modules/leads/leads_reports.php`**: Strengthened report-only dark surfaces and text contrast. KPI cards and filter bar now use deep navy-black gradients; select controls force a dark, high-contrast native surface; prior-period, muted, and zero-value text use readable slate tones instead of low-contrast gray. Dark report-card bodies are explicitly filled to prevent the Bootstrap white parent surface from showing.
- **`modules/leads/lead_sheet.php`**: Removed the redundant Inline Edit action button. Clicking an eligible lead row now enters inline editing directly; action buttons and form controls remain excluded from that trigger.

## Completed Fix (2026-12-04): Dark Theme Text Color Contrast & Readability
- **`assets/css/app-theme.css`**: Added comprehensive `[data-bs-theme="dark"]` block with dark theme design tokens and overrides for all hardcoded dark text colors that would be unreadable on dark backgrounds:
  - Dark text hierarchy: `--text-primary: #F8FAFC`, `--text-secondary: #CBD5E1`, `--text-muted: #94A3B8`, `--text-disabled: #64748B`
  - Dark surface/border colors: `#0F172A`, `#1E293B`, `#334155`, `#475569` variants
  - Dark theme overrides for: tables, forms/inputs/labels, badges, status pills, alerts, cards/metric cards, modals, tabs, navigation, pagination, dropdowns, DataTables controls, report components, pipeline/kanban components, sidebar, topbar, buttons
  - No PHP logic or functional components modified — CSS/styling only
## Overview
Custom procedural PHP + MySQL telecalling CRM. No framework. ~40 files across root, `modules/`, and `php_scripts/`.

## Tech Stack
- **Backend**: PHP 8.x procedural, MySQL via `mysqli` (procedural + occasional OO), database `callnow_incredit`
- **Frontend**: Bootstrap 5.3, jQuery, DataTables, Bootstrap Icons via CDN; monochrome theme (`assets/css/app-theme.css` with light+dark tokens)
- **Auth**: Hand-rolled session-based, bcrypt (`password_hash`/`verify`), 30-min idle timeout
- **RBAC**: Permission-based. 14 system permission keys (incl. `export_db` for full database downloads) + DB-backed custom keys (`permissions` table). Roles (incl. custom) map to perms via `role_permissions`; users may have per-user overrides in `user_permissions`. `can($key)` is the sole access gate (Admin + System Admin ID=1 always pass).
- **Routing**: Direct file-based, no front controller
- **Shared chrome**: `php_scripts/header.php` + `php_scripts/footer.php`


## Completed Fix (2026-12-04): Period-over-Period Comparison Card & Filter State Persistence
- **`modules/leads/leads_dashboard.php`**: Added Period-over-Period Comparison card component with dark background theme:
  - Dark-themed card (`#0F172A` bg, `#334155` borders, `#F8FAFC` text, `#1E293B` header/table header)
  - Comparison table: Metric | Current Period | Previous Period | Delta | Growth %
  - Rows: Total Leads, Logins, Sanctioned, Disbursed Count, Disbursed Volume ₹, Rejected
  - PHP logic computes previous period (last month) metrics with delta and growth % calculations
  - Role-scoped query respects hierarchy access controls (`getAccessibleUserIds()`)
- **Filter State Persistence** (`leads_dashboard.php`):
  - `localStorage` key `callnow_leads_date_filter` saves range/from/to on every filter change and form submit
  - On page load with no URL `range` param, saved filter is restored and auto-applied
  - "Reset to This Month" button clears `localStorage` and redirects to default view
  - Default 'This Month' filter is already enforced by `getLeadDateFilterConfig()` in `lead_common.php`
  - No PHP logic or functional components modified — CSS/styling and frontend state only
### Root
| File | Purpose |
|---|---|
| `README.md` | Docs |
| `index.php` | Login page (multi-tenant routing via company code) |
| `dashboard.php` | KPI dashboard (aggregates on MAIN_DATABASE) |
| `logout.php` | Destroys session |
| `forgot-password.php` | Sends a time-limited reset link using the company and registered email or login ID |
| `profile.php` | User edits own profile/password |
| `CallNowSignUp.php` | Initial administrator setup via SETUP_KEY or authenticated Admin |

### php_scripts/
| File | Purpose |
|---|---|
| `auth.php` | Core auth bootstrap: session, timeouts, role constants, `can($key)`, `requirePermission()`, `requireAnyPermission()`, `clearRbacCache()`, `logActivity()`, `getAccessibleUserIds()`, `requireRole()` (convenience only), `getTeamFilter()` |
| `tenant.php` | Multi-tenant dynamic resolver: master DB connection, `resolveTenant()`, `getTenantConnection()`, cookie prefill setter/clearer, upload directory isolation (`getTenantUploadDir()`) |
| `tenant_provisioner.php` | Tenant provisioning engine: `provisionTenantDatabase()`, `listTenantCompanies()`, `setTenantStatus()` for multi-database management |
| `header.php` | Full HTML `<head>` (Bootstrap CSS, Bootstrap Icons, app-theme.css), sidebar, topbar, opens `<main>`; `url()` helper. Pages set `$pageTitle` before including. |
| `super_admin.php` | Super admin limit helpers: `ensureSuperAdminSchema()`, `getCurrentPlan()`, `getEffectivePlan()`, `checkUserLimit()`, `checkApiTokenLimit()`, `checkStorageLimit()`, `getLimitUsageSummary()`, `logLimitViolation()` |
| `footer.php` | Closes layout, loads Bootstrap JS bundle, theme.js, sidebar.js, APP_BASE, APP_CSRF |
| `team_auth.php` | Team-scoped helpers: `canViewAllTeams()`, `getTeamFilterSQL()`, `requireTeamAccess()` |
| `phone_helper.php` | Centralized Indian phone normalization & formatting (`normalize_indian_phone()`, `format_indian_phone()`, `is_valid_indian_mobile()`) |
| `reporting_schema.php` | Self-healing schema migrations for Call Reporting: `call_logs.lead_id`, `call_logs.client_contact_id`, `lead_followups.client_contact_id`, `contact_lead_conversions`, `reporting_targets` |
| `reporting_engine.php` | Performance engine: Client Contact metrics, Calling analytics, Lead metrics, Hourly breakdown (9:30-18:30), Dynamic user `daily_calling_limit` period targets & uncapped achievement percentages, Supervisor rollups, Admin rollups, Follow-up hub, Alerts, Rankings |
| `hierarchy_engine.php` | 5-tier organizational hierarchy isolation engine (`Super Admin` -> `Admin` -> `Manager` -> `Supervisor` -> `Officer`), self-healing schema, scoping and rollup helpers |
| `engagement_engine.php` | Telecaller Engagement & Motivation Engine: real-time XP (+5 attempt, +20 connect, +50 conversation, +100 target bonus), 5-tier Caller Mastery ranks (Bronze 🥉 to Diamond 👑), consecutive target streaks, daily rollups, and API telemetry |
| `lead_distribution_engine.php` | Lead Distribution & Concurrency Engine (v1.7): P0–P3 mutually exclusive waterfall allocation, MariaDB 10.4 advisory locking (`GET_LOCK`), active phone and exact-record uniqueness constraints, paired Main/Temporary-record lock and release synchronization, 2h batch leases, decoupled dial locks, multi-device session epoch fencing, heartbeat renewals, 90-day per-caller skipped lead exclusion, and orphan audit reconciliation |

### modules/settings/
| File | Purpose | Notes |
|---|---|---|
| `settings.php` | Settings page (gated by `manage_settings`): General + Users tabs only | Roles/Permissions moved to `permissions_manager.php` |
| `permissions_manager.php` | **Access Control** hub (gated by `manage_settings`): 4 tabs — Features (permission keys CRUD), Roles (CRUD), Role Permissions (per-role matrix), User Access (role assignment + per-user override matrix) | Uses `permissions`, `roles`, `role_permissions`, `user_permissions` tables |
| `setup_permissions.php` | Run once (CLI or Admin) to create `permissions`/`user_permissions` tables, seed 11 system keys + system-role defaults | Idempotent; guarded by `rbac_initialized` flag |
| `super_admin_panel.php` | **Super Admin Panel** (gated by `isSuperAdmin()`): 5 tabs — Overview (usage dashboard), Plans (CRUD plans for payment integration), Limits (configure user/API/storage limits), Access Control (toggle features on/off), Limit Logs | Uses `super_admin_plans`, `super_admin_account`, `super_admin_limit_logs` tables. Enforces limits in `users_add.php`, `upload_data.php`, `api_settings.php`. |

### modules/users/
| File | Purpose | Notes |
|---|---|---|
| `users_view.php` | List/filter users (Admin) | `crm-filter-inline-row` toolbar (search + status/role/team/manager/admin/package + filter/reset). Prepared, escaped, Excel export. System Admin (ID=1) and other Admin accounts are non-editable (Protected badge shown). Table enhanced with client-side DataTables (search, sort, paging, copy/csv/excel/print). |
| `users_add.php` | Add/edit user | Sectioned `.ua-user-form` layout (profile, credentials, access, limits), edit-mode hero summary, jump nav, sticky save bar, searchable hierarchy selects. Admin full; Supervisor limited to own team. Server-side guard prevents editing ID=1 or other Admin accounts. |
| `DeleteRow.php` | Legacy destructive delete | **DELETED** — SQL injection + schema corruption |
| `teams_dashboard.php` | Team CRUD + reassignment | Was missing role guard |
| `team_members.php` | Member assignment, supervisor changes | Admin/Manager only |

### modules/logs/
| File | Purpose | Notes |
|---|---|---|
| `Reports.php` | Call performance reports (gated `view_reports`) | Modern reports hub: interactive Report Navigation Directory with themed micro-icon pills & live count badges; 3-tier multi-dimensional KPI cards relocated below charts inside Overview & Trends; presets, drilldowns, Doughnut breakdown, CSV export; properly scopes `$isManager`, `$isAdmin`, `$isSupervisor`, `$isOfficer`. |
| `call_history.php` | Real-time call logs audit trail (gated `view_reports`) | Log of all dialed calls from mobile app & web CRM; status badges, duration pills, audio playback, pagination. Table enhanced with server-side DataTables (copy/csv/excel/print); JSON endpoint at `call_history_data.php`. |
| `ViewDialList.php` | Legacy per-user dial list | **DELETED** — broken schema + SQLi on dates |
| `manage_activity.php` | Activity log viewer/admin | CSRF-protected, sort whitelist. Unified `crm-filter-inline-row` filter strip (date range, user/action/table, search, apply/reset). Table enhanced with server-side DataTables (copy/csv/excel/print + reuse existing `?export=csv`); JSON endpoint at `manage_activity_data.php`. |
| `call_history_data.php` | DataTables server-side JSON for call_history.php | GET-only, read-only; reuses existing WHERE/COUNT logic + role scoping; supports `length=-1` full export. |
| `manage_activity_data.php` | DataTables server-side JSON for manage_activity.php | GET-only, read-only; reuses existing WHERE/COUNT logic + role scoping; supports `length=-1` full export. |

### modules/leads/
| File | Purpose | Notes |
|---|---|---|
| `lead_common.php` | Shared helpers + runtime schema migrations | ALTER TABLE on load (static-guarded) |
| `leads_dashboard.php` | Lead summary dashboard | Escaped, access scoped; modern horizontal welcome strip, semantic KPI metric cards |
| `lead_insert.php` | Add new lead (upserts MAIN_DATABASE) | Transaction-wrapped |
| `lead_update.php` | POST save handler | Transaction-wrapped |
| `lead_pipeline.php` | Modern premium Kanban pipeline board (8 stages) matching SaaS design | Drag & drop RBAC gated, 8 horizontal summary KPI cards, live search & multi-facet filters, custom empty states, `assets/css/pipeline-premium.css` |
| `lead_list.php` | Lead register (card SPA) | Filter state server-persisted |
| `lead_view.php` | Single lead view/edit form | Access-controlled |
| `AddEnquiry.php` | Legacy enquiry form | **DELETED** — SQLi + broken schema |

#### modules/leads/php_scripts/
| File | Purpose |
|---|---|
| `lead_pipeline_ajax.php` | Drag & Drop stage movement and per-column lazy loading/pagination |
| `lead_list_data.php` | DataTables server-side JSON (legacy grid) |
| `lead_cards_data.php` | Cards JSON for lead_list.php |
| `lead_list_filter_state.php` | Persist user filter prefs |
| `lead_ajax_check_mobile.php` | Mobile duplicate checker (prepared, improved) |

### modules/database/
| File | Purpose | Notes |
|---|---|---|
| `upload_data.php` | CSV upload + archive | Redesigned with premium enterprise SaaS UI: page-scoped CSS, database icon header, visual 4-step workflow stepper, 3 selectable target cards (Staging/Main/Both), dashed dropzone with live file-selected card, dry-run & header switches, consent guard, 2x2 color-coded metric cards, live execution progress bar, activity logs, and cold storage archival. Backend logic 100% preserved. |
| `ViewDND.php` | Permanent DND numbers list (gated `manage_database`) | Dual-database listing (queries `temporary_database` & `main_database` for 'Do Not Call'/'DND'/'DNC' and `dnd_registry`), origin badges (Main DB vs Temp DB), search, pagination, CSRF-protected. Conditional phone masking with reveal button for non-admins. Table enhanced with server-side DataTables (copy/csv/excel/print); JSON endpoint at `ViewDND_data.php`. |
| `ViewDND_data.php` | DataTables server-side JSON for ViewDND.php | GET-only, read-only; DND union (TEMP+MAIN+dnd_registry) SELECT/COUNT + search; returns permanent DND status badge (restoration disabled); supports `length=-1` full export. |
| `data_management_temporary.php` | AJAX CRUD on TEMPORARY_DATABASE | Was missing role guard; now Admin/Manager |
| `data_management_main.php` | Main DB DataTables view + bulk ops | Compact 2-tier toolbar; unified `dm-filter-row` strip (date type + range, search, status, show/reset at 34px) aligned with Temp DB. Date range filtering (`upload` vs `dialed`), debounced search, per-page selector, row click to `#editModal`, Quick Export dropdown (`Copy`, `CSV`, `Excel`), `Export Filtered CSV`, and `Export Full DB` redirect. Phone masking applied for non-admins. |
| `add_update_status.php` | Insert/Update + bulk status by ID range (Admin) | CSRF-protected |
| `add_single_number.php` | Add/Edit single customer record | Now role-guarded |

#### modules/database/maindatabase_ajax/
| File | Purpose | Notes |
|---|---|---|
| `datatable.php` | DataTables server-side JSON | Column whitelist |
| `bulk_delete.php` | Bulk delete Main DB rows | Now role-guarded (Admin) + CSRF |
| `get_total_count.php` | Returns total Main DB count | Now role-guarded |
| `export_csv.php` | Full CSV export | Gated by `export_db` (Admin and above default, RBAC managed) |
| `export_batch.php` | Batched JSON CSV export | Gated by `export_db` (Admin and above default, RBAC managed) |
| `download_bach.php` | HTML page orchestrating batch downloads | Gated by `export_db` (Admin and above default, RBAC managed) |

#### modules/database/sql/
| File | Purpose |
|---|---|
| `migrate_super_admin_limits.sql` | Migration for super admin plans, account, and limit logs tables + seed data |

## Security Fixes Applied (Priority Actions)

### 12. Strict 5-Tier Multi-Admin & Multi-Manager Hierarchy Isolation (November 2026)
- **Hierarchy Structure**:
  1. **Super Admin (Tier 1)**: Global system visibility across all Admins, Managers, Supervisors, Teams, and Telecallers.
  2. **Admin (Tier 2)**: Multiple Admins supported. Each Admin sees **strictly** their own branch (`admin_id = currentAdminId` or teams under them). Zero cross-admin visibility.
  3. **Manager (Tier 3)**: Belongs to an Admin. Manages assigned teams (`MANAGER_ID = currentUserId`). Sees **strictly** their own team members (self, assigned supervisors, assigned officers). Zero visibility into other Managers, other Managers' staff, or staff under other Admins.
  4. **Supervisor (Tier 4)**: Oversees assigned team (`SUPERVISOR_ID = currentUserId`). Sees **strictly** self and assigned officers.
  5. **Sales Officer (Tier 5)**: Strictly self-only data access.
- **Database Schema Changes**:
  - Added `admin_id INT NULL` and `KEY idx_team_admin (admin_id)` to `teams` table to partition team ownership across multiple Admins.
  - Added `manager_id INT NULL` and `KEY idx_user_manager (manager_id)` to `users` table for explicit direct Manager-to-Staff binding regardless of operational team assignment.
  - Backfilled `teams.admin_id`, `users.manager_id`, and `users.admin_id` linkages across all tenant databases.
- **Core Engine Updates**:
  - `php_scripts/hierarchy_engine.php`:
    - Fixed `getNormalizedRole('Manager')` to return `'Manager'` instead of `'Admin'`.
    - Added `teams.admin_id` and `users.manager_id` to self-healing schema validator `ensureHierarchySchema()`.
    - Added `getAdminAssignedManagerIds($link, $adminId)` helper.
    - Updated `getAuthorizedUserIds()`: Admin now gets full branch rollup (self + direct users + all staff with `manager_id` under this Admin's managers + team members). Manager gets self + all staff with `manager_id = $managerId` + team members.
    - Removed global fallbacks (`SELECT ID FROM teams` / `SELECT ID FROM users`) that leaked all company data when a manager was unassigned.
    - Updated `getSupervisorAssignedOfficerIds()`: explicitly excludes `'Manager'` to prevent supervisors from having managers listed as subordinates.
  - `php_scripts/reporting_engine.php`:
    - Updated `getEffectiveReportingScope()`: Admin scope includes all Managers + all staff under those Managers via `getAuthorizedUserIds()`. Added dedicated `manager` scope mode returning only manager's authorized team members.
    - Updated `getSupervisorPerformanceRows()`: manager sees only squads under managed teams.
    - Updated `getAdminPerformanceRows()`: restricted to Super Admin and Admin only; returns `[]` for Managers.
  - `modules/logs/Reports.php`:
    - Fixed undefined variable `$isManager` on filter controls.
    - Added Manager filter dropdown for Admin and Super Admin.
    - Scoped Teams and Supervisors dropdowns, contact filters, lead filters, and call log drilldowns to full branch rollup.
  - `modules/leads/lead_common.php`, `lead_pipeline.php`, `leads_dashboard.php`:
    - `getLeadAccessCondition()`: Scoped Admin to `assigned_to IN (getAuthorizedUserIds(...))` for full branch rollup across all managers while strictly isolating other Admins.
    - Updated `canViewLead()`, `canEditLead()`, and `getLeadAssignableTBL_USERS()`.
  - `modules/users/users_add.php` & `modules/users/users_view.php`:
    - Added dynamic role-aware assignment controls: Super Admin sees "Assign Admin" and "Assign Manager" dropdowns; Admin sees "Assign Manager" dropdown; Manager automatically assigns self as `manager_id`.
    - INSERT and UPDATE statements persist `manager_id` and `admin_id`.
    - `users_view.php` displays Manager name in tables and includes Manager filter dropdown.
  - `modules/users/teams_dashboard.php` & `modules/users/team_members.php`:
    - Gated `canViewAll` strictly to `isSuperAdmin()`.
    - Removed `u.TEAM_ID IS NULL` unassigned leak for Managers.
    - Populates `teams.admin_id` on team creation.

### 13. Strict Role Hierarchy & Data Scoping Across Entire CRM (November 2026)
- **Root Cause Resolution**:
  - `php_scripts/hierarchy_engine.php`: Fixed critical flaw in `getNormalizedRole()` where `'Supervisor'` matched `str_contains('SUPER')` before `'SUPERVISOR'`, erroneously classifying Supervisors as `Super Admin` and globally bypassing all SQL security filters.
  - Reordered checks to match `SUPERVISOR` explicitly before `SUPER ADMIN` / `SUPER`, restoring full isolation across all tiers.
  - Eliminated `!isAdmin() && !isSuperAdmin()` bypasses across `call_history.php`, `call_history_data.php`, `manage_activity.php`, `manage_activity_data.php`, `lead_view.php`, `lead_update.php`, `lead_pipeline_ajax.php`, `data_management_main.php`, and `data_management_temporary.php`, ensuring multi-Admin isolation so Admins are strictly scoped to their own branches.
- **Modules Hardened & Scoped**:
  - `modules/logs/Reports.php`: Scoped Teams, Supervisors, and Managers dropdowns to authorized branch/squad; gated comprehensive CSV/Excel export behind `can('export_data')`.
  - `php_scripts/reporting_engine.php`: `getAdminPerformanceRows()` strictly returns `[]` for Supervisors and Managers; `getSupervisorPerformanceRows()` strictly returns squad rollup for Supervisors.
  - `modules/logs/call_history.php` & `call_history_data.php`: Scoped user filter to `getAccessibleUserIds()` for all non-superadmins; scoped total count query; gated DataTables CSV/Excel export behind `can('export_data')`.
  - `modules/logs/manage_activity.php` & `manage_activity_data.php`: Scoped user filters and total count queries; gated CSV/Excel exports behind `can('export_data')`.
  - `modules/leads/lead_pipeline.php` & `lead_pipeline_ajax.php`: Applied strict `assigned_to IN (getAccessibleUserIds())` filter across card movement and lazy-load queries for all non-superadmins.
  - `modules/leads/lead_view.php`, `lead_update.php`, `lead_delete.php`: Enforced target user access verification for viewing, updating, and deleting leads.
  - `modules/users/users_view.php`: Scoped action buttons so Supervisors cannot edit higher-tier users (Managers, Admins, Super Admins); only allows editing subordinate staff.
  - `modules/users/users_add.php`: Enforced `canUserAccessTargetUser()` on edits; constrained role choices and team selections to caller's hierarchical scope.
  - `modules/users/teams_dashboard.php`: Restricted team creation, editing, and deletion to `canManageTeams()` (Super Admin, Admin, Manager); Supervisors have clean read-only squad view. Server-side guard rejects unauthorized POST mutations.
  - `modules/users/team_members.php`: Restricted supervisor assignment and member transfers to `canManageTeams()`; Supervisors have read-only view of their squad roster.
  - `modules/settings/permissions_manager.php`: Restricted page access to `manage_settings` (Super Admin and Admin); scoped User Overrides tab to Admin's branch staff; guarded role and user assignment mutations from unauthorized escalation.
  - `php_scripts/permissions.php`: Removed `* => 1` wildcard default from Manager; assigned explicit permissions and set `manage_settings = 0` for non-Admins.
  - `modules/database/maindatabase_ajax/datatable.php`: Applied `getHierarchyContactFilterSQL()` across Main DB DataTables queries so records match the user's authorized contacts.

### 1. Deleted legacy files
- `modules/users/DeleteRow.php` — SQL injection + destructive schema ops
- `modules/leads/AddEnquiry.php` — SQLi via $mobile + broken schema
- `modules/logs/ViewDialList.php` — broken schema + SQLi on dates
- `php_scripts/lead_ajax_check_mobile.php` — stale duplicate

### 2. Permission-based access gates (can() is now the SOLE gate)
All feature/AJAX pages now call `requirePermission()`/`requireAnyPermission()` instead of `requireRole()`:
- `settings.php` → `manage_settings`; `permissions_manager.php` → `manage_settings`
- `users_view.php`, `users_add.php` → `manage_users`
- `teams_dashboard.php`, `team_members.php` → `manage_teams`
- `lead_insert.php`, `lead_update.php` → `manage_leads`; `lead_delete.php` → `delete_leads`
- `data_management_temporary.php`, `data_management_main.php`, `add_single_number.php`, `add_update_status.php`, `ViewDND.php` → `manage_database`
- `upload_data.php` → `upload_data`
- `maindatabase_ajax/bulk_delete.php`, `temporarydatabase_ajax/bulk_delete.php` → `requireAnyPermission(['manage_database','delete_leads'])`
- `maindatabase_ajax/bulk_assign.php`, `temporarydatabase_ajax/bulk_assign.php` → `requireAnyPermission(['assign_leads','manage_database'])`
- `maindatabase_ajax/export_csv.php`, `export_batch.php`, `download_bach.php`, `temporarydatabase_ajax/export_batch.php`, `download_bach.php` → `export_data`
- `maindatabase_ajax/get_total_count.php`, `temporarydatabase_ajax/get_total_count.php` → `manage_database`
- `Reports.php` → `view_reports`; `manage_activity.php` → `view_activity`
- In-page `isAdmin()`/`isManager()` checks that narrow DATA SCOPE (team/own filtering) are intentionally left role-based.

### 3. CSRF tokens added
- `index.php` (login), `CallNowSignUp.php` (signup), `forgot-password.php`
- `profile.php`, `users_add.php`, `teams_dashboard.php`, `team_members.php`
- `lead_insert.php`, `lead_update.php`, `lead_view.php` (form)
- `add_single_number.php`, `data_management_temporary.php` (AJAX)
- `bulk_delete.php` (AJAX)
- Token generated in `auth.php` via `ensureCsrfToken()` + `verifyCsrfToken()` + `csrfField()` helpers

### 4. config.php hardened
- `display_errors` controlled by `APP_DEBUG` env flag (default off)
- `utf8mb4` charset set globally via `mysqli_set_charset`
- `error_reporting` still E_ALL but display gated

### 5. Session fixation fix
- `index.php` calls `session_regenerate_id(true)` after successful login

### 6. Debug logging removed
- `upload_data.php` no longer writes `$_SERVER`/`$_POST`/`$_FILES` to log
- `modules/database/logs/` directory removed from web root

### 7. Prepared statements standardized
- `lead_insert.php` and `lead_update.php` duplicate mobile checks converted to prepared statements

## Database Schema (Post-Migration 2026-07-11)
**`TEMPORARY_DATABASE` migrated from old schema to current schema** with no data loss. All 16,168 records preserved.
- Renamed `ADDED_AT` → `TEMP_UPLOAD_DATETIME`, `CALLED_AT` → `TEMP_LAST_CALLED_AT`
- Dropped `SOURCE`, `NOTES`, `ADDED_BY`
- Added indexes: `idx_temp_mobile`, `idx_temp_status`, `idx_temp_upload_dt`

**`MAIN_DATABASE` migrated from old schema (CUST_*, ADDED_*, CALLED_*) to new schema (MAINDATABASE_*)** with no data loss. All 105,593 customer records, 8 users, 22 leads, 16,168 temp records, 212 activity logs preserved.

Column mapping applied:
- `CUST_NAME` → `MAINDATABASE_NAME`
- `CUST_MOBILE` → `MAINDATABASE_MOBILE`
- `CUST_COMPANY` → `MAINDATABASE_COMPANY`
- `CUST_OTHER_INFO` → `MAINDATABASE_OTHER_INFO`
- `CALL_DIALED_STATUS` → `MAINDATABASE_CALL_DIALED_STATUS`
- `ADDED_AT` → `MAINDATABASE_UPLOAD_DATETIME`
- `CALLED_AT` → `MAINDATABASE_CALL_DIAL_TIME`
- `CALL_DIAL_COUNT_NUMBER` → `CALL_COUNT`
- `SOURCE` column dropped
- New columns added: `MAINDATABASE_CALL_DIALED_USER`, `LAST_DIALED_DATE_TIME`, `CALL_TIME`, `archived_at`, `archived_by`, `archive_reason`
- Indexes added: `idx_upload_dt`, `idx_user` (on MAINDATABASE_CALL_DIALED_USER)

**Super Admin limits tables (added 2026-09-03)**:
- `super_admin_plans` — subscription plans with configurable limits (max users, API tokens, API calls, DB records, storage MB) and pricing fields for future payment integration.
- `super_admin_account` — single-row account config (current plan, company, billing email, payment status, trial/period dates).
- `super_admin_limit_logs` — audit trail of limit violations (users, API tokens, API calls, storage, access).

**RBAC tables (added 2026-07-16)**:
- `permissions` (id, permission_key UNIQUE, label, category, description, is_system, created_at) — DB-backed permission keys; 11 system keys seeded, admins can add custom.
- `roles` (id, role_name UNIQUE, description, is_system) — Admin/Manager/Supervisor/Officer (system) + custom roles.
- `role_permissions` (role VARCHAR, permission_key, permission_value, UNIQUE(role,permission_key)) — per-role matrix; system-role defaults: Admin/Manager all-on, Supervisor 6, Officer 2.
- `user_permissions` (user_id, permission_key, permission_value, UNIQUE(user_id,permission_key)) — per-user overrides (win over role).
- `app_settings` holds `rbac_cache_version` (bumped by `clearRbacCache()` on any change) and `rbac_initialized` flag.
- `users.role_id` FK → `roles.id`. `can($key)` resolution: Admin or USER_ID===1 → true; else `user_permissions` override if present; else `role_permissions`; default false.
- Bootstrap/seed via `setup_permissions.php` (idempotent, guarded by `rbac_initialized`).

## Completed Task (2026-12-03): Telecalling DB (`callnow_incredit`) Unused Table & Column Cleanup
- **Tables Dropped (`callnow_incredit` + `database/hostinger_schema.sql`)**:
  - `enquiry` (12 legacy rows, 0 code references; removed `TBL_ENQUIRY` from `php_scripts/config.php`).
  - `call_buckets`, `call_bucket_leads` (0 rows, 0 code references; superseded by `lead_batches` and `lead_reservations`).
- **Columns Dropped & Archive Parity Fixed**:
  - `main_database`: dropped `archived_at`, `archived_by`, `archive_reason`, `CALL_TIME` (kept `CLEAN_MOBILE` virtual column + index).
  - `main_database_archive`: rebuilt via `CREATE TABLE main_database_archive LIKE main_database` (17 columns matching `main_database` so `modules/database/upload_data.php` archive works).
  - `leads_table`: dropped `CALL_STATUS`, `PIPELINE_STATUS`, `FOLLOW_UP_DATE`, `ADDED_BY`, `ADDED_AT`, `login_submitted_by`, `login_submitted_at`, `lost_reason`. Updated `modules/leads/php_scripts/lead_clone_bank.php` and `modules/leads/lead_common.php`.
  - `users`: dropped `DEVICE_ID`. Updated `index.php` and `CallNowSignUp.php`.
- **Master DB (`callnow_master`)**: Untouched.
- **Verification**: Full-repo PHP lint (0 errors), `tests/test_lead_distribution_engine.php` (34/34), `tests/test_lean_engagement.php` (16/16), `tests/test_full_engagement_suite.php` (40/40), `tests/test_reporting_target_fix.php` (exit 0), and live DB schema/archive parity checks passed.

## Completed Feature (2026-11-20): Batch Release & Fresh Batch Fetch in Settings and Calling Desk Shortcut
- **Backend Batch Release Resolution (`api/v1/telecaller/index.php`)**:
  - Enhanced `POST /api/v1/telecaller/calling/release` to resolve active batches automatically when `batch_uuid` is omitted, `'current'`, or `'active'`.
  - Safely returns `released_count = 0` if no active batch is held, avoiding 400 errors during reset operations.
- **Android Native Client Settings Screen (`SettingsScreen.kt`, `SettingsViewModel.kt`, `SettingsUiState.kt`)**:
  - Added dedicated card: **Calling Queue & Batch Allocation** with prominent action row: **Release & Fetch New Batch**.
  - Integrated safe confirmation dialog (`AlertDialog`) detailing that uncalled leads return to the CRM pool while completed calls are preserved.
  - Added `releaseAndFetchNewBatch()` to `SettingsViewModel` wired with `bucketDao` and `leadDao`: releases active server bucket, marks local Room cache as released, claims fresh batch from waterfall, and populates fresh leads into Room.
- **Calling Desk Quick-Action Shortcuts (`CallingDeskScreen.kt`, `CallingDeskViewModel.kt`, `AuthenticatedScaffold.kt`)**:
  - Added compact **`[ ↻ New Batch ]`** shortcut pill directly in the Calling Desk header row alongside the lead counter.
  - Added one-tap **`[↻]`** batch release shortcut icon button in `TopAppBar` on Calling Desk tab.
  - Enhanced `closeBucketAndLoadNext()` in `CallingDeskViewModel` to release active bucket, clear Room uncalled leads, force-claim a new batch from server, and show confirmation feedback.
- **Automated Verification**:
  - Added unit test cases to `SettingsViewModelTest.kt` (`testReleaseAndFetchNewBatchSuccess`, `testReleaseAndFetchNewBatchEmptyPool`, `testReleaseAndFetchNewBatchFailure`).
  - Added unit test case to `CallingDeskViewModelTest.kt` (`closeBucketAndLoadNext releases active bucket and loads fresh batch`).
  - Executed `./gradlew testDebugUnitTest` with 100% test pass rate (BUILD SUCCESSFUL).
  - Executed PHP syntax check on `api/v1/telecaller/index.php` with 0 errors.

## Completed Feature (2026-11-19): Calling Desk Batch Continuity, Queue Retention & Starvation Fix
- **Active Batch Affinity & Continuity (`php_scripts/lead_distribution_engine.php`)**:
  - Implemented active batch affinity inside `claimLeadBatch()`: checks if the requesting telecaller already holds an active, unexpired batch (`status = 'ACTIVE' AND expires_at > NOW()`).
  - If uncalled reservations exist (`state IN ('RESERVED', 'DIALING')`), returns the existing batch and its pending leads without re-allocating or skipping numbers.
  - Automatically marks completed batches as `status = 'COMPLETED'` when 0 uncalled leads remain, seamlessly allocating the next fresh batch from the waterfall.
  - Reset `BATCH_ASSIGNED_AT = NULL` and assigned telecaller ID on uncalled records in `TBL_TEMP` and `TBL_MAIN` upon batch release (`releaseBatchQueue()`) and batch expiration (`sweepExpiredReservations()`).
- **SQL-Level Waterfall Query Optimization (`queryWaterfallP0`, `queryWaterfallP2`, `queryWaterfallP3`)**:
  - Pushed active reservation exclusion (`lead_reservations` with `state IN ('RESERVED', 'DIALING')`) and `tbl_dnd_registry` exclusion directly into the SQL `WHERE` clause using `RIGHT(REGEXP_REPLACE(...))`.
  - Replaced hardcoded `LIMIT 50` bottleneck with dynamically scaled candidate limits (`LIMIT ?`), eliminating waterfall starvation and false-positive "All Calls Completed!" states when thousands of uncalled numbers exist in `tbl_main_database`.
- **Android Native Client Pull-to-Refresh & Retention (`CallingDeskScreen.kt`, `CallingDeskViewModel.kt`)**:
  - Re-routed `PullToRefreshBox` on Calling Desk to invoke `refreshDesk()` rather than `loadBatch(force = true)`.
  - `refreshDesk()` syncs offline queues, updates engagement stats, renews active leases, and verifies in-flight call logs while preserving the active calling queue and telecaller progress intact.
  - Preserves active lead index and selection across background refreshes and app re-opens.
- **Automated Verification**:
  - Added Section 9 to `tests/test_lead_distribution_engine.php` testing batch continuity, queue retention across simulated app restarts/re-claims, completed lead progression, and `BATCH_ASSIGNED_AT` reset (34/34 assertions passing 100%).
  - Whole-repository PHP syntax check passed with 0 errors across all files.
  - Android Unit Test suite (`CallingDeskViewModelTest.kt`) passed 18/18 tests with 100% success rate.

## Completed Feature (2026-11-16): Telecaller Engagement & Motivation Engine (Lean MVP)
- **Tenant Company Name & Software Project Name Distinction**:
  - Maintained clear separation between software project branding (`CallNow CRM`) and the tenant company name (`Incredit Solutions`).
  - Fixed `$_SESSION["CompanyName"]` casing bug in `modules/users/users_add.php` so user additions correctly resolve `$_SESSION["company_name"]` / `$_SESSION["company"]` instead of defaulting to the project name `'CallNow'`.
  - Created migration `database/migrations/2026_11_16_fix_company_name_incredit_solutions.sql` and updated `hostinger_schema.sql` and `master_schema.sql`.
  - Backfilled all 22 existing user accounts in `callnow_incredit.users` so `COMPANY` and `COMPANY_NAME` accurately reflect `Incredit Solutions`.
  - Updated `callnow_master.callnow_telecalling_companys` so tenant `incredit` points to `Incredit Solutions`.
- **Gamified Caller Mastery Progression**:
  - Implemented 5-tier Caller Mastery progression: Level 1 *Bronze Caller 🥉* (0–999 XP), Level 2 *Silver Caller 🥈* (1,000–4,999 XP), Level 3 *Gold Caller 🥇* (5,000–14,999 XP), Level 4 *Platinum Caller 💎* (15,000–29,999 XP), Level 5 *Diamond Champion 👑* (30,000+ XP).
  - Scaled across ~1 month of steady telecalling activity.
- **Server-Authoritative Real-Time Call XP Engine (`php_scripts/engagement_engine.php`)**:
  - Automatically awards XP on every dialed call (+5 for attempt, +20 for connected, +50 for conversation > 20s).
  - Hitting the daily connected target awards a +100 XP milestone bonus (deduplicated; awarded once per day).
  - Tracks consecutive-day target streaks (`getTelecallerStreak()`).
  - Self-healing schema: auto-creates `telecaller_engagement` table (`record_type` ENUM `'daily'`, `'xp'`).
- **Real-Time API Enrichment (`api/v1/telecaller/submit_call.php`, `index.php`)**:
  - `submit_call.php` returns an `engagement` payload containing `xp_earned`, `call_xp`, `target_bonus_xp`, `total_xp`, `level`, `level_title`, `streak_days`, `connected_today`, `target_today`, `target_met` alongside all existing call completion fields.
  - Idempotent replay protection preserves engagement state without double-awarding XP on network retries.
  - `/dashboard` and `/reports/summary` endpoints now deliver live engagement telemetry.
- **Reports Page Rankings & Scores Overhaul (`modules/logs/Reports.php`, `php_scripts/reporting_engine.php`)**:
  - Removed officer gating on Tab 9 (*Rankings & Scores*) so Sales Officers can view the leaderboard to track their performance.
  - Highlighting logged-in telecaller's own row (`YOU` badge).
  - Added **Mastery Level & XP** badge column (`Bronze Caller 🥉` to `Diamond Champion 👑`) and **Active Streak** fire badge column (`🔥 N days`).
  - Integrated into `calculateProductivityRankings()` with batch querying for optimal performance. Rankings now calculate mastery XP and level within the selected report window, show each officer's matching talk time as `HH:MM:SS`, and compare it against the configured daily talk-time target scaled to the selected period.
- **Automated Verification**:
  - Created `tests/test_lean_engagement.php` verifying schema, XP rules, mastery ranks, target bonus deduplication, streak math, and reporting integration (16/16 assertions passing 100%).
  - Whole-repository PHP lint passed with 0 syntax errors.

## Completed Goal (2026-11-06): Comprehensive Leads Section Testing & Bug Resolution
- **Supervisor & Hierarchy Permissions in `lead_common.php`**:
  - Enhanced `canEditLead()` to allow Supervisors to edit and move stages for leads belonging to their team or assigned officers (`inLeadManagerChain()`).
  - Extended `inLeadManagerChain()` to utilize `getAccessibleUserIds()` for reliable RBAC hierarchy resolution.
  - Added `canPullToTray()` support for Supervisor role.
  - Provided `getLeadAssignableUsers()` backwards-compatible alias.
- **SQL & Concurrency Hardening**:
  - `lead_clone_bank.php`: Replaced concatenated SQL query with a parameterized prepared statement.
  - `lead_insert.php`: Resolved `team_id` from assigned user's `TEAM_ID` upon lead creation.
  - `lead_insert.php`: Enforced `canMoveLeadStage()` on new lead submissions so Telecallers / Officers start strictly at `LEAD` stage.
  - `lead_list.php`, `lead_pipeline.php`, `lead_cards_data.php`: Guarded `mysqli_fetch_row()` count queries with null-safe checks.
  - `reporting_engine.php`: Added `disbursed_loans` and `disbursed_amount` alias keys in `getLeadConversionMetrics()`.
- **Automated Verification**:
  - `tests/test_leads_pipeline.php`: 57/57 tests passing 100% (covering lead insert, officer stage gating, supervisor/admin workflow progression, bank cloning, notes, follow-up idempotency, deletion cascades, and cards filtering).
  - `tests/test_loan_telecalling_performance.php`: 17/17 tests passing 100% (covering contact calling, idempotent conversions, disbursement metrics, hourly analytics, and follow-up completion).
  - Executed tests under isolated audit environment (`run_project_audit.php`) with 0 errors.
  - Repository-wide PHP syntax check passed with 0 errors.

## Completed Feature (2026-11-06): Status-Colored Lead Cards for CRM Web & Flutter Mobile App
- **CRM Web Application (`modules/leads/lead_list.php`, `modules/leads/lead_pipeline.php`, `assets/css/app-theme.css`)**:
  - Implemented dynamic status card color themes:
    - **Danger card for Reject**: Red wash (`#FEF2F2` to `#FFFFFF`), `#FECDD3` border, `4px solid #DC2626` left accent stripe.
    - **Success card for Disbursal**: Emerald wash (`#F0FDF4` to `#FFFFFF`), `#BBF7D0` border, `4px solid #16A34A` left accent stripe.
    - **Warning card when Rework**: Amber wash (`#FFFBEB` to `#FFFFFF`), `#FDE68A` border, `4px solid #D97706` left accent stripe.
    - **Regular card for Lead**: Clean white surface, `#E2E8F0` border, `4px solid #6D45F9` left accent stripe.
    - Status-matched colors for other stages (`FOLLOWUP`, `INTERNAL_UNDERWRITING`, `LOGIN`, `BANK_UNDERWRITING`, `SANCTIONED`).
  - Applied across both the Leads Grid Cards view (`lead_list.php`) and Kanban Pipeline Board (`lead_pipeline.php`).
  - Added global utility classes in `assets/css/app-theme.css`.
- **Flutter Mobile Application (`lib/model/crm_lead.dart`, `lib/screens/leads_screen.dart`)**:
  - Updated `CrmLead` model to parse `rework_flag` and expose `isRework`, `isDisbursed`, `isRejected`.
  - Updated `_buildLeadCard(CrmLead lead)` in `leads_screen.dart` with status-colored card backgrounds, borders, colored left indicator stripe (4.5px), and prominent Action Required Rework warning banner.
  - Zero logic changes; purely presentation & UI enhancement. Verified with `flutter analyze` (0 issues).

## Completed Feature (2026-11-05): Client Contacts, Call Reporting & Loan Telecalling Performance Management System
- **Core Business Distinction**:
  - Maintained strict separation between **Client Contacts** (`main_database` / `temporary_database`) and **Leads** (`leads_table`).
  - Contacts remain contacts through all standard dispositions (*Not Interested*, *Callback / Busy*, *DND*, *Switch Off*, *Not Reachable*, *Invalid*, *Ringing*).
  - Only positive interest (*Enquiry / Interested*, *Lead*, *Hot*) converts a contact into a Lead with loan qualification details (`loan_type`, `loan_amount`, `net_salary`, `salary_account`, `bank_name`).
  - Permanent relationship preserved via `leads_table.cust_id = main_database.ID` and audit logging in `contact_lead_conversions`.
  - Idempotent conversion prevents duplicate rows on repeated mobile retries.
- **Database Schema Enhancements (Additive & Self-Healing)**:
  - Added `lead_id` and `client_contact_id` to `TBL_CALL_LOGS` with indices.
  - Added `client_contact_id`, `contact_source`, and `source_call_id` to `TBL_LEAD_FOLLOWUPS` enabling pre-conversion contact callbacks as first-class entities.
  - Created `contact_lead_conversions` table for complete conversion audit history.
  - Created `reporting_targets` table storing Super Admin configurable quotas and alert thresholds.
  - Initialized automatically via `php_scripts/reporting_schema.php` on config boot.
- **Reporting Engine & Analytics (`php_scripts/reporting_engine.php`)**:
  - Implemented modular functions for Client Contact metrics, Calling analytics, Lead & loan pipeline metrics, Hourly calling distribution (09:00 AM - 06:00 PM), Employee targets & achievement %, Supervisor rollups, Follow-up hub, Performance alerts, and Rankings.
- **Call Reports Page Overhaul (`modules/logs/Reports.php`)**:
  - Rebuilt with Flux Dashboard design system and 10 integrated tabs:
    1. *Executive Overview & Trends* (3-Tier Hero cards, Hourly Velocity Bar chart, Dispositions Doughnut chart)
    2. *Client Contacts Calling Registry* (100 recent contacts, dispositions, lead status links, search)
    3. *Converted Loan Leads* (Lead ID, Orig. Contact ID, Loan Product, Requested Amount, Pipeline Stage, Disbursed Amount)
    4. *Sales Officers Performance* (Calling targets, achievements, connect rate, talk time)
    5. *Supervisor Rollup* (Squad aggregations, staff count, target achievement, connect rate)
    6. *Hourly Calling Analytics* (Hour-by-hour breakdown 09:00-18:00)
    7. *Follow-ups Hub* (Scheduled callbacks for both Contacts and Leads)
    8. *Performance Alerts Center* (Critical, Warning, Info, Success with configurable triggers)
    9. *Rankings Leaderboard* (6-Factor Calling Productivity Score & Loan Sales Score with Medals)
    10. *Detailed Call History* (Full audit trail with audio recordings)
  - Added Super Admin Target Configuration modal for live threshold tuning.
  - Added Comprehensive Multi-Section CSV Export (`?export=csv`).
- **Lead Detail Calling Journey View (`modules/leads/lead_view.php`)**:
  - Added *Customer Calling Journey* panel displaying all calls made before and after conversion.
- **Mobile Telecaller API (`api/v1/telecaller/`)**:
  - Updated `submit_call.php` to extract loan qualifications, set `client_contact_id` and `lead_id` on call logs, record conversion audit, and schedule pre-conversion follow-ups.
  - Added `/follow-ups` (GET / POST), `/follow-ups/{id}/complete` (PUT / POST), and `/follow-ups/{id}/reschedule` (PUT / POST) routes with role-scoping.
- **Automated Verification**:
  - Created `tests/test_loan_telecalling_performance.php` covering all 10 business lifecycle scenarios (17/17 assertions passing 100%).
  - Batch PHP lint across entire repository passed with 0 syntax errors.

## Completed Feature (2026-11-01): Mobile App Full User Details & Profile Management API
- **Endpoint Enhancements**:
  - `POST /api/v1/auth/login`: Now returns full user profile object in `data.user` (including `email`, `mobile`, `phone`, `role`, `company_name`, `team_name`, `department`, `package`, `status`, `join_date`, `profile_photo_url`).
  - `GET /api/v1/auth/me` & `GET /api/v1/auth/profile`: Returns full user profile joined with `TBL_TEAMS` and `TBL_ROLES`.
  - `POST` / `PUT` `/api/v1/auth/profile` (and `/api/v1/auth/me`, `/profile/update`): Allows telecaller to update their personal details (`name`, `company_name`, `profile_photo_base64`, and password).
  - **Strict Security Guard**: Changing registered email (`EMAIL`/`LOGIN_ID`) or mobile (`MOBILE`) from the mobile app is strictly blocked and rejected with HTTP 400.
  - `POST /api/v1/auth/change-password` (and `/password`): Authenticated password change with `current_password` verification and min-length validation.
- **Shared Middleware**:
  - Added `getFullUserProfileData(mysqli $link, int $userId): ?array` in `php_scripts/api_auth.php`.
- **Test Suite**:
  - Expanded `tests/test_api_module.php` with 6 new assertions (39 total assertions passing 100%).

## Completed Major Fix (2026-11-01): Full Flux Dashboard UI Design System Overhaul
Strictly aligned the entire project with `flux_dashboard_ui_design_system_skill.md` (Next.js 16 Flux Dashboard aesthetic: violet `#6D45F9` & electric blue `#0090DF` brand accents, frosted glass topbar, high-contrast dark `#11111A` sidebar, 14px signature card radius, 10px inputs & buttons, 9999px pill badges, colored layered shadows, dot grid textures, Inter + JetBrains Mono typography, strictly zero backend login/auth changes):
- **Core Design Tokens & Theme Engine (`assets/css/app-theme.css`)**:
  - Implemented Flux Design System tokens (`--primary: #6D45F9`, `--primary-hover: #5E37EC`, `--accent: #0090DF`, `--bg-page: #FAFAFB`, `--bg-surface: #FFFFFF`, `--sidebar-bg: #11111A`, `--border-default: #E5E5E8`, `--radius-lg: 14px`, `--radius-md: 10px`, `--radius-pill: 9999px`).
  - Added signature utilities: `.flux-gradient-text`, `.flux-gradient-brand`, `.flux-card-highlight`, `.flux-glow`, `.flux-frosted`, `.flux-dot-grid`, `.flux-brand-wash`.
  - Added soft colored layered shadows: `--shadow-card`, `--shadow-card-hover`, `--shadow-dropdown`, `--shadow-modal`, `--shadow-flux`, `--shadow-glow`.
  - Updated status chips and badges: Success (`#16A66A` / `#E9F8F1`), Warning (`#D89012` / `#FFF6DF`), Danger (`#E5484D` / `#FFF0F0`), Info (`#4D72E8` / `#EEF3FF`), Purple (`#8C72FF` / `#F0ECFF`).
- **Master Navigation & Chrome**:
  - `php_scripts/header.php`: Preconnected and loaded Google Fonts (Inter + JetBrains Mono).
  - `php_scripts/sidebar.php`: Flux high-contrast dark sidebar (`#11111A`), gradient brand mark, active nav item with violet highlight and glow indicator.
  - `php_scripts/topbar.php`: Frosted glass top header (`rgba(255,255,255,0.80)` + blur 14px), command launcher (`Ctrl+K`), violet quick action `+ Create` button, status pill.
  - `php_scripts/footer.php`: Global OmniSearch command palette modal (`#omniSearchModal`) with Flux styling and monospace keyboard navigation hints.
- **Authentication & Root Shells**:
  - `index.php`, `forgot-password.php`, `CallNowSignUp.php`: Enhanced cards with soft ambient brand wash, 16px radius, violet CTA button, zero logic changes.
  - `dashboard.php`: Flux KPI stat cards with tabular numerals, soft brand wash welcome card, quick action launcher with rounded cards.
  - `profile.php`: 14px profile summary card and edit form with 10px inputs and security controls.
- **Leads & Pipeline Management**:
  - `modules/leads/leads_dashboard.php`: Flux KPI cards, conversion funnel with Flux palette (`#6D45F9`, `#0090DF`, `#4D72E8`, `#D89012`, `#8C72FF`, `#16A66A`, `#087A4B`).
  - `modules/leads/lead_pipeline.php`: Flux Kanban board with 14px column containers, 10px lead cards, hover elevation, and stage accent badges.
  - `modules/leads/lead_list.php`: Filter toolbar with segmented controls and 14px lead cards with hover glow.
  - `modules/leads/lead_view.php`: Customer details view with workflow pipeline bar, sticky action strip, and 14px section cards.
  - `modules/leads/lead_insert.php`: 2-column form layout with 10px controls and datalists.
- **Database & Data Management**:
  - `modules/database/data_management_main.php`: 14px table card container, bulk action toolbar, and assign/edit modals.
  - `modules/database/data_management_temporary.php`: Dual-tier toolbar and transfer progress modals.
  - `modules/database/upload_data.php`: Dropped dashed dropzone with dot-grid pattern and violet hover wash.
  - `modules/database/ViewDND.php`, `add_single_number.php`, `add_update_status.php`: Flux cards and form controls.
- **Logs & Audit Trails**:
  - `modules/logs/Reports.php`: Chart.js updated with Flux palette (`#6D45F9` violet area fill, `#0090DF` blue fill, doughnut and bar colors), KPI cards, and filter bar.
  - `modules/logs/call_history.php` & `manage_activity.php`: Clean table views with status chips.
- **Verification & Testing**:
  - Batch PHP lint across all 74 repository files (`& "C:\xampp\php\php.exe" -l`) passed with 100% zero syntax errors.
  - Automated test suite `tests/test_api_module.php` passed 33 of 33 test assertions (100% pass rate).
  - Verified strictly NO login or authentication backend logic was modified.
## Completed Major Fix (2026-10-29): Full Zoho CRM NextGen Enterprise UI/UX Overhaul
Strictly aligned the entire project with `zoho-crm-ui-ux-skill.md` (enterprise high density, slate/neutral theme with navy accent `#0066cc`, 4–8px radius, no bubbly gradients or oversized cards, crisp standard components):
- **Core Design Tokens & Theme Engine (`assets/css/app-theme.css`)**:
  - Replaced purple/gradient styles with Zoho CRM NextGen design tokens (`--crm-primary: #0066cc`, `--crm-navy: #0b1f3a`, `--crm-surface: #ffffff`, `--crm-bg: #f4f6f9`, `--crm-border: #e2e8f0`).
  - Standardized enterprise heights: 38–44px table rows, 34–36px input fields & buttons, 11–13px typography.
  - Implemented standard components: `.crm-card`, `.metric-card`, `.module-header`, `.crm-table`, status badges, high-contrast modal chrome, and accessible focus states.
- **Master Navigation & Chrome**:
  - `php_scripts/header.php`: Standardized Inter font, document head, dynamic title format, responsive meta tags.
  - `php_scripts/sidebar.php`: Zoho CRM NextGen 6-section sidebar with telecalling status pill, active tint highlights, and smooth collapse toggling.
  - `php_scripts/topbar.php`: Global OmniSearch trigger (`Ctrl+K`), quick `+ Create` action menu, system telecalling indicator, user profile dropdown.
  - `php_scripts/footer.php`: Global Omni-Search modal (`#omniSearchModal`) with keyboard shortcut handler (`Ctrl+K`) and keyboard navigation.
- **Authentication & Account Shells**:
  - `index.php`, `forgot-password.php`, `CallNowSignUp.php`, `profile.php`: Rebuilt with clean enterprise cards, standard input fields, password toggle visibility, and unified feedback alerts.
- **Leads & Pipeline Management**:
  - `modules/leads/leads_dashboard.php`: 5 compact KPI metric cards, stage funnel, bank login distribution, follow-ups table.
  - `modules/leads/lead_pipeline.php`: Zoho CRM Kanban board, stage count strip, column color badges, instant filter.
  - `modules/leads/lead_list.php`: Filter bar with 7 dropdowns, compact lead cards grid, batch selection, pagination.
  - `modules/leads/lead_view.php`: Customer record detail view, workflow pipeline bar, ownership handover banner, 2-column detail sections, threaded notes, follow-up scheduler, sticky bottom action strip.
  - `modules/leads/lead_insert.php`: 2-column lead creation form with datalists and clean action buttons.
- **Database & Data Management**:
  - `modules/database/data_management_main.php`: High density DataTables table, 4 KPI cards, edit & assign modals.
  - `modules/database/data_management_temporary.php`: Dual-tier toolbar (bulk actions + filters), staging alert, transfer progress modals.
  - `modules/database/upload_data.php`: Dashed dropzone, target radio pills, terms modal, KPI cards, activity log accordion.
  - `modules/database/ViewDND.php`: DND repository with tabs (All, Main, Temp), search, restore and delete actions.
  - `modules/database/add_single_number.php`: Standard 2-column customer entry card.
  - `modules/database/add_update_status.php`: Side-by-side single and range update cards with recent logs table.
  - `modules/database/maindatabase_ajax/download_bach.php` & `temporarydatabase_ajax/download_bach.php`: Multi-part CSV batch export orchestrators.
- **Logs & Audit Trails**:
  - `modules/logs/Reports.php`: High-density performance analytics, 5 KPI cards, date range presets, Chart.js trends, telecaller drilldown, Excel export.
  - `modules/logs/call_history.php`: Comprehensive call logs table with audio recording playback, disposition badges, and pagination.
  - `modules/logs/manage_activity.php`: Enterprise audit trail with multi-faceted filtering, detail inspector modal, and bulk delete.
- **Users, Teams & Administration**:
  - `modules/users/users_view.php`: User directory, 5 KPI cards, search toolbar, active/inactive collapsibles, Table2Excel export.
  - `modules/users/users_add.php`: 2-column user creation and editing form with role privileges helper.
  - `modules/users/teams_dashboard.php`: Squad directory, supervisor indicators, member inspector modal, quick reassign.
  - `modules/users/team_members.php`: 2-column allocation hub with supervisor changes and inline team reassignment.
  - `modules/settings/settings.php`: General settings, branding logo uploader with preview, staff breakdown.
  - `modules/settings/permissions_manager.php`: 4-tab Access Control Hub (Role Matrix, Roles Directory, Feature Registry, User Overrides).
  - `modules/settings/api_settings.php`: Mobile API configuration, token generator modal, database scoping, endpoint documentation guide, live traffic logs.
  - `modules/settings/super_admin_panel.php`: 5-tab Super Admin Control Center, usage gauges, subscription plan CRUD, limit thresholds, global module master switches, limit violation logs.
- **Verification**: Batch PHP lint across all 74 repository files (`& "C:\xampp\php\php.exe" -l`) passed with 100% zero syntax errors.

## Completed Major Fix (2026-07-21): `tn()` Safe Table Resolver
- **Root cause of HTTP 500s**: Stale config.php on Hostinger (missing new `TBL_*` constants) + opcache. Global `mysqli_report(MYSQLI_REPORT_ERROR)` added to prevent PHP 8.2 from throwing exceptions on query failures.
- **`tn()` function**: Defined in `config.php` — resolves table names safely via constant, falls back to a global override map. All ~40+ PHP files converted to use `tn('TBL_*')` instead of bare constants.
- **Missing table constants added**: `TBL_LEAD_NOTES`, `TBL_LEAD_FOLLOWUPS`, `TBL_LEAD_ASSIGNMENTS`, `TBL_USER_PAGE_FILTERS` — defined in config.php with self-heal guard.
- **Auto-creation**: `ensureLeadModuleSchema()` now creates `lead_notes`, `lead_followups`, `lead_assignments` tables on first call.
- **Scope of conversion**: All core files (`auth.php`, `team_auth.php`, `api_auth.php`, `permissions.php`, `header.php`, `profile.php`, index, dashboard, forgot-password), all lead module files (30+ scripts), all AJAX endpoints, all API endpoints, all settings/users/teams pages, all data management pages.
- **Verification**: All PHP files pass `php -l` syntax check across entire repo.

## Completed Security & Bug Fixes (2026-10-27)
- **User Addition "Duplicate entry" Fix**:
  - Root cause: In `modules/users/users_add.php`, leaving the optional Alternate Email blank passed an empty string `""` to the `EMAIL` column. Because `users.EMAIL` has a UNIQUE index (`idx_email`), MySQL rejected subsequent inserts with `Duplicate entry '' for key 'idx_email'`.
  - Fix: Empty alternate emails now bind as SQL `NULL` (MySQL permits multiple `NULL`s in unique columns).
  - Added dedicated pre-checks for Mobile, Login Email, and Alternate Email collisions before database queries run, returning specific, user-friendly warnings. Sanitized existing empty strings in `users.EMAIL` to `NULL` and set user ID 8's missing `LOGIN_ID`.
- **Permission Key Typo Fix**:
  - Restored `manage_users` and `manage_teams` keys across `php_scripts/permissions.php`, `php_scripts/sidebar.php`, `modules/users/users_view.php`, `modules/users/users_add.php`, `modules/users/teams_dashboard.php`, and `modules/users/team_members.php` (which had been corrupted to `manage_TBL_USERS` and `manage_TBL_TEAMS`).
- **Main Database Bulk Assign**:
  - Created [`modules/database/maindatabase_ajax/bulk_assign.php`](file:///c:/xampp/htdocs/callnowCRM/modules/database/maindatabase_ajax/bulk_assign.php) resolving the missing endpoint referenced in `data_management_main.php`.
- **Web Authentication Rate Limiting**:
  - Created [`php_scripts/rate_limiter.php`](file:///c:/xampp/htdocs/callnowCRM/php_scripts/rate_limiter.php) with auto-created table `login_attempts`. Enforces lockout on brute-force attempts across login (`index.php`) and password reset (`forgot-password.php`).
- **CSV Formula Injection Sanitization**:
  - Neutralized spreadsheet formula injection in [`modules/database/maindatabase_ajax/export_batch.php`](file:///c:/xampp/htdocs/callnowCRM/modules/database/maindatabase_ajax/export_batch.php), [`modules/database/maindatabase_ajax/export_csv.php`](file:///c:/xampp/htdocs/callnowCRM/modules/database/maindatabase_ajax/export_csv.php), and [`modules/database/temporarydatabase_ajax/export_batch.php`](file:///c:/xampp/htdocs/callnowCRM/modules/database/temporarydatabase_ajax/export_batch.php) by escaping `=`, `+`, `-`, `@`, `\t`, and `\r`.
- **Host Header Poisoning Defense**:
  - Sanitized `$_SERVER['HTTP_HOST']` in [`php_scripts/config.php`](file:///c:/xampp/htdocs/callnowCRM/php_scripts/config.php) and added optional `APP_URL`/`APP_BASE` environment override.
- **Telecaller Lease-Based Batch Queue Engine & Database Tracking**:
  - Implemented 20-minute lease-based auto-expiry locking in [`api/v1/telecaller/index.php`](file:///c:/xampp/htdocs/callnowCRM/api/v1/telecaller/index.php) (`GET /batch-leads`, `GET /next-call`, `POST /calls/{id}/complete`, `POST /release-queue`).
  - Added self-healing schema additions: `BATCH_ASSIGNED_AT` in `TEMPORARY_DATABASE` and `MAIN_DATABASE`, and `current_calling_db`, `last_batch_at` in `users`.
  - Enforced strict hierarchy: Temporary DB depleted first (oldest uncalled first); then Main DB (Tier 1 fresh uncalled `CALL_COUNT = 0` oldest first $\to$ Tier 2 user pending follow-ups $\to$ Tier 3 retries oldest dialed first).
- **API Module Audit, Bug Fixes & Automated Test Suite (2026-10-27)**:
  - Fixed schema discrepancies in `api/v1/telecaller/index.php`: aligned `TBL_CALL_LOGS` queries with database column definitions (`record_id` instead of `lead_id`, `source` instead of `call_type`, `call_status` instead of `status`, `call_duration` instead of `duration_seconds`).
  - Fixed `LAST_CONNECTED_PERIOD` datetime corruptions in `TBL_MAIN` and `TBL_TEMP` (was binding `'XXs'` string into DATETIME column; now accurately sets `NOW()` when connected and retains existing value otherwise).
  - Fixed `bind_param` parameter count mismatches (`sissii` instead of `sissiii`) in `api/v1/telecaller/index.php` and `api/v1/telecaller/submit_call.php`.
  - Fixed `api/v1/telecaller/submit_call.php`: resolved non-existent columns (`CALL_DURATION`, `CALL_NOTES`, `NEXT_FOLLOWUP_DATE`, `RECORDING_URL`), corrected `MAINDATABASE_CALL_DIALED_STATUS` column mapping on `TBL_MAIN`, and fixed string binding type for `recording_url`.
  - Added support for `/submit_call`, `/submit-call`, and `/calls/complete` directly in `api/v1/telecaller/index.php` routing for versatile mobile client compatibility.
  - Excluded `localhost` and `127.0.0.1` from HTTPS enforcement in `.htaccess` to allow local API development and testing without SSL chain errors.
  - Created automated test suite [`tests/test_api_module.php`](file:///c:/xampp/htdocs/callnowCRM/tests/test_api_module.php) covering 33 test assertions spanning Auth, Telecaller, Lease Locking, Analytics, Admin settings, and Token lifecycle with 100% pass rate.
- **Rich Call Telemetry & Auto-Conversion to Leads Pipeline (2026-10-27)**:
  - Added full call telemetry extraction & persistence (`dial_time`, `call_end_time`, `total_duration`, `sim_slot`, and `metadata` JSON) in `TBL_CALL_LOGS` across both `/calls/{id}/complete` and `/submit_call`.
  - Added `syncCallToLeadsAndPipeline()` in `php_scripts/api_auth.php`: when a telecaller submits a call with status `Lead` or `Interested`, the record is automatically converted and inserted into `TBL_LEADS` (`leads_table`) with caller attribution and open follow-up in `TBL_LEAD_FOLLOWUPS`. If `Call Back` or `Follow-up` is submitted, the lead's follow-up schedule and stage are automatically updated.
  - Updated `modules/logs/Reports.php` aggregation query: included `Lead`, `Interested` in `connected` calls, and `Call Back`, `callback`, `Follow-up` in `pending` calls so productive mobile calls reflect in performance reports.
  - Updated `.htaccess` HTTPS rewrite condition: exempted private LAN IP ranges (`10.x.x.x`, `192.168.x.x`, `172.16-31.x.x`) to facilitate direct local mobile app testing over Wi-Fi without SSL rejection.
- **Mobile App Lead Creation & Synchronization APIs (2026-10-29)**:
  - Added `POST /api/v1/telecaller/leads`: allows mobile apps to create and send new leads to the backend CRM. Validates 10-digit mobile number, runs cross-database DND check against both `main_database` and `temporary_database`, prevents duplicate conflicts, assigns lead to the telecaller, syncs to `TBL_LEADS`, and logs activity.
  - Added `GET /api/v1/telecaller/leads`: allows mobile apps to receive created/assigned leads with pagination, search, status filtering, and telecaller role-scoping.
  - Added `GET /api/v1/telecaller/leads/{id}` and `PUT /api/v1/telecaller/leads/{id}`: retrieve and update existing lead details from the mobile client.
  - Updated mobile app `ApiService` (`createLead`, `getCreatedLeads`, `updateLead`) and `LeadsScreen` with "+ Add Lead" modal bottom sheet.
- **Large Database Input, Scalability & UX Hardening (2026-11-01)**:
  - **DataTables Negative Limit Bug (`length = -1`)**: Selecting "All" or passing negative length caused MySQL syntax error `LIMIT 0, -1`. Normalized `$length = ($length <= 0) ? 250 : min($length, 2000)` and `$start = max(0, $start)` across `modules/database/maindatabase_ajax/datatable.php` and `modules/database/temporarydatabase_ajax/datatable.php`.
  - **Count Query Optimization**: When DataTables search is empty (`$search === ''`), the filtered record count query is bypassed and `$filtered = $total` is assigned directly, halving DB overhead on 57,000+ row tables.
  - **Cell Overflow & XSS Hardening**: Added `htmlspecialchars()` sanitization and `<span class="d-inline-block text-truncate" style="max-width: 180px;">` cell containment on customer name and company columns in DataTables to prevent table blowout on long unbroken text or malicious input.
  - **Sargable Date Index Optimization**: Replaced non-sargable `DATE(col) = CURDATE()` full table scans with index-friendly datetime ranges (`col >= CURDATE() AND col < CURDATE() + INTERVAL 1 DAY`) in `dashboard.php`, `modules/database/add_update_status.php`, and `api/v1/telecaller/index.php`. Benchmarked query execution dropped from 77.65 ms to 1.02 ms (39x faster).
  - **ViewDND Index Restoration**: Removed `LOWER(status)` function wraps in `modules/database/ViewDND.php` in favor of case-insensitive `IN (...)`, dropping scanned rows from 57,039 to 8 rows via index seek.
  - **User Management Negative KPI Count Fix**: In `modules/users/users_view.php`, fixed negative count calculations (`Inactive = filteredTotal - active`) during search filters; isolated global user metrics (`ID != 1 AND ROLE != 'Super Admin'`) with `max(0, ...)` safeguards.
  - **Telecaller API Search & Subquery Optimization**: In `api/v1/telecaller/index.php` `/calls`, migrated client search filtering from post-query PHP into the SQL `WHERE` clause and count query, and eliminated redundant self-referential correlated subqueries.
  - **Call History High-Volume Pagination**: In `modules/logs/call_history.php`, bypassed expensive table joins in count queries when search is empty, and added windowed sliding pagination with ellipsis navigation (`1, 2 ... 14, 15, 16 ... 100`) to prevent UI collapse across large datasets.
  - **DOM & Memory Limits Safeguards**: Added `LIMIT 500` caps with warning notices in `modules/logs/Reports.php` detail drill-downs and `modules/leads/lead_pipeline.php` Kanban board to prevent browser lockup on telecallers with tens of thousands of records.
  - **CSV Batch Import Memory Capping**: Capped the task progress log array in `modules/database/upload_data.php` to the latest 100 entries (`array_slice($logs, -100)`), preventing progress JSON bloat during 100k+ row imports.
- **Web App UI & Navigation Link Alignment (2026-11-02)**:
  - **Breadcrumb Navigation**: Styled `.breadcrumb`, `.breadcrumb-item`, and `.breadcrumb-item a` with subtle `--text-secondary` font, chevron separator (`bi-chevron-right`), and hover highlighting, eliminating raw unstyled violet text across all modules.
  - **Component Collision & Attaching Elements**: Resolved UI collisions where headers sat directly on top of cards (e.g. `leads_dashboard.php` `.welcome-strip` now has proper margins and flex spacing).
  - **Metric Card Stacking**: Fixed `.metric-card` horizontal squishing by setting `flex-direction: column` by default with `overflow: hidden` and `white-space: normal` on badge pills, while retaining row flex for cards with left icons.
  - **Responsive KPI Grid**: Refactored `dashboard.php` KPI grid to `col-xxl-2 col-xl-4 col-md-4 col-sm-6` to provide comfortable card widths on standard 1200px-1399px viewports.
  - **Container-fluid Normalization**: Reset double padding on `.app-content > .container-fluid`.
- **Card Format Overflow Fix, Natural Color Palettes & Dropdown Icons (2026-11-03)**:
  - **KPI & Stat Card Stacking & Column Normalization**: In `modules/logs/Reports.php`, normalized uneven narrow columns to `<div class="col-xl col-md-4 col-sm-6">` with vertical stacking (`flex-direction: column !important; justify-content: flex-start !important;`) and responsive text wrapping (`word-break: break-word !important; white-space: normal !important;`) preventing text clipping ("Durat > 0s", "Fleet benchm").
  - **Quota Progress Cards Stacking**: In `modules/settings/super_admin_panel.php`, normalized quota cards to responsive `<div class="col-12 col-sm-6 col-xl-3">` with stacked metric label, numerical quota, progress bar, and percentage subtext.
  - **Universal Dropdown Chevron Icons**: Fixed missing dropdown icons across all `<select class="form-select">` and `<select class="form-select-sm">` by providing explicit SVG chevron background icons and right-padding (`padding-right: 2.25rem !important;`), and enhanced all `.dropdown-toggle` buttons with neat chevron carets and smooth open rotation.
  - **Natural Card Background Tinting**: Added subtle natural gradient backgrounds (`linear-gradient(180deg, #FFFFFF 0%, #FAFAFC 100%)`) with soft border definition (`#E2E8F0`) for all cards, plus semantic natural tint palettes (Success/Green, Primary/Purple, Warning/Amber, Danger/Red, Info/Sky Blue, Neutral/Slate) with 3px top accent borders for `.metric-card` and `.stat-card`.
  - **Browser Cache Invalidation**: Added `?v=<?= filemtime(...) ?>` query parameters to `header.php`, `index.php`, `forgot-password.php`, and `CallNowSignUp.php` to immediately load updated CSS without browser cache persistence.
- **Profile Page Natural Redesign & MySQL Photo Storage with Mobile API Sync (2026-11-03)**:
  - **Profile Page Natural Redesign**: Overhauled `profile.php` with natural card backgrounds, 96px circular avatar with camera overlay, live JavaScript `FileReader` client-side image preview, and natural security stat indicators.
  - **Direct MySQL Picture Storage**: Added `profile_picture_blob` (`MEDIUMBLOB`) and `profile_picture` (`LONGTEXT` data URI) columns to `TBL_USERS` with auto-schema self-healing in `php_scripts/config.php`. Profile pictures are saved as both binary data and Base64 string directly in MySQL alongside disk cache.
  - **Mobile API Photo Delivery**: Updated `getFullUserProfileData()` in `php_scripts/api_auth.php` and `api/v1/auth/index.php` (`/me`, `/profile`, `/user`, `/login`, `/refresh`) to return `profile_photo_url`, `profile_picture` (Base64 data URI), `profile_picture_url`, `avatar_url`, and `profile_photo`.
  - **Direct MySQL Photo Stream Endpoint**: Added `GET /api/v1/auth/photo` and `/avatar` to stream the image binary directly from MySQL with `Content-Type: image/jpeg` and caching headers.
  - **Topbar Avatar Sync**: Updated `php_scripts/topbar.php` to display the user's uploaded profile picture in the topbar navigation avatar ring.
- **UI / UX Polish for Card Bounds, Dropdown Chevrons, and Natural Styling (2026-11-03)**:
  - **Card Content Overflow Prevention**: Constrained `.metric-card-body` to `flex: 1 1 0%`, `min-width: 0`, and `overflow: hidden`, preventing stat badges (e.g., `Interested / Sales`) from breaking through card boundaries.
  - **Metric Card Collision Fix in Reports & Dashboards**: Standardized `.col-xl col-lg-4 col-md-6 col-sm-6` responsive grid columns and vertical flex containment in `Reports.php` and `leads_dashboard.php`, eliminating card overlap and text clipping.
  - **Resource Quota Wrapping**: Updated `super_admin_panel.php` tenant quota values to align numerators, denominators, and units cleanly with baseline flex, preventing awkward line breaks for large counts.
  - **Universal Dropdown Chevrons**: Applied high-contrast SVG arrow icons across all native `select` and `.form-select` controls with dedicated padding-right, and added rotating carets to all `.dropdown-toggle` buttons.
  - **Natural Card Tinting & Soft Badges**: Updated `.card` and `.crm-card` with soft natural off-white gradients and subtle borders, alongside pastel semantic badge themes (`bg-success`, `bg-warning`, `bg-danger`, `bg-purple`, `bg-info`, `bg-secondary`).
- **Telecalling CRM End Goals Implementation & Verification (2026-11-03)**:
  - **Goal 1 (Server Data Upload)**: Verified dual-tier architecture. Temporary DB (`TBL_TEMP`) serves test calling batches; admin can inspect quality and bulk-delete poor test data directly without affecting `TBL_MAIN`. Main Database (`TBL_MAIN`) serves as the permanent enterprise calling and data logs storage repository.
  - **Goal 2 (Mobile One-by-One Updates)**: Telecaller mobile app updates call status one-by-one via `POST /api/v1/telecaller/calls/{id}/complete` (and `/submit_call`). Updates status, timestamps (`LAST_DIALED_DATE_TIME = NOW()`), increments `CALL_COUNT`, clears active queue leases (`BATCH_ASSIGNED_AT = NULL`), and records full telemetry in `TBL_CALL_LOGS` with timing tiers (`CONNECTED_SHORT`, `CONNECTED_CONVERSATION`, `NOT_CONNECTED`).
  - **Goal 3 (Leads Generation, Pipeline & Reports)**: When telecallers submit positive call results (`Interested`, `Interested / Hot`, `Lead`, `Converted`), `syncCallToLeadsAndPipeline()` automatically creates/updates CRM leads in `TBL_LEADS` (`lead_stage = 'Hot'`, `priority = 'High'`), auto-promotes temporary contacts to `TBL_MAIN` to guarantee permanent customer IDs, makes self leads visible in mobile `GET /telecaller/leads`, and exposes performance analytics in mobile `GET /telecaller/reports/summary` and web `modules/logs/Reports.php`.
  - **Goal 4 (Concurrency, 15-Minute Leases, Sorting & 3-Month Protection)**:
    - **Concurrency**: Wrapped batch allocation and single-call fallback in MySQL transactions with `FOR UPDATE` row-locking, guaranteeing one number to one telecaller at a time with 0 collisions.
    - **15-Minute Lease**: Configured 15-minute lease duration (`BATCH_ASSIGNED_AT < NOW() - INTERVAL 15 MINUTE`) auto-releasing uncalled records.
    - **Queue Auto-Fallback**: `GET /batch-leads` and `GET /next-call` deplete eligible Temporary DB records first; Main DB is used only after no eligible Temporary record remains.
    - **Oldest Dialed Sorting**: Main DB records are prioritized by fresh uncalled first (`LAST_DIALED_DATE_TIME IS NULL`), followed by oldest dialed (`LAST_DIALED_DATE_TIME ASC`).
    - **Strict 3-Month (90-Day) Cooldown**: Every dialed phone number is blocked for all telecallers for 90 days, including duplicate records in either database. The queue does not exempt the officer who made the earlier call.
    - **Activity Protection**: A number dialed > 90 days ago can only be re-allocated to another telecaller if NO activity exists in the system (blocked if an active lead in `TBL_LEADS`, scheduled future follow-up, or recent call in `TBL_CALL_LOGS` within 90 days exists).
  - **Verification Suite**: Created `tests/test_telecaller_crm_goals.php` (20/20 assertions passing 100%) and verified `tests/test_api_module.php` (43/43 assertions passing 100%). Total 63/63 automated test assertions passing.
- **Sidebar Collapsible Accordion & Dashboard Shortcut Directory (2026-11-03)**:
  - **Sidebar Collapsible Menus**: In `php_scripts/sidebar.php`, converted static sidebar navigation sections (Workspace, Leads & Pipeline, Data Management, Activities & Reports, Users & Teams, Settings & Admin) into collapsible accordions. On page load, only the section matching the current URL is expanded (`is-open is-active`); all other sections remain collapsed (`is-collapsed` with `display: none;`). Added explicit `onclick="toggleSidebarSection(this)"` with inline fallback handler and CSS visibility rules (`.app-sidebar-section.is-collapsed .app-sidebar-section-collapse { display: none; }`), eliminating race conditions and browser cache failures. Added `?v=<?= filemtime(...) ?>` to `sidebar.js` and `theme.js` in `footer.php`.
  - **Dashboard Reports & Analytics Spotlight**: In `dashboard.php`, added a prominent Featured Reports Spotlight Banner right below the primary KPI cards. Includes a direct primary CTA button to `modules/logs/Reports.php`, quick date-preset jump buttons (`Today's Report`, `Yesterday`, `This Month`, `Last 30 Days`), and live operational metric cards for Dialed, Connected, and Connect Rate, with direct links to `call_history.php` and `manage_activity.php`.
- **Premium Modern SaaS Dashboard Redesign (2026-11-12)**:
  - Redesigned `dashboard.php` to match modern Indigo-Violet SaaS aesthetic (`#6D3BFF`, `#8B5CF6`, `#2563EB`, `#16A34A`, `#F59E0B`, `#F43F5E`) based on reference redesign specification without altering sidebar or top navbar.
  - Added `assets/css/dashboard-premium.css` for scoped styling, 18-20px rounded cards, subtle shadows, and responsive grid layout.
  - Implemented 8-card KPI grid with pastel backgrounds, distinct borders, and bottom sparklines (Calls Today, Connected, Connect Rate, Active Callers, Hot Leads, Pipeline Leads, Fresh Pending, Main Database).
  - Main analytics section with two columns (62% Left for Call Performance & Disposition Analytics with Chart.js Area & Donut charts, 38% Right for Real-Time Calling Snapshot & Hourly Activity Histogram).
  - Preserved all existing role-gated CRM module shortcuts and operational fleet status. Tested with 25/25 passing web page tests.
  - **All Sections & Operational Modules Directory**: Added a comprehensive 6-card shortcut directory on `dashboard.php` representing all 6 CRM modules (Reports, Leads, Database, Users & Teams, Settings, Profile), fully role-gated via `can(...)` with direct links and descriptions.
  - **UI Alignment Polish**: In `modules/leads/leads_dashboard.php`, normalized search input to `form-control-sm` and `input-group-sm` to perfectly align with `btn-sm`.
- **Sidebar Sub-menu Link Switching, Card Format Normalization, Natural Background Tints & Universal Dropdown Chevrons (2026-11-03)**:
  - **Sidebar Section Switching & Sub-menu Visibility**: Resolved double-toggle race conditions between inline event handlers and external script listeners. Standardized `onclick="toggleSidebarSection(this, event)"` on all 6 sidebar section headers and removed conflicting inline `style="display: none;"` on `.app-sidebar-section-collapse`. Clicking any section automatically expands `document.body` if in collapsed rail mode, closes other sections, and sets `.style.setProperty('display', 'block'/'none', 'important')` so sub-menu links are immediately visible and clickable.
  - **Infallible Global `url()` Helper**: Added `url()` definition directly inside `php_scripts/config.php` and wrapped it in `if (!function_exists('url'))` in both `config.php` and `header.php`, preventing fatal "Cannot redeclare url()" HTTP 500 error on page loads.
  - **KPI & Stat Card Overflow Fix**: Fixed horizontal squishing and text clipping on narrow viewports in `modules/logs/Reports.php` ("Duration > 0s", "Fleet benchmark") by ensuring vertical flex direction (`flex-direction: column !important; justify-content: flex-start !important;`), explicit card padding (`p-3`), and `text-nowrap` on numerical values.
  - **Resource Quota Wrapping**: In `modules/settings/super_admin_panel.php`, replaced `flex-wrap` with `text-nowrap` on tenant quota numbers (`4 / 10`, `6 / 5`, `58,818 / 500,000`, `21.64 MB / 500 MB`) so fractions never split vertically across multiple lines.
  - **Universal Dropdown Chevrons**: Replaced fragile URL-encoded SVGs with crisp, browser-universal Base64-encoded SVG downward chevrons on all `<select>`, `.form-select`, and `.form-select-sm` inputs with dedicated 2rem right padding, and ensured rotating carets on all `.dropdown-toggle` and `[data-bs-toggle="dropdown"]` buttons.
  - **Natural Card Coloring**: Refined card backgrounds across the entire project (`.card`, `.crm-card`, `.metric-card`, `.stat-card`, `.card-header`) with subtle natural gradients (`linear-gradient(180deg, #FFFFFF 0%, #F9FAFB 50%, #F3F4F6 100%)`), soft slate borders (`#E2E8F0`), and pastel semantic color tints (Green, Purple, Amber, Red, Sky Blue).

## Leads and Pipeline Verification (2026-11-05)

- Added `tests/test_leads_pipeline.php`, which runs the real PHP request handlers in isolated sessions using disposable customer, lead, and user fixtures. Covers creation, duplicate prevention, rejection before underwriting, workflow progression and login gates, notes, precise follow-up times and completion, bank cloning, reassignment, access denial, permission revocation, filters, pagination, page rendering, output escaping, CSRF, and deletion cleanup.
- Fixed broken auth include paths on seven lead actions, missing permission gates, constant-by-reference insert failures, the lead update bind signature, missing previous-stage selection, premature rejection blocking, missing successful-login gates for sanction/disbursal, truncated follow-up times, stale next appointments after completion, clone parameter mismatch and inherited terminal status, and the create form duplicate-check URL.
- Lead deletion now removes dependent notes/follow-ups/assignment history in a transaction and detaches surviving bank applications. The login-status schema accepts REWORK_PENDING, matching the edit form.

## Completed Fix (2026-12-07): API Token Column Size (follow-up API auth)
- **`api_tokens.token` column**: Altered from `varchar(64)` to `varchar(128)` because `sha256:`-prefixed token digests require 71 characters. The 64-char limit truncated digests on token migration/issuance, causing subsequent Bearer token validation to fail with "Invalid or inactive API token" for all telecaller/follow-up API endpoints.

## Remaining Known Issues (not yet fixed)
- Default admin password remains the seeded value on purpose until it is rotated after deployment. Do not commit a replacement hash unless that rotation has happened.
- Mixed procedural/OO `mysqli` style.
- SMTP delivery must be configured and verified on the deployment host.

## Audit fixes (2026-12-03)
- Web root denies `php_scripts`, `scratch`, `database`, `docs`, `handover`, and the markdown guides. Uploads reject PHP and SVG.
- Mobile follow-ups, lead reads, stage moves, team lists, and call history use `getAuthorizedUserIds()`. CRM lead GET reads `leads_table` by `lead_id`.
- API tokens are stored as `sha256:` digests. A new mobile login revokes that user's previous Mobile App tokens. Existing plaintext tokens are hashed once.
- Sessions re-check `STATUS = Active`, use HttpOnly/SameSite/Secure cookies, and idle out using `app_settings.session_timeout` (seeded at 30 minutes).
- Login and DataTables errors no longer return SQL text or file paths. `?debug=1` no longer unlocks API traces.
- Schema self-heal and the DND backfill run once per database, then stop via `app_settings` markers.
- CSV imports land in the system temp directory under a random name. Logos no longer accept SVG. Role names match exactly. Dark theme can be saved.

## Full project and Android audit (2026-11-05)

- `tests/run_project_audit.php` clones the configured database to a uniquely named `callnow_audit_*` database, starts two loopback PHP servers, runs every `test_*.php` entry point plus the page audit, records pass/fail output, and retains the audit database and JSON report in the system temp directory for investigation. It does not run destructive suites on the working database. Legacy user test entry points now use the real isolated-request workflow suite instead of reusing global sessions/constants incorrectly.
- Added Android HTTP contract, simultaneous-worker, web form authentication, password reset, and web data/CSV workflow suites. Integration details and remaining device checks are in `project-context/ANDROID_INTEGRATION.md`.
- Call endpoints share one transactional handler, validate JSON/durations/timestamps/recording URLs, scope customer detail/update access, support optional per-user `client_call_id` retry deduplication, preserve timestamps consistently, and return generic server errors. API preflight works before authentication; explicit user permission denials override role grants.
- Fixed permission-editor parameter types, unsafe user role/team/status submission, working-directory-dependent includes, corrupted text notes in customer edits, upload header/count bugs, missing CSV task CSRF/ownership checks, API request user-agent logging, and disabled-API enforcement. Internal tests and project context are blocked through Apache.
- Fresh-install call-log SQL now matches the runtime schema, including retry keys. The runtime adds missing retry columns/indexes through `ensureApiSchema()`.

## Conventions for Future Changes
- **Auth bootstrap**: `php_scripts/auth.php` (canonical) — include at top of every protected page
- **Role checks**: `can($key)` / `requirePermission($key)` / `requireAnyPermission([...])` is the SOLE access gate. `isAdmin()`/`isManager()`/`isSupervisor()`/`isOfficer()` remain as convenience helpers for data-scoping only, not page gates.
- **CSRF**: call `ensureCsrfToken()` (done in auth.php automatically); add `<?= csrfField() ?>` in forms;verify via `verifyCsrfToken()` on POST
- **DB queries**: always use prepared statements (`$link->prepare` + bind_param); never concatenate user input
- **Output escaping**: always `htmlspecialchars($val, ENT_QUOTES, 'UTF-8')`
- **Activity logging**: `logActivity($link, $type, $description)` from auth.php
- **URLs**: use `url('path')` helper from header.php or `APP_BASE . 'path'`
- **Charset**: utf8mb4 is set globally in config.php — no need to set per-page
- **Super admin limits**: call `ensureSuperAdminSchema($link)` before any limit check; use `checkUserLimit()`, `checkApiTokenLimit()`, `checkStorageLimit()` before destructive actions; use `getLimitUsageSummary()` for dashboard stats; log violations via `logLimitViolation()`. Gate the panel with `isSuperAdmin()`.
- **Debug**: `display_errors` only on when `APP_DEBUG=1` env var set
- **CSS architecture**: `header.php` includes Bootstrap CSS, Bootstrap Icons, and `app-theme.css` centrally. Module pages should NOT include their own `<link>` tags for these. Only add minimal page-specific `<style>` blocks when needed. Standalone pages (index.php, forgot-password.php, CallNowSignUp.php) keep their own `<head>` but should use theme classes.
- **Page pattern**: Protected pages set `$pageTitle` then `include header.php` at top, `include footer.php` at bottom. No `<!DOCTYPE>`, `<html>`, `<head>`, or `<body>` tags in module pages.
- **Sidebar**: Fixed left column with collapsible `data-sidebar` states (`expanded`, `collapsed`, `mobile-open`). Mobile uses overlay + backdrop via `sidebar.js`. Body scroll locked when mobile sidebar open.

## Upload Data Page Modernization & Bug Fixes (2026-11-05)

- **Modern Coloring**: Replaced plain white UI with violet gradient module header (`#6D45F9 → #4A3CB8`), tinted card backgrounds (`#f3f0ff → #ffffff`), soft borders (`#e9ecef`), drop shadow elevation, and semantic status badges (success/warning/danger/info).
- **Drop Zone**: Enhanced dashed file drop zone with hover lift, violet hover wash, radial gradient overlay, and file info display (name + size).
- **Metric Cards**: Color-coded KPI cards — Processed (dark), Inserted (green), Duplicates (amber), Invalid (red) — with subtle shadows and hover lift.
- **Progress Modal**: Gradient modal header, animated striped progress bar, result alert with close button, and close-btn disabled during active processing.
- **Reset Button**: New "Reset" action clears file input, drop zone, preview, and form options with notification feedback.
- **Critical Bug Fix**: `processUploadBatch()` JavaScript was omitting `csrf_token` in the batch-processing AJAX POST, causing all chunked uploads to fail with 403. Now sends `csrf_token` via `FormData`, matching server-side `verifyCsrfToken()` check.
- **CSV Preview Parser**: Replaced naive `split(',')` with a proper RFC-4180-style parser that respects double-quoted fields containing commas, newlines, and escaped quotes (`""`).
- **Optional Header Fallback Fix**: When optional columns (name, company, package, other info) are missing from the header, they now default to empty string instead of incorrectly falling back to positional column 0.
- **Empty States**: Added centered empty-state styling for preview area and log accordion when no data is present.
- **Tests Verified**: Mobile normalization (`+91`, `0`, leading zeros), canonical header mapping, quoted-field CSV parsing, header alias resolution, and duplicate-key detection logic all validated.

## Mobile App & Telecaller Sync / Filtering Enhancements (2026-11-12)

- **Target Bank Selection & Custom Input**:
  - In `leads_screen.dart` (`_showAddLeadModal`), added `isExpanded: true` and `selectedItemBuilder` on all dropdowns (`Target Bank`, `Initial Stage`, `Priority`, `Temperature`), eliminating text clipping and `RenderFlex overflowed by X pixels` errors on long bank names (such as "Punjab National Bank (PNB)" or "State Bank of India (SBI)").
  - Added `+ Other / Custom Bank` option: when selected, dynamically displays an editable `TextFormField` (`customBankCtrl`, label: "Enter Target Bank Name *") allowing users to enter custom/unlisted bank names.
  - Form validation and submission seamlessly forwards either the selected partner bank or the typed custom bank name via `loginBank`.
- **Follow-Up Section User Scoping & Cross-Contamination Fix**:
  - **Backend (`api/v1/telecaller/index.php`)**: Added default scope `scope=mine`. Restricts query to `(f.user_id = ? OR l.assigned_to = ?)` for the authenticated user, fixing a critical leak where Admins, Managers, and Super Admins received all company follow-ups by default. Added `scope=all` restricted to management roles (company-wide) or supervisors (team-wide). Count query now properly joins `tbl_leads` so `l.assigned_to` resolves cleanly.
  - **Mobile Model (`followup_model.dart`)**: Added `userId` and `officerName` to `FollowupModel` with full JSON serialization and copy constructors.
  - **Mobile Service (`followup_service.dart`)**: Storage key is now partitioned by logged-in user (`callnow_saved_followups_uid_${userId}`). Added `clearLocalCache()` called on logout in `ConfigService.clearAuthData()`. `syncWithServer(scope: 'mine')` enforces client-side data isolation, discarding stale or foreign follow-ups.
  - **Mobile UI (`followup_screen.dart`)**: Added a scope toggle pill (`My Follow-ups` vs `All Team Follow-ups`) for Admin/Manager/Supervisor roles. Follow-up cards now render an officer badge (`👤 Officer: <Name>`) when viewing team records.

## Completed Feature (2026-11-12): Comprehensive Mobile App & CRM API Parity Audit & Fixes
- **Mobile Password Reset via OTP (`api/v1/auth/index.php`)**:
  - Implemented `POST /api/v1/auth/forgot-password` (and aliases `/auth/send-otp`, `/auth/reset-password/otp`, `/auth/password/email-otp`): verifies active user, generates 6-digit numeric OTP, saves sha256 hash in `password_reset_tokens` (15-min expiry), sends email notification, and returns success JSON.
  - Implemented `POST /api/v1/auth/reset-password` (and aliases `/auth/verify-otp-reset`, `/auth/password/reset`): validates OTP hash against `password_reset_tokens`, updates bcrypt password in `TBL_USERS`, expires the token, revokes active `TBL_API_TOKENS`, and returns success JSON.
- **Lead Creation & Update Full Field Persistence (`api/v1/telecaller/index.php`)**:
  - `POST /telecaller/leads`: Now persists all financial and banking fields (`loan_type`, `login_bank_name`, `bank_name`, `net_salary`, `salary_account`, `priority`, `lead_stage`, `next_followup_at`, `lead_status_new`, `NAME`, `MOBILE`, `COMPANY_NAME`, `OTHER_INFO`) into `TBL_LEADS` on both insert and update.
  - `PUT /telecaller/leads/$id`: Now synchronizes updates to `TBL_LEADS` simultaneously with `TBL_MAIN`/`TBL_TEMP`, preventing data divergence between web pipeline board and mobile screens.
- **Background Call Tracking & Phone Resolution (`api/v1/telecaller/submit_call.php`, `call_tracking_service.dart`)**:
  - Updated `submit_call.php` to handle non-integer or > 2,147,483,647 phone numbers in `record_id` and explicit `phone_number`/`mobile` fields. It searches `TBL_MAIN` and `TBL_TEMP` by 10-digit mobile number, or automatically creates a contact record in `TBL_MAIN` for external dialed calls, completely eliminating HTTP 400 integer validation errors and HTTP 404 missing record errors during background call logging.
  - Aligned `call_tracking_service.dart` to send `phone_number` and `mobile` in background call sync payloads.
- **Follow-up Creation Fallback by Phone (`api/v1/telecaller/index.php`, `api_service.dart`, `followup_service.dart`)**:
  - Updated `POST /telecaller/follow-ups` to accept `phone_number` and `customer_name` when `lead_id` and `client_contact_id` are absent. Resolves existing contact in `TBL_MAIN` or `TBL_TEMP` by 10-digit mobile number, or auto-creates contact in `TBL_MAIN`, associating the follow-up record cleanly.
  - Updated `ApiService.createServerFollowup` and `FollowupService.addFollowup` to forward `customerName` and `phoneNumber`.
- **Verification**:
  - All 9 test suites in `tests/run_project_audit.php` passed with exit code 0 (25 web audit, 25 web pages, 5 concurrency, 67 android integration, 46 api module, 39 users module, 31 users view, 10 web auth, 27 web data workflows).
  - `dart analyze` on Flutter app passed with 0 issues.
## Completed Feature (2026-11-14): Comprehensive RBAC Filter Enforcement & Super Admin Exclusion
- **Super Admin Exclusion from User Filters & Salesperson Dropdowns**:
  - `modules/leads/lead_pipeline.php`: Replaced raw unfiltered `SELECT ID, NAME FROM users WHERE STATUS = 1` query with `getLeadAssignableUsers($link)` and applied `getAccessibleUserIds($link)` for lead query scoping.
  - `modules/leads/lead_common.php`: Hardened `getLeadAssignableTBL_USERS` to filter by `(STATUS = 'Active' OR STATUS = '1' OR STATUS = 1)`, explicitly exclude `ROLE != 'Super Admin'` and `ID NOT IN (getSuperAdminUserIds)`, and enforce strict team scoping for non-admin roles with fail-closed fallback.
  - `modules/leads/lead_list.php`: Added `(u.ROLE != 'Super Admin' OR u.ROLE IS NULL)` to distinct assigned names query.
  - `modules/database/data_management_main.php` & `data_management_temporary.php`: Scoped `$telecallers` list via `getAccessibleUserIds($link)` and excluded `ROLE != 'Super Admin'` and `getSuperAdminUserIds($link)`.
  - `modules/logs/manage_activity.php` & `manage_activity_data.php`: Scoped user list `$TBL_USERSList` and activity query using `getAccessibleUserIds($link)` and excluded Super Admin accounts.
  - `modules/logs/call_history.php` & `call_history_data.php`: Scoped telecallers by `getAccessibleUserIds($link)` and excluded Super Admin records for non-Super Admin callers.
  - `api/v1/telecaller/index.php`: Added `ROLE != 'Super Admin' AND ID != 1` to `/team-officers` user discovery queries.
- **Verification**:
  - `tests/test_verify_filter_rbac.php`: Supervisor (ID 3), Manager (ID 2), Admin (ID 7), and Officer (ID 4) verified with 0 leaks of Super Admin accounts.
  - Multi-tenant architecture suite passed (26/26 tests passing).

- **Incoming Callback Auto-Tracking & Post-Call Action Prompt**:
  - **Backend (`api/v1/telecaller/index.php`, `submit_call.php`)**: Added `GET /telecaller/lookup-contact` endpoint to resolve contact details across `TBL_LEADS`, `TBL_MAIN`, and `TBL_TEMP` by 10-digit phone number. In `submit_call.php`, normalized phone numbers using `substr($cleanPhone, -10)` to reliably match Indian incoming numbers (`+91...` or `0...`).
  - **Native Android (`MainActivity.kt`)**: Added `getRecentCallLogs` method channel invoking `CallLog.Calls.CONTENT_URI` to inspect recent incoming and outgoing calls with durations, timestamps, and caller types.
  - **Mobile Service (`call_tracking_service.dart`)**: Background listener stores pending post-call metadata in `SharedPreferences` when an incoming call connects with `duration > 0`, and auto-submits call to CRM with status `Incoming Connected`. Added `getRecentCallLogs`, `getPendingPostCall`, and processed call caching.
  - **Mobile UI (`incoming_call_action_dialog.dart`, `home_screen.dart`)**: On app resume, checks for pending connected calls/callbacks. Displays `IncomingCallActionDialog` with previous status badge (e.g. `Was: Ringing`), talk duration, and 3 quick action tabs: Quick Status Update, Convert to CRM Lead, and Schedule Follow-up.
- **Leads Differentiation for TL & Managers (`api/v1/telecaller/index.php`, `leads_screen.dart`, `crm_lead.dart`)**:
  - Added `GET /telecaller/team-officers` for hierarchical team and member discovery.
  - Enhanced `GET /telecaller/leads` with `scope` (`mine`, `team`, `all`), `team_id`, and `user_id` filtering. Joined `TBL_TEAMS` and `TBL_USERS` to return `assigned_user_id`, `assigned_user_name`, `team_id`, `team_name`, and `is_own_lead`.
  - In `leads_screen.dart`, added `_buildManagementFilterBar()` with scope toggle pills, team dropdown, and officer dropdown. Updated cards with ownership badges (`👤 My Lead` vs `👤 Officer: [Name] • [Team]`).
- **Submit Call Result 400 Fix (`php_scripts/api_auth.php`)**:
  - Whitelisted `loan_qualification`, `loan_details`, and `qualification` associative arrays in `apiReadJson()` validator to allow rich loan payloads.
- **Verification**:
  - `tests/run_project_audit.php`: All 9 test suites passed with exit code 0 (68/68 android integration assertions).
  - `dart analyze` in Flutter app: 0 issues found (0 errors, 0 warnings).

## Completed Goal (2026-11-14): Comprehensive Automated Test Suite Expansion & Quality Audit
- **New Test Fixtures**:
  - `tests/fixtures/test_teams.sql`: Seeds Alpha & Beta teams with designated managers and supervisors.
  - `tests/fixtures/test_users.sql`: Seeds deterministic test users across roles (Super Admin, Admin, Manager, Supervisor Alpha/Beta, Officer Alpha/Beta, Suspended Officer) with bcrypt passwords.
  - `tests/fixtures/test_permissions.sql`: Seeds custom test role (`Quality Analyst`), role permissions matrix, and per-user overrides.
- **Implemented 8 New Automated Test Suites**:
  - `tests/test_rbac_matrix.php`: 40/40 assertions passing (13 system permission keys, `can()` gates, `canActorAssignRole()` hierarchy, `clearRbacCache()` version bump, per-user overrides, `requirePermission`/`requireAnyPermission`).
  - `tests/test_session_security.php`: Session fixation rotation on login, CSRF verification, 4-hour idle expiration, and login rate limiting (lockout after 5 failed attempts, clear on success).
  - `tests/test_multi_tenant_isolation.php`: 15/15 assertions passing (tenant resolution by code/name, strict database isolation, header resolution, suspended status gating).
  - `tests/test_tenant_provisioning.php`: 16/16 assertions passing (full provisioning lifecycle, schema self-heal, admin user bcrypt verification, duplicate code rejection, status toggling).
  - `tests/test_file_isolation.php`: 10/10 assertions passing (tenant upload directory separation, traversal prevention, CSV formula injection sanitization).
  - `tests/test_lead_pipeline_rbac.php`: 17/17 assertions passing (officer stage move restriction, supervisor edit permission, outsider access rejection, CSRF protection, cascading deletion).
  - `tests/test_report_access.php`: 18/18 assertions passing (`view_reports` gating, supervisor team rollup scoping, officer self-scoping, parameter tampering prevention, Super Admin isolation).
  - `tests/test_web_mobile_api.php`: Preflight OPTIONS, Bearer token lifecycle, profile access, password change validation, email/mobile immutability, telecaller team discovery scoping, phone contact lookup.
- **Baseline Defect Resolution**:
  - `tests/test_web_auth.php`: Fixed tenant registration in master table during audit tests, resolving 5 baseline failures to 10/10 passing.
  - `tests/lib/db_helper.php`: Added `dbLoadFixture()` supporting multi-query SQL fixture imports.
- **Verification**:
  - All 27 automated test suites passed 100% via `tests/run_project_audit.php` in an isolated database environment (`callnow_audit_*`) on loopback ports 8099/8100.
  - Batch PHP syntax check passed across all files with 0 errors.

## Completed Task (2026-11-14): Production Deployment Package Cleanup
- **Removed Test Files & Harnesses**:
  - Deleted `.kilo/` planning directory.
  - Deleted stale test report `project-context/PROJECT_TEST_REPORT.md`.
- **Removed Temporary Artifacts**:
  - Cleared test GIF image uploads and transient directories under `uploads/`.
- **Deployment Assets In Place**:
  - Created [DEPLOYMENT.md](file:///c:/xampp/htdocs/callnowCRM/DEPLOYMENT.md) for production installation and verification.
  - Synchronized [database/hostinger_schema.sql](file:///c:/xampp/htdocs/callnowCRM/database/hostinger_schema.sql) with all 29 database tables.

## Completed Goal (2026-11-14): High-Concurrency Scaling for Multi-User Mobile App Data Requests
- **Problem Addressed**:
  - Previously, `/batch-leads` executed a blocking `SELECT ... FOR UPDATE` with heavy correlated subqueries across 57,000+ records, scanning ~29,000 rows with filesorts. On MariaDB 10.4–10.11 (which lacks `SKIP LOCKED`), concurrent telecaller requests caused lock wait timeouts, deadlocks, and severe MySQL CPU saturation.
- **Architectural Solution Implemented**:
  1. **Atomic Two-Phase Lease Claiming**:
     - Eliminated long-lived transactions and `SELECT ... FOR UPDATE`.
     - Candidate IDs are discovered via read-only queries with zero locks.
     - Telecallers claim batches via atomic primary-key conditional UPDATEs (`UPDATE main_database SET MAINDATABASE_CALL_DIALED_USER = ?, BATCH_ASSIGNED_AT = NOW() WHERE ID IN (...) AND (MAINDATABASE_CALL_DIALED_USER IS NULL OR BATCH_ASSIGNED_AT < (NOW() - INTERVAL 15 MINUTE))`).
     - Exclusively claimed rows are returned via fast indexed read.
  2. **Candidate Pool Sampling**:
     - Candidates are sampled from a pool of up to 150 candidate IDs and shuffled in PHP.
     - If collision contention occurs during peak concurrency, unattempted candidate pool IDs are refilled automatically in an immediate second atomic pass.
  3. **High-Concurrency Composite Covering Indexes**:
     - `idx_main_concurrency_batch` (`MAINDATABASE_CALL_DIALED_STATUS`, `BATCH_ASSIGNED_AT`, `LAST_DIALED_DATE_TIME`, `ID`) on `main_database`.
     - `idx_temp_concurrency_batch` (`CALL_DIALED_STATUS`, `BATCH_ASSIGNED_AT`, `LAST_DIALED_DATE_TIME`, `ID`) on `temporary_database`.
     - `idx_logs_user_daily` (`user_id`, `created_at`, `call_duration`) on `call_logs`.
     - Self-healing checks integrated into `ensureApiSchema($link)` in `php_scripts/config.php` and `database/hostinger_schema.sql`.
  4. **45-Second TTL Dashboard Queue Count Caching**:
     - Implemented per-user 45-second cache in `app_settings` (`cached_queue_counts_{userId}`) for dashboard pending count queries.
     - Reduces 57k-row `COUNT(*)` database scans by up to 98% during repetitive app navigation and post-call returns.
- **Verification & Benchmarks**:
  - `tests/test_high_concurrency_scaling.php`:
    - Dispatched 20 concurrent parallel HTTP requests (`curl_multi`) simulating distinct telecallers at the exact same millisecond.
    - Test 1 (Batch Leads): 20/20 HTTP 200 responses, 143 distinct leads claimed, 0 collisions (zero duplicate assignments), 152ms avg latency.
    - Test 2 (Next-Call Fallback): 20/20 HTTP 200 single lead claims, 0 collisions.
    - Test 3 (Dashboard Caching): Cold query 413ms -> warm cached query 58ms (86% latency reduction).
  - Clean batch linting across all PHP files in repository with 0 syntax errors.

## Completed Goal (2026-11-14): Permanent & Irreversible DND (Do Not Disturb) Enforcement
- **Requirement & Problem Addressed**:
  - Guarantee that once a phone number is registered or marked as DND (Do Not Call), it can **never be called under any condition** across the entire CRM ecosystem (mobile app queues, fallback dials, direct dials, contact lookup, call submissions, CSV ingestion, manual customer entry, status updates, or lead conversions).
  - Unmark/restore actions are permanently removed—once DND, always DND.
- **Architectural Solution Implemented**:
  1. **Centralized DND Registry (`dnd_registry`)**:
     - Dedicated table `dnd_registry` (`id`, `phone_number` VARCHAR(15) UNIQUE, `reason`, `source`, `created_by`, `created_at`).
     - Added to `database/hostinger_schema.sql` and `ensureApiSchema()` in `php_scripts/config.php` with self-healing creation and auto-backfill from legacy records in `main_database` and `temporary_database`.
     - Standard 10-digit phone normalization (`substr(preg_replace('/\D/', '', $phone), -10)`) used across all PHP checks and SQL queries (`dr.phone_number = RIGHT(REGEXP_REPLACE(col, '[^0-9]', ''), 10)`).
  2. **Zero-Leak API Queue Defense**:
     - `/batch-leads` strictly excludes any number present in `dnd_registry` from both Temporary and Main database candidate pools.
     - `/next-call` strictly excludes any number present in `dnd_registry`.
     - Queue count calculation queries exclude `dnd_registry` records to ensure accurate pending tallies.
  3. **Direct-Dial & Contact Lookup Blocking**:
     - `/lookup-contact`: Pre-dial check returns `is_dnd: true, is_callable: false, dnd_reason: ...` whenever the queried phone matches `dnd_registry`.
     - `/calls/validate-dial` and `/validate-dial`: Dedicated pre-dial validation endpoint returns HTTP 403 Forbidden with an error message if an agent attempts to initiate a call to a DND number.
  4. **Call Submission Guard & Auto-Sync**:
     - `api/v1/telecaller/submit_call.php`: Rejects call logging attempts on existing DND numbers with HTTP 403 Forbidden unless the submission is the initial transition into DND status.
     - When marked DND: Phone is atomically upserted into `dnd_registry`, all customer records across `main_database` and `temporary_database` are set to `Do Not Call`, open follow-ups are cancelled, active batch leases are cleared, and lead conversion is blocked.
  5. **Data Ingestion & Admin Guards**:
     - `upload_data.php`: CSV pre-filter matches normalized phone numbers against `dnd_registry`. DND numbers are automatically discarded with a count reported in `$stats['dnd_skipped']`.
     - `add_single_number.php`: Blocks insert/update if number exists in `dnd_registry`.
     - `add_update_status.php`: Blocks changing DND numbers to callable statuses; auto-registers new 'Do Not Call' statuses into `dnd_registry`; blocks bulk ID updates from overwriting DND records.
     - `data_management_main.php` & `data_management_temporary.php`: Blocks updating DND rows to callable status.
     - `ViewDND.php` & `ViewDND_data.php`: "Unmark DND" / restore action permanently removed and replaced with a non-clickable "Permanent DND" badge. Any attempt to unmark returns a permanent immutability error.
- **Verification**:
  - `tests/test_dnd_absolute_enforcement.php`: 15/15 assertions passed (100%):
    - Schema exists with UNIQUE constraint on `phone_number`.
    - `/batch-leads` queue exclusion.
    - `/next-call` single call exclusion.
    - `/lookup-contact` `is_dnd: true`, `is_callable: false`.
    - `/calls/validate-dial` HTTP 403 block.
    - Submit call on existing DND rejected with HTTP 403.
    - Mark new number DND enters `dnd_registry` and syncs both databases.
    - CSV upload pre-filters and auto-skips DND numbers.
    - Add single number manual addition blocks DND numbers.
    - ViewDND unmark action rejected as permanent.
  - `tests/test_high_concurrency_scaling.php`: Re-verified 20 concurrent requests under DND filters; 0 collisions, 100% success.
  - Zero PHP syntax errors across repository.

## Completed Goal (2026-11-14): Centralized Phone Normalization & Country Code (+91) Engine
- **Requirement**:
  - Automatically detect country codes (`+91`, `91`, leading `0`, punctuation/spaces) across all upload and entry channels, store clean 10-digit Indian mobile numbers uniformly, and format them for dialers and UI display.
- **Architectural Solution Implemented**:
  1. **Centralized Helper (`php_scripts/phone_helper.php`)**:
     - `normalize_indian_phone($raw, $requireMobileSeries = true)`: Strips non-digits, strips `91` (if 12 digits), strips `0` (if 11 digits), or extracts last 10 digits; validates `/^[6-9]\d{9}$/`.
     - `format_indian_phone($digits, $format)`: Produces `e164` (`+919876543210`), `display` (`+91 98765 43210`), `dial_uri` (`tel:+919876543210`), and `national` (`09876543210`).
     - Required automatically in `php_scripts/config.php`.

## Completed Goal (2026-11-16): Controllable Users CRUD for Manager & Supervisor Roles
- **Requirement & Problem Addressed**:
  - Managers and Supervisors were unable to view the Users section in the CRM sidebar (`users_view.php` and `users_add.php`) and received access denied errors.
  - Root cause: `hostinger_schema.sql` had a typo seeding `manage_TBL_USERS` and `manage_TBL_TEAMS` into `role_permissions` instead of `manage_users` and `manage_teams`, and `Supervisor` had `manage_users = 0`.
  - Required full CRUD capability for both roles strictly scoped to their **controllable personnel**.
- **Architectural Solution Implemented**:
  1. **RBAC & Schema Fixes**:
     - Corrected `manage_TBL_USERS` and `manage_TBL_TEAMS` in `database/hostinger_schema.sql`.
     - Enabled `'manage_users' => 1` for `Supervisor` in `php_scripts/permissions.php` and `database/hostinger_schema.sql`.
     - Created idempotent server DB migration: `database/migrations/2026_11_16_manager_supervisor_users_access.sql`.
     - Integrated self-healing in `ensureHierarchySchema()` in `php_scripts/hierarchy_engine.php` to heal live tenant databases on connection.
  2. **Hierarchy-Scoped Role Assignment (`canActorAssignRole`)**:
     - `Supervisor`: Can create or assign `Officer` role only.
     - `Manager`: Can create or assign `Supervisor` and `Officer` roles only (cannot create Admins or Super Admins).
  3. **User Directory Scoping (`modules/users/users_view.php`)**:
     - Role & Team dropdown filters dynamically scoped so Supervisors/Managers only see their authorized options.
     - User tables strictly limited via `getHierarchyUserFilterSQL` to controllable subordinates (and self). Admins and other teams' personnel are hidden.
  4. **Form Scoping & Edit Guard (`modules/users/users_add.php`)**:
     - Edit access enforced via `canUserAccessTargetUser`: attempts to edit personnel outside controllable hierarchy return HTTP 403 Forbidden.
     - Role field: locked to `Officer` for Supervisors; choice between `Supervisor` and `Officer` for Managers; locked on self-edit to prevent self-elevation.
     - Team field: locked to assigned team(s) for Supervisors; choice of managed teams for Managers; locked on self-edit to prevent team detachment.
     - Creation automatically links hierarchy relations (`supervisor_id = USER_ID` for Supervisor-created Officers).
- **Verification**:
  - `tests/test_manager_supervisor_users_crud.php`: 40/40 assertions passed (100%):
    - RBAC permissions for Manager & Supervisor.
    - Role assignment boundaries (`canActorAssignRole`).
    - Directory visibility and hierarchy scoping.
    - Target access guards (`canUserAccessTargetUser`).
    - Team resolution for single and multiple teams.
  - Zero PHP syntax errors across all files.

## Completed Goal (2026-11-16): Reports Manager Filter
- `modules/logs/Reports.php` now validates `?manager=` against the active Admin or Super Admin hierarchy and applies it to report KPIs, charts, performance tables, drilldowns, follow-ups, exports, and persisted report URLs.
- `php_scripts/reporting_engine.php` accepts an optional manager scope for reporting functions. It limits staff-level data to active users with the selected `manager_id` and supervisor rollups to teams managed by that manager.
- `tests/test_team_filter_reports.php` verifies that a manager filter includes only the selected manager's staff; 20/20 assertions pass.

## Completed Goal (2026-11-16): Hierarchy-Safe Admin and Team Assignment
- `modules/users/teams_dashboard.php` validates the Admin, Manager, and Supervisor selected for a team as one active hierarchy branch and rejects forged or cross-branch assignments.
- Team edits and member reassignment now synchronize each affected eligible user’s `TEAM_ID`, `admin_id`, `manager_id`, and officer `supervisor_id` fields.
- Team mutation operations are restricted to the actor’s authorized teams. `modules/users/users_add.php` rejects profile/status changes to same-level or higher-level users by subusers and rejects user-to-team assignments whose hierarchy does not match the selected team.

## Completed Goal (2026-11-16): Single Super Admin Enforcement
- Removed surplus Super Admin accounts from the active tenant, preserving only active user ID 1 (`admin@callnow.com`).
- `modules/users/users_add.php` excludes the Super Admin role from creation options and rejects crafted attempts to create another such account.
- Admin ownership selectors list only standard Admin accounts, preventing a Super Admin from being assigned as a branch owner.
  2. **Channel Integration**:
     - CSV Bulk Upload (`modules/database/upload_data.php`): Ingestion and client preview normalize numbers with `+91`, `91`, or `0`.
     - Single Customer Form (`modules/database/add_single_number.php`): Accepts input with `+91`, spaces, or trunk `0`, normalizes before checking DND, duplicates, and saving.
     - Status Updates (`modules/database/add_update_status.php`): Normalizes phone before update/insert.
     - Leads Pipeline (`modules/leads/lead_insert.php`, `lead_update.php`): Normalizes customer mobile on lead creation and updates.
     - Telecaller API (`api/v1/telecaller/index.php`, `submit_call.php`): Delivers `dial_phone`, `dial_uri`, and `formatted_mobile` on `/batch-leads` and `/next-call`; normalizes phones on `/lookup-contact` and `/validate-dial`.
- **Verification**:
  - `tests/test_phone_normalization.php`: 21/21 assertions passed (100%).
  - `tests/test_dnd_absolute_enforcement.php`: 15/15 assertions passed (100%).
  - Zero PHP syntax errors across repository.

## Completed Goal (2026-11-20): Duplicate Number & Batch Distribution Bug Fixes
- **Root Cause & Identified Bugs**:
  1. **Dialing State Not Reflected in Master Tables**: `startCallLock` updated `lead_reservations` to `DIALING`, but did not update `LAST_DIALED_DATE_TIME` or `CALL_COUNT` on `TBL_MAIN` / `TBL_TEMP`. Unsubmitted calls remained in `Not Called` / `CALL_COUNT = 0` status.
  2. **Batch Release Recirculation Trap**: `releaseBatchQueue` cleared `BATCH_ASSIGNED_AT = NULL` on master tables for unsubmitted leads. Since `LAST_DIALED_DATE_TIME` was still NULL, `queryWaterfallP0` immediately re-picked those exact same leads at the top of the queue.
  3. **Batch Release DIALING State Ignored**: `releaseBatchQueue` only released `state = 'RESERVED'`. In-flight dialed leads remained `state = 'DIALING'`, causing `claimLeadBatch` to repeatedly re-serve the old active batch.
  4. **Faulty Self-Exclusion in Reservation Check**: `isPhoneReservedOrDnd` checked `telecaller_id != ?`, returning false for the caller's own reservations and allowing re-allocation of identical numbers to the same telecaller.
  5. **Fatal SQL Error in Recent Call Log Check**: `isPhoneReservedOrDnd` queried non-existent `phone_number` column in `call_logs`, crashing silently and bypassing the 12-hour cooling check.
- **Engine & API Fixes (`php_scripts/lead_distribution_engine.php`, `api/v1/telecaller/index.php`)**:
  - `startCallLock`: Immediately sets `LAST_DIALED_DATE_TIME = NOW()`, `MAINDATABASE_CALL_DIAL_TIME = NOW()`, and increments `CALL_COUNT` on `TBL_MAIN` and `TBL_TEMP` (both record ID and 10-digit phone match) upon dialing.
  - `releaseBatchQueue`: Releases both `'RESERVED'` and `'DIALING'` states, marks batch `'RELEASED'`, and preserves `LAST_DIALED_DATE_TIME` on master records.
  - `isPhoneReservedOrDnd`: Removes `telecaller_id != ?` self-exclusion; checks DND, active reservations across all callers, 12-hour dialed/completed cooldown in `lead_reservations`, 12-hour dialed timestamp in `TBL_MAIN`/`TBL_TEMP`, 120-minute batch assignment, and 2-hour anti-repeat block per telecaller.
  - `queryWaterfallP0`: Enforces 12-hour dialed/completed cooldown and 2-hour per-telecaller anti-repeat block in SQL.
- **Android Native App (`CallingDeskViewModel.kt`)**:
  - `closeBucketAndLoadNext` & `skipLead`: Auto-submits dialed calls before closing/skipping to prevent losing dial history.

## Completed Goal (2026-11-20): Fix Missing `canManageTeams` Function Error
- **Issue**: Visiting the Teams page (`modules/users/teams_dashboard.php:414`) threw `Fatal error: Uncaught Error: Call to undefined function canManageTeams()`.
- **Root Cause**: An automated replacement had previously renamed `canManageTeams` and `canViewAllTeams` to `canManageTBL_TEAMS` and `canViewAllTBL_TEAMS` in `php_scripts/team_auth.php`.
- **Fix**:
  - Restored `canManageTeams()` and `canViewAllTeams()` in `php_scripts/team_auth.php`, supporting normalized roles (`Super Admin`, `Admin`, `Manager`). Retained `canManageTBL_TEAMS()` and `canViewAllTBL_TEAMS()` as backward-compatibility aliases.
  - Added fallback implementations of `canManageTeams()` and `canViewAllTeams()` in `php_scripts/hierarchy_engine.php` (guarded with `!function_exists`), ensuring any script loading `auth.php` has immediate access to these helpers without missing-function fatal errors.
- **Verification**: Batch lint across all 91 PHP files passed with 0 errors; verified role permissions and team assignment scoping across Super Admin, Admin, Manager, and Supervisor roles.

## Completed Goal (2026-11-21): Comprehensive Number Masking Across All Roles & Reports
- **Identified Issues & Root Causes**:
  1. **Reports Call Logs Audit Trail (`Reports.php:1765`)**: Tab 10 rendered raw unmasked mobile numbers (`$dr['cust_mobile']`) with no role checks or reveal buttons.
  2. **Reports Converted Leads (`Reports.php:1192`)**: Tab 3 rendered raw unmasked mobile numbers (`$l['mobile']`).
  3. **Reports Calling Registry JS Error (`Reports.php:1954`)**: Click handler called `APP_BASE + '/modules/leads/ajax/phone_reveal.php'` where `APP_BASE` was undefined in JS.
  4. **Missing Endpoint Forwarder (`php_scripts/phone_reveal.php`)**: `lead_list.php`, `lead_pipeline.php`, and `leads_dashboard.php` posted to `../../php_scripts/phone_reveal.php`, which had been moved to `modules/leads/ajax/phone_reveal.php`.
  5. **Data Management Reveal Handlers**: `data_management_main.php` and `data_management_temporary.php` DataTables rendered `.phone-reveal-btn` eye buttons but lacked the click handler script.
  6. **Add Update Status Table (`add_update_status.php:404`)**: Recent activity logs table rendered raw unmasked customer phone numbers.
  7. **Role Normalization in `canViewFullPhone()`**: Updated `php_scripts/auth.php` so `canViewFullPhone()` normalizes roles (`getNormalizedRole`) and strictly permits only `Super Admin` and `Admin`. Managers, Supervisors, Officers, and all other users are masked.
- **Implemented Fixes**:
  - **`php_scripts/auth.php`**: `canViewFullPhone()` normalizes roles and grants unmasked view solely to `Super Admin` and `Admin`.
  - **`php_scripts/phone_reveal.php`**: Created forwarder pointing to `modules/leads/ajax/phone_reveal.php`.
  - **`modules/leads/ajax/phone_reveal.php`**: Added support for `CALL_LOGS` / `CALL_LOG` sources and normalized `LEAD` to `LEADS`.
  - **`modules/logs/Reports.php`**: Added conditional masking and eye reveal button in Tab 2 (Client Contacts), Tab 3 (Converted Leads), and Tab 10 (Call Logs Audit Trail); masked phone numbers in CSV/Excel exports for non-admins; added `const APP_BASE` in JS.
  - **`modules/database/data_management_main.php` & `data_management_temporary.php`**: Added `.phone-reveal-btn` click handlers.
  - **`modules/database/add_update_status.php`**: Masked customer mobile in recent logs table.
- **Verification**:
  - Verified role scoping across Super Admin, Admin, Manager, Supervisor, Officer, Telecaller (`Super Admin` & `Admin` = full, all others = masked).
  - Verified bullet masking output format (`••••••7374`).
  - Batch PHP lint across all 95 project files: 0 errors detected.

## Completed Goal (2026-11-21): Telecaller Repeat-Lead Cooldown Repair
- `php_scripts/lead_distribution_engine.php` now prevents a telecaller from receiving a phone number for 24 hours after any reservation, including an expired uncalled reservation. This closes the former 2-hour repeat window.
- Starting a call now immediately records the attempt as `Ringing`, sets the existing canonical `LAST_DIALED_DATE_TIME`, and increments the call count. An unsubmitted call therefore enters the P2 unconnected retry path after the established 4-hour global retry cooldown instead of returning as a fresh P0 lead.
- P0 SQL and the in-memory allocation guard use the same 24-hour per-telecaller reservation exclusion. Cross-user post-dial protection remains 4 hours so P2 retries retain their intended four-hour behavior.
- Fixed duplicate call-count increments: the selected record is no longer updated a second time during normalized-phone synchronization.
- Verification: `C:\xampp\php\php.exe -l php_scripts\lead_distribution_engine.php` passed; `tests/test_lead_distribution_engine.php` passed 34/34 assertions.

## Leads Two-Stage Workflow & Google Sheet Lead Register (2026-12-03)
- **Two-Stage Architecture (`leads` table)**:
  - **Sales Phase (`lead_stage_new`)**: `NEW` -> `FOLLOWUP` -> `DOC_PICKUP` (or `REJECT`). Legacy `lead_status_new` is kept synchronized via `syncLegacyLeadStatus()` in `modules/leads/lead_common.php`.
  - **Login / Case Phase (`login_case_status`)**: `LOGIN_QUEUE` <-> `REWORK` -> `LOGIN` -> `HOLD` / `PENDING` / `BANK_UNDERWRITING` -> `SANCTIONED` -> `DISBURSED` / `REJECT`. Supports `login_mode` (`ONLINE`, `OFFLINE`, `EXPRESS`), `rework_flag` / `rework_reason` / `rework_count`, `other_info_2`, and multi-bank cloning (`parent_lead_id` via `cloneLeadToBank()`).
- **`Back Office` Role**:
  - Hierarchy level 2 (`getRoleHierarchyLevel('Back Office') === 2`), `isBackOffice()` helper, and `back_office_queue` permission.
  - Branch-scoped (`admin_id`) visibility and edit access restricted to leads with `login_case_status IS NOT NULL` (`getLeadAccessCondition()`, `canViewLead()`, `canEditLead()`).
- **Finality Lock**:
  - Moving a lead to `DISBURSED` or `REJECT` sets `is_locked_final = 1`, `locked_at`, and `locked_by`.
  - Supervisors, Back Office and Managers can edit and send rejected cases in their tray to Rework. Disbursed cases require Admin or Super Admin. Both bank-copy forms allow missing bank-login details to be completed on the copy.
- **Files & Services**:
  - `modules/leads/lead_sheet.php`: Sheet-style lead register UI with workflow tabs (`all`, `login_queue`, `rework`, `login_cases`, `disbursed`, `rejected`) and search/filters.
  - `modules/leads/php_scripts/lead_sheet_data.php` & `modules/leads/lead_sheet_service.php`: DataTables/sheet dataset endpoint and query service (`buildLeadSheetTabCondition()`, `fetchLeadSheetDataset()`).
  - `modules/leads/php_scripts/lead_queue_action.php` & `modules/leads/lead_queue_service.php`: CSRF-protected workflow transition endpoint and service (`updateLeadSalesStage()`, `pushLeadToLoginQueue()`, `sendLeadToRework()`, `pushLeadToBankLogin()`, `updateLeadCaseStatus()`, `cloneLeadToBank()`).
  - `php_scripts/api_auth.php`: `syncCallToLeadsAndPipeline()` populates `lead_stage_new = 'NEW'` on mobile API lead inserts and syncs `lead_stage_new = 'FOLLOWUP'` on callback updates while in the sales phase.











