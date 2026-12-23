-- VolunteerOps Database Schema v2.0
-- Plain PHP Version
-- UTF-8 encoded with Greek characters support

SET NAMES utf8mb4;
SET CHARACTER SET utf8mb4;
SET FOREIGN_KEY_CHECKS = 0;

-- =============================================
-- DEPARTMENTS TABLE
-- =============================================
CREATE TABLE IF NOT EXISTS `departments` (
    `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    `name` VARCHAR(100) NOT NULL,
    `description` TEXT NULL,
    `is_active` TINYINT(1) DEFAULT 1,
    `has_inventory` TINYINT(1) DEFAULT 0,
    `inventory_settings` JSON NULL,
    `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    `updated_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- =============================================
-- VOLUNTEER TEAMS TABLE
-- A volunteer's home rescue-team (e.g. "Επίδρασις" for regular members, or a
-- partner org for guests) — distinct from mission_teams below, which are
-- ephemeral per-mission Action Room squads.
-- =============================================
CREATE TABLE IF NOT EXISTS `volunteer_teams` (
    `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    `name` VARCHAR(100) NOT NULL,
    `color` VARCHAR(7) NOT NULL DEFAULT '#6c757d',
    `is_default` TINYINT(1) NOT NULL DEFAULT 0,
    `is_active` TINYINT(1) NOT NULL DEFAULT 1,
    `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    `updated_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY `uq_volunteer_teams_name` (`name`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO `volunteer_teams` (`name`, `color`, `is_default`, `is_active`) VALUES
('Επίδρασις', '#fd7e14', 1, 1);

-- =============================================
-- MISSION VISITOR TAGS (admin-extensible classification chips for
-- walk-up, single-mission Action Room visitors — Πολίτης/Αστυνομία/
-- Πυροσβεστική/ΕΜΑΚ/Πολιτική Προστασία/Δήμος, see users.is_mission_visitor)
-- =============================================
CREATE TABLE IF NOT EXISTS `mission_visitor_tags` (
    `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    `label` VARCHAR(100) NOT NULL,
    `color` VARCHAR(7) NOT NULL DEFAULT '#6c757d',
    `icon` VARCHAR(50) NOT NULL DEFAULT 'bi-person-badge',
    `sort_order` INT NOT NULL DEFAULT 0,
    `is_active` TINYINT(1) NOT NULL DEFAULT 1,
    `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    `updated_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY `uq_mission_visitor_tags_label` (`label`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO `mission_visitor_tags` (`label`, `color`, `icon`, `sort_order`) VALUES
('Πολίτης', '#6c757d', 'bi-person', 1),
('Αστυνομία', '#2a52be', 'bi-shield-lock', 2),
('Πυροσβεστική', '#e34948', 'bi-fire', 3),
('ΕΜΑΚ', '#eda100', 'bi-life-preserver', 4),
('Πολιτική Προστασία', '#1baf7a', 'bi-shield-check', 5),
('Δήμος', '#534ab7', 'bi-bank', 6);

-- =============================================
-- USERS TABLE
-- =============================================
CREATE TABLE IF NOT EXISTS `users` (
    `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    `name` VARCHAR(100) NOT NULL,
    `email` VARCHAR(255) NOT NULL UNIQUE,
    `password` VARCHAR(255) NOT NULL,
    `phone` VARCHAR(20) NULL,
    `telegram_chat_id` BIGINT NULL COMMENT 'Telegram chat id once linked via the /start deep link handshake; NULL = not connected',
    `telegram_username` VARCHAR(100) NULL COMMENT 'Telegram @handle at link time, display-only',
    `telegram_linked_at` TIMESTAMP NULL COMMENT 'When this user connected Telegram; NULL unless telegram_chat_id is set',
    `id_card` VARCHAR(20) NULL,
    `afm` VARCHAR(20) NULL,
    `amka` VARCHAR(11) NULL,
    `date_of_birth` DATE NULL COMMENT 'Optional — not collected for every user',
    `driving_license` VARCHAR(30) NULL,
    `vehicle_plate` VARCHAR(20) NULL,
    `pants_size` VARCHAR(10) NULL,
    `shirt_size` VARCHAR(10) NULL,
    `blouse_size` VARCHAR(10) NULL,
    `fleece_size` VARCHAR(10) NULL,
    `registry_epidrasis` VARCHAR(50) NULL,
    `registry_ggpp` VARCHAR(50) NULL,
    `profile_photo` VARCHAR(255) NULL DEFAULT NULL,
    `role` ENUM('SYSTEM_ADMIN', 'DEPARTMENT_ADMIN', 'BRANCH_ADMIN', 'SHIFT_LEADER', 'VOLUNTEER') DEFAULT 'VOLUNTEER',
    `volunteer_type` ENUM('TRAINEE_RESCUER','RESCUER') NOT NULL DEFAULT 'RESCUER',
    `is_dog_handler` TINYINT(1) NOT NULL DEFAULT 0 COMMENT 'Handles a search dog — drives the 🐕 badge next to this user''s name app-wide',
    `dog_name` VARCHAR(100) NULL COMMENT 'Search dog''s name; NULL unless is_dog_handler = 1',
    `dog_training` TEXT NULL COMMENT 'Free-text description of the dog''s training/certifications; NULL unless is_dog_handler = 1',
    `is_team_captain` TINYINT(1) NOT NULL DEFAULT 0 COMMENT 'Captain of this user''s home team (volunteer_teams/mission_visitor_tags) — drives the ⭐ captain badge next to this user''s name app-wide. Independent of mission_teams.leader_id, which is a per-mission Action Room squad leader, not a home-team role.',
    `position_id` INT UNSIGNED NULL,
    `cohort_year` YEAR NULL COMMENT 'Χρονιά σειράς δοκίμων διασωστών',
    `department_id` INT UNSIGNED NULL,
    `warehouse_id` INT UNSIGNED NULL,
    `is_active` TINYINT(1) DEFAULT 1,
    `is_external` TINYINT(1) NOT NULL DEFAULT 0 COMMENT 'Partner/guest rescue-team account — locked to Action Room for own missions only',
    `language` ENUM('el','en') NOT NULL DEFAULT 'el' COMMENT 'Action Room UI language for this user',
    `guest_org_name` VARCHAR(150) NULL COMMENT 'Partner rescue-team/organization name for is_external accounts, shown as a tooltip on their name throughout Action Room',
    `guest_country` VARCHAR(100) NULL DEFAULT 'Ελλάδα' COMMENT 'Partner rescue-team country for is_external accounts',
    `volunteer_team_id` INT UNSIGNED NULL COMMENT 'Home team badge (Επίδρασις for regular members, or a partner-org team for guests) — not the same as mission_teams',
    `guest_country_code` CHAR(2) NULL COMMENT 'ISO 3166-1 alpha-2 code, drives the flag icon next to this user''s name',
    `is_mission_visitor` TINYINT(1) NOT NULL DEFAULT 0 COMMENT 'Walk-up single-mission visitor — a narrowed is_external=1 sub-type, see mission_visitor_tag_id/mission_visitor_mission_id',
    `mission_visitor_tag_id` INT UNSIGNED NULL COMMENT 'Admin-assigned classification chip; NULL = pending classification',
    `mission_visitor_mission_id` INT UNSIGNED NULL COMMENT 'The single mission this visitor is scoped to — never reused across missions, unlike partner-guest accounts',
    `mission_visitor_consent_at` DATETIME NULL COMMENT 'When this visitor ticked the GDPR consent box on visitor-join.php; NULL for rows created before that checkbox existed',
    `total_points` INT DEFAULT 0,
    `monthly_points` INT DEFAULT 0,
    `email_verified_at` TIMESTAMP NULL,
    `email_verification_token` VARCHAR(100) NULL,
    `approval_status` ENUM('PENDING','APPROVED','REJECTED') NOT NULL DEFAULT 'APPROVED',
    `remember_token` VARCHAR(100) NULL,
    `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    `updated_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    `newsletter_unsubscribed` TINYINT(1) NOT NULL DEFAULT 0,
    `deleted_at` TIMESTAMP NULL DEFAULT NULL,
    `deleted_by` INT UNSIGNED NULL DEFAULT NULL,
    FOREIGN KEY (`department_id`) REFERENCES `departments`(`id`) ON DELETE SET NULL,
    FOREIGN KEY (`volunteer_team_id`) REFERENCES `volunteer_teams`(`id`) ON DELETE SET NULL,
    FOREIGN KEY (`mission_visitor_tag_id`) REFERENCES `mission_visitor_tags`(`id`) ON DELETE SET NULL,
    FOREIGN KEY (`mission_visitor_mission_id`) REFERENCES `missions`(`id`) ON DELETE CASCADE,
    INDEX `idx_users_mission_visitor` (`mission_visitor_mission_id`, `is_mission_visitor`),
    INDEX `idx_users_dog_handler` (`is_dog_handler`),
    INDEX `idx_users_team_captain` (`is_team_captain`),
    UNIQUE INDEX `idx_users_telegram_chat` (`telegram_chat_id`),
    CHECK (`is_mission_visitor` = 0 OR `is_external` = 1)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- =============================================
-- VOLUNTEER PROFILES TABLE
-- =============================================
CREATE TABLE IF NOT EXISTS `volunteer_profiles` (
    `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    `user_id` INT UNSIGNED NOT NULL UNIQUE,
    `bio` TEXT NULL,
    `address` VARCHAR(255) NULL,
    `city` VARCHAR(100) NULL,
    `postal_code` VARCHAR(10) NULL,
    `emergency_contact_name` VARCHAR(100) NULL,
    `emergency_contact_phone` VARCHAR(20) NULL,
    `blood_type` VARCHAR(5) NULL,
    `medical_notes` TEXT NULL,
    `available_weekdays` TINYINT(1) DEFAULT 1,
    `available_weekends` TINYINT(1) DEFAULT 1,
    `available_nights` TINYINT(1) DEFAULT 0,
    `has_driving_license` TINYINT(1) DEFAULT 0,
    `has_first_aid` TINYINT(1) DEFAULT 0,
    `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    `updated_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    FOREIGN KEY (`user_id`) REFERENCES `users`(`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- =============================================
-- VOLUNTEER APPLICATIONS TABLE (Υποψήφιοι Εθελοντές)
-- Public "candidate new member" form submissions (aithsh.php) — reviewed by
-- staff and, once approved, manually converted into a real `users` row via
-- volunteer-form.php (never created automatically, matching this app's
-- admin-only account creation policy — see register.php).
-- =============================================
CREATE TABLE IF NOT EXISTS `volunteer_applications` (
    `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    `full_name` VARCHAR(100) NOT NULL COMMENT 'Ονοματεπώνυμο',
    `patronymic` VARCHAR(100) NULL COMMENT 'Πατρώνυμο',
    `birth_date` DATE NULL COMMENT 'Ημερομηνία Γέννησης',
    `address` VARCHAR(255) NULL,
    `postal_code` VARCHAR(10) NULL COMMENT 'Τ.Κ.',
    `city` VARCHAR(100) NULL,
    `home_phone` VARCHAR(30) NULL COMMENT 'Τηλέφωνο Οικίας',
    `mobile_phone` VARCHAR(30) NOT NULL COMMENT 'Τηλέφωνο Κινητό',
    `email` VARCHAR(255) NOT NULL,
    `occupation` VARCHAR(150) NULL COMMENT 'Επαγγελματική ιδιότητα',
    `gdpr_consent_at` DATETIME NOT NULL,
    `status` ENUM('NEW','CONTACTED','CONVERTED','REJECTED') NOT NULL DEFAULT 'NEW',
    `admin_notes` TEXT NULL,
    `contacted_at` DATETIME NULL,
    `converted_user_id` INT UNSIGNED NULL,
    `converted_at` DATETIME NULL,
    `rejected_at` DATETIME NULL,
    `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    `updated_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    FOREIGN KEY (`converted_user_id`) REFERENCES `users`(`id`) ON DELETE SET NULL,
    INDEX `idx_volunteer_applications_status` (`status`),
    INDEX `idx_volunteer_applications_email` (`email`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- =============================================
-- SKILLS TABLE
-- =============================================
CREATE TABLE IF NOT EXISTS `skills` (
    `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    `name` VARCHAR(100) NOT NULL,
    `category` VARCHAR(50) NULL,
    `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- =============================================
-- USER SKILLS (PIVOT)
-- =============================================
CREATE TABLE IF NOT EXISTS `user_skills` (
    `user_id` INT UNSIGNED NOT NULL,
    `skill_id` INT UNSIGNED NOT NULL,
    `level` ENUM('BEGINNER', 'INTERMEDIATE', 'ADVANCED', 'EXPERT') DEFAULT 'BEGINNER',
    PRIMARY KEY (`user_id`, `skill_id`),
    FOREIGN KEY (`user_id`) REFERENCES `users`(`id`) ON DELETE CASCADE,
    FOREIGN KEY (`skill_id`) REFERENCES `skills`(`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- =============================================
-- MISSION TYPES TABLE
-- =============================================
CREATE TABLE IF NOT EXISTS `mission_types` (
    `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    `name` VARCHAR(100) NOT NULL,
    `description` TEXT DEFAULT NULL,
    `color` VARCHAR(20) NOT NULL DEFAULT 'primary',
    `icon` VARCHAR(50) NOT NULL DEFAULT 'bi-flag',
    `is_active` TINYINT(1) NOT NULL DEFAULT 1,
    `sort_order` INT NOT NULL DEFAULT 0,
    `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    `updated_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO `mission_types` (`id`, `name`, `description`, `color`, `icon`, `sort_order`) VALUES
(1, 'Εθελοντική', 'Γενική εθελοντική αποστολή', 'primary', 'bi-people', 1),
(2, 'Υγειονομική', 'Υγειονομική κάλυψη και πρώτες βοήθειες', 'danger', 'bi-heart-pulse', 2),
(3, 'Εκπαιδευτική', 'Εκπαιδευτική αποστολή και ασκήσεις', 'info', 'bi-mortarboard', 3),
(4, 'Διασωστική', 'Επιχείρηση διάσωσης και αντιμετώπιση κινδύνων', 'warning', 'bi-shield-exclamation', 4),
(5, 'Τ.Ε.Π.', 'Αποστολές Τμήματος Επειγόντων Περιστατικών — Νοσοκομείο', 'purple', 'bi-hospital', 5),
(6, 'Επανεκπαίδευση Εθελοντών', 'Αποστολές επανεκπαίδευσης εθελοντών', 'teal', 'bi-arrow-repeat', 6),
(7, 'Αναζήτηση Αγνοουμένου', 'Επιχείρηση αναζήτησης αγνοούμενου προσώπου', 'dark', 'bi-person-bounding-box', 7),
(8, 'Εκπαίδευση Σχολής', 'Εκπαίδευση της σχολής νέων διασωστών', 'success', 'bi-mortarboard-fill', 8),
(9, 'Ώρες Εκπαιδευτή', 'Ώρες εκπαιδευτή σε εκπαιδευτική αποστολή', 'secondary', 'bi-person-badge', 9);

-- =============================================
-- MISSIONS TABLE
-- =============================================
CREATE TABLE IF NOT EXISTS `missions` (
    `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    `department_id` INT UNSIGNED NULL COMMENT 'Functional Σώμα (departments.has_inventory=0), e.g. Διασωστών',
    `branch_id` INT UNSIGNED NULL COMMENT 'Geographic Παράρτημα (departments.has_inventory=1), e.g. Ηράκλειο/Μάλια — independent of department_id',
    `title` VARCHAR(255) NOT NULL,
    `description` TEXT NULL,
    `banner_image` VARCHAR(255) NULL COMMENT 'Stored filename of an optional poster/banner (uploads/mission-banners/), resized to fit on upload',
    `type` ENUM('VOLUNTEER', 'MEDICAL') DEFAULT 'VOLUNTEER',
    `mission_type_id` INT UNSIGNED DEFAULT 1,
    `show_in_ops` TINYINT(1) NOT NULL DEFAULT 0,
    `location` VARCHAR(255) NOT NULL,
    `location_details` VARCHAR(255) NULL,
    `latitude` DECIMAL(10, 8) NULL,
    `longitude` DECIMAL(11, 8) NULL,
    `start_datetime` DATETIME NOT NULL,
    `end_datetime` DATETIME NOT NULL,
    `requirements` TEXT NULL,
    `notes` TEXT NULL,
    `is_urgent` TINYINT(1) DEFAULT 0,
    `is_special_mission` TINYINT(1) NOT NULL DEFAULT 0,
    `is_locked` TINYINT(1) NOT NULL DEFAULT 0 COMMENT 'When set, only missions_manage admins can add volunteers (manual_add_volunteer) — self-serve apply is blocked on mission-view.php and shift-view.php',
    `is_training` TINYINT(1) NOT NULL DEFAULT 0 COMMENT 'Training exercise: set at creation, never changed; isolated from real stats/points/reports',
    `par_enabled` TINYINT(1) NOT NULL DEFAULT 0 COMMENT 'Automatic PAR (Personnel Accountability Report) dead-man''s switch, set in the console''s Προετοιμασία panel',
    `par_interval_minutes` SMALLINT UNSIGNED NULL DEFAULT 30 COMMENT 'How often (minutes) each Action Room participant is asked to confirm «Είμαστε ΟΚ» while par_enabled',
    `rv_point_label` VARCHAR(255) NULL,
    `radio_channel` VARCHAR(100) NULL,
    `coverage_percentage` INT DEFAULT 0,
    `status` ENUM('DRAFT', 'OPEN', 'CLOSED', 'COMPLETED', 'CANCELED') DEFAULT 'DRAFT',
    `created_by` INT UNSIGNED NULL,
    `responsible_user_id` INT UNSIGNED NULL,
    `cancellation_reason` TEXT NULL,
    `canceled_by` INT UNSIGNED NULL,
    `canceled_at` TIMESTAMP NULL,
    `deleted_at` TIMESTAMP NULL,
    `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    `updated_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    `recurrence_id` INT UNSIGNED NULL,
    `recurrence_instance_date` DATE NULL,
    `visitor_join_token` VARCHAR(64) NULL COMMENT 'Lazily-generated QR/link secret for self-serve Mission Visitor registration — NULL means visitor registration is off for this mission',
    `qr_token` VARCHAR(64) NULL COMMENT 'Lazily-generated secret for the mission-level QR Check-in / «QR Παρουσίας» (one code for every shift; checkin.php auto-matches the scanning volunteer to their shift)',
    `join_qr_token` VARCHAR(64) NULL COMMENT 'Lazily-generated secret for the mission-level QR Συμμετοχής (mission-join.php): scanning it signs the volunteer up on a shift, approved on the spot if it has room',
    FOREIGN KEY (`department_id`) REFERENCES `departments`(`id`) ON DELETE SET NULL,
    FOREIGN KEY (`branch_id`) REFERENCES `departments`(`id`) ON DELETE SET NULL,
    FOREIGN KEY (`mission_type_id`) REFERENCES `mission_types`(`id`) ON DELETE SET NULL,
    FOREIGN KEY (`created_by`) REFERENCES `users`(`id`) ON DELETE SET NULL,
    FOREIGN KEY (`responsible_user_id`) REFERENCES `users`(`id`) ON DELETE SET NULL,
    FOREIGN KEY (`canceled_by`) REFERENCES `users`(`id`) ON DELETE SET NULL,
    INDEX `idx_missions_status` (`status`),
    INDEX `idx_missions_start` (`start_datetime`),
    INDEX `idx_missions_recurrence` (`recurrence_id`),
    INDEX `idx_branch` (`branch_id`),
    UNIQUE KEY `uq_missions_visitor_join_token` (`visitor_join_token`),
    UNIQUE KEY `uq_missions_qr_token` (`qr_token`),
    UNIQUE KEY `uq_missions_join_qr_token` (`join_qr_token`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- =============================================
-- MISSION RECURRENCES TABLE
-- =============================================
CREATE TABLE IF NOT EXISTS `mission_recurrences` (
    `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    `type` ENUM('weekly', 'random_days', 'interval') NOT NULL,
    `weekdays` JSON NULL COMMENT 'ISO weekday numbers [1=Mon..7=Sun]',
    `random_dates` JSON NULL COMMENT 'Array of Y-m-d date strings',
    `interval_days` TINYINT UNSIGNED NULL COMMENT '1-6 days between instances',
    `interval_start_date` DATE NULL,
    `end_date` DATE NOT NULL COMMENT 'Last date to generate instances up to',
    `created_by` INT UNSIGNED NULL,
    `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (`created_by`) REFERENCES `users`(`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- =============================================
-- MISSION DEBRIEFS TABLE
-- =============================================
CREATE TABLE IF NOT EXISTS `mission_debriefs` (
    `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    `mission_id` INT UNSIGNED NOT NULL,
    `submitted_by` INT UNSIGNED NOT NULL,
    `summary` TEXT NOT NULL,
    `objectives_met` ENUM('YES', 'PARTIAL', 'NO') NOT NULL,
    `incidents` TEXT NULL,
    `equipment_issues` TEXT NULL,
    `rating` TINYINT UNSIGNED NOT NULL CHECK (`rating` BETWEEN 1 AND 5),
    `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    `updated_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    FOREIGN KEY (`mission_id`) REFERENCES `missions`(`id`) ON DELETE CASCADE,
    FOREIGN KEY (`submitted_by`) REFERENCES `users`(`id`) ON DELETE CASCADE,
    UNIQUE KEY `unique_mission_debrief` (`mission_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- =============================================
-- MISSION SCORE REVIEWS (admin validation/endorsement of computed mission score)
-- =============================================
CREATE TABLE IF NOT EXISTS `mission_score_reviews` (
    `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    `mission_id` INT UNSIGNED NOT NULL,
    `computed_score` DECIMAL(5,2) NOT NULL,
    `final_score` DECIMAL(5,2) NOT NULL,
    `verdict_note` TEXT NULL,
    `validated_by` INT UNSIGNED NOT NULL,
    `validated_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    `updated_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    FOREIGN KEY (`mission_id`) REFERENCES `missions`(`id`) ON DELETE CASCADE,
    FOREIGN KEY (`validated_by`) REFERENCES `users`(`id`) ON DELETE CASCADE,
    UNIQUE KEY `unique_mission_score_review` (`mission_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- =============================================
-- SHIFTS TABLE
-- =============================================
CREATE TABLE IF NOT EXISTS `shifts` (
    `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    `mission_id` INT UNSIGNED NOT NULL,
    `start_time` DATETIME NOT NULL,
    `end_time` DATETIME NOT NULL,
    `max_volunteers` INT DEFAULT 5,
    `min_volunteers` INT DEFAULT 1,
    `notes` TEXT NULL,
    `qr_token` VARCHAR(64) NULL,
    `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    `updated_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    FOREIGN KEY (`mission_id`) REFERENCES `missions`(`id`) ON DELETE CASCADE,
    INDEX `idx_shifts_mission` (`mission_id`),
    INDEX `idx_shifts_time` (`start_time`),
    UNIQUE KEY `uq_shift_qr_token` (`qr_token`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- =============================================
-- PARTICIPATION REQUESTS TABLE
-- =============================================
CREATE TABLE IF NOT EXISTS `participation_requests` (
    `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    `shift_id` INT UNSIGNED NOT NULL,
    `volunteer_id` INT UNSIGNED NOT NULL,
    `status` ENUM('PENDING', 'APPROVED', 'REJECTED', 'CANCELED_BY_USER', 'CANCELED_BY_ADMIN') DEFAULT 'PENDING',
    `notes` TEXT NULL,
    `rejection_reason` TEXT NULL,
    `decided_by` INT UNSIGNED NULL,
    `decided_at` TIMESTAMP NULL,
    `points_awarded` TINYINT(1) DEFAULT 0,
    `attended` TINYINT(1) DEFAULT 0,
    `is_training` TINYINT(1) NOT NULL DEFAULT 0 COMMENT 'Copied from missions.is_training by trg_pr_set_training',
    `override_mission_type_id` INT UNSIGNED NULL DEFAULT NULL COMMENT 'Per-participant hour-category override; NULL = use the mission''s own type (or the role-based school-training default, see effectiveMissionTypeSql())',
    `actual_hours` DECIMAL(5, 2) NULL,
    `actual_start_time` TIME NULL,
    `actual_end_time` TIME NULL,
    `admin_notes` TEXT NULL,
    `attendance_confirmed_at` TIMESTAMP NULL,
    `attendance_confirmed_by` INT UNSIGNED NULL,
    `field_status` ENUM('on_way','on_site','needs_help') NULL DEFAULT NULL,
    `field_status_updated_at` TIMESTAMP NULL,
    `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    `updated_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    FOREIGN KEY (`shift_id`) REFERENCES `shifts`(`id`) ON DELETE CASCADE,
    FOREIGN KEY (`volunteer_id`) REFERENCES `users`(`id`) ON DELETE CASCADE,
    FOREIGN KEY (`decided_by`) REFERENCES `users`(`id`) ON DELETE SET NULL,
    FOREIGN KEY (`attendance_confirmed_by`) REFERENCES `users`(`id`) ON DELETE SET NULL,
    FOREIGN KEY (`override_mission_type_id`) REFERENCES `mission_types`(`id`) ON DELETE SET NULL,
    UNIQUE KEY `unique_participation` (`shift_id`, `volunteer_id`),
    INDEX `idx_participation_status` (`status`),
    INDEX `idx_participation_volunteer` (`volunteer_id`),
    INDEX `idx_pr_training` (`volunteer_id`, `is_training`, `attended`),
    INDEX `idx_pr_vol_attended` (`volunteer_id`, `attended`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TRIGGER IF EXISTS `trg_pr_set_training`;
CREATE TRIGGER `trg_pr_set_training`
BEFORE INSERT ON `participation_requests`
FOR EACH ROW
  SET NEW.is_training = COALESCE(
      (SELECT m.is_training FROM shifts s JOIN missions m ON m.id = s.mission_id WHERE s.id = NEW.shift_id),
      0);

-- =============================================
-- VEHICLES TABLE (Fleet management, M1)
-- =============================================
CREATE TABLE IF NOT EXISTS `vehicles` (
    `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    `plate_number` VARCHAR(20) NOT NULL,
    `label` VARCHAR(100) NOT NULL,
    `type` ENUM('car','motorbike','van','truck','boat','other') NOT NULL DEFAULT 'car',
    `department_id` INT UNSIGNED NULL,
    `odometer_value` DECIMAL(10, 1) NULL,
    `odometer_unit` ENUM('km','engine_hours') NOT NULL DEFAULT 'km',
    `fuel_type` VARCHAR(30) NULL,
    `seats` TINYINT UNSIGNED NULL,
    `status` ENUM('available','maintenance','out_of_service') NOT NULL DEFAULT 'available',
    `notes` TEXT NULL,
    `is_active` TINYINT(1) DEFAULT 1,
    `created_by` INT UNSIGNED NULL,
    `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    `updated_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,

    UNIQUE KEY `unique_plate_number` (`plate_number`),
    FOREIGN KEY (`department_id`) REFERENCES `departments`(`id`) ON DELETE SET NULL,
    FOREIGN KEY (`created_by`) REFERENCES `users`(`id`) ON DELETE SET NULL,
    INDEX `idx_vehicles_status` (`status`),
    INDEX `idx_vehicles_active` (`is_active`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- =============================================
-- SHIFT VEHICLES TABLE (vehicle assigned to a shift)
-- =============================================
CREATE TABLE IF NOT EXISTS `shift_vehicles` (
    `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    `shift_id` INT UNSIGNED NOT NULL,
    `vehicle_id` INT UNSIGNED NOT NULL,
    `assigned_by` INT UNSIGNED NULL,
    `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,

    FOREIGN KEY (`shift_id`) REFERENCES `shifts`(`id`) ON DELETE CASCADE,
    FOREIGN KEY (`vehicle_id`) REFERENCES `vehicles`(`id`) ON DELETE CASCADE,
    FOREIGN KEY (`assigned_by`) REFERENCES `users`(`id`) ON DELETE SET NULL,
    UNIQUE KEY `unique_shift_vehicle` (`shift_id`, `vehicle_id`),
    INDEX `idx_shift_vehicles_vehicle` (`vehicle_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- =============================================
-- VEHICLE CHECKLIST ITEMS TABLE (Fleet management, M2)
-- =============================================
CREATE TABLE IF NOT EXISTS `vehicle_checklist_items` (
    `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    `type` ENUM('car','motorbike','van','truck','boat','other') NULL,
    `label` VARCHAR(255) NOT NULL,
    `sort_order` INT DEFAULT 0,
    `is_active` TINYINT(1) DEFAULT 1,
    `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,

    INDEX `idx_checklist_items_type` (`type`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- =============================================
-- VEHICLE HANDOVERS TABLE (checkout / check-in)
-- =============================================
CREATE TABLE IF NOT EXISTS `vehicle_handovers` (
    `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    `vehicle_id` INT UNSIGNED NOT NULL,
    `shift_id` INT UNSIGNED NULL,
    `checkout_by` INT UNSIGNED NULL,
    `checkout_at` DATETIME NOT NULL,
    `checkout_km` DECIMAL(10, 1) NULL,
    `checkout_fuel_level` TINYINT UNSIGNED NULL,
    `checkout_notes` TEXT NULL,
    `checkin_by` INT UNSIGNED NULL,
    `checkin_at` DATETIME NULL,
    `checkin_km` DECIMAL(10, 1) NULL,
    `checkin_fuel_level` TINYINT UNSIGNED NULL,
    `checkin_notes` TEXT NULL,
    `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,

    FOREIGN KEY (`vehicle_id`) REFERENCES `vehicles`(`id`) ON DELETE CASCADE,
    FOREIGN KEY (`shift_id`) REFERENCES `shifts`(`id`) ON DELETE SET NULL,
    FOREIGN KEY (`checkout_by`) REFERENCES `users`(`id`) ON DELETE SET NULL,
    FOREIGN KEY (`checkin_by`) REFERENCES `users`(`id`) ON DELETE SET NULL,
    INDEX `idx_handovers_vehicle_open` (`vehicle_id`, `checkin_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- =============================================
-- VEHICLE HANDOVER CHECKS TABLE (checklist ticks)
-- =============================================
CREATE TABLE IF NOT EXISTS `vehicle_handover_checks` (
    `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    `handover_id` INT UNSIGNED NOT NULL,
    `checklist_item_id` INT UNSIGNED NOT NULL,
    `stage` ENUM('checkout','checkin') NOT NULL,
    `status` ENUM('ok','damaged','missing') NOT NULL DEFAULT 'ok',
    `note` VARCHAR(255) NULL,

    FOREIGN KEY (`handover_id`) REFERENCES `vehicle_handovers`(`id`) ON DELETE CASCADE,
    FOREIGN KEY (`checklist_item_id`) REFERENCES `vehicle_checklist_items`(`id`) ON DELETE CASCADE,
    UNIQUE KEY `unique_handover_check` (`handover_id`, `checklist_item_id`, `stage`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- =============================================
-- VEHICLE REFUELS TABLE (Fleet management, M3)
-- =============================================
CREATE TABLE IF NOT EXISTS `vehicle_refuels` (
    `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    `vehicle_id` INT UNSIGNED NOT NULL,
    `liters` DECIMAL(6, 2) NULL,
    `cost` DECIMAL(8, 2) NULL,
    `odometer_value` DECIMAL(10, 1) NULL,
    `station` VARCHAR(255) NULL,
    `user_id` INT UNSIGNED NULL,
    `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,

    FOREIGN KEY (`vehicle_id`) REFERENCES `vehicles`(`id`) ON DELETE CASCADE,
    FOREIGN KEY (`user_id`) REFERENCES `users`(`id`) ON DELETE SET NULL,
    INDEX `idx_refuels_vehicle` (`vehicle_id`, `created_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- =============================================
-- VEHICLE MAINTENANCE TABLE (cost log)
-- =============================================
CREATE TABLE IF NOT EXISTS `vehicle_maintenance` (
    `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    `vehicle_id` INT UNSIGNED NOT NULL,
    `type` ENUM('scheduled','repair','inspection') NOT NULL DEFAULT 'repair',
    `description` TEXT NULL,
    `cost` DECIMAL(8, 2) NULL,
    `workshop` VARCHAR(255) NULL,
    `odometer_value` DECIMAL(10, 1) NULL,
    `status` ENUM('open','done') NOT NULL DEFAULT 'open',
    `opened_by` INT UNSIGNED NULL,
    `opened_at` DATETIME NOT NULL,
    `closed_by` INT UNSIGNED NULL,
    `closed_at` DATETIME NULL,
    `notes` TEXT NULL,
    `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,

    FOREIGN KEY (`vehicle_id`) REFERENCES `vehicles`(`id`) ON DELETE CASCADE,
    FOREIGN KEY (`opened_by`) REFERENCES `users`(`id`) ON DELETE SET NULL,
    FOREIGN KEY (`closed_by`) REFERENCES `users`(`id`) ON DELETE SET NULL,
    INDEX `idx_maintenance_vehicle_status` (`vehicle_id`, `status`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `vehicle_ping_tokens` (
    `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    `vehicle_id` INT UNSIGNED NOT NULL,
    `token_hash` CHAR(64) NOT NULL,
    `label` VARCHAR(100) NULL,
    `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    `last_used_at` TIMESTAMP NULL,
    `revoked_at` TIMESTAMP NULL,

    FOREIGN KEY (`vehicle_id`) REFERENCES `vehicles`(`id`) ON DELETE CASCADE,
    UNIQUE KEY `unique_vehicle_ping_token_hash` (`token_hash`),
    INDEX `idx_vehicle_ping_tokens_vehicle` (`vehicle_id`, `revoked_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `vehicle_pings` (
    `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    `vehicle_id` INT UNSIGNED NOT NULL,
    `lat` DECIMAL(10, 8) NOT NULL,
    `lng` DECIMAL(11, 8) NOT NULL,
    `accuracy_meters` DECIMAL(8, 2) NULL,
    `speed_mps` DECIMAL(6, 2) NULL,
    `heading_deg` DECIMAL(5, 1) NULL,
    `source` VARCHAR(50) NULL,
    `recorded_at` TIMESTAMP NULL,
    `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,

    FOREIGN KEY (`vehicle_id`) REFERENCES `vehicles`(`id`) ON DELETE CASCADE,
    INDEX `idx_vehicle_pings_vehicle_time` (`vehicle_id`, `created_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- =============================================
-- ACHIEVEMENTS TABLE
-- =============================================
CREATE TABLE IF NOT EXISTS `achievements` (
    `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    `code` VARCHAR(50) NOT NULL UNIQUE,
    `name` VARCHAR(100) NOT NULL,
    `description` TEXT NULL,
    `category` VARCHAR(50) DEFAULT 'milestone',
    `icon` VARCHAR(50) DEFAULT '🏆',
    `required_points` INT DEFAULT 0,
    `threshold` INT DEFAULT 0,
    `is_active` TINYINT(1) DEFAULT 1,
    `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- =============================================
-- USER ACHIEVEMENTS (PIVOT)
-- =============================================
CREATE TABLE IF NOT EXISTS `user_achievements` (
    `user_id` INT UNSIGNED NOT NULL,
    `achievement_id` INT UNSIGNED NOT NULL,
    `earned_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    `notified` TINYINT(1) NOT NULL DEFAULT 0,
    PRIMARY KEY (`user_id`, `achievement_id`),
    FOREIGN KEY (`user_id`) REFERENCES `users`(`id`) ON DELETE CASCADE,
    FOREIGN KEY (`achievement_id`) REFERENCES `achievements`(`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- =============================================
-- VOLUNTEER POINTS TABLE
-- =============================================
CREATE TABLE IF NOT EXISTS `volunteer_points` (
    `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    `user_id` INT UNSIGNED NOT NULL,
    `points` INT NOT NULL,
    `reason` VARCHAR(50) NOT NULL,
    `description` TEXT NULL,
    `pointable_type` VARCHAR(100) NULL,
    `pointable_id` INT UNSIGNED NULL,
    `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (`user_id`) REFERENCES `users`(`id`) ON DELETE CASCADE,
    INDEX `idx_points_user` (`user_id`),
    INDEX `idx_points_created` (`created_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- =============================================
-- DOCUMENTS TABLE
-- =============================================
CREATE TABLE IF NOT EXISTS `documents` (
    `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    `documentable_type` VARCHAR(100) NOT NULL,
    `documentable_id` INT UNSIGNED NOT NULL,
    `title` VARCHAR(255) NOT NULL,
    `filename` VARCHAR(255) NOT NULL,
    `filepath` VARCHAR(500) NOT NULL,
    `mime_type` VARCHAR(100) NULL,
    `file_size` INT UNSIGNED NULL,
    `uploaded_by` INT UNSIGNED NULL,
    `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (`uploaded_by`) REFERENCES `users`(`id`) ON DELETE SET NULL,
    INDEX `idx_documents_type` (`documentable_type`, `documentable_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- =============================================
-- NOTIFICATIONS TABLE
-- =============================================
CREATE TABLE IF NOT EXISTS `notifications` (
    `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    `user_id` INT UNSIGNED NOT NULL,
    `type` VARCHAR(50) NOT NULL,
    `title` VARCHAR(255) NOT NULL,
    `message` TEXT NULL,
    `data` JSON NULL,
    -- Generated column mirroring data's own 'bannerMission' JSON field — War
    -- Room's live banner query (war-room.php) used to filter directly on
    -- JSON_EXTRACT(data, '$.bannerMission'), which no index can support, so
    -- every poll tick from every open tab did a full scan of that user's
    -- entire notification history. This is indexed below instead.
    `banner_mission_id` INT UNSIGNED GENERATED ALWAYS AS (JSON_EXTRACT(`data`, '$.bannerMission')) VIRTUAL,
    `read_at` TIMESTAMP NULL,
    `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (`user_id`) REFERENCES `users`(`id`) ON DELETE CASCADE,
    INDEX `idx_notifications_user` (`user_id`, `read_at`),
    INDEX `idx_notifications_banner` (`user_id`, `banner_mission_id`, `id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- =============================================
-- AUDIT LOGS TABLE
-- =============================================
CREATE TABLE IF NOT EXISTS `audit_logs` (
    `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    `user_id` INT UNSIGNED NULL,
    `action` VARCHAR(50) NOT NULL,
    `table_name` VARCHAR(100) NULL,
    `record_id` INT UNSIGNED NULL,
    `notes` TEXT NULL,
    `ip_address` VARCHAR(45) NULL,
    `user_agent` TEXT NULL,
    `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (`user_id`) REFERENCES `users`(`id`) ON DELETE SET NULL,
    INDEX `idx_audit_user` (`user_id`),
    INDEX `idx_audit_table` (`table_name`, `record_id`),
    INDEX `idx_audit_action` (`action`),
    INDEX `idx_audit_created` (`created_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- =============================================
-- SETTINGS TABLE
-- =============================================
CREATE TABLE IF NOT EXISTS `settings` (
    `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    `setting_key` VARCHAR(100) NOT NULL UNIQUE,
    `setting_value` TEXT NULL,
    `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    `updated_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- =============================================
-- EMAIL TEMPLATES TABLE
-- =============================================
CREATE TABLE IF NOT EXISTS `email_templates` (
    `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    `code` VARCHAR(50) NOT NULL UNIQUE,
    `name` VARCHAR(100) NOT NULL,
    `subject` VARCHAR(255) NOT NULL,
    `body_html` TEXT NOT NULL,
    `description` TEXT NULL,
    `available_variables` TEXT NULL,
    `is_active` TINYINT(1) DEFAULT 1,
    `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    `updated_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- =============================================
-- NOTIFICATION SETTINGS TABLE
-- =============================================
CREATE TABLE IF NOT EXISTS `notification_settings` (
    `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    `code` VARCHAR(50) NOT NULL UNIQUE,
    `name` VARCHAR(100) NOT NULL,
    `description` TEXT NULL,
    `email_enabled` TINYINT(1) DEFAULT 1,
    `email_template_id` INT UNSIGNED NULL,
    `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    `updated_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    FOREIGN KEY (`email_template_id`) REFERENCES `email_templates`(`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- =============================================
-- USER NOTIFICATION PREFERENCES TABLE
-- =============================================
CREATE TABLE IF NOT EXISTS `user_notification_preferences` (
    `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    `user_id` INT UNSIGNED NOT NULL,
    `notification_code` VARCHAR(50) NOT NULL,
    `email_enabled` TINYINT(1) NOT NULL DEFAULT 1,
    `in_app_enabled` TINYINT(1) NOT NULL DEFAULT 1,
    `push_enabled` TINYINT(1) NOT NULL DEFAULT 1,
    `updated_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY `uq_user_notif` (`user_id`, `notification_code`),
    FOREIGN KEY (`user_id`) REFERENCES `users`(`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- =============================================
-- WAR ROOM LAYOUTS TABLE
-- =============================================
CREATE TABLE IF NOT EXISTS `war_room_layouts` (
    `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    `user_id` INT UNSIGNED NOT NULL,
    `layout_json` JSON NOT NULL,
    `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    `updated_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY `uq_war_room_layouts_user` (`user_id`),
    FOREIGN KEY (`user_id`) REFERENCES `users`(`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- =============================================
-- VOLUNTEER DOCUMENTS TABLE
-- =============================================
CREATE TABLE IF NOT EXISTS `volunteer_documents` (
    `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    `user_id` INT UNSIGNED NOT NULL,
    `label` VARCHAR(255) NOT NULL,
    `original_name` VARCHAR(255) NOT NULL,
    `stored_name` VARCHAR(255) NOT NULL,
    `mime_type` VARCHAR(100) NOT NULL,
    `file_size` INT NOT NULL DEFAULT 0,
    `uploaded_by` INT UNSIGNED NOT NULL,
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    KEY `idx_vd_user_id` (`user_id`),
    FOREIGN KEY (`user_id`) REFERENCES `users`(`id`) ON DELETE CASCADE,
    FOREIGN KEY (`uploaded_by`) REFERENCES `users`(`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- =============================================
-- VOLUNTEER POSITIONS TABLE
-- =============================================
CREATE TABLE IF NOT EXISTS `volunteer_positions` (
    `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    `name` VARCHAR(100) NOT NULL,
    `color` VARCHAR(20) DEFAULT 'secondary',
    `icon` VARCHAR(50) NULL,
    `description` TEXT NULL,
    `is_active` TINYINT(1) DEFAULT 1,
    `sort_order` INT DEFAULT 0,
    `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    `updated_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- =============================================
-- SKILL CATEGORIES TABLE
-- =============================================
CREATE TABLE IF NOT EXISTS `skill_categories` (
    `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    `name` VARCHAR(100) NOT NULL UNIQUE,
    `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- =============================================
-- PASSWORD RESET TOKENS TABLE
-- =============================================
CREATE TABLE IF NOT EXISTS `password_reset_tokens` (
    `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    `user_id` INT UNSIGNED NOT NULL,
    `token` VARCHAR(100) NOT NULL UNIQUE,
    `expires_at` DATETIME NOT NULL,
    `used_at` TIMESTAMP NULL,
    `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (`user_id`) REFERENCES `users`(`id`) ON DELETE CASCADE,
    INDEX `idx_prt_token` (`token`),
    INDEX `idx_prt_user` (`user_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- =============================================
-- CERTIFICATE TYPES TABLE
-- =============================================
CREATE TABLE IF NOT EXISTS `certificate_types` (
    `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    `name` VARCHAR(150) NOT NULL,
    `description` TEXT NULL,
    `default_validity_months` INT UNSIGNED NULL COMMENT 'NULL = no expiry',
    `is_required` TINYINT(1) NOT NULL DEFAULT 0,
    `is_active` TINYINT(1) NOT NULL DEFAULT 1,
    `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    `updated_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- =============================================
-- VOLUNTEER CERTIFICATES TABLE
-- =============================================
CREATE TABLE IF NOT EXISTS `volunteer_certificates` (
    `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    `user_id` INT UNSIGNED NOT NULL,
    `certificate_type_id` INT UNSIGNED NOT NULL,
    `issue_date` DATE NOT NULL,
    `expiry_date` DATE NULL COMMENT 'NULL = never expires',
    `issuing_body` VARCHAR(255) NULL,
    `certificate_number` VARCHAR(100) NULL,
    `document_id` INT UNSIGNED NULL,
    `notes` TEXT NULL,
    `reminder_sent_30` TINYINT(1) NOT NULL DEFAULT 0,
    `reminder_sent_7` TINYINT(1) NOT NULL DEFAULT 0,
    `created_by` INT UNSIGNED NULL,
    `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    `updated_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY `uq_user_cert` (`user_id`, `certificate_type_id`),
    FOREIGN KEY (`user_id`) REFERENCES `users`(`id`) ON DELETE CASCADE,
    FOREIGN KEY (`certificate_type_id`) REFERENCES `certificate_types`(`id`) ON DELETE RESTRICT,
    FOREIGN KEY (`document_id`) REFERENCES `volunteer_documents`(`id`) ON DELETE SET NULL,
    FOREIGN KEY (`created_by`) REFERENCES `users`(`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- =============================================
-- DEFAULT DATA
-- =============================================

-- Default departments
INSERT INTO `departments` (`name`, `description`) VALUES
('Γενικός Εθελοντισμός', 'Γενικές εθελοντικές δράσεις'),
('Υγειονομική Κάλυψη', 'Υγειονομικές αποστολές και παροχή πρώτων βοηθειών'),
('Περιβαλλοντικές Δράσεις', 'Δράσεις για το περιβάλλον'),
('Κοινωνική Αλληλεγγύη', 'Δράσεις κοινωνικής αλληλεγγύης');

-- Default skills
INSERT INTO `skills` (`name`, `category`) VALUES
('Πρώτες Βοήθειες', 'Υγεία'),
('Νοσηλευτική', 'Υγεία'),
('Οδήγηση', 'Μεταφορές'),
('Οδήγηση Μοτοσυκλέτας', 'Μεταφορές'),
('Οργάνωση Εκδηλώσεων', 'Διοίκηση'),
('Διαχείριση Κρίσεων', 'Διοίκηση'),
('Επικοινωνία', 'Γενικά'),
('Ξένες Γλώσσες', 'Γενικά'),
('Φωτογραφία', 'Τεχνικά'),
('Πληροφορική', 'Τεχνικά');

-- Default achievements
INSERT INTO `achievements` (`code`, `name`, `description`, `category`, `icon`, `required_points`, `threshold`) VALUES
('first_shift',    'Πρώτη Βάρδια',            'Ολοκλήρωσε την πρώτη σου βάρδια',                 'milestone', '⭐', 0,    1   ),
('first_mission',  'Πρώτη Αποστολή',          'Ολοκλήρωσε την πρώτη σου αποστολή',               'milestone', '🚀', 0,    1   ),
('shifts_5',       '5 Βάρδιες',               'Ολοκλήρωσε 5 βάρδιες',                            'shifts',    '📅', 0,    5   ),
('shifts_10',      '10 Βάρδιες',              'Ολοκλήρωσε 10 βάρδιες',                           'shifts',    '📅', 0,    10  ),
('shifts_25',      '25 Βάρδιες',              'Ολοκλήρωσε 25 βάρδιες',                           'shifts',    '📅', 0,    25  ),
('shifts_50',      '50 Βάρδιες',              'Ολοκλήρωσε 50 βάρδιες',                           'shifts',    '🎯', 0,    50  ),
('shifts_100',     '100 Βάρδιες',             'Ολοκλήρωσε 100 βάρδιες',                          'shifts',    '🏅', 0,    100 ),
('missions_3',     '3 Αποστολές',             'Ολοκλήρωσε 3 αποστολές',                          'missions',  '📋', 0,    3   ),
('missions_10',    '10 Αποστολές',            'Ολοκλήρωσε 10 αποστολές',                         'missions',  '🌟', 0,    10  ),
('missions_25',    '25 Αποστολές',            'Ολοκλήρωσε 25 αποστολές',                         'missions',  '💫', 0,    25  ),
('missions_50',    '50 Αποστολές',            'Ολοκλήρωσε 50 αποστολές',                         'missions',  '🏆', 0,    50  ),
('hours_10',       '10 Ώρες',                 'Συμπλήρωσε 10 ώρες εθελοντισμού',                'hours',     '⏰', 0,    10  ),
('hours_50',       '50 Ώρες',                 'Συμπλήρωσε 50 ώρες εθελοντισμού',                'hours',     '⏰', 0,    50  ),
('hours_100',      '100 Ώρες',                'Συμπλήρωσε 100 ώρες εθελοντισμού',               'hours',     '⏰', 0,    100 ),
('hours_250',      '250 Ώρες',                'Συμπλήρωσε 250 ώρες εθελοντισμού',               'hours',     '🏆', 0,    250 ),
('hours_500',      '500 Ώρες',                'Συμπλήρωσε 500 ώρες εθελοντισμού',               'hours',     '⚡', 0,    500 ),
('hours_1000',     '1000 Ώρες',               'Συμπλήρωσε 1000 ώρες εθελοντισμού',              'hours',     '💎', 0,    1000),
('points_100',     '100 Πόντοι',              'Συγκέντρωσε 100 πόντους',                         'points',    '💯', 100,  0   ),
('points_500',     '500 Πόντοι',              'Συγκέντρωσε 500 πόντους',                         'points',    '🌟', 500,  0   ),
('points_1000',    '1000 Πόντοι',             'Συγκέντρωσε 1000 πόντους',                        'points',    '👑', 1000, 0   ),
('points_2000',    '2000 Πόντοι',             'Συγκέντρωσε 2000 πόντους',                        'points',    '🎖️',2000, 0   ),
('points_5000',    '5000 Πόντοι',             'Συγκέντρωσε 5000 πόντους',                        'points',    '🥇', 5000, 0   ),
('weekend_warrior','Πολεμιστής Σ/Κ',          'Ολοκλήρωσε 10 βάρδιες Σαββατοκύριακου',          'special',   '☀️', 0,    10  ),
('night_owl',      'Νυχτοπούλι',              'Ολοκλήρωσε 10 νυχτερινές βάρδιες',               'special',   '🌙', 0,    10  ),
('medical_hero',   'Ήρωας Υγείας',            'Ολοκλήρωσε 10 υγειονομικές αποστολές',           'special',   '❤️', 0,    10  ),
('early_bird',     'Πτηνό της Αυγής',         'Ολοκλήρωσε 5 βάρδιες πριν τις 8:00',             'special',   '🌅', 0,    5   ),
('dedicated',      'Αφοσιωμένος',             'Συμμετοχή σε 5+ διαφορετικούς μήνες',            'special',   '🗓️', 0,   5   ),
('loyal_member',   'Πιστό Μέλος',             'Μέλος της ομάδας για 1+ χρόνο',                  'special',   '💙', 0,    365 ),
('rescuer_elite',  'Ελίτ Διασώστης',          '250+ ώρες εθελοντισμού και 50+ αποστολές',       'special',   '⭐', 0,    0   );

-- Default admin user (password: admin123)
INSERT INTO `users` (`name`, `email`, `password`, `role`, `is_active`) VALUES
('Διαχειριστής', 'admin@volunteerops.gr', '$2y$10$92IXUNpkjO0rOQ5byMi.Ye4oKoEa3Ro9llC/.og/at2.uheWG/igi', 'SYSTEM_ADMIN', 1);

-- Default settings
INSERT INTO `settings` (`setting_key`, `setting_value`) VALUES
('app_name', 'VolunteerOps'),
('app_description', 'Σύστημα Διαχείρισης Εθελοντών'),
('points_per_hour', '10'),
('weekend_multiplier', '1.5'),
('night_multiplier', '1.5'),
('medical_multiplier', '2.0'),
('registration_enabled', '1'),
('require_approval', '0'),
('maintenance_mode', '0'),
('timezone', 'Europe/Athens'),
('date_format', 'd/m/Y'),
('smtp_host', ''),
('smtp_port', '587'),
('smtp_username', ''),
('smtp_password', ''),
('smtp_encryption', 'tls'),
('smtp_from_email', ''),
('smtp_from_name', 'VolunteerOps');

-- Default email templates
INSERT INTO `email_templates` (`code`, `name`, `subject`, `body_html`, `description`, `available_variables`) VALUES
('welcome', 'Καλωσόρισμα', 'Καλώς ήρθατε στο {{app_name}}!', 
'<div style=\"font-family: Arial, sans-serif; max-width: 600px; margin: 0 auto;\">
    <div style=\"background: #3498db; color: white; padding: 20px; text-align: center;\">
        <h1>{{app_name}}</h1>
    </div>
    <div style=\"padding: 30px; background: #fff;\">
        <h2>Καλώς ήρθατε, {{user_name}}!</h2>
        <p>Ευχαριστούμε για την εγγραφή σας στην πλατφόρμα εθελοντισμού.</p>
        <p>Μπορείτε τώρα να:</p>
        <ul>
            <li>Δείτε τις διαθέσιμες αποστολές</li>
            <li>Δηλώσετε συμμετοχή σε βάρδιες</li>
            <li>Κερδίσετε πόντους και επιτεύγματα</li>
        </ul>
        <p style=\"text-align: center; margin-top: 30px;\">
            <a href=\"{{login_url}}\" style=\"background: #3498db; color: white; padding: 12px 30px; text-decoration: none; border-radius: 5px;\">Σύνδεση</a>
        </p>
    </div>
    <div style=\"padding: 15px; background: #f8f9fa; text-align: center; font-size: 12px; color: #666;\">
        {{app_name}} - Σύστημα Διαχείρισης Εθελοντών
    </div>
</div>', 
'Αποστέλλεται σε νέους χρήστες μετά την εγγραφή', 
'{{app_name}}, {{user_name}}, {{user_email}}, {{login_url}}'),

('participation_approved', 'Έγκριση Συμμετοχής', 'Η συμμετοχή σας εγκρίθηκε - {{mission_title}}',
'<div style=\"font-family: Arial, sans-serif; max-width: 600px; margin: 0 auto;\">
    <div style=\"background: #27ae60; color: white; padding: 20px; text-align: center;\">
        <h1>✓ Εγκρίθηκε!</h1>
    </div>
    <div style=\"padding: 30px; background: #fff;\">
        <h2>Γεια σας {{user_name}},</h2>
        <p>Η συμμετοχή σας στη βάρδια εγκρίθηκε!</p>
        <div style=\"background: #f8f9fa; padding: 20px; border-radius: 8px; margin: 20px 0;\">
            <p><strong>Αποστολή:</strong> {{mission_title}}</p>
            <p><strong>Βάρδια:</strong> {{shift_date}} ({{shift_time}})</p>
            <p><strong>Τοποθεσία:</strong> {{location}}</p>
        </div>
        <p>Παρακαλούμε να είστε στην τοποθεσία έγκαιρα.</p>
    </div>
    <div style=\"padding: 15px; background: #f8f9fa; text-align: center; font-size: 12px; color: #666;\">
        {{app_name}}
    </div>
</div>',
'Αποστέλλεται όταν εγκρίνεται η συμμετοχή εθελοντή σε βάρδια',
'{{app_name}}, {{user_name}}, {{mission_title}}, {{shift_date}}, {{shift_time}}, {{location}}'),

('participation_rejected', 'Απόρριψη Συμμετοχής', 'Η συμμετοχή σας δεν εγκρίθηκε - {{mission_title}}',
'<div style=\"font-family: Arial, sans-serif; max-width: 600px; margin: 0 auto;\">
    <div style=\"background: #e74c3c; color: white; padding: 20px; text-align: center;\">
        <h1>Ενημέρωση Συμμετοχής</h1>
    </div>
    <div style=\"padding: 30px; background: #fff;\">
        <h2>Γεια σας {{user_name}},</h2>
        <p>Δυστυχώς η αίτηση συμμετοχής σας δεν μπόρεσε να εγκριθεί.</p>
        <div style=\"background: #f8f9fa; padding: 20px; border-radius: 8px; margin: 20px 0;\">
            <p><strong>Αποστολή:</strong> {{mission_title}}</p>
            <p><strong>Βάρδια:</strong> {{shift_date}}</p>
        </div>
        <p>Μπορείτε να δηλώσετε συμμετοχή σε άλλες διαθέσιμες βάρδιες.</p>
    </div>
    <div style=\"padding: 15px; background: #f8f9fa; text-align: center; font-size: 12px; color: #666;\">
        {{app_name}}
    </div>
</div>',
'Αποστέλλεται όταν απορρίπτεται η συμμετοχή εθελοντή',
'{{app_name}}, {{user_name}}, {{mission_title}}, {{shift_date}}'),

('shift_reminder', 'Υπενθύμιση Βάρδιας', 'Υπενθύμιση: Αύριο έχετε βάρδια - {{mission_title}}',
'<div style=\"font-family: Arial, sans-serif; max-width: 600px; margin: 0 auto;\">
    <div style=\"background: #f39c12; color: white; padding: 20px; text-align: center;\">
        <h1>⏰ Υπενθύμιση</h1>
    </div>
    <div style=\"padding: 30px; background: #fff;\">
        <h2>Γεια σας {{user_name}},</h2>
        <p>Σας υπενθυμίζουμε ότι αύριο έχετε βάρδια.</p>
        <div style=\"background: #f8f9fa; padding: 20px; border-radius: 8px; margin: 20px 0;\">
            <p><strong>Αποστολή:</strong> {{mission_title}}</p>
            <p><strong>Ημερομηνία:</strong> {{shift_date}}</p>
            <p><strong>Ώρα:</strong> {{shift_time}}</p>
            <p><strong>Τοποθεσία:</strong> {{location}}</p>
        </div>
        <p>Σε περίπτωση αδυναμίας, παρακαλούμε ενημερώστε μας έγκαιρα.</p>
    </div>
    <div style=\"padding: 15px; background: #f8f9fa; text-align: center; font-size: 12px; color: #666;\">
        {{app_name}}
    </div>
</div>',
'Αποστέλλεται την προηγούμενη μέρα της βάρδιας',
'{{app_name}}, {{user_name}}, {{mission_title}}, {{shift_date}}, {{shift_time}}, {{location}}'),

('new_mission', 'Νέα Αποστολή', 'Νέα αποστολή: {{mission_title}}',
'<div style=\"font-family: Arial, sans-serif; max-width: 600px; margin: 0 auto;\">
    <div style=\"background: #3498db; color: white; padding: 20px; text-align: center;\">
        <h1>🚀 Νέα Αποστολή!</h1>
    </div>
    <div style=\"padding: 30px; background: #fff;\">
        <h2>{{mission_title}}</h2>
        <p>{{mission_description}}</p>
        <div style=\"background: #f8f9fa; padding: 20px; border-radius: 8px; margin: 20px 0;\">
            <p><strong>Τοποθεσία:</strong> {{location}}</p>
            <p><strong>Περίοδος:</strong> {{start_date}} - {{end_date}}</p>
        </div>
        <p style=\"text-align: center; margin-top: 30px;\">
            <a href=\"{{mission_url}}\" style=\"background: #3498db; color: white; padding: 12px 30px; text-decoration: none; border-radius: 5px;\">Δήλωση Συμμετοχής</a>
        </p>
    </div>
    <div style=\"padding: 15px; background: #f8f9fa; text-align: center; font-size: 12px; color: #666;\">
        {{app_name}}
    </div>
</div>',
'Αποστέλλεται σε εθελοντές όταν δημοσιεύεται νέα αποστολή',
'{{app_name}}, {{mission_title}}, {{mission_description}}, {{location}}, {{start_date}}, {{end_date}}, {{mission_url}}'),

('mission_canceled', 'Ακύρωση Αποστολής', 'Ακυρώθηκε η αποστολή: {{mission_title}}',
'<div style=\"font-family: Arial, sans-serif; max-width: 600px; margin: 0 auto;\">
    <div style=\"background: #e74c3c; color: white; padding: 20px; text-align: center;\">
        <h1>Ακύρωση Αποστολής</h1>
    </div>
    <div style=\"padding: 30px; background: #fff;\">
        <h2>Γεια σας {{user_name}},</h2>
        <p>Σας ενημερώνουμε ότι η παρακάτω αποστολή ακυρώθηκε:</p>
        <div style=\"background: #f8f9fa; padding: 20px; border-radius: 8px; margin: 20px 0;\">
            <p><strong>Αποστολή:</strong> {{mission_title}}</p>
        </div>
        <p>Ζητούμε συγγνώμη για την όποια αναστάτωση.</p>
    </div>
    <div style=\"padding: 15px; background: #f8f9fa; text-align: center; font-size: 12px; color: #666;\">
        {{app_name}}
    </div>
</div>',
'Αποστέλλεται σε εθελοντές όταν ακυρώνεται αποστολή που είχαν δηλώσει συμμετοχή',
'{{app_name}}, {{user_name}}, {{mission_title}}'),

('shift_canceled', 'Ακύρωση Βάρδιας', 'Ακυρώθηκε η βάρδια: {{shift_date}} - {{mission_title}}',
'<div style=\"font-family: Arial, sans-serif; max-width: 600px; margin: 0 auto;\">
    <div style=\"background: #e74c3c; color: white; padding: 20px; text-align: center;\">
        <h1>Ακύρωση Βάρδιας</h1>
    </div>
    <div style=\"padding: 30px; background: #fff;\">
        <h2>Γεια σας {{user_name}},</h2>
        <p>Σας ενημερώνουμε ότι η βάρδια στην οποία είχατε δηλώσει συμμετοχή ακυρώθηκε:</p>
        <div style=\"background: #f8f9fa; padding: 20px; border-radius: 8px; margin: 20px 0;\">
            <p><strong>Αποστολή:</strong> {{mission_title}}</p>
            <p><strong>Βάρδια:</strong> {{shift_date}} ({{shift_time}})</p>
        </div>
        <p>Ζητούμε συγγνώμη για την όποια αναστάτωση.</p>
    </div>
    <div style=\"padding: 15px; background: #f8f9fa; text-align: center; font-size: 12px; color: #666;\">
        {{app_name}}
    </div>
</div>',
'Αποστέλλεται σε εθελοντές όταν ακυρώνεται βάρδια',
'{{app_name}}, {{user_name}}, {{mission_title}}, {{shift_date}}, {{shift_time}}'),

('points_earned', 'Κέρδος Πόντων', 'Κερδίσατε {{points}} πόντους!',
'<div style=\"font-family: Arial, sans-serif; max-width: 600px; margin: 0 auto;\">
    <div style=\"background: #27ae60; color: white; padding: 20px; text-align: center;\">
        <h1>🎉 Συγχαρητήρια!</h1>
    </div>
    <div style=\"padding: 30px; background: #fff;\">
        <h2>Γεια σας {{user_name}},</h2>
        <p style=\"font-size: 24px; text-align: center; color: #27ae60;\">
            <strong>+{{points}} πόντοι</strong>
        </p>
        <div style=\"background: #f8f9fa; padding: 20px; border-radius: 8px; margin: 20px 0;\">
            <p><strong>Βάρδια:</strong> {{shift_date}}</p>
            <p><strong>Αποστολή:</strong> {{mission_title}}</p>
        </div>
        <p>Συνολικοί πόντοι: <strong>{{total_points}}</strong></p>
    </div>
    <div style=\"padding: 15px; background: #f8f9fa; text-align: center; font-size: 12px; color: #666;\">
        {{app_name}}
    </div>
</div>',
'Αποστέλλεται όταν ο εθελοντής κερδίζει πόντους',
'{{app_name}}, {{user_name}}, {{points}}, {{mission_title}}, {{shift_date}}, {{total_points}}'),

('admin_added_volunteer', 'Προσθήκη από Διαχειριστή', 'Ο διαχειριστής σας τοποθέτησε απευθείας σε βάρδια',
'<div style="font-family: Arial, sans-serif; max-width: 600px; margin: 0 auto;">
    <div style="background: #2c3e50; color: white; padding: 20px; text-align: center;">
        <h1>📋 Τοποθέτηση σε Βάρδια</h1>
    </div>
    <div style="padding: 30px; background: #fff;">
        <h2>Γεια σας {{user_name}},</h2>
        <p>Ο διαχειριστής σας τοποθέτησε απευθείας στην παρακάτω βάρδια:</p>
        <div style="background: #f8f9fa; padding: 20px; border-radius: 8px; margin: 20px 0; border-left: 4px solid #2c3e50;">
            <p><strong>Αποστολή:</strong> {{mission_title}}</p>
            <p><strong>Ημερομηνία:</strong> {{shift_date}}</p>
            <p><strong>Ώρα:</strong> {{shift_time}}</p>
            <p><strong>Τοποθεσία:</strong> {{location}}</p>
        </div>
        {{#admin_notes}}<div style="background: #fff3cd; padding: 15px; border-radius: 8px; margin: 15px 0;">
            <p><strong>Σημείωση διαχειριστή:</strong> {{admin_notes}}</p>
        </div>{{/admin_notes}}
        <p>Παρακαλούμε να είστε στην τοποθεσία έγκαιρα.</p>
        <p style="text-align: center; margin-top: 30px;">
            <a href="{{login_url}}" style="background: #2c3e50; color: white; padding: 12px 30px; text-decoration: none; border-radius: 5px;">Σύνδεση στην Πλατφόρμα</a>
        </p>
    </div>
    <div style="padding: 15px; background: #f8f9fa; text-align: center; font-size: 12px; color: #666;">
        {{app_name}} - Σύστημα Διαχείρισης Εθελοντών
    </div>
</div>',
'Αποστέλλεται στον εθελοντή όταν ο διαχειριστής τον προσθέτει απευθείας σε βάρδια (shift-view ή mission-view)',
'{{app_name}}, {{user_name}}, {{mission_title}}, {{shift_date}}, {{shift_time}}, {{location}}, {{admin_notes}}, {{login_url}}'),

('certificate_expiry_reminder', 'Υπενθύμιση Λήξης Πιστοποιητικού', 'Υπενθύμιση: Το πιστοποιητικό σας «{{certificate_type}}» λήγει σε {{days_remaining}} ημέρες',
'<div style="font-family: Arial, sans-serif; max-width: 600px; margin: 0 auto;">
    <div style="background: #f39c12; color: white; padding: 20px; text-align: center;">
        <h1>⚠ Λήξη Πιστοποιητικού</h1>
    </div>
    <div style="padding: 30px; background: #fff;">
        <h2>Αγαπητέ/ή {{user_name}},</h2>
        <p>Σας ενημερώνουμε ότι το πιστοποιητικό σας <strong>«{{certificate_type}}»</strong> λήγει στις <strong>{{expiry_date}}</strong> (σε {{days_remaining}} ημέρες).</p>
        <p>Παρακαλούμε φροντίστε για την ανανέωσή του εγκαίρως.</p>
    </div>
    <div style="padding: 15px; background: #f8f9fa; text-align: center; font-size: 12px; color: #666;">
        {{app_name}} - Σύστημα Διαχείρισης Εθελοντών
    </div>
</div>',
'Αποστέλλεται όταν πλησιάζει η λήξη ενός πιστοποιητικού εθελοντή',
'{{app_name}}, {{user_name}}, {{certificate_type}}, {{expiry_date}}, {{days_remaining}}'),

('task_assigned', 'Ανάθεση Εργασίας', 'Νέα Εργασία: {{task_title}}',
'<div style="background:#eef2f7;padding:28px 0 40px;font-family:Helvetica Neue,Arial,sans-serif;"><div style="max-width:600px;margin:0 auto;"><div style="background:#4f46e5;padding:30px 40px 26px;border-radius:12px 12px 0 0;text-align:center;">{{logo_html}}<p style="color:rgba(255,255,255,0.7);font-size:11px;letter-spacing:2px;text-transform:uppercase;margin:0 0 8px;">{{app_name}}</p><div style="font-size:36px;line-height:1;margin:0 0 8px;">&#128203;</div><h1 style="color:#fff;margin:0;font-size:23px;font-weight:700;line-height:1.3;">Νέα Ανάθεση Εργασίας</h1></div><div style="background:#fff;padding:36px 40px 40px;border-radius:0 0 12px 12px;box-shadow:0 4px 20px rgba(0,0,0,0.07);"><h2 style="color:#1f2937;font-size:18px;font-weight:700;margin:0 0 14px;">Γεια σας {{user_name}},</h2><p style="color:#4b5563;line-height:1.65;font-size:15px;margin:0 0 14px;">Σας ανατέθηκε μια νέα εργασία από τον/την <strong>{{assigned_by}}</strong>. Παρακαλούμε ελέγξτε τις λεπτομέρειες παρακάτω.</p><div style="background:#f9fafb;border-left:4px solid #4f46e5;padding:2px 20px;border-radius:0 8px 8px 0;margin:20px 0;"><div style="padding:7px 0;font-size:14px;border-bottom:1px solid #f3f4f6;"><span style="color:#9ca3af;display:inline-block;min-width:140px;">Εργασία:</span><span style="color:#111827;font-weight:600;">{{task_title}}</span></div><div style="padding:7px 0;font-size:14px;border-bottom:1px solid #f3f4f6;"><span style="color:#9ca3af;display:inline-block;min-width:140px;">Περιγραφή:</span><span style="color:#111827;font-weight:600;">{{task_description}}</span></div><div style="padding:7px 0;font-size:14px;border-bottom:1px solid #f3f4f6;"><span style="color:#9ca3af;display:inline-block;min-width:140px;">Προτεραιότητα:</span><span style="color:#111827;font-weight:600;">{{task_priority}}</span></div><div style="padding:7px 0;font-size:14px;"><span style="color:#9ca3af;display:inline-block;min-width:140px;">Προθεσμία:</span><span style="color:#111827;font-weight:600;">{{task_deadline}}</span></div></div><p style="color:#4b5563;line-height:1.65;font-size:15px;margin:0 0 14px;">Μπορείτε να δείτε τις λεπτομέρειες της εργασίας συνδεόμενοι στο σύστημα.</p><div style="text-align:center;margin:28px 0 4px;"><a href="{{login_url}}" style="background:#4f46e5;color:#ffffff;text-decoration:none;padding:13px 38px;border-radius:8px;font-size:15px;font-weight:700;display:inline-block;letter-spacing:0.3px;">Δείτε την Εργασία</a></div></div><div style="text-align:center;padding:18px 0 0;color:#9ca3af;font-size:12px;line-height:1.9;"><p style="margin:0;"><strong style="color:#6b7280;">{{app_name}}</strong> &bull; Σύστημα Διαχείρισης Εθελοντών</p><p style="margin:0;">Αυτό το μήνυμα στάλθηκε αυτόματα από το σύστημα.</p></div></div></div>',
'Αποστέλλεται όταν ανατίθεται εργασία σε εθελοντή',
'user_name, task_title, task_description, task_priority, task_deadline, assigned_by'),

('task_comment', 'Σχόλιο σε Εργασία', 'Νέο Σχόλιο στην Εργασία: {{task_title}}',
'<div style="background:#eef2f7;padding:28px 0 40px;font-family:Helvetica Neue,Arial,sans-serif;"><div style="max-width:600px;margin:0 auto;"><div style="background:#3b82f6;padding:30px 40px 26px;border-radius:12px 12px 0 0;text-align:center;">{{logo_html}}<p style="color:rgba(255,255,255,0.7);font-size:11px;letter-spacing:2px;text-transform:uppercase;margin:0 0 8px;">{{app_name}}</p><div style="font-size:36px;line-height:1;margin:0 0 8px;">&#128172;</div><h1 style="color:#fff;margin:0;font-size:23px;font-weight:700;line-height:1.3;">Νέο Σχόλιο στην Εργασία</h1></div><div style="background:#fff;padding:36px 40px 40px;border-radius:0 0 12px 12px;box-shadow:0 4px 20px rgba(0,0,0,0.07);"><h2 style="color:#1f2937;font-size:18px;font-weight:700;margin:0 0 14px;">Γεια σας {{user_name}},</h2><p style="color:#4b5563;line-height:1.65;font-size:15px;margin:0 0 14px;">Ο/Η <strong>{{commented_by}}</strong> πρόσθεσε ένα νέο σχόλιο στην εργασία "<strong>{{task_title}}</strong>".</p><div style="background:#f0f4ff;border-left:4px solid #3b82f6;padding:16px 20px;border-radius:0 8px 8px 0;margin:20px 0;"><p style="color:#1e40af;font-size:14px;line-height:1.65;margin:0;font-style:italic;">{{comment}}</p></div><p style="color:#4b5563;line-height:1.65;font-size:15px;margin:0 0 14px;">Συνδεθείτε στο σύστημα για να δείτε την εργασία και να απαντήσετε.</p><div style="text-align:center;margin:28px 0 4px;"><a href="{{login_url}}" style="background:#3b82f6;color:#ffffff;text-decoration:none;padding:13px 38px;border-radius:8px;font-size:15px;font-weight:700;display:inline-block;letter-spacing:0.3px;">Δείτε την Εργασία</a></div></div><div style="text-align:center;padding:18px 0 0;color:#9ca3af;font-size:12px;line-height:1.9;"><p style="margin:0;"><strong style="color:#6b7280;">{{app_name}}</strong> &bull; Σύστημα Διαχείρισης Εθελοντών</p><p style="margin:0;">Αυτό το μήνυμα στάλθηκε αυτόματα από το σύστημα.</p></div></div></div>',
'Αποστέλλεται όταν προστίθεται σχόλιο σε εργασία',
'user_name, task_title, comment, commented_by'),

('task_deadline_reminder', 'Υπενθύμιση Προθεσμίας', 'Υπενθύμιση: Η εργασία {{task_title}} λήγει σύντομα',
'<div style="background:#eef2f7;padding:28px 0 40px;font-family:Helvetica Neue,Arial,sans-serif;"><div style="max-width:600px;margin:0 auto;"><div style="background:#f97316;padding:30px 40px 26px;border-radius:12px 12px 0 0;text-align:center;">{{logo_html}}<p style="color:rgba(255,255,255,0.7);font-size:11px;letter-spacing:2px;text-transform:uppercase;margin:0 0 8px;">{{app_name}}</p><div style="font-size:36px;line-height:1;margin:0 0 8px;">&#9200;</div><h1 style="color:#fff;margin:0;font-size:23px;font-weight:700;line-height:1.3;">Υπενθύμιση Προθεσμίας Εργασίας</h1></div><div style="background:#fff;padding:36px 40px 40px;border-radius:0 0 12px 12px;box-shadow:0 4px 20px rgba(0,0,0,0.07);"><h2 style="color:#1f2937;font-size:18px;font-weight:700;margin:0 0 14px;">Γεια σας {{user_name}},</h2><p style="color:#4b5563;line-height:1.65;font-size:15px;margin:0 0 14px;">Σας υπενθυμίζουμε ότι η εργασία "<strong>{{task_title}}</strong>" λήγει σε <strong>λιγότερο από 24 ώρες</strong>.</p><div style="background:#f9fafb;border-left:4px solid #f97316;padding:2px 20px;border-radius:0 8px 8px 0;margin:20px 0;"><div style="padding:7px 0;font-size:14px;border-bottom:1px solid #f3f4f6;"><span style="color:#9ca3af;display:inline-block;min-width:140px;">Εργασία:</span><span style="color:#111827;font-weight:600;">{{task_title}}</span></div><div style="padding:7px 0;font-size:14px;border-bottom:1px solid #f3f4f6;"><span style="color:#9ca3af;display:inline-block;min-width:140px;">Προθεσμία:</span><span style="color:#111827;font-weight:600;">{{task_deadline}}</span></div><div style="padding:7px 0;font-size:14px;border-bottom:1px solid #f3f4f6;"><span style="color:#9ca3af;display:inline-block;min-width:140px;">Κατάσταση:</span><span style="color:#111827;font-weight:600;">{{task_status}}</span></div><div style="padding:7px 0;font-size:14px;"><span style="color:#9ca3af;display:inline-block;min-width:140px;">Πρόοδος:</span><span style="color:#111827;font-weight:600;">{{task_progress}}%</span></div></div><div style="background:#fff7ed;border:1px solid #fed7aa;border-radius:8px;padding:14px 20px;margin:20px 0;"><p style="color:#c2410c;font-size:14px;font-weight:600;margin:0;">⏰ Η προθεσμία πλησιάζει — παρακαλούμε ολοκληρώστε την εργασία εγκαίρως.</p></div><div style="text-align:center;margin:28px 0 4px;"><a href="{{login_url}}" style="background:#f97316;color:#ffffff;text-decoration:none;padding:13px 38px;border-radius:8px;font-size:15px;font-weight:700;display:inline-block;letter-spacing:0.3px;">Δείτε την Εργασία</a></div></div><div style="text-align:center;padding:18px 0 0;color:#9ca3af;font-size:12px;line-height:1.9;"><p style="margin:0;"><strong style="color:#6b7280;">{{app_name}}</strong> &bull; Σύστημα Διαχείρισης Εθελοντών</p><p style="margin:0;">Αυτό το μήνυμα στάλθηκε αυτόματα από το σύστημα.</p></div></div></div>',
'Αποστέλλεται 24 ώρες πριν τη λήξη προθεσμίας εργασίας',
'user_name, task_title, task_deadline, task_status, task_progress'),

('task_status_changed', 'Αλλαγή Κατάστασης Εργασίας', 'Αλλαγή Κατάστασης: {{task_title}}',
'<div style="background:#eef2f7;padding:28px 0 40px;font-family:Helvetica Neue,Arial,sans-serif;"><div style="max-width:600px;margin:0 auto;"><div style="background:#8b5cf6;padding:30px 40px 26px;border-radius:12px 12px 0 0;text-align:center;">{{logo_html}}<p style="color:rgba(255,255,255,0.7);font-size:11px;letter-spacing:2px;text-transform:uppercase;margin:0 0 8px;">{{app_name}}</p><div style="font-size:36px;line-height:1;margin:0 0 8px;">&#128260;</div><h1 style="color:#fff;margin:0;font-size:23px;font-weight:700;line-height:1.3;">Αλλαγή Κατάστασης Εργασίας</h1></div><div style="background:#fff;padding:36px 40px 40px;border-radius:0 0 12px 12px;box-shadow:0 4px 20px rgba(0,0,0,0.07);"><h2 style="color:#1f2937;font-size:18px;font-weight:700;margin:0 0 14px;">Γεια σας {{user_name}},</h2><p style="color:#4b5563;line-height:1.65;font-size:15px;margin:0 0 14px;">Ο/Η <strong>{{changed_by}}</strong> άλλαξε την κατάσταση της εργασίας "<strong>{{task_title}}</strong>".</p><div style="text-align:center;margin:24px 0;padding:20px;background:#f9fafb;border-radius:8px;"><span style="background:#fef2f2;color:#991b1b;padding:6px 14px;border-radius:6px;font-size:14px;font-weight:600;text-decoration:line-through;">{{old_status}}</span><span style="display:inline-block;margin:0 16px;color:#9ca3af;font-size:20px;">→</span><span style="background:#dcfce7;color:#166534;padding:6px 14px;border-radius:6px;font-size:14px;font-weight:600;">{{new_status}}</span></div><p style="color:#4b5563;line-height:1.65;font-size:15px;margin:0 0 14px;">Συνδεθείτε στο σύστημα για να δείτε τις λεπτομέρειες.</p><div style="text-align:center;margin:28px 0 4px;"><a href="{{login_url}}" style="background:#8b5cf6;color:#ffffff;text-decoration:none;padding:13px 38px;border-radius:8px;font-size:15px;font-weight:700;display:inline-block;letter-spacing:0.3px;">Δείτε την Εργασία</a></div></div><div style="text-align:center;padding:18px 0 0;color:#9ca3af;font-size:12px;line-height:1.9;"><p style="margin:0;"><strong style="color:#6b7280;">{{app_name}}</strong> &bull; Σύστημα Διαχείρισης Εθελοντών</p><p style="margin:0;">Αυτό το μήνυμα στάλθηκε αυτόματα από το σύστημα.</p></div></div></div>',
'Αποστέλλεται όταν αλλάζει η κατάσταση εργασίας',
'user_name, task_title, old_status, new_status, changed_by'),

('task_subtask_completed', 'Ολοκλήρωση Υποεργασίας', 'Ολοκληρώθηκε Υποεργασία στην: {{task_title}}',
'<div style="background:#eef2f7;padding:28px 0 40px;font-family:Helvetica Neue,Arial,sans-serif;"><div style="max-width:600px;margin:0 auto;"><div style="background:#22c55e;padding:30px 40px 26px;border-radius:12px 12px 0 0;text-align:center;">{{logo_html}}<p style="color:rgba(255,255,255,0.7);font-size:11px;letter-spacing:2px;text-transform:uppercase;margin:0 0 8px;">{{app_name}}</p><div style="font-size:36px;line-height:1;margin:0 0 8px;">&#9989;</div><h1 style="color:#fff;margin:0;font-size:23px;font-weight:700;line-height:1.3;">Ολοκλήρωση Υποεργασίας</h1></div><div style="background:#fff;padding:36px 40px 40px;border-radius:0 0 12px 12px;box-shadow:0 4px 20px rgba(0,0,0,0.07);"><h2 style="color:#1f2937;font-size:18px;font-weight:700;margin:0 0 14px;">Γεια σας {{user_name}},</h2><p style="color:#4b5563;line-height:1.65;font-size:15px;margin:0 0 14px;">Ο/Η <strong>{{completed_by}}</strong> ολοκλήρωσε μια υποεργασία στην εργασία "<strong>{{task_title}}</strong>".</p><div style="background:#f9fafb;border-left:4px solid #22c55e;padding:2px 20px;border-radius:0 8px 8px 0;margin:20px 0;"><div style="padding:7px 0;font-size:14px;border-bottom:1px solid #f3f4f6;"><span style="color:#9ca3af;display:inline-block;min-width:140px;">Υποεργασία:</span><span style="color:#111827;font-weight:600;">{{subtask_title}}</span></div><div style="padding:7px 0;font-size:14px;"><span style="color:#9ca3af;display:inline-block;min-width:140px;">Εργασία:</span><span style="color:#111827;font-weight:600;">{{task_title}}</span></div></div><div style="background:#f0fdf4;border:1px solid #bbf7d0;border-radius:8px;padding:14px 20px;margin:20px 0;"><p style="color:#166534;font-size:14px;font-weight:600;margin:0;">✅ Η υποεργασία έχει σημανθεί ως ολοκληρωμένη.</p></div><p style="color:#4b5563;line-height:1.65;font-size:15px;margin:0 0 14px;">Συνδεθείτε στο σύστημα για να δείτε την πρόοδο της εργασίας.</p><div style="text-align:center;margin:28px 0 4px;"><a href="{{login_url}}" style="background:#22c55e;color:#ffffff;text-decoration:none;padding:13px 38px;border-radius:8px;font-size:15px;font-weight:700;display:inline-block;letter-spacing:0.3px;">Δείτε την Εργασία</a></div></div><div style="text-align:center;padding:18px 0 0;color:#9ca3af;font-size:12px;line-height:1.9;"><p style="margin:0;"><strong style="color:#6b7280;">{{app_name}}</strong> &bull; Σύστημα Διαχείρισης Εθελοντών</p><p style="margin:0;">Αυτό το μήνυμα στάλθηκε αυτόματα από το σύστημα.</p></div></div></div>',
'Αποστέλλεται όταν ολοκληρώνεται υποεργασία',
'user_name, task_title, subtask_title, completed_by'),

('mission_needs_volunteers', 'Αποστολή Χρειάζεται Εθελοντές', 'Η αποστολή {{mission_title}} χρειάζεται εθελοντές!',
'<div style="background:#eef2f7;padding:28px 0 40px;font-family:Helvetica Neue,Arial,sans-serif;"><div style="max-width:600px;margin:0 auto;"><div style="background:#dc2626;padding:30px 40px 26px;border-radius:12px 12px 0 0;text-align:center;">{{logo_html}}<p style="color:rgba(255,255,255,0.7);font-size:11px;letter-spacing:2px;text-transform:uppercase;margin:0 0 8px;">{{app_name}}</p><div style="font-size:36px;line-height:1;margin:0 0 8px;">&#128680;</div><h1 style="color:#fff;margin:0;font-size:23px;font-weight:700;line-height:1.3;">Χρειάζονται Εθελοντές!</h1></div><div style="background:#fff;padding:36px 40px 40px;border-radius:0 0 12px 12px;box-shadow:0 4px 20px rgba(0,0,0,0.07);"><h2 style="color:#1f2937;font-size:18px;font-weight:700;margin:0 0 14px;">Γεια σας {{user_name}},</h2><p style="color:#4b5563;line-height:1.65;font-size:15px;margin:0 0 14px;">Η αποστολή "<strong>{{mission_title}}</strong>" χρειάζεται <strong>επειγόντως</strong> περισσότερους εθελοντές!</p><div style="background:#f9fafb;border-left:4px solid #dc2626;padding:2px 20px;border-radius:0 8px 8px 0;margin:20px 0;"><div style="padding:7px 0;font-size:14px;border-bottom:1px solid #f3f4f6;"><span style="color:#9ca3af;display:inline-block;min-width:140px;">Αποστολή:</span><span style="color:#111827;font-weight:600;">{{mission_title}}</span></div><div style="padding:7px 0;font-size:14px;border-bottom:1px solid #f3f4f6;"><span style="color:#9ca3af;display:inline-block;min-width:140px;">Ημερομηνία:</span><span style="color:#111827;font-weight:600;">{{mission_date}}</span></div><div style="padding:7px 0;font-size:14px;border-bottom:1px solid #f3f4f6;"><span style="color:#9ca3af;display:inline-block;min-width:140px;">Θέσεις Ανοιχτές:</span><span style="color:#111827;font-weight:600;">{{available_spots}}</span></div><div style="padding:7px 0;font-size:14px;"><span style="color:#9ca3af;display:inline-block;min-width:140px;">Συνολικές Θέσεις:</span><span style="color:#111827;font-weight:600;">{{total_spots}}</span></div></div><div style="background:#fef2f2;border:1px solid #fecaca;border-radius:8px;padding:14px 20px;margin:20px 0;"><p style="color:#dc2626;font-size:14px;font-weight:600;margin:0;">🚨 Η βοήθειά σας χρειάζεται! Κάθε εθελοντής κάνει τη διαφορά.</p></div><p style="color:#4b5563;line-height:1.65;font-size:15px;margin:0 0 14px;">Αν ενδιαφέρεστε να συμμετέχετε, παρακαλούμε συνδεθείτε στο σύστημα και κάντε αίτηση συμμετοχής.</p><div style="text-align:center;margin:28px 0 4px;"><a href="{{login_url}}" style="background:#dc2626;color:#ffffff;text-decoration:none;padding:13px 38px;border-radius:8px;font-size:15px;font-weight:700;display:inline-block;letter-spacing:0.3px;">Δηλώστε Συμμετοχή</a></div></div><div style="text-align:center;padding:18px 0 0;color:#9ca3af;font-size:12px;line-height:1.9;"><p style="margin:0;"><strong style="color:#6b7280;">{{app_name}}</strong> &bull; Σύστημα Διαχείρισης Εθελοντών</p><p style="margin:0;">Αυτό το μήνυμα στάλθηκε αυτόματα από το σύστημα.</p></div></div></div>',
'Αποστέλλεται όταν μια αποστολή πλησιάζει και δεν έχει αρκετούς εθελοντές',
'{{app_name}}, {{user_name}}, {{mission_title}}, {{mission_description}}, {{mission_url}}'),

('shelf_expiry_reminder', 'Υπενθύμιση Λήξης Ραφιών Αποθήκης', 'Υπενθύμιση: Είδη Αποθήκης Λήγουν ή Έχουν Λήξει',
'<div style="background:#eef2f7;padding:28px 0 40px;font-family:Helvetica Neue,Arial,sans-serif;"><div style="max-width:600px;margin:0 auto;"><div style="background:#d97706;padding:30px 40px 26px;border-radius:12px 12px 0 0;text-align:center;">{{logo_html}}<p style="color:rgba(255,255,255,0.7);font-size:11px;letter-spacing:2px;text-transform:uppercase;margin:0 0 8px;">{{app_name}}</p><div style="font-size:36px;line-height:1;margin:0 0 8px;">&#128230;</div><h1 style="color:#fff;margin:0;font-size:23px;font-weight:700;line-height:1.3;">Υπενθύμιση Λήξης Ραφιών Αποθήκης</h1></div><div style="background:#fff;padding:36px 40px 40px;border-radius:0 0 12px 12px;box-shadow:0 4px 20px rgba(0,0,0,0.07);"><h2 style="color:#1f2937;font-size:18px;font-weight:700;margin:0 0 14px;">Γεια σας {{user_name}},</h2><p style="color:#4b5563;line-height:1.65;font-size:15px;margin:0 0 14px;">Υπάρχουν είδη αποθήκης που πλησιάζουν ή έχουν ξεπεράσει την ημερομηνία λήξης τους.</p><div style="background:#f9fafb;border-left:4px solid #d97706;padding:2px 20px;border-radius:0 8px 8px 0;margin:20px 0;"><div style="padding:7px 0;font-size:14px;border-bottom:1px solid #f3f4f6;"><span style="color:#9ca3af;display:inline-block;min-width:140px;">Ληγμένα Είδη:</span><span style="color:#111827;font-weight:600;">{{expired_count}}</span></div><div style="padding:7px 0;font-size:14px;"><span style="color:#9ca3af;display:inline-block;min-width:140px;">Κοντά σε Λήξη (εντός {{threshold_days}} ημερών):</span><span style="color:#111827;font-weight:600;">{{expiring_count}}</span></div></div><div style="background:#f9fafb;border-radius:8px;padding:16px 20px;margin:20px 0;"><p style="color:#6b7280;font-size:13px;font-weight:600;text-transform:uppercase;letter-spacing:1px;margin:0 0 8px;">Λεπτομέρειες:</p><pre style="background:#fff;border:1px solid #e5e7eb;border-radius:6px;padding:12px 16px;font-size:13px;color:#374151;margin:0;white-space:pre-wrap;word-break:break-word;">{{details}}</pre></div><p style="color:#4b5563;line-height:1.65;font-size:15px;margin:0 0 14px;">Συνδεθείτε στο σύστημα για να ελέγξετε τα είδη.</p><div style="text-align:center;margin:28px 0 4px;"><a href="{{login_url}}" style="background:#d97706;color:#ffffff;text-decoration:none;padding:13px 38px;border-radius:8px;font-size:15px;font-weight:700;display:inline-block;letter-spacing:0.3px;">Διαχείριση Αποθήκης</a></div></div><div style="text-align:center;padding:18px 0 0;color:#9ca3af;font-size:12px;line-height:1.9;"><p style="margin:0;"><strong style="color:#6b7280;">{{app_name}}</strong> &bull; Σύστημα Διαχείρισης Εθελοντών</p><p style="margin:0;">Αυτό το μήνυμα στάλθηκε αυτόματα από το σύστημα.</p></div></div></div>',
'Αποστέλλεται όταν υπάρχουν ληγμένα ή υπό λήξη υλικά ραφιού',
'user_name, expired_count, expiring_count, details, threshold_days'),

('mission_reminder', 'Υπενθύμιση Αποστολής', 'Υπενθύμιση Αποστολής: {{mission_title}}',
'<div style="background:#eef2f7;padding:28px 0 40px;font-family:Helvetica Neue,Arial,sans-serif;"><div style="max-width:600px;margin:0 auto;"><div style="background:#fd7e14;padding:30px 40px 26px;border-radius:12px 12px 0 0;text-align:center;">{{logo_html}}<p style="color:rgba(255,255,255,0.7);font-size:11px;letter-spacing:2px;text-transform:uppercase;margin:0 0 8px;">{{app_name}}</p><div style="font-size:36px;line-height:1;margin:0 0 8px;">&#128226;</div><h1 style="color:#fff;margin:0;font-size:23px;font-weight:700;line-height:1.3;">Υπενθύμιση Αποστολής</h1></div><div style="background:#fff;padding:36px 40px 40px;border-radius:0 0 12px 12px;box-shadow:0 4px 20px rgba(0,0,0,0.07);"><h2 style="color:#1f2937;font-size:18px;font-weight:700;margin:0 0 14px;">Γεια σας {{user_name}},</h2><p style="color:#4b5563;line-height:1.65;font-size:15px;margin:0 0 14px;">Η παρακάτω αποστολή είναι ακόμα <strong>ανοιχτή</strong> και αναζητά εθελοντές:</p><div style="background:#f9fafb;border-left:4px solid #fd7e14;padding:2px 20px;border-radius:0 8px 8px 0;margin:20px 0;"><div style="padding:7px 0;font-size:14px;border-bottom:1px solid #f3f4f6;"><span style="color:#9ca3af;display:inline-block;min-width:140px;">Αποστολή:</span><span style="color:#111827;font-weight:600;">{{mission_title}}</span></div><div style="padding:7px 0;font-size:14px;"><span style="color:#9ca3af;display:inline-block;min-width:140px;">Περιγραφή:</span><span style="color:#111827;font-weight:600;">{{mission_description}}</span></div></div><p style="color:#4b5563;line-height:1.65;font-size:15px;margin:0 0 14px;">Μη χάσετε την ευκαιρία να συμμετέχετε και να κάνετε τη διαφορά!</p><div style="text-align:center;margin:28px 0 4px;"><a href="{{mission_url}}" style="background:#fd7e14;color:#ffffff;text-decoration:none;padding:13px 38px;border-radius:8px;font-size:15px;font-weight:700;display:inline-block;letter-spacing:0.3px;">Δείτε την Αποστολή</a></div></div><div style="text-align:center;padding:18px 0 0;color:#9ca3af;font-size:12px;line-height:1.9;"><p style="margin:0;"><strong style="color:#6b7280;">{{app_name}}</strong> &bull; Σύστημα Διαχείρισης Εθελοντών</p><p style="margin:0;">Αυτό το μήνυμα στάλθηκε αυτόματα από το σύστημα.</p></div></div></div>',
'Όταν στέλνεται υπενθύμιση για ανοιχτή αποστολή',
'{{app_name}}, {{user_name}}, {{mission_title}}, {{mission_description}}, {{mission_url}}'),

('complaint_submitted', 'Νέο Παράπονο (Admin)', 'Νέο παράπονο εθελοντή - {{complaint_subject}}',
'<div style="background:#eef2f7;padding:28px 0 40px;font-family:Helvetica Neue,Arial,sans-serif;"><div style="max-width:600px;margin:0 auto;"><div style="background:#dc2626;padding:30px 40px 26px;border-radius:12px 12px 0 0;text-align:center;">{{logo_html}}<p style="color:rgba(255,255,255,0.7);font-size:11px;letter-spacing:2px;text-transform:uppercase;margin:0 0 8px;">{{app_name}}</p><div style="font-size:36px;line-height:1;margin:0 0 8px;">&#9888;&#65039;</div><h1 style="color:#fff;margin:0;font-size:23px;font-weight:700;line-height:1.3;">Νέο Παράπονο Εθελοντή</h1></div><div style="background:#fff;padding:36px 40px 40px;border-radius:0 0 12px 12px;box-shadow:0 4px 20px rgba(0,0,0,0.07);"><h2 style="color:#1f2937;font-size:18px;font-weight:700;margin:0 0 14px;">Γεια σας {{admin_name}},</h2><p style="color:#4b5563;line-height:1.65;font-size:15px;margin:0 0 14px;">Ο/Η εθελοντής <strong>{{volunteer_name}}</strong> υπέβαλε νέο παράπονο και χρειάζεται εξέταση.</p><div style="background:#f9fafb;border-left:4px solid #dc2626;padding:2px 20px;border-radius:0 8px 8px 0;margin:20px 0;"><div style="padding:7px 0;font-size:14px;border-bottom:1px solid #f3f4f6;"><span style="color:#9ca3af;display:inline-block;min-width:140px;">Εθελοντής:</span><span style="color:#111827;font-weight:600;">{{volunteer_name}}</span></div><div style="padding:7px 0;font-size:14px;border-bottom:1px solid #f3f4f6;"><span style="color:#9ca3af;display:inline-block;min-width:140px;">Θέμα:</span><span style="color:#111827;font-weight:600;">{{complaint_subject}}</span></div><div style="padding:7px 0;font-size:14px;border-bottom:1px solid #f3f4f6;"><span style="color:#9ca3af;display:inline-block;min-width:140px;">Κατηγορία:</span><span style="color:#111827;font-weight:600;">{{complaint_category}}</span></div><div style="padding:7px 0;font-size:14px;border-bottom:1px solid #f3f4f6;"><span style="color:#9ca3af;display:inline-block;min-width:140px;">Προτεραιότητα:</span><span style="color:#111827;font-weight:600;">{{complaint_priority}}</span></div><div style="padding:7px 0;font-size:14px;"><span style="color:#9ca3af;display:inline-block;min-width:140px;">Σχετική Αποστολή:</span><span style="color:#111827;font-weight:600;">{{mission_title}}</span></div></div><div style="background:#fef2f2;border:1px solid #fecaca;border-radius:8px;padding:16px 20px;margin:20px 0;"><p style="color:#6b7280;font-size:13px;font-weight:600;text-transform:uppercase;letter-spacing:1px;margin:0 0 8px;">Κείμενο Παραπόνου:</p><p style="color:#1f2937;font-size:14px;line-height:1.65;margin:0;">{{complaint_body}}</p></div><div style="text-align:center;margin:28px 0 4px;"><a href="{{complaint_url}}" style="background:#dc2626;color:#ffffff;text-decoration:none;padding:13px 38px;border-radius:8px;font-size:15px;font-weight:700;display:inline-block;letter-spacing:0.3px;">Δείτε το Παράπονο</a></div></div><div style="text-align:center;padding:18px 0 0;color:#9ca3af;font-size:12px;line-height:1.9;"><p style="margin:0;"><strong style="color:#6b7280;">{{app_name}}</strong> &bull; Σύστημα Διαχείρισης Εθελοντών</p><p style="margin:0;">Αυτό το μήνυμα στάλθηκε αυτόματα από το σύστημα.</p></div></div></div>',
'Αποστέλλεται στους διαχειριστές όταν υποβάλλεται νέο παράπονο εθελοντή',
'{{app_name}}, {{admin_name}}, {{volunteer_name}}, {{complaint_subject}}, {{complaint_category}}, {{complaint_priority}}, {{complaint_body}}, {{mission_title}}, {{complaint_url}}'),

('complaint_response', 'Απάντηση Παραπόνου', 'Απάντηση στο παράπονό σας: {{complaint_subject}}',
'<div style="background:#eef2f7;padding:28px 0 40px;font-family:Helvetica Neue,Arial,sans-serif;"><div style="max-width:600px;margin:0 auto;"><div style="background:#16a34a;padding:30px 40px 26px;border-radius:12px 12px 0 0;text-align:center;">{{logo_html}}<p style="color:rgba(255,255,255,0.7);font-size:11px;letter-spacing:2px;text-transform:uppercase;margin:0 0 8px;">{{app_name}}</p><div style="font-size:36px;line-height:1;margin:0 0 8px;">&#128172;</div><h1 style="color:#fff;margin:0;font-size:23px;font-weight:700;line-height:1.3;">Απάντηση στο Παράπονό σας</h1></div><div style="background:#fff;padding:36px 40px 40px;border-radius:0 0 12px 12px;box-shadow:0 4px 20px rgba(0,0,0,0.07);"><h2 style="color:#1f2937;font-size:18px;font-weight:700;margin:0 0 14px;">Γεια σας {{user_name}},</h2><p style="color:#4b5563;line-height:1.65;font-size:15px;margin:0 0 14px;">Η διοίκηση εξέτασε το παράπονό σας και σας στέλνει την παρακάτω απάντηση.</p><div style="background:#f9fafb;border-left:4px solid #16a34a;padding:2px 20px;border-radius:0 8px 8px 0;margin:20px 0;"><div style="padding:7px 0;font-size:14px;border-bottom:1px solid #f3f4f6;"><span style="color:#9ca3af;display:inline-block;min-width:140px;">Θέμα Παραπόνου:</span><span style="color:#111827;font-weight:600;">{{complaint_subject}}</span></div><div style="padding:7px 0;font-size:14px;border-bottom:1px solid #f3f4f6;"><span style="color:#9ca3af;display:inline-block;min-width:140px;">Νέα Κατάσταση:</span><span style="color:#111827;font-weight:600;">{{complaint_status}}</span></div><div style="padding:7px 0;font-size:14px;"><span style="color:#9ca3af;display:inline-block;min-width:140px;">Απάντηση από:</span><span style="color:#111827;font-weight:600;">{{responder_name}}</span></div></div><div style="background:#f0fdf4;border:1px solid #bbf7d0;border-radius:8px;padding:16px 20px;margin:20px 0;"><p style="color:#6b7280;font-size:13px;font-weight:600;text-transform:uppercase;letter-spacing:1px;margin:0 0 8px;">Απάντηση Διοίκησης:</p><p style="color:#1f2937;font-size:14px;line-height:1.65;margin:0;">{{admin_response}}</p></div><div style="text-align:center;margin:28px 0 4px;"><a href="{{complaint_url}}" style="background:#16a34a;color:#ffffff;text-decoration:none;padding:13px 38px;border-radius:8px;font-size:15px;font-weight:700;display:inline-block;letter-spacing:0.3px;">Δείτε το Παράπονο</a></div></div><div style="text-align:center;padding:18px 0 0;color:#9ca3af;font-size:12px;line-height:1.9;"><p style="margin:0;"><strong style="color:#6b7280;">{{app_name}}</strong> &bull; Σύστημα Διαχείρισης Εθελοντών</p><p style="margin:0;">Αυτό το μήνυμα στάλθηκε αυτόματα από το σύστημα.</p></div></div></div>',
'Αποστέλλεται στον εθελοντή όταν ο διαχειριστής απαντήσει στο παράπονό του',
'{{app_name}}, {{user_name}}, {{complaint_subject}}, {{complaint_status}}, {{responder_name}}, {{admin_response}}, {{complaint_url}}');

-- Default notification settings
INSERT INTO `notification_settings` (`code`, `name`, `description`, `email_enabled`, `email_template_id`) VALUES
('new_mission', 'Νέα Αποστολή', 'Όταν δημοσιεύεται νέα αποστολή', 1, (SELECT id FROM email_templates WHERE code = 'new_mission')),
('participation_approved', 'Έγκριση Συμμετοχής', 'Όταν εγκρίνεται η συμμετοχή εθελοντή σε βάρδια', 1, (SELECT id FROM email_templates WHERE code = 'participation_approved')),
('participation_rejected', 'Απόρριψη Συμμετοχής', 'Όταν απορρίπτεται η συμμετοχή εθελοντή', 1, (SELECT id FROM email_templates WHERE code = 'participation_rejected')),
('shift_reminder', 'Υπενθύμιση Βάρδιας', 'Μία μέρα πριν τη βάρδια', 1, (SELECT id FROM email_templates WHERE code = 'shift_reminder')),
('mission_canceled', 'Ακύρωση Αποστολής', 'Όταν ακυρώνεται αποστολή', 1, (SELECT id FROM email_templates WHERE code = 'mission_canceled')),
('shift_canceled', 'Ακύρωση Βάρδιας', 'Όταν ακυρώνεται βάρδια', 1, (SELECT id FROM email_templates WHERE code = 'shift_canceled')),
('points_earned', 'Κέρδος Πόντων', 'Όταν ο εθελοντής κερδίζει πόντους', 0, (SELECT id FROM email_templates WHERE code = 'points_earned')),
('welcome', 'Καλωσόρισμα', 'Μετά την εγγραφή νέου χρήστη', 1, (SELECT id FROM email_templates WHERE code = 'welcome')),
('admin_added_volunteer', 'Προσθήκη από Διαχειριστή', 'Όταν ο διαχειριστής προσθέτει εθελοντή απευθείας σε βάρδια', 1, (SELECT id FROM email_templates WHERE code = 'admin_added_volunteer')),
('certificate_expiry_reminder', 'Υπενθύμιση Λήξης Πιστοποιητικού', 'Όταν πλησιάζει η λήξη ενός πιστοποιητικού του εθελοντή', 1, (SELECT id FROM email_templates WHERE code = 'certificate_expiry_reminder')),
('task_assigned', 'Ανάθεση Εργασίας', 'Όταν ανατίθεται μια εργασία σε εθελοντή', 1, (SELECT id FROM email_templates WHERE code = 'task_assigned')),
('task_comment', 'Σχόλιο σε Εργασία', 'Όταν προστίθεται σχόλιο σε εργασία', 1, (SELECT id FROM email_templates WHERE code = 'task_comment')),
('task_deadline_reminder', 'Υπενθύμιση Προθεσμίας', 'Όταν πλησιάζει η προθεσμία εργασίας (24h πριν)', 1, (SELECT id FROM email_templates WHERE code = 'task_deadline_reminder')),
('task_status_changed', 'Αλλαγή Κατάστασης Εργασίας', 'Όταν αλλάζει η κατάσταση μιας εργασίας', 1, (SELECT id FROM email_templates WHERE code = 'task_status_changed')),
('task_subtask_completed', 'Ολοκλήρωση Υποεργασίας', 'Όταν ολοκληρώνεται μια υποεργασία', 1, (SELECT id FROM email_templates WHERE code = 'task_subtask_completed')),
('mission_needs_volunteers', 'Αποστολή Χρειάζεται Εθελοντές', 'Όταν μια αποστολή πλησιάζει και δεν έχει αρκετούς εθελοντές', 1, (SELECT id FROM email_templates WHERE code = 'mission_needs_volunteers')),
('shelf_expiry_reminder', 'Ειδοποίηση Λήξης Υλικών Ραφιού', 'Όταν υπάρχουν ληγμένα ή υπό λήξη υλικά ραφιού', 1, (SELECT id FROM email_templates WHERE code = 'shelf_expiry_reminder')),
('mission_reminder', 'Υπενθύμιση Αποστολής', 'Όταν στέλνεται υπενθύμιση για ανοιχτή αποστολή', 1, (SELECT id FROM email_templates WHERE code = 'mission_reminder')),
('complaint_submitted', 'Νέο Παράπονο (Admin)', 'Ειδοποίηση διαχειριστή όταν υποβάλλεται νέο παράπονο', 1, (SELECT id FROM email_templates WHERE code = 'complaint_submitted')),
('complaint_response', 'Απάντηση Παραπόνου', 'Ειδοποίηση εθελοντή όταν ο admin απαντήσει στο παράπονό του', 1, (SELECT id FROM email_templates WHERE code = 'complaint_response'));

INSERT IGNORE INTO `email_templates` (`code`, `name`, `subject`, `body_html`, `description`, `available_variables`) VALUES
('shift_swap_requested', 'Αίτημα Αντικατάστασης (προς αντικαταστάτη)', 'Ο {{requester_name}} σε προτείνει ως αντικαταστάτη - {{mission_title}}',
'<div style="font-family: Arial, sans-serif; max-width: 600px; margin: 0 auto;">
    <div style="background: #8e44ad; color: white; padding: 20px; text-align: center;">
        <h1>🔄 Αίτημα Αντικατάστασης</h1>
    </div>
    <div style="padding: 30px; background: #fff;">
        <h2>Γεια σας {{user_name}},</h2>
        <p>Ο/Η <strong>{{requester_name}}</strong> δεν μπορεί να παραστεί στη βάρδια και σας προτείνει ως αντικαταστάτη.</p>
        <div style="background: #f8f9fa; padding: 20px; border-radius: 8px; margin: 20px 0;">
            <p><strong>Αποστολή:</strong> {{mission_title}}</p>
            <p><strong>Βάρδια:</strong> {{shift_date}} ({{shift_time}})</p>
            <p><strong>Τοποθεσία:</strong> {{location}}</p>
        </div>
        {{#message}}<div style="background: #ede7f6; padding: 15px; border-radius: 8px; margin: 10px 0; border-left: 4px solid #8e44ad;"><strong>Μήνυμα:</strong> {{message}}</div>{{/message}}
        <p>Μπορείτε να αποδεχτείτε ή να αρνηθείτε από <a href="{{action_url}}">εδώ</a>.</p>
    </div>
    <div style="padding: 15px; background: #f8f9fa; text-align: center; font-size: 12px; color: #666;">{{app_name}}</div>
</div>',
'Αποστέλλεται στον εθελοντή που προτείνεται ως αντικαταστάτης',
'{{app_name}}, {{user_name}}, {{requester_name}}, {{mission_title}}, {{shift_date}}, {{shift_time}}, {{location}}, {{message}}, {{action_url}}'),

('shift_swap_accepted', 'Αποδοχή Αντικατάστασης (προς αιτούντα)', 'Ο {{replacement_name}} αποδέχτηκε την αντικατάσταση - {{mission_title}}',
'<div style="font-family: Arial, sans-serif; max-width: 600px; margin: 0 auto;">
    <div style="background: #27ae60; color: white; padding: 20px; text-align: center;">
        <h1>✅ Αποδοχή Αντικατάστασης</h1>
    </div>
    <div style="padding: 30px; background: #fff;">
        <h2>Γεια σας {{user_name}},</h2>
        <p>Ο/Η <strong>{{replacement_name}}</strong> αποδέχτηκε να σας αντικαταστήσει στη βάρδια.</p>
        <div style="background: #f8f9fa; padding: 20px; border-radius: 8px; margin: 20px 0;">
            <p><strong>Αποστολή:</strong> {{mission_title}}</p>
            <p><strong>Βάρδια:</strong> {{shift_date}} ({{shift_time}})</p>
        </div>
        <p>Το αίτημα αναμένει τελική έγκριση από τον διαχειριστή.</p>
    </div>
    <div style="padding: 15px; background: #f8f9fa; text-align: center; font-size: 12px; color: #666;">{{app_name}}</div>
</div>',
'Αποστέλλεται στον αιτούντα όταν ο αντικαταστάτης αποδεχτεί',
'{{app_name}}, {{user_name}}, {{replacement_name}}, {{mission_title}}, {{shift_date}}, {{shift_time}}'),

('shift_swap_approved', 'Έγκριση Αντικατάστασης (και στους δύο)', 'Η αντικατάσταση εγκρίθηκε - {{mission_title}}',
'<div style="font-family: Arial, sans-serif; max-width: 600px; margin: 0 auto;">
    <div style="background: #2980b9; color: white; padding: 20px; text-align: center;">
        <h1>✅ Αντικατάσταση Εγκρίθηκε</h1>
    </div>
    <div style="padding: 30px; background: #fff;">
        <h2>Γεια σας {{user_name}},</h2>
        <p>{{swap_message}}</p>
        <div style="background: #f8f9fa; padding: 20px; border-radius: 8px; margin: 20px 0;">
            <p><strong>Αποστολή:</strong> {{mission_title}}</p>
            <p><strong>Βάρδια:</strong> {{shift_date}} ({{shift_time}})</p>
        </div>
    </div>
    <div style="padding: 15px; background: #f8f9fa; text-align: center; font-size: 12px; color: #666;">{{app_name}}</div>
</div>',
'Αποστέλλεται και στους δύο εθελοντές όταν ο admin εγκρίνει την αντικατάσταση',
'{{app_name}}, {{user_name}}, {{swap_message}}, {{mission_title}}, {{shift_date}}, {{shift_time}}');

INSERT IGNORE INTO `notification_settings` (`code`, `name`, `description`, `email_enabled`, `email_template_id`) VALUES
('shift_swap_requested', 'Αίτημα Αντικατάστασης', 'Όταν ένας εθελοντής ζητά αντικατάσταση από άλλον', 1, (SELECT id FROM email_templates WHERE code = 'shift_swap_requested')),
('shift_swap_accepted', 'Αποδοχή Αντικατάστασης', 'Όταν ο αντικαταστάτης αποδεχτεί το αίτημα', 1, (SELECT id FROM email_templates WHERE code = 'shift_swap_accepted')),
('shift_swap_approved', 'Έγκριση Αντικατάστασης', 'Όταν ο admin εγκρίνει την αντικατάσταση βάρδιας', 1, (SELECT id FROM email_templates WHERE code = 'shift_swap_approved'));

-- Default certificate types
INSERT INTO `certificate_types` (`name`, `description`, `default_validity_months`, `is_required`) VALUES
('Πρώτες Βοήθειες', 'Πιστοποίηση Πρώτων Βοηθειών (BLS)', 36, 1),
('BLS/AED', 'Βασική Υποστήριξη Ζωής & Αυτόματος Εξωτερικός Απινιδωτής', 36, 0),
('Δίπλωμα Οδήγησης', 'Άδεια οδήγησης αυτοκινήτου / μοτοσυκλέτας', NULL, 0),
('PHTLS', 'Prehospital Trauma Life Support', 48, 0);

-- Default certificate settings
INSERT INTO `settings` (`setting_key`, `setting_value`) VALUES
('certificate_reminder_days_first', '30'),
('certificate_reminder_days_urgent', '7'),
('shelf_expiry_reminder_days', '30')
ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value);

-- Default volunteer positions
INSERT INTO `volunteer_positions` (`id`, `name`, `color`, `icon`, `sort_order`) VALUES
(1, 'Υπεύθυνος Τμήματος',   'primary', 'bi-person-lines-fill', 1),
(2, 'Υπεύθυνος Γραμματείας','info',    'bi-envelope-paper',    2),
(3, 'Εκπαιδευτής',          'success', 'bi-mortarboard',       3),
(4, 'Ταμίας',               'warning', 'bi-cash-coin',         4);

-- =============================================
-- TRAINING MODULE TABLES
-- =============================================

-- =============================================
-- TRAINING CATEGORIES TABLE
-- =============================================
CREATE TABLE IF NOT EXISTS `training_categories` (
    `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    `name` VARCHAR(100) NOT NULL,
    `description` TEXT NULL,
    `icon` VARCHAR(50) DEFAULT '📚',
    `display_order` INT DEFAULT 0,
    `is_active` TINYINT(1) DEFAULT 1,
    `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    `updated_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    INDEX `idx_categories_active` (`is_active`),
    INDEX `idx_categories_order` (`display_order`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- =============================================
-- TRAINING MATERIALS TABLE
-- =============================================
CREATE TABLE IF NOT EXISTS `training_materials` (
    `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    `category_id` INT UNSIGNED NOT NULL,
    `title` VARCHAR(255) NOT NULL,
    `description` TEXT NULL,
    `file_path` VARCHAR(500) NOT NULL,
    `file_type` VARCHAR(100) NOT NULL,
    `file_size` INT UNSIGNED NOT NULL,
    `uploaded_by` INT UNSIGNED NOT NULL,
    `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    `updated_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    FOREIGN KEY (`category_id`) REFERENCES `training_categories`(`id`) ON DELETE CASCADE,
    FOREIGN KEY (`uploaded_by`) REFERENCES `users`(`id`) ON DELETE CASCADE,
    INDEX `idx_materials_category` (`category_id`),
    INDEX `idx_materials_created` (`created_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- =============================================
-- TRAINING QUIZZES TABLE (Informal practice tests)
-- =============================================
CREATE TABLE IF NOT EXISTS `training_quizzes` (
    `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    `title` VARCHAR(255) NOT NULL,
    `description` TEXT NULL,
    `category_id` INT UNSIGNED NOT NULL,
    `questions_per_attempt` INT DEFAULT 10,
    `passing_percentage` INT DEFAULT 70,
    `time_limit_minutes` INT NULL,
    `is_active` TINYINT(1) DEFAULT 1,
    `created_by` INT UNSIGNED NOT NULL,
    `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    `updated_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    FOREIGN KEY (`category_id`) REFERENCES `training_categories`(`id`) ON DELETE CASCADE,
    FOREIGN KEY (`created_by`) REFERENCES `users`(`id`) ON DELETE CASCADE,
    INDEX `idx_quizzes_category` (`category_id`),
    INDEX `idx_quizzes_active` (`is_active`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- =============================================
-- TRAINING EXAMS TABLE (Official exams with random question selection)
-- =============================================
CREATE TABLE IF NOT EXISTS `training_exams` (
    `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    `title` VARCHAR(255) NOT NULL,
    `description` TEXT NULL,
    `category_id` INT UNSIGNED NOT NULL,
    `questions_per_attempt` INT DEFAULT 10,
    `passing_percentage` INT DEFAULT 70,
    `time_limit_minutes` INT NULL,
    `is_active` TINYINT(1) DEFAULT 1,
    `allow_retake` TINYINT(1) DEFAULT 0,
    `max_attempts` INT DEFAULT 1,
    `use_random_pool` TINYINT(1) DEFAULT 0,
    `available_from` DATETIME NULL,
    `available_until` DATETIME NULL,
    `created_by` INT UNSIGNED NOT NULL,
    `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    `updated_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    FOREIGN KEY (`category_id`) REFERENCES `training_categories`(`id`) ON DELETE CASCADE,
    FOREIGN KEY (`created_by`) REFERENCES `users`(`id`) ON DELETE CASCADE,
    INDEX `idx_exams_category` (`category_id`),
    INDEX `idx_exams_active` (`is_active`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- =============================================
-- TRAINING QUIZ QUESTIONS TABLE
-- =============================================
CREATE TABLE IF NOT EXISTS `training_quiz_questions` (
    `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    `category_id` INT UNSIGNED NOT NULL COMMENT 'Required - questions always belong to a category',
    `quiz_id` INT UNSIGNED NULL COMMENT 'Nullable - questions remain in pool when quiz is deleted',
    `question_type` ENUM('MULTIPLE_CHOICE', 'TRUE_FALSE', 'OPEN_ENDED') DEFAULT 'MULTIPLE_CHOICE',
    `question_text` TEXT NOT NULL,
    `option_a` VARCHAR(500) NULL,
    `option_b` VARCHAR(500) NULL,
    `option_c` VARCHAR(500) NULL,
    `option_d` VARCHAR(500) NULL,
    `correct_option` CHAR(1) NULL COMMENT 'A, B, C, D, or T/F for True/False',
    `explanation` TEXT NULL,
    `display_order` INT DEFAULT 0,
    `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    `updated_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    FOREIGN KEY (`category_id`) REFERENCES `training_categories`(`id`) ON DELETE CASCADE,
    FOREIGN KEY (`quiz_id`) REFERENCES `training_quizzes`(`id`) ON DELETE SET NULL,
    INDEX `idx_quiz_questions_category` (`category_id`),
    INDEX `idx_quiz_questions_quiz` (`quiz_id`),
    INDEX `idx_quiz_questions_order` (`display_order`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- =============================================
-- TRAINING EXAM QUESTIONS TABLE (Question pool for exams)
-- =============================================
CREATE TABLE IF NOT EXISTS `training_exam_questions` (
    `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    `category_id` INT UNSIGNED NOT NULL COMMENT 'Required - questions always belong to a category',
    `exam_id` INT UNSIGNED NULL COMMENT 'Nullable - questions remain in pool when exam is deleted',
    `question_type` ENUM('MULTIPLE_CHOICE', 'TRUE_FALSE', 'OPEN_ENDED') DEFAULT 'MULTIPLE_CHOICE',
    `question_text` TEXT NOT NULL,
    `option_a` VARCHAR(500) NULL,
    `option_b` VARCHAR(500) NULL,
    `option_c` VARCHAR(500) NULL,
    `option_d` VARCHAR(500) NULL,
    `correct_option` CHAR(1) NULL COMMENT 'A, B, C, D, or T/F for True/False',
    `explanation` TEXT NULL,
    `display_order` INT DEFAULT 0,
    `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    `updated_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    FOREIGN KEY (`category_id`) REFERENCES `training_categories`(`id`) ON DELETE CASCADE,
    FOREIGN KEY (`exam_id`) REFERENCES `training_exams`(`id`) ON DELETE SET NULL,
    INDEX `idx_exam_questions_category` (`category_id`),
    INDEX `idx_exam_questions_exam` (`exam_id`),
    INDEX `idx_exam_questions_order` (`display_order`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- =============================================
-- QUIZ ATTEMPTS TABLE (Repeatable practice)
-- =============================================
CREATE TABLE IF NOT EXISTS `quiz_attempts` (
    `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    `quiz_id` INT UNSIGNED NOT NULL,
    `user_id` INT UNSIGNED NOT NULL,
    `selected_questions_json` JSON NULL COMMENT 'Array of question IDs that were randomly selected',
    `score` INT DEFAULT 0,
    `total_questions` INT DEFAULT 0,
    `passing_percentage` INT DEFAULT 70,
    `passed` TINYINT(1) DEFAULT 0,
    `started_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    `completed_at` TIMESTAMP NULL,
    `time_taken_seconds` INT NULL,
    FOREIGN KEY (`quiz_id`) REFERENCES `training_quizzes`(`id`) ON DELETE CASCADE,
    FOREIGN KEY (`user_id`) REFERENCES `users`(`id`) ON DELETE CASCADE,
    INDEX `idx_quiz_attempts_user` (`user_id`),
    INDEX `idx_quiz_attempts_quiz` (`quiz_id`),
    INDEX `idx_quiz_attempts_completed` (`completed_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- =============================================
-- EXAM ATTEMPTS TABLE (Official one-time attempts)
-- =============================================
CREATE TABLE IF NOT EXISTS `exam_attempts` (
    `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    `exam_id` INT UNSIGNED NOT NULL,
    `user_id` INT UNSIGNED NOT NULL,
    `selected_questions_json` JSON NOT NULL COMMENT 'Array of question IDs that were randomly selected',
    `score` INT DEFAULT 0,
    `total_questions` INT DEFAULT 0,
    `passing_percentage` INT DEFAULT 70,
    `passed` TINYINT(1) DEFAULT 0,
    `started_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    `completed_at` TIMESTAMP NULL,
    `time_taken_seconds` INT NULL,
    FOREIGN KEY (`exam_id`) REFERENCES `training_exams`(`id`) ON DELETE CASCADE,
    FOREIGN KEY (`user_id`) REFERENCES `users`(`id`) ON DELETE CASCADE,
    UNIQUE KEY `unique_exam_attempt` (`exam_id`, `user_id`),
    INDEX `idx_exam_attempts_user` (`user_id`),
    INDEX `idx_exam_attempts_completed` (`completed_at`),
    INDEX `idx_exam_attempts_passed` (`passed`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- =============================================
-- USER ANSWERS TABLE (Stores all answers for quizzes and exams)
-- =============================================
CREATE TABLE IF NOT EXISTS `user_answers` (
    `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    `attempt_id` INT UNSIGNED NOT NULL,
    `attempt_type` ENUM('QUIZ', 'EXAM') NOT NULL,
    `question_id` INT UNSIGNED NOT NULL,
    `selected_option` VARCHAR(10) NULL COMMENT 'A, B, C, D, T, or F',
    `answer_text` TEXT NULL,
    `is_correct` TINYINT(1) NULL,
    `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    INDEX `idx_answers_attempt` (`attempt_id`, `attempt_type`),
    INDEX `idx_answers_question` (`question_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- =============================================
-- TRAINING USER PROGRESS TABLE (Track overall progress)
-- =============================================
CREATE TABLE IF NOT EXISTS `training_user_progress` (
    `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    `user_id` INT UNSIGNED NOT NULL,
    `category_id` INT UNSIGNED NOT NULL,
    `materials_viewed_json` LONGTEXT NULL COMMENT 'JSON array of material IDs viewed',
    `quizzes_completed` INT DEFAULT 0,
    `quizzes_passed` INT DEFAULT 0,
    `exams_passed` INT DEFAULT 0,
    `last_activity` TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (`user_id`) REFERENCES `users`(`id`) ON DELETE CASCADE,
    FOREIGN KEY (`category_id`) REFERENCES `training_categories`(`id`) ON DELETE CASCADE,
    UNIQUE KEY `unique_user_category` (`user_id`, `category_id`),
    INDEX `idx_progress_user` (`user_id`),
    INDEX `idx_progress_category` (`category_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- =============================================
-- TASK MANAGER TABLES
-- =============================================
CREATE TABLE IF NOT EXISTS `tasks` (
    `id` INT UNSIGNED PRIMARY KEY AUTO_INCREMENT,
    `title` VARCHAR(255) NOT NULL,
    `description` TEXT,
    `priority` ENUM('LOW', 'MEDIUM', 'HIGH', 'URGENT') DEFAULT 'MEDIUM',
    `status` ENUM('TODO', 'IN_PROGRESS', 'COMPLETED', 'CANCELED') DEFAULT 'TODO',
    `progress` INT DEFAULT 0,
    `deadline` DATETIME,
    `created_by` INT UNSIGNED NOT NULL,
    `responsible_user_id` INT UNSIGNED NULL,
    `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    `updated_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    `completed_at` DATETIME,
    FOREIGN KEY (`created_by`) REFERENCES `users`(`id`) ON DELETE RESTRICT,
    FOREIGN KEY (`responsible_user_id`) REFERENCES `users`(`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `subtasks` (
    `id` INT UNSIGNED PRIMARY KEY AUTO_INCREMENT,
    `task_id` INT UNSIGNED NOT NULL,
    `title` VARCHAR(255) NOT NULL,
    `is_completed` TINYINT(1) DEFAULT 0,
    `completed_at` DATETIME,
    `completed_by` INT UNSIGNED,
    `sort_order` INT DEFAULT 0,
    `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (`task_id`) REFERENCES `tasks`(`id`) ON DELETE CASCADE,
    FOREIGN KEY (`completed_by`) REFERENCES `users`(`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `task_assignments` (
    `id` INT UNSIGNED PRIMARY KEY AUTO_INCREMENT,
    `task_id` INT UNSIGNED NOT NULL,
    `user_id` INT UNSIGNED NOT NULL,
    `assigned_by` INT UNSIGNED NOT NULL,
    `assigned_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY `unique_assignment` (`task_id`, `user_id`),
    FOREIGN KEY (`task_id`) REFERENCES `tasks`(`id`) ON DELETE CASCADE,
    FOREIGN KEY (`user_id`) REFERENCES `users`(`id`) ON DELETE RESTRICT,
    FOREIGN KEY (`assigned_by`) REFERENCES `users`(`id`) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `task_comments` (
    `id` INT UNSIGNED PRIMARY KEY AUTO_INCREMENT,
    `task_id` INT UNSIGNED NOT NULL,
    `user_id` INT UNSIGNED NOT NULL,
    `comment` TEXT NOT NULL,
    `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    `updated_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    FOREIGN KEY (`task_id`) REFERENCES `tasks`(`id`) ON DELETE CASCADE,
    FOREIGN KEY (`user_id`) REFERENCES `users`(`id`) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- =============================================
-- MISSION CHAT TABLE
-- =============================================
CREATE TABLE IF NOT EXISTS `mission_chat_messages` (
    `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    `mission_id` INT UNSIGNED NOT NULL,
    `team_id` INT UNSIGNED NULL,
    `user_id` INT UNSIGNED NOT NULL,
    `message` TEXT NOT NULL,
    -- An id the phone makes for each message before sending it (migration
    -- v198): a message written with no signal is sent again later, and a send
    -- whose reply never arrived may already be stored - the same id is answered
    -- with the first row instead of posting twice. NULL for older rows.
    `client_uuid` VARCHAR(64) NULL,
    `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (`mission_id`) REFERENCES `missions`(`id`) ON DELETE CASCADE,
    FOREIGN KEY (`team_id`) REFERENCES `mission_teams`(`id`) ON DELETE CASCADE,
    FOREIGN KEY (`user_id`) REFERENCES `users`(`id`) ON DELETE CASCADE,
    INDEX `idx_chat_room` (`mission_id`, `team_id`, `id`),
    UNIQUE KEY `uk_chat_client_uuid` (`mission_id`, `user_id`, `client_uuid`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- =============================================
-- INDEXES FOR PERFORMANCE
-- =============================================
CREATE INDEX `idx_users_cohort_year` ON `users`(`cohort_year`);
-- No "IF NOT EXISTS" below (MariaDB-only extension, invalid on real MySQL) -
-- install.php's loader already tolerates the resulting "Duplicate key name"
-- error on a rerun, same as idx_users_cohort_year above always has.
CREATE INDEX `idx_tasks_status` ON `tasks`(`status`);
CREATE INDEX `idx_tasks_deadline` ON `tasks`(`deadline`);
CREATE INDEX `idx_tasks_created_by` ON `tasks`(`created_by`);
CREATE INDEX `idx_task_assignments_user` ON `task_assignments`(`user_id`);
CREATE INDEX `idx_task_comments_task` ON `task_comments`(`task_id`);

-- =============================================
-- EMAIL LOGS TABLE
-- =============================================
CREATE TABLE IF NOT EXISTS `email_logs` (
    `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    `recipient_email` VARCHAR(255) NOT NULL,
    `subject` VARCHAR(500) NOT NULL,
    `notification_code` VARCHAR(100) NULL,
    `status` ENUM('SUCCESS','FAILED') NOT NULL DEFAULT 'FAILED',
    `error_message` TEXT NULL,
    `smtp_log` TEXT NULL,
    `smtp_host` VARCHAR(255) NULL,
    `from_email` VARCHAR(255) NULL,
    `sent_by` INT UNSIGNED NULL,
    `created_at` DATETIME DEFAULT CURRENT_TIMESTAMP,
    INDEX `idx_email_logs_recipient` (`recipient_email`),
    INDEX `idx_email_logs_status` (`status`),
    INDEX `idx_email_logs_created` (`created_at`),
    INDEX `idx_email_logs_notification` (`notification_code`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- =============================================
-- VOLUNTEER GPS PINGS
-- =============================================
CREATE TABLE IF NOT EXISTS `volunteer_pings` (
    `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    `user_id` INT UNSIGNED NOT NULL,
    `shift_id` INT UNSIGNED NOT NULL,
    `lat` DECIMAL(10, 8) NOT NULL,
    `lng` DECIMAL(11, 8) NOT NULL,
    `accuracy_meters` DECIMAL(8, 2) NULL COMMENT 'Geolocation API accuracy radius, meters',
    `battery_level` TINYINT UNSIGNED NULL COMMENT 'Phone battery percentage (0-100) at time of ping, best-effort',
    `source` ENUM('manual','auto') NOT NULL DEFAULT 'manual',
    `via` ENUM('browser','native','mesh') NULL COMMENT 'Which client produced the fix; NULL = unknown (pre-v159 rows); mesh = over the LoRa radio via the command post gateway',
    `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    `raw_lat` DECIMAL(10, 8) NULL COMMENT 'What the device reported; lat/lng hold the filtered estimate (v163). NULL = pre-v163 row, lat/lng are raw',
    `raw_lng` DECIMAL(11, 8) NULL,
    `raw_accuracy_m` DECIMAL(8, 2) NULL COMMENT 'Device-reported accuracy of raw_lat/raw_lng; accuracy_meters is the estimate''s',
    `speed_mps` DECIMAL(6, 2) NULL COMMENT 'Device-reported (Doppler) speed, m/s; NULL = not reported',
    `gnss_used` TINYINT UNSIGNED NULL COMMENT 'Satellites used in the fix (Android app); NULL = not reported',
    `gnss_cn0` DECIMAL(4, 1) NULL COMMENT 'Mean C/N0 (dB-Hz) of the 4 strongest satellites used',
    `gnss_dual` TINYINT(1) NULL COMMENT '1 = a second frequency (L5/E5a/B2a) was used',
    FOREIGN KEY (`user_id`) REFERENCES `users`(`id`) ON DELETE CASCADE,
    FOREIGN KEY (`shift_id`) REFERENCES `shifts`(`id`) ON DELETE CASCADE,
    INDEX `idx_pings_shift_time` (`shift_id`, `created_at`),
    INDEX `idx_pings_user_shift` (`user_id`, `shift_id`),
    INDEX `idx_pings_shift_user` (`shift_id`, `user_id`),
    INDEX `idx_pings_shift_source_time` (`shift_id`, `source`, `created_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- RESCUER VITALS (heart rate from a standard Bluetooth LE Heart Rate Service
-- sensor, 0x180D -- chest strap, armband, or a Huawei watch/band in "HR Data
-- Broadcast" mode). One table serves both the Action Room live badge and the
-- post-mission report, so there is no separate history store to reconcile.
-- The unique key makes ingest idempotent: a client re-flushing an offline
-- buffer writes the batch once instead of drawing the curve twice.
CREATE TABLE IF NOT EXISTS `volunteer_vitals` (
    `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    `user_id` INT UNSIGNED NOT NULL,
    `shift_id` INT UNSIGNED NOT NULL,
    `bpm` SMALLINT UNSIGNED NOT NULL COMMENT 'Heart rate for this sampling window, beats per minute',
    `bpm_min` SMALLINT UNSIGNED NULL COMMENT 'Lowest 1Hz reading inside the window, best-effort',
    `bpm_max` SMALLINT UNSIGNED NULL COMMENT 'Highest 1Hz reading inside the window, best-effort',
    `source` ENUM('ble','manual','simulated') NOT NULL DEFAULT 'ble',
    `device_name` VARCHAR(64) NULL COMMENT 'Sensor name as advertised over BLE, for the tooltip',
    `recorded_at` DATETIME NOT NULL COMMENT 'Sample time: client clock corrected by measured server skew',
    `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (`user_id`) REFERENCES `users`(`id`) ON DELETE CASCADE,
    FOREIGN KEY (`shift_id`) REFERENCES `shifts`(`id`) ON DELETE CASCADE,
    UNIQUE KEY `uk_vitals_sample` (`user_id`, `shift_id`, `recorded_at`),
    INDEX `idx_vitals_shift_user` (`shift_id`, `user_id`, `id`),
    INDEX `idx_vitals_recorded` (`recorded_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
-- MOBILE APP API TOKENS (native Android/iOS wrapper — bearer-token auth for
-- the background-location plugin, which posts pings from detached native code
-- with no live browser session/CSRF token to hand off)
-- GPS fixes the server refused, counted per reason (v163). Only a count and
-- the last time: the refused position itself is never stored (that is the
-- point of refusing it), but "how often was this phone refused, and why" is
-- what the GPS quality report needs to tell a bad phone from a bad sky.
CREATE TABLE IF NOT EXISTS `volunteer_ping_refusals` (
    `mission_id` INT UNSIGNED NOT NULL,
    `user_id` INT UNSIGNED NOT NULL,
    `reason` VARCHAR(20) NOT NULL,
    `refused_count` INT UNSIGNED NOT NULL DEFAULT 0,
    `last_refused_at` TIMESTAMP NULL,
    PRIMARY KEY (`mission_id`, `user_id`, `reason`),
    FOREIGN KEY (`mission_id`) REFERENCES `missions`(`id`) ON DELETE CASCADE,
    FOREIGN KEY (`user_id`) REFERENCES `users`(`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
-- Each refused fix on its own (v171): when it was taken, why, where and how
-- accurate the phone said it was. Never a map position — it lives only here,
-- for the GPS quality report, which uses it to tell a gap the server made
-- (fixes arrived and were turned away) from one the phone made (nothing came).
CREATE TABLE IF NOT EXISTS `volunteer_ping_refusal_log` (
    `id` BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    `mission_id` INT UNSIGNED NOT NULL,
    `user_id` INT UNSIGNED NOT NULL,
    `reason` VARCHAR(20) NOT NULL,
    `via` ENUM('browser','native') NULL,
    `lat` DECIMAL(10, 8) NULL,
    `lng` DECIMAL(11, 8) NULL,
    `accuracy_m` DECIMAL(8, 2) NULL COMMENT 'Device-reported accuracy of the refused fix',
    `speed_mps` DECIMAL(6, 2) NULL COMMENT 'Device-reported (Doppler) speed, m/s',
    `implied_kmh` DECIMAL(8, 1) NULL COMMENT 'Speed the jump implied (implausible only)',
    `gnss_used` TINYINT UNSIGNED NULL,
    `gnss_cn0` DECIMAL(4, 1) NULL,
    `fix_at` DATETIME NOT NULL COMMENT 'When the fix was TAKEN, like volunteer_pings.created_at',
    `created_at` TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP,
    INDEX `idx_refusal_log_mission_user` (`mission_id`, `user_id`, `fix_at`),
    FOREIGN KEY (`mission_id`) REFERENCES `missions`(`id`) ON DELETE CASCADE,
    FOREIGN KEY (`user_id`) REFERENCES `users`(`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE IF NOT EXISTS `mobile_api_tokens` (
    `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    `user_id` INT UNSIGNED NOT NULL,
    `token_hash` CHAR(64) NOT NULL COMMENT 'SHA-256 of the raw token; raw value is never stored',
    `device_label` VARCHAR(100) NOT NULL DEFAULT 'Android app',
    `has_barometer` TINYINT NULL DEFAULT NULL COMMENT 'v199: 1 = the phone has a pressure sensor, 0 = it has none, NULL = never reported',
    `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    `last_used_at` TIMESTAMP NULL,
    `revoked_at` TIMESTAMP NULL,
    FOREIGN KEY (`user_id`) REFERENCES `users`(`id`) ON DELETE CASCADE,
    UNIQUE KEY `unique_token_hash` (`token_hash`),
    INDEX `idx_mobile_tokens_user` (`user_id`, `revoked_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
-- «Να με θυμάσαι» (v164): one row per remembered device. The cookie carries
-- selector:validator; only a SHA-256 of the validator is stored here.
CREATE TABLE IF NOT EXISTS `user_remember_tokens` (
    `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    `user_id` INT UNSIGNED NOT NULL,
    `selector` CHAR(24) NOT NULL COMMENT 'Public half of the cookie, used to find the row',
    `validator_hash` CHAR(64) NOT NULL COMMENT 'SHA-256 of the secret half; the secret itself is never stored',
    `user_agent` VARCHAR(255) NULL,
    `created_at` TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP,
    `last_used_at` TIMESTAMP NULL,
    `expires_at` DATETIME NOT NULL,
    UNIQUE KEY `uk_remember_selector` (`selector`),
    INDEX `idx_remember_user` (`user_id`, `expires_at`),
    FOREIGN KEY (`user_id`) REFERENCES `users`(`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- =============================================
-- INVENTORY SYSTEM TABLES
-- =============================================

-- INVENTORY CATEGORIES
CREATE TABLE IF NOT EXISTS `inventory_categories` (
    `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    `name` VARCHAR(255) NOT NULL,
    `description` TEXT NULL,
    `icon` VARCHAR(10) DEFAULT '📦',
    `color` VARCHAR(7) DEFAULT '#6c757d',
    `sort_order` INT DEFAULT 0,
    `is_active` TINYINT(1) DEFAULT 1,
    `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY `unique_name` (`name`),
    INDEX `idx_active` (`is_active`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- INVENTORY LOCATIONS
CREATE TABLE IF NOT EXISTS `inventory_locations` (
    `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    `name` VARCHAR(255) NOT NULL,
    `department_id` INT UNSIGNED NULL,
    `location_type` ENUM('warehouse','vehicle','room','other') DEFAULT 'warehouse',
    `address` TEXT NULL,
    `capacity` INT NULL,
    `current_items_count` INT DEFAULT 0,
    `notes` TEXT NULL,
    `is_active` TINYINT(1) DEFAULT 1,
    `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY `unique_name` (`name`),
    FOREIGN KEY (`department_id`) REFERENCES `departments`(`id`) ON DELETE SET NULL,
    INDEX `idx_department` (`department_id`),
    INDEX `idx_type` (`location_type`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Default inventory categories
INSERT INTO `inventory_categories` (`name`, `icon`, `color`, `sort_order`) VALUES
('Φαρμακεία', '💊', '#dc3545', 1),
('Ιατρικός Εξοπλισμός', '🏥', '#28a745', 2),
('Επικοινωνία', '📢', '#17a2b8', 3),
('Σκηνές & Εξοπλισμός', '⛺', '#ffc107', 4),
('Εκπαίδευση', '📚', '#6c757d', 5),
('Ασύρματοι', '📻', '#007bff', 6),
('Οχήματα', '🚑', '#e83e8c', 7),
('Γενικά', '📦', '#6c757d', 8)
ON DUPLICATE KEY UPDATE `sort_order` = VALUES(`sort_order`);

-- Default inventory locations
INSERT INTO `inventory_locations` (`name`, `location_type`, `notes`) VALUES
('Κεντρική Αποθήκη', 'warehouse', 'Κύρια αποθήκη υλικών'),
('Αποθήκη Οχημάτων', 'vehicle', 'Αποθήκη εντός οχημάτων'),
('Γραφείο', 'room', 'Γραφείο διοίκησης')
ON DUPLICATE KEY UPDATE `notes` = VALUES(`notes`);

-- INVENTORY ITEMS
CREATE TABLE IF NOT EXISTS `inventory_items` (
    `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    `barcode` VARCHAR(50) NOT NULL,
    `name` VARCHAR(255) NOT NULL,
    `registration_date` DATE NULL,
    `registration_number` VARCHAR(50) NULL,
    `description` TEXT NULL,
    `category_id` INT UNSIGNED NULL,
    `department_id` INT UNSIGNED NULL,
    `location_id` INT UNSIGNED NULL,
    `location_notes` TEXT NULL,
    `status` ENUM('available','booked','maintenance','damaged') DEFAULT 'available',
    `condition_notes` TEXT NULL,
    `booked_by_user_id` INT UNSIGNED NULL,
    `booked_by_name` VARCHAR(255) NULL,
    `booking_date` DATETIME NULL,
    `expected_return_date` DATETIME NULL,
    `quantity` INT DEFAULT 1,
    `image_url` VARCHAR(500) NULL,
    `is_active` TINYINT(1) DEFAULT 1,
    `created_by` INT UNSIGNED NULL,
    `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    `updated_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    FOREIGN KEY (`category_id`) REFERENCES `inventory_categories`(`id`) ON DELETE SET NULL,
    FOREIGN KEY (`department_id`) REFERENCES `departments`(`id`) ON DELETE SET NULL,
    FOREIGN KEY (`location_id`) REFERENCES `inventory_locations`(`id`) ON DELETE SET NULL,
    FOREIGN KEY (`booked_by_user_id`) REFERENCES `users`(`id`) ON DELETE SET NULL,
    FOREIGN KEY (`created_by`) REFERENCES `users`(`id`) ON DELETE SET NULL,
    UNIQUE KEY `unique_barcode` (`barcode`),
    INDEX `idx_status` (`status`),
    INDEX `idx_department` (`department_id`),
    INDEX `idx_category` (`category_id`),
    INDEX `idx_location` (`location_id`),
    INDEX `idx_active` (`is_active`),
    INDEX `idx_dept_status` (`department_id`, `status`),
    FULLTEXT INDEX `idx_search` (`name`, `description`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- INVENTORY BOOKINGS
CREATE TABLE IF NOT EXISTS `inventory_bookings` (
    `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    `item_id` INT UNSIGNED NOT NULL,
    `user_id` INT UNSIGNED NOT NULL,
    `volunteer_name` VARCHAR(255) NULL,
    `volunteer_phone` VARCHAR(20) NULL,
    `volunteer_email` VARCHAR(255) NULL,
    `mission_location` VARCHAR(500) NULL,
    `booking_type` ENUM('single','bulk') DEFAULT 'single',
    `expected_return_date` DATE NULL,
    `notes` TEXT NULL,
    `status` ENUM('active','overdue','returned','lost') DEFAULT 'active',
    `return_date` DATETIME NULL,
    `returned_by_user_id` INT UNSIGNED NULL,
    `return_notes` TEXT NULL,
    `actual_hours` DECIMAL(8,2) NULL,
    `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    `updated_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    FOREIGN KEY (`item_id`) REFERENCES `inventory_items`(`id`) ON DELETE CASCADE,
    FOREIGN KEY (`user_id`) REFERENCES `users`(`id`) ON DELETE CASCADE,
    FOREIGN KEY (`returned_by_user_id`) REFERENCES `users`(`id`) ON DELETE SET NULL,
    INDEX `idx_status` (`status`),
    INDEX `idx_item` (`item_id`),
    INDEX `idx_user` (`user_id`),
    INDEX `idx_dates` (`created_at`, `return_date`),
    INDEX `idx_status_dates` (`status`, `created_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- INVENTORY NOTES
CREATE TABLE IF NOT EXISTS `inventory_notes` (
    `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    `item_id` INT UNSIGNED NOT NULL,
    `item_name` VARCHAR(255) NULL,
    `note_type` ENUM('booking','return','maintenance','damage','general') DEFAULT 'general',
    `content` TEXT NOT NULL,
    `priority` ENUM('low','medium','high','urgent') DEFAULT 'medium',
    `status` ENUM('pending','acknowledged','in_progress','resolved','archived') DEFAULT 'pending',
    `status_history` JSON NULL,
    `related_booking_id` INT UNSIGNED NULL,
    `assigned_to_user_id` INT UNSIGNED NULL,
    `created_by_user_id` INT UNSIGNED NULL,
    `created_by_name` VARCHAR(255) NULL,
    `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    `resolved_at` DATETIME NULL,
    `resolved_by_user_id` INT UNSIGNED NULL,
    `resolution_notes` TEXT NULL,
    FOREIGN KEY (`item_id`) REFERENCES `inventory_items`(`id`) ON DELETE CASCADE,
    FOREIGN KEY (`related_booking_id`) REFERENCES `inventory_bookings`(`id`) ON DELETE SET NULL,
    FOREIGN KEY (`created_by_user_id`) REFERENCES `users`(`id`) ON DELETE SET NULL,
    FOREIGN KEY (`assigned_to_user_id`) REFERENCES `users`(`id`) ON DELETE SET NULL,
    FOREIGN KEY (`resolved_by_user_id`) REFERENCES `users`(`id`) ON DELETE SET NULL,
    INDEX `idx_status` (`status`),
    INDEX `idx_priority` (`priority`),
    INDEX `idx_item` (`item_id`),
    INDEX `idx_type` (`note_type`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- INVENTORY FIXED ASSETS
CREATE TABLE IF NOT EXISTS `inventory_fixed_assets` (
    `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    `name` VARCHAR(255) NOT NULL,
    `barcode` VARCHAR(50) NULL,
    `description` TEXT NULL,
    `location` VARCHAR(255) NULL,
    `department_id` INT UNSIGNED NULL,
    `status` ENUM('available','checked_out','retired') DEFAULT 'available',
    `checked_out_to_user_id` INT UNSIGNED NULL,
    `checked_out_to_name` VARCHAR(255) NULL,
    `checked_out_phone` VARCHAR(20) NULL,
    `checked_out_at` DATETIME NULL,
    `checkout_notes` TEXT NULL,
    `purchase_date` DATE NULL,
    `purchase_cost` DECIMAL(10,2) NULL,
    `serial_number` VARCHAR(100) NULL,
    `condition_notes` TEXT NULL,
    `is_active` TINYINT(1) DEFAULT 1,
    `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    `updated_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY `unique_barcode` (`barcode`),
    FOREIGN KEY (`department_id`) REFERENCES `departments`(`id`) ON DELETE SET NULL,
    FOREIGN KEY (`checked_out_to_user_id`) REFERENCES `users`(`id`) ON DELETE SET NULL,
    INDEX `idx_status` (`status`),
    INDEX `idx_department` (`department_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- INVENTORY DEPARTMENT ACCESS
CREATE TABLE IF NOT EXISTS `inventory_department_access` (
    `user_id` INT UNSIGNED NOT NULL,
    `department_id` INT UNSIGNED NOT NULL,
    `access_level` ENUM('viewer','manager','admin') DEFAULT 'viewer',
    `can_book` TINYINT(1) DEFAULT 1,
    `can_manage_items` TINYINT(1) DEFAULT 0,
    `can_approve_bookings` TINYINT(1) DEFAULT 0,
    `granted_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    `granted_by_user_id` INT UNSIGNED NULL,
    PRIMARY KEY (`user_id`, `department_id`),
    FOREIGN KEY (`user_id`) REFERENCES `users`(`id`) ON DELETE CASCADE,
    FOREIGN KEY (`department_id`) REFERENCES `departments`(`id`) ON DELETE CASCADE,
    FOREIGN KEY (`granted_by_user_id`) REFERENCES `users`(`id`) ON DELETE SET NULL,
    INDEX `idx_access_level` (`access_level`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- INVENTORY SHELF ITEMS (consumable items with expiry)
CREATE TABLE IF NOT EXISTS `inventory_shelf_items` (
    `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    `name` VARCHAR(255) NOT NULL,
    `quantity` INT NOT NULL DEFAULT 1,
    `shelf` VARCHAR(100) NULL,
    `expiry_date` DATE NULL,
    `notes` TEXT NULL,
    `department_id` INT UNSIGNED NULL,
    `sort_order` INT DEFAULT 0,
    `created_by` INT UNSIGNED NULL,
    `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    `updated_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    FOREIGN KEY (`department_id`) REFERENCES `departments`(`id`) ON DELETE SET NULL,
    FOREIGN KEY (`created_by`) REFERENCES `users`(`id`) ON DELETE SET NULL,
    INDEX `idx_expiry` (`expiry_date`),
    INDEX `idx_shelf` (`shelf`),
    INDEX `idx_department` (`department_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- INVENTORY KITS
CREATE TABLE IF NOT EXISTS `inventory_kits` (
    `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    `barcode` VARCHAR(50) NOT NULL UNIQUE,
    `name` VARCHAR(255) NOT NULL,
    `description` TEXT NULL,
    `department_id` INT UNSIGNED NULL,
    `created_by` INT UNSIGNED NULL,
    `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    `updated_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    FOREIGN KEY (`department_id`) REFERENCES `departments`(`id`) ON DELETE SET NULL,
    FOREIGN KEY (`created_by`) REFERENCES `users`(`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- INVENTORY KIT ITEMS (pivot)
CREATE TABLE IF NOT EXISTS `inventory_kit_items` (
    `kit_id` INT UNSIGNED NOT NULL,
    `item_id` INT UNSIGNED NOT NULL,
    PRIMARY KEY (`kit_id`, `item_id`),
    FOREIGN KEY (`kit_id`) REFERENCES `inventory_kits`(`id`) ON DELETE CASCADE,
    FOREIGN KEY (`item_id`) REFERENCES `inventory_items`(`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- =============================================
-- NEWSLETTER SYSTEM TABLES
-- =============================================

-- NEWSLETTER TEMPLATES
CREATE TABLE IF NOT EXISTS `newsletter_templates` (
    `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    `name` VARCHAR(100) NOT NULL,
    `body_html` MEDIUMTEXT NOT NULL,
    `is_default` TINYINT(1) NOT NULL DEFAULT 0,
    `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- NEWSLETTERS
CREATE TABLE IF NOT EXISTS `newsletters` (
    `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    `title` VARCHAR(255) NOT NULL,
    `subject` VARCHAR(255) NOT NULL,
    `body_html` MEDIUMTEXT NOT NULL,
    `status` ENUM('draft','sending','sent','failed') NOT NULL DEFAULT 'draft',
    `filter_roles` JSON NULL COMMENT 'Array of roles to send to, NULL = all',
    `filter_dept_id` INT UNSIGNED NULL COMMENT 'Limit to one department, NULL = all',
    `extra_emails` TEXT NULL COMMENT 'Manual email addresses, one per line',
    `template_id` INT UNSIGNED NULL COMMENT 'FK to newsletter_templates',
    `total_recipients` INT UNSIGNED NOT NULL DEFAULT 0,
    `sent_count` INT UNSIGNED NOT NULL DEFAULT 0,
    `failed_count` INT UNSIGNED NOT NULL DEFAULT 0,
    `created_by` INT UNSIGNED NOT NULL,
    `sent_at` TIMESTAMP NULL DEFAULT NULL,
    `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    INDEX `idx_newsletters_status` (`status`),
    INDEX `idx_newsletters_created_by` (`created_by`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- NEWSLETTER SENDS
CREATE TABLE IF NOT EXISTS `newsletter_sends` (
    `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    `newsletter_id` INT UNSIGNED NOT NULL,
    `user_id` INT UNSIGNED NULL,
    `email` VARCHAR(255) NOT NULL,
    `name` VARCHAR(255) NOT NULL DEFAULT '',
    `status` ENUM('pending','sent','failed') NOT NULL DEFAULT 'pending',
    `error_msg` TEXT NULL,
    `sent_at` TIMESTAMP NULL DEFAULT NULL,
    INDEX `idx_ns_newsletter_id` (`newsletter_id`),
    INDEX `idx_ns_user_id` (`user_id`),
    INDEX `idx_ns_status` (`status`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- NEWSLETTER UNSUBSCRIBES
CREATE TABLE IF NOT EXISTS `newsletter_unsubscribes` (
    `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    `user_id` INT UNSIGNED NULL,
    `email` VARCHAR(255) NOT NULL,
    `token` VARCHAR(64) NOT NULL,
    `newsletter_id` INT UNSIGNED NULL COMMENT 'Campaign that triggered unsubscribe',
    `unsubscribed_at` TIMESTAMP NULL DEFAULT NULL,
    `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY `uq_nu_token` (`token`),
    INDEX `idx_nu_email` (`email`),
    INDEX `idx_nu_user_id` (`user_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- NEWSLETTER PRESETS (Πρότυπα Περιεχομένου)
CREATE TABLE IF NOT EXISTS `newsletter_presets` (
    `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    `name` VARCHAR(150) NOT NULL,
    `description` VARCHAR(255) NULL,
    `body_html` MEDIUMTEXT NOT NULL,
    `created_by` INT UNSIGNED NULL,
    `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- =============================================
-- CITIZENS TABLE (Πολίτες)
-- =============================================
CREATE TABLE IF NOT EXISTS `citizens` (
    `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    `first_name_gr` VARCHAR(100) NOT NULL COMMENT 'Όνομα (Ελληνικά)',
    `last_name_gr` VARCHAR(100) NOT NULL COMMENT 'Επίθετο (Ελληνικά)',
    `first_name_lat` VARCHAR(100) NULL COMMENT 'Όνομα (Λατινικά)',
    `last_name_lat` VARCHAR(100) NULL COMMENT 'Επίθετο (Λατινικά)',
    `seminar_type` VARCHAR(30) NULL COMMENT 'Είδος σεμιναρίου',
    `birth_date` DATE NULL COMMENT 'Ημερομηνία γέννησης',
    `email` VARCHAR(255) NULL,
    `phone` VARCHAR(30) NULL,
    `contact_done` TINYINT(1) NOT NULL DEFAULT 0 COMMENT 'Επικοινωνία',
    `contact_done_at` DATETIME NULL COMMENT 'Ημερομηνία επικοινωνίας',
    `payment_done` TINYINT(1) NOT NULL DEFAULT 0 COMMENT 'Πληρωμή',
    `payment_done_at` DATETIME NULL COMMENT 'Ημερομηνία πληρωμής',
    `completed` TINYINT(1) NOT NULL DEFAULT 0 COMMENT 'Έχει ολοκληρώσει',
    `completed_at` DATETIME NULL COMMENT 'Ημερομηνία ολοκλήρωσης',
    `notes` TEXT NULL,
    `created_by` INT UNSIGNED NULL,
    `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    `updated_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    INDEX `idx_citizens_name_gr` (`last_name_gr`, `first_name_gr`),
    INDEX `idx_citizens_email` (`email`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- =============================================
-- CITIZEN CERTIFICATE TYPES TABLE (Τύποι Πιστοποιητικών)
-- =============================================
CREATE TABLE IF NOT EXISTS `citizen_certificate_types` (
    `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    `name` VARCHAR(150) NOT NULL,
    `description` TEXT NULL,
    `is_active` TINYINT(1) NOT NULL DEFAULT 1,
    `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    `updated_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- =============================================
-- CITIZEN CERTIFICATES TABLE (Πιστοποιητικά Πολιτών)
-- =============================================
CREATE TABLE IF NOT EXISTS `citizen_certificates` (
    `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    `certificate_type_id` INT UNSIGNED NULL,
    `first_name` VARCHAR(100) NOT NULL COMMENT 'Όνομα',
    `last_name` VARCHAR(100) NOT NULL COMMENT 'Επίθετο',
    `phone` VARCHAR(30) NULL COMMENT 'Τηλέφωνο',
    `birth_date` DATE NULL COMMENT 'Ημερομηνία γέννησης',
    `issue_date` DATE NULL COMMENT 'Ημ. Έκδοσης',
    `expiry_date` DATE NULL COMMENT 'Ημ. Λήξης',
    `email` VARCHAR(255) NULL COMMENT 'Email πολίτη',
    `notes` TEXT NULL,
    `reminder_sent_3m` TINYINT(1) NOT NULL DEFAULT 0 COMMENT 'Στάλθηκε υπενθύμιση 3 μηνών',
    `reminder_sent_1m` TINYINT(1) NOT NULL DEFAULT 0 COMMENT 'Στάλθηκε υπενθύμιση 1 μήνα',
    `reminder_sent_1w` TINYINT(1) NOT NULL DEFAULT 0 COMMENT 'Στάλθηκε υπενθύμιση 1 εβδομάδας',
    `reminder_sent_expired` TINYINT(1) NOT NULL DEFAULT 0 COMMENT 'Στάλθηκε ειδοποίηση λήξης',
    `created_by` INT UNSIGNED NULL,
    `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    `updated_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    INDEX `idx_cc_type` (`certificate_type_id`),
    INDEX `idx_cc_name` (`last_name`, `first_name`),
    INDEX `idx_cc_expiry` (`expiry_date`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- =============================================
-- COMPLAINTS TABLE (Παράπονα Εθελοντών)
-- =============================================
CREATE TABLE IF NOT EXISTS `complaints` (
    `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    `user_id` INT UNSIGNED NOT NULL COMMENT 'Ο εθελοντής που υπέβαλε',
    `mission_id` INT UNSIGNED NULL COMMENT 'Σχετική αποστολή (προαιρετικό)',
    `category` ENUM('MISSION','EQUIPMENT','BEHAVIOR','ADMIN','OTHER') NOT NULL DEFAULT 'OTHER' COMMENT 'Κατηγορία παραπόνου',
    `priority` ENUM('LOW','MEDIUM','HIGH') NOT NULL DEFAULT 'MEDIUM' COMMENT 'Προτεραιότητα',
    `subject` VARCHAR(255) NOT NULL COMMENT 'Θέμα',
    `body` TEXT NOT NULL COMMENT 'Κείμενο παραπόνου',
    `status` ENUM('NEW','IN_REVIEW','RESOLVED','REJECTED') NOT NULL DEFAULT 'NEW' COMMENT 'Κατάσταση',
    `admin_response` TEXT NULL COMMENT 'Απάντηση διαχειριστή',
    `responded_by` INT UNSIGNED NULL COMMENT 'Ποιος απάντησε',
    `responded_at` DATETIME NULL COMMENT 'Πότε απάντησε',
    `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    `updated_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    FOREIGN KEY (`user_id`) REFERENCES `users`(`id`) ON DELETE CASCADE,
    FOREIGN KEY (`mission_id`) REFERENCES `missions`(`id`) ON DELETE SET NULL,
    FOREIGN KEY (`responded_by`) REFERENCES `users`(`id`) ON DELETE SET NULL,
    INDEX `idx_complaint_user` (`user_id`),
    INDEX `idx_complaint_status` (`status`),
    INDEX `idx_complaint_category` (`category`),
    INDEX `idx_complaint_mission` (`mission_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- =============================================
-- PUSH SUBSCRIPTIONS TABLE (PWA Web Push)
-- =============================================
CREATE TABLE IF NOT EXISTS `push_subscriptions` (
    `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    `user_id` INT UNSIGNED NOT NULL,
    `endpoint` TEXT NOT NULL,
    `p256dh_key` VARCHAR(255) NOT NULL,
    `auth_key` VARCHAR(255) NOT NULL,
    `user_agent` VARCHAR(255) NULL,
    `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    `updated_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    FOREIGN KEY (`user_id`) REFERENCES `users`(`id`) ON DELETE CASCADE,
    INDEX `idx_push_user` (`user_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- =============================================
-- TELEGRAM LINK TOKENS TABLE
-- One-shot handshake for connecting a user's account to a Telegram chat: the
-- user opens https://t.me/<bot>?start=<token>, Telegram sends /start <token>
-- to our webhook, which resolves the token back to user_id here. At most one
-- pending token per user (regenerating deletes any previous one).
-- =============================================
CREATE TABLE IF NOT EXISTS `telegram_link_tokens` (
    `token` VARCHAR(64) NOT NULL PRIMARY KEY,
    `user_id` INT UNSIGNED NOT NULL,
    `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (`user_id`) REFERENCES `users`(`id`) ON DELETE CASCADE,
    INDEX `idx_telegram_token_user` (`user_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- =============================================
-- MOBILIZATION BROADCASTS TABLE
-- Audit history for the "Άμεση Κινητοποίηση" admin broadcast — one row per
-- send, with delivery counts against all users linked to Telegram at the time.
-- =============================================
CREATE TABLE IF NOT EXISTS `mobilization_broadcasts` (
    `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    `message` TEXT NOT NULL,
    `sent_by` INT UNSIGNED NULL,
    `recipients_count` INT UNSIGNED NOT NULL DEFAULT 0,
    `delivered_count` INT UNSIGNED NOT NULL DEFAULT 0,
    `failed_count` INT UNSIGNED NOT NULL DEFAULT 0,
    `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    `closed_at` DATETIME NULL,
    `closed_by` INT UNSIGNED NULL,
    FOREIGN KEY (`sent_by`) REFERENCES `users`(`id`) ON DELETE SET NULL,
    INDEX `idx_mobilization_created` (`created_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- =============================================
-- MOBILIZATION BROADCAST RECIPIENTS TABLE
-- Per-volunteer delivery detail behind "who saw this" on mobilization.php.
-- =============================================
CREATE TABLE IF NOT EXISTS `mobilization_broadcast_recipients` (
    `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    `broadcast_id` INT UNSIGNED NOT NULL,
    `user_id` INT UNSIGNED NOT NULL,
    `status` ENUM('pending','delivered','failed') NOT NULL,
    `channel` ENUM('telegram','email') NULL,
    `token` CHAR(48) NULL,
    `answer` ENUM('yes','later','no') NULL,
    `answered_at` DATETIME NULL,
    `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (`broadcast_id`) REFERENCES `mobilization_broadcasts`(`id`) ON DELETE CASCADE,
    FOREIGN KEY (`user_id`) REFERENCES `users`(`id`) ON DELETE CASCADE,
    INDEX `idx_mob_recipients_broadcast` (`broadcast_id`),
    UNIQUE INDEX `idx_mob_recipients_token` (`token`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ==================================================
-- WEATHER CACHE TABLE
-- ==================================================
CREATE TABLE IF NOT EXISTS `weather_cache` (
    `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    `mission_id` INT UNSIGNED NOT NULL,
    `weather_json` TEXT NOT NULL,
    `fetched_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY `uq_weather_mission` (`mission_id`),
    FOREIGN KEY (`mission_id`) REFERENCES `missions`(`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- =============================================
-- MISSION TEAMS (War Room team assignments)
-- =============================================
CREATE TABLE IF NOT EXISTS `mission_teams` (
    `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    `mission_id` INT UNSIGNED NOT NULL,
    `codename` VARCHAR(20) NOT NULL,
    `team_number` TINYINT UNSIGNED NULL,
    `color` VARCHAR(7) NULL,
    `transport` ENUM('foot','motorbike','car') NOT NULL DEFAULT 'foot' COMMENT 'How the team moves: foot, motorbike or car',
    `briefing_token` CHAR(64) NULL,
    `leader_id` INT UNSIGNED NULL,
    `created_by` INT UNSIGNED NOT NULL,
    `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    `updated_at` TIMESTAMP NULL DEFAULT NULL ON UPDATE CURRENT_TIMESTAMP,
    FOREIGN KEY (`mission_id`) REFERENCES `missions`(`id`) ON DELETE CASCADE,
    FOREIGN KEY (`leader_id`) REFERENCES `users`(`id`) ON DELETE SET NULL,
    FOREIGN KEY (`created_by`) REFERENCES `users`(`id`) ON DELETE CASCADE,
    UNIQUE KEY `uniq_mission_number` (`mission_id`, `team_number`),
    UNIQUE KEY `uniq_briefing_token` (`briefing_token`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `mission_team_members` (
    `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    `team_id` INT UNSIGNED NOT NULL,
    `mission_id` INT UNSIGNED NOT NULL,
    `user_id` INT UNSIGNED NOT NULL,
    `added_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (`team_id`) REFERENCES `mission_teams`(`id`) ON DELETE CASCADE,
    FOREIGN KEY (`user_id`) REFERENCES `users`(`id`) ON DELETE CASCADE,
    UNIQUE KEY `uniq_mission_user` (`mission_id`, `user_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- TEAM EQUIPMENT TYPES (v3.488.0): the catalog of equipment a mission team can be marked as carrying (AED, a
-- stretcher, ...) - admin-managed, on team-equipment-types.php.
CREATE TABLE IF NOT EXISTS `team_equipment_types` (
    `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    `name` VARCHAR(100) NOT NULL,
    `icon` VARCHAR(10) NOT NULL DEFAULT '🎒',
    `sort_order` INT DEFAULT 0,
    `is_active` TINYINT(1) DEFAULT 1,
    `created_by` INT UNSIGNED NULL,
    `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY `unique_name` (`name`),
    FOREIGN KEY (`created_by`) REFERENCES `users`(`id`) ON DELETE SET NULL,
    INDEX `idx_active` (`is_active`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO `team_equipment_types` (`name`, `icon`, `sort_order`) VALUES
('AED', '⚡', 1),
('Φορείο - Σπαστό', '🛏️', 2),
('Φορείο - Scoop', '🛏️', 3),
('Σανίδα ακινητοποίησης', '📏', 4)
ON DUPLICATE KEY UPDATE `sort_order` = VALUES(`sort_order`);

-- TEAM EQUIPMENT: which of the catalog's types a mission team currently carries.
CREATE TABLE IF NOT EXISTS `mission_team_equipment` (
    `team_id` INT UNSIGNED NOT NULL,
    `equipment_type_id` INT UNSIGNED NOT NULL,
    `set_by` INT UNSIGNED NULL,
    `set_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`team_id`, `equipment_type_id`),
    FOREIGN KEY (`team_id`) REFERENCES `mission_teams`(`id`) ON DELETE CASCADE,
    FOREIGN KEY (`equipment_type_id`) REFERENCES `team_equipment_types`(`id`) ON DELETE CASCADE,
    FOREIGN KEY (`set_by`) REFERENCES `users`(`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- MISSION HIGHLIGHT VIDEO: one admin-generated, client-rendered highlight reel
-- per mission (regenerating replaces it - see UNIQUE KEY). Purged outright
-- (row + file) after retention, no file_purged_at flag - no gallery value here.
CREATE TABLE IF NOT EXISTS `mission_highlight_videos` (
    `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    `mission_id` INT UNSIGNED NOT NULL,
    `stored_name` VARCHAR(255) NOT NULL,
    `orientation` ENUM('landscape','portrait') NOT NULL DEFAULT 'landscape',
    `music_track_id` VARCHAR(50) NULL,
    `created_by` INT UNSIGNED NULL,
    `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY `uniq_mission` (`mission_id`),
    FOREIGN KEY (`mission_id`) REFERENCES `missions`(`id`) ON DELETE CASCADE,
    FOREIGN KEY (`created_by`) REFERENCES `users`(`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- =============================================
-- ACTION ROOM PARTICIPANTS (who takes part with GPS + orders)
-- A row here means the volunteer takes part in the Action Room: their position
-- is tracked, they appear in the coordinator's recipient lists, and they count
-- in the operational reports. Approved-on-the-mission is a different question
-- and stays where it was (participation_requests) — ten people can be out as
-- two teams while only two phones carry the operation.
-- =============================================
CREATE TABLE IF NOT EXISTS `mission_action_room_participants` (
    `mission_id` INT UNSIGNED NOT NULL,
    `user_id` INT UNSIGNED NOT NULL,
    `added_by` INT UNSIGNED NULL,
    `last_gps_error` ENUM('denied','unavailable','timeout','imprecise','implausible','unknown','mock','location_off','power_save','stopped_by_user') NULL COMMENT 'Last reason this volunteer produced no position; NULL = none outstanding',
    `last_gps_error_at` TIMESTAMP NULL COMMENT 'When that failure was reported',
    `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`mission_id`, `user_id`),
    FOREIGN KEY (`mission_id`) REFERENCES `missions`(`id`) ON DELETE CASCADE,
    FOREIGN KEY (`user_id`) REFERENCES `users`(`id`) ON DELETE CASCADE,
    FOREIGN KEY (`added_by`) REFERENCES `users`(`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- =============================================
-- MISSION DISPATCH POINTS (War Room send point/area to teams)
-- =============================================
CREATE TABLE IF NOT EXISTS `mission_dispatch_points` (
    `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    `mission_id` INT UNSIGNED NOT NULL,
    `team_id` INT UNSIGNED NULL,
    `type` ENUM('point','polygon') NOT NULL,
    `geo` TEXT NOT NULL,
    `label` VARCHAR(255) NULL,
    `created_by` INT UNSIGNED NOT NULL,
    `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (`mission_id`) REFERENCES `missions`(`id`) ON DELETE CASCADE,
    FOREIGN KEY (`team_id`) REFERENCES `mission_teams`(`id`) ON DELETE CASCADE,
    FOREIGN KEY (`created_by`) REFERENCES `users`(`id`) ON DELETE CASCADE,
    INDEX `idx_dispatch_mission` (`mission_id`, `team_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ring_index: added post-launch (migration v135) — which LPB search ring
-- (0=25%,1=50%,2=75%,3=95%) this dispatch was generated from, NULL for
-- hand-drawn. Backs the "reset ring assignments" bulk-clear.
ALTER TABLE `mission_dispatch_points` ADD COLUMN `ring_index` TINYINT UNSIGNED NULL AFTER `team_id`;

-- =============================================
-- DISPATCH ETA CACHE (Live ETA for a team travelling to a dispatch point)
-- =============================================
CREATE TABLE IF NOT EXISTS `dispatch_eta_cache` (
    `dispatch_id` INT UNSIGNED NOT NULL PRIMARY KEY,
    `minutes` SMALLINT UNSIGNED NOT NULL,
    `source` ENUM('osrm','google','straight_line') NOT NULL,
    `mode` ENUM('foot','vehicle') NOT NULL DEFAULT 'vehicle' COMMENT 'Worked out for a team on foot or in a vehicle (v3.357.0)',
    `ping_lat` DECIMAL(10, 8) NOT NULL,
    `ping_lng` DECIMAL(11, 8) NOT NULL,
    -- DATETIME, not TIMESTAMP: this must hold exactly the value we insert
    -- (the source ping's own created_at, for change-detection) with no
    -- auto-init/auto-update magic. Confirmed live this actually matters —
    -- MySQL's legacy behavior silently gives the first TIMESTAMP column in a
    -- table an implicit DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
    -- when it has no explicit default of its own, which would have made
    -- every cache write stamp "now" instead of the ping's real time here.
    `ping_created_at` DATETIME NOT NULL,
    `fetched_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    FOREIGN KEY (`dispatch_id`) REFERENCES `mission_dispatch_points`(`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- =============================================
-- MISSION ANNOTATIONS (Action Room shared battle-map freehand/arrow/text sketches)
-- =============================================
CREATE TABLE IF NOT EXISTS `mission_annotations` (
    `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    `mission_id` INT UNSIGNED NOT NULL,
    `type` ENUM('freehand','arrow','text') NOT NULL,
    `geo` TEXT NOT NULL,
    `label` VARCHAR(255) NULL,
    `created_by` INT UNSIGNED NOT NULL,
    `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (`mission_id`) REFERENCES `missions`(`id`) ON DELETE CASCADE,
    FOREIGN KEY (`created_by`) REFERENCES `users`(`id`) ON DELETE CASCADE,
    INDEX `idx_annotation_mission` (`mission_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- =============================================
-- MISSION DISPATCH ACKS (War Room team arrival reports)
-- =============================================
CREATE TABLE IF NOT EXISTS `mission_dispatch_acks` (
    `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    `dispatch_id` INT UNSIGNED NOT NULL,
    `team_id` INT UNSIGNED NULL,
    `user_id` INT UNSIGNED NOT NULL,
    `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (`dispatch_id`) REFERENCES `mission_dispatch_points`(`id`) ON DELETE CASCADE,
    FOREIGN KEY (`team_id`) REFERENCES `mission_teams`(`id`) ON DELETE SET NULL,
    FOREIGN KEY (`user_id`) REFERENCES `users`(`id`) ON DELETE CASCADE,
    UNIQUE KEY `uniq_dispatch_user` (`dispatch_id`, `user_id`),
    INDEX `idx_dispatch_ack` (`dispatch_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- =============================================
-- MISSION PHOTOS (War Room field photo requests/uploads)
-- =============================================
CREATE TABLE IF NOT EXISTS `mission_photos` (
    `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    `mission_id` INT UNSIGNED NOT NULL,
    `user_id` INT UNSIGNED NOT NULL,
    `media_type` ENUM('photo','video') NOT NULL DEFAULT 'photo',
    `stored_name` VARCHAR(255) NOT NULL,
    `original_name` VARCHAR(255) NULL,
    `mime_type` VARCHAR(100) NOT NULL,
    `file_size` INT UNSIGNED NOT NULL,
    `lat` DECIMAL(10,7) NULL,
    `lng` DECIMAL(10,7) NULL,
    `accuracy_m` DECIMAL(8,2) NULL COMMENT 'Device-reported uncertainty radius of the fix, metres; NULL = not reported',
    `route_waypoint_id` INT UNSIGNED NULL,
    `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (`mission_id`) REFERENCES `missions`(`id`) ON DELETE CASCADE,
    FOREIGN KEY (`user_id`) REFERENCES `users`(`id`) ON DELETE CASCADE,
    FOREIGN KEY (`route_waypoint_id`) REFERENCES `mission_route_waypoints`(`id`) ON DELETE SET NULL,
    INDEX `idx_photo_mission` (`mission_id`, `created_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- =============================================
-- MISSION ORDERS (War Room location/photo/video request tracking)
-- =============================================
CREATE TABLE IF NOT EXISTS `mission_orders` (
    `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    `mission_id` INT UNSIGNED NOT NULL,
    `order_type` ENUM('location','photo','video','task','message','return_to_base','route','charge_phone','live','speak') NOT NULL,
    `task_text` TEXT NULL,
    `created_by` INT UNSIGNED NOT NULL,
    `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (`mission_id`) REFERENCES `missions`(`id`) ON DELETE CASCADE,
    FOREIGN KEY (`created_by`) REFERENCES `users`(`id`) ON DELETE CASCADE,
    INDEX `idx_order_mission` (`mission_id`, `order_type`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `mission_order_recipients` (
    `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    `order_id` INT UNSIGNED NOT NULL,
    `user_id` INT UNSIGNED NOT NULL,
    `team_id` INT UNSIGNED NULL,
    `acknowledged_at` TIMESTAMP NULL,
    `fulfilled_at` TIMESTAMP NULL,
    UNIQUE KEY `uniq_order_user` (`order_id`, `user_id`),
    FOREIGN KEY (`order_id`) REFERENCES `mission_orders`(`id`) ON DELETE CASCADE,
    FOREIGN KEY (`user_id`) REFERENCES `users`(`id`) ON DELETE CASCADE,
    FOREIGN KEY (`team_id`) REFERENCES `mission_teams`(`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- =============================================
-- MISSION ROUTES (War Room "Route Order" — ordered multi-waypoint patrol
-- assigned to one team; the join of mission_dispatch_points' "where" and
-- mission_orders' "what", plus sequence and dwell time)
-- =============================================
CREATE TABLE IF NOT EXISTS `mission_routes` (
    `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    `mission_id` INT UNSIGNED NOT NULL,
    -- NULL = no single nominal team (a cross-team route assembled from
    -- specific individuals across 2+ teams) — see migration v110.
    `team_id` INT UNSIGNED NULL,
    `order_id` INT UNSIGNED NULL,
    `title` VARCHAR(255) NULL,
    `is_closed_loop` TINYINT(1) NOT NULL DEFAULT 0,
    `created_by` INT UNSIGNED NOT NULL,
    `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    `completed_at` TIMESTAMP NULL,
    `cancelled_at` TIMESTAMP NULL,
    `cancelled_by` INT UNSIGNED NULL,
    `cancel_reason` VARCHAR(255) NULL,
    FOREIGN KEY (`mission_id`) REFERENCES `missions`(`id`) ON DELETE CASCADE,
    FOREIGN KEY (`team_id`) REFERENCES `mission_teams`(`id`) ON DELETE CASCADE,
    FOREIGN KEY (`order_id`) REFERENCES `mission_orders`(`id`) ON DELETE SET NULL,
    FOREIGN KEY (`created_by`) REFERENCES `users`(`id`) ON DELETE CASCADE,
    FOREIGN KEY (`cancelled_by`) REFERENCES `users`(`id`) ON DELETE SET NULL,
    INDEX `idx_route_mission` (`mission_id`, `team_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ring_index: added post-launch (migration v135) — same meaning as
-- mission_dispatch_points.ring_index above.
ALTER TABLE `mission_routes` ADD COLUMN `ring_index` TINYINT UNSIGNED NULL AFTER `team_id`;

-- =============================================
-- MISSION ROUTE WAYPOINTS (ordered stops; dwell_minutes NULL = stay until
-- further orders, the final "menete ekei" stop)
-- =============================================
CREATE TABLE IF NOT EXISTS `mission_route_waypoints` (
    `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    `route_id` INT UNSIGNED NOT NULL,
    `seq` SMALLINT UNSIGNED NOT NULL,
    `lat` DECIMAL(10,7) NOT NULL,
    `lng` DECIMAL(10,7) NOT NULL,
    `label` VARCHAR(255) NULL,
    `instructions` TEXT NULL,
    `dwell_minutes` SMALLINT UNSIGNED NULL,
    `require_photo` TINYINT(1) NOT NULL DEFAULT 0,
    `require_video` TINYINT(1) NOT NULL DEFAULT 0,
    `require_note` TINYINT(1) NOT NULL DEFAULT 0,
    `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (`route_id`) REFERENCES `mission_routes`(`id`) ON DELETE CASCADE,
    UNIQUE KEY `uniq_route_seq` (`route_id`, `seq`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- =============================================
-- MISSION ROUTE PROGRESS (one row per waypoint — TEAM state, not per-user:
-- first member to report an event advances the whole team, *_by records who)
-- =============================================
CREATE TABLE IF NOT EXISTS `mission_route_progress` (
    `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    `waypoint_id` INT UNSIGNED NOT NULL,
    `route_id` INT UNSIGNED NOT NULL,
    `team_id` INT UNSIGNED NULL,
    `departed_at` TIMESTAMP NULL,
    `departed_by` INT UNSIGNED NULL,
    `arrived_at` TIMESTAMP NULL,
    `arrived_by` INT UNSIGNED NULL,
    `arrived_lat` DECIMAL(10,7) NULL,
    `arrived_lng` DECIMAL(10,7) NULL,
    `arrived_accuracy_m` DECIMAL(8,2) NULL,
    `arrived_distance_m` INT UNSIGNED NULL,
    `completed_at` TIMESTAMP NULL,
    `completed_by` INT UNSIGNED NULL,
    `skipped_at` TIMESTAMP NULL,
    `skipped_by` INT UNSIGNED NULL,
    `skip_reason` VARCHAR(255) NULL,
    `note` TEXT NULL,
    `out_of_sequence` TINYINT(1) NOT NULL DEFAULT 0,
    `reported_at` TIMESTAMP NULL,
    -- «Δεν μπορώ» at the point (v3.350.0, migration 176): the team cannot
    -- send the photo/video/note it asks for; first press answers for the team.
    `cant_at` TIMESTAMP NULL DEFAULT NULL,
    `cant_by` INT UNSIGNED NULL,
    `cant_reason` ENUM('unsafe','device','not_allowed','other') NULL,
    `cant_note` VARCHAR(500) NULL,
    -- «Ξεκλείδωμα»: command closed the point without what was missing.
    `unlocked_at` TIMESTAMP NULL DEFAULT NULL,
    `unlocked_by` INT UNSIGNED NULL,
    UNIQUE KEY `uniq_waypoint` (`waypoint_id`),
    FOREIGN KEY (`waypoint_id`) REFERENCES `mission_route_waypoints`(`id`) ON DELETE CASCADE,
    FOREIGN KEY (`route_id`) REFERENCES `mission_routes`(`id`) ON DELETE CASCADE,
    FOREIGN KEY (`team_id`) REFERENCES `mission_teams`(`id`) ON DELETE CASCADE,
    FOREIGN KEY (`departed_by`) REFERENCES `users`(`id`) ON DELETE SET NULL,
    FOREIGN KEY (`arrived_by`) REFERENCES `users`(`id`) ON DELETE SET NULL,
    FOREIGN KEY (`completed_by`) REFERENCES `users`(`id`) ON DELETE SET NULL,
    FOREIGN KEY (`skipped_by`) REFERENCES `users`(`id`) ON DELETE SET NULL,
    CONSTRAINT `fk_route_progress_cant_by` FOREIGN KEY (`cant_by`) REFERENCES `users`(`id`) ON DELETE SET NULL,
    CONSTRAINT `fk_route_progress_unlocked_by` FOREIGN KEY (`unlocked_by`) REFERENCES `users`(`id`) ON DELETE SET NULL,
    INDEX `idx_progress_route` (`route_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- =============================================
-- MISSION ROUTE MEMBERS (the specific subset of a team's members a given
-- Route Order actually applies to — independent of the full
-- mission_team_members roster. Sole authorization boundary for
-- depart/arrive/complete/skip; mission_routes.team_id stays the nominal team
-- for badges/history only.)
-- =============================================
CREATE TABLE IF NOT EXISTS `mission_route_members` (
    `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    `route_id` INT UNSIGNED NOT NULL,
    `user_id` INT UNSIGNED NOT NULL,
    `added_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (`route_id`) REFERENCES `mission_routes`(`id`) ON DELETE CASCADE,
    FOREIGN KEY (`user_id`) REFERENCES `users`(`id`) ON DELETE CASCADE,
    UNIQUE KEY `uniq_route_user` (`route_id`, `user_id`),
    INDEX `idx_route_members_user` (`user_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- =============================================
-- MISSION CERTIFICATES (bilingual mission-participation certificates, signed
-- by President/Secretary — standalone from certificate_types/volunteer_certificates
-- and citizen_certificate_types/citizen_certificates, which model something else)
-- =============================================
CREATE TABLE IF NOT EXISTS `mission_certificates` (
    `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    `mission_id` INT UNSIGNED NOT NULL,
    `recipient_user_id` INT UNSIGNED NOT NULL,
    `language` ENUM('el','en') NOT NULL DEFAULT 'el',
    `certificate_number` VARCHAR(40) NULL,
    `citation_text` TEXT NULL,
    `issued_by` INT UNSIGNED NULL,
    `issued_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (`mission_id`) REFERENCES `missions`(`id`) ON DELETE CASCADE,
    FOREIGN KEY (`recipient_user_id`) REFERENCES `users`(`id`) ON DELETE CASCADE,
    FOREIGN KEY (`issued_by`) REFERENCES `users`(`id`) ON DELETE SET NULL,
    UNIQUE KEY `uniq_mission_certificate_number` (`certificate_number`),
    INDEX `idx_mission_certificates_mission` (`mission_id`),
    INDEX `idx_mission_certificates_recipient` (`recipient_user_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- =============================================
-- MISSION GUEST DEBRIEFS (guest-only self-service mission feedback —
-- deliberately standalone from the single admin-only mission_debriefs record)
-- =============================================
CREATE TABLE IF NOT EXISTS `mission_guest_debriefs` (
    `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    `mission_id` INT UNSIGNED NOT NULL,
    `user_id` INT UNSIGNED NOT NULL,
    `rating` TINYINT UNSIGNED NOT NULL,
    `what_went_well` TEXT NULL,
    `what_could_improve` TEXT NULL,
    `additional_notes` TEXT NULL,
    `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    `updated_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    FOREIGN KEY (`mission_id`) REFERENCES `missions`(`id`) ON DELETE CASCADE,
    FOREIGN KEY (`user_id`) REFERENCES `users`(`id`) ON DELETE CASCADE,
    UNIQUE KEY `unique_mission_guest_debrief` (`mission_id`, `user_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- =============================================
-- MISSION DISPATCH RECEIPTS (War Room order acknowledgment, before arrival)
-- =============================================
CREATE TABLE IF NOT EXISTS `mission_dispatch_receipts` (
    `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    `dispatch_id` INT UNSIGNED NOT NULL,
    `team_id` INT UNSIGNED NULL,
    `user_id` INT UNSIGNED NOT NULL,
    `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY `uniq_dispatch_user` (`dispatch_id`, `user_id`),
    FOREIGN KEY (`dispatch_id`) REFERENCES `mission_dispatch_points`(`id`) ON DELETE CASCADE,
    FOREIGN KEY (`team_id`) REFERENCES `mission_teams`(`id`) ON DELETE SET NULL,
    FOREIGN KEY (`user_id`) REFERENCES `users`(`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Depart → arrive → complete for a dispatch point/area (v165). One row per
-- team (scope_key 't<team_id>'), or per volunteer with no team ('u<user_id>'):
-- the first member to press moves the whole team on.
CREATE TABLE IF NOT EXISTS `mission_dispatch_progress` (
    `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    `dispatch_id` INT UNSIGNED NOT NULL,
    `team_id` INT UNSIGNED NULL COMMENT 'The team that moved; NULL for a volunteer with no team',
    `scope_key` VARCHAR(20) NOT NULL COMMENT 't<team_id>, or u<user_id> for a volunteer with no team',
    `departed_at` DATETIME NULL,
    `departed_by` INT UNSIGNED NULL,
    `arrived_at` DATETIME NULL,
    `arrived_by` INT UNSIGNED NULL,
    `completed_at` DATETIME NULL,
    `completed_by` INT UNSIGNED NULL,
    UNIQUE KEY `uk_dispatch_progress_scope` (`dispatch_id`, `scope_key`),
    FOREIGN KEY (`dispatch_id`) REFERENCES `mission_dispatch_points`(`id`) ON DELETE CASCADE,
    FOREIGN KEY (`team_id`) REFERENCES `mission_teams`(`id`) ON DELETE SET NULL,
    FOREIGN KEY (`departed_by`) REFERENCES `users`(`id`) ON DELETE SET NULL,
    FOREIGN KEY (`arrived_by`) REFERENCES `users`(`id`) ON DELETE SET NULL,
    FOREIGN KEY (`completed_by`) REFERENCES `users`(`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- =============================================
-- MISSION SEARCH AREAS (War Room search-area coverage tracking — the outer
-- polygon an admin draws first, representing a whole search zone, which then
-- gets divided into sectors. No status/team of its own — purely an
-- organizational container + boundary; the trackable unit of work is Sector)
-- =============================================
CREATE TABLE IF NOT EXISTS `mission_search_areas` (
    `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    `mission_id` INT UNSIGNED NOT NULL,
    `label` VARCHAR(255) NOT NULL,
    `geo` TEXT NOT NULL,
    `created_by` INT UNSIGNED NULL,
    `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (`mission_id`) REFERENCES `missions`(`id`) ON DELETE CASCADE,
    FOREIGN KEY (`created_by`) REFERENCES `users`(`id`) ON DELETE SET NULL,
    INDEX `idx_search_area_mission` (`mission_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ring_index: added post-launch (migration v135) — same meaning as
-- mission_dispatch_points.ring_index above. mission_search_sectors gets no
-- column of its own; its area_id FK is ON DELETE CASCADE, so deleting a
-- ring-origin area already removes its sectors.
ALTER TABLE `mission_search_areas` ADD COLUMN `ring_index` TINYINT UNSIGNED NULL AFTER `label`;

-- terrain: added post-launch (migration v192). The kind of ground the area lies
-- on; Verified Coverage measures a sector with that ground's sweep radius.
-- NULL = not chosen (a sector with buildings is urban, any other open country).
ALTER TABLE `mission_search_areas` ADD COLUMN `terrain` ENUM('rural','mountain','urban') NULL DEFAULT NULL AFTER `ring_index`;

-- =============================================
-- MISSION SEARCH SECTORS (War Room search-area coverage tracking — polygon
-- sub-divisions of a search area, assigned to a team, tracked not_started/
-- assigned/en_route/in_progress/completed/needs_recheck; team_id is SET NULL
-- not CASCADE, unlike dispatch, since a sector is the durable coverage record
-- and must survive a team being deleted/recreated mid-mission. area_id IS
-- CASCADE — an area's sectors have no purpose once the area itself is gone.
-- acknowledged_at/by (v127) is a separate explicit "the team saw this
-- assignment" confirmation, deliberately not folded into the status chain —
-- mirrors mission_route_progress's own split of departed_at/arrived_at
-- rather than collapsing "seen it" and "moving" into one status)
-- =============================================
CREATE TABLE IF NOT EXISTS `mission_search_sectors` (
    `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    `mission_id` INT UNSIGNED NOT NULL,
    `area_id` INT UNSIGNED NOT NULL,
    `team_id` INT UNSIGNED NULL,
    `label` VARCHAR(255) NOT NULL,
    `geo` TEXT NOT NULL,
    `status` ENUM('not_started','assigned','en_route','in_progress','completed','needs_recheck') NOT NULL DEFAULT 'not_started',
    `status_updated_at` TIMESTAMP NULL,
    `status_updated_by` INT UNSIGNED NULL,
    `acknowledged_at` TIMESTAMP NULL,
    `acknowledged_by` INT UNSIGNED NULL,
    `created_by` INT UNSIGNED NULL,
    `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    `updated_at` TIMESTAMP NULL DEFAULT NULL ON UPDATE CURRENT_TIMESTAMP,
    FOREIGN KEY (`mission_id`) REFERENCES `missions`(`id`) ON DELETE CASCADE,
    FOREIGN KEY (`area_id`) REFERENCES `mission_search_areas`(`id`) ON DELETE CASCADE,
    FOREIGN KEY (`team_id`) REFERENCES `mission_teams`(`id`) ON DELETE SET NULL,
    FOREIGN KEY (`status_updated_by`) REFERENCES `users`(`id`) ON DELETE SET NULL,
    FOREIGN KEY (`acknowledged_by`) REFERENCES `users`(`id`) ON DELETE SET NULL,
    FOREIGN KEY (`created_by`) REFERENCES `users`(`id`) ON DELETE SET NULL,
    INDEX `idx_sector_mission` (`mission_id`, `status`),
    INDEX `idx_sector_area` (`area_id`),
    INDEX `idx_sector_team` (`team_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- =============================================
-- MISSION SECTOR STATUS LOG (append-only history + optional notes per status
-- change — same split-from-the-parent-row shape as mission_dispatch_acks)
-- =============================================
CREATE TABLE IF NOT EXISTS `mission_sector_status_log` (
    `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    `sector_id` INT UNSIGNED NOT NULL,
    `from_status` ENUM('not_started','assigned','en_route','in_progress','completed','needs_recheck') NOT NULL,
    `to_status` ENUM('not_started','assigned','en_route','in_progress','completed','needs_recheck') NOT NULL,
    `team_id` INT UNSIGNED NULL,
    `user_id` INT UNSIGNED NULL,
    `note` VARCHAR(500) NULL,
    `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (`sector_id`) REFERENCES `mission_search_sectors`(`id`) ON DELETE CASCADE,
    FOREIGN KEY (`team_id`) REFERENCES `mission_teams`(`id`) ON DELETE SET NULL,
    FOREIGN KEY (`user_id`) REFERENCES `users`(`id`) ON DELETE SET NULL,
    INDEX `idx_sector_status_log_sector` (`sector_id`, `created_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- =============================================
-- MISSION SECTOR BUILDINGS (urban search sectors — points for individual
-- buildings within a sector polygon)
-- =============================================
CREATE TABLE IF NOT EXISTS `mission_sector_buildings` (
    `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    `sector_id` INT UNSIGNED NOT NULL,
    `label` VARCHAR(255) NOT NULL,
    `lat` DECIMAL(10,8) NOT NULL,
    `lng` DECIMAL(11,8) NOT NULL,
    `floor_count` TINYINT UNSIGNED NOT NULL COMMENT 'Floors ABOVE ground; the ground floor is always floor_number 0 and is not counted here',
    `created_by` INT UNSIGNED NULL,
    `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (`sector_id`) REFERENCES `mission_search_sectors`(`id`) ON DELETE CASCADE,
    FOREIGN KEY (`created_by`) REFERENCES `users`(`id`) ON DELETE SET NULL,
    INDEX `idx_sector_building_sector` (`sector_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- =============================================
-- MISSION SECTOR BUILDING FLOORS (is_required flags which floors of a
-- building actually need checking — not every floor of every building does).
-- floor_number 0 is the ground floor: always created, and mission-sector.php
-- refuses to drop it from the required set, so a building's search task can
-- never come out empty.
-- =============================================
CREATE TABLE IF NOT EXISTS `mission_sector_building_floors` (
    `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    `building_id` INT UNSIGNED NOT NULL,
    `floor_number` SMALLINT NOT NULL,
    `is_required` TINYINT(1) NOT NULL DEFAULT 1,
    `checked_at` TIMESTAMP NULL,
    `checked_by` INT UNSIGNED NULL,
    `note` VARCHAR(500) NULL,
    FOREIGN KEY (`building_id`) REFERENCES `mission_sector_buildings`(`id`) ON DELETE CASCADE,
    FOREIGN KEY (`checked_by`) REFERENCES `users`(`id`) ON DELETE SET NULL,
    UNIQUE KEY `uniq_building_floor` (`building_id`, `floor_number`),
    INDEX `idx_sector_floor_building` (`building_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- =============================================
-- MISSION SHORTAGE REPORTS (War Room team-to-admin shortage ticketing)
-- =============================================
CREATE TABLE IF NOT EXISTS `mission_shortage_reports` (
    `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    `mission_id` INT UNSIGNED NOT NULL,
    `reporter_id` INT UNSIGNED NOT NULL,
    `team_id` INT UNSIGNED NULL,
    `shortage_type` ENUM('people','equipment','medical','vehicle','other') NOT NULL,
    `severity` ENUM('low','medium','high','critical') NOT NULL DEFAULT 'medium',
    `title` VARCHAR(255) NOT NULL,
    `description` TEXT NOT NULL,
    `acknowledged_at` TIMESTAMP NULL,
    `acknowledged_by` INT UNSIGNED NULL,
    `resolved_at` TIMESTAMP NULL,
    `resolved_by` INT UNSIGNED NULL,
    `not_resolved_at` TIMESTAMP NULL,
    `not_resolved_by` INT UNSIGNED NULL,
    `outcome_note` TEXT NULL COMMENT 'Explanation shown to the reporter/team when resolved or marked not-resolved',
    `outcome_seen_at` TIMESTAMP NULL COMMENT 'When the reporter dismissed the resolved/not-resolved popup (v212); NULL = still owed one, checked fresh on every page load so it survives a reload instead of depending on the live ticker being open at the moment it happened',
    `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (`mission_id`) REFERENCES `missions`(`id`) ON DELETE CASCADE,
    FOREIGN KEY (`reporter_id`) REFERENCES `users`(`id`) ON DELETE CASCADE,
    FOREIGN KEY (`team_id`) REFERENCES `mission_teams`(`id`) ON DELETE SET NULL,
    FOREIGN KEY (`acknowledged_by`) REFERENCES `users`(`id`) ON DELETE SET NULL,
    FOREIGN KEY (`resolved_by`) REFERENCES `users`(`id`) ON DELETE SET NULL,
    FOREIGN KEY (`not_resolved_by`) REFERENCES `users`(`id`) ON DELETE SET NULL,
    INDEX `idx_shortage_mission` (`mission_id`, `resolved_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `mission_incidents` (
    `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    `mission_id` INT UNSIGNED NOT NULL,
    `reporter_id` INT UNSIGNED NOT NULL,
    `team_id` INT UNSIGNED NULL,
    `lat` DECIMAL(10,7) NULL,
    `lng` DECIMAL(10,7) NULL,
    `accuracy_m` DECIMAL(8,2) NULL COMMENT 'Device-reported uncertainty radius of the fix, metres; NULL = not reported',
    `incident_type` ENUM('trauma','cardiac','respiratory','fainting','burn','allergic','heat_cold','other') NOT NULL,
    `severity` ENUM('low','medium','high','critical') NOT NULL DEFAULT 'medium',
    `is_unknown_patient` TINYINT(1) NOT NULL DEFAULT 0,
    `patient_name` VARCHAR(255) NULL,
    `estimated_age` VARCHAR(50) NULL,
    `gender` ENUM('male','female','unknown') NULL,
    `phone` VARCHAR(30) NULL,
    `notes` TEXT NULL COMMENT 'Staff-only context of what happened — never shown in the PDF/stats, only the live command panel',
    `acknowledged_at` TIMESTAMP NULL,
    `acknowledged_by` INT UNSIGNED NULL,
    `resolved_at` TIMESTAMP NULL,
    `resolved_by` INT UNSIGNED NULL,
    `outcome` ENUM('stayed_on_site','transported','declined','deceased','walked_away') NULL,
    `outcome_location` VARCHAR(255) NULL COMMENT 'Where transported to, only meaningful when outcome=transported',
    `outcome_note` TEXT NULL COMMENT 'Optional comment command writes when closing the incident (migration v193); the reporter is told it',
    `outcome_seen_at` TIMESTAMP NULL COMMENT 'When the reporter dismissed the resolved popup (v212); NULL = still owed one, checked fresh on every page load so it survives a reload instead of depending on the live ticker being open at the moment it happened',
    `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (`mission_id`) REFERENCES `missions`(`id`) ON DELETE CASCADE,
    FOREIGN KEY (`reporter_id`) REFERENCES `users`(`id`) ON DELETE CASCADE,
    FOREIGN KEY (`team_id`) REFERENCES `mission_teams`(`id`) ON DELETE SET NULL,
    FOREIGN KEY (`acknowledged_by`) REFERENCES `users`(`id`) ON DELETE SET NULL,
    FOREIGN KEY (`resolved_by`) REFERENCES `users`(`id`) ON DELETE SET NULL,
    INDEX `idx_incident_mission` (`mission_id`, `resolved_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- The incident a dispatch was sent to (v172), NULL for an ordinary dispatch.
-- Here rather than on mission_dispatch_points itself, which is created before
-- mission_incidents exists. Two statements: MariaDB will not take ADD COLUMN
-- and a foreign key on that same column in one ALTER.
ALTER TABLE `mission_dispatch_points` ADD COLUMN `incident_id` INT UNSIGNED NULL COMMENT 'The incident this dispatch was sent to; NULL = an ordinary dispatch', ADD INDEX `idx_dispatch_incident` (`incident_id`);
ALTER TABLE `mission_dispatch_points` ADD CONSTRAINT `fk_dispatch_incident` FOREIGN KEY (`incident_id`) REFERENCES `mission_incidents`(`id`) ON DELETE SET NULL;

-- =============================================
-- MISSION ACTIVITY NOTES (War Room: hand-typed command-staff entries in the
-- activity log — a radio call, a decision taken, anything that happened off
-- system. Every other row in that feed is generated by the app reacting to
-- something; this is the only source a human writes directly.
-- author_id is NULLABLE with ON DELETE SET NULL, deliberately unlike
-- mission_shortage_reports.reporter_id: a log entry must survive its author
-- leaving the organisation rather than deleting itself years later.)
-- =============================================
CREATE TABLE IF NOT EXISTS `mission_activity_notes` (
    `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    `mission_id` INT UNSIGNED NOT NULL,
    `author_id` INT UNSIGNED NULL,
    `note` TEXT NOT NULL,
    `staff_only` TINYINT(1) NOT NULL DEFAULT 0 COMMENT 'Keeps a sensitive entry off the volunteers copy of the same feed',
    `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (`mission_id`) REFERENCES `missions`(`id`) ON DELETE CASCADE,
    FOREIGN KEY (`author_id`) REFERENCES `users`(`id`) ON DELETE SET NULL,
    INDEX `idx_activity_note_mission` (`mission_id`, `created_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- =============================================
-- MISSION POINTS OF INTEREST (War Room: a physical clue photographed while
-- searching, auto-GPS-tagged; mission_photos.poi_id below groups multiple
-- nearby reports into one pin instead of one per photographer)
-- =============================================
CREATE TABLE IF NOT EXISTS `mission_points_of_interest` (
    `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    `mission_id` INT UNSIGNED NOT NULL,
    `lat` DECIMAL(10,7) NOT NULL,
    `lng` DECIMAL(10,7) NOT NULL,
    `checked_at` TIMESTAMP NULL,
    `checked_by` INT UNSIGNED NULL,
    `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (`mission_id`) REFERENCES `missions`(`id`) ON DELETE CASCADE,
    FOREIGN KEY (`checked_by`) REFERENCES `users`(`id`) ON DELETE SET NULL,
    INDEX `idx_poi_mission` (`mission_id`, `checked_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- mission_photos already created above (fresh installs run top-to-bottom) —
-- added here rather than inline in that CREATE TABLE so this table's own
-- definition stays right next to the feature it belongs to. SET NULL, not
-- CASCADE: a photo is real field evidence, never deleted as a side effect of
-- its POI group going away (see migration v112's comment for why that path
-- shouldn't normally even trigger).
ALTER TABLE `mission_photos`
    ADD COLUMN `poi_id` INT UNSIGNED NULL;
-- MariaDB rejects ADD COLUMN + ADD FOREIGN KEY on that same new column in a
-- single ALTER TABLE (errno 1823, "failed to add FK constraint to system
-- tables") — split into its own statement.
ALTER TABLE `mission_photos`
    ADD FOREIGN KEY (`poi_id`) REFERENCES `mission_points_of_interest`(`id`) ON DELETE SET NULL,
    ADD INDEX `idx_photo_poi` (`poi_id`);

-- Optional short text a volunteer can attach to a Point of Interest photo
-- (e.g. "found an object that might belong to the missing person"),
-- per-photo not per-POI-group — a merged Point of Interest can carry
-- several notes, one from each reporter, same as it carries several photos.
ALTER TABLE `mission_photos`
    ADD COLUMN `poi_note` TEXT NULL AFTER `poi_id`;

-- Client-generated JPEG poster frame for a video upload, captured via a
-- hidden <video>+<canvas> at upload time (see mission-photo.php's 'upload'
-- action) and served by mission-photo-view.php?thumb=1. Needed because
-- mobile browsers/WebViews frequently fail to auto-paint a <video>
-- element's first frame under preload="metadata" alone (unlike desktop
-- browsers), leaving the preview as a bare broken-play-button placeholder
-- with no thumbnail. NULL for photos always, and for videos whose
-- client-side capture failed — falls back to the old browser-default
-- rendering in that case, no worse than before.
ALTER TABLE `mission_photos`
    ADD COLUMN `thumb_stored_name` VARCHAR(255) NULL AFTER `stored_name`;

-- When the retention sweep removed the media FILE (videos, 30 days after the
-- mission closes). The row, poster frame and note stay. NULL = file still there.
ALTER TABLE `mission_photos`
    ADD COLUMN `file_purged_at` TIMESTAMP NULL DEFAULT NULL;

-- An id the phone makes for each photo/video before sending it (migration
-- v197). A file kept on the phone while there is no signal is sent again
-- later, and a reply that never arrived can mean the server already has it:
-- a second upload with the same id is answered with the first row instead of
-- being stored twice. NULL for older rows; the unique key ignores NULLs.
ALTER TABLE `mission_photos`
    ADD COLUMN `client_uuid` VARCHAR(64) NULL AFTER `poi_note`;
ALTER TABLE `mission_photos`
    ADD UNIQUE KEY `uk_photo_client_uuid` (`mission_id`, `user_id`, `client_uuid`);

-- =============================================
-- MISSION MISSING PERSONS (War Room: one profile per mission — name, age,
-- description, clothing, photo, last-seen location+time — backing the
-- pinned "missing person" card shown for the "Αναζήτηση Αγνοουμένου"
-- mission type. See missingPersonMissionTypeId() in functions-warroom.php.)
-- =============================================
CREATE TABLE IF NOT EXISTS `mission_missing_persons` (
    `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    `mission_id` INT UNSIGNED NOT NULL,
    `full_name` VARCHAR(255) NOT NULL,
    `age` SMALLINT UNSIGNED NULL,
    `description` TEXT NULL,
    `clothing_description` TEXT NULL,
    `vehicle` VARCHAR(255) NULL,
    `photo` VARCHAR(255) NULL,
    `last_seen_label` VARCHAR(255) NULL,
    `last_seen_lat` DECIMAL(10,7) NULL,
    `last_seen_lng` DECIMAL(10,7) NULL,
    `last_seen_at` DATETIME NULL,
    `disappearance_circumstances` TEXT NULL,
    `likely_direction` VARCHAR(255) NULL,
    `witness_accounts` TEXT NULL,
    `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    `updated_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    FOREIGN KEY (`mission_id`) REFERENCES `missions`(`id`) ON DELETE CASCADE,
    UNIQUE KEY `uq_missing_person_mission` (`mission_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- subject_category: added post-launch (migration v133) to drive the "LPB search
-- rings" statistical planning-aid layer on the live map (see includes/lpb-rings.php
-- for the illustrative, non-clinical distance table keyed by this column).
ALTER TABLE `mission_missing_persons` ADD COLUMN `subject_category` VARCHAR(40) NULL AFTER `age`;

-- =============================================
-- MISSION PRESENCE (War Room live "who has this open" tracking)
-- =============================================
CREATE TABLE IF NOT EXISTS `mission_presence` (
    `mission_id` INT UNSIGNED NOT NULL,
    `user_id` INT UNSIGNED NOT NULL,
    `last_seen_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`mission_id`, `user_id`),
    FOREIGN KEY (`mission_id`) REFERENCES `missions`(`id`) ON DELETE CASCADE,
    FOREIGN KEY (`user_id`) REFERENCES `users`(`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- =============================================
-- MISSION SOS ALERTS (War Room GPS-tagged emergency alarm lifecycle)
-- =============================================
CREATE TABLE IF NOT EXISTS `mission_sos_alerts` (
    `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    `mission_id` INT UNSIGNED NOT NULL,
    `user_id` INT UNSIGNED NOT NULL,
    `pr_id` INT UNSIGNED NULL,
    `team_id` INT UNSIGNED NULL,
    `lat` DECIMAL(10,7) NULL,
    `lng` DECIMAL(10,7) NULL,
    `accuracy_m` DECIMAL(8,2) NULL COMMENT 'Device-reported uncertainty radius of the fix, metres; NULL = not reported',
    `acknowledged_at` TIMESTAMP NULL,
    `acknowledged_by` INT UNSIGNED NULL,
    `resolved_at` TIMESTAMP NULL,
    `resolved_by` INT UNSIGNED NULL,
    `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (`mission_id`) REFERENCES `missions`(`id`) ON DELETE CASCADE,
    FOREIGN KEY (`user_id`) REFERENCES `users`(`id`) ON DELETE CASCADE,
    FOREIGN KEY (`pr_id`) REFERENCES `participation_requests`(`id`) ON DELETE SET NULL,
    FOREIGN KEY (`team_id`) REFERENCES `mission_teams`(`id`) ON DELETE SET NULL,
    FOREIGN KEY (`acknowledged_by`) REFERENCES `users`(`id`) ON DELETE SET NULL,
    FOREIGN KEY (`resolved_by`) REFERENCES `users`(`id`) ON DELETE SET NULL,
    INDEX `idx_sos_mission` (`mission_id`, `resolved_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- =============================================
-- VOICE MESSAGES (War Room push-to-talk emergency channel, volunteer -> command)
-- Own table, not a media_type on mission_photos: an emergency call must not be
-- filed into the field photo gallery, it needs its own acknowledgement
-- lifecycle, and it carries a duration a photo row has no use for. Independent
-- of mission_sos_alerts on purpose, so SOS never depends on mic permission.
-- =============================================
CREATE TABLE IF NOT EXISTS `mission_voice_messages` (
    `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    `mission_id` INT UNSIGNED NOT NULL,
    `user_id` INT UNSIGNED NOT NULL,
    `pr_id` INT UNSIGNED NULL,
    `team_id` INT UNSIGNED NULL,
    `stored_name` VARCHAR(255) NOT NULL,
    `mime_type` VARCHAR(100) NOT NULL,
    `file_size` INT UNSIGNED NOT NULL,
    `duration_ms` INT UNSIGNED NULL,
    `lat` DECIMAL(10,7) NULL,
    `lng` DECIMAL(10,7) NULL,
    `accuracy_m` DECIMAL(8,2) NULL COMMENT 'Device-reported uncertainty radius of the fix, metres; NULL = not reported',
    `acknowledged_at` TIMESTAMP NULL,
    `acknowledged_by` INT UNSIGNED NULL,
    `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (`mission_id`) REFERENCES `missions`(`id`) ON DELETE CASCADE,
    FOREIGN KEY (`user_id`) REFERENCES `users`(`id`) ON DELETE CASCADE,
    FOREIGN KEY (`pr_id`) REFERENCES `participation_requests`(`id`) ON DELETE SET NULL,
    FOREIGN KEY (`team_id`) REFERENCES `mission_teams`(`id`) ON DELETE SET NULL,
    FOREIGN KEY (`acknowledged_by`) REFERENCES `users`(`id`) ON DELETE SET NULL,
    INDEX `idx_voice_mission` (`mission_id`, `acknowledged_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
-- =============================================
-- RESTRICTED AREAS (War Room hazard/danger-zone polygons + breach alarm log)
-- =============================================
CREATE TABLE IF NOT EXISTS `mission_restricted_areas` (
    `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    `mission_id` INT UNSIGNED NOT NULL,
    `label` VARCHAR(255) NOT NULL,
    `kind` ENUM('danger','cliff','forbidden') NOT NULL DEFAULT 'danger',
    `shape` ENUM('polygon','line') NOT NULL DEFAULT 'polygon',
    `geo` TEXT NOT NULL,
    `created_by` INT UNSIGNED NULL,
    `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (`mission_id`) REFERENCES `missions`(`id`) ON DELETE CASCADE,
    FOREIGN KEY (`created_by`) REFERENCES `users`(`id`) ON DELETE SET NULL,
    INDEX `idx_restricted_area_mission` (`mission_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `mission_restricted_area_breaches` (
    `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    `mission_id` INT UNSIGNED NOT NULL,
    `restricted_area_id` INT UNSIGNED NULL,
    `area_label` VARCHAR(255) NOT NULL,
    `user_id` INT UNSIGNED NOT NULL,
    `team_id` INT UNSIGNED NULL,
    `lat` DECIMAL(10,7) NOT NULL,
    `lng` DECIMAL(10,7) NOT NULL,
    `exited_at` TIMESTAMP NULL,
    `acknowledged_at` TIMESTAMP NULL,
    `acknowledged_by` INT UNSIGNED NULL,
    `resolved_at` TIMESTAMP NULL,
    `resolved_by` INT UNSIGNED NULL,
    `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (`mission_id`) REFERENCES `missions`(`id`) ON DELETE CASCADE,
    FOREIGN KEY (`restricted_area_id`) REFERENCES `mission_restricted_areas`(`id`) ON DELETE SET NULL,
    FOREIGN KEY (`user_id`) REFERENCES `users`(`id`) ON DELETE CASCADE,
    FOREIGN KEY (`team_id`) REFERENCES `mission_teams`(`id`) ON DELETE SET NULL,
    FOREIGN KEY (`acknowledged_by`) REFERENCES `users`(`id`) ON DELETE SET NULL,
    FOREIGN KEY (`resolved_by`) REFERENCES `users`(`id`) ON DELETE SET NULL,
    INDEX `idx_breach_mission` (`mission_id`, `resolved_at`),
    INDEX `idx_breach_open_lookup` (`restricted_area_id`, `user_id`, `exited_at`, `resolved_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- AI OBSERVER ASSESSMENTS (the expert assessment an admin generates on a
-- finished mission report). One row per mission, replaced on regenerate: a
-- report that rewrote itself on every view would be useless as a record.
-- `payload` is stored PSEUDONYMISED, exactly as the provider returned it --
-- every person in it is ΜΕΛΟΣ-n. `pseudonym_map` is the key that puts real
-- names back at render time and never leaves this database.
-- Nothing in this table ever feeds a score, an alert or a state change.
CREATE TABLE IF NOT EXISTS `mission_ai_assessments` (
    `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    `mission_id` INT UNSIGNED NOT NULL,
    `payload` JSON NOT NULL COMMENT 'Validated assessment, pseudonymised exactly as the provider returned it',
    `pseudonym_map` JSON NULL COMMENT 'MELOS-n => real name. Server-side only; never sent anywhere',
    `provider` VARCHAR(32) NOT NULL,
    `model` VARCHAR(64) NOT NULL,
    `prompt_version` SMALLINT UNSIGNED NOT NULL DEFAULT 1,
    `digest_hash` CHAR(64) NULL COMMENT 'SHA-256 of the digest sent, so a re-run on unchanged data is recognisable',
    `dropped_claims` SMALLINT UNSIGNED NOT NULL DEFAULT 0 COMMENT 'Findings deleted for citing evidence that did not resolve',
    `duration_ms` INT UNSIGNED NULL,
    `tokens_prompt` INT UNSIGNED NULL,
    `tokens_completion` INT UNSIGNED NULL,
    `generated_by` INT UNSIGNED NULL,
    `generated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (`mission_id`) REFERENCES `missions`(`id`) ON DELETE CASCADE,
    FOREIGN KEY (`generated_by`) REFERENCES `users`(`id`) ON DELETE SET NULL,
    UNIQUE KEY `uk_ai_assessment_mission` (`mission_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- PER-TEAM AI DEBRIEFS (the one-page assessment handed to a participating team
-- after an exercise -- primarily foreign guest teams, who cannot open the
-- admin-only report pages at all). Its own table rather than a team_id column
-- on mission_ai_assessments: that one is UNIQUE on mission_id alone, and a
-- nullable team_id would let MySQL store unlimited duplicate mission-wide rows,
-- since NULL never equals NULL in a unique index. The payload shape differs too
-- -- no command section, and no comparison with other teams by design.
CREATE TABLE IF NOT EXISTS `mission_team_ai_debriefs` (
    `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    `mission_id` INT UNSIGNED NOT NULL,
    `team_id` INT UNSIGNED NOT NULL,
    `lang` CHAR(2) NOT NULL DEFAULT 'el' COMMENT 'Language the assessment was written in',
    `payload` JSON NOT NULL COMMENT 'Validated debrief, pseudonymised exactly as the provider returned it',
    `pseudonym_map` JSON NULL COMMENT 'MEMBER-n => real name. Server-side only; never sent anywhere',
    `provider` VARCHAR(32) NOT NULL,
    `model` VARCHAR(64) NOT NULL,
    `prompt_version` SMALLINT UNSIGNED NOT NULL DEFAULT 1,
    `digest_hash` CHAR(64) NULL,
    `dropped_claims` SMALLINT UNSIGNED NOT NULL DEFAULT 0,
    `duration_ms` INT UNSIGNED NULL,
    `tokens_prompt` INT UNSIGNED NULL,
    `tokens_completion` INT UNSIGNED NULL,
    `generated_by` INT UNSIGNED NULL,
    `generated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (`mission_id`) REFERENCES `missions`(`id`) ON DELETE CASCADE,
    FOREIGN KEY (`team_id`) REFERENCES `mission_teams`(`id`) ON DELETE CASCADE,
    FOREIGN KEY (`generated_by`) REFERENCES `users`(`id`) ON DELETE SET NULL,
    UNIQUE KEY `uk_team_debrief` (`mission_id`, `team_id`, `lang`),
    INDEX `idx_team_debrief_team` (`team_id`, `lang`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- MACHINE TRANSLATION CACHE for report pages. Keyed by a hash of the
-- PSEUDONYMISED source plus the target language -- pseudonymised is the
-- load-bearing word: a sentence naming a volunteer is cached in its ΜΕΛΟΣ-n
-- form, so the same sentence from another mission is a cache hit and no real
-- name is ever written to, or read from, a translation row.
-- Labels and headings are identical across every mission, so a language costs
-- one provider call the first time it is used and nothing afterwards.
CREATE TABLE IF NOT EXISTS `ai_translation_cache` (
    `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    `source_hash` CHAR(64) NOT NULL COMMENT 'SHA-256 of the pseudonymised source text',
    `lang` VARCHAR(5) NOT NULL,
    `source_text` TEXT NOT NULL COMMENT 'Pseudonymised source, kept so a bad row can be found by reading it',
    `translated_text` TEXT NOT NULL,
    `provider` VARCHAR(32) NULL,
    `model` VARCHAR(64) NULL,
    `used_at` TIMESTAMP NULL COMMENT 'Last time this row was served, for pruning',
    `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY `uk_translation` (`source_hash`, `lang`),
    INDEX `idx_translation_lang` (`lang`, `used_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ACTION ROOM ASSISTANT CHECKPOINTS. One row per (mission, coordinator): the
-- moment they last explicitly pressed "I have seen this" in the assistant
-- popup. Read-state is per person, not per mission -- two coordinators on the
-- same operation have genuinely different answers to "what did I miss", and
-- the same coordinator moving from laptop to phone has the same one, which is
-- why this is a row here and not browser storage.
-- Deliberately NOT advanced by merely opening the panel: you open it, you get
-- called away, and everything you had not read yet would be gone.
-- Nothing in this table ever feeds an alarm, a score or a state change. It
-- only narrows which chat and media the panel calls new; a missing row means
-- "never caught up" and the panel falls back to a 30-minute window rather
-- than replaying the whole mission.
CREATE TABLE IF NOT EXISTS `mission_assistant_checkpoints` (
    `mission_id` INT UNSIGNED NOT NULL,
    `user_id` INT UNSIGNED NOT NULL,
    `seen_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`mission_id`, `user_id`),
    FOREIGN KEY (`mission_id`) REFERENCES `missions`(`id`) ON DELETE CASCADE,
    FOREIGN KEY (`user_id`) REFERENCES `users`(`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- =============================================
-- MASS-CASUALTY TRIAGE («Μαζικό Συμβάν», v166). mission_mci is the per-mission
-- switch plus the casualty collection point and green area. A casualty is one
-- mission_triage_victims row, identified by the phone's uuid, then by the
-- physical triage card number (unique per mission: the same card is the same
-- person), else by a phone-made T<user>-<n> code. Every START/JumpSTART
-- answer set is a mission_triage_assessments row; the victim's category is the
-- latest by FIELD time. See includes/functions-triage.php.
-- =============================================
CREATE TABLE IF NOT EXISTS `mission_mci` (
    `mission_id` INT UNSIGNED NOT NULL PRIMARY KEY,
    `is_active` TINYINT(1) NOT NULL DEFAULT 0,
    `activated_at` DATETIME NULL,
    `activated_by` INT UNSIGNED NULL,
    `deactivated_at` DATETIME NULL,
    `deactivated_by` INT UNSIGNED NULL,
    `ccp_lat` DECIMAL(10,7) NULL COMMENT 'Casualty collection point',
    `ccp_lng` DECIMAL(10,7) NULL,
    `green_lat` DECIMAL(10,7) NULL COMMENT 'Where the walking wounded are sent',
    `green_lng` DECIMAL(10,7) NULL,
    `sizeup` TEXT NULL COMMENT 'JSON: hazards, access, casualties_estimate, resources, ekab_notified (+ notes)',
    `sizeup_at` DATETIME NULL,
    `sizeup_by` INT UNSIGNED NULL,
    `updated_at` TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    FOREIGN KEY (`mission_id`) REFERENCES `missions`(`id`) ON DELETE CASCADE,
    FOREIGN KEY (`activated_by`) REFERENCES `users`(`id`) ON DELETE SET NULL,
    FOREIGN KEY (`deactivated_by`) REFERENCES `users`(`id`) ON DELETE SET NULL,
    FOREIGN KEY (`sizeup_by`) REFERENCES `users`(`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `mission_mci_log` (
    `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    `mission_id` INT UNSIGNED NOT NULL,
    `action` ENUM('activated','deactivated','ccp_set','green_set','sizeup') NOT NULL,
    `user_id` INT UNSIGNED NULL,
    `lat` DECIMAL(10,7) NULL,
    `lng` DECIMAL(10,7) NULL,
    `created_at` TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP,
    INDEX `idx_mci_log_mission` (`mission_id`, `created_at`),
    FOREIGN KEY (`mission_id`) REFERENCES `missions`(`id`) ON DELETE CASCADE,
    FOREIGN KEY (`user_id`) REFERENCES `users`(`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `mission_triage_victims` (
    `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    `mission_id` INT UNSIGNED NOT NULL,
    `victim_uuid` VARCHAR(64) NOT NULL COMMENT 'Made by the phone, so an offline triage has an identity before the server sees it',
    `card_no` VARCHAR(30) NULL COMMENT 'Physical triage card, normalised; the same card is the same person',
    `fallback_code` VARCHAR(20) NOT NULL COMMENT 'T<user>-<n>, made by the phone when there is no card',
    `category` ENUM('red','yellow','green','black') NOT NULL COMMENT 'Latest assessment by field time',
    `reason` VARCHAR(40) NULL,
    `age_group` ENUM('adult','child') NOT NULL DEFAULT 'adult',
    `lat` DECIMAL(10,7) NULL,
    `lng` DECIMAL(10,7) NULL,
    `accuracy_m` DECIMAL(8,2) NULL,
    `status` ENUM('on_scene','at_ccp','transported') NOT NULL DEFAULT 'on_scene',
    `status_at` DATETIME NULL,
    `status_by` INT UNSIGNED NULL,
    `expectant_at` DATETIME NULL,
    `expectant_by` INT UNSIGNED NULL,
    `expectant_reason` VARCHAR(255) NULL,
    `transport_vehicle` VARCHAR(100) NULL,
    `transport_destination` VARCHAR(255) NULL,
    `patient_name` VARCHAR(255) NULL,
    `estimated_age` VARCHAR(50) NULL,
    `gender` ENUM('male','female','unknown') NULL,
    `phone` VARCHAR(30) NULL,
    `notes` TEXT NULL COMMENT 'Command staff only',
    `created_by` INT UNSIGNED NULL,
    `team_id` INT UNSIGNED NULL,
    `first_assessed_at` DATETIME NOT NULL,
    `last_assessed_at` DATETIME NOT NULL,
    `created_at` TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY `uk_triage_victim_uuid` (`mission_id`, `victim_uuid`),
    UNIQUE KEY `uk_triage_card` (`mission_id`, `card_no`),
    UNIQUE KEY `uk_triage_fallback` (`mission_id`, `fallback_code`),
    INDEX `idx_triage_board` (`mission_id`, `status`, `category`),
    FOREIGN KEY (`mission_id`) REFERENCES `missions`(`id`) ON DELETE CASCADE,
    FOREIGN KEY (`status_by`) REFERENCES `users`(`id`) ON DELETE SET NULL,
    FOREIGN KEY (`expectant_by`) REFERENCES `users`(`id`) ON DELETE SET NULL,
    FOREIGN KEY (`created_by`) REFERENCES `users`(`id`) ON DELETE SET NULL,
    FOREIGN KEY (`team_id`) REFERENCES `mission_teams`(`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- The command-only «expectant» (grey) flag: every declaration and every undoing.
CREATE TABLE IF NOT EXISTS `mission_triage_expectant_log` (
    `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    `victim_id` INT UNSIGNED NOT NULL,
    `mission_id` INT UNSIGNED NOT NULL,
    `action` ENUM('set','cleared') NOT NULL,
    `reason` VARCHAR(255) NULL,
    `user_id` INT UNSIGNED NULL,
    `created_at` TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP,
    INDEX `idx_triage_expectant_mission` (`mission_id`, `created_at`),
    FOREIGN KEY (`victim_id`) REFERENCES `mission_triage_victims`(`id`) ON DELETE CASCADE,
    FOREIGN KEY (`mission_id`) REFERENCES `missions`(`id`) ON DELETE CASCADE,
    FOREIGN KEY (`user_id`) REFERENCES `users`(`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `mission_triage_assessments` (
    `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    `victim_id` INT UNSIGNED NOT NULL,
    `mission_id` INT UNSIGNED NOT NULL,
    `assessment_uuid` VARCHAR(64) NOT NULL COMMENT 'Made by the phone; an offline replay of the same assessment is recognised and ignored',
    `category` ENUM('red','yellow','green','black') NOT NULL,
    `reason` VARCHAR(40) NULL,
    `protocol` ENUM('start','jumpstart','direct','secondary') NOT NULL,
    `answers` VARCHAR(255) NULL COMMENT 'JSON of the yes/no answers on the route taken; NULL for a direct choice',
    `previous_category` ENUM('red','yellow','green','black') NULL COMMENT 'NULL = first triage of this casualty',
    `assessed_by` INT UNSIGNED NULL,
    `team_id` INT UNSIGNED NULL,
    `lat` DECIMAL(10,7) NULL,
    `lng` DECIMAL(10,7) NULL,
    `accuracy_m` DECIMAL(8,2) NULL,
    `assessed_at` DATETIME NOT NULL COMMENT 'Field time',
    `reported_at` DATETIME NULL COMMENT 'The phone''s own claim, kept even when not trusted',
    `created_at` TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY `uk_triage_assessment_uuid` (`mission_id`, `assessment_uuid`),
    INDEX `idx_triage_assessment_victim` (`victim_id`, `assessed_at`),
    FOREIGN KEY (`victim_id`) REFERENCES `mission_triage_victims`(`id`) ON DELETE CASCADE,
    FOREIGN KEY (`mission_id`) REFERENCES `missions`(`id`) ON DELETE CASCADE,
    FOREIGN KEY (`assessed_by`) REFERENCES `users`(`id`) ON DELETE SET NULL,
    FOREIGN KEY (`team_id`) REFERENCES `mission_teams`(`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `mission_triage_bulk` (
    `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    `mission_id` INT UNSIGNED NOT NULL,
    `client_uuid` VARCHAR(64) NOT NULL,
    `walking_count` SMALLINT UNSIGNED NOT NULL,
    `reported_by` INT UNSIGNED NULL,
    `team_id` INT UNSIGNED NULL,
    `lat` DECIMAL(10,7) NULL,
    `lng` DECIMAL(10,7) NULL,
    `accuracy_m` DECIMAL(8,2) NULL,
    `reported_at` DATETIME NOT NULL,
    `created_at` TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY `uk_triage_bulk_uuid` (`mission_id`, `client_uuid`),
    FOREIGN KEY (`mission_id`) REFERENCES `missions`(`id`) ON DELETE CASCADE,
    FOREIGN KEY (`reported_by`) REFERENCES `users`(`id`) ON DELETE SET NULL,
    FOREIGN KEY (`team_id`) REFERENCES `mission_teams`(`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `mission_triage_status_log` (
    `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    `victim_id` INT UNSIGNED NOT NULL,
    `mission_id` INT UNSIGNED NOT NULL,
    `status` ENUM('on_scene','at_ccp','transported') NOT NULL,
    `vehicle` VARCHAR(100) NULL,
    `destination` VARCHAR(255) NULL,
    `user_id` INT UNSIGNED NULL,
    `created_at` TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP,
    INDEX `idx_triage_status_mission` (`mission_id`, `created_at`),
    FOREIGN KEY (`victim_id`) REFERENCES `mission_triage_victims`(`id`) ON DELETE CASCADE,
    FOREIGN KEY (`mission_id`) REFERENCES `missions`(`id`) ON DELETE CASCADE,
    FOREIGN KEY (`user_id`) REFERENCES `users`(`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- =============================================
-- ARRIVAL PROMPTS («Έφτασες;») — one per person per target, v3.333.0
-- =============================================
CREATE TABLE IF NOT EXISTS `mission_arrival_prompts` (
    `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    `mission_id` INT UNSIGNED NOT NULL,
    `user_id` INT UNSIGNED NOT NULL,
    `target_kind` ENUM('dispatch','waypoint') NOT NULL,
    `target_id` INT UNSIGNED NOT NULL,
    `lat` DECIMAL(10,7) NOT NULL,
    `lng` DECIMAL(10,7) NOT NULL,
    `accuracy_m` DECIMAL(8,2) NULL,
    `distance_m` INT UNSIGNED NULL,
    `created_at` TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY `uk_arrival_prompt` (`target_kind`, `target_id`, `user_id`),
    INDEX `idx_arrival_prompt_mission` (`mission_id`),
    FOREIGN KEY (`mission_id`) REFERENCES `missions`(`id`) ON DELETE CASCADE,
    FOREIGN KEY (`user_id`) REFERENCES `users`(`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- =============================================
-- «ΔΕΝ ΜΠΟΡΩ» ON AN ORDER — handed back to command with a reason, v3.334.0
-- `active` is 1 while it stands and NULL after; NULLs never collide in a
-- unique key, so one standing decline per scope and any number of closed ones.
-- =============================================
CREATE TABLE IF NOT EXISTS `mission_order_declines` (
    `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    `mission_id` INT UNSIGNED NOT NULL,
    `target_kind` ENUM('order','dispatch','route','sector') NOT NULL,
    `target_id` INT UNSIGNED NOT NULL,
    `scope_key` VARCHAR(20) NOT NULL COMMENT 'u<user> for a person, t<team> for a team, all for a whole route',
    `team_id` INT UNSIGNED NULL,
    `reason` ENUM('unsafe','no_access','busy','injury','other') NOT NULL,
    `note` VARCHAR(500) NULL,
    `declined_by` INT UNSIGNED NULL,
    `declined_at` DATETIME NOT NULL,
    `active` TINYINT(1) NULL DEFAULT 1 COMMENT '1 while it stands, NULL once resolved',
    `resolved_at` DATETIME NULL,
    `resolved_by` INT UNSIGNED NULL,
    `resolution` ENUM('withdrawn','progress','reassigned') NULL,
    UNIQUE KEY `uk_order_decline_active` (`target_kind`, `target_id`, `scope_key`, `active`),
    INDEX `idx_order_decline_mission` (`mission_id`, `active`),
    FOREIGN KEY (`mission_id`) REFERENCES `missions`(`id`) ON DELETE CASCADE,
    FOREIGN KEY (`team_id`) REFERENCES `mission_teams`(`id`) ON DELETE SET NULL,
    FOREIGN KEY (`declined_by`) REFERENCES `users`(`id`) ON DELETE SET NULL,
    FOREIGN KEY (`resolved_by`) REFERENCES `users`(`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- =============================================
-- MISSION PLACE CACHE (v3.345.0, migration 173)
-- The prefecture a mission's map pin is in, named on the clock strip
-- («Δευτέρα 28/09/2026 - 00:14:05 Ηράκλειο»). Looked up once per pin from
-- OpenStreetMap; county NULL = no answer, retried after an hour.
-- =============================================
CREATE TABLE IF NOT EXISTS `mission_place_cache` (
    `mission_id` INT UNSIGNED NOT NULL PRIMARY KEY,
    `lat` DECIMAL(10, 8) NOT NULL COMMENT 'The pin this was looked up for',
    `lng` DECIMAL(11, 8) NOT NULL,
    `county` VARCHAR(150) NULL COMMENT 'OSM name, e.g. Περιφερειακή Ενότητα Ηρακλείου; NULL = no answer',
    `county_en` VARCHAR(150) NULL,
    `looked_up_at` DATETIME NOT NULL,
    FOREIGN KEY (`mission_id`) REFERENCES `missions`(`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- =============================================
-- MISSION COMMAND POST (v3.346.0, migration 174)
-- The mission's command post («Συντονιστικό») on the live map: where it is
-- now (one row per mission, moved whenever the command post itself moves —
-- it is often a vehicle), and every placement, move, note change and
-- removal for the activity timelines.
-- =============================================
CREATE TABLE IF NOT EXISTS `mission_command_posts` (
    `mission_id` INT UNSIGNED NOT NULL PRIMARY KEY,
    `lat` DECIMAL(10, 8) NOT NULL,
    `lng` DECIMAL(11, 8) NOT NULL,
    `note` VARCHAR(255) NULL COMMENT 'How to find it on the spot, e.g. which vehicle',
    `last_action` ENUM('set','moved') NOT NULL DEFAULT 'set' COMMENT 'How it got to where it is now',
    `placed_at` DATETIME NOT NULL COMMENT 'When it got to where it is now',
    `placed_by` INT UNSIGNED NULL,
    `follow_user_id` INT UNSIGNED NULL COMMENT 'Follows this participant''s GPS; NULL = a fixed point (v3.347.0, migration 175)',
    `fix_at` DATETIME NULL COMMENT 'Time of the last fix taken from that device',
    `anchor_lat` DECIMAL(10, 8) NULL COMMENT 'Where everybody was last told it is',
    `anchor_lng` DECIMAL(11, 8) NULL,
    `cand_lat` DECIMAL(10, 8) NULL COMMENT 'Where the device has stood still since cand_since',
    `cand_lng` DECIMAL(11, 8) NULL,
    `cand_since` DATETIME NULL,
    INDEX `idx_cp_follow_user` (`follow_user_id`),
    FOREIGN KEY (`mission_id`) REFERENCES `missions`(`id`) ON DELETE CASCADE,
    FOREIGN KEY (`placed_by`) REFERENCES `users`(`id`) ON DELETE SET NULL,
    CONSTRAINT `fk_cp_follow_user` FOREIGN KEY (`follow_user_id`) REFERENCES `users`(`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `mission_command_post_log` (
    `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    `mission_id` INT UNSIGNED NOT NULL,
    `action` ENUM('set','moved','note','cleared','follow','unfollow') NOT NULL,
    `lat` DECIMAL(10, 8) NULL,
    `lng` DECIMAL(11, 8) NULL,
    `moved_m` INT UNSIGNED NULL COMMENT 'How far a move took it',
    `note` VARCHAR(255) NULL,
    `user_id` INT UNSIGNED NULL,
    `created_at` DATETIME NOT NULL,
    `via` ENUM('hand','follow') NULL COMMENT 'A move: by command, or arrived with the followed device',
    `followed_user_id` INT UNSIGNED NULL COMMENT 'follow/unfollow, and a move with the device: whose device',
    INDEX `idx_cp_log_mission` (`mission_id`, `created_at`),
    FOREIGN KEY (`mission_id`) REFERENCES `missions`(`id`) ON DELETE CASCADE,
    FOREIGN KEY (`user_id`) REFERENCES `users`(`id`) ON DELETE SET NULL,
    CONSTRAINT `fk_cp_log_followed` FOREIGN KEY (`followed_user_id`) REFERENCES `users`(`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- OPENSTREETMAP LAYER (v3.352.0). What Overpass answered for one 0.05 degree
-- tile of the Action Room map and one group of features; global, not per
-- mission. Served stale when Overpass is down.
CREATE TABLE IF NOT EXISTS `osm_feature_cache` (
    `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    `tile_key` VARCHAR(24) NOT NULL COMMENT 'Tile of 0.05 degrees: row_column, e.g. 703_474',
    `layer_group` VARCHAR(16) NOT NULL COMMENT 'points | paths | tracks | cliffs',
    `payload` MEDIUMTEXT NOT NULL COMMENT 'Compact JSON list of features, see includes/osm.php',
    `element_count` INT UNSIGNED NOT NULL DEFAULT 0,
    `fetched_at` DATETIME NOT NULL,
    UNIQUE KEY `uk_osm_tile_group` (`tile_key`, `layer_group`),
    INDEX `idx_osm_fetched` (`fetched_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- MAP POINTS (v3.361.0). Reference points command imports for one mission
-- (pasted list or CSV) and shows as pins on the Action Room map.
CREATE TABLE IF NOT EXISTS `mission_map_points` (
    `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    `mission_id` INT UNSIGNED NOT NULL,
    `name` VARCHAR(120) NOT NULL,
    `lat` DECIMAL(10, 8) NOT NULL,
    `lng` DECIMAL(11, 8) NOT NULL,
    `elevation_m` SMALLINT NULL COMMENT 'Altitude in metres',
    `access` ENUM('foot','vehicle','both') NULL COMMENT 'How to get there',
    `note` TEXT NULL,
    `created_by` INT UNSIGNED NULL,
    `created_at` DATETIME NOT NULL,
    `updated_by` INT UNSIGNED NULL,
    `updated_at` DATETIME NULL,
    INDEX `idx_map_points_mission` (`mission_id`),
    FOREIGN KEY (`mission_id`) REFERENCES `missions`(`id`) ON DELETE CASCADE,
    FOREIGN KEY (`created_by`) REFERENCES `users`(`id`) ON DELETE SET NULL,
    FOREIGN KEY (`updated_by`) REFERENCES `users`(`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- LOCATE LINK (v3.499.0): a one-use consent link for a missing person/caller's
-- own phone (locate.php) - its browser geolocation drops a pin on the mission
-- map. Same token-on-a-row idiom as missions.visitor_join_token /
-- mission_teams.briefing_token: the token IS the access control.
CREATE TABLE IF NOT EXISTS `mission_locate_links` (
    `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    `mission_id` INT UNSIGNED NOT NULL,
    `token` CHAR(64) NOT NULL,
    `label` VARCHAR(120) NULL,
    `created_by` INT UNSIGNED NULL,
    `created_at` DATETIME NOT NULL,
    `expires_at` DATETIME NULL COMMENT 'NULL = until the mission closes',
    `revoked_at` DATETIME NULL,
    `consented_at` DATETIME NULL,
    `last_lat` DECIMAL(10, 8) NULL,
    `last_lng` DECIMAL(11, 8) NULL,
    `last_accuracy_m` SMALLINT UNSIGNED NULL,
    `last_updated_at` DATETIME NULL,
    `update_count` INT UNSIGNED NOT NULL DEFAULT 0,
    UNIQUE KEY `uniq_locate_token` (`token`),
    INDEX `idx_locate_links_mission` (`mission_id`),
    FOREIGN KEY (`mission_id`) REFERENCES `missions`(`id`) ON DELETE CASCADE,
    FOREIGN KEY (`created_by`) REFERENCES `users`(`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- BOARD VIEW LINK (v3.499.0): a read-only, non-interactive big-font mirror of
-- the live map + team roster (board-view.php) for a second screen or a
-- liaising authority. Same token idiom as mission_locate_links above.
CREATE TABLE IF NOT EXISTS `mission_board_links` (
    `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    `mission_id` INT UNSIGNED NOT NULL,
    `token` CHAR(64) NOT NULL,
    `label` VARCHAR(120) NULL,
    `created_by` INT UNSIGNED NULL,
    `created_at` DATETIME NOT NULL,
    `expires_at` DATETIME NULL COMMENT 'NULL = until the mission closes',
    `revoked_at` DATETIME NULL,
    `last_viewed_at` DATETIME NULL,
    `view_count` INT UNSIGNED NOT NULL DEFAULT 0,
    UNIQUE KEY `uniq_board_token` (`token`),
    INDEX `idx_board_links_mission` (`mission_id`),
    FOREIGN KEY (`mission_id`) REFERENCES `missions`(`id`) ON DELETE CASCADE,
    FOREIGN KEY (`created_by`) REFERENCES `users`(`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- PAR CHECK-INS (v3.501.0, migration 221): one row per Action Room participant
-- per mission, holding the moment they last confirmed «Είμαστε ΟΚ» (dead-man's
-- switch). last_prompted_at guards against asking again on every single GPS
-- ping once a check-in is already due and unanswered.
CREATE TABLE IF NOT EXISTS `mission_par_checkins` (
    `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    `mission_id` INT UNSIGNED NOT NULL,
    `user_id` INT UNSIGNED NOT NULL,
    `last_ok_at` DATETIME NOT NULL,
    `last_prompted_at` DATETIME NULL,
    UNIQUE KEY `uniq_par_mission_user` (`mission_id`, `user_id`),
    FOREIGN KEY (`mission_id`) REFERENCES `missions`(`id`) ON DELETE CASCADE,
    FOREIGN KEY (`user_id`) REFERENCES `users`(`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- MAP POINTS ASSIGNED TO TEAMS (v3.364.0). A point sent to a team is an ordinary
-- dispatch (so notice, popup, steps and the command staff's alerts all come from
-- the dispatch code) linked back to its point; the point's history is the list
-- of dispatches that carry its id.
ALTER TABLE `mission_dispatch_points` ADD COLUMN `map_point_id` INT UNSIGNED NULL AFTER `incident_id`;
ALTER TABLE `mission_dispatch_points` ADD INDEX `idx_dispatch_map_point` (`map_point_id`);
ALTER TABLE `mission_dispatch_points` ADD CONSTRAINT `fk_dispatch_map_point`
    FOREIGN KEY (`map_point_id`) REFERENCES `mission_map_points`(`id`) ON DELETE SET NULL;
ALTER TABLE `mission_dispatch_progress` ADD COLUMN `completed_note` VARCHAR(500) NULL AFTER `completed_by`;

-- WITHDRAWN DISPATCHES (v3.364.1). Deleting a dispatch removes its rows and with
-- them its line in the activity timeline; this keeps the record of what was sent
-- and taken back.
CREATE TABLE IF NOT EXISTS `mission_dispatch_withdrawals` (
    `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    `mission_id` INT UNSIGNED NOT NULL,
    `dispatch_type` ENUM('point','polygon') NOT NULL,
    `label` VARCHAR(255) NULL,
    `team_id` INT UNSIGNED NULL,
    `sent_at` DATETIME NOT NULL,
    `sent_by` INT UNSIGNED NULL,
    `withdrawn_at` DATETIME NOT NULL,
    `withdrawn_by` INT UNSIGNED NULL,
    INDEX `idx_dispatch_withdrawn_mission` (`mission_id`, `withdrawn_at`),
    FOREIGN KEY (`mission_id`) REFERENCES `missions`(`id`) ON DELETE CASCADE,
    FOREIGN KEY (`team_id`) REFERENCES `mission_teams`(`id`) ON DELETE SET NULL,
    FOREIGN KEY (`sent_by`) REFERENCES `users`(`id`) ON DELETE SET NULL,
    FOREIGN KEY (`withdrawn_by`) REFERENCES `users`(`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- SHARED ROAD ROUTE BETWEEN A MISSION'S MAP POINTS (v3.365.0). The one route
-- command drew; every participant sees it.
CREATE TABLE IF NOT EXISTS `mission_map_point_routes` (
    `mission_id` INT UNSIGNED NOT NULL PRIMARY KEY,
    `mode` ENUM('foot','vehicle') NOT NULL,
    `filter_kind` VARCHAR(10) NOT NULL DEFAULT 'all',
    `total_points` INT UNSIGNED NOT NULL DEFAULT 0,
    `used_points` INT UNSIGNED NOT NULL DEFAULT 0,
    `meters` INT UNSIGNED NOT NULL DEFAULT 0,
    `minutes` INT UNSIGNED NOT NULL DEFAULT 0,
    `unrouted` INT UNSIGNED NOT NULL DEFAULT 0,
    `active` TINYINT(1) NOT NULL DEFAULT 1,
    `legs` MEDIUMTEXT NOT NULL COMMENT 'JSON: from_id, to_id, meters, minutes, points[] per leg',
    `created_by` INT UNSIGNED NULL,
    `created_at` DATETIME NOT NULL,
    FOREIGN KEY (`mission_id`) REFERENCES `missions`(`id`) ON DELETE CASCADE,
    FOREIGN KEY (`created_by`) REFERENCES `users`(`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- THE WAIT BEFORE AN ARRIVAL IS RECORDED BY THE GPS ALONE (v3.381.0). One row
-- per person per target while they have been standing at it; see
-- checkArrivalPrompts().
CREATE TABLE IF NOT EXISTS `mission_arrival_dwell` (
    `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    `mission_id` INT UNSIGNED NOT NULL,
    `user_id` INT UNSIGNED NOT NULL,
    `target_kind` ENUM('dispatch','waypoint','sector') NOT NULL,
    `target_id` INT UNSIGNED NOT NULL,
    `first_hit_at` DATETIME NOT NULL,
    `last_hit_at` DATETIME NOT NULL,
    `hits` SMALLINT UNSIGNED NOT NULL DEFAULT 1,
    UNIQUE KEY `uk_arrival_dwell` (`target_kind`, `target_id`, `user_id`),
    INDEX `idx_arrival_dwell_user` (`mission_id`, `user_id`),
    FOREIGN KEY (`mission_id`) REFERENCES `missions`(`id`) ON DELETE CASCADE,
    FOREIGN KEY (`user_id`) REFERENCES `users`(`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- =============================================
-- SECTOR EXIT WATCH («Βγήκες από τον τομέα») — v3.391.0
-- One row per person per sector their team is searching: 'near' (within 100 m
-- of it) or 'warned' (told they walked out without completing it). stint_at is
-- the sector's status_updated_at when the row was written.
-- =============================================
CREATE TABLE IF NOT EXISTS `mission_sector_exit_watch` (
    `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    `sector_id` INT UNSIGNED NOT NULL,
    `user_id` INT UNSIGNED NOT NULL,
    `stint_at` DATETIME NOT NULL,
    `state` ENUM('near','warned') NOT NULL,
    `updated_at` DATETIME NOT NULL,
    UNIQUE KEY `uk_sector_exit_watch` (`sector_id`, `user_id`),
    FOREIGN KEY (`sector_id`) REFERENCES `mission_search_sectors`(`id`) ON DELETE CASCADE,
    FOREIGN KEY (`user_id`) REFERENCES `users`(`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- =============================================
-- BAROMETER FLOOR — v3.426.0 (migration 199)
-- volunteer_pressure: every air-pressure reading the Android app sends, kept
-- on its own (indoors a GPS fix is refused or stops, which is when the floor
-- is wanted). volunteer_floor_baselines: the ground-level reading command sets
-- for a person, optionally with a reference phone left outside.
-- =============================================
CREATE TABLE IF NOT EXISTS `volunteer_pressure` (
    `id` BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    `mission_id` INT UNSIGNED NOT NULL,
    `user_id` INT UNSIGNED NOT NULL,
    `hpa` DECIMAL(6,2) NOT NULL COMMENT 'Air pressure in hPa, as that phone measured it',
    `created_at` DATETIME NOT NULL COMMENT 'When the reading was TAKEN, like volunteer_pings.created_at',
    INDEX `idx_pressure_mission_user` (`mission_id`, `user_id`, `id`),
    FOREIGN KEY (`mission_id`) REFERENCES `missions`(`id`) ON DELETE CASCADE,
    FOREIGN KEY (`user_id`) REFERENCES `users`(`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `volunteer_floor_baselines` (
    `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    `mission_id` INT UNSIGNED NOT NULL,
    `user_id` INT UNSIGNED NOT NULL,
    `hpa0` DECIMAL(6,2) NOT NULL COMMENT 'This phone''s own pressure at ground level',
    `ref_user_id` INT UNSIGNED NULL COMMENT 'A phone left outside, to cancel the weather',
    `ref_hpa0` DECIMAL(6,2) NULL COMMENT 'The reference phone''s pressure at the same moment',
    `set_by` INT UNSIGNED NOT NULL,
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    INDEX `idx_floor_baseline_mission_user` (`mission_id`, `user_id`, `id`),
    FOREIGN KEY (`mission_id`) REFERENCES `missions`(`id`) ON DELETE CASCADE,
    FOREIGN KEY (`user_id`) REFERENCES `users`(`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- =============================================
-- LORA GATEWAY — v3.427.0 (migration 200)
-- mesh_nodes: which person carries which Meshtastic node. mesh_packets: every
-- position packet the command post's gateway forwarded, for dedupe and for
-- "who was heard, how well" - no coordinates. volunteer_pings.via gains 'mesh'.
-- =============================================
CREATE TABLE IF NOT EXISTS `mesh_nodes` (
    `node_num` INT UNSIGNED NOT NULL PRIMARY KEY COMMENT 'Meshtastic node number, 32 bits (shown as !570dee8c)',
    `user_id` INT UNSIGNED NOT NULL COMMENT 'Whoever carries the node: its positions are theirs',
    `label` VARCHAR(60) NULL,
    `created_by` INT UNSIGNED NOT NULL,
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    INDEX `idx_mesh_nodes_user` (`user_id`),
    FOREIGN KEY (`user_id`) REFERENCES `users`(`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `mesh_packets` (
    `id` BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    `node_num` INT UNSIGNED NOT NULL,
    `packet_id` INT UNSIGNED NOT NULL COMMENT 'The sender''s packet id; with node_num it names one transmission',
    `mission_id` INT UNSIGNED NULL,
    `snr` DECIMAL(5,2) NULL,
    `rssi` SMALLINT NULL,
    `hops` TINYINT UNSIGNED NULL,
    `outcome` VARCHAR(16) NOT NULL DEFAULT '' COMMENT 'recorded, unbound, blurred, refused...',
    `heard_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY `uk_mesh_packet` (`node_num`, `packet_id`),
    INDEX `idx_mesh_packets_node` (`node_num`, `id`),
    INDEX `idx_mesh_packets_heard` (`heard_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- =============================================
-- TEAM DESTINATION ARCS — v3.437.0 (migration 201)
-- One row per team: the place it is being sent now, how far away it was when
-- the arc first appeared, and the last routed time (scaled by distance in
-- between). Replaced when the team gets a new target.
-- =============================================
CREATE TABLE IF NOT EXISTS `team_arc_state` (
    `team_id` INT UNSIGNED NOT NULL PRIMARY KEY,
    `target_kind` VARCHAR(12) NOT NULL COMMENT 'dispatch | sector | route',
    `target_id` INT UNSIGNED NOT NULL,
    `first_distance_m` INT UNSIGNED NOT NULL,
    `minutes` SMALLINT UNSIGNED NULL,
    `source` VARCHAR(16) NULL,
    `mode` VARCHAR(8) NULL,
    `eta_distance_m` INT UNSIGNED NULL,
    `eta_at` INT UNSIGNED NULL,
    `route_m` INT UNSIGNED NULL COMMENT 'Metres of the routed path when minutes was worked out (migration 202)',
    `ping_ts` INT UNSIGNED NULL COMMENT 'Unix time of the team fix minutes was worked out from (migration 202)',
    `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    FOREIGN KEY (`team_id`) REFERENCES `mission_teams`(`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- =============================================
-- FOOT OR VEHICLE PER ORDER — v3.438.0 (migration 202)
-- NULL = the team's own transport (every order made before this).
-- =============================================
ALTER TABLE `mission_dispatch_points` ADD COLUMN `travel_mode` ENUM('foot','vehicle') NULL DEFAULT NULL COMMENT 'How the team was told to go; NULL = its own transport';
ALTER TABLE `mission_search_sectors`  ADD COLUMN `travel_mode` ENUM('foot','vehicle') NULL DEFAULT NULL COMMENT 'How the team was told to go; NULL = its own transport';
ALTER TABLE `mission_search_sectors`  ADD COLUMN `tactic` VARCHAR(10) NULL DEFAULT NULL, ADD COLUMN `spacing_m` TINYINT UNSIGNED NULL DEFAULT NULL;
ALTER TABLE `mission_search_sectors`  ADD COLUMN `lane_width_m` SMALLINT UNSIGNED NULL DEFAULT NULL, ADD COLUMN `lane_bearing` SMALLINT UNSIGNED NULL DEFAULT NULL;
ALTER TABLE `mission_search_sectors`  ADD COLUMN `path` MEDIUMTEXT NULL DEFAULT NULL;
ALTER TABLE `mission_search_areas`    ADD COLUMN `is_solo` TINYINT(1) NOT NULL DEFAULT 0;

CREATE TABLE IF NOT EXISTS mission_impassable_areas (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    mission_id INT UNSIGNED NOT NULL,
    reason VARCHAR(12) NOT NULL,
    geo MEDIUMTEXT NOT NULL,
    created_by INT UNSIGNED NULL,
    created_at DATETIME NOT NULL,
    KEY idx_mission (mission_id),
    CONSTRAINT fk_impassable_mission FOREIGN KEY (mission_id) REFERENCES missions(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

ALTER TABLE mission_impassable_areas
    ADD COLUMN status VARCHAR(8) NOT NULL DEFAULT 'approved',
    ADD COLUMN lat DECIMAL(10,7) NULL, ADD COLUMN lng DECIMAL(10,7) NULL,
    ADD COLUMN radius_m SMALLINT UNSIGNED NULL,
    ADD COLUMN photo_id INT UNSIGNED NULL,
    ADD COLUMN client_uuid VARCHAR(64) NULL,
    ADD COLUMN reviewed_by INT UNSIGNED NULL,
    ADD COLUMN reviewed_at DATETIME NULL,
    ADD UNIQUE KEY uk_impassable_report (mission_id, created_by, client_uuid);

CREATE TABLE IF NOT EXISTS mission_searched_areas (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    mission_id INT UNSIGNED NOT NULL,
    sector_id INT UNSIGNED NULL,
    geo MEDIUMTEXT NOT NULL,
    searched_day DATE NOT NULL,
    created_by INT UNSIGNED NULL,
    created_at DATETIME NOT NULL,
    KEY idx_mission (mission_id),
    CONSTRAINT fk_searched_mission FOREIGN KEY (mission_id) REFERENCES missions(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

ALTER TABLE `mission_search_sectors`  ADD COLUMN `continue_at` DATETIME NULL, ADD COLUMN `continue_by` INT UNSIGNED NULL;
ALTER TABLE `mission_routes`          ADD COLUMN `travel_mode` ENUM('foot','vehicle') NULL DEFAULT NULL COMMENT 'How the team was told to go; NULL = its own transport';
ALTER TABLE `dispatch_eta_cache`      ADD COLUMN `route_m` INT UNSIGNED NULL DEFAULT NULL COMMENT 'Metres of the routed path (not the straight line)';

-- =============================================
-- SCENARIO - v3.452.0 (migration 203)
-- Orders written down before an exercise and sent, phase by phase, by a manual
-- press of play. Their own tables, not a flag on mission_dispatch_points: no
-- reader of the live orders ever sees a staged one.
-- =============================================
CREATE TABLE IF NOT EXISTS `mission_scenario_phases` (
    `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    `mission_id` INT UNSIGNED NOT NULL,
    `seq` SMALLINT UNSIGNED NOT NULL DEFAULT 1 COMMENT 'Position in the scenario',
    `title` VARCHAR(120) NULL COMMENT 'Optional name; NULL = just Phase n',
    `played_at` DATETIME NULL COMMENT 'When play was pressed; NULL = still only a plan',
    `played_by` INT UNSIGNED NULL,
    `created_by` INT UNSIGNED NOT NULL,
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    INDEX `idx_scenario_phase_mission` (`mission_id`, `seq`),
    FOREIGN KEY (`mission_id`) REFERENCES `missions`(`id`) ON DELETE CASCADE,
    FOREIGN KEY (`played_by`) REFERENCES `users`(`id`) ON DELETE SET NULL,
    FOREIGN KEY (`created_by`) REFERENCES `users`(`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `mission_scenario_items` (
    `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    `phase_id` INT UNSIGNED NOT NULL,
    `mission_id` INT UNSIGNED NOT NULL,
    `seq` SMALLINT UNSIGNED NOT NULL DEFAULT 1,
    `kind` ENUM('dispatch','sector','route','order','restricted','area','building') NOT NULL DEFAULT 'dispatch' COMMENT 'What kind of order: dispatch = a point or an area, sector = a search sector (migration 205), route = a patrol of waypoints (migration 206), order = a general order to people (migration 207), restricted = a restricted area (migration 208), area = a search area (migration 209), building = a building of a search sector (migration 210)',
    `payload` MEDIUMTEXT NOT NULL COMMENT 'JSON: audience (team|all|slot; a sector or a route never all), team_id, slot_id, type, geo, label, travel_mode; a sector: area_id (or area_item_id = a staged area of the scenario), area_label, label, geo; a route: label (its title), waypoints, is_closed_loop, add_return_waypoint, member_ids; an order: order_type, text; a search area: label, geo; a building: label, lat, lng, floor_count, sector_id (or sector_item_id = a staged sector of the scenario), sector_label',
    `slot_id` INT UNSIGNED NULL COMMENT 'The slot the order goes to, if it goes to one (migration 204)',
    `sent_at` DATETIME NULL COMMENT 'When it went out as a live order',
    `sent_ref_id` INT UNSIGNED NULL COMMENT 'The live order it became (mission_dispatch_points.id); no foreign key',
    `last_error` VARCHAR(255) NULL COMMENT 'Why the last attempt to send it failed',
    `waiting_since` DATETIME NULL COMMENT 'Set by play while the item waits for its team to finish the earlier phases (migration 211); cleared when it is sent or its wait is cancelled',
    `wait_cancelled_at` DATETIME NULL COMMENT 'When command cancelled the wait: the item stays in the plan, counts as taken back, and can still be sent by hand (migration 211)',
    `parent_item_id` INT UNSIGNED NULL COMMENT 'The order to every team this item was split from (one item per team), migration 211',
    `release_mode` VARCHAR(10) NULL COMMENT 'auto = sent when its team finished the earlier phases, manual = command pressed send now, NULL = sent with play (migration 211)',
    `released_by` INT UNSIGNED NULL COMMENT 'Who pressed send now (release_mode manual); no foreign key (migration 211)',
    `created_by` INT UNSIGNED NOT NULL,
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    INDEX `idx_scenario_item_phase` (`phase_id`, `seq`),
    INDEX `idx_scenario_item_mission` (`mission_id`),
    INDEX `idx_scenario_item_slot` (`slot_id`),
    INDEX `idx_scenario_item_waiting` (`mission_id`, `waiting_since`),
    INDEX `idx_scenario_item_parent` (`parent_item_id`),
    FOREIGN KEY (`phase_id`) REFERENCES `mission_scenario_phases`(`id`) ON DELETE CASCADE,
    FOREIGN KEY (`mission_id`) REFERENCES `missions`(`id`) ON DELETE CASCADE,
    FOREIGN KEY (`created_by`) REFERENCES `users`(`id`) ON DELETE CASCADE,
    FOREIGN KEY (`parent_item_id`) REFERENCES `mission_scenario_items`(`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Scenario team slots - v3.453.0 (migration 204): the names a scenario gives to teams that may not exist yet,
-- each with the real team it stands for once command has said which.
CREATE TABLE IF NOT EXISTS `mission_scenario_slots` (
    `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    `mission_id` INT UNSIGNED NOT NULL,
    `label` VARCHAR(80) NOT NULL,
    `team_id` INT UNSIGNED NULL COMMENT 'The team this slot stands for; NULL = none chosen yet',
    `created_by` INT UNSIGNED NOT NULL,
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY `uq_scenario_slot_label` (`mission_id`, `label`),
    FOREIGN KEY (`mission_id`) REFERENCES `missions`(`id`) ON DELETE CASCADE,
    FOREIGN KEY (`team_id`) REFERENCES `mission_teams`(`id`) ON DELETE SET NULL,
    FOREIGN KEY (`created_by`) REFERENCES `users`(`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- TRAINING CASES - v3.505.0 (migration 225)
CREATE TABLE IF NOT EXISTS `training_cases` (
    `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    `slug` VARCHAR(80) NOT NULL,
    `title` VARCHAR(160) NOT NULL,
    `type_tag` VARCHAR(40) NOT NULL DEFAULT 'other',
    `difficulty` TINYINT UNSIGNED NOT NULL DEFAULT 1,
    `language` ENUM('el','en') NOT NULL DEFAULT 'el',
    `est_minutes` TINYINT UNSIGNED NOT NULL DEFAULT 5,
    `document` MEDIUMTEXT NOT NULL,
    `format_version` SMALLINT UNSIGNED NOT NULL DEFAULT 1,
    `is_starter` TINYINT(1) NOT NULL DEFAULT 0,
    `reviewed` TINYINT(1) NOT NULL DEFAULT 0 COMMENT 'A medically qualified person has checked the content',
    `reviewed_by` INT UNSIGNED NULL,
    `reviewed_at` DATETIME NULL,
    `archived_at` DATETIME NULL,
    `created_by` INT UNSIGNED NULL,
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY `uq_training_case_slug` (`slug`),
    FOREIGN KEY (`reviewed_by`) REFERENCES `users`(`id`) ON DELETE SET NULL,
    FOREIGN KEY (`created_by`) REFERENCES `users`(`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `mission_case_placements` (
    `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    `mission_id` INT UNSIGNED NOT NULL,
    `scenario_item_id` INT UNSIGNED NULL COMMENT 'The staged item; no foreign key',
    `dispatch_id` INT UNSIGNED NULL COMMENT 'The point order sent for it; NULL once that order is withdrawn (runs are kept)',
    `case_id` INT UNSIGNED NULL COMMENT 'The library case it came from; NULL if that was deleted',
    `title` VARCHAR(160) NOT NULL,
    `snapshot` MEDIUMTEXT NOT NULL COMMENT 'The case document as it was when staged',
    `audience` VARCHAR(10) NOT NULL DEFAULT 'all' COMMENT 'team|all',
    `team_id` INT UNSIGNED NULL,
    `briefing` VARCHAR(300) NULL,
    `draw_mode` ENUM('chosen','random') NOT NULL DEFAULT 'chosen',
    `spot_lat` DECIMAL(9,6) NULL COMMENT 'Where the victim is: a point order = the point, an area order = the hidden spot',
    `spot_lng` DECIMAL(9,6) NULL,
    `spot_hidden` TINYINT(1) NOT NULL DEFAULT 0 COMMENT '1 = an area order: the spot is never shown, only found',
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY `uq_case_placement_dispatch` (`dispatch_id`),
    INDEX `idx_case_placement_mission` (`mission_id`),
    FOREIGN KEY (`mission_id`) REFERENCES `missions`(`id`) ON DELETE CASCADE,
    FOREIGN KEY (`dispatch_id`) REFERENCES `mission_dispatch_points`(`id`) ON DELETE SET NULL,
    FOREIGN KEY (`case_id`) REFERENCES `training_cases`(`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `mission_case_runs` (
    `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    `placement_id` INT UNSIGNED NOT NULL,
    `user_id` INT UNSIGNED NOT NULL,
    `started_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `finished_at` DATETIME NULL,
    `score_points` SMALLINT UNSIGNED NOT NULL DEFAULT 0,
    `score_max` SMALLINT UNSIGNED NOT NULL DEFAULT 0,
    `current_step` VARCHAR(24) NULL,
    UNIQUE KEY `uq_case_run` (`placement_id`, `user_id`),
    FOREIGN KEY (`placement_id`) REFERENCES `mission_case_placements`(`id`) ON DELETE CASCADE,
    FOREIGN KEY (`user_id`) REFERENCES `users`(`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `mission_case_answers` (
    `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    `run_id` INT UNSIGNED NOT NULL,
    `step_id` VARCHAR(24) NOT NULL,
    `choice_id` VARCHAR(24) NOT NULL,
    `rating` ENUM('best','acceptable','harmful') NOT NULL,
    `answered_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `ms_taken` INT UNSIGNED NULL,
    UNIQUE KEY `uq_case_answer` (`run_id`, `step_id`),
    FOREIGN KEY (`run_id`) REFERENCES `mission_case_runs`(`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `mission_case_finds` (
    `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    `placement_id` INT UNSIGNED NOT NULL,
    `scope_key` VARCHAR(20) NOT NULL COMMENT 't<team_id>, or u<user_id> for a volunteer with no team',
    `found_by` INT UNSIGNED NULL,
    `found_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `lat` DECIMAL(9,6) NULL,
    `lng` DECIMAL(9,6) NULL,
    `accuracy_m` SMALLINT UNSIGNED NULL,
    UNIQUE KEY `uq_case_find` (`placement_id`, `scope_key`),
    FOREIGN KEY (`placement_id`) REFERENCES `mission_case_placements`(`id`) ON DELETE CASCADE,
    FOREIGN KEY (`found_by`) REFERENCES `users`(`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Οικονομικά (v3.510.0, migration 227)
CREATE TABLE IF NOT EXISTS `finance_accounts` (
    `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    `name` VARCHAR(100) NOT NULL,
    `kind` ENUM('CASH','BANK','CARD','OTHER') NOT NULL DEFAULT 'CASH',
    `iban` VARCHAR(34) NULL,
    `opening_balance` DECIMAL(12,2) NOT NULL DEFAULT 0.00,
    `opening_date` DATE NULL,
    `is_active` TINYINT(1) NOT NULL DEFAULT 1,
    `sort_order` INT NOT NULL DEFAULT 0,
    `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at` TIMESTAMP NULL DEFAULT NULL ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `finance_categories` (
    `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    `name` VARCHAR(100) NOT NULL,
    `direction` ENUM('IN','OUT') NOT NULL,
    `is_active` TINYINT(1) NOT NULL DEFAULT 1,
    `sort_order` INT NOT NULL DEFAULT 0,
    UNIQUE KEY `uq_finance_category` (`direction`, `name`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `finance_documents` (
    `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    `direction` ENUM('IN','OUT') NOT NULL,
    `doc_type` ENUM('INVOICE','RECEIPT','DONATION','DEPOSIT','OTHER') NOT NULL DEFAULT 'RECEIPT',
    `counterparty_name` VARCHAR(200) NOT NULL,
    `counterparty_vat` VARCHAR(9) NULL COMMENT 'ΑΦΜ, 9 digits',
    `doc_number` VARCHAR(50) NULL,
    `doc_date` DATE NOT NULL,
    `due_date` DATE NULL,
    `net_total` DECIMAL(12,2) NOT NULL DEFAULT 0.00,
    `vat_total` DECIMAL(12,2) NOT NULL DEFAULT 0.00,
    `gross_total` DECIMAL(12,2) NOT NULL DEFAULT 0.00,
    `category_id` INT UNSIGNED NULL,
    `mission_id` INT UNSIGNED NULL,
    `vehicle_id` INT UNSIGNED NULL,
    `notes` TEXT NULL,
    `file_original_name` VARCHAR(255) NULL,
    `file_stored_name` VARCHAR(255) NULL,
    `file_mime` VARCHAR(100) NULL,
    `scan_source` ENUM('MANUAL','AI') NOT NULL DEFAULT 'MANUAL',
    `scan_provider` VARCHAR(50) NULL,
    `reminder_stage` TINYINT UNSIGNED NOT NULL DEFAULT 0 COMMENT '0 none, 1 due in 7 days, 2 due today, 3 overdue',
    `created_by` INT UNSIGNED NULL,
    `updated_by` INT UNSIGNED NULL,
    `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at` TIMESTAMP NULL DEFAULT NULL ON UPDATE CURRENT_TIMESTAMP,
    INDEX `idx_fd_direction_date` (`direction`, `doc_date`),
    INDEX `idx_fd_due` (`due_date`),
    FOREIGN KEY (`category_id`) REFERENCES `finance_categories`(`id`) ON DELETE SET NULL,
    FOREIGN KEY (`mission_id`) REFERENCES `missions`(`id`) ON DELETE SET NULL,
    FOREIGN KEY (`vehicle_id`) REFERENCES `vehicles`(`id`) ON DELETE SET NULL,
    FOREIGN KEY (`created_by`) REFERENCES `users`(`id`) ON DELETE SET NULL,
    FOREIGN KEY (`updated_by`) REFERENCES `users`(`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `finance_document_vat` (
    `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    `document_id` INT UNSIGNED NOT NULL,
    `rate` DECIMAL(5,2) NOT NULL,
    `net` DECIMAL(12,2) NOT NULL DEFAULT 0.00,
    `vat` DECIMAL(12,2) NOT NULL DEFAULT 0.00,
    FOREIGN KEY (`document_id`) REFERENCES `finance_documents`(`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `finance_movements` (
    `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    `account_id` INT UNSIGNED NOT NULL,
    `direction` ENUM('IN','OUT') NOT NULL,
    `amount` DECIMAL(12,2) NOT NULL,
    `movement_date` DATE NOT NULL,
    `document_id` INT UNSIGNED NULL,
    `category_id` INT UNSIGNED NULL COMMENT 'Only for a movement with no document',
    `transfer_group` CHAR(16) NULL COMMENT 'Both halves of a transfer between accounts share it',
    `subscription_id` INT UNSIGNED NULL COMMENT 'volunteer_subscriptions.id; no FK: that table is not in schema.sql',
    `description` VARCHAR(255) NULL,
    `created_by` INT UNSIGNED NULL,
    `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at` TIMESTAMP NULL DEFAULT NULL ON UPDATE CURRENT_TIMESTAMP,
    INDEX `idx_fm_account_date` (`account_id`, `movement_date`),
    INDEX `idx_fm_date` (`movement_date`),
    INDEX `idx_fm_transfer` (`transfer_group`),
    UNIQUE KEY `uq_fm_subscription` (`subscription_id`),
    FOREIGN KEY (`account_id`) REFERENCES `finance_accounts`(`id`) ON DELETE RESTRICT,
    FOREIGN KEY (`document_id`) REFERENCES `finance_documents`(`id`) ON DELETE SET NULL,
    FOREIGN KEY (`category_id`) REFERENCES `finance_categories`(`id`) ON DELETE SET NULL,
    FOREIGN KEY (`created_by`) REFERENCES `users`(`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO `finance_accounts` (`name`, `kind`, `sort_order`) VALUES ('Ταμείο μετρητών', 'CASH', 1);

INSERT IGNORE INTO `finance_categories` (`name`, `direction`, `sort_order`) VALUES
('Καύσιμα', 'OUT', 1), ('Συντήρηση οχημάτων', 'OUT', 2), ('Ασφάλειες οχημάτων', 'OUT', 3), ('Εξοπλισμός', 'OUT', 4),
('Αναλώσιμα / Φαρμακείο', 'OUT', 5), ('Ενοίκιο', 'OUT', 6), ('Λογαριασμοί κοινής ωφέλειας', 'OUT', 7), ('Εκπαίδευση', 'OUT', 8),
('Λοιπά έξοδα', 'OUT', 9),
('Συνδρομές μελών', 'IN', 1), ('Δωρεές', 'IN', 2), ('Χορηγίες', 'IN', 3), ('Επιχορηγήσεις', 'IN', 4), ('Λοιπά έσοδα', 'IN', 5);


-- Footprint video (migration 240)
CREATE TABLE IF NOT EXISTS `footprint_state` (
    `user_id` INT UNSIGNED NOT NULL,
    `year` SMALLINT UNSIGNED NOT NULL,
    `popup_count` TINYINT UNSIGNED NOT NULL DEFAULT 0,
    `watched_at` DATETIME NULL,
    PRIMARY KEY (`user_id`, `year`),
    FOREIGN KEY (`user_id`) REFERENCES `users`(`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `footprint_shares` (
    `user_id` INT UNSIGNED NOT NULL,
    `year` SMALLINT UNSIGNED NOT NULL,
    `token` CHAR(32) NOT NULL,
    `data` MEDIUMTEXT NOT NULL,
    `image` MEDIUMBLOB NULL,
    `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`user_id`, `year`),
    UNIQUE KEY `uq_footprint_token` (`token`),
    FOREIGN KEY (`user_id`) REFERENCES `users`(`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

SET FOREIGN_KEY_CHECKS = 1;
