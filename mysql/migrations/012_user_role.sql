INSERT INTO roles(code,label) VALUES ('user','使用者') ON DUPLICATE KEY UPDATE label='使用者';
