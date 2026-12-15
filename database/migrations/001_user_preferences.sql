USE RFID_attendance_system;
CREATE TABLE IF NOT EXISTS user_preferences (
  user_id BIGINT UNSIGNED PRIMARY KEY,
  date_format VARCHAR(30) NOT NULL DEFAULT 'MMM DD, YYYY',
  notification_preference VARCHAR(40) NOT NULL DEFAULT 'Show attendance alerts',
  updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  CONSTRAINT fk_preferences_user FOREIGN KEY(user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB;
