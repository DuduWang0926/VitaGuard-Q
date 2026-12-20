INSERT INTO patients(name,owner_id)
SELECT u.name,u.id FROM users u
LEFT JOIN patients p ON p.owner_id=u.id
WHERE u.role='user' AND p.id IS NULL AND NOT EXISTS (
    SELECT 1 FROM patient_access a WHERE a.user_id=u.id AND a.relation='self' AND a.revoked_at IS NULL
);
