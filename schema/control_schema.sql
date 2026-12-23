-- Control database for multi-ward Ward Manager.
-- Holds the list of wards (one MySQL database each) and the stake-level
-- admins who onboard them. It never holds any ward's member data.

CREATE TABLE IF NOT EXISTS wards (
    ward_id             INT AUTO_INCREMENT PRIMARY KEY,
    slug                VARCHAR(40)  NOT NULL,
    display_name        VARCHAR(120) NOT NULL,
    unit_number         VARCHAR(20)  DEFAULT NULL,
    db_name             VARCHAR(64)  NOT NULL,
    db_user             VARCHAR(64)  NOT NULL,
    db_password_enc     TEXT         NOT NULL,
    status              ENUM('pending_setup','active','disabled') NOT NULL DEFAULT 'pending_setup',
    setup_token_hash    CHAR(64)     DEFAULT NULL,
    setup_token_expires DATETIME     DEFAULT NULL,
    created_at          TIMESTAMP    DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uniq_wards_slug (slug),
    UNIQUE KEY uniq_wards_db_name (db_name)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS platform_admins (
    admin_id      INT AUTO_INCREMENT PRIMARY KEY,
    username      VARCHAR(50)  NOT NULL,
    password_hash VARCHAR(255) NOT NULL,
    created_at    TIMESTAMP    DEFAULT CURRENT_TIMESTAMP,
    last_login    DATETIME     DEFAULT NULL,
    UNIQUE KEY uniq_platform_admins_username (username)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
