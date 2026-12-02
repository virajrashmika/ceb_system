/* ---------------------------------------------------------------------------
   Host PC schema update — add fields expected by the current CEB System code.

   Checked against the supplied host database dump. It is missing:
     - transformers.lt_feeders, used on transformer detail and edit pages
     - tasks.deleted_reason, deleted_at and deleted_by, used by Deleted Events

   This only adds nullable columns. It does not drop tables, delete events,
   or change existing event or transformer data. Older deleted events keep
   their existing is_deleted value and show "not recorded" for audit fields.

   Safe to run more than once. Import this file into the existing ceb_system
   database on the host PC (for example, in phpMyAdmin's SQL tab):

     C:\xampp\mysql\bin\mysql.exe -u root ceb_system < sql\2026-10-28_host_pc_schema_update.sql
   --------------------------------------------------------------------------- */

ALTER TABLE transformers
  ADD COLUMN IF NOT EXISTS lt_feeders INT NULL DEFAULT NULL AFTER transformer_type;

ALTER TABLE tasks
  ADD COLUMN IF NOT EXISTS deleted_reason TEXT NULL,
  ADD COLUMN IF NOT EXISTS deleted_at DATETIME NULL,
  ADD COLUMN IF NOT EXISTS deleted_by INT NULL;
