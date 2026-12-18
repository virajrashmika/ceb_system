/* ---------------------------------------------------------------------------
   Host PC update, 9 December 2026.

   Brings the office (host) database up to the version of the system on the
   development PC. It was written against the host dump of 7 December 2026
   and checked by loading that dump, running this file and comparing the
   result with the development database: afterwards the two structures are
   identical.

   What it adds (all new, nothing is removed or rewritten):

     event_delete_requests      ES, DEU, DEA and DEO ask for a deletion,
                                Administrator, CE or EE decides
     settings                   the Control Panel settings (an empty table
                                means every setting keeps its default)
     settings_log               who changed which setting, and when
     tasks.entered_at           when an event was really added; existing
                                events stay empty, new ones are stamped
     tasks.edit_unlocked_until  an administrator re-opening one old event

   Every event, transformer, user and log row already on the host is left
   exactly as it is. Safe to run more than once.

   Run it as root, on the host PC, with the site's PHP files updated in the
   same trip:

     C:\xampp\mysql\bin\mysql.exe -u root ceb_system < sql\2026-12-09_host_pc_update.sql

   or paste the whole file into phpMyAdmin → ceb_system → SQL → Go.
   --------------------------------------------------------------------------- */

/* --- Event delete requests -------------------------------------------- */

CREATE TABLE IF NOT EXISTS event_delete_requests (
  delete_request_id INT NOT NULL AUTO_INCREMENT,
  task_id           INT NOT NULL,
  reason            TEXT NOT NULL,
  requested_by      INT NOT NULL,
  requested_at      DATETIME NOT NULL,
  status            ENUM('pending','approved','rejected') NOT NULL DEFAULT 'pending',
  decided_by        INT NULL,
  decided_at        DATETIME NULL,
  decision_note     VARCHAR(500) NULL,
  PRIMARY KEY (delete_request_id),
  KEY idx_edr_task (task_id, status),
  KEY idx_edr_status (status),
  CONSTRAINT fk_edr_task      FOREIGN KEY (task_id)      REFERENCES tasks (task_id) ON DELETE CASCADE,
  CONSTRAINT fk_edr_requested FOREIGN KEY (requested_by) REFERENCES users (user_id),
  CONSTRAINT fk_edr_decided   FOREIGN KEY (decided_by)   REFERENCES users (user_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

/* --- Control Panel ------------------------------------------------------ */

CREATE TABLE IF NOT EXISTS settings (
  setting_key   VARCHAR(60) NOT NULL,
  setting_value TEXT NOT NULL,
  PRIMARY KEY (setting_key)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE IF NOT EXISTS settings_log (
  log_id      INT NOT NULL AUTO_INCREMENT,
  setting_key VARCHAR(60) NOT NULL,
  old_value   TEXT NULL,
  new_value   TEXT NULL,
  changed_by  INT NOT NULL,
  changed_at  DATETIME NOT NULL,
  PRIMARY KEY (log_id),
  CONSTRAINT fk_setlog_user FOREIGN KEY (changed_by) REFERENCES users (user_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

/* Two steps on purpose: adding the column with its default straight away
   would stamp every existing event with today's date. */
ALTER TABLE tasks
  ADD COLUMN IF NOT EXISTS entered_at DATETIME NULL,
  ADD COLUMN IF NOT EXISTS edit_unlocked_until DATETIME NULL;

ALTER TABLE tasks
  MODIFY COLUMN entered_at DATETIME NULL DEFAULT CURRENT_TIMESTAMP;
