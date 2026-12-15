CREATE DATABASE IF NOT EXISTS RFID_attendance_system CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
USE RFID_attendance_system;

CREATE TABLE IF NOT EXISTS users (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  role ENUM('student','instructor','dean') NOT NULL,
  username VARCHAR(80) NOT NULL UNIQUE,
  password_hash VARCHAR(255) NOT NULL,
  full_name VARCHAR(190) NOT NULL,
  email VARCHAR(190) NOT NULL UNIQUE,
  student_id VARCHAR(60) NULL UNIQUE,
  employee_id VARCHAR(60) NULL UNIQUE,
  department VARCHAR(150) NULL,
  program VARCHAR(150) NULL,
  year_level VARCHAR(30) NULL,
  section VARCHAR(60) NULL,
  rfid_uid VARCHAR(100) NULL UNIQUE,
  status ENUM('active','inactive') NOT NULL DEFAULT 'active',
  created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  INDEX idx_users_role(role)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS subjects (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  subject_code VARCHAR(40) NOT NULL UNIQUE,
  subject_name VARCHAR(190) NOT NULL,
  department VARCHAR(150) NULL,
  schedule VARCHAR(100) NULL,
  start_time TIME NULL,
  end_time TIME NULL,
  grace_minutes TINYINT UNSIGNED NOT NULL DEFAULT 15,
  room VARCHAR(100) NULL,
  instructor_id BIGINT UNSIGNED NULL,
  status ENUM('active','inactive') NOT NULL DEFAULT 'active',
  created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  CONSTRAINT fk_subject_instructor FOREIGN KEY(instructor_id) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS enrollments (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  student_id BIGINT UNSIGNED NOT NULL,
  subject_id BIGINT UNSIGNED NOT NULL,
  enrolled_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uq_enrollment(student_id,subject_id),
  CONSTRAINT fk_enroll_student FOREIGN KEY(student_id) REFERENCES users(id) ON DELETE CASCADE,
  CONSTRAINT fk_enroll_subject FOREIGN KEY(subject_id) REFERENCES subjects(id) ON DELETE CASCADE
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS attendance (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  student_id BIGINT UNSIGNED NOT NULL,
  subject_id BIGINT UNSIGNED NOT NULL,
  attendance_date DATE NOT NULL,
  time_in TIME NULL,
  status ENUM('present','late','absent') NOT NULL DEFAULT 'present',
  source ENUM('rfid','manual') NOT NULL DEFAULT 'rfid',
  remarks VARCHAR(255) NULL,
  created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uq_student_subject_day(student_id,subject_id,attendance_date),
  INDEX idx_attendance_date(attendance_date),
  CONSTRAINT fk_attendance_student FOREIGN KEY(student_id) REFERENCES users(id) ON DELETE CASCADE,
  CONSTRAINT fk_attendance_subject FOREIGN KEY(subject_id) REFERENCES subjects(id) ON DELETE CASCADE
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS notifications (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  user_id BIGINT UNSIGNED NOT NULL,
  title VARCHAR(190) NOT NULL,
  message TEXT NOT NULL,
  type ENUM('info','warning','success') NOT NULL DEFAULT 'info',
  is_read TINYINT(1) NOT NULL DEFAULT 0,
  created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  CONSTRAINT fk_notification_user FOREIGN KEY(user_id) REFERENCES users(id) ON DELETE CASCADE,
  INDEX idx_notifications_user(user_id,is_read)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS user_preferences (
  user_id BIGINT UNSIGNED PRIMARY KEY,
  date_format VARCHAR(30) NOT NULL DEFAULT 'MMM DD, YYYY',
  notification_preference VARCHAR(40) NOT NULL DEFAULT 'Show attendance alerts',
  updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  CONSTRAINT fk_preferences_user FOREIGN KEY(user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB;
