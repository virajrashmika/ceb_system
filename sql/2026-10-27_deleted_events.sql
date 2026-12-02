/* ---------------------------------------------------------------------------
   deleted events — keep a reason and deletion audit details on each event.

   Run this after importing an older office database, before using
   delete_task.php. It is safe to run again and leaves existing event data
   untouched. Older deleted events have no reason or audit details; the
   Deleted Events page labels those as not recorded.

     C:\xampp\mysql\bin\mysql.exe -u root ceb_system < sql\2026-10-27_deleted_events.sql

   Run it as root. The ceb_app account cannot change table structure.
   --------------------------------------------------------------------------- */

ALTER TABLE tasks
  ADD COLUMN IF NOT EXISTS deleted_reason TEXT NULL,
  ADD COLUMN IF NOT EXISTS deleted_at DATETIME NULL,
  ADD COLUMN IF NOT EXISTS deleted_by INT NULL;
