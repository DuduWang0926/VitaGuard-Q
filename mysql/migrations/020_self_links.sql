INSERT INTO patient_access(user_id,patient_id,relation)
SELECT owner_id,id,'self' FROM patients WHERE owner_id IS NOT NULL
ON DUPLICATE KEY UPDATE relation='self';
