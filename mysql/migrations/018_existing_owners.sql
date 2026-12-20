UPDATE patients p JOIN (
    SELECT patient_id,MIN(user_id) AS owner FROM patient_access
    WHERE relation='self' AND revoked_at IS NULL GROUP BY patient_id
) a ON a.patient_id=p.id SET p.owner_id=a.owner;
