UPDATE device_patients a JOIN patients p ON p.id=a.patient_id
SET a.revoked_at=NOW() WHERE a.revoked_at IS NULL AND p.deleted_at IS NOT NULL;
