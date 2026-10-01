-- Documate — Email verification & password reset
-- Safe to run on an existing database. The app also applies this
-- automatically on first load (ensureEmailTokensTable /
-- ensureUsersEmailVerifiedColumn), so this file is for manual setup.

USE documate;

-- One row per issued link/code pair. Both are stored as SHA-256 hashes.
CREATE TABLE IF NOT EXISTS email_tokens (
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

-- NULL means "has not confirmed their address yet" and blocks sign-in.
ALTER TABLE users ADD COLUMN IF NOT EXISTS email_verified_at DATETIME NULL DEFAULT NULL AFTER status;

-- Accounts that existed before verification was introduced stay usable.
UPDATE users SET email_verified_at = COALESCE(joined, NOW()) WHERE email_verified_at IS NULL;
