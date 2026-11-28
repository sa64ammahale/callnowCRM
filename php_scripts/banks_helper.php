<?php
declare(strict_types=1);

function defaultIndianBankNames(): array
{
    return [
        'State Bank of India',
        'HDFC Bank',
        'ICICI Bank',
        'Axis Bank',
        'Kotak Mahindra Bank',
        'Punjab National Bank',
        'Bank of Baroda',
        'Canara Bank',
        'Union Bank of India',
        'Indian Bank',
        'Bank of India',
        'IndusInd Bank',
        'IDFC FIRST Bank',
        'Yes Bank',
        'AU Small Finance Bank',
        'Federal Bank',
        'South Indian Bank',
        'RBL Bank',
        'Bandhan Bank',
        'IDBI Bank',
        'UCO Bank',
        'Central Bank of India',
        'Punjab and Sind Bank',
        'Bank of Maharashtra',
        'Karnataka Bank',
        'Karur Vysya Bank',
        'City Union Bank',
        'Tamilnad Mercantile Bank',
    ];
}

function ensureBanksSchema(mysqli $link): void
{
    static $checked = [];
    $key = spl_object_id($link);
    if (isset($checked[$key])) {
        return;
    }
    $checked[$key] = true;

    $tbl = defined('TBL_BANKS') ? tn('TBL_BANKS') : 'banks';
    $sql = "CREATE TABLE IF NOT EXISTS `$tbl` (
        `id` int(11) NOT NULL AUTO_INCREMENT,
        `name` varchar(120) NOT NULL,
        `is_active` tinyint(1) NOT NULL DEFAULT 1,
        `sort_order` int(11) NOT NULL DEFAULT 0,
        `created_by` int(11) DEFAULT NULL,
        `created_at` datetime DEFAULT current_timestamp(),
        `updated_at` datetime DEFAULT current_timestamp() ON UPDATE current_timestamp(),
        PRIMARY KEY (`id`),
        UNIQUE KEY `uniq_bank_name` (`name`),
        KEY `idx_banks_active_sort` (`is_active`, `sort_order`, `name`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci";
    @mysqli_query($link, $sql);

    $res = @mysqli_query($link, "SELECT COUNT(*) AS cnt FROM `$tbl`");
    if ($res && ($row = mysqli_fetch_assoc($res)) && (int)$row['cnt'] === 0) {
        $stmt = $link->prepare("INSERT IGNORE INTO `$tbl` (`name`, `is_active`, `sort_order`) VALUES (?, 1, ?)");
        if ($stmt) {
            foreach (defaultIndianBankNames() as $idx => $name) {
                $order = ($idx + 1) * 10;
                $stmt->bind_param('si', $name, $order);
                $stmt->execute();
            }
            $stmt->close();
        }
    }
}

function getActiveBankNames(mysqli $link): array
{
    ensureBanksSchema($link);
    $tbl = defined('TBL_BANKS') ? tn('TBL_BANKS') : 'banks';
    $banks = [];
    $res = @mysqli_query($link, "SELECT `name` FROM `$tbl` WHERE `is_active` = 1 ORDER BY `sort_order` ASC, `name` ASC");
    if ($res) {
        while ($row = mysqli_fetch_assoc($res)) {
            $name = trim((string)($row['name'] ?? ''));
            if ($name !== '') {
                $banks[] = $name;
            }
        }
    }
    return !empty($banks) ? $banks : defaultIndianBankNames();
}

function getActiveBankItems(mysqli $link): array
{
    ensureBanksSchema($link);
    $tbl = defined('TBL_BANKS') ? tn('TBL_BANKS') : 'banks';
    $items = [];
    $res = @mysqli_query($link, "SELECT `id`, `name`, `sort_order` FROM `$tbl` WHERE `is_active` = 1 ORDER BY `sort_order` ASC, `name` ASC");
    if ($res) {
        while ($row = mysqli_fetch_assoc($res)) {
            $items[] = [
                'id' => (int)$row['id'],
                'name' => (string)$row['name'],
                'sort_order' => (int)$row['sort_order'],
            ];
        }
    }
    return $items;
}

function getAllBanks(mysqli $link): array
{
    ensureBanksSchema($link);
    $tbl = defined('TBL_BANKS') ? tn('TBL_BANKS') : 'banks';
    $rows = [];
    $res = @mysqli_query($link, "SELECT `id`, `name`, `is_active`, `sort_order`, `created_at`, `updated_at` FROM `$tbl` ORDER BY `is_active` DESC, `sort_order` ASC, `name` ASC");
    if ($res) {
        while ($row = mysqli_fetch_assoc($res)) {
            $rows[] = $row;
        }
    }
    return $rows;
}
