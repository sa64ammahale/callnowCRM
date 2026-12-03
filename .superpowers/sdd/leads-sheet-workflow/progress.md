# SDD ledger — plan: C:\Users\sanga\.gemini\antigravity\brain\b4eb16ad-8934-4123-8772-fa5a3bcc0a92\implementation_plan.md
Spec: C:\xampp\htdocs\callnowCRM\docs\superpowers\specs\2026-12-03-leads-sheet-workflow-design.md
Worktree: C:\xampp\htdocs\callnowCRM-leads-v2 (branch: feat/leads-sheet-workflow)
Isolated DBs: callnow_incredit_v2, callnow_master_v2

## Pre-Flight Scan
| Tasks / Pair | Produces / Consumes | Finding | Ruling |
|---|---|---|---|
| Task 1 (Roles & Hierarchy) -> Task 2 (lead_common.php) | `isBackOffice()`, `getNormalizedRole() === 'Back Office'` -> `getLeadAccessCondition()` | Clean | None |
| Task 2 (lead_common.php) -> Task 3 (lead_queue_action.php, lead_insert/update/clone) | `ensureLeadModuleSchema()`, `syncLegacyLeadStatus()`, `isLeadLockedFinal()`, `canChangeFinalLeadStatus()` | Clean | None |
| Task 3 (Workflow endpoints) -> Task 4 (lead_sheet.php, lead_sheet_data.php, views) | JSON actions (`push_to_login_queue`, `back_office_push_login`, `back_office_rework`, `update_case_status`, `lead_clone_bank.php`) | Clean | None |
| Task 4 (Views) -> Task 5 (api_auth.php mobile compat) | `lead_stage_new`, `lead_status_new` sync | Clean | None |

## Tasks
- Task 1: Role & Hierarchy Engine (`auth.php`, `hierarchy_engine.php`, `permissions.php`, `hostinger_schema.sql`) — complete (`98668ca`, 10/10 pass)
- Task 2: Leads Schema, Stage Definitions & Transition Guards (`lead_common.php`) — complete (`034bbcb`, 72/72 pass)
- Task 3: Workflow Endpoints & Server-Side Handlers (`lead_queue_action.php`, `lead_insert.php`, `lead_update.php`, `lead_clone_bank.php`, `lead_pipeline_ajax.php`, `lead_cards_data.php`) — complete (`6508d60`, 150/150 pass)
- Task 4: Google Sheet UI & Updated Lead Views (`lead_sheet.php`, `lead_sheet_data.php`, `lead_list.php`, `lead_pipeline.php`, `lead_view.php`, `leads_dashboard.php`, `sidebar.php`) — in_progress
- Task 5: Mobile API Backwards Compatibility (`api_auth.php`) — pending
