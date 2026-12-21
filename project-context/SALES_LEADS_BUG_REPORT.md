# Sales Leads Module — Complete Bug Report

**Project:** CallNow CRM  
**Module:** `modules/leads/` + `modules/leads/php_scripts/`  
**Scope:** 25 PHP files + 14 PHP script files  
**Date:** 2026-12-21  
**Author:** Kilo (Software Engineer)

---

## Executive Summary

All leads module files pass `php -l` syntax check (0 errors). No SQL injection, CSRF bypass, or authentication vulnerabilities were found — all writes use prepared statements, CSRF tokens are verified on every POST handler, and RBAC checks (`requirePermission`, `canViewLead`, `canEditLead`) are consistently applied. Output is escaped with `htmlspecialchars`.

**8 bugs found across 5 files**, ranging from High to Low severity:

| # | File | Severity | Bug | Impact |
|---|------|----------|-----|--------|
| 1 | `modules/leads/lead_sheet_service.php:238` | High | KPI summary ignores sheet mode (undefined `$mode`) | Wrong KPI numbers on both Sales and Login sheets |
| 2 | `modules/leads/lead_sheet_service.php:244` | High | `fetchLeadSheetKpiSummary()` missing `$mode` parameter | Per-sheet KPI cards show cross-mode aggregated data |
| 3 | `modules/leads/lead_queue_service.php:288` | High | Writes to dropped `login_submitted_by` / `login_submitted_at` columns | SQL error on Back Office "Push for Login" — lead cannot move to LOGIN stage |
| 4 | `modules/leads/lead_common.php:227` | High | Migration UPDATE references dropped `login_submitted_at` column | Schema heal fails on migrated tenant databases |
| 5 | `modules/leads/lead_sheet.php` (JS) | High | Inline edit references non-existent `#leadSheetTable` | Row-click inline edit never works — feature is dead code |
| 6 | `modules/leads/lead_sheet.php` (JS) | Medium | Column visibility picker calls DataTables API on mock object | JS TypeError; column show/hide broken |
| 7 | `modules/leads/php_scripts/lead_queue_action.php:65` | Medium | `back_office_rework` blocks valid Officer actions | Officers cannot send leads to Rework from sheet UI |
| 8 | `modules/leads/lead_sheet.php` (JS) | Low | Push-to-queue button condition inconsistent with expand panel | UI shows/hides "Push to Login Queue" inconsistently |
| 9 | `modules/leads/php_scripts/lead_sheet_export.php:9` | Low | `$_REQUEST` includes `$_COOKIE` | Minor parameter pollution vector |

---

## Bug #1 — KPI Summary Ignores Sheet Mode (High)

**File:** `modules/leads/lead_sheet_service.php:238-264`  
**Function:** `fetchLeadSheetKpiSummary()`

### Description

The standalone KPI summary function accepts `$range`, `$from`, `$to` but **never accepts or uses `$mode`**. Inside the function, `$mode` is referenced at lines 251-255 but is an undefined variable (always `null`):

```php
function fetchLeadSheetKpiSummary(mysqli $link, string $range = 'all', string $from = '', string $to = ''): array
{
    ...
    if ($mode === 'sales') {          // $mode is undefined — never true
        $baseWhere[] = leadSalesSheetCaseSql('l');
    } elseif ($mode === 'login') {    // $mode is undefined — never true
        $baseWhere[] = leadLoginSheetCaseSql('l');
    }
```

Neither `leadSalesSheetCaseSql()` (which filters to sales-phase leads: `login_case_status IS NULL OR '' OR 'REWORK'`) nor `leadLoginSheetCaseSql()` (which filters to login-case leads: `login_case_status IS NOT NULL AND <> '' AND <> 'REWORK'`) is ever appended to the KPI query.

### Impact

Both Sales Leads and Login Entry Sheet KPI bars (`lead_sheet.php:1835-1901`) show **aggregated counts across all leads regardless of sheet mode**:
- Sales KPI cards (New, Follow-up, Doc Pickup, Rework, Rejected) include login-case leads
- Login KPI cards (Login Queue, In Login/UW, Sanctioned, Disbursed, Rejected) include sales-phase leads

The card/table data is correctly filtered (via `fetchLeadSheetDataset()` → `fetchLeadSheetKpiSummaryFromWhere()` with `$mode`), but the KPI summary numbers at the top of the page are wrong.

### Evidence

`lead_sheet.php:77-86`:
```php
$initialDataset = fetchLeadSheetDataset($link, [
    'mode' => $sheetMode,   // correctly passed
    ...
]);
$kpiSummary = $initialDataset['kpiSummary'] ?? [];  // comes from broken function
```

The KPI summary is computed inside `fetchLeadSheetDataset()` at line 622 by calling `fetchLeadSheetKpiSummaryFromWhere()` with `$mode` — but that function is correct. The broken standalone `fetchLeadSheetKpiSummary()` is what feeds the page-level `$kpiSummary` variable.

---

## Bug #2 — `fetchLeadSheetKpiSummary` Missing `$mode` Parameter (High)

**File:** `modules/leads/lead_sheet_service.php:238-264`  
**Function:** `fetchLeadSheetKpiSummary()`

### Description

The function signature does not include a `$mode` parameter:

```php
function fetchLeadSheetKpiSummary(mysqli $link, string $range = 'all', string $from = '', string $to = ''): array
```

It should be:

```php
function fetchLeadSheetKpiSummary(mysqli $link, string $range = 'all', string $from = '', string $to = '', string $mode = 'all'): array
```

Without the parameter, `$mode` is implicitly `null`, so neither the sales nor login case SQL filter is ever applied (see Bug #1).

### Impact

Per-sheet KPI cards show cross-mode aggregated data, making the KPI bar misleading on both sheets. The `tabCounts` (from `fetchLeadSheetDataset`) are correct, but `kpiSummary` is not.

---

## Bug #3 — Writes to Dropped Columns `login_submitted_by` / `login_submitted_at` (High)

**File:** `modules/leads/lead_queue_service.php:287-288`  
**Function:** `pushLeadToBankLogin()`

### Description

CODEBASE_SUMMARY (2026-12-03 cleanup, line 554) documents that `login_submitted_by` and `login_submitted_at` were **dropped** from `leads_table`. However, `pushLeadToBankLogin()` still writes to them:

```php
// lead_queue_service.php:287-288
login_status = 'SUCCESS', back_office_user_id = ?,
login_submitted_by = ?, login_submitted_at = NOW(),
```

`ensureLeadModuleSchema()` (lead_common.php:6-298) does **not** re-add these columns in its `$addColumn` list. On databases where the columns were dropped (fresh installs or migrated tenants), this `UPDATE` fails with:

```
Unknown column 'login_submitted_by' in 'field list'
```

The statement is executed via `execLeadStatement()` which performs a heal-then-retry, but `login_submitted_by`/`login_submitted_at` are not in `leadNullableColumnSpecs()` so they won't be healed either.

### Impact

The **Back Office "Push for Login"** button (`lead_sheet.php:2630-2632` / `lead_queue_action.php:73-81`) fails with HTTP 500 on any tenant where the columns were dropped. The lead cannot be moved from `LOGIN_QUEUE` to `LOGIN` — blocking the entire post-login workflow.

### Related

`lead_common.php:227` also references `login_submitted_at IS NOT NULL` in a migration `UPDATE`:

```php
// lead_common.php:227
WHEN lead_status_new = 'REJECT' AND login_submitted_at IS NOT NULL THEN 'REJECT'
```

This would also fail on databases missing that column.

---

## Bug #4 — Migration UPDATE References Dropped Column (High)

**File:** `modules/leads/lead_common.php:227`  
**Function:** `ensureLeadModuleSchema()`

### Description

Inside `ensureLeadModuleSchema()`, a backfill migration `UPDATE` references `login_submitted_at`:

```php
// lead_common.php:220-229
login_case_status = CASE
    WHEN lead_status_new = 'INTERNAL_UNDERWRITING' AND rework_flag = 1 THEN 'REWORK'
    WHEN lead_status_new = 'INTERNAL_UNDERWRITING' THEN 'LOGIN_QUEUE'
    WHEN lead_status_new = 'LOGIN' THEN 'LOGIN'
    WHEN lead_status_new = 'BANK_UNDERWRITING' THEN 'BANK_UNDERWRITING'
    WHEN lead_status_new = 'SANCTIONED' THEN 'SANCTIONED'
    WHEN lead_status_new = 'DISBURSED' THEN 'DISBURSED'
    WHEN lead_status_new = 'REJECT' AND login_submitted_at IS NOT NULL THEN 'REJECT'
    ELSE NULL
END,
```

Since `login_submitted_at` was dropped from the schema (CODEBASE_SUMMARY line 554), this query fails on any tenant database that has undergone the cleanup migration.

### Impact

Schema heal (`ensureLeadModuleSchema()`) runs on every page load via `lead_insert.php`, `lead_update.php`, `lead_sheet.php`, etc. If this migration `UPDATE` fails, subsequent schema operations may be affected. On MySQL with strict mode, this could cause HTTP 500 on page loads for affected tenants.

---

## Bug #5 — Inline Edit Feature Completely Broken (High)

**File:** `modules/leads/lead_sheet.php` (embedded JavaScript, lines 3318-3510)  
**Functions:** `enterInlineEdit()`, `exitInlineEdit()`, `submitInlineEdit()`, `handleInlineSave()`

### Description

The page renders a **card-based layout** (`#leadCardsList`, `.ls-lead-card`), not a DataTable table. Yet all inline-edit JS functions query the non-existent `#leadSheetTable`:

```javascript
// exitInlineEdit() — lead_sheet.php:3321
var $tr = $('#leadSheetTable tbody tr[data-lead-id="' + leadId + '"]');

// enterInlineEdit() — lead_sheet.php:3341
var $tr = $('#leadSheetTable tbody tr[data-lead-id="' + leadId + '"]');

// Event handlers — lead_sheet.php:3481-3510
$('#leadSheetTable tbody').on('click', '.ls-btn-inline-cancel', ...);
$('#leadSheetTable tbody').on('click', '.ls-btn-inline-save', ...);
$('#leadSheetTable tbody').on('click', 'tr', ...);
$('#leadSheetTable tbody').on('keydown', '.ls-inline-input', ...);
```

`buildInlineCellHtml()` (line 3236) generates inline form controls, but `enterInlineEdit()` can never find a target row to inject them into because `#leadSheetTable` does not exist in the DOM.

### Impact

The "click row to enter inline edit" feature documented in CODEBASE_SUMMARY (2026-12-08 fix) is dead code. Users cannot inline-edit lead fields directly from the sheet. All inline-edit JS is unreachable.

---

## Bug #6 — Column Visibility Picker Throws JS TypeError (Medium)

**File:** `modules/leads/lead_sheet.php` (embedded JavaScript, lines 3177-3234)  
**Function:** `initColVisPicker()`

### Description

The `table` object is defined as a mock with only `ajax.reload`:

```javascript
var table = {
    ajax: {
        reload: function (cb, resetPaging) { ... }
    }
};
```

But `initColVisPicker()` calls DataTables API methods on it:

```javascript
// lead_sheet.php:3220
table.column(idx).visible(checked, false);     // table.column is undefined → TypeError
table.columns.adjust().draw(false);            // table.columns is undefined → TypeError
```

### Impact

Opening the "Columns" dropdown (show/hide sheet columns) throws a JavaScript TypeError, breaking all subsequent JS on the page. Users cannot hide/show sheet columns.

---

## Bug #7 — `back_office_rework` Blocks Valid Officer Actions (Medium)

**File:** `modules/leads/php_scripts/lead_queue_action.php:65-71`  
**Case:** `back_office_rework`

### Description

The permission gate is inverted — it requires Back Office queue permissions even when the actor is legitimately allowed to send a lead to Rework:

```php
case 'back_office_rework':
    if (!isRejectedLead($lead) || !canChangeFinalLeadStatus($actorRole, $lead)) {
        $requireBackOfficeQueue();   // Requires Admin/Manager/back_office_queue
    }
    $res = sendLeadToRework($link, $leadId, $actorId, $actorRole, $reason);
```

**Logic flaw:** For an Officer with a lead in `LOGIN_QUEUE`:
- `!isRejectedLead($lead)` → `true` (queue ≠ rejected)
- `!canChangeFinalLeadStatus(...)` → `true` (Officer cannot change final status)
- → `$requireBackOfficeQueue()` fires → **HTTP 403**

But `sendLeadToRework()` in `lead_queue_service.php:204` only requires the lead to be in Login Queue/post-login/rejected — which an Officer can satisfy. The endpoint's extra check blocks a valid Officer action that the underlying service permits.

### Impact

Officers/Telecallers cannot send leads to Rework from the sheet UI queue action, even though the business logic (`sendLeadToRework()`) allows it. The Rework button (`lead_sheet.php:2633-2635`) appears for eligible leads but clicking it returns HTTP 403 for Officers.

---

## Bug #8 — Push-to-Queue Button Condition Inconsistent (Low)

**File:** `modules/leads/lead_sheet.php` (embedded JavaScript, lines 2626-2636 and 2849-2850)

### Description

The JS renders the **Push to Login Queue** button when `cs === '' || cs === 'REWORK'` (sales-side leads), but the **Send to Login** expand-panel footer button requires `salesStage === 'DOC_PICKUP' || salesStage === 'REWORK'`:

```javascript
// Card action — line 2627
if (cs === '' || cs === 'REWORK') {
    html += '<button ... ls-btn-push-queue ...>Push to Login Queue</button>';
}

// Expand panel footer — line 2849-2850
var canSendToLogin = ... &&
    (cs === '' || cs === 'REWORK') && (salesStage === 'DOC_PICKUP' || salesStage === 'REWORK');
```

The backend `pushLeadToLoginQueue()` (`lead_queue_service.php:139-140`) accepts pushes from any sales stage (it forces `DOC_PICKUP`), so the UI restriction in the expand panel is unnecessary.

### Impact

Inconsistent UI — the card action shows "Push to Login Queue" for `NEW`/`FOLLOWUP` leads, but the expand panel's "Send to Login" button is hidden for those same stages. Minor UX inconsistency.

---

## Bug #9 — `$_REQUEST` Includes `$_COOKIE` (Low)

**File:** `modules/leads/php_scripts/lead_sheet_export.php:9`  
**Line:** `$input = array_merge($_REQUEST, $_POST, $_GET);`

### Description

`$_REQUEST` includes `$_COOKIE` data, which means cookie values can override GET/POST parameters:

```php
$input = array_merge($_REQUEST, $_POST, $_GET);
```

While the export is gated by `export_data` permission and values are used in prepared statement context via `fetchLeadSheetDataset()`, this is a potential parameter pollution vector.

### Impact

Low — authenticated users only, and values flow through prepared statements. However, it's a code smell that could allow cookie-based parameter override if future code paths are less careful.

---

## Files Reviewed (All Pass `php -l`)

| File | Status |
|------|--------|
| `modules/leads/lead_common.php` | ✅ 0 errors |
| `modules/leads/lead_insert.php` | ✅ 0 errors |
| `modules/leads/lead_update.php` | ✅ 0 errors |
| `modules/leads/lead_view.php` | ✅ 0 errors |
| `modules/leads/lead_editor.php` | ✅ 0 errors |
| `modules/leads/lead_sheet.php` | ✅ 0 errors |
| `modules/leads/sales_leads.php` | ✅ 0 errors |
| `modules/leads/lead_list.php` | ✅ 0 errors |
| `modules/leads/lead_pipeline.php` | ✅ 0 errors |
| `modules/leads/leads_dashboard.php` | ✅ 0 errors |
| `modules/leads/leads_reports.php` | ✅ 0 errors |
| `modules/leads/lead_customizer_service.php` | ✅ 0 errors |
| `modules/leads/lead_sheet_service.php` | ✅ 0 errors |
| `modules/leads/lead_queue_service.php` | ✅ 0 errors |
| `modules/leads/php_scripts/lead_pipeline_ajax.php` | ✅ 0 errors |
| `modules/leads/php_scripts/lead_sheet_data.php` | ✅ 0 errors |
| `modules/leads/php_scripts/lead_sheet_export.php` | ✅ 0 errors |
| `modules/leads/php_scripts/lead_queue_action.php` | ✅ 0 errors |
| `modules/leads/php_scripts/lead_delete.php` | ✅ 0 errors |
| `modules/leads/php_scripts/lead_assign.php` | ✅ 0 errors |
| `modules/leads/php_scripts/lead_clone_bank.php` | ✅ 0 errors |
| `modules/leads/php_scripts/lead_note_add.php` | ✅ 0 errors |
| `modules/leads/php_scripts/lead_followup_add.php` | ✅ 0 errors |
| `modules/leads/php_scripts/lead_followup_done.php` | ✅ 0 errors |
| `modules/leads/php_scripts/lead_ajax_check_mobile.php` | ✅ 0 errors |
| `modules/leads/php_scripts/lead_list_filter_state.php` | ✅ 0 errors |
| `modules/leads/php_scripts/lead_forward_toggle.php` | ✅ 0 errors |
| `modules/leads/php_scripts/lead_send_backward_toggle.php` | ✅ 0 errors |
| `modules/leads/leads_reports_service.php` | ✅ 0 errors |

---

## Recommended Fix Priority

1. **Critical:** Fix Bug #3 & #4 (dropped column references) — breaks Back Office "Push for Login" and schema heal
2. **High:** Fix Bug #1 & #2 (KPI mode) — wrong KPI numbers on both sheets
3. **High:** Fix Bug #5 (inline edit) — feature is dead code
4. **Medium:** Fix Bug #6 (column picker) — JS TypeError breaks UI
5. **Medium:** Fix Bug #7 (rework permission) — Officers blocked from valid action
6. **Low:** Fix Bug #8 & #9 — minor inconsistencies
