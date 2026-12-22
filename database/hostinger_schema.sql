-- ============================================================
-- CallNow CRM V5.00 — Hostinger-ready Database Schema
-- ============================================================
-- Safe to run multiple times (CREATE TABLE IF NOT EXISTS).
-- Uses INSERT IGNORE for seed data.
--
-- How to use:
--   1. Create a database in Hostinger hPanel
--   2. Open phpMyAdmin → select your database
--   3. Click Import → choose this file → Go
--
-- Or via MySQL CLI:
--   mysql -u USER -p DATABASE_NAME < database/hostinger_schema.sql
-- ============================================================
-- Server: MySQL 8 / MariaDB 10.4+ (Hostinger shared hosting)
-- ============================================================

SET FOREIGN_KEY_CHECKS=0;
SET SQL_MODE='NO_AUTO_VALUE_ON_ZERO';
SET NAMES utf8mb4;

-- ============================================================
-- 1. USERS
-- ============================================================
CREATE TABLE IF NOT EXISTS `users` (
  `ID` int(11) NOT NULL AUTO_INCREMENT,
  `NAME` varchar(100) NOT NULL,
  `MOBILE` varchar(15) NOT NULL,
  `EMAIL` varchar(255) DEFAULT NULL,
  `COMPANY_NAME` varchar(255) DEFAULT NULL,
  `COMPANY` varchar(100) DEFAULT NULL,
  `PACKAGE` varchar(100) DEFAULT '',
  `STATUS` enum('Active','Inactive','Suspended') DEFAULT 'Active',
  `JOIN_DATE` datetime DEFAULT current_timestamp(),
  `ROLE` varchar(50) DEFAULT 'Officer',
  `role_id` int(11) DEFAULT NULL,
  `TEAM_ID` int(11) DEFAULT NULL,
  `supervisor_id` int(11) DEFAULT NULL,
  `manager_id` int(11) DEFAULT NULL,
  `admin_id` int(11) DEFAULT NULL,
  `daily_calling_limit` int(11) NOT NULL DEFAULT 250,
  `monthly_disbursement_limit` decimal(15,2) NOT NULL DEFAULT 1500000.00,
  `PASSWORD` varchar(255) NOT NULL,
  `LOGIN_ID` varchar(100) NOT NULL,
  `session_epoch` int(11) NOT NULL DEFAULT 1,
  `LAST_LOGIN` datetime DEFAULT NULL,
  `CREATED_AT` datetime DEFAULT current_timestamp(),
  `UPDATED_AT` datetime DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  `profile_photo` varchar(255) DEFAULT NULL,
  `profile_picture_blob` mediumblob DEFAULT NULL,
  `profile_picture` longtext DEFAULT NULL,
  `current_calling_db` enum('temporary','main','leads') NOT NULL DEFAULT 'temporary',
  PRIMARY KEY (`ID`),
  UNIQUE KEY `LOGIN_ID` (`LOGIN_ID`),
  UNIQUE KEY `idx_email` (`EMAIL`),
  KEY `idx_role` (`ROLE`),
  KEY `idx_team` (`TEAM_ID`),
  KEY `idx_status` (`STATUS`),
  KEY `idx_company` (`COMPANY`),
  KEY `idx_mobile` (`MOBILE`),
  KEY `idx_team_role` (`TEAM_ID`,`ROLE`),
  KEY `fk_user_role` (`role_id`),
  KEY `idx_supervisor` (`supervisor_id`),
  KEY `idx_user_manager` (`manager_id`),
  KEY `idx_user_admin` (`admin_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

INSERT IGNORE INTO `users` (`NAME`, `MOBILE`, `EMAIL`, `COMPANY`, `STATUS`, `ROLE`, `role_id`, `PASSWORD`, `LOGIN_ID`)
VALUES ('System Administrator', '9999999999', 'admin@callnow.com', 'CallNow', 'Active', 'Super Admin', 1, '$2y$10$mp33ADcNyz9KvGqQfsiOpO40xynqmZ3tsruRcFhUJn7pULBeFnVZW', 'admin@callnow.com');

-- ============================================================
-- 2. ROLES
-- ============================================================
CREATE TABLE IF NOT EXISTS `roles` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `role_name` varchar(50) NOT NULL,
  `description` varchar(255) DEFAULT '',
  `is_system` tinyint(1) NOT NULL DEFAULT 0,
  `created_at` datetime DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  UNIQUE KEY `role_name` (`role_name`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

INSERT IGNORE INTO `roles` (`id`, `role_name`, `description`, `is_system`, `created_at`) VALUES
(1, 'Super Admin', 'Hidden system owner with full access', 1, NOW()),
(2, 'Admin',      'Full system access — all permissions.', 1, NOW()),
(3, 'Manager',    'Manages teams, users, leads, and data operations.', 1, NOW()),
(4, 'Supervisor', 'Oversees team leads and reports.', 1, NOW()),
(5, 'Officer',    'Basic lead management only.', 1, NOW()),
(6, 'Back Office', 'Processes logged-in loan cases and manages post-login documentation.', 1, NOW()),
(7, 'Connector', 'Files a connector works outside the company calling tree.', 1, NOW());

-- ============================================================
-- 3. PERMISSIONS
-- ============================================================
CREATE TABLE IF NOT EXISTS `permissions` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `permission_key` varchar(50) NOT NULL,
  `label` varchar(100) NOT NULL,
  `category` varchar(50) DEFAULT 'General',
  `description` text DEFAULT NULL,
  `is_system` tinyint(1) NOT NULL DEFAULT 0,
  `created_at` datetime DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  UNIQUE KEY `permission_key` (`permission_key`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

INSERT IGNORE INTO `permissions` (`permission_key`, `label`, `category`, `description`, `is_system`, `created_at`) VALUES
('manage_users',    'Manage Users',     'Administration', 'Create, edit and delete user accounts', 1, NOW()),
('manage_teams',    'Manage Teams',      'Administration', 'Create teams and assign members', 1, NOW()),
('manage_settings',     'Manage Settings',   'Administration', 'Access the Settings hub and permission manager', 1, NOW()),
('view_activity',       'View Activity Log', 'Administration', 'Access the audit / activity log', 1, NOW()),
('manage_database',     'Manage Database',   'Data', 'Edit, delete and transfer records in temporary & main databases', 1, NOW()),
('upload_data',         'Upload Data',       'Data', 'Import CSV files into the databases', 1, NOW()),
('export_data',         'Export Data',       'Data', 'Export database lists to CSV', 1, NOW()),
('assign_leads',        'Assign Leads',      'Leads', 'Assign leads / numbers to telecallers', 1, NOW()),
('manage_leads',        'Manage Leads',      'Leads', 'Create and edit leads', 1, NOW()),
('back_office_queue',   'Back Office Queue', 'Leads', 'Access the Back Office logged-in case queue and update case status', 1, NOW()),
('delete_leads',        'Delete Leads',      'Leads', 'Delete lead records', 1, NOW()),
('view_reports',        'View Reports',      'Reporting', 'Access call-performance reports', 1, NOW()),
('manage_api',          'Manage API Access', 'Administration', 'Configure mobile API settings and tokens', 1, NOW()),
('manage_super_admin',  'Manage Super Admin Panel', 'Administration', 'Access the super admin panel for limits, plans, and payment settings', 1, NOW());

-- ============================================================
-- 4. ROLE_PERMISSIONS
-- ============================================================
CREATE TABLE IF NOT EXISTS `role_permissions` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `role` varchar(50) NOT NULL,
  `permission_key` varchar(100) NOT NULL,
  `permission_value` tinyint(1) NOT NULL DEFAULT 1,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_role_perm` (`role`,`permission_key`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

INSERT IGNORE INTO `role_permissions` (`role`, `permission_key`, `permission_value`) VALUES
('Super Admin','manage_users',1),('Super Admin','manage_teams',1),('Super Admin','manage_settings',1),
('Super Admin','view_activity',1),('Super Admin','manage_database',1),('Super Admin','upload_data',1),
('Super Admin','export_data',1),('Super Admin','assign_leads',1),('Super Admin','manage_leads',1),
('Super Admin','delete_leads',1),('Super Admin','view_reports',1),('Super Admin','manage_api',1),
('Super Admin','manage_super_admin',1),
('Admin','manage_users',1),('Admin','manage_teams',1),('Admin','manage_settings',1),
('Admin','view_activity',1),('Admin','manage_database',1),('Admin','upload_data',1),
('Admin','export_data',1),('Admin','assign_leads',1),('Admin','manage_leads',1),
('Admin','delete_leads',1),('Admin','view_reports',1),('Admin','manage_api',1),
('Manager','manage_users',1),('Manager','manage_teams',1),('Manager','manage_settings',1),
('Manager','view_activity',1),('Manager','manage_database',1),('Manager','upload_data',1),
('Manager','export_data',1),('Manager','assign_leads',1),('Manager','manage_leads',1),
('Manager','delete_leads',1),('Manager','view_reports',1),('Manager','manage_api',1),
('Supervisor','manage_users',1),('Supervisor','manage_teams',1),('Supervisor','manage_settings',0),
('Supervisor','view_activity',1),('Supervisor','manage_database',0),('Supervisor','upload_data',0),
('Supervisor','export_data',1),('Supervisor','assign_leads',1),('Supervisor','manage_leads',1),
('Supervisor','delete_leads',0),('Supervisor','view_reports',1),
('Officer','manage_users',0),('Officer','manage_teams',0),('Officer','manage_settings',0),
('Officer','view_activity',0),('Officer','manage_database',0),('Officer','upload_data',0),
('Officer','export_data',0),('Officer','assign_leads',0),('Officer','manage_leads',1),
('Officer','delete_leads',0),('Officer','view_reports',1),
('Back Office','manage_leads',1),('Back Office','view_sales_leads',1),('Back Office','view_login_sheet',1),('Back Office','view_leads_reports',1),('Back Office','back_office_queue',1),('Back Office','view_reports',1),('Back Office','view_activity',1),
('Super Admin','back_office_queue',1),('Admin','back_office_queue',1);

-- ============================================================
-- 5. USER_PERMISSIONS
-- ============================================================
CREATE TABLE IF NOT EXISTS `user_permissions` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `user_id` int(11) NOT NULL,
  `permission_key` varchar(50) NOT NULL,
  `permission_value` tinyint(1) NOT NULL DEFAULT 0,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_user_perm` (`user_id`,`permission_key`),
  KEY `permission_key` (`permission_key`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE IF NOT EXISTS `back_office_manager_access` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `back_office_user_id` int(11) NOT NULL,
  `manager_user_id` int(11) NOT NULL,
  `assigned_by` int(11) DEFAULT NULL,
  `created_at` datetime NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_back_office_manager` (`back_office_user_id`,`manager_user_id`),
  KEY `idx_boma_manager` (`manager_user_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- ============================================================
-- 6. TEAMS
-- ============================================================
CREATE TABLE IF NOT EXISTS `teams` (
  `ID` int(11) NOT NULL AUTO_INCREMENT,
  `TEAM_NAME` varchar(255) DEFAULT NULL,
  `NAME` varchar(100) NOT NULL,
  `SUPERVISOR_ID` int(11) DEFAULT NULL,
  `MANAGER_ID` int(11) DEFAULT NULL,
  `admin_id` int(11) DEFAULT NULL,
  `DESCRIPTION` text DEFAULT NULL,
  `CREATED_AT` datetime DEFAULT current_timestamp(),
  `UPDATED_AT` datetime DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (`ID`),
  UNIQUE KEY `NAME` (`NAME`),
  KEY `idx_supervisor` (`SUPERVISOR_ID`),
  KEY `idx_manager` (`MANAGER_ID`),
  KEY `idx_team_admin` (`admin_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- ============================================================
-- 7. APP_SETTINGS
-- ============================================================
CREATE TABLE IF NOT EXISTS `app_settings` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `setting_key` varchar(100) NOT NULL,
  `setting_value` text DEFAULT NULL,
  `description` varchar(255) DEFAULT NULL,
  `updated_by` int(11) DEFAULT NULL,
  `updated_at` datetime DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (`id`),
  UNIQUE KEY `setting_key` (`setting_key`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

INSERT IGNORE INTO `app_settings` (`setting_key`, `setting_value`, `description`, `updated_at`) VALUES
('app_name',           'CallNow CRM',       'Application display name', NOW()),
('company_name',       '',                  'Default company name', NOW()),
('default_lead_status','LEAD',              'Default status for new leads', NOW()),
('default_lead_stage', 'Cold',              'Default stage for new leads', NOW()),
('pagination_size',    '50',                'Default records per page', NOW()),
('session_timeout',    '30',                'Session timeout in minutes', NOW()),
('enable_export',      '1',                 'Enable data export (1=yes, 0=no)', NOW()),
('timezone',           'Asia/Kolkata',      'System timezone', NOW()),
('rbac_cache_version', '1',                 'RBAC cache version (bumped on permission change)', NOW()),
('rbac_initialized',   '1',                 'RBAC system initialized flag', NOW());

-- ============================================================
-- 8. MAIN_DATABASE
-- ============================================================
CREATE TABLE IF NOT EXISTS `main_database` (
  `ID` int(11) NOT NULL AUTO_INCREMENT,
  `ADDED_BY` int(11) DEFAULT NULL,
  `MAINDATABASE_UPLOAD_DATETIME` datetime DEFAULT current_timestamp(),
  `MAINDATABASE_CALL_DIAL_TIME` datetime DEFAULT NULL,
  `CALL_COUNT` int(11) DEFAULT 0,
  `MAINDATABASE_NAME` varchar(100) NOT NULL DEFAULT '',
  `MAINDATABASE_MOBILE` varchar(15) NOT NULL DEFAULT '',
  `MAINDATABASE_COMPANY` varchar(100) DEFAULT '',
  `MAINDATABASE_PACKAGE` varchar(100) DEFAULT '',
  `MAINDATABASE_OTHER_INFO` text DEFAULT NULL,
  `MAINDATABASE_CALL_DIALED_STATUS` varchar(50) DEFAULT 'Not Called',
  `MAINDATABASE_CALL_DIALED_USER` int(11) DEFAULT NULL,
  `BATCH_ASSIGNED_AT` datetime DEFAULT NULL,
  `LAST_CONNECTED_PERIOD` datetime DEFAULT NULL,
  `CALL_BY` int(11) DEFAULT NULL,
  `LAST_DIALED_DATE_TIME` datetime DEFAULT NULL,
  `CLEAN_MOBILE` varchar(10) GENERATED ALWAYS AS (RIGHT(REGEXP_REPLACE(`MAINDATABASE_MOBILE`, '[^0-9]', ''), 10)) VIRTUAL,
  PRIMARY KEY (`ID`),
  UNIQUE KEY `idx_mobile` (`MAINDATABASE_MOBILE`),
  KEY `idx_status` (`MAINDATABASE_CALL_DIALED_STATUS`),
  KEY `idx_call_by` (`CALL_BY`),
  KEY `idx_added_by` (`ADDED_BY`),
  KEY `idx_called_at` (`MAINDATABASE_CALL_DIAL_TIME`),
  KEY `idx_upload_dt` (`MAINDATABASE_UPLOAD_DATETIME`),
  KEY `idx_main_concurrency_batch` (`MAINDATABASE_CALL_DIALED_STATUS`, `BATCH_ASSIGNED_AT`, `LAST_DIALED_DATE_TIME`, `ID`),
  KEY `idx_main_clean_mobile` (`CLEAN_MOBILE`),
  KEY `idx_main_p0_alloc_v2` (`LAST_DIALED_DATE_TIME`, `MAINDATABASE_CALL_DIALED_STATUS`, `BATCH_ASSIGNED_AT`, `ID`),
  KEY `idx_main_p2_alloc_v2` (`MAINDATABASE_CALL_DIALED_STATUS`, `LAST_CONNECTED_PERIOD`, `LAST_DIALED_DATE_TIME`, `BATCH_ASSIGNED_AT`, `CALL_COUNT`),
  KEY `idx_main_waterfall_p0` (`MAINDATABASE_CALL_DIALED_STATUS`, `CALL_COUNT`, `MAINDATABASE_UPLOAD_DATETIME`),
  KEY `idx_main_waterfall_p2` (`CALL_COUNT`, `LAST_DIALED_DATE_TIME`, `MAINDATABASE_CALL_DIALED_STATUS`),
  FULLTEXT KEY `idx_search` (`MAINDATABASE_NAME`,`MAINDATABASE_MOBILE`,`MAINDATABASE_COMPANY`,`MAINDATABASE_OTHER_INFO`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- ============================================================
-- 9. MAIN_DATABASE_ARCHIVE
-- ============================================================
CREATE TABLE IF NOT EXISTS `main_database_archive` LIKE `main_database`;

-- ============================================================
-- 10. TEMPORARY_DATABASE
-- ============================================================
CREATE TABLE IF NOT EXISTS `temporary_database` (
  `ID` int(11) NOT NULL AUTO_INCREMENT,
  `CUST_NAME` varchar(100) NOT NULL DEFAULT '',
  `CUST_MOBILE` varchar(15) NOT NULL DEFAULT '',
  `CUST_COMPANY` varchar(100) DEFAULT '',
  `CUST_PACKAGE` varchar(100) DEFAULT '',
  `CUST_OTHER_INFO` text DEFAULT NULL,
  `CALL_DIALED_STATUS` varchar(50) DEFAULT 'Not Called',
  `CALL_DIALED_TELECALLER` int(11) DEFAULT NULL,
  `BATCH_ASSIGNED_AT` datetime DEFAULT NULL,
  `LAST_DIALED_DATE_TIME` datetime DEFAULT NULL,
  `LAST_CONNECTED_PERIOD` datetime DEFAULT NULL,
  `TEMP_UPLOAD_DATETIME` datetime DEFAULT current_timestamp(),
  `TEMP_LAST_CALLED_AT` datetime DEFAULT NULL,
  `CALL_COUNT` int(11) NOT NULL DEFAULT 0,
  `CLEAN_MOBILE` varchar(10) GENERATED ALWAYS AS (RIGHT(REGEXP_REPLACE(`CUST_MOBILE`, '[^0-9]', ''), 10)) VIRTUAL,
  PRIMARY KEY (`ID`),
  KEY `idx_staging_mobile` (`CUST_MOBILE`),
  KEY `idx_telecaller` (`CALL_DIALED_TELECALLER`),
  KEY `idx_last_dialed` (`LAST_DIALED_DATE_TIME`),
  KEY `idx_temp_status` (`CALL_DIALED_STATUS`),
  KEY `idx_temp_upload_dt` (`TEMP_UPLOAD_DATETIME`),
  KEY `idx_temp_concurrency_batch` (`CALL_DIALED_STATUS`, `BATCH_ASSIGNED_AT`, `LAST_DIALED_DATE_TIME`, `ID`),
  KEY `idx_temp_clean_mobile` (`CLEAN_MOBILE`),
  KEY `idx_temp_p0_alloc_v2` (`LAST_DIALED_DATE_TIME`, `CALL_DIALED_STATUS`, `BATCH_ASSIGNED_AT`, `ID`),
  KEY `idx_temp_waterfall_p0` (`CALL_DIALED_STATUS`, `CALL_COUNT`, `TEMP_UPLOAD_DATETIME`),
  KEY `idx_temp_waterfall_p2` (`CALL_COUNT`, `LAST_DIALED_DATE_TIME`, `CALL_DIALED_STATUS`),
  FULLTEXT KEY `idx_search` (`CUST_NAME`,`CUST_MOBILE`,`CUST_COMPANY`,`CUST_OTHER_INFO`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- ============================================================
-- 11. LEADS_TABLE
-- ============================================================
CREATE TABLE IF NOT EXISTS `leads_table` (
  `ID` int(11) DEFAULT NULL,
  `NAME` varchar(255) DEFAULT NULL,
  `MOBILE` varchar(15) DEFAULT NULL,
  `COMPANY_NAME` varchar(255) DEFAULT NULL,
  `OTHER_INFO` text DEFAULT NULL,
  `NOTE` text DEFAULT NULL,
  `lead_id` int(11) NOT NULL AUTO_INCREMENT,
  `cust_id` int(11) DEFAULT NULL,
  `assigned_to` int(11) DEFAULT NULL,
  `assigned_by` int(11) DEFAULT NULL,
  `lead_status` enum('New','In_Progress','Follow_Up','Converted','Lost') DEFAULT 'New',
  `lead_stage` enum('Hot','Warm','Cold') DEFAULT 'Cold',
  `priority` enum('High','Medium','Low') DEFAULT 'Medium',
  `created_by` int(11) DEFAULT NULL,
  `created_at` datetime DEFAULT current_timestamp(),
  `updated_at` datetime DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  `updated_by` int(11) DEFAULT NULL,
  `login_date` date DEFAULT NULL,
  `net_salary` varchar(50) DEFAULT NULL,
  `salary_account` varchar(100) DEFAULT NULL,
  `bank_name` varchar(100) DEFAULT NULL,
  `loan_amount` varchar(50) DEFAULT NULL,
  `loan_tenure` varchar(50) DEFAULT NULL,
  `promo_code` varchar(100) DEFAULT NULL,
  `login_bank_name` varchar(100) DEFAULT NULL,
  `lead_status_new` enum('LEAD','FOLLOWUP','INTERNAL_UNDERWRITING','LOGIN','BANK_UNDERWRITING','SANCTIONED','DISBURSED','REJECT') NOT NULL DEFAULT 'LEAD',
  `lead_stage_new` ENUM('NEW','FOLLOWUP','DOC_PICKUP','REWORK','REJECT') NOT NULL DEFAULT 'NEW',
  `login_case_status` ENUM('LOGIN_QUEUE','REWORK','LOGIN','HOLD','PENDING','BANK_UNDERWRITING','SANCTIONED','DISBURSED','REJECT') NULL DEFAULT NULL,
  `rework_flag` TINYINT(1) NOT NULL DEFAULT 0,
  `rework_stage` ENUM('','INTERNAL','BANK') NULL DEFAULT NULL,
  `login_status` ENUM('','PENDING','SUCCESS','REWORK_PENDING','REJECTED') NULL DEFAULT NULL,
  `forwarded_flag` TINYINT(1) NOT NULL DEFAULT 0,
  `sent_backward_flag` TINYINT(1) NOT NULL DEFAULT 0,
  `parent_lead_id` INT(11) DEFAULT NULL,
  `team_id` INT(11) DEFAULT NULL,
  `login_mode` ENUM('','ONLINE','MAIL','EXPRESS','PHYSICALLY') NULL DEFAULT NULL,
  `loan_type` varchar(100) DEFAULT NULL,
  `loan_app_no` varchar(100) DEFAULT NULL,
  `login_location` varchar(100) DEFAULT NULL,
  `bank_rm_name` varchar(100) DEFAULT NULL,
  `bt_details` text DEFAULT NULL,
  `dsa_name` varchar(100) DEFAULT NULL,
  `next_followup_at` datetime DEFAULT NULL,
  `followup_count` int(11) DEFAULT 0,
  `last_contacted_at` datetime DEFAULT NULL,
  `remarks` text DEFAULT NULL,
  `connector_user_id` int(11) DEFAULT NULL,
  `connector_payout_percent` decimal(5,2) DEFAULT NULL,
  `converted_at` datetime DEFAULT NULL,
  `pushed_to_login_at` datetime DEFAULT NULL,
  `pushed_to_login_by` int(11) DEFAULT NULL,
  `locked_at` datetime DEFAULT NULL,
  `locked_by` int(11) DEFAULT NULL,
  `other_info_2` varchar(255) DEFAULT NULL,
  `back_office_user_id` int(11) DEFAULT NULL,
  `rework_reason` text DEFAULT NULL,
  `rework_count` int(11) NOT NULL DEFAULT 0,
  `is_locked_final` tinyint(1) NOT NULL DEFAULT 0,
  `stage_dates` longtext DEFAULT NULL,
  `custom_fields_json` longtext DEFAULT NULL,
  PRIMARY KEY (`lead_id`),
  UNIQUE KEY `idx_id` (`ID`),
  KEY `idx_cust_id` (`cust_id`),
  KEY `idx_assigned_by` (`assigned_by`),
  KEY `idx_lead_status` (`lead_status`),
  KEY `idx_lead_stage` (`lead_stage`),
  KEY `idx_priority` (`priority`),
  KEY `idx_next_followup` (`next_followup_at`),
  KEY `idx_created_at` (`created_at`),
  KEY `idx_assigned_status` (`assigned_to`,`lead_status`),
  KEY `created_by` (`created_by`),
  KEY `updated_by` (`updated_by`),
  KEY `idx_login_date` (`login_date`),
  KEY `idx_lead_status_new` (`lead_status_new`),
  KEY `idx_login_bank_name` (`login_bank_name`),
  KEY `idx_loan_type` (`loan_type`),
  KEY `idx_team_id` (`team_id`),
  KEY `idx_parent_lead` (`parent_lead_id`),
  FULLTEXT KEY `idx_remarks` (`remarks`),
  KEY `idx_lead_stage_new` (`lead_stage_new`),
  KEY `idx_login_case_status` (`login_case_status`),
  KEY `idx_is_locked_final` (`is_locked_final`),
  KEY `idx_leads_mobile` (`MOBILE`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE IF NOT EXISTS `lead_custom_columns` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `column_key` varchar(64) NOT NULL,
  `display_label` varchar(100) NOT NULL,
  `field_type` varchar(32) NOT NULL DEFAULT 'text',
  `options_json` text DEFAULT NULL,
  `is_system` tinyint(1) NOT NULL DEFAULT 0,
  `is_visible` tinyint(1) NOT NULL DEFAULT 1,
  `show_in_sheet` tinyint(1) NOT NULL DEFAULT 1,
  `show_in_form` tinyint(1) NOT NULL DEFAULT 1,
  `is_required` tinyint(1) NOT NULL DEFAULT 0,
  `editable_group` varchar(20) NOT NULL DEFAULT 'all',
  `sort_order` int(11) NOT NULL DEFAULT 0,
  `created_at` datetime DEFAULT current_timestamp(),
  `updated_at` datetime DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  `required_stages` varchar(1000) NOT NULL DEFAULT '',
  PRIMARY KEY (`id`),
  UNIQUE KEY `uniq_column_key` (`column_key`),
  KEY `idx_sort_order` (`sort_order`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE IF NOT EXISTS `lead_dropdown_options` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `dropdown_key` varchar(50) NOT NULL,
  `option_value` varchar(100) NOT NULL,
  `display_label` varchar(100) NOT NULL,
  `sort_order` int(11) NOT NULL DEFAULT 0,
  `is_active` tinyint(1) NOT NULL DEFAULT 1,
  `is_system` tinyint(1) NOT NULL DEFAULT 0,
  `created_at` datetime DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  UNIQUE KEY `uniq_dropdown_val` (`dropdown_key`,`option_value`),
  KEY `idx_dropdown_sort` (`dropdown_key`,`sort_order`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE IF NOT EXISTS `lead_pipeline_stages` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `board` varchar(20) NOT NULL,
  `stage_key` varchar(50) NOT NULL,
  `display_label` varchar(100) NOT NULL,
  `color_hex` varchar(20) NOT NULL DEFAULT '#64748B',
  `badge_class` varchar(80) NOT NULL DEFAULT 'bg-secondary',
  `icon` varchar(80) NOT NULL DEFAULT 'bi-circle',
  `description` varchar(255) NOT NULL DEFAULT '',
  `sort_order` int(11) NOT NULL DEFAULT 0,
  `is_active` tinyint(1) NOT NULL DEFAULT 1,
  `updated_at` datetime DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (`id`),
  UNIQUE KEY `uniq_board_stage` (`board`,`stage_key`),
  KEY `idx_board_sort` (`board`,`sort_order`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- ============================================================
-- 12. LEAD_NOTES
-- ============================================================
CREATE TABLE IF NOT EXISTS `lead_notes` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `lead_id` int(11) NOT NULL,
  `user_id` int(11) DEFAULT NULL,
  `note` text NOT NULL,
  `created_at` datetime DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  KEY `idx_lead_id` (`lead_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- ============================================================
-- 13. LEAD_FOLLOWUPS
-- ============================================================
CREATE TABLE IF NOT EXISTS `lead_followups` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `lead_id` int(11) DEFAULT NULL,
  `client_contact_id` int(11) DEFAULT NULL,
  `contact_source` varchar(10) NOT NULL DEFAULT 'MAIN',
  `source_call_id` int(11) DEFAULT NULL,
  `user_id` int(11) DEFAULT NULL,
  `followup_at` datetime NOT NULL,
  `note` text DEFAULT NULL,
  `status` enum('OPEN','DONE','CANCELLED') NOT NULL DEFAULT 'OPEN',
  `completed_at` datetime DEFAULT NULL,
  `completed_by` int(11) DEFAULT NULL,
  `created_at` datetime DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  KEY `idx_lead_id` (`lead_id`),
  KEY `idx_followup_contact` (`client_contact_id`),
  KEY `idx_followup_source_call` (`source_call_id`),
  KEY `idx_followup_at` (`followup_at`),
  KEY `idx_status` (`status`),
  KEY `idx_followups_user_status_due` (`user_id`, `status`, `followup_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- ============================================================
-- 14. LEAD_ASSIGNMENTS
-- ============================================================
CREATE TABLE IF NOT EXISTS `lead_assignments` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `lead_id` int(11) NOT NULL,
  `from_user_id` int(11) DEFAULT NULL,
  `to_user_id` int(11) DEFAULT NULL,
  `from_team_id` int(11) DEFAULT NULL,
  `to_team_id` int(11) DEFAULT NULL,
  `reason` text DEFAULT NULL,
  `created_at` datetime DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  KEY `idx_lead_id` (`lead_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- ============================================================
-- 15. ACTIVITY_LOG
-- ============================================================
CREATE TABLE IF NOT EXISTS `activity_log` (
  `ID` int(11) DEFAULT NULL,
  `LOG_ID` int(11) NOT NULL AUTO_INCREMENT,
  `USER_ID` int(11) NOT NULL,
  `actor_name` varchar(150) DEFAULT NULL,
  `ACTION_TYPE` varchar(50) NOT NULL,
  `ACTION_DETAILS` text DEFAULT NULL,
  `AFFECTED_IDS` varchar(500) DEFAULT NULL,
  `TARGET_TABLE` varchar(100) DEFAULT NULL,
  `LOG_TIME` datetime DEFAULT current_timestamp(),
  `IP_ADDRESS` varchar(45) DEFAULT NULL,
  `USER_AGENT` varchar(500) DEFAULT NULL,
  `CREATED_AT` datetime DEFAULT current_timestamp(),
  PRIMARY KEY (`LOG_ID`),
  KEY `idx_user_id` (`USER_ID`),
  KEY `idx_action_type` (`ACTION_TYPE`),
  KEY `idx_target_table` (`TARGET_TABLE`),
  KEY `idx_log_time` (`LOG_TIME`),
  KEY `idx_affected_ids` (`AFFECTED_IDS`(255)),
  KEY `idx_user_time` (`USER_ID`,`LOG_TIME`),
  CONSTRAINT `activity_log_ibfk_1` FOREIGN KEY (`USER_ID`) REFERENCES `users` (`ID`) ON DELETE RESTRICT ON UPDATE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- ============================================================
-- 16. CALL_LOGS
-- ============================================================
CREATE TABLE IF NOT EXISTS `call_logs` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `record_id` int(11) NOT NULL,
  `lead_id` int(11) DEFAULT NULL,
  `client_contact_id` int(11) DEFAULT NULL,
  `source` enum('TEMP','MAIN','LEADS') NOT NULL DEFAULT 'MAIN',
  `user_id` int(11) NOT NULL,
  `call_status` varchar(50) NOT NULL DEFAULT 'Connected',
  `call_duration` int(11) NOT NULL DEFAULT 0,
  `total_duration` int(11) DEFAULT NULL,
  `timing_classification` varchar(30) DEFAULT NULL,
  `notes` text DEFAULT NULL,
  `metadata` longtext DEFAULT NULL,
  `next_followup` datetime DEFAULT NULL,
  `recording_url` varchar(500) DEFAULT NULL,
  `sim_slot` varchar(50) DEFAULT NULL,
  `call_time` datetime DEFAULT NULL,
  `dial_time` datetime DEFAULT NULL,
  `call_end_time` datetime DEFAULT NULL,
  `client_call_id` varchar(128) DEFAULT NULL,
  `request_hash` char(64) DEFAULT NULL,
  `created_at` datetime DEFAULT current_timestamp(),
  `updated_at` datetime DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (`id`),
  UNIQUE KEY `uniq_user_client_call` (`user_id`,`client_call_id`),
  KEY `idx_record` (`record_id`,`source`),
  KEY `idx_call_lead` (`lead_id`),
  KEY `idx_call_contact` (`client_contact_id`),
  KEY `idx_created_at` (`created_at`),
  KEY `idx_logs_user_daily` (`user_id`,`created_at`,`call_duration`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- ============================================================
-- 17. USER_PAGE_FILTERS
-- ============================================================
CREATE TABLE IF NOT EXISTS `user_page_filters` (
  `preference_id` int(11) NOT NULL AUTO_INCREMENT,
  `user_id` int(11) NOT NULL,
  `page_key` varchar(100) NOT NULL,
  `filter_json` longtext NOT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (`preference_id`),
  UNIQUE KEY `uniq_user_page` (`user_id`,`page_key`),
  KEY `idx_page_key` (`page_key`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ============================================================
-- 18. API_SETTINGS
-- ============================================================
CREATE TABLE IF NOT EXISTS `api_settings` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `setting_key` varchar(100) NOT NULL,
  `setting_value` text DEFAULT NULL,
  `description` varchar(255) DEFAULT NULL,
  `updated_at` datetime DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (`id`),
  UNIQUE KEY `setting_key` (`setting_key`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT IGNORE INTO `api_settings` (`setting_key`, `setting_value`, `description`, `updated_at`) VALUES
('api_enabled',            '1', 'Enable/disable mobile API access globally', NOW()),
('rate_limit_per_minute',  '60', 'Requests per minute per user (0 = unlimited)', NOW()),
('rate_limit_per_hour',    '1000', 'Requests per hour per user (0 = unlimited)', NOW()),
('token_expiry_days',      '90', 'Default token expiry in days (0 = never)', NOW()),
('allowed_databases',      '["temporary","leads"]', 'JSON array of allowed database types', NOW()),
('require_team_assignment','1', 'Require team assignment for database access', NOW()),
('log_requests',           '1', 'Log all API requests for audit', NOW());

-- ============================================================
-- 19. API_TOKENS
-- ============================================================
CREATE TABLE IF NOT EXISTS `api_tokens` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `user_id` int(11) NOT NULL,
  `token` varchar(128) NOT NULL,
  `name` varchar(100) DEFAULT 'Mobile App',
  `expires_at` datetime DEFAULT NULL,
  `is_active` tinyint(1) NOT NULL DEFAULT 1,
  `last_used_at` datetime DEFAULT NULL,
  `created_at` datetime DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  UNIQUE KEY `token` (`token`),
  KEY `idx_user_id` (`user_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ============================================================
-- 20. API_DATABASE_ASSIGNMENTS
-- ============================================================
CREATE TABLE IF NOT EXISTS `api_database_assignments` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `user_id` int(11) NOT NULL,
  `database_type` enum('temporary','main','leads') NOT NULL,
  `team_id` int(11) DEFAULT NULL,
  `assigned_by` int(11) DEFAULT NULL,
  `is_active` tinyint(1) NOT NULL DEFAULT 1,
  `assigned_at` datetime DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_user_db` (`user_id`,`database_type`,`team_id`),
  KEY `idx_user_id` (`user_id`),
  KEY `idx_team_id` (`team_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ============================================================
-- 21. API_ACCESS_LOGS
-- ============================================================
CREATE TABLE IF NOT EXISTS `api_access_logs` (
  `id` bigint(20) NOT NULL AUTO_INCREMENT,
  `token_id` int(11) DEFAULT NULL,
  `user_id` int(11) DEFAULT NULL,
  `endpoint` varchar(255) NOT NULL,
  `method` varchar(10) NOT NULL,
  `ip_address` varchar(45) DEFAULT NULL,
  `user_agent` text DEFAULT NULL,
  `response_code` int(11) DEFAULT NULL,
  `execution_time_ms` int(11) DEFAULT NULL,
  `created_at` datetime DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  KEY `idx_token_id` (`token_id`),
  KEY `idx_user_id` (`user_id`),
  KEY `idx_created_at` (`created_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ============================================================
-- 22. SUPER_ADMIN_PLANS
-- ============================================================
CREATE TABLE IF NOT EXISTS `super_admin_plans` (
  `id` INT(11) NOT NULL AUTO_INCREMENT,
  `plan_name` VARCHAR(100) NOT NULL,
  `plan_slug` VARCHAR(100) NOT NULL,
  `max_users` INT(11) NOT NULL DEFAULT 10,
  `max_api_tokens` INT(11) NOT NULL DEFAULT 5,
  `max_api_calls_per_minute` INT(11) NOT NULL DEFAULT 60,
  `max_api_calls_per_hour` INT(11) NOT NULL DEFAULT 1000,
  `max_db_records` INT(11) NOT NULL DEFAULT 50000,
  `max_storage_mb` INT(11) NOT NULL DEFAULT 500,
  `price_monthly` DECIMAL(10,2) DEFAULT NULL,
  `price_yearly` DECIMAL(10,2) DEFAULT NULL,
  `validity_days` INT(11) NOT NULL DEFAULT 30,
  `is_active` TINYINT(1) NOT NULL DEFAULT 1,
  `is_default` TINYINT(1) NOT NULL DEFAULT 0,
  `created_at` DATETIME DEFAULT CURRENT_TIMESTAMP,
  `updated_at` DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uniq_plan_slug` (`plan_slug`),
  KEY `idx_is_active` (`is_active`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

INSERT IGNORE INTO `super_admin_plans` (`id`, `plan_name`, `plan_slug`, `max_users`, `max_api_tokens`, `max_api_calls_per_minute`, `max_api_calls_per_hour`, `max_db_records`, `max_storage_mb`, `price_monthly`, `price_yearly`, `validity_days`, `is_active`, `is_default`) VALUES
(1, 'Trial',    'trial',    10,  5,   60,  1000,  50000,   500,   0.00,     0.00,      30, 1, 1),
(2, 'Starter',  'starter',  25,  10,  120, 3000,  150000,  1500,  3000.00,  36000.00,  30, 1, 0),
(3, 'Growth',   'growth',   100, 30,  240, 8000,  500000,  5000,  6000.00,  72000.00,  30, 1, 0),
(4, 'Business', 'business', 500, 100, 600, 20000, 2000000, 20000, 10000.00, 120000.00, 30, 1, 0);

-- ============================================================
-- 23. SUPER_ADMIN_ACCOUNT
-- ============================================================
CREATE TABLE IF NOT EXISTS `super_admin_account` (
  `id` INT(11) NOT NULL AUTO_INCREMENT,
  `current_plan_id` INT(11) DEFAULT NULL,
  `company_name` VARCHAR(255) DEFAULT NULL,
  `billing_email` VARCHAR(255) DEFAULT NULL,
  `payment_status` ENUM('trial','active','overdue','cancelled') NOT NULL DEFAULT 'trial',
  `current_period_ends_at` DATETIME DEFAULT NULL,
  `trial_ends_at` DATETIME DEFAULT NULL,
  `created_at` DATETIME DEFAULT CURRENT_TIMESTAMP,
  `updated_at` DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_plan_id` (`current_plan_id`),
  KEY `idx_payment_status` (`payment_status`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

INSERT IGNORE INTO `super_admin_account` (`id`, `current_plan_id`, `company_name`, `payment_status`, `trial_ends_at`) VALUES
(1, 1, '', 'trial', DATE_ADD(NOW(), INTERVAL 30 DAY));

-- ============================================================
-- 24. SUPER_ADMIN_LIMIT_LOGS
-- ============================================================
CREATE TABLE IF NOT EXISTS `super_admin_limit_logs` (
  `id` INT(11) NOT NULL AUTO_INCREMENT,
  `limit_type` ENUM('users','api_tokens','api_calls','storage','access') NOT NULL,
  `action` VARCHAR(100) NOT NULL,
  `requested_value` VARCHAR(255) DEFAULT NULL,
  `allowed_value` VARCHAR(255) DEFAULT NULL,
  `current_usage` VARCHAR(255) DEFAULT NULL,
  `user_id` INT(11) DEFAULT NULL,
  `ip_address` VARCHAR(45) DEFAULT NULL,
  `created_at` DATETIME DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_limit_type` (`limit_type`),
  KEY `idx_user_id` (`user_id`),
  KEY `idx_created_at` (`created_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- ============================================================
-- 26. PASSWORD RESET TOKENS
-- ============================================================
CREATE TABLE IF NOT EXISTS `password_reset_tokens` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `user_id` int(11) NOT NULL,
  `token_hash` char(64) NOT NULL,
  `expires_at` datetime NOT NULL,
  `used_at` datetime DEFAULT NULL,
  `created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `idx_token_hash` (`token_hash`),
  KEY `idx_reset_user` (`user_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ============================================================
-- 27. CONTACT LEAD CONVERSIONS
-- ============================================================
CREATE TABLE IF NOT EXISTS `contact_lead_conversions` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `client_contact_id` int(11) NOT NULL,
  `contact_source` enum('MAIN','TEMP') NOT NULL DEFAULT 'MAIN',
  `lead_id` int(11) NOT NULL,
  `converted_by` int(11) NOT NULL,
  `source_call_id` int(11) DEFAULT NULL,
  `conversion_date` datetime NOT NULL,
  `loan_type` varchar(100) DEFAULT NULL,
  `loan_amount` varchar(50) DEFAULT NULL,
  `notes` text DEFAULT NULL,
  `created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_conv_contact` (`client_contact_id`),
  KEY `idx_conv_lead` (`lead_id`),
  KEY `idx_conv_user` (`converted_by`),
  KEY `idx_conv_date` (`conversion_date`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ============================================================
-- 28. REPORTING TARGETS
-- ============================================================
CREATE TABLE IF NOT EXISTS `reporting_targets` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `role` varchar(50) NOT NULL DEFAULT 'Officer',
  `daily_call_target` int(11) NOT NULL DEFAULT 100,
  `daily_connected_target` int(11) NOT NULL DEFAULT 30,
  `daily_talk_time_minutes` int(11) NOT NULL DEFAULT 120,
  `daily_lead_target` int(11) NOT NULL DEFAULT 3,
  `min_connect_rate_pct` decimal(5,2) NOT NULL DEFAULT 25.00,
  `max_overdue_followups` int(11) NOT NULL DEFAULT 5,
  `created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uniq_target_role` (`role`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT IGNORE INTO `reporting_targets` (`role`, `daily_call_target`, `daily_connected_target`, `daily_talk_time_minutes`, `daily_lead_target`, `min_connect_rate_pct`, `max_overdue_followups`)
VALUES
  ('Officer', 100, 30, 120, 3, 25.00, 5),
  ('Supervisor', 400, 120, 480, 12, 25.00, 15),
  ('Manager', 600, 180, 720, 18, 25.00, 20),
  ('Admin', 1000, 300, 1200, 30, 25.00, 30);

-- ============================================================
-- 29. LOGIN ATTEMPTS (BRUTE FORCE RATE LIMITING)
-- ============================================================
CREATE TABLE IF NOT EXISTS `login_attempts` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `ip_address` varchar(45) NOT NULL,
  `action_type` varchar(32) NOT NULL,
  `identifier` varchar(150) NOT NULL DEFAULT '',
  `attempted_at` int(11) NOT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_lookup` (`ip_address`, `action_type`, `attempted_at`),
  KEY `idx_identifier` (`identifier`, `action_type`, `attempted_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- ============================================================
-- 30. DND REGISTRY (PERMANENT DO-NOT-DISTURB)
-- ============================================================
CREATE TABLE IF NOT EXISTS `dnd_registry` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `phone_number` varchar(10) NOT NULL,
  `reason` varchar(255) DEFAULT 'Customer Requested DND',
  `source` varchar(50) DEFAULT 'CALL_RESULT',
  `created_by` int(11) DEFAULT NULL,
  `created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uniq_dnd_phone` (`phone_number`),
  KEY `idx_dnd_created` (`created_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- ============================================================
-- 31. TELECALLER ENGAGEMENT (XP, LEVELS, STREAKS & DAILY ROLLUPS)
-- ============================================================
CREATE TABLE IF NOT EXISTS `telecaller_engagement` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `user_id` int(11) NOT NULL,
  `record_type` enum('daily','xp') NOT NULL,
  `event_date` date NOT NULL,
  `calls_dialed` int(11) DEFAULT 0,
  `connected_calls` int(11) DEFAULT 0,
  `talk_time_seconds` int(11) DEFAULT 0,
  `daily_target` int(11) DEFAULT 0,
  `xp_earned` int(11) DEFAULT 0,
  `total_xp` int(11) DEFAULT 0,
  `level` int(11) DEFAULT 1,
  `streak_count` int(11) DEFAULT 0,
  `notes` varchar(255) DEFAULT NULL,
  `created_at` datetime NOT NULL,
  `updated_at` datetime NOT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_user_date` (`user_id`, `event_date`),
  KEY `idx_user_type_date` (`user_id`, `record_type`, `event_date`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ============================================================
-- 34. LEAD_BATCHES (LEAD DISTRIBUTION ENGINE)
-- ============================================================
CREATE TABLE IF NOT EXISTS `lead_batches` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `batch_uuid` varchar(64) NOT NULL,
  `claim_request_id` varchar(64) NOT NULL,
  `company_code` varchar(50) NOT NULL DEFAULT 'default',
  `telecaller_id` int(11) NOT NULL,
  `device_id` varchar(100) NOT NULL,
  `session_epoch` int(11) NOT NULL DEFAULT 1,
  `allocated_count` int(11) NOT NULL DEFAULT 0,
  `lease_duration_seconds` int(11) NOT NULL DEFAULT 1200,
  `expires_at` datetime NOT NULL,
  `status` enum('ACTIVE','EXPIRED','RELEASED','COMPLETED') NOT NULL DEFAULT 'ACTIVE',
  `request_params_json` text DEFAULT NULL,
  `request_hash` char(64) DEFAULT NULL,
  `created_at` datetime NOT NULL DEFAULT current_timestamp(),
  `updated_at` datetime NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (`id`),
  UNIQUE KEY `uniq_batch_uuid` (`batch_uuid`),
  UNIQUE KEY `uniq_claim_request` (`company_code`, `telecaller_id`, `claim_request_id`),
  KEY `idx_batch_caller_status` (`telecaller_id`, `status`, `expires_at`),
  KEY `idx_batch_expiry` (`expires_at`, `status`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- ============================================================
-- 35. LEAD_RESERVATIONS (LEAD DISTRIBUTION ENGINE)
-- ============================================================
CREATE TABLE IF NOT EXISTS `lead_reservations` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `batch_id` int(11) NOT NULL,
  `batch_uuid` varchar(64) NOT NULL,
  `reservation_token` varchar(64) NOT NULL,
  `call_lock_token` varchar(64) DEFAULT NULL,
  `company_code` varchar(50) NOT NULL DEFAULT 'default',
  `telecaller_id` int(11) NOT NULL,
  `device_id` varchar(100) NOT NULL,
  `session_epoch` int(11) NOT NULL DEFAULT 1,
  `source` enum('TEMP','MAIN') NOT NULL,
  `lead_id` int(11) NOT NULL,
  `phone_number_10` varchar(15) NOT NULL,
  `priority_tier` enum('P0','P1','P2','P3') NOT NULL,
  `followup_id` int(11) DEFAULT NULL,
  `state` enum('RESERVED','DIALING','COMPLETED','EXPIRED','RELEASED','SKIPPED') NOT NULL DEFAULT 'RESERVED',
  `reserved_at` datetime NOT NULL DEFAULT current_timestamp(),
  `dialing_started_at` datetime DEFAULT NULL,
  `last_heartbeat_at` datetime DEFAULT NULL,
  `expires_at` datetime NOT NULL,
  `completed_at` datetime DEFAULT NULL,
  `call_log_id` int(11) DEFAULT NULL,
  `client_call_id` varchar(128) DEFAULT NULL,
  `reconciliation_needed` tinyint(1) NOT NULL DEFAULT 0,
  `active_phone_key` varchar(30) GENERATED ALWAYS AS (
    CASE WHEN `state` IN ('RESERVED', 'DIALING') THEN `phone_number_10` ELSE NULL END
  ) VIRTUAL,
  `active_lead_key` varchar(32) GENERATED ALWAYS AS (
    CASE WHEN `state` IN ('RESERVED', 'DIALING') THEN CONCAT(`source`, ':', `lead_id`) ELSE NULL END
  ) VIRTUAL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uniq_reservation_token` (`reservation_token`),
  UNIQUE KEY `uniq_call_lock_token` (`call_lock_token`),
  UNIQUE KEY `uniq_active_phone` (`active_phone_key`),
  UNIQUE KEY `uniq_active_lead` (`active_lead_key`),
  KEY `idx_res_batch` (`batch_id`),
  KEY `idx_res_caller_state_exp` (`telecaller_id`, `state`, `expires_at`),
  KEY `idx_res_lead_source` (`source`, `lead_id`, `state`),
  KEY `idx_res_phone` (`phone_number_10`),
  KEY `idx_res_dialing_reconciliation` (`state`, `dialing_started_at`, `reconciliation_needed`),
  KEY `idx_res_caller_skip` (`phone_number_10`,`telecaller_id`,`state`,`reserved_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- ============================================================
-- 36. BANKS (CONFIGURABLE BANK NAMES)
-- ============================================================
CREATE TABLE IF NOT EXISTS `banks` (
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
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- ============================================================
-- Done
-- ============================================================
SET FOREIGN_KEY_CHECKS=1;

CREATE TABLE IF NOT EXISTS crm_notifications (
 id BIGINT UNSIGNED PRIMARY KEY AUTO_INCREMENT,
 user_id INT NOT NULL,
 event_key VARCHAR(140) NOT NULL,
 category VARCHAR(24) NOT NULL,
 subject_id INT NOT NULL DEFAULT 0,
 title VARCHAR(180) NOT NULL,
 body TEXT NOT NULL,
 urgent TINYINT NOT NULL DEFAULT 0,
 created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 is_read TINYINT NOT NULL DEFAULT 0,
 archived TINYINT NOT NULL DEFAULT 0,
 acknowledged TINYINT NOT NULL DEFAULT 0,
 snooze_until DATETIME NULL,
 UNIQUE KEY recipient_event (user_id,event_key),
 KEY recipient_order (user_id,id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS crm_announcements (
 id INT PRIMARY KEY AUTO_INCREMENT, author_id INT NOT NULL, branch_id INT NOT NULL,
 audience_role VARCHAR(50) NOT NULL DEFAULT '', team_id INT NOT NULL DEFAULT 0,
 title VARCHAR(150) NOT NULL, body TEXT NOT NULL, urgent TINYINT NOT NULL DEFAULT 0,
 database_only TINYINT NOT NULL DEFAULT 0, status VARCHAR(12) NOT NULL DEFAULT 'draft',
 expires_at DATETIME NULL, created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS crm_notification_events (
 id BIGINT UNSIGNED PRIMARY KEY AUTO_INCREMENT, lead_id INT NOT NULL, owner_id INT NOT NULL,
 actor_id INT NOT NULL, stage VARCHAR(50) NOT NULL, assigned TINYINT NOT NULL,
 created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TRIGGER IF NOT EXISTS crm_notify_lead_insert AFTER INSERT ON leads_table FOR EACH ROW
INSERT INTO crm_notification_events (lead_id, owner_id, actor_id, stage, assigned)
VALUES (NEW.lead_id, COALESCE(NEW.assigned_to,0), COALESCE(NEW.created_by,0), COALESCE(NULLIF(NEW.login_case_status,''),NEW.lead_stage_new,''),1);

CREATE TRIGGER IF NOT EXISTS crm_notify_lead_update AFTER UPDATE ON leads_table FOR EACH ROW
INSERT INTO crm_notification_events (lead_id, owner_id, actor_id, stage, assigned)
SELECT NEW.lead_id, COALESCE(NEW.assigned_to,0), COALESCE(NEW.updated_by,0), COALESCE(NULLIF(NEW.login_case_status,''),NEW.lead_stage_new,''), NOT (OLD.assigned_to <=> NEW.assigned_to)
WHERE NOT (OLD.assigned_to <=> NEW.assigned_to) OR NOT (OLD.login_case_status <=> NEW.login_case_status) OR NOT (OLD.lead_stage_new <=> NEW.lead_stage_new);

CREATE TABLE IF NOT EXISTS `connector_assignments` (
  `connector_user_id` int(11) NOT NULL,
  `manager_id` int(11) DEFAULT NULL,
  `supervisor_id` int(11) DEFAULT NULL,
  `officer_id` int(11) DEFAULT NULL,
  `back_office_id` int(11) DEFAULT NULL,
  `updated_by` int(11) DEFAULT NULL,
  `updated_at` datetime DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (`connector_user_id`),
  KEY `idx_connector_manager` (`manager_id`),
  KEY `idx_connector_supervisor` (`supervisor_id`),
  KEY `idx_connector_officer` (`officer_id`),
  KEY `idx_connector_back_office` (`back_office_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE IF NOT EXISTS `connector_users` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `user_id` int(11) NOT NULL,
  `manager_id` int(11) DEFAULT NULL,
  `supervisor_id` int(11) DEFAULT NULL,
  `officer_id` int(11) DEFAULT NULL,
  `back_office_id` int(11) DEFAULT NULL,
  `updated_by` int(11) DEFAULT NULL,
  `created_at` datetime NOT NULL DEFAULT current_timestamp(),
  `updated_at` datetime DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (`id`),
  UNIQUE KEY `uniq_connector_user` (`user_id`),
  KEY `idx_cu_manager` (`manager_id`),
  KEY `idx_cu_supervisor` (`supervisor_id`),
  KEY `idx_cu_officer` (`officer_id`),
  KEY `idx_cu_back_office` (`back_office_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE IF NOT EXISTS `data_consents` (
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
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE IF NOT EXISTS `data_principal_requests` (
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
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE IF NOT EXISTS temporary_contact_transfers (
  temporary_id INT NOT NULL PRIMARY KEY,
  main_id INT NOT NULL,
  transferred_by INT NOT NULL,
  transferred_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  created_main TINYINT NOT NULL,
  KEY idx_transfer_main (main_id)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS contact_import_rows (
  task_id VARCHAR(64) NOT NULL,
  row_number INT NOT NULL,
  outcome VARCHAR(32) NOT NULL,
  PRIMARY KEY (task_id, row_number),
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY idx_import_created (created_at)
) ENGINE=InnoDB;
