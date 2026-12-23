-- Baseline schema for a ward database. Applied once, to an empty database,
-- when a ward is added; then every file in schema/migrations/ runs on top.
-- FROZEN: never edit this file. Every schema change, for new and existing
-- wards alike, goes in a new migration (see ward_schema_lib.php).
--
-- Generated from the existing ward database (legacy tables box_positions,
-- missions and warddata left out: nothing uses them).

SET FOREIGN_KEY_CHECKS = 0;

CREATE TABLE `activity_log` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `username` varchar(100) NOT NULL,
  `role` varchar(20) NOT NULL,
  `action` varchar(100) NOT NULL,
  `file` varchar(100) NOT NULL,
  `ip_address` varchar(45) NOT NULL,
  `details` text DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_created_at` (`created_at`),
  KEY `idx_username` (`username`),
  KEY `idx_action` (`action`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
CREATE TABLE `callings` (
  `calling_id` int(11) NOT NULL AUTO_INCREMENT,
  `calling_name` varchar(255) NOT NULL,
  `leader` varchar(100) DEFAULT NULL,
  `organization` varchar(255) NOT NULL,
  `grouping` varchar(255) DEFAULT NULL,
  `priority` int(11) DEFAULT NULL,
  `grouping_priority` int(11) DEFAULT NULL,
  `comments` varchar(600) NOT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  `considering` tinyint(1) DEFAULT 0,
  PRIMARY KEY (`calling_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8 COLLATE=utf8_unicode_ci;
CREATE TABLE `calling_history` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `member_id` int(11) NOT NULL,
  `calling_id` int(11) NOT NULL,
  `approximate_period` varchar(100) DEFAULT NULL,
  `notes` text DEFAULT NULL,
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
CREATE TABLE `calling_order` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `grouping` varchar(255) NOT NULL,
  `order_position` int(11) NOT NULL,
  `updated_at` timestamp NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (`id`),
  UNIQUE KEY `grouping` (`grouping`),
  KEY `idx_order_position` (`order_position`),
  KEY `idx_grouping` (`grouping`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
CREATE TABLE `calling_process` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `member_id` int(11) NOT NULL,
  `calling_id` int(11) NOT NULL,
  `proposed_date` date NOT NULL,
  `status` enum('approved','interviewed','leader_notified','sustained','set_apart','lcr') DEFAULT 'approved',
  `approved_date` date DEFAULT NULL,
  `interviewed_date` date DEFAULT NULL,
  `leader_notified_date` date DEFAULT NULL,
  `sustained_date` date DEFAULT NULL,
  `set_apart_date` date DEFAULT NULL,
  `lcr_date` date DEFAULT NULL,
  `activated_date` date DEFAULT NULL,
  `notes` text DEFAULT NULL,
  `proposed_by` varchar(100) DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (`id`),
  KEY `member_id` (`member_id`),
  KEY `calling_id` (`calling_id`),
  CONSTRAINT `calling_process_ibfk_1` FOREIGN KEY (`member_id`) REFERENCES `members` (`member_id`),
  CONSTRAINT `calling_process_ibfk_2` FOREIGN KEY (`calling_id`) REFERENCES `callings` (`calling_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
CREATE TABLE `current_callings` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `member_id` int(11) NOT NULL,
  `calling_id` int(11) NOT NULL,
  `date_set_apart` date NOT NULL,
  `date_released` date DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `member_id` (`member_id`),
  KEY `calling_id` (`calling_id`),
  CONSTRAINT `current_callings_ibfk_1` FOREIGN KEY (`member_id`) REFERENCES `members` (`member_id`) ON DELETE CASCADE,
  CONSTRAINT `current_callings_ibfk_2` FOREIGN KEY (`calling_id`) REFERENCES `callings` (`calling_id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8 COLLATE=utf8_unicode_ci;
CREATE TABLE `login_attempts` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `ip_address` varchar(45) NOT NULL,
  `user_agent` text DEFAULT NULL,
  `attempt_time` timestamp NULL DEFAULT current_timestamp(),
  `success` tinyint(1) DEFAULT 0,
  PRIMARY KEY (`id`),
  KEY `idx_ip_time` (`ip_address`,`attempt_time`),
  KEY `idx_attempt_time` (`attempt_time`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
CREATE TABLE `members` (
  `member_id` int(11) NOT NULL AUTO_INCREMENT,
  `first_name` varchar(255) NOT NULL,
  `last_name` varchar(255) NOT NULL,
  `gender` enum('M','F') NOT NULL,
  `birthdate` date DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  `status` enum('active','inactive','moved','no_calling','deceased','unknown') NOT NULL DEFAULT 'active',
  `status_updated` timestamp NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  `status_notes` text DEFAULT NULL,
  PRIMARY KEY (`member_id`),
  KEY `idx_member_status` (`status`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8 COLLATE=utf8_unicode_ci;
CREATE TABLE `member_updates_log` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `update_date` datetime NOT NULL,
  `new_members_added` int(11) DEFAULT 0,
  `members_updated` int(11) DEFAULT 0,
  `members_removed` int(11) DEFAULT 0,
  `total_changes` int(11) DEFAULT 0,
  `notes` text DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
CREATE TABLE `overview_notes` (
  `id` int(11) NOT NULL DEFAULT 1,
  `last_updated` timestamp NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  `callings_notes` text DEFAULT NULL,
  `people_notes` text DEFAULT NULL,
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
CREATE TABLE `possible_callings` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `member_id` int(11) NOT NULL,
  `calling_id` int(11) NOT NULL,
  `status` enum('considered','assigned','dismissed') DEFAULT 'considered',
  `date_added` datetime DEFAULT current_timestamp(),
  `date_updated` datetime DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (`id`),
  KEY `member_id` (`member_id`),
  KEY `calling_id` (`calling_id`),
  CONSTRAINT `possible_callings_ibfk_1` FOREIGN KEY (`member_id`) REFERENCES `members` (`member_id`) ON DELETE CASCADE,
  CONSTRAINT `possible_callings_ibfk_2` FOREIGN KEY (`calling_id`) REFERENCES `callings` (`calling_id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8 COLLATE=utf8_unicode_ci;
CREATE TABLE `release_process` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `current_calling_record_id` int(11) NOT NULL,
  `member_id` int(11) DEFAULT NULL,
  `calling_id` int(11) DEFAULT NULL,
  `added_date` timestamp NOT NULL DEFAULT current_timestamp(),
  `status` enum('pending','released') DEFAULT 'pending',
  `approved_date` date DEFAULT NULL,
  `leader_notified_date` date DEFAULT NULL,
  `interviewed_date` date DEFAULT NULL,
  `announced_date` date DEFAULT NULL,
  `lcr_date` date DEFAULT NULL,
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
CREATE TABLE `users` (
  `user_id` int(11) NOT NULL AUTO_INCREMENT,
  `member_id` int(11) DEFAULT NULL,
  `username` varchar(50) NOT NULL,
  `display_name` varchar(100) NOT NULL,
  `password_hash` varchar(255) NOT NULL,
  `role` enum('bishop','counselor','leader') NOT NULL DEFAULT 'leader',
  `status` enum('active','disabled') NOT NULL DEFAULT 'active',
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `last_login` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`user_id`),
  UNIQUE KEY `username` (`username`),
  UNIQUE KEY `uniq_users_member_id` (`member_id`),
  CONSTRAINT `fk_users_member_id` FOREIGN KEY (`member_id`) REFERENCES `members` (`member_id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
CREATE TABLE `youth_interviews` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `member_id` int(11) NOT NULL,
  `interview_type` enum('annual','semiannual','calling','temple_recommend','other') NOT NULL,
  `interview_date` date NOT NULL,
  `conducted_by` enum('bishop','first_counselor','second_counselor','other') NOT NULL,
  `notes` text DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  KEY `idx_member_id` (`member_id`),
  KEY `idx_interview_type` (`interview_type`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

SET FOREIGN_KEY_CHECKS = 1;
