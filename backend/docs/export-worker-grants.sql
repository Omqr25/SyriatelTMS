-- MySQL 8 template. Substitute the schema and the existing worker account and host.
GRANT SELECT, UPDATE, DELETE ON tms.applicant_exports TO 'tms_export'@'worker.internal';
GRANT SELECT, UPDATE ON tms.applicant_export_rows TO 'tms_export'@'worker.internal';
GRANT SELECT, INSERT, UPDATE ON tms.applicant_export_tasks TO 'tms_export'@'worker.internal';
GRANT SELECT, UPDATE ON tms.applicant_export_capacity TO 'tms_export'@'worker.internal';
GRANT SELECT, INSERT, UPDATE, DELETE ON tms.applicant_export_jobs TO 'tms_export'@'worker.internal';
GRANT INSERT ON tms.failed_jobs TO 'tms_export'@'worker.internal';
SHOW GRANTS FOR 'tms_export'@'worker.internal';
