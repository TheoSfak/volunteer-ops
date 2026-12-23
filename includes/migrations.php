<?php
/**
 * VolunteerOps - Auto Migrations
 * Runs pending schema migrations automatically on each request.
 * Tracks applied migrations in the settings table (db_schema_version).
 * Safe to run multiple times — each migration checks before applying.
 */

if (!defined('VOLUNTEEROPS')) {
    die('Direct access not permitted');
}

/**
 * Run all pending migrations.
 * Add new migrations at the bottom of the $migrations array.
 */
if (!function_exists('runSchemaMigrations')) {
function runSchemaMigrations(): void {
    // Read current schema version (0 = fresh install, no migrations tracked yet)
    try {
        $currentVersion = (int) dbFetchValue(
            "SELECT setting_value FROM settings WHERE setting_key = 'db_schema_version'"
        );
    } catch (Exception $e) {
        // settings table may not exist yet (install in progress)
        return;
    }

    // ── Quick return if already up-to-date ───────────────────────────────────
    // IMPORTANT: Update DB_SCHEMA_VERSION in config.php whenever you add a new migration!
    // This prevents PHP from building ~180KB of closures on every page load.
    $LATEST_MIGRATION_VERSION = defined('DB_SCHEMA_VERSION') ? DB_SCHEMA_VERSION : 51;
    if ($currentVersion >= $LATEST_MIGRATION_VERSION) {
        return;
    }

    // ── Cooldown after migration failure ─────────────────────────────────────
    // If a migration failed recently, don't retry for 5 minutes to avoid
    // hammering the server on every request when a migration is stuck.
    try {
        $lastFailure = dbFetchValue(
            "SELECT setting_value FROM settings WHERE setting_key = 'migration_last_failure'"
        );
        if ($lastFailure && (time() - (int)$lastFailure) < 300) {
            return; // Wait 5 minutes before retrying
        }
    } catch (Exception $e) {
        // Ignore — settings table might not have this key yet
    }

    // ── Migration definitions ────────────────────────────────────────────────
    // Each entry: [version (int), description (str), callable]
    // The callable receives no arguments. Throw an exception on failure.
    $migrations = [

        [
            'version'     => 1,
            'description' => 'Add deleted_at + deleted_by to users (soft delete)',
            'up' => function () {
                // Check and add deleted_at
                $col = dbFetchOne(
                    "SELECT COLUMN_NAME FROM INFORMATION_SCHEMA.COLUMNS
                     WHERE TABLE_SCHEMA = DATABASE()
                       AND TABLE_NAME   = 'users'
                       AND COLUMN_NAME  = 'deleted_at'"
                );
                if (!$col) {
                    dbExecute("ALTER TABLE users ADD COLUMN deleted_at TIMESTAMP NULL DEFAULT NULL AFTER updated_at");
                }

                // Check and add deleted_by
                $col2 = dbFetchOne(
                    "SELECT COLUMN_NAME FROM INFORMATION_SCHEMA.COLUMNS
                     WHERE TABLE_SCHEMA = DATABASE()
                       AND TABLE_NAME   = 'users'
                       AND COLUMN_NAME  = 'deleted_by'"
                );
                if (!$col2) {
                    dbExecute("ALTER TABLE users ADD COLUMN deleted_by INT UNSIGNED NULL DEFAULT NULL AFTER deleted_at");
                }
            },
        ],

        // ── Add future migrations below this line ──────────────────────────

        [
            'version'     => 2,
            'description' => 'Create inventory booking triggers (trg_booking_insert, trg_booking_return)',
            'up' => function () {
                // Only run if inventory_bookings table exists
                $tableExists = dbFetchOne(
                    "SELECT TABLE_NAME FROM INFORMATION_SCHEMA.TABLES
                     WHERE TABLE_SCHEMA = DATABASE()
                       AND TABLE_NAME = 'inventory_bookings'"
                );
                if (!$tableExists) return;

                $pdo = db();

                // trg_booking_insert: mark item as booked on active booking insert
                // Uses WHERE ... AND NEW.status = 'active' instead of IF/BEGIN/END
                // so it works without DELIMITER in PDO
                $pdo->exec("DROP TRIGGER IF EXISTS `trg_booking_insert`");
                $pdo->exec("
                    CREATE TRIGGER `trg_booking_insert`
                    AFTER INSERT ON `inventory_bookings`
                    FOR EACH ROW
                      UPDATE `inventory_items`
                      SET `status`              = 'booked',
                          `booked_by_user_id`   = NEW.user_id,
                          `booked_by_name`      = NEW.volunteer_name,
                          `booking_date`        = NEW.created_at,
                          `expected_return_date`= NEW.expected_return_date
                      WHERE `id` = NEW.item_id
                        AND NEW.status = 'active'
                ");

                // trg_booking_return: mark item as available when booking returned/lost
                // Uses IF() function instead of IF/THEN/END IF to avoid BEGIN/END
                $pdo->exec("DROP TRIGGER IF EXISTS `trg_booking_return`");
                $pdo->exec("
                    CREATE TRIGGER `trg_booking_return`
                    AFTER UPDATE ON `inventory_bookings`
                    FOR EACH ROW
                      UPDATE `inventory_items`
                      SET `status`            = IF(NEW.status IN ('returned','lost') AND OLD.status NOT IN ('returned','lost'), 'available',   `status`),
                          `booked_by_user_id` = IF(NEW.status IN ('returned','lost') AND OLD.status NOT IN ('returned','lost'), NULL,          `booked_by_user_id`),
                          `booked_by_name`    = IF(NEW.status IN ('returned','lost') AND OLD.status NOT IN ('returned','lost'), NULL,          `booked_by_name`),
                          `booking_date`      = IF(NEW.status IN ('returned','lost') AND OLD.status NOT IN ('returned','lost'), NULL,          `booking_date`)
                      WHERE `id` = NEW.item_id
                ");
            },
        ],

        [
            'version'     => 3,
            'description' => 'Create newsletter tables + newsletter_unsubscribed column on users',
            'up' => function () {
                // 1. newsletters table
                $t = dbFetchOne("SELECT TABLE_NAME FROM INFORMATION_SCHEMA.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'newsletters'");
                if (!$t) {
                    dbExecute("CREATE TABLE `newsletters` (
                        `id`                INT UNSIGNED NOT NULL AUTO_INCREMENT,
                        `title`             VARCHAR(255) NOT NULL,
                        `subject`           VARCHAR(255) NOT NULL,
                        `body_html`         MEDIUMTEXT NOT NULL,
                        `status`            ENUM('draft','sending','sent','failed') NOT NULL DEFAULT 'draft',
                        `filter_roles`      JSON NULL COMMENT 'Array of roles to send to, NULL = all',
                        `filter_dept_id`    INT UNSIGNED NULL COMMENT 'Limit to one department, NULL = all',
                        `total_recipients`  INT UNSIGNED NOT NULL DEFAULT 0,
                        `sent_count`        INT UNSIGNED NOT NULL DEFAULT 0,
                        `failed_count`      INT UNSIGNED NOT NULL DEFAULT 0,
                        `created_by`        INT UNSIGNED NOT NULL,
                        `sent_at`           TIMESTAMP NULL DEFAULT NULL,
                        `created_at`        TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                        `updated_at`        TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                        PRIMARY KEY (`id`),
                        KEY `idx_newsletters_status` (`status`),
                        KEY `idx_newsletters_created_by` (`created_by`)
                    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
                }

                // 2. newsletter_sends table
                $t2 = dbFetchOne("SELECT TABLE_NAME FROM INFORMATION_SCHEMA.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'newsletter_sends'");
                if (!$t2) {
                    dbExecute("CREATE TABLE `newsletter_sends` (
                        `id`               INT UNSIGNED NOT NULL AUTO_INCREMENT,
                        `newsletter_id`    INT UNSIGNED NOT NULL,
                        `user_id`          INT UNSIGNED NULL,
                        `email`            VARCHAR(255) NOT NULL,
                        `name`             VARCHAR(255) NOT NULL DEFAULT '',
                        `status`           ENUM('pending','sent','failed') NOT NULL DEFAULT 'pending',
                        `error_msg`        TEXT NULL,
                        `sent_at`          TIMESTAMP NULL DEFAULT NULL,
                        PRIMARY KEY (`id`),
                        KEY `idx_ns_newsletter_id` (`newsletter_id`),
                        KEY `idx_ns_user_id` (`user_id`),
                        KEY `idx_ns_status` (`status`)
                    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
                }

                // 3. newsletter_unsubscribes table
                $t3 = dbFetchOne("SELECT TABLE_NAME FROM INFORMATION_SCHEMA.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'newsletter_unsubscribes'");
                if (!$t3) {
                    dbExecute("CREATE TABLE `newsletter_unsubscribes` (
                        `id`                  INT UNSIGNED NOT NULL AUTO_INCREMENT,
                        `user_id`             INT UNSIGNED NULL,
                        `email`               VARCHAR(255) NOT NULL,
                        `token`               VARCHAR(64) NOT NULL,
                        `newsletter_id`       INT UNSIGNED NULL COMMENT 'Campaign that triggered unsubscribe',
                        `unsubscribed_at`     TIMESTAMP NULL DEFAULT NULL,
                        `created_at`          TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                        PRIMARY KEY (`id`),
                        UNIQUE KEY `uq_nu_token` (`token`),
                        KEY `idx_nu_email` (`email`),
                        KEY `idx_nu_user_id` (`user_id`)
                    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
                }

                // 4. Add newsletter_unsubscribed column to users
                $col = dbFetchOne("SELECT COLUMN_NAME FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'users' AND COLUMN_NAME = 'newsletter_unsubscribed'");
                if (!$col) {
                    dbExecute("ALTER TABLE users ADD COLUMN `newsletter_unsubscribed` TINYINT(1) NOT NULL DEFAULT 0 AFTER `deleted_by`");
                }
            },
        ],

        [
            'version'     => 4,
            'description' => 'Rename completed_at to submitted_at in exam/quiz attempts; add profile_photo to users',
            'up' => function () {
                // 1. exam_attempts: completed_at -> submitted_at
                $col = dbFetchOne(
                    "SELECT COLUMN_NAME FROM INFORMATION_SCHEMA.COLUMNS
                     WHERE TABLE_SCHEMA = DATABASE()
                       AND TABLE_NAME   = 'exam_attempts'
                       AND COLUMN_NAME  = 'completed_at'"
                );
                if ($col) {
                    dbExecute("ALTER TABLE exam_attempts CHANGE COLUMN completed_at submitted_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP");
                }

                // 2. quiz_attempts: completed_at -> submitted_at
                $col2 = dbFetchOne(
                    "SELECT COLUMN_NAME FROM INFORMATION_SCHEMA.COLUMNS
                     WHERE TABLE_SCHEMA = DATABASE()
                       AND TABLE_NAME   = 'quiz_attempts'
                       AND COLUMN_NAME  = 'completed_at'"
                );
                if ($col2) {
                    dbExecute("ALTER TABLE quiz_attempts CHANGE COLUMN completed_at submitted_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP");
                }

                // 3. users: add profile_photo
                $col3 = dbFetchOne(
                    "SELECT COLUMN_NAME FROM INFORMATION_SCHEMA.COLUMNS
                     WHERE TABLE_SCHEMA = DATABASE()
                       AND TABLE_NAME   = 'users'
                       AND COLUMN_NAME  = 'profile_photo'"
                );
                if (!$col3) {
                    dbExecute("ALTER TABLE users ADD COLUMN profile_photo VARCHAR(255) NULL DEFAULT NULL AFTER phone");
                }
            },
        ],

        [
            'version'     => 5,
            'description' => 'Add cohort_year to users',
            'up' => function () {
                $col = dbFetchOne(
                    "SELECT COLUMN_NAME FROM INFORMATION_SCHEMA.COLUMNS
                     WHERE TABLE_SCHEMA = DATABASE()
                       AND TABLE_NAME   = 'users'
                       AND COLUMN_NAME  = 'cohort_year'"
                );
                if (!$col) {
                    dbExecute("ALTER TABLE users ADD COLUMN cohort_year SMALLINT NULL DEFAULT NULL AFTER profile_photo");
                }
            },
        ],

        [
            'version'     => 6,
            'description' => 'Create skill_categories table and migrate existing categories',
            'up' => function () {
                // Create skill_categories table
                $tbl = dbFetchOne(
                    "SELECT TABLE_NAME FROM INFORMATION_SCHEMA.TABLES
                     WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'skill_categories'"
                );
                if (!$tbl) {
                    dbExecute("CREATE TABLE skill_categories (
                        id   INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                        name VARCHAR(100) NOT NULL UNIQUE,
                        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
                    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
                }
                // Migrate existing distinct category names from skills table
                $existing = dbFetchAll(
                    "SELECT DISTINCT category FROM skills WHERE category IS NOT NULL AND category != ''"
                );
                foreach ($existing as $row) {
                    dbExecute(
                        "INSERT IGNORE INTO skill_categories (name) VALUES (?)",
                        [$row['category']]
                    );
                }
            },
        ],

        [
            'version'     => 7,
            'description' => 'Revert submitted_at rename back to completed_at (nullable) on quiz_attempts and exam_attempts',
            'up' => function () {
                // quiz_attempts: submitted_at -> completed_at TIMESTAMP NULL
                $col = dbFetchOne(
                    "SELECT COLUMN_NAME FROM INFORMATION_SCHEMA.COLUMNS
                     WHERE TABLE_SCHEMA = DATABASE()
                       AND TABLE_NAME   = 'quiz_attempts'
                       AND COLUMN_NAME  = 'submitted_at'"
                );
                if ($col) {
                    dbExecute("ALTER TABLE quiz_attempts CHANGE COLUMN submitted_at completed_at TIMESTAMP NULL DEFAULT NULL");
                }
                // exam_attempts: submitted_at -> completed_at TIMESTAMP NULL
                $col2 = dbFetchOne(
                    "SELECT COLUMN_NAME FROM INFORMATION_SCHEMA.COLUMNS
                     WHERE TABLE_SCHEMA = DATABASE()
                       AND TABLE_NAME   = 'exam_attempts'
                       AND COLUMN_NAME  = 'submitted_at'"
                );
                if ($col2) {
                    dbExecute("ALTER TABLE exam_attempts CHANGE COLUMN submitted_at completed_at TIMESTAMP NULL DEFAULT NULL");
                }
            },
        ],

        [
            'version'     => 8,
            'description' => 'Insert admin_added_volunteer and points_earned email templates and notification settings',
            'up' => function () {
                // admin_added_volunteer email template
                $existing = dbFetchOne("SELECT id FROM email_templates WHERE code = 'admin_added_volunteer'");
                if (!$existing) {
                    $bodyHtml  = '<div style="font-family: Arial, sans-serif; max-width: 600px; margin: 0 auto;">';
                    $bodyHtml .= '<div style="background: #2c3e50; color: white; padding: 20px; text-align: center;">';
                    $bodyHtml .= '<h1>&#128203; Τοποθέτηση σε Βάρδια</h1>';
                    $bodyHtml .= '</div>';
                    $bodyHtml .= '<div style="padding: 30px; background: #fff;">';
                    $bodyHtml .= '<h2>Γεια σας {{user_name}},</h2>';
                    $bodyHtml .= '<p>Ο διαχειριστής σας τοποθέτησε απευθείας στην παρακάτω βάρδια:</p>';
                    $bodyHtml .= '<div style="background: #f8f9fa; padding: 20px; border-radius: 8px; margin: 20px 0; border-left: 4px solid #2c3e50;">';
                    $bodyHtml .= '<p><strong>Αποστολή:</strong> {{mission_title}}</p>';
                    $bodyHtml .= '<p><strong>Ημερομηνία:</strong> {{shift_date}}</p>';
                    $bodyHtml .= '<p><strong>Ώρα:</strong> {{shift_time}}</p>';
                    $bodyHtml .= '<p><strong>Τοποθεσία:</strong> {{location}}</p>';
                    $bodyHtml .= '</div>';
                    $bodyHtml .= '{{#admin_notes}}<div style="background: #fff3cd; padding: 15px; border-radius: 8px; margin: 15px 0;">';
                    $bodyHtml .= '<p><strong>Σημείωση διαχειριστή:</strong> {{admin_notes}}</p>';
                    $bodyHtml .= '</div>{{/admin_notes}}';
                    $bodyHtml .= '<p>Παρακαλούμε να είστε στην τοποθεσία έγκαιρα.</p>';
                    $bodyHtml .= '<p style="text-align: center; margin-top: 30px;">';
                    $bodyHtml .= '<a href="{{login_url}}" style="background: #2c3e50; color: white; padding: 12px 30px; text-decoration: none; border-radius: 5px;">Σύνδεση στην Πλατφόρμα</a>';
                    $bodyHtml .= '</p>';
                    $bodyHtml .= '</div>';
                    $bodyHtml .= '<div style="padding: 15px; background: #f8f9fa; text-align: center; font-size: 12px; color: #666;">';
                    $bodyHtml .= '{{app_name}} - Σύστημα Διαχείρισης Εθελοντών';
                    $bodyHtml .= '</div>';
                    $bodyHtml .= '</div>';

                    dbInsert(
                        "INSERT INTO email_templates (code, name, subject, body_html, description, available_variables)
                         VALUES (?, ?, ?, ?, ?, ?)",
                        [
                            'admin_added_volunteer',
                            'Προσθήκη από Διαχειριστή',
                            'Ο διαχειριστής σας τοποθέτησε απευθείας σε βάρδια',
                            $bodyHtml,
                            'Αποστέλλεται στον εθελοντή όταν ο διαχειριστής τον προσθέτει απευθείας σε βάρδια',
                            '{{app_name}}, {{user_name}}, {{mission_title}}, {{shift_date}}, {{shift_time}}, {{location}}, {{admin_notes}}, {{login_url}}',
                        ]
                    );
                }

                // points_earned email template
                $existing2 = dbFetchOne("SELECT id FROM email_templates WHERE code = 'points_earned'");
                if (!$existing2) {
                    $bodyHtml2  = '<div style="font-family: Arial, sans-serif; max-width: 600px; margin: 0 auto;">';
                    $bodyHtml2 .= '<div style="background: #27ae60; color: white; padding: 20px; text-align: center;">';
                    $bodyHtml2 .= '<h1>&#127881; Συγχαρητήρια!</h1>';
                    $bodyHtml2 .= '</div>';
                    $bodyHtml2 .= '<div style="padding: 30px; background: #fff;">';
                    $bodyHtml2 .= '<h2>Γεια σας {{user_name}},</h2>';
                    $bodyHtml2 .= '<p style="font-size: 24px; text-align: center; color: #27ae60;"><strong>+{{points}} πόντοι</strong></p>';
                    $bodyHtml2 .= '<div style="background: #f8f9fa; padding: 20px; border-radius: 8px; margin: 20px 0;">';
                    $bodyHtml2 .= '<p><strong>Βάρδια:</strong> {{shift_date}}</p>';
                    $bodyHtml2 .= '<p><strong>Αποστολή:</strong> {{mission_title}}</p>';
                    $bodyHtml2 .= '</div>';
                    $bodyHtml2 .= '<p>Συνολικοί πόντοι: <strong>{{total_points}}</strong></p>';
                    $bodyHtml2 .= '</div>';
                    $bodyHtml2 .= '<div style="padding: 15px; background: #f8f9fa; text-align: center; font-size: 12px; color: #666;">';
                    $bodyHtml2 .= '{{app_name}}';
                    $bodyHtml2 .= '</div>';
                    $bodyHtml2 .= '</div>';

                    dbInsert(
                        "INSERT INTO email_templates (code, name, subject, body_html, description, available_variables)
                         VALUES (?, ?, ?, ?, ?, ?)",
                        [
                            'points_earned',
                            'Κέρδος Πόντων',
                            'Κερδίσατε {{points}} πόντους!',
                            $bodyHtml2,
                            'Αποστέλλεται όταν ο εθελοντής κερδίζει πόντους',
                            '{{app_name}}, {{user_name}}, {{points}}, {{mission_title}}, {{shift_date}}, {{total_points}}',
                        ]
                    );
                }

                // admin_added_volunteer notification setting
                $ns1 = dbFetchOne("SELECT id FROM notification_settings WHERE code = 'admin_added_volunteer'");
                if (!$ns1) {
                    $tmplId = dbFetchValue("SELECT id FROM email_templates WHERE code = 'admin_added_volunteer'");
                    dbInsert(
                        "INSERT INTO notification_settings (code, name, description, email_enabled, email_template_id)
                         VALUES (?, ?, ?, 1, ?)",
                        [
                            'admin_added_volunteer',
                            'Προσθήκη από Διαχειριστή',
                            'Όταν ο διαχειριστής προσθέτει εθελοντή απευθείας σε βάρδια',
                            $tmplId,
                        ]
                    );
                }

                // points_earned notification setting
                $ns2 = dbFetchOne("SELECT id FROM notification_settings WHERE code = 'points_earned'");
                if (!$ns2) {
                    $tmplId2 = dbFetchValue("SELECT id FROM email_templates WHERE code = 'points_earned'");
                    dbInsert(
                        "INSERT INTO notification_settings (code, name, description, email_enabled, email_template_id)
                         VALUES (?, ?, ?, 0, ?)",
                        [
                            'points_earned',
                            'Κέρδος Πόντων',
                            'Όταν ο εθελοντής κερδίζει πόντους',
                            $tmplId2,
                        ]
                    );
                }
            },
        ],

        [
            'version'     => 9,
            'description' => 'Beautify all email templates with modern responsive design + enable points_earned email',
            'up' => function () {
                // ── Shared builder helpers (anonymous fns, safe for repeated migration runs) ──

                $outer = function (string $h, string $b, string $f) : string {
                    return '<div style="background:#eef2f7;padding:28px 0 40px;font-family:Helvetica Neue,Arial,sans-serif;">'
                         . '<div style="max-width:600px;margin:0 auto;">'
                         . $h . $b . $f
                         . '</div></div>';
                };

                $hdr = function (string $c, string $icon, string $title) : string {
                    return '<div style="background:' . $c . ';padding:30px 40px 26px;border-radius:12px 12px 0 0;text-align:center;">'
                         . '<p style="color:rgba(255,255,255,0.7);font-size:11px;letter-spacing:2px;text-transform:uppercase;margin:0 0 8px;">{{app_name}}</p>'
                         . '<div style="font-size:36px;line-height:1;margin:0 0 8px;">' . $icon . '</div>'
                         . '<h1 style="color:#fff;margin:0;font-size:23px;font-weight:700;line-height:1.3;">' . $title . '</h1>'
                         . '</div>';
                };

                $bdy = function (string $inner) : string {
                    return '<div style="background:#fff;padding:36px 40px 40px;border-radius:0 0 12px 12px;box-shadow:0 4px 20px rgba(0,0,0,0.07);">'
                         . $inner . '</div>';
                };

                $ftr = function () : string {
                    return '<div style="text-align:center;padding:18px 0 0;color:#9ca3af;font-size:12px;line-height:1.9;">'
                         . '<p style="margin:0;"><strong style="color:#6b7280;">{{app_name}}</strong> &bull; Σύστημα Διαχείρισης Εθελοντών</p>'
                         . '<p style="margin:0;">Αυτό το μήνυμα στάλθηκε αυτόματα από το σύστημα.</p>'
                         . '</div>';
                };

                $card = function (string $c, array $rows) : string {
                    $html = '<div style="background:#f9fafb;border-left:4px solid ' . $c . ';padding:2px 20px;border-radius:0 8px 8px 0;margin:20px 0;">';
                    foreach ($rows as [$l, $v]) {
                        $html .= '<div style="padding:7px 0;font-size:14px;border-bottom:1px solid #f3f4f6;">'
                               . '<span style="color:#9ca3af;display:inline-block;min-width:130px;">' . $l . '</span>'
                               . '<span style="color:#111827;font-weight:600;">' . $v . '</span></div>';
                    }
                    return $html . '</div>';
                };

                $btn = function (string $url, string $lbl, string $c) : string {
                    return '<div style="text-align:center;margin:28px 0 4px;">'
                         . '<a href="' . $url . '" style="background:' . $c . ';color:#ffffff;text-decoration:none;'
                         . 'padding:13px 38px;border-radius:8px;font-size:15px;font-weight:700;display:inline-block;letter-spacing:0.3px;">'
                         . $lbl . '</a></div>';
                };

                $greet = function () : string {
                    return '<h2 style="color:#1f2937;font-size:18px;font-weight:700;margin:0 0 14px;">Γεια σας {{user_name}},</h2>';
                };

                $p = function (string $txt) : string {
                    return '<p style="color:#4b5563;line-height:1.65;font-size:15px;margin:0 0 14px;">' . $txt . '</p>';
                };

                // ── WELCOME ──────────────────────────────────────────────────────────────
                $inner = $greet()
                    . $p('Ευχαριστούμε που εγγραφήκατε στην πλατφόρμα εθελοντισμού <strong>{{app_name}}</strong>. Είστε πλέον μέλος της ομάδας μας!')
                    . '<div style="background:#eff6ff;border-left:4px solid #2563eb;padding:14px 20px;border-radius:0 8px 8px 0;margin:20px 0;">'
                    . '<p style="color:#1e40af;font-weight:700;font-size:14px;margin:0 0 8px;">Τι μπορείτε να κάνετε:</p>'
                    . '<div style="font-size:14px;color:#374151;line-height:1.9;">'
                    . '<div>&#10003;&nbsp; Δείτε τις διαθέσιμες αποστολές</div>'
                    . '<div>&#10003;&nbsp; Δηλώσετε συμμετοχή σε βάρδιες</div>'
                    . '<div>&#10003;&nbsp; Κερδίσετε πόντους και επιτεύγματα</div>'
                    . '</div></div>'
                    . $btn('{{login_url}}', 'Σύνδεση στην Πλατφόρμα', '#2563eb');
                $html = $outer($hdr('#2563eb', '&#127881;', 'Καλώς ήρθατε!'), $bdy($inner), $ftr());
                dbExecute("UPDATE email_templates SET body_html = ?, subject = 'Καλώς ήρθατε στο {{app_name}}!' WHERE code = 'welcome'", [$html]);

                // ── PARTICIPATION APPROVED ────────────────────────────────────────────────
                $inner = $greet()
                    . $p('Χαρούμαστε να σας ενημερώσουμε ότι η αίτηση συμμετοχής σας <strong>εγκρίθηκε</strong>! Σας περιμένουμε στη βάρδια!')
                    . $card('#16a34a', [
                        ['Αποστολή:', '{{mission_title}}'],
                        ['Ημερομηνία:', '{{shift_date}}'],
                        ['Ώρα:', '{{shift_time}}'],
                        ['Τοποθεσία:', '{{location}}'],
                    ])
                    . $p('Παρακαλούμε να είστε στην τοποθεσία έγκαιρα. Σε περίπτωση αδυναμίας, ενημερώστε μας το συντομότερο.')
                    . $btn('{{login_url}}', 'Δείτε τις Λεπτομέρειες', '#16a34a');
                $html = $outer($hdr('#16a34a', '&#10003;', 'Η Συμμετοχή σας Εγκρίθηκε!'), $bdy($inner), $ftr());
                dbExecute("UPDATE email_templates SET body_html = ?, subject = 'Εγκρίθηκε η συμμετοχή σας - {{mission_title}}' WHERE code = 'participation_approved'", [$html]);

                // ── PARTICIPATION REJECTED ────────────────────────────────────────────────
                $inner = $greet()
                    . $p('Δυστυχώς, η αίτηση συμμετοχής σας <strong>δεν εγκρίθηκε</strong> αυτή τη φορά.')
                    . $card('#dc2626', [
                        ['Αποστολή:', '{{mission_title}}'],
                        ['Βάρδια:', '{{shift_date}}'],
                    ])
                    . $p('Ελπίζουμε να σας δούμε στην επόμενη ευκαιρία! Μπορείτε να δηλώσετε συμμετοχή σε άλλες διαθέσιμες βάρδιες.')
                    . $btn('{{login_url}}', 'Δείτε Άλλες Βάρδιες', '#dc2626');
                $html = $outer($hdr('#dc2626', '&#9888;', 'Ενημέρωση Αίτησης Συμμετοχής'), $bdy($inner), $ftr());
                dbExecute("UPDATE email_templates SET body_html = ?, subject = 'Ενημέρωση αίτησης συμμετοχής - {{mission_title}}' WHERE code = 'participation_rejected'", [$html]);

                // ── SHIFT REMINDER ────────────────────────────────────────────────────────
                $inner = $greet()
                    . $p('Σας υπενθυμίζουμε ότι <strong>αύριο</strong> έχετε μια προγραμματισμένη βάρδια. Είστε έτοιμοι;')
                    . $card('#d97706', [
                        ['Αποστολή:', '{{mission_title}}'],
                        ['Ημερομηνία:', '{{shift_date}}'],
                        ['Ώρα:', '{{shift_time}}'],
                        ['Τοποθεσία:', '{{location}}'],
                    ])
                    . $p('Σε περίπτωση αδυναμίας, παρακαλούμε ενημερώστε μας το συντομότερο δυνατό.')
                    . $btn('{{login_url}}', 'Δείτε τη Βάρδια', '#d97706');
                $html = $outer($hdr('#d97706', '&#9200;', 'Υπενθύμιση Αυριανής Βάρδιας'), $bdy($inner), $ftr());
                dbExecute("UPDATE email_templates SET body_html = ?, subject = 'Υπενθύμιση: Αύριο έχετε βάρδια - {{mission_title}}' WHERE code = 'shift_reminder'", [$html]);

                // ── NEW MISSION ───────────────────────────────────────────────────────────
                $inner = '<h2 style="color:#1f2937;font-size:20px;font-weight:700;margin:0 0 12px;">{{mission_title}}</h2>'
                    . $p('{{mission_description}}')
                    . $card('#7c3aed', [
                        ['Τοποθεσία:', '{{location}}'],
                        ['Έναρξη:', '{{start_date}}'],
                        ['Λήξη:', '{{end_date}}'],
                    ])
                    . $p('Βιαστείτε — οι θέσεις είναι περιορισμένες! Δηλώστε συμμετοχή σήμερα.')
                    . $btn('{{mission_url}}', 'Δηλώστε Συμμετοχή', '#7c3aed');
                $html = $outer($hdr('#7c3aed', '&#128640;', 'Νέα Αποστολή Διαθέσιμη!'), $bdy($inner), $ftr());
                dbExecute("UPDATE email_templates SET body_html = ?, subject = 'Νέα αποστολή: {{mission_title}}' WHERE code = 'new_mission'", [$html]);

                // ── MISSION CANCELED ──────────────────────────────────────────────────────
                $inner = $greet()
                    . $p('Σας ενημερώνουμε ότι η παρακάτω αποστολή <strong>ακυρώθηκε</strong>.')
                    . $card('#dc2626', [
                        ['Αποστολή:', '{{mission_title}}'],
                    ])
                    . $p('Ζητούμε συγγνώμη για την αναστάτωση. Ελπίζουμε να σας δούμε σε μελλοντικές αποστολές!')
                    . $btn('{{login_url}}', 'Δείτε Άλλες Αποστολές', '#dc2626');
                $html = $outer($hdr('#dc2626', '&#9888;', 'Ακύρωση Αποστολής'), $bdy($inner), $ftr());
                dbExecute("UPDATE email_templates SET body_html = ?, subject = 'Ακυρώθηκε η αποστολή: {{mission_title}}' WHERE code = 'mission_canceled'", [$html]);

                // ── SHIFT CANCELED ────────────────────────────────────────────────────────
                $inner = $greet()
                    . $p('Σας ενημερώνουμε ότι η βάρδια στην οποία είχατε δηλώσει συμμετοχή <strong>ακυρώθηκε</strong>.')
                    . $card('#dc2626', [
                        ['Αποστολή:', '{{mission_title}}'],
                        ['Βάρδια:', '{{shift_date}}'],
                        ['Ώρα:', '{{shift_time}}'],
                    ])
                    . $p('Ζητούμε συγγνώμη για την αναστάτωση. Μπορείτε να δηλώσετε συμμετοχή σε άλλες διαθέσιμες βάρδιες.')
                    . $btn('{{login_url}}', 'Δείτε Άλλες Βάρδιες', '#dc2626');
                $html = $outer($hdr('#dc2626', '&#9888;', 'Ακύρωση Βάρδιας'), $bdy($inner), $ftr());
                dbExecute("UPDATE email_templates SET body_html = ?, subject = 'Ακυρώθηκε η βάρδια - {{mission_title}} ({{shift_date}})' WHERE code = 'shift_canceled'", [$html]);

                // ── POINTS EARNED ─────────────────────────────────────────────────────────
                $inner = $greet()
                    . $p('Συγχαρητήρια! Ολοκληρώσατε μια βάρδια και κερδίσατε πόντους!')
                    . '<div style="background:#fefce8;border-left:4px solid #d97706;padding:16px 20px;border-radius:0 8px 8px 0;margin:20px 0;text-align:center;">'
                    . '<div style="font-size:38px;margin:0 0 6px;">&#127942;</div>'
                    . '<div style="font-size:42px;font-weight:800;color:#d97706;line-height:1;">+{{points}}</div>'
                    . '<div style="font-size:13px;color:#92400e;margin:6px 0 0;letter-spacing:0.5px;text-transform:uppercase;">πόντοι κερδήθηκαν</div>'
                    . '</div>'
                    . $card('#d97706', [
                        ['Αποστολή:', '{{mission_title}}'],
                        ['Βάρδια:', '{{shift_date}}'],
                        ['Σύνολο πόντων:', '{{total_points}}'],
                    ])
                    . $btn('{{login_url}}', 'Δείτε τους Πόντους σας', '#d97706');
                $html = $outer($hdr('#d97706', '&#9733;', 'Κερδίσατε Πόντους!'), $bdy($inner), $ftr());
                dbExecute("UPDATE email_templates SET body_html = ?, subject = 'Κερδίσατε {{points}} πόντους!' WHERE code = 'points_earned'", [$html]);

                // ── ADMIN ADDED VOLUNTEER ─────────────────────────────────────────────────
                $inner = $greet()
                    . $p('Ο διαχειριστής σας τοποθέτησε <strong>απευθείας</strong> στην παρακάτω βάρδια:')
                    . $card('#1e3a5f', [
                        ['Αποστολή:', '{{mission_title}}'],
                        ['Ημερομηνία:', '{{shift_date}}'],
                        ['Ώρα:', '{{shift_time}}'],
                        ['Τοποθεσία:', '{{location}}'],
                    ])
                    . '{{#admin_notes}}<div style="background:#fef3c7;border-left:4px solid #f59e0b;padding:12px 16px;border-radius:0 8px 8px 0;margin:14px 0;font-size:14px;">'
                    . '<strong style="color:#92400e;">Σημείωση διαχειριστή:</strong> '
                    . '<span style="color:#78350f;">{{admin_notes}}</span>'
                    . '</div>{{/admin_notes}}'
                    . $p('Παρακαλούμε να είστε στην τοποθεσία έγκαιρα.')
                    . $btn('{{login_url}}', 'Σύνδεση στην Πλατφόρμα', '#1e3a5f');
                $html = $outer($hdr('#1e3a5f', '&#128203;', 'Τοποθέτηση σε Βάρδια'), $bdy($inner), $ftr());
                dbExecute("UPDATE email_templates SET body_html = ?, subject = 'Τοποθετηθήκατε σε βάρδια - {{mission_title}}' WHERE code = 'admin_added_volunteer'", [$html]);

                // ── Enable points_earned email ────────────────────────────────────────────
                dbExecute("UPDATE notification_settings SET email_enabled = 1 WHERE code = 'points_earned'");
            },
        ],

        [
            'version'     => 10,
            'description' => 'Add {{logo_html}} to all email template headers',
            'up' => function () {
                // ── Shared builder helpers (same as v9 but $hdr includes {{logo_html}}) ──

                $outer = function (string $h, string $b, string $f) : string {
                    return '<div style="background:#eef2f7;padding:28px 0 40px;font-family:Helvetica Neue,Arial,sans-serif;">'
                         . '<div style="max-width:600px;margin:0 auto;">'
                         . $h . $b . $f
                         . '</div></div>';
                };

                // Header now includes {{logo_html}} before the icon/title
                $hdr = function (string $c, string $icon, string $title) : string {
                    return '<div style="background:' . $c . ';padding:30px 40px 26px;border-radius:12px 12px 0 0;text-align:center;">'
                         . '{{logo_html}}'
                         . '<p style="color:rgba(255,255,255,0.7);font-size:11px;letter-spacing:2px;text-transform:uppercase;margin:0 0 8px;">{{app_name}}</p>'
                         . '<div style="font-size:36px;line-height:1;margin:0 0 8px;">' . $icon . '</div>'
                         . '<h1 style="color:#fff;margin:0;font-size:23px;font-weight:700;line-height:1.3;">' . $title . '</h1>'
                         . '</div>';
                };

                $bdy = function (string $inner) : string {
                    return '<div style="background:#fff;padding:36px 40px 40px;border-radius:0 0 12px 12px;box-shadow:0 4px 20px rgba(0,0,0,0.07);">'
                         . $inner . '</div>';
                };

                $ftr = function () : string {
                    return '<div style="text-align:center;padding:18px 0 0;color:#9ca3af;font-size:12px;line-height:1.9;">'
                         . '<p style="margin:0;"><strong style="color:#6b7280;">{{app_name}}</strong> &bull; Σύστημα Διαχείρισης Εθελοντών</p>'
                         . '<p style="margin:0;">Αυτό το μήνυμα στάλθηκε αυτόματα από το σύστημα.</p>'
                         . '</div>';
                };

                $card = function (string $c, array $rows) : string {
                    $html = '<div style="background:#f9fafb;border-left:4px solid ' . $c . ';padding:2px 20px;border-radius:0 8px 8px 0;margin:20px 0;">';
                    foreach ($rows as [$l, $v]) {
                        $html .= '<div style="padding:7px 0;font-size:14px;border-bottom:1px solid #f3f4f6;">'
                               . '<span style="color:#9ca3af;display:inline-block;min-width:130px;">' . $l . '</span>'
                               . '<span style="color:#111827;font-weight:600;">' . $v . '</span></div>';
                    }
                    return $html . '</div>';
                };

                $btn = function (string $url, string $lbl, string $c) : string {
                    return '<div style="text-align:center;margin:28px 0 4px;">'
                         . '<a href="' . $url . '" style="background:' . $c . ';color:#ffffff;text-decoration:none;'
                         . 'padding:13px 38px;border-radius:8px;font-size:15px;font-weight:700;display:inline-block;letter-spacing:0.3px;">'
                         . $lbl . '</a></div>';
                };

                $greet = function () : string {
                    return '<h2 style="color:#1f2937;font-size:18px;font-weight:700;margin:0 0 14px;">Γεια σας {{user_name}},</h2>';
                };

                $p = function (string $txt) : string {
                    return '<p style="color:#4b5563;line-height:1.65;font-size:15px;margin:0 0 14px;">' . $txt . '</p>';
                };

                // ── WELCOME ──────────────────────────────────────────────────────────────
                $inner = $greet()
                    . $p('Ευχαριστούμε που εγγραφήκατε στην πλατφόρμα εθελοντισμού <strong>{{app_name}}</strong>. Είστε πλέον μέλος της ομάδας μας!')
                    . '<div style="background:#eff6ff;border-left:4px solid #2563eb;padding:14px 20px;border-radius:0 8px 8px 0;margin:20px 0;">'
                    . '<p style="color:#1e40af;font-weight:700;font-size:14px;margin:0 0 8px;">Τι μπορείτε να κάνετε:</p>'
                    . '<div style="font-size:14px;color:#374151;line-height:1.9;">'
                    . '<div>&#10003;&nbsp; Δείτε τις διαθέσιμες αποστολές</div>'
                    . '<div>&#10003;&nbsp; Δηλώσετε συμμετοχή σε βάρδιες</div>'
                    . '<div>&#10003;&nbsp; Κερδίσετε πόντους και επιτεύγματα</div>'
                    . '</div></div>'
                    . $btn('{{login_url}}', 'Σύνδεση στην Πλατφόρμα', '#2563eb');
                $html = $outer($hdr('#2563eb', '&#127881;', 'Καλώς ήρθατε!'), $bdy($inner), $ftr());
                dbExecute("UPDATE email_templates SET body_html = ? WHERE code = 'welcome'", [$html]);

                // ── PARTICIPATION APPROVED ────────────────────────────────────────────────
                $inner = $greet()
                    . $p('Χαρούμαστε να σας ενημερώσουμε ότι η αίτηση συμμετοχής σας <strong>εγκρίθηκε</strong>! Σας περιμένουμε στη βάρδια!')
                    . $card('#16a34a', [
                        ['Αποστολή:', '{{mission_title}}'],
                        ['Ημερομηνία:', '{{shift_date}}'],
                        ['Ώρα:', '{{shift_time}}'],
                        ['Τοποθεσία:', '{{location}}'],
                    ])
                    . $p('Παρακαλούμε να είστε στην τοποθεσία έγκαιρα. Σε περίπτωση αδυναμίας, ενημερώστε μας το συντομότερο.')
                    . $btn('{{login_url}}', 'Δείτε τις Λεπτομέρειες', '#16a34a');
                $html = $outer($hdr('#16a34a', '&#10003;', 'Η Συμμετοχή σας Εγκρίθηκε!'), $bdy($inner), $ftr());
                dbExecute("UPDATE email_templates SET body_html = ? WHERE code = 'participation_approved'", [$html]);

                // ── PARTICIPATION REJECTED ────────────────────────────────────────────────
                $inner = $greet()
                    . $p('Δυστυχώς, η αίτηση συμμετοχής σας <strong>δεν εγκρίθηκε</strong> αυτή τη φορά.')
                    . $card('#dc2626', [
                        ['Αποστολή:', '{{mission_title}}'],
                        ['Βάρδια:', '{{shift_date}}'],
                    ])
                    . $p('Ελπίζουμε να σας δούμε στην επόμενη ευκαιρία! Μπορείτε να δηλώσετε συμμετοχή σε άλλες διαθέσιμες βάρδιες.')
                    . $btn('{{login_url}}', 'Δείτε Άλλες Βάρδιες', '#dc2626');
                $html = $outer($hdr('#dc2626', '&#9888;', 'Ενημέρωση Αίτησης Συμμετοχής'), $bdy($inner), $ftr());
                dbExecute("UPDATE email_templates SET body_html = ? WHERE code = 'participation_rejected'", [$html]);

                // ── SHIFT REMINDER ────────────────────────────────────────────────────────
                $inner = $greet()
                    . $p('Σας υπενθυμίζουμε ότι <strong>αύριο</strong> έχετε μια προγραμματισμένη βάρδια. Είστε έτοιμοι;')
                    . $card('#d97706', [
                        ['Αποστολή:', '{{mission_title}}'],
                        ['Ημερομηνία:', '{{shift_date}}'],
                        ['Ώρα:', '{{shift_time}}'],
                        ['Τοποθεσία:', '{{location}}'],
                    ])
                    . $p('Σε περίπτωση αδυναμίας, παρακαλούμε ενημερώστε μας το συντομότερο δυνατό.')
                    . $btn('{{login_url}}', 'Δείτε τη Βάρδια', '#d97706');
                $html = $outer($hdr('#d97706', '&#9200;', 'Υπενθύμιση Αυριανής Βάρδιας'), $bdy($inner), $ftr());
                dbExecute("UPDATE email_templates SET body_html = ? WHERE code = 'shift_reminder'", [$html]);

                // ── NEW MISSION ───────────────────────────────────────────────────────────
                $inner = '<h2 style="color:#1f2937;font-size:20px;font-weight:700;margin:0 0 12px;">{{mission_title}}</h2>'
                    . $p('{{mission_description}}')
                    . $card('#7c3aed', [
                        ['Τοποθεσία:', '{{location}}'],
                        ['Έναρξη:', '{{start_date}}'],
                        ['Λήξη:', '{{end_date}}'],
                    ])
                    . $p('Βιαστείτε — οι θέσεις είναι περιορισμένες! Δηλώστε συμμετοχή σήμερα.')
                    . $btn('{{mission_url}}', 'Δηλώστε Συμμετοχή', '#7c3aed');
                $html = $outer($hdr('#7c3aed', '&#128640;', 'Νέα Αποστολή Διαθέσιμη!'), $bdy($inner), $ftr());
                dbExecute("UPDATE email_templates SET body_html = ? WHERE code = 'new_mission'", [$html]);

                // ── MISSION CANCELED ──────────────────────────────────────────────────────
                $inner = $greet()
                    . $p('Σας ενημερώνουμε ότι η παρακάτω αποστολή <strong>ακυρώθηκε</strong>.')
                    . $card('#dc2626', [
                        ['Αποστολή:', '{{mission_title}}'],
                    ])
                    . $p('Ζητούμε συγγνώμη για την αναστάτωση. Ελπίζουμε να σας δούμε σε μελλοντικές αποστολές!')
                    . $btn('{{login_url}}', 'Δείτε Άλλες Αποστολές', '#dc2626');
                $html = $outer($hdr('#dc2626', '&#9888;', 'Ακύρωση Αποστολής'), $bdy($inner), $ftr());
                dbExecute("UPDATE email_templates SET body_html = ? WHERE code = 'mission_canceled'", [$html]);

                // ── SHIFT CANCELED ────────────────────────────────────────────────────────
                $inner = $greet()
                    . $p('Σας ενημερώνουμε ότι η βάρδια στην οποία είχατε δηλώσει συμμετοχή <strong>ακυρώθηκε</strong>.')
                    . $card('#dc2626', [
                        ['Αποστολή:', '{{mission_title}}'],
                        ['Βάρδια:', '{{shift_date}}'],
                        ['Ώρα:', '{{shift_time}}'],
                    ])
                    . $p('Ζητούμε συγγνώμη για την αναστάτωση. Μπορείτε να δηλώσετε συμμετοχή σε άλλες διαθέσιμες βάρδιες.')
                    . $btn('{{login_url}}', 'Δείτε Άλλες Βάρδιες', '#dc2626');
                $html = $outer($hdr('#dc2626', '&#9888;', 'Ακύρωση Βάρδιας'), $bdy($inner), $ftr());
                dbExecute("UPDATE email_templates SET body_html = ? WHERE code = 'shift_canceled'", [$html]);

                // ── POINTS EARNED ─────────────────────────────────────────────────────────
                $inner = $greet()
                    . $p('Συγχαρητήρια! Ολοκληρώσατε μια βάρδια και κερδίσατε πόντους!')
                    . '<div style="background:#fefce8;border-left:4px solid #d97706;padding:16px 20px;border-radius:0 8px 8px 0;margin:20px 0;text-align:center;">'
                    . '<div style="font-size:38px;margin:0 0 6px;">&#127942;</div>'
                    . '<div style="font-size:42px;font-weight:800;color:#d97706;line-height:1;">+{{points}}</div>'
                    . '<div style="font-size:13px;color:#92400e;margin:6px 0 0;letter-spacing:0.5px;text-transform:uppercase;">πόντοι κερδήθηκαν</div>'
                    . '</div>'
                    . $card('#d97706', [
                        ['Αποστολή:', '{{mission_title}}'],
                        ['Βάρδια:', '{{shift_date}}'],
                        ['Σύνολο πόντων:', '{{total_points}}'],
                    ])
                    . $btn('{{login_url}}', 'Δείτε τους Πόντους σας', '#d97706');
                $html = $outer($hdr('#d97706', '&#9733;', 'Κερδίσατε Πόντους!'), $bdy($inner), $ftr());
                dbExecute("UPDATE email_templates SET body_html = ? WHERE code = 'points_earned'", [$html]);

                // ── ADMIN ADDED VOLUNTEER ─────────────────────────────────────────────────
                $inner = $greet()
                    . $p('Ο διαχειριστής σας τοποθέτησε <strong>απευθείας</strong> στην παρακάτω βάρδια:')
                    . $card('#1e3a5f', [
                        ['Αποστολή:', '{{mission_title}}'],
                        ['Ημερομηνία:', '{{shift_date}}'],
                        ['Ώρα:', '{{shift_time}}'],
                        ['Τοποθεσία:', '{{location}}'],
                    ])
                    . '{{#admin_notes}}<div style="background:#fef3c7;border-left:4px solid #f59e0b;padding:12px 16px;border-radius:0 8px 8px 0;margin:14px 0;font-size:14px;">'
                    . '<strong style="color:#92400e;">Σημείωση διαχειριστή:</strong> '
                    . '<span style="color:#78350f;">{{admin_notes}}</span>'
                    . '</div>{{/admin_notes}}'
                    . $p('Παρακαλούμε να είστε στην τοποθεσία έγκαιρα.')
                    . $btn('{{login_url}}', 'Σύνδεση στην Πλατφόρμα', '#1e3a5f');
                $html = $outer($hdr('#1e3a5f', '&#128203;', 'Τοποθέτηση σε Βάρδια'), $bdy($inner), $ftr());
                dbExecute("UPDATE email_templates SET body_html = ? WHERE code = 'admin_added_volunteer'", [$html]);
            },
        ],

        [
            'version'     => 11,
            'description' => 'Add {{reason}} to mission_canceled email template',
            'up' => function () {
                $outer = function (string $h, string $b, string $f) : string {
                    return '<div style="background:#eef2f7;padding:28px 0 40px;font-family:Helvetica Neue,Arial,sans-serif;">'
                         . '<div style="max-width:600px;margin:0 auto;">'
                         . $h . $b . $f . '</div></div>';
                };
                $hdr = function (string $c, string $icon, string $title) : string {
                    return '<div style="background:' . $c . ';padding:30px 40px 26px;border-radius:12px 12px 0 0;text-align:center;">'
                         . '{{logo_html}}'
                         . '<p style="color:rgba(255,255,255,0.7);font-size:11px;letter-spacing:2px;text-transform:uppercase;margin:0 0 8px;">{{app_name}}</p>'
                         . '<div style="font-size:36px;line-height:1;margin:0 0 8px;">' . $icon . '</div>'
                         . '<h1 style="color:#fff;margin:0;font-size:23px;font-weight:700;line-height:1.3;">' . $title . '</h1>'
                         . '</div>';
                };
                $bdy = function (string $inner) : string {
                    return '<div style="background:#fff;padding:36px 40px 40px;border-radius:0 0 12px 12px;box-shadow:0 4px 20px rgba(0,0,0,0.07);">'
                         . $inner . '</div>';
                };
                $ftr = function () : string {
                    return '<div style="text-align:center;padding:18px 0 0;color:#9ca3af;font-size:12px;line-height:1.9;">'
                         . '<p style="margin:0;"><strong style="color:#6b7280;">{{app_name}}</strong> &bull; Σύστημα Διαχείρισης Εθελοντών</p>'
                         . '<p style="margin:0;">Αυτό το μήνυμα στάλθηκε αυτόματα από το σύστημα.</p>'
                         . '</div>';
                };
                $card = function (string $c, array $rows) : string {
                    $html = '<div style="background:#f9fafb;border-left:4px solid ' . $c . ';padding:2px 20px;border-radius:0 8px 8px 0;margin:20px 0;">';
                    foreach ($rows as [$l, $v]) {
                        $html .= '<div style="padding:7px 0;font-size:14px;border-bottom:1px solid #f3f4f6;">'
                               . '<span style="color:#9ca3af;display:inline-block;min-width:130px;">' . $l . '</span>'
                               . '<span style="color:#111827;font-weight:600;">' . $v . '</span></div>';
                    }
                    return $html . '</div>';
                };
                $btn = function (string $url, string $lbl, string $c) : string {
                    return '<div style="text-align:center;margin:28px 0 4px;">'
                         . '<a href="' . $url . '" style="background:' . $c . ';color:#ffffff;text-decoration:none;'
                         . 'padding:13px 38px;border-radius:8px;font-size:15px;font-weight:700;display:inline-block;letter-spacing:0.3px;">'
                         . $lbl . '</a></div>';
                };
                $p = function (string $txt) : string {
                    return '<p style="color:#4b5563;line-height:1.65;font-size:15px;margin:0 0 14px;">' . $txt . '</p>';
                };
                $greet = function () : string {
                    return '<h2 style="color:#1f2937;font-size:18px;font-weight:700;margin:0 0 14px;">Γεια σας {{user_name}},</h2>';
                };

                $inner = $greet()
                    . $p('Σας ενημερώνουμε ότι η παρακάτω αποστολή <strong>ακυρώθηκε</strong>.')
                    . $card('#dc2626', [
                        ['Αποστολή:', '{{mission_title}}'],
                        ['Αιτιολογία:', '{{reason}}'],
                    ])
                    . $p('Ζητούμε συγγνώμη για την αναστάτωση. Ελπίζουμε να σας δούμε σε μελλοντικές αποστολές!')
                    . $btn('{{login_url}}', 'Δείτε Άλλες Αποστολές', '#dc2626');
                $html = $outer($hdr('#dc2626', '&#9888;', 'Ακύρωση Αποστολής'), $bdy($inner), $ftr());
                dbExecute(
                    "UPDATE email_templates SET body_html = ?, available_variables = ? WHERE code = 'mission_canceled'",
                    [$html, '{{app_name}}, {{user_name}}, {{mission_title}}, {{reason}}, {{login_url}}']
                );
            },
        ],

        [
            'version'     => 12,
            'description' => 'Add Google Calendar button to participation_approved and admin_added_volunteer emails',
            'up' => function () {
                $btn = function (string $url, string $lbl, string $c) : string {
                    return '<div style="text-align:center;margin:28px 0 4px;">'
                         . '<a href="' . $url . '" style="background:' . $c . ';color:#ffffff;text-decoration:none;'
                         . 'padding:13px 38px;border-radius:8px;font-size:15px;font-weight:700;display:inline-block;letter-spacing:0.3px;">'
                         . $lbl . '</a></div>';
                };
                $gcalBtn = $btn('{{gcal_link}}', '&#128197; Προσθήκη στο Google Calendar', '#1a73e8');

                // ── participation_approved ────────────────────────────────────────────────
                $current = dbFetchValue("SELECT body_html FROM email_templates WHERE code = 'participation_approved'");
                if ($current) {
                    // Insert gcal button right before closing </div> of body block
                    $updated = str_replace(
                        $btn('{{login_url}}', 'Δείτε τις Λεπτομέρειες', '#16a34a'),
                        $btn('{{login_url}}', 'Δείτε τις Λεπτομέρειες', '#16a34a') . $gcalBtn,
                        $current
                    );
                    dbExecute(
                        "UPDATE email_templates SET body_html = ?, available_variables = ? WHERE code = 'participation_approved'",
                        [$updated, '{{app_name}}, {{user_name}}, {{mission_title}}, {{shift_date}}, {{shift_time}}, {{location}}, {{login_url}}, {{gcal_link}}']
                    );
                }

                // ── admin_added_volunteer ─────────────────────────────────────────────────
                $current = dbFetchValue("SELECT body_html FROM email_templates WHERE code = 'admin_added_volunteer'");
                if ($current) {
                    $updated = str_replace(
                        $btn('{{login_url}}', 'Σύνδεση στην Πλατφόρμα', '#1e3a5f'),
                        $btn('{{login_url}}', 'Σύνδεση στην Πλατφόρμα', '#1e3a5f') . $gcalBtn,
                        $current
                    );
                    dbExecute(
                        "UPDATE email_templates SET body_html = ?, available_variables = ? WHERE code = 'admin_added_volunteer'",
                        [$updated, '{{app_name}}, {{user_name}}, {{mission_title}}, {{shift_date}}, {{shift_time}}, {{location}}, {{admin_notes}}, {{login_url}}, {{gcal_link}}']
                    );
                }
            },
        ],

        [
            'version'     => 13,
            'description' => 'Add field_status to participation_requests + create volunteer_pings table (GPS live ops)',
            'up' => function () {
                // Add field_status column
                $col = dbFetchOne(
                    "SELECT COLUMN_NAME FROM INFORMATION_SCHEMA.COLUMNS
                     WHERE TABLE_SCHEMA = DATABASE()
                       AND TABLE_NAME   = 'participation_requests'
                       AND COLUMN_NAME  = 'field_status'"
                );
                if (!$col) {
                    dbExecute(
                        "ALTER TABLE participation_requests
                         ADD COLUMN field_status ENUM('on_way','on_site','needs_help') NULL DEFAULT NULL
                         AFTER admin_notes"
                    );
                }

                // Add field_status_updated_at column
                $col2 = dbFetchOne(
                    "SELECT COLUMN_NAME FROM INFORMATION_SCHEMA.COLUMNS
                     WHERE TABLE_SCHEMA = DATABASE()
                       AND TABLE_NAME   = 'participation_requests'
                       AND COLUMN_NAME  = 'field_status_updated_at'"
                );
                if (!$col2) {
                    dbExecute(
                        "ALTER TABLE participation_requests
                         ADD COLUMN field_status_updated_at TIMESTAMP NULL DEFAULT NULL
                         AFTER field_status"
                    );
                }

                // Create volunteer_pings table
                $table = dbFetchOne(
                    "SELECT TABLE_NAME FROM INFORMATION_SCHEMA.TABLES
                     WHERE TABLE_SCHEMA = DATABASE()
                       AND TABLE_NAME = 'volunteer_pings'"
                );
                if (!$table) {
                    dbExecute(
                        "CREATE TABLE volunteer_pings (
                            id        INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                            user_id   INT UNSIGNED NOT NULL,
                            shift_id  INT UNSIGNED NOT NULL,
                            lat       DECIMAL(10, 8) NOT NULL,
                            lng       DECIMAL(11, 8) NOT NULL,
                            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                            FOREIGN KEY (user_id)  REFERENCES users(id)  ON DELETE CASCADE,
                            FOREIGN KEY (shift_id) REFERENCES shifts(id) ON DELETE CASCADE,
                            INDEX idx_pings_shift_time (shift_id, created_at),
                            INDEX idx_pings_user_shift (user_id, shift_id)
                        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
                    );
                }
            },
        ],

        [
            'version'     => 14,
            'description' => 'Create mission_debriefs table for post-mission reports',
            'up' => function () {
                $table = dbFetchOne(
                    "SELECT TABLE_NAME FROM INFORMATION_SCHEMA.TABLES
                     WHERE TABLE_SCHEMA = DATABASE()
                       AND TABLE_NAME = 'mission_debriefs'"
                );
                if (!$table) {
                    dbExecute(
                        "CREATE TABLE mission_debriefs (
                            id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                            mission_id INT UNSIGNED NOT NULL,
                            submitted_by INT UNSIGNED NOT NULL,
                            summary TEXT NOT NULL,
                            objectives_met ENUM('YES', 'PARTIAL', 'NO') NOT NULL,
                            incidents TEXT NULL,
                            equipment_issues TEXT NULL,
                            rating TINYINT UNSIGNED NOT NULL CHECK (rating BETWEEN 1 AND 5),
                            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                            updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                            FOREIGN KEY (mission_id) REFERENCES missions(id) ON DELETE CASCADE,
                            FOREIGN KEY (submitted_by) REFERENCES users(id) ON DELETE CASCADE,
                            UNIQUE KEY unique_mission_debrief (mission_id)
                        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
                    );
                }
            },
        ],

        [
            'version'     => 15,
            'description' => 'Create inventory_kits and inventory_kit_items tables',
            'up' => function () {
                $table1 = dbFetchOne(
                    "SELECT TABLE_NAME FROM INFORMATION_SCHEMA.TABLES
                     WHERE TABLE_SCHEMA = DATABASE()
                       AND TABLE_NAME = 'inventory_kits'"
                );
                if (!$table1) {
                    dbExecute(
                        "CREATE TABLE inventory_kits (
                            id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                            barcode VARCHAR(50) NOT NULL UNIQUE,
                            name VARCHAR(255) NOT NULL,
                            description TEXT NULL,
                            department_id INT UNSIGNED NULL,
                            created_by INT UNSIGNED NULL,
                            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                            updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                            FOREIGN KEY (department_id) REFERENCES departments(id) ON DELETE SET NULL,
                            FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE SET NULL
                        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
                    );
                }

                $table2 = dbFetchOne(
                    "SELECT TABLE_NAME FROM INFORMATION_SCHEMA.TABLES
                     WHERE TABLE_SCHEMA = DATABASE()
                       AND TABLE_NAME = 'inventory_kit_items'"
                );
                if (!$table2) {
                    dbExecute(
                        "CREATE TABLE inventory_kit_items (
                            kit_id INT UNSIGNED NOT NULL,
                            item_id INT UNSIGNED NOT NULL,
                            PRIMARY KEY (kit_id, item_id),
                            FOREIGN KEY (kit_id) REFERENCES inventory_kits(id) ON DELETE CASCADE,
                            FOREIGN KEY (item_id) REFERENCES inventory_items(id) ON DELETE CASCADE
                        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
                    );
                }
            },
        ],

        [
            'version'     => 16,
            'description' => 'Add mission_reminder email template',
            'up' => function () {
                $exists = dbFetchOne("SELECT id FROM email_templates WHERE code = 'mission_reminder'");
                if (!$exists) {
                    $bodyHtml = '<div style="background:#eef2f7;padding:28px 0 40px;font-family:Helvetica Neue,Arial,sans-serif;"><div style="max-width:600px;margin:0 auto;"><div style="background:#fd7e14;padding:30px 40px 26px;border-radius:12px 12px 0 0;text-align:center;">{{logo_html}}<p style="color:rgba(255,255,255,0.7);font-size:11px;letter-spacing:2px;text-transform:uppercase;margin:0 0 8px;">{{app_name}}</p><div style="font-size:36px;line-height:1;margin:0 0 8px;">&#128226;</div><h1 style="color:#fff;margin:0;font-size:23px;font-weight:700;line-height:1.3;">Υπενθύμιση Αποστολής</h1></div><div style="background:#fff;padding:36px 40px 40px;border-radius:0 0 12px 12px;box-shadow:0 4px 20px rgba(0,0,0,0.07);"><h2 style="color:#1f2937;font-size:18px;font-weight:700;margin:0 0 14px;">Γεια σας {{user_name}},</h2><p style="color:#4b5563;line-height:1.65;font-size:15px;margin:0 0 14px;">Η παρακάτω αποστολή είναι ακόμα <strong>ανοιχτή</strong> και αναζητά εθελοντές:</p><div style="background:#f9fafb;border-left:4px solid #fd7e14;padding:2px 20px;border-radius:0 8px 8px 0;margin:20px 0;"><div style="padding:7px 0;font-size:14px;border-bottom:1px solid #f3f4f6;"><span style="color:#9ca3af;display:inline-block;min-width:140px;">Αποστολή:</span><span style="color:#111827;font-weight:600;">{{mission_title}}</span></div><div style="padding:7px 0;font-size:14px;"><span style="color:#9ca3af;display:inline-block;min-width:140px;">Περιγραφή:</span><span style="color:#111827;font-weight:600;">{{mission_description}}</span></div></div><p style="color:#4b5563;line-height:1.65;font-size:15px;margin:0 0 14px;">Μη χάσετε την ευκαιρία να συμμετέχετε και να κάνετε τη διαφορά!</p><div style="text-align:center;margin:28px 0 4px;"><a href="{{mission_url}}" style="background:#fd7e14;color:#ffffff;text-decoration:none;padding:13px 38px;border-radius:8px;font-size:15px;font-weight:700;display:inline-block;letter-spacing:0.3px;">Δείτε την Αποστολή</a></div></div><div style="text-align:center;padding:18px 0 0;color:#9ca3af;font-size:12px;line-height:1.9;"><p style="margin:0;"><strong style="color:#6b7280;">{{app_name}}</strong> &bull; Σύστημα Διαχείρισης Εθελοντών</p><p style="margin:0;">Αυτό το μήνυμα στάλθηκε αυτόματα από το σύστημα.</p></div></div></div>';
                    dbInsert(
                        "INSERT INTO email_templates (code, name, subject, body_html, description, available_variables) 
                         VALUES ('mission_reminder', 'Υπενθύμιση Αποστολής', 'Υπενθύμιση Αποστολής: {{mission_title}}', ?, 'Όταν στέλνεται υπενθύμιση για ανοιχτή αποστολή', '{{app_name}}, {{user_name}}, {{mission_title}}, {{mission_description}}, {{mission_url}}')",
                        [$bodyHtml]
                    );
                }
                
                $settingExists = dbFetchOne("SELECT id FROM notification_settings WHERE code = 'mission_reminder'");
                if (!$settingExists) {
                    dbInsert(
                        "INSERT INTO notification_settings (code, name, description, email_enabled, email_template_id) 
                         VALUES ('mission_reminder', 'Υπενθύμιση Αποστολής', 'Όταν στέλνεται υπενθύμιση για ανοιχτή αποστολή', 1, (SELECT id FROM email_templates WHERE code = 'mission_reminder'))"
                    );
                }
            },
        ],

        [
            'version'     => 17,
            'description' => 'Create user_notification_preferences table for per-user opt-out',
            'up' => function () {
                $tableExists = dbFetchOne(
                    "SELECT TABLE_NAME FROM INFORMATION_SCHEMA.TABLES
                     WHERE TABLE_SCHEMA = DATABASE()
                       AND TABLE_NAME   = 'user_notification_preferences'"
                );
                if (!$tableExists) {
                    dbExecute("
                        CREATE TABLE user_notification_preferences (
                            id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                            user_id INT UNSIGNED NOT NULL,
                            notification_code VARCHAR(50) NOT NULL,
                            email_enabled TINYINT(1) NOT NULL DEFAULT 1,
                            in_app_enabled TINYINT(1) NOT NULL DEFAULT 1,
                            updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                            UNIQUE KEY uq_user_notif (user_id, notification_code),
                            FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
                        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
                    ");
                }
            },
        ],

        [
            'version'     => 18,
            'description' => 'Certificate expiry tracking — types, volunteer certificates, email template, settings',
            'up' => function () {
                // 1. certificate_types table
                $exists = dbFetchOne(
                    "SELECT TABLE_NAME FROM INFORMATION_SCHEMA.TABLES
                     WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'certificate_types'"
                );
                if (!$exists) {
                    dbExecute("
                        CREATE TABLE certificate_types (
                            id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                            name VARCHAR(150) NOT NULL,
                            description TEXT NULL,
                            default_validity_months INT UNSIGNED NULL COMMENT 'NULL = no expiry',
                            is_required TINYINT(1) NOT NULL DEFAULT 0,
                            is_active TINYINT(1) NOT NULL DEFAULT 1,
                            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                            updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
                        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
                    ");

                    // Seed default certificate types
                    dbExecute("INSERT INTO certificate_types (name, description, default_validity_months, is_required) VALUES
                        ('Πρώτες Βοήθειες', 'Πιστοποίηση Πρώτων Βοηθειών (BLS)', 36, 1),
                        ('BLS/AED', 'Βασική Υποστήριξη Ζωής & Αυτόματος Εξωτερικός Απινιδωτής', 36, 0),
                        ('Δίπλωμα Οδήγησης', 'Άδεια οδήγησης αυτοκινήτου / μοτοσυκλέτας', NULL, 0),
                        ('PHTLS', 'Prehospital Trauma Life Support', 48, 0)
                    ");
                }

                // 2. volunteer_certificates table
                $exists2 = dbFetchOne(
                    "SELECT TABLE_NAME FROM INFORMATION_SCHEMA.TABLES
                     WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'volunteer_certificates'"
                );
                if (!$exists2) {
                    dbExecute("
                        CREATE TABLE volunteer_certificates (
                            id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                            user_id INT UNSIGNED NOT NULL,
                            certificate_type_id INT UNSIGNED NOT NULL,
                            issue_date DATE NOT NULL,
                            expiry_date DATE NULL COMMENT 'NULL = never expires',
                            issuing_body VARCHAR(255) NULL,
                            certificate_number VARCHAR(100) NULL,
                            document_id INT UNSIGNED NULL,
                            notes TEXT NULL,
                            reminder_sent_30 TINYINT(1) NOT NULL DEFAULT 0,
                            reminder_sent_7 TINYINT(1) NOT NULL DEFAULT 0,
                            created_by INT UNSIGNED NULL,
                            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                            updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                            UNIQUE KEY uq_user_cert (user_id, certificate_type_id),
                            FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
                            FOREIGN KEY (certificate_type_id) REFERENCES certificate_types(id) ON DELETE RESTRICT,
                            FOREIGN KEY (document_id) REFERENCES volunteer_documents(id) ON DELETE SET NULL,
                            FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE SET NULL
                        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
                    ");
                }

                // 3. Email template for certificate expiry reminder
                $tmplExists = dbFetchOne("SELECT id FROM email_templates WHERE code = 'certificate_expiry_reminder'");
                if (!$tmplExists) {
                    dbInsert(
                        "INSERT INTO email_templates (code, name, subject, body_html, is_active) VALUES (?, ?, ?, ?, 1)",
                        [
                            'certificate_expiry_reminder',
                            'Υπενθύμιση Λήξης Πιστοποιητικού',
                            'Υπενθύμιση: Το πιστοποιητικό σας «{{certificate_type}}» λήγει σε {{days_remaining}} ημέρες',
                            '<p>Αγαπητέ/ή {{user_name}},</p>
<p>Σας ενημερώνουμε ότι το πιστοποιητικό σας <strong>«{{certificate_type}}»</strong> λήγει στις <strong>{{expiry_date}}</strong> (σε {{days_remaining}} ημέρες).</p>
<p>Παρακαλούμε φροντίστε για την ανανέωσή του εγκαίρως.</p>
<p>Με εκτίμηση,<br>{{app_name}}</p>'
                        ]
                    );
                }

                // 4. Notification setting
                $nsExists = dbFetchOne("SELECT id FROM notification_settings WHERE code = 'certificate_expiry_reminder'");
                if (!$nsExists) {
                    dbInsert(
                        "INSERT INTO notification_settings (code, name, description, email_enabled, email_template_id)
                         VALUES ('certificate_expiry_reminder', 'Υπενθύμιση Λήξης Πιστοποιητικού',
                                 'Όταν πλησιάζει η λήξη ενός πιστοποιητικού του εθελοντή', 1,
                                 (SELECT id FROM email_templates WHERE code = 'certificate_expiry_reminder'))"
                    );
                }

                // 5. Default settings
                $s1 = dbFetchOne("SELECT setting_key FROM settings WHERE setting_key = 'certificate_reminder_days_first'");
                if (!$s1) {
                    dbInsert("INSERT INTO settings (setting_key, setting_value) VALUES ('certificate_reminder_days_first', '30')");
                }
                $s2 = dbFetchOne("SELECT setting_key FROM settings WHERE setting_key = 'certificate_reminder_days_urgent'");
                if (!$s2) {
                    dbInsert("INSERT INTO settings (setting_key, setting_value) VALUES ('certificate_reminder_days_urgent', '7')");
                }
            },
        ],

        [
            'version'     => 19,
            'description' => 'Add available_from, available_until, max_attempts to training_exams',
            'up' => function () {
                $col1 = dbFetchOne(
                    "SELECT COLUMN_NAME FROM INFORMATION_SCHEMA.COLUMNS
                     WHERE TABLE_SCHEMA = DATABASE()
                       AND TABLE_NAME   = 'training_exams'
                       AND COLUMN_NAME  = 'available_from'"
                );
                if (!$col1) {
                    dbExecute("ALTER TABLE training_exams ADD COLUMN available_from DATETIME NULL AFTER is_active");
                }
                $col2 = dbFetchOne(
                    "SELECT COLUMN_NAME FROM INFORMATION_SCHEMA.COLUMNS
                     WHERE TABLE_SCHEMA = DATABASE()
                       AND TABLE_NAME   = 'training_exams'
                       AND COLUMN_NAME  = 'available_until'"
                );
                if (!$col2) {
                    dbExecute("ALTER TABLE training_exams ADD COLUMN available_until DATETIME NULL AFTER available_from");
                }
                $col3 = dbFetchOne(
                    "SELECT COLUMN_NAME FROM INFORMATION_SCHEMA.COLUMNS
                     WHERE TABLE_SCHEMA = DATABASE()
                       AND TABLE_NAME   = 'training_exams'
                       AND COLUMN_NAME  = 'max_attempts'"
                );
                if (!$col3) {
                    dbExecute("ALTER TABLE training_exams ADD COLUMN max_attempts INT NOT NULL DEFAULT 1 AFTER available_until");
                }
            },
        ],

        [
            'version'     => 20,
            'description' => 'Add use_random_pool to training_exams',
            'up' => function () {
                $col = dbFetchOne(
                    "SELECT COLUMN_NAME FROM INFORMATION_SCHEMA.COLUMNS
                     WHERE TABLE_SCHEMA = DATABASE()
                       AND TABLE_NAME   = 'training_exams'
                       AND COLUMN_NAME  = 'use_random_pool'"
                );
                if (!$col) {
                    dbExecute("ALTER TABLE training_exams ADD COLUMN use_random_pool TINYINT(1) NOT NULL DEFAULT 0 AFTER max_attempts");
                }
            },
        ],

        [
            'version'     => 21,
            'description' => 'Add composite indexes for performance optimization',
            'up' => function () {
                // Helper: create index only if it doesn't already exist
                $addIndex = function (string $table, string $indexName, string $columns) {
                    $exists = dbFetchOne(
                        "SELECT INDEX_NAME FROM INFORMATION_SCHEMA.STATISTICS
                         WHERE TABLE_SCHEMA = DATABASE()
                           AND TABLE_NAME   = ?
                           AND INDEX_NAME   = ?",
                        [$table, $indexName]
                    );
                    if (!$exists) {
                        dbExecute("CREATE INDEX {$indexName} ON {$table}({$columns})");
                    }
                };

                // participation_requests
                $addIndex('participation_requests', 'idx_pr_shift_status',  'shift_id, status');
                $addIndex('participation_requests', 'idx_pr_vol_status',    'volunteer_id, status');

                // missions
                $addIndex('missions', 'idx_missions_status_dept',  'status, department_id');
                $addIndex('missions', 'idx_missions_status_start', 'status, start_datetime');

                // shifts
                $addIndex('shifts', 'idx_shifts_mission_time', 'mission_id, start_time');

                // users
                $addIndex('users', 'idx_users_role_active', 'role, is_active');
                $addIndex('users', 'idx_users_dept_role',   'department_id, role');

                // notifications
                $addIndex('notifications', 'idx_notifications_user_created', 'user_id, created_at');

                // volunteer_points
                $addIndex('volunteer_points', 'idx_points_user_date',   'user_id, created_at');
                $addIndex('volunteer_points', 'idx_points_user_reason', 'user_id, reason');

                // audit_logs
                $addIndex('audit_logs', 'idx_audit_user_created',    'user_id, created_at');
                $addIndex('audit_logs', 'idx_audit_table_rec_date',  'table_name, record_id, created_at');

                // tasks
                $addIndex('tasks', 'idx_tasks_priority_status',  'priority, status');
                $addIndex('tasks', 'idx_tasks_status_deadline',  'status, deadline');

                // inventory_bookings
                $addIndex('inventory_bookings', 'idx_inv_book_user_status', 'user_id, status');

                // inventory_items
                $addIndex('inventory_items', 'idx_inv_items_dept_active_status', 'department_id, is_active, status');
            },
        ],

        [
            'version'     => 22,
            'description' => 'Add email_verification_token and approval_status to users',
            'up' => function () {
                $col = dbFetchOne(
                    "SELECT COLUMN_NAME FROM INFORMATION_SCHEMA.COLUMNS
                     WHERE TABLE_SCHEMA = DATABASE()
                       AND TABLE_NAME   = 'users'
                       AND COLUMN_NAME  = 'email_verification_token'"
                );
                if (!$col) {
                    dbExecute("ALTER TABLE users ADD COLUMN email_verification_token VARCHAR(100) NULL AFTER email_verified_at");
                }
                $col2 = dbFetchOne(
                    "SELECT COLUMN_NAME FROM INFORMATION_SCHEMA.COLUMNS
                     WHERE TABLE_SCHEMA = DATABASE()
                       AND TABLE_NAME   = 'users'
                       AND COLUMN_NAME  = 'approval_status'"
                );
                if (!$col2) {
                    dbExecute("ALTER TABLE users ADD COLUMN approval_status ENUM('PENDING','APPROVED','REJECTED') NOT NULL DEFAULT 'APPROVED' AFTER email_verification_token");
                }
            },
        ],

        [
            'version'     => 23,
            'description' => 'Create password_reset_tokens table',
            'up' => function () {
                $table = dbFetchOne(
                    "SELECT TABLE_NAME FROM INFORMATION_SCHEMA.TABLES
                     WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'password_reset_tokens'"
                );
                if (!$table) {
                    dbExecute("
                        CREATE TABLE password_reset_tokens (
                            id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                            user_id INT UNSIGNED NOT NULL,
                            token VARCHAR(100) NOT NULL UNIQUE,
                            expires_at DATETIME NOT NULL,
                            used_at TIMESTAMP NULL,
                            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                            FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
                            INDEX idx_prt_token (token),
                            INDEX idx_prt_user (user_id)
                        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
                    ");
                }
            },
        ],

        [
            'version'     => 24,
            'description' => 'Add notified column to user_achievements for badge popup system',
            'up' => function () {
                $col = dbFetchOne(
                    "SELECT COLUMN_NAME FROM INFORMATION_SCHEMA.COLUMNS
                     WHERE TABLE_SCHEMA = DATABASE()
                       AND TABLE_NAME   = 'user_achievements'
                       AND COLUMN_NAME  = 'notified'"
                );
                if (!$col) {
                    dbExecute("ALTER TABLE user_achievements ADD COLUMN notified TINYINT(1) NOT NULL DEFAULT 1 AFTER earned_at");
                    // Mark existing achievements as already notified (don't popup for old ones)
                    dbExecute("UPDATE user_achievements SET notified = 1");
                }

                // Add new achievement codes if missing
                $newAchievements = [
                    ['shifts_100',    '100 Βάρδιες',           'Ολοκλήρωσε 100 βάρδιες',                       'shifts',    '🏅', 0,    100],
                    ['first_mission', 'Πρώτη Αποστολή',        'Ολοκλήρωσε την πρώτη σου αποστολή',            'milestone', '🚀', 0,    1  ],
                    ['missions_3',    '3 Αποστολές',           'Ολοκλήρωσε 3 αποστολές',                       'missions',  '📋', 0,    3  ],
                    ['missions_10',   '10 Αποστολές',          'Ολοκλήρωσε 10 αποστολές',                      'missions',  '🌟', 0,    10 ],
                    ['missions_25',   '25 Αποστολές',          'Ολοκλήρωσε 25 αποστολές',                      'missions',  '💫', 0,    25 ],
                    ['missions_50',   '50 Αποστολές',          'Ολοκλήρωσε 50 αποστολές',                      'missions',  '🏆', 0,    50 ],
                    ['hours_500',     '500 Ώρες',              'Συμπλήρωσε 500 ώρες εθελοντισμού',             'hours',     '⚡', 0,    500],
                    ['hours_1000',    '1000 Ώρες',             'Συμπλήρωσε 1000 ώρες εθελοντισμού',            'hours',     '💎', 0,    1000],
                    ['points_2000',   '2000 Πόντοι',           'Συγκέντρωσε 2000 πόντους',                     'points',    '🎖️', 2000, 0  ],
                    ['points_5000',   '5000 Πόντοι',           'Συγκέντρωσε 5000 πόντους',                     'points',    '👑', 5000, 0  ],
                    ['early_bird',    'Πτηνό της Αυγής',       'Ολοκλήρωσε 5 βάρδιες πριν τις 8:00',          'special',   '🌅', 0,    5  ],
                    ['dedicated',     'Αφοσιωμένος',           'Συμμετοχή σε 5+ διαφορετικούς μήνες',          'special',   '🗓️', 0,   5  ],
                    ['loyal_member',  'Πιστό Μέλος',           'Μέλος της ομάδας για 1+ χρόνο',                'special',   '💙', 0,    365],
                    ['rescuer_elite', 'Ελίτ Διασώστης',        '250+ ώρες και 50+ αποστολές',                  'special',   '⭐', 0,    0  ],
                ];
                foreach ($newAchievements as $a) {
                    dbExecute(
                        "INSERT IGNORE INTO achievements (code, name, description, category, icon, required_points, threshold)
                         VALUES (?, ?, ?, ?, ?, ?, ?)",
                        $a
                    );
                }
            },
        ],

        [
            'version'     => 25,
            'description' => 'Fix quiz system tables – add missing columns to training_quizzes, quiz_attempts, user_answers, training_quiz_questions',
            'up' => function () {
                $checkCol = function ($table, $column) {
                    return (bool) dbFetchOne(
                        "SELECT COLUMN_NAME FROM INFORMATION_SCHEMA.COLUMNS
                         WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?",
                        [$table, $column]
                    );
                };

                // training_quizzes: add questions_per_attempt, passing_percentage
                if (!$checkCol('training_quizzes', 'questions_per_attempt')) {
                    dbExecute("ALTER TABLE training_quizzes ADD COLUMN `questions_per_attempt` INT DEFAULT 10 AFTER `time_limit_minutes`");
                }
                if (!$checkCol('training_quizzes', 'passing_percentage')) {
                    dbExecute("ALTER TABLE training_quizzes ADD COLUMN `passing_percentage` INT DEFAULT 70 AFTER `questions_per_attempt`");
                }

                // quiz_attempts: add selected_questions_json, total_questions, passing_percentage, passed, started_at
                if (!$checkCol('quiz_attempts', 'selected_questions_json')) {
                    dbExecute("ALTER TABLE quiz_attempts ADD COLUMN `selected_questions_json` JSON NULL AFTER `user_id`");
                }
                if (!$checkCol('quiz_attempts', 'total_questions')) {
                    dbExecute("ALTER TABLE quiz_attempts ADD COLUMN `total_questions` INT DEFAULT 0 AFTER `score`");
                }
                if (!$checkCol('quiz_attempts', 'passing_percentage')) {
                    dbExecute("ALTER TABLE quiz_attempts ADD COLUMN `passing_percentage` INT DEFAULT 70 AFTER `total_questions`");
                }
                if (!$checkCol('quiz_attempts', 'passed')) {
                    dbExecute("ALTER TABLE quiz_attempts ADD COLUMN `passed` TINYINT(1) DEFAULT 0 AFTER `passing_percentage`");
                }
                if (!$checkCol('quiz_attempts', 'started_at')) {
                    dbExecute("ALTER TABLE quiz_attempts ADD COLUMN `started_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP AFTER `passed`");
                }

                // user_answers: add selected_option, answer_text
                if (!$checkCol('user_answers', 'selected_option')) {
                    dbExecute("ALTER TABLE user_answers ADD COLUMN `selected_option` VARCHAR(10) NULL AFTER `question_id`");
                }
                if (!$checkCol('user_answers', 'answer_text')) {
                    dbExecute("ALTER TABLE user_answers ADD COLUMN `answer_text` TEXT NULL AFTER `selected_option`");
                }

                // training_quiz_questions: add category_id, display_order, updated_at
                if (!$checkCol('training_quiz_questions', 'category_id')) {
                    dbExecute("ALTER TABLE training_quiz_questions ADD COLUMN `category_id` INT NULL AFTER `quiz_id`");
                }
                if (!$checkCol('training_quiz_questions', 'display_order')) {
                    dbExecute("ALTER TABLE training_quiz_questions ADD COLUMN `display_order` INT DEFAULT 0 AFTER `explanation`");
                }
                if (!$checkCol('training_quiz_questions', 'updated_at')) {
                    dbExecute("ALTER TABLE training_quiz_questions ADD COLUMN `updated_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP AFTER `created_at`");
                }

                // Fix existing TF questions with wrong correct_option values
                dbExecute("UPDATE training_quiz_questions SET correct_option = 'T' WHERE question_type = 'TRUE_FALSE' AND LOWER(correct_option) IN ('true', 'σωστό')");
                dbExecute("UPDATE training_quiz_questions SET correct_option = 'F' WHERE question_type = 'TRUE_FALSE' AND LOWER(correct_option) IN ('false', 'λάθος')");
            },
        ],

        [
            'version'     => 26,
            'description' => 'Robust TF correct_option fix – also match single-char t/f from CHAR(1) truncation',
            'up' => function () {
                // Fix all TF questions to normalized T/F values
                // Covers: 't', 'true', 'T', 'TRUE', 'Σωστό' → 'T'
                dbExecute("
                    UPDATE training_quiz_questions 
                    SET correct_option = 'T' 
                    WHERE question_type = 'TRUE_FALSE' 
                      AND correct_option != 'T'
                      AND LOWER(TRIM(correct_option)) IN ('t', 'true', '1', 'σωστό')
                ");
                // Covers: 'f', 'false', 'F', 'FALSE', 'Λάθος' → 'F'
                dbExecute("
                    UPDATE training_quiz_questions 
                    SET correct_option = 'F' 
                    WHERE question_type = 'TRUE_FALSE' 
                      AND correct_option != 'F'
                      AND LOWER(TRIM(correct_option)) IN ('f', 'false', '0', 'λάθος')
                ");
                // Also fix exam questions with same issue
                dbExecute("
                    UPDATE training_exam_questions 
                    SET correct_option = 'T' 
                    WHERE question_type = 'TRUE_FALSE' 
                      AND correct_option != 'T'
                      AND LOWER(TRIM(correct_option)) IN ('t', 'true', '1', 'σωστό')
                ");
                dbExecute("
                    UPDATE training_exam_questions 
                    SET correct_option = 'F' 
                    WHERE question_type = 'TRUE_FALSE' 
                      AND correct_option != 'F'
                      AND LOWER(TRIM(correct_option)) IN ('f', 'false', '0', 'λάθος')
                ");

                // Widen correct_option from CHAR(1) to VARCHAR(10) if it's still CHAR(1)
                // This prevents future truncation issues
                $col = dbFetchOne(
                    "SELECT DATA_TYPE, CHARACTER_MAXIMUM_LENGTH 
                     FROM INFORMATION_SCHEMA.COLUMNS 
                     WHERE TABLE_SCHEMA = DATABASE() 
                       AND TABLE_NAME = 'training_quiz_questions' 
                       AND COLUMN_NAME = 'correct_option'"
                );
                if ($col && strtolower($col['DATA_TYPE']) === 'char' && (int)$col['CHARACTER_MAXIMUM_LENGTH'] === 1) {
                    dbExecute("ALTER TABLE training_quiz_questions MODIFY COLUMN `correct_option` VARCHAR(10) NULL");
                }
                $col2 = dbFetchOne(
                    "SELECT DATA_TYPE, CHARACTER_MAXIMUM_LENGTH 
                     FROM INFORMATION_SCHEMA.COLUMNS 
                     WHERE TABLE_SCHEMA = DATABASE() 
                       AND TABLE_NAME = 'training_exam_questions' 
                       AND COLUMN_NAME = 'correct_option'"
                );
                if ($col2 && strtolower($col2['DATA_TYPE']) === 'char' && (int)$col2['CHARACTER_MAXIMUM_LENGTH'] === 1) {
                    dbExecute("ALTER TABLE training_exam_questions MODIFY COLUMN `correct_option` VARCHAR(10) NULL");
                }
            },
        ],

        // ── v27: Fix corrupted TF questions saved with MC correct_option (A/B/C/D) ──
        [
            'version' => 27,
            'description' => 'Fix TF questions that have MC-style correct_option (A/B/C/D) from questions-pool bug',
            'up' => function () {
                // TF questions should only have T or F as correct_option
                // If they have A/B/C/D, it's from the questions-pool.php bug
                // Since we can't know the intended answer, default to 'T' and log it
                
                // Fix quiz questions
                $corruptQuiz = dbFetchAll("
                    SELECT id, quiz_id, question_text, correct_option 
                    FROM training_quiz_questions 
                    WHERE question_type = 'TRUE_FALSE' 
                      AND correct_option IN ('A', 'B', 'C', 'D')
                ");
                if (!empty($corruptQuiz)) {
                    dbExecute("
                        UPDATE training_quiz_questions 
                        SET correct_option = 'T' 
                        WHERE question_type = 'TRUE_FALSE' 
                          AND correct_option IN ('A', 'B', 'C', 'D')
                    ");
                    // Create admin notification about corrupted questions
                    $count = count($corruptQuiz);
                    $qIds = array_column($corruptQuiz, 'id');
                    $adminUsers = dbFetchAll("SELECT id FROM users WHERE role IN ('SYSTEM_ADMIN', 'DEPARTMENT_ADMIN')");
                    foreach ($adminUsers as $admin) {
                        try {
                            dbInsert(
                                "INSERT INTO notifications (user_id, type, title, message, data, created_at)
                                 VALUES (?, 'system', ?, ?, ?, NOW())",
                                [
                                    $admin['id'],
                                    'Διόρθωση ερωτήσεων Σωστό/Λάθος',
                                    $count . ' ερωτήσεις Σωστό/Λάθος κουίζ είχαν λάθος σωστή απάντηση (A/B/C/D αντί T/F). Διορθώθηκαν σε "Σωστό" (T). Ελέγξτε τις ερωτήσεις ID: ' . implode(', ', $qIds),
                                    json_encode(['question_ids' => $qIds])
                                ]
                            );
                        } catch (Exception $e) {
                            // Notifications table may differ
                        }
                    }
                    error_log("[migrations] v27: Fixed $count corrupt quiz TF questions (IDs: " . implode(', ', $qIds) . ") - set to T");
                }
                
                // Fix exam questions
                $corruptExam = dbFetchAll("
                    SELECT id, exam_id, question_text, correct_option 
                    FROM training_exam_questions 
                    WHERE question_type = 'TRUE_FALSE' 
                      AND correct_option IN ('A', 'B', 'C', 'D')
                ");
                if (!empty($corruptExam)) {
                    dbExecute("
                        UPDATE training_exam_questions 
                        SET correct_option = 'T' 
                        WHERE question_type = 'TRUE_FALSE' 
                          AND correct_option IN ('A', 'B', 'C', 'D')
                    ");
                    $count2 = count($corruptExam);
                    $eIds = array_column($corruptExam, 'id');
                    error_log("[migrations] v27: Fixed $count2 corrupt exam TF questions (IDs: " . implode(', ', $eIds) . ") - set to T");
                }
                
                // Also fix any TF questions with empty/null correct_option
                dbExecute("
                    UPDATE training_quiz_questions 
                    SET correct_option = 'T' 
                    WHERE question_type = 'TRUE_FALSE' 
                      AND (correct_option IS NULL OR correct_option = '')
                ");
                dbExecute("
                    UPDATE training_exam_questions 
                    SET correct_option = 'T' 
                    WHERE question_type = 'TRUE_FALSE' 
                      AND (correct_option IS NULL OR correct_option = '')
                ");
            },
        ],

        [
            'version'     => 28,
            'description' => 'Add category_id/display_order/updated_at to training_exam_questions; make exam_id and quiz_id nullable for pool support',
            'up' => function () {
                $checkCol = function ($table, $col) {
                    return (bool) dbFetchOne(
                        "SELECT COLUMN_NAME FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=? AND COLUMN_NAME=?",
                        [$table, $col]
                    );
                };
                if (!$checkCol('training_exam_questions', 'category_id')) {
                    dbExecute("ALTER TABLE training_exam_questions ADD COLUMN category_id INT UNSIGNED NULL AFTER exam_id");
                }
                if (!$checkCol('training_exam_questions', 'display_order')) {
                    dbExecute("ALTER TABLE training_exam_questions ADD COLUMN display_order INT DEFAULT 0");
                }
                if (!$checkCol('training_exam_questions', 'updated_at')) {
                    dbExecute("ALTER TABLE training_exam_questions ADD COLUMN updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP");
                }
                // Make exam_id nullable for pool questions (drop FK, modify, re-add)
                $fk1 = dbFetchOne("SELECT CONSTRAINT_NAME FROM INFORMATION_SCHEMA.KEY_COLUMN_USAGE
                    WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='training_exam_questions' AND COLUMN_NAME='exam_id' AND REFERENCED_TABLE_NAME IS NOT NULL LIMIT 1");
                if ($fk1) {
                    dbExecute("ALTER TABLE training_exam_questions DROP FOREIGN KEY `{$fk1['CONSTRAINT_NAME']}`");
                }
                dbExecute("ALTER TABLE training_exam_questions MODIFY exam_id INT NULL");
                if ($fk1) {
                    dbExecute("ALTER TABLE training_exam_questions ADD CONSTRAINT `{$fk1['CONSTRAINT_NAME']}` FOREIGN KEY (exam_id) REFERENCES training_exams(id) ON DELETE SET NULL");
                }
                // Make quiz_id nullable for pool questions
                $fk2 = dbFetchOne("SELECT CONSTRAINT_NAME FROM INFORMATION_SCHEMA.KEY_COLUMN_USAGE
                    WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='training_quiz_questions' AND COLUMN_NAME='quiz_id' AND REFERENCED_TABLE_NAME IS NOT NULL LIMIT 1");
                if ($fk2) {
                    dbExecute("ALTER TABLE training_quiz_questions DROP FOREIGN KEY `{$fk2['CONSTRAINT_NAME']}`");
                }
                dbExecute("ALTER TABLE training_quiz_questions MODIFY quiz_id INT NULL");
                if ($fk2) {
                    dbExecute("ALTER TABLE training_quiz_questions ADD CONSTRAINT `{$fk2['CONSTRAINT_NAME']}` FOREIGN KEY (quiz_id) REFERENCES training_quizzes(id) ON DELETE SET NULL");
                }
            },
        ],

        [
            'version'     => 29,
            'description' => 'Add use_random_pool to training_quizzes',
            'up' => function () {
                $exists = (bool) dbFetchOne(
                    "SELECT COLUMN_NAME FROM INFORMATION_SCHEMA.COLUMNS
                     WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='training_quizzes' AND COLUMN_NAME='use_random_pool'"
                );
                if (!$exists) {
                    dbExecute("ALTER TABLE training_quizzes ADD COLUMN use_random_pool TINYINT(1) NOT NULL DEFAULT 0 AFTER time_limit_minutes");
                }
            },
        ],

        [
            'version'     => 30,
            'description' => 'Schema consolidation — add missing tables, columns, and seed data for v3.39',
            'up' => function () {
                $checkCol = function ($table, $column) {
                    return (bool) dbFetchOne(
                        "SELECT COLUMN_NAME FROM INFORMATION_SCHEMA.COLUMNS
                         WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?",
                        [$table, $column]
                    );
                };
                $tableExists = function ($table) {
                    return (bool) dbFetchOne(
                        "SELECT TABLE_NAME FROM INFORMATION_SCHEMA.TABLES
                         WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?",
                        [$table]
                    );
                };

                // ── Missing columns on users ──
                if (!$checkCol('users', 'profile_photo')) {
                    dbExecute("ALTER TABLE users ADD COLUMN profile_photo VARCHAR(255) NULL DEFAULT NULL AFTER phone");
                }
                if (!$checkCol('users', 'position_id')) {
                    dbExecute("ALTER TABLE users ADD COLUMN position_id INT UNSIGNED NULL AFTER volunteer_type");
                }
                if (!$checkCol('users', 'warehouse_id')) {
                    dbExecute("ALTER TABLE users ADD COLUMN warehouse_id INT UNSIGNED NULL AFTER department_id");
                }
                if (!$checkCol('users', 'newsletter_unsubscribed')) {
                    dbExecute("ALTER TABLE users ADD COLUMN newsletter_unsubscribed TINYINT(1) NOT NULL DEFAULT 0 AFTER deleted_by");
                }

                // ── Missing columns on departments ──
                if (!$checkCol('departments', 'has_inventory')) {
                    dbExecute("ALTER TABLE departments ADD COLUMN has_inventory TINYINT(1) DEFAULT 0 AFTER is_active");
                }
                if (!$checkCol('departments', 'inventory_settings')) {
                    dbExecute("ALTER TABLE departments ADD COLUMN inventory_settings JSON NULL AFTER has_inventory");
                }

                // ── Missing column on missions ──
                if (!$checkCol('missions', 'responsible_user_id')) {
                    dbExecute("ALTER TABLE missions ADD COLUMN responsible_user_id INT UNSIGNED NULL AFTER created_by");
                }

                // ── Missing columns on tasks ──
                if (!$checkCol('tasks', 'progress')) {
                    dbExecute("ALTER TABLE tasks ADD COLUMN progress INT DEFAULT 0 AFTER status");
                }
                if (!$checkCol('tasks', 'responsible_user_id')) {
                    dbExecute("ALTER TABLE tasks ADD COLUMN responsible_user_id INT UNSIGNED NULL AFTER created_by");
                }

                // ── volunteer_documents table ──
                if (!$tableExists('volunteer_documents')) {
                    dbExecute("CREATE TABLE volunteer_documents (
                        id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                        user_id INT UNSIGNED NOT NULL,
                        label VARCHAR(255) NOT NULL,
                        original_name VARCHAR(255) NOT NULL,
                        stored_name VARCHAR(255) NOT NULL,
                        mime_type VARCHAR(100) NOT NULL,
                        file_size INT NOT NULL DEFAULT 0,
                        uploaded_by INT UNSIGNED NOT NULL,
                        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                        KEY idx_vd_user_id (user_id),
                        FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
                        FOREIGN KEY (uploaded_by) REFERENCES users(id) ON DELETE CASCADE
                    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
                }

                // ── volunteer_positions table ──
                if (!$tableExists('volunteer_positions')) {
                    dbExecute("CREATE TABLE volunteer_positions (
                        id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                        name VARCHAR(100) NOT NULL,
                        color VARCHAR(20) DEFAULT 'secondary',
                        icon VARCHAR(50) NULL,
                        description TEXT NULL,
                        is_active TINYINT(1) DEFAULT 1,
                        sort_order INT DEFAULT 0,
                        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                        updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
                    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
                    dbExecute("INSERT IGNORE INTO volunteer_positions (id, name, color, icon, sort_order) VALUES
                        (1, 'Υπεύθυνος Τμήματος', 'primary', 'bi-person-lines-fill', 1),
                        (2, 'Υπεύθυνος Γραμματείας', 'info', 'bi-envelope-paper', 2),
                        (3, 'Εκπαιδευτής', 'success', 'bi-mortarboard', 3),
                        (4, 'Ταμίας', 'warning', 'bi-cash-coin', 4)");
                }

                // ── inventory_shelf_items table ──
                if (!$tableExists('inventory_shelf_items')) {
                    dbExecute("CREATE TABLE inventory_shelf_items (
                        id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                        name VARCHAR(255) NOT NULL,
                        quantity INT NOT NULL DEFAULT 1,
                        shelf VARCHAR(100) NULL,
                        expiry_date DATE NULL,
                        notes TEXT NULL,
                        department_id INT UNSIGNED NULL,
                        sort_order INT DEFAULT 0,
                        created_by INT UNSIGNED NULL,
                        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                        updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                        FOREIGN KEY (department_id) REFERENCES departments(id) ON DELETE SET NULL,
                        FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE SET NULL,
                        INDEX idx_expiry (expiry_date),
                        INDEX idx_shelf (shelf),
                        INDEX idx_department (department_id)
                    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
                }

                // ── shelf_expiry_reminder_days setting ──
                $s = dbFetchOne("SELECT setting_key FROM settings WHERE setting_key = 'shelf_expiry_reminder_days'");
                if (!$s) {
                    dbInsert("INSERT INTO settings (setting_key, setting_value) VALUES ('shelf_expiry_reminder_days', '30')");
                }

                // ── Missing email templates (task-related + mission_needs_volunteers) ──
                // Helper: wrap content in styled email layout
                $wrap30 = function($headerBg, $icon, $title, $body) {
                    return '<div style="background:#eef2f7;padding:28px 0 40px;font-family:Helvetica Neue,Arial,sans-serif;"><div style="max-width:600px;margin:0 auto;"><div style="background:'.$headerBg.';padding:30px 40px 26px;border-radius:12px 12px 0 0;text-align:center;">{{logo_html}}<p style="color:rgba(255,255,255,0.7);font-size:11px;letter-spacing:2px;text-transform:uppercase;margin:0 0 8px;">{{app_name}}</p><div style="font-size:36px;line-height:1;margin:0 0 8px;">'.$icon.'</div><h1 style="color:#fff;margin:0;font-size:23px;font-weight:700;line-height:1.3;">'.$title.'</h1></div><div style="background:#fff;padding:36px 40px 40px;border-radius:0 0 12px 12px;box-shadow:0 4px 20px rgba(0,0,0,0.07);">'.$body.'</div><div style="text-align:center;padding:18px 0 0;color:#9ca3af;font-size:12px;line-height:1.9;"><p style="margin:0;"><strong style="color:#6b7280;">{{app_name}}</strong> &bull; Σύστημα Διαχείρισης Εθελοντών</p><p style="margin:0;">Αυτό το μήνυμα στάλθηκε αυτόματα από το σύστημα.</p></div></div></div>';
                };
                $info30 = function($borderColor, $rows) {
                    $html = '<div style="background:#f9fafb;border-left:4px solid '.$borderColor.';padding:2px 20px;border-radius:0 8px 8px 0;margin:20px 0;">';
                    $last = count($rows) - 1;
                    foreach ($rows as $i => $row) {
                        $border = $i < $last ? 'border-bottom:1px solid #f3f4f6;' : '';
                        $html .= '<div style="padding:7px 0;font-size:14px;'.$border.'"><span style="color:#9ca3af;display:inline-block;min-width:140px;">'.$row[0].':</span><span style="color:#111827;font-weight:600;">'.$row[1].'</span></div>';
                    }
                    $html .= '</div>';
                    return $html;
                };
                $btn30 = function($bg, $text, $url = '{{login_url}}') {
                    return '<div style="text-align:center;margin:28px 0 4px;"><a href="'.$url.'" style="background:'.$bg.';color:#ffffff;text-decoration:none;padding:13px 38px;border-radius:8px;font-size:15px;font-weight:700;display:inline-block;letter-spacing:0.3px;">'.$text.'</a></div>';
                };
                $greet30 = '<h2 style="color:#1f2937;font-size:18px;font-weight:700;margin:0 0 14px;">Γεια σας {{user_name}},</h2>';
                $p30 = function($text) { return '<p style="color:#4b5563;line-height:1.65;font-size:15px;margin:0 0 14px;">'.$text.'</p>'; };
                $alert30 = function($bg, $border, $color, $text) { return '<div style="background:'.$bg.';border:1px solid '.$border.';border-radius:8px;padding:14px 20px;margin:20px 0;"><p style="color:'.$color.';font-size:14px;font-weight:600;margin:0;">'.$text.'</p></div>'; };

                $taskTemplates = [
                    ['task_assigned', 'Ανάθεση Εργασίας', 'Νέα Εργασία: {{task_title}}',
                     $wrap30('#4f46e5', '&#128203;', 'Νέα Ανάθεση Εργασίας',
                        $greet30.$p30('Σας ανατέθηκε μια νέα εργασία από τον/την <strong>{{assigned_by}}</strong>. Παρακαλούμε ελέγξτε τις λεπτομέρειες παρακάτω.').$info30('#4f46e5', [['Εργασία','{{task_title}}'],['Περιγραφή','{{task_description}}'],['Προτεραιότητα','{{task_priority}}'],['Προθεσμία','{{task_deadline}}']]).$p30('Μπορείτε να δείτε τις λεπτομέρειες της εργασίας συνδεόμενοι στο σύστημα.').$btn30('#4f46e5','Δείτε την Εργασία')),
                     'Αποστέλλεται όταν ανατίθεται εργασία', 'user_name, task_title, task_description, task_priority, task_deadline, assigned_by'],
                    ['task_comment', 'Σχόλιο σε Εργασία', 'Νέο Σχόλιο: {{task_title}}',
                     $wrap30('#3b82f6', '&#128172;', 'Νέο Σχόλιο στην Εργασία',
                        $greet30.$p30('Ο/Η <strong>{{commented_by}}</strong> πρόσθεσε ένα νέο σχόλιο στην εργασία "<strong>{{task_title}}</strong>".').'<div style="background:#f0f4ff;border-left:4px solid #3b82f6;padding:16px 20px;border-radius:0 8px 8px 0;margin:20px 0;"><p style="color:#1e40af;font-size:14px;line-height:1.65;margin:0;font-style:italic;">{{comment}}</p></div>'.$p30('Συνδεθείτε στο σύστημα για να δείτε την εργασία και να απαντήσετε.').$btn30('#3b82f6','Δείτε την Εργασία')),
                     'Αποστέλλεται όταν προστίθεται σχόλιο', 'user_name, task_title, comment, commented_by'],
                    ['task_deadline_reminder', 'Υπενθύμιση Προθεσμίας', 'Υπενθύμιση: {{task_title}} λήγει σύντομα',
                     $wrap30('#f97316', '&#9200;', 'Υπενθύμιση Προθεσμίας Εργασίας',
                        $greet30.$p30('Σας υπενθυμίζουμε ότι η εργασία "<strong>{{task_title}}</strong>" λήγει σε <strong>λιγότερο από 24 ώρες</strong>.').$info30('#f97316', [['Εργασία','{{task_title}}'],['Προθεσμία','{{task_deadline}}'],['Κατάσταση','{{task_status}}'],['Πρόοδος','{{task_progress}}%']]).$alert30('#fff7ed','#fed7aa','#c2410c','⏰ Η προθεσμία πλησιάζει — παρακαλούμε ολοκληρώστε την εργασία εγκαίρως.').$btn30('#f97316','Δείτε την Εργασία')),
                     'Αποστέλλεται 24h πριν τη λήξη', 'user_name, task_title, task_deadline, task_status, task_progress'],
                    ['task_status_changed', 'Αλλαγή Κατάστασης Εργασίας', 'Αλλαγή: {{task_title}}',
                     $wrap30('#8b5cf6', '&#128260;', 'Αλλαγή Κατάστασης Εργασίας',
                        $greet30.$p30('Ο/Η <strong>{{changed_by}}</strong> άλλαξε την κατάσταση της εργασίας "<strong>{{task_title}}</strong>".').'<div style="text-align:center;margin:24px 0;padding:20px;background:#f9fafb;border-radius:8px;"><span style="background:#fef2f2;color:#991b1b;padding:6px 14px;border-radius:6px;font-size:14px;font-weight:600;text-decoration:line-through;">{{old_status}}</span><span style="display:inline-block;margin:0 16px;color:#9ca3af;font-size:20px;">→</span><span style="background:#dcfce7;color:#166534;padding:6px 14px;border-radius:6px;font-size:14px;font-weight:600;">{{new_status}}</span></div>'.$p30('Συνδεθείτε στο σύστημα για να δείτε τις λεπτομέρειες.').$btn30('#8b5cf6','Δείτε την Εργασία')),
                     'Αποστέλλεται όταν αλλάζει η κατάσταση', 'user_name, task_title, old_status, new_status, changed_by'],
                    ['task_subtask_completed', 'Ολοκλήρωση Υποεργασίας', 'Ολοκληρώθηκε: {{subtask_title}}',
                     $wrap30('#22c55e', '&#9989;', 'Ολοκλήρωση Υποεργασίας',
                        $greet30.$p30('Ο/Η <strong>{{completed_by}}</strong> ολοκλήρωσε μια υποεργασία στην εργασία "<strong>{{task_title}}</strong>".').$info30('#22c55e', [['Υποεργασία','{{subtask_title}}'],['Εργασία','{{task_title}}']]).$alert30('#f0fdf4','#bbf7d0','#166534','✅ Η υποεργασία έχει σημανθεί ως ολοκληρωμένη.').$p30('Συνδεθείτε στο σύστημα για να δείτε την πρόοδο της εργασίας.').$btn30('#22c55e','Δείτε την Εργασία')),
                     'Αποστέλλεται όταν ολοκληρώνεται υποεργασία', 'user_name, task_title, subtask_title, completed_by'],
                    ['mission_needs_volunteers', 'Αποστολή Χρειάζεται Εθελοντές', 'Η αποστολή {{mission_title}} χρειάζεται εθελοντές!',
                     $wrap30('#dc2626', '&#128680;', 'Χρειάζονται Εθελοντές!',
                        $greet30.$p30('Η αποστολή "<strong>{{mission_title}}</strong>" χρειάζεται <strong>επειγόντως</strong> περισσότερους εθελοντές!').$info30('#dc2626', [['Αποστολή','{{mission_title}}'],['Ημερομηνία','{{mission_date}}'],['Θέσεις Ανοιχτές','{{available_spots}}'],['Συνολικές Θέσεις','{{total_spots}}']]).$alert30('#fef2f2','#fecaca','#dc2626','🚨 Η βοήθειά σας χρειάζεται! Κάθε εθελοντής κάνει τη διαφορά.').$p30('Αν ενδιαφέρεστε να συμμετέχετε, παρακαλούμε συνδεθείτε στο σύστημα και κάντε αίτηση συμμετοχής.').$btn30('#dc2626','Δηλώστε Συμμετοχή')),
                     'Αποστέλλεται για αποστολές χωρίς αρκετούς εθελοντές', '{{app_name}}, {{user_name}}, {{mission_title}}, {{mission_description}}, {{mission_url}}'],
                    ['shelf_expiry_reminder', 'Υπενθύμιση Λήξης Ραφιών Αποθήκης', 'Υπενθύμιση: Είδη Αποθήκης Λήγουν ή Έχουν Λήξει',
                     $wrap30('#d97706', '&#128230;', 'Υπενθύμιση Λήξης Ραφιών Αποθήκης',
                        $greet30.$p30('Υπάρχουν είδη αποθήκης που πλησιάζουν ή έχουν ξεπεράσει την ημερομηνία λήξης τους.').$info30('#d97706', [['Ληγμένα Είδη','{{expired_count}}'],['Κοντά σε Λήξη (εντός {{threshold_days}} ημερών)','{{expiring_count}}']]).'<div style="background:#f9fafb;border-radius:8px;padding:16px 20px;margin:20px 0;"><p style="color:#6b7280;font-size:13px;font-weight:600;text-transform:uppercase;letter-spacing:1px;margin:0 0 8px;">Λεπτομέρειες:</p><pre style="background:#fff;border:1px solid #e5e7eb;border-radius:6px;padding:12px 16px;font-size:13px;color:#374151;margin:0;white-space:pre-wrap;word-break:break-word;">{{details}}</pre></div>'.$p30('Συνδεθείτε στο σύστημα για να ελέγξετε τα είδη.').$btn30('#d97706','Διαχείριση Αποθήκης')),
                     'Αποστέλλεται όταν υπάρχουν ληγμένα ή υπό λήξη υλικά ραφιού', 'user_name, expired_count, expiring_count, details, threshold_days'],
                ];
                foreach ($taskTemplates as $t) {
                    $exists = dbFetchOne("SELECT id FROM email_templates WHERE code = ?", [$t[0]]);
                    if (!$exists) {
                        dbInsert(
                            "INSERT INTO email_templates (code, name, subject, body_html, description, available_variables) VALUES (?, ?, ?, ?, ?, ?)",
                            $t
                        );
                    }
                }

                // ── Missing notification_settings entries ──
                $notifCodes = [
                    ['task_assigned', 'Ανάθεση Εργασίας', 'Όταν ανατίθεται εργασία σε εθελοντή', 1],
                    ['task_comment', 'Σχόλιο σε Εργασία', 'Όταν προστίθεται σχόλιο σε εργασία', 1],
                    ['task_deadline_reminder', 'Υπενθύμιση Προθεσμίας', 'Όταν πλησιάζει η προθεσμία εργασίας', 1],
                    ['task_status_changed', 'Αλλαγή Κατάστασης Εργασίας', 'Όταν αλλάζει η κατάσταση εργασίας', 1],
                    ['task_subtask_completed', 'Ολοκλήρωση Υποεργασίας', 'Όταν ολοκληρώνεται υποεργασία', 1],
                    ['mission_needs_volunteers', 'Αποστολή Χρειάζεται Εθελοντές', 'Όταν αποστολή πλησιάζει χωρίς αρκετούς εθελοντές', 1],
                    ['shelf_expiry_reminder', 'Ειδοποίηση Λήξης Υλικών Ραφιού', 'Όταν υπάρχουν ληγμένα ή υπό λήξη υλικά ραφιού', 1],
                ];
                foreach ($notifCodes as $n) {
                    $exists = dbFetchOne("SELECT id FROM notification_settings WHERE code = ?", [$n[0]]);
                    if (!$exists) {
                        $tmplId = dbFetchValue("SELECT id FROM email_templates WHERE code = ?", [$n[0]]);
                        dbInsert(
                            "INSERT INTO notification_settings (code, name, description, email_enabled, email_template_id) VALUES (?, ?, ?, ?, ?)",
                            [$n[0], $n[1], $n[2], $n[3], $tmplId]
                        );
                    }
                }
            },
        ],

        [
            'version'     => 31,
            'description' => 'Add citizens and citizen_certificates tables',
            'up' => function () {
                $tableExists = function ($table) {
                    return (bool) dbFetchOne(
                        "SELECT TABLE_NAME FROM INFORMATION_SCHEMA.TABLES
                         WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?",
                        [$table]
                    );
                };

                if (!$tableExists('citizens')) {
                    dbExecute("CREATE TABLE citizens (
                        id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                        first_name_gr VARCHAR(100) NOT NULL COMMENT 'Όνομα (Ελληνικά)',
                        last_name_gr VARCHAR(100) NOT NULL COMMENT 'Επίθετο (Ελληνικά)',
                        first_name_lat VARCHAR(100) NULL COMMENT 'Όνομα (Λατινικά)',
                        last_name_lat VARCHAR(100) NULL COMMENT 'Επίθετο (Λατινικά)',
                        birth_date DATE NULL COMMENT 'Ημερομηνία γέννησης',
                        email VARCHAR(255) NULL,
                        phone VARCHAR(30) NULL,
                        contact_done TINYINT(1) NOT NULL DEFAULT 0 COMMENT 'Επικοινωνία',
                        payment_done TINYINT(1) NOT NULL DEFAULT 0 COMMENT 'Πληρωμή',
                        completed TINYINT(1) NOT NULL DEFAULT 0 COMMENT 'Έχει ολοκληρώσει',
                        notes TEXT NULL,
                        created_by INT UNSIGNED NULL,
                        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                        updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                        INDEX idx_citizens_name_gr (last_name_gr, first_name_gr),
                        INDEX idx_citizens_email (email)
                    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
                }

                if (!$tableExists('citizen_certificates')) {
                    dbExecute("CREATE TABLE citizen_certificates (
                        id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                        first_name VARCHAR(100) NOT NULL COMMENT 'Όνομα',
                        last_name VARCHAR(100) NOT NULL COMMENT 'Επίθετο',
                        father_name VARCHAR(100) NULL COMMENT 'Όνομα Πατρός',
                        birth_date DATE NULL COMMENT 'Ημερομηνία γέννησης',
                        issue_date DATE NULL COMMENT 'Ημ. Έκδοσης',
                        expiry_date DATE NULL COMMENT 'Ημ. Λήξης',
                        notes TEXT NULL,
                        created_by INT UNSIGNED NULL,
                        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                        updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                        INDEX idx_cc_name (last_name, first_name),
                        INDEX idx_cc_expiry (expiry_date)
                    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
                }
            },
        ],

        [
            'version'     => 32,
            'description' => 'Add citizen_certificate_types table and certificate_type_id column',
            'up' => function () {
                $tableExists = function ($table) {
                    return (bool) dbFetchOne(
                        "SELECT TABLE_NAME FROM INFORMATION_SCHEMA.TABLES
                         WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?",
                        [$table]
                    );
                };
                $checkCol = function ($table, $column) {
                    return (bool) dbFetchOne(
                        "SELECT COLUMN_NAME FROM INFORMATION_SCHEMA.COLUMNS
                         WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?",
                        [$table, $column]
                    );
                };

                if (!$tableExists('citizen_certificate_types')) {
                    dbExecute("CREATE TABLE citizen_certificate_types (
                        id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                        name VARCHAR(150) NOT NULL,
                        description TEXT NULL,
                        is_active TINYINT(1) NOT NULL DEFAULT 1,
                        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                        updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
                    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
                }

                if (!$checkCol('citizen_certificates', 'certificate_type_id')) {
                    dbExecute("ALTER TABLE citizen_certificates ADD COLUMN certificate_type_id INT UNSIGNED NULL AFTER id, ADD INDEX idx_cc_type (certificate_type_id)");
                }
            },
        ],

        [
            'version'     => 33,
            'description' => 'Add email + reminder columns to citizen_certificates, email templates & notification settings for citizen cert expiry',
            'up' => function () {
                $checkCol = function ($table, $column) {
                    return (bool) dbFetchOne(
                        "SELECT COLUMN_NAME FROM INFORMATION_SCHEMA.COLUMNS
                         WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?",
                        [$table, $column]
                    );
                };

                // Add email column
                if (!$checkCol('citizen_certificates', 'email')) {
                    dbExecute("ALTER TABLE citizen_certificates ADD COLUMN email VARCHAR(255) NULL AFTER expiry_date");
                }

                // Add reminder tracking columns
                $reminderCols = ['reminder_sent_3m', 'reminder_sent_1m', 'reminder_sent_1w', 'reminder_sent_expired'];
                foreach ($reminderCols as $col) {
                    if (!$checkCol('citizen_certificates', $col)) {
                        dbExecute("ALTER TABLE citizen_certificates ADD COLUMN {$col} TINYINT(1) NOT NULL DEFAULT 0");
                    }
                }

                // Insert email templates for citizen cert expiry
                // Helper: wrap content in styled email layout
                $wrap = function($headerBg, $icon, $title, $body) {
                    return '<div style="background:#eef2f7;padding:28px 0 40px;font-family:Helvetica Neue,Arial,sans-serif;"><div style="max-width:600px;margin:0 auto;"><div style="background:'.$headerBg.';padding:30px 40px 26px;border-radius:12px 12px 0 0;text-align:center;">{{logo_html}}<p style="color:rgba(255,255,255,0.7);font-size:11px;letter-spacing:2px;text-transform:uppercase;margin:0 0 8px;">{{app_name}}</p><div style="font-size:36px;line-height:1;margin:0 0 8px;">'.$icon.'</div><h1 style="color:#fff;margin:0;font-size:23px;font-weight:700;line-height:1.3;">'.$title.'</h1></div><div style="background:#fff;padding:36px 40px 40px;border-radius:0 0 12px 12px;box-shadow:0 4px 20px rgba(0,0,0,0.07);">'.$body.'</div><div style="text-align:center;padding:18px 0 0;color:#9ca3af;font-size:12px;line-height:1.9;"><p style="margin:0;"><strong style="color:#6b7280;">{{app_name}}</strong> &bull; Σύστημα Διαχείρισης Εθελοντών</p><p style="margin:0;">Αυτό το μήνυμα στάλθηκε αυτόματα από το σύστημα.</p></div></div></div>';
                };
                $certBlock = function($borderColor) {
                    return '<div style="background:#f9fafb;border-left:4px solid '.$borderColor.';padding:2px 20px;border-radius:0 8px 8px 0;margin:20px 0;"><div style="padding:7px 0;font-size:14px;border-bottom:1px solid #f3f4f6;"><span style="color:#9ca3af;display:inline-block;min-width:140px;">Πιστοποιητικό:</span><span style="color:#111827;font-weight:600;">{{certificate_type}}</span></div><div style="padding:7px 0;font-size:14px;border-bottom:1px solid #f3f4f6;"><span style="color:#9ca3af;display:inline-block;min-width:140px;">Ημ. Λήξης:</span><span style="color:#111827;font-weight:600;">{{expiry_date}}</span></div><div style="padding:7px 0;font-size:14px;"><span style="color:#9ca3af;display:inline-block;min-width:140px;">Υπόλοιπες Ημέρες:</span><span style="color:#111827;font-weight:600;">{{days_remaining}} ημέρες</span></div></div>';
                };
                $btn = function($bg, $text) {
                    return '<div style="text-align:center;margin:28px 0 4px;"><a href="{{login_url}}" style="background:'.$bg.';color:#ffffff;text-decoration:none;padding:13px 38px;border-radius:8px;font-size:15px;font-weight:700;display:inline-block;letter-spacing:0.3px;">'.$text.'</a></div>';
                };

                $templates = [
                    [
                        'code' => 'citizen_cert_expiry_3months',
                        'name' => 'Λήξη Πιστοποιητικού Πολίτη (3 μήνες)',
                        'subject' => 'Υπενθύμιση: Το πιστοποιητικό σας λήγει σε 3 μήνες',
                        'body_html' => $wrap('#0ea5e9', '&#128203;', 'Υπενθύμιση Λήξης Πιστοποιητικού',
                            '<h2 style="color:#1f2937;font-size:18px;font-weight:700;margin:0 0 14px;">Αγαπητέ/ή {{citizen_name}},</h2><p style="color:#4b5563;line-height:1.65;font-size:15px;margin:0 0 14px;">Σας ενημερώνουμε ότι το πιστοποιητικό σας πλησιάζει στην ημερομηνία λήξης του. Παρακαλούμε ξεκινήστε τη διαδικασία ανανέωσής του εγκαίρως.</p>'.$certBlock('#0ea5e9').'<p style="color:#4b5563;line-height:1.65;font-size:15px;margin:0 0 14px;">Διαθέτετε ακόμη αρκετό χρόνο για να ολοκληρώσετε τη διαδικασία ανανέωσης.</p>'.$btn('#0ea5e9','Σύνδεση στο Σύστημα')),
                        'description' => 'Αποστέλλεται 3 μήνες πριν τη λήξη πιστοποιητικού πολίτη',
                    ],
                    [
                        'code' => 'citizen_cert_expiry_1month',
                        'name' => 'Λήξη Πιστοποιητικού Πολίτη (1 μήνα)',
                        'subject' => 'Υπενθύμιση: Το πιστοποιητικό σας λήγει σε 1 μήνα',
                        'body_html' => $wrap('#eab308', '&#9888;', 'Το Πιστοποιητικό σας Λήγει Σύντομα',
                            '<h2 style="color:#1f2937;font-size:18px;font-weight:700;margin:0 0 14px;">Αγαπητέ/ή {{citizen_name}},</h2><p style="color:#4b5563;line-height:1.65;font-size:15px;margin:0 0 14px;">Το πιστοποιητικό σας λήγει <strong>σε λιγότερο από 1 μήνα</strong>. Παρακαλούμε φροντίστε άμεσα για την ανανέωσή του.</p>'.$certBlock('#eab308').'<p style="color:#4b5563;line-height:1.65;font-size:15px;margin:0 0 14px;">Μην αφήσετε το πιστοποιητικό σας να λήξει — ξεκινήστε τη διαδικασία ανανέωσης σήμερα.</p>'.$btn('#eab308','Σύνδεση στο Σύστημα')),
                        'description' => 'Αποστέλλεται 1 μήνα πριν τη λήξη πιστοποιητικού πολίτη',
                    ],
                    [
                        'code' => 'citizen_cert_expiry_1week',
                        'name' => 'Λήξη Πιστοποιητικού Πολίτη (1 εβδομάδα)',
                        'subject' => '⚠ Επείγον: Το πιστοποιητικό σας λήγει σε 1 εβδομάδα',
                        'body_html' => $wrap('#f97316', '&#9888;', 'Επείγουσα Υπενθύμιση — Λήξη Πιστοποιητικού',
                            '<h2 style="color:#1f2937;font-size:18px;font-weight:700;margin:0 0 14px;">Αγαπητέ/ή {{citizen_name}},</h2><p style="color:#4b5563;line-height:1.65;font-size:15px;margin:0 0 14px;"><strong style="color:#dc2626;">Επείγουσα ειδοποίηση:</strong> Το πιστοποιητικό σας λήγει <strong>σε μόλις λίγες ημέρες</strong>. Απαιτείται άμεση ενέργεια.</p>'.$certBlock('#f97316').'<div style="background:#fef2f2;border:1px solid #fecaca;border-radius:8px;padding:14px 20px;margin:20px 0;"><p style="color:#dc2626;font-size:14px;font-weight:600;margin:0;">⚠ Αν δεν ανανεωθεί εγκαίρως, το πιστοποιητικό σας θα λήξει και δεν θα είναι έγκυρο.</p></div>'.$btn('#f97316','Σύνδεση στο Σύστημα')),
                        'description' => 'Αποστέλλεται 1 εβδομάδα πριν τη λήξη πιστοποιητικού πολίτη',
                    ],
                    [
                        'code' => 'citizen_cert_expiry_expired',
                        'name' => 'Λήξη Πιστοποιητικού Πολίτη (Ληγμένο)',
                        'subject' => '🔴 Το πιστοποιητικό σας έχει λήξει',
                        'body_html' => $wrap('#dc2626', '&#10060;', 'Το Πιστοποιητικό σας Έληξε',
                            '<h2 style="color:#1f2937;font-size:18px;font-weight:700;margin:0 0 14px;">Αγαπητέ/ή {{citizen_name}},</h2><p style="color:#4b5563;line-height:1.65;font-size:15px;margin:0 0 14px;">Σας ενημερώνουμε ότι το πιστοποιητικό σας <strong style="color:#dc2626;">έχει λήξει</strong>. Παρακαλούμε φροντίστε για την <strong>άμεση ανανέωσή</strong> του.</p><div style="background:#f9fafb;border-left:4px solid #dc2626;padding:2px 20px;border-radius:0 8px 8px 0;margin:20px 0;"><div style="padding:7px 0;font-size:14px;border-bottom:1px solid #f3f4f6;"><span style="color:#9ca3af;display:inline-block;min-width:140px;">Πιστοποιητικό:</span><span style="color:#111827;font-weight:600;">{{certificate_type}}</span></div><div style="padding:7px 0;font-size:14px;border-bottom:1px solid #f3f4f6;"><span style="color:#9ca3af;display:inline-block;min-width:140px;">Ημ. Λήξης:</span><span style="color:#dc2626;font-weight:600;">{{expiry_date}}</span></div><div style="padding:7px 0;font-size:14px;"><span style="color:#9ca3af;display:inline-block;min-width:140px;">Κατάσταση:</span><span style="background:#dc2626;color:#fff;padding:2px 10px;border-radius:4px;font-size:13px;font-weight:600;">ΛΗΓΜΕΝΟ</span></div></div><div style="background:#fef2f2;border:1px solid #fecaca;border-radius:8px;padding:14px 20px;margin:20px 0;"><p style="color:#dc2626;font-size:14px;font-weight:600;margin:0;">🔴 Το πιστοποιητικό δεν είναι πλέον σε ισχύ. Επικοινωνήστε μαζί μας ή ξεκινήστε τη διαδικασία ανανέωσης.</p></div>'.$btn('#dc2626','Σύνδεση στο Σύστημα')),
                        'description' => 'Αποστέλλεται όταν ένα πιστοποιητικό πολίτη λήξει',
                    ],
                ];

                foreach ($templates as $tpl) {
                    $exists = dbFetchValue("SELECT COUNT(*) FROM email_templates WHERE code = ?", [$tpl['code']]);
                    if (!$exists) {
                        dbInsert(
                            "INSERT INTO email_templates (code, name, subject, body_html, description, is_active, created_at, updated_at)
                             VALUES (?, ?, ?, ?, ?, 1, NOW(), NOW())",
                            [$tpl['code'], $tpl['name'], $tpl['subject'], $tpl['body_html'], $tpl['description']]
                        );
                    }
                }

                // Insert notification settings for each template, linking via email_template_id
                $notifCodes = [
                    ['code' => 'citizen_cert_expiry_3months', 'name' => 'Λήξη Πιστοποιητικού Πολίτη (3 μήνες)', 'description' => 'Email 3 μήνες πριν τη λήξη πιστοποιητικού πολίτη'],
                    ['code' => 'citizen_cert_expiry_1month',  'name' => 'Λήξη Πιστοποιητικού Πολίτη (1 μήνα)',  'description' => 'Email 1 μήνα πριν τη λήξη πιστοποιητικού πολίτη'],
                    ['code' => 'citizen_cert_expiry_1week',   'name' => 'Λήξη Πιστοποιητικού Πολίτη (1 εβδομάδα)', 'description' => 'Email 1 εβδομάδα πριν τη λήξη πιστοποιητικού πολίτη'],
                    ['code' => 'citizen_cert_expiry_expired', 'name' => 'Λήξη Πιστοποιητικού Πολίτη (Ληγμένο)', 'description' => 'Email κατά τη λήξη πιστοποιητικού πολίτη'],
                ];

                foreach ($notifCodes as $ns) {
                    $exists = dbFetchValue("SELECT COUNT(*) FROM notification_settings WHERE code = ?", [$ns['code']]);
                    if (!$exists) {
                        // Link to the email template we just inserted
                        $templateId = dbFetchValue("SELECT id FROM email_templates WHERE code = ?", [$ns['code']]);
                        dbInsert(
                            "INSERT INTO notification_settings (code, name, description, email_enabled, email_template_id, created_at, updated_at)
                             VALUES (?, ?, ?, 1, ?, NOW(), NOW())",
                            [$ns['code'], $ns['name'], $ns['description'], $templateId]
                        );
                    }
                }

                // Insert default settings
                $defaultSettings = [
                    'citizen_cert_notify_enabled'  => '0',
                    'citizen_cert_notify_3months'  => '1',
                    'citizen_cert_notify_1month'   => '1',
                    'citizen_cert_notify_1week'    => '1',
                    'citizen_cert_notify_expired'  => '1',
                ];
                foreach ($defaultSettings as $key => $val) {
                    $exists = dbFetchValue("SELECT COUNT(*) FROM settings WHERE setting_key = ?", [$key]);
                    if (!$exists) {
                        dbInsert("INSERT INTO settings (setting_key, setting_value, created_at, updated_at) VALUES (?, ?, NOW(), NOW())", [$key, $val]);
                    }
                }
            },
        ],

        [
            'version'     => 34,
            'description' => 'Re-style all plain email templates to match styled format',
            'up' => function () {
                // Helper functions for styled email layout
                $wrap = function($headerBg, $icon, $title, $body) {
                    return '<div style="background:#eef2f7;padding:28px 0 40px;font-family:Helvetica Neue,Arial,sans-serif;"><div style="max-width:600px;margin:0 auto;"><div style="background:'.$headerBg.';padding:30px 40px 26px;border-radius:12px 12px 0 0;text-align:center;">{{logo_html}}<p style="color:rgba(255,255,255,0.7);font-size:11px;letter-spacing:2px;text-transform:uppercase;margin:0 0 8px;">{{app_name}}</p><div style="font-size:36px;line-height:1;margin:0 0 8px;">'.$icon.'</div><h1 style="color:#fff;margin:0;font-size:23px;font-weight:700;line-height:1.3;">'.$title.'</h1></div><div style="background:#fff;padding:36px 40px 40px;border-radius:0 0 12px 12px;box-shadow:0 4px 20px rgba(0,0,0,0.07);">'.$body.'</div><div style="text-align:center;padding:18px 0 0;color:#9ca3af;font-size:12px;line-height:1.9;"><p style="margin:0;"><strong style="color:#6b7280;">{{app_name}}</strong> &bull; Σύστημα Διαχείρισης Εθελοντών</p><p style="margin:0;">Αυτό το μήνυμα στάλθηκε αυτόματα από το σύστημα.</p></div></div></div>';
                };
                $info = function($borderColor, $rows) {
                    $html = '<div style="background:#f9fafb;border-left:4px solid '.$borderColor.';padding:2px 20px;border-radius:0 8px 8px 0;margin:20px 0;">';
                    $last = count($rows) - 1;
                    foreach ($rows as $i => $row) {
                        $border = $i < $last ? 'border-bottom:1px solid #f3f4f6;' : '';
                        $html .= '<div style="padding:7px 0;font-size:14px;'.$border.'"><span style="color:#9ca3af;display:inline-block;min-width:140px;">'.$row[0].':</span><span style="color:#111827;font-weight:600;">'.$row[1].'</span></div>';
                    }
                    $html .= '</div>';
                    return $html;
                };
                $btn = function($bg, $text, $url = '{{login_url}}') {
                    return '<div style="text-align:center;margin:28px 0 4px;"><a href="'.$url.'" style="background:'.$bg.';color:#ffffff;text-decoration:none;padding:13px 38px;border-radius:8px;font-size:15px;font-weight:700;display:inline-block;letter-spacing:0.3px;">'.$text.'</a></div>';
                };
                $greet = '<h2 style="color:#1f2937;font-size:18px;font-weight:700;margin:0 0 14px;">Γεια σας {{user_name}},</h2>';
                $p = function($text) { return '<p style="color:#4b5563;line-height:1.65;font-size:15px;margin:0 0 14px;">'.$text.'</p>'; };
                $alert = function($bg, $border, $color, $text) { return '<div style="background:'.$bg.';border:1px solid '.$border.';border-radius:8px;padding:14px 20px;margin:20px 0;"><p style="color:'.$color.';font-size:14px;font-weight:600;margin:0;">'.$text.'</p></div>'; };

                $updates = [
                    'task_assigned' => $wrap('#4f46e5', '&#128203;', 'Νέα Ανάθεση Εργασίας',
                        $greet.$p('Σας ανατέθηκε μια νέα εργασία από τον/την <strong>{{assigned_by}}</strong>. Παρακαλούμε ελέγξτε τις λεπτομέρειες παρακάτω.').$info('#4f46e5', [['Εργασία','{{task_title}}'],['Περιγραφή','{{task_description}}'],['Προτεραιότητα','{{task_priority}}'],['Προθεσμία','{{task_deadline}}']]).$p('Μπορείτε να δείτε τις λεπτομέρειες της εργασίας συνδεόμενοι στο σύστημα.').$btn('#4f46e5','Δείτε την Εργασία')),

                    'task_comment' => $wrap('#3b82f6', '&#128172;', 'Νέο Σχόλιο στην Εργασία',
                        $greet.$p('Ο/Η <strong>{{commented_by}}</strong> πρόσθεσε ένα νέο σχόλιο στην εργασία "<strong>{{task_title}}</strong>".').'<div style="background:#f0f4ff;border-left:4px solid #3b82f6;padding:16px 20px;border-radius:0 8px 8px 0;margin:20px 0;"><p style="color:#1e40af;font-size:14px;line-height:1.65;margin:0;font-style:italic;">{{comment}}</p></div>'.$p('Συνδεθείτε στο σύστημα για να δείτε την εργασία και να απαντήσετε.').$btn('#3b82f6','Δείτε την Εργασία')),

                    'task_deadline_reminder' => $wrap('#f97316', '&#9200;', 'Υπενθύμιση Προθεσμίας Εργασίας',
                        $greet.$p('Σας υπενθυμίζουμε ότι η εργασία "<strong>{{task_title}}</strong>" λήγει σε <strong>λιγότερο από 24 ώρες</strong>.').$info('#f97316', [['Εργασία','{{task_title}}'],['Προθεσμία','{{task_deadline}}'],['Κατάσταση','{{task_status}}'],['Πρόοδος','{{task_progress}}%']]).$alert('#fff7ed','#fed7aa','#c2410c','⏰ Η προθεσμία πλησιάζει — παρακαλούμε ολοκληρώστε την εργασία εγκαίρως.').$btn('#f97316','Δείτε την Εργασία')),

                    'task_status_changed' => $wrap('#8b5cf6', '&#128260;', 'Αλλαγή Κατάστασης Εργασίας',
                        $greet.$p('Ο/Η <strong>{{changed_by}}</strong> άλλαξε την κατάσταση της εργασίας "<strong>{{task_title}}</strong>".').'<div style="text-align:center;margin:24px 0;padding:20px;background:#f9fafb;border-radius:8px;"><span style="background:#fef2f2;color:#991b1b;padding:6px 14px;border-radius:6px;font-size:14px;font-weight:600;text-decoration:line-through;">{{old_status}}</span><span style="display:inline-block;margin:0 16px;color:#9ca3af;font-size:20px;">→</span><span style="background:#dcfce7;color:#166534;padding:6px 14px;border-radius:6px;font-size:14px;font-weight:600;">{{new_status}}</span></div>'.$p('Συνδεθείτε στο σύστημα για να δείτε τις λεπτομέρειες.').$btn('#8b5cf6','Δείτε την Εργασία')),

                    'task_subtask_completed' => $wrap('#22c55e', '&#9989;', 'Ολοκλήρωση Υποεργασίας',
                        $greet.$p('Ο/Η <strong>{{completed_by}}</strong> ολοκλήρωσε μια υποεργασία στην εργασία "<strong>{{task_title}}</strong>".').$info('#22c55e', [['Υποεργασία','{{subtask_title}}'],['Εργασία','{{task_title}}']]).$alert('#f0fdf4','#bbf7d0','#166534','✅ Η υποεργασία έχει σημανθεί ως ολοκληρωμένη.').$p('Συνδεθείτε στο σύστημα για να δείτε την πρόοδο της εργασίας.').$btn('#22c55e','Δείτε την Εργασία')),

                    'mission_needs_volunteers' => $wrap('#dc2626', '&#128680;', 'Χρειάζονται Εθελοντές!',
                        $greet.$p('Η αποστολή "<strong>{{mission_title}}</strong>" χρειάζεται <strong>επειγόντως</strong> περισσότερους εθελοντές!').$info('#dc2626', [['Αποστολή','{{mission_title}}'],['Ημερομηνία','{{mission_date}}'],['Θέσεις Ανοιχτές','{{available_spots}}'],['Συνολικές Θέσεις','{{total_spots}}']]).$alert('#fef2f2','#fecaca','#dc2626','🚨 Η βοήθειά σας χρειάζεται! Κάθε εθελοντής κάνει τη διαφορά.').$p('Αν ενδιαφέρεστε να συμμετέχετε, παρακαλούμε συνδεθείτε στο σύστημα και κάντε αίτηση συμμετοχής.').$btn('#dc2626','Δηλώστε Συμμετοχή')),

                    'mission_reminder' => $wrap('#fd7e14', '&#128226;', 'Υπενθύμιση Αποστολής',
                        $greet.$p('Η παρακάτω αποστολή είναι ακόμα <strong>ανοιχτή</strong> και αναζητά εθελοντές:').$info('#fd7e14', [['Αποστολή','{{mission_title}}'],['Περιγραφή','{{mission_description}}']]).$p('Μη χάσετε την ευκαιρία να συμμετέχετε και να κάνετε τη διαφορά!').$btn('#fd7e14','Δείτε την Αποστολή','{{mission_url}}')),

                    'shelf_expiry_reminder' => $wrap('#d97706', '&#128230;', 'Υπενθύμιση Λήξης Ραφιών Αποθήκης',
                        $greet.$p('Υπάρχουν είδη αποθήκης που πλησιάζουν ή έχουν ξεπεράσει την ημερομηνία λήξης τους.').$info('#d97706', [['Ληγμένα Είδη','{{expired_count}}'],['Κοντά σε Λήξη (εντός {{threshold_days}} ημερών)','{{expiring_count}}']]).'<div style="background:#f9fafb;border-radius:8px;padding:16px 20px;margin:20px 0;"><p style="color:#6b7280;font-size:13px;font-weight:600;text-transform:uppercase;letter-spacing:1px;margin:0 0 8px;">Λεπτομέρειες:</p><pre style="background:#fff;border:1px solid #e5e7eb;border-radius:6px;padding:12px 16px;font-size:13px;color:#374151;margin:0;white-space:pre-wrap;word-break:break-word;">{{details}}</pre></div>'.$p('Συνδεθείτε στο σύστημα για να ελέγξετε τα είδη.').$btn('#d97706','Διαχείριση Αποθήκης')),
                ];

                foreach ($updates as $code => $html) {
                    $exists = dbFetchOne("SELECT id FROM email_templates WHERE code = ?", [$code]);
                    if ($exists) {
                        dbExecute("UPDATE email_templates SET body_html = ?, updated_at = NOW() WHERE code = ?", [$html, $code]);
                    }
                }

                // Fix shelf_expiry_reminder name/subject (broken encoding in earlier migration)
                dbExecute("UPDATE email_templates SET name = ?, subject = ?, updated_at = NOW() WHERE code = 'shelf_expiry_reminder'", [
                    'Υπενθύμιση Λήξης Ραφιών Αποθήκης',
                    'Υπενθύμιση: Είδη Αποθήκης Λήγουν ή Έχουν Λήξει'
                ]);
            },
        ],

        [
            'version'     => 35,
            'description' => 'Re-apply all email template styling (retry via PHP parameterized queries)',
            'up' => function () {
                $wrap = function($headerBg, $icon, $title, $body) {
                    return '<div style="background:#eef2f7;padding:28px 0 40px;font-family:Helvetica Neue,Arial,sans-serif;"><div style="max-width:600px;margin:0 auto;"><div style="background:'.$headerBg.';padding:30px 40px 26px;border-radius:12px 12px 0 0;text-align:center;">{{logo_html}}<p style="color:rgba(255,255,255,0.7);font-size:11px;letter-spacing:2px;text-transform:uppercase;margin:0 0 8px;">{{app_name}}</p><div style="font-size:36px;line-height:1;margin:0 0 8px;">'.$icon.'</div><h1 style="color:#fff;margin:0;font-size:23px;font-weight:700;line-height:1.3;">'.$title.'</h1></div><div style="background:#fff;padding:36px 40px 40px;border-radius:0 0 12px 12px;box-shadow:0 4px 20px rgba(0,0,0,0.07);">'.$body.'</div><div style="text-align:center;padding:18px 0 0;color:#9ca3af;font-size:12px;line-height:1.9;"><p style="margin:0;"><strong style="color:#6b7280;">{{app_name}}</strong> &bull; Σύστημα Διαχείρισης Εθελοντών</p><p style="margin:0;">Αυτό το μήνυμα στάλθηκε αυτόματα από το σύστημα.</p></div></div></div>';
                };
                $info = function($borderColor, $rows) {
                    $html = '<div style="background:#f9fafb;border-left:4px solid '.$borderColor.';padding:2px 20px;border-radius:0 8px 8px 0;margin:20px 0;">';
                    $last = count($rows) - 1;
                    foreach ($rows as $i => $row) {
                        $border = $i < $last ? 'border-bottom:1px solid #f3f4f6;' : '';
                        $html .= '<div style="padding:7px 0;font-size:14px;'.$border.'"><span style="color:#9ca3af;display:inline-block;min-width:140px;">'.$row[0].':</span><span style="color:#111827;font-weight:600;">'.$row[1].'</span></div>';
                    }
                    $html .= '</div>';
                    return $html;
                };
                $btn = function($bg, $text, $url = '{{login_url}}') {
                    return '<div style="text-align:center;margin:28px 0 4px;"><a href="'.$url.'" style="background:'.$bg.';color:#ffffff;text-decoration:none;padding:13px 38px;border-radius:8px;font-size:15px;font-weight:700;display:inline-block;letter-spacing:0.3px;">'.$text.'</a></div>';
                };
                $greet = '<h2 style="color:#1f2937;font-size:18px;font-weight:700;margin:0 0 14px;">Γεια σας {{user_name}},</h2>';
                $citizenGreet = '<h2 style="color:#1f2937;font-size:18px;font-weight:700;margin:0 0 14px;">Αγαπητέ/ή {{citizen_name}},</h2>';
                $p = function($text) { return '<p style="color:#4b5563;line-height:1.65;font-size:15px;margin:0 0 14px;">'.$text.'</p>'; };
                $alert = function($bg, $border, $color, $text) { return '<div style="background:'.$bg.';border:1px solid '.$border.';border-radius:8px;padding:14px 20px;margin:20px 0;"><p style="color:'.$color.';font-size:14px;font-weight:600;margin:0;">'.$text.'</p></div>'; };
                $certBlock = function($borderColor) {
                    return '<div style="background:#f9fafb;border-left:4px solid '.$borderColor.';padding:2px 20px;border-radius:0 8px 8px 0;margin:20px 0;"><div style="padding:7px 0;font-size:14px;border-bottom:1px solid #f3f4f6;"><span style="color:#9ca3af;display:inline-block;min-width:140px;">Πιστοποιητικό:</span><span style="color:#111827;font-weight:600;">{{certificate_type}}</span></div><div style="padding:7px 0;font-size:14px;border-bottom:1px solid #f3f4f6;"><span style="color:#9ca3af;display:inline-block;min-width:140px;">Ημ. Λήξης:</span><span style="color:#111827;font-weight:600;">{{expiry_date}}</span></div><div style="padding:7px 0;font-size:14px;"><span style="color:#9ca3af;display:inline-block;min-width:140px;">Υπόλοιπες Ημέρες:</span><span style="color:#111827;font-weight:600;">{{days_remaining}} ημέρες</span></div></div>';
                };

                // All 13 templates: code => [name, subject, body_html]
                $updates = [
                    'task_assigned' => ['Ανάθεση Εργασίας', 'Νέα Εργασία: {{task_title}}',
                        $wrap('#4f46e5', '&#128203;', 'Νέα Ανάθεση Εργασίας',
                            $greet.$p('Σας ανατέθηκε μια νέα εργασία από τον/την <strong>{{assigned_by}}</strong>. Παρακαλούμε ελέγξτε τις λεπτομέρειες παρακάτω.').$info('#4f46e5', [['Εργασία','{{task_title}}'],['Περιγραφή','{{task_description}}'],['Προτεραιότητα','{{task_priority}}'],['Προθεσμία','{{task_deadline}}']]).$p('Μπορείτε να δείτε τις λεπτομέρειες της εργασίας συνδεόμενοι στο σύστημα.').$btn('#4f46e5','Δείτε την Εργασία'))],

                    'task_comment' => ['Σχόλιο σε Εργασία', 'Νέο Σχόλιο στην Εργασία: {{task_title}}',
                        $wrap('#3b82f6', '&#128172;', 'Νέο Σχόλιο στην Εργασία',
                            $greet.$p('Ο/Η <strong>{{commented_by}}</strong> πρόσθεσε ένα νέο σχόλιο στην εργασία "<strong>{{task_title}}</strong>".').'<div style="background:#f0f4ff;border-left:4px solid #3b82f6;padding:16px 20px;border-radius:0 8px 8px 0;margin:20px 0;"><p style="color:#1e40af;font-size:14px;line-height:1.65;margin:0;font-style:italic;">{{comment}}</p></div>'.$p('Συνδεθείτε στο σύστημα για να δείτε την εργασία και να απαντήσετε.').$btn('#3b82f6','Δείτε την Εργασία'))],

                    'task_deadline_reminder' => ['Υπενθύμιση Προθεσμίας', 'Υπενθύμιση: Η εργασία {{task_title}} λήγει σύντομα',
                        $wrap('#f97316', '&#9200;', 'Υπενθύμιση Προθεσμίας Εργασίας',
                            $greet.$p('Σας υπενθυμίζουμε ότι η εργασία "<strong>{{task_title}}</strong>" λήγει σε <strong>λιγότερο από 24 ώρες</strong>.').$info('#f97316', [['Εργασία','{{task_title}}'],['Προθεσμία','{{task_deadline}}'],['Κατάσταση','{{task_status}}'],['Πρόοδος','{{task_progress}}%']]).$alert('#fff7ed','#fed7aa','#c2410c','⏰ Η προθεσμία πλησιάζει — παρακαλούμε ολοκληρώστε την εργασία εγκαίρως.').$btn('#f97316','Δείτε την Εργασία'))],

                    'task_status_changed' => ['Αλλαγή Κατάστασης Εργασίας', 'Αλλαγή Κατάστασης: {{task_title}}',
                        $wrap('#8b5cf6', '&#128260;', 'Αλλαγή Κατάστασης Εργασίας',
                            $greet.$p('Ο/Η <strong>{{changed_by}}</strong> άλλαξε την κατάσταση της εργασίας "<strong>{{task_title}}</strong>".').'<div style="text-align:center;margin:24px 0;padding:20px;background:#f9fafb;border-radius:8px;"><span style="background:#fef2f2;color:#991b1b;padding:6px 14px;border-radius:6px;font-size:14px;font-weight:600;text-decoration:line-through;">{{old_status}}</span><span style="display:inline-block;margin:0 16px;color:#9ca3af;font-size:20px;">→</span><span style="background:#dcfce7;color:#166534;padding:6px 14px;border-radius:6px;font-size:14px;font-weight:600;">{{new_status}}</span></div>'.$p('Συνδεθείτε στο σύστημα για να δείτε τις λεπτομέρειες.').$btn('#8b5cf6','Δείτε την Εργασία'))],

                    'task_subtask_completed' => ['Ολοκλήρωση Υποεργασίας', 'Ολοκληρώθηκε Υποεργασία στην: {{task_title}}',
                        $wrap('#22c55e', '&#9989;', 'Ολοκλήρωση Υποεργασίας',
                            $greet.$p('Ο/Η <strong>{{completed_by}}</strong> ολοκλήρωσε μια υποεργασία στην εργασία "<strong>{{task_title}}</strong>".').$info('#22c55e', [['Υποεργασία','{{subtask_title}}'],['Εργασία','{{task_title}}']]).$alert('#f0fdf4','#bbf7d0','#166534','✅ Η υποεργασία έχει σημανθεί ως ολοκληρωμένη.').$p('Συνδεθείτε στο σύστημα για να δείτε την πρόοδο της εργασίας.').$btn('#22c55e','Δείτε την Εργασία'))],

                    'mission_needs_volunteers' => ['Αποστολή Χρειάζεται Εθελοντές', 'Επείγον: Χρειάζονται Εθελοντές - {{mission_title}}',
                        $wrap('#dc2626', '&#128680;', 'Χρειάζονται Εθελοντές!',
                            $greet.$p('Η αποστολή "<strong>{{mission_title}}</strong>" χρειάζεται <strong>επειγόντως</strong> περισσότερους εθελοντές!').$info('#dc2626', [['Αποστολή','{{mission_title}}'],['Ημερομηνία','{{mission_date}}'],['Θέσεις Ανοιχτές','{{available_spots}}'],['Συνολικές Θέσεις','{{total_spots}}']]).$alert('#fef2f2','#fecaca','#dc2626','🚨 Η βοήθειά σας χρειάζεται! Κάθε εθελοντής κάνει τη διαφορά.').$p('Αν ενδιαφέρεστε να συμμετέχετε, παρακαλούμε συνδεθείτε στο σύστημα και κάντε αίτηση συμμετοχής.').$btn('#dc2626','Δηλώστε Συμμετοχή'))],

                    'mission_reminder' => ['Υπενθύμιση Αποστολής', 'Υπενθύμιση Αποστολής: {{mission_title}}',
                        $wrap('#fd7e14', '&#128226;', 'Υπενθύμιση Αποστολής',
                            $greet.$p('Η παρακάτω αποστολή είναι ακόμα <strong>ανοιχτή</strong> και αναζητά εθελοντές:').$info('#fd7e14', [['Αποστολή','{{mission_title}}'],['Περιγραφή','{{mission_description}}']]).$p('Μη χάσετε την ευκαιρία να συμμετέχετε και να κάνετε τη διαφορά!').$btn('#fd7e14','Δείτε την Αποστολή','{{mission_url}}'))],

                    'shelf_expiry_reminder' => ['Υπενθύμιση Λήξης Ραφιών Αποθήκης', 'Υπενθύμιση: Είδη Αποθήκης Λήγουν ή Έχουν Λήξει',
                        $wrap('#d97706', '&#128230;', 'Υπενθύμιση Λήξης Ραφιών Αποθήκης',
                            $greet.$p('Υπάρχουν είδη αποθήκης που πλησιάζουν ή έχουν ξεπεράσει την ημερομηνία λήξης τους.').$info('#d97706', [['Ληγμένα Είδη','{{expired_count}}'],['Κοντά σε Λήξη (εντός {{threshold_days}} ημερών)','{{expiring_count}}']]).'<div style="background:#f9fafb;border-radius:8px;padding:16px 20px;margin:20px 0;"><p style="color:#6b7280;font-size:13px;font-weight:600;text-transform:uppercase;letter-spacing:1px;margin:0 0 8px;">Λεπτομέρειες:</p><pre style="background:#fff;border:1px solid #e5e7eb;border-radius:6px;padding:12px 16px;font-size:13px;color:#374151;margin:0;white-space:pre-wrap;word-break:break-word;">{{details}}</pre></div>'.$p('Συνδεθείτε στο σύστημα για να ελέγξετε τα είδη.').$btn('#d97706','Διαχείριση Αποθήκης'))],

                    'citizen_cert_expiry_3months' => ['Λήξη Πιστοποιητικού Πολίτη (3 μήνες)', 'Υπενθύμιση: Το πιστοποιητικό σας λήγει σε 3 μήνες',
                        $wrap('#0ea5e9', '&#128203;', 'Υπενθύμιση Λήξης Πιστοποιητικού',
                            $citizenGreet.$p('Σας ενημερώνουμε ότι το πιστοποιητικό σας πλησιάζει στην ημερομηνία λήξης του. Παρακαλούμε ξεκινήστε τη διαδικασία ανανέωσής του εγκαίρως.').$certBlock('#0ea5e9').$p('Διαθέτετε ακόμη αρκετό χρόνο για να ολοκληρώσετε τη διαδικασία ανανέωσης χωρίς πρόβλημα.').$btn('#0ea5e9','Σύνδεση στο Σύστημα'))],

                    'citizen_cert_expiry_1month' => ['Λήξη Πιστοποιητικού Πολίτη (1 μήνα)', 'Υπενθύμιση: Το πιστοποιητικό σας λήγει σε 1 μήνα',
                        $wrap('#eab308', '&#9888;', 'Το Πιστοποιητικό σας Λήγει Σύντομα',
                            $citizenGreet.$p('Το πιστοποιητικό σας λήγει <strong>σε λιγότερο από 1 μήνα</strong>. Παρακαλούμε φροντίστε άμεσα για την ανανέωσή του.').$certBlock('#eab308').$p('Μην αφήσετε το πιστοποιητικό σας να λήξει — ξεκινήστε τη διαδικασία ανανέωσης σήμερα.').$btn('#eab308','Σύνδεση στο Σύστημα'))],

                    'citizen_cert_expiry_1week' => ['Λήξη Πιστοποιητικού Πολίτη (1 εβδομάδα)', '⚠ Επείγον: Το πιστοποιητικό σας λήγει σε 1 εβδομάδα',
                        $wrap('#f97316', '&#9888;', 'Επείγουσα Υπενθύμιση — Λήξη Πιστοποιητικού',
                            $citizenGreet.$p('<strong style="color:#dc2626;">Επείγουσα ειδοποίηση:</strong> Το πιστοποιητικό σας λήγει <strong>σε μόλις λίγες ημέρες</strong>. Απαιτείται άμεση ενέργεια για ανανέωση.').$certBlock('#f97316').$alert('#fef2f2','#fecaca','#dc2626','<span style="font-size:16px;">⚠</span> Αν δεν ανανεωθεί εγκαίρως, το πιστοποιητικό σας θα λήξει και δεν θα είναι έγκυρο.').$btn('#f97316','Σύνδεση στο Σύστημα'))],

                    'citizen_cert_expiry_expired' => ['Λήξη Πιστοποιητικού Πολίτη (Ληγμένο)', '🔴 Το πιστοποιητικό σας έχει λήξει',
                        $wrap('#dc2626', '&#10060;', 'Το Πιστοποιητικό σας Έληξε',
                            $citizenGreet.$p('Σας ενημερώνουμε ότι το πιστοποιητικό σας <strong style="color:#dc2626;">έχει λήξει</strong>. Παρακαλούμε φροντίστε για την <strong>άμεση ανανέωσή</strong> του.').'<div style="background:#f9fafb;border-left:4px solid #dc2626;padding:2px 20px;border-radius:0 8px 8px 0;margin:20px 0;"><div style="padding:7px 0;font-size:14px;border-bottom:1px solid #f3f4f6;"><span style="color:#9ca3af;display:inline-block;min-width:140px;">Πιστοποιητικό:</span><span style="color:#111827;font-weight:600;">{{certificate_type}}</span></div><div style="padding:7px 0;font-size:14px;border-bottom:1px solid #f3f4f6;"><span style="color:#9ca3af;display:inline-block;min-width:140px;">Ημ. Λήξης:</span><span style="color:#dc2626;font-weight:600;">{{expiry_date}}</span></div><div style="padding:7px 0;font-size:14px;"><span style="color:#9ca3af;display:inline-block;min-width:140px;">Κατάσταση:</span><span style="background:#dc2626;color:#fff;padding:2px 10px;border-radius:4px;font-size:13px;font-weight:600;">ΛΗΓΜΕΝΟ</span></div></div>'.$alert('#fef2f2','#fecaca','#dc2626','<span style="font-size:16px;">🔴</span> Το πιστοποιητικό δεν είναι πλέον σε ισχύ. Επικοινωνήστε μαζί μας ή ξεκινήστε τη διαδικασία ανανέωσης.').$btn('#dc2626','Σύνδεση στο Σύστημα'))],

                    'certificate_expiry_reminder' => ['Υπενθύμιση Λήξης Πιστοποιητικού', 'Υπενθύμιση: Το πιστοποιητικό σας «{{certificate_type}}» λήγει σε {{days_remaining}} ημέρες',
                        $wrap('#eab308', '&#128203;', 'Υπενθύμιση Λήξης Πιστοποιητικού',
                            '<h2 style="color:#1f2937;font-size:18px;font-weight:700;margin:0 0 14px;">Αγαπητέ/ή {{user_name}},</h2>'.$p('Σας ενημερώνουμε ότι το πιστοποιητικό σας πλησιάζει στην ημερομηνία λήξης του.').$certBlock('#eab308').$p('Παρακαλούμε φροντίστε για την ανανέωσή του εγκαίρως.').$btn('#eab308','Σύνδεση στο Σύστημα'))],
                ];

                foreach ($updates as $code => $data) {
                    $exists = dbFetchOne("SELECT id FROM email_templates WHERE code = ?", [$code]);
                    if ($exists) {
                        dbExecute("UPDATE email_templates SET body_html = ?, name = ?, subject = ?, updated_at = NOW() WHERE code = ?", [$data[2], $data[0], $data[1], $code]);
                    }
                }
            },
        ],

        [
            'version'     => 36,
            'description' => 'Ensure audit_logs table exists',
            'up' => function () {
                $tableExists = (bool) dbFetchOne(
                    "SELECT TABLE_NAME FROM INFORMATION_SCHEMA.TABLES
                     WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'audit_logs'"
                );
                if (!$tableExists) {
                    dbExecute("CREATE TABLE audit_logs (
                        id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                        user_id INT UNSIGNED NULL,
                        action VARCHAR(50) NOT NULL,
                        table_name VARCHAR(100) NULL,
                        record_id INT UNSIGNED NULL,
                        notes TEXT NULL,
                        ip_address VARCHAR(45) NULL,
                        user_agent TEXT NULL,
                        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                        INDEX idx_audit_user (user_id),
                        INDEX idx_audit_table (table_name, record_id),
                        INDEX idx_audit_action (action),
                        INDEX idx_audit_created (created_at)
                    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
                }
            },
        ],

        [
            'version'     => 36,
            'description' => 'Ensure audit_logs table exists',
            'up' => function () {
                $tableExists = (bool) dbFetchOne(
                    "SELECT TABLE_NAME FROM INFORMATION_SCHEMA.TABLES
                     WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'audit_logs'"
                );
                if (!$tableExists) {
                    dbExecute("CREATE TABLE audit_logs (
                        id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                        user_id INT UNSIGNED NULL,
                        action VARCHAR(50) NOT NULL,
                        table_name VARCHAR(100) NULL,
                        record_id INT UNSIGNED NULL,
                        notes TEXT NULL,
                        ip_address VARCHAR(45) NULL,
                        user_agent TEXT NULL,
                        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                        INDEX idx_audit_user (user_id),
                        INDEX idx_audit_table (table_name, record_id),
                        INDEX idx_audit_action (action),
                        INDEX idx_audit_created (created_at)
                    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
                }
            },
        ],

        [
            'version'     => 37,
            'description' => 'Add missing performance indexes: deleted_at, total_points, attended, expiry, achievements',
            'up' => function () {
                // Helper: add index only if not already present (safe to run multiple times)
                $addIndex = function (string $table, string $indexName, string $columns) {
                    // First check the table exists (guards against optional tables)
                    $tblExists = dbFetchOne(
                        "SELECT TABLE_NAME FROM INFORMATION_SCHEMA.TABLES
                         WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?",
                        [$table]
                    );
                    if (!$tblExists) return;
                    $exists = dbFetchOne(
                        "SELECT INDEX_NAME FROM INFORMATION_SCHEMA.STATISTICS
                         WHERE TABLE_SCHEMA = DATABASE()
                           AND TABLE_NAME   = ?
                           AND INDEX_NAME   = ?",
                        [$table, $indexName]
                    );
                    if (!$exists) {
                        dbExecute("ALTER TABLE `{$table}` ADD INDEX `{$indexName}` ({$columns})");
                    }
                };

                // ── missions ────────────────────────────────────────────────
                // deleted_at: every query has `deleted_at IS NULL` — no index before
                $addIndex('missions', 'idx_missions_deleted_at', 'deleted_at');
                // Covering composite: status + deleted_at + start_datetime
                // covers: WHERE status=? AND deleted_at IS NULL ORDER BY start_datetime
                $addIndex('missions', 'idx_missions_status_del_start', 'status, deleted_at, start_datetime');
                // Urgent missions filter: WHERE is_urgent=1 AND status='OPEN'
                $addIndex('missions', 'idx_missions_urgent', 'is_urgent, status');

                // ── users ───────────────────────────────────────────────────
                // deleted_at: every user listing has `deleted_at IS NULL`
                $addIndex('users', 'idx_users_deleted_at', 'deleted_at');
                // leaderboard ORDER BY total_points DESC
                $addIndex('users', 'idx_users_total_points', 'total_points');
                // Covering composite for volunteer listings (role + is_active + deleted_at)
                $addIndex('users', 'idx_users_role_active_del', 'role, is_active, deleted_at');
                // Admin pending-approval queue: WHERE approval_status='PENDING'
                $addIndex('users', 'idx_users_approval_status', 'approval_status');
                // Newsletter recipient query: WHERE newsletter_unsubscribed=0 AND is_active=1 AND deleted_at IS NULL
                $addIndex('users', 'idx_users_newsletter', 'newsletter_unsubscribed, is_active, deleted_at');

                // ── participation_requests ───────────────────────────────────
                // attended flag: presence in all attendance reports / points calculation
                $addIndex('participation_requests', 'idx_pr_attended', 'attended, shift_id');
                // points_awarded + attended: "which attended rows haven't got points yet"
                $addIndex('participation_requests', 'idx_pr_points_attended', 'points_awarded, attended');
                // Per-volunteer attendance history
                $addIndex('participation_requests', 'idx_pr_vol_attended', 'volunteer_id, attended');

                // ── shifts ──────────────────────────────────────────────────
                // end_time: past-shift queries (WHERE end_time < NOW()), cron, dashboard
                $addIndex('shifts', 'idx_shifts_end_time', 'end_time');
                // Covering range composite for calendar API date-range scan
                $addIndex('shifts', 'idx_shifts_time_mission', 'start_time, end_time, mission_id');

                // ── volunteer_certificates ───────────────────────────────────
                // Cron expiry: WHERE expiry_date BETWEEN ? AND ? AND reminder_sent_30 = 0
                $addIndex('volunteer_certificates', 'idx_vc_expiry', 'expiry_date');
                $addIndex('volunteer_certificates', 'idx_vc_expiry_reminder', 'expiry_date, reminder_sent_30, reminder_sent_7');

                // ── user_achievements ───────────────────────────────────────
                // Achievement notification cron: WHERE notified = 0
                $addIndex('user_achievements', 'idx_ua_notified', 'notified, earned_at');

                // ── volunteer_points ────────────────────────────────────────
                // Covering index for leaderboard SUM: user_id, points, created_at
                $addIndex('volunteer_points', 'idx_vp_user_points', 'user_id, points, created_at');

                // ── notifications ───────────────────────────────────────────
                // Extend to 3-column: user_id + read_at + created_at (unread count + date sort)
                $addIndex('notifications', 'idx_notif_user_read_created', 'user_id, read_at, created_at');

                // ── audit_logs ──────────────────────────────────────────────
                // Combined filter for audit viewer: action + table_name + created_at
                $addIndex('audit_logs', 'idx_audit_action_table_date', 'action, table_name, created_at');
            },
        ],

        [
            'version'     => 38,
            'description' => 'Create complaints table + add missing priority/created_at/user indexes',
            'up' => function () {
                // ── 1. Create complaints table if missing ──────────────────────────
                $tableExists = (bool) dbFetchOne(
                    "SELECT TABLE_NAME FROM INFORMATION_SCHEMA.TABLES
                     WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'complaints'"
                );
                if (!$tableExists) {
                    dbExecute(
                        "CREATE TABLE `complaints` (
                            `id`             INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                            `user_id`        INT UNSIGNED NOT NULL,
                            `mission_id`     INT UNSIGNED NULL,
                            `category`       ENUM('MISSION','EQUIPMENT','BEHAVIOR','ADMIN','OTHER') NOT NULL DEFAULT 'OTHER',
                            `priority`       ENUM('LOW','MEDIUM','HIGH') NOT NULL DEFAULT 'MEDIUM',
                            `subject`        VARCHAR(255) NOT NULL,
                            `body`           TEXT NOT NULL,
                            `status`         ENUM('NEW','IN_REVIEW','RESOLVED','REJECTED') NOT NULL DEFAULT 'NEW',
                            `admin_response` TEXT NULL,
                            `responded_by`   INT UNSIGNED NULL,
                            `responded_at`   DATETIME NULL,
                            `created_at`     TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                            `updated_at`     TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                            FOREIGN KEY (`user_id`)       REFERENCES `users`(`id`)    ON DELETE CASCADE,
                            FOREIGN KEY (`mission_id`)    REFERENCES `missions`(`id`) ON DELETE SET NULL,
                            FOREIGN KEY (`responded_by`)  REFERENCES `users`(`id`)   ON DELETE SET NULL,
                            INDEX `idx_complaint_user`         (`user_id`),
                            INDEX `idx_complaint_status`       (`status`),
                            INDEX `idx_complaint_category`     (`category`),
                            INDEX `idx_complaint_mission`      (`mission_id`),
                            INDEX `idx_complaint_priority`     (`priority`),
                            INDEX `idx_complaint_created`      (`created_at`),
                            INDEX `idx_complaint_user_created` (`user_id`, `created_at`)
                        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
                    );
                } else {
                    // Table exists (e.g. via migrate_complaints.php) — add new indexes only
                    $addIdx = function (string $idxName, string $cols) {
                        $exists = dbFetchOne(
                            "SELECT INDEX_NAME FROM INFORMATION_SCHEMA.STATISTICS
                             WHERE TABLE_SCHEMA = DATABASE()
                               AND TABLE_NAME   = 'complaints'
                               AND INDEX_NAME   = ?",
                            [$idxName]
                        );
                        if (!$exists) {
                            dbExecute("ALTER TABLE `complaints` ADD INDEX `{$idxName}` ({$cols})");
                        }
                    };
                    $addIdx('idx_complaint_priority',     'priority');
                    $addIdx('idx_complaint_created',      'created_at');
                    $addIdx('idx_complaint_user_created', 'user_id, created_at');
                }

                // ── 2. Email templates (safe: ON DUPLICATE KEY touches nothing) ────
                $tplHtml = [
                    'complaint_submitted' => '<div style="font-family:Arial,sans-serif;max-width:600px;margin:0 auto;"><div style="background:#dc2626;color:white;padding:20px;text-align:center;"><h1>&#9888; Νέο Παράπονο Εθελοντή</h1></div><div style="padding:30px;background:#fff;"><h2>Γεια σας {{admin_name}},</h2><p>Ο/Η εθελοντής <strong>{{volunteer_name}}</strong> υπέβαλε νέο παράπονο.</p><ul><li><strong>Θέμα:</strong> {{complaint_subject}}</li><li><strong>Κατηγορία:</strong> {{complaint_category}}</li><li><strong>Προτεραιότητα:</strong> {{complaint_priority}}</li><li><strong>Αποστολή:</strong> {{mission_title}}</li></ul><p>{{complaint_body}}</p><p style="text-align:center;"><a href="{{complaint_url}}" style="background:#dc2626;color:white;padding:12px 28px;text-decoration:none;border-radius:5px;">Δείτε το Παράπονο</a></p></div><div style="padding:12px;background:#f8f9fa;text-align:center;font-size:12px;color:#666;">{{app_name}}</div></div>',
                    'complaint_response'  => '<div style="font-family:Arial,sans-serif;max-width:600px;margin:0 auto;"><div style="background:#16a34a;color:white;padding:20px;text-align:center;"><h1>&#128172; Απάντηση στο Παράπονό σας</h1></div><div style="padding:30px;background:#fff;"><h2>Γεια σας {{user_name}},</h2><p>Λάβαμε το παράπονό σας και σας αποστέλλουμε την απάντησή μας.</p><ul><li><strong>Θέμα:</strong> {{complaint_subject}}</li><li><strong>Νέα Κατάσταση:</strong> {{complaint_status}}</li><li><strong>Απάντηση από:</strong> {{responder_name}}</li></ul><blockquote style="background:#f0fdf4;border-left:4px solid #16a34a;padding:12px 16px;">{{admin_response}}</blockquote><p style="text-align:center;"><a href="{{complaint_url}}" style="background:#16a34a;color:white;padding:12px 28px;text-decoration:none;border-radius:5px;">Δείτε το Παράπονο</a></p></div><div style="padding:12px;background:#f8f9fa;text-align:center;font-size:12px;color:#666;">{{app_name}}</div></div>',
                ];
                $tplMeta = [
                    'complaint_submitted' => [
                        'name'    => 'Νέο Παράπονο (Admin)',
                        'subject' => 'Νέο παράπονο εθελοντή - {{complaint_subject}}',
                        'desc'    => 'Αποστέλλεται στους διαχειριστές όταν υποβάλλεται νέο παράπονο εθελοντή',
                        'vars'    => '{{app_name}}, {{admin_name}}, {{volunteer_name}}, {{complaint_subject}}, {{complaint_category}}, {{complaint_priority}}, {{complaint_body}}, {{mission_title}}, {{complaint_url}}',
                    ],
                    'complaint_response'  => [
                        'name'    => 'Απάντηση Παραπόνου',
                        'subject' => 'Απάντηση στο παράπονό σας: {{complaint_subject}}',
                        'desc'    => 'Αποστέλλεται στον εθελοντή όταν ο διαχειριστής απαντήσει στο παράπονό του',
                        'vars'    => '{{app_name}}, {{user_name}}, {{complaint_subject}}, {{complaint_status}}, {{responder_name}}, {{admin_response}}, {{complaint_url}}',
                    ],
                ];
                foreach ($tplMeta as $code => $meta) {
                    dbExecute(
                        "INSERT INTO email_templates
                            (code, name, subject, body_html, description, available_variables)
                         VALUES (?, ?, ?, ?, ?, ?)
                         ON DUPLICATE KEY UPDATE updated_at = updated_at",
                        [$code, $meta['name'], $meta['subject'], $tplHtml[$code], $meta['desc'], $meta['vars']]
                    );
                }

                // ── 3. Notification settings rows ─────────────────────────────────
                $notifCodes = [
                    'complaint_submitted' => 'Νέο Παράπονο (Admin)',
                    'complaint_response'  => 'Απάντηση Παραπόνου',
                ];
                foreach ($notifCodes as $code => $name) {
                    $tplId = dbFetchValue(
                        "SELECT id FROM email_templates WHERE code = ?", [$code]
                    );
                    dbExecute(
                        "INSERT INTO notification_settings (code, name, email_enabled, email_template_id)
                         VALUES (?, ?, 1, ?)
                         ON DUPLICATE KEY UPDATE updated_at = updated_at",
                        [$code, $name, $tplId]
                    );
                }
            },
        ],

        [
            'version'     => 39,
            'description' => 'Shift swap requests: table, email templates, notification settings',
            'up' => function () {
                // ── 1. Create shift_swap_requests table ──────────────────────────────
                dbExecute(
                    "CREATE TABLE IF NOT EXISTS shift_swap_requests (
                        id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                        participation_id  INT UNSIGNED NOT NULL,
                        from_volunteer_id INT UNSIGNED NOT NULL,
                        to_volunteer_id   INT UNSIGNED NOT NULL,
                        shift_id          INT UNSIGNED NOT NULL,
                        message           TEXT NULL,
                        status ENUM('PENDING_RESPONSE','ACCEPTED','DECLINED','APPROVED','REJECTED','CANCELED')
                               NOT NULL DEFAULT 'PENDING_RESPONSE',
                        to_volunteer_responded_at DATETIME NULL,
                        decided_by INT UNSIGNED NULL,
                        decided_at DATETIME NULL,
                        admin_notes TEXT NULL,
                        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                        updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                        INDEX idx_ssr_shift        (shift_id),
                        INDEX idx_ssr_from_vol     (from_volunteer_id),
                        INDEX idx_ssr_to_vol       (to_volunteer_id),
                        INDEX idx_ssr_status       (status),
                        FOREIGN KEY (participation_id)  REFERENCES participation_requests(id) ON DELETE CASCADE,
                        FOREIGN KEY (from_volunteer_id) REFERENCES users(id) ON DELETE CASCADE,
                        FOREIGN KEY (to_volunteer_id)   REFERENCES users(id) ON DELETE CASCADE,
                        FOREIGN KEY (shift_id)          REFERENCES shifts(id) ON DELETE CASCADE,
                        FOREIGN KEY (decided_by)        REFERENCES users(id) ON DELETE SET NULL
                    )"
                );

                // ── 2. Email templates ────────────────────────────────────────────────
                $templates = [
                    'shift_swap_requested' => [
                        'name'    => 'Αίτημα Αντικατάστασης Βάρδιας',
                        'subject' => 'Αίτημα αντικατάστασης για αποστολή {{mission_title}}',
                        'desc'    => 'Αποστέλλεται στον εθελοντή που ζητήθηκε να καλύψει τη βάρδια',
                        'vars'    => '{{user_name}}, {{requester_name}}, {{mission_title}}, {{shift_date}}, {{shift_time}}, {{message}}',
                        'html'    => '<div style="font-family:Arial,sans-serif"><div style="background:#8e44ad;color:#fff;padding:16px 20px"><h2 style="margin:0">&#128257; Αίτημα Αντικατάστασης</h2></div><div style="padding:20px"><p>Γεια, <strong>{{user_name}}</strong>!</p><p>Ο/Η <strong>{{requester_name}}</strong> σας ζητά να τον/την αντικαταστήσετε στη βάρδια:</p><ul><li><strong>Αποστολή:</strong> {{mission_title}}</li><li><strong>Ημ/νία:</strong> {{shift_date}}</li><li><strong>Ώρα:</strong> {{shift_time}}</li></ul><p>Συνδεθείτε για να αποδεχτείτε ή να αρνηθείτε το αίτημα.</p></div></div>',
                    ],
                    'shift_swap_accepted' => [
                        'name'    => 'Αποδοχή Αιτήματος Αντικατάστασης',
                        'subject' => 'Ο/Η {{replacement_name}} αποδέχτηκε το αίτημα αντικατάστασης',
                        'desc'    => 'Αποστέλλεται στον αιτούντα όταν ο αντικατάστατης αποδεχτεί',
                        'vars'    => '{{user_name}}, {{replacement_name}}, {{mission_title}}, {{shift_date}}, {{shift_time}}',
                        'html'    => '<div style="font-family:Arial,sans-serif"><div style="background:#27ae60;color:#fff;padding:16px 20px"><h2 style="margin:0">&#10003; Αποδοχή Αντικατάστασης</h2></div><div style="padding:20px"><p>Γεια, <strong>{{user_name}}</strong>!</p><p>Ο/Η <strong>{{replacement_name}}</strong> αποδέχτηκε το αίτημά σας για αντικατάσταση στη βάρδια:</p><ul><li><strong>Αποστολή:</strong> {{mission_title}}</li><li><strong>Ημ/νία:</strong> {{shift_date}}</li><li><strong>Ώρα:</strong> {{shift_time}}</li></ul><p>Αναμένεται η τελική έγκριση από τον διαχειριστή.</p></div></div>',
                    ],
                    'shift_swap_approved' => [
                        'name'    => 'Έγκριση Αντικατάστασης Βάρδιας',
                        'subject' => 'Η αντικατάσταση για {{mission_title}} εγκρίθηκε',
                        'desc'    => 'Αποστέλλεται και στους δύο εθελοντές όταν ο διαχειριστής εγκρίνει',
                        'vars'    => '{{user_name}}, {{replacement_name}}, {{mission_title}}, {{shift_date}}, {{shift_time}}',
                        'html'    => '<div style="font-family:Arial,sans-serif"><div style="background:#2980b9;color:#fff;padding:16px 20px"><h2 style="margin:0">&#9989; Αντικατάσταση Εγκρίθηκε</h2></div><div style="padding:20px"><p>Γεια, <strong>{{user_name}}</strong>!</p><p>Η αντικατάσταση για τη βάρδια εγκρίθηκε από τον διαχειριστή:</p><ul><li><strong>Αποστολή:</strong> {{mission_title}}</li><li><strong>Ημ/νία:</strong> {{shift_date}}</li><li><strong>Ώρα:</strong> {{shift_time}}</li></ul></div></div>',
                    ],
                ];

                foreach ($templates as $code => $meta) {
                    dbExecute(
                        "INSERT INTO email_templates
                            (code, name, subject, body_html, description, available_variables)
                         VALUES (?, ?, ?, ?, ?, ?)
                         ON DUPLICATE KEY UPDATE
                            name = VALUES(name), subject = VALUES(subject),
                            body_html = VALUES(body_html), description = VALUES(description),
                            available_variables = VALUES(available_variables)",
                        [$code, $meta['name'], $meta['subject'], $meta['html'], $meta['desc'], $meta['vars']]
                    );
                }

                // ── 3. Notification settings rows ─────────────────────────────────
                $notifSettings = [
                    'shift_swap_requested' => 'Αίτημα αντικατάστασης βάρδιας (προς αντικατάστατη)',
                    'shift_swap_accepted'  => 'Αποδοχή αιτήματος αντικατάστασης (προς αιτούντα)',
                    'shift_swap_approved'  => 'Έγκριση αντικατάστασης (και στους δύο)',
                ];
                foreach ($notifSettings as $code => $name) {
                    $tplId = dbFetchValue(
                        "SELECT id FROM email_templates WHERE code = ?", [$code]
                    );
                    dbExecute(
                        "INSERT INTO notification_settings (code, name, email_enabled, email_template_id)
                         VALUES (?, ?, 1, ?)
                         ON DUPLICATE KEY UPDATE name = VALUES(name), email_template_id = VALUES(email_template_id)",
                        [$code, $name, $tplId]
                    );
                }
            },
        ],

        // v40 — force-fix Greek encoding in shift swap email templates (v39 used \u escapes in single-quoted strings)
        [
            'version'     => 40,
            'description' => 'Fix Greek encoding in shift swap email templates',
            'up' => function () {
                $templates = [
                    'shift_swap_requested' => [
                        'name'    => 'Αίτημα Αντικατάστασης Βάρδιας',
                        'subject' => 'Αίτημα αντικατάστασης για αποστολή {{mission_title}}',
                        'desc'    => 'Αποστέλλεται στον εθελοντή που ζητήθηκε να καλύψει τη βάρδια',
                        'vars'    => '{{user_name}}, {{requester_name}}, {{mission_title}}, {{shift_date}}, {{shift_time}}, {{message}}',
                        'html'    => '<div style="background:#eef2f7;padding:28px 0 40px;font-family:Helvetica Neue,Arial,sans-serif;"><div style="max-width:600px;margin:0 auto;"><div style="background:#8e44ad;padding:30px 40px 26px;border-radius:12px 12px 0 0;text-align:center;">{{logo_html}}<p style="color:rgba(255,255,255,0.7);font-size:11px;letter-spacing:2px;text-transform:uppercase;margin:0 0 8px;">{{app_name}}</p><div style="font-size:36px;line-height:1;margin:0 0 8px;">&#128257;</div><h1 style="color:#fff;margin:0;font-size:23px;font-weight:700;line-height:1.3;">Αίτημα Αντικατάστασης Βάρδιας</h1></div><div style="background:#fff;padding:36px 40px 40px;border-radius:0 0 12px 12px;box-shadow:0 4px 20px rgba(0,0,0,0.07);"><h2 style="color:#1f2937;font-size:18px;font-weight:700;margin:0 0 14px;">Γεια σας {{user_name}},</h2><p style="color:#4b5563;line-height:1.65;font-size:15px;margin:0 0 14px;">Ο/Η <strong>{{requester_name}}</strong> σας ζητά να τον/την αντικαταστήσετε στην παρακάτω βάρδια. Συνδεθείτε για να αποδεχτείτε ή να αρνηθείτε το αίτημα.</p><div style="background:#f9fafb;border-left:4px solid #8e44ad;padding:2px 20px;border-radius:0 8px 8px 0;margin:20px 0;"><div style="padding:7px 0;font-size:14px;border-bottom:1px solid #f3f4f6;"><span style="color:#9ca3af;display:inline-block;min-width:140px;">Αποστολή:</span><span style="color:#111827;font-weight:600;">{{mission_title}}</span></div><div style="padding:7px 0;font-size:14px;border-bottom:1px solid #f3f4f6;"><span style="color:#9ca3af;display:inline-block;min-width:140px;">Ημερομηνία:</span><span style="color:#111827;font-weight:600;">{{shift_date}}</span></div><div style="padding:7px 0;font-size:14px;border-bottom:1px solid #f3f4f6;"><span style="color:#9ca3af;display:inline-block;min-width:140px;">Ώρα:</span><span style="color:#111827;font-weight:600;">{{shift_time}}</span></div><div style="padding:7px 0;font-size:14px;border-bottom:1px solid #f3f4f6;"><span style="color:#9ca3af;display:inline-block;min-width:140px;">Μήνυμα:</span><span style="color:#111827;font-weight:600;">{{message}}</span></div></div></div></div></div>',
                    ],
                    'shift_swap_accepted' => [
                        'name'    => 'Αποδοχή Αιτήματος Αντικατάστασης',
                        'subject' => 'Ο/Η {{replacement_name}} αποδέχτηκε το αίτημα αντικατάστασης',
                        'desc'    => 'Αποστέλλεται στον αιτούντα όταν ο αντικατάστατης αποδεχτεί',
                        'vars'    => '{{user_name}}, {{replacement_name}}, {{mission_title}}, {{shift_date}}, {{shift_time}}',
                        'html'    => '<div style="background:#eef2f7;padding:28px 0 40px;font-family:Helvetica Neue,Arial,sans-serif;"><div style="max-width:600px;margin:0 auto;"><div style="background:#16a34a;padding:30px 40px 26px;border-radius:12px 12px 0 0;text-align:center;">{{logo_html}}<p style="color:rgba(255,255,255,0.7);font-size:11px;letter-spacing:2px;text-transform:uppercase;margin:0 0 8px;">{{app_name}}</p><div style="font-size:36px;line-height:1;margin:0 0 8px;">&#10003;</div><h1 style="color:#fff;margin:0;font-size:23px;font-weight:700;line-height:1.3;">Αποδοχή Αιτήματος Αντικατάστασης</h1></div><div style="background:#fff;padding:36px 40px 40px;border-radius:0 0 12px 12px;box-shadow:0 4px 20px rgba(0,0,0,0.07);"><h2 style="color:#1f2937;font-size:18px;font-weight:700;margin:0 0 14px;">Γεια σας {{user_name}},</h2><p style="color:#4b5563;line-height:1.65;font-size:15px;margin:0 0 14px;">Χαρούμαστε να σας ενημερώσουμε ότι ο/η <strong>{{replacement_name}}</strong> αποδέχτηκε το αίτημά σας για αντικατάσταση στη βάρδια. Αναμένεται η τελική έγκριση από τον διαχειριστή.</p><div style="background:#f9fafb;border-left:4px solid #16a34a;padding:2px 20px;border-radius:0 8px 8px 0;margin:20px 0;"><div style="padding:7px 0;font-size:14px;border-bottom:1px solid #f3f4f6;"><span style="color:#9ca3af;display:inline-block;min-width:140px;">Αποστολή:</span><span style="color:#111827;font-weight:600;">{{mission_title}}</span></div><div style="padding:7px 0;font-size:14px;border-bottom:1px solid #f3f4f6;"><span style="color:#9ca3af;display:inline-block;min-width:140px;">Ημερομηνία:</span><span style="color:#111827;font-weight:600;">{{shift_date}}</span></div><div style="padding:7px 0;font-size:14px;border-bottom:1px solid #f3f4f6;"><span style="color:#9ca3af;display:inline-block;min-width:140px;">Ώρα:</span><span style="color:#111827;font-weight:600;">{{shift_time}}</span></div></div></div></div></div>',
                    ],
                    'shift_swap_approved' => [
                        'name'    => 'Έγκριση Αντικατάστασης Βάρδιας',
                        'subject' => 'Η αντικατάσταση για {{mission_title}} εγκρίθηκε',
                        'desc'    => 'Αποστέλλεται και στους δύο εθελοντές όταν ο διαχειριστής εγκρίνει',
                        'vars'    => '{{user_name}}, {{replacement_name}}, {{mission_title}}, {{shift_date}}, {{shift_time}}',
                        'html'    => '<div style="background:#eef2f7;padding:28px 0 40px;font-family:Helvetica Neue,Arial,sans-serif;"><div style="max-width:600px;margin:0 auto;"><div style="background:#2563eb;padding:30px 40px 26px;border-radius:12px 12px 0 0;text-align:center;">{{logo_html}}<p style="color:rgba(255,255,255,0.7);font-size:11px;letter-spacing:2px;text-transform:uppercase;margin:0 0 8px;">{{app_name}}</p><div style="font-size:36px;line-height:1;margin:0 0 8px;">&#9989;</div><h1 style="color:#fff;margin:0;font-size:23px;font-weight:700;line-height:1.3;">Αντικατάσταση Βάρδιας Εγκρίθηκε</h1></div><div style="background:#fff;padding:36px 40px 40px;border-radius:0 0 12px 12px;box-shadow:0 4px 20px rgba(0,0,0,0.07);"><h2 style="color:#1f2937;font-size:18px;font-weight:700;margin:0 0 14px;">Γεια σας {{user_name}},</h2><p style="color:#4b5563;line-height:1.65;font-size:15px;margin:0 0 14px;">Η αντικατάσταση στη βάρδια έχει εγκριθεί από τον διαχειριστή. Παρακαλούμε ελέγξτε τις ενημερωμένες βάρδιες σας.</p><div style="background:#f9fafb;border-left:4px solid #2563eb;padding:2px 20px;border-radius:0 8px 8px 0;margin:20px 0;"><div style="padding:7px 0;font-size:14px;border-bottom:1px solid #f3f4f6;"><span style="color:#9ca3af;display:inline-block;min-width:140px;">Αποστολή:</span><span style="color:#111827;font-weight:600;">{{mission_title}}</span></div><div style="padding:7px 0;font-size:14px;border-bottom:1px solid #f3f4f6;"><span style="color:#9ca3af;display:inline-block;min-width:140px;">Ημερομηνία:</span><span style="color:#111827;font-weight:600;">{{shift_date}}</span></div><div style="padding:7px 0;font-size:14px;border-bottom:1px solid #f3f4f6;"><span style="color:#9ca3af;display:inline-block;min-width:140px;">Ώρα:</span><span style="color:#111827;font-weight:600;">{{shift_time}}</span></div></div><p style="color:#6b7280;font-size:13px;line-height:1.6;margin:24px 0 0;">Αν έχετε απορίες, επικοινωνήστε με τον διαχειριστή σας.</p></div></div></div>',
                    ],
                ];
                foreach ($templates as $code => $meta) {
                    dbExecute(
                        "UPDATE email_templates
                         SET name=?, subject=?, description=?, available_variables=?, body_html=?
                         WHERE code=?",
                        [$meta['name'], $meta['subject'], $meta['desc'], $meta['vars'], $meta['html'], $code]
                    );
                }
                $notifNames = [
                    'shift_swap_requested' => 'Αίτημα αντικατάστασης βάρδιας (προς αντικατάστατη)',
                    'shift_swap_accepted'  => 'Αποδοχή αιτήματος αντικατάστασης (προς αιτούντα)',
                    'shift_swap_approved'  => 'Έγκριση αντικατάστασης (και στους δύο)',
                ];
                foreach ($notifNames as $code => $name) {
                    dbExecute(
                        "UPDATE notification_settings SET name=? WHERE code=?",
                        [$name, $code]
                    );
                }
            },
        ],

        // ── v37: Citizens status timestamp columns ──
        [
            'version'     => 37,
            'description' => 'Add timestamp columns to citizens for contact/payment/completed',
            'up'          => function () {
                $cols = dbFetchAll("SHOW COLUMNS FROM citizens LIKE 'contact_done_at'");
                if (empty($cols)) {
                    dbExecute("ALTER TABLE citizens
                        ADD COLUMN contact_done_at DATETIME NULL COMMENT 'Ημερομηνία επικοινωνίας' AFTER contact_done,
                        ADD COLUMN payment_done_at DATETIME NULL COMMENT 'Ημερομηνία πληρωμής' AFTER payment_done,
                        ADD COLUMN completed_at DATETIME NULL COMMENT 'Ημερομηνία ολοκλήρωσης' AFTER completed");
                    // Backfill existing checked rows
                    dbExecute("UPDATE citizens SET contact_done_at = updated_at WHERE contact_done = 1 AND contact_done_at IS NULL");
                    dbExecute("UPDATE citizens SET payment_done_at = updated_at WHERE payment_done = 1 AND payment_done_at IS NULL");
                    dbExecute("UPDATE citizens SET completed_at = updated_at WHERE completed = 1 AND completed_at IS NULL");
                }
            },
        ],

        // ── v38: Rename father_name to phone in citizen_certificates ──
        [
            'version'     => 38,
            'description' => 'Rename father_name column to phone in citizen_certificates',
            'up'          => function () {
                $cols = dbFetchAll("SHOW COLUMNS FROM citizen_certificates LIKE 'father_name'");
                if (!empty($cols)) {
                    dbExecute("ALTER TABLE citizen_certificates CHANGE `father_name` `phone` VARCHAR(30) NULL COMMENT 'Τηλέφωνο'");
                }
            },
        ],

        // ── v41: Prerequisite settings (goals, hours, mission types) ──
        [
            'version'     => 41,
            'description' => 'Seed prerequisite settings for attendance, TEP, and education goals',
            'up' => function () {
                // Lookup mission type IDs by name
                $medicalId = (int) dbFetchValue("SELECT id FROM mission_types WHERE name = 'Υγειονομική' LIMIT 1");
                $rescueId  = (int) dbFetchValue("SELECT id FROM mission_types WHERE name = 'Διασωστική' LIMIT 1");
                $tepId     = (int) dbFetchValue("SELECT id FROM mission_types WHERE name = 'Τ.Ε.Π.' LIMIT 1");
                $eduId     = (int) dbFetchValue("SELECT id FROM mission_types WHERE name LIKE '%Επανεκπαίδευση%' LIMIT 1");

                $prereqDefaults = [
                    'prereq_attendance_enabled' => '1',
                    'prereq_attendance_goal'    => '10',
                    'prereq_hours_enabled'      => '0',
                    'prereq_hours_goal'         => '0',
                    'prereq_mission_types'      => implode(',', array_filter([$medicalId, $rescueId])),
                    'prereq_tep_attendance_enabled' => '0',
                    'prereq_tep_attendance_goal'    => '0',
                    'prereq_tep_hours_enabled'      => '1',
                    'prereq_tep_hours_goal'         => '40',
                    'prereq_tep_mission_types'      => $tepId ? (string) $tepId : '',
                    'prereq_edu_attendance_enabled' => '1',
                    'prereq_edu_attendance_goal'    => '2',
                    'prereq_edu_hours_enabled'      => '0',
                    'prereq_edu_hours_goal'         => '0',
                    'prereq_edu_mission_types'      => $eduId ? (string) $eduId : '',
                ];

                foreach ($prereqDefaults as $key => $value) {
                    dbExecute(
                        "INSERT INTO settings (setting_key, setting_value, created_at, updated_at)
                         VALUES (?, ?, NOW(), NOW())
                         ON DUPLICATE KEY UPDATE setting_key = setting_key",
                        [$key, $value]
                    );
                }
            },
        ],

        // ── v42: Add registration_date & registration_number to inventory_items ──
        [
            'version'     => 42,
            'description' => 'Add registration_date and registration_number columns to inventory_items',
            'up' => function () {
                $col = dbFetchOne(
                    "SELECT COLUMN_NAME FROM INFORMATION_SCHEMA.COLUMNS
                     WHERE TABLE_SCHEMA = DATABASE()
                       AND TABLE_NAME   = 'inventory_items'
                       AND COLUMN_NAME  = 'registration_date'"
                );
                if (!$col) {
                    dbExecute("ALTER TABLE inventory_items ADD COLUMN registration_date DATE NULL AFTER name");
                }

                $col2 = dbFetchOne(
                    "SELECT COLUMN_NAME FROM INFORMATION_SCHEMA.COLUMNS
                     WHERE TABLE_SCHEMA = DATABASE()
                       AND TABLE_NAME   = 'inventory_items'
                       AND COLUMN_NAME  = 'registration_number'"
                );
                if (!$col2) {
                    dbExecute("ALTER TABLE inventory_items ADD COLUMN registration_number VARCHAR(50) NULL AFTER registration_date");
                }
            },
        ],

        // ── v43: Newsletter template settings + extra_emails column ──
        [
            'version'     => 43,
            'description' => 'Add newsletter_template_header/footer settings and newsletters.extra_emails column',
            'up' => function () {
                // 1. Add extra_emails column to newsletters
                $col = dbFetchOne(
                    "SELECT COLUMN_NAME FROM INFORMATION_SCHEMA.COLUMNS
                     WHERE TABLE_SCHEMA = DATABASE()
                       AND TABLE_NAME   = 'newsletters'
                       AND COLUMN_NAME  = 'extra_emails'"
                );
                if (!$col) {
                    dbExecute("ALTER TABLE newsletters ADD COLUMN extra_emails TEXT NULL AFTER filter_dept_id");
                }

                // 2. Insert default newsletter template header
                $defaultHeader = '<!DOCTYPE html><html><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<style>body{font-family:Arial,sans-serif;background:#f4f4f4;margin:0;padding:0}
.wrap{max-width:600px;margin:30px auto;background:#fff;border-radius:8px;overflow:hidden;box-shadow:0 2px 8px rgba(0,0,0,.1)}
.hdr{background:#c0392b;padding:24px 32px;color:#fff}.hdr h2{margin:0;font-size:22px}
.body{padding:32px;color:#333;line-height:1.6}.ftr{background:#f8f8f8;padding:16px 32px;font-size:12px;color:#aaa;text-align:center}
</style></head><body>
<div class="wrap">
  <div class="hdr"><h2>{from_name}</h2></div>
  <div class="body">';

                $defaultFooter = '</div>
  <div class="ftr"><p>Αυτό το email στάλθηκε από {from_name}.</p></div>
</div></body></html>';

                dbExecute(
                    "INSERT INTO settings (setting_key, setting_value, created_at, updated_at)
                     VALUES ('newsletter_template_header', ?, NOW(), NOW())
                     ON DUPLICATE KEY UPDATE setting_key = setting_key",
                    [$defaultHeader]
                );
                dbExecute(
                    "INSERT INTO settings (setting_key, setting_value, created_at, updated_at)
                     VALUES ('newsletter_template_footer', ?, NOW(), NOW())
                     ON DUPLICATE KEY UPDATE setting_key = setting_key",
                    [$defaultFooter]
                );
            },
        ],

        // ── v44: Newsletter templates table + newsletters.template_id ──
        [
            'version'     => 44,
            'description' => 'Create newsletter_templates table, add newsletters.template_id, seed default template',
            'up' => function () {
                // 1. Create newsletter_templates table
                $tbl = dbFetchOne(
                    "SELECT TABLE_NAME FROM INFORMATION_SCHEMA.TABLES
                     WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'newsletter_templates'"
                );
                if (!$tbl) {
                    dbExecute("CREATE TABLE newsletter_templates (
                        id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                        name VARCHAR(100) NOT NULL,
                        header_html MEDIUMTEXT NOT NULL,
                        footer_html MEDIUMTEXT NOT NULL,
                        is_default TINYINT(1) NOT NULL DEFAULT 0,
                        created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                        updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
                    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
                }

                // 2. Seed default template if table is empty
                $cnt = (int)dbFetchValue("SELECT COUNT(*) FROM newsletter_templates");
                if ($cnt === 0) {
                    $header = '<!DOCTYPE html>
<html lang="el">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<style>
body { margin:0; padding:0; background:#eef1f6; font-family: "Segoe UI", -apple-system, BlinkMacSystemFont, Roboto, "Helvetica Neue", Arial, sans-serif; -webkit-font-smoothing: antialiased; }
.email-container { max-width:600px; margin:0 auto; }
.email-preheader { display:none !important; font-size:1px; line-height:1px; max-height:0; overflow:hidden; }
.email-top-accent { height:6px; background: linear-gradient(90deg, #c0392b 0%, #e74c3c 25%, #f39c12 50%, #27ae60 75%, #2980b9 100%); }
.email-header { background: linear-gradient(160deg, #1a1a2e 0%, #16213e 40%, #0f3460 100%); padding:40px 32px 32px; text-align:center; }
.email-header .logo-circle { display:inline-block; width:72px; height:72px; border-radius:50%; background:rgba(255,255,255,.12); border:2px solid rgba(255,255,255,.2); padding:10px; margin-bottom:16px; }
.email-header .logo-circle img { max-height:48px; max-width:48px; vertical-align:middle; }
.email-header h1 { margin:0; color:#ffffff; font-size:26px; font-weight:700; letter-spacing:0.5px; text-shadow:0 2px 8px rgba(0,0,0,.3); }
.email-header .tagline { margin:8px 0 0; color:rgba(255,255,255,.7); font-size:13px; font-weight:400; letter-spacing:1px; text-transform:uppercase; }
.email-divider { height:4px; background: linear-gradient(90deg, #e74c3c, #f39c12, #e74c3c); margin:0; border:0; }
.email-body { background:#ffffff; padding:40px 36px; color:#2c3e50; line-height:1.8; font-size:15px; }
.email-body h2 { color:#1a1a2e; margin:0 0 16px; font-size:20px; font-weight:700; }
.email-body a { color:#e74c3c; text-decoration:none; font-weight:600; }
.email-body a:hover { text-decoration:underline; }
@media only screen and (max-width:620px) {
  .email-body { padding:28px 20px !important; }
  .email-header { padding:28px 20px 24px !important; }
  .email-header h1 { font-size:22px !important; }
}
</style>
</head>
<body>
<div class="email-preheader">&nbsp;</div>
<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="background:#eef1f6;">
<tr><td align="center" style="padding:30px 12px;">
<div class="email-container">
  <div class="email-top-accent"></div>
  <div class="email-header">
    <div class="logo-circle">{logo_url}</div>
    <h1>{from_name}</h1>
    <p class="tagline">Ενημερωτικό Δελτίο</p>
  </div>
  <div class="email-divider"></div>
  <div class="email-body">';

                    $footer = '</div>
  <table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="background:#1a1a2e;">
    <tr><td style="padding:28px 32px; text-align:center;">
      <p style="margin:0 0 6px; font-size:13px; color:rgba(255,255,255,.6);">&copy; ' . date('Y') . ' {from_name}</p>
      <p style="margin:0 0 12px; font-size:11px; color:rgba(255,255,255,.35);">Λάβατε αυτό το email επειδή είστε εγγεγραμμένος/η στο σύστημά μας.</p>
      <div style="border-top:1px solid rgba(255,255,255,.1); padding-top:12px; margin-top:4px;">
        <p style="margin:0; font-size:11px; color:rgba(255,255,255,.3);">Powered by <span style="color:#e74c3c;">VolunteerOps</span></p>
      </div>
    </td></tr>
  </table>
</div>
</td></tr>
</table>
</body>
</html>';

                    // Check which schema we have (fresh install may have body_html from schema.sql)
                    $hasBodyCol = dbFetchOne(
                        "SELECT COLUMN_NAME FROM INFORMATION_SCHEMA.COLUMNS
                         WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'newsletter_templates' AND COLUMN_NAME = 'body_html'"
                    );
                    if ($hasBodyCol) {
                        // Fresh install with v46+ schema: insert as single body_html
                        dbInsert(
                            "INSERT INTO newsletter_templates (name, body_html, is_default, created_at, updated_at) VALUES (?, ?, 1, NOW(), NOW())",
                            ['Βασικό πρότυπο', $header . '{content}' . $footer]
                        );
                    } else {
                        dbInsert(
                            "INSERT INTO newsletter_templates (name, header_html, footer_html, is_default, created_at, updated_at) VALUES (?, ?, ?, 1, NOW(), NOW())",
                            ['Βασικό πρότυπο', $header, $footer]
                        );
                    }
                }

                // 3. Add template_id column to newsletters
                $col = dbFetchOne(
                    "SELECT COLUMN_NAME FROM INFORMATION_SCHEMA.COLUMNS
                     WHERE TABLE_SCHEMA = DATABASE()
                       AND TABLE_NAME   = 'newsletters'
                       AND COLUMN_NAME  = 'template_id'"
                );
                if (!$col) {
                    dbExecute("ALTER TABLE newsletters ADD COLUMN template_id INT UNSIGNED NULL AFTER extra_emails");
                }

                // 4. Clean up old settings-based template (optional)
                dbExecute("DELETE FROM settings WHERE setting_key IN ('newsletter_template_header', 'newsletter_template_footer')");
            },
        ],

        // ── v45 ── Upgrade default newsletter template to premium design ──
        [
            'version'     => 45,
            'description' => 'Upgrade default newsletter template to premium design',
            'up'          => function () {
                $defaultTpl = dbFetchOne("SELECT id FROM newsletter_templates WHERE is_default = 1 AND name = 'Βασικό πρότυπο' LIMIT 1");
                if ($defaultTpl) {
                    $header = '<!DOCTYPE html>
<html lang="el">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<style>
body { margin:0; padding:0; background:#eef1f6; font-family: "Segoe UI", -apple-system, BlinkMacSystemFont, Roboto, "Helvetica Neue", Arial, sans-serif; -webkit-font-smoothing: antialiased; }
.email-container { max-width:600px; margin:0 auto; }
.email-preheader { display:none !important; font-size:1px; line-height:1px; max-height:0; overflow:hidden; }
.email-top-accent { height:6px; background: linear-gradient(90deg, #c0392b 0%, #e74c3c 25%, #f39c12 50%, #27ae60 75%, #2980b9 100%); }
.email-header { background: linear-gradient(160deg, #1a1a2e 0%, #16213e 40%, #0f3460 100%); padding:40px 32px 32px; text-align:center; }
.email-header .logo-circle { display:inline-block; width:72px; height:72px; border-radius:50%; background:rgba(255,255,255,.12); border:2px solid rgba(255,255,255,.2); padding:10px; margin-bottom:16px; }
.email-header .logo-circle img { max-height:48px; max-width:48px; vertical-align:middle; }
.email-header h1 { margin:0; color:#ffffff; font-size:26px; font-weight:700; letter-spacing:0.5px; text-shadow:0 2px 8px rgba(0,0,0,.3); }
.email-header .tagline { margin:8px 0 0; color:rgba(255,255,255,.7); font-size:13px; font-weight:400; letter-spacing:1px; text-transform:uppercase; }
.email-divider { height:4px; background: linear-gradient(90deg, #e74c3c, #f39c12, #e74c3c); margin:0; border:0; }
.email-body { background:#ffffff; padding:40px 36px; color:#2c3e50; line-height:1.8; font-size:15px; }
.email-body h2 { color:#1a1a2e; margin:0 0 16px; font-size:20px; font-weight:700; }
.email-body a { color:#e74c3c; text-decoration:none; font-weight:600; }
.email-body a:hover { text-decoration:underline; }
@media only screen and (max-width:620px) {
  .email-body { padding:28px 20px !important; }
  .email-header { padding:28px 20px 24px !important; }
  .email-header h1 { font-size:22px !important; }
}
</style>
</head>
<body>
<div class="email-preheader">&nbsp;</div>
<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="background:#eef1f6;">
<tr><td align="center" style="padding:30px 12px;">
<div class="email-container">
  <div class="email-top-accent"></div>
  <div class="email-header">
    <div class="logo-circle">{logo_url}</div>
    <h1>{from_name}</h1>
    <p class="tagline">Ενημερωτικό Δελτίο</p>
  </div>
  <div class="email-divider"></div>
  <div class="email-body">';

                    $footer = '</div>
  <table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="background:#1a1a2e;">
    <tr><td style="padding:28px 32px; text-align:center;">
      <p style="margin:0 0 6px; font-size:13px; color:rgba(255,255,255,.6);">&copy; ' . date('Y') . ' {from_name}</p>
      <p style="margin:0 0 12px; font-size:11px; color:rgba(255,255,255,.35);">Λάβατε αυτό το email επειδή είστε εγγεγραμμένος/η στο σύστημά μας.</p>
      <div style="border-top:1px solid rgba(255,255,255,.1); padding-top:12px; margin-top:4px;">
        <p style="margin:0; font-size:11px; color:rgba(255,255,255,.3);">Powered by <span style="color:#e74c3c;">VolunteerOps</span></p>
      </div>
    </td></tr>
  </table>
</div>
</td></tr>
</table>
</body>
</html>';

                    // Check which schema we have
                    $hasBodyCol = dbFetchOne(
                        "SELECT COLUMN_NAME FROM INFORMATION_SCHEMA.COLUMNS
                         WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'newsletter_templates' AND COLUMN_NAME = 'body_html'"
                    );
                    if ($hasBodyCol) {
                        dbExecute("UPDATE newsletter_templates SET name='Βασικό πρότυπο', body_html=?, updated_at=NOW() WHERE id=?",
                            [$header . '{content}' . $footer, $defaultTpl['id']]);
                    } else {
                        dbExecute("UPDATE newsletter_templates SET name='Βασικό πρότυπο', header_html=?, footer_html=?, updated_at=NOW() WHERE id=?",
                            [$header, $footer, $defaultTpl['id']]);
                    }
                }
            },
        ],

        // ── v46 ── Merge header_html + footer_html into single body_html with {content} ──
        [
            'version'     => 46,
            'description' => 'Merge newsletter template header/footer into single body_html with {content}',
            'up'          => function () {
                // 1. Add body_html column if not exists
                $col = dbFetchOne(
                    "SELECT COLUMN_NAME FROM INFORMATION_SCHEMA.COLUMNS
                     WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'newsletter_templates' AND COLUMN_NAME = 'body_html'"
                );
                if (!$col) {
                    dbExecute("ALTER TABLE newsletter_templates ADD COLUMN body_html MEDIUMTEXT NULL AFTER name");
                }

                // 2. Migrate existing data: body_html = header_html + {content} + footer_html
                $hCol = dbFetchOne(
                    "SELECT COLUMN_NAME FROM INFORMATION_SCHEMA.COLUMNS
                     WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'newsletter_templates' AND COLUMN_NAME = 'header_html'"
                );
                if ($hCol) {
                    $templates = dbFetchAll("SELECT id, header_html, footer_html FROM newsletter_templates WHERE body_html IS NULL");
                    foreach ($templates as $tpl) {
                        $bodyHtml = ($tpl['header_html'] ?? '') . '{content}' . ($tpl['footer_html'] ?? '');
                        dbExecute("UPDATE newsletter_templates SET body_html = ? WHERE id = ?", [$bodyHtml, $tpl['id']]);
                    }
                }

                // 3. Make body_html NOT NULL and drop old columns
                dbExecute("ALTER TABLE newsletter_templates MODIFY body_html MEDIUMTEXT NOT NULL");

                if ($hCol) {
                    dbExecute("ALTER TABLE newsletter_templates DROP COLUMN header_html, DROP COLUMN footer_html");
                }
            },
        ],

        // ── v47 ── Add demo newsletter templates + session_timeout_minutes setting ──
        [
            'version'     => 47,
            'description' => 'Add 5 demo newsletter templates with different designs + session_timeout_minutes setting',
            'up'          => function () {
                // Shared helper to build a template
                $buildTemplate = function(string $headerBg, string $accentColor, string $headerText, string $footerBg, string $tagline, string $bodyLinkColor): string {
                    return '<!DOCTYPE html>
<html lang="el">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<style>
body { margin:0; padding:0; background:#f4f6f9; font-family: "Segoe UI", -apple-system, BlinkMacSystemFont, Roboto, "Helvetica Neue", Arial, sans-serif; -webkit-font-smoothing: antialiased; }
.email-container { max-width:600px; margin:0 auto; }
.email-preheader { display:none !important; font-size:1px; line-height:1px; max-height:0; overflow:hidden; }
.email-top-accent { height:5px; background: ' . $accentColor . '; }
.email-header { background: ' . $headerBg . '; padding:36px 32px 28px; text-align:center; }
.email-header .logo-circle { display:inline-block; width:68px; height:68px; border-radius:50%; background:rgba(255,255,255,.15); border:2px solid rgba(255,255,255,.25); padding:10px; margin-bottom:14px; }
.email-header .logo-circle img { max-height:44px; max-width:44px; vertical-align:middle; }
.email-header h1 { margin:0; color:' . $headerText . '; font-size:24px; font-weight:700; letter-spacing:0.5px; }
.email-header .tagline { margin:6px 0 0; color:rgba(255,255,255,.7); font-size:12px; font-weight:400; letter-spacing:1px; text-transform:uppercase; }
.email-divider { height:3px; background: ' . $accentColor . '; margin:0; border:0; }
.email-body { background:#ffffff; padding:36px 32px; color:#2c3e50; line-height:1.8; font-size:15px; }
.email-body h2 { color:#1a1a2e; margin:0 0 14px; font-size:19px; font-weight:700; }
.email-body a { color:' . $bodyLinkColor . '; text-decoration:none; font-weight:600; }
.email-body a:hover { text-decoration:underline; }
@media only screen and (max-width:620px) {
  .email-body { padding:24px 18px !important; }
  .email-header { padding:24px 18px 20px !important; }
  .email-header h1 { font-size:20px !important; }
}
</style>
</head>
<body>
<div class="email-preheader">&nbsp;</div>
<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="background:#f4f6f9;">
<tr><td align="center" style="padding:28px 12px;">
<div class="email-container">
  <div class="email-top-accent"></div>
  <div class="email-header">
    <div class="logo-circle">{logo_url}</div>
    <h1>{from_name}</h1>
    <p class="tagline">' . $tagline . '</p>
  </div>
  <div class="email-divider"></div>
  <div class="email-body">
{content}
  </div>
  <table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="background:' . $footerBg . ';">
    <tr><td style="padding:24px 32px; text-align:center;">
      <p style="margin:0 0 5px; font-size:12px; color:rgba(255,255,255,.6);">&copy; ' . date('Y') . ' {from_name}</p>
      <p style="margin:0; font-size:11px; color:rgba(255,255,255,.35);">Λάβατε αυτό το email επειδή είστε εγγεγραμμένος/η.</p>
    </td></tr>
  </table>
</div>
</td></tr>
</table>
</body>
</html>';
                };

                $templates = [
                    [
                        'name' => 'Μπλε Κλασικό',
                        'body' => $buildTemplate(
                            'linear-gradient(135deg, #1e3a5f 0%, #2c5f8a 100%)',
                            'linear-gradient(90deg, #2980b9, #3498db, #2980b9)',
                            '#ffffff',
                            '#1e3a5f',
                            'Ενημερωτικό Δελτίο',
                            '#2980b9'
                        ),
                    ],
                    [
                        'name' => 'Πράσινο Φύση',
                        'body' => $buildTemplate(
                            'linear-gradient(135deg, #1a472a 0%, #2d6a4f 100%)',
                            'linear-gradient(90deg, #27ae60, #2ecc71, #27ae60)',
                            '#ffffff',
                            '#1a472a',
                            'Εθελοντικές Δράσεις',
                            '#27ae60'
                        ),
                    ],
                    [
                        'name' => 'Κόκκινο Επείγον',
                        'body' => $buildTemplate(
                            'linear-gradient(135deg, #7b1c1c 0%, #c0392b 100%)',
                            'linear-gradient(90deg, #e74c3c, #ff6b6b, #e74c3c)',
                            '#ffffff',
                            '#7b1c1c',
                            'Σημαντική Ενημέρωση',
                            '#e74c3c'
                        ),
                    ],
                    [
                        'name' => 'Μωβ Εκδήλωση',
                        'body' => $buildTemplate(
                            'linear-gradient(135deg, #2d1b4e 0%, #6c3483 100%)',
                            'linear-gradient(90deg, #8e44ad, #9b59b6, #8e44ad)',
                            '#ffffff',
                            '#2d1b4e',
                            'Πρόσκληση Εκδήλωσης',
                            '#8e44ad'
                        ),
                    ],
                    [
                        'name' => 'Πορτοκαλί Ζεστό',
                        'body' => $buildTemplate(
                            'linear-gradient(135deg, #7c4a03 0%, #d35400 100%)',
                            'linear-gradient(90deg, #e67e22, #f39c12, #e67e22)',
                            '#ffffff',
                            '#7c4a03',
                            'Νέα & Ανακοινώσεις',
                            '#e67e22'
                        ),
                    ],
                ];

                foreach ($templates as $tpl) {
                    // Only insert if name doesn't already exist
                    $exists = dbFetchValue("SELECT COUNT(*) FROM newsletter_templates WHERE name = ?", [$tpl['name']]);
                    if (!$exists) {
                        dbInsert(
                            "INSERT INTO newsletter_templates (name, body_html, is_default, created_at, updated_at) VALUES (?, ?, 0, NOW(), NOW())",
                            [$tpl['name'], $tpl['body']]
                        );
                    }
                }
            },
        ],

        // ── v48 ── Replace basic demo templates with truly unique designs ──
        [
            'version'     => 48,
            'description' => 'Replace color-only demo templates with unique header/footer designs',
            'up'          => function () {
                // Delete the 5 basic color-swap templates from v47
                $oldNames = ['Μπλε Κλασικό', 'Πράσινο Φύση', 'Κόκκινο Επείγον', 'Μωβ Εκδήλωση', 'Πορτοκαλί Ζεστό'];
                foreach ($oldNames as $name) {
                    // Only delete if not used by any newsletter
                    $used = (int)dbFetchValue(
                        "SELECT COUNT(*) FROM newsletters n JOIN newsletter_templates t ON n.template_id = t.id WHERE t.name = ?",
                        [$name]
                    );
                    if (!$used) {
                        dbExecute("DELETE FROM newsletter_templates WHERE name = ? AND is_default = 0", [$name]);
                    }
                }

                $year = date('Y');

                // ── 1. Minimal Clean ──────────────────────────────────────
                $tpl1 = '<!DOCTYPE html>
<html lang="el"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<style>
body{margin:0;padding:0;background:#ffffff;font-family:Georgia,"Times New Roman",serif;color:#333;}
</style></head><body>
<table role="presentation" width="100%" cellpadding="0" cellspacing="0">
<tr><td align="center" style="padding:40px 20px 0;">
  <table role="presentation" width="560" cellpadding="0" cellspacing="0">
    <tr><td style="border-bottom:2px solid #333;padding-bottom:20px;">
      <table role="presentation" width="100%"><tr>
        <td style="font-size:28px;font-weight:bold;color:#1a1a1a;letter-spacing:-0.5px;">{from_name}</td>
        <td align="right" style="vertical-align:middle;">{logo_url}</td>
      </tr></table>
    </td></tr>
    <tr><td style="padding:32px 0;font-size:16px;line-height:1.8;color:#444;">
{content}
    </td></tr>
    <tr><td style="border-top:1px solid #ddd;padding-top:20px;padding-bottom:40px;text-align:center;">
      <p style="margin:0;font-size:12px;color:#999;">&copy; ' . $year . ' {from_name} &middot; Ενημερωτικό Δελτίο</p>
    </td></tr>
  </table>
</td></tr></table>
</body></html>';

                // ── 2. Bold Magazine ──────────────────────────────────────
                $tpl2 = '<!DOCTYPE html>
<html lang="el"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<style>
body{margin:0;padding:0;background:#f0f0f0;font-family:"Segoe UI",Roboto,Arial,sans-serif;}
</style></head><body>
<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="background:#f0f0f0;">
<tr><td align="center" style="padding:30px 16px;">
<table role="presentation" width="600" cellpadding="0" cellspacing="0" style="background:#ffffff;border-radius:0;">
  <!-- Thick top bar -->
  <tr><td style="height:8px;background:#ff2d55;"></td></tr>
  <!-- Header: large bold title -->
  <tr><td style="padding:40px 40px 10px;text-align:left;">
    <table role="presentation" width="100%"><tr>
      <td>{logo_url}</td>
      <td align="right" style="font-size:11px;text-transform:uppercase;letter-spacing:2px;color:#999;font-weight:600;">Τεύχος ' . date('m/Y') . '</td>
    </tr></table>
  </td></tr>
  <tr><td style="padding:0 40px 30px;">
    <h1 style="margin:0;font-size:36px;font-weight:900;color:#1a1a1a;line-height:1.1;letter-spacing:-1px;">{from_name}</h1>
    <div style="width:60px;height:4px;background:#ff2d55;margin-top:16px;border-radius:2px;"></div>
  </td></tr>
  <!-- Body -->
  <tr><td style="padding:10px 40px 40px;font-size:15px;line-height:1.8;color:#333;">
{content}
  </td></tr>
  <!-- Footer -->
  <tr><td style="background:#1a1a1a;padding:30px 40px;">
    <table role="presentation" width="100%"><tr>
      <td style="font-size:13px;color:#888;">&copy; ' . $year . ' {from_name}</td>
      <td align="right" style="font-size:11px;color:#666;">Powered by <span style="color:#ff2d55;">VolunteerOps</span></td>
    </tr></table>
  </td></tr>
</table>
</td></tr></table>
</body></html>';

                // ── 3. Card Style ─────────────────────────────────────────
                $tpl3 = '<!DOCTYPE html>
<html lang="el"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<style>
body{margin:0;padding:0;background:#e8ecf1;font-family:-apple-system,BlinkMacSystemFont,"Segoe UI",Roboto,sans-serif;}
</style></head><body>
<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="background:#e8ecf1;">
<tr><td align="center" style="padding:40px 16px;">
  <!-- Logo bar -->
  <table role="presentation" width="580" cellpadding="0" cellspacing="0">
    <tr><td align="center" style="padding-bottom:24px;">
      <div style="display:inline-block;background:#ffffff;border-radius:50%;width:70px;height:70px;text-align:center;line-height:70px;box-shadow:0 4px 15px rgba(0,0,0,.1);">
        {logo_url}
      </div>
    </td></tr>
    <tr><td align="center" style="padding-bottom:8px;">
      <h1 style="margin:0;font-size:22px;font-weight:700;color:#2c3e50;">{from_name}</h1>
      <p style="margin:4px 0 20px;font-size:13px;color:#7f8c8d;letter-spacing:0.5px;">Ενημερωτικό Δελτίο</p>
    </td></tr>
  </table>
  <!-- Content card -->
  <table role="presentation" width="580" cellpadding="0" cellspacing="0" style="background:#ffffff;border-radius:12px;box-shadow:0 2px 20px rgba(0,0,0,.08);">
    <tr><td style="padding:36px 40px;font-size:15px;line-height:1.8;color:#2c3e50;">
{content}
    </td></tr>
  </table>
  <!-- Footer -->
  <table role="presentation" width="580" cellpadding="0" cellspacing="0">
    <tr><td align="center" style="padding:24px 0;">
      <p style="margin:0;font-size:12px;color:#95a5a6;">&copy; ' . $year . ' {from_name}</p>
      <p style="margin:4px 0 0;font-size:11px;color:#bdc3c7;">Αυτό το email στάλθηκε μέσω VolunteerOps</p>
    </td></tr>
  </table>
</td></tr></table>
</body></html>';

                // ── 4. Split Header ───────────────────────────────────────
                $tpl4 = '<!DOCTYPE html>
<html lang="el"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<style>
body{margin:0;padding:0;background:#f5f5f5;font-family:"Segoe UI",Roboto,Arial,sans-serif;}
</style></head><body>
<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="background:#f5f5f5;">
<tr><td align="center" style="padding:30px 16px;">
<table role="presentation" width="600" cellpadding="0" cellspacing="0" style="border-radius:8px;overflow:hidden;box-shadow:0 1px 12px rgba(0,0,0,.1);">
  <!-- Two-tone header -->
  <tr>
    <td width="180" style="background:#2c3e50;padding:28px 24px;vertical-align:middle;text-align:center;">
      <div style="display:inline-block;background:rgba(255,255,255,.12);border-radius:12px;padding:12px;">{logo_url}</div>
    </td>
    <td style="background:#34495e;padding:28px 32px;vertical-align:middle;">
      <h1 style="margin:0;font-size:22px;font-weight:700;color:#ffffff;">{from_name}</h1>
      <p style="margin:6px 0 0;font-size:12px;color:#bdc3c7;text-transform:uppercase;letter-spacing:1.5px;">Εθελοντική Ομάδα</p>
    </td>
  </tr>
  <!-- Accent line -->
  <tr><td colspan="2" style="height:4px;background:linear-gradient(90deg,#3498db,#2ecc71);"></td></tr>
  <!-- Body -->
  <tr><td colspan="2" style="background:#ffffff;padding:36px 40px;font-size:15px;line-height:1.8;color:#2c3e50;">
{content}
  </td></tr>
  <!-- Footer -->
  <tr><td colspan="2" style="background:#ecf0f1;padding:20px 40px;">
    <table role="presentation" width="100%"><tr>
      <td style="font-size:12px;color:#7f8c8d;">{from_name} &copy; ' . $year . '</td>
      <td align="right" style="font-size:11px;color:#95a5a6;">
        <span style="color:#3498db;">&hearts;</span> Powered by VolunteerOps
      </td>
    </tr></table>
  </td></tr>
</table>
</td></tr></table>
</body></html>';

                // ── 5. Dark Mode ──────────────────────────────────────────
                $tpl5 = '<!DOCTYPE html>
<html lang="el"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<style>
body{margin:0;padding:0;background:#0d1117;font-family:"Segoe UI",Roboto,"Helvetica Neue",Arial,sans-serif;}
</style></head><body>
<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="background:#0d1117;">
<tr><td align="center" style="padding:30px 16px;">
<table role="presentation" width="600" cellpadding="0" cellspacing="0">
  <!-- Header -->
  <tr><td style="background:#161b22;padding:32px 40px;border-bottom:1px solid #30363d;">
    <table role="presentation" width="100%"><tr>
      <td style="vertical-align:middle;">
        <div style="display:inline-block;vertical-align:middle;margin-right:14px;">{logo_url}</div>
        <span style="font-size:20px;font-weight:700;color:#f0f6fc;vertical-align:middle;">{from_name}</span>
      </td>
      <td align="right" style="vertical-align:middle;">
        <span style="display:inline-block;background:#238636;color:#fff;font-size:11px;font-weight:600;padding:4px 12px;border-radius:20px;text-transform:uppercase;letter-spacing:0.5px;">Newsletter</span>
      </td>
    </tr></table>
  </td></tr>
  <!-- Body -->
  <tr><td style="background:#0d1117;padding:36px 40px;font-size:15px;line-height:1.8;color:#c9d1d9;">
{content}
  </td></tr>
  <!-- Footer -->
  <tr><td style="background:#161b22;padding:24px 40px;border-top:1px solid #30363d;">
    <table role="presentation" width="100%"><tr>
      <td style="font-size:12px;color:#484f58;">&copy; ' . $year . ' {from_name}</td>
      <td align="right" style="font-size:11px;color:#484f58;">
        Made with <span style="color:#238636;">&hearts;</span> by VolunteerOps
      </td>
    </tr></table>
  </td></tr>
</table>
</td></tr></table>
</body></html>';

                $newTemplates = [
                    ['name' => 'Minimal Clean',    'body' => $tpl1],
                    ['name' => 'Bold Magazine',    'body' => $tpl2],
                    ['name' => 'Card Style',       'body' => $tpl3],
                    ['name' => 'Split Header',     'body' => $tpl4],
                    ['name' => 'Dark Mode',        'body' => $tpl5],
                ];

                foreach ($newTemplates as $tpl) {
                    $exists = dbFetchValue("SELECT COUNT(*) FROM newsletter_templates WHERE name = ?", [$tpl['name']]);
                    if (!$exists) {
                        dbInsert(
                            "INSERT INTO newsletter_templates (name, body_html, is_default, created_at, updated_at) VALUES (?, ?, 0, NOW(), NOW())",
                            [$tpl['name'], $tpl['body']]
                        );
                    }
                }
            },
        ],

        // ── v49 ── Newsletter content presets table + seed data ──────────
        [
            'version'     => 49,
            'description' => 'Create newsletter_presets table with 4 Greek seed presets',
            'up'          => function () {
                // Create table if not exists
                $exists = dbFetchOne(
                    "SELECT 1 FROM INFORMATION_SCHEMA.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'newsletter_presets'"
                );
                if (!$exists) {
                    dbExecute("
                        CREATE TABLE `newsletter_presets` (
                            `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                            `name` VARCHAR(150) NOT NULL,
                            `description` VARCHAR(255) NULL,
                            `body_html` MEDIUMTEXT NOT NULL,
                            `created_by` INT UNSIGNED NULL,
                            `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                            `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
                        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
                    ");
                }

                // Seed 4 default presets
                $presets = [
                    [
                        'name' => 'Μηνιαία Ενημέρωση',
                        'description' => 'Μηνιαία ανασκόπηση δραστηριοτήτων και νέων',
                        'body' => '<h2 style="color:#2c3e50;">📋 Μηνιαία Ενημέρωση</h2>
<p>Αγαπητοί εθελοντές,</p>
<p>Ακολουθεί η μηνιαία ανασκόπηση των δραστηριοτήτων μας:</p>

<h3 style="color:#3498db;">🎯 Αποστολές του μήνα</h3>
<ul>
<li>[Περιγραφή αποστολής 1]</li>
<li>[Περιγραφή αποστολής 2]</li>
</ul>

<h3 style="color:#27ae60;">🏆 Κορυφαίοι Εθελοντές</h3>
<p>[Αναφέρετε τους εθελοντές με τους περισσότερους πόντους]</p>

<h3 style="color:#e67e22;">📅 Προσεχείς Δραστηριότητες</h3>
<p>[Προσθέστε τις επερχόμενες αποστολές και εκδηλώσεις]</p>

<p>Σας ευχαριστούμε για την προσφορά σας!</p>
<p>Με εκτίμηση,<br>{name}</p>',
                    ],
                    [
                        'name' => 'Πρόσκληση Αποστολής',
                        'description' => 'Πρόσκληση συμμετοχής σε νέα αποστολή',
                        'body' => '<h2 style="color:#e74c3c;">🚨 Νέα Αποστολή - Χρειαζόμαστε τη βοήθειά σας!</h2>
<p>Αγαπητέ/ή {name},</p>
<p>Σας ενημερώνουμε για μια <strong>νέα αποστολή</strong> που χρειάζεται εθελοντές:</p>

<table style="width:100%;border-collapse:collapse;margin:16px 0;">
<tr style="background:#f8f9fa;"><td style="padding:10px;border:1px solid #dee2e6;font-weight:bold;">📍 Τοποθεσία</td><td style="padding:10px;border:1px solid #dee2e6;">[Τοποθεσία]</td></tr>
<tr><td style="padding:10px;border:1px solid #dee2e6;font-weight:bold;">📅 Ημερομηνία</td><td style="padding:10px;border:1px solid #dee2e6;">[Ημερομηνία]</td></tr>
<tr style="background:#f8f9fa;"><td style="padding:10px;border:1px solid #dee2e6;font-weight:bold;">⏰ Ώρες</td><td style="padding:10px;border:1px solid #dee2e6;">[Ώρες]</td></tr>
<tr><td style="padding:10px;border:1px solid #dee2e6;font-weight:bold;">👥 Εθελοντές που χρειάζονται</td><td style="padding:10px;border:1px solid #dee2e6;">[Αριθμός]</td></tr>
</table>

<p><strong>Δηλώστε συμμετοχή</strong> μέσω της πλατφόρμας VolunteerOps το συντομότερο δυνατό!</p>

<p>Με εκτίμηση,<br>Η Ομάδα Διαχείρισης</p>',
                    ],
                    [
                        'name' => 'Γενική Ανακοίνωση',
                        'description' => 'Γενικού σκοπού ανακοίνωση προς εθελοντές',
                        'body' => '<h2 style="color:#2c3e50;">📢 Ανακοίνωση</h2>
<p>Αγαπητοί εθελοντές,</p>

<p>[Γράψτε εδώ το κύριο μήνυμα της ανακοίνωσης]</p>

<div style="background:#f8f9fa;border-left:4px solid #3498db;padding:16px;margin:16px 0;border-radius:4px;">
<strong>ℹ️ Σημαντική πληροφορία:</strong><br>
[Προσθέστε οποιαδήποτε σημαντική λεπτομέρεια]
</div>

<p>Για ερωτήσεις ή διευκρινίσεις, μη διστάσετε να επικοινωνήσετε μαζί μας.</p>

<p>Με εκτίμηση,<br>Η Ομάδα Διαχείρισης</p>',
                    ],
                    [
                        'name' => 'Καλωσόρισμα Νέων Μελών',
                        'description' => 'Μήνυμα καλωσορίσματος για νέους εθελοντές',
                        'body' => '<h2 style="color:#27ae60;">🎉 Καλώς ήρθατε στην ομάδα μας!</h2>
<p>Αγαπητέ/ή {name},</p>
<p>Σας καλωσορίζουμε στην εθελοντική μας ομάδα! Είμαστε χαρούμενοι που είστε μαζί μας.</p>

<h3 style="color:#3498db;">🚀 Πρώτα βήματα</h3>
<ol>
<li><strong>Συνδεθείτε</strong> στην πλατφόρμα VolunteerOps</li>
<li><strong>Συμπληρώστε</strong> το προφίλ σας με τα στοιχεία σας</li>
<li><strong>Δείτε</strong> τις διαθέσιμες αποστολές</li>
<li><strong>Δηλώστε</strong> συμμετοχή στη βάρδια που σας ενδιαφέρει</li>
</ol>

<h3 style="color:#e67e22;">🏆 Σύστημα Πόντων</h3>
<p>Κερδίζετε πόντους για κάθε βάρδια που ολοκληρώνετε! Παρακολουθήστε τη βαθμολογία σας στο leaderboard.</p>

<p>Ανυπομονούμε να σας δούμε στην πρώτη σας αποστολή!</p>

<p>Με εκτίμηση,<br>Η Ομάδα Διαχείρισης</p>',
                    ],
                ];

                foreach ($presets as $p) {
                    $exists = dbFetchValue("SELECT COUNT(*) FROM newsletter_presets WHERE name = ?", [$p['name']]);
                    if (!$exists) {
                        dbInsert(
                            "INSERT INTO newsletter_presets (name, description, body_html, created_at, updated_at) VALUES (?, ?, ?, NOW(), NOW())",
                            [$p['name'], $p['description'], $p['body']]
                        );
                    }
                }
            },
        ],

        [
            'version'     => 50,
            'description' => 'Create push_subscriptions table and add push_enabled column',
            'up' => function () {
                // Create push_subscriptions table
                $tbl = dbFetchOne(
                    "SELECT TABLE_NAME FROM INFORMATION_SCHEMA.TABLES
                     WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'push_subscriptions'"
                );
                if (!$tbl) {
                    dbExecute("CREATE TABLE push_subscriptions (
                        id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                        user_id INT UNSIGNED NOT NULL,
                        endpoint TEXT NOT NULL,
                        p256dh_key VARCHAR(255) NOT NULL,
                        auth_key VARCHAR(255) NOT NULL,
                        user_agent VARCHAR(512) DEFAULT '',
                        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                        updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                        FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
                        INDEX idx_push_user (user_id)
                    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
                }

                // Add push_enabled column to user_notification_preferences
                $col = dbFetchOne(
                    "SELECT COLUMN_NAME FROM INFORMATION_SCHEMA.COLUMNS
                     WHERE TABLE_SCHEMA = DATABASE()
                       AND TABLE_NAME = 'user_notification_preferences'
                       AND COLUMN_NAME = 'push_enabled'"
                );
                if (!$col) {
                    dbExecute("ALTER TABLE user_notification_preferences ADD COLUMN push_enabled TINYINT(1) NOT NULL DEFAULT 1 AFTER in_app_enabled");
                }
            },
        ],

        [
            'version'     => 51,
            'description' => 'Make default newsletter template email-client safe',
            'up' => function () {
                $year = date('Y');
                $bodyHtml = '<!DOCTYPE html>
<html lang="el">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>{title}</title>
</head>
<body style="margin:0;padding:0;background:#eef1f6;font-family:Arial,Helvetica,sans-serif;">
<div style="display:none;font-size:1px;line-height:1px;max-height:0;max-width:0;opacity:0;overflow:hidden;">&nbsp;</div>
<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="width:100%;background:#eef1f6;border-collapse:collapse;">
  <tr>
    <td align="center" style="padding:30px 12px;">
      <table role="presentation" width="600" cellpadding="0" cellspacing="0" style="width:100%;max-width:600px;border-collapse:collapse;background:#ffffff;">
        <tr>
          <td style="height:6px;line-height:6px;font-size:1px;background:#2980b9;">&nbsp;</td>
        </tr>
        <tr>
          <td align="center" style="background:#0f3460;padding:38px 32px 30px;text-align:center;">
            <table role="presentation" cellpadding="0" cellspacing="0" align="center" style="margin:0 auto 16px;border-collapse:collapse;">
              <tr>
                <td align="center" valign="middle" style="width:76px;height:76px;border-radius:38px;background:#ffffff;padding:10px;text-align:center;">
                  {logo_url}
                </td>
              </tr>
            </table>
            <h1 style="margin:0;color:#ffffff;font-family:Arial,Helvetica,sans-serif;font-size:26px;line-height:1.3;font-weight:700;letter-spacing:.4px;">{from_name}</h1>
            <p style="margin:8px 0 0;color:#dbeafe;font-family:Arial,Helvetica,sans-serif;font-size:13px;line-height:1.5;font-weight:400;letter-spacing:1px;text-transform:uppercase;">Newsletter</p>
          </td>
        </tr>
        <tr>
          <td style="height:4px;line-height:4px;font-size:1px;background:#e74c3c;">&nbsp;</td>
        </tr>
        <tr>
          <td style="background:#ffffff;padding:40px 36px;color:#2c3e50;font-family:Arial,Helvetica,sans-serif;font-size:15px;line-height:1.8;">
            {content}
          </td>
        </tr>
        <tr>
          <td align="center" style="background:#1a1a2e;padding:28px 32px;text-align:center;">
            <p style="margin:0 0 6px;font-family:Arial,Helvetica,sans-serif;font-size:13px;line-height:1.5;color:#cbd5e1;">&copy; ' . $year . ' {from_name}</p>
            <p style="margin:0 0 12px;font-family:Arial,Helvetica,sans-serif;font-size:11px;line-height:1.5;color:#94a3b8;">You received this newsletter from VolunteerOps.</p>
            <p style="margin:0;padding-top:12px;border-top:1px solid #334155;font-family:Arial,Helvetica,sans-serif;font-size:11px;line-height:1.5;color:#64748b;">Powered by <span style="color:#e74c3c;">VolunteerOps</span></p>
          </td>
        </tr>
      </table>
    </td>
  </tr>
</table>
</body>
</html>';

                $default = dbFetchOne("SELECT id FROM newsletter_templates WHERE is_default = 1 ORDER BY id LIMIT 1");
                if ($default) {
                    dbExecute("UPDATE newsletter_templates SET body_html = ?, updated_at = NOW() WHERE id = ?", [$bodyHtml, $default['id']]);
                } else {
                    dbInsert(
                        "INSERT INTO newsletter_templates (name, body_html, is_default, created_at, updated_at) VALUES (?, ?, 1, NOW(), NOW())",
                        ['Email Safe Blue', $bodyHtml]
                    );
                }
            },
        ],

        [
            'version'     => 52,
            'description' => 'Normalize newsletter default template selection',
            'up' => function () {
                $fallbackBodyHtml = '<!DOCTYPE html>
<html lang="el">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>{title}</title>
</head>
<body style="margin:0;padding:0;background:#eef1f6;font-family:Arial,Helvetica,sans-serif;">
<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="width:100%;background:#eef1f6;border-collapse:collapse;">
  <tr><td align="center" style="padding:30px 12px;">
    <table role="presentation" width="600" cellpadding="0" cellspacing="0" style="width:100%;max-width:600px;border-collapse:collapse;background:#ffffff;">
      <tr><td style="height:6px;line-height:6px;font-size:1px;background:#2980b9;">&nbsp;</td></tr>
      <tr><td align="center" style="background:#0f3460;padding:38px 32px 30px;text-align:center;">
        <table role="presentation" cellpadding="0" cellspacing="0" align="center" style="margin:0 auto 16px;border-collapse:collapse;"><tr><td align="center" valign="middle" style="width:76px;height:76px;border-radius:38px;background:#ffffff;padding:10px;text-align:center;">{logo_url}</td></tr></table>
        <h1 style="margin:0;color:#ffffff;font-size:26px;line-height:1.3;font-weight:700;letter-spacing:.4px;">{from_name}</h1>
        <p style="margin:8px 0 0;color:#dbeafe;font-size:13px;line-height:1.5;letter-spacing:1px;text-transform:uppercase;">Newsletter</p>
      </td></tr>
      <tr><td style="height:4px;line-height:4px;font-size:1px;background:#e74c3c;">&nbsp;</td></tr>
      <tr><td style="background:#ffffff;padding:40px 36px;color:#2c3e50;font-size:15px;line-height:1.8;">{content}</td></tr>
      <tr><td align="center" style="background:#1a1a2e;padding:28px 32px;text-align:center;">
        <p style="margin:0 0 6px;font-size:13px;line-height:1.5;color:#cbd5e1;">&copy; ' . date('Y') . ' {from_name}</p>
        <p style="margin:0 0 12px;font-size:11px;line-height:1.5;color:#94a3b8;">You received this newsletter from VolunteerOps.</p>
        <p style="margin:0;padding-top:12px;border-top:1px solid #334155;font-size:11px;line-height:1.5;color:#64748b;">Powered by <span style="color:#e74c3c;">VolunteerOps</span></p>
      </td></tr>
    </table>
  </td></tr>
</table>
</body>
</html>';

                $oldDefaults = dbFetchAll("SELECT id FROM newsletter_templates WHERE is_default = 1 ORDER BY id ASC");
                $oldDefaultIds = array_map('intval', array_column($oldDefaults, 'id'));

                $blue = dbFetchOne(
                    "SELECT id, body_html FROM newsletter_templates
                     WHERE body_html LIKE '%background:#0f3460%' AND body_html LIKE '%{content}%'
                     ORDER BY is_default DESC, id ASC LIMIT 1"
                );

                if ($blue) {
                    $targetId = (int)$blue['id'];
                    $bodyHtml = (string)$blue['body_html'];
                } else {
                    $targetId = (int)dbFetchValue("SELECT id FROM newsletter_templates WHERE is_default = 1 ORDER BY id ASC LIMIT 1");
                    if ($targetId <= 0) {
                        $targetId = (int)dbFetchValue("SELECT id FROM newsletter_templates ORDER BY id ASC LIMIT 1");
                    }
                    if ($targetId <= 0) {
                        $targetId = dbInsert(
                            "INSERT INTO newsletter_templates (name, body_html, is_default, created_at, updated_at) VALUES (?, ?, 1, NOW(), NOW())",
                            ['Email Safe Blue', $fallbackBodyHtml]
                        );
                    }
                    $bodyHtml = $fallbackBodyHtml;
                }

                dbExecute(
                    "UPDATE newsletter_templates SET name = ?, body_html = ?, is_default = 1, updated_at = NOW() WHERE id = ?",
                    ['Email Safe Blue', $bodyHtml, $targetId]
                );
                dbExecute("UPDATE newsletter_templates SET is_default = 0 WHERE id != ?", [$targetId]);

                if (!empty($oldDefaultIds)) {
                    $placeholders = implode(',', array_fill(0, count($oldDefaultIds), '?'));
                    dbExecute(
                        "UPDATE newsletters
                         SET template_id = ?
                         WHERE status = 'draft'
                           AND (template_id IS NULL OR template_id IN ($placeholders))",
                        array_merge([$targetId], $oldDefaultIds)
                    );
                } else {
                    dbExecute(
                        "UPDATE newsletters SET template_id = ? WHERE status = 'draft' AND template_id IS NULL",
                        [$targetId]
                    );
                }
            },
        ],

        [
            'version'     => 53,
            'description' => 'Backfill QR check-ins as attended participation rows',
            'up' => function () {
                dbExecute(
                    "UPDATE participation_requests pr
                     JOIN shifts s ON s.id = pr.shift_id
                     SET pr.attended = 1,
                         pr.actual_hours = COALESCE(pr.actual_hours, ROUND(TIMESTAMPDIFF(MINUTE, s.start_time, s.end_time) / 60, 2)),
                         pr.actual_start_time = COALESCE(pr.actual_start_time, TIME(s.start_time)),
                         pr.actual_end_time = COALESCE(pr.actual_end_time, TIME(s.end_time)),
                         pr.updated_at = NOW()
                     WHERE pr.status = ?
                       AND pr.attendance_confirmed_at IS NOT NULL
                       AND pr.attended = 0
                       AND pr.attendance_confirmed_by = pr.volunteer_id",
                    [PARTICIPATION_APPROVED]
                );
            },
        ],

        [
            'version'     => 54,
            'description' => 'Repair admin-confirmed absences after QR attendance backfill',
            'up' => function () {
                dbExecute(
                    "UPDATE participation_requests pr
                     JOIN shifts s ON s.id = pr.shift_id
                     SET pr.attended = 0,
                         pr.actual_hours = NULL,
                         pr.actual_start_time = NULL,
                         pr.actual_end_time = NULL,
                         pr.updated_at = NOW()
                     WHERE pr.status = ?
                       AND pr.attendance_confirmed_at IS NOT NULL
                       AND pr.attendance_confirmed_by IS NOT NULL
                       AND pr.attendance_confirmed_by != pr.volunteer_id
                       AND pr.points_awarded = 0
                       AND pr.updated_at > pr.attendance_confirmed_at
                       AND pr.actual_hours = ROUND(TIMESTAMPDIFF(MINUTE, s.start_time, s.end_time) / 60, 2)
                       AND pr.actual_start_time = TIME(s.start_time)
                       AND pr.actual_end_time = TIME(s.end_time)",
                    [PARTICIPATION_APPROVED]
                );
            },
        ],

        [
            'version'     => 55,
            'description' => 'Add seminar type to citizens',
            'up' => function () {
                $cols = dbFetchAll("SHOW COLUMNS FROM citizens LIKE 'seminar_type'");
                if (empty($cols)) {
                    dbExecute("ALTER TABLE citizens ADD COLUMN seminar_type VARCHAR(30) NULL AFTER last_name_lat");
                }
            },
        ],

        [
            'version'     => 56,
            'description' => 'Add AFM field to volunteer users',
            'up' => function () {
                $cols = dbFetchAll("SHOW COLUMNS FROM users LIKE 'afm'");
                if (empty($cols)) {
                    $afterColumn = dbFetchAll("SHOW COLUMNS FROM users LIKE 'id_card'") ? 'id_card' : 'phone';
                    dbExecute("ALTER TABLE users ADD COLUMN afm VARCHAR(20) NULL AFTER {$afterColumn}");
                }
            },
        ],

        [
            'version'     => 57,
            'description' => 'Normalize attendance hours and remove points from absences',
            'up' => function () {
                dbExecute(
                    "UPDATE participation_requests pr
                     JOIN shifts s ON s.id = pr.shift_id
                     SET pr.actual_hours = COALESCE(NULLIF(pr.actual_hours, 0), ROUND(TIMESTAMPDIFF(MINUTE, s.start_time, s.end_time) / 60, 2)),
                         pr.actual_start_time = COALESCE(pr.actual_start_time, TIME(s.start_time)),
                         pr.actual_end_time = COALESCE(pr.actual_end_time, TIME(s.end_time)),
                         pr.updated_at = NOW()
                     WHERE pr.status = ?
                       AND pr.attended = 1
                       AND (pr.actual_hours IS NULL OR pr.actual_hours <= 0 OR pr.actual_start_time IS NULL OR pr.actual_end_time IS NULL)",
                    [PARTICIPATION_APPROVED]
                );

                $pointableType = 'App\\Models\\Shift';
                dbExecute(
                    "UPDATE users u
                     JOIN (
                         SELECT pr.volunteer_id,
                                COALESCE(SUM(vp.points), 0) AS total_points,
                                COALESCE(SUM(CASE WHEN vp.created_at >= DATE_FORMAT(CURDATE(), '%Y-%m-01') THEN vp.points ELSE 0 END), 0) AS monthly_points
                         FROM participation_requests pr
                         JOIN shifts s ON s.id = pr.shift_id
                         JOIN volunteer_points vp
                           ON vp.user_id = pr.volunteer_id
                          AND vp.reason = ?
                          AND vp.pointable_type = ?
                          AND vp.pointable_id = s.id
                         WHERE pr.attended = 0
                           AND pr.points_awarded = 1
                         GROUP BY pr.volunteer_id
                     ) x ON x.volunteer_id = u.id
                     SET u.total_points = GREATEST(u.total_points - x.total_points, 0),
                         u.monthly_points = GREATEST(u.monthly_points - x.monthly_points, 0),
                         u.updated_at = NOW()",
                    ['SHIFT_COMPLETED', $pointableType]
                );

                dbExecute(
                    "DELETE vp
                     FROM volunteer_points vp
                     JOIN participation_requests pr ON pr.volunteer_id = vp.user_id
                     JOIN shifts s ON s.id = pr.shift_id AND s.id = vp.pointable_id
                     WHERE pr.attended = 0
                       AND pr.points_awarded = 1
                       AND vp.reason = ?
                       AND vp.pointable_type = ?",
                    ['SHIFT_COMPLETED', $pointableType]
                );

                dbExecute(
                    "UPDATE participation_requests
                     SET points_awarded = 0,
                         actual_hours = NULL,
                         actual_start_time = NULL,
                         actual_end_time = NULL,
                         updated_at = NOW()
                     WHERE attended = 0
                       AND (points_awarded = 1 OR actual_hours IS NOT NULL OR actual_start_time IS NOT NULL OR actual_end_time IS NOT NULL)"
                );
            },
        ],

        [
            'version'     => 58,
            'description' => 'Create custom_roles and custom_role_permissions tables, add custom_role_id to users',
            'up' => function () {
                // custom_roles table
                $table = dbFetchOne(
                    "SELECT TABLE_NAME FROM INFORMATION_SCHEMA.TABLES
                     WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'custom_roles'"
                );
                if (!$table) {
                    dbExecute(
                        "CREATE TABLE custom_roles (
                            id          INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                            name        VARCHAR(100) NOT NULL,
                            description TEXT NULL,
                            color       VARCHAR(7) NOT NULL DEFAULT '#6c757d',
                            is_default  TINYINT(1) NOT NULL DEFAULT 0,
                            created_by  INT UNSIGNED NULL,
                            created_at  TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                            updated_at  TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                            UNIQUE KEY uq_custom_roles_name (name)
                        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
                    );
                }

                // custom_role_permissions table
                $table2 = dbFetchOne(
                    "SELECT TABLE_NAME FROM INFORMATION_SCHEMA.TABLES
                     WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'custom_role_permissions'"
                );
                if (!$table2) {
                    dbExecute(
                        "CREATE TABLE custom_role_permissions (
                            role_id   INT UNSIGNED NOT NULL,
                            page_slug VARCHAR(100) NOT NULL,
                            PRIMARY KEY (role_id, page_slug),
                            CONSTRAINT fk_crp_role FOREIGN KEY (role_id)
                                REFERENCES custom_roles(id) ON DELETE CASCADE
                        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
                    );
                }

                // custom_role_id column on users
                $col = dbFetchOne(
                    "SELECT COLUMN_NAME FROM INFORMATION_SCHEMA.COLUMNS
                     WHERE TABLE_SCHEMA = DATABASE()
                       AND TABLE_NAME   = 'users'
                       AND COLUMN_NAME  = 'custom_role_id'"
                );
                if (!$col) {
                    dbExecute(
                        "ALTER TABLE users
                         ADD COLUMN custom_role_id INT UNSIGNED NULL DEFAULT NULL
                         AFTER role,
                         ADD CONSTRAINT fk_users_custom_role
                             FOREIGN KEY (custom_role_id) REFERENCES custom_roles(id) ON DELETE SET NULL"
                    );
                }
            },
        ],

        [
            'version'     => 59,
            'description' => 'Downgrade legacy DEPARTMENT_ADMIN and SHIFT_LEADER users to VOLUNTEER role',
            'up' => function () {
                dbExecute(
                    "UPDATE users
                     SET role = 'VOLUNTEER', updated_at = NOW()
                     WHERE role IN ('DEPARTMENT_ADMIN', 'SHIFT_LEADER')"
                );
            },
        ],

        [
            'version'     => 60,
            'description' => 'Clear stale permission slugs from custom_role_permissions (old 13-slug system replaced by 21-slug system)',
            'up' => function () {
                $validSlugs = [
                    'ops_dashboard', 'attendance_manage',
                    'missions_view', 'missions_manage', 'shifts_manage', 'tasks_manage',
                    'volunteers_view', 'volunteers_manage', 'inactive_volunteers',
                    'reports',
                    'complaints_view', 'complaints_manage',
                    'training_view', 'training_manage', 'questions_manage',
                    'inventory_view', 'inventory_manage',
                    'citizens_view', 'citizens_manage',
                    'positions_manage', 'skills_manage', 'certificates_manage',
                ];
                $placeholders = implode(',', array_fill(0, count($validSlugs), '?'));
                dbExecute(
                    "DELETE FROM custom_role_permissions WHERE page_slug NOT IN ($placeholders)",
                    $validSlugs
                );
            },
        ],

        [
            'version'     => 61,
            'description' => 'Add registered_at and referral_source columns to citizens table',
            'up' => function () {
                $hasRegistered = !empty(dbFetchAll("SHOW COLUMNS FROM citizens LIKE 'registered_at'"));
                if (!$hasRegistered) {
                    dbExecute("ALTER TABLE citizens
                        ADD COLUMN registered_at DATE NULL AFTER notes,
                        ADD COLUMN referral_source VARCHAR(255) NULL AFTER registered_at");
                    // Backfill registered_at from created_at for existing rows
                    dbExecute("UPDATE citizens SET registered_at = DATE(created_at) WHERE registered_at IS NULL");
                }
            },
        ],

        [
            'version'     => 62,
            'description' => 'Create citizen_contacts table for communication history',
            'up' => function () {
                dbExecute("CREATE TABLE IF NOT EXISTS citizen_contacts (
                    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                    citizen_id INT UNSIGNED NOT NULL,
                    contact_date DATE NOT NULL,
                    quick_note VARCHAR(255) NULL,
                    notes TEXT NULL,
                    created_by INT UNSIGNED NULL,
                    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                    INDEX idx_cc_citizen (citizen_id),
                    CONSTRAINT fk_cc_citizen FOREIGN KEY (citizen_id) REFERENCES citizens(id) ON DELETE CASCADE
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
            },
        ],

        [
            'version'     => 63,
            'description' => 'Create volunteer subscription payment history and reminder tracking',
            'up' => function () {
                dbExecute("CREATE TABLE IF NOT EXISTS volunteer_subscriptions (
                    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                    user_id INT UNSIGNED NOT NULL,
                    payment_date DATE NOT NULL,
                    expiry_date DATE NOT NULL,
                    amount DECIMAL(10,2) NULL,
                    payment_method VARCHAR(50) NULL,
                    receipt_original_name VARCHAR(255) NULL,
                    receipt_stored_name VARCHAR(255) NULL,
                    notes TEXT NULL,
                    reminder_sent_3m TINYINT(1) NOT NULL DEFAULT 0,
                    reminder_sent_1m TINYINT(1) NOT NULL DEFAULT 0,
                    reminder_sent_1w TINYINT(1) NOT NULL DEFAULT 0,
                    reminder_sent_expired TINYINT(1) NOT NULL DEFAULT 0,
                    created_by INT UNSIGNED NULL,
                    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                    INDEX idx_vs_user_expiry (user_id, expiry_date),
                    INDEX idx_vs_reminders (expiry_date, reminder_sent_3m, reminder_sent_1m, reminder_sent_1w, reminder_sent_expired),
                    CONSTRAINT fk_vs_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
                    CONSTRAINT fk_vs_creator FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE SET NULL
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
            },
        ],

        [
            'version'     => 64,
            'description' => 'Track subscription renewals and reactivations',
            'up' => function () {
                $hasColumn = !empty(dbFetchAll("SHOW COLUMNS FROM volunteer_subscriptions LIKE 'renewal_kind'"));
                if (!$hasColumn) {
                    dbExecute("ALTER TABLE volunteer_subscriptions ADD COLUMN renewal_kind ENUM('RENEWAL','REACTIVATION') NOT NULL DEFAULT 'RENEWAL' AFTER expiry_date");
                }
            },
        ],

        [
            'version'     => 65,
            'description' => 'Add annual subscription email templates and notification settings',
            'up' => function () {
                $templates = [
                    ['subscription_expiry_3months', 'Συνδρομή Εθελοντή (3 μήνες)', 'Υπενθύμιση: Η συνδρομή λήγει σε 3 μήνες'],
                    ['subscription_expiry_1month', 'Συνδρομή Εθελοντή (1 μήνας)', 'Υπενθύμιση: Η συνδρομή λήγει σε 1 μήνα'],
                    ['subscription_expiry_1week', 'Συνδρομή Εθελοντή (1 εβδομάδα)', 'Επείγον: Η συνδρομή λήγει σε 1 εβδομάδα'],
                    ['subscription_expiry_expired', 'Συνδρομή Εθελοντή (ληγμένη)', 'Η ετήσια συνδρομή έχει λήξει'],
                ];
                foreach ($templates as [$code, $name, $subject]) {
                    dbExecute("INSERT IGNORE INTO email_templates (code, name, subject, body_html, is_active) VALUES (?, ?, ?, ?, 1)", [$code, $name, $subject, '<p>Αγαπητέ/ή {{user_name}},</p><p>Η ετήσια συνδρομή του/της <strong>{{volunteer_name}}</strong> λήγει στις <strong>{{expiry_date}}</strong>.</p><p>Υπόλοιπο: {{days_remaining}} ημέρες.</p><p>Παρακαλούμε φροντίστε για την ανανέωσή της.</p>']);
                    dbExecute("INSERT IGNORE INTO notification_settings (code, name, description, email_enabled, email_template_id) VALUES (?, ?, ?, 1, (SELECT id FROM email_templates WHERE code = ?))", [$code, $name, 'Υπενθύμιση λήξης ετήσιας συνδρομής', $code]);
                }
            },
        ],

        [
            'version'     => 66,
            'description' => 'Upgrade annual subscription emails to branded templates',
            'up' => function () {
                $makeTemplate = function ($color, $icon, $heading, $intro, $urgent = '') {
                    return '<div style="background:#eef2f7;padding:28px 0 40px;font-family:Helvetica Neue,Arial,sans-serif;"><div style="max-width:600px;margin:0 auto;"><div style="background:'.$color.';padding:30px 40px 26px;border-radius:12px 12px 0 0;text-align:center;">{{logo_html}}<p style="color:rgba(255,255,255,.72);font-size:11px;letter-spacing:2px;text-transform:uppercase;margin:0 0 8px;">{{app_name}}</p><div style="font-size:34px;margin:0 0 8px;">'.$icon.'</div><h1 style="color:#fff;margin:0;font-size:23px;">'.$heading.'</h1></div><div style="background:#fff;padding:36px 40px 40px;border-radius:0 0 12px 12px;"><h2 style="color:#1f2937;font-size:18px;margin:0 0 14px;">Αγαπητέ/ή {{user_name}},</h2><p style="color:#4b5563;line-height:1.65;font-size:15px;">'.$intro.'</p><div style="background:#f9fafb;border-left:4px solid '.$color.';padding:16px 20px;border-radius:0 8px 8px 0;margin:20px 0;"><p style="margin:0 0 8px;color:#6b7280;font-size:13px;">ΕΘΕΛΟΝΤΗΣ</p><p style="margin:0 0 12px;color:#111827;font-weight:700;">{{volunteer_name}}</p><p style="margin:0 0 8px;color:#6b7280;font-size:13px;">ΗΜΕΡΟΜΗΝΙΑ ΛΗΞΗΣ</p><p style="margin:0;color:#111827;font-weight:700;">{{expiry_date}} · {{days_remaining}} ημέρες</p></div>'.$urgent.'<p style="color:#4b5563;line-height:1.65;font-size:15px;">Συνδεθείτε στο σύστημα για να δείτε ή να ενημερώσετε τη συνδρομή.</p><div style="text-align:center;margin:28px 0 4px;"><a href="{{login_url}}" style="background:'.$color.';color:#fff;text-decoration:none;padding:13px 34px;border-radius:8px;font-weight:700;display:inline-block;">Προβολή Συνδρομής</a></div></div></div></div>';
                };
                $templates = [
                    ['subscription_expiry_3months', '#0ea5e9', '&#128203;', 'Υπενθύμιση Ετήσιας Συνδρομής', 'Η ετήσια συνδρομή πλησιάζει στη λήξη της. Υπάρχει ακόμη χρόνος για έγκαιρη ανανέωση.', ''],
                    ['subscription_expiry_1month', '#eab308', '&#9888;', 'Η Συνδρομή Λήγει Σύντομα', 'Η ετήσια συνδρομή λήγει σε λιγότερο από έναν μήνα. Παρακαλούμε προγραμματίστε την ανανέωση.', ''],
                    ['subscription_expiry_1week', '#f97316', '&#9888;', 'Επείγουσα Υπενθύμιση', 'Η ετήσια συνδρομή λήγει σε μία εβδομάδα. Απαιτείται άμεση ενέργεια.', ''],
                    ['subscription_expiry_expired', '#dc2626', '&#10060;', 'Η Συνδρομή Έληξε', 'Η ετήσια συνδρομή έχει λήξει. Παρακαλούμε προχωρήστε άμεσα σε ανανέωση.', '<div style="background:#fef2f2;border:1px solid #fecaca;color:#991b1b;padding:14px 16px;border-radius:8px;font-weight:600;">Η συνδρομή δεν είναι πλέον ενεργή.</div>'],
                ];
                foreach ($templates as [$code, $color, $icon, $heading, $intro, $urgent]) {
                    dbExecute("UPDATE email_templates SET body_html = ? WHERE code = ?", [$makeTemplate($color, $icon, $heading, $intro, $urgent), $code]);
                }
            },
        ],

        [
            'version'     => 67,
            'description' => 'Track annual subscription coverage duration',
            'up' => function () {
                if (empty(dbFetchAll("SHOW COLUMNS FROM volunteer_subscriptions LIKE 'coverage_years'"))) {
                    dbExecute("ALTER TABLE volunteer_subscriptions ADD COLUMN coverage_years TINYINT UNSIGNED NOT NULL DEFAULT 1 AFTER renewal_kind");
                }
            },
        ],

        [
            'version'     => 68,
            'description' => 'Add receipt number to annual subscriptions',
            'up' => function () {
                if (empty(dbFetchAll("SHOW COLUMNS FROM volunteer_subscriptions LIKE 'receipt_number'"))) {
                    dbExecute("ALTER TABLE volunteer_subscriptions ADD COLUMN receipt_number VARCHAR(100) NULL AFTER payment_method");
                }
            },
        ],

        [
            'version'     => 69,
            'description' => 'Add member-reported IRIS subscription payment requests',
            'up' => function () {
                dbExecute("CREATE TABLE IF NOT EXISTS subscription_iris_requests (
                    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                    user_id INT UNSIGNED NOT NULL,
                    subscription_id INT UNSIGNED NOT NULL,
                    coverage_years TINYINT UNSIGNED NOT NULL,
                    annual_amount DECIMAL(10,2) NOT NULL,
                    total_amount DECIMAL(10,2) NOT NULL,
                    status ENUM('PREPARED','REPORTED','SEEN','COMPLETED','CANCELLED') NOT NULL DEFAULT 'PREPARED',
                    payment_reported_at DATETIME NULL,
                    seen_at DATETIME NULL,
                    seen_by INT UNSIGNED NULL,
                    completed_at DATETIME NULL,
                    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                    INDEX idx_sir_user_status (user_id, status, id),
                    INDEX idx_sir_subscription_status (subscription_id, status, id),
                    CONSTRAINT fk_sir_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
                    CONSTRAINT fk_sir_subscription FOREIGN KEY (subscription_id) REFERENCES volunteer_subscriptions(id) ON DELETE CASCADE,
                    CONSTRAINT fk_sir_seen_by FOREIGN KEY (seen_by) REFERENCES users(id) ON DELETE SET NULL
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

                foreach ([
                    'subscription_iris_renewal_days' => '90',
                    'subscription_iris_annual_amount' => '30',
                    'subscription_iris_tax_id' => '996695642',
                ] as $key => $value) {
                    dbExecute("INSERT INTO settings (setting_key, setting_value, created_at, updated_at)
                        VALUES (?, ?, NOW(), NOW()) ON DUPLICATE KEY UPDATE setting_key = setting_key", [$key, $value]);
                }

                $templateCode = 'subscription_iris_request_seen';
                dbExecute("INSERT INTO email_templates (code, name, subject, body_html, description, available_variables, is_active)
                    VALUES (?, ?, ?, ?, ?, ?, 1)
                    ON DUPLICATE KEY UPDATE name = VALUES(name), subject = VALUES(subject), body_html = VALUES(body_html), description = VALUES(description), available_variables = VALUES(available_variables)", [
                    $templateCode,
                    'IRIS: λήψη αιτήματος πληρωμής',
                    'Λήψη αιτήματος πληρωμής IRIS',
                    '<div style="font-family:Arial,sans-serif;background:#f4f7fb;padding:28px"><div style="max-width:600px;margin:auto;background:#fff;border-radius:12px;overflow:hidden"><div style="background:#2563eb;color:#fff;padding:26px 32px"><h1 style="margin:0;font-size:22px">Λήψη αιτήματος πληρωμής IRIS</h1></div><div style="padding:30px 32px;color:#334155;line-height:1.6"><p>Αγαπητέ/ή {{user_name}},</p><p>Η διοίκηση έλαβε γνώση του αιτήματος πληρωμής IRIS για την ετήσια συνδρομή σας.</p><div style="background:#eff6ff;border-left:4px solid #2563eb;padding:14px 16px"><strong>Διάρκεια:</strong> {{coverage_years}} έτη<br><strong>Ποσό:</strong> {{total_amount}}</div><p>Η ενεργοποίηση της συνδρομής θα γίνει μετά την επιβεβαίωση της πληρωμής.</p><p>Με εκτίμηση,<br>{{app_name}}</p></div></div></div>',
                    'Ενημέρωση εθελοντή όταν admin λάβει γνώση αιτήματος IRIS',
                    '{{user_name}}, {{volunteer_name}}, {{coverage_years}}, {{total_amount}}, {{app_name}}, {{login_url}}',
                ]);
                dbExecute("INSERT INTO notification_settings (code, name, description, email_enabled, email_template_id)
                    VALUES (?, ?, ?, 1, (SELECT id FROM email_templates WHERE code = ?))
                    ON DUPLICATE KEY UPDATE name = VALUES(name), description = VALUES(description), email_template_id = VALUES(email_template_id)", [
                    $templateCode, 'IRIS: λήψη αιτήματος πληρωμής', 'Ενημέρωση όταν ο admin λάβει γνώση αιτήματος IRIS', $templateCode
                ]);
            },
        ],

        [
            'version'     => 70,
            'description' => 'Add per-mission operational dashboard visibility',
            'up' => function () {
                if (empty(dbFetchAll("SHOW COLUMNS FROM missions LIKE 'show_in_ops'"))) {
                    dbExecute("ALTER TABLE missions ADD COLUMN show_in_ops TINYINT(1) NOT NULL DEFAULT 0 AFTER mission_type_id");
                }

                // Health and rescue missions are operational by default, including existing records.
                dbExecute("UPDATE missions m
                    JOIN mission_types mt ON mt.id = m.mission_type_id
                    SET m.show_in_ops = 1
                    WHERE mt.name IN ('Υγειονομική', 'Διασωστική')");
            },
        ],

        [
            'version'     => 71,
            'description' => 'Create mission_teams + mission_team_members tables (War Room team assignments)',
            'up' => function () {
                $table = dbFetchOne(
                    "SELECT TABLE_NAME FROM INFORMATION_SCHEMA.TABLES
                     WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'mission_teams'"
                );
                if (!$table) {
                    dbExecute(
                        "CREATE TABLE mission_teams (
                            id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                            mission_id INT UNSIGNED NOT NULL,
                            codename VARCHAR(20) NOT NULL,
                            team_number TINYINT UNSIGNED NOT NULL,
                            leader_id INT UNSIGNED NULL,
                            created_by INT UNSIGNED NOT NULL,
                            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                            updated_at TIMESTAMP NULL DEFAULT NULL ON UPDATE CURRENT_TIMESTAMP,
                            FOREIGN KEY (mission_id) REFERENCES missions(id) ON DELETE CASCADE,
                            FOREIGN KEY (leader_id) REFERENCES users(id) ON DELETE SET NULL,
                            FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE CASCADE,
                            UNIQUE KEY uniq_mission_number (mission_id, team_number)
                        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
                    );
                }

                $table2 = dbFetchOne(
                    "SELECT TABLE_NAME FROM INFORMATION_SCHEMA.TABLES
                     WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'mission_team_members'"
                );
                if (!$table2) {
                    dbExecute(
                        "CREATE TABLE mission_team_members (
                            id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                            team_id INT UNSIGNED NOT NULL,
                            mission_id INT UNSIGNED NOT NULL,
                            user_id INT UNSIGNED NOT NULL,
                            added_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                            FOREIGN KEY (team_id) REFERENCES mission_teams(id) ON DELETE CASCADE,
                            FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
                            UNIQUE KEY uniq_mission_user (mission_id, user_id)
                        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
                    );
                }
            },
        ],

        [
            'version'     => 72,
            'description' => 'Add team_id to mission_chat_messages (War Room private team chat) + register mission_team_chat notification',
            'up' => function () {
                // mission_chat_messages already exists (shipped since install via schema.sql, for the
                // existing mission-view.php general chat) — just extend it with a nullable team_id.
                $table = dbFetchOne(
                    "SELECT TABLE_NAME FROM INFORMATION_SCHEMA.TABLES
                     WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'mission_chat_messages'"
                );
                if (!$table) {
                    dbExecute(
                        "CREATE TABLE mission_chat_messages (
                            id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                            mission_id INT UNSIGNED NOT NULL,
                            user_id INT UNSIGNED NOT NULL,
                            message TEXT NOT NULL,
                            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                            FOREIGN KEY (mission_id) REFERENCES missions(id) ON DELETE CASCADE,
                            FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
                            INDEX idx_mission_created (mission_id, created_at)
                        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
                    );
                }

                $col = dbFetchOne(
                    "SELECT COLUMN_NAME FROM INFORMATION_SCHEMA.COLUMNS
                     WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'mission_chat_messages' AND COLUMN_NAME = 'team_id'"
                );
                if (!$col) {
                    dbExecute("ALTER TABLE mission_chat_messages ADD COLUMN team_id INT UNSIGNED NULL AFTER mission_id");
                }

                $fk = dbFetchOne(
                    "SELECT CONSTRAINT_NAME FROM INFORMATION_SCHEMA.KEY_COLUMN_USAGE
                     WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'mission_chat_messages'
                       AND COLUMN_NAME = 'team_id' AND REFERENCED_TABLE_NAME = 'mission_teams'"
                );
                if (!$fk) {
                    dbExecute("ALTER TABLE mission_chat_messages ADD CONSTRAINT fk_mission_chat_team FOREIGN KEY (team_id) REFERENCES mission_teams(id) ON DELETE CASCADE");
                }

                $idx = dbFetchOne(
                    "SELECT INDEX_NAME FROM INFORMATION_SCHEMA.STATISTICS
                     WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'mission_chat_messages' AND INDEX_NAME = 'idx_chat_room'"
                );
                if (!$idx) {
                    dbExecute("ALTER TABLE mission_chat_messages ADD INDEX idx_chat_room (mission_id, team_id, id)");
                }

                $ns = dbFetchOne("SELECT id FROM notification_settings WHERE code = 'mission_team_chat'");
                if (!$ns) {
                    dbInsert(
                        "INSERT INTO notification_settings (code, name, description, email_enabled, email_template_id)
                         VALUES (?, ?, ?, 1, NULL)",
                        [
                            'mission_team_chat',
                            'Μήνυμα Ομάδας War Room',
                            'Νέο μήνυμα στο ιδιωτικό chat της ομάδας σας σε μια αποστολή (μόνο push/εντός εφαρμογής, όχι email)',
                        ]
                    );
                }
            },
        ],

        [
            'version'     => 73,
            'description' => 'Create mission_dispatch_points table (War Room send point/area to teams)',
            'up' => function () {
                $table = dbFetchOne(
                    "SELECT TABLE_NAME FROM INFORMATION_SCHEMA.TABLES
                     WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'mission_dispatch_points'"
                );
                if (!$table) {
                    dbExecute(
                        "CREATE TABLE mission_dispatch_points (
                            id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                            mission_id INT UNSIGNED NOT NULL,
                            team_id INT UNSIGNED NULL,
                            type ENUM('point','polygon') NOT NULL,
                            geo TEXT NOT NULL,
                            label VARCHAR(255) NULL,
                            created_by INT UNSIGNED NOT NULL,
                            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                            FOREIGN KEY (mission_id) REFERENCES missions(id) ON DELETE CASCADE,
                            FOREIGN KEY (team_id) REFERENCES mission_teams(id) ON DELETE CASCADE,
                            FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE CASCADE,
                            INDEX idx_dispatch_mission (mission_id, team_id)
                        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
                    );
                }

                $ns = dbFetchOne("SELECT id FROM notification_settings WHERE code = 'mission_dispatch_point'");
                if (!$ns) {
                    dbInsert(
                        "INSERT INTO notification_settings (code, name, description, email_enabled, email_template_id)
                         VALUES (?, ?, ?, 1, NULL)",
                        [
                            'mission_dispatch_point',
                            'Αποστολή Στίγματος/Περιοχής War Room',
                            'Ο υπεύθυνος σας έστειλε ένα σημείο ή περιοχή στον χάρτη της αποστολής (μόνο push/εντός εφαρμογής, όχι email)',
                        ]
                    );
                }
            },
        ],

        [
            'version'     => 74,
            'description' => 'Create mission_dispatch_acks table (War Room team arrival reports)',
            'up' => function () {
                $table = dbFetchOne(
                    "SELECT TABLE_NAME FROM INFORMATION_SCHEMA.TABLES
                     WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'mission_dispatch_acks'"
                );
                if (!$table) {
                    dbExecute(
                        "CREATE TABLE mission_dispatch_acks (
                            id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                            dispatch_id INT UNSIGNED NOT NULL,
                            team_id INT UNSIGNED NULL,
                            user_id INT UNSIGNED NOT NULL,
                            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                            FOREIGN KEY (dispatch_id) REFERENCES mission_dispatch_points(id) ON DELETE CASCADE,
                            FOREIGN KEY (team_id) REFERENCES mission_teams(id) ON DELETE SET NULL,
                            FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
                            UNIQUE KEY uniq_dispatch_user (dispatch_id, user_id),
                            INDEX idx_dispatch_ack (dispatch_id)
                        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
                    );
                }

                $ns = dbFetchOne("SELECT id FROM notification_settings WHERE code = 'mission_dispatch_ack'");
                if (!$ns) {
                    dbInsert(
                        "INSERT INTO notification_settings (code, name, description, email_enabled, email_template_id)
                         VALUES (?, ?, ?, 1, NULL)",
                        [
                            'mission_dispatch_ack',
                            'Αναφορά Άφιξης Ομάδας War Room',
                            'Μια ομάδα ανέφερε άφιξη σε σημείο/περιοχή που της στάλθηκε (μόνο push/εντός εφαρμογής, όχι email)',
                        ]
                    );
                }
            },
        ],

        [
            'version'     => 75,
            'description' => 'Create mission_photos table (War Room field photo requests/uploads)',
            'up' => function () {
                $table = dbFetchOne(
                    "SELECT TABLE_NAME FROM INFORMATION_SCHEMA.TABLES
                     WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'mission_photos'"
                );
                if (!$table) {
                    dbExecute(
                        "CREATE TABLE mission_photos (
                            id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                            mission_id INT UNSIGNED NOT NULL,
                            user_id INT UNSIGNED NOT NULL,
                            stored_name VARCHAR(255) NOT NULL,
                            original_name VARCHAR(255) NULL,
                            mime_type VARCHAR(100) NOT NULL,
                            file_size INT UNSIGNED NOT NULL,
                            lat DECIMAL(10,7) NULL,
                            lng DECIMAL(10,7) NULL,
                            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                            FOREIGN KEY (mission_id) REFERENCES missions(id) ON DELETE CASCADE,
                            FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
                            INDEX idx_photo_mission (mission_id, created_at)
                        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
                    );
                }

                $ns1 = dbFetchOne("SELECT id FROM notification_settings WHERE code = 'mission_photo_request'");
                if (!$ns1) {
                    dbInsert(
                        "INSERT INTO notification_settings (code, name, description, email_enabled, email_template_id)
                         VALUES (?, ?, ?, 1, NULL)",
                        [
                            'mission_photo_request',
                            'Ζήτηση Φωτογραφίας War Room',
                            'Ο υπεύθυνος σας ζήτησε να στείλετε φωτογραφία από το πεδίο (μόνο push/εντός εφαρμογής, όχι email)',
                        ]
                    );
                }

                $ns2 = dbFetchOne("SELECT id FROM notification_settings WHERE code = 'mission_photo_received'");
                if (!$ns2) {
                    dbInsert(
                        "INSERT INTO notification_settings (code, name, description, email_enabled, email_template_id)
                         VALUES (?, ?, ?, 1, NULL)",
                        [
                            'mission_photo_received',
                            'Λήψη Φωτογραφίας War Room',
                            'Ένας εθελοντής έστειλε φωτογραφία από το πεδίο (μόνο push/εντός εφαρμογής, όχι email)',
                        ]
                    );
                }
            },
        ],

        [
            'version'     => 76,
            'description' => 'Add media_type to mission_photos (War Room video requests/uploads)',
            'up' => function () {
                $col = dbFetchOne(
                    "SELECT COLUMN_NAME FROM INFORMATION_SCHEMA.COLUMNS
                     WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'mission_photos' AND COLUMN_NAME = 'media_type'"
                );
                if (!$col) {
                    dbExecute("ALTER TABLE mission_photos ADD COLUMN media_type ENUM('photo','video') NOT NULL DEFAULT 'photo' AFTER user_id");
                }

                $ns1 = dbFetchOne("SELECT id FROM notification_settings WHERE code = 'mission_video_request'");
                if (!$ns1) {
                    dbInsert(
                        "INSERT INTO notification_settings (code, name, description, email_enabled, email_template_id)
                         VALUES (?, ?, ?, 1, NULL)",
                        [
                            'mission_video_request',
                            'Ζήτηση Βίντεο War Room',
                            'Ο υπεύθυνος σας ζήτησε να στείλετε βίντεο από το πεδίο (μόνο push/εντός εφαρμογής, όχι email)',
                        ]
                    );
                }

                $ns2 = dbFetchOne("SELECT id FROM notification_settings WHERE code = 'mission_video_received'");
                if (!$ns2) {
                    dbInsert(
                        "INSERT INTO notification_settings (code, name, description, email_enabled, email_template_id)
                         VALUES (?, ?, ?, 1, NULL)",
                        [
                            'mission_video_received',
                            'Λήψη Βίντεο War Room',
                            'Ένας εθελοντής έστειλε βίντεο από το πεδίο (μόνο push/εντός εφαρμογής, όχι email)',
                        ]
                    );
                }
            },
        ],

        [
            'version'     => 77,
            'description' => 'War Room order acknowledgment + response-time tracking (mission_orders, mission_order_recipients, mission_dispatch_receipts)',
            'up' => function () {
                $t1 = dbFetchOne(
                    "SELECT TABLE_NAME FROM INFORMATION_SCHEMA.TABLES
                     WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'mission_orders'"
                );
                if (!$t1) {
                    dbExecute(
                        "CREATE TABLE mission_orders (
                            id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                            mission_id INT UNSIGNED NOT NULL,
                            order_type ENUM('location','photo','video') NOT NULL,
                            created_by INT UNSIGNED NOT NULL,
                            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                            FOREIGN KEY (mission_id) REFERENCES missions(id) ON DELETE CASCADE,
                            FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE CASCADE,
                            INDEX idx_order_mission (mission_id, order_type)
                        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
                    );
                }

                $t2 = dbFetchOne(
                    "SELECT TABLE_NAME FROM INFORMATION_SCHEMA.TABLES
                     WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'mission_order_recipients'"
                );
                if (!$t2) {
                    dbExecute(
                        "CREATE TABLE mission_order_recipients (
                            id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                            order_id INT UNSIGNED NOT NULL,
                            user_id INT UNSIGNED NOT NULL,
                            team_id INT UNSIGNED NULL,
                            acknowledged_at TIMESTAMP NULL,
                            fulfilled_at TIMESTAMP NULL,
                            UNIQUE KEY uniq_order_user (order_id, user_id),
                            FOREIGN KEY (order_id) REFERENCES mission_orders(id) ON DELETE CASCADE,
                            FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
                            FOREIGN KEY (team_id) REFERENCES mission_teams(id) ON DELETE SET NULL
                        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
                    );
                }

                $t3 = dbFetchOne(
                    "SELECT TABLE_NAME FROM INFORMATION_SCHEMA.TABLES
                     WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'mission_dispatch_receipts'"
                );
                if (!$t3) {
                    dbExecute(
                        "CREATE TABLE mission_dispatch_receipts (
                            id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                            dispatch_id INT UNSIGNED NOT NULL,
                            team_id INT UNSIGNED NULL,
                            user_id INT UNSIGNED NOT NULL,
                            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                            UNIQUE KEY uniq_dispatch_user (dispatch_id, user_id),
                            FOREIGN KEY (dispatch_id) REFERENCES mission_dispatch_points(id) ON DELETE CASCADE,
                            FOREIGN KEY (team_id) REFERENCES mission_teams(id) ON DELETE SET NULL,
                            FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
                        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
                    );
                }
            },
        ],

        [
            'version'     => 78,
            'description' => 'Add task order type + task_text to mission_orders (War Room free-form task orders)',
            'up' => function () {
                $col = dbFetchOne(
                    "SELECT COLUMN_NAME FROM INFORMATION_SCHEMA.COLUMNS
                     WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'mission_orders' AND COLUMN_NAME = 'task_text'"
                );
                if (!$col) {
                    dbExecute("ALTER TABLE mission_orders ADD COLUMN task_text TEXT NULL AFTER order_type");
                }

                $orderTypeCol = dbFetchValue(
                    "SELECT COLUMN_TYPE FROM INFORMATION_SCHEMA.COLUMNS
                     WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'mission_orders' AND COLUMN_NAME = 'order_type'"
                );
                if ($orderTypeCol && !str_contains($orderTypeCol, "'task'")) {
                    dbExecute("ALTER TABLE mission_orders MODIFY COLUMN order_type ENUM('location','photo','video','task') NOT NULL");
                }
            },
        ],

        [
            'version'     => 79,
            'description' => 'Create mission_shortage_reports table (War Room team-to-admin shortage ticketing)',
            'up' => function () {
                $table = dbFetchOne(
                    "SELECT TABLE_NAME FROM INFORMATION_SCHEMA.TABLES
                     WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'mission_shortage_reports'"
                );
                if (!$table) {
                    dbExecute(
                        "CREATE TABLE mission_shortage_reports (
                            id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                            mission_id INT UNSIGNED NOT NULL,
                            reporter_id INT UNSIGNED NOT NULL,
                            team_id INT UNSIGNED NULL,
                            shortage_type ENUM('people','equipment','medical','vehicle','other') NOT NULL,
                            severity ENUM('low','medium','high','critical') NOT NULL DEFAULT 'medium',
                            title VARCHAR(255) NOT NULL,
                            description TEXT NOT NULL,
                            acknowledged_at TIMESTAMP NULL,
                            acknowledged_by INT UNSIGNED NULL,
                            resolved_at TIMESTAMP NULL,
                            resolved_by INT UNSIGNED NULL,
                            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                            FOREIGN KEY (mission_id) REFERENCES missions(id) ON DELETE CASCADE,
                            FOREIGN KEY (reporter_id) REFERENCES users(id) ON DELETE CASCADE,
                            FOREIGN KEY (team_id) REFERENCES mission_teams(id) ON DELETE SET NULL,
                            FOREIGN KEY (acknowledged_by) REFERENCES users(id) ON DELETE SET NULL,
                            FOREIGN KEY (resolved_by) REFERENCES users(id) ON DELETE SET NULL,
                            INDEX idx_shortage_mission (mission_id, resolved_at)
                        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
                    );
                }

                $ns = dbFetchOne("SELECT id FROM notification_settings WHERE code = 'mission_shortage_report'");
                if (!$ns) {
                    dbInsert(
                        "INSERT INTO notification_settings (code, name, description, email_enabled, email_template_id)
                         VALUES (?, ?, ?, 1, NULL)",
                        [
                            'mission_shortage_report',
                            'Αναφορά Έλλειψης War Room (χαμηλή/μεσαία)',
                            'Ένας εθελοντής ανέφερε έλλειψη χαμηλής/μεσαίας σοβαρότητας (η υψηλή/κρίσιμη ειδοποιεί πάντα, ανεξαρτήτως ρύθμισης).',
                        ]
                    );
                }
            },
        ],

        [
            'version'     => 80,
            'description' => 'War Room live presence (mission_presence) + message order type for global-message ack-tracking',
            'up' => function () {
                $t = dbFetchOne(
                    "SELECT TABLE_NAME FROM INFORMATION_SCHEMA.TABLES
                     WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'mission_presence'"
                );
                if (!$t) {
                    dbExecute(
                        "CREATE TABLE mission_presence (
                            mission_id INT UNSIGNED NOT NULL,
                            user_id INT UNSIGNED NOT NULL,
                            last_seen_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                            PRIMARY KEY (mission_id, user_id),
                            FOREIGN KEY (mission_id) REFERENCES missions(id) ON DELETE CASCADE,
                            FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
                        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
                    );
                }

                $orderTypeCol = dbFetchValue(
                    "SELECT COLUMN_TYPE FROM INFORMATION_SCHEMA.COLUMNS
                     WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'mission_orders' AND COLUMN_NAME = 'order_type'"
                );
                if ($orderTypeCol && !str_contains($orderTypeCol, "'message'")) {
                    dbExecute("ALTER TABLE mission_orders MODIFY COLUMN order_type ENUM('location','photo','video','task','message') NOT NULL");
                }
            },
        ],

        [
            'version'     => 81,
            'description' => 'Create mission_sos_alerts table (War Room SOS alarm — GPS-tagged needs_help lifecycle)',
            'up' => function () {
                $table = dbFetchOne(
                    "SELECT TABLE_NAME FROM INFORMATION_SCHEMA.TABLES
                     WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'mission_sos_alerts'"
                );
                if (!$table) {
                    dbExecute(
                        "CREATE TABLE mission_sos_alerts (
                            id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                            mission_id INT UNSIGNED NOT NULL,
                            user_id INT UNSIGNED NOT NULL,
                            pr_id INT UNSIGNED NULL,
                            team_id INT UNSIGNED NULL,
                            lat DECIMAL(10,7) NULL,
                            lng DECIMAL(10,7) NULL,
                            acknowledged_at TIMESTAMP NULL,
                            acknowledged_by INT UNSIGNED NULL,
                            resolved_at TIMESTAMP NULL,
                            resolved_by INT UNSIGNED NULL,
                            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                            FOREIGN KEY (mission_id) REFERENCES missions(id) ON DELETE CASCADE,
                            FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
                            FOREIGN KEY (pr_id) REFERENCES participation_requests(id) ON DELETE SET NULL,
                            FOREIGN KEY (team_id) REFERENCES mission_teams(id) ON DELETE SET NULL,
                            FOREIGN KEY (acknowledged_by) REFERENCES users(id) ON DELETE SET NULL,
                            FOREIGN KEY (resolved_by) REFERENCES users(id) ON DELETE SET NULL,
                            INDEX idx_sos_mission (mission_id, resolved_at)
                        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
                    );
                }
            },
        ],

        [
            'version'     => 82,
            'description' => 'Add color to mission_teams (War Room team colors + matching GPS pin colors)',
            'up' => function () {
                $col = dbFetchOne(
                    "SELECT COLUMN_NAME FROM INFORMATION_SCHEMA.COLUMNS
                     WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'mission_teams' AND COLUMN_NAME = 'color'"
                );
                if (!$col) {
                    dbExecute("ALTER TABLE mission_teams ADD COLUMN color VARCHAR(7) NULL AFTER team_number");

                    // Backfill teams created before this migration, same ordinal
                    // rule war-room.php uses for new ones (index among that
                    // mission's teams, oldest first, cycling every 8 colors) —
                    // keeps war-room.php's colors array as the single source of
                    // truth (duplicated here since this file has no access to
                    // war-room.php's local constants).
                    $colors = ['#e34948','#008300','#4a3aa7','#eda100','#2a78d6','#e87ba4','#1baf7a','#eb6834'];
                    $missionIds = array_column(
                        dbFetchAll("SELECT DISTINCT mission_id FROM mission_teams"),
                        'mission_id'
                    );
                    foreach ($missionIds as $missionId) {
                        $teamIds = array_column(
                            dbFetchAll("SELECT id FROM mission_teams WHERE mission_id = ? ORDER BY created_at, id", [$missionId]),
                            'id'
                        );
                        foreach ($teamIds as $i => $teamId) {
                            dbExecute("UPDATE mission_teams SET color = ? WHERE id = ?", [$colors[$i % count($colors)], $teamId]);
                        }
                    }
                }
            },
        ],

        [
            'version'     => 83,
            'description' => 'Register mission_dispatch_receive notification code (War Room loud banner+sound when a team confirms receipt of a dispatch, matching the existing arrival alert)',
            'up' => function () {
                $ns = dbFetchOne("SELECT id FROM notification_settings WHERE code = 'mission_dispatch_receive'");
                if (!$ns) {
                    dbInsert(
                        "INSERT INTO notification_settings (code, name, description, email_enabled, email_template_id)
                         VALUES (?, ?, ?, 1, NULL)",
                        [
                            'mission_dispatch_receive',
                            'Επιβεβαίωση Λήψης Σημείου War Room',
                            'Μια ομάδα επιβεβαίωσε λήψη σημείου/περιοχής που της στάλθηκε (μόνο push/εντός εφαρμογής, όχι email)',
                        ]
                    );
                }
            },
        ],

        [
            'version'     => 84,
            'description' => 'Register mission_gps_ping notification code (War Room loud banner+sound when a volunteer sends their GPS location)',
            'up' => function () {
                $ns = dbFetchOne("SELECT id FROM notification_settings WHERE code = 'mission_gps_ping'");
                if (!$ns) {
                    dbInsert(
                        "INSERT INTO notification_settings (code, name, description, email_enabled, email_template_id)
                         VALUES (?, ?, ?, 1, NULL)",
                        [
                            'mission_gps_ping',
                            'Νέο Στίγμα Εθελοντή War Room',
                            'Ένας εθελοντής έστειλε το στίγμα GPS του στην αποστολή (μόνο push/εντός εφαρμογής, όχι email)',
                        ]
                    );
                }
            },
        ],

        [
            'version'     => 85,
            'description' => 'Rename "War Room" wording to "Action Room" in notification_settings (product rename, no functional change — historical migration text above is left as-is, this UPDATE is the actual fix for both existing and fresh installs)',
            'up' => function () {
                dbExecute("UPDATE notification_settings SET name = REPLACE(name, 'War Room', 'Action Room') WHERE name LIKE '%War Room%'");
                dbExecute("UPDATE notification_settings SET description = REPLACE(description, 'War Room', 'Action Room') WHERE description LIKE '%War Room%'");
            },
        ],

        [
            'version'     => 86,
            'description' => 'Add source to volunteer_pings (manual vs. auto-captured GPS, Action Room passive tracking while the page is open)',
            'up' => function () {
                $col = dbFetchOne(
                    "SELECT COLUMN_NAME FROM INFORMATION_SCHEMA.COLUMNS
                     WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'volunteer_pings' AND COLUMN_NAME = 'source'"
                );
                if (!$col) {
                    dbExecute("ALTER TABLE volunteer_pings ADD COLUMN source ENUM('manual','auto') NOT NULL DEFAULT 'manual' AFTER lng");
                }
            },
        ],

        [
            'version'     => 87,
            'description' => 'Add is_external to users (partner/guest rescue-team accounts locked down to Action Room for their own missions only)',
            'up' => function () {
                $col = dbFetchOne(
                    "SELECT COLUMN_NAME FROM INFORMATION_SCHEMA.COLUMNS
                     WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'users' AND COLUMN_NAME = 'is_external'"
                );
                if (!$col) {
                    dbExecute("ALTER TABLE users ADD COLUMN is_external TINYINT(1) NOT NULL DEFAULT 0 AFTER is_active");
                }
            },
        ],

        [
            'version'     => 88,
            'description' => 'Backfill mission_recurrences table + missions.recurrence_id/recurrence_instance_date — present in sql/schema.sql\'s fresh-install DDL but never had a migration, so any pre-existing DB was permanently missing them and missions.php (which unconditionally selects m.recurrence_id) fatals',
            'up' => function () {
                dbExecute(
                    "CREATE TABLE IF NOT EXISTS `mission_recurrences` (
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
                    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
                );

                $col = dbFetchOne(
                    "SELECT COLUMN_NAME FROM INFORMATION_SCHEMA.COLUMNS
                     WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'missions' AND COLUMN_NAME = 'recurrence_id'"
                );
                if (!$col) {
                    dbExecute("ALTER TABLE missions ADD COLUMN recurrence_id INT UNSIGNED NULL, ADD COLUMN recurrence_instance_date DATE NULL, ADD INDEX idx_missions_recurrence (recurrence_id)");
                }
            },
        ],

        [
            'version'     => 89,
            'description' => 'Add language to users (per-user Action Room UI language, admin-set via volunteer-form.php, default el — no behavior change for existing accounts)',
            'up' => function () {
                $col = dbFetchOne(
                    "SELECT COLUMN_NAME FROM INFORMATION_SCHEMA.COLUMNS
                     WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'users' AND COLUMN_NAME = 'language'"
                );
                if (!$col) {
                    dbExecute("ALTER TABLE users ADD COLUMN language ENUM('el','en') NOT NULL DEFAULT 'el' AFTER is_external");
                }
            },
        ],
        [
            'version'     => 90,
            'description' => 'Add guest_org_name to users (partner rescue-team/organization name for is_external accounts, shown as a tooltip on their name throughout Action Room)',
            'up' => function () {
                $col = dbFetchOne(
                    "SELECT COLUMN_NAME FROM INFORMATION_SCHEMA.COLUMNS
                     WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'users' AND COLUMN_NAME = 'guest_org_name'"
                );
                if (!$col) {
                    dbExecute("ALTER TABLE users ADD COLUMN guest_org_name VARCHAR(150) NULL AFTER language");
                }
            },
        ],
        [
            'version'     => 91,
            'description' => 'Register mission_shortage_seen notification code (War Room loud banner+sound to the reporting team when an admin marks their shortage report seen)',
            'up' => function () {
                $ns = dbFetchOne("SELECT id FROM notification_settings WHERE code = 'mission_shortage_seen'");
                if (!$ns) {
                    dbInsert(
                        "INSERT INTO notification_settings (code, name, description, email_enabled, email_template_id)
                         VALUES (?, ?, ?, 1, NULL)",
                        [
                            'mission_shortage_seen',
                            'Η Έλλειψή σας Ελήφθη (War Room)',
                            'Ο διαχειριστής είδε την αναφορά έλλειψής σας (μόνο push/εντός εφαρμογής, όχι email)',
                        ]
                    );
                }
            },
        ],
        [
            'version'     => 92,
            'description' => 'Register mission_shortage_resolved notification code (War Room loud banner+sound to the reporting team when an admin marks their shortage report resolved)',
            'up' => function () {
                $ns = dbFetchOne("SELECT id FROM notification_settings WHERE code = 'mission_shortage_resolved'");
                if (!$ns) {
                    dbInsert(
                        "INSERT INTO notification_settings (code, name, description, email_enabled, email_template_id)
                         VALUES (?, ?, ?, 1, NULL)",
                        [
                            'mission_shortage_resolved',
                            'Η Έλλειψή σας Λύθηκε (War Room)',
                            'Ο διαχειριστής επισήμανε την αναφορά έλλειψής σας ως λυμένη (μόνο push/εντός εφαρμογής, όχι email)',
                        ]
                    );
                }
            },
        ],
        [
            'version'     => 93,
            'description' => 'Create mission_annotations table (Action Room shared battle-map freehand/arrow/text sketches)',
            'up' => function () {
                $table = dbFetchOne(
                    "SELECT TABLE_NAME FROM INFORMATION_SCHEMA.TABLES
                     WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'mission_annotations'"
                );
                if (!$table) {
                    dbExecute(
                        "CREATE TABLE mission_annotations (
                            id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                            mission_id INT UNSIGNED NOT NULL,
                            type ENUM('freehand','arrow','text') NOT NULL,
                            geo TEXT NOT NULL,
                            label VARCHAR(255) NULL,
                            created_by INT UNSIGNED NOT NULL,
                            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                            FOREIGN KEY (mission_id) REFERENCES missions(id) ON DELETE CASCADE,
                            FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE CASCADE,
                            INDEX idx_annotation_mission (mission_id)
                        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
                    );
                }
            },
        ],
        [
            'version'     => 94,
            'description' => 'Create mission_score_reviews table (admin validation/endorsement of the computed mission score)',
            'up' => function () {
                $table = dbFetchOne(
                    "SELECT TABLE_NAME FROM INFORMATION_SCHEMA.TABLES
                     WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'mission_score_reviews'"
                );
                if (!$table) {
                    dbExecute(
                        "CREATE TABLE mission_score_reviews (
                            id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                            mission_id INT UNSIGNED NOT NULL,
                            computed_score DECIMAL(5,2) NOT NULL,
                            final_score DECIMAL(5,2) NOT NULL,
                            verdict_note TEXT NULL,
                            validated_by INT UNSIGNED NOT NULL,
                            validated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                            updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                            FOREIGN KEY (mission_id) REFERENCES missions(id) ON DELETE CASCADE,
                            FOREIGN KEY (validated_by) REFERENCES users(id) ON DELETE CASCADE,
                            UNIQUE KEY unique_mission_score_review (mission_id)
                        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
                    );
                }
            },
        ],

        [
            'version'     => 95,
            'description' => 'Create mission_certificates table (bilingual mission-participation certificates, signed by President/Secretary — deliberately standalone from certificate_types/volunteer_certificates and citizen_certificate_types/citizen_certificates, which model something else entirely)',
            'up' => function () {
                $table = dbFetchOne(
                    "SELECT TABLE_NAME FROM INFORMATION_SCHEMA.TABLES
                     WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'mission_certificates'"
                );
                if (!$table) {
                    dbExecute(
                        "CREATE TABLE mission_certificates (
                            id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                            mission_id INT UNSIGNED NOT NULL,
                            recipient_user_id INT UNSIGNED NOT NULL,
                            language ENUM('el','en') NOT NULL DEFAULT 'el',
                            certificate_number VARCHAR(40) NULL,
                            citation_text TEXT NULL,
                            issued_by INT UNSIGNED NULL,
                            issued_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                            FOREIGN KEY (mission_id) REFERENCES missions(id) ON DELETE CASCADE,
                            FOREIGN KEY (recipient_user_id) REFERENCES users(id) ON DELETE CASCADE,
                            FOREIGN KEY (issued_by) REFERENCES users(id) ON DELETE SET NULL,
                            UNIQUE KEY uniq_mission_certificate_number (certificate_number),
                            INDEX idx_mission_certificates_mission (mission_id),
                            INDEX idx_mission_certificates_recipient (recipient_user_id)
                        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
                    );
                }
            },
        ],

        [
            'version'     => 96,
            'description' => 'Register mission_certificate_issued notification code (in-app/push alert to a recipient — volunteer or guest — when a Mission Certificate is issued to them)',
            'up' => function () {
                $ns = dbFetchOne("SELECT id FROM notification_settings WHERE code = 'mission_certificate_issued'");
                if (!$ns) {
                    dbInsert(
                        "INSERT INTO notification_settings (code, name, description, email_enabled, email_template_id)
                         VALUES (?, ?, ?, 1, NULL)",
                        [
                            'mission_certificate_issued',
                            'Έκδοση Βεβαίωσης Αποστολής',
                            'Μια βεβαίωση συμμετοχής σε αποστολή εκδόθηκε στο όνομά σας (μόνο push/εντός εφαρμογής, όχι email)',
                        ]
                    );
                }
            },
        ],

        [
            'version'     => 97,
            'description' => 'Create mission_guest_debriefs table (guest-only self-service mission feedback — what went well/could improve/notes + rating — deliberately standalone from the admin-only mission_debriefs record)',
            'up' => function () {
                $table = dbFetchOne(
                    "SELECT TABLE_NAME FROM INFORMATION_SCHEMA.TABLES
                     WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'mission_guest_debriefs'"
                );
                if (!$table) {
                    dbExecute(
                        "CREATE TABLE mission_guest_debriefs (
                            id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                            mission_id INT UNSIGNED NOT NULL,
                            user_id INT UNSIGNED NOT NULL,
                            rating TINYINT UNSIGNED NOT NULL,
                            what_went_well TEXT NULL,
                            what_could_improve TEXT NULL,
                            additional_notes TEXT NULL,
                            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                            updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                            FOREIGN KEY (mission_id) REFERENCES missions(id) ON DELETE CASCADE,
                            FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
                            UNIQUE KEY unique_mission_guest_debrief (mission_id, user_id)
                        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
                    );
                }
            },
        ],

        [
            'version'     => 98,
            'description' => 'Register mission_guest_debrief_invite notification code (one-time invite to a guest when their joint-exercise mission becomes debrief-eligible)',
            'up' => function () {
                $ns = dbFetchOne("SELECT id FROM notification_settings WHERE code = 'mission_guest_debrief_invite'");
                if (!$ns) {
                    dbInsert(
                        "INSERT INTO notification_settings (code, name, description, email_enabled, email_template_id)
                         VALUES (?, ?, ?, 1, NULL)",
                        [
                            'mission_guest_debrief_invite',
                            'Πρόσκληση Ανατροφοδότησης Αποστολής',
                            'Πρόσκληση σε εξωτερικό συνεργάτη να μοιραστεί την εμπειρία του από μια αποστολή που μόλις έκλεισε/ολοκληρώθηκε',
                        ]
                    );
                }
            },
        ],

        [
            'version'     => 99,
            'description' => 'Register mission_guest_debrief_submitted notification code (quiet FYI to command staff when a guest submits their own mission feedback)',
            'up' => function () {
                $ns = dbFetchOne("SELECT id FROM notification_settings WHERE code = 'mission_guest_debrief_submitted'");
                if (!$ns) {
                    dbInsert(
                        "INSERT INTO notification_settings (code, name, description, email_enabled, email_template_id)
                         VALUES (?, ?, ?, 1, NULL)",
                        [
                            'mission_guest_debrief_submitted',
                            'Υποβολή Ανατροφοδότησης από Guest',
                            'Ένας εξωτερικός συνεργάτης υπέβαλε τη δική του ανατροφοδότηση για μια αποστολή',
                        ]
                    );
                }
            },
        ],

        [
            'version'     => 100,
            'description' => 'Widen mission_orders.order_type ENUM to add return_to_base (End of Mission broadcast — same loud red-screen/siren treatment as SOS, but command-initiated and mission-wide instead of volunteer-initiated)',
            'up' => function () {
                dbExecute("ALTER TABLE mission_orders MODIFY COLUMN order_type ENUM('location','photo','video','task','message','return_to_base') NOT NULL");
            },
        ],

        [
            'version'     => 101,
            'description' => 'Add guest_country to users (partner rescue-team country for is_external accounts, defaults to Ελλάδα when not otherwise set)',
            'up' => function () {
                $col = dbFetchOne(
                    "SELECT COLUMN_NAME FROM INFORMATION_SCHEMA.COLUMNS
                     WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'users' AND COLUMN_NAME = 'guest_country'"
                );
                if (!$col) {
                    dbExecute("ALTER TABLE users ADD COLUMN guest_country VARCHAR(100) NULL DEFAULT 'Ελλάδα' AFTER guest_org_name");
                }
            },
        ],

        [
            'version'     => 102,
            'description' => 'Add not_resolved_at/not_resolved_by/outcome_note to mission_shortage_reports (a third, explicit "looked into it but can\'t fix it" terminal state alongside resolved, with an explanation the reporter/team can see)',
            'up' => function () {
                $col = dbFetchOne(
                    "SELECT COLUMN_NAME FROM INFORMATION_SCHEMA.COLUMNS
                     WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'mission_shortage_reports' AND COLUMN_NAME = 'not_resolved_at'"
                );
                if (!$col) {
                    dbExecute("ALTER TABLE mission_shortage_reports ADD COLUMN not_resolved_at TIMESTAMP NULL AFTER resolved_by");
                    dbExecute("ALTER TABLE mission_shortage_reports ADD COLUMN not_resolved_by INT UNSIGNED NULL AFTER not_resolved_at");
                    dbExecute("ALTER TABLE mission_shortage_reports ADD COLUMN outcome_note TEXT NULL AFTER not_resolved_by");
                    dbExecute("ALTER TABLE mission_shortage_reports ADD CONSTRAINT fk_shortage_not_resolved_by FOREIGN KEY (not_resolved_by) REFERENCES users(id) ON DELETE SET NULL");
                }
            },
        ],

        [
            'version'     => 103,
            'description' => 'Add accuracy_meters to volunteer_pings (Geolocation API accuracy radius, used to make "is moving" detection tolerant of GPS/network-location noise instead of a fixed distance guessing at it)',
            'up' => function () {
                $col = dbFetchOne(
                    "SELECT COLUMN_NAME FROM INFORMATION_SCHEMA.COLUMNS
                     WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'volunteer_pings' AND COLUMN_NAME = 'accuracy_meters'"
                );
                if (!$col) {
                    dbExecute("ALTER TABLE volunteer_pings ADD COLUMN accuracy_meters DECIMAL(8,2) NULL AFTER lng");
                }
            },
        ],

        [
            'version'     => 104,
            'description' => 'Make mission_teams.team_number nullable (a custom-named team no longer gets the random 2-digit suffix that only exists to disambiguate the auto NATO codenames)',
            'up' => function () {
                dbExecute("ALTER TABLE mission_teams MODIFY COLUMN team_number TINYINT UNSIGNED NULL");
            },
        ],

        [
            'version'     => 105,
            'description' => 'Create the Route Order tables (mission_routes / _waypoints / _progress) — a multi-stop ordered patrol assigned to one team, where each stop carries its own instructions, dwell time and required deliverables. This is the join of what mission_dispatch_points (the "where") and mission_orders (the "what") each did alone, plus sequence and time; both of those stay untouched for their own one-shot uses.',
            'up' => function () {
                $table = dbFetchOne(
                    "SELECT TABLE_NAME FROM INFORMATION_SCHEMA.TABLES
                     WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'mission_routes'"
                );
                if (!$table) {
                    // order_id is the mission_orders row this route rides on: creating a route
                    // also creates one 'route' order + a recipient row per team member, which is
                    // what earns the push/banner/"Ελήφθη"/audit plumbing for free. ON DELETE SET
                    // NULL (not CASCADE) so pruning orders can never silently drop a route's
                    // waypoint history.
                    dbExecute(
                        "CREATE TABLE mission_routes (
                            id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                            mission_id INT UNSIGNED NOT NULL,
                            team_id INT UNSIGNED NOT NULL,
                            order_id INT UNSIGNED NULL,
                            title VARCHAR(255) NULL,
                            created_by INT UNSIGNED NOT NULL,
                            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                            completed_at TIMESTAMP NULL,
                            cancelled_at TIMESTAMP NULL,
                            cancelled_by INT UNSIGNED NULL,
                            cancel_reason VARCHAR(255) NULL,
                            FOREIGN KEY (mission_id) REFERENCES missions(id) ON DELETE CASCADE,
                            FOREIGN KEY (team_id) REFERENCES mission_teams(id) ON DELETE CASCADE,
                            FOREIGN KEY (order_id) REFERENCES mission_orders(id) ON DELETE SET NULL,
                            FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE CASCADE,
                            FOREIGN KEY (cancelled_by) REFERENCES users(id) ON DELETE SET NULL,
                            INDEX idx_route_mission (mission_id, team_id)
                        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
                    );
                }

                $table = dbFetchOne(
                    "SELECT TABLE_NAME FROM INFORMATION_SCHEMA.TABLES
                     WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'mission_route_waypoints'"
                );
                if (!$table) {
                    // dwell_minutes NULL is meaningful, not missing data: it's the "μένετε εκεί
                    // μέχρι νεότερης εντολής" final stop, which has no countdown and doesn't
                    // auto-close the route. UNIQUE(route_id, seq) is safe because a sent route
                    // is append-only (new stops take MAX(seq)+1) — see mission-route.php.
                    dbExecute(
                        "CREATE TABLE mission_route_waypoints (
                            id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                            route_id INT UNSIGNED NOT NULL,
                            seq SMALLINT UNSIGNED NOT NULL,
                            lat DECIMAL(10,7) NOT NULL,
                            lng DECIMAL(10,7) NOT NULL,
                            label VARCHAR(255) NULL,
                            instructions TEXT NULL,
                            dwell_minutes SMALLINT UNSIGNED NULL,
                            require_photo TINYINT(1) NOT NULL DEFAULT 0,
                            require_video TINYINT(1) NOT NULL DEFAULT 0,
                            require_note TINYINT(1) NOT NULL DEFAULT 0,
                            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                            FOREIGN KEY (route_id) REFERENCES mission_routes(id) ON DELETE CASCADE,
                            UNIQUE KEY uniq_route_seq (route_id, seq)
                        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
                    );
                }

                $table = dbFetchOne(
                    "SELECT TABLE_NAME FROM INFORMATION_SCHEMA.TABLES
                     WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'mission_route_progress'"
                );
                if (!$table) {
                    // Progress is TEAM state, not per-user: UNIQUE(waypoint_id) means the first
                    // member to report advances the whole team, and *_by columns record who did.
                    // (A route belongs to exactly one team, so one waypoint has one progress row.)
                    // arrived_distance_m is the advisory "you reported arrival 340m from the pin"
                    // flag — captured, shown to command, never blocking.
                    // reported_at is the client's own clock for the latest event, stored from day
                    // one so the phase-2 offline queue can replay a lost POST without a migration.
                    dbExecute(
                        "CREATE TABLE mission_route_progress (
                            id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                            waypoint_id INT UNSIGNED NOT NULL,
                            route_id INT UNSIGNED NOT NULL,
                            team_id INT UNSIGNED NOT NULL,
                            departed_at TIMESTAMP NULL,
                            departed_by INT UNSIGNED NULL,
                            arrived_at TIMESTAMP NULL,
                            arrived_by INT UNSIGNED NULL,
                            arrived_lat DECIMAL(10,7) NULL,
                            arrived_lng DECIMAL(10,7) NULL,
                            arrived_accuracy_m DECIMAL(8,2) NULL,
                            arrived_distance_m INT UNSIGNED NULL,
                            completed_at TIMESTAMP NULL,
                            completed_by INT UNSIGNED NULL,
                            skipped_at TIMESTAMP NULL,
                            skipped_by INT UNSIGNED NULL,
                            skip_reason VARCHAR(255) NULL,
                            note TEXT NULL,
                            out_of_sequence TINYINT(1) NOT NULL DEFAULT 0,
                            reported_at TIMESTAMP NULL,
                            UNIQUE KEY uniq_waypoint (waypoint_id),
                            FOREIGN KEY (waypoint_id) REFERENCES mission_route_waypoints(id) ON DELETE CASCADE,
                            FOREIGN KEY (route_id) REFERENCES mission_routes(id) ON DELETE CASCADE,
                            FOREIGN KEY (team_id) REFERENCES mission_teams(id) ON DELETE CASCADE,
                            FOREIGN KEY (departed_by) REFERENCES users(id) ON DELETE SET NULL,
                            FOREIGN KEY (arrived_by) REFERENCES users(id) ON DELETE SET NULL,
                            FOREIGN KEY (completed_by) REFERENCES users(id) ON DELETE SET NULL,
                            FOREIGN KEY (skipped_by) REFERENCES users(id) ON DELETE SET NULL,
                            INDEX idx_progress_route (route_id)
                        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
                    );
                }

                // A route is an order like any other, so it gets its own order_type rather than
                // being smuggled in as 'task' — mission-order.php's `complete` action deliberately
                // only accepts 'task', and a route must not be completable that way (its
                // fulfilled_at is stamped by the last waypoint closing, in mission-route.php).
                dbExecute("ALTER TABLE mission_orders MODIFY COLUMN order_type ENUM('location','photo','video','task','message','return_to_base','route') NOT NULL");

                // Ties a field photo/video to the stop it was taken for, so the waypoint card can
                // show its own thumbnail and the debrief can print deliverables per stop. NULL for
                // every ordinary (non-route) upload, which is all of them until now.
                $col = dbFetchOne(
                    "SELECT COLUMN_NAME FROM INFORMATION_SCHEMA.COLUMNS
                     WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'mission_photos' AND COLUMN_NAME = 'route_waypoint_id'"
                );
                if (!$col) {
                    dbExecute("ALTER TABLE mission_photos ADD COLUMN route_waypoint_id INT UNSIGNED NULL AFTER lng");
                    dbExecute("ALTER TABLE mission_photos ADD CONSTRAINT fk_photo_route_waypoint FOREIGN KEY (route_waypoint_id) REFERENCES mission_route_waypoints(id) ON DELETE SET NULL");
                }

                // Command-staff notifications. The route assignment itself goes out via
                // createMissionOrderAndNotify() with an empty code (mandatory — an order must
                // always reach the field), so only these three are configurable.
                $codes = [
                    ['mission_route_arrival',   'Άφιξη Ομάδας σε Σημείο Πορείας', 'Μια ομάδα δήλωσε άφιξη σε σημείο της Εντολής Πορείας — ειδοποιεί το επιτελείο (μόνο push/εντός εφαρμογής, όχι email)'],
                    ['mission_route_skipped',   'Παράλειψη Σημείου Πορείας',      'Ο υπεύθυνος παρέλειψε σημείο της Εντολής Πορείας για μια ομάδα — ειδοποιεί την ομάδα να προχωρήσει (μόνο push/εντός εφαρμογής, όχι email)'],
                    ['mission_route_completed', 'Ολοκλήρωση Εντολής Πορείας',     'Μια ομάδα ολοκλήρωσε όλα τα σημεία της Εντολής Πορείας — ειδοποιεί το επιτελείο (μόνο push/εντός εφαρμογής, όχι email)'],
                    ['mission_route_cancelled', 'Ακύρωση Εντολής Πορείας',        'Ο υπεύθυνος ακύρωσε μια Εντολή Πορείας εν εξελίξει — ειδοποιεί την ομάδα να σταματήσει (μόνο push/εντός εφαρμογής, όχι email)'],
                ];
                foreach ($codes as [$code, $name, $description]) {
                    $ns = dbFetchOne("SELECT id FROM notification_settings WHERE code = ?", [$code]);
                    if (!$ns) {
                        dbInsert(
                            "INSERT INTO notification_settings (code, name, description, email_enabled, email_template_id)
                             VALUES (?, ?, ?, 1, NULL)",
                            [$code, $name, $description]
                        );
                    }
                }
            },
        ],

        [
            'version'     => 106,
            'description' => 'Add mission_routes.is_closed_loop — the Route composer\'s "click near the first point to close the shape" gesture (same as the dispatch polygon tool) is purely a map-rendering hint, not an extra waypoint: it never changes what the field team walks (still just seq 1..N in order), only whether the connecting line on the live map draws as a closed loop back to point 1 after the route is sent, matching what the admin saw while drawing it.',
            'up' => function () {
                $col = dbFetchOne(
                    "SELECT COLUMN_NAME FROM INFORMATION_SCHEMA.COLUMNS
                     WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'mission_routes' AND COLUMN_NAME = 'is_closed_loop'"
                );
                if (!$col) {
                    dbExecute("ALTER TABLE mission_routes ADD COLUMN is_closed_loop TINYINT(1) NOT NULL DEFAULT 0 AFTER title");
                }
            },
        ],

        [
            'version'     => 107,
            'description' => 'Add dispatch_eta_cache — caches the live driving-ETA computed for a team travelling to a point-type dispatch, keyed to the GPS ping it was computed from so a new external routing call only happens once that ping actually changes, not on every 5s poll.',
            'up' => function () {
                $table = dbFetchOne(
                    "SELECT TABLE_NAME FROM INFORMATION_SCHEMA.TABLES
                     WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'dispatch_eta_cache'"
                );
                if (!$table) {
                    dbExecute(
                        "CREATE TABLE dispatch_eta_cache (
                            dispatch_id INT UNSIGNED NOT NULL PRIMARY KEY,
                            minutes SMALLINT UNSIGNED NOT NULL,
                            source ENUM('osrm','straight_line') NOT NULL,
                            ping_lat DECIMAL(10, 8) NOT NULL,
                            ping_lng DECIMAL(11, 8) NOT NULL,
                            ping_created_at DATETIME NOT NULL,
                            fetched_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                            FOREIGN KEY (dispatch_id) REFERENCES mission_dispatch_points(id) ON DELETE CASCADE
                        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
                    );
                }
            },
        ],

        [
            'version'     => 108,
            'description' => 'Add notifications.banner_mission_id (generated column, indexed) — War Room\'s live banner query used to filter directly on JSON_EXTRACT(data, \'$.bannerMission\'), which no index can support, so every 5s poll from every open tab did a full scan of that user\'s entire notification history. Mirrors data\'s own bannerMission JSON field automatically; nothing needs to change wherever notifications are created.',
            'up' => function () {
                $col = dbFetchOne(
                    "SELECT COLUMN_NAME FROM INFORMATION_SCHEMA.COLUMNS
                     WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'notifications' AND COLUMN_NAME = 'banner_mission_id'"
                );
                if (!$col) {
                    dbExecute(
                        "ALTER TABLE notifications
                         ADD COLUMN banner_mission_id INT UNSIGNED GENERATED ALWAYS AS (JSON_EXTRACT(data, '$.bannerMission')) VIRTUAL,
                         ADD INDEX idx_notifications_banner (user_id, banner_mission_id, id)"
                    );
                }
            },
        ],

        [
            'version'     => 109,
            'description' => 'Create mission_route_members — the specific subset of a team\'s members a given Route Order actually applies to (e.g. only 2 of a 4-person team sent to carry a stretcher to another team\'s position), independent of the full mission_team_members roster. Backfilled with every existing route\'s full team roster so pre-existing routes keep working exactly as before — authorization for depart/arrive/complete/skip is now purely this table, no whole-team fallback.',
            'up' => function () {
                $table = dbFetchOne(
                    "SELECT TABLE_NAME FROM INFORMATION_SCHEMA.TABLES
                     WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'mission_route_members'"
                );
                if (!$table) {
                    // No FK/constraint tying user_id to the route's team_id — team_id
                    // on mission_routes stays the nominal/default team (badge, history
                    // filter) while this table is the sole authorization boundary. This
                    // is what lets a temporarily-loaned volunteer from another team
                    // remain a valid actor on a route without another migration.
                    dbExecute(
                        "CREATE TABLE mission_route_members (
                            id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                            route_id INT UNSIGNED NOT NULL,
                            user_id INT UNSIGNED NOT NULL,
                            added_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                            FOREIGN KEY (route_id) REFERENCES mission_routes(id) ON DELETE CASCADE,
                            FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
                            UNIQUE KEY uniq_route_user (route_id, user_id),
                            INDEX idx_route_members_user (user_id)
                        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
                    );

                    // Every route created before this migration implicitly applied to
                    // its team's full roster — make that explicit so authorization
                    // (now purely this table) doesn't change behavior for a single
                    // pre-existing route.
                    dbExecute(
                        "INSERT INTO mission_route_members (route_id, user_id, added_at)
                         SELECT r.id, tm.user_id, NOW()
                         FROM mission_routes r
                         JOIN mission_team_members tm ON tm.team_id = r.team_id"
                    );
                }
            },
        ],

        [
            'version'     => 110,
            'description' => 'Make mission_routes.team_id and mission_route_progress.team_id nullable — a Route Order can now be assembled from specific individuals across two or more different teams (e.g. one person loaned from each of Team A/B/C for a one-off joint task), not just a subset within a single team. NULL team_id means "no single nominal team"; authorization/visibility already runs purely through mission_route_members (migration v109) so this needs no further change there — only display code that assumed team_id was always present needs a "mixed" fallback.',
            'up' => function () {
                $col = dbFetchOne(
                    "SELECT IS_NULLABLE FROM INFORMATION_SCHEMA.COLUMNS
                     WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'mission_routes' AND COLUMN_NAME = 'team_id'"
                );
                if ($col && $col['IS_NULLABLE'] === 'NO') {
                    dbExecute("ALTER TABLE mission_routes MODIFY COLUMN team_id INT UNSIGNED NULL");
                }
                $col2 = dbFetchOne(
                    "SELECT IS_NULLABLE FROM INFORMATION_SCHEMA.COLUMNS
                     WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'mission_route_progress' AND COLUMN_NAME = 'team_id'"
                );
                if ($col2 && $col2['IS_NULLABLE'] === 'NO') {
                    dbExecute("ALTER TABLE mission_route_progress MODIFY COLUMN team_id INT UNSIGNED NULL");
                }
            },
        ],

        [
            'version'     => 111,
            'description' => 'Create mission_incidents — structured incident/casualty log for Medical/Rescue missions, a parallel to mission_shortage_reports but for a person encountered/treated in the field instead of a supply shortage. Patient identity (name/age/gender/phone) is captured once at report time; outcome is set separately at resolve time, same two-step ack/resolve shape as shortage reports. Deliberately NOT wired into computeMissionScore() — kept as a standalone log for now, matching the "plain log first" incremental plan agreed with the mission owner.',
            'up' => function () {
                $table = dbFetchOne(
                    "SELECT TABLE_NAME FROM INFORMATION_SCHEMA.TABLES
                     WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'mission_incidents'"
                );
                if (!$table) {
                    // patient_name/estimated_age/gender/phone are all nullable together:
                    // is_unknown_patient=1 covers an unconscious/unidentified patient where
                    // none of them can be filled in. lat/lng mirror mission_photos' geotag
                    // columns (nullable — browser geolocation can be denied, never blocks
                    // submission). outcome/outcome_location are set at resolve time, not
                    // report time, same split as mission_shortage_reports.outcome_note.
                    dbExecute(
                        "CREATE TABLE mission_incidents (
                            id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                            mission_id INT UNSIGNED NOT NULL,
                            reporter_id INT UNSIGNED NOT NULL,
                            team_id INT UNSIGNED NULL,
                            lat DECIMAL(10,7) NULL,
                            lng DECIMAL(10,7) NULL,
                            incident_type ENUM('trauma','cardiac','respiratory','fainting','burn','allergic','heat_cold','other') NOT NULL,
                            severity ENUM('low','medium','high','critical') NOT NULL DEFAULT 'medium',
                            is_unknown_patient TINYINT(1) NOT NULL DEFAULT 0,
                            patient_name VARCHAR(255) NULL,
                            estimated_age VARCHAR(50) NULL,
                            gender ENUM('male','female','unknown') NULL,
                            phone VARCHAR(30) NULL,
                            notes TEXT NULL COMMENT 'Staff-only context of what happened — never shown in the PDF/stats, only the live command panel',
                            acknowledged_at TIMESTAMP NULL,
                            acknowledged_by INT UNSIGNED NULL,
                            resolved_at TIMESTAMP NULL,
                            resolved_by INT UNSIGNED NULL,
                            outcome ENUM('stayed_on_site','transported','declined','deceased') NULL,
                            outcome_location VARCHAR(255) NULL COMMENT 'Where transported to, only meaningful when outcome=transported',
                            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                            FOREIGN KEY (mission_id) REFERENCES missions(id) ON DELETE CASCADE,
                            FOREIGN KEY (reporter_id) REFERENCES users(id) ON DELETE CASCADE,
                            FOREIGN KEY (team_id) REFERENCES mission_teams(id) ON DELETE SET NULL,
                            FOREIGN KEY (acknowledged_by) REFERENCES users(id) ON DELETE SET NULL,
                            FOREIGN KEY (resolved_by) REFERENCES users(id) ON DELETE SET NULL,
                            INDEX idx_incident_mission (mission_id, resolved_at)
                        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
                    );
                }

                // Command-staff notifications, same three-stage shape as shortage reports
                // (report is always mandatory/loud — sent via empty code below, not
                // configurable — seen/resolved are the two configurable codes).
                $codes = [
                    ['mission_incident_seen',     'Έλεγχος Περιστατικού',   'Το επιτελείο είδε μια αναφορά περιστατικού — ειδοποιεί την ομάδα/τον αναφέροντα (μόνο push/εντός εφαρμογής, όχι email)'],
                    ['mission_incident_resolved', 'Επίλυση Περιστατικού',   'Το επιτελείο έκλεισε μια αναφορά περιστατικού με έκβαση — ειδοποιεί την ομάδα/τον αναφέροντα (μόνο push/εντός εφαρμογής, όχι email)'],
                ];
                foreach ($codes as [$code, $name, $description]) {
                    $ns = dbFetchOne("SELECT id FROM notification_settings WHERE code = ?", [$code]);
                    if (!$ns) {
                        dbInsert(
                            "INSERT INTO notification_settings (code, name, description, email_enabled, email_template_id)
                             VALUES (?, ?, ?, 1, NULL)",
                            [$code, $name, $description]
                        );
                    }
                }
            },
        ],

        [
            'version'     => 112,
            'description' => 'Create mission_points_of_interest + mission_photos.poi_id — a volunteer photographing a physical clue while searching (e.g. clothing found while searching for a missing person) auto-tags GPS and creates/joins a persistent map pin, distinct from a regular field photo\'s locate-on-demand-only location. Multiple photos within ~30m of each other merge into the same POI (mission-photo.php\'s upload action does the proximity match, using the same gpsDistanceMeters() haversine helper computeDispatchEta()/team-distance already use) rather than one pin per photographer, so independent corroboration reads as one lead, not several. No ack/resolve workflow like incidents/shortages — a POI is an observation, not a problem to triage, so it only ever needs a single "checked" flag, not a full seen/resolve/outcome lifecycle.',
            'up' => function () {
                $table = dbFetchOne(
                    "SELECT TABLE_NAME FROM INFORMATION_SCHEMA.TABLES
                     WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'mission_points_of_interest'"
                );
                if (!$table) {
                    dbExecute(
                        "CREATE TABLE mission_points_of_interest (
                            id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                            mission_id INT UNSIGNED NOT NULL,
                            lat DECIMAL(10,7) NOT NULL,
                            lng DECIMAL(10,7) NOT NULL,
                            checked_at TIMESTAMP NULL,
                            checked_by INT UNSIGNED NULL,
                            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                            FOREIGN KEY (mission_id) REFERENCES missions(id) ON DELETE CASCADE,
                            FOREIGN KEY (checked_by) REFERENCES users(id) ON DELETE SET NULL,
                            INDEX idx_poi_mission (mission_id, checked_at)
                        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
                    );
                }

                $col = dbFetchOne(
                    "SELECT COLUMN_NAME FROM INFORMATION_SCHEMA.COLUMNS
                     WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'mission_photos' AND COLUMN_NAME = 'poi_id'"
                );
                if (!$col) {
                    // SET NULL, not CASCADE: a photo is real field evidence and must never
                    // be deleted as a side effect of its POI group going away — the only
                    // code path that ever removes a mission_points_of_interest row
                    // (mission-photo.php's delete action) already checks first that no
                    // photo still references it, so in practice this SET NULL never
                    // actually fires, it is a safety net rather than a normal path.
                    dbExecute(
                        "ALTER TABLE mission_photos
                         ADD COLUMN poi_id INT UNSIGNED NULL,
                         ADD FOREIGN KEY (poi_id) REFERENCES mission_points_of_interest(id) ON DELETE SET NULL,
                         ADD INDEX idx_photo_poi (poi_id)"
                    );
                }

                // Reporting a POI is always mandatory/loud (empty code, same as
                // incidents/SOS/needs_help — a search lead can never be silently
                // muted by an admin's own notification preference). Only the
                // "checked" step is configurable.
                $code = 'mission_poi_checked';
                $ns = dbFetchOne("SELECT id FROM notification_settings WHERE code = ?", [$code]);
                if (!$ns) {
                    dbInsert(
                        "INSERT INTO notification_settings (code, name, description, email_enabled, email_template_id)
                         VALUES (?, ?, ?, 1, NULL)",
                        [$code, 'Έλεγχος Σημείου Ενδιαφέροντος', 'Το επιτελείο έλεγξε ένα Σημείο Ενδιαφέροντος — ειδοποιεί όποιον το είχε αναφέρει (μόνο push/εντός εφαρμογής, όχι email)']
                    );
                }
            },
        ],

        [
            'version'     => 113,
            'description' => 'Add mission_photos.poi_note — an optional short text a volunteer can attach to a Point of Interest photo (e.g. "found an object that might belong to the missing person"), alongside the photo and its mandatory GPS. Per-photo, not per-POI-group: a merged Point of Interest can carry several notes, one from each reporter, same as it already carries several photos.',
            'up' => function () {
                $col = dbFetchOne(
                    "SELECT COLUMN_NAME FROM INFORMATION_SCHEMA.COLUMNS
                     WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'mission_photos' AND COLUMN_NAME = 'poi_note'"
                );
                if (!$col) {
                    dbExecute("ALTER TABLE mission_photos ADD COLUMN poi_note TEXT NULL AFTER poi_id");
                }
            },
        ],

        [
            'version'     => 114,
            'description' => 'Create war_room_layouts table — one row per user (not per mission), storing their chosen drag-and-drop card arrangement for war-room.php\'s Action Room admin view (main/sidebar zone order). Global across missions by design.',
            'up' => function () {
                $tableExists = dbFetchOne(
                    "SELECT TABLE_NAME FROM INFORMATION_SCHEMA.TABLES
                     WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'war_room_layouts'"
                );
                if (!$tableExists) {
                    dbExecute(
                        "CREATE TABLE war_room_layouts (
                            id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                            user_id INT UNSIGNED NOT NULL,
                            layout_json JSON NOT NULL,
                            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                            updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                            UNIQUE KEY uq_war_room_layouts_user (user_id),
                            FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
                        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
                    );
                }
            },
        ],

        [
            'version'     => 115,
            'description' => 'Create announcements + announcement_dismissals tables — admin-authored "what\'s new" popup shown to every user on next page load until dismissed. Dismissal is per-user-per-announcement (announcement_dismissals), same UNIQUE-pair shape war_room_layouts uses for its own per-user row, so a repeat dismiss is a no-op rather than a duplicate. created_by is nullable with ON DELETE SET NULL (not CASCADE) — this is a standalone global record like a newsletter, not a mission child row, so deleting the admin who wrote it must never take the announcement (and everyone\'s already-recorded dismissals) down with it.',
            'up' => function () {
                $tableExists = dbFetchOne(
                    "SELECT TABLE_NAME FROM INFORMATION_SCHEMA.TABLES
                     WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'announcements'"
                );
                if (!$tableExists) {
                    dbExecute(
                        "CREATE TABLE announcements (
                            id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                            version VARCHAR(20) NULL,
                            title VARCHAR(255) NOT NULL,
                            body TEXT NOT NULL,
                            is_active TINYINT(1) NOT NULL DEFAULT 1,
                            created_by INT UNSIGNED NULL,
                            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                            FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE SET NULL,
                            INDEX idx_announcements_active (is_active, created_at)
                        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
                    );
                }

                $dismissalsExist = dbFetchOne(
                    "SELECT TABLE_NAME FROM INFORMATION_SCHEMA.TABLES
                     WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'announcement_dismissals'"
                );
                if (!$dismissalsExist) {
                    dbExecute(
                        "CREATE TABLE announcement_dismissals (
                            id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                            announcement_id INT UNSIGNED NOT NULL,
                            user_id INT UNSIGNED NOT NULL,
                            dismissed_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                            UNIQUE KEY uq_announcement_dismissals (announcement_id, user_id),
                            FOREIGN KEY (announcement_id) REFERENCES announcements(id) ON DELETE CASCADE,
                            FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
                        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
                    );
                }
            },
        ],

        [
            'version'     => 116,
            'description' => 'Create mobile_api_tokens table — bearer-token auth for the native Android app wrapper (Capacitor), letting its background-location plugin post GPS pings from detached native code that has no live browser session/CSRF token to use.',
            'up' => function () {
                $tableExists = dbFetchOne(
                    "SELECT TABLE_NAME FROM INFORMATION_SCHEMA.TABLES
                     WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'mobile_api_tokens'"
                );
                if (!$tableExists) {
                    dbExecute(
                        "CREATE TABLE mobile_api_tokens (
                            id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                            user_id INT UNSIGNED NOT NULL,
                            token_hash CHAR(64) NOT NULL,
                            device_label VARCHAR(100) NOT NULL DEFAULT 'Android app',
                            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                            last_used_at TIMESTAMP NULL,
                            revoked_at TIMESTAMP NULL,
                            FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
                            UNIQUE KEY unique_token_hash (token_hash),
                            INDEX idx_mobile_tokens_user (user_id, revoked_at)
                        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
                    );
                }
            },
        ],

        [
            'version'     => 117,
            'description' => 'Create bug_reports table — "Αποστολή Bug" dropdown link lets any logged-in user report an app problem straight to the developer. Same shape as complaints (status workflow + admin_response) since it\'s the same "submit, staff reviews, staff responds" pattern, just routed to a developer_email setting instead of the DEPARTMENT_ADMIN/SYSTEM_ADMIN pool complaints notify. page_url/app_version are captured automatically at submit time (HTTP_REFERER + APP_VERSION) — a developer debugging a report always wants to know where/on what version it happened, and a reporter would never think to type that in themselves.',
            'up' => function () {
                $tableExists = dbFetchOne(
                    "SELECT TABLE_NAME FROM INFORMATION_SCHEMA.TABLES
                     WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'bug_reports'"
                );
                if (!$tableExists) {
                    dbExecute(
                        "CREATE TABLE bug_reports (
                            id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                            user_id INT UNSIGNED NOT NULL,
                            description TEXT NOT NULL,
                            screenshot VARCHAR(255) NULL,
                            page_url VARCHAR(500) NULL,
                            app_version VARCHAR(20) NULL,
                            status ENUM('NEW','IN_REVIEW','RESOLVED','REJECTED') NOT NULL DEFAULT 'NEW',
                            admin_response TEXT NULL,
                            responded_by INT UNSIGNED NULL,
                            responded_at DATETIME NULL,
                            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                            updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                            FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
                            FOREIGN KEY (responded_by) REFERENCES users(id) ON DELETE SET NULL,
                            INDEX idx_bug_reports_user (user_id),
                            INDEX idx_bug_reports_status (status)
                        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
                    );
                }
            },
        ],

        [
            'version'     => 118,
            'description' => 'Add mission_photos.order_id — lets a Καθολικό Μήνυμα (global broadcast message) carry an optional reference photo (e.g. a missing person\'s photo relayed to the coordination center, broadcast out to every team). Stored as a mission_photos row so it reuses the existing secure view/delete endpoints, but tagged to the mission_orders row that broadcast it so loadMissionPhotosForUser can exclude it (order_id IS NULL) and the new loadBroadcastPhotosForMission() can list it on its own — a coordinator-to-field broadcast is the opposite direction from the field-to-coordinator "Φωτογραφίες Πεδίου" gallery and must never be mixed into it. CASCADE (unlike poi_id\'s SET NULL above): this row has no standalone value without the order it illustrates, unlike a field photo which is evidence in its own right.',
            'up' => function () {
                $columnExists = dbFetchOne(
                    "SELECT COLUMN_NAME FROM INFORMATION_SCHEMA.COLUMNS
                     WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'mission_photos' AND COLUMN_NAME = 'order_id'"
                );
                if (!$columnExists) {
                    dbExecute(
                        "ALTER TABLE mission_photos
                         ADD COLUMN order_id INT UNSIGNED NULL,
                         ADD FOREIGN KEY (order_id) REFERENCES mission_orders(id) ON DELETE CASCADE,
                         ADD INDEX idx_photo_order (order_id)"
                    );
                }
            },
        ],

        [
            'version'     => 119,
            'description' => 'Create volunteer_teams (a volunteer\'s home rescue-team, e.g. "Επίδραση" for regular members or a partner org for guests — distinct from mission_teams, the per-mission Action Room squads) seeded with a permanent "Επίδραση"/orange default row, and add users.volunteer_team_id + users.guest_country_code so every name render app-wide can show a colored team badge + real flag icon instead of Windows/Chrome\'s broken flag-emoji rendering. Old free-text guest_org_name/guest_country columns are kept for history; volunteer-form.php now writes them as a derived mirror of the picked team/country rather than free user input.',
            'up' => function () {
                $tableExists = dbFetchOne(
                    "SELECT TABLE_NAME FROM INFORMATION_SCHEMA.TABLES
                     WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'volunteer_teams'"
                );
                if (!$tableExists) {
                    dbExecute(
                        "CREATE TABLE volunteer_teams (
                            id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                            name VARCHAR(100) NOT NULL,
                            color VARCHAR(7) NOT NULL DEFAULT '#6c757d',
                            is_default TINYINT(1) NOT NULL DEFAULT 0,
                            is_active TINYINT(1) NOT NULL DEFAULT 1,
                            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                            updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                            UNIQUE KEY uq_volunteer_teams_name (name)
                        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
                    );
                }

                $defaultTeamId = dbFetchValue("SELECT id FROM volunteer_teams WHERE is_default = 1 LIMIT 1");
                if (!$defaultTeamId) {
                    $defaultTeamId = dbInsert(
                        "INSERT INTO volunteer_teams (name, color, is_default, is_active) VALUES (?, ?, 1, 1)",
                        ['Επίδρασις', '#fd7e14']
                    );
                }

                $teamColExists = dbFetchOne(
                    "SELECT COLUMN_NAME FROM INFORMATION_SCHEMA.COLUMNS
                     WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'users' AND COLUMN_NAME = 'volunteer_team_id'"
                );
                if (!$teamColExists) {
                    dbExecute(
                        "ALTER TABLE users
                         ADD COLUMN volunteer_team_id INT UNSIGNED NULL,
                         ADD FOREIGN KEY (volunteer_team_id) REFERENCES volunteer_teams(id) ON DELETE SET NULL,
                         ADD INDEX idx_users_volunteer_team (volunteer_team_id)"
                    );
                }

                $countryColExists = dbFetchOne(
                    "SELECT COLUMN_NAME FROM INFORMATION_SCHEMA.COLUMNS
                     WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'users' AND COLUMN_NAME = 'guest_country_code'"
                );
                if (!$countryColExists) {
                    dbExecute("ALTER TABLE users ADD COLUMN guest_country_code CHAR(2) NULL");
                }

                // Backfill existing guests: one new team per distinct existing
                // guest_org_name, colors cycled from the existing mission_teams
                // palette (a reasonable starting point, not the same table —
                // an admin can rename/recolor any of these via volunteer-teams.php).
                $orgNames = dbFetchAll(
                    "SELECT DISTINCT guest_org_name FROM users
                     WHERE is_external = 1 AND guest_org_name IS NOT NULL AND guest_org_name != '' AND volunteer_team_id IS NULL"
                );
                $palette = defined('MISSION_TEAM_COLORS') ? MISSION_TEAM_COLORS : ['#e34948','#008300','#4a3aa7','#eda100','#2a78d6','#e87ba4','#1baf7a','#eb6834'];
                foreach ($orgNames as $i => $row) {
                    $org = $row['guest_org_name'];
                    $teamId = dbFetchValue("SELECT id FROM volunteer_teams WHERE name = ?", [$org]);
                    if (!$teamId) {
                        $teamId = dbInsert(
                            "INSERT INTO volunteer_teams (name, color, is_default, is_active) VALUES (?, ?, 0, 1)",
                            [$org, $palette[$i % count($palette)]]
                        );
                    }
                    dbExecute(
                        "UPDATE users SET volunteer_team_id = ? WHERE is_external = 1 AND guest_org_name = ? AND volunteer_team_id IS NULL",
                        [$teamId, $org]
                    );
                }

                // Every regular (non-guest) volunteer's home team is always the
                // seeded default row.
                dbExecute(
                    "UPDATE users SET volunteer_team_id = ? WHERE is_external = 0 AND volunteer_team_id IS NULL",
                    [$defaultTeamId]
                );

                // Best-effort country backfill for the overwhelmingly common
                // case (the field's own old default was 'Ελλάδα'); anything
                // else stays NULL until an admin re-saves via the new dropdown.
                dbExecute(
                    "UPDATE users SET guest_country_code = 'GR'
                     WHERE is_external = 1 AND guest_country_code IS NULL AND guest_country IN ('Ελλάδα', 'Greece', 'GR')"
                );
            },
        ],

        [
            'version'     => 120,
            'description' => 'Rename the seeded default volunteer_teams row from "Επίδραση" to "Επίδρασις" — the mission owner\'s actual org name, corrected after reviewing the shipped badge feature. Only touches the row if its name is still exactly the old (wrong) spelling, so an admin who already renamed/customized it via volunteer-teams.php is left alone.',
            'up' => function () {
                dbExecute(
                    "UPDATE volunteer_teams SET name = 'Επίδρασις', updated_at = NOW() WHERE is_default = 1 AND name = 'Επίδραση'"
                );
            },
        ],

        [
            'version'     => 121,
            'description' => 'Create search-area coverage tracking: mission_search_sectors (polygon zones drawn on the live map, assigned to a team, tracked through a not_started/assigned/in_progress/completed/needs_recheck lifecycle) + mission_sector_status_log (append-only history/notes per status change, same split-from-the-parent-row shape as mission_dispatch_acks/_receipts) + mission_sector_buildings/mission_sector_building_floors (per-sector points for urban search areas, where not every floor of every building needs checking — is_required flags which floors count toward "done"). team_id uses ON DELETE SET NULL (not CASCADE like dispatch) since a sector is the durable coverage record and must survive a team being deleted/recreated mid-mission.',
            'up' => function () {
                $tableExists = dbFetchOne(
                    "SELECT TABLE_NAME FROM INFORMATION_SCHEMA.TABLES
                     WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'mission_search_sectors'"
                );
                if (!$tableExists) {
                    dbExecute(
                        "CREATE TABLE mission_search_sectors (
                            id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                            mission_id INT UNSIGNED NOT NULL,
                            team_id INT UNSIGNED NULL,
                            label VARCHAR(255) NOT NULL,
                            geo TEXT NOT NULL,
                            status ENUM('not_started','assigned','in_progress','completed','needs_recheck') NOT NULL DEFAULT 'not_started',
                            status_updated_at TIMESTAMP NULL,
                            status_updated_by INT UNSIGNED NULL,
                            created_by INT UNSIGNED NULL,
                            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                            updated_at TIMESTAMP NULL DEFAULT NULL ON UPDATE CURRENT_TIMESTAMP,
                            FOREIGN KEY (mission_id) REFERENCES missions(id) ON DELETE CASCADE,
                            FOREIGN KEY (team_id) REFERENCES mission_teams(id) ON DELETE SET NULL,
                            FOREIGN KEY (status_updated_by) REFERENCES users(id) ON DELETE SET NULL,
                            FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE SET NULL,
                            INDEX idx_sector_mission (mission_id, status),
                            INDEX idx_sector_team (team_id)
                        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
                    );
                }

                $logExists = dbFetchOne(
                    "SELECT TABLE_NAME FROM INFORMATION_SCHEMA.TABLES
                     WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'mission_sector_status_log'"
                );
                if (!$logExists) {
                    dbExecute(
                        "CREATE TABLE mission_sector_status_log (
                            id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                            sector_id INT UNSIGNED NOT NULL,
                            from_status ENUM('not_started','assigned','in_progress','completed','needs_recheck') NOT NULL,
                            to_status ENUM('not_started','assigned','in_progress','completed','needs_recheck') NOT NULL,
                            team_id INT UNSIGNED NULL,
                            user_id INT UNSIGNED NULL,
                            note VARCHAR(500) NULL,
                            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                            FOREIGN KEY (sector_id) REFERENCES mission_search_sectors(id) ON DELETE CASCADE,
                            FOREIGN KEY (team_id) REFERENCES mission_teams(id) ON DELETE SET NULL,
                            FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE SET NULL,
                            INDEX idx_sector_status_log_sector (sector_id, created_at)
                        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
                    );
                }

                $buildingsExists = dbFetchOne(
                    "SELECT TABLE_NAME FROM INFORMATION_SCHEMA.TABLES
                     WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'mission_sector_buildings'"
                );
                if (!$buildingsExists) {
                    dbExecute(
                        "CREATE TABLE mission_sector_buildings (
                            id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                            sector_id INT UNSIGNED NOT NULL,
                            label VARCHAR(255) NOT NULL,
                            lat DECIMAL(10,8) NOT NULL,
                            lng DECIMAL(11,8) NOT NULL,
                            floor_count TINYINT UNSIGNED NOT NULL,
                            created_by INT UNSIGNED NULL,
                            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                            FOREIGN KEY (sector_id) REFERENCES mission_search_sectors(id) ON DELETE CASCADE,
                            FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE SET NULL,
                            INDEX idx_sector_building_sector (sector_id)
                        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
                    );
                }

                $floorsExists = dbFetchOne(
                    "SELECT TABLE_NAME FROM INFORMATION_SCHEMA.TABLES
                     WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'mission_sector_building_floors'"
                );
                if (!$floorsExists) {
                    dbExecute(
                        "CREATE TABLE mission_sector_building_floors (
                            id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                            building_id INT UNSIGNED NOT NULL,
                            floor_number SMALLINT NOT NULL,
                            is_required TINYINT(1) NOT NULL DEFAULT 1,
                            checked_at TIMESTAMP NULL,
                            checked_by INT UNSIGNED NULL,
                            note VARCHAR(500) NULL,
                            FOREIGN KEY (building_id) REFERENCES mission_sector_buildings(id) ON DELETE CASCADE,
                            FOREIGN KEY (checked_by) REFERENCES users(id) ON DELETE SET NULL,
                            UNIQUE KEY uniq_building_floor (building_id, floor_number),
                            INDEX idx_sector_floor_building (building_id)
                        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
                    );
                }
            },
        ],

        [
            'version'     => 122,
            'description' => 'Create mission_search_areas (the outer polygon an admin draws first, representing a whole search zone) and add area_id to mission_search_sectors — sectors are now sub-divisions of an area rather than standalone top-level polygons, correcting the original v121 shape which skipped this parent level. area_id uses ON DELETE CASCADE (unlike sector.team_id\'s SET NULL) since an area with no sectors left has no purpose of its own — deleting it should take its sectors, and their buildings/floors, with it.',
            'up' => function () {
                $areasExists = dbFetchOne(
                    "SELECT TABLE_NAME FROM INFORMATION_SCHEMA.TABLES
                     WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'mission_search_areas'"
                );
                if (!$areasExists) {
                    dbExecute(
                        "CREATE TABLE mission_search_areas (
                            id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                            mission_id INT UNSIGNED NOT NULL,
                            label VARCHAR(255) NOT NULL,
                            geo TEXT NOT NULL,
                            created_by INT UNSIGNED NULL,
                            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                            FOREIGN KEY (mission_id) REFERENCES missions(id) ON DELETE CASCADE,
                            FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE SET NULL,
                            INDEX idx_search_area_mission (mission_id)
                        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
                    );
                }

                $areaIdCol = dbFetchOne(
                    "SELECT COLUMN_NAME FROM INFORMATION_SCHEMA.COLUMNS
                     WHERE TABLE_SCHEMA = DATABASE()
                       AND TABLE_NAME   = 'mission_search_sectors'
                       AND COLUMN_NAME  = 'area_id'"
                );
                if (!$areaIdCol) {
                    // Nullable first, not NOT NULL directly — a straight ADD
                    // COLUMN ... NOT NULL with no default fails outright on a
                    // non-empty table, and this migration must stay safe to
                    // run against a deployment where an admin already created
                    // real sectors under the old (area-less) shape. Backfill
                    // a placeholder area per affected mission, grouping its
                    // orphaned sectors under it, before tightening to NOT NULL.
                    dbExecute("ALTER TABLE mission_search_sectors ADD COLUMN area_id INT UNSIGNED NULL AFTER mission_id");

                    $orphanMissions = dbFetchAll(
                        "SELECT DISTINCT mission_id FROM mission_search_sectors WHERE area_id IS NULL"
                    );
                    foreach ($orphanMissions as $row) {
                        $missionId = (int) $row['mission_id'];
                        $placeholderAreaId = dbInsert(
                            "INSERT INTO mission_search_areas (mission_id, label, geo, created_at) VALUES (?, ?, ?, NOW())",
                            [$missionId, 'Migrated Area', '[]']
                        );
                        dbExecute(
                            "UPDATE mission_search_sectors SET area_id = ? WHERE mission_id = ? AND area_id IS NULL",
                            [$placeholderAreaId, $missionId]
                        );
                    }

                    dbExecute(
                        "ALTER TABLE mission_search_sectors
                            MODIFY COLUMN area_id INT UNSIGNED NOT NULL,
                            ADD FOREIGN KEY (area_id) REFERENCES mission_search_areas(id) ON DELETE CASCADE,
                            ADD INDEX idx_sector_area (area_id)"
                    );
                }
            },
        ],

        [
            'version'     => 123,
            'description' => 'Create mission_restricted_areas (admin-drawn hazard/danger-zone polygons, rendered above every other War Room layer) and mission_restricted_area_breaches (one row per volunteer-entered-a-zone incident, driving the full-screen dual-sided alarm). restricted_area_id uses ON DELETE SET NULL, not CASCADE like mission_search_sectors.area_id — a breach is an incident/audit record, not working geometry, and must survive a zone later being redrawn or deleted; area_label is snapshotted onto the breach row at creation time so it stays readable regardless.',
            'up' => function () {
                $areasExists = dbFetchOne(
                    "SELECT TABLE_NAME FROM INFORMATION_SCHEMA.TABLES
                     WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'mission_restricted_areas'"
                );
                if (!$areasExists) {
                    dbExecute(
                        "CREATE TABLE mission_restricted_areas (
                            id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                            mission_id INT UNSIGNED NOT NULL,
                            label VARCHAR(255) NOT NULL,
                            geo TEXT NOT NULL,
                            created_by INT UNSIGNED NULL,
                            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                            FOREIGN KEY (mission_id) REFERENCES missions(id) ON DELETE CASCADE,
                            FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE SET NULL,
                            INDEX idx_restricted_area_mission (mission_id)
                        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
                    );
                }

                $breachesExists = dbFetchOne(
                    "SELECT TABLE_NAME FROM INFORMATION_SCHEMA.TABLES
                     WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'mission_restricted_area_breaches'"
                );
                if (!$breachesExists) {
                    dbExecute(
                        "CREATE TABLE mission_restricted_area_breaches (
                            id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                            mission_id INT UNSIGNED NOT NULL,
                            restricted_area_id INT UNSIGNED NULL,
                            area_label VARCHAR(255) NOT NULL,
                            user_id INT UNSIGNED NOT NULL,
                            team_id INT UNSIGNED NULL,
                            lat DECIMAL(10,7) NOT NULL,
                            lng DECIMAL(10,7) NOT NULL,
                            exited_at TIMESTAMP NULL,
                            acknowledged_at TIMESTAMP NULL,
                            acknowledged_by INT UNSIGNED NULL,
                            resolved_at TIMESTAMP NULL,
                            resolved_by INT UNSIGNED NULL,
                            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                            FOREIGN KEY (mission_id) REFERENCES missions(id) ON DELETE CASCADE,
                            FOREIGN KEY (restricted_area_id) REFERENCES mission_restricted_areas(id) ON DELETE SET NULL,
                            FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
                            FOREIGN KEY (team_id) REFERENCES mission_teams(id) ON DELETE SET NULL,
                            FOREIGN KEY (acknowledged_by) REFERENCES users(id) ON DELETE SET NULL,
                            FOREIGN KEY (resolved_by) REFERENCES users(id) ON DELETE SET NULL,
                            INDEX idx_breach_mission (mission_id, resolved_at),
                            INDEX idx_breach_open_lookup (restricted_area_id, user_id, exited_at, resolved_at)
                        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
                    );
                }
            },
        ],

        [
            'version'     => 124,
            'description' => 'Add battery_level to volunteer_pings (phone battery %, best-effort — same optional/graceful-degradation shape as accuracy_meters, v103) so command staff can spot volunteers whose GPS tracking is at risk of going dark when their phone dies.',
            'up' => function () {
                $col = dbFetchOne(
                    "SELECT COLUMN_NAME FROM INFORMATION_SCHEMA.COLUMNS
                     WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'volunteer_pings' AND COLUMN_NAME = 'battery_level'"
                );
                if (!$col) {
                    dbExecute("ALTER TABLE volunteer_pings ADD COLUMN battery_level TINYINT UNSIGNED NULL AFTER accuracy_meters");
                }
            },
        ],

        [
            'version'     => 125,
            'description' => 'Widen mission_orders.order_type ENUM to add charge_phone (per-volunteer "please charge your phone" alert sent from the low-battery badge on their GPS pin popup — single recipient, notifies only the sending admin back on acknowledge, unlike the broadcast-style order types).',
            'up' => function () {
                dbExecute("ALTER TABLE mission_orders MODIFY COLUMN order_type ENUM('location','photo','video','task','message','return_to_base','route','charge_phone') NOT NULL");
            },
        ],

        [
            'version'     => 126,
            'description' => 'Add pre-deployment briefing feature: missions.is_special_mission/rv_point_label/radio_channel (opt-in per mission, set at creation or later from War Room) + mission_teams.briefing_token (per-team, no-login shareable link so guest/partner-org teams arriving from abroad can see their RV point, radio channel, coordinator and roster before they have app access — see briefing-view.php).',
            'up' => function () {
                $col = dbFetchOne("SELECT COLUMN_NAME FROM INFORMATION_SCHEMA.COLUMNS
                     WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'missions' AND COLUMN_NAME = 'is_special_mission'");
                if (!$col) {
                    dbExecute("ALTER TABLE missions ADD COLUMN is_special_mission TINYINT(1) NOT NULL DEFAULT 0 AFTER is_urgent");
                }
                $col = dbFetchOne("SELECT COLUMN_NAME FROM INFORMATION_SCHEMA.COLUMNS
                     WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'missions' AND COLUMN_NAME = 'rv_point_label'");
                if (!$col) {
                    dbExecute("ALTER TABLE missions ADD COLUMN rv_point_label VARCHAR(255) NULL AFTER is_special_mission");
                }
                $col = dbFetchOne("SELECT COLUMN_NAME FROM INFORMATION_SCHEMA.COLUMNS
                     WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'missions' AND COLUMN_NAME = 'radio_channel'");
                if (!$col) {
                    dbExecute("ALTER TABLE missions ADD COLUMN radio_channel VARCHAR(100) NULL AFTER rv_point_label");
                }
                $col = dbFetchOne("SELECT COLUMN_NAME FROM INFORMATION_SCHEMA.COLUMNS
                     WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'mission_teams' AND COLUMN_NAME = 'briefing_token'");
                if (!$col) {
                    dbExecute("ALTER TABLE mission_teams ADD COLUMN briefing_token CHAR(64) NULL AFTER color, ADD UNIQUE KEY uniq_briefing_token (briefing_token)");
                }
            },
        ],

        [
            'version'     => 127,
            'description' => 'Add mission_search_sectors.acknowledged_at/acknowledged_by (team explicitly confirms it saw a sector assignment — separate from status, same split as mission_route_progress\'s departed_at/arrived_at rather than collapsing "seen it" and "moving" into one status) and widen status ENUM (+ mission_sector_status_log\'s from/to_status) with en_route, inserted between assigned and in_progress so a team can self-report "heading to the sector" before "actively searching it".',
            'up' => function () {
                $col = dbFetchOne("SELECT COLUMN_NAME FROM INFORMATION_SCHEMA.COLUMNS
                     WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'mission_search_sectors' AND COLUMN_NAME = 'acknowledged_at'");
                if (!$col) {
                    // Two separate ALTERs, not ADD COLUMN + ADD FOREIGN KEY combined in
                    // one statement — that combo is a MariaDB-only rejection (errno 1823),
                    // already hit once by the mission_photos.poi_id migration (see
                    // sql/schema.sql fresh-install fix notes).
                    dbExecute("ALTER TABLE mission_search_sectors
                        ADD COLUMN acknowledged_at TIMESTAMP NULL AFTER status_updated_by,
                        ADD COLUMN acknowledged_by INT UNSIGNED NULL AFTER acknowledged_at");
                    dbExecute("ALTER TABLE mission_search_sectors ADD CONSTRAINT fk_sector_acknowledged_by FOREIGN KEY (acknowledged_by) REFERENCES users(id) ON DELETE SET NULL");
                }
                dbExecute("ALTER TABLE mission_search_sectors MODIFY COLUMN status ENUM('not_started','assigned','en_route','in_progress','completed','needs_recheck') NOT NULL DEFAULT 'not_started'");
                dbExecute("ALTER TABLE mission_sector_status_log MODIFY COLUMN from_status ENUM('not_started','assigned','en_route','in_progress','completed','needs_recheck') NOT NULL");
                dbExecute("ALTER TABLE mission_sector_status_log MODIFY COLUMN to_status ENUM('not_started','assigned','en_route','in_progress','completed','needs_recheck') NOT NULL");
            },
        ],

        [
            'version'     => 128,
            'description' => 'Add mission_missing_persons (one profile per mission: name/age/description/clothing/photo/last-seen location+time) backing the new Action Room "missing person" card, plus the mission_types row (id 7, "Αναζήτηση Αγνοουμένου") that gates it — distinct from is_special_mission, which already means something else (guest-team briefing links).',
            'up' => function () {
                // Plain CREATE TABLE IF NOT EXISTS, no split ALTER TABLE needed —
                // the ADD COLUMN + ADD CONSTRAINT MariaDB errno-1823 gotcha (see
                // v127 above) only bites ALTER TABLE, not a fresh CREATE TABLE
                // with its FK declared inline.
                dbExecute("CREATE TABLE IF NOT EXISTS mission_missing_persons (
                    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                    mission_id INT UNSIGNED NOT NULL,
                    full_name VARCHAR(255) NOT NULL,
                    age SMALLINT UNSIGNED NULL,
                    description TEXT NULL,
                    clothing_description TEXT NULL,
                    photo VARCHAR(255) NULL,
                    last_seen_label VARCHAR(255) NULL,
                    last_seen_lat DECIMAL(10,7) NULL,
                    last_seen_lng DECIMAL(10,7) NULL,
                    last_seen_at DATETIME NULL,
                    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                    FOREIGN KEY (mission_id) REFERENCES missions(id) ON DELETE CASCADE,
                    UNIQUE KEY uq_missing_person_mission (mission_id)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

                // Explicit id 7 (matches how schema.sql seeds ids 1-6) so
                // MISSION_TYPE_MISSING_PERSON_SEARCH in config.php can stay a
                // plain constant instead of a runtime lookup. Guarded by name,
                // not id, for idempotency — if id 7 is ever already taken by a
                // custom type an admin created via mission-types.php, this
                // INSERT fails loudly (caught by this runner's existing
                // retry-after-cooldown handler below) rather than silently
                // drifting from the constant.
                $existingType = dbFetchOne("SELECT id FROM mission_types WHERE name = ?", ['Αναζήτηση Αγνοουμένου']);
                if (!$existingType) {
                    // Real production incident (found 2026-08-09, months after
                    // this migration first shipped): on epidrasis.iloveweb.gr,
                    // id 7 was already taken by a genuine, actively-used type
                    // ("Τ.Ε.Π.", 61 real missions) — an admin must have created
                    // custom types via mission-types.php before this migration
                    // ever got a chance to run there. The INSERT below threw a
                    // duplicate-PK error every single retry, and because this
                    // runner stops at the first failure in sequence, that alone
                    // silently blocked EVERY migration after v128 forever (v129,
                    // v130, v131 all never ran) — the original "fail loudly"
                    // design intent from this migration's own first version had
                    // a much bigger blast radius than intended. Checking id
                    // existence too now, and skipping (not crashing) when it's
                    // taken by something else, so this migration can no longer
                    // hold the entire queue hostage. The missing-person mission
                    // type genuinely does NOT exist on an environment that hits
                    // this branch — MISSION_TYPE_MISSING_PERSON_SEARCH (config.php)
                    // will not resolve to anything real there until a human
                    // decides how to reconcile it (recreate at a free id + update
                    // the constant, or free up id 7) — not something to silently
                    // paper over here.
                    $idTaken = dbFetchOne("SELECT id FROM mission_types WHERE id = 7");
                    if (!$idTaken) {
                        dbExecute(
                            "INSERT INTO mission_types (id, name, description, color, icon, sort_order, is_active) VALUES (?, ?, ?, ?, ?, ?, ?)",
                            [7, 'Αναζήτηση Αγνοουμένου', 'Επιχείρηση αναζήτησης αγνοούμενου προσώπου', 'dark', 'bi-person-bounding-box', 7, 1]
                        );
                    } else {
                        error_log('[migrations] v128: mission_types id 7 already taken by another type — skipped creating the missing-person type. Needs manual reconciliation.');
                    }
                }
            },
        ],

        [
            'version'     => 129,
            'description' => 'Add mission_missing_persons.vehicle/disappearance_circumstances/likely_direction/witness_accounts — investigation-context fields requested after v128 shipped, alongside the identifying/last-seen fields already there.',
            'up' => function () {
                $col = dbFetchOne("SELECT COLUMN_NAME FROM INFORMATION_SCHEMA.COLUMNS
                     WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'mission_missing_persons' AND COLUMN_NAME = 'vehicle'");
                if (!$col) {
                    // One statement, no split needed — plain ADD COLUMNs, no
                    // ADD CONSTRAINT FOREIGN KEY involved (that combination is
                    // the part MariaDB rejects, see v127/v128 above).
                    dbExecute("ALTER TABLE mission_missing_persons
                        ADD COLUMN vehicle VARCHAR(255) NULL AFTER clothing_description,
                        ADD COLUMN disappearance_circumstances TEXT NULL AFTER last_seen_at,
                        ADD COLUMN likely_direction VARCHAR(255) NULL AFTER disappearance_circumstances,
                        ADD COLUMN witness_accounts TEXT NULL AFTER likely_direction");
                }
            },
        ],

        [
            'version'     => 130,
            'description' => 'Add weather_cache table (OpenWeatherMap forecast cache backing the Action Room wind-direction compass + exposure-urgency estimate, v3.167.0). Previously only shipped as sql/migrations/2026_04_03_001_add_weather_cache.sql, which is applied by update.php\'s separate GitHub-release updater, not this auto-migration runner — so any deploy path that doesn\'t go through that updater (e.g. a plain git pull) never got the table, and enabling either weather Settings toggle would throw on the very first getWeatherForMission() call. Moved here so it actually applies automatically, "as always", on the next request after this code deploys.',
            'up' => function () {
                // Plain CREATE TABLE IF NOT EXISTS, no split ALTER TABLE needed —
                // same reasoning as v128 above (FK declared inline, so the
                // ADD CONSTRAINT FOREIGN KEY errno-1823 gotcha doesn't apply).
                dbExecute("CREATE TABLE IF NOT EXISTS weather_cache (
                    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                    mission_id INT UNSIGNED NOT NULL,
                    weather_json TEXT NOT NULL,
                    fetched_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                    UNIQUE KEY uq_weather_mission (mission_id),
                    FOREIGN KEY (mission_id) REFERENCES missions(id) ON DELETE CASCADE
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
            },
        ],

        [
            'version'     => 131,
            'description' => 'Add missions.fires_overlay_enabled + fire_hotspot_cache table for the NASA FIRMS wildfire-hotspot map overlay. Unlike the weather compass (a global Settings toggle), this one is a per-mission flag flipped live by admins from inside the Action Room itself (mission-fires.php), synced to every viewer through the existing ajax=1 poll — same reasoning as v130\'s weather_cache, kept here rather than only in sql/migrations/ so it actually auto-applies on a plain git-deploy. 2026-08-11: rewrote the column-add to use the standard INFORMATION_SCHEMA pre-check — the original "MariaDB-native IF NOT EXISTS" version was root-causing this migration\'s own previously-unexplained production failures: that ALTER syntax is a hard SQL syntax error on real MySQL 8 (confirmed against a mysql:8.0.46 container), and since the runner stops at the first failure, it was silently blocking every later migration too on any MySQL-backed install, not just this one\'s own two changes.',
            'up' => function () {
                // Standard existence-check-then-plain-ALTER idiom, matching
                // every other migration in this file (see v129/v133) — the
                // MariaDB-only "ADD COLUMN IF NOT EXISTS" form this used to be
                // is a syntax error on real MySQL, which is almost certainly
                // what the "kept silently failing on production" symptom
                // below was actually caused by.
                $columnExists = dbFetchOne(
                    "SELECT COLUMN_NAME FROM INFORMATION_SCHEMA.COLUMNS
                     WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'missions' AND COLUMN_NAME = 'fires_overlay_enabled'"
                );
                if (!$columnExists) {
                    dbExecute("ALTER TABLE missions ADD COLUMN fires_overlay_enabled TINYINT(1) NOT NULL DEFAULT 0");
                }

                // Same shape as v130's weather_cache — short TTL is handled in
                // application code (includes/wildfire.php), not here.
                dbExecute("CREATE TABLE IF NOT EXISTS fire_hotspot_cache (
                    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                    mission_id INT UNSIGNED NOT NULL,
                    hotspots_json TEXT NOT NULL,
                    fetched_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                    UNIQUE KEY uq_fire_mission (mission_id),
                    FOREIGN KEY (mission_id) REFERENCES missions(id) ON DELETE CASCADE
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
            },
        ],

        [
            'version'     => 132,
            'description' => 'Add mission_photos.thumb_stored_name — a client-generated JPEG poster frame captured via a hidden <video>+<canvas> at video-upload time (war-room.php\'s wireMediaInput/captureVideoThumbnail), served by mission-photo-view.php?thumb=1 and wired as every video preview\'s poster= attribute. Fixes video previews rendering as a bare broken-play-button placeholder with no visible frame on mobile browsers/WebViews — unlike desktop browsers, they frequently fail to auto-paint a <video> element\'s first frame from preload="metadata" alone, which is all the app previously relied on.',
            'up' => function () {
                $columnExists = dbFetchOne(
                    "SELECT COLUMN_NAME FROM INFORMATION_SCHEMA.COLUMNS
                     WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'mission_photos' AND COLUMN_NAME = 'thumb_stored_name'"
                );
                if (!$columnExists) {
                    dbExecute("ALTER TABLE mission_photos ADD COLUMN thumb_stored_name VARCHAR(255) NULL AFTER stored_name");
                }
            },
        ],

        [
            'version'     => 133,
            'description' => 'Add mission_missing_persons.subject_category — feeds the new "LPB search rings" Action Room map layer (includes/lpb-rings.php), which draws statistical concentric circles around a missing person\'s last-seen position sized by subject type (child/hiker/hunter/dementia/etc). Nullable and free-text-keyed (VARCHAR, not ENUM) on purpose: the category list itself is a provisional illustrative table pending review by someone with SAR training, so it needs to stay editable without a schema change.',
            'up' => function () {
                $columnExists = dbFetchOne(
                    "SELECT COLUMN_NAME FROM INFORMATION_SCHEMA.COLUMNS
                     WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'mission_missing_persons' AND COLUMN_NAME = 'subject_category'"
                );
                if (!$columnExists) {
                    dbExecute("ALTER TABLE mission_missing_persons ADD COLUMN subject_category VARCHAR(40) NULL AFTER age");
                }
            },
        ],

        [
            'version'     => 134,
            'description' => 'Create the "Αναζήτηση Αγνοουμένου" mission_types row wherever v128 left it missing — without pinning an id. v128 hardcoded id 7 for this row on the assumption MISSION_TYPE_MISSING_PERSON_SEARCH (config.php) could stay one shared constant across every deployment; that broke for good on epidrasis.iloveweb.gr, where id 7 was already a real, actively-used custom type ("Τ.Ε.Π.", 61 missions) created via mission-types.php before v128 ever ran there — see v128\'s own comment above for the full incident. That constant is now retired: missingPersonMissionTypeId() (includes/functions-warroom.php) resolves the row by name at runtime instead, so it no longer matters which id this INSERT lands on, or whether it differs between deployments.',
            'up' => function () {
                $existingType = dbFetchOne("SELECT id FROM mission_types WHERE name = ?", ['Αναζήτηση Αγνοουμένου']);
                if (!$existingType) {
                    dbExecute(
                        "INSERT INTO mission_types (name, description, color, icon, sort_order, is_active) VALUES (?, ?, ?, ?, ?, ?)",
                        ['Αναζήτηση Αγνοουμένου', 'Επιχείρηση αναζήτησης αγνοούμενου προσώπου', 'dark', 'bi-person-bounding-box', 7, 1]
                    );
                }
            },
        ],

        [
            'version'     => 135,
            'description' => 'Add ring_index TINYINT UNSIGNED NULL to mission_dispatch_points, mission_routes, and mission_search_areas — tags a row as generated by one of the LPB search-ring shortcuts (war-room.php openDispatchForRing/openRouteForRing/openInteriorSweepForRing/openDivideRingIntoSectors/openAutoAssignForRing) with which ring produced it (0=25%,1=50%,2=75%,3=95%, matching LPB_RING_TABLE\'s own index), NULL for hand-drawn. Backs the "reset ring assignments" button on the missing-person card, which bulk-clears only ring-generated content. mission_search_sectors gets no column of its own — its area_id FK is ON DELETE CASCADE, so deleting a ring-origin area already removes its sectors.',
            'up' => function () {
                $col = dbFetchOne(
                    "SELECT COLUMN_NAME FROM INFORMATION_SCHEMA.COLUMNS
                     WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'mission_dispatch_points' AND COLUMN_NAME = 'ring_index'"
                );
                if (!$col) {
                    dbExecute("ALTER TABLE mission_dispatch_points ADD COLUMN ring_index TINYINT UNSIGNED NULL AFTER team_id");
                }
                $col = dbFetchOne(
                    "SELECT COLUMN_NAME FROM INFORMATION_SCHEMA.COLUMNS
                     WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'mission_routes' AND COLUMN_NAME = 'ring_index'"
                );
                if (!$col) {
                    dbExecute("ALTER TABLE mission_routes ADD COLUMN ring_index TINYINT UNSIGNED NULL AFTER team_id");
                }
                $col = dbFetchOne(
                    "SELECT COLUMN_NAME FROM INFORMATION_SCHEMA.COLUMNS
                     WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'mission_search_areas' AND COLUMN_NAME = 'ring_index'"
                );
                if (!$col) {
                    dbExecute("ALTER TABLE mission_search_areas ADD COLUMN ring_index TINYINT UNSIGNED NULL AFTER label");
                }
            },
        ],

        [
            'version'     => 136,
            'description' => 'Mission Visitor: create mission_visitor_tags (admin-extensible classification chips, seeded with Πολίτης/Αστυνομία/Πυροσβεστική/ΕΜΑΚ/Πολιτική Προστασία/Δήμος) and add users.is_mission_visitor + mission_visitor_tag_id + mission_visitor_mission_id, plus missions.visitor_join_token — a single-mission, unvetted, QR-self-registered visitor tier layered on the existing is_external=1 guest gate (see visitor-join.php), not a parallel actor type.',
            'up' => function () {
                $tableExists = dbFetchOne(
                    "SELECT TABLE_NAME FROM INFORMATION_SCHEMA.TABLES
                     WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'mission_visitor_tags'"
                );
                if (!$tableExists) {
                    dbExecute(
                        "CREATE TABLE mission_visitor_tags (
                            id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                            label VARCHAR(100) NOT NULL,
                            color VARCHAR(7) NOT NULL DEFAULT '#6c757d',
                            icon VARCHAR(50) NOT NULL DEFAULT 'bi-person-badge',
                            sort_order INT NOT NULL DEFAULT 0,
                            is_active TINYINT(1) NOT NULL DEFAULT 1,
                            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                            updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                            UNIQUE KEY uq_mission_visitor_tags_label (label)
                        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
                    );
                }

                foreach ([
                    ['Πολίτης', '#6c757d', 'bi-person', 1],
                    ['Αστυνομία', '#2a52be', 'bi-shield-lock', 2],
                    ['Πυροσβεστική', '#e34948', 'bi-fire', 3],
                    ['ΕΜΑΚ', '#eda100', 'bi-life-preserver', 4],
                    ['Πολιτική Προστασία', '#1baf7a', 'bi-shield-check', 5],
                    ['Δήμος', '#534ab7', 'bi-bank', 6],
                ] as [$label, $color, $icon, $order]) {
                    if (!dbFetchValue("SELECT id FROM mission_visitor_tags WHERE label = ?", [$label])) {
                        dbInsert(
                            "INSERT INTO mission_visitor_tags (label, color, icon, sort_order, is_active) VALUES (?, ?, ?, ?, 1)",
                            [$label, $color, $icon, $order]
                        );
                    }
                }

                $col = dbFetchOne(
                    "SELECT COLUMN_NAME FROM INFORMATION_SCHEMA.COLUMNS
                     WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'users' AND COLUMN_NAME = 'is_mission_visitor'"
                );
                if (!$col) {
                    dbExecute("ALTER TABLE users ADD COLUMN is_mission_visitor TINYINT(1) NOT NULL DEFAULT 0 AFTER guest_country_code");
                }

                $col = dbFetchOne(
                    "SELECT COLUMN_NAME FROM INFORMATION_SCHEMA.COLUMNS
                     WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'users' AND COLUMN_NAME = 'mission_visitor_tag_id'"
                );
                if (!$col) {
                    dbExecute("ALTER TABLE users ADD COLUMN mission_visitor_tag_id INT UNSIGNED NULL AFTER is_mission_visitor, ADD FOREIGN KEY (mission_visitor_tag_id) REFERENCES mission_visitor_tags(id) ON DELETE SET NULL");
                }

                $col = dbFetchOne(
                    "SELECT COLUMN_NAME FROM INFORMATION_SCHEMA.COLUMNS
                     WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'users' AND COLUMN_NAME = 'mission_visitor_mission_id'"
                );
                if (!$col) {
                    dbExecute("ALTER TABLE users ADD COLUMN mission_visitor_mission_id INT UNSIGNED NULL AFTER mission_visitor_tag_id, ADD FOREIGN KEY (mission_visitor_mission_id) REFERENCES missions(id) ON DELETE CASCADE, ADD INDEX idx_users_mission_visitor (mission_visitor_mission_id, is_mission_visitor)");
                }

                $col = dbFetchOne(
                    "SELECT COLUMN_NAME FROM INFORMATION_SCHEMA.COLUMNS
                     WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'missions' AND COLUMN_NAME = 'visitor_join_token'"
                );
                if (!$col) {
                    dbExecute("ALTER TABLE missions ADD COLUMN visitor_join_token VARCHAR(64) NULL, ADD UNIQUE KEY uq_missions_visitor_join_token (visitor_join_token)");
                }
            },
        ],

        [
            'version'     => 137,
            'description' => 'Add users.mission_visitor_consent_at DATETIME NULL — the moment a walk-up Mission Visitor ticked the GDPR consent box on visitor-join.php. Nullable rather than NOT NULL because every visitor registered before this migration predates the checkbox: backfilling them with a fabricated timestamp would assert a consent that was never actually given, which is exactly the record this column exists to keep honest. Consent is mandatory for every registration from here on (enforced in visitor-join.php, not by the schema, so the resume path can still let an already-registered visitor back in).',
            'up' => function () {
                $col = dbFetchOne(
                    "SELECT COLUMN_NAME FROM INFORMATION_SCHEMA.COLUMNS
                     WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'users' AND COLUMN_NAME = 'mission_visitor_consent_at'"
                );
                if (!$col) {
                    dbExecute("ALTER TABLE users ADD COLUMN mission_visitor_consent_at DATETIME NULL AFTER mission_visitor_mission_id");
                }
            },
        ],

        [
            'version'     => 138,
            'description' => 'Register the 7 Action Room command-staff notification codes that close the "the volunteer acted and nobody upstairs heard about it" gaps: route depart + per-waypoint complete, sector acknowledge, task-order complete, field status on-the-way/on-site, and a volunteer confirming they saw a restricted-area alarm. Registration is what makes them appear in Settings as togglable; sendNotification() itself already treats an unregistered code as opted-in, so the alerts work with or without this row — this exists so admins can turn the chattier ones down.',
            'up' => function () {
                $codes = [
                    ['mission_route_departure',           'Εκκίνηση Ομάδας για Σημείο Πορείας', 'Μια ομάδα πάτησε «Ξεκίνησε» για σημείο της Εντολής Πορείας — ειδοποιεί το επιτελείο (μόνο push/εντός εφαρμογής, όχι email)'],
                    ['mission_route_waypoint_completed',  'Ολοκλήρωση Σημείου Πορείας',         'Μια ομάδα ολοκλήρωσε ένα μεμονωμένο σημείο της Εντολής Πορείας — ειδοποιεί το επιτελείο (μόνο push/εντός εφαρμογής, όχι email)'],
                    ['mission_sector_acknowledged',       'Λήψη Ανάθεσης Τομέα',                'Μια ομάδα επιβεβαίωσε λήψη («Ελήφθη») του τομέα έρευνας που της ανατέθηκε — ειδοποιεί το επιτελείο (μόνο push/εντός εφαρμογής, όχι email)'],
                    ['mission_task_completed',            'Ολοκλήρωση Γενικής Εντολής',         'Εθελοντής δήλωσε ολοκλήρωση Γενικής Εντολής — ειδοποιεί το επιτελείο (μόνο push/εντός εφαρμογής, όχι email)'],
                    ['mission_field_status_on_way',       'Εθελοντής σε Κίνηση',                'Εθελοντής δήλωσε «Σε Κίνηση» από το Action Room — ειδοποιεί το επιτελείο (μόνο push/εντός εφαρμογής, όχι email)'],
                    ['mission_field_status_on_site',      'Εθελοντής στο Σημείο',               'Εθελοντής δήλωσε «Στο σημείο» από το Action Room — ειδοποιεί το επιτελείο (μόνο push/εντός εφαρμογής, όχι email)'],
                    ['mission_restricted_area_seen',      'Είδε Προειδοποίηση Απαγορευμένης Περιοχής', 'Εθελοντής μέσα σε απαγορευμένη περιοχή έκλεισε τον συναγερμό, δηλαδή τον είδε — ειδοποιεί το επιτελείο (μόνο push/εντός εφαρμογής, όχι email)'],
                ];
                foreach ($codes as [$code, $name, $description]) {
                    $ns = dbFetchOne("SELECT id FROM notification_settings WHERE code = ?", [$code]);
                    if (!$ns) {
                        dbInsert(
                            "INSERT INTO notification_settings (code, name, description, email_enabled, email_template_id)
                             VALUES (?, ?, ?, 1, NULL)",
                            [$code, $name, $description]
                        );
                    }
                }
            },
        ],

        [
            'version'     => 139,
            'description' => 'Add mission_activity_notes — hand-typed command-staff entries in the Action Room activity log ("call from EKAB 04:12", a decision taken, anything that happened off-system). Every other row in that feed is generated by the app reacting to something; this is the only source a human writes directly, which is what makes the log a real operations journal rather than only a machine trace. staff_only keeps a sensitive entry off the volunteers\' copy of the same feed. author_id is NULLABLE with ON DELETE SET NULL, deliberately unlike mission_shortage_reports.reporter_id (CASCADE): a log entry must survive its author leaving the organisation, or the mission record silently rewrites itself years later.',
            'up' => function () {
                dbExecute(
                    "CREATE TABLE IF NOT EXISTS `mission_activity_notes` (
                        `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                        `mission_id` INT UNSIGNED NOT NULL,
                        `author_id` INT UNSIGNED NULL,
                        `note` TEXT NOT NULL,
                        `staff_only` TINYINT(1) NOT NULL DEFAULT 0,
                        `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                        FOREIGN KEY (`mission_id`) REFERENCES `missions`(`id`) ON DELETE CASCADE,
                        FOREIGN KEY (`author_id`) REFERENCES `users`(`id`) ON DELETE SET NULL,
                        INDEX `idx_activity_note_mission` (`mission_id`, `created_at`)
                    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
                );
            },
        ],

        [
            'version'     => 140,
            'description' => 'Add users.is_dog_handler/dog_name/dog_training — K9 search-dog handlers. Columns on users rather than a volunteer_dogs table because the mission owner confirmed one dog per handler; a second dog would need the table, not a second set of columns. dog_training is free TEXT, not an ENUM of specialities: what a dog is actually certified for is written differently by every certifying body (IRO/FCI/ΓΓΠΠ) and the admin needs to paste it verbatim. The pair is only meaningful while is_dog_handler = 1 — unticking the box nulls both, same derived-mirror rule volunteer-form.php already applies to guest_org_name/guest_country_code.',
            'up' => function () {
                $hasFlag = dbFetchOne(
                    "SELECT COLUMN_NAME FROM INFORMATION_SCHEMA.COLUMNS
                     WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'users' AND COLUMN_NAME = 'is_dog_handler'"
                );
                if (!$hasFlag) {
                    dbExecute(
                        "ALTER TABLE users ADD COLUMN is_dog_handler TINYINT(1) NOT NULL DEFAULT 0
                         COMMENT 'Handles a search dog — drives the 🐕 badge next to this user''s name app-wide'"
                    );
                }

                $hasDogName = dbFetchOne(
                    "SELECT COLUMN_NAME FROM INFORMATION_SCHEMA.COLUMNS
                     WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'users' AND COLUMN_NAME = 'dog_name'"
                );
                if (!$hasDogName) {
                    dbExecute(
                        "ALTER TABLE users ADD COLUMN dog_name VARCHAR(100) NULL
                         COMMENT 'Search dog''s name; NULL unless is_dog_handler = 1'"
                    );
                }

                $hasDogTraining = dbFetchOne(
                    "SELECT COLUMN_NAME FROM INFORMATION_SCHEMA.COLUMNS
                     WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'users' AND COLUMN_NAME = 'dog_training'"
                );
                if (!$hasDogTraining) {
                    dbExecute(
                        "ALTER TABLE users ADD COLUMN dog_training TEXT NULL
                         COMMENT 'Free-text description of the dog''s training/certifications; NULL unless is_dog_handler = 1'"
                    );
                }

                // Indexed because volunteers.php filters on it directly
                // ("show me every dog handler") while an admin is staffing a
                // mission, on a table that is scanned on nearly every page.
                $hasIndex = dbFetchOne(
                    "SELECT INDEX_NAME FROM INFORMATION_SCHEMA.STATISTICS
                     WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'users' AND INDEX_NAME = 'idx_users_dog_handler'"
                );
                if (!$hasIndex) {
                    dbExecute("ALTER TABLE users ADD INDEX idx_users_dog_handler (is_dog_handler)");
                }
            },
        ],

        [
            'version'     => 141,
            'description' => 'Give every sector building a ground floor. Buildings were created with floors numbered 1..floor_count and no ground floor at all, so a search team checking a building could tick every floor in the list while nobody had been told to clear the one storey every building has. floor_number 0 now means ισόγειο/ground floor, it is always created, and floor_count keeps its existing meaning of floors ABOVE ground — which is exactly what existing rows already hold, so no stored count needs rewriting. Backfills floor 0 as required for every building that lacks one; the UNIQUE (building_id, floor_number) key makes the insert idempotent, so a re-run cannot duplicate it.',
            'up' => function () {
                $tableExists = dbFetchOne(
                    "SELECT TABLE_NAME FROM INFORMATION_SCHEMA.TABLES
                     WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'mission_sector_building_floors'"
                );
                if (!$tableExists) {
                    return; // sector buildings not installed yet; nothing to backfill
                }

                dbExecute(
                    "INSERT IGNORE INTO mission_sector_building_floors (building_id, floor_number, is_required)
                     SELECT b.id, 0, 1
                     FROM mission_sector_buildings b
                     LEFT JOIN mission_sector_building_floors f
                            ON f.building_id = b.id AND f.floor_number = 0
                     WHERE f.id IS NULL"
                );

                // Documents the column's meaning at the schema level so the
                // next reader doesn't have to infer it from the insert loop.
                try {
                    dbExecute(
                        "ALTER TABLE mission_sector_buildings
                         MODIFY COLUMN floor_count TINYINT UNSIGNED NOT NULL
                         COMMENT 'Floors ABOVE ground; the ground floor is always floor_number 0 and is not counted here'"
                    );
                } catch (Throwable $e) {
                    // Comment-only change — never worth failing the migration
                    // and blocking everything queued behind it.
                }
            },
        ],

        [
            'version'     => 142,
            'description' => 'Add volunteer_applications — public "Υποψήφιοι Εθελοντές" candidate new-member form (aithsh.php) — plus its admin-notify and applicant-confirmation email templates.',
            'up' => function () {
                // ── 1. Create volunteer_applications table ────────────────────────
                $tableExists = dbFetchOne(
                    "SELECT TABLE_NAME FROM INFORMATION_SCHEMA.TABLES
                     WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'volunteer_applications'"
                );
                if (!$tableExists) {
                    dbExecute(
                        "CREATE TABLE volunteer_applications (
                            id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                            full_name VARCHAR(100) NOT NULL COMMENT 'Ονοματεπώνυμο',
                            patronymic VARCHAR(100) NULL COMMENT 'Πατρώνυμο',
                            birth_date DATE NULL COMMENT 'Ημερομηνία Γέννησης',
                            address VARCHAR(255) NULL,
                            postal_code VARCHAR(10) NULL COMMENT 'Τ.Κ.',
                            city VARCHAR(100) NULL,
                            home_phone VARCHAR(30) NULL COMMENT 'Τηλέφωνο Οικίας',
                            mobile_phone VARCHAR(30) NOT NULL COMMENT 'Τηλέφωνο Κινητό',
                            email VARCHAR(255) NOT NULL,
                            occupation VARCHAR(150) NULL COMMENT 'Επαγγελματική ιδιότητα',
                            gdpr_consent_at DATETIME NOT NULL,
                            status ENUM('NEW','CONTACTED','CONVERTED','REJECTED') NOT NULL DEFAULT 'NEW',
                            admin_notes TEXT NULL,
                            contacted_at DATETIME NULL,
                            converted_user_id INT UNSIGNED NULL,
                            converted_at DATETIME NULL,
                            rejected_at DATETIME NULL,
                            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                            updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                            FOREIGN KEY (converted_user_id) REFERENCES users(id) ON DELETE SET NULL,
                            INDEX idx_volunteer_applications_status (status),
                            INDEX idx_volunteer_applications_email (email)
                        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
                    );
                }

                // ── 2. Email templates (safe: ON DUPLICATE KEY touches nothing) ────
                $tplHtml = [
                    'member_application_submitted' => '<div style="font-family:Arial,sans-serif;max-width:600px;margin:0 auto;"><div style="background:#005596;color:white;padding:20px;text-align:center;"><h1>&#128100; Νέα Αίτηση Υποψηφίου Μέλους</h1></div><div style="padding:30px;background:#fff;"><h2>Γεια σας {{admin_name}},</h2><p>Υποβλήθηκε νέα αίτηση υποψηφίου νέου μέλους.</p><ul><li><strong>Ονοματεπώνυμο:</strong> {{applicant_name}}</li><li><strong>Τηλέφωνο:</strong> {{applicant_phone}}</li><li><strong>Email:</strong> {{applicant_email}}</li></ul><p style="text-align:center;"><a href="{{application_url}}" style="background:#005596;color:white;padding:12px 28px;text-decoration:none;border-radius:5px;">Δείτε την Αίτηση</a></p></div><div style="padding:12px;background:#f8f9fa;text-align:center;font-size:12px;color:#666;">{{app_name}}</div></div>',
                    'member_application_confirmation' => '<div style="font-family:Arial,sans-serif;max-width:600px;margin:0 auto;"><div style="background:#005596;color:white;padding:20px;text-align:center;"><h1>&#9989; Λάβαμε την Αίτησή σας</h1></div><div style="padding:30px;background:#fff;"><h2>Γεια σας {{applicant_name}},</h2><p>Σας ευχαριστούμε για το ενδιαφέρον σας να γίνετε μέλος της ομάδας μας. Λάβαμε την αίτησή σας και θα επικοινωνήσουμε μαζί σας σύντομα.</p></div><div style="padding:12px;background:#f8f9fa;text-align:center;font-size:12px;color:#666;">{{app_name}}</div></div>',
                ];
                $tplMeta = [
                    'member_application_submitted' => [
                        'name'    => 'Νέα Αίτηση Μέλους (Admin)',
                        'subject' => 'Νέα αίτηση υποψηφίου μέλους - {{applicant_name}}',
                        'desc'    => 'Αποστέλλεται στους διαχειριστές όταν υποβάλλεται νέα αίτηση υποψηφίου νέου μέλους (aithsh.php)',
                        'vars'    => '{{app_name}}, {{admin_name}}, {{applicant_name}}, {{applicant_phone}}, {{applicant_email}}, {{application_url}}',
                    ],
                    'member_application_confirmation' => [
                        'name'    => 'Επιβεβαίωση Αίτησης Μέλους',
                        'subject' => 'Λάβαμε την αίτησή σας - {{app_name}}',
                        'desc'    => 'Αποστέλλεται στον υποψήφιο μόλις υποβάλει την αίτηση νέου μέλους (aithsh.php)',
                        'vars'    => '{{app_name}}, {{applicant_name}}',
                    ],
                ];
                foreach ($tplMeta as $code => $meta) {
                    dbExecute(
                        "INSERT INTO email_templates
                            (code, name, subject, body_html, description, available_variables)
                         VALUES (?, ?, ?, ?, ?, ?)
                         ON DUPLICATE KEY UPDATE updated_at = updated_at",
                        [$code, $meta['name'], $meta['subject'], $tplHtml[$code], $meta['desc'], $meta['vars']]
                    );
                }

                // ── 3. Notification settings rows ─────────────────────────────────
                $notifCodes = [
                    'member_application_submitted' => 'Νέα Αίτηση Μέλους (Admin)',
                    'member_application_confirmation' => 'Επιβεβαίωση Αίτησης Μέλους',
                ];
                foreach ($notifCodes as $code => $name) {
                    $tplId = dbFetchValue(
                        "SELECT id FROM email_templates WHERE code = ?", [$code]
                    );
                    dbExecute(
                        "INSERT INTO notification_settings (code, name, email_enabled, email_template_id)
                         VALUES (?, ?, 1, ?)
                         ON DUPLICATE KEY UPDATE updated_at = updated_at",
                        [$code, $name, $tplId]
                    );
                }
            },
        ],

        [
            'version'     => 143,
            'description' => 'Restyle member_application_confirmation to match every other email template (the outer/header/body/footer shape from migration v10 onward) — v142 shipped it in an older, one-off style. Adds the logo to the header via {{logo_html}} and the org\'s contact details to the footer via the new {{org_contact_line}} (auto-injected by sendNotificationEmail() for every template now, same mechanism as {{logo_html}}).',
            'up' => function () {
                $body = '<div style="background:#eef2f7;padding:28px 0 40px;font-family:Helvetica Neue,Arial,sans-serif;">'
                    . '<div style="max-width:600px;margin:0 auto;">'
                    . '<div style="background:#005596;padding:30px 40px 26px;border-radius:12px 12px 0 0;text-align:center;">'
                    . '{{logo_html}}'
                    . '<p style="color:rgba(255,255,255,0.7);font-size:11px;letter-spacing:2px;text-transform:uppercase;margin:0 0 8px;">{{app_name}}</p>'
                    . '<div style="font-size:36px;line-height:1;margin:0 0 8px;">&#9989;</div>'
                    . '<h1 style="color:#fff;margin:0;font-size:23px;font-weight:700;line-height:1.3;">Λάβαμε την Αίτησή σας</h1>'
                    . '</div>'
                    . '<div style="background:#fff;padding:36px 40px 40px;border-radius:0 0 12px 12px;box-shadow:0 4px 20px rgba(0,0,0,0.07);">'
                    . '<h2 style="color:#1f2937;font-size:18px;font-weight:700;margin:0 0 14px;">Γεια σας {{applicant_name}},</h2>'
                    . '<p style="color:#4b5563;line-height:1.65;font-size:15px;margin:0 0 14px;">Σας ευχαριστούμε για το ενδιαφέρον σας να γίνετε μέλος της ομάδας μας. Λάβαμε την αίτησή σας για ένταξη ως νέο μέλος και θα την εξετάσουμε το συντομότερο δυνατό.</p>'
                    . '<div style="background:#eff6ff;border-left:4px solid #005596;padding:14px 20px;border-radius:0 8px 8px 0;margin:20px 0;">'
                    . '<p style="color:#005596;font-weight:600;font-size:14px;margin:0;">&#128172; Κάποιο μέλος της ομάδας μας θα επικοινωνήσει μαζί σας σύντομα.</p>'
                    . '</div>'
                    . '</div>'
                    . '<div style="text-align:center;padding:18px 0 0;color:#9ca3af;font-size:12px;line-height:1.9;">'
                    . '<p style="margin:0;"><strong style="color:#6b7280;">{{app_name}}</strong> &bull; Σύστημα Διαχείρισης Εθελοντών</p>'
                    . '{{org_contact_line}}'
                    . '<p style="margin:8px 0 0;">Αυτό το μήνυμα στάλθηκε αυτόματα από το σύστημα.</p>'
                    . '</div>'
                    . '</div>'
                    . '</div>';

                dbExecute(
                    "UPDATE email_templates SET body_html = ?, available_variables = ?, updated_at = NOW() WHERE code = 'member_application_confirmation'",
                    [$body, '{{app_name}}, {{applicant_name}}, {{logo_html}}, {{org_contact_line}}']
                );
            },
        ],

        [
            'version'     => 144,
            'description' => 'Add missions.is_locked ("κλειδωμένες θέσεις") — when set, only missions_manage admins can add volunteers via manual_add_volunteer/add_volunteer; the self-serve apply action on mission-view.php and shift-view.php is blocked with a flash message instead, and the missions list/view show a lock badge.',
            'up' => function () {
                $col = dbFetchOne("SELECT COLUMN_NAME FROM INFORMATION_SCHEMA.COLUMNS
                     WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'missions' AND COLUMN_NAME = 'is_locked'");
                if (!$col) {
                    dbExecute("ALTER TABLE missions ADD COLUMN is_locked TINYINT(1) NOT NULL DEFAULT 0 AFTER is_special_mission");
                }
            },
        ],

        [
            'version'     => 145,
            'description' => 'Add users.is_team_captain — admin-only flag marking a guest/volunteer as captain of their home team (volunteer_teams/mission_visitor_tags), driving a new ⭐ captain badge next to their name everywhere via the teamCaptains()/captainBadgeHtml() registry (mirrors the K9 handler pattern). Deliberately independent of mission_teams.leader_id, the existing per-mission Action Room squad-leader star.',
            'up' => function () {
                $col = dbFetchOne("SELECT COLUMN_NAME FROM INFORMATION_SCHEMA.COLUMNS
                     WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'users' AND COLUMN_NAME = 'is_team_captain'");
                if (!$col) {
                    dbExecute("ALTER TABLE users ADD COLUMN is_team_captain TINYINT(1) NOT NULL DEFAULT 0 AFTER dog_training");
                }
            },
        ],

        [
            'version'     => 146,
            'description' => 'Add Telegram linking (users.telegram_chat_id/username/linked_at + telegram_link_tokens) and mobilization_broadcasts, for the admin "Άμεση Κινητοποίηση" broadcast button.',
            'up' => function () {
                $col = dbFetchOne("SELECT COLUMN_NAME FROM INFORMATION_SCHEMA.COLUMNS
                     WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'users' AND COLUMN_NAME = 'telegram_chat_id'");
                if (!$col) {
                    dbExecute("ALTER TABLE users ADD COLUMN telegram_chat_id BIGINT NULL AFTER phone");
                }

                $col = dbFetchOne("SELECT COLUMN_NAME FROM INFORMATION_SCHEMA.COLUMNS
                     WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'users' AND COLUMN_NAME = 'telegram_username'");
                if (!$col) {
                    dbExecute("ALTER TABLE users ADD COLUMN telegram_username VARCHAR(100) NULL AFTER telegram_chat_id");
                }

                $col = dbFetchOne("SELECT COLUMN_NAME FROM INFORMATION_SCHEMA.COLUMNS
                     WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'users' AND COLUMN_NAME = 'telegram_linked_at'");
                if (!$col) {
                    dbExecute("ALTER TABLE users ADD COLUMN telegram_linked_at TIMESTAMP NULL AFTER telegram_username");
                }

                $idx = dbFetchOne("SELECT INDEX_NAME FROM INFORMATION_SCHEMA.STATISTICS
                     WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'users' AND INDEX_NAME = 'idx_users_telegram_chat'");
                if (!$idx) {
                    dbExecute("ALTER TABLE users ADD UNIQUE INDEX idx_users_telegram_chat (telegram_chat_id)");
                }

                dbExecute("CREATE TABLE IF NOT EXISTS telegram_link_tokens (
                    token VARCHAR(64) NOT NULL PRIMARY KEY,
                    user_id INT UNSIGNED NOT NULL,
                    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                    FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
                    INDEX idx_telegram_token_user (user_id)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

                dbExecute("CREATE TABLE IF NOT EXISTS mobilization_broadcasts (
                    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                    message TEXT NOT NULL,
                    sent_by INT UNSIGNED NULL,
                    recipients_count INT UNSIGNED NOT NULL DEFAULT 0,
                    delivered_count INT UNSIGNED NOT NULL DEFAULT 0,
                    failed_count INT UNSIGNED NOT NULL DEFAULT 0,
                    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                    FOREIGN KEY (sent_by) REFERENCES users(id) ON DELETE SET NULL,
                    INDEX idx_mobilization_created (created_at)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
            },
        ],

        [
            'version'     => 147,
            'description' => 'Add mobilization_broadcast_recipients - per-volunteer delivery detail behind "who saw this" on mobilization.php, alongside the aggregate counts already on mobilization_broadcasts.',
            'up' => function () {
                dbExecute("CREATE TABLE IF NOT EXISTS mobilization_broadcast_recipients (
                    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                    broadcast_id INT UNSIGNED NOT NULL,
                    user_id INT UNSIGNED NOT NULL,
                    status ENUM('delivered','failed') NOT NULL,
                    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                    FOREIGN KEY (broadcast_id) REFERENCES mobilization_broadcasts(id) ON DELETE CASCADE,
                    FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
                    INDEX idx_mob_recipients_broadcast (broadcast_id)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
            },
        ],

        [
            'version'     => 148,
            'description' => 'Action Room live video (LiveKit): order_type "live", mission_live_streams lifecycle table, a per-install livekit_site_key, and the mission_live_request notification code. The site key exists because mission ids are per-database — yphresies.gr and epidrasis.iloveweb.gr both have a mission 42 — so an unprefixed room name would put two different organisations into the SAME LiveKit room if they ever share a project. Generated once here rather than left as a setting an admin must remember to fill in.',
            'up' => function () {
                dbExecute("ALTER TABLE mission_orders MODIFY COLUMN order_type ENUM('location','photo','video','task','message','return_to_base','route','charge_phone','live') NOT NULL");

                // One row per stream ATTEMPT, not per order: the order is the
                // request, this is the thing that has a start, an end, and a
                // reason for ending. Deliberately no unique key on
                // (mission_id, user_id) — a volunteer can be asked to go live
                // several times in one mission, and every one of those is
                // history worth keeping. "Only one active at a time" is
                // enforced in mission-live.php, the same way
                // mission-battery-alert.php dedups its pending orders.
                dbExecute("CREATE TABLE IF NOT EXISTS mission_live_streams (
                    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                    mission_id INT UNSIGNED NOT NULL,
                    user_id INT UNSIGNED NOT NULL,
                    order_id INT UNSIGNED NULL,
                    status ENUM('requested','live','ended') NOT NULL DEFAULT 'requested',
                    started_at TIMESTAMP NULL,
                    ended_at TIMESTAMP NULL,
                    end_reason ENUM('command','volunteer','timeout','disconnect','mission_closed') NULL,
                    ended_by INT UNSIGNED NULL,
                    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                    FOREIGN KEY (mission_id) REFERENCES missions(id) ON DELETE CASCADE,
                    FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
                    FOREIGN KEY (order_id) REFERENCES mission_orders(id) ON DELETE SET NULL,
                    FOREIGN KEY (ended_by) REFERENCES users(id) ON DELETE SET NULL,
                    INDEX idx_live_mission_status (mission_id, status)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

                // Stable per-install prefix for LiveKit room names. Created
                // once and never rotated: changing it mid-mission would split
                // a live publisher and its viewers into two different rooms.
                $existing = dbFetchValue("SELECT setting_value FROM settings WHERE setting_key = 'livekit_site_key'");
                if (empty($existing)) {
                    dbExecute(
                        "INSERT INTO settings (setting_key, setting_value, updated_at)
                         VALUES ('livekit_site_key', ?, NOW())
                         ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)",
                        [bin2hex(random_bytes(5))]
                    );
                }

                $ns = dbFetchOne("SELECT id FROM notification_settings WHERE code = 'mission_live_request'");
                if (!$ns) {
                    dbInsert(
                        "INSERT INTO notification_settings (code, name, description, email_enabled, email_template_id)
                         VALUES (?, ?, ?, 1, NULL)",
                        [
                            'mission_live_request',
                            'Ζήτηση Ζωντανής Μετάδοσης War Room',
                            'Ο υπεύθυνος σας ζητά να ξεκινήσετε ζωντανή μετάδοση από το πεδίο (μόνο push/εντός εφαρμογής, όχι email)',
                        ]
                    );
                }
            },
        ],

        [
            'version'     => 149,
            'description' => 'Remove the NASA FIRMS wildfire-hotspot overlay entirely (added in v131). The layer was withdrawn because it could not do the job it existed for: measured against the public NASA VIIRS feeds, 3.054 detections landed inside this app Greece bounding box over seven days and ZERO of them were in Crete, with 81% north of the 40th parallel and exactly one south of the 37th. That distribution is post-harvest agricultural burning in Thrace and Macedonia, not wildfires - so for a Cretan operation the layer was permanently empty, and everywhere else it was mostly noise. Drops the per-mission flag, the cache table and the stored MAP_KEY. Every step is guarded, so it is safe to re-run and safe on a fresh install, where v131 will have just created these objects from scratch.',
            'up' => function () {
                // Cache only - nothing here is worth keeping, and it holds a
                // foreign key to missions, so it goes before anything else.
                dbExecute("DROP TABLE IF EXISTS fire_hotspot_cache");

                // Same INFORMATION_SCHEMA pre-check idiom v131 itself had to
                // adopt: "DROP COLUMN IF EXISTS" is MariaDB-only and a hard
                // syntax error on real MySQL 8, which would stop the runner
                // and block every later migration behind it.
                $columnExists = dbFetchOne(
                    "SELECT COLUMN_NAME FROM INFORMATION_SCHEMA.COLUMNS
                     WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'missions' AND COLUMN_NAME = 'fires_overlay_enabled'"
                );
                if ($columnExists) {
                    dbExecute("ALTER TABLE missions DROP COLUMN fires_overlay_enabled");
                }

                // The NASA Earthdata MAP_KEY. Nothing reads it any more, and
                // leaving a credential in the database for a feature that no
                // longer exists is worse than losing it - a new one is free to
                // generate if this is ever brought back.
                dbExecute("DELETE FROM settings WHERE setting_key = 'nasa_firms_api_key'");
            },
        ],

        [
            'version'     => 150,
            'description' => 'Add volunteer_vitals - rescuer heart rate from a standard Bluetooth LE Heart Rate Service sensor (0x180D), feeding both the Action Room live badge and the post-mission report from the same rows. Deliberately not a Huawei integration: Huawei rates heart rate "In hours" on both its cloud and on-device APIs, and Wear Engine exposes no BPM at all, only high/low alerts and only to enterprise developers - so a vendor API could never have served the live half. Off by default (vitals_enabled), so an org that does not use it pays nothing.',
            'up' => function () {
                // recorded_at is DATETIME, not TIMESTAMP, on purpose: this is
                // the sample's own time (the client clock corrected by the
                // measured skew, see recordVolunteerVitals()), and a second
                // TIMESTAMP column in the same table invites MySQL's implicit
                // "first TIMESTAMP gets CURRENT_TIMESTAMP" behaviour to differ
                // between MySQL 8 and MariaDB depending on
                // explicit_defaults_for_timestamp. created_at stays TIMESTAMP
                // because it genuinely means "when the row was written".
                //
                // The unique key is what makes ingest idempotent: a client
                // that flushes the same offline buffer twice (lost response,
                // app restart mid-send) writes it once, so the report's curve
                // cannot be drawn twice from one retry.
                dbExecute("CREATE TABLE IF NOT EXISTS volunteer_vitals (
                    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                    user_id INT UNSIGNED NOT NULL,
                    shift_id INT UNSIGNED NOT NULL,
                    bpm SMALLINT UNSIGNED NOT NULL COMMENT 'Heart rate for this sampling window, beats per minute',
                    bpm_min SMALLINT UNSIGNED NULL COMMENT 'Lowest 1Hz reading inside the window, best-effort',
                    bpm_max SMALLINT UNSIGNED NULL COMMENT 'Highest 1Hz reading inside the window, best-effort',
                    source ENUM('ble','manual','simulated') NOT NULL DEFAULT 'ble',
                    device_name VARCHAR(64) NULL COMMENT 'Sensor name as advertised over BLE, for the tooltip',
                    recorded_at DATETIME NOT NULL COMMENT 'Sample time: client clock corrected by measured server skew',
                    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                    FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
                    FOREIGN KEY (shift_id) REFERENCES shifts(id) ON DELETE CASCADE,
                    UNIQUE KEY uk_vitals_sample (user_id, shift_id, recorded_at),
                    INDEX idx_vitals_shift_user (shift_id, user_id, id),
                    INDEX idx_vitals_recorded (recorded_at)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
            },
        ],

        [
            'version'     => 151,
            'description' => 'Add mission_ai_assessments - the stored expert assessment an admin generates on a finished mission report. One row per mission, replaced on regenerate: a report that rewrites itself on every view is useless as a record, because two people reading the same mission would read different words. payload holds the validated, PSEUDONYMISED assessment exactly as it came back (every person is MELOS-n); pseudonym_map is the server-side key that puts real names back at render time and never leaves this database. provider/model/prompt_version/digest_hash exist so an old assessment can be read knowing what produced it, and so a prompt change is visible as staleness rather than silently changing history. Nothing here ever feeds a score, an alert or a state change - it is stored beside the computed result, never instead of it.',
            'up' => function () {
                dbExecute("CREATE TABLE IF NOT EXISTS mission_ai_assessments (
                    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                    mission_id INT UNSIGNED NOT NULL,
                    payload JSON NOT NULL COMMENT 'Validated assessment, pseudonymised exactly as the provider returned it',
                    pseudonym_map JSON NULL COMMENT 'MELOS-n => real name. Server-side only; never sent anywhere',
                    provider VARCHAR(32) NOT NULL,
                    model VARCHAR(64) NOT NULL,
                    prompt_version SMALLINT UNSIGNED NOT NULL DEFAULT 1,
                    digest_hash CHAR(64) NULL COMMENT 'SHA-256 of the digest sent, so a re-run on unchanged data is recognisable',
                    dropped_claims SMALLINT UNSIGNED NOT NULL DEFAULT 0 COMMENT 'Findings deleted for citing evidence that did not resolve',
                    duration_ms INT UNSIGNED NULL,
                    tokens_prompt INT UNSIGNED NULL,
                    tokens_completion INT UNSIGNED NULL,
                    generated_by INT UNSIGNED NULL,
                    generated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                    FOREIGN KEY (mission_id) REFERENCES missions(id) ON DELETE CASCADE,
                    FOREIGN KEY (generated_by) REFERENCES users(id) ON DELETE SET NULL,
                    UNIQUE KEY uk_ai_assessment_mission (mission_id)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
            },
        ],

        [
            'version'     => 152,
            'description' => 'Add mission_team_ai_debriefs - the per-team, per-language one-page debrief handed to a participating team after an exercise, primarily foreign guest teams who cannot open the admin-only report pages at all. Deliberately its own table rather than a team_id column on mission_ai_assessments: that table is keyed UNIQUE on mission_id alone, and a nullable team_id would let MySQL store unlimited duplicate mission-wide rows (NULL never equals NULL in a unique index), quietly breaking the feature that already works. A real foreign key to mission_teams with ON DELETE CASCADE also means a deleted team cannot leave a debrief behind describing a crew that no longer exists. Payload shape differs from the mission-wide one too (no command section, no peer comparison), so the two are not the same record wearing a flag.',
            'up' => function () {
                dbExecute("CREATE TABLE IF NOT EXISTS mission_team_ai_debriefs (
                    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                    mission_id INT UNSIGNED NOT NULL,
                    team_id INT UNSIGNED NOT NULL,
                    lang CHAR(2) NOT NULL DEFAULT 'el' COMMENT 'Language the assessment was written in',
                    payload JSON NOT NULL COMMENT 'Validated debrief, pseudonymised exactly as the provider returned it',
                    pseudonym_map JSON NULL COMMENT 'MEMBER-n => real name. Server-side only; never sent anywhere',
                    provider VARCHAR(32) NOT NULL,
                    model VARCHAR(64) NOT NULL,
                    prompt_version SMALLINT UNSIGNED NOT NULL DEFAULT 1,
                    digest_hash CHAR(64) NULL,
                    dropped_claims SMALLINT UNSIGNED NOT NULL DEFAULT 0,
                    duration_ms INT UNSIGNED NULL,
                    tokens_prompt INT UNSIGNED NULL,
                    tokens_completion INT UNSIGNED NULL,
                    generated_by INT UNSIGNED NULL,
                    generated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                    FOREIGN KEY (mission_id) REFERENCES missions(id) ON DELETE CASCADE,
                    FOREIGN KEY (team_id) REFERENCES mission_teams(id) ON DELETE CASCADE,
                    FOREIGN KEY (generated_by) REFERENCES users(id) ON DELETE SET NULL,
                    UNIQUE KEY uk_team_debrief (mission_id, team_id, lang),
                    INDEX idx_team_debrief_team (team_id, lang)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
            },
        ],

        [
            'version'     => 153,
            'description' => 'Move the AI model and base URL from single shared settings to per-provider ones (ai_model_gemini, ai_base_url_deepseek, ...), matching how the API keys have always been stored. Required by automatic provider failover: with one shared ai_model, the moment Gemini returned 503 and the call moved to DeepSeek it would have asked DeepSeek for "gemini-3.6-flash" and failed instantly, for a reason that looks like a bug rather than a fallback. Copies the existing values onto whichever provider is currently selected so a working installation keeps working, and leaves the old keys in place rather than deleting them - they are two rows, and a rollback to the previous release should not lose an admin their model name.',
            'up' => function () {
                $provider = dbFetchValue("SELECT setting_value FROM settings WHERE setting_key = 'ai_provider'");
                if (!$provider) {
                    return; // never configured; per-provider defaults apply
                }
                foreach (['ai_model' => 'ai_model_', 'ai_base_url' => 'ai_base_url_'] as $old => $prefix) {
                    $value = dbFetchValue("SELECT setting_value FROM settings WHERE setting_key = ?", [$old]);
                    if ($value === null || trim((string) $value) === '') {
                        continue;
                    }
                    dbExecute(
                        "INSERT INTO settings (setting_key, setting_value, created_at, updated_at)
                         VALUES (?, ?, NOW(), NOW())
                         ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value), updated_at = NOW()",
                        [$prefix . $provider, $value]
                    );
                }
            },
        ],

        [
            'version'     => 154,
            'description' => 'Add ai_translation_cache - machine translations of report text, keyed by a hash of the PSEUDONYMISED source plus the target language. Pseudonymised is the load-bearing word: a sentence naming a volunteer is cached as the ΜΕΛΟΣ-n form, so the same sentence pattern from a different mission is a cache hit and no real name is ever stored in, or retrieved from, a translation row. Translating a report page costs one provider call the first time a language is used and nothing at all afterwards, across every mission, because labels and headings are identical everywhere. source_text is kept alongside the hash so a bad translation can be found and deleted by reading the table rather than by guessing at hashes.',
            'up' => function () {
                dbExecute("CREATE TABLE IF NOT EXISTS ai_translation_cache (
                    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                    source_hash CHAR(64) NOT NULL COMMENT 'SHA-256 of the pseudonymised source text',
                    lang VARCHAR(5) NOT NULL,
                    source_text TEXT NOT NULL COMMENT 'Pseudonymised source, kept so a bad row can be found by reading it',
                    translated_text TEXT NOT NULL,
                    provider VARCHAR(32) NULL,
                    model VARCHAR(64) NULL,
                    used_at TIMESTAMP NULL COMMENT 'Last time this row was served, for pruning',
                    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                    UNIQUE KEY uk_translation (source_hash, lang),
                    INDEX idx_translation_lang (lang, used_at)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
            },
        ],

        [
            'version'     => 155,
            'description' => 'Widen mission_orders.order_type ENUM to add speak (Voice Announcement — the coordinator types a line and the recipients\' own devices read it aloud through the browser speech engine, Microsoft voices on Windows). Stored as a real order rather than a chat message so it carries the same acknowledgement, audit trail and mission report line as every other thing command asks of the field: an announcement nobody confirms hearing is exactly the one worth knowing about. The spoken text lives in the existing task_text column — no new column, it is the same free-typed 500 characters a task order already stores.',
            'up' => function () {
                dbExecute("ALTER TABLE mission_orders MODIFY COLUMN order_type ENUM('location','photo','video','task','message','return_to_base','route','charge_phone','live','speak') NOT NULL");
            },
        ],

        [
            'version'     => 156,
            'description' => 'Add mission_assistant_checkpoints - one row per (mission, coordinator) holding the moment they last pressed "Το είδα" in the Action Room assistant. Read-state has to be per person, not per mission: two coordinators on the same operation have genuinely different answers to "what did I miss", and the same coordinator moving from laptop to phone has the same one, which is why this is a row here and not localStorage. Nothing in this table is ever an input to an alarm, a score or a state change - it only narrows which chat and media the panel calls new. A missing row means "never caught up" and the panel falls back to a 30-minute window rather than replaying the whole mission.',
            'up' => function () {
                dbExecute("CREATE TABLE IF NOT EXISTS mission_assistant_checkpoints (
                    mission_id INT UNSIGNED NOT NULL,
                    user_id INT UNSIGNED NOT NULL,
                    seen_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP COMMENT 'Last explicit press of «Το είδα» - NOT advanced by merely opening the panel',
                    PRIMARY KEY (mission_id, user_id),
                    FOREIGN KEY (mission_id) REFERENCES missions(id) ON DELETE CASCADE,
                    FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
            },
        ],

        [
            'version'     => 157,
            'description' => 'Add mission_voice_messages - the Action Room push-to-talk emergency channel: a volunteer holds one button, speaks, releases, and the clip lands in front of command staff with a siren. Its own table rather than a media_type on mission_photos, for three reasons that are all operational rather than tidy: an emergency call must never be filed into the field photo gallery where it would scroll away among 30 thumbnails; it needs an acknowledgement lifecycle of its own (acknowledged_at/by, exactly like an SOS alert or a shortage report) because the whole point is closing the loop back to the person who called; and it carries a duration plus a GPS fix that no photo row has a use for. Deliberately NOT coupled to mission_sos_alerts: a voice call does not put the volunteer into needs_help and does not open an SOS ticket somebody then has to resolve - the two are independent channels, so that SOS itself never depends on microphone permission being granted.',
            'up' => function () {
                dbExecute("CREATE TABLE IF NOT EXISTS mission_voice_messages (
                    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                    mission_id INT UNSIGNED NOT NULL,
                    user_id INT UNSIGNED NOT NULL,
                    pr_id INT UNSIGNED NULL COMMENT 'The shift participation this was sent during, when there is one',
                    team_id INT UNSIGNED NULL,
                    stored_name VARCHAR(255) NOT NULL,
                    mime_type VARCHAR(100) NOT NULL,
                    file_size INT UNSIGNED NOT NULL,
                    duration_ms INT UNSIGNED NULL COMMENT 'Measured on the device while recording; NULL when the browser would not report it',
                    lat DECIMAL(10,7) NULL,
                    lng DECIMAL(10,7) NULL,
                    acknowledged_at TIMESTAMP NULL,
                    acknowledged_by INT UNSIGNED NULL,
                    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                    FOREIGN KEY (mission_id) REFERENCES missions(id) ON DELETE CASCADE,
                    FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
                    FOREIGN KEY (pr_id) REFERENCES participation_requests(id) ON DELETE SET NULL,
                    FOREIGN KEY (team_id) REFERENCES mission_teams(id) ON DELETE SET NULL,
                    FOREIGN KEY (acknowledged_by) REFERENCES users(id) ON DELETE SET NULL,
                    INDEX idx_voice_mission (mission_id, acknowledged_at)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
            },
        ],

        [
            'version'     => 158,
            'description' => 'Add mission_action_room_participants - which of a mission\'s approved volunteers actually take part in the Action Room (GPS position + orders). Until now every approved participant was implicitly one, which is wrong for how these operations are really run: ten people go out as two teams of five, and one phone per team carries the position and receives the orders while the other four simply work. The other four were still asked for their GPS, still filled every recipient list the coordinator had to read through, and still produced "has gone quiet" advisories about a phone that was never meant to be reporting. Presence of a row means "takes part" - deliberately a row rather than a flag on mission_team_members, because it has to cover an approved volunteer who is on no team at all (and a mission where no teams were ever created), which that table cannot represent. New members start OUT (the team leader is ticked automatically on create, being the one who in practice carries the phone), so the backfill below is what keeps every mission that already exists - running or long closed - behaving exactly as it did: without it, every historical mission report would lose every participant it ever had.',
            'up' => function () {
                dbExecute("CREATE TABLE IF NOT EXISTS mission_action_room_participants (
                    mission_id INT UNSIGNED NOT NULL,
                    user_id INT UNSIGNED NOT NULL,
                    added_by INT UNSIGNED NULL COMMENT 'Who ticked GPS for them; NULL for the rows created by this backfill',
                    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                    PRIMARY KEY (mission_id, user_id),
                    FOREIGN KEY (mission_id) REFERENCES missions(id) ON DELETE CASCADE,
                    FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
                    FOREIGN KEY (added_by) REFERENCES users(id) ON DELETE SET NULL
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
                // Every (mission, volunteer) pair that is approved TODAY, so
                // nothing that already exists changes behaviour. INSERT IGNORE
                // rather than a NOT EXISTS guard: the primary key is the whole
                // pair, and the SELECT's DISTINCT can still yield the same pair
                // twice across two shifts of the same mission.
                dbExecute("INSERT IGNORE INTO mission_action_room_participants (mission_id, user_id, added_by)
                           SELECT DISTINCT s.mission_id, pr.volunteer_id, NULL
                             FROM participation_requests pr
                             JOIN shifts s ON s.id = pr.shift_id
                            WHERE pr.status = 'APPROVED'");
            },
        ],

        [
            'version'     => 159,
            'description' => 'Add `via` to volunteer_pings - whether a position came from the native Android background service or from a browser tab. Deliberately a NEW nullable column rather than a third value on `source`: every existing consumer branches on source = auto/manual (the trail filter, the reports that exclude auto, the activity feed, the "is moving" check), and widening that enum would change what all of them mean. The two paths are currently indistinguishable - mobile-ping-location.php and ping-location.php both write source=auto - which matters operationally, because a browser tab stops producing positions the moment the screen locks while the native service keeps going. A coordinator looking at a quiet pin cannot presently tell "they have stopped moving" from "their phone locked". NULL on every existing row and on anything that does not say, which reads as "not known" rather than being guessed either way.',
            'up' => function () {
                $exists = dbFetchOne(
                    "SELECT COLUMN_NAME FROM INFORMATION_SCHEMA.COLUMNS
                      WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'volunteer_pings' AND COLUMN_NAME = 'via'"
                );
                if (!$exists) {
                    dbExecute("ALTER TABLE volunteer_pings ADD COLUMN via ENUM('browser','native') NULL COMMENT 'Which client produced the fix; NULL = unknown (pre-v159 rows)' AFTER source");
                }
            },
        ],

        [
            'version'     => 160,
            'description' => 'Add last_gps_error / last_gps_error_at to mission_action_room_participants - why a volunteer stopped producing positions, so the command post can tell "they have stopped moving" from "their phone will never report again". The browser has always known this (the Geolocation API hands back a PositionError with a code) and always threw it away. Stored on this table rather than on volunteer_pings because it is the absence of a ping that it explains - there is no row to hang it on - and (mission_id, user_id) is already exactly the scope of the question. Cleared by recordVolunteerPing() the moment a fix does arrive, so it can never outlive the problem it describes.',
            'up' => function () {
                $cols = dbFetchAll(
                    "SELECT COLUMN_NAME FROM INFORMATION_SCHEMA.COLUMNS
                      WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'mission_action_room_participants'
                        AND COLUMN_NAME IN ('last_gps_error', 'last_gps_error_at')"
                );
                $have = array_column($cols, 'COLUMN_NAME');
                if (!in_array('last_gps_error', $have, true)) {
                    dbExecute("ALTER TABLE mission_action_room_participants
                               ADD COLUMN last_gps_error ENUM('denied','unavailable','timeout','unknown') NULL
                               COMMENT 'Last Geolocation API failure reported by this volunteer device; NULL = none outstanding'");
                }
                if (!in_array('last_gps_error_at', $have, true)) {
                    dbExecute("ALTER TABLE mission_action_room_participants
                               ADD COLUMN last_gps_error_at TIMESTAMP NULL
                               COMMENT 'When that failure was reported'");
                }
            },
        ],

        [
            'version'     => 161,
            'description' => "Widen mission_action_room_participants.last_gps_error with 'imprecise' and 'implausible' - the two reasons a position never arrives WITHOUT the device reporting any error. A phone set to Android's \"approximate location\" does not fail: it succeeds and returns a fix a kilometre wide, which the accuracy gate then refuses on every ping, so the volunteer's roster line simply went quiet and read exactly like somebody resting. 'implausible' is the speed gate's own refusal; it clears on the next accepted ping, so a one-off jump shows for at most a cadence and only a phone that keeps producing them stays flagged.",
            'up' => function () {
                // Widening an ENUM keeps every existing row: the stored
                // strings are unchanged and the four old values stay in the
                // same positions, so nothing has to be rewritten.
                dbExecute("ALTER TABLE mission_action_room_participants
                           MODIFY COLUMN last_gps_error
                           ENUM('denied','unavailable','timeout','imprecise','implausible','unknown') NULL
                           COMMENT 'Last reason this volunteer produced no position; NULL = none outstanding'");
            },
        ],

        [
            'version'     => 162,
            'description' => "GPS fix integrity. (1) Widen mission_action_room_participants.last_gps_error with 'mock' (the Android app reported a mock-provider fix, i.e. a fake-GPS app), 'location_off' (the phone's location switch is off) and 'power_save' (battery saver is cutting GPS with the screen off) - the three reasons the native app can now name instead of just going quiet. Appended after 'unknown' so the ALTER never has to renumber a stored value. (2) accuracy_m on mission_sos_alerts, mission_photos, mission_incidents and mission_voice_messages: each of these captured a position and threw away how good it was, so an SOS fixed to +/-300m from a Wi-Fi lookup read exactly like one fixed to +/-5m by GNSS. mission_route_waypoints.arrived_accuracy_m was the only one that kept it.",
            'up' => function () {
                dbExecute("ALTER TABLE mission_action_room_participants
                           MODIFY COLUMN last_gps_error
                           ENUM('denied','unavailable','timeout','imprecise','implausible','unknown','mock','location_off','power_save') NULL
                           COMMENT 'Last reason this volunteer produced no position; NULL = none outstanding'");
                foreach (['mission_sos_alerts', 'mission_photos', 'mission_incidents', 'mission_voice_messages'] as $table) {
                    $exists = dbFetchValue(
                        "SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS
                          WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = 'accuracy_m'",
                        [$table]
                    );
                    if (!$exists) {
                        dbExecute("ALTER TABLE `{$table}` ADD COLUMN accuracy_m DECIMAL(8,2) NULL
                                   COMMENT 'Device-reported uncertainty radius of the fix, metres; NULL = not reported'
                                   AFTER lng");
                    }
                }
            },
        ],

        [
            'version'     => 163,
            'description' => "Position estimation and GPS quality. volunteer_pings keeps what the device reported in raw_lat/raw_lng/raw_accuracy_m and its Doppler speed in speed_mps, while lat/lng/accuracy_meters now hold the filtered estimate (gpsFilterStep()) — so every consumer (map pin, nearest team, distances, ETA, assistant) gets the smoothed position without being changed, and the GPS quality report can still compare raw against estimate. Added at the END of the table, not AFTER a column, so the ALTER is instant on a large production table. Old rows keep raw_* NULL: their lat/lng were always raw. Plus volunteer_ping_refusals, a per-reason count of the fixes the server refused, which is never stored anywhere else because a refused fix is by definition not kept.",
            'up' => function () {
                $have = array_column(dbFetchAll(
                    "SELECT COLUMN_NAME FROM INFORMATION_SCHEMA.COLUMNS
                      WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'volunteer_pings'
                        AND COLUMN_NAME IN ('raw_lat', 'raw_lng', 'raw_accuracy_m', 'speed_mps')"
                ), 'COLUMN_NAME');
                $add = [
                    'raw_lat'        => "DECIMAL(10, 8) NULL COMMENT 'What the device reported; lat/lng hold the filtered estimate (v163). NULL = pre-v163 row, lat/lng are raw'",
                    'raw_lng'        => "DECIMAL(11, 8) NULL",
                    'raw_accuracy_m' => "DECIMAL(8, 2) NULL COMMENT 'Device-reported accuracy of raw_lat/raw_lng; accuracy_meters is the estimate''s'",
                    'speed_mps'      => "DECIMAL(6, 2) NULL COMMENT 'Device-reported (Doppler) speed, m/s; NULL = not reported'",
                ];
                foreach ($add as $col => $def) {
                    if (!in_array($col, $have, true)) {
                        dbExecute("ALTER TABLE volunteer_pings ADD COLUMN {$col} {$def}");
                    }
                }
                dbExecute("CREATE TABLE IF NOT EXISTS volunteer_ping_refusals (
                    mission_id INT UNSIGNED NOT NULL,
                    user_id INT UNSIGNED NOT NULL,
                    reason VARCHAR(20) NOT NULL,
                    refused_count INT UNSIGNED NOT NULL DEFAULT 0,
                    last_refused_at TIMESTAMP NULL,
                    PRIMARY KEY (mission_id, user_id, reason),
                    FOREIGN KEY (mission_id) REFERENCES missions(id) ON DELETE CASCADE,
                    FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
            },
        ],

        [
            'version'     => 164,
            'description' => "«Να με θυμάσαι» on the login page. One row per remembered device: the cookie carries selector:validator, the row keeps only a SHA-256 of the validator, so a leaked table cannot be replayed as a cookie. A table rather than the unused users.remember_token column, because a volunteer's phone and the station PC must each be remembered and each be forgotten on its own logout.",
            'up' => function () {
                dbExecute("CREATE TABLE IF NOT EXISTS user_remember_tokens (
                    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                    user_id INT UNSIGNED NOT NULL,
                    selector CHAR(24) NOT NULL COMMENT 'Public half of the cookie, used to find the row',
                    validator_hash CHAR(64) NOT NULL COMMENT 'SHA-256 of the secret half; the secret itself is never stored',
                    user_agent VARCHAR(255) NULL,
                    created_at TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP,
                    last_used_at TIMESTAMP NULL,
                    expires_at DATETIME NOT NULL,
                    UNIQUE KEY uk_remember_selector (selector),
                    INDEX idx_remember_user (user_id, expires_at),
                    FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
            },
        ],

        [
            'version'     => 165,
            'description' => "Dispatch points/areas get the depart → arrive → complete cycle sectors and routes already have («Ξεκινάω», «Έφτασα», «Ολοκληρώθηκε»). One row per dispatch per TEAM — scope_key 't<team_id>', or 'u<user_id>' for a volunteer with no team — because the first member to press moves the whole team on. «Ελήφθη» stays per person in mission_dispatch_receipts, and arrival is still also written to mission_dispatch_acks for whoever pressed it, which the activity log, the report and the assistant read.",
            'up' => function () {
                dbExecute("CREATE TABLE IF NOT EXISTS mission_dispatch_progress (
                    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                    dispatch_id INT UNSIGNED NOT NULL,
                    team_id INT UNSIGNED NULL COMMENT 'The team that moved; NULL for a volunteer with no team',
                    scope_key VARCHAR(20) NOT NULL COMMENT 't<team_id>, or u<user_id> for a volunteer with no team',
                    departed_at DATETIME NULL,
                    departed_by INT UNSIGNED NULL,
                    arrived_at DATETIME NULL,
                    arrived_by INT UNSIGNED NULL,
                    completed_at DATETIME NULL,
                    completed_by INT UNSIGNED NULL,
                    UNIQUE KEY uk_dispatch_progress_scope (dispatch_id, scope_key),
                    FOREIGN KEY (dispatch_id) REFERENCES mission_dispatch_points(id) ON DELETE CASCADE,
                    FOREIGN KEY (team_id) REFERENCES mission_teams(id) ON DELETE SET NULL,
                    FOREIGN KEY (departed_by) REFERENCES users(id) ON DELETE SET NULL,
                    FOREIGN KEY (arrived_by) REFERENCES users(id) ON DELETE SET NULL,
                    FOREIGN KEY (completed_by) REFERENCES users(id) ON DELETE SET NULL
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
            },
        ],

        [
            'version'     => 166,
            'description' => "Mass-casualty triage («Μαζικό Συμβάν»). mission_mci is the per-mission switch plus the casualty collection point and green area; mission_mci_log keeps every switch/point change for the timeline. mission_triage_victims is one row per casualty, identified by the phone's own uuid, by the physical triage card number once one is attached (unique per mission: the same card is the same person), and by a phone-made T<user>-<n> code when there is no card. mission_triage_assessments keeps every START/JumpSTART answer set, so a re-triage is a new row and the victim's category is always the latest by FIELD time, never by arrival order. mission_triage_bulk counts walking wounded sent to the green area without tagging each; mission_triage_status_log records every move to the collection point or away in a vehicle.",
            'up' => function () {
                dbExecute("CREATE TABLE IF NOT EXISTS mission_mci (
                    mission_id INT UNSIGNED NOT NULL PRIMARY KEY,
                    is_active TINYINT(1) NOT NULL DEFAULT 0,
                    activated_at DATETIME NULL,
                    activated_by INT UNSIGNED NULL,
                    deactivated_at DATETIME NULL,
                    deactivated_by INT UNSIGNED NULL,
                    ccp_lat DECIMAL(10,7) NULL COMMENT 'Casualty collection point',
                    ccp_lng DECIMAL(10,7) NULL,
                    green_lat DECIMAL(10,7) NULL COMMENT 'Where the walking wounded are sent',
                    green_lng DECIMAL(10,7) NULL,
                    updated_at TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                    FOREIGN KEY (mission_id) REFERENCES missions(id) ON DELETE CASCADE,
                    FOREIGN KEY (activated_by) REFERENCES users(id) ON DELETE SET NULL,
                    FOREIGN KEY (deactivated_by) REFERENCES users(id) ON DELETE SET NULL
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
                dbExecute("CREATE TABLE IF NOT EXISTS mission_mci_log (
                    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                    mission_id INT UNSIGNED NOT NULL,
                    action ENUM('activated','deactivated','ccp_set','green_set') NOT NULL,
                    user_id INT UNSIGNED NULL,
                    lat DECIMAL(10,7) NULL,
                    lng DECIMAL(10,7) NULL,
                    created_at TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP,
                    INDEX idx_mci_log_mission (mission_id, created_at),
                    FOREIGN KEY (mission_id) REFERENCES missions(id) ON DELETE CASCADE,
                    FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE SET NULL
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
                dbExecute("CREATE TABLE IF NOT EXISTS mission_triage_victims (
                    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                    mission_id INT UNSIGNED NOT NULL,
                    victim_uuid VARCHAR(64) NOT NULL COMMENT 'Made by the phone, so an offline triage has an identity before the server sees it',
                    card_no VARCHAR(30) NULL COMMENT 'Physical triage card, normalised; the same card is the same person',
                    fallback_code VARCHAR(20) NOT NULL COMMENT 'T<user>-<n>, made by the phone when there is no card',
                    category ENUM('red','yellow','green','black') NOT NULL COMMENT 'Latest assessment by field time',
                    reason VARCHAR(40) NULL,
                    age_group ENUM('adult','child') NOT NULL DEFAULT 'adult',
                    lat DECIMAL(10,7) NULL,
                    lng DECIMAL(10,7) NULL,
                    accuracy_m DECIMAL(8,2) NULL,
                    status ENUM('on_scene','at_ccp','transported') NOT NULL DEFAULT 'on_scene',
                    status_at DATETIME NULL,
                    status_by INT UNSIGNED NULL,
                    transport_vehicle VARCHAR(100) NULL,
                    transport_destination VARCHAR(255) NULL,
                    patient_name VARCHAR(255) NULL,
                    estimated_age VARCHAR(50) NULL,
                    gender ENUM('male','female','unknown') NULL,
                    phone VARCHAR(30) NULL,
                    notes TEXT NULL COMMENT 'Command staff only',
                    created_by INT UNSIGNED NULL,
                    team_id INT UNSIGNED NULL,
                    first_assessed_at DATETIME NOT NULL,
                    last_assessed_at DATETIME NOT NULL,
                    created_at TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP,
                    UNIQUE KEY uk_triage_victim_uuid (mission_id, victim_uuid),
                    UNIQUE KEY uk_triage_card (mission_id, card_no),
                    UNIQUE KEY uk_triage_fallback (mission_id, fallback_code),
                    INDEX idx_triage_board (mission_id, status, category),
                    FOREIGN KEY (mission_id) REFERENCES missions(id) ON DELETE CASCADE,
                    FOREIGN KEY (status_by) REFERENCES users(id) ON DELETE SET NULL,
                    FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE SET NULL,
                    FOREIGN KEY (team_id) REFERENCES mission_teams(id) ON DELETE SET NULL
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
                dbExecute("CREATE TABLE IF NOT EXISTS mission_triage_assessments (
                    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                    victim_id INT UNSIGNED NOT NULL,
                    mission_id INT UNSIGNED NOT NULL,
                    assessment_uuid VARCHAR(64) NOT NULL COMMENT 'Made by the phone; an offline replay of the same assessment is recognised and ignored',
                    category ENUM('red','yellow','green','black') NOT NULL,
                    reason VARCHAR(40) NULL,
                    protocol ENUM('start','jumpstart','direct') NOT NULL,
                    answers VARCHAR(255) NULL COMMENT 'JSON of the yes/no answers on the route taken; NULL for a direct choice',
                    previous_category ENUM('red','yellow','green','black') NULL COMMENT 'NULL = first triage of this casualty',
                    assessed_by INT UNSIGNED NULL,
                    team_id INT UNSIGNED NULL,
                    lat DECIMAL(10,7) NULL,
                    lng DECIMAL(10,7) NULL,
                    accuracy_m DECIMAL(8,2) NULL,
                    assessed_at DATETIME NOT NULL COMMENT 'Field time',
                    reported_at DATETIME NULL COMMENT 'The phone''s own claim, kept even when not trusted',
                    created_at TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP,
                    UNIQUE KEY uk_triage_assessment_uuid (mission_id, assessment_uuid),
                    INDEX idx_triage_assessment_victim (victim_id, assessed_at),
                    FOREIGN KEY (victim_id) REFERENCES mission_triage_victims(id) ON DELETE CASCADE,
                    FOREIGN KEY (mission_id) REFERENCES missions(id) ON DELETE CASCADE,
                    FOREIGN KEY (assessed_by) REFERENCES users(id) ON DELETE SET NULL,
                    FOREIGN KEY (team_id) REFERENCES mission_teams(id) ON DELETE SET NULL
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
                dbExecute("CREATE TABLE IF NOT EXISTS mission_triage_bulk (
                    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                    mission_id INT UNSIGNED NOT NULL,
                    client_uuid VARCHAR(64) NOT NULL,
                    walking_count SMALLINT UNSIGNED NOT NULL,
                    reported_by INT UNSIGNED NULL,
                    team_id INT UNSIGNED NULL,
                    lat DECIMAL(10,7) NULL,
                    lng DECIMAL(10,7) NULL,
                    accuracy_m DECIMAL(8,2) NULL,
                    reported_at DATETIME NOT NULL,
                    created_at TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP,
                    UNIQUE KEY uk_triage_bulk_uuid (mission_id, client_uuid),
                    FOREIGN KEY (mission_id) REFERENCES missions(id) ON DELETE CASCADE,
                    FOREIGN KEY (reported_by) REFERENCES users(id) ON DELETE SET NULL,
                    FOREIGN KEY (team_id) REFERENCES mission_teams(id) ON DELETE SET NULL
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
                dbExecute("CREATE TABLE IF NOT EXISTS mission_triage_status_log (
                    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                    victim_id INT UNSIGNED NOT NULL,
                    mission_id INT UNSIGNED NOT NULL,
                    status ENUM('on_scene','at_ccp','transported') NOT NULL,
                    vehicle VARCHAR(100) NULL,
                    destination VARCHAR(255) NULL,
                    user_id INT UNSIGNED NULL,
                    created_at TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP,
                    INDEX idx_triage_status_mission (mission_id, created_at),
                    FOREIGN KEY (victim_id) REFERENCES mission_triage_victims(id) ON DELETE CASCADE,
                    FOREIGN KEY (mission_id) REFERENCES missions(id) ON DELETE CASCADE,
                    FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE SET NULL
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
            },
        ],

        [
            'version'     => 167,
            'description' => "Widen mission_action_room_participants.last_gps_error with 'stopped_by_user': the volunteer pressed «Διακοπή GPS» on the Android app's notification (v3.330.0), so the command post's roster says why their position stopped instead of reading like somebody resting. Appended last so no stored value is renumbered.",
            'up' => function () {
                dbExecute("ALTER TABLE mission_action_room_participants
                           MODIFY COLUMN last_gps_error
                           ENUM('denied','unavailable','timeout','imprecise','implausible','unknown','mock','location_off','power_save','stopped_by_user') NULL
                           COMMENT 'Last reason this volunteer produced no position; NULL = none outstanding'");
            },
        ],

        [
            'version'     => 168,
            'description' => "Add mission_arrival_prompts: one row per person per target (a dispatch point/area, or a route point) they were asked «Έφτασες;» about, because a GPS fix put them there (v3.333.0). The unique key is what makes it ask once; the fix that triggered it is kept, and is the position an «Έφτασα» pressed on the phone's notification reports.",
            'up' => function () {
                dbExecute("CREATE TABLE IF NOT EXISTS mission_arrival_prompts (
                    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                    mission_id INT UNSIGNED NOT NULL,
                    user_id INT UNSIGNED NOT NULL,
                    target_kind ENUM('dispatch','waypoint') NOT NULL,
                    target_id INT UNSIGNED NOT NULL,
                    lat DECIMAL(10,7) NOT NULL,
                    lng DECIMAL(10,7) NOT NULL,
                    accuracy_m DECIMAL(8,2) NULL,
                    distance_m INT UNSIGNED NULL,
                    created_at TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP,
                    UNIQUE KEY uk_arrival_prompt (target_kind, target_id, user_id),
                    INDEX idx_arrival_prompt_mission (mission_id),
                    FOREIGN KEY (mission_id) REFERENCES missions(id) ON DELETE CASCADE,
                    FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
            },
        ],

        [
            'version'     => 169,
            'description' => "Add mission_order_declines: «Δεν μπορώ» on an order (v3.334.0) — a task/photo/video/location/live order (per person), or a dispatch, route or sector (per team), handed back to command with a reason. One row per declaration, kept after it is withdrawn or overtaken; `active` is 1 while it stands and NULL after, and because NULLs never collide in a unique key, (target, scope, active) allows exactly one standing decline per scope and any number of closed ones — which is also what makes «first member to press answers for the team» a single INSERT IGNORE.",
            'up' => function () {
                dbExecute("CREATE TABLE IF NOT EXISTS mission_order_declines (
                    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                    mission_id INT UNSIGNED NOT NULL,
                    target_kind ENUM('order','dispatch','route','sector') NOT NULL,
                    target_id INT UNSIGNED NOT NULL,
                    scope_key VARCHAR(20) NOT NULL COMMENT 'u<user> for a person, t<team> for a team, all for a whole route',
                    team_id INT UNSIGNED NULL,
                    reason ENUM('unsafe','no_access','busy','injury','other') NOT NULL,
                    note VARCHAR(500) NULL,
                    declined_by INT UNSIGNED NULL,
                    declined_at DATETIME NOT NULL,
                    active TINYINT(1) NULL DEFAULT 1 COMMENT '1 while it stands, NULL once resolved',
                    resolved_at DATETIME NULL,
                    resolved_by INT UNSIGNED NULL,
                    resolution ENUM('withdrawn','progress','reassigned') NULL,
                    UNIQUE KEY uk_order_decline_active (target_kind, target_id, scope_key, active),
                    INDEX idx_order_decline_mission (mission_id, active),
                    FOREIGN KEY (mission_id) REFERENCES missions(id) ON DELETE CASCADE,
                    FOREIGN KEY (team_id) REFERENCES mission_teams(id) ON DELETE SET NULL,
                    FOREIGN KEY (declined_by) REFERENCES users(id) ON DELETE SET NULL,
                    FOREIGN KEY (resolved_by) REFERENCES users(id) ON DELETE SET NULL
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
            },
        ],

        [
            'version'     => 170,
            'description' => "What the GPS receiver saw for each fix from the Android app (v3.337.0, VopsGnssMonitor): gnss_used = satellites used in the fix, gnss_cn0 = mean signal strength (C/N0, dB-Hz) of the four strongest of them, gnss_dual = 1 when a second frequency (L5/E5a/B2a) was among them. A fix only says ±N m; these say why — a phone in a pocket or under a roof, a weak receiver, or Android handing over a Wi-Fi/cell position with no satellite at all (gnss_used = 0). NULL = not reported (browsers, older apps, receiver not running). Added at the END of the table so the ALTER stays instant on a large production table.",
            'up' => function () {
                $have = array_column(dbFetchAll(
                    "SELECT COLUMN_NAME FROM INFORMATION_SCHEMA.COLUMNS
                      WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'volunteer_pings'
                        AND COLUMN_NAME IN ('gnss_used', 'gnss_cn0', 'gnss_dual')"
                ), 'COLUMN_NAME');
                $add = [
                    'gnss_used' => "TINYINT UNSIGNED NULL COMMENT 'Satellites used in the fix (Android app); NULL = not reported'",
                    'gnss_cn0'  => "DECIMAL(4, 1) NULL COMMENT 'Mean C/N0 (dB-Hz) of the 4 strongest satellites used'",
                    'gnss_dual' => "TINYINT(1) NULL COMMENT '1 = a second frequency (L5/E5a/B2a) was used'",
                ];
                foreach ($add as $col => $def) {
                    if (!in_array($col, $have, true)) {
                        dbExecute("ALTER TABLE volunteer_pings ADD COLUMN {$col} {$def}");
                    }
                }
            },
        ],

        [
            'version'     => 171,
            'description' => "Add volunteer_ping_refusal_log: one row per fix the server refused (v3.338.0) — when it was taken, why, where, how accurate the phone said it was, and for an impossible jump the speed it implied. volunteer_ping_refusals only COUNTS refusals per reason, so a gap in somebody's trail could not be told apart from a phone that sent nothing: on the 27/09/2026 walk into the Almyros gorge, 14 minutes of movement left no position and nothing on record could say whether the 20 m accuracy limit had thrown the fixes away or the phone never sent them. Also stores when this log began (setting gps_refusal_log_since), so the GPS quality report never reads «nothing was refused» into a gap from before anything was being logged. fix_at is DATETIME, not TIMESTAMP: an older MariaDB without explicit_defaults_for_timestamp would give a NOT NULL TIMESTAMP an ON UPDATE clause.",
            'up' => function () {
                dbExecute("CREATE TABLE IF NOT EXISTS volunteer_ping_refusal_log (
                    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                    mission_id INT UNSIGNED NOT NULL,
                    user_id INT UNSIGNED NOT NULL,
                    reason VARCHAR(20) NOT NULL,
                    via ENUM('browser','native') NULL,
                    lat DECIMAL(10, 8) NULL,
                    lng DECIMAL(11, 8) NULL,
                    accuracy_m DECIMAL(8, 2) NULL COMMENT 'Device-reported accuracy of the refused fix',
                    speed_mps DECIMAL(6, 2) NULL COMMENT 'Device-reported (Doppler) speed, m/s',
                    implied_kmh DECIMAL(8, 1) NULL COMMENT 'Speed the jump implied (implausible only)',
                    gnss_used TINYINT UNSIGNED NULL,
                    gnss_cn0 DECIMAL(4, 1) NULL,
                    fix_at DATETIME NOT NULL COMMENT 'When the fix was TAKEN, like volunteer_pings.created_at',
                    created_at TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP,
                    INDEX idx_refusal_log_mission_user (mission_id, user_id, fix_at),
                    FOREIGN KEY (mission_id) REFERENCES missions(id) ON DELETE CASCADE,
                    FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
                dbExecute(
                    "INSERT IGNORE INTO settings (setting_key, setting_value) VALUES ('gps_refusal_log_since', ?)",
                    [date('Y-m-d H:i:s')]
                );
            },
        ],

        [
            'version'     => 172,
            'description' => "Add mission_dispatch_points.incident_id: the casualty a dispatch was sent to (v3.344.0). Before this an incident was a record and nothing more — command could declare one from the live map's right-click menu, but sending a team to it was a separate dispatch that knew nothing about it: the team did not know it was going to a casualty, and the incident card did not know anyone was on the way. With the link the team's order carries the casualty's name and phone, the incident card shows every team sent and how far along it is, and the team is told when command closes the incident. NULL = an ordinary dispatch. ON DELETE SET NULL, though incidents are only ever deleted with their mission.",
            'up' => function () {
                $haveColumn = (bool) dbFetchValue(
                    "SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS
                      WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'mission_dispatch_points' AND COLUMN_NAME = 'incident_id'"
                );
                if (!$haveColumn) {
                    dbExecute("ALTER TABLE mission_dispatch_points
                               ADD COLUMN incident_id INT UNSIGNED NULL COMMENT 'The incident this dispatch was sent to; NULL = an ordinary dispatch',
                               ADD INDEX idx_dispatch_incident (incident_id)");
                }
                // Its own statement: MariaDB will not take ADD COLUMN and a
                // foreign key on that same column in one ALTER.
                $haveKey = (bool) dbFetchValue(
                    "SELECT COUNT(*) FROM INFORMATION_SCHEMA.KEY_COLUMN_USAGE
                      WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'mission_dispatch_points'
                        AND COLUMN_NAME = 'incident_id' AND REFERENCED_TABLE_NAME = 'mission_incidents'"
                );
                if (!$haveKey) {
                    dbExecute("ALTER TABLE mission_dispatch_points
                               ADD CONSTRAINT fk_dispatch_incident FOREIGN KEY (incident_id) REFERENCES mission_incidents(id) ON DELETE SET NULL");
                }
            },
        ],

        [
            'version'     => 173,
            'description' => "Add mission_place_cache: the prefecture (Περιφερειακή Ενότητα) a mission's map pin is in, as OpenStreetMap names it (v3.345.0). The clock strip at the top of every page now reads «Δευτέρα 28/09/2026 - 00:14:05 Ηράκλειο» — the place where the mission is, not «Ώρα Αθήνας», which named the time zone. Looked up once per pin (lat/lng are the pin it was looked up for, so moving the pin looks it up again); county NULL = no answer, retried after an hour. looked_up_at is DATETIME, not TIMESTAMP, so no MariaDB gives it an ON UPDATE clause. Pages about no one mission name the prefecture picked in Settings (setting clock_default_place, empty until an admin picks one).",
            'up' => function () {
                dbExecute("CREATE TABLE IF NOT EXISTS mission_place_cache (
                    mission_id INT UNSIGNED NOT NULL PRIMARY KEY,
                    lat DECIMAL(10, 8) NOT NULL COMMENT 'The pin this was looked up for',
                    lng DECIMAL(11, 8) NOT NULL,
                    county VARCHAR(150) NULL COMMENT 'OSM name, e.g. Περιφερειακή Ενότητα Ηρακλείου; NULL = no answer',
                    county_en VARCHAR(150) NULL,
                    looked_up_at DATETIME NOT NULL,
                    FOREIGN KEY (mission_id) REFERENCES missions(id) ON DELETE CASCADE
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
            },
        ],

        [
            'version'     => 174,
            'description' => "Add the mission's command post («Συντονιστικό») on the live map (v3.346.0). mission_command_posts is where it is now — one row per mission, placed by command and moved whenever the command post itself moves (it is often a vehicle), with an optional note on how to find it; the row is deleted when command takes it off the map. mission_command_post_log keeps every placement, move (with how far), note change and removal for the activity timelines. Both use DATETIME, not TIMESTAMP, so no MariaDB adds an ON UPDATE clause. Also registers the notification code mission_command_post (every participant is told when it is set up or moves 50 m or more).",
            'up' => function () {
                dbExecute("CREATE TABLE IF NOT EXISTS mission_command_posts (
                    mission_id INT UNSIGNED NOT NULL PRIMARY KEY,
                    lat DECIMAL(10, 8) NOT NULL,
                    lng DECIMAL(11, 8) NOT NULL,
                    note VARCHAR(255) NULL COMMENT 'How to find it on the spot, e.g. which vehicle',
                    last_action ENUM('set','moved') NOT NULL DEFAULT 'set' COMMENT 'How it got to where it is now',
                    placed_at DATETIME NOT NULL COMMENT 'When it got to where it is now',
                    placed_by INT UNSIGNED NULL,
                    FOREIGN KEY (mission_id) REFERENCES missions(id) ON DELETE CASCADE,
                    FOREIGN KEY (placed_by) REFERENCES users(id) ON DELETE SET NULL
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
                dbExecute("CREATE TABLE IF NOT EXISTS mission_command_post_log (
                    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                    mission_id INT UNSIGNED NOT NULL,
                    action ENUM('set','moved','note','cleared') NOT NULL,
                    lat DECIMAL(10, 8) NULL,
                    lng DECIMAL(11, 8) NULL,
                    moved_m INT UNSIGNED NULL COMMENT 'How far a move took it',
                    note VARCHAR(255) NULL,
                    user_id INT UNSIGNED NULL,
                    created_at DATETIME NOT NULL,
                    INDEX idx_cp_log_mission (mission_id, created_at),
                    FOREIGN KEY (mission_id) REFERENCES missions(id) ON DELETE CASCADE,
                    FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE SET NULL
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
                $ns = dbFetchOne("SELECT id FROM notification_settings WHERE code = 'mission_command_post'");
                if (!$ns) {
                    dbInsert(
                        "INSERT INTO notification_settings (code, name, description, email_enabled, email_template_id)
                         VALUES (?, ?, ?, 1, NULL)",
                        [
                            'mission_command_post',
                            'Συντονιστικό Action Room',
                            'Το Συντονιστικό της αποστολής στήθηκε ή μετακινήθηκε σε νέο σημείο (μόνο push/εντός εφαρμογής, όχι email)',
                        ]
                    );
                }
            },
        ],

        [
            'version'     => 175,
            'description' => "Let the Συντονιστικό follow a device (v3.347.0). mission_command_posts.follow_user_id: the Action Room participant whose GPS it follows — a phone or tablet in the command vehicle — NULL = a fixed point. fix_at is the time of the last fix it took; anchor_* the spot everybody was last told about; cand_* a spot the device has stood still at since cand_since, which becomes the new announced spot once it has stayed there long enough (a vehicle driving past, or waiting at a junction, is not the command post moving). mission_command_post_log gains 'follow'/'unfollow' (appended last, so no stored value is renumbered), via (hand = moved by command, follow = arrived with the device) and followed_user_id. Separate ALTERs: MariaDB will not take ADD COLUMN and a foreign key on that same column in one statement.",
            'up' => function () {
                $haveColumn = fn(string $table, string $column) => (bool) dbFetchValue(
                    "SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?",
                    [$table, $column]
                );
                if (!$haveColumn('mission_command_posts', 'follow_user_id')) {
                    dbExecute("ALTER TABLE mission_command_posts
                               ADD COLUMN follow_user_id INT UNSIGNED NULL COMMENT 'Follows this participant''s GPS; NULL = a fixed point',
                               ADD COLUMN fix_at DATETIME NULL COMMENT 'Time of the last fix taken from that device',
                               ADD COLUMN anchor_lat DECIMAL(10, 8) NULL COMMENT 'Where everybody was last told it is',
                               ADD COLUMN anchor_lng DECIMAL(11, 8) NULL,
                               ADD COLUMN cand_lat DECIMAL(10, 8) NULL COMMENT 'Where the device has stood still since cand_since',
                               ADD COLUMN cand_lng DECIMAL(11, 8) NULL,
                               ADD COLUMN cand_since DATETIME NULL,
                               ADD INDEX idx_cp_follow_user (follow_user_id)");
                }
                $haveKey = (bool) dbFetchValue(
                    "SELECT COUNT(*) FROM INFORMATION_SCHEMA.KEY_COLUMN_USAGE
                      WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'mission_command_posts'
                        AND COLUMN_NAME = 'follow_user_id' AND REFERENCED_TABLE_NAME = 'users'"
                );
                if (!$haveKey) {
                    dbExecute("ALTER TABLE mission_command_posts
                               ADD CONSTRAINT fk_cp_follow_user FOREIGN KEY (follow_user_id) REFERENCES users(id) ON DELETE SET NULL");
                }
                dbExecute("ALTER TABLE mission_command_post_log
                           MODIFY COLUMN action ENUM('set','moved','note','cleared','follow','unfollow') NOT NULL");
                if (!$haveColumn('mission_command_post_log', 'via')) {
                    dbExecute("ALTER TABLE mission_command_post_log
                               ADD COLUMN via ENUM('hand','follow') NULL COMMENT 'A move: by command, or arrived with the followed device',
                               ADD COLUMN followed_user_id INT UNSIGNED NULL COMMENT 'follow/unfollow, and a move with the device: whose device'");
                }
                $haveLogKey = (bool) dbFetchValue(
                    "SELECT COUNT(*) FROM INFORMATION_SCHEMA.KEY_COLUMN_USAGE
                      WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'mission_command_post_log'
                        AND COLUMN_NAME = 'followed_user_id' AND REFERENCED_TABLE_NAME = 'users'"
                );
                if (!$haveLogKey) {
                    dbExecute("ALTER TABLE mission_command_post_log
                               ADD CONSTRAINT fk_cp_log_followed FOREIGN KEY (followed_user_id) REFERENCES users(id) ON DELETE SET NULL");
                }
            },
        ],

        [
            'version'     => 176,
            'description' => "«Δεν μπορώ» at a route point and command's «Ξεκλείδωμα» (v3.350.0). mission_route_progress gains cant_at/cant_by/cant_reason/cant_note — the team cannot send the photo, video or note the point asks for (unsafe | device | not_allowed | other, other with a note), first press answers for the team — and unlocked_at/unlocked_by: command let them on, and the point closed as completed without what was missing. Team state like the rest of the row. Separate ALTERs for the foreign keys: MariaDB will not take ADD COLUMN and a foreign key on that same column in one statement.",
            'up' => function () {
                $haveColumn = fn(string $column) => (bool) dbFetchValue(
                    "SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'mission_route_progress' AND COLUMN_NAME = ?",
                    [$column]
                );
                if (!$haveColumn('cant_at')) {
                    dbExecute("ALTER TABLE mission_route_progress
                               ADD COLUMN cant_at TIMESTAMP NULL DEFAULT NULL COMMENT '«Δεν μπορώ»: the team cannot send what the point asks for',
                               ADD COLUMN cant_by INT UNSIGNED NULL,
                               ADD COLUMN cant_reason ENUM('unsafe','device','not_allowed','other') NULL,
                               ADD COLUMN cant_note VARCHAR(500) NULL,
                               ADD COLUMN unlocked_at TIMESTAMP NULL DEFAULT NULL COMMENT '«Ξεκλείδωμα»: command closed the point without what was missing',
                               ADD COLUMN unlocked_by INT UNSIGNED NULL");
                }
                foreach (['cant_by' => 'fk_route_progress_cant_by', 'unlocked_by' => 'fk_route_progress_unlocked_by'] as $column => $name) {
                    $haveKey = (bool) dbFetchValue(
                        "SELECT COUNT(*) FROM INFORMATION_SCHEMA.KEY_COLUMN_USAGE
                          WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'mission_route_progress'
                            AND COLUMN_NAME = ? AND REFERENCED_TABLE_NAME = 'users'",
                        [$column]
                    );
                    if (!$haveKey) {
                        dbExecute("ALTER TABLE mission_route_progress
                                   ADD CONSTRAINT $name FOREIGN KEY ($column) REFERENCES users(id) ON DELETE SET NULL");
                    }
                }
            },
        ],

        [
            'version'     => 177,
            'description' => "OpenStreetMap layer on the Action Room map (v3.352.0). osm_feature_cache: what the Overpass API answered for one 0.05° tile of the map and one group of features (points | paths | tracks | cliffs), kept as the compact JSON the page draws. Global, not per mission: the same hillside serves every mission that looks at it. Rows are refreshed after 30 days and an old row is still served when Overpass is down.",
            'up' => function () {
                dbExecute("CREATE TABLE IF NOT EXISTS osm_feature_cache (
                    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                    tile_key VARCHAR(24) NOT NULL COMMENT 'Tile of 0.05 degrees: row_column, e.g. 703_474',
                    layer_group VARCHAR(16) NOT NULL COMMENT 'points | paths | tracks | cliffs',
                    payload MEDIUMTEXT NOT NULL COMMENT 'Compact JSON list of features, see includes/osm.php',
                    element_count INT UNSIGNED NOT NULL DEFAULT 0,
                    fetched_at DATETIME NOT NULL,
                    UNIQUE KEY uk_osm_tile_group (tile_key, layer_group),
                    INDEX idx_osm_fetched (fetched_at)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
            },
        ],

        [
            'version'     => 178,
            'description' => "How a team moves (v3.357.0): mission_teams.transport = foot | motorbike | car, default foot. Chooses the team's icon on the live map, the speed a position may imply before it is refused as a glitch, and whether distances and arrival times are measured on foot or by road.",
            'up' => function () {
                $has = dbFetchValue(
                    "SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS
                     WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'mission_teams' AND COLUMN_NAME = 'transport'"
                );
                if (!$has) {
                    dbExecute("ALTER TABLE mission_teams
                        ADD COLUMN transport ENUM('foot','motorbike','car') NOT NULL DEFAULT 'foot'
                        COMMENT 'How the team moves: foot, motorbike or car' AFTER color");
                }
                // The arrival-time cache has to know which way it was worked
                // out: a team switched from car to foot must not keep the
                // driving time it was given a minute ago.
                $hasMode = dbFetchValue(
                    "SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS
                     WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'dispatch_eta_cache' AND COLUMN_NAME = 'mode'"
                );
                if (!$hasMode) {
                    dbExecute("ALTER TABLE dispatch_eta_cache
                        MODIFY COLUMN source ENUM('osrm','google','straight_line') NOT NULL,
                        ADD COLUMN mode ENUM('foot','vehicle') NOT NULL DEFAULT 'vehicle' AFTER source");
                }
            },
        ],

        [
            'version'     => 179,
            'description' => 'Additive performance indexes from the 2026-10-02 database audit: volunteer_pings (shift_id, user_id) and (shift_id, source, created_at), participation_requests (volunteer_id, attended), users (is_team_captain). The Action Room poll, the history page and the leaderboard stop scanning pings and users.',
            'up' => function () {
                // Only one request may build the indexes. Without this, a second
                // page load that arrives while ALTER TABLE is running queues on
                // the table's metadata lock and holds its database connection
                // the whole time (reproduced: 13 s) - against a low
                // max_user_connections that is how a deploy during a live
                // mission becomes an outage. The loser fails fast; it retries
                // after the usual cooldown and by then finds the version raised.
                $lockName = 'vo_migration_179_' . dbFetchValue("SELECT DATABASE()");
                if ((int) dbFetchValue("SELECT GET_LOCK(?, 0)", [$lockName]) !== 1) {
                    throw new RuntimeException('v179 is already being applied by another request');
                }
                try {
                    // Same add-if-absent helper as v37: INFORMATION_SCHEMA check,
                    // then a plain ALTER TABLE ... ADD INDEX (no IF NOT EXISTS,
                    // which MySQL 8 does not have). Online on both engines.
                    $addIndex = function (string $table, string $indexName, string $columns) {
                        $tblExists = dbFetchOne(
                            "SELECT TABLE_NAME FROM INFORMATION_SCHEMA.TABLES
                             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?",
                            [$table]
                        );
                        if (!$tblExists) return;
                        $exists = dbFetchOne(
                            "SELECT INDEX_NAME FROM INFORMATION_SCHEMA.STATISTICS
                             WHERE TABLE_SCHEMA = DATABASE()
                               AND TABLE_NAME   = ?
                               AND INDEX_NAME   = ?",
                            [$table, $indexName]
                        );
                        if (!$exists) {
                            dbExecute("ALTER TABLE `{$table}` ADD INDEX `{$indexName}` ({$columns})");
                        }
                    };

                    // Latest ping per volunteer in a mission: GROUP BY shift_id, user_id
                    // is answered by a loose index scan bounded by THIS mission's volunteers.
                    $addIndex('volunteer_pings', 'idx_pings_shift_user', 'shift_id, user_id');
                    // History page / manual-ping counts: WHERE shift_id IN (..) AND source = ..
                    $addIndex('volunteer_pings', 'idx_pings_shift_source_time', 'shift_id, source, created_at');
                    // leaderboard: attended count per volunteer, index-only
                    $addIndex('participation_requests', 'idx_pr_vol_attended', 'volunteer_id, attended');
                    // teamCaptains() runs on every Action Room poll
                    if (dbColumnExists('users', 'is_team_captain')) {
                        $addIndex('users', 'idx_users_team_captain', 'is_team_captain');
                    }
                } finally {
                    dbFetchValue("SELECT RELEASE_LOCK(?)", [$lockName]);
                }
            },
        ],

        [
            'version'     => 180,
            'description' => 'Add mission_map_points: reference points command imports for one mission (pasted list or CSV) and shows as pins on the Action Room map, each with an altitude, how to get there (foot / vehicle / both) and a note (v3.361.0).',
            'up' => function () {
                dbExecute("CREATE TABLE IF NOT EXISTS mission_map_points (
                    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                    mission_id INT UNSIGNED NOT NULL,
                    name VARCHAR(120) NOT NULL,
                    lat DECIMAL(10, 8) NOT NULL,
                    lng DECIMAL(11, 8) NOT NULL,
                    elevation_m SMALLINT NULL COMMENT 'Altitude in metres',
                    access ENUM('foot','vehicle','both') NULL COMMENT 'How to get there',
                    note TEXT NULL,
                    created_by INT UNSIGNED NULL,
                    created_at DATETIME NOT NULL,
                    updated_by INT UNSIGNED NULL,
                    updated_at DATETIME NULL,
                    INDEX idx_map_points_mission (mission_id),
                    FOREIGN KEY (mission_id) REFERENCES missions(id) ON DELETE CASCADE,
                    FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE SET NULL,
                    FOREIGN KEY (updated_by) REFERENCES users(id) ON DELETE SET NULL
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
            },
        ],

        [
            'version'     => 181,
            'description' => 'Map points can be assigned to a team (v3.364.0): mission_dispatch_points.map_point_id links a dispatch to the imported point it was made from (ON DELETE SET NULL, so removing a point leaves the order standing), and mission_dispatch_progress.completed_note is the note a team leaves when it completes one.',
            'up' => function () {
                if (!dbColumnExists('mission_dispatch_points', 'map_point_id')) {
                    dbExecute("ALTER TABLE mission_dispatch_points ADD COLUMN map_point_id INT UNSIGNED NULL AFTER incident_id");
                    dbExecute("ALTER TABLE mission_dispatch_points ADD INDEX idx_dispatch_map_point (map_point_id)");
                }
                // The foreign key on its own statement: MariaDB refuses to add a
                // column and a key on it in one ALTER (errno 1823).
                $fk = dbFetchOne(
                    "SELECT CONSTRAINT_NAME FROM INFORMATION_SCHEMA.TABLE_CONSTRAINTS
                     WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'mission_dispatch_points'
                       AND CONSTRAINT_NAME = 'fk_dispatch_map_point'"
                );
                if (!$fk) {
                    dbExecute("ALTER TABLE mission_dispatch_points ADD CONSTRAINT fk_dispatch_map_point
                               FOREIGN KEY (map_point_id) REFERENCES mission_map_points(id) ON DELETE SET NULL");
                }
                if (!dbColumnExists('mission_dispatch_progress', 'completed_note')) {
                    dbExecute("ALTER TABLE mission_dispatch_progress ADD COLUMN completed_note VARCHAR(500) NULL AFTER completed_by");
                }
            },
        ],

        [
            'version'     => 182,
            'description' => 'Log a withdrawn dispatch (v3.364.1): mission_dispatch_withdrawals keeps what was sent, to which team, by whom and when, and who took it back and when. Deleting a dispatch removed its rows, and with them its "sent" line in the activity timeline, so a withdrawal left no trace at all.',
            'up' => function () {
                dbExecute("CREATE TABLE IF NOT EXISTS mission_dispatch_withdrawals (
                    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                    mission_id INT UNSIGNED NOT NULL,
                    dispatch_type ENUM('point','polygon') NOT NULL,
                    label VARCHAR(255) NULL,
                    team_id INT UNSIGNED NULL,
                    sent_at DATETIME NOT NULL,
                    sent_by INT UNSIGNED NULL,
                    withdrawn_at DATETIME NOT NULL,
                    withdrawn_by INT UNSIGNED NULL,
                    INDEX idx_dispatch_withdrawn_mission (mission_id, withdrawn_at),
                    FOREIGN KEY (mission_id) REFERENCES missions(id) ON DELETE CASCADE,
                    FOREIGN KEY (team_id) REFERENCES mission_teams(id) ON DELETE SET NULL,
                    FOREIGN KEY (sent_by) REFERENCES users(id) ON DELETE SET NULL,
                    FOREIGN KEY (withdrawn_by) REFERENCES users(id) ON DELETE SET NULL
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
            },
        ],

        [
            'version'     => 183,
            'description' => 'The road routes joining a mission\'s map points are shared (v3.365.0): mission_map_point_routes holds the one route command drew for the mission, so every participant sees it, not only the person who asked for it.',
            'up' => function () {
                dbExecute("CREATE TABLE IF NOT EXISTS mission_map_point_routes (
                    mission_id INT UNSIGNED NOT NULL PRIMARY KEY,
                    mode ENUM('foot','vehicle') NOT NULL,
                    filter_kind VARCHAR(10) NOT NULL DEFAULT 'all',
                    total_points INT UNSIGNED NOT NULL DEFAULT 0,
                    used_points INT UNSIGNED NOT NULL DEFAULT 0,
                    meters INT UNSIGNED NOT NULL DEFAULT 0,
                    minutes INT UNSIGNED NOT NULL DEFAULT 0,
                    unrouted INT UNSIGNED NOT NULL DEFAULT 0,
                    legs MEDIUMTEXT NOT NULL COMMENT 'JSON: from_id, to_id, meters, minutes, points[] per leg',
                    created_by INT UNSIGNED NULL,
                    created_at DATETIME NOT NULL,
                    FOREIGN KEY (mission_id) REFERENCES missions(id) ON DELETE CASCADE,
                    FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE SET NULL
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
            },
        ],

        [
            'version'     => 184,
            'description' => 'Command can switch the shared road route between map points off and on for everybody without drawing (and paying for) it again (v3.365.1): mission_map_point_routes.active.',
            'up' => function () {
                if (!dbColumnExists('mission_map_point_routes', 'active')) {
                    dbExecute("ALTER TABLE mission_map_point_routes ADD COLUMN active TINYINT(1) NOT NULL DEFAULT 1 AFTER unrouted");
                }
            },
        ],

        [
            'version'     => 185,
            'description' => 'Mission videos are deleted 30 days after the mission closes (v3.368.0): mission_photos.file_purged_at records when the video FILE was removed. The row, its poster frame and its note stay, so the archive can say a video existed, who took it and when.',
            'up' => function () {
                if (!dbColumnExists('mission_photos', 'file_purged_at')) {
                    dbExecute("ALTER TABLE mission_photos ADD COLUMN file_purged_at TIMESTAMP NULL DEFAULT NULL COMMENT 'When the media file was removed by the retention sweep; NULL = the file is still there'");
                }
            },
        ],

        [
            'version'     => 186,
            'description' => 'Secondary triage at the collection point (v3.372.0): mission_triage_assessments.protocol also accepts \'secondary\' (vitals scored with the T-RTS, stored in the answers column).',
            'up' => function () {
                dbExecute("ALTER TABLE mission_triage_assessments MODIFY COLUMN protocol ENUM('start','jumpstart','direct','secondary') NOT NULL");
            },
        ],

        [
            'version'     => 187,
            'description' => 'Size-up of a Μαζικό Συμβάν (v3.375.0): mission_mci.sizeup holds command\'s first read of the scene as JSON (hazards, access, estimated casualties, resources needed, whether the ambulance service knows), with who wrote it and when; mission_mci_log can record the edit.',
            'up' => function () {
                if (!dbColumnExists('mission_mci', 'sizeup')) {
                    dbExecute("ALTER TABLE mission_mci
                        ADD COLUMN sizeup TEXT NULL COMMENT 'JSON: hazards, access, casualties_estimate, resources, ekab_notified (+ notes)' AFTER green_lng,
                        ADD COLUMN sizeup_at DATETIME NULL AFTER sizeup,
                        ADD COLUMN sizeup_by INT UNSIGNED NULL AFTER sizeup_at,
                        ADD CONSTRAINT fk_mci_sizeup_by FOREIGN KEY (sizeup_by) REFERENCES users(id) ON DELETE SET NULL");
                }
                dbExecute("ALTER TABLE mission_mci_log MODIFY COLUMN action ENUM('activated','deactivated','ccp_set','green_set','sizeup') NOT NULL");
            },
        ],

        [
            'version'     => 188,
            'description' => 'The command-only «expectant» (grey) flag on a casualty (v3.377.0): mission_triage_victims.expectant_at / expectant_by / expectant_reason say that command declared this casualty not expected to survive with the resources available, and why. It is a flag, not a fifth colour, so the START/JumpSTART results and their fixtures are untouched. mission_triage_expectant_log keeps every declaration and every undoing, with who and why.',
            'up' => function () {
                if (!dbColumnExists('mission_triage_victims', 'expectant_at')) {
                    dbExecute("ALTER TABLE mission_triage_victims
                        ADD COLUMN expectant_at DATETIME NULL AFTER status_by,
                        ADD COLUMN expectant_by INT UNSIGNED NULL AFTER expectant_at,
                        ADD COLUMN expectant_reason VARCHAR(255) NULL AFTER expectant_by,
                        ADD CONSTRAINT fk_triage_victim_expectant_by FOREIGN KEY (expectant_by) REFERENCES users(id) ON DELETE SET NULL");
                }
                dbExecute("CREATE TABLE IF NOT EXISTS mission_triage_expectant_log (
                    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                    victim_id INT UNSIGNED NOT NULL,
                    mission_id INT UNSIGNED NOT NULL,
                    action ENUM('set','cleared') NOT NULL,
                    reason VARCHAR(255) NULL,
                    user_id INT UNSIGNED NULL,
                    created_at TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP,
                    INDEX idx_triage_expectant_mission (mission_id, created_at),
                    FOREIGN KEY (victim_id) REFERENCES mission_triage_victims(id) ON DELETE CASCADE,
                    FOREIGN KEY (mission_id) REFERENCES missions(id) ON DELETE CASCADE,
                    FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE SET NULL
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
            },
        ],

        [
            'version'     => 189,
            'description' => "Add mission_arrival_dwell (v3.381.0): the wait before an arrival is recorded by the GPS alone. One row per person per target (a dispatch point/area, or a route point) while they have been standing at it: when the first good fix there was, when the latest was, and how many. checkArrivalPrompts() records the arrival only on a second good fix a few seconds after the first with no fix away from the place in between, so a car going past at 30 m is never an arrival. Rows are deleted when the person leaves, when the arrival is recorded, and with the mission.",
            'up' => function () {
                dbExecute("CREATE TABLE IF NOT EXISTS mission_arrival_dwell (
                    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                    mission_id INT UNSIGNED NOT NULL,
                    user_id INT UNSIGNED NOT NULL,
                    target_kind ENUM('dispatch','waypoint') NOT NULL,
                    target_id INT UNSIGNED NOT NULL,
                    first_hit_at DATETIME NOT NULL,
                    last_hit_at DATETIME NOT NULL,
                    hits SMALLINT UNSIGNED NOT NULL DEFAULT 1,
                    UNIQUE KEY uk_arrival_dwell (target_kind, target_id, user_id),
                    INDEX idx_arrival_dwell_user (mission_id, user_id),
                    FOREIGN KEY (mission_id) REFERENCES missions(id) ON DELETE CASCADE,
                    FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
            },
        ],

        [
            'version'     => 190,
            'description' => "Widen mission_arrival_dwell.target_kind with 'sector' (v3.382.0): a team inside its search sector is moved from en_route to in_progress («Έφτασα — Έναρξη Έρευνας») by the GPS, and the wait for the second good fix is kept per sector like it is per dispatch point and route point. Appended last so no stored value is renumbered.",
            'up' => function () {
                dbExecute("ALTER TABLE mission_arrival_dwell MODIFY COLUMN target_kind ENUM('dispatch','waypoint','sector') NOT NULL");
            },
        ],

        [
            'version'     => 191,
            'description' => "Add mission_sector_exit_watch (v3.391.0): one row per person per sector their team is searching, holding whether they are 'near' it (armed: within 100 m of it, inside or just outside) or have already been 'warned' for walking more than 100 m out of it without pressing «Ολοκλήρωση Τομέα». stint_at is the sector's status_updated_at when the row was written, so a sector resumed after a recheck starts with a clean slate. The UPDATE near -> warned is what decides who is told, so two fixes landing together cannot both notify.",
            'up' => function () {
                dbExecute("CREATE TABLE IF NOT EXISTS mission_sector_exit_watch (
                    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                    sector_id INT UNSIGNED NOT NULL,
                    user_id INT UNSIGNED NOT NULL,
                    stint_at DATETIME NOT NULL,
                    state ENUM('near','warned') NOT NULL,
                    updated_at DATETIME NOT NULL,
                    UNIQUE KEY uk_sector_exit_watch (sector_id, user_id),
                    FOREIGN KEY (sector_id) REFERENCES mission_search_sectors(id) ON DELETE CASCADE,
                    FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
            },
        ],

        [
            'version'     => 192,
            'description' => "Add mission_search_areas.terrain (v3.402.0): the kind of ground a search area lies on ('rural' open country, 'mountain' rough or densely vegetated ground, 'urban' streets and buildings). The Verified Coverage percentage depends on it: how far a searcher can see, how much a vague GPS fix is worth and how far apart two fixes may be before the straight line between them is no longer believed all change with the ground. NULL = not chosen: a sector with registered buildings counts as urban, anything else as open country, which is exactly what every sector was measured as before. Sectors have no column of their own; they inherit their area's.",
            'up' => function () {
                if (!dbColumnExists('mission_search_areas', 'terrain')) {
                    dbExecute("ALTER TABLE mission_search_areas ADD COLUMN terrain ENUM('rural','mountain','urban') NULL DEFAULT NULL AFTER ring_index");
                }
            },
        ],

        [
            'version'     => 193,
            'description' => "Add mission_incidents.outcome_note (v3.408.0): an optional free-text comment command writes when it closes an incident, the twin of mission_shortage_reports.outcome_note. The reporter is told it with the outcome and keeps it in their list of reports in the Action Room.",
            'up' => function () {
                if (!dbColumnExists('mission_incidents', 'outcome_note')) {
                    dbExecute("ALTER TABLE mission_incidents ADD COLUMN outcome_note TEXT NULL AFTER outcome_location");
                }
            },
        ],

        [
            'version'     => 194,
            'description' => "Widen mission_incidents.outcome with 'walked_away' (v3.409.1): «Αποχώρησε περιπατητικός», a casualty who was seen to and then left on foot. Appended last so no stored value is renumbered.",
            'up' => function () {
                dbExecute("ALTER TABLE mission_incidents MODIFY COLUMN outcome ENUM('stayed_on_site','transported','declined','deceased','walked_away') NULL");
            },
        ],

        [
            'version'     => 195,
            'description' => "Add mission_restricted_areas.kind (v3.417.0): what a drawn zone is - 'danger' (every zone so far), 'cliff' (an exposed ledge or steep drop, «Αποκρημνος γκρεμός») or 'forbidden'. All three still raise the same breach alarm; the kind is what the AR view, the map popup and the list say about the zone.",
            'up' => function () {
                if (!dbColumnExists('mission_restricted_areas', 'kind')) {
                    dbExecute("ALTER TABLE mission_restricted_areas ADD COLUMN kind ENUM('danger','cliff','forbidden') NOT NULL DEFAULT 'danger' AFTER label");
                }
            },
        ],

        [
            'version'     => 196,
            'description' => "Add mission_restricted_areas.shape (v3.419.0): 'polygon' (every zone so far) or 'line', an open line along an edge such as a cliff. A line has no inside, so a person within RESTRICTED_LINE_BREACH_M (10 m) of it raises the same breach alarm a polygon does; geo keeps the same [[lat,lng],...] list.",
            'up' => function () {
                if (!dbColumnExists('mission_restricted_areas', 'shape')) {
                    dbExecute("ALTER TABLE mission_restricted_areas ADD COLUMN shape ENUM('polygon','line') NOT NULL DEFAULT 'polygon' AFTER kind");
                }
            },
        ],

        [
            'version'     => 197,
            'description' => "Add mission_photos.client_uuid (v3.423.0): an id the phone makes for each photo/video before it is sent. A file kept on the phone while there is no signal is sent again later, and a reply that never arrived can mean the server already has it - a second upload with the same id is answered with the first row instead of storing it twice. NULL for everything uploaded before; the unique key ignores NULLs.",
            'up' => function () {
                // information_schema, not dbColumnExists(): that helper caches its
                // answer for the whole PHP process, and a stale "no" turns a
                // re-run of this migration into "Duplicate column name".
                $hasColumn = (int) dbFetchValue(
                    "SELECT COUNT(*) FROM information_schema.COLUMNS
                     WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'mission_photos' AND COLUMN_NAME = 'client_uuid'"
                );
                if ($hasColumn === 0) {
                    dbExecute("ALTER TABLE mission_photos ADD COLUMN client_uuid VARCHAR(64) NULL AFTER poi_note");
                }
                $hasKey = (int) dbFetchValue(
                    "SELECT COUNT(*) FROM information_schema.STATISTICS
                     WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'mission_photos' AND INDEX_NAME = 'uk_photo_client_uuid'"
                );
                if ($hasKey === 0) {
                    dbExecute("ALTER TABLE mission_photos ADD UNIQUE KEY uk_photo_client_uuid (mission_id, user_id, client_uuid)");
                }
            },
        ],

        [
            'version'     => 198,
            'description' => "Add mission_chat_messages.client_uuid (v3.424.0): an id the phone makes for each chat message before it is sent. A message written with no signal waits on the phone and is sent again later, and a send whose reply never arrived may already be stored - a second send with the same id is answered with the first row instead of posting the message twice. NULL for every earlier message; the unique key ignores NULLs.",
            'up' => function () {
                // information_schema, not dbColumnExists(): see migration 197.
                $hasColumn = (int) dbFetchValue(
                    "SELECT COUNT(*) FROM information_schema.COLUMNS
                     WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'mission_chat_messages' AND COLUMN_NAME = 'client_uuid'"
                );
                if ($hasColumn === 0) {
                    dbExecute("ALTER TABLE mission_chat_messages ADD COLUMN client_uuid VARCHAR(64) NULL AFTER message");
                }
                $hasKey = (int) dbFetchValue(
                    "SELECT COUNT(*) FROM information_schema.STATISTICS
                     WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'mission_chat_messages' AND INDEX_NAME = 'uk_chat_client_uuid'"
                );
                if ($hasKey === 0) {
                    dbExecute("ALTER TABLE mission_chat_messages ADD UNIQUE KEY uk_chat_client_uuid (mission_id, user_id, client_uuid)");
                }
            },
        ],

        [
            'version'     => 199,
            'description' => "Barometer floor (v3.426.0): volunteer_pressure keeps every air-pressure reading the Android app sends, on its own and not on volunteer_pings - indoors a fix is refused or stops altogether, and that is exactly when the floor is wanted. volunteer_floor_baselines holds the ground-level reading command sets for a person (hpa0 = that phone's own pressure at ground level, optionally with a reference phone left outside to cancel the weather). mobile_api_tokens.has_barometer says whether the phone has the sensor at all (NULL = never reported, 0 = no sensor).",
            'up' => function () {
                dbExecute("CREATE TABLE IF NOT EXISTS volunteer_pressure (
                    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                    mission_id INT UNSIGNED NOT NULL,
                    user_id INT UNSIGNED NOT NULL,
                    hpa DECIMAL(6,2) NOT NULL COMMENT 'Air pressure in hPa, as that phone measured it',
                    created_at DATETIME NOT NULL COMMENT 'When the reading was TAKEN, like volunteer_pings.created_at',
                    INDEX idx_pressure_mission_user (mission_id, user_id, id),
                    FOREIGN KEY (mission_id) REFERENCES missions(id) ON DELETE CASCADE,
                    FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

                dbExecute("CREATE TABLE IF NOT EXISTS volunteer_floor_baselines (
                    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                    mission_id INT UNSIGNED NOT NULL,
                    user_id INT UNSIGNED NOT NULL,
                    hpa0 DECIMAL(6,2) NOT NULL COMMENT 'This phone''s own pressure at ground level',
                    ref_user_id INT UNSIGNED NULL COMMENT 'A phone left outside, to cancel the weather',
                    ref_hpa0 DECIMAL(6,2) NULL COMMENT 'The reference phone''s pressure at the same moment',
                    set_by INT UNSIGNED NOT NULL,
                    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                    INDEX idx_floor_baseline_mission_user (mission_id, user_id, id),
                    FOREIGN KEY (mission_id) REFERENCES missions(id) ON DELETE CASCADE,
                    FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

                // information_schema, not dbColumnExists(): see migration 197.
                $hasColumn = (int) dbFetchValue(
                    "SELECT COUNT(*) FROM information_schema.COLUMNS
                     WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'mobile_api_tokens' AND COLUMN_NAME = 'has_barometer'"
                );
                if ($hasColumn === 0) {
                    dbExecute("ALTER TABLE mobile_api_tokens ADD COLUMN has_barometer TINYINT NULL DEFAULT NULL AFTER device_label");
                }
            },
        ],

        [
            'version'     => 200,
            'description' => "LoRa gateway (v3.427.0): mesh_nodes binds a Meshtastic node number to the person carrying it, mesh_packets remembers every position packet the command post's gateway has forwarded (the dedupe key is the node and its packet id - the same packet reaches the gateway twice when two nodes repeat it - and it carries no coordinates, only who was heard and how well), and volunteer_pings.via gets 'mesh' for a position that arrived over the radio.",
            'up' => function () {
                dbExecute("CREATE TABLE IF NOT EXISTS mesh_nodes (
                    node_num INT UNSIGNED NOT NULL PRIMARY KEY COMMENT 'Meshtastic node number, 32 bits (shown as !570dee8c)',
                    user_id INT UNSIGNED NOT NULL COMMENT 'Whoever carries the node: its positions are theirs',
                    label VARCHAR(60) NULL,
                    created_by INT UNSIGNED NOT NULL,
                    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                    INDEX idx_mesh_nodes_user (user_id),
                    FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

                dbExecute("CREATE TABLE IF NOT EXISTS mesh_packets (
                    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                    node_num INT UNSIGNED NOT NULL,
                    packet_id INT UNSIGNED NOT NULL COMMENT 'The sender''s packet id; with node_num it names one transmission',
                    mission_id INT UNSIGNED NULL,
                    snr DECIMAL(5,2) NULL,
                    rssi SMALLINT NULL,
                    hops TINYINT UNSIGNED NULL,
                    outcome VARCHAR(16) NOT NULL DEFAULT '' COMMENT 'recorded, unbound, blurred, refused...',
                    heard_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                    UNIQUE KEY uk_mesh_packet (node_num, packet_id),
                    INDEX idx_mesh_packets_node (node_num, id),
                    INDEX idx_mesh_packets_heard (heard_at)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

                // information_schema, not dbColumnExists(): see migration 197.
                $viaType = (string) dbFetchValue(
                    "SELECT COLUMN_TYPE FROM information_schema.COLUMNS
                     WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'volunteer_pings' AND COLUMN_NAME = 'via'"
                );
                if ($viaType !== '' && strpos($viaType, "'mesh'") === false) {
                    dbExecute("ALTER TABLE volunteer_pings MODIFY COLUMN via ENUM('browser','native','mesh') NULL COMMENT 'Which client produced the fix; NULL = unknown (pre-v159 rows); mesh = over the LoRa radio via the command post gateway'");
                }
            },
        ],

        [
            'version'     => 201,
            'description' => "Team destination arcs (v3.437.0): team_arc_state keeps, for the one place each team is currently being sent (a dispatch point or area, a sector, the next waypoint of a route), how far away it was when the arc first appeared (so the dial can say how much of the way is done) and the last road/walking time worked out for it (so the 5-second poll does not ask a routing service every time; between asks the time is scaled by the distance still to go). One row per team, replaced when the team gets a new target.",
            'up' => function () {
                dbExecute("CREATE TABLE IF NOT EXISTS team_arc_state (
                    team_id INT UNSIGNED NOT NULL PRIMARY KEY,
                    target_kind VARCHAR(12) NOT NULL COMMENT 'dispatch | sector | route',
                    target_id INT UNSIGNED NOT NULL,
                    first_distance_m INT UNSIGNED NOT NULL COMMENT 'Straight-line metres when the arc first appeared for this target',
                    minutes SMALLINT UNSIGNED NULL COMMENT 'Last routed or estimated time',
                    source VARCHAR(16) NULL COMMENT 'osrm | google | straight_line',
                    mode VARCHAR(8) NULL COMMENT 'foot | vehicle',
                    eta_distance_m INT UNSIGNED NULL COMMENT 'Straight-line metres at the moment minutes was worked out',
                    eta_at INT UNSIGNED NULL COMMENT 'Unix time minutes was worked out',
                    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                    FOREIGN KEY (team_id) REFERENCES mission_teams(id) ON DELETE CASCADE
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
            },
        ],

        [
            'version'     => 202,
            'description' => "Foot or vehicle chosen per order, and the routed distance kept beside the routed time (v3.438.0): mission_dispatch_points, mission_search_sectors and mission_routes get travel_mode ('foot' | 'vehicle', NULL = whatever the team's own transport says, which is every order made before this); dispatch_eta_cache.route_m and team_arc_state.route_m hold the metres of the routed path, team_arc_state.ping_ts the fix the figure was worked out from (the router is not asked again while the team has not moved).",
            'up' => function () {
                $columns = [
                    ['mission_dispatch_points', 'travel_mode', "ENUM('foot','vehicle') NULL DEFAULT NULL COMMENT 'How the team was told to go; NULL = its own transport'"],
                    ['mission_search_sectors',  'travel_mode', "ENUM('foot','vehicle') NULL DEFAULT NULL COMMENT 'How the team was told to go; NULL = its own transport'"],
                    ['mission_routes',          'travel_mode', "ENUM('foot','vehicle') NULL DEFAULT NULL COMMENT 'How the team was told to go; NULL = its own transport'"],
                    ['dispatch_eta_cache',      'route_m',     "INT UNSIGNED NULL DEFAULT NULL COMMENT 'Metres of the routed path (not the straight line)'"],
                    ['team_arc_state',          'route_m',     "INT UNSIGNED NULL DEFAULT NULL COMMENT 'Metres of the routed path when minutes was worked out'"],
                    ['team_arc_state',          'ping_ts',     "INT UNSIGNED NULL DEFAULT NULL COMMENT 'Unix time of the team fix minutes was worked out from'"],
                ];
                foreach ($columns as [$table, $column, $definition]) {
                    // information_schema, not dbColumnExists(): see migration 197.
                    $has = (int) dbFetchValue(
                        "SELECT COUNT(*) FROM information_schema.COLUMNS
                         WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?",
                        [$table, $column]
                    );
                    if ($has === 0) {
                        dbExecute("ALTER TABLE `$table` ADD COLUMN `$column` $definition");
                    }
                }
            },
        ],

        [
            'version'     => 203,
            'description' => "Scenario (v3.452.0): orders written down before an exercise starts and sent, phase by phase, by a manual press of play. mission_scenario_phases is the list of phases of one mission (played_at / played_by = who pressed play and when; NULL = not sent yet); mission_scenario_items holds each staged order as JSON exactly as the order window would send it (payload), with sent_at / sent_ref_id (the live dispatch it became) / last_error once play has been pressed. Their own tables on purpose, not a flag on mission_dispatch_points: every reader of the live orders (the poll, the reports, the assistant, the team board, the statistics) would otherwise have to remember to skip a staged row, and one miss would show the plan to the field. Nothing here is read by any of them.",
            'up' => function () {
                dbExecute("CREATE TABLE IF NOT EXISTS mission_scenario_phases (
                    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                    mission_id INT UNSIGNED NOT NULL,
                    seq SMALLINT UNSIGNED NOT NULL DEFAULT 1 COMMENT 'Position in the scenario; the number shown is the position, so a deleted phase leaves no gap',
                    title VARCHAR(120) NULL COMMENT 'Optional name; NULL = just Phase n',
                    played_at DATETIME NULL COMMENT 'When play was pressed; NULL = still only a plan',
                    played_by INT UNSIGNED NULL,
                    created_by INT UNSIGNED NOT NULL,
                    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                    INDEX idx_scenario_phase_mission (mission_id, seq),
                    FOREIGN KEY (mission_id) REFERENCES missions(id) ON DELETE CASCADE,
                    FOREIGN KEY (played_by) REFERENCES users(id) ON DELETE SET NULL,
                    FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE CASCADE
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
                dbExecute("CREATE TABLE IF NOT EXISTS mission_scenario_items (
                    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                    phase_id INT UNSIGNED NOT NULL,
                    mission_id INT UNSIGNED NOT NULL,
                    seq SMALLINT UNSIGNED NOT NULL DEFAULT 1,
                    kind ENUM('dispatch') NOT NULL DEFAULT 'dispatch' COMMENT 'What kind of order; more kinds come with later steps',
                    payload TEXT NOT NULL COMMENT 'JSON: audience (team|all), team_id, type, geo, label, travel_mode',
                    sent_at DATETIME NULL COMMENT 'When it went out as a live order',
                    sent_ref_id INT UNSIGNED NULL COMMENT 'The live order it became (mission_dispatch_points.id); no foreign key, the plan outlives the order',
                    last_error VARCHAR(255) NULL COMMENT 'Why the last attempt to send it failed',
                    created_by INT UNSIGNED NOT NULL,
                    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                    INDEX idx_scenario_item_phase (phase_id, seq),
                    INDEX idx_scenario_item_mission (mission_id),
                    FOREIGN KEY (phase_id) REFERENCES mission_scenario_phases(id) ON DELETE CASCADE,
                    FOREIGN KEY (mission_id) REFERENCES missions(id) ON DELETE CASCADE,
                    FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE CASCADE
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
            },
        ],

        [
            'version'     => 204,
            'description' => "Scenario team slots (v3.453.0): mission_scenario_slots holds the names a scenario gives to teams that may not exist yet («Ομάδα Α»), each with the real team it stands for once command has said which (team_id, NULL = none yet; the team being deleted sets it back to NULL), and mission_scenario_items gets slot_id so a slot cannot be deleted from under an order that goes to it. An order to a slot is sent to that team and to nobody else: a slot with no team is never read as every team.",
            'up' => function () {
                dbExecute("CREATE TABLE IF NOT EXISTS mission_scenario_slots (
                    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                    mission_id INT UNSIGNED NOT NULL,
                    label VARCHAR(80) NOT NULL,
                    team_id INT UNSIGNED NULL COMMENT 'The team this slot stands for; NULL = none chosen yet',
                    created_by INT UNSIGNED NOT NULL,
                    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                    UNIQUE KEY uq_scenario_slot_label (mission_id, label),
                    FOREIGN KEY (mission_id) REFERENCES missions(id) ON DELETE CASCADE,
                    FOREIGN KEY (team_id) REFERENCES mission_teams(id) ON DELETE SET NULL,
                    FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE CASCADE
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
                // information_schema, not dbColumnExists(): see migration 197.
                $has = (int) dbFetchValue(
                    "SELECT COUNT(*) FROM information_schema.COLUMNS
                     WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'mission_scenario_items' AND COLUMN_NAME = 'slot_id'"
                );
                if ($has === 0) {
                    dbExecute("ALTER TABLE mission_scenario_items
                        ADD COLUMN slot_id INT UNSIGNED NULL COMMENT 'The slot the order goes to, if it goes to one' AFTER payload,
                        ADD INDEX idx_scenario_item_slot (slot_id)");
                }
            },
        ],

        [
            'version'     => 205,
            'description' => "Scenario sectors (v3.454.0): a staged order can now be a search sector as well as a point or an area - mission_scenario_items.kind grows from ENUM('dispatch') to ENUM('dispatch','sector'). A sector's payload names the search area it is cut from, its label and polygon, and the team or slot it goes to (never every team: a sector has no such audience). Re-running it changes nothing.",
            'up' => function () {
                dbExecute("ALTER TABLE mission_scenario_items
                    MODIFY COLUMN kind ENUM('dispatch','sector') NOT NULL DEFAULT 'dispatch' COMMENT 'What kind of order: dispatch = a point or an area (sent as a mission_dispatch_points row), sector = a search sector (sent as a mission_search_sectors row); more kinds come with later steps'");
            },
        ],

        [
            'version'     => 206,
            'description' => "Scenario routes (v3.455.0): a staged order can now be a route as well - mission_scenario_items.kind grows from ENUM('dispatch','sector') to ENUM('dispatch','sector','route'). A route's payload holds its waypoints, its title, how the team travels and whether it returns to the start, and the team or slot it goes to (never every team: a route has no such audience). Re-running it changes nothing.",
            'up' => function () {
                dbExecute("ALTER TABLE mission_scenario_items
                    MODIFY COLUMN kind ENUM('dispatch','sector','route') NOT NULL DEFAULT 'dispatch' COMMENT 'What kind of order: dispatch = a point or an area (sent as a mission_dispatch_points row), sector = a search sector (sent as a mission_search_sectors row), route = a patrol of waypoints (sent as a mission_routes row); more kinds come with later steps'");
            },
        ],

        [
            'version'     => 207,
            'description' => "Scenario general orders (v3.457.0): a staged order can now be an order to people - a request for a location, a photo or a video, a task, a spoken announcement, a broadcast message - as well: mission_scenario_items.kind grows from ENUM('dispatch','sector','route') to ENUM('dispatch','sector','route','order'). Such an order's payload holds the order type, the words typed for it (task, announcement, message) and who it goes to: a team, a slot, or every person on duty. Re-running it changes nothing.",
            'up' => function () {
                dbExecute("ALTER TABLE mission_scenario_items
                    MODIFY COLUMN kind ENUM('dispatch','sector','route','order') NOT NULL DEFAULT 'dispatch' COMMENT 'What kind of order: dispatch = a point or an area (sent as a mission_dispatch_points row), sector = a search sector (sent as a mission_search_sectors row), route = a patrol of waypoints (sent as a mission_routes row), order = a general order to people (sent as a mission_orders row)'");
            },
        ],

        [
            'version'     => 208,
            'description' => "Scenario restricted areas (v3.458.0): a staged order can now be a restricted area (a danger zone, an edge, a forbidden place) as well - mission_scenario_items.kind grows from ENUM('dispatch','sector','route','order') to ENUM('dispatch','sector','route','order','restricted'). A restricted area's payload holds its label, kind (danger, cliff, forbidden), shape (polygon or line) and points; it has no team or slot, because a zone is for everybody. Re-running it changes nothing.",
            'up' => function () {
                dbExecute("ALTER TABLE mission_scenario_items
                    MODIFY COLUMN kind ENUM('dispatch','sector','route','order','restricted') NOT NULL DEFAULT 'dispatch' COMMENT 'What kind of order: dispatch = a point or an area (sent as a mission_dispatch_points row), sector = a search sector (sent as a mission_search_sectors row), route = a patrol of waypoints (sent as a mission_routes row), order = a general order to people (sent as a mission_orders row), restricted = a restricted area (sent as a mission_restricted_areas row)'");
            },
        ],

        [
            'version'     => 209,
            'description' => "Scenario search areas (v3.459.0): a staged order can now be a search area (the outer polygon a search zone is divided into sectors from) as well - mission_scenario_items.kind grows from ENUM('dispatch','sector','route','order','restricted') to ENUM('dispatch','sector','route','order','restricted','area'). A search area's payload holds its label and points; it has no team or slot, because an area is a boundary and not an order to anyone. A staged sector may name a staged area of the same scenario (area_item_id in its payload) instead of an area that exists. Re-running it changes nothing.",
            'up' => function () {
                dbExecute("ALTER TABLE mission_scenario_items
                    MODIFY COLUMN kind ENUM('dispatch','sector','route','order','restricted','area') NOT NULL DEFAULT 'dispatch' COMMENT 'What kind of order: dispatch = a point or an area (sent as a mission_dispatch_points row), sector = a search sector (sent as a mission_search_sectors row), route = a patrol of waypoints (sent as a mission_routes row), order = a general order to people (sent as a mission_orders row), restricted = a restricted area (sent as a mission_restricted_areas row), area = a search area (sent as a mission_search_areas row)'");
            },
        ],

        [
            'version'     => 210,
            'description' => "Scenario sector buildings (v3.460.0): a staged order can now be a building of a search sector (with the floors it is searched floor by floor) as well - mission_scenario_items.kind grows from ENUM('dispatch','sector','route','order','restricted','area') to ENUM('dispatch','sector','route','order','restricted','area','building'). A building's payload holds its label, point and number of floors above ground, and names the sector it stands in: a sector that exists (sector_id) or a staged sector of the same scenario (sector_item_id). It has no team or slot - the sector's team searches it. Re-running it changes nothing.",
            'up' => function () {
                dbExecute("ALTER TABLE mission_scenario_items
                    MODIFY COLUMN kind ENUM('dispatch','sector','route','order','restricted','area','building') NOT NULL DEFAULT 'dispatch' COMMENT 'What kind of order: dispatch = a point or an area (sent as a mission_dispatch_points row), sector = a search sector (sent as a mission_search_sectors row), route = a patrol of waypoints (sent as a mission_routes row), order = a general order to people (sent as a mission_orders row), restricted = a restricted area (sent as a mission_restricted_areas row), area = a search area (sent as a mission_search_areas row), building = a building of a search sector (sent as a mission_sector_buildings row with its floors)'");
            },
        ],

        [
            'version'     => 211,
            'description' => "Scenario per-team release (v3.461.0): pressing play on a phase now ARMS it - an order whose team has not yet finished the earlier phases waits and goes out by itself when the team finishes them. mission_scenario_items gains waiting_since (set while the item waits), wait_cancelled_at (command cancelled the wait; the item stays in the plan), parent_item_id (an order to every team that was split into one order per team when play found some teams not ready; ON DELETE CASCADE), release_mode ('auto' = went when its team finished, 'manual' = command pressed send now, NULL = went with play) and released_by. Re-running it changes nothing.",
            'up' => function () {
                if (!dbColumnExists('mission_scenario_items', 'waiting_since')) {
                    dbExecute("ALTER TABLE mission_scenario_items
                        ADD COLUMN waiting_since DATETIME NULL COMMENT 'Set by play while the item waits for its team to finish the earlier phases (v3.461.0); cleared when it is sent or its wait is cancelled' AFTER last_error,
                        ADD COLUMN wait_cancelled_at DATETIME NULL COMMENT 'When command cancelled the wait: the item stays in the plan, counts as taken back, and can still be sent by hand' AFTER waiting_since,
                        ADD COLUMN parent_item_id INT UNSIGNED NULL COMMENT 'The order to every team this item was split from (one item per team), v3.461.0' AFTER wait_cancelled_at,
                        ADD COLUMN release_mode VARCHAR(10) NULL COMMENT 'auto = sent when its team finished the earlier phases, manual = command pressed send now, NULL = sent with play' AFTER parent_item_id,
                        ADD COLUMN released_by INT UNSIGNED NULL COMMENT 'Who pressed send now (release_mode manual); no foreign key' AFTER release_mode,
                        ADD INDEX idx_scenario_item_waiting (mission_id, waiting_since),
                        ADD INDEX idx_scenario_item_parent (parent_item_id),
                        ADD CONSTRAINT fk_scenario_item_parent FOREIGN KEY (parent_item_id) REFERENCES mission_scenario_items(id) ON DELETE CASCADE");
                }
            },
        ],

        [
            'version'     => 212,
            'description' => "Shortage/incident outcome popup: a reporter's «Λύθηκε»/«Δεν λύθηκε»/incident-closed answer, with command's note, used to only ever reach them through the live ticker banner — nothing if their phone was not on the page at that exact moment, same gap the «Αναφορά Έλλειψης»/«Αναφορά Περιστατικού» cards' own outcome badge already covered quietly but nobody actually noticed. mission_shortage_reports and mission_incidents each gain outcome_seen_at (NULL = still owed a popup on next load; set once the reporter dismisses it). Re-running it changes nothing.",
            'up' => function () {
                // A fresh INFORMATION_SCHEMA lookup rather than
                // dbColumnExists(): that helper memoises per request, which
                // MigrationsRunnerTest's own "run it twice in one process"
                // idempotency check defeats for any column new enough not
                // to already be in the test fixture — its first (correct)
                // "false" lingers cached after the ALTER below makes it
                // true, so the second run tries to add it again and MySQL
                // throws "Duplicate column".
                $shortageCol = dbFetchOne(
                    "SELECT COLUMN_NAME FROM INFORMATION_SCHEMA.COLUMNS
                     WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'mission_shortage_reports' AND COLUMN_NAME = 'outcome_seen_at'"
                );
                if (!$shortageCol) {
                    dbExecute("ALTER TABLE mission_shortage_reports
                        ADD COLUMN outcome_seen_at TIMESTAMP NULL COMMENT 'When the reporter dismissed the resolved/not-resolved popup; NULL = still owed one' AFTER outcome_note");
                }
                $incidentCol = dbFetchOne(
                    "SELECT COLUMN_NAME FROM INFORMATION_SCHEMA.COLUMNS
                     WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'mission_incidents' AND COLUMN_NAME = 'outcome_seen_at'"
                );
                if (!$incidentCol) {
                    dbExecute("ALTER TABLE mission_incidents
                        ADD COLUMN outcome_seen_at TIMESTAMP NULL COMMENT 'When the reporter dismissed the resolved popup; NULL = still owed one' AFTER outcome_note");
                }
            },
        ],

        [
            'version'     => 213,
            'description' => "Fleet management, M1 (v3.482.0): the vehicle fleet (cars, motorbikes, vans, boats...) as its own entity, separate from inventory_locations.location_type='vehicle' (which only ever tagged a storage spot, never a real vehicle record). New `vehicles` table: plate/registration, label, type, department, odometer (value + unit, since a boat is tracked in engine hours, not km), fuel type, seats, status (available/maintenance/out_of_service). New `shift_vehicles` table assigns a vehicle to a shift, same shape as participation_requests but for vehicles - shift-form.php refuses to newly assign a vehicle whose status is not 'available' (an already-assigned vehicle that later goes into maintenance is left alone rather than silently dropped). Re-running it changes nothing.",
            'up' => function () {
                dbExecute("CREATE TABLE IF NOT EXISTS `vehicles` (
                    `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                    `plate_number` VARCHAR(20) NOT NULL COMMENT 'Registration/plate number, or a boat''s registration',
                    `label` VARCHAR(100) NOT NULL COMMENT 'Friendly name shown everywhere, e.g. \"Όχημα 1 - Ford Ranger\"',
                    `type` ENUM('car','motorbike','van','truck','boat','other') NOT NULL DEFAULT 'car',
                    `department_id` INT UNSIGNED NULL,
                    `odometer_value` DECIMAL(10, 1) NULL COMMENT 'Current reading; km for road vehicles, engine hours for a boat',
                    `odometer_unit` ENUM('km','engine_hours') NOT NULL DEFAULT 'km',
                    `fuel_type` VARCHAR(30) NULL COMMENT 'Free text: βενζίνη, πετρέλαιο, υβριδικό, ηλεκτρικό...',
                    `seats` TINYINT UNSIGNED NULL,
                    `status` ENUM('available','maintenance','out_of_service') NOT NULL DEFAULT 'available' COMMENT 'maintenance/out_of_service block NEW shift assignment (shift-form.php); an existing assignment is left alone',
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
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

                dbExecute("CREATE TABLE IF NOT EXISTS `shift_vehicles` (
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
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
            },
        ],

        [
            'version'     => 214,
            'description' => "Fleet management, M2 (v3.483.0): vehicle handover (checkout/check-in with odometer + fuel level) and its equipment checklist. New `vehicle_checklist_items` - per vehicle type (NULL = every type) - is the checklist template, ticked off both when a vehicle goes out and when it comes back so a handover catches what went missing or got damaged in between. New `vehicle_handovers` is one row per loan: checkout_* columns are set when it is taken out, checkin_* columns stay NULL until it is returned (checkin_at IS NULL = currently out) - vehicle-handover.php. New `vehicle_handover_checks` holds each checklist tick, one row per (handover, item, stage). Any checkin tick other than 'ok' moves the vehicle to status='maintenance' (see includes/fleet-functions.php closeHandover()). Re-running it changes nothing.",
            'up' => function () {
                dbExecute("CREATE TABLE IF NOT EXISTS `vehicle_checklist_items` (
                    `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                    `type` ENUM('car','motorbike','van','truck','boat','other') NULL COMMENT 'NULL = applies to every vehicle type',
                    `label` VARCHAR(255) NOT NULL,
                    `sort_order` INT DEFAULT 0,
                    `is_active` TINYINT(1) DEFAULT 1,
                    `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                    INDEX `idx_checklist_items_type` (`type`)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

                dbExecute("CREATE TABLE IF NOT EXISTS `vehicle_handovers` (
                    `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                    `vehicle_id` INT UNSIGNED NOT NULL,
                    `shift_id` INT UNSIGNED NULL,
                    `checkout_by` INT UNSIGNED NULL,
                    `checkout_at` DATETIME NOT NULL,
                    `checkout_km` DECIMAL(10, 1) NULL COMMENT 'Same unit as vehicles.odometer_unit for this vehicle',
                    `checkout_fuel_level` TINYINT UNSIGNED NULL COMMENT '0-100 percent',
                    `checkout_notes` TEXT NULL,
                    `checkin_by` INT UNSIGNED NULL,
                    `checkin_at` DATETIME NULL COMMENT 'NULL = the vehicle is still out',
                    `checkin_km` DECIMAL(10, 1) NULL,
                    `checkin_fuel_level` TINYINT UNSIGNED NULL,
                    `checkin_notes` TEXT NULL,
                    `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                    FOREIGN KEY (`vehicle_id`) REFERENCES `vehicles`(`id`) ON DELETE CASCADE,
                    FOREIGN KEY (`shift_id`) REFERENCES `shifts`(`id`) ON DELETE SET NULL,
                    FOREIGN KEY (`checkout_by`) REFERENCES `users`(`id`) ON DELETE SET NULL,
                    FOREIGN KEY (`checkin_by`) REFERENCES `users`(`id`) ON DELETE SET NULL,
                    INDEX `idx_handovers_vehicle_open` (`vehicle_id`, `checkin_at`)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

                dbExecute("CREATE TABLE IF NOT EXISTS `vehicle_handover_checks` (
                    `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                    `handover_id` INT UNSIGNED NOT NULL,
                    `checklist_item_id` INT UNSIGNED NOT NULL,
                    `stage` ENUM('checkout','checkin') NOT NULL,
                    `status` ENUM('ok','damaged','missing') NOT NULL DEFAULT 'ok',
                    `note` VARCHAR(255) NULL,
                    FOREIGN KEY (`handover_id`) REFERENCES `vehicle_handovers`(`id`) ON DELETE CASCADE,
                    FOREIGN KEY (`checklist_item_id`) REFERENCES `vehicle_checklist_items`(`id`) ON DELETE CASCADE,
                    UNIQUE KEY `unique_handover_check` (`handover_id`, `checklist_item_id`, `stage`)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
            },
        ],

        [
            'version'     => 215,
            'description' => "Fleet management, M3 (v3.484.0): refuelling and a maintenance log with cost, the two pieces the per-vehicle logbook (vehicle-view.php) needed to actually answer 'what does this vehicle cost us'. New `vehicle_refuels` - liters, cost, odometer, station - one row per fill-up, vehicle-refuel.php. New `vehicle_maintenance` - type (scheduled/repair/inspection), description, cost, workshop, odometer, status open/done - vehicle-maintenance.php; opening one sets the vehicle to status='maintenance' (see includes/fleet-functions.php openMaintenance()), closing the last open one for that vehicle returns it to 'available' (closeMaintenance()). A handover checkin flagging damage (M2) now opens a real maintenance row here instead of only flipping the status flag, so the cost of fixing what a handover caught is no longer invisible. Re-running it changes nothing.",
            'up' => function () {
                dbExecute("CREATE TABLE IF NOT EXISTS `vehicle_refuels` (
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
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

                dbExecute("CREATE TABLE IF NOT EXISTS `vehicle_maintenance` (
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
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
            },
        ],

        [
            'version'     => 216,
            'description' => "Fleet management, M4 backend (v3.485.0): GPS position logging for vehicles, decoupled from any phone login or shift - a dedicated LoRa/SIM tracker riding in a boat has neither. New `vehicle_ping_tokens` (bearer token per vehicle, same bearer-auth shape as mobile_api_tokens but keyed on vehicle_id instead of user_id, since a hardware tracker has no user to log in as) and `vehicle_pings` (lat/lng/accuracy/speed/heading, one row per fix). vehicle-ping.php accepts a fix from whatever ends up sending them (phone app or dedicated tracker - deliberately undecided for now, see includes/fleet-functions.php), and vehicle-view.php draws the last 24h as a route. Re-running it changes nothing.",
            'up' => function () {
                dbExecute("CREATE TABLE IF NOT EXISTS `vehicle_ping_tokens` (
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
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

                dbExecute("CREATE TABLE IF NOT EXISTS `vehicle_pings` (
                    `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                    `vehicle_id` INT UNSIGNED NOT NULL,
                    `lat` DECIMAL(10, 8) NOT NULL,
                    `lng` DECIMAL(11, 8) NOT NULL,
                    `accuracy_meters` DECIMAL(8, 2) NULL,
                    `speed_mps` DECIMAL(6, 2) NULL,
                    `heading_deg` DECIMAL(5, 1) NULL,
                    `source` VARCHAR(50) NULL COMMENT 'free text identifying the sender, e.g. a device label - no fixed source list yet, the ingestion method is still undecided',
                    `recorded_at` TIMESTAMP NULL COMMENT 'when the sender says the fix happened; NULL = unknown, fall back to created_at',
                    `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP COMMENT 'when the server received it',
                    FOREIGN KEY (`vehicle_id`) REFERENCES `vehicles`(`id`) ON DELETE CASCADE,
                    INDEX `idx_vehicle_pings_vehicle_time` (`vehicle_id`, `created_at`)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
            },
        ],

        [
            'version'     => 217,
            'description' => "Team equipment (v3.488.0): which of the mission's equipment types (AED, a stretcher, ...) a team carries right now, shown as chips on the Teams card and the War Room's position popups. New `team_equipment_types` - an admin-managed catalog (add/edit/delete on team-equipment-types.php), seeded with AED, Φορείο - Σπαστό, Φορείο - Scoop, Σανίδα ακινητοποίησης - and `mission_team_equipment`, which of them a given mission_teams row currently carries. Set by command staff for any team, or by any member of a team for their own team alone. Re-running it changes nothing beyond the seed, which is ON DUPLICATE KEY harmless.",
            'up' => function () {
                dbExecute("CREATE TABLE IF NOT EXISTS `team_equipment_types` (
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
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

                dbExecute("INSERT INTO `team_equipment_types` (`name`, `icon`, `sort_order`) VALUES
                    ('AED', '⚡', 1),
                    ('Φορείο - Σπαστό', '🛏️', 2),
                    ('Φορείο - Scoop', '🛏️', 3),
                    ('Σανίδα ακινητοποίησης', '📏', 4)
                    ON DUPLICATE KEY UPDATE `sort_order` = VALUES(`sort_order`)");

                dbExecute("CREATE TABLE IF NOT EXISTS `mission_team_equipment` (
                    `team_id` INT UNSIGNED NOT NULL,
                    `equipment_type_id` INT UNSIGNED NOT NULL,
                    `set_by` INT UNSIGNED NULL,
                    `set_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                    PRIMARY KEY (`team_id`, `equipment_type_id`),
                    FOREIGN KEY (`team_id`) REFERENCES `mission_teams`(`id`) ON DELETE CASCADE,
                    FOREIGN KEY (`equipment_type_id`) REFERENCES `team_equipment_types`(`id`) ON DELETE CASCADE,
                    FOREIGN KEY (`set_by`) REFERENCES `users`(`id`) ON DELETE SET NULL
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
            },
        ],

        [
            'version'     => 218,
            'description' => "Mission highlight video (War Room/archive, system-admin only): a client-rendered " .
                "highlight reel (satellite zoom to the mission pin, then a music-backed slideshow of admin-picked " .
                "photos/videos) generated entirely in the admin's browser - no ffmpeg/exec on the server - and " .
                "uploaded as a finished .webm. New mission_highlight_videos table, one row per mission (regenerating " .
                "replaces it, enforced by the UNIQUE KEY). No file_purged_at flag like mission_photos' video retention: " .
                "a purged highlight video has no gallery value, so purgeExpiredMissionHighlightVideos() deletes the " .
                "row outright. Re-running this is harmless (CREATE TABLE IF NOT EXISTS).",
            'up' => function () {
                dbExecute("CREATE TABLE IF NOT EXISTS `mission_highlight_videos` (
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
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
            },
        ],

        [
            'version'     => 219,
            'description' => "Two command-only share-link features, same idiom as briefing_token/visitor_join_token " .
                "(a random token column + a read-time status check, no separate expired-vs-revoked distinction shown " .
                "to the public side): mission_locate_links (a one-use consent link sent to a caller/missing person's " .
                "own phone so its browser geolocation drops a pin on the mission map - locate.php) and " .
                "mission_board_links (a read-only, non-interactive big-font mirror of the live map + team roster for " .
                "a second screen or a liaising authority - board-view.php). Both rows track who opened them " .
                "(last_viewed_at/update_count) because an unauthenticated public link to live positions is the kind " .
                "of thing that needs that accountability, not because it's used for anything automatic.",
            'up' => function () {
                dbExecute("CREATE TABLE IF NOT EXISTS `mission_locate_links` (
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
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

                dbExecute("CREATE TABLE IF NOT EXISTS `mission_board_links` (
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
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
            },
        ],

        [
            'version'     => 220,
            'description' => 'Optional date of birth for users, same admin-only idiom as id_card/afm/amka — ' .
                'nothing required it before now.',
            'up' => function () {
                $cols = dbFetchAll("SHOW COLUMNS FROM users LIKE 'date_of_birth'");
                if (empty($cols)) {
                    dbExecute("ALTER TABLE users ADD COLUMN date_of_birth DATE NULL AFTER amka");
                }
            },
        ],

        [
            'version'     => 221,
            'description' => 'Automatic PAR (Personnel Accountability Report) / dead-man\'s switch: a command-only ' .
                'toggle + interval in minutes (set in the console\'s Προετοιμασία panel), and a per-participant ' .
                '«Είμαστε ΟΚ» check-in timestamp used while the mission is live to ask each Action Room participant ' .
                'again once their last confirmation is older than the interval. Visual-only (red/stale on the ' .
                'console) — never an escalation.',
            'up' => function () {
                $cols = dbFetchAll("SHOW COLUMNS FROM missions LIKE 'par_enabled'");
                if (empty($cols)) {
                    dbExecute("ALTER TABLE missions
                        ADD COLUMN par_enabled TINYINT(1) NOT NULL DEFAULT 0 AFTER is_locked,
                        ADD COLUMN par_interval_minutes SMALLINT UNSIGNED NULL DEFAULT 30 AFTER par_enabled");
                }
                dbExecute("CREATE TABLE IF NOT EXISTS `mission_par_checkins` (
                    `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                    `mission_id` INT UNSIGNED NOT NULL,
                    `user_id` INT UNSIGNED NOT NULL,
                    `last_ok_at` DATETIME NOT NULL,
                    `last_prompted_at` DATETIME NULL,
                    UNIQUE KEY `uniq_par_mission_user` (`mission_id`, `user_id`),
                    FOREIGN KEY (`mission_id`) REFERENCES `missions`(`id`) ON DELETE CASCADE,
                    FOREIGN KEY (`user_id`) REFERENCES `users`(`id`) ON DELETE CASCADE
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
            },
        ],

        [
            'version'     => 222,
            'description' => 'Missions get an optional branch_id (geographic Παράρτημα, e.g. Ηράκλειο/Μάλια), ' .
                'separate from the existing department_id (functional Σώμα). Lets the mission list/form filter ' .
                'by branch without touching the Σώμα filter — the two are independent axes on the same ' .
                '`departments` table, split by has_inventory.',
            'up' => function () {
                $cols = dbFetchAll("SHOW COLUMNS FROM missions LIKE 'branch_id'");
                if (empty($cols)) {
                    dbExecute("ALTER TABLE missions
                        ADD COLUMN branch_id INT UNSIGNED NULL AFTER department_id,
                        ADD INDEX idx_branch (branch_id),
                        ADD CONSTRAINT fk_missions_branch FOREIGN KEY (branch_id) REFERENCES departments(id) ON DELETE SET NULL");
                }
            },
        ],

        [
            'version'     => 223,
            'description' => 'New BRANCH_ADMIN role: scoped to the admin\'s own branch/Παράρτημα ' .
                '(users.warehouse_id), the geographic axis — same idea as the existing DEPARTMENT_ADMIN, which ' .
                'is scoped to their own Σώμα (users.department_id), the functional axis.',
            'up' => function () {
                dbExecute("ALTER TABLE users MODIFY COLUMN role
                    ENUM('SYSTEM_ADMIN', 'DEPARTMENT_ADMIN', 'BRANCH_ADMIN', 'SHIFT_LEADER', 'VOLUNTEER')
                    DEFAULT 'VOLUNTEER'");
            },
        ],

        [
            'version'     => 224,
            'description' => 'Training missions: missions.is_training (set at creation, locked) + participation_requests.is_training, ' .
                'copied from the mission by a BEFORE INSERT trigger so every insert path gets it. Operational stats, ' .
                'points and achievements filter on it; the volunteer\'s training record reads the same rows.',
            'up' => function () {
                $cols = dbFetchAll("SHOW COLUMNS FROM missions LIKE 'is_training'");
                if (empty($cols)) {
                    dbExecute("ALTER TABLE missions
                        ADD COLUMN is_training TINYINT(1) NOT NULL DEFAULT 0
                        COMMENT 'Training exercise: set at creation, never changed; isolated from real stats/points/reports'
                        AFTER is_locked");
                }
                $cols = dbFetchAll("SHOW COLUMNS FROM participation_requests LIKE 'is_training'");
                if (empty($cols)) {
                    dbExecute("ALTER TABLE participation_requests
                        ADD COLUMN is_training TINYINT(1) NOT NULL DEFAULT 0
                        COMMENT 'Copied from missions.is_training by trg_pr_set_training',
                        ADD INDEX idx_pr_training (volunteer_id, is_training, attended)");
                }

                // Single-statement trigger (no BEGIN/END), same style as trg_booking_insert.
                // If this CREATE fails the migration is NOT recorded as applied: falling back
                // silently would leave is_training at 0 and leak drills into real statistics.
                $pdo = db();
                $pdo->exec("DROP TRIGGER IF EXISTS `trg_pr_set_training`");
                $pdo->exec("
                    CREATE TRIGGER `trg_pr_set_training`
                    BEFORE INSERT ON `participation_requests`
                    FOR EACH ROW
                      SET NEW.is_training = COALESCE(
                          (SELECT m.is_training FROM shifts s JOIN missions m ON m.id = s.mission_id WHERE s.id = NEW.shift_id),
                          0)
                ");

                // Repair participation rows created while an earlier attempt's CREATE TRIGGER was failing
                // (the columns already existed then, so the app kept running). Reached only if the
                // CREATE above succeeded: a failed one throws first and the version is not recorded.
                // The SQL is a literal on purpose: update.php evals this file inside the OLD running
                // process, whose bootstrap predates functions-training-missions.php, so no helper
                // from that file may be called here. This is the canonical copy;
                // trainingReconcileParticipationsSql() mirrors it for the tests only (drift-guarded).
                dbExecute("UPDATE participation_requests pr
                    JOIN shifts s ON s.id = pr.shift_id
                    JOIN missions m ON m.id = s.mission_id
                    SET pr.is_training = m.is_training
                    WHERE pr.is_training <> m.is_training");
            },
        ],
        [
            'version'     => 225,
            'description' => 'Training cases: a library of case documents (training_cases), where a case was placed in a drill ' .
                '(mission_case_placements, one per sent point order), each volunteer\'s run and answers. ' .
                'mission_scenario_items.payload becomes MEDIUMTEXT: a staged case carries its whole document.',
            'up' => function () {
                dbExecute("CREATE TABLE IF NOT EXISTS `training_cases` (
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
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

                dbExecute("CREATE TABLE IF NOT EXISTS `mission_case_placements` (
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
                    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                    UNIQUE KEY `uq_case_placement_dispatch` (`dispatch_id`),
                    INDEX `idx_case_placement_mission` (`mission_id`),
                    FOREIGN KEY (`mission_id`) REFERENCES `missions`(`id`) ON DELETE CASCADE,
                    FOREIGN KEY (`dispatch_id`) REFERENCES `mission_dispatch_points`(`id`) ON DELETE SET NULL,
                    FOREIGN KEY (`case_id`) REFERENCES `training_cases`(`id`) ON DELETE SET NULL
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

                dbExecute("CREATE TABLE IF NOT EXISTS `mission_case_runs` (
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
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

                dbExecute("CREATE TABLE IF NOT EXISTS `mission_case_answers` (
                    `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                    `run_id` INT UNSIGNED NOT NULL,
                    `step_id` VARCHAR(24) NOT NULL,
                    `choice_id` VARCHAR(24) NOT NULL,
                    `rating` ENUM('best','acceptable','harmful') NOT NULL,
                    `answered_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                    `ms_taken` INT UNSIGNED NULL,
                    UNIQUE KEY `uq_case_answer` (`run_id`, `step_id`),
                    FOREIGN KEY (`run_id`) REFERENCES `mission_case_runs`(`id`) ON DELETE CASCADE
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

                // The COMMENT is restated in full (a MODIFY drops it otherwise); it must stay identical to sql/schema.sql.
                dbExecute("ALTER TABLE `mission_scenario_items` MODIFY COLUMN `payload` MEDIUMTEXT NOT NULL COMMENT 'JSON: audience (team|all|slot; a sector or a route never all), team_id, slot_id, type, geo, label, travel_mode; a sector: area_id (or area_item_id = a staged area of the scenario), area_label, label, geo; a route: label (its title), waypoints, is_closed_loop, add_return_waypoint, member_ids; an order: order_type, text; a search area: label, geo; a building: label, lat, lng, floor_count, sector_id (or sector_item_id = a staged sector of the scenario), sector_label'");
            },
        ],
        [
            'version'     => 226,
            'description' => 'Training cases: finding the victim - where a placement\'s victim is (spot_lat, spot_lng, spot_hidden) ' .
                'and which team found it (mission_case_finds, one row per placement and team).',
            'up' => function () {
                if (!dbFetchOne("SHOW COLUMNS FROM `mission_case_placements` LIKE 'spot_lat'")) {
                    dbExecute("ALTER TABLE `mission_case_placements`
                        ADD COLUMN `spot_lat` DECIMAL(9,6) NULL COMMENT 'Where the victim is: a point order = the point, an area order = the hidden spot' AFTER `draw_mode`,
                        ADD COLUMN `spot_lng` DECIMAL(9,6) NULL AFTER `spot_lat`,
                        ADD COLUMN `spot_hidden` TINYINT(1) NOT NULL DEFAULT 0 COMMENT '1 = an area order: the spot is never shown, only found' AFTER `spot_lng`");
                }
                dbExecute("CREATE TABLE IF NOT EXISTS `mission_case_finds` (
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
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
            },
        ],
        [
            'version'     => 227,
            'description' => 'Οικονομικά: accounts, categories, documents (+ VAT lines) and money movements, with seed account and categories.',
            'up' => function () {
                dbExecute("CREATE TABLE IF NOT EXISTS `finance_accounts` (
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
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
                dbExecute("CREATE TABLE IF NOT EXISTS `finance_categories` (
                    `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                    `name` VARCHAR(100) NOT NULL,
                    `direction` ENUM('IN','OUT') NOT NULL,
                    `is_active` TINYINT(1) NOT NULL DEFAULT 1,
                    `sort_order` INT NOT NULL DEFAULT 0,
                    UNIQUE KEY `uq_finance_category` (`direction`, `name`)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
                dbExecute("CREATE TABLE IF NOT EXISTS `finance_documents` (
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
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
                dbExecute("CREATE TABLE IF NOT EXISTS `finance_document_vat` (
                    `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                    `document_id` INT UNSIGNED NOT NULL,
                    `rate` DECIMAL(5,2) NOT NULL,
                    `net` DECIMAL(12,2) NOT NULL DEFAULT 0.00,
                    `vat` DECIMAL(12,2) NOT NULL DEFAULT 0.00,
                    FOREIGN KEY (`document_id`) REFERENCES `finance_documents`(`id`) ON DELETE CASCADE
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
                dbExecute("CREATE TABLE IF NOT EXISTS `finance_movements` (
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
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

                if ((int) dbFetchValue("SELECT COUNT(*) FROM finance_accounts") === 0) {
                    dbExecute("INSERT INTO finance_accounts (name, kind, sort_order) VALUES ('Ταμείο μετρητών', 'CASH', 1)");
                }
                dbExecute("INSERT IGNORE INTO finance_categories (name, direction, sort_order) VALUES
                    ('Καύσιμα', 'OUT', 1), ('Συντήρηση οχημάτων', 'OUT', 2), ('Ασφάλειες οχημάτων', 'OUT', 3), ('Εξοπλισμός', 'OUT', 4),
                    ('Αναλώσιμα / Φαρμακείο', 'OUT', 5), ('Ενοίκιο', 'OUT', 6), ('Λογαριασμοί κοινής ωφέλειας', 'OUT', 7), ('Εκπαίδευση', 'OUT', 8),
                    ('Λοιπά έξοδα', 'OUT', 9),
                    ('Συνδρομές μελών', 'IN', 1), ('Δωρεές', 'IN', 2), ('Χορηγίες', 'IN', 3), ('Επιχορηγήσεις', 'IN', 4), ('Λοιπά έσοδα', 'IN', 5)");
            },
        ],

        [
            'version'     => 228,
            'description' => 'Missions: add qr_token, a lazily-generated secret for a single mission-level QR Check-in (mission-view.php) — one code for the whole ' .
                'mission instead of one per shift; checkin.php auto-matches the scanning volunteer to whichever shift of that mission they are approved on ' .
                '(pickMissionShiftForCheckin in functions-warroom.php). Same idiom as shifts.qr_token / missions.visitor_join_token.',
            'up' => function () {
                $col = dbFetchOne(
                    "SELECT COLUMN_NAME FROM INFORMATION_SCHEMA.COLUMNS
                     WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'missions' AND COLUMN_NAME = 'qr_token'"
                );
                if (!$col) {
                    dbExecute("ALTER TABLE missions ADD COLUMN qr_token VARCHAR(64) NULL, ADD UNIQUE KEY uq_missions_qr_token (qr_token)");
                }
            },
        ],

        [
            'version'     => 229,
            'description' => 'Missions: add join_qr_token, a lazily-generated secret for a second, separate mission-level QR — «QR Συμμετοχής» (mission-join.php) — ' .
                'next to the existing «QR Παρουσίας» (missions.qr_token / checkin.php). Scanning it signs the volunteer up on the shift pickMissionShiftForJoin ' .
                'picks, approved on the spot if it still has room (recordQrJoin), left PENDING for an admin otherwise. Independent qr_join_enabled setting, so ' .
                'self-serve sign-up can stay off while attendance QR is on.',
            'up' => function () {
                $col = dbFetchOne(
                    "SELECT COLUMN_NAME FROM INFORMATION_SCHEMA.COLUMNS
                     WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'missions' AND COLUMN_NAME = 'join_qr_token'"
                );
                if (!$col) {
                    dbExecute("ALTER TABLE missions ADD COLUMN join_qr_token VARCHAR(64) NULL, ADD UNIQUE KEY uq_missions_join_qr_token (join_qr_token)");
                }
            },
        ],

        [
            'version'     => 230,
            'description' => 'Per-participant mission-type override: participation_requests.override_mission_type_id lets one volunteer\'s hours on a mission count ' .
                'under a different mission_types row than the mission itself — e.g. an instructor on a "Εκπαίδευση Σχολής" mission earns instructor hours, not ' .
                'school-training credit, while a plain rescuer on the same mission earns volunteer hours; trainees keep the school-training credit by default ' .
                '(see effectiveMissionTypeSql() / defaultSchoolTrainingMissionTypeId() in functions-core.php). Also seeds the two new mission_types rows this ' .
                'needs ("Εκπαίδευση Σχολής", "Ώρες Εκπαιδευτή"), each inserted by NAME only — never a fixed id, per v128\'s own documented incident above: every ' .
                'site\'s mission_types ids have already diverged (custom types added via mission-types.php), so a hardcoded id here would risk the exact same ' .
                'silent migration-queue block v128 caused on epidrasis.iloveweb.gr.',
            'up' => function () {
                foreach ([
                    ['name' => 'Εκπαίδευση Σχολής', 'description' => 'Εκπαίδευση της σχολής νέων διασωστών', 'color' => 'success', 'icon' => 'bi-mortarboard-fill', 'sort_order' => 8],
                    ['name' => 'Ώρες Εκπαιδευτή', 'description' => 'Ώρες εκπαιδευτή σε εκπαιδευτική αποστολή', 'color' => 'secondary', 'icon' => 'bi-person-badge', 'sort_order' => 9],
                ] as $type) {
                    $existing = dbFetchOne("SELECT id FROM mission_types WHERE name = ?", [$type['name']]);
                    if (!$existing) {
                        dbExecute(
                            "INSERT INTO mission_types (name, description, color, icon, sort_order) VALUES (?, ?, ?, ?, ?)",
                            [$type['name'], $type['description'], $type['color'], $type['icon'], $type['sort_order']]
                        );
                    }
                }

                $col = dbFetchOne(
                    "SELECT COLUMN_NAME FROM INFORMATION_SCHEMA.COLUMNS
                     WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'participation_requests' AND COLUMN_NAME = 'override_mission_type_id'"
                );
                if (!$col) {
                    // Two separate ALTERs, not ADD COLUMN + ADD FOREIGN KEY combined in
                    // one statement — MariaDB errno-1823 (see v127/v128 above).
                    dbExecute("ALTER TABLE participation_requests ADD COLUMN override_mission_type_id INT UNSIGNED NULL DEFAULT NULL AFTER is_training");
                    dbExecute("ALTER TABLE participation_requests ADD CONSTRAINT fk_pr_override_mission_type FOREIGN KEY (override_mission_type_id) REFERENCES mission_types(id) ON DELETE SET NULL");
                }
            },
        ],

        [
            'version'     => 231,
            'description' => 'Missions: add banner_image, the stored filename of an optional poster/banner uploaded on mission-form.php (resized to fit, ' .
                'saved under uploads/mission-banners/). Shown as a small thumbnail per row on missions.php and as a full-width banner on mission-view.php, ' .
                'directly under the title and above the Λεπτομέρειες card.',
            'up' => function () {
                $col = dbFetchOne(
                    "SELECT COLUMN_NAME FROM INFORMATION_SCHEMA.COLUMNS
                     WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'missions' AND COLUMN_NAME = 'banner_image'"
                );
                if (!$col) {
                    dbExecute("ALTER TABLE missions ADD COLUMN banner_image VARCHAR(255) NULL DEFAULT NULL AFTER description");
                }
            },
        ],

        [
            'version'     => 232,
            'description' => 'Drone live video in the Action Room (Phantom 4 Advanced, RTMP via DJI GO 4). A drones registry with one fixed LiveKit Ingress per drone (settings.php), drone_live_sessions for request/live/ended history, order_type "live_drone", and a per-mission drone pilot/assistant role on mission_teams (same shape as leader_id — re-picked every mission, not a standing profile property). Spec: docs/superpowers/specs/2026-12-17-drone-live-video-design.md',
            'up' => function () {
                // Keeps 'speak', which an earlier migration added: the plan's ENUM list
                // omitted it, which would have silently dropped existing speak orders.
                dbExecute("ALTER TABLE mission_orders MODIFY COLUMN order_type ENUM('location','photo','video','task','message','return_to_base','route','charge_phone','live','speak','live_drone') NOT NULL");

                dbExecute("CREATE TABLE IF NOT EXISTS drones (
                    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                    name VARCHAR(100) NOT NULL,
                    model VARCHAR(100) NULL,
                    livekit_ingress_id VARCHAR(100) NULL,
                    livekit_rtmp_url VARCHAR(255) NULL,
                    livekit_stream_key VARCHAR(255) NULL,
                    is_active TINYINT(1) NOT NULL DEFAULT 1,
                    created_by INT UNSIGNED NULL,
                    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                    FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE SET NULL
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

                dbExecute("CREATE TABLE IF NOT EXISTS drone_live_sessions (
                    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                    drone_id INT UNSIGNED NOT NULL,
                    requested_for_mission_id INT UNSIGNED NULL,
                    pilot_user_id INT UNSIGNED NULL,
                    order_id INT UNSIGNED NULL,
                    status ENUM('requested','live','ended') NOT NULL DEFAULT 'requested',
                    started_at TIMESTAMP NULL,
                    ended_at TIMESTAMP NULL,
                    end_reason VARCHAR(30) NULL,
                    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                    FOREIGN KEY (drone_id) REFERENCES drones(id) ON DELETE CASCADE,
                    FOREIGN KEY (requested_for_mission_id) REFERENCES missions(id) ON DELETE SET NULL,
                    FOREIGN KEY (pilot_user_id) REFERENCES users(id) ON DELETE SET NULL,
                    FOREIGN KEY (order_id) REFERENCES mission_orders(id) ON DELETE SET NULL,
                    INDEX idx_drone_status (drone_id, status)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

                $hasPilotCol = dbFetchOne(
                    "SELECT COLUMN_NAME FROM INFORMATION_SCHEMA.COLUMNS
                     WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'mission_teams' AND COLUMN_NAME = 'drone_pilot_id'"
                );
                if (!$hasPilotCol) {
                    // Separate statements: MariaDB rejects ADD COLUMN + ADD FOREIGN KEY on
                    // that column in one ALTER (errno 1823), see v127/v128 above.
                    dbExecute("ALTER TABLE mission_teams
                        ADD COLUMN drone_pilot_id INT UNSIGNED NULL AFTER leader_id,
                        ADD COLUMN drone_assistant_id INT UNSIGNED NULL AFTER drone_pilot_id");
                }

                // Each FK gets its own independent existence check (rather than being
                // nested inside the column-add guard above) so that a retry after a
                // partial failure — columns added but one or both FK statements never
                // ran, e.g. a dropped connection mid-migration, a documented failure
                // mode on this project's Hostinger host — can still add whatever FK is
                // still missing, instead of silently skipping the whole block forever
                // because $hasPilotCol is already true. Checked broadly against
                // KEY_COLUMN_USAGE for ANY foreign key on the column (not only the
                // named constraint, unlike the v181 fk_dispatch_map_point check above):
                // an earlier draft of this migration added these FKs unnamed, so MySQL
                // assigned them auto-generated names (mission_teams_ibfk_N) on any
                // environment that already ran that draft. Checking only the named
                // constraint there would find nothing, try to add a second FK on the
                // same column, and fail with a duplicate-key/column error. v181's own
                // column (map_point_id) never had an unnamed-FK predecessor, so its
                // named-only check is safe there.
                $pilotFk = dbFetchOne(
                    "SELECT CONSTRAINT_NAME FROM INFORMATION_SCHEMA.KEY_COLUMN_USAGE
                     WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'mission_teams'
                       AND COLUMN_NAME = 'drone_pilot_id' AND REFERENCED_TABLE_NAME IS NOT NULL"
                );
                if (!$pilotFk) {
                    dbExecute("ALTER TABLE mission_teams ADD CONSTRAINT fk_mt_drone_pilot FOREIGN KEY (drone_pilot_id) REFERENCES users(id) ON DELETE SET NULL");
                }

                $assistantFk = dbFetchOne(
                    "SELECT CONSTRAINT_NAME FROM INFORMATION_SCHEMA.KEY_COLUMN_USAGE
                     WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'mission_teams'
                       AND COLUMN_NAME = 'drone_assistant_id' AND REFERENCED_TABLE_NAME IS NOT NULL"
                );
                if (!$assistantFk) {
                    dbExecute("ALTER TABLE mission_teams ADD CONSTRAINT fk_mt_drone_assistant FOREIGN KEY (drone_assistant_id) REFERENCES users(id) ON DELETE SET NULL");
                }

                $ns = dbFetchOne("SELECT id FROM notification_settings WHERE code = 'mission_live_drone_request'");
                if (!$ns) {
                    dbInsert(
                        "INSERT INTO notification_settings (code, name, description, email_enabled, email_template_id)
                         VALUES (?, ?, ?, 1, NULL)",
                        [
                            'mission_live_drone_request',
                            'Ζήτηση Ζωντανής Εικόνας Drone',
                            'Το επιχειρησιακό σας ζητά να ξεκινήσετε ζωντανή εικόνα από το drone (μόνο push/εντός εφαρμογής, όχι email)',
                        ]
                    );
                }
            },
        ],
        [
            'version'     => 233,
            'description' => 'Search sectors: how to search them. tactic (sweep|village) and spacing_m (metres between searchers, sweep only), both NULL for a sector nobody gave a tactic.',
            'up' => function () {
                $col = dbFetchOne(
                    "SELECT COLUMN_NAME FROM INFORMATION_SCHEMA.COLUMNS
                     WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'mission_search_sectors' AND COLUMN_NAME = 'tactic'"
                );
                if (!$col) {
                    dbExecute("ALTER TABLE mission_search_sectors ADD COLUMN tactic VARCHAR(10) NULL DEFAULT NULL, ADD COLUMN spacing_m TINYINT UNSIGNED NULL DEFAULT NULL");
                }
            },
        ],
        [
            'version'     => 234,
            'description' => 'Search sectors: lanes. lane_width_m (people x spacing, fixed when the order is given) and lane_bearing (compass degrees 0-179, NULL = along the long side).',
            'up' => function () {
                $col = dbFetchOne(
                    "SELECT COLUMN_NAME FROM INFORMATION_SCHEMA.COLUMNS
                     WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'mission_search_sectors' AND COLUMN_NAME = 'lane_width_m'"
                );
                if (!$col) {
                    dbExecute("ALTER TABLE mission_search_sectors ADD COLUMN lane_width_m SMALLINT UNSIGNED NULL DEFAULT NULL, ADD COLUMN lane_bearing SMALLINT UNSIGNED NULL DEFAULT NULL");
                }
            },
        ],
        [
            'version'     => 235,
            'description' => 'Search sectors drawn by hand: mission_search_sectors.path (the line of a hasty search) and mission_search_areas.is_solo (an area that only holds one hand-drawn sector).',
            'up' => function () {
                if (!dbColumnExists('mission_search_sectors', 'path')) {
                    dbExecute("ALTER TABLE mission_search_sectors ADD COLUMN path MEDIUMTEXT NULL DEFAULT NULL");
                }
                if (!dbColumnExists('mission_search_areas', 'is_solo')) {
                    dbExecute("ALTER TABLE mission_search_areas ADD COLUMN is_solo TINYINT(1) NOT NULL DEFAULT 0");
                }
            },
        ],
        [
            'version'     => 236,
            'description' => 'Ground the coordinator marks as impassable (mission_impassable_areas): counted out of the search rings, listed for drone or binoculars, raises no alarm.',
            'up' => function () {
                dbExecute(
                    "CREATE TABLE IF NOT EXISTS mission_impassable_areas (
                        id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
                        mission_id INT UNSIGNED NOT NULL,
                        reason VARCHAR(12) NOT NULL,
                        geo MEDIUMTEXT NOT NULL,
                        created_by INT UNSIGNED NULL,
                        created_at DATETIME NOT NULL,
                        KEY idx_mission (mission_id),
                        CONSTRAINT fk_impassable_mission FOREIGN KEY (mission_id) REFERENCES missions(id) ON DELETE CASCADE
                    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
                );
            },
        ],
        [
            'version'     => 237,
            'description' => 'Field reports of impassable ground: a team reports a point, the coordinator approves or rejects. Rows drawn by the coordinator are approved from the start.',
            'up' => function () {
                if (dbFetchOne("SHOW COLUMNS FROM mission_impassable_areas LIKE 'status'")) return;
                dbExecute(
                    "ALTER TABLE mission_impassable_areas
                        ADD COLUMN status VARCHAR(8) NOT NULL DEFAULT 'approved',
                        ADD COLUMN lat DECIMAL(10,7) NULL, ADD COLUMN lng DECIMAL(10,7) NULL,
                        ADD COLUMN radius_m SMALLINT UNSIGNED NULL,
                        ADD COLUMN photo_id INT UNSIGNED NULL,
                        ADD COLUMN client_uuid VARCHAR(64) NULL,
                        ADD COLUMN reviewed_by INT UNSIGNED NULL,
                        ADD COLUMN reviewed_at DATETIME NULL,
                        ADD UNIQUE KEY uk_impassable_report (mission_id, created_by, client_uuid)"
                );
            },
        ],
        [
            'version'     => 238,
            'description' => 'Multi-day search: ground marked as searched without GPS (mission_searched_areas) and sectors flagged to be continued.',
            'up' => function () {
                dbExecute(
                    "CREATE TABLE IF NOT EXISTS mission_searched_areas (
                        id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
                        mission_id INT UNSIGNED NOT NULL,
                        sector_id INT UNSIGNED NULL,
                        geo MEDIUMTEXT NOT NULL,
                        searched_day DATE NOT NULL,
                        created_by INT UNSIGNED NULL,
                        created_at DATETIME NOT NULL,
                        KEY idx_mission (mission_id),
                        CONSTRAINT fk_searched_mission FOREIGN KEY (mission_id) REFERENCES missions(id) ON DELETE CASCADE
                    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
                );
                if (!dbColumnExists('mission_search_sectors', 'continue_at')) {
                    dbExecute("ALTER TABLE mission_search_sectors ADD COLUMN continue_at DATETIME NULL, ADD COLUMN continue_by INT UNSIGNED NULL");
                }
            },
        ],

        [
            'version'     => 239,
            'description' => 'Call-out replies: per-recipient answer, channel and answer-link token, and closing of a call-out.',
            'up' => function () {
                dbExecute("ALTER TABLE mobilization_broadcast_recipients MODIFY COLUMN status ENUM('pending','delivered','failed') NOT NULL");
                if (!dbColumnExists('mobilization_broadcast_recipients', 'token')) {
                    dbExecute("ALTER TABLE mobilization_broadcast_recipients
                        ADD COLUMN channel ENUM('telegram','email') NULL,
                        ADD COLUMN token CHAR(48) NULL,
                        ADD COLUMN answer ENUM('yes','later','no') NULL,
                        ADD COLUMN answered_at DATETIME NULL,
                        ADD UNIQUE INDEX idx_mob_recipients_token (token)");
                }
                if (!dbColumnExists('mobilization_broadcasts', 'closed_at')) {
                    dbExecute("ALTER TABLE mobilization_broadcasts
                        ADD COLUMN closed_at DATETIME NULL,
                        ADD COLUMN closed_by INT UNSIGNED NULL");
                }
            },
        ],

        [
            'version'     => 240,
            'description' => 'Footprint video: popup state and public share links.',
            'up' => function () {
                dbExecute("CREATE TABLE IF NOT EXISTS `footprint_state` (
                        `user_id` INT UNSIGNED NOT NULL,
                        `year` SMALLINT UNSIGNED NOT NULL,
                        `popup_count` TINYINT UNSIGNED NOT NULL DEFAULT 0,
                        `watched_at` DATETIME NULL,
                        PRIMARY KEY (`user_id`, `year`),
                        FOREIGN KEY (`user_id`) REFERENCES `users`(`id`) ON DELETE CASCADE
                    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
                dbExecute("CREATE TABLE IF NOT EXISTS `footprint_shares` (
                        `user_id` INT UNSIGNED NOT NULL,
                        `year` SMALLINT UNSIGNED NOT NULL,
                        `token` CHAR(32) NOT NULL,
                        `data` MEDIUMTEXT NOT NULL,
                        `image` MEDIUMBLOB NULL,
                        `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                        PRIMARY KEY (`user_id`, `year`),
                        UNIQUE KEY `uq_footprint_token` (`token`),
                        FOREIGN KEY (`user_id`) REFERENCES `users`(`id`) ON DELETE CASCADE
                    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
            },
        ],

    ];
    // ────────────────────────────────────────────────────────────────────────

    $highest = $currentVersion;

    foreach ($migrations as $migration) {
        if ($migration['version'] <= $currentVersion) {
            continue; // already applied
        }

        try {
            ($migration['up'])();
            $highest = max($highest, $migration['version']);
        } catch (Throwable $e) {
            // Throwable, not Exception — a stuck migration that throws a
            // plain Error (TypeError, ArgumentCountError, etc.) instead of
            // an Exception subtype would otherwise bypass this catch
            // entirely and fatal the whole page, not just fail gracefully.
            // Log but don't crash the app — migration will retry after cooldown
            error_log(
                "[migrations] Failed migration v{$migration['version']} " .
                "({$migration['description']}): " . $e->getMessage()
            );
            // Record failure time (for cooldown) + the actual message
            // (diagnostic only, readable via _dbcheck.php — this app has no
            // server-log access from the deploy side, so this is the only
            // way to see WHY a migration is stuck without guessing).
            try {
                dbExecute(
                    "INSERT INTO settings (setting_key, setting_value, updated_at)
                     VALUES ('migration_last_error', ?, NOW())
                     ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value), updated_at = NOW()",
                    ['v' . $migration['version'] . ': ' . $e->getMessage()]
                );
            } catch (Throwable $ignore) {}
            try {
                dbExecute(
                    "INSERT INTO settings (setting_key, setting_value, updated_at)
                     VALUES ('migration_last_failure', ?, NOW())
                     ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value), updated_at = NOW()",
                    [(string)time()]
                );
            } catch (Exception $ignore) {}
            break; // stop at the first failure so order is preserved
        }
    }

    // Persist the highest successfully applied version
    if ($highest > $currentVersion) {
        dbExecute(
            "INSERT INTO settings (setting_key, setting_value, updated_at)
             VALUES ('db_schema_version', ?, NOW())
             ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value), updated_at = NOW()",
            [(string) $highest]
        );
    }
} // end function runSchemaMigrations
} // end function_exists check

// Run on every request (fast: single SELECT if already up-to-date)
runSchemaMigrations();
