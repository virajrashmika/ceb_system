/* ---------------------------------------------------------------------------
   control panel — the settings an administrator can change on screen.

   settings                  one row per setting that has been changed; a
                             setting with no row keeps its built-in default
   settings_log              who changed what, and when
   tasks.entered_at          the moment an event was really added. The
                             event's own dates can be typed by the user, so
                             they cannot be used for the edit time limit.
   tasks.edit_unlocked_until set when an administrator opens one event for
                             editing after its time is over

   Only adds. Existing events get an empty entered_at, which counts as older
   than any time limit. New events are stamped by the database itself.

   Safe to run again. Until it has been run every setting keeps its default
   and the system works as before.

     C:\xampp\mysql\bin\mysql.exe -u root ceb_system < sql\2026-11-30_control_panel.sql

   Run it as root. The ceb_app account cannot change table structure.
   --------------------------------------------------------------------------- */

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

/* Two steps on purpose: adding the column with the default straight away
   would stamp every existing event with today. */
ALTER TABLE tasks
  ADD COLUMN IF NOT EXISTS entered_at DATETIME NULL,
  ADD COLUMN IF NOT EXISTS edit_unlocked_until DATETIME NULL;

ALTER TABLE tasks
  MODIFY COLUMN entered_at DATETIME NULL DEFAULT CURRENT_TIMESTAMP;
