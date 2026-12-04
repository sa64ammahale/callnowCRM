# Leads Section Redesign: Two-Stage Login Queue & Google Sheet Workflow

**Date:** 2026-12-03
**Status:** Proposed (Awaiting User Approval)

## 1. Overview & Goals
Replace the current single-pipeline Leads workflow with a **two-stage workflow** and **Google Sheet-style Login Sheet UI** matching the operational process:
1. **Basic Lead Stages (Sales Phase)**: Officers and Team Leaders (Supervisors) add leads from the Web CRM or Mobile App and manage them through `NEW`, `FOLLOWUP`, `DOC_PICKUP` (Won), and `REJECT`.
2. **Push to Login Queue (Back Office Handoff)**: Once documents are ready (`DOC_PICKUP` or ready from `NEW`/`FOLLOWUP`), Officers or Team Leaders push the lead into the **Login Queue** (`LOGIN_QUEUE`), which routes it to the **Back Office Executive** queue.
3. **Back Office Executive Triage**: A dedicated `Back Office` role reviews queued leads and either:
   - **Push for Login** (`LOGIN`), moving the case into the active Bank Login / Post-Login tracking sheet, or
   - **Send to Rework** (`REWORK`) with a mandatory remark, returning it to the Officer & Team Leader to fix and re-push to `LOGIN_QUEUE`. (`Send to Rework` is also available from post-login stages before final lock if bank/back-office needs TL/Officer action.)
4. **Post-Login Case Tracking**: Once pushed to `LOGIN`, the assigned Officer, Team Leader, Back Office, Manager, Admin, or Super Admin can work on the same case and update case statuses through `LOGIN`, `HOLD`, `PENDING`, `BANK_UNDERWRITING`, `SANCTIONED`, `DISBURSED`, or `REJECT`.
5. **Copy Same Case to Other Bank Row**: A dedicated **Copy to Other Bank** action button lets users duplicate an active case row (`parent_lead_id`) for a different bank so each bank application has its own `BANK NAME`, `APPLICATION NO`, `RM NAME`, `DSA`, `REMARK`, and `STATUS`.
6. **Finality Lock**: Marking a case `DISBURSED` or `REJECT` triggers a confirmation warning and locks the status against further edits by non-Admin users (only `Admin` and `Super Admin` can unlock/modify post-disbursal or post-reject).

## 2. Role & Visibility Architecture
### New Role: `Back Office`
- Added to `roles` table (seeded idempotently in `setup_permissions.php` / `lead_common.php`), `php_scripts/auth.php` (`isBackOffice()`), and `php_scripts/hierarchy_engine.php` (`getNormalizedRole()` -> `'Back Office'`).
- **Permissions**: `manage_leads = 1`, `view_leads = 1`, `back_office_queue = 1`, `export_data = 0` (configurable in Access Control).
- **Visibility Scope**: A `Back Office` user sees all leads within their Admin branch (`u.admin_id`) that are in the Login/Case pipeline (`login_case_status IS NOT NULL`, i.e. `LOGIN_QUEUE`, `REWORK`, `LOGIN`, `HOLD`, `PENDING`, `APPROVED`, `DISBURSED`, `REJECT`), regardless of which Sales Officer owns the lead. They do not see raw pre-queue `NEW`/`FOLLOWUP` sales leads unless pushed to `LOGIN_QUEUE`.

### Existing Roles
- **Officer**: Sees own assigned leads (`assigned_to = USER_ID`) in both Sales and Post-Login views; can create leads, update basic lead stages, push to `LOGIN_QUEUE`, rework & re-push, and update post-login statuses on own leads until `DISBURSED`/`REJECT` lock.
- **Supervisor (Team Leader)**: Sees own + team/subordinate officers' leads; can add, edit, push to `LOGIN_QUEUE`, rework & re-push, clone to another bank, and update post-login statuses until `DISBURSED`/`REJECT` lock.
- **Manager**: Sees full branch/team rollup; can edit and update post-login statuses until `DISBURSED`/`REJECT` lock.
- **Admin / Super Admin**: Full branch (Admin) or global (Super Admin) visibility; sole roles permitted to change a lead's status after it has reached `DISBURSED` or `REJECT`.

## 3. Database Schema Changes (`leads_table`)
All changes are additive and self-healing via `ensureLeadModuleSchema($link)` in `modules/leads/lead_common.php`:
- `lead_stage_new`: `ENUM('NEW','FOLLOWUP','DOC_PICKUP','REJECT') NOT NULL DEFAULT 'NEW'` — tracks the sales-phase stage.
- `login_case_status`: `ENUM('LOGIN_QUEUE','REWORK','LOGIN','HOLD','PENDING','BANK_UNDERWRITING','SANCTIONED','DISBURSED','REJECT') NULL DEFAULT NULL` — `NULL` while in pure sales phase; populated once pushed to Login Queue.
- `pushed_to_login_at`: `DATETIME NULL`, `pushed_to_login_by`: `INT NULL` — tracks when Officer/TL pushed to Back Office.
- `back_office_user_id`: `INT NULL` — tracks which Back Office Executive handled the triage.
- `rework_reason`: `TEXT NULL`, `rework_count`: `INT NOT NULL DEFAULT 0` — tracks rework feedback and iteration count.
- `is_locked_final`: `TINYINT(1) NOT NULL DEFAULT 0`, `locked_at`: `DATETIME NULL`, `locked_by`: `INT NULL` — set when `login_case_status` (or `lead_stage_new`) becomes `DISBURSED` or `REJECT`.
- `other_info_2`: `VARCHAR(255) NULL` — second `OTHER INFO` column from the Google Sheet (existing `OTHER_INFO` covers the first).
- **Backwards Compatibility**: Keep `lead_status_new` synchronized in `lead_insert.php`, `lead_update.php`, and `lead_pipeline_ajax.php` so `reporting_engine.php` (`disbursed_count`, `disbursed_volume`, `rejected_count`, `in_login_count`, `open_leads_count`) and existing dashboards continue working seamlessly.
  - Mapping: `NEW` -> `LEAD`, `FOLLOWUP` -> `FOLLOWUP`, `DOC_PICKUP` -> `INTERNAL_UNDERWRITING`, `LOGIN_QUEUE` -> `INTERNAL_UNDERWRITING`, `REWORK` -> `INTERNAL_UNDERWRITING` (`rework_flag = 1`), `LOGIN` -> `LOGIN`, `HOLD`/`PENDING`/`BANK_UNDERWRITING` -> `BANK_UNDERWRITING`, `SANCTIONED` -> `SANCTIONED`, `DISBURSED` -> `DISBURSED`, `REJECT` -> `REJECT`.

## 4. Google Sheet UI (`modules/leads/lead_sheet.php`)
A new spreadsheet-style view powered by server-side DataTables (`modules/leads/php_scripts/lead_sheet_data.php`) with horizontal scroll, sticky Customer Name/Mobile columns, and quick-edit modal:
- **Queue Tabs**:
  1. `All Leads` (Sales phase + active)
  2. `Login Queue` (Pending Back Office triage)
  3. `Rework` (Returned by Back Office for Officer/TL action)
  4. `Login & Cases` (Active post-login: `LOGIN`, `HOLD`, `PENDING`, `BANK_UNDERWRITING`, `SANCTIONED`)
  5. `Disbursed`
  6. `Rejected`
- **21 Sheet Columns (1:1 with Google Sheet)**:
  `DATE` (`login_date` / `created_at`), `CUSTOMER NAME`, `MOBILE` (masked for non-admins with reveal), `COMPANY`, `SALARY` (`net_salary`), `A/C` (`salary_account`), `AMOUNT` (`loan_amount`), `TENURE` (`loan_tenure`), `PROMO CODE`, `TSA` (Officer + Supervisor name), `BANK NAME` (`login_bank_name`), `STATUS` (color-coded pill), `LOGIN MODE` (`ONLINE`, `MAIL`, `EXPRESS`, `PHYSICALLY`), `TYPE` (`loan_type`: `PL`, `HL`, `BL`, etc.), `APPLICATION NO` (`loan_app_no`), `LOCATION` (`login_location`), `RM NAME` (`bank_rm_name`), `BT DETAILS` (`bt_details`), `REMARK` (`remarks`), `DSA` (`dsa_name`), `OTHER INFO` (`OTHER_INFO` / `other_info_2`).
- **Multi-Bank Cloning**: Row action `"Clone to Bank"` (available in `LOGIN_QUEUE` / post-login) duplicates the case with `parent_lead_id` so the same customer can have independent rows for HDFC, ICICI, AXIS, etc.
- **Finality Warning Modal**: Any status change to `DISBURSED` or `REJECT` by a non-Admin intercepts with a confirmation modal warning that the record will be locked and only Admin/Super Admin can edit it afterward.

## 5. Mobile API Compatibility (`api/v1/telecaller/`)
- `php_scripts/api_auth.php` (`submit_call.php` lead upsert) continues accepting mobile dispositions and maps new leads to `lead_stage_new = 'NEW'` (or `'FOLLOWUP'`).
- Existing API endpoints remain non-breaking; `lead_status_new` stays synced.
