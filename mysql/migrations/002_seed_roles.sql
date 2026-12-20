INSERT INTO roles (code, label) VALUES
    ('admin', '网站管理员'),
    ('doctor', '医生'),
    ('patient', '患者'),
    ('family', '家属')
ON DUPLICATE KEY UPDATE code = roles.code;
