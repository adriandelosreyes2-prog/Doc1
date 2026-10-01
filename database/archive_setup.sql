-- Archive System Setup for Documate
-- This script adds archiving capabilities to track deleted/archived data

USE documate;

-- Archive Log Table - tracks all archived records
CREATE TABLE IF NOT EXISTS archive_log (
    id INT AUTO_INCREMENT PRIMARY KEY,
    table_name VARCHAR(100) NOT NULL,
    record_id VARCHAR(50) NOT NULL,
    action VARCHAR(50) NOT NULL,
    archived_by INT,
    archived_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    reason TEXT,
    archived_data LONGTEXT,
    restored_at TIMESTAMP NULL DEFAULT NULL,
    restored_by INT NULL,
    INDEX idx_table (table_name),
    INDEX idx_record (record_id),
    INDEX idx_action (action),
    INDEX idx_archived_at (archived_at)
);

-- Document Requests Archive Table
CREATE TABLE IF NOT EXISTS archived_document_requests (
    id VARCHAR(20) PRIMARY KEY,
    student VARCHAR(255),
    studentId VARCHAR(20),
    type VARCHAR(100),
    purpose VARCHAR(100),
    date TIMESTAMP,
    status VARCHAR(50),
    copies INT,
    course VARCHAR(100),
    remarks TEXT,
    accountantCleared BOOLEAN,
    uploaded_file VARCHAR(255),
    archived_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    archived_by INT,
    archive_reason TEXT,
    restoration_date TIMESTAMP NULL DEFAULT NULL
);

-- Announcements Archive Table
CREATE TABLE IF NOT EXISTS archived_announcements (
    id INT AUTO_INCREMENT PRIMARY KEY,
    original_id INT,
    title VARCHAR(255),
    body LONGTEXT,
    target VARCHAR(100),
    created_at TIMESTAMP,
    updated_at TIMESTAMP,
    expires_at TIMESTAMP NULL,
    pinned BOOLEAN,
    author VARCHAR(100),
    archived_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    archived_by INT,
    archive_reason TEXT,
    restoration_date TIMESTAMP NULL DEFAULT NULL,
    INDEX idx_original (original_id)
);

-- Modify existing tables to track archiver info
ALTER TABLE document_requests MODIFY deleted_at TIMESTAMP NULL DEFAULT NULL;
ALTER TABLE announcements MODIFY deleted_at TIMESTAMP NULL DEFAULT NULL;

-- Add archived_by column if not exists
ALTER TABLE document_requests ADD COLUMN archived_by INT NULL DEFAULT NULL;
ALTER TABLE announcements ADD COLUMN archived_by INT NULL DEFAULT NULL;
