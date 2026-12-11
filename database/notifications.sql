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
