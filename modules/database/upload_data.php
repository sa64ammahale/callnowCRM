<?php
$isAjaxUploadRequest = isset($_POST['ajax_upload']) || isset($_POST['process_upload_batch']) || isset($_GET['upload_progress']);
if ($isAjaxUploadRequest) {
    ob_start();
}
require_once __DIR__ . '/../../php_scripts/auth.php';
require_once __DIR__ . '/../../php_scripts/team_auth.php';
require_once __DIR__ . '/../../php_scripts/super_admin.php';
require_once __DIR__ . '/../../php_scripts/data_protection.php';
require_once __DIR__ . '/../../php_scripts/contact_staging.php';

if ($isAjaxUploadRequest && function_exists('api_init')) {
    api_init();
}

requirePermission('upload_data');

if (!function_exists('uploadSendJson')) {
    function uploadSendJson(array $payload, int $code = 200): void {
        while (ob_get_level()) { ob_end_clean(); }
        http_response_code($code);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
        exit;
    }
}

if (!function_exists('uploadNormalizeUtf8')) {
    function uploadNormalizeUtf8(string $val, int $maxLen = 0): string {
        $val = preg_replace('/^\xEF\xBB\xBF/', '', $val);
        if ($val !== '' && function_exists('mb_check_encoding') && !mb_check_encoding($val, 'UTF-8')) {
            $converted = @mb_convert_encoding($val, 'UTF-8', 'Windows-1252');
            if ($converted !== false) $val = $converted;
        }
        $val = trim($val);
        if ($maxLen > 0 && function_exists('mb_strlen') && mb_strlen($val, 'UTF-8') > $maxLen) {
            $val = mb_substr($val, 0, $maxLen, 'UTF-8');
        }
        return $val;
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && empty($_POST) && empty($_FILES) && isset($_SERVER['CONTENT_LENGTH']) && (int)$_SERVER['CONTENT_LENGTH'] > 0) {
    uploadSendJson(['success' => false, 'error' => 'Uploaded file exceeds server post_max_size limit.'], 413);
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_FILES['file']) && empty($_POST['import'])) {
    $_POST['import'] = '1';
}

/* ensure uploads dir */
if (!is_dir(__DIR__ . '/uploads')) mkdir(__DIR__ . '/uploads', 0755, true);

/* default variables for UI */
$summary = "";
$summaryType = "";
$logs = [];
$stats = [
    'inserted' => 0,
    'duplicates' => 0,
    'invalid' => 0,
    'rows_processed' => 0,
    'would_insert' => 0,
    'would_update' => 0,
    'header_errors' => 0
];
$detected_headers = [];
$expected_headers_set = [
    'name', 'mobile', 'company', 'package', 'other info'
]; // canonical names for validation

$upload_time = date('Y-m-d H:i:s');

/* helper */
function logLine(&$arr, $s) { $arr[] = $s; }
function canonicalHeader($h) {
    return strtolower(trim(preg_replace('/[^a-z0-9 ]+/i','', $h)));
}

/* --- ARCHIVE ACTION --- */
if (isset($_POST['archive_action']) && isset($_POST['archive_months'])) {
    if (!verifyCsrfToken($_POST['csrf_token'] ?? '')) {
        $summary = "Error: Invalid session token.";
        $summaryType = "danger";
    } else {
    $months = intval($_POST['archive_months']);
    if ($months < 1) $months = 12;
    $source_table = tn('TBL_MAIN');
    $archive_table = tn('TBL_MAIN_ARCHIVE');

    $create_sql = "CREATE TABLE IF NOT EXISTS `$archive_table` LIKE `$source_table`";
    if (!mysqli_query($link, $create_sql)) {
        $summary = "Archive: Failed to ensure archive table exists: " . mysqli_error($link);
        $summaryType = "danger";
    } else {
        $insert_sql = "INSERT INTO `$archive_table`
                       SELECT * FROM `$source_table`
                       WHERE MAINDATABASE_UPLOAD_DATETIME < (NOW() - INTERVAL ? MONTH)";
        $ins_stmt = mysqli_prepare($link, $insert_sql);
        if ($ins_stmt) {
            mysqli_stmt_bind_param($ins_stmt, "i", $months);
            if (mysqli_stmt_execute($ins_stmt)) {
                $moved = mysqli_stmt_affected_rows($ins_stmt);
                mysqli_stmt_close($ins_stmt);

                $batch = 1000;
                $deleted_total = 0;
                while (true) {
                    $del_sql = "DELETE FROM `$source_table`
                                WHERE MAINDATABASE_UPLOAD_DATETIME < (NOW() - INTERVAL ? MONTH)
                                LIMIT $batch";
                    $del_stmt = mysqli_prepare($link, $del_sql);
                    if (!$del_stmt) break;
                    mysqli_stmt_bind_param($del_stmt, "i", $months);
                    mysqli_stmt_execute($del_stmt);
                    $del_count = mysqli_stmt_affected_rows($del_stmt);
                    mysqli_stmt_close($del_stmt);
                    $deleted_total += max(0, $del_count);
                    if ($del_count < $batch) break;
                }

                $summary = "Archive complete: moved approximately {$moved} rows; deleted {$deleted_total} from main.";
                $summaryType = "success";
            } else {
                $summary = "Archive insert failed: " . mysqli_stmt_error($ins_stmt);
                $summaryType = "danger";
                mysqli_stmt_close($ins_stmt);
            }
        } else {
            $summary = "Archive prepare failed: " . mysqli_error($link);
            $summaryType = "danger";
        }
    }
    }
}

/* --- UPLOAD / IMPORT ACTION --- */
if (isset($_POST['import']) || isset($_POST['ajax_upload'])) {
    $isAjax = !empty($_POST['ajax_upload']);

    if (!verifyCsrfToken($_POST['csrf_token'] ?? '')) {
        $summary = "Error: Invalid session token. Please refresh the page and try again.";
        $summaryType = "danger";
        if ($isAjax) {
            uploadSendJson(['success' => false, 'error' => $summary], 403);
        }
    } elseif (empty($_FILES['file']) || !isset($_FILES['file']['error']) || $_FILES['file']['error'] !== UPLOAD_ERR_OK) {
        $errCode = $_FILES['file']['error'] ?? UPLOAD_ERR_NO_FILE;
        $uploadErrors = [
            UPLOAD_ERR_INI_SIZE   => 'File exceeds server upload_max_filesize limit.',
            UPLOAD_ERR_FORM_SIZE  => 'File exceeds form MAX_FILE_SIZE limit.',
            UPLOAD_ERR_PARTIAL    => 'File was only partially uploaded. Please try again.',
            UPLOAD_ERR_NO_FILE    => 'No file was uploaded. Please select a CSV file.',
            UPLOAD_ERR_NO_TMP_DIR => 'Server error: missing temporary upload folder.',
            UPLOAD_ERR_CANT_WRITE => 'Server error: failed to write uploaded file to disk.',
            UPLOAD_ERR_EXTENSION  => 'Upload blocked by a server PHP extension.',
        ];
        $summary = $uploadErrors[$errCode] ?? ('File upload failed (error code ' . (int)$errCode . ').');
        $summaryType = "danger";
        if ($isAjax) {
            uploadSendJson(['success' => false, 'error' => $summary], 400);
        }
    } else {

    if (empty($_POST['terms_agreed'])) {
        $summary = "You must agree to the Terms & Conditions before uploading.";
        $summaryType = "danger";
        uploadSendJson(['success' => false, 'error' => $summary]);
    }

    $target = $_POST['target_database'] ?? 'temporary';
    if (!in_array($target, ['temporary','main','both'])) $target = 'temporary';
    if ($target !== 'main' && !isAdmin()) {
        uploadSendJson(['success' => false, 'error' => 'Admin access is required for Temporary upload.'], 403);
    }
    ensureContactStagingSchema($link);
    $dryrun = isset($_POST['dryrun']) && $_POST['dryrun'] === '1';
    $has_header = isset($_POST['has_header']) && $_POST['has_header'] === '1';
    $file = $_FILES['file'];
    $ext = strtolower(pathinfo($file['name'], PATHINFO_EXTENSION));

    if ($file['size'] > 10 * 1024 * 1024 || $ext !== 'csv') {
        $summary = "Invalid file: only CSV ≤ 10MB allowed.";
        $summaryType = "danger";
        uploadSendJson(['success' => false, 'error' => $summary]);
    }

    $path = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'callnow_csv_' . bin2hex(random_bytes(16)) . '.csv';
    if (!move_uploaded_file($file['tmp_name'], $path)) {
        uploadSendJson(['success' => false, 'error' => 'Failed to save upload - check permissions.']);
    }

    if (($handle = fopen($path, 'r')) === false) {
        uploadSendJson(['success' => false, 'error' => 'Cannot open CSV file for reading.']);
    }

    $first = null;
    if ($has_header) {
        $first = fgetcsv($handle, 20000, ",");
        if ($first === false) {
            fclose($handle);
            @unlink($path);
            uploadSendJson(['success' => false, 'error' => 'CSV seems empty or unreadable.']);
        }
        $first = array_map(function($h) { return uploadNormalizeUtf8((string)$h); }, $first);
        $detected_headers = array_map('canonicalHeader', $first);
    } else {
        rewind($handle);
        $detected_headers = [];
    }

    $header_aliases = [
        'name' => ['name','customer name','full name','cust name'],
        'mobile' => ['mobile','phone','mobile number','phone number','contact'],
        'company' => ['company','organisation','organization','company name'],
        'package' => ['package','plan'],
        'other info' => ['other info','other','notes','remarks']
    ];
    $header_index_map = [];
    if ($has_header) {
        foreach ($header_aliases as $canon => $alts) {
            $found = null;
            foreach ($alts as $alt) {
                $altc = canonicalHeader($alt);
                $idx = array_search($altc, $detected_headers, true);
                if ($idx !== false) { $found = $idx; break; }
            }
            $header_index_map[$canon] = $found;
        }
        if ($header_index_map['mobile'] === null) {
            fclose($handle);
            @unlink($path);
            uploadSendJson(['success' => false, 'error' => "CSV header missing required 'Mobile' column. Detected: " . implode(', ', $detected_headers)]);
        }
    } else {
        $header_index_map = ['name'=>0,'mobile'=>1,'company'=>2,'package'=>3,'other info'=>4];
    }

    $dataStartOffset = ftell($handle);
    $estimatedRows = 0;
    $incoming = [];
    while (($cntRow = fgetcsv($handle, 20000, ",")) !== false) {
        if ($cntRow === [null] || implode('', array_map('trim', $cntRow)) === '') continue;
        $estimatedRows++;
        if (!$dryrun && $target !== 'main') {
            $phone = normalize_indian_phone(uploadNormalizeUtf8((string)($cntRow[$header_index_map['mobile']] ?? '')));
            if ($phone !== null) {
                $incoming[$phone] = ($incoming[$phone] ?? 0) + 1;
            }
        }
    }
    fclose($handle);

    $review = [];
    foreach ($incoming as $phone => $total) {
        $counts = stagingCounts($link, (string)$phone);
        if ($total > 1 || $counts['temporary'] || ($target === 'both' && $counts['main'])) {
            $review[$phone] = $counts + ['mobile' => (string)$phone, 'incoming' => $total];
        }
    }

    if (!$dryrun) {
        $storageCheck = checkStorageLimit($link, max(1, $estimatedRows), USER_ID);
        if ($storageCheck) {
            @unlink($path);
            uploadSendJson(['success' => false, 'error' => $storageCheck]);
        }
    }

    $task_id = uniqid('upl_', true);
    $progress_file = sys_get_temp_dir() . '/callnow_upload_' . md5($task_id) . '.json';
    $task_meta = [
        'user_id' => USER_ID,
        'database' => $link->query('SELECT DATABASE()')->fetch_row()[0],
        'status' => $review ? 'review' : 'uploaded',
        'review' => $review,
        'decisions' => [],
        'task_id' => $task_id,
        'percent' => 0,
        'processed' => 0,
        'offset' => $dataStartOffset,
        'total' => $estimatedRows,
        'message' => 'File uploaded. Starting import...',
        'path' => $path,
        'target' => $target,
        'dryrun' => $dryrun ? 1 : 0,
        'has_header' => $has_header ? 1 : 0,
        'original_name' => substr(basename((string)$file['name']), 0, 255),
        'header_index_map' => $header_index_map,
        'stats' => [
            'inserted' => 0,
            'duplicates' => 0,
            'invalid' => 0,
            'rows_processed' => 0,
            'would_insert' => 0,
            'would_update' => 0
        ],
        'logs' => []
    ];
    file_put_contents($progress_file, json_encode($task_meta, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE));
    uploadSendJson(['success' => true, 'task_id' => $task_id, 'total' => $estimatedRows, 'review' => array_values($review)]);
}
}

if (isset($_POST['process_upload_batch']) && !empty($_POST['task_id'])) {
    if (!verifyCsrfToken($_POST['csrf_token'] ?? '')) {
        uploadSendJson(['success' => false, 'error' => 'Invalid session token'], 403);
    }
    @set_time_limit(120);
    $task_id = (string)$_POST['task_id'];
    $taskLock = stagingLock($link, 'upload:' . $task_id);
    $progress_file = sys_get_temp_dir() . '/callnow_upload_' . md5($task_id) . '.json';
    if (!file_exists($progress_file)) {
        uploadSendJson(['success' => false, 'error' => 'Task not found']);
    }

    $meta = json_decode(file_get_contents($progress_file), true);
    if ((int)($meta['user_id'] ?? 0) !== USER_ID ||
        ($meta['database'] ?? null) !== $link->query('SELECT DATABASE()')->fetch_row()[0] ||
        (($meta['target'] ?? '') !== 'main' && !isAdmin())) {
        uploadSendJson(['success' => false, 'error' => 'Upload task access denied'], 403);
    }
    if (($meta['status'] ?? '') === 'complete' || ($meta['status'] ?? '') === 'error') {
        uploadSendJson(array_intersect_key($meta, array_flip(['status', 'percent', 'message', 'stats', 'logs'])));
    }

    if ($meta['status'] === 'review') {
        if (!isset($_POST['duplicate_decisions'])) {
            uploadSendJson(['status' => 'review', 'percent' => $meta['percent'], 'review' => array_values($meta['review'])]);
        }
        $decisions = json_decode((string)$_POST['duplicate_decisions'], true);
        if (!is_array($decisions)) {
            uploadSendJson(['status' => 'error', 'error' => 'Invalid duplicate decisions.'], 400);
        }
        foreach ($meta['review'] as $phone => $reviewRow) {
            $meta['decisions'][$phone] = ($decisions[$phone] ?? false) === true;
        }
        $meta['review'] = [];
        $meta['status'] = 'uploaded';
        file_put_contents($progress_file, json_encode($meta, JSON_INVALID_UTF8_SUBSTITUTE), LOCK_EX);
    }
    ensureContactStagingSchema($link);
    $path = (string)($meta['path'] ?? '');
    $tempPrefix = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'callnow_csv_';
    if ($path === '' || strncmp($path, $tempPrefix, strlen($tempPrefix)) !== 0) {
        uploadSendJson(['success' => false, 'error' => 'Uploaded file not found.'], 400);
    }
    $target = $meta['target'];
    $dryrun = (bool)($meta['dryrun'] ?? 0);
    $has_header = (int)($meta['has_header'] ?? 1) === 1;
    $header_index_map = $meta['header_index_map'] ?? [];
    $stats = $meta['stats'];
    $logs = $meta['logs'];
    $upload_time = date('Y-m-d H:i:s');

    if (!file_exists($path)) {
        $meta['status'] = 'error';
        $meta['message'] = 'Uploaded file not found.';
        file_put_contents($progress_file, json_encode($meta, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE));
        uploadSendJson(['status' => 'error', 'error' => 'Uploaded file not found.']);
    }

    $handle = fopen($path, 'r');
    if (isset($meta['offset'])) {
        fseek($handle, (int)$meta['offset']);
    } else {
        if ($has_header) fgetcsv($handle, 20000, ",");
        for ($i = 0; $i < $meta['processed']; $i++) {
            fgetcsv($handle, 20000, ",");
        }
    }
    $meta['message'] = 'Importing data...';

    $batch_size = 500;
    $rows_processed = 0;

    while ($rows_processed < $batch_size && ($rowOffset = ftell($handle)) !== false && ($row = fgetcsv($handle, 20000, ",")) !== false) {
        if ($row === [null] || implode('', array_map('trim', $row)) === '') {
            continue;
        }
        $stats['rows_processed']++;
        $rownum = $stats['rows_processed'];

        $name_raw    = uploadNormalizeUtf8((string)((isset($header_index_map['name']) && $header_index_map['name'] !== null && isset($row[$header_index_map['name']])) ? $row[$header_index_map['name']] : ''), 100);
        $mobile_raw  = uploadNormalizeUtf8((string)((isset($header_index_map['mobile']) && $header_index_map['mobile'] !== null && isset($row[$header_index_map['mobile']])) ? $row[$header_index_map['mobile']] : ($row[1] ?? '')));
        $company_raw = uploadNormalizeUtf8((string)((isset($header_index_map['company']) && $header_index_map['company'] !== null && isset($row[$header_index_map['company']])) ? $row[$header_index_map['company']] : ''), 100);
        $package_raw = uploadNormalizeUtf8((string)((isset($header_index_map['package']) && $header_index_map['package'] !== null && isset($row[$header_index_map['package']])) ? $row[$header_index_map['package']] : ''), 100);
        $other_raw   = uploadNormalizeUtf8((string)((isset($header_index_map['other info']) && $header_index_map['other info'] !== null && isset($row[$header_index_map['other info']])) ? $row[$header_index_map['other info']] : ''));

        $digits = normalize_indian_phone($mobile_raw);

        if ($digits === null) {
            $stats['invalid']++;
            $logs[] = "Row $rownum: Invalid mobile '$mobile_raw'. Must be a valid 10-digit Indian mobile number (e.g., 9876543210, +91 98765 43210). Skipped.";
            $rows_processed++;
            continue;
        }

        $dndCheck = mysqli_prepare($link, "SELECT id FROM " . tn('TBL_DND_REGISTRY') . " WHERE phone_number = ? LIMIT 1");
        $isDndNum = false;
        if ($dndCheck) {
            mysqli_stmt_bind_param($dndCheck, "s", $digits);
            mysqli_stmt_execute($dndCheck);
            mysqli_stmt_store_result($dndCheck);
            $isDndNum = (mysqli_stmt_num_rows($dndCheck) > 0);
            mysqli_stmt_close($dndCheck);
        }
        if ($isDndNum) {
            $stats['dnd_skipped'] = ($stats['dnd_skipped'] ?? 0) + 1;
            $logs[] = "Row $rownum: Mobile '$digits' is registered on Do-Not-Disturb (DND). Discarded from import.";
            $rows_processed++;
            continue;
        }

        $contact = ['mobile' => $digits, 'name' => $name_raw ?: null, 'company' => $company_raw ?: null,
            'package' => $package_raw ?: null, 'other' => $other_raw ?: null];
        if ($dryrun) {
            $counts = stagingCounts($link, $digits);
            $seen = !empty($meta['seen'][$digits]);
            if ($target !== 'temporary' && !$counts['main'] && !$counts['temporary'] && !$seen) {
                $stats['would_insert']++;
            } elseif ($target !== 'temporary') {
                $stats['would_update']++;
            }
            if ($target !== 'main' && !$counts['temporary'] && !$seen && ($target !== 'both' || !$counts['main'])) {
                $stats['would_insert']++;
            } elseif ($target !== 'main') {
                $stats['would_update']++;
            }
            $meta['seen'][$digits] = true;
            $rows_processed++;
            continue;
        }

        try {
            $result = stagingImportContact($link, $contact, $target, $meta['decisions'][$digits] ?? null,
                USER_ID, $task_id, $rownum, $meta['original_name'] ?? 'csv');
        } catch (Throwable $e) {
            error_log('CSV contact import: ' . $e->getMessage());
            uploadSendJson(['status' => 'error', 'error' => "Could not save row $rownum. Resume to retry.",
                'percent' => $meta['percent']], 503);
        }
        $outcome = $result['outcome'];
        if ($outcome === 'confirm') {
            $stats['rows_processed']--;
            $meta['review'][$digits] = $result['counts'] + ['mobile' => $digits, 'incoming' => 1];
            $meta['status'] = 'review';
            fseek($handle, $rowOffset);
            break;
        }
        $mainInserted = in_array($outcome, ['main', 'both'], true) ? 1 : 0;
        $tempInserted = in_array($outcome, ['temporary', 'both', 'approved_duplicate'], true) ? 1 : 0;
        $stats['main_inserted'] = ($stats['main_inserted'] ?? 0) + $mainInserted;
        $stats['temporary_inserted'] = ($stats['temporary_inserted'] ?? 0) + $tempInserted;
        $stats['approved_duplicates'] = ($stats['approved_duplicates'] ?? 0) + (int)($outcome === 'approved_duplicate');
        $stats['inserted'] += $mainInserted + $tempInserted;
        $stats['duplicates'] += (int)in_array($outcome, ['skipped', 'staged'], true);
        $logs[] = $outcome === 'staged'
            ? "Row $rownum: $digits already exists in Temporary. Use Transfer to add it to Main."
            : "Row $rownum: $digits — " . str_replace('_', ' ', $outcome) . '.';

        $rows_processed++;
    }

    $meta['offset'] = ftell($handle);
    $has_more = false;
    while (($peek = fgetcsv($handle, 20000, ",")) !== false) {
        if ($peek !== [null] && implode('', array_map('trim', $peek)) !== '') {
            $has_more = true;
            break;
        }
    }
    fclose($handle);

    $meta['processed'] += $rows_processed;
    $meta['stats'] = $stats;
    if (count($logs) > 100) {
        $logs = array_slice($logs, -100);
    }
    $meta['logs'] = $logs;

    if ($meta['total'] > 0) {
        $meta['percent'] = min(100, (int) round($meta['processed'] / $meta['total'] * 100));
    } else {
        $meta['percent'] = 100;
    }

    if (!$has_more) {
        $meta['status'] = 'complete';
        $meta['percent'] = 100;
        $meta['message'] = $dryrun
            ? "Dry run complete. Would insert: {$stats['would_insert']} | Duplicates or staged: {$stats['would_update']} | Invalid: {$stats['invalid']}"
            : sprintf('Main inserted: %d | Temporary inserted: %d | Approved Temporary duplicates: %d | Rows skipped: %d | Invalid: %d',
                $stats['main_inserted'] ?? 0, $stats['temporary_inserted'] ?? 0, $stats['approved_duplicates'] ?? 0,
                $stats['duplicates'] + ($stats['dnd_skipped'] ?? 0), $stats['invalid']);
    } else {
        $meta['message'] = "Processed {$meta['processed']} of {$meta['total']} rows...";
    }

    file_put_contents($progress_file, json_encode($meta, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE));
    if (!$has_more) @unlink($path);
    uploadSendJson([
        'status' => $meta['status'],
        'percent' => $meta['percent'],
        'processed' => $meta['processed'],
        'total' => $meta['total'],
        'message' => $meta['message'],
        'has_more' => $has_more,
        'review' => array_values($meta['review']),
        'stats' => $stats,
        'logs' => $logs
    ]);
}

if (isset($_GET['upload_progress']) && !empty($_GET['task_id'])) {
    $task_id = $_GET['task_id'];
    $progress_file = sys_get_temp_dir() . '/callnow_upload_' . md5($task_id) . '.json';
    if (!file_exists($progress_file)) {
        uploadSendJson(['status' => 'error', 'error' => 'Task not found']);
    }
    $meta = json_decode(file_get_contents($progress_file), true);
    if ((int)($meta['user_id'] ?? 0) !== USER_ID ||
        ($meta['database'] ?? null) !== $link->query('SELECT DATABASE()')->fetch_row()[0] ||
        (($meta['target'] ?? '') !== 'main' && !isAdmin())) {
        uploadSendJson(['status' => 'error', 'error' => 'Upload task access denied'], 403);
    }
    unset($meta['path']);
    uploadSendJson($meta);
}
?>
<?php 
$pageTitle = 'Upload CSV • CallNow CRM'; 
include __DIR__ . '/../../php_scripts/header.php';
?>


<style>
/* ============ Upload Customer Database — Page-Scoped Styles ============ */
.upload-csv-page {
  --uc-primary: #6D42F5;
  --uc-primary-hover: #5B32D6;
  --uc-primary-light: #F3EEFF;
  --uc-primary-border: #DDD2FF;
  --uc-blue: #3B82F6;
  --uc-blue-light: #EFF6FF;
  --uc-blue-border: #BFDBFE;
  --uc-success: #16A34A;
  --uc-success-light: #ECFDF3;
  --uc-success-border: #BBF7D0;
  --uc-warning: #F59E0B;
  --uc-warning-light: #FFFBEB;
  --uc-warning-border: #FDE68A;
  --uc-danger: #E11D48;
  --uc-danger-light: #FFF1F2;
  --uc-danger-border: #FECDD3;
  --uc-text-main: #172033;
  --uc-text-muted: #64748B;
  --uc-card-bg: #FFFFFF;
  --uc-border: #E2E8F0;
  --uc-shadow-sm: 0 1px 3px rgba(0, 0, 0, 0.05);
  --uc-shadow: 0 4px 6px -1px rgba(0, 0, 0, 0.06), 0 2px 4px -2px rgba(0, 0, 0, 0.04);
  --uc-shadow-md: 0 10px 15px -3px rgba(109, 66, 245, 0.08), 0 4px 6px -4px rgba(0, 0, 0, 0.03);
  --uc-radius: 12px;
  --uc-radius-lg: 16px;
  --uc-radius-sm: 8px;
  color: var(--uc-text-main);
  padding: 0.5rem 0.25rem;
}

/* Page Header */
.upload-csv-page .uc-page-header {
  background: #FFFFFF;
  border: 1px solid var(--uc-border);
  border-radius: var(--uc-radius-lg);
  padding: 1.25rem 1.5rem;
  box-shadow: var(--uc-shadow-sm);
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 1.25rem;
  flex-wrap: wrap;
  margin-bottom: 1.25rem;
}
.upload-csv-page .uc-header-icon-box {
  width: 48px;
  height: 48px;
  border-radius: 12px;
  background: var(--uc-primary-light);
  border: 1px solid var(--uc-primary-border);
  color: var(--uc-primary);
  display: flex;
  align-items: center;
  justify-content: center;
  font-size: 1.45rem;
  flex-shrink: 0;
}
.upload-csv-page .uc-page-title {
  font-size: 1.25rem;
  font-weight: 700;
  color: var(--uc-text-main);
  margin-bottom: 0.15rem;
  letter-spacing: -0.01em;
}
.upload-csv-page .uc-page-subtitle {
  font-size: 0.8125rem;
  color: var(--uc-text-muted);
}
.upload-csv-page .breadcrumb {
  margin-bottom: 0.35rem;
}
.upload-csv-page .breadcrumb-item a {
  color: var(--uc-primary);
  text-decoration: none;
}
.upload-csv-page .breadcrumb-item a:hover {
  text-decoration: underline;
}
.upload-csv-page .breadcrumb-item.active {
  color: var(--uc-text-muted);
}

/* Header Buttons */
.upload-csv-page .uc-btn-ghost {
  background: #FFFFFF;
  border: 1px solid var(--uc-border);
  color: #475569;
  font-size: 0.8125rem;
  font-weight: 500;
  padding: 0.45rem 0.85rem;
  border-radius: 8px;
  display: inline-flex;
  align-items: center;
  gap: 0.4rem;
  transition: all 0.15s ease;
  text-decoration: none;
  cursor: pointer;
}
.upload-csv-page .uc-btn-ghost:hover {
  background: #F8FAFC;
  border-color: #CBD5E1;
  color: #1E293B;
  transform: translateY(-1px);
}
.upload-csv-page .uc-btn-soft-primary {
  background: var(--uc-primary-light);
  border: 1px solid var(--uc-primary-border);
  color: var(--uc-primary);
  font-size: 0.8125rem;
  font-weight: 500;
  padding: 0.45rem 0.85rem;
  border-radius: 8px;
  display: inline-flex;
  align-items: center;
  gap: 0.4rem;
  transition: all 0.15s ease;
  text-decoration: none;
  cursor: pointer;
}
.upload-csv-page .uc-btn-soft-primary:hover {
  background: #EBE3FF;
  border-color: #C8B8FF;
  color: var(--uc-primary-hover);
  transform: translateY(-1px);
}

/* Stepper Card */
.upload-csv-page .uc-stepper-card {
  background: #FFFFFF;
  border: 1px solid var(--uc-border);
  border-radius: var(--uc-radius);
  padding: 1rem 1.5rem;
  box-shadow: var(--uc-shadow-sm);
  margin-bottom: 1.25rem;
}
.upload-csv-page .uc-stepper {
  display: flex;
  align-items: center;
  justify-content: space-between;
  position: relative;
  width: 100%;
}
.upload-csv-page .uc-step {
  display: flex;
  align-items: center;
  gap: 0.75rem;
  z-index: 2;
  background: #FFFFFF;
  padding: 0 0.5rem;
}
.upload-csv-page .uc-step-circle {
  width: 32px;
  height: 32px;
  border-radius: 50%;
  display: flex;
  align-items: center;
  justify-content: center;
  font-weight: 600;
  font-size: 0.8125rem;
  transition: all 0.25s ease;
  flex-shrink: 0;
}
.upload-csv-page .uc-step-text {
  display: flex;
  flex-direction: column;
}
.upload-csv-page .uc-step-label {
  font-size: 0.65rem;
  text-transform: uppercase;
  letter-spacing: 0.05em;
  font-weight: 600;
  color: #94A3B8;
  line-height: 1;
  margin-bottom: 0.2rem;
}
.upload-csv-page .uc-step-title {
  font-size: 0.8125rem;
  font-weight: 600;
  color: var(--uc-text-main);
  line-height: 1.2;
}

/* Step States */
.upload-csv-page .uc-step.step-upcoming .uc-step-circle {
  background: #F1F5F9;
  color: #94A3B8;
  border: 1.5px solid #E2E8F0;
}
.upload-csv-page .uc-step.step-upcoming .uc-step-circle .uc-step-check { display: none; }
.upload-csv-page .uc-step.step-upcoming .uc-step-title { color: #94A3B8; }

.upload-csv-page .uc-step.step-active .uc-step-circle {
  background: var(--uc-primary);
  color: #FFFFFF;
  border: 1.5px solid var(--uc-primary);
  box-shadow: 0 0 0 4px var(--uc-primary-light);
}
.upload-csv-page .uc-step.step-active .uc-step-circle .uc-step-check { display: none; }
.upload-csv-page .uc-step.step-active .uc-step-title { color: var(--uc-primary); }

.upload-csv-page .uc-step.step-completed .uc-step-circle {
  background: var(--uc-success);
  color: #FFFFFF;
  border: 1.5px solid var(--uc-success);
}
.upload-csv-page .uc-step.step-completed .uc-step-circle .uc-step-num { display: none; }
.upload-csv-page .uc-step.step-completed .uc-step-circle .uc-step-check { display: inline-block; font-size: 0.95rem; }
.upload-csv-page .uc-step.step-completed .uc-step-title { color: var(--uc-text-main); }

.upload-csv-page .uc-step-connector {
  flex-grow: 1;
  height: 2px;
  background: #E2E8F0;
  margin: 0 0.5rem;
  transition: all 0.3s ease;
}
.upload-csv-page .uc-step-connector.conn-completed {
  background: var(--uc-success);
}
.upload-csv-page .uc-step-connector.conn-active {
  background: var(--uc-primary);
}

/* Common Card */
.upload-csv-page .uc-card {
  background: var(--uc-card-bg);
  border: 1px solid var(--uc-border);
  border-radius: var(--uc-radius);
  box-shadow: var(--uc-shadow-sm);
  overflow: hidden;
  margin-bottom: 1.25rem;
  transition: box-shadow 0.2s ease;
}
.upload-csv-page .uc-card:hover {
  box-shadow: var(--uc-shadow);
}
.upload-csv-page .uc-card-header {
  padding: 0.95rem 1.25rem;
  background: #FFFFFF;
  border-bottom: 1px solid #F1F5F9;
  display: flex;
  align-items: center;
  justify-content: space-between;
}
.upload-csv-page .uc-card-title {
  font-size: 0.9375rem;
  font-weight: 600;
  color: var(--uc-text-main);
  display: flex;
  align-items: center;
  gap: 0.55rem;
  margin-bottom: 0;
}
.upload-csv-page .uc-header-badge-icon {
  width: 28px;
  height: 28px;
  border-radius: 8px;
  background: var(--uc-primary-light);
  color: var(--uc-primary);
  display: inline-flex;
  align-items: center;
  justify-content: center;
  font-size: 0.95rem;
}
.upload-csv-page .uc-card-body {
  padding: 1.25rem;
}

/* Target Database Grid */
.upload-csv-page .uc-target-grid {
  display: grid;
  grid-template-columns: repeat(3, 1fr);
  gap: 0.85rem;
}
.upload-csv-page .uc-target-card {
  border: 1.5px solid var(--uc-border);
  border-radius: 10px;
  padding: 0.9rem;
  background: #FFFFFF;
  cursor: pointer;
  transition: all 0.2s ease;
  position: relative;
  user-select: none;
}
.upload-csv-page .uc-target-card:hover {
  border-color: var(--uc-primary-border);
  background: #FAF9FF;
  transform: translateY(-1px);
}
.upload-csv-page .uc-target-card.selected {
  border-color: var(--uc-primary);
  background: var(--uc-primary-light);
  box-shadow: 0 0 0 1px var(--uc-primary);
}
.upload-csv-page .uc-target-icon {
  width: 36px;
  height: 36px;
  border-radius: 8px;
  background: #F8FAFC;
  border: 1px solid #E2E8F0;
  color: #475569;
  display: flex;
  align-items: center;
  justify-content: center;
  font-size: 1.1rem;
  transition: all 0.2s ease;
}
.upload-csv-page .uc-target-card.selected .uc-target-icon {
  background: #FFFFFF;
  border-color: var(--uc-primary-border);
  color: var(--uc-primary);
}
.upload-csv-page .uc-target-title {
  font-size: 0.875rem;
  font-weight: 600;
  color: var(--uc-text-main);
  margin-top: 0.5rem;
  margin-bottom: 0.2rem;
}
.upload-csv-page .uc-target-card.selected .uc-target-title {
  color: var(--uc-primary);
}
.upload-csv-page .uc-target-desc {
  font-size: 0.725rem;
  color: var(--uc-text-muted);
  line-height: 1.3;
}
.upload-csv-page .uc-badge-recommended {
  background: var(--uc-primary);
  color: #FFFFFF;
  font-size: 0.65rem;
  font-weight: 600;
  padding: 0.15rem 0.5rem;
  border-radius: 999px;
  text-transform: uppercase;
  letter-spacing: 0.04em;
}

/* Options Bar */
.upload-csv-page .uc-options-bar {
  background: #F8FAFC;
  border: 1px solid var(--uc-border);
}
.upload-csv-page .form-check-input:checked {
  background-color: var(--uc-primary);
  border-color: var(--uc-primary);
}
.upload-csv-page .form-check-input:focus {
  border-color: var(--uc-primary-border);
  box-shadow: 0 0 0 0.2rem rgba(109, 66, 245, 0.15);
}

/* Drop Zone */
.upload-csv-page .uc-dropzone {
  border: 2px dashed var(--uc-primary-border);
  border-radius: var(--uc-radius);
  padding: 2.25rem 1.5rem;
  text-align: center;
  background: linear-gradient(180deg, #FFFFFF 0%, #FAF8FF 100%);
  cursor: pointer;
  transition: all 0.2s ease;
  outline: none;
}
.upload-csv-page .uc-dropzone:hover,
.upload-csv-page .uc-dropzone.dragover {
  border-color: var(--uc-primary);
  background: var(--uc-primary-light);
  transform: translateY(-2px);
  box-shadow: var(--uc-shadow);
}
.upload-csv-page .uc-dropzone-icon {
  width: 52px;
  height: 52px;
  border-radius: 50%;
  background: var(--uc-primary-light);
  border: 1px solid var(--uc-primary-border);
  color: var(--uc-primary);
  display: flex;
  align-items: center;
  justify-content: center;
  font-size: 1.6rem;
  margin: 0 auto 0.75rem auto;
}
.upload-csv-page .uc-dropzone-title {
  font-size: 0.95rem;
  font-weight: 600;
  color: var(--uc-text-main);
  margin-bottom: 0.25rem;
}
.upload-csv-page .uc-dropzone-sub {
  font-size: 0.775rem;
  color: var(--uc-text-muted);
}
.upload-csv-page .uc-pill-badge {
  display: inline-flex;
  align-items: center;
  padding: 0.25rem 0.65rem;
  border-radius: 999px;
  font-size: 0.725rem;
  font-weight: 500;
  background: #FFFFFF;
  border: 1px solid #E2E8F0;
  color: #475569;
}

/* File Selected State Card */
.upload-csv-page .uc-file-selected-card {
  background: var(--uc-success-light);
  border: 1.5px solid var(--uc-success-border);
  border-radius: var(--uc-radius);
  padding: 1rem 1.25rem;
}
.upload-csv-page .uc-file-icon {
  width: 42px;
  height: 42px;
  border-radius: 10px;
  background: #DCFCE7;
  color: var(--uc-success);
  display: flex;
  align-items: center;
  justify-content: center;
  font-size: 1.5rem;
  flex-shrink: 0;
}

/* Consent Box */
.upload-csv-page .uc-consent-box {
  background: #F8FAFC;
  border: 1px solid var(--uc-border);
  border-radius: 8px;
}
.upload-csv-page .uc-link-primary {
  color: var(--uc-primary);
  text-decoration: underline;
}
.upload-csv-page .uc-link-primary:hover {
  color: var(--uc-primary-hover);
}

/* Primary Action Button */
.upload-csv-page .uc-btn-import {
  background: linear-gradient(135deg, #6D42F5 0%, #7E57C2 100%);
  color: #FFFFFF;
  border: none;
  border-radius: 9px;
  font-weight: 600;
  font-size: 0.875rem;
  padding: 0.65rem 1.6rem;
  box-shadow: 0 4px 12px rgba(109, 66, 245, 0.25);
  display: inline-flex;
  align-items: center;
  transition: all 0.18s ease;
  cursor: pointer;
}
.upload-csv-page .uc-btn-import:hover:not(:disabled) {
  background: linear-gradient(135deg, #5B32D6 0%, #6A45B8 100%);
  color: #FFFFFF;
  transform: translateY(-1px);
  box-shadow: 0 6px 16px rgba(109, 66, 245, 0.32);
}
.upload-csv-page .uc-btn-import:disabled {
  opacity: 0.55;
  cursor: not-allowed;
  box-shadow: none;
}

/* Metric Cards */
.upload-csv-page .uc-metric-card {
  border-radius: 10px;
  padding: 0.85rem 1rem;
  position: relative;
  transition: all 0.18s ease;
}
.upload-csv-page .uc-metric-card:hover {
  transform: translateY(-1px);
}
.upload-csv-page .metric-processed {
  background: var(--uc-blue-light);
  border: 1px solid var(--uc-blue-border);
}
.upload-csv-page .metric-processed .uc-metric-label { color: var(--uc-blue); }
.upload-csv-page .metric-processed .uc-metric-icon { color: var(--uc-blue); background: rgba(59, 130, 246, 0.12); }
.upload-csv-page .metric-processed .uc-metric-value { color: #1E3A8A; }
.upload-csv-page .metric-processed .uc-metric-sub { color: #60A5FA; }

.upload-csv-page .metric-inserted {
  background: var(--uc-success-light);
  border: 1px solid var(--uc-success-border);
}
.upload-csv-page .metric-inserted .uc-metric-label { color: var(--uc-success); }
.upload-csv-page .metric-inserted .uc-metric-icon { color: var(--uc-success); background: rgba(22, 163, 74, 0.12); }
.upload-csv-page .metric-inserted .uc-metric-value { color: #14532D; }
.upload-csv-page .metric-inserted .uc-metric-sub { color: #4ADE80; }

.upload-csv-page .metric-duplicates {
  background: var(--uc-warning-light);
  border: 1px solid var(--uc-warning-border);
}
.upload-csv-page .metric-duplicates .uc-metric-label { color: #D97706; }
.upload-csv-page .metric-duplicates .uc-metric-icon { color: #D97706; background: rgba(245, 158, 11, 0.12); }
.upload-csv-page .metric-duplicates .uc-metric-value { color: #78350F; }
.upload-csv-page .metric-duplicates .uc-metric-sub { color: #FBBF24; }

.upload-csv-page .metric-invalid {
  background: var(--uc-danger-light);
  border: 1px solid var(--uc-danger-border);
}
.upload-csv-page .metric-invalid .uc-metric-label { color: var(--uc-danger); }
.upload-csv-page .metric-invalid .uc-metric-icon { color: var(--uc-danger); background: rgba(225, 29, 72, 0.12); }
.upload-csv-page .metric-invalid .uc-metric-value { color: #881337; }
.upload-csv-page .metric-invalid .uc-metric-sub { color: #F87171; }

.upload-csv-page .uc-metric-label {
  font-size: 0.6875rem;
  font-weight: 700;
  letter-spacing: 0.05em;
  text-transform: uppercase;
}
.upload-csv-page .uc-metric-icon {
  width: 28px;
  height: 28px;
  border-radius: 6px;
  display: flex;
  align-items: center;
  justify-content: center;
  font-size: 0.9rem;
}
.upload-csv-page .uc-metric-value {
  font-size: 1.55rem;
  font-weight: 800;
  line-height: 1.2;
}
.upload-csv-page .uc-metric-sub {
  font-size: 0.725rem;
  margin-top: 0.2rem;
}

/* Live Progress Box in Summary */
.upload-csv-page .uc-live-progress-box {
  background: #F8FAFC;
  border: 1px solid var(--uc-border);
}
.upload-csv-page .uc-progress {
  background: #E2E8F0;
  border-radius: 999px;
  overflow: hidden;
}
.upload-csv-page .uc-progress .progress-bar {
  background: linear-gradient(90deg, #6D42F5 0%, #8C72FF 100%);
}

/* Preview Table */
.upload-csv-page .uc-preview-table-wrapper {
  max-height: 380px;
  overflow: auto;
}
.upload-csv-page .uc-summary-column {
  position: relative;
}
@media (min-width: 992px) {
  .upload-csv-page .uc-summary-column {
    position: sticky;
    top: 0.75rem;
    align-self: flex-start;
    max-height: calc(100vh - 1.5rem);
    overflow-y: auto;
    padding-bottom: 0.25rem;
  }
}
.upload-csv-page .uc-ready-strip {
  display: flex;
  flex-wrap: wrap;
  gap: 0.5rem 0.75rem;
  padding: 0.65rem 0.85rem;
  border-radius: 10px;
  background: #F8FAFC;
  border: 1px solid var(--uc-border);
  margin-bottom: 0.85rem;
}
.upload-csv-page .uc-ready-item {
  display: inline-flex;
  align-items: center;
  gap: 0.35rem;
  font-size: 0.75rem;
  font-weight: 600;
  color: #94A3B8;
}
.upload-csv-page .uc-ready-item.is-ok {
  color: #15803D;
}
.upload-csv-page .uc-ready-item.is-ok .uc-ready-dot {
  background: #16A34A;
  border-color: #16A34A;
  color: #fff;
}
.upload-csv-page .uc-ready-dot {
  width: 18px;
  height: 18px;
  border-radius: 50%;
  border: 1.5px solid #CBD5E1;
  display: inline-flex;
  align-items: center;
  justify-content: center;
  font-size: 0.65rem;
  flex-shrink: 0;
}
.upload-csv-page .uc-quick-links {
  display: flex;
  flex-wrap: wrap;
  gap: 0.4rem;
  margin-top: 0.5rem;
}
.upload-csv-page .uc-quick-link {
  display: inline-flex;
  align-items: center;
  gap: 0.3rem;
  padding: 0.2rem 0.55rem;
  border-radius: 999px;
  font-size: 0.72rem;
  font-weight: 600;
  border: 1px solid var(--uc-border);
  background: #fff;
  color: #475569;
  text-decoration: none;
}
.upload-csv-page .uc-quick-link:hover {
  border-color: var(--uc-primary-border);
  color: var(--uc-primary);
  background: var(--uc-primary-light);
}
.upload-csv-page .uc-mobile-import-bar {
  display: none;
  position: fixed;
  left: 0;
  right: 0;
  bottom: 0;
  z-index: 1040;
  padding: 0.65rem 0.85rem calc(0.65rem + env(safe-area-inset-bottom, 0px));
  background: rgba(255, 255, 255, 0.96);
  border-top: 1px solid var(--uc-border);
  box-shadow: 0 -8px 24px rgba(15, 23, 42, 0.08);
  backdrop-filter: blur(10px);
}
.upload-csv-page .uc-mobile-import-bar .uc-btn-import {
  width: 100%;
  justify-content: center;
}
.upload-csv-page .uc-target-card:focus-visible {
  outline: 2px solid var(--uc-primary);
  outline-offset: 2px;
}
.upload-csv-page .uc-dropzone:focus-visible {
  outline: 2px solid var(--uc-primary);
  outline-offset: 2px;
}
.upload-csv-page .uc-table {
  font-size: 0.785rem;
  margin-bottom: 0;
}
.upload-csv-page .uc-table thead th {
  background: #F8FAFC;
  color: #475569;
  font-weight: 600;
  text-transform: uppercase;
  font-size: 0.7rem;
  letter-spacing: 0.03em;
  border-bottom: 1px solid var(--uc-border);
  padding: 0.65rem 0.75rem;
  position: sticky;
  top: 0;
  z-index: 10;
}
.upload-csv-page .uc-table tbody td {
  padding: 0.55rem 0.75rem;
  vertical-align: middle;
  border-bottom: 1px solid #F1F5F9;
}
.upload-csv-page .uc-table tbody tr:hover td {
  background: #FAF8FF;
}

/* Activity Logs List */
.upload-csv-page .uc-log-item {
  border-bottom: 1px solid #F1F5F9;
  padding: 0.5rem 0;
}
.upload-csv-page .uc-log-item:last-child {
  border-bottom: none;
}
.upload-csv-page .badge-danger {
  background-color: var(--uc-danger-light);
  color: var(--uc-danger);
  border: 1px solid var(--uc-danger-border);
}
.upload-csv-page .badge-warning {
  background-color: var(--uc-warning-light);
  color: #D97706;
  border: 1px solid var(--uc-warning-border);
}
.upload-csv-page .badge-success {
  background-color: var(--uc-success-light);
  color: var(--uc-success);
  border: 1px solid var(--uc-success-border);
}
.upload-csv-page .badge-info {
  background-color: var(--uc-blue-light);
  color: var(--uc-blue);
  border: 1px solid var(--uc-blue-border);
}

/* Modals */
.upload-csv-modal .modal-content {
  border: 1px solid var(--uc-border);
  border-radius: var(--uc-radius-lg);
  box-shadow: var(--uc-shadow-md);
  overflow: visible;
}
.upload-csv-modal .modal-body {
  max-height: min(72vh, 560px);
  overflow-y: auto;
}
.upload-csv-modal .modal-header {
  background: #FAF9FF;
  border-bottom: 1px solid var(--uc-primary-border);
  padding: 1rem 1.25rem;
}
.upload-csv-modal .modal-title {
  font-size: 1rem;
  font-weight: 700;
  color: var(--uc-text-main);
}
.upload-csv-modal .modal-body {
  padding: 1.25rem;
}

/* Responsive Breakpoints */
@media (max-width: 991.98px) {
  .upload-csv-page .uc-target-grid {
    grid-template-columns: 1fr;
  }
}
@media (max-width: 767.98px) {
  .upload-csv-page {
    padding-bottom: 5.75rem;
  }
  .upload-csv-page .uc-mobile-import-bar {
    display: block;
  }
  .upload-csv-page .uc-stepper {
    display: none;
  }
  .upload-csv-page .uc-mobile-stepper {
    display: block !important;
  }
  .upload-csv-page .uc-stepper-card {
    padding: 0.75rem 0.9rem;
  }
}
@media (max-width: 575.98px) {
  .upload-csv-page .uc-stepper-card {
    padding: 0.7rem 0.85rem;
  }
  .upload-csv-page .uc-page-header {
    padding: 1rem;
  }
}

.upload-csv-page .uc-mobile-stepper {
  display: none;
}
.upload-csv-page .uc-mobile-stepper-track {
  height: 5px;
  background: #E2E8F0;
  border-radius: 999px;
  overflow: hidden;
  margin-top: 0.45rem;
}
.upload-csv-page .uc-mobile-stepper-fill {
  height: 100%;
  background: linear-gradient(90deg, #6D42F5 0%, #8C72FF 100%);
  border-radius: 999px;
  transition: width 0.3s ease;
}
.upload-csv-page .uc-mobile-stepper-fill.is-complete {
  background: var(--uc-success);
}

.upload-csv-page .uc-sim-badge {
  display: inline-flex;
  align-items: center;
  gap: 0.3rem;
  padding: 0.2rem 0.6rem;
  border-radius: 999px;
  font-size: 0.7rem;
  font-weight: 700;
  background: var(--uc-warning-light);
  color: #B45309;
  border: 1px solid var(--uc-warning-border);
}
.upload-csv-page .uc-config-card.is-dryrun {
  border-color: var(--uc-warning-border);
  box-shadow: 0 0 0 1px rgba(245, 158, 11, 0.18);
}

.upload-csv-page .uc-context-banner {
  border-radius: 10px;
  padding: 0.6rem 0.85rem;
  font-size: 0.75rem;
  display: flex;
  align-items: center;
  gap: 0.55rem;
  border: 1px solid var(--uc-primary-border);
  background: var(--uc-primary-light);
  color: #3730A3;
  transition: all 0.2s ease;
}
.upload-csv-page .uc-context-banner.is-main {
  border-color: var(--uc-warning-border);
  background: var(--uc-warning-light);
  color: #92400E;
}
.upload-csv-page .uc-context-banner.is-both {
  border-color: var(--uc-blue-border);
  background: var(--uc-blue-light);
  color: #1E40AF;
}

.upload-csv-page .uc-chip-group {
  display: inline-flex;
  flex-wrap: wrap;
  gap: 0.35rem;
}
.upload-csv-page .uc-filter-chip,
.upload-csv-page .uc-log-chip {
  appearance: none;
  border: 1px solid var(--uc-border);
  background: var(--uc-card-bg);
  color: var(--uc-text-muted);
  font-size: 0.7rem;
  font-weight: 600;
  padding: 0.2rem 0.58rem;
  border-radius: 999px;
  cursor: pointer;
  transition: all 0.15s ease;
  display: inline-flex;
  align-items: center;
  gap: 0.3rem;
}
.upload-csv-page .uc-filter-chip:hover,
.upload-csv-page .uc-log-chip:hover {
  border-color: var(--uc-primary-border);
  color: var(--uc-primary);
}
.upload-csv-page .uc-filter-chip.active,
.upload-csv-page .uc-log-chip.active {
  background: var(--uc-primary);
  border-color: var(--uc-primary);
  color: #FFFFFF;
}
.upload-csv-page .uc-filter-chip.chip-valid.active {
  background: var(--uc-success);
  border-color: var(--uc-success);
}
.upload-csv-page .uc-filter-chip.chip-invalid.active,
.upload-csv-page .uc-log-chip.chip-danger.active {
  background: var(--uc-danger);
  border-color: var(--uc-danger);
}
.upload-csv-page .uc-log-chip.chip-warning.active {
  background: #D97706;
  border-color: #D97706;
}
.upload-csv-page .uc-log-chip.chip-success.active {
  background: var(--uc-success);
  border-color: var(--uc-success);
}

.upload-csv-page .uc-col-map-pill {
  display: inline-block;
  margin-top: 0.2rem;
  padding: 0.08rem 0.4rem;
  border-radius: 999px;
  font-size: 0.6rem;
  font-weight: 700;
  letter-spacing: 0.02em;
  text-transform: none;
  white-space: nowrap;
}
.upload-csv-page .uc-col-map-pill.is-mapped {
  background: var(--uc-success-light);
  color: #15803D;
  border: 1px solid var(--uc-success-border);
}
.upload-csv-page .uc-col-map-pill.is-unmapped {
  background: #F1F5F9;
  color: #64748B;
  border: 1px solid #CBD5E1;
}
.upload-csv-page .uc-col-map-pill.is-missing {
  background: var(--uc-danger-light);
  color: var(--uc-danger);
  border: 1px solid var(--uc-danger-border);
}
.upload-csv-page .uc-norm-changed {
  color: #15803D;
  font-weight: 700;
  background: var(--uc-success-light);
  padding: 0.08rem 0.35rem;
  border-radius: 5px;
  border: 1px solid var(--uc-success-border);
}
.upload-csv-page .uc-preview-row-invalid td {
  background-color: #FFF5F5;
}
.upload-csv-page .uc-table .uc-sticky-col-1 {
  position: sticky;
  left: 0;
  z-index: 6;
  background: var(--uc-card-bg);
  min-width: 38px;
}
.upload-csv-page .uc-table .uc-sticky-col-2 {
  position: sticky;
  left: 38px;
  z-index: 6;
  background: var(--uc-card-bg);
  box-shadow: 2px 0 4px -2px rgba(15, 23, 42, 0.08);
  min-width: 120px;
}
.upload-csv-page .uc-table thead th.uc-sticky-col-1,
.upload-csv-page .uc-table thead th.uc-sticky-col-2 {
  z-index: 12;
  background: #F8FAFC;
}
.upload-csv-page .uc-preview-row-invalid td.uc-sticky-col-1,
.upload-csv-page .uc-preview-row-invalid td.uc-sticky-col-2 {
  background: #FFF5F5;
}

.upload-csv-page .uc-dist-bar {
  display: flex;
  height: 7px;
  border-radius: 999px;
  overflow: hidden;
  background: #E2E8F0;
  gap: 1px;
}
.upload-csv-page .uc-dist-seg {
  height: 100%;
  transition: width 0.3s ease;
}
.upload-csv-page .uc-dist-seg-inserted { background: var(--uc-success); }
.upload-csv-page .uc-dist-seg-dup { background: var(--uc-warning); }
.upload-csv-page .uc-dist-seg-invalid { background: var(--uc-danger); }
.upload-csv-page .uc-dist-legend {
  display: flex;
  flex-wrap: wrap;
  gap: 0.65rem;
  font-size: 0.68rem;
  color: var(--uc-text-muted);
  margin-top: 0.35rem;
}
.upload-csv-page .uc-dist-dot {
  display: inline-block;
  width: 7px;
  height: 7px;
  border-radius: 50%;
  margin-right: 0.25rem;
}
@keyframes ucMetricPulse {
  0% { transform: scale(1); }
  50% { transform: scale(1.03); }
  100% { transform: scale(1); }
}
.upload-csv-page .uc-metric-pulse {
  animation: ucMetricPulse 0.3s ease;
}

.upload-csv-page .uc-ready-item {
  background: transparent;
  border: none;
  padding: 0;
  cursor: pointer;
  transition: color 0.15s ease;
}
.upload-csv-page .uc-ready-item:not(.is-ok):hover {
  color: var(--uc-primary);
}
.upload-csv-page .uc-cta-hint {
  font-size: 0.72rem;
  color: #D97706;
  font-weight: 500;
}

.upload-csv-page .uc-log-toolbar {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  justify-content: space-between;
  gap: 0.45rem;
  margin-bottom: 0.65rem;
}
.upload-csv-page .uc-log-search {
  max-width: 190px;
  font-size: 0.72rem;
  padding: 0.22rem 0.55rem;
}
.upload-csv-page .uc-log-action-btn {
  padding: 0.2rem 0.5rem;
  font-size: 0.7rem;
  border-radius: 6px;
}

.upload-csv-page .uc-maintenance-bar {
  background: var(--uc-card-bg);
  border: 1px solid var(--uc-border);
  border-radius: var(--uc-radius);
  box-shadow: var(--uc-shadow-sm);
  margin-top: 0.5rem;
  overflow: hidden;
}
.upload-csv-page .uc-maintenance-toggle {
  width: 100%;
  background: transparent;
  border: none;
  padding: 0.85rem 1.25rem;
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 0.75rem;
  color: var(--uc-text-muted);
  font-size: 0.82rem;
  font-weight: 600;
  cursor: pointer;
  text-align: left;
  transition: background 0.15s ease, color 0.15s ease;
}
.upload-csv-page .uc-maintenance-toggle:hover {
  background: #F8FAFC;
  color: var(--uc-text-main);
}
.upload-csv-page .uc-maintenance-chevron {
  transition: transform 0.2s ease;
}
.upload-csv-page .uc-maintenance-toggle[aria-expanded="true"] .uc-maintenance-chevron {
  transform: rotate(180deg);
}

.uc-global-drop-overlay {
  display: none;
  position: fixed;
  inset: 0;
  z-index: 2000;
  background: rgba(15, 23, 42, 0.52);
  backdrop-filter: blur(4px);
  align-items: center;
  justify-content: center;
  padding: 1.5rem;
  pointer-events: none;
}
.uc-global-drop-overlay.is-active {
  display: flex;
}
.uc-global-drop-box {
  background: #FFFFFF;
  border: 2.5px dashed #6D42F5;
  border-radius: 20px;
  padding: 2.5rem 3rem;
  text-align: center;
  box-shadow: 0 24px 60px rgba(15, 23, 42, 0.28);
  color: #172033;
  max-width: 420px;
}

.upload-csv-modal .modal-dialog {
  transition: max-width 0.2s ease;
}
.upload-csv-modal .uc-review-toolbar {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  justify-content: space-between;
  gap: 0.5rem;
  margin-bottom: 0.65rem;
}
.upload-csv-modal .uc-review-table-wrap {
  max-height: 19rem;
  overflow: auto;
  border: 1px solid #E2E8F0;
  border-radius: 10px;
  background: #FFFFFF;
}
.upload-csv-modal .uc-review-table {
  width: 100%;
  font-size: 0.76rem;
  margin-bottom: 0;
}
.upload-csv-modal .uc-review-table thead th {
  position: sticky;
  top: 0;
  z-index: 2;
  background: #F8FAFC;
  color: #475569;
  font-size: 0.68rem;
  font-weight: 700;
  text-transform: uppercase;
  padding: 0.5rem 0.65rem;
  border-bottom: 1px solid #E2E8F0;
}
.upload-csv-modal .uc-review-table tbody td {
  padding: 0.48rem 0.65rem;
  border-bottom: 1px solid #F1F5F9;
  vertical-align: middle;
}
.upload-csv-modal .uc-complete-grid {
  display: grid;
  grid-template-columns: repeat(2, 1fr);
  gap: 0.6rem;
  margin-top: 0.75rem;
}
.upload-csv-modal .uc-complete-stat {
  border-radius: 10px;
  padding: 0.65rem 0.85rem;
  border: 1px solid #E2E8F0;
  background: #F8FAFC;
}
.upload-csv-modal .uc-complete-stat-label {
  font-size: 0.64rem;
  font-weight: 700;
  text-transform: uppercase;
  letter-spacing: 0.04em;
  color: #64748B;
}
.upload-csv-modal .uc-complete-stat-val {
  font-size: 1.25rem;
  font-weight: 800;
  line-height: 1.25;
}
.upload-csv-modal .uc-complete-stat.stat-main { background: #EFF6FF; border-color: #BFDBFE; }
.upload-csv-modal .uc-complete-stat.stat-main .uc-complete-stat-val { color: #1D4ED8; }
.upload-csv-modal .uc-complete-stat.stat-temp { background: #ECFDF3; border-color: #BBF7D0; }
.upload-csv-modal .uc-complete-stat.stat-temp .uc-complete-stat-val { color: #15803D; }
.upload-csv-modal .uc-complete-stat.stat-skip { background: #FFFBEB; border-color: #FDE68A; }
.upload-csv-modal .uc-complete-stat.stat-skip .uc-complete-stat-val { color: #B45309; }
.upload-csv-modal .uc-complete-stat.stat-inv { background: #FFF1F2; border-color: #FECDD3; }
.upload-csv-modal .uc-complete-stat.stat-inv .uc-complete-stat-val { color: #BE123C; }

[data-bs-theme="dark"] .upload-csv-page {
  --uc-primary: #8B6BFF;
  --uc-primary-hover: #7C5CFF;
  --uc-primary-light: rgba(124, 92, 255, 0.16);
  --uc-primary-border: rgba(139, 107, 255, 0.42);
  --uc-blue: #60A5FA;
  --uc-blue-light: rgba(59, 130, 246, 0.14);
  --uc-blue-border: rgba(96, 165, 250, 0.35);
  --uc-success: #4ADE80;
  --uc-success-light: rgba(34, 197, 94, 0.14);
  --uc-success-border: rgba(74, 222, 128, 0.35);
  --uc-warning: #FBBF24;
  --uc-warning-light: rgba(245, 158, 11, 0.14);
  --uc-warning-border: rgba(251, 191, 36, 0.35);
  --uc-danger: #FB7185;
  --uc-danger-light: rgba(225, 29, 72, 0.16);
  --uc-danger-border: rgba(251, 113, 133, 0.35);
  --uc-text-main: #F1F5F9;
  --uc-text-muted: #94A3B8;
  --uc-card-bg: #131C2E;
  --uc-border: #243049;
  color: var(--uc-text-main);
}
[data-bs-theme="dark"] .upload-csv-page .uc-page-header,
[data-bs-theme="dark"] .upload-csv-page .uc-stepper-card,
[data-bs-theme="dark"] .upload-csv-page .uc-card,
[data-bs-theme="dark"] .upload-csv-page .uc-card-header,
[data-bs-theme="dark"] .upload-csv-page .uc-step,
[data-bs-theme="dark"] .upload-csv-page .uc-target-card,
[data-bs-theme="dark"] .upload-csv-page .uc-maintenance-bar {
  background: #131C2E;
  border-color: #243049;
  color: #F1F5F9;
}
[data-bs-theme="dark"] .upload-csv-page .uc-card-header {
  border-bottom-color: #1E2A42;
}
[data-bs-theme="dark"] .upload-csv-page .uc-btn-ghost,
[data-bs-theme="dark"] .upload-csv-page .uc-quick-link,
[data-bs-theme="dark"] .upload-csv-page .uc-pill-badge {
  background: #1A243A;
  border-color: #2C3A56;
  color: #CBD5E1;
}
[data-bs-theme="dark"] .upload-csv-page .uc-btn-ghost:hover,
[data-bs-theme="dark"] .upload-csv-page .uc-quick-link:hover,
[data-bs-theme="dark"] .upload-csv-page .uc-maintenance-toggle:hover {
  background: #212E48;
  color: #FFFFFF;
}
[data-bs-theme="dark"] .upload-csv-page .uc-options-bar,
[data-bs-theme="dark"] .upload-csv-page .uc-consent-box,
[data-bs-theme="dark"] .upload-csv-page .uc-ready-strip,
[data-bs-theme="dark"] .upload-csv-page .uc-live-progress-box {
  background: #0F172A;
  border-color: #243049;
}
[data-bs-theme="dark"] .upload-csv-page .uc-target-icon,
[data-bs-theme="dark"] .upload-csv-page .uc-step.step-upcoming .uc-step-circle {
  background: #1A243A;
  border-color: #2C3A56;
  color: #94A3B8;
}
[data-bs-theme="dark"] .upload-csv-page .uc-target-card:hover {
  background: #1A2540;
}
[data-bs-theme="dark"] .upload-csv-page .uc-target-card.selected {
  background: rgba(124, 92, 255, 0.16);
  border-color: #8B6BFF;
}
[data-bs-theme="dark"] .upload-csv-page .uc-step-connector,
[data-bs-theme="dark"] .upload-csv-page .uc-progress,
[data-bs-theme="dark"] .upload-csv-page .uc-dist-bar,
[data-bs-theme="dark"] .upload-csv-page .uc-mobile-stepper-track {
  background: #243049;
}
[data-bs-theme="dark"] .upload-csv-page .uc-dropzone {
  background: linear-gradient(180deg, #131C2E 0%, #19213B 100%);
  border-color: rgba(139, 107, 255, 0.45);
}
[data-bs-theme="dark"] .upload-csv-page .uc-dropzone:hover,
[data-bs-theme="dark"] .upload-csv-page .uc-dropzone.dragover {
  background: rgba(124, 92, 255, 0.15);
}
[data-bs-theme="dark"] .upload-csv-page .uc-file-icon {
  background: rgba(34, 197, 94, 0.2);
}
[data-bs-theme="dark"] .upload-csv-page .uc-context-banner {
  color: #DDD6FE;
}
[data-bs-theme="dark"] .upload-csv-page .uc-context-banner.is-main {
  color: #FDE68A;
}
[data-bs-theme="dark"] .upload-csv-page .uc-context-banner.is-both {
  color: #BFDBFE;
}
[data-bs-theme="dark"] .upload-csv-page .uc-metric-processed .uc-metric-value,
[data-bs-theme="dark"] .upload-csv-page .metric-processed .uc-metric-value { color: #BFDBFE; }
[data-bs-theme="dark"] .upload-csv-page .metric-inserted .uc-metric-value { color: #86EFAC; }
[data-bs-theme="dark"] .upload-csv-page .metric-duplicates .uc-metric-value { color: #FDE68A; }
[data-bs-theme="dark"] .upload-csv-page .metric-invalid .uc-metric-value { color: #FECDD3; }
[data-bs-theme="dark"] .upload-csv-page .uc-table thead th,
[data-bs-theme="dark"] .upload-csv-page .uc-table thead th.uc-sticky-col-1,
[data-bs-theme="dark"] .upload-csv-page .uc-table thead th.uc-sticky-col-2 {
  background: #0F172A;
  color: #94A3B8;
  border-bottom-color: #243049;
}
[data-bs-theme="dark"] .upload-csv-page .uc-table tbody td,
[data-bs-theme="dark"] .upload-csv-page .uc-table .uc-sticky-col-1,
[data-bs-theme="dark"] .upload-csv-page .uc-table .uc-sticky-col-2 {
  background: #131C2E;
  color: #E2E8F0;
  border-bottom-color: #1E2A42;
}
[data-bs-theme="dark"] .upload-csv-page .uc-table tbody tr:hover td {
  background: #1A2540;
}
[data-bs-theme="dark"] .upload-csv-page .uc-preview-row-invalid td,
[data-bs-theme="dark"] .upload-csv-page .uc-preview-row-invalid td.uc-sticky-col-1,
[data-bs-theme="dark"] .upload-csv-page .uc-preview-row-invalid td.uc-sticky-col-2 {
  background: rgba(225, 29, 72, 0.14);
}
[data-bs-theme="dark"] .upload-csv-page .uc-norm-changed {
  color: #86EFAC;
}
[data-bs-theme="dark"] .upload-csv-page .uc-col-map-pill.is-unmapped {
  background: #1E2A42;
  color: #94A3B8;
  border-color: #334155;
}
[data-bs-theme="dark"] .upload-csv-page .text-dark {
  color: #F1F5F9 !important;
}
[data-bs-theme="dark"] .upload-csv-page .bg-light {
  background-color: #0F172A !important;
  color: #CBD5E1 !important;
}
[data-bs-theme="dark"] .upload-csv-page .uc-log-item {
  border-bottom-color: #1E2A42;
}
[data-bs-theme="dark"] .upload-csv-page .uc-mobile-import-bar {
  background: rgba(19, 28, 46, 0.96);
  border-top-color: #243049;
}
[data-bs-theme="dark"] .upload-csv-modal .modal-content {
  background: #131C2E;
  border-color: #243049;
  color: #F1F5F9;
}
[data-bs-theme="dark"] .upload-csv-modal .modal-header {
  background: #0F172A;
  border-bottom-color: #243049;
}
[data-bs-theme="dark"] .upload-csv-modal .modal-title,
[data-bs-theme="dark"] .upload-csv-modal .text-dark {
  color: #F1F5F9 !important;
}
[data-bs-theme="dark"] .upload-csv-modal .modal-footer.bg-light {
  background: #0F172A !important;
  border-top-color: #243049;
}
[data-bs-theme="dark"] .upload-csv-modal .uc-review-table-wrap {
  background: #0F172A;
  border-color: #243049;
}
[data-bs-theme="dark"] .upload-csv-modal .uc-review-table thead th {
  background: #1A243A;
  color: #94A3B8;
  border-bottom-color: #243049;
}
[data-bs-theme="dark"] .upload-csv-modal .uc-review-table tbody td {
  border-bottom-color: #1E2A42;
  color: #E2E8F0;
}
[data-bs-theme="dark"] .upload-csv-modal .uc-complete-stat.stat-main { background: rgba(59, 130, 246, 0.14); border-color: rgba(96, 165, 250, 0.35); }
[data-bs-theme="dark"] .upload-csv-modal .uc-complete-stat.stat-main .uc-complete-stat-val { color: #93C5FD; }
[data-bs-theme="dark"] .upload-csv-modal .uc-complete-stat.stat-temp { background: rgba(34, 197, 94, 0.14); border-color: rgba(74, 222, 128, 0.35); }
[data-bs-theme="dark"] .upload-csv-modal .uc-complete-stat.stat-temp .uc-complete-stat-val { color: #86EFAC; }
[data-bs-theme="dark"] .upload-csv-modal .uc-complete-stat.stat-skip { background: rgba(245, 158, 11, 0.14); border-color: rgba(251, 191, 36, 0.35); }
[data-bs-theme="dark"] .upload-csv-modal .uc-complete-stat.stat-skip .uc-complete-stat-val { color: #FDE68A; }
[data-bs-theme="dark"] .upload-csv-modal .uc-complete-stat.stat-inv { background: rgba(225, 29, 72, 0.16); border-color: rgba(251, 113, 133, 0.35); }
[data-bs-theme="dark"] .upload-csv-modal .uc-complete-stat.stat-inv .uc-complete-stat-val { color: #FECDD3; }
[data-bs-theme="dark"] .uc-global-drop-box {
  background: #131C2E;
  color: #F1F5F9;
  border-color: #8B6BFF;
}
</style>

<div class="upload-csv-page container-fluid px-3 py-2">
    <!-- Module Header -->
    <div class="uc-page-header">
        <div class="d-flex align-items-center gap-3">
            <div class="uc-header-icon-box">
                <i class="bi bi-database-fill-gear"></i>
            </div>
            <div>
                <nav aria-label="breadcrumb">
                    <ol class="breadcrumb mb-1 fs-xs">
                        <li class="breadcrumb-item"><a href="<?= url('dashboard.php') ?>">Home</a></li>
                        <li class="breadcrumb-item"><a href="<?= url('modules/database/data_management_main.php') ?>">Data Management</a></li>
                        <li class="breadcrumb-item active" aria-current="page">Upload CSV</li>
                    </ol>
                </nav>
                <h1 class="uc-page-title">Upload Customer Database</h1>
                <div class="uc-page-subtitle">Batch import records into Temporary Staging, Main Database, or Parallel Repositories</div>
                <div class="uc-quick-links">
                    <a class="uc-quick-link" href="<?= url('modules/database/data_management_temporary.php') ?>"><i class="bi bi-shield-check"></i> Staging DB</a>
                    <a class="uc-quick-link" href="<?= url('modules/database/data_management_main.php') ?>"><i class="bi bi-database"></i> Main DB</a>
                    <a class="uc-quick-link" href="<?= url('modules/database/add_single_number.php') ?>"><i class="bi bi-telephone-plus"></i> Single number</a>
                </div>
            </div>
        </div>
        <div class="d-flex align-items-center gap-2 flex-wrap">
            <button type="button" class="uc-btn-ghost" id="resetUploadBtn" title="Reset upload form">
                <i class="bi bi-arrow-counterclockwise"></i> Reset
            </button>
            <a class="uc-btn-soft-primary" href="#" id="downloadExampleBtn" title="Download standard template">
                <i class="bi bi-download"></i> Example CSV
            </a>
            <button class="uc-btn-ghost" id="showHelpBtn" type="button" data-bs-toggle="collapse" data-bs-target="#helpCollapse" aria-expanded="false" aria-controls="helpCollapse">
                <i class="bi bi-question-circle"></i> Instructions
            </button>
        </div>
    </div>

    <!-- Instructions Collapse Panel -->
    <div class="collapse mb-3" id="helpCollapse">
        <div class="uc-card" style="border-left: 4px solid var(--uc-primary);">
            <div class="uc-card-body py-3">
                <div class="d-flex align-items-center gap-2 mb-2 text-primary fw-semibold fs-xs">
                    <i class="bi bi-info-circle-fill"></i> Data Format &amp; Ingestion Hygiene Tips
                </div>
                <div class="fs-xs text-secondary lh-base">
                    &bull; <strong>Header Detection:</strong> Supports column aliases: <code>Name</code>, <code>Mobile</code>, <code>Company</code>, <code>Package</code>, <code>Other Info</code>.<br>
                    &bull; <strong>Positional Fallback:</strong> If headerless, order follows: 1=Name, 2=Mobile, 3=Company, 4=Package, 5=Other Info.<br>
                    &bull; <strong>Indian Mobile Normalization:</strong> Numbers are scrubbed to 10 Indian digits (starting 6, 7, 8, or 9). Prefixes like +91 or 0 are auto-cleaned.<br>
                    &bull; <strong>Dry-Run Mode:</strong> Enable to simulate duplicates and invalid rows safely without inserting records.<br>
                    &bull; <strong>DND Registry:</strong> Numbers on the Do-Not-Call list are skipped automatically during import.
                </div>
                <div class="table-responsive mt-3 rounded-3 border">
                    <table class="table table-sm align-middle uc-table mb-0">
                        <thead>
                            <tr>
                                <th>Name</th>
                                <th>Mobile</th>
                                <th>Company</th>
                                <th>Package</th>
                                <th>Other Info</th>
                            </tr>
                        </thead>
                        <tbody class="fs-xs">
                            <tr><td>Rajesh Kumar</td><td>9876543210</td><td>Tech Corp Ltd</td><td>Personal Loan</td><td>Interested in 5 Lakhs</td></tr>
                            <tr><td><span class="text-muted">(Optional)</span></td><td>9123456789</td><td>Self Employed</td><td>Business Loan</td><td>Follow up Monday</td></tr>
                            <tr><td>Pooja Sharma</td><td>9811223344</td><td>Apex Logistics</td><td>Home Loan</td><td>Call after 5 PM</td></tr>
                        </tbody>
                    </table>
                </div>
            </div>
        </div>
    </div>

    <!-- 4-Step Workflow Stepper -->
    <div class="uc-stepper-card">
        <div class="uc-mobile-stepper" id="mobileStepper" aria-live="polite">
            <div class="d-flex justify-content-between align-items-center">
                <span class="fs-xs fw-bold" id="mobileStepLabel">Step 1 of 4: Upload File</span>
                <span class="fs-xs text-muted fw-semibold" id="mobileStepPct">25%</span>
            </div>
            <div class="uc-mobile-stepper-track">
                <div class="uc-mobile-stepper-fill" id="mobileStepFill" style="width: 25%;"></div>
            </div>
        </div>
        <div class="uc-stepper">
            <div class="uc-step step-active" id="step1">
                <div class="uc-step-circle">
                    <span class="uc-step-num">1</span>
                    <i class="bi bi-check-lg uc-step-check"></i>
                </div>
                <div class="uc-step-text">
                    <div class="uc-step-label">Step 1</div>
                    <div class="uc-step-title">Upload File</div>
                </div>
            </div>
            <div class="uc-step-connector" id="conn1"></div>
            <div class="uc-step step-upcoming" id="step2">
                <div class="uc-step-circle">
                    <span class="uc-step-num">2</span>
                    <i class="bi bi-check-lg uc-step-check"></i>
                </div>
                <div class="uc-step-text">
                    <div class="uc-step-label">Step 2</div>
                    <div class="uc-step-title">Configure &amp; Validate</div>
                </div>
            </div>
            <div class="uc-step-connector" id="conn2"></div>
            <div class="uc-step step-upcoming" id="step3">
                <div class="uc-step-circle">
                    <span class="uc-step-num">3</span>
                    <i class="bi bi-check-lg uc-step-check"></i>
                </div>
                <div class="uc-step-text">
                    <div class="uc-step-label">Step 3</div>
                    <div class="uc-step-title">Preview Data</div>
                </div>
            </div>
            <div class="uc-step-connector" id="conn3"></div>
            <div class="uc-step step-upcoming" id="step4">
                <div class="uc-step-circle">
                    <span class="uc-step-num">4</span>
                    <i class="bi bi-check-lg uc-step-check"></i>
                </div>
                <div class="uc-step-text">
                    <div class="uc-step-label">Step 4</div>
                    <div class="uc-step-title">Import &amp; Complete</div>
                </div>
            </div>
        </div>
    </div>

    <div class="row g-3">
        <!-- Left Column: Configuration, Upload & Preview (60-65%) -->
        <div class="col-lg-7">
            <form method="post" enctype="multipart/form-data" id="uploadForm" novalidate>
                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($_SESSION['csrf_token'] ?? '', ENT_QUOTES, 'UTF-8') ?>">
                <input type="hidden" name="import" id="importHidden" value="0">

                <!-- Import Configuration Card -->
                <div class="uc-card uc-config-card" id="configCard">
                    <div class="uc-card-header">
                        <div class="uc-card-title">
                            <span class="uc-header-badge-icon"><i class="bi bi-sliders"></i></span>
                            Import Configuration
                        </div>
                        <span class="uc-sim-badge d-none" id="dryRunConfigBadge"><i class="bi bi-magic"></i> Simulation Mode (Dry-Run)</span>
                    </div>
                    <div class="uc-card-body">
                        <!-- Target Database 3 Visual Cards -->
                        <label class="form-label fs-xs fw-semibold text-secondary mb-2">Select Target Database Destination:</label>
                        <div class="uc-target-grid mb-3">
                            <!-- Card 1: Temporary (Staging) -->
                            <?php if (isAdmin()): ?>
                            <div class="uc-target-card selected" id="card_t_temp" role="button" tabindex="0" aria-pressed="true" onclick="selectTargetDatabase('temporary')" onkeydown="if(event.key==='Enter'||event.key===' '){event.preventDefault();selectTargetDatabase('temporary');}">
                                <div class="d-flex justify-content-between align-items-start mb-1">
                                    <div class="uc-target-icon">
                                        <i class="bi bi-shield-check"></i>
                                    </div>
                                    <span class="uc-badge-recommended">Recommended</span>
                                </div>
                                <div class="uc-target-title">Temporary (Staging)</div>
                                <div class="uc-target-desc">Safe testing before transfer</div>
                                <input type="radio" class="btn-check" name="target_database" id="t_temp" value="temporary" checked>
                            </div>

                            <!-- Card 2: Main Database -->
                            <?php endif; ?>
                            <div class="uc-target-card <?= isAdmin() ? '' : 'selected' ?>" id="card_t_main" role="button" tabindex="0" aria-pressed="<?= isAdmin() ? 'false' : 'true' ?>" onclick="selectTargetDatabase('main')" onkeydown="if(event.key==='Enter'||event.key===' '){event.preventDefault();selectTargetDatabase('main');}">
                                <div class="d-flex justify-content-between align-items-start mb-1">
                                    <div class="uc-target-icon">
                                        <i class="bi bi-database"></i>
                                    </div>
                                </div>
                                <div class="uc-target-title">Main Database</div>
                                <div class="uc-target-desc">Direct production import</div>
                                <input type="radio" class="btn-check" name="target_database" id="t_main" value="main" <?= isAdmin() ? '' : 'checked' ?>>
                            </div>

                            <!-- Card 3: Both Databases -->
                            <?php if (isAdmin()): ?>
                            <div class="uc-target-card" id="card_t_both" role="button" tabindex="0" aria-pressed="false" onclick="selectTargetDatabase('both')" onkeydown="if(event.key==='Enter'||event.key===' '){event.preventDefault();selectTargetDatabase('both');}">
                                <div class="d-flex justify-content-between align-items-start mb-1">
                                    <div class="uc-target-icon">
                                        <i class="bi bi-layers"></i>
                                    </div>
                                </div>
                                <div class="uc-target-title">Both Databases</div>
                                <div class="uc-target-desc">Import into staging and main</div>
                                <input type="radio" class="btn-check" name="target_database" id="t_both" value="both">
                            </div>
                            <?php endif; ?>
                        </div>

                        <!-- Staging isolation reminder banner -->
                        <div id="tempIsolationBanner" class="uc-context-banner mb-3">
                            <i class="bi bi-shield-check fs-5 flex-shrink-0" id="contextBannerIcon"></i>
                            <div id="contextBannerText">
                                <strong>Staging Isolation:</strong> Uploading to Temporary DB keeps records completely isolated. No Main DB rows will be touched until you transfer.
                            </div>
                        </div>

                        <!-- CSV Options Toggles -->
                        <div class="uc-options-bar d-flex flex-wrap align-items-center justify-content-between gap-3 p-3 rounded-3">
                            <div class="d-flex align-items-center gap-2">
                                <div class="form-check form-switch mb-0">
                                    <input class="form-check-input" type="checkbox" id="hasHeader" name="has_header" value="1" checked>
                                    <label class="form-check-label fs-xs fw-semibold text-dark" for="hasHeader">CSV has header</label>
                                </div>
                                <i class="bi bi-info-circle text-muted fs-xs" data-bs-toggle="tooltip" title="First row contains column headers (Name, Mobile, Company, Package, Other Info)"></i>
                            </div>
                            <div class="d-flex align-items-center gap-2">
                                <div class="form-check form-switch mb-0">
                                    <input class="form-check-input" type="checkbox" id="dryRun" name="dryrun" value="1">
                                    <label class="form-check-label fs-xs fw-semibold text-dark" for="dryRun">Dry-run preview</label>
                                </div>
                                <i class="bi bi-info-circle text-muted fs-xs" data-bs-toggle="tooltip" title="Simulate duplicate detection and mobile normalization without writing rows to database"></i>
                            </div>
                        </div>
                    </div>
                </div>

                <!-- CSV Upload Card -->
                <div class="uc-card">
                    <div class="uc-card-header">
                        <div class="uc-card-title">
                            <span class="uc-header-badge-icon"><i class="bi bi-cloud-arrow-up"></i></span>
                            Upload CSV File
                        </div>
                    </div>
                    <div class="uc-card-body">
                        <!-- Drop Zone -->
                        <div id="dropZone" class="uc-dropzone mb-3" tabindex="0" role="button" aria-label="Upload CSV file. Drag and drop or press Enter to browse.">
                            <div id="dropInfoContent">
                                <div class="uc-dropzone-icon">
                                    <i class="bi bi-cloud-arrow-up"></i>
                                </div>
                                <div id="dzText" class="uc-dropzone-title">Drag &amp; drop your CSV file here</div>
                                <div class="uc-dropzone-sub">or click to browse from your computer</div>
                                <div class="d-flex justify-content-center align-items-center gap-2 mt-3">
                                    <span class="uc-pill-badge"><i class="bi bi-filetype-csv me-1 text-primary"></i>CSV only</span>
                                    <span class="uc-pill-badge"><i class="bi bi-hdd me-1 text-secondary"></i>Max size 10MB</span>
                                </div>
                            </div>
                            <input type="file" name="file" id="fileInput" accept=".csv" style="display:none;">
                        </div>

                        <!-- File Selected State Card -->
                        <div id="fileSelectedCard" class="uc-file-selected-card mb-3" style="display:none;">
                            <div class="d-flex align-items-center gap-3">
                                <div class="uc-file-icon">
                                    <i class="bi bi-file-earmark-spreadsheet-fill"></i>
                                </div>
                                <div class="flex-grow-1 overflow-hidden">
                                    <div class="d-flex align-items-center gap-2 mb-1">
                                        <span class="fw-semibold text-dark text-truncate" id="selectedFileName">filename.csv</span>
                                        <span class="badge bg-success-subtle text-success border border-success-subtle d-inline-flex align-items-center gap-1">
                                            <i class="bi bi-check-circle-fill"></i> Ready
                                        </span>
                                    </div>
                                    <div class="d-flex align-items-center gap-2 fs-xs text-muted">
                                        <span id="selectedFileSize">0 KB</span>
                                        <span>&bull;</span>
                                        <span id="selectedRowCount">0 records detected</span>
                                    </div>
                                </div>
                                <div class="d-flex align-items-center gap-2">
                                    <button type="button" class="btn btn-sm btn-outline-secondary" id="replaceFileBtn" title="Choose a different CSV file">
                                        <i class="bi bi-arrow-repeat me-1"></i> Replace
                                    </button>
                                    <button type="button" class="btn btn-sm btn-outline-danger" id="removeFileBtn" title="Remove selected file">
                                        <i class="bi bi-trash3"></i>
                                    </button>
                                </div>
                            </div>
                        </div>

                        <!-- Terms & Conditions / Consent Box -->
                        <div class="uc-consent-box p-3 rounded-3 mb-3">
                            <div class="form-check mb-0">
                                <input type="checkbox" name="terms_agreed" class="form-check-input" id="exampleCheck1" required>
                                <label class="form-check-label fs-xs text-dark" for="exampleCheck1">
                                    I confirm customer consent and agree to the <a href="#" data-bs-toggle="modal" data-bs-target="#termsModal" class="fw-semibold uc-link-primary">Terms &amp; Conditions</a> for uploading customer databases.
                                </label>
                            </div>
                        </div>

                        <div class="uc-ready-strip" id="uploadReadyStrip" aria-live="polite">
                            <button type="button" class="uc-ready-item" id="readyTarget" data-focus-target="card_t_temp"><span class="uc-ready-dot"><i class="bi bi-check-lg"></i></span> Destination selected</button>
                            <button type="button" class="uc-ready-item" id="readyFile" data-focus-target="dropZone"><span class="uc-ready-dot"></span> CSV file attached</button>
                            <button type="button" class="uc-ready-item" id="readyConsent" data-focus-target="exampleCheck1"><span class="uc-ready-dot"></span> Consent confirmed</button>
                        </div>

                        <!-- Action Row -->
                        <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 pt-2 border-top">
                            <div class="d-flex flex-column">
                                <span class="fs-xs text-muted d-flex align-items-center gap-1">
                                    <i class="bi bi-eye text-primary"></i> Previewing first 10 rows before final commit
                                </span>
                                <span class="uc-cta-hint" id="ctaHint">Attach a CSV file and confirm consent to continue</span>
                            </div>
                            <button type="submit" name="import" value="1" id="uploadBtn" class="uc-btn-import d-none d-lg-inline-flex" disabled>
                                <i class="bi bi-arrow-right-circle me-2" id="uploadBtnIcon"></i> <span class="uc-cta-label">Start Import</span>
                            </button>
                        </div>
                    </div>
                </div>
            </form>

            <!-- CSV Preview Card (shows when file is loaded) -->
            <div id="previewArea" class="uc-card" style="display:none;">
                <div class="uc-card-header flex-wrap gap-2">
                    <div class="uc-card-title">
                        <span class="uc-header-badge-icon"><i class="bi bi-table"></i></span>
                        CSV Data Preview (First 10 Rows)
                    </div>
                    <div class="uc-chip-group" id="previewFilterChips" role="group" aria-label="Filter preview rows">
                        <button type="button" class="uc-filter-chip active" data-preview-filter="all">All (<span id="pvCountAll">0</span>)</button>
                        <button type="button" class="uc-filter-chip chip-valid" data-preview-filter="valid">Valid (<span id="pvCountValid">0</span>)</button>
                        <button type="button" class="uc-filter-chip chip-invalid" data-preview-filter="invalid">Invalid (<span id="pvCountInvalid">0</span>)</button>
                    </div>
                </div>
                <div id="previewHeaderWarn" class="px-3 py-2 border-bottom fs-xs d-none" style="background: var(--uc-danger-light); color: var(--uc-danger);"></div>
                <div class="uc-card-body p-0">
                    <div class="uc-preview-table-wrapper">
                        <table class="table table-hover align-middle uc-table">
                            <thead id="previewHead">
                                <tr>
                                    <th class="uc-sticky-col-1" style="width:38px;">#</th>
                                    <th class="uc-sticky-col-2">Name</th>
                                    <th>Mobile (Raw)</th>
                                    <th>Normalized</th>
                                    <th>Status</th>
                                    <th>Company</th>
                                    <th>Package</th>
                                    <th>Other</th>
                                </tr>
                            </thead>
                            <tbody id="previewBody"></tbody>
                        </table>
                    </div>
                </div>
                <div class="fs-xs text-muted py-2 px-3 border-top bg-light" id="previewMeta"></div>
            </div>

        </div>

        <!-- Right Column: Summary, Metrics, Logs & Archival (35-40%) -->
        <div class="col-lg-5 uc-summary-column">
            <!-- Import Execution Summary Card -->
            <div class="uc-card">
                <div class="uc-card-header flex-wrap gap-2">
                    <div class="uc-card-title">
                        <span class="uc-header-badge-icon"><i class="bi bi-bar-chart-line"></i></span>
                        Import Execution Summary
                    </div>
                    <div class="d-flex align-items-center gap-2">
                        <span class="uc-sim-badge d-none" id="dryRunSummaryBadge"><i class="bi bi-magic"></i> Dry-Run</span>
                        <?php if ($summary): ?>
                            <span class="badge badge-<?= htmlspecialchars($summaryType ?: 'secondary') ?>"><?= strtoupper(htmlspecialchars($summaryType ?: 'INFO')) ?></span>
                        <?php endif; ?>
                    </div>
                </div>
                <div class="uc-card-body">
                    <?php if ($summary): ?>
                        <div class="alert alert-<?= htmlspecialchars($summaryType) ?> py-2 px-3 fs-xs mb-3 rounded-3"><?= $summary ?></div>
                    <?php endif; ?>

                    <!-- 2 x 2 Color Coded Metric Grid -->
                    <div class="row g-2 mb-3">
                        <!-- Processed -->
                        <div class="col-6">
                            <div class="uc-metric-card metric-processed">
                                <div class="d-flex justify-content-between align-items-start mb-2">
                                    <span class="uc-metric-label">PROCESSED</span>
                                    <div class="uc-metric-icon"><i class="bi bi-database"></i></div>
                                </div>
                                <div class="uc-metric-value" id="metricProcessed"><?= number_format($stats['rows_processed']) ?></div>
                                <div class="uc-metric-sub">Rows checked</div>
                            </div>
                        </div>
                        <!-- Inserted -->
                        <div class="col-6">
                            <div class="uc-metric-card metric-inserted">
                                <div class="d-flex justify-content-between align-items-start mb-2">
                                    <span class="uc-metric-label">INSERTED</span>
                                    <div class="uc-metric-icon"><i class="bi bi-check-circle-fill"></i></div>
                                </div>
                                <div class="uc-metric-value text-success" id="metricInserted"><?= number_format($stats['inserted']) ?></div>
                                <div class="uc-metric-sub">New records</div>
                            </div>
                        </div>
                        <!-- Duplicates -->
                        <div class="col-6">
                            <div class="uc-metric-card metric-duplicates">
                                <div class="d-flex justify-content-between align-items-start mb-2">
                                    <span class="uc-metric-label">DUPLICATES SKIPPED</span>
                                    <div class="uc-metric-icon"><i class="bi bi-copy"></i></div>
                                </div>
                                <div class="uc-metric-value text-warning" id="metricDuplicates"><?= number_format($stats['duplicates']) ?></div>
                                <div class="uc-metric-sub">Existing mobiles</div>
                            </div>
                        </div>
                        <!-- Invalid -->
                        <div class="col-6">
                            <div class="uc-metric-card metric-invalid">
                                <div class="d-flex justify-content-between align-items-start mb-2">
                                    <span class="uc-metric-label">INVALID NUMBERS</span>
                                    <div class="uc-metric-icon"><i class="bi bi-exclamation-triangle-fill"></i></div>
                                </div>
                                <div class="uc-metric-value text-danger" id="metricInvalid"><?= number_format($stats['invalid']) ?></div>
                                <div class="uc-metric-sub">Formatting error</div>
                            </div>
                        </div>
                    </div>

                    <div class="uc-live-progress-box p-3 rounded-3 mb-2">
                        <div class="d-flex justify-content-between align-items-center mb-1">
                            <span class="fs-xs fw-semibold text-secondary">Import Execution Progress</span>
                            <span class="fs-xs fw-bold text-dark" id="summaryPercentText">0%</span>
                        </div>
                        <div class="progress uc-progress" style="height: 8px;">
                            <div id="summaryProgressBar" class="progress-bar progress-bar-striped progress-bar-animated" role="progressbar" style="width: 0%"></div>
                        </div>
                        <div class="d-flex justify-content-between align-items-center gap-2 mt-2 flex-wrap">
                            <span class="fs-xs text-muted" id="summaryStatusMsg">Awaiting file upload...</span>
                            <span class="fs-xs fw-semibold text-primary" id="summaryEtaText"></span>
                        </div>
                        <div class="mt-2 pt-2 border-top">
                            <div class="uc-dist-bar" aria-label="Import outcome distribution">
                                <div class="uc-dist-seg uc-dist-seg-inserted" id="distBarInserted" style="width: 0%;"></div>
                                <div class="uc-dist-seg uc-dist-seg-dup" id="distBarDup" style="width: 0%;"></div>
                                <div class="uc-dist-seg uc-dist-seg-invalid" id="distBarInvalid" style="width: 0%;"></div>
                            </div>
                            <div class="uc-dist-legend">
                                <span><span class="uc-dist-dot" style="background:var(--uc-success);"></span>Inserted <strong id="distPctInserted">0%</strong></span>
                                <span><span class="uc-dist-dot" style="background:var(--uc-warning);"></span>Skipped <strong id="distPctDup">0%</strong></span>
                                <span><span class="uc-dist-dot" style="background:var(--uc-danger);"></span>Invalid <strong id="distPctInvalid">0%</strong></span>
                            </div>
                        </div>
                    </div>

                    <?php if (isset($stats['would_insert']) && $stats['would_insert'] > 0): ?>
                        <div class="p-3 mb-3 rounded-3 border bg-light fs-xs">
                            <div class="fw-semibold text-primary mb-1"><i class="bi bi-magic me-1"></i> Dry-Run Simulation Results:</div>
                            <div class="d-flex justify-content-between text-secondary">
                                <span>Simulated Inserts: <strong class="text-success"><?= number_format($stats['would_insert']) ?></strong></span>
                                <span>Simulated Skips: <strong class="text-warning"><?= number_format($stats['would_update']) ?></strong></span>
                            </div>
                        </div>
                    <?php endif; ?>
                </div>
            </div>

            <!-- Import Activity Logs Card -->
            <div class="uc-card">
                <div class="uc-card-header flex-wrap gap-2">
                    <div class="uc-card-title">
                        <span class="uc-header-badge-icon"><i class="bi bi-journal-text"></i></span>
                        Import Activity Logs
                    </div>
                    <div class="d-flex align-items-center gap-1">
                        <button type="button" class="btn btn-outline-secondary uc-log-action-btn" id="copyLogsBtn" title="Copy visible logs" disabled>
                            <i class="bi bi-clipboard"></i> Copy
                        </button>
                        <button type="button" class="btn btn-outline-secondary uc-log-action-btn" id="exportLogsBtn" title="Download visible logs as TXT" disabled>
                            <i class="bi bi-download"></i> Export
                        </button>
                        <span class="badge bg-secondary-subtle text-secondary border fs-xs" id="logCountBadge"><?= count($logs) ?> entries</span>
                    </div>
                </div>
                <div class="uc-card-body p-3">
                    <div class="uc-log-toolbar">
                        <div class="uc-chip-group" id="logFilterChips" role="group" aria-label="Filter logs by severity">
                            <button type="button" class="uc-log-chip active" data-log-filter="all">All (<span id="lcAll">0</span>)</button>
                            <button type="button" class="uc-log-chip chip-danger" data-log-filter="danger">Errors (<span id="lcDanger">0</span>)</button>
                            <button type="button" class="uc-log-chip chip-warning" data-log-filter="warning">Skipped/DND (<span id="lcWarning">0</span>)</button>
                            <button type="button" class="uc-log-chip chip-success" data-log-filter="success">Inserted (<span id="lcSuccess">0</span>)</button>
                        </div>
                        <input type="search" class="form-control form-control-sm uc-log-search" id="logSearchInput" placeholder="Search row or mobile..." aria-label="Search logs">
                    </div>
                    <?php if (empty($logs)): ?>
                        <div class="uc-empty-logs text-center py-4 text-muted" id="emptyLogsPlaceholder">
                            <i class="bi bi-journal-x" style="font-size:2.2rem; color:#CBD5E1;"></i>
                            <div class="fs-xs mt-2 text-secondary">No execution logs in current session.</div>
                        </div>
                        <div id="dynamicLogsContainer" style="display:none; max-height:350px; overflow-y:auto;"></div>
                    <?php else: ?>
                        <?php
                        $logPerPage = 20;
                        $logPage = max(1, (int)($_GET['log_page'] ?? 1));
                        $allLogs = array_reverse(array_slice($logs, -200));
                        $totalLogPages = max(1, (int)ceil(count($allLogs) / $logPerPage));
                        $pageLogs = array_slice($allLogs, ($logPage - 1) * $logPerPage, $logPerPage);
                        ?>
                        <div id="dynamicLogsContainer" style="max-height:350px; overflow-y:auto;">
                            <?php foreach ($pageLogs as $idx => $l): 
                                $lc = strtolower($l);
                                if (strpos($lc,'error')!==false || strpos($lc,'failed')!==false) { $sev='danger'; $badgeClass='badge-danger'; }
                                elseif (strpos($lc,'invalid')!==false || strpos($lc,'skip')!==false || strpos($lc,'dnd')!==false) { $sev='warning'; $badgeClass='badge-warning'; }
                                elseif (strpos($lc,'insert')!==false || strpos($lc,'success')!==false) { $sev='success'; $badgeClass='badge-success'; }
                                else { $sev='info'; $badgeClass='badge-info'; }
                            ?>
                                <div class="uc-log-item d-flex align-items-start gap-2 fs-xs py-2">
                                    <span class="badge <?= $badgeClass ?> flex-shrink-0" style="font-size:0.65rem;"><?= strtoupper($sev) ?></span>
                                    <span class="text-secondary lh-sm"><?= htmlspecialchars($l) ?></span>
                                </div>
                            <?php endforeach; ?>
                        </div>
                    <?php endif; ?>
                </div>
            </div>

        </div>
    </div>

    <div class="uc-maintenance-bar">
        <button type="button" class="uc-maintenance-toggle" data-bs-toggle="collapse" data-bs-target="#maintenanceCollapse" aria-expanded="false" aria-controls="maintenanceCollapse">
            <span class="d-inline-flex align-items-center gap-2">
                <i class="bi bi-archive text-primary"></i>
                <span>Database Maintenance — Cold Storage &amp; Archive</span>
                <span class="badge bg-secondary-subtle text-secondary border fs-xs fw-normal">Optional</span>
            </span>
            <i class="bi bi-chevron-down uc-maintenance-chevron"></i>
        </button>
        <div class="collapse" id="maintenanceCollapse">
            <div class="px-3 pb-3 pt-2 border-top">
                <div class="row align-items-center g-3">
                    <div class="col-md-7 fs-xs text-muted">
                        Move aged records from Main Database into historical archive (<code>TBL_MAIN_ARCHIVE</code>) to maintain high search performance. Auto-creates the archive table if not present.
                    </div>
                    <div class="col-md-5">
                        <form method="post" onsubmit="return confirm('Archive older rows? This will move historical data and purge from main database.');">
                            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($_SESSION['csrf_token'] ?? '', ENT_QUOTES, 'UTF-8') ?>">
                            <div class="input-group input-group-sm">
                                <span class="input-group-text bg-light border-end-0 fs-xs">Older than</span>
                                <input type="number" name="archive_months" class="form-control text-center fs-sm" min="1" value="12" aria-label="months">
                                <span class="input-group-text bg-light border-start-0 fs-xs">Months</span>
                                <button class="btn btn-outline-danger fs-xs fw-semibold" type="submit" name="archive_action" value="1">
                                    <i class="bi bi-box-arrow-right me-1"></i> Archive
                                </button>
                            </div>
                        </form>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <div class="uc-mobile-import-bar d-lg-none">
        <div class="fs-xs text-muted text-center mb-1" id="mobileCtaCaption">Attach a CSV file and confirm consent</div>
        <button type="button" class="uc-btn-import" id="uploadBtnMobile" disabled>
            <i class="bi bi-arrow-right-circle me-2" id="uploadBtnMobileIcon"></i> <span class="uc-cta-label">Start Import</span>
        </button>
    </div>
</div>

<div class="uc-global-drop-overlay" id="globalDropOverlay" aria-hidden="true">
    <div class="uc-global-drop-box">
        <div class="uc-dropzone-icon mb-3"><i class="bi bi-cloud-arrow-up"></i></div>
        <div class="fw-bold fs-5 mb-1">Drop CSV file anywhere</div>
        <div class="fs-xs text-muted">Release to load and preview your customer database file (max 10MB).</div>
    </div>
</div>

<!-- Terms and Conditions Modal -->
<div class="modal fade upload-csv-modal" id="termsModal" tabindex="-1" aria-labelledby="termsModalLabel" aria-hidden="true">
    <div class="modal-dialog modal-lg modal-dialog-centered">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title fw-bold" id="termsModalLabel"><i class="bi bi-shield-lock text-primary me-2"></i>Terms &amp; Conditions for Data Upload</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body fs-xs lh-base">
                <?php $dpdpContact = dpdpGrievance($link); ?>
                <p class="mb-3">By uploading customer contact records, you confirm that you have read this notice and that it applies to every row in the file.</p>
                <?php foreach (dpdpDetailedNoticeSections() as $section): ?>
                    <h6 class="fw-semibold mb-1"><?= htmlspecialchars($section['title'], ENT_QUOTES, 'UTF-8') ?></h6>
                    <?php foreach ($section['paragraphs'] as $paragraph): ?>
                        <p class="text-secondary mb-2"><?= htmlspecialchars($paragraph, ENT_QUOTES, 'UTF-8') ?></p>
                    <?php endforeach; ?>
                <?php endforeach; ?>
                <div class="border-top pt-2 mt-3">
                    <div class="fw-semibold">Grievance contact</div>
                    <div class="text-secondary">
                        <?= htmlspecialchars($dpdpContact['name'] !== '' ? $dpdpContact['name'] : 'Not set', ENT_QUOTES, 'UTF-8') ?>
                        <?php if ($dpdpContact['email'] !== ''): ?> · <?= htmlspecialchars($dpdpContact['email'], ENT_QUOTES, 'UTF-8') ?><?php endif; ?>
                        <?php if ($dpdpContact['phone'] !== ''): ?> · <?= htmlspecialchars($dpdpContact['phone'], ENT_QUOTES, 'UTF-8') ?><?php endif; ?>
                    </div>
                    <div class="text-muted mt-1">Notice version <?= htmlspecialchars(DPDP_NOTICE_VERSION, ENT_QUOTES, 'UTF-8') ?></div>
                </div>
            </div>
            <div class="modal-footer bg-light py-2">
                <button type="button" class="btn btn-primary btn-sm px-3" data-bs-dismiss="modal">I Understand &amp; Agree</button>
            </div>
        </div>
    </div>
</div>

<!-- Upload Progress Modal -->
<div class="modal fade upload-csv-modal" id="uploadProgressModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered" id="uploadModalDialog">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title fw-bold"><i class="bi bi-cloud-arrow-up text-primary me-2"></i>Uploading &amp; Importing Data</h5>
                <button type="button" class="btn-close" id="uploadModalCloseBtn" data-bs-dismiss="modal" aria-label="Close" disabled></button>
            </div>
            <div class="modal-body">
                <div class="d-flex justify-content-between mb-1">
                    <span class="fs-xs text-muted">Ingestion Progress</span>
                    <span id="uploadPercent" class="fs-xs fw-bold text-dark">0%</span>
                </div>
                <div class="progress mb-3" style="height: 14px; border-radius: 999px; background-color: #E2E8F0;">
                    <div id="uploadProgressBar" class="progress-bar progress-bar-striped progress-bar-animated" role="progressbar" style="width: 0%; background: linear-gradient(90deg, #6D42F5 0%, #8C72FF 100%);"></div>
                </div>
                <p class="mb-2 fs-xs text-secondary" id="uploadMessage">Uploading file...</p>
                <div id="uploadResult" class="mt-3 alert fs-xs rounded-3" style="display:none;"></div>
            </div>
        </div>
    </div>
</div>

<!-- Notification Modal -->
<div class="modal fade upload-csv-modal" id="notificationModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered modal-sm">
        <div class="modal-content">
            <div class="modal-body text-center py-4">
                <div id="notifIcon" class="mb-2" style="font-size:2.2rem;"></div>
                <h6 id="notifTitle" class="fw-bold mb-1 text-dark"></h6>
                <p id="notifMessage" class="text-secondary fs-xs mb-3"></p>
                <button type="button" class="btn btn-primary btn-sm px-4 rounded-3" data-bs-dismiss="modal">OK</button>
            </div>
        </div>
    </div>
</div>

<script>
/* Core elements */
const CSRF_TOKEN = <?= json_encode($_SESSION['csrf_token'] ?? '') ?>;
const dropZone = document.getElementById('dropZone');
const fileInput = document.getElementById('fileInput');
const uploadBtn = document.getElementById('uploadBtn');
const previewArea = document.getElementById('previewArea');
const previewBody = document.getElementById('previewBody');
const previewMeta = document.getElementById('previewMeta');
const importHidden = document.getElementById('importHidden');
const hasHeaderCheckbox = document.getElementById('hasHeader');
const dryRun = document.getElementById('dryRun');
const downloadExampleBtn = document.getElementById('downloadExampleBtn');
const terms = document.getElementById('exampleCheck1');
const fileSelectedCard = document.getElementById('fileSelectedCard');
const replaceFileBtn = document.getElementById('replaceFileBtn');
const removeFileBtn = document.getElementById('removeFileBtn');
const uploadBtnMobile = document.getElementById('uploadBtnMobile');

const STAGING_DB_URL = <?= json_encode(url('modules/database/data_management_temporary.php')) ?>;
const MAIN_DB_URL = <?= json_encode(url('modules/database/data_management_main.php')) ?>;
const STEP_TITLES = ['', 'Upload File', 'Configure & Validate', 'Preview Data', 'Import & Complete'];
let latestUploadLogs = [];
let activeLogFilter = 'all';
let activePreviewFilter = 'all';
let isUploadRunning = false;
let uploadStartTime = null;
let lastStatSnapshot = { rows_processed: 0, inserted: 0, duplicates: 0, invalid: 0 };

function setStep(stepNum) {
    const allComplete = stepNum > 4;
    const current = allComplete ? 5 : Math.max(1, Math.min(4, stepNum));
    for (let i = 1; i <= 4; i++) {
        const step = document.getElementById('step' + i);
        const conn = document.getElementById('conn' + (i - 1));
        if (!step) continue;
        step.classList.remove('step-active', 'step-completed', 'step-upcoming');
        if (conn) conn.classList.remove('conn-active', 'conn-completed');

        if (allComplete || i < current) {
            step.classList.add('step-completed');
            if (conn) conn.classList.add('conn-completed');
        } else if (i === current) {
            step.classList.add('step-active');
            if (conn) conn.classList.add('conn-active');
        } else {
            step.classList.add('step-upcoming');
        }
    }
    const mobileLabel = document.getElementById('mobileStepLabel');
    const mobilePct = document.getElementById('mobileStepPct');
    const mobileFill = document.getElementById('mobileStepFill');
    if (mobileLabel && mobilePct && mobileFill) {
        if (allComplete) {
            mobileLabel.textContent = 'All 4 steps complete';
            mobilePct.textContent = '100%';
            mobileFill.style.width = '100%';
            mobileFill.classList.add('is-complete');
        } else {
            const pct = current * 25;
            mobileLabel.textContent = 'Step ' + current + ' of 4: ' + (STEP_TITLES[current] || '');
            mobilePct.textContent = pct + '%';
            mobileFill.style.width = pct + '%';
            mobileFill.classList.remove('is-complete');
        }
    }
}

function updateTempIsolationBanner() {
    const banner = document.getElementById('tempIsolationBanner');
    const icon = document.getElementById('contextBannerIcon');
    const text = document.getElementById('contextBannerText');
    const target = document.querySelector('input[name="target_database"]:checked');
    if (!banner || !target) return;
    banner.classList.remove('d-none', 'is-main', 'is-both');
    if (target.value === 'temporary') {
        if (icon) icon.className = 'bi bi-shield-check fs-5 flex-shrink-0';
        if (text) text.innerHTML = '<strong>Staging Isolation:</strong> Uploading to Temporary DB keeps records completely isolated. No Main DB rows will be touched until you transfer.';
    } else if (target.value === 'main') {
        banner.classList.add('is-main');
        if (icon) icon.className = 'bi bi-exclamation-triangle fs-5 flex-shrink-0';
        if (text) text.innerHTML = '<strong>Live Production Database:</strong> Valid unique numbers will be inserted directly into Main DB. Consider Dry-Run or Temporary Staging first.';
    } else {
        banner.classList.add('is-both');
        if (icon) icon.className = 'bi bi-layers fs-5 flex-shrink-0';
        if (text) text.innerHTML = '<strong>Dual Write Mode:</strong> Records are checked against both tables. Overlapping numbers will prompt for confirmation before saving to Temporary.';
    }
}

function updateDryRunModeUI() {
    const isDry = dryRun.checked;
    const cfgCard = document.getElementById('configCard');
    const cfgBadge = document.getElementById('dryRunConfigBadge');
    const sumBadge = document.getElementById('dryRunSummaryBadge');
    if (cfgCard) cfgCard.classList.toggle('is-dryrun', isDry);
    if (cfgBadge) cfgBadge.classList.toggle('d-none', !isDry);
    if (sumBadge) sumBadge.classList.toggle('d-none', !isDry);
    document.querySelectorAll('.uc-cta-label').forEach(function (el) {
        el.textContent = isDry ? 'Run Dry-Run Simulation' : 'Start Import';
    });
    const dIcon = document.getElementById('uploadBtnIcon');
    const mIcon = document.getElementById('uploadBtnMobileIcon');
    if (dIcon) dIcon.className = isDry ? 'bi bi-magic me-2' : 'bi bi-arrow-right-circle me-2';
    if (mIcon) mIcon.className = isDry ? 'bi bi-magic me-2' : 'bi bi-arrow-right-circle me-2';
}
dryRun.addEventListener('change', updateDryRunModeUI);
updateDryRunModeUI();
document.querySelectorAll('input[name="target_database"]').forEach(function(r) {
    r.addEventListener('change', function() {
        const key = (this.value === 'temporary') ? 'temp' : this.value;
        document.querySelectorAll('.uc-target-card').forEach(function (c) {
            c.classList.remove('selected');
            c.setAttribute('aria-pressed', 'false');
        });
        const card = document.getElementById('card_t_' + key);
        if (card) {
            card.classList.add('selected');
            card.setAttribute('aria-pressed', 'true');
        }
        updateTempIsolationBanner();
    });
});
updateTempIsolationBanner();
setStep(1);
document.querySelectorAll('[data-bs-toggle="tooltip"]').forEach(function (el) {
    if (window.bootstrap && bootstrap.Tooltip) {
        bootstrap.Tooltip.getOrCreateInstance(el);
    }
});

/* Summary progress & live stats */
function updateSummaryProgress(percent, msg) {
    if (document.getElementById('summaryPercentText')) document.getElementById('summaryPercentText').textContent = percent + '%';
    if (document.getElementById('summaryProgressBar')) document.getElementById('summaryProgressBar').style.width = percent + '%';
    if (document.getElementById('summaryStatusMsg') && msg) document.getElementById('summaryStatusMsg').textContent = msg;
}

function selectTargetDatabase(target) {
    const key = (target === 'temporary') ? 'temp' : target;
    document.querySelectorAll('.uc-target-card').forEach(function (c) {
        c.classList.remove('selected');
        c.setAttribute('aria-pressed', 'false');
    });
    const card = document.getElementById('card_t_' + key);
    if (card) {
        card.classList.add('selected');
        card.setAttribute('aria-pressed', 'true');
    }
    const radio = document.getElementById('t_' + key);
    if (radio) {
        radio.checked = true;
    }
    updateTempIsolationBanner();
}

function pulseMetric(elId, changed) {
    if (!changed) return;
    const el = document.getElementById(elId);
    const card = el ? el.closest('.uc-metric-card') : null;
    if (!card) return;
    card.classList.remove('uc-metric-pulse');
    void card.offsetWidth;
    card.classList.add('uc-metric-pulse');
}

function updateLiveStats(stats) {
    if (!stats) return;
    const proc = Number(stats.rows_processed || 0);
    const ins = Number(stats.inserted || 0);
    const dup = Number(stats.duplicates || 0) + Number(stats.dnd_skipped || 0);
    const inv = Number(stats.invalid || 0);
    const elProc = document.getElementById('metricProcessed');
    const elIns = document.getElementById('metricInserted');
    const elDup = document.getElementById('metricDuplicates');
    const elInv = document.getElementById('metricInvalid');
    if (elProc) elProc.textContent = proc.toLocaleString();
    if (elIns) elIns.textContent = ins.toLocaleString();
    if (elDup) elDup.textContent = dup.toLocaleString();
    if (elInv) elInv.textContent = inv.toLocaleString();
    pulseMetric('metricProcessed', proc !== lastStatSnapshot.rows_processed);
    pulseMetric('metricInserted', ins !== lastStatSnapshot.inserted);
    pulseMetric('metricDuplicates', dup !== lastStatSnapshot.duplicates);
    pulseMetric('metricInvalid', inv !== lastStatSnapshot.invalid);
    lastStatSnapshot = { rows_processed: proc, inserted: ins, duplicates: dup, invalid: inv };
    const total = Math.max(1, ins + dup + inv);
    const pIns = (ins + dup + inv) ? Math.round((ins / total) * 100) : 0;
    const pDup = (ins + dup + inv) ? Math.round((dup / total) * 100) : 0;
    const pInv = (ins + dup + inv) ? Math.max(0, 100 - pIns - pDup) : 0;
    if (document.getElementById('distBarInserted')) document.getElementById('distBarInserted').style.width = pIns + '%';
    if (document.getElementById('distBarDup')) document.getElementById('distBarDup').style.width = pDup + '%';
    if (document.getElementById('distBarInvalid')) document.getElementById('distBarInvalid').style.width = pInv + '%';
    if (document.getElementById('distPctInserted')) document.getElementById('distPctInserted').textContent = pIns + '%';
    if (document.getElementById('distPctDup')) document.getElementById('distPctDup').textContent = pDup + '%';
    if (document.getElementById('distPctInvalid')) document.getElementById('distPctInvalid').textContent = pInv + '%';
}

function classifyLogSeverity(line) {
    const lc = String(line || '').toLowerCase();
    if (lc.includes('error') || lc.includes('failed')) return 'danger';
    if (lc.includes('invalid') || lc.includes('skip') || lc.includes('dnd') || lc.includes('already exists')) return 'warning';
    if (lc.includes('insert') || lc.includes('success') || lc.includes('temporary') || lc.includes('main') || lc.includes('both') || lc.includes('approved')) return 'success';
    return 'info';
}

function getFilteredLogs() {
    const query = (document.getElementById('logSearchInput')?.value || '').trim().toLowerCase();
    return [...latestUploadLogs].reverse().filter(function (line) {
        const sev = classifyLogSeverity(line);
        if (activeLogFilter !== 'all' && sev !== activeLogFilter) return false;
        if (query && !String(line).toLowerCase().includes(query)) return false;
        return true;
    });
}

function applyLogFilters() {
    const container = document.getElementById('dynamicLogsContainer');
    const placeholder = document.getElementById('emptyLogsPlaceholder');
    const copyBtn = document.getElementById('copyLogsBtn');
    const exportBtn = document.getElementById('exportLogsBtn');
    if (!container) return;

    const counts = { all: latestUploadLogs.length, danger: 0, warning: 0, success: 0 };
    latestUploadLogs.forEach(function (line) {
        const sev = classifyLogSeverity(line);
        if (counts[sev] !== undefined) counts[sev]++;
    });
    if (document.getElementById('lcAll')) document.getElementById('lcAll').textContent = counts.all;
    if (document.getElementById('lcDanger')) document.getElementById('lcDanger').textContent = counts.danger;
    if (document.getElementById('lcWarning')) document.getElementById('lcWarning').textContent = counts.warning;
    if (document.getElementById('lcSuccess')) document.getElementById('lcSuccess').textContent = counts.success;

    const filtered = getFilteredLogs();
    if (copyBtn) copyBtn.disabled = filtered.length === 0;
    if (exportBtn) exportBtn.disabled = filtered.length === 0;
    const badge = document.getElementById('logCountBadge');
    if (badge) badge.textContent = filtered.length + ' entries';

    if (!latestUploadLogs.length) {
        if (placeholder) placeholder.style.display = '';
        container.style.display = 'none';
        return;
    }
    if (placeholder) placeholder.style.display = 'none';
    container.style.display = 'block';

    if (!filtered.length) {
        container.innerHTML = '<div class="text-center py-3 fs-xs text-muted">No logs match current filter.</div>';
        return;
    }
    let html = '';
    filtered.slice(0, 100).forEach(function (l) {
        const sev = classifyLogSeverity(l);
        const badgeClass = 'badge-' + (sev === 'danger' ? 'danger' : (sev === 'warning' ? 'warning' : (sev === 'success' ? 'success' : 'info')));
        html += `<div class="uc-log-item d-flex align-items-start gap-2 fs-xs py-2">
            <span class="badge ${badgeClass} flex-shrink-0" style="font-size:0.65rem;">${sev.toUpperCase()}</span>
            <span class="text-secondary lh-sm">${escapeHtml(l)}</span>
        </div>`;
    });
    container.innerHTML = html;
}

function renderLiveLogs(logs) {
    if (!logs || !logs.length) return;
    latestUploadLogs = logs.slice();
    applyLogFilters();
}

document.querySelectorAll('[data-log-filter]').forEach(function (btn) {
    btn.addEventListener('click', function () {
        activeLogFilter = this.getAttribute('data-log-filter') || 'all';
        document.querySelectorAll('[data-log-filter]').forEach(function (b) { b.classList.remove('active'); });
        this.classList.add('active');
        applyLogFilters();
    });
});
document.getElementById('logSearchInput')?.addEventListener('input', applyLogFilters);
document.getElementById('copyLogsBtn')?.addEventListener('click', function () {
    const lines = getFilteredLogs().join('\n');
    if (!lines) return;
    if (navigator.clipboard && navigator.clipboard.writeText) {
        navigator.clipboard.writeText(lines).then(function () {
            showNotification('Copied', 'Visible logs copied to clipboard.', 'success');
        }).catch(function () {
            showNotification('Copy failed', 'Please use Export to download logs.', 'warning');
        });
    }
});
document.getElementById('exportLogsBtn')?.addEventListener('click', function () {
    const lines = getFilteredLogs().join('\r\n');
    if (!lines) return;
    const blob = new Blob([lines], { type: 'text/plain;charset=utf-8;' });
    const a = document.createElement('a');
    a.href = URL.createObjectURL(blob);
    a.download = 'upload_logs.txt';
    document.body.appendChild(a);
    a.click();
    a.remove();
    URL.revokeObjectURL(a.href);
});

function updateReadyStrip() {
    const hasFile = fileInput.files && fileInput.files.length > 0;
    const consentAgreed = terms.checked;
    const readyTarget = document.getElementById('readyTarget');
    const readyFile = document.getElementById('readyFile');
    const readyConsent = document.getElementById('readyConsent');
    if (readyTarget) {
        readyTarget.classList.add('is-ok');
        const dot = readyTarget.querySelector('.uc-ready-dot');
        if (dot && !dot.querySelector('.bi-check-lg')) dot.innerHTML = '<i class="bi bi-check-lg"></i>';
    }
    if (readyFile) {
        readyFile.classList.toggle('is-ok', hasFile);
        const dot = readyFile.querySelector('.uc-ready-dot');
        if (dot) dot.innerHTML = hasFile ? '<i class="bi bi-check-lg"></i>' : '';
    }
    if (readyConsent) {
        readyConsent.classList.toggle('is-ok', consentAgreed);
        const dot = readyConsent.querySelector('.uc-ready-dot');
        if (dot) dot.innerHTML = consentAgreed ? '<i class="bi bi-check-lg"></i>' : '';
    }
}

/* File selection & ready state checks */
function checkReadyState() {
    const hasFile = fileInput.files && fileInput.files.length > 0;
    const consentAgreed = terms.checked;
    const ready = hasFile && consentAgreed;
    uploadBtn.disabled = !ready;
    if (uploadBtnMobile) uploadBtnMobile.disabled = !ready;
    const hint = document.getElementById('ctaHint');
    const mobileCap = document.getElementById('mobileCtaCaption');
    let hintText = '';
    if (!hasFile && !consentAgreed) hintText = 'Attach a CSV file and confirm consent to continue';
    else if (!hasFile) hintText = 'Attach a CSV file to continue';
    else if (!consentAgreed) hintText = 'Confirm consent checkbox above to continue';
    if (hint) {
        hint.textContent = hintText;
        hint.style.display = hintText ? 'inline' : 'none';
    }
    if (mobileCap) {
        mobileCap.textContent = hintText || (dryRun.checked ? 'Ready to run dry-run simulation' : 'Ready to start import');
    }
    updateReadyStrip();
}
document.querySelectorAll('#uploadReadyStrip [data-focus-target]').forEach(function (btn) {
    btn.addEventListener('click', function () {
        if (this.classList.contains('is-ok')) return;
        const targetId = this.getAttribute('data-focus-target');
        const el = document.getElementById(targetId);
        if (!el) return;
        el.scrollIntoView({ behavior: 'smooth', block: 'center' });
        setTimeout(function () { el.focus(); }, 250);
    });
});
window.addEventListener('beforeunload', function (e) {
    if (isUploadRunning) {
        e.preventDefault();
        e.returnValue = '';
    }
});

let globalDragDepth = 0;
const globalOverlay = document.getElementById('globalDropOverlay');
window.addEventListener('dragenter', function (e) {
    if (e.dataTransfer && Array.from(e.dataTransfer.types || []).includes('Files')) {
        globalDragDepth++;
        if (globalOverlay) globalOverlay.classList.add('is-active');
    }
});
window.addEventListener('dragleave', function () {
    globalDragDepth = Math.max(0, globalDragDepth - 1);
    if (globalDragDepth === 0 && globalOverlay) globalOverlay.classList.remove('is-active');
});
window.addEventListener('dragover', function (e) {
    if (e.dataTransfer && Array.from(e.dataTransfer.types || []).includes('Files')) {
        e.preventDefault();
    }
});
window.addEventListener('drop', function (e) {
    globalDragDepth = 0;
    if (globalOverlay) globalOverlay.classList.remove('is-active');
    if (e.dataTransfer && e.dataTransfer.files && e.dataTransfer.files.length) {
        e.preventDefault();
        if (!dropZone.contains(e.target)) {
            fileInput.files = e.dataTransfer.files;
            onFileSelected(fileInput.files[0]);
        }
    }
});
terms.addEventListener('change', checkReadyState);
if (uploadBtnMobile) {
    uploadBtnMobile.addEventListener('click', function () {
        if (!uploadBtn.disabled) {
            document.getElementById('uploadForm').requestSubmit();
        }
    });
}
checkReadyState();

function onFileSelected(file) {
    if (!file) return;
    if (file.size > 10 * 1024 * 1024) {
        showNotification('File Too Large', 'File exceeds the 10MB limit. Please choose a smaller CSV.', 'danger');
        fileInput.value = '';
        return;
    }
    if (!file.name.toLowerCase().endsWith('.csv')) {
        showNotification('Invalid File Type', 'Only comma-separated (.csv) files are allowed.', 'danger');
        fileInput.value = '';
        return;
    }

    const sizeStr = (file.size < 1024 * 1024)
        ? (file.size / 1024).toFixed(1) + ' KB'
        : (file.size / (1024 * 1024)).toFixed(2) + ' MB';

    document.getElementById('selectedFileName').textContent = file.name;
    document.getElementById('selectedFileSize').textContent = sizeStr;
    dropZone.style.display = 'none';
    fileSelectedCard.style.display = 'block';

    setStep(2);
    handlePreview(file);
    checkReadyState();
    updateSummaryProgress(0, 'File loaded. Review preview and click Start Import.');
}

dropZone.addEventListener('click', function () { fileInput.click(); });
dropZone.addEventListener('keydown', function (e) {
    if (e.key === 'Enter' || e.key === ' ') {
        e.preventDefault();
        fileInput.click();
    }
});

fileInput.addEventListener('change', () => {
    if (fileInput.files.length) {
        onFileSelected(fileInput.files[0]);
    }
});

replaceFileBtn.addEventListener('click', () => fileInput.click());

removeFileBtn.addEventListener('click', () => {
    fileInput.value = '';
    fileSelectedCard.style.display = 'none';
    dropZone.style.display = 'block';
    previewArea.style.display = 'none';
    previewBody.innerHTML = '';
    previewMeta.textContent = '';
    checkReadyState();
    setStep(1);
    updateSummaryProgress(0, 'Awaiting file upload...');
});

['dragenter','dragover'].forEach(ev => dropZone.addEventListener(ev, e => { e.preventDefault(); dropZone.classList.add('dragover'); }));
['dragleave','drop'].forEach(ev => dropZone.addEventListener(ev, e => { e.preventDefault(); dropZone.classList.remove('dragover'); }));
dropZone.addEventListener('drop', ev => {
    if (ev.dataTransfer.files.length) {
        fileInput.files = ev.dataTransfer.files;
        onFileSelected(fileInput.files[0]);
    }
});

/* Reset button */
document.getElementById('resetUploadBtn').addEventListener('click', function(){
    fileInput.value = '';
    fileSelectedCard.style.display = 'none';
    dropZone.style.display = 'block';
    uploadBtn.disabled = true;
    previewArea.style.display = 'none';
    previewBody.innerHTML = '';
    previewMeta.textContent = '';
    hasHeaderCheckbox.checked = true;
    dryRun.checked = false;
    updateDryRunModeUI();
    selectTargetDatabase('temporary');
    terms.checked = false;
    latestUploadLogs = [];
    lastStatSnapshot = { rows_processed: 0, inserted: 0, duplicates: 0, invalid: 0 };
    if (document.getElementById('summaryEtaText')) document.getElementById('summaryEtaText').textContent = '';
    applyLogFilters();
    setStep(1);
    updateSummaryProgress(0, 'Awaiting file upload...');
    showNotification('Reset Completed', 'Upload form cleared and reset to initial state.', 'info');
});

/* CSV header toggle re-triggers preview */
hasHeaderCheckbox.addEventListener('change', function() {
    if (fileInput.files && fileInput.files.length > 0) {
        handlePreview(fileInput.files[0]);
    }
});

/* CSV Preview parser */
const CLIENT_HEADER_ALIASES = {
    'Name': ['name', 'customer name', 'full name', 'cust name'],
    'Mobile': ['mobile', 'phone', 'mobile number', 'phone number', 'contact'],
    'Company': ['company', 'organisation', 'organization', 'company name'],
    'Package': ['package', 'plan'],
    'Other Info': ['other info', 'other', 'notes', 'remarks']
};
function canonClientHeader(h) {
    return String(h || '').toLowerCase().replace(/[^a-z0-9 ]+/g, '').trim();
}
function mapClientHeader(h) {
    const c = canonClientHeader(h);
    for (const [label, alts] of Object.entries(CLIENT_HEADER_ALIASES)) {
        if (alts.includes(c)) return label;
    }
    return null;
}
function applyPreviewRowFilter() {
    document.querySelectorAll('#previewBody tr[data-pv-status]').forEach(function (tr) {
        const st = tr.getAttribute('data-pv-status');
        tr.style.display = (activePreviewFilter === 'all' || st === activePreviewFilter) ? '' : 'none';
    });
}
document.querySelectorAll('[data-preview-filter]').forEach(function (btn) {
    btn.addEventListener('click', function () {
        activePreviewFilter = this.getAttribute('data-preview-filter') || 'all';
        document.querySelectorAll('[data-preview-filter]').forEach(function (b) { b.classList.remove('active'); });
        this.classList.add('active');
        applyPreviewRowFilter();
    });
});

function handlePreview(file) {
    const reader = new FileReader();
    reader.onload = function(e) {
        const text = e.target.result;
        const rows = parseCSV(text);
        const headerWarn = document.getElementById('previewHeaderWarn');
        const previewHead = document.getElementById('previewHead');
        if (rows.length === 0) {
            previewBody.innerHTML = '<tr><td colspan="8" class="text-center fs-xs text-muted py-3">No data rows found</td></tr>';
            previewArea.style.display = 'block';
            previewMeta.textContent = '';
            document.getElementById('selectedRowCount').textContent = '0 records detected';
            return;
        }

        let headerRow = [];
        let dataRows = [];
        let colMap = { name: 0, mobile: 1, company: 2, package: 3, other: 4 };

        if (hasHeaderCheckbox.checked) {
            headerRow = rows[0];
            dataRows = rows.slice(1, Math.min(rows.length, 11));
            const mappedLabels = headerRow.map(mapClientHeader);
            colMap = {
                name: mappedLabels.indexOf('Name'),
                mobile: mappedLabels.indexOf('Mobile'),
                company: mappedLabels.indexOf('Company'),
                package: mappedLabels.indexOf('Package'),
                other: mappedLabels.indexOf('Other Info')
            };
            if (headerWarn) {
                if (colMap.mobile === -1) {
                    headerWarn.classList.remove('d-none');
                    headerWarn.innerHTML = '<i class="bi bi-exclamation-octagon-fill me-1"></i> <strong>Missing Mobile Column:</strong> Could not detect a Mobile/Phone header. Please check your CSV header or toggle off "CSV has header" for positional order.';
                } else {
                    headerWarn.classList.add('d-none');
                    headerWarn.innerHTML = '';
                }
            }
            if (previewHead) {
                const mkPill = (label, idx) => idx >= 0
                    ? '<div class="uc-col-map-pill is-mapped">Mapped: ' + escapeHtml(headerRow[idx]) + '</div>'
                    : (label === 'Mobile'
                        ? '<div class="uc-col-map-pill is-missing">Missing!</div>'
                        : '<div class="uc-col-map-pill is-unmapped">Unmapped</div>');
                previewHead.innerHTML = `<tr>
                    <th class="uc-sticky-col-1" style="width:38px;">#</th>
                    <th class="uc-sticky-col-2">Name ${mkPill('Name', colMap.name)}</th>
                    <th>Mobile (Raw) ${mkPill('Mobile', colMap.mobile)}</th>
                    <th>Normalized</th>
                    <th>Status</th>
                    <th>Company ${mkPill('Company', colMap.company)}</th>
                    <th>Package ${mkPill('Package', colMap.package)}</th>
                    <th>Other ${mkPill('Other Info', colMap.other)}</th>
                </tr>`;
            }
        } else {
            headerRow = ['Name','Mobile','Company','Package','Other Info'];
            dataRows = rows.slice(0, Math.min(rows.length, 10));
            if (headerWarn) {
                headerWarn.classList.remove('d-none');
                headerWarn.style.background = 'var(--uc-blue-light)';
                headerWarn.style.color = '#1E40AF';
                headerWarn.innerHTML = '<i class="bi bi-info-circle-fill me-1"></i> Positional mode: Col 1=Name, 2=Mobile, 3=Company, 4=Package, 5=Other Info.';
            }
        }

        const totalDataRows = hasHeaderCheckbox.checked ? Math.max(0, rows.length - 1) : rows.length;
        document.getElementById('selectedRowCount').textContent = Number(totalDataRows).toLocaleString() + ' records detected';

        previewBody.innerHTML = '';
        let invalidCount = 0;
        let validCount = 0;
        for (let i = 0; i < dataRows.length; i++) {
            const r = dataRows[i];
            const name = colMap.name >= 0 ? (r[colMap.name] || '') : '';
            const raw = colMap.mobile >= 0 ? (r[colMap.mobile] || '') : '';
            const company = colMap.company >= 0 ? (r[colMap.company] || '') : '';
            const pkg = colMap.package >= 0 ? (r[colMap.package] || '') : '';
            const other = colMap.other >= 0 ? (r[colMap.other] || '') : '';
            let digits = (raw.match(/\d/g) || []).join('');
            if (digits.length === 12 && digits.startsWith('91')) {
                digits = digits.slice(2);
            } else if (digits.length === 11 && digits.startsWith('0')) {
                digits = digits.slice(1);
            } else if (digits.length > 10) {
                digits = digits.slice(-10);
            }
            const norm = digits;
            const valid = /^[6-9]\d{9}$/.test(norm);
            const wasChanged = valid && norm !== raw.trim();
            if (!valid) invalidCount++;
            else validCount++;
            const tr = document.createElement('tr');
            tr.setAttribute('data-pv-status', valid ? 'valid' : 'invalid');
            if (!valid) tr.className = 'uc-preview-row-invalid';
            const normHtml = norm
                ? (wasChanged ? `<span class="uc-norm-changed">${escapeHtml(norm)}</span>` : `<code>${escapeHtml(norm)}</code>`)
                : '<span class="text-muted">--</span>';
            tr.innerHTML = `<td class="uc-sticky-col-1 text-muted fw-semibold">${i + 1}</td>
                            <td class="uc-sticky-col-2 fw-medium">${escapeHtml(name) || '<span class="text-muted">--</span>'}</td>
                            <td><code>${escapeHtml(raw)}</code></td>
                            <td>${normHtml}</td>
                            <td>${valid ? '<span class="badge bg-success-subtle text-success border border-success-subtle"><i class="bi bi-check-lg me-1"></i>Valid</span>' : '<span class="badge bg-danger-subtle text-danger border border-danger-subtle"><i class="bi bi-x-lg me-1"></i>Invalid</span>'}</td>
                            <td>${escapeHtml(company) || '<span class="text-muted">--</span>'}</td>
                            <td>${escapeHtml(pkg) || '<span class="text-muted">--</span>'}</td>
                            <td>${escapeHtml(other) || '<span class="text-muted">--</span>'}</td>`;
            previewBody.appendChild(tr);
        }
        if (document.getElementById('pvCountAll')) document.getElementById('pvCountAll').textContent = dataRows.length;
        if (document.getElementById('pvCountValid')) document.getElementById('pvCountValid').textContent = validCount;
        if (document.getElementById('pvCountInvalid')) document.getElementById('pvCountInvalid').textContent = invalidCount;
        activePreviewFilter = 'all';
        document.querySelectorAll('[data-preview-filter]').forEach(function (b) {
            b.classList.toggle('active', b.getAttribute('data-preview-filter') === 'all');
        });
        applyPreviewRowFilter();
        previewArea.style.display = 'block';
        previewMeta.innerHTML = `<i class="bi bi-check-circle text-success me-1"></i> Showing first <strong>${dataRows.length}</strong> of <strong>${totalDataRows.toLocaleString()}</strong> rows &bull; Invalid mobiles in preview: <strong>${invalidCount}</strong> &bull; Headers: <code>${escapeHtml(headerRow.join(', '))}</code>`;

        setStep(3);
    };
    reader.readAsText(file);
}

/* Quoted CSV Parser */
function parseCSV(text) {
    const rows = [];
    let current = [];
    let field = '';
    let inQuotes = false;
    let i = 0;
    while (i < text.length) {
        const ch = text[i];
        if (inQuotes) {
            if (ch === '"') {
                if (i + 1 < text.length && text[i+1] === '"') { field += '"'; i += 2; continue; }
                inQuotes = false;
            } else {
                field += ch;
            }
        } else {
            if (ch === '"') { inQuotes = true; }
            else if (ch === ',') { current.push(field); field = ''; }
            else if (ch === '\r') { /* skip */ }
            else if (ch === '\n') { current.push(field); rows.push(current); current = []; field = ''; }
            else { field += ch; }
        }
        i++;
    }
    if (field !== '' || current.length > 0) { current.push(field); rows.push(current); }
    return rows;
}

function escapeHtml(s) { 
    if (!s) return ''; 
    return s.replaceAll('&','&amp;').replaceAll('<','&lt;').replaceAll('>','&gt;'); 
}

/* Example CSV template download */
downloadExampleBtn.addEventListener('click', function(e) {
    e.preventDefault();
    const example = [
        ['Name','Mobile','Company','Package','Other Info'],
        ['Rajesh Kumar','9876543210','Tech Corp Ltd','Personal Loan','Interested in 5 Lakhs'],
        ['Anil Mehta','9123456789','Self Employed','Business Loan','Follow up Monday'],
        ['Pooja Sharma','9811223344','Apex Logistics','Home Loan','Call after 5 PM']
    ];
    const csv = example.map(r => r.map(cell => {
        if (typeof cell === 'string' && (cell.includes(',') || cell.includes('"'))) {
            return '"' + cell.replaceAll('"','""') + '"';
        }
        return cell;
    }).join(',')).join('\r\n');

    const blob = new Blob([csv], { type: 'text/csv;charset=utf-8;' });
    const url = URL.createObjectURL(blob);
    const a = document.createElement('a');
    a.href = url;
    a.download = 'customer_example.csv';
    document.body.appendChild(a);
    a.click();
    a.remove();
    URL.revokeObjectURL(url);
});

/* Toast-first notifications (modal fallback) */
function showNotification(title, message, type = 'success') {
    const text = message ? (title + ': ' + message) : title;
    if (typeof window.crmShowToast === 'function') {
        window.crmShowToast(text, type === 'success' || type === 'info');
        return;
    }
    const iconMap = {
        success: '<i class="bi bi-check-circle-fill text-success"></i>',
        danger: '<i class="bi bi-x-circle-fill text-danger"></i>',
        warning: '<i class="bi bi-exclamation-triangle-fill text-warning"></i>',
        info: '<i class="bi bi-info-circle-fill text-primary"></i>'
    };
    const icon = iconMap[type] || iconMap.info;
    $('#notifIcon').html(icon);
    $('#notifTitle').text(title);
    $('#notifMessage').text(message || '');
    new bootstrap.Modal(document.getElementById('notificationModal')).show();
}

$(document).on('click', '.close-modal-btn', function() {
    document.getElementById('uploadModalDialog')?.classList.remove('modal-lg');
    bootstrap.Modal.getInstance(document.getElementById('uploadProgressModal'))?.hide();
    if (this.id === 'uploadAnotherBtn') {
        document.getElementById('resetUploadBtn')?.click();
    }
});

function updateUploadProgress(percent, message) {
    $('#uploadPercent').text(percent + '%');
    $('#uploadProgressBar').css('width', percent + '%');
    if (message) $('#uploadMessage').text(message);
    updateSummaryProgress(percent, message);
}

function setModalClosable(closable) {
    const btn = document.getElementById('uploadModalCloseBtn');
    if (!btn) return;
    btn.disabled = !closable;
    if (closable) {
        btn.removeAttribute('disabled');
    } else {
        btn.setAttribute('disabled', 'disabled');
    }
}

/* Form submission & batch handling */
document.getElementById('uploadForm').addEventListener('submit', function(e) {
    importHidden.value = '1';
    if (!fileInput.files || fileInput.files.length === 0) {
        e.preventDefault();
        showNotification('No File Selected', 'Please select a CSV file before starting the import.', 'danger');
        return false;
    }
    if (!terms.checked) {
        e.preventDefault();
        showNotification('Consent Required', 'Please confirm customer consent and agree to the Terms & Conditions.', 'danger');
        return false;
    }
    if (hasHeaderCheckbox.checked) {
        hasHeaderCheckbox.value = '1';
    } else {
        hasHeaderCheckbox.value = '0';
    }

    e.preventDefault();

    setStep(4);

    const modal = new bootstrap.Modal(document.getElementById('uploadProgressModal'), { backdrop: 'static', keyboard: false });
    const progressBar = $('#uploadProgressBar');
    const percentText = $('#uploadPercent');
    const messageText = $('#uploadMessage');
    const resultDiv = $('#uploadResult');

    modal.show();
    isUploadRunning = true;
    uploadStartTime = Date.now();
    document.getElementById('uploadModalDialog')?.classList.remove('modal-lg');
    setModalClosable(false);
    progressBar.css('width', '0%').removeClass('bg-success bg-danger').addClass('bg-primary');
    percentText.text('0%');
    messageText.text('Uploading CSV file to server...');
    resultDiv.hide();
    updateSummaryProgress(0, 'Uploading CSV file to server...');

    const formData = new FormData(this);
    formData.set('import', '1');
    formData.set('ajax_upload', '1');

    const xhr = new XMLHttpRequest();
    xhr.upload.addEventListener('progress', function(evt) {
        if (evt.lengthComputable) {
            const percent = Math.round((evt.loaded / evt.total) * 100);
            updateUploadProgress(percent, 'Uploading file...');
        }
    });

    function escapeUploadHtml(str) {
        return String(str || '').replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;');
    }

    function extractUploadError(resp, fallback) {
        if (!resp) return fallback;
        if (typeof resp.error === 'string' && resp.error) return resp.error;
        if (typeof resp.message === 'string' && resp.message) return resp.message;
        return fallback;
    }

    xhr.onreadystatechange = function() {
        if (xhr.readyState === 4) {
            let resp = null;
            try {
                resp = JSON.parse(xhr.responseText);
            } catch (parseErr) {
                const raw = (xhr.responseText || '').trim();
                let friendly = 'Unexpected server response. Please refresh the page and try again.';
                if (raw.indexOf('login') !== -1 || raw.indexOf('index') !== -1 && raw.charAt(0) === '<') {
                    friendly = 'Your session may have expired. Please refresh the page and log in again.';
                }
                isUploadRunning = false;
                progressBar.addClass('bg-danger');
                messageText.text('Upload failed');
                resultDiv.show().addClass('alert-danger').html('<strong>Error:</strong> ' + escapeUploadHtml(friendly) + '<br><button class="btn btn-sm btn-secondary mt-2 close-modal-btn">Close</button>');
                setModalClosable(true);
                showNotification('Error', friendly, 'danger');
                updateSummaryProgress(0, 'Upload failed: ' + friendly);
                return;
            }

            if (xhr.status === 200 && resp && resp.success && resp.task_id) {
                messageText.text('File uploaded. Processing records in batches...');
                updateSummaryProgress(10, 'Processing records in batches...');
                if (resp.review?.length) {
                    reviewUploadDuplicates(resp.task_id, resp.review);
                } else {
                    processUploadBatch(resp.task_id);
                }
            } else {
                const errText = extractUploadError(resp, xhr.status !== 200 ? ('Server error (HTTP ' + xhr.status + ').') : 'Upload failed');
                isUploadRunning = false;
                progressBar.addClass('bg-danger');
                messageText.text('Upload failed');
                resultDiv.show().addClass('alert-danger').html('<strong>Error:</strong> ' + escapeUploadHtml(errText) + '<br><button class="btn btn-sm btn-secondary mt-2 close-modal-btn">Close</button>');
                setModalClosable(true);
                showNotification('Error', errText, 'danger');
                updateSummaryProgress(0, 'Upload failed: ' + errText);
            }
        }
    };

    xhr.onerror = function() {
        isUploadRunning = false;
        progressBar.addClass('bg-danger');
        messageText.text('Network error');
        resultDiv.show().addClass('alert-danger').html('<strong>Error:</strong> Network error during upload.<br><button class="btn btn-sm btn-secondary mt-2 close-modal-btn">Close</button>');
        setModalClosable(true);
        showNotification('Network Error', 'Network error occurred while uploading file.', 'danger');
        updateSummaryProgress(0, 'Network error');
    };

    xhr.open('POST', location.href, true);
    xhr.send(formData);
});

let currentTaskId = null;
const MAX_BATCH_RETRIES = 3;

function reviewUploadDuplicates(taskId, rows) {
    const dlg = document.getElementById('uploadModalDialog');
    if (dlg) dlg.classList.add('modal-lg');
    const result = $('#uploadResult').show().removeClass('alert-success alert-danger alert-warning').addClass('p-0 border-0 bg-transparent').empty();
    $('#uploadMessage').text(rows.length + ' duplicate number(s) need your decision before continuing.');

    const toolbar = $('<div class="uc-review-toolbar">').appendTo(result);
    const search = $('<input type="search" class="form-control form-control-sm" style="max-width:210px;" placeholder="Search mobile number...">').appendTo(toolbar);
    const bulkBtns = $('<div class="d-flex flex-wrap gap-1">').appendTo(toolbar);
    const selAllBtn = $('<button type="button" class="btn btn-outline-primary btn-sm fs-xs">Select All</button>').appendTo(bulkBtns);
    const deselAllBtn = $('<button type="button" class="btn btn-outline-secondary btn-sm fs-xs">Deselect All</button>').appendTo(bulkBtns);
    const multiBtn = $('<button type="button" class="btn btn-outline-warning btn-sm fs-xs">Multi-in-CSV Only</button>').appendTo(bulkBtns);

    const counterPill = $('<div class="fs-xs mb-2 fw-semibold text-secondary">').appendTo(result);
    const wrap = $('<div class="uc-review-table-wrap mb-3">').appendTo(result);
    const table = $('<table class="uc-review-table">').appendTo(wrap);
    $('<thead><tr><th style="width:36px;"></th><th>Mobile</th><th>Temporary</th><th>Main</th><th>In CSV</th><th>Action</th></tr></thead>').appendTo(table);
    const tbody = $('<tbody>').appendTo(table);

    const choices = new Map();
    const rowEls = [];
    rows.forEach(row => {
        const checkbox = $('<input type="checkbox" class="form-check-input">');
        choices.set(row.mobile, checkbox);
        const actionBadge = $('<span class="badge bg-secondary-subtle text-secondary">Skip</span>');
        const tr = $('<tr>').appendTo(tbody);
        $('<td>').append(checkbox).appendTo(tr);
        $('<td>').append($('<code class="fw-semibold">').text(row.mobile)).appendTo(tr);
        $('<td>').append($('<span class="badge ' + (row.temporary ? 'badge-info' : 'bg-light text-muted border') + '">').text(row.temporary + (row.temporary === 1 ? ' row' : ' rows'))).appendTo(tr);
        $('<td>').append($('<span class="badge ' + (row.main ? 'badge-info' : 'bg-light text-muted border') + '">').text(row.main + (row.main === 1 ? ' row' : ' rows'))).appendTo(tr);
        $('<td>').append($('<span class="badge ' + (row.incoming > 1 ? 'badge-warning' : 'bg-light text-muted border') + '">').text(row.incoming + 'x')).appendTo(tr);
        $('<td>').append(actionBadge).appendTo(tr);
        checkbox.on('change', updateCounts);
        rowEls.push({ tr, mobile: String(row.mobile), incoming: Number(row.incoming || 1), checkbox, actionBadge });
    });

    const footer = $('<div class="d-flex justify-content-between align-items-center gap-2 flex-wrap">').appendTo(result);
    const cancelBtn = $('<button type="button" class="btn btn-outline-secondary btn-sm close-modal-btn">Cancel Import</button>').appendTo(footer);
    const contBtn = $('<button type="button" class="btn btn-primary btn-sm px-3">Continue Import</button>').appendTo(footer);

    function updateCounts() {
        let sel = 0;
        rowEls.forEach(item => {
            const on = item.checkbox.prop('checked');
            if (on) sel++;
            item.actionBadge.attr('class', 'badge ' + (on ? 'badge-success' : 'bg-secondary-subtle text-secondary')).text(on ? 'Save' : 'Skip');
        });
        counterPill.text(sel + ' selected to save in Temporary • ' + (rowEls.length - sel) + ' will be skipped');
        contBtn.text('Continue Import (' + sel + ' selected)');
    }
    search.on('input', function () {
        const q = String(this.value || '').trim();
        rowEls.forEach(item => item.tr.toggle(!q || item.mobile.includes(q)));
    });
    selAllBtn.on('click', () => { rowEls.forEach(i => i.checkbox.prop('checked', true)); updateCounts(); });
    deselAllBtn.on('click', () => { rowEls.forEach(i => i.checkbox.prop('checked', false)); updateCounts(); });
    multiBtn.on('click', () => { rowEls.forEach(i => i.checkbox.prop('checked', i.incoming > 1)); updateCounts(); });
    cancelBtn.on('click', () => { isUploadRunning = false; dlg?.classList.remove('modal-lg'); });
    contBtn.on('click', () => {
        const decisions = Object.fromEntries(Array.from(choices, ([phone, field]) => [phone, field.prop('checked')]));
        dlg?.classList.remove('modal-lg');
        result.hide().empty();
        processUploadBatch(taskId, 0, decisions);
    });
    updateCounts();
}

function processUploadBatch(task_id, retryCount = 0, decisions = null) {
    currentTaskId = task_id;
    const progressBar = $('#uploadProgressBar');
    const percentText = $('#uploadPercent');
    const messageText = $('#uploadMessage');
    const resultDiv = $('#uploadResult');

    const formData = new FormData();
    formData.set('process_upload_batch', '1');
    if (decisions !== null) formData.set('duplicate_decisions', JSON.stringify(decisions));
    formData.set('task_id', task_id);
    formData.set('csrf_token', CSRF_TOKEN || '');

    $.ajax({
        type: 'POST',
        url: location.href,
        data: formData,
        processData: false,
        contentType: false,
        dataType: 'json',
        timeout: 90000,
        success: function(resp) {
            retryCount = 0;

            if (resp.stats) updateLiveStats(resp.stats);
            if (resp.logs) renderLiveLogs(resp.logs);

            if (resp.status === 'review') {
                reviewUploadDuplicates(task_id, resp.review);
            } else if (resp.status === 'complete') {
                isUploadRunning = false;
                document.getElementById('uploadModalDialog')?.classList.remove('modal-lg');
                const elapsedSec = uploadStartTime ? Math.max(1, Math.round((Date.now() - uploadStartTime) / 1000)) : 1;
                const proc = Number(resp.stats?.rows_processed || resp.processed || 0);
                const rate = proc > 0 ? Math.round(proc / elapsedSec) : 0;
                const etaEl = document.getElementById('summaryEtaText');
                if (etaEl) etaEl.textContent = proc > 0 ? (proc.toLocaleString() + ' rows in ' + elapsedSec + 's (~' + rate + '/s)') : '';
                progressBar.css('width', '100%').removeClass('bg-primary bg-danger').addClass('bg-success');
                percentText.text('100%');
                messageText.text('Import complete' + (proc > 0 ? (' — ' + proc.toLocaleString() + ' rows processed in ' + elapsedSec + 's (~' + rate + ' rows/s)') : '!'));
                const s = resp.stats || {};
                const mainIns = Number(s.main_inserted || 0);
                const tempIns = Number(s.temporary_inserted || 0);
                const skipped = Number(s.duplicates || 0) + Number(s.dnd_skipped || 0);
                const invalid = Number(s.invalid || 0);
                const approvedDups = Number(s.approved_duplicates || 0);
                const completeHtml = (dryRun.checked
                    ? '<div class="alert alert-info py-2 px-3 fs-xs mb-2 rounded-3"><strong>Dry-Run Complete!</strong> ' + escapeHtml(resp.message || '') + '</div>'
                    : '<div class="uc-complete-grid">'
                        + '<div class="uc-complete-stat stat-main"><div class="uc-complete-stat-label">Main Inserted</div><div class="uc-complete-stat-val">' + mainIns.toLocaleString() + '</div></div>'
                        + '<div class="uc-complete-stat stat-temp"><div class="uc-complete-stat-label">Temp Inserted</div><div class="uc-complete-stat-val">' + tempIns.toLocaleString() + '</div></div>'
                        + '<div class="uc-complete-stat stat-skip"><div class="uc-complete-stat-label">Skipped / DND</div><div class="uc-complete-stat-val">' + skipped.toLocaleString() + '</div></div>'
                        + '<div class="uc-complete-stat stat-inv"><div class="uc-complete-stat-label">Invalid</div><div class="uc-complete-stat-val">' + invalid.toLocaleString() + '</div></div>'
                      + '</div>'
                      + (approvedDups > 0 ? '<div class="fs-xs text-muted mt-2"><i class="bi bi-info-circle text-primary me-1"></i>' + approvedDups + ' approved duplicate number(s) saved to Temporary Staging.</div>' : ''))
                    + '<div class="d-flex flex-wrap gap-2 mt-3 pt-2 border-top">'
                        + '<a class="btn btn-primary btn-sm" href="' + escapeHtml(STAGING_DB_URL) + '"><i class="bi bi-shield-check me-1"></i>Open Staging DB</a>'
                        + '<a class="btn btn-outline-primary btn-sm" href="' + escapeHtml(MAIN_DB_URL) + '"><i class="bi bi-database me-1"></i>Open Main DB</a>'
                        + '<button type="button" class="btn btn-outline-secondary btn-sm ms-auto close-modal-btn" id="uploadAnotherBtn">Upload Another</button>'
                      + '</div>';
                resultDiv.show().removeClass('alert-danger alert-warning alert-success').addClass('p-0 border-0 bg-transparent').html(completeHtml);
                setModalClosable(true);
                setStep(5);
                updateSummaryProgress(100, resp.message || 'Import completed successfully!');
                showNotification('Upload Complete', resp.message || 'Import completed', 'success');
            } else if (resp.status === 'error') {
                isUploadRunning = false;
                document.getElementById('uploadModalDialog')?.classList.remove('modal-lg');
                progressBar.addClass('bg-danger');
                messageText.text('Upload failed');
                resultDiv.show().removeClass('alert-success alert-warning').addClass('alert-danger').html('<strong>Error:</strong> ' + escapeHtml(resp.message || resp.error || 'Unknown error') + '<br><button class="btn btn-sm btn-secondary mt-2 close-modal-btn">Close</button>');
                setModalClosable(true);
                updateSummaryProgress(resp.percent || 0, 'Import halted: ' + (resp.message || resp.error));
                showNotification('Error', resp.message || resp.error || 'Unknown error', 'danger');
            } else {
                const etaEl = document.getElementById('summaryEtaText');
                if (etaEl && uploadStartTime && resp.processed > 0 && resp.total > 0) {
                    const elapsed = Math.max(0.5, (Date.now() - uploadStartTime) / 1000);
                    const rate = resp.processed / elapsed;
                    const rem = Math.max(0, Math.round((resp.total - resp.processed) / Math.max(1, rate)));
                    etaEl.textContent = '~' + Math.round(rate) + ' rows/s • ~' + rem + 's left';
                }
                progressBar.css('width', resp.percent + '%').removeClass('bg-success bg-danger').addClass('bg-primary');
                percentText.text(resp.percent + '%');
                messageText.text(resp.message || 'Processing records...');
                updateSummaryProgress(resp.percent || 10, resp.message || 'Processing records...');
                setTimeout(function() { processUploadBatch(task_id, 0); }, 150);
            }
        },
        error: function(xhr, status, errorThrown) {
            if (retryCount < MAX_BATCH_RETRIES) {
                const nextRetry = retryCount + 1;
                const delayMs = nextRetry * 1500;
                messageText.text(`Connection delay. Retrying batch (${nextRetry}/${MAX_BATCH_RETRIES})...`);
                updateSummaryProgress(parseInt(percentText.text()) || 0, `Retrying batch (attempt ${nextRetry} of ${MAX_BATCH_RETRIES})...`);
                setTimeout(function() {
                    processUploadBatch(task_id, nextRetry, decisions);
                }, delayMs);
                return;
            }

            let errMsg = 'Network or server timeout occurred while processing data.';
            if (xhr.status === 403) {
                errMsg = 'Session expired or invalid CSRF token. Please refresh the page.';
            } else if (xhr.status === 504 || xhr.status === 502) {
                errMsg = 'Gateway timeout. The server took too long to process this batch.';
            } else if (xhr.status === 500) {
                errMsg = 'Server execution timeout (HTTP 500). Batch took longer than server execution limit.';
            } else if (status === 'timeout') {
                errMsg = 'Request timed out waiting for server response.';
            }

            try {
                if (xhr.responseText) {
                    const parsed = JSON.parse(xhr.responseText);
                    if (typeof parsed.error === 'string' && parsed.error) errMsg = parsed.error;
                    else if (typeof parsed.message === 'string' && parsed.message) errMsg = parsed.message;
                }
            } catch (e) {}

            isUploadRunning = false;
            progressBar.addClass('bg-danger');
            messageText.text('Import paused: ' + errMsg);
            resultDiv.show().removeClass('alert-success').addClass('alert-danger').html(
                '<strong>Import Paused:</strong> ' + errMsg + '<br>' +
                '<div class="mt-2 d-flex gap-2">' +
                '<button type="button" class="btn btn-sm btn-primary" onclick="resumeUploadBatch()"><i class="bi bi-arrow-clockwise me-1"></i> Resume Import</button>' +
                '<button type="button" class="btn btn-sm btn-secondary close-modal-btn">Close</button>' +
                '</div>'
            );
            setModalClosable(true);
            updateSummaryProgress(parseInt(percentText.text()) || 0, 'Import paused: ' + errMsg);
            showNotification('Import Paused', errMsg, 'warning');
        }
    });
}

function resumeUploadBatch() {
    if (!currentTaskId) return;
    const progressBar = $('#uploadProgressBar');
    const messageText = $('#uploadMessage');
    const resultDiv = $('#uploadResult');

    progressBar.removeClass('bg-danger').addClass('bg-primary');
    messageText.text('Resuming batch import...');
    resultDiv.hide();
    setModalClosable(false);
    processUploadBatch(currentTaskId, 0);
}
</script>

<?php include __DIR__ . '/../../php_scripts/footer.php'; ?>
