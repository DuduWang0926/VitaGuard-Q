UPDATE patients p JOIN users u ON u.id=p.owner_id
SET p.deleted_at=u.deleted_at WHERE p.deleted_at IS NULL AND u.deleted_at IS NOT NULL;
