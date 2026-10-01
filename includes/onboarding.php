<?php
const ONBOARDING_TOUR_VERSION = 1;

function ensureOnboardingTable(PDO $db): void
{
    $db->exec("CREATE TABLE IF NOT EXISTS user_onboarding (
        user_id INT NOT NULL,
        tour_key VARCHAR(50) NOT NULL,
        tour_version SMALLINT UNSIGNED NOT NULL,
        status ENUM('completed', 'skipped') NOT NULL,
        updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        PRIMARY KEY (user_id, tour_key)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
}