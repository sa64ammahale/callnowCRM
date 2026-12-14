<?php

const DPDP_NOTICE_VERSION = '2026-12-14.2';

function dpdpDefaultPurposeText(): string
{
    return 'We store the customer\'s name, mobile number, and company so this company can telephone them about its loan products. The customer may ask for access, correction, or erasure of this information through the grievance contact.';
}

function dpdpDetailedNoticeSections(): array
{
    return [
        [
            'title' => 'What this upload contains',
            'paragraphs' => [
                'The file may include a customer\'s name, mobile number, and company or organisation, and any package, product tag, or notes that are in the file. These are personal details. They are saved in this company\'s database so authorised staff can telephone the customer.',
            ],
        ],
        [
            'title' => 'Why the details are used',
            'paragraphs' => [
                'The purpose is to contact the customer by telephone about this company\'s loan products. Authorised staff may assign the number for calling, record what happened on the call, and open a lead when the customer wants to go ahead.',
                'The details stay inside this company for that work. They are not published as a public directory, and they are not to be copied out for a purpose the customer was not told about.',
            ],
        ],
        [
            'title' => 'Consent you are confirming',
            'paragraphs' => [
                'By ticking the box and uploading, you confirm that each customer in this file was told this purpose and agreed to be called about it. You also confirm that you are uploading the file for this company, and that the details are as accurate as you can make them.',
                'The upload does not start unless that box is ticked. When rows are saved, the system keeps a consent record for this file: the purpose, this notice version, the file name, how many rows were inserted, who uploaded the file, and the time. Changing a customer who is already in the database does not ask for this consent again.',
            ],
        ],
        [
            'title' => 'Do Not Call',
            'paragraphs' => [
                'A mobile number that is already on the Do Not Call list is not added as a number that can be dialed. Do not include a number when the customer has asked not to be called. If a customer later asks to be removed, erasure places that mobile on the Do Not Call list so it is not dialed and is not imported again as a callable number.',
            ],
        ],
        [
            'title' => 'What the customer can ask for',
            'paragraphs' => [
                'A customer can ask this company, through the grievance contact below, for access, correction, or erasure.',
                'Access means the company looks up that mobile and shows the name and company held in the Main database, the Temporary database, and Leads.',
                'Correction means a wrong name or company is replaced on those records. Only the fields you supply are changed.',
                'Erasure means the name, company, and notes are cleared on those records. The mobile number is then registered on the Do Not Call list. The call history and the activity log are kept. The log records the request number. It does not copy the customer\'s other details into the log text.',
                'Each request is saved with its type, status, who filed it, and when it was completed. Supervisor, Back Office, Manager, Admin, and Super Admin can record and complete that request from Data Protection in Settings. Officers cannot open that page.',
            ],
        ],
    ];
}

function dpdpCanUseRightsDesk(): bool
{
    $role = function_exists('getNormalizedRole') ? getNormalizedRole((string)USER_ROLE) : (string)USER_ROLE;
    return in_array($role, ['Super Admin', 'Admin', 'Manager', 'Supervisor', 'Back Office'], true);
}

function dpdpCanEditGrievance(): bool
{
    $role = function_exists('getNormalizedRole') ? getNormalizedRole((string)USER_ROLE) : (string)USER_ROLE;
    return in_array($role, ['Super Admin', 'Admin'], true);
}

function ensureDataProtectionSchema(mysqli $link): void
{
    static $done = [];
    $dbRes = mysqli_query($link, 'SELECT DATABASE() AS db_name');
    $dbRow = $dbRes ? mysqli_fetch_assoc($dbRes) : null;
    $dbName = (string)($dbRow['db_name'] ?? '');
    if ($dbName !== '' && !empty($done[$dbName])) {
        return;
    }
    mysqli_query($link, "CREATE TABLE IF NOT EXISTS `data_consents` (
        `id` int(11) NOT NULL AUTO_INCREMENT,
        `purpose_text` text NOT NULL,
        `notice_version` varchar(20) NOT NULL,
        `source` enum('CSV_UPLOAD','MANUAL_ADD') NOT NULL,
        `source_ref` varchar(255) DEFAULT NULL,
        `mobile` varchar(15) DEFAULT NULL,
        `row_count` int(11) NOT NULL DEFAULT 1,
        `recorded_by` int(11) NOT NULL,
        `recorded_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
        PRIMARY KEY (`id`),
        KEY `idx_consent_source` (`source`, `recorded_at`),
        KEY `idx_consent_mobile` (`mobile`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci");
    mysqli_query($link, "CREATE TABLE IF NOT EXISTS `data_principal_requests` (
        `id` int(11) NOT NULL AUTO_INCREMENT,
        `request_type` enum('ACCESS','CORRECTION','ERASURE') NOT NULL,
        `mobile` varchar(15) NOT NULL,
        `customer_name` varchar(150) DEFAULT NULL,
        `correction_name` varchar(150) DEFAULT NULL,
        `correction_company` varchar(200) DEFAULT NULL,
        `status` enum('OPEN','COMPLETED','REJECTED') NOT NULL DEFAULT 'OPEN',
        `notes` text DEFAULT NULL,
        `result_json` longtext DEFAULT NULL,
        `requested_by` int(11) NOT NULL,
        `completed_by` int(11) DEFAULT NULL,
        `created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
        `completed_at` datetime DEFAULT NULL,
        PRIMARY KEY (`id`),
        KEY `idx_dpr_mobile` (`mobile`),
        KEY `idx_dpr_status` (`status`, `created_at`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci");
    if (function_exists('crmSettingValue') && crmSettingValue($link, 'dpdp_purpose_text') === null) {
        crmSaveSettingValue($link, 'dpdp_purpose_text', dpdpDefaultPurposeText());
        crmSaveSettingValue($link, 'dpdp_notice_version', DPDP_NOTICE_VERSION);
    }
    if ($dbName !== '') {
        $done[$dbName] = true;
    }
}

function dpdpPurposeText(mysqli $link): string
{
    ensureDataProtectionSchema($link);
    $saved = function_exists('crmSettingValue') ? crmSettingValue($link, 'dpdp_purpose_text') : null;
    $text = trim((string)$saved);
    return $text !== '' ? $text : dpdpDefaultPurposeText();
}

function dpdpGrievance(mysqli $link): array
{
    ensureDataProtectionSchema($link);
    return [
        'name' => trim((string)(function_exists('crmSettingValue') ? crmSettingValue($link, 'dpdp_grievance_name') : '')),
        'email' => trim((string)(function_exists('crmSettingValue') ? crmSettingValue($link, 'dpdp_grievance_email') : '')),
        'phone' => trim((string)(function_exists('crmSettingValue') ? crmSettingValue($link, 'dpdp_grievance_phone') : '')),
    ];
}

function dpdpSaveGrievance(mysqli $link, string $name, string $email, string $phone): bool
{
    ensureDataProtectionSchema($link);
    if (!function_exists('crmSaveSettingValue')) {
        return false;
    }
    return crmSaveSettingValue($link, 'dpdp_grievance_name', trim($name))
        && crmSaveSettingValue($link, 'dpdp_grievance_email', trim($email))
        && crmSaveSettingValue($link, 'dpdp_grievance_phone', trim($phone));
}

function dpdpRecordConsent(mysqli $link, bool $agreed, string $source, string $sourceRef, int $userId, int $rowCount = 1, ?string $mobile = null): array
{
    ensureDataProtectionSchema($link);
    if (!$agreed) {
        return ['ok' => false, 'message' => 'Customer consent is required before this personal data can be saved.'];
    }
    if (!in_array($source, ['CSV_UPLOAD', 'MANUAL_ADD'], true) || $userId <= 0) {
        return ['ok' => false, 'message' => 'Consent could not be recorded.'];
    }
    $purpose = dpdpPurposeText($link);
    $version = DPDP_NOTICE_VERSION;
    $sourceRef = substr(trim($sourceRef), 0, 255);
    $mobile = $mobile !== null ? substr(trim($mobile), 0, 15) : null;
    if ($mobile === '') {
        $mobile = null;
    }
    $rowCount = max(1, $rowCount);
    $stmt = mysqli_prepare(
        $link,
        'INSERT INTO data_consents (purpose_text, notice_version, source, source_ref, mobile, row_count, recorded_by) VALUES (?, ?, ?, ?, ?, ?, ?)'
    );
    if (!$stmt) {
        return ['ok' => false, 'message' => 'Consent could not be recorded.'];
    }
    mysqli_stmt_bind_param($stmt, 'sssssii', $purpose, $version, $source, $sourceRef, $mobile, $rowCount, $userId);
    $ok = mysqli_stmt_execute($stmt);
    $id = $ok ? (int)mysqli_insert_id($link) : 0;
    mysqli_stmt_close($stmt);
    if (!$ok || $id <= 0) {
        return ['ok' => false, 'message' => 'Consent could not be recorded.'];
    }
    if (function_exists('logActivity')) {
        $detail = $source === 'CSV_UPLOAD'
            ? 'Recorded customer data consent for CSV upload ' . $sourceRef . ' (' . $rowCount . ' rows)'
            : 'Recorded customer data consent for a manually added number';
        logActivity($link, $userId, 'INSERT', $detail, (string)$id, 'data_consents');
    }
    return ['ok' => true, 'id' => $id];
}

function dpdpPhoneMatchSql(string $column): string
{
    return "RIGHT(REGEXP_REPLACE({$column}, '[^0-9]', ''), 10) = ?";
}

function dpdpFindPersonalData(mysqli $link, string $mobile): array
{
    $found = ['main' => [], 'temp' => [], 'leads' => []];
    $main = mysqli_prepare($link, 'SELECT ID, MAINDATABASE_NAME AS name, MAINDATABASE_COMPANY AS company FROM ' . tn('TBL_MAIN') . ' WHERE ' . dpdpPhoneMatchSql('MAINDATABASE_MOBILE'));
    if ($main) {
        mysqli_stmt_bind_param($main, 's', $mobile);
        mysqli_stmt_execute($main);
        $res = mysqli_stmt_get_result($main);
        while ($res && ($row = mysqli_fetch_assoc($res))) {
            $found['main'][] = $row;
        }
        mysqli_stmt_close($main);
    }
    $temp = mysqli_prepare($link, 'SELECT ID, CUST_NAME AS name, CUST_COMPANY AS company FROM ' . tn('TBL_TEMP') . ' WHERE ' . dpdpPhoneMatchSql('CUST_MOBILE'));
    if ($temp) {
        mysqli_stmt_bind_param($temp, 's', $mobile);
        mysqli_stmt_execute($temp);
        $res = mysqli_stmt_get_result($temp);
        while ($res && ($row = mysqli_fetch_assoc($res))) {
            $found['temp'][] = $row;
        }
        mysqli_stmt_close($temp);
    }
    $leads = mysqli_prepare($link, 'SELECT lead_id, NAME AS name, COMPANY_NAME AS company FROM ' . tn('TBL_LEADS') . ' WHERE ' . dpdpPhoneMatchSql('MOBILE'));
    if ($leads) {
        mysqli_stmt_bind_param($leads, 's', $mobile);
        mysqli_stmt_execute($leads);
        $res = mysqli_stmt_get_result($leads);
        while ($res && ($row = mysqli_fetch_assoc($res))) {
            $found['leads'][] = $row;
        }
        mysqli_stmt_close($leads);
    }
    return $found;
}

function dpdpFulfillRequest(mysqli $link, string $type, string $rawMobile, int $userId, string $notes = '', string $correctionName = '', string $correctionCompany = '', string $customerName = ''): array
{
    ensureDataProtectionSchema($link);
    $type = strtoupper(trim($type));
    if (!in_array($type, ['ACCESS', 'CORRECTION', 'ERASURE'], true)) {
        return ['ok' => false, 'message' => 'Choose access, correction, or erasure.'];
    }
    $mobile = function_exists('normalize_indian_phone') ? normalize_indian_phone($rawMobile) : null;
    if ($mobile === null) {
        return ['ok' => false, 'message' => 'Enter a valid 10-digit Indian mobile number.'];
    }
    if ($type === 'CORRECTION' && trim($correctionName) === '' && trim($correctionCompany) === '') {
        return ['ok' => false, 'message' => 'Enter the corrected name or company.'];
    }
    $notes = trim($notes);
    $customerName = trim($customerName);
    $correctionName = trim($correctionName);
    $correctionCompany = trim($correctionCompany);
    $stmt = mysqli_prepare(
        $link,
        "INSERT INTO data_principal_requests (request_type, mobile, customer_name, correction_name, correction_company, status, notes, requested_by) VALUES (?, ?, ?, ?, ?, 'OPEN', ?, ?)"
    );
    if (!$stmt) {
        return ['ok' => false, 'message' => 'The request could not be saved.'];
    }
    mysqli_stmt_bind_param($stmt, 'ssssssi', $type, $mobile, $customerName, $correctionName, $correctionCompany, $notes, $userId);
    if (!mysqli_stmt_execute($stmt)) {
        mysqli_stmt_close($stmt);
        return ['ok' => false, 'message' => 'The request could not be saved.'];
    }
    $requestId = (int)mysqli_insert_id($link);
    mysqli_stmt_close($stmt);

    $held = dpdpFindPersonalData($link, $mobile);
    $result = ['held' => $held];
    if ($type === 'CORRECTION') {
        dpdpApplyCorrection($link, $mobile, $correctionName, $correctionCompany);
        $result['corrected'] = dpdpFindPersonalData($link, $mobile);
    } elseif ($type === 'ERASURE') {
        dpdpApplyErasure($link, $mobile, $userId);
        $result['erased'] = true;
    }
    $json = json_encode($result, JSON_UNESCAPED_UNICODE);
    $done = mysqli_prepare($link, "UPDATE data_principal_requests SET status = 'COMPLETED', result_json = ?, completed_by = ?, completed_at = NOW() WHERE id = ?");
    if ($done) {
        mysqli_stmt_bind_param($done, 'sii', $json, $userId, $requestId);
        mysqli_stmt_execute($done);
        mysqli_stmt_close($done);
    }
    if (function_exists('logActivity')) {
        logActivity($link, $userId, 'UPDATE', 'Completed ' . strtolower($type) . ' request #' . $requestId, (string)$requestId, 'data_principal_requests');
    }
    return ['ok' => true, 'id' => $requestId, 'mobile' => $mobile, 'type' => $type, 'result' => $result];
}

function dpdpApplyCorrection(mysqli $link, string $mobile, string $name, string $company): void
{
    if ($name !== '') {
        $main = mysqli_prepare($link, 'UPDATE ' . tn('TBL_MAIN') . ' SET MAINDATABASE_NAME = ? WHERE ' . dpdpPhoneMatchSql('MAINDATABASE_MOBILE'));
        if ($main) {
            mysqli_stmt_bind_param($main, 'ss', $name, $mobile);
            mysqli_stmt_execute($main);
            mysqli_stmt_close($main);
        }
        $temp = mysqli_prepare($link, 'UPDATE ' . tn('TBL_TEMP') . ' SET CUST_NAME = ? WHERE ' . dpdpPhoneMatchSql('CUST_MOBILE'));
        if ($temp) {
            mysqli_stmt_bind_param($temp, 'ss', $name, $mobile);
            mysqli_stmt_execute($temp);
            mysqli_stmt_close($temp);
        }
        $lead = mysqli_prepare($link, 'UPDATE ' . tn('TBL_LEADS') . ' SET NAME = ? WHERE ' . dpdpPhoneMatchSql('MOBILE'));
        if ($lead) {
            mysqli_stmt_bind_param($lead, 'ss', $name, $mobile);
            mysqli_stmt_execute($lead);
            mysqli_stmt_close($lead);
        }
    }
    if ($company !== '') {
        $main = mysqli_prepare($link, 'UPDATE ' . tn('TBL_MAIN') . ' SET MAINDATABASE_COMPANY = ? WHERE ' . dpdpPhoneMatchSql('MAINDATABASE_MOBILE'));
        if ($main) {
            mysqli_stmt_bind_param($main, 'ss', $company, $mobile);
            mysqli_stmt_execute($main);
            mysqli_stmt_close($main);
        }
        $temp = mysqli_prepare($link, 'UPDATE ' . tn('TBL_TEMP') . ' SET CUST_COMPANY = ? WHERE ' . dpdpPhoneMatchSql('CUST_MOBILE'));
        if ($temp) {
            mysqli_stmt_bind_param($temp, 'ss', $company, $mobile);
            mysqli_stmt_execute($temp);
            mysqli_stmt_close($temp);
        }
        $lead = mysqli_prepare($link, 'UPDATE ' . tn('TBL_LEADS') . ' SET COMPANY_NAME = ? WHERE ' . dpdpPhoneMatchSql('MOBILE'));
        if ($lead) {
            mysqli_stmt_bind_param($lead, 'ss', $company, $mobile);
            mysqli_stmt_execute($lead);
            mysqli_stmt_close($lead);
        }
    }
}

function dpdpApplyErasure(mysqli $link, string $mobile, int $userId): void
{
    $blank = '';
    $main = mysqli_prepare($link, 'UPDATE ' . tn('TBL_MAIN') . ' SET MAINDATABASE_NAME = ?, MAINDATABASE_COMPANY = ?, MAINDATABASE_OTHER_INFO = ? WHERE ' . dpdpPhoneMatchSql('MAINDATABASE_MOBILE'));
    if ($main) {
        mysqli_stmt_bind_param($main, 'ssss', $blank, $blank, $blank, $mobile);
        mysqli_stmt_execute($main);
        mysqli_stmt_close($main);
    }
    $temp = mysqli_prepare($link, 'UPDATE ' . tn('TBL_TEMP') . ' SET CUST_NAME = ?, CUST_COMPANY = ?, CUST_OTHER_INFO = ? WHERE ' . dpdpPhoneMatchSql('CUST_MOBILE'));
    if ($temp) {
        mysqli_stmt_bind_param($temp, 'ssss', $blank, $blank, $blank, $mobile);
        mysqli_stmt_execute($temp);
        mysqli_stmt_close($temp);
    }
    $lead = mysqli_prepare($link, 'UPDATE ' . tn('TBL_LEADS') . ' SET NAME = ?, COMPANY_NAME = ?, remarks = ?, OTHER_INFO = ?, other_info_2 = ? WHERE ' . dpdpPhoneMatchSql('MOBILE'));
    if ($lead) {
        mysqli_stmt_bind_param($lead, 'ssssss', $blank, $blank, $blank, $blank, $blank, $mobile);
        mysqli_stmt_execute($lead);
        mysqli_stmt_close($lead);
    }
    $reason = 'DPDP erasure request';
    $source = 'DPDP_ERASURE';
    $dnd = mysqli_prepare($link, 'INSERT IGNORE INTO ' . tn('TBL_DND_REGISTRY') . ' (phone_number, reason, source, created_by) VALUES (?, ?, ?, ?)');
    if ($dnd) {
        mysqli_stmt_bind_param($dnd, 'sssi', $mobile, $reason, $source, $userId);
        mysqli_stmt_execute($dnd);
        mysqli_stmt_close($dnd);
    }
}

function dpdpApiHeld(array $held): array
{
    $out = ['main' => [], 'temp' => [], 'leads' => []];
    foreach (array_keys($out) as $key) {
        foreach ($held[$key] ?? [] as $row) {
            $out[$key][] = [
                'name' => (string)($row['name'] ?? ''),
                'company' => (string)($row['company'] ?? ''),
            ];
        }
    }
    return $out;
}

function dpdpApiDesk(mysqli $link): array
{
    $requests = [];
    foreach (dpdpListRequests($link, 30) as $row) {
        $requests[] = [
            'id' => (int)$row['id'],
            'request_type' => (string)$row['request_type'],
            'mobile' => (string)$row['mobile'],
            'status' => (string)$row['status'],
            'requester_name' => (string)($row['requester_name'] ?? ''),
            'created_at' => (string)$row['created_at'],
        ];
    }
    return [
        'purpose' => dpdpPurposeText($link),
        'notice_version' => DPDP_NOTICE_VERSION,
        'sections' => dpdpDetailedNoticeSections(),
        'grievance' => dpdpGrievance($link),
        'requests' => $requests,
    ];
}

function dpdpListRequests(mysqli $link, int $limit = 30): array
{
    ensureDataProtectionSchema($link);
    $limit = max(1, min(100, $limit));
    $sql = "SELECT r.*, u.NAME AS requester_name FROM data_principal_requests r LEFT JOIN " . tn('TBL_USERS') . " u ON u.ID = r.requested_by ORDER BY r.id DESC LIMIT {$limit}";
    $res = mysqli_query($link, $sql);
    return $res ? mysqli_fetch_all($res, MYSQLI_ASSOC) : [];
}
