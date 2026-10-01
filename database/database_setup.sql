-- Documate Database Setup Script
-- Ready to import into MySQL Workbench

DROP DATABASE IF EXISTS documate;
CREATE DATABASE documate CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
USE documate;

-- Users Table
CREATE TABLE users (
    id INT AUTO_INCREMENT PRIMARY KEY,
    first_name VARCHAR(100) NOT NULL,
    last_name VARCHAR(100) NOT NULL,
    middle_name VARCHAR(100),
    email VARCHAR(255) UNIQUE NOT NULL,
    password VARCHAR(255) NOT NULL,
    role ENUM('student', 'admin', 'superadmin') NOT NULL,
    studentId VARCHAR(20),
    academic_year VARCHAR(50),
    course VARCHAR(100),
    year VARCHAR(20),
    department VARCHAR(100),
    status ENUM('active', 'inactive') DEFAULT 'active',
    email_verified_at DATETIME NULL DEFAULT NULL,
    joined TIMESTAMP DEFAULT CURRENT_TIMESTAMP
);

-- Per-user dashboard tour completion/skip state.
CREATE TABLE user_onboarding (
    user_id INT NOT NULL,
    tour_key VARCHAR(50) NOT NULL,
    tour_version SMALLINT UNSIGNED NOT NULL,
    status ENUM('completed', 'skipped') NOT NULL,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (user_id, tour_key)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Email verification / password reset tokens.
-- One row per issued link+code pair; both are stored as SHA-256 hashes.
CREATE TABLE email_tokens (
    id INT AUTO_INCREMENT PRIMARY KEY,
    user_id INT NOT NULL,
    email VARCHAR(255) NOT NULL,
    purpose ENUM('verify', 'reset') NOT NULL,
    token_hash CHAR(64) NOT NULL,
    code_hash CHAR(64) NOT NULL,
    attempts INT UNSIGNED NOT NULL DEFAULT 0,
    expires_at DATETIME NOT NULL,
    used_at DATETIME NULL DEFAULT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uq_email_tokens_token (token_hash),
    INDEX idx_email_tokens_lookup (email, purpose, used_at),
    INDEX idx_email_tokens_user (user_id, purpose)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Announcements Table
CREATE TABLE announcements (
    id INT AUTO_INCREMENT PRIMARY KEY,
    title VARCHAR(255) NOT NULL,
    body LONGTEXT NOT NULL,
    target VARCHAR(100) NOT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    expires_at TIMESTAMP NULL DEFAULT NULL,
    deleted_at TIMESTAMP NULL DEFAULT NULL,
    pinned BOOLEAN DEFAULT FALSE,
    author VARCHAR(100) NOT NULL
);

-- Help Center Tables
CREATE TABLE help_topics (
    id INT AUTO_INCREMENT PRIMARY KEY,
    title VARCHAR(255) NOT NULL,
    question VARCHAR(255) NOT NULL,
    answer TEXT NOT NULL,
    active TINYINT(1) NOT NULL DEFAULT 1,
    created_by INT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    INDEX idx_help_topics_active (active, updated_at)
);

CREATE TABLE help_requests (
    id INT AUTO_INCREMENT PRIMARY KEY,
    student_id INT NOT NULL,
    subject VARCHAR(255) NOT NULL,
    message TEXT NOT NULL,
    status ENUM('pending', 'answered', 'closed') NOT NULL DEFAULT 'pending',
    response TEXT NULL,
    responded_by INT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    INDEX idx_help_requests_student (student_id, created_at),
    INDEX idx_help_requests_status (status, created_at)
);

CREATE TABLE help_request_reads (
    user_id INT NOT NULL,
    request_id INT NOT NULL,
    seen_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (user_id, request_id),
    INDEX idx_help_reads_request (request_id)
);

-- Announcement Reads History

-- Document Requests Table
CREATE TABLE document_requests (
    id VARCHAR(20) PRIMARY KEY,
    student VARCHAR(255) NOT NULL,
    studentId VARCHAR(20) NOT NULL,
    type VARCHAR(100) NOT NULL,
    purpose VARCHAR(100) NOT NULL,
    date TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    status ENUM('Pending', 'Sent to Accountant', 'Cleared to Registrar', 'Processing', 'Ready for Release', 'Claimed', 'On Hold', 'Invalid') DEFAULT 'Pending',
    copies INT DEFAULT 1,
    course VARCHAR(100),
    remarks TEXT,
    accountantCleared BOOLEAN DEFAULT FALSE,
    uploaded_file VARCHAR(255),
    grade_level VARCHAR(100),
    school_year VARCHAR(50),
    adviser VARCHAR(100),
    current_level VARCHAR(100),
    deleted_at TIMESTAMP NULL DEFAULT NULL
);

-- Insert Demo Users
-- Seeded accounts are pre-verified so they can sign in immediately.
INSERT INTO users (first_name, last_name, middle_name, email, password, role, studentId, course, year, department, email_verified_at) VALUES
('Juan', 'dela Cruz', NULL, 'student@uni.edu', '$2y$10$92IXUNpkjO0rOQ5byMi.Ye4oKoEa3Ro9llC/.og/at2.uheWG/igi', 'student', '2021-00123', 'BS Information Technology', '3rd Year', NULL, NOW()),
('Dr. Elena', 'Reyes', NULL, 'admin@uni.edu', '$2y$10$92IXUNpkjO0rOQ5byMi.Ye4oKoEa3Ro9llC/.og/at2.uheWG/igi', 'admin', NULL, NULL, NULL, 'Registrar''s Office', NOW()),
('Mr. Carlos', 'Mendoza', NULL, 'superadmin@uni.edu', '$2y$10$92IXUNpkjO0rOQ5byMi.Ye4oKoEa3Ro9llC/.og/at2.uheWG/igi', 'superadmin', NULL, NULL, NULL, 'Accounting Office', NOW());
