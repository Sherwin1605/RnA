-- Đợt 3: giới hạn tần suất, đặt lại mật khẩu, ảnh tải lên.
-- Chạy lại nhiều lần an toàn. Mỗi câu lệnh độc lập, không dùng dấu chấm phẩy trong chú thích hay chuỗi.

CREATE TABLE IF NOT EXISTS rate_limits (
  key VARCHAR(90) NOT NULL PRIMARY KEY,
  hits INTEGER NOT NULL,
  reset_at BIGINT NOT NULL
);

CREATE TABLE IF NOT EXISTS password_resets (
  token_hash CHAR(64) NOT NULL PRIMARY KEY,
  user_id INTEGER NOT NULL REFERENCES users(id) ON DELETE CASCADE,
  expires_at BIGINT NOT NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
);

CREATE INDEX IF NOT EXISTS idx_password_resets_user ON password_resets (user_id);

CREATE TABLE IF NOT EXISTS uploads (
  path VARCHAR(120) NOT NULL PRIMARY KEY,
  mime VARCHAR(40) NOT NULL,
  data BYTEA NOT NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
);

-- Món chưa có served_at là món bếp còn phải làm, kể cả món gọi thêm vào đơn đã ra món.
ALTER TABLE order_items ADD COLUMN IF NOT EXISTS served_at TIMESTAMP NULL;
