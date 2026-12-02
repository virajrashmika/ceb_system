/* ---------------------------------------------------------------------------
   event delete requests — ES, DEU, DEA and DEO ask, an administrator decides.

   A staff deletion no longer deletes at once. It writes a row here and the
   event stays in the register until Administrator, CE or EE approves it on
   the Delete Requests page. Deletions by an administrator are still at once.

   This only adds one table. It is safe to run again and leaves existing data
   untouched. Until it has been run, staff cannot ask for a deletion;
   everything else works as before.

     C:\xampp\mysql\bin\mysql.exe -u root ceb_system < sql\2026-11-30_event_delete_requests.sql

   Run it as root. The ceb_app account cannot change table structure.
   --------------------------------------------------------------------------- */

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
