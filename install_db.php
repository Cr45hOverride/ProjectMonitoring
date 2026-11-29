<?php
/**
 * KISMEC Intern Task & Project Monitoring System
 * Interactive Database & Sample Data Installer (install_db.php)
 */

declare(strict_types=1);

require_once __DIR__ . '/config/setting.php';

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

if (empty($_SESSION['install_csrf'])) {
    $_SESSION['install_csrf'] = bin2hex(random_bytes(32));
}
$csrfToken = $_SESSION['install_csrf'];

$step = $_SESSION['install_step'] ?? 1;
$error = '';
$warning = '';
$configUpdated = false;
$installedAccounts = [];
$installSummary = '';

// Form defaults
$formHost = $_POST['db_host'] ?? ($_SESSION['install_db']['host'] ?? 'localhost');
$formPort = $_POST['db_port'] ?? ($_SESSION['install_db']['port'] ?? '3306');
$formUser = $_POST['db_user'] ?? ($_SESSION['install_db']['user'] ?? 'root');
$formPass = $_POST['db_pass'] ?? ($_SESSION['install_db']['pass'] ?? '');
$formName = $_POST['db_name'] ?? ($_SESSION['install_db']['name'] ?? 'intern');
$overwriteTables = isset($_POST['overwrite_tables']);

/**
 * Connect to MySQL server and select/create target database.
 */
function connectInstallerDb(string $host, string $port, string $user, string $pass, string $dbName, bool $createIfMissing = true): PDO
{
    $options = [
        PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES   => false,
    ];

    $safeDb = str_replace('`', '``', $dbName);

    if ($createIfMissing) {
        try {
            $serverPdo = new PDO("mysql:host={$host};port={$port};charset=utf8mb4", $user, $pass, $options);
            $serverPdo->exec("CREATE DATABASE IF NOT EXISTS `{$safeDb}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
        } catch (PDOException $e) {
            // On cPanel, CREATE DATABASE is often restricted; fall back to connecting directly to pre-created DB.
        }
    }

    $pdo = new PDO("mysql:host={$host};port={$port};dbname={$dbName};charset=utf8mb4", $user, $pass, $options);
    $pdo->exec("SET NAMES utf8mb4 COLLATE utf8mb4_unicode_ci, time_zone = '+08:00'");
    return $pdo;
}

/**
 * Update config/db.php credentials cleanly if writable.
 */
function syncDbConfigFile(string $host, string $port, string $user, string $pass, string $dbName): bool
{
    $configPath = __DIR__ . '/config/db.php';
    if (!is_file($configPath) || !is_writable($configPath)) {
        return false;
    }

    $content = file_get_contents($configPath);
    if ($content === false) {
        return false;
    }

    $replacements = [
        '/^\$dbHost\s*=\s*.*?;/m' => '$dbHost = ' . var_export($host, true) . ';',
        '/^\$dbName\s*=\s*.*?;/m' => '$dbName = ' . var_export($dbName, true) . ';',
        '/^\$dbUser\s*=\s*.*?;/m' => '$dbUser = ' . var_export($user, true) . ';',
        '/^\$dbPass\s*=\s*.*?;/m' => '$dbPass = ' . var_export($pass, true) . ';',
        '/^\$dbPort\s*=\s*.*?;/m' => '$dbPort = ' . var_export($port, true) . ';',
    ];

    $updated = preg_replace(array_keys($replacements), array_values($replacements), $content);
    if ($updated === null) {
        return false;
    }

    return file_put_contents($configPath, $updated) !== false;
}

/**
 * Exact 5-table schema matching live XAMPP MySQL structure.
 */
function installSchemaTables(PDO $pdo, bool $dropExisting): void
{
    $pdo->exec('SET FOREIGN_KEY_CHECKS = 0');

    if ($dropExisting) {
        $pdo->exec('DROP TABLE IF EXISTS `budget_requests`');
        $pdo->exec('DROP TABLE IF EXISTS `task_media`');
        $pdo->exec('DROP TABLE IF EXISTS `task_process_logs`');
        $pdo->exec('DROP TABLE IF EXISTS `tasks`');
        $pdo->exec('DROP TABLE IF EXISTS `users`');
    }

    $pdo->exec("
        CREATE TABLE `users` (
          `user_id` int(11) NOT NULL AUTO_INCREMENT,
          `full_name` varchar(150) NOT NULL,
          `email` varchar(150) NOT NULL,
          `password_hash` varchar(255) NOT NULL,
          `role` enum('admin','manager','hod','supervisor','staff','intern') NOT NULL,
          `department` varchar(100) DEFAULT NULL,
          `supervisor_id` int(11) DEFAULT NULL,
          `intern_start_date` date DEFAULT NULL,
          `intern_end_date` date DEFAULT NULL,
          `status` enum('active','inactive') NOT NULL DEFAULT 'active',
          `created_at` datetime NOT NULL DEFAULT current_timestamp(),
          PRIMARY KEY (`user_id`),
          UNIQUE KEY `email` (`email`),
          KEY `idx_users_role` (`role`),
          KEY `idx_users_supervisor_id` (`supervisor_id`),
          KEY `idx_users_status` (`status`),
          CONSTRAINT `fk_users_supervisor` FOREIGN KEY (`supervisor_id`) REFERENCES `users` (`user_id`) ON DELETE SET NULL ON UPDATE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ");

    $pdo->exec("
        CREATE TABLE `tasks` (
          `task_id` int(11) NOT NULL AUTO_INCREMENT,
          `title` varchar(255) NOT NULL,
          `description` text DEFAULT NULL,
          `supervisor_id` int(11) NOT NULL,
          `intern_id` int(11) NOT NULL,
          `current_stage` enum('ASSIGNED','PLANNING','BUDGET_PENDING','BUDGET_APPROVED','IN_EXECUTION','REVISION_REQUIRED','COMPLETED_PENDING_REVIEW','APPROVED') NOT NULL DEFAULT 'ASSIGNED',
          `priority` enum('low','medium','high') NOT NULL DEFAULT 'medium',
          `start_date` datetime NOT NULL,
          `due_date` datetime NOT NULL,
          `completed_at` datetime DEFAULT NULL,
          `approved_at` datetime DEFAULT NULL,
          `created_at` datetime NOT NULL DEFAULT current_timestamp(),
          PRIMARY KEY (`task_id`),
          KEY `idx_tasks_supervisor` (`supervisor_id`),
          KEY `idx_tasks_intern` (`intern_id`),
          KEY `idx_tasks_stage` (`current_stage`),
          KEY `idx_tasks_due_date` (`due_date`),
          CONSTRAINT `fk_tasks_intern` FOREIGN KEY (`intern_id`) REFERENCES `users` (`user_id`) ON DELETE CASCADE ON UPDATE CASCADE,
          CONSTRAINT `fk_tasks_supervisor` FOREIGN KEY (`supervisor_id`) REFERENCES `users` (`user_id`) ON DELETE CASCADE ON UPDATE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ");

    $pdo->exec("
        CREATE TABLE `task_process_logs` (
          `log_id` int(11) NOT NULL AUTO_INCREMENT,
          `task_id` int(11) NOT NULL,
          `actor_id` int(11) NOT NULL,
          `stage_name` varchar(50) NOT NULL,
          `remarks` text DEFAULT NULL,
          `reference_urls` text DEFAULT NULL,
          `logged_at` timestamp NOT NULL DEFAULT current_timestamp(),
          PRIMARY KEY (`log_id`),
          KEY `idx_logs_task` (`task_id`),
          KEY `idx_logs_actor` (`actor_id`),
          CONSTRAINT `fk_logs_actor` FOREIGN KEY (`actor_id`) REFERENCES `users` (`user_id`) ON DELETE CASCADE ON UPDATE CASCADE,
          CONSTRAINT `fk_logs_task` FOREIGN KEY (`task_id`) REFERENCES `tasks` (`task_id`) ON DELETE CASCADE ON UPDATE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ");

    $pdo->exec("
        CREATE TABLE `task_media` (
          `media_id` int(11) NOT NULL AUTO_INCREMENT,
          `log_id` int(11) NOT NULL,
          `file_path` varchar(255) NOT NULL,
          `file_type` enum('image','video') NOT NULL,
          `uploaded_at` datetime NOT NULL DEFAULT current_timestamp(),
          PRIMARY KEY (`media_id`),
          KEY `idx_media_log` (`log_id`),
          CONSTRAINT `fk_media_log` FOREIGN KEY (`log_id`) REFERENCES `task_process_logs` (`log_id`) ON DELETE CASCADE ON UPDATE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ");

    $pdo->exec("
        CREATE TABLE `budget_requests` (
          `budget_id` int(11) NOT NULL AUTO_INCREMENT,
          `task_id` int(11) NOT NULL,
          `amount` decimal(10,2) NOT NULL,
          `justification` text NOT NULL,
          `status` enum('pending','approved','rejected') NOT NULL DEFAULT 'pending',
          `reviewed_by` int(11) DEFAULT NULL,
          `requested_at` datetime NOT NULL DEFAULT current_timestamp(),
          `reviewed_at` datetime DEFAULT NULL,
          PRIMARY KEY (`budget_id`),
          KEY `idx_budget_task` (`task_id`),
          KEY `idx_budget_reviewer` (`reviewed_by`),
          KEY `idx_budget_status` (`status`),
          CONSTRAINT `fk_budget_reviewer` FOREIGN KEY (`reviewed_by`) REFERENCES `users` (`user_id`) ON DELETE SET NULL ON UPDATE CASCADE,
          CONSTRAINT `fk_budget_task` FOREIGN KEY (`task_id`) REFERENCES `tasks` (`task_id`) ON DELETE CASCADE ON UPDATE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ");

    $pdo->exec('SET FOREIGN_KEY_CHECKS = 1');
}

/**
 * Seed sample dataset exported from XAMPP MySQL.
 */
function seedSampleData(PDO $pdo, bool $includeAllSamples): array
{
    $pdo->exec('SET FOREIGN_KEY_CHECKS = 0');

    if (!$includeAllSamples) {
        $adminHash = '$2y$10$zHCKgLMtxLiR/c.xowj2d.3ICZ6N.MKNA7PQ.Kf/kk2ld/VB/n0rS';
        $stmt = $pdo->prepare("
            INSERT INTO `users` (`user_id`, `full_name`, `email`, `password_hash`, `role`, `department`, `supervisor_id`, `intern_start_date`, `intern_end_date`, `status`, `created_at`)
            VALUES (1, 'System Administrator', 'admin@kismec.org.my', :hash, 'admin', 'Centre Management & IT', NULL, NULL, NULL, 'active', NOW())
        ");
        $stmt->execute([':hash' => $adminHash]);
        $pdo->exec('SET FOREIGN_KEY_CHECKS = 1');

        return [
            ['role' => 'admin', 'name' => 'System Administrator', 'email' => 'admin@kismec.org.my', 'password' => 'Admin@123'],
        ];
    }

    $pdo->exec("
        INSERT INTO `users` (`user_id`, `full_name`, `email`, `password_hash`, `role`, `department`, `supervisor_id`, `intern_start_date`, `intern_end_date`, `status`, `created_at`) VALUES
        (1, 'System Administrator', 'admin@kismec.org.my', '\$2y\$10\$zHCKgLMtxLiR/c.xowj2d.3ICZ6N.MKNA7PQ.Kf/kk2ld/VB/n0rS', 'admin', 'Centre Management & IT', NULL, NULL, NULL, 'active', '2026-11-20 08:49:06'),
        (2, 'Ir. Ahmad Zulkifli Bin Othman', 'supervisor@kismec.org.my', '\$2y\$10\$E4r1uNpgZg1dCrmcZGKSyuNasJ9q9fiIUJ3U9bVF6Als4P7npdQAO', 'supervisor', 'Smart Automation & IoT', NULL, NULL, NULL, 'active', '2026-11-20 08:49:06'),
        (3, 'Nurul Aisyah Binti Razak', 'intern@kismec.org.my', '\$2y\$10\$5TgbR.I9ingyhFbCMslNWeBfzV7eEBcm8vIAAUI127dkl7dMRJvd.', 'intern', 'Smart Automation & IoT', 2, '2026-09-01', '2027-02-28', 'active', '2026-11-20 08:49:06'),
        (4, 'Muhammad Danial Bin Hafiz', 'danial@kismec.org.my', '\$2y\$10\$qQo79vj9sjZ1iJzg/MuJ1.a4Ue/yPcrzSZfj6M6wnqqUuYn5BbVn.', 'intern', 'Smart Automation & IoT', 2, '2026-10-01', '2027-03-31', 'active', '2026-11-20 08:49:06'),
        (5, 'Siti Aminah Binti Yusof', 'aminah@kismec.org.my', '\$2y\$10\$iX4iNO8cVPvOIU4Ak9hBE.nrG/fOU3a6o.V3vsK/NUU561R.XiGQC', 'staff', 'Training & Technical Operations', NULL, NULL, NULL, 'active', '2026-11-20 09:20:08'),
        (6, 'Azwin', 'azwin@kismec.org.my', '\$2y\$10\$3.AbN5GKuQ6b5ZGG4kzaj.jNra8wbXTc.pusGE/f./r/oHTBZBpQu', 'supervisor', 'TD9', 10, '2026-11-20', NULL, 'active', '2026-11-20 10:40:14'),
        (7, 'Kamal Hidayat', 'hidayat@kamalharmoni.com', '\$2y\$10\$SrJ0i2pJqQMDnkxxAG83G.6PCoL/rl8TJ7wBxaEoGj8edUg2.AFuG', 'intern', 'TD1', 6, '2026-11-16', '2027-04-30', 'active', '2026-11-20 10:41:09'),
        (8, 'Ts. Mohd Fairuz Bin Ariffin', 'manager@kismec.org.my', '\$2y\$10\$TK1P/x2YyQ6.YyC/FswfTeodJ/kvMeaOpmwZioPn5/0aej0sOnwlS', 'manager', 'Technical & Engineering Division', NULL, NULL, NULL, 'active', '2026-11-25 15:27:19'),
        (9, 'Dr. Norazlina Binti Hashim', 'hod_td9@kismec.org.my', '\$2y\$10\$95EJRf98XE6Ot3F.tgODuuz3MPpIDgicJfLtyJ2EOkUFNJUZIu5..', 'hod', 'TD9', 8, NULL, NULL, 'active', '2026-11-25 15:27:19'),
        (10, 'kamal Harmoni', 'kamal@kismec.org.my', '\$2y\$10\$2wqVnFk3XfCBr10nUFlxqOZ5PqMKL1QDLCLp4d8XFiPJwVKzT.HJ.', 'manager', '', NULL, '2026-11-25', NULL, 'active', '2026-11-25 17:19:37')
    ");

    $pdo->exec("
        INSERT INTO `tasks` (`task_id`, `title`, `description`, `supervisor_id`, `intern_id`, `current_stage`, `priority`, `start_date`, `due_date`, `completed_at`, `approved_at`, `created_at`) VALUES
        (1, 'Industrial IoT Edge Gateway Setup & Modbus RTU Integration', 'Configure Raspberry Pi 4 CM4 carrier board with RS-485 Modbus RTU interface to poll factory floor energy meters and transmit telemetry via MQTT to KISMEC cloud broker.', 2, 3, 'IN_EXECUTION', 'high', '2026-11-10 09:00:00', '2026-11-28 17:00:00', NULL, NULL, '2026-11-10 09:00:00'),
        (2, 'Festo Pneumatics Training Rig Pressure Calibration & Valve Leakage Audit', 'Perform systematic 6-bar pressure leak tests across all double-acting cylinders, 5/2 solenoid valves, and lubricator units in Lab 3.', 2, 4, 'COMPLETED_PENDING_REVIEW', 'medium', '2026-11-15 08:30:00', '2026-11-21 17:00:00', '2026-11-19 16:20:00', NULL, '2026-11-15 08:30:00'),
        (3, 'Siemens S7-1200 WinCC HMI Animation & Alarm Banner Development', 'Develop 7-inch touch panel graphics for batch processing mixing tank, including low-level interlocks and high-temperature visual alarms.', 2, 3, 'APPROVED', 'medium', '2026-11-01 09:00:00', '2026-11-15 17:00:00', '2026-11-14 15:00:00', '2026-11-15 11:00:00', '2026-11-01 09:00:00'),
        (5, 'Design and Development of an Offline Smartphone-Based Robot Control System', 'This project focuses on the design and development of a smartphone-based robot control system that operates without an internet connection. The system enables users to remotely control a mobile robot through a smartphone using local wireless communication technology, such as Bluetooth or Wi-Fi Direct. The robot will respond to commands from a mobile application to perform basic movements, including forward, backward, left, and right navigation. The project aims to provide an affordable, user-friendly, and reliable robotic control solution suitable for educational, research, and practical applications.', 6, 7, 'IN_EXECUTION', 'medium', '2026-11-18 08:30:00', '2026-12-11 10:42:00', NULL, NULL, '2026-11-20 10:47:57'),
        (7, 'TD9 Lab Automation Architecture Setup', 'Architect and deploy industrial IoT and PLC stations for TD9 division under HOD oversight.', 9, 6, 'IN_EXECUTION', 'high', '2026-11-25 00:00:00', '2026-12-09 00:00:00', NULL, NULL, '2026-11-25 15:27:19'),
        (8, 'xxxx', 'ZZX', 8, 9, 'ASSIGNED', 'medium', '2026-11-25 17:20:36', '2026-11-25 17:20:36', NULL, NULL, '2026-11-25 17:21:06')
    ");

    $pdo->exec("
        INSERT INTO `task_process_logs` (`log_id`, `task_id`, `actor_id`, `stage_name`, `remarks`, `reference_urls`, `logged_at`) VALUES
        (1, 1, 2, 'ASSIGNED', 'Assigned task to Nurul Aisyah. Please prepare the schematic diagram and hardware bill of materials.', NULL, '2026-11-10 09:15:00'),
        (2, 1, 3, 'PLANNING', 'Reviewed technical requirements. Drafted the Modbus polling architecture, baud rate specs (9600 8N1), and MQTT JSON payload schema.', NULL, '2026-11-12 11:30:00'),
        (3, 1, 3, 'BUDGET_PENDING', 'Requested budget of RM 350.00 for isolated RS-485 transceiver HAT and DIN-rail 24V power supply module.', NULL, '2026-11-13 14:00:00'),
        (4, 1, 2, 'BUDGET_APPROVED', 'Approved budget request. WaveShare RS-485 HAT acquired from KISMEC central engineering inventory. Updated inventory tag #KISMEC-INV-882.', 'https://kismec.org.my/inventory/track?tag=KISMEC-INV-882', '2026-11-14 10:00:00'),
        (5, 1, 3, 'IN_EXECUTION', 'Soldered headers on RS-485 HAT, flashed Debian Bookworm Lite, and successfully communicated with test Schneider energy meter via Python pymodbus.', 'https://github.com/kismec/iot-modbus-gateway\nhttps://kismec.org.my/docs/edge-gateway-spec.pdf', '2026-11-18 16:45:00'),
        (6, 2, 2, 'ASSIGNED', 'Assigned pneumatic rig maintenance and safety pressure drop testing.', NULL, '2026-11-15 08:45:00'),
        (7, 2, 4, 'PLANNING', 'Created calibration checklist following ISO 19973 pneumatic safety standards.', 'https://test.com\r\nhttps://kamalharmoni.com', '2026-11-16 10:15:00'),
        (8, 2, 4, 'IN_EXECUTION', 'Pressurized 8 test circuits to 6.2 bar. Replaced two worn O-rings on Cylinder C3.', NULL, '2026-11-18 14:30:00'),
        (9, 2, 4, 'COMPLETED_PENDING_REVIEW', 'All tests completed. Pressure drop over 60 minutes held strictly below 0.05 bar. Ready for supervisor inspection.', 'https://iso.org/standard/19973-pneumatic-fluid-power.html', '2026-11-19 16:20:00'),
        (10, 3, 2, 'ASSIGNED', 'Assigned HMI screen project for Training Cell B.', NULL, '2026-11-01 09:30:00'),
        (11, 3, 3, 'PLANNING', 'Created screen hierarchy, alarm table, and tag mapping for DB10 PLC variables.', NULL, '2026-11-03 14:00:00'),
        (12, 3, 3, 'IN_EXECUTION', 'Finished graphical layouts in TIA Portal V18 WinCC Advanced.', NULL, '2026-11-08 17:00:00'),
        (13, 3, 3, 'COMPLETED_PENDING_REVIEW', 'HMI runtime tested with PLC hardware simulation. All alarms latch properly.', NULL, '2026-11-14 15:00:00'),
        (14, 3, 2, 'APPROVED', 'Excellent work. Color-coding matches KISMEC training guidelines. Approved and signed off.', NULL, '2026-11-15 11:00:00'),
        (15, 1, 3, 'IN_EXECUTION', 'fgfghdfghdfghg', NULL, '2026-11-20 08:55:22'),
        (16, 1, 3, 'IN_EXECUTION', 'tttttttt eeeeeeeee', NULL, '2026-11-20 08:55:40'),
        (17, 1, 3, 'IN_EXECUTION', 'zzzzz', NULL, '2026-11-20 08:58:50'),
        (19, 1, 3, 'IN_EXECUTION', 'Testing Modbus multi-drop loop. Corrected baud rate to 19200 8N1 after oscilloscope waveform check.', 'https://github.com/kismec/iot-edge-firmware-v2\nhttps://kismec.org.my/downloads/sensor-datasheet-revB.pdf', '2026-11-20 09:10:37'),
        (20, 5, 1, 'ASSIGNED', 'Task created and assigned to intern with Medium priority.', NULL, '2026-11-18 10:47:00'),
        (21, 1, 3, 'IN_EXECUTION', 'Delayed logging: Calibrated RS-485 transceiver termination resistors (120 Ohm) on bench rig (corrected time).', 'https://kismec.org.my/specs/modbus-termination-guide.pdf', '2026-11-18 15:45:00'),
        (23, 5, 7, 'PLANNING', 'Concept design\r\nrobot (Car), 2 motor link to motor controller, Brain using ESP32. enable self Access Point.\r\n\r\nMobile Phone connect to Robot Access Point, and open url, gui controller will appear', 'https://my.cytron.io/p-maker-drive-simplifying-h-bridge-motor-driver-for-beginner\r\nhttps://my.cytron.io/p-tt-motor-with-wheel-kits', '2026-11-18 11:27:00'),
        (24, 5, 7, 'BUDGET_PENDING', 'All part purched from https://my.cytron.io/', 'https://my.cytron.io/', '2026-11-19 15:36:00'),
        (25, 5, 6, 'BUDGET_APPROVED', 'Please purchase and claim', NULL, '2026-11-19 17:40:00'),
        (26, 5, 7, 'IN_EXECUTION', 'Coding in progress. Using online AI', 'https://www.schematik.io/', '2026-11-20 11:40:38'),
        (29, 7, 6, 'PLANNING', 'Submitting project plan and architectural blueprints for TD9 lab setup.', NULL, '2026-11-25 15:27:30'),
        (30, 7, 6, 'PLANNING', 'Submitting project plan and architectural blueprints for TD9 lab setup.', NULL, '2026-11-25 15:27:43'),
        (31, 7, 9, 'BUDGET_APPROVED', 'Budget approved by HOD Dr. Norazlina. Proceed to procurement and deployment.', NULL, '2026-11-25 15:27:43'),
        (32, 8, 10, 'ASSIGNED', 'Task created and assigned to intern with Medium priority.', NULL, '2026-11-25 17:21:06')
    ");

    $pdo->exec("
        INSERT INTO `task_media` (`media_id`, `log_id`, `file_path`, `file_type`, `uploaded_at`) VALUES
        (1, 17, 'uploads/evidence/2026/11/evidence_1795136330_e1f869797d76.jpeg', 'image', '2026-11-20 08:58:50'),
        (2, 23, 'uploads/evidence/2026/11/evidence_1795145688_77950f82118b.webp', 'image', '2026-11-20 11:34:48'),
        (3, 24, 'uploads/evidence/2026/11/evidence_1795145988_de0d8d9dae2e.jpg', 'image', '2026-11-20 11:39:48')
    ");

    $pdo->exec("
        INSERT INTO `budget_requests` (`budget_id`, `task_id`, `amount`, `justification`, `status`, `reviewed_by`, `requested_at`, `reviewed_at`) VALUES
        (1, 1, 350.00, 'Purchase of 1x Waveshare Industrial RS-485 CAN HAT with digital isolation and 1x MeanWell 24V 2.5A DIN-rail power unit.', 'approved', 2, '2026-11-13 14:00:00', '2026-11-14 10:00:00'),
        (2, 5, 100.00, '- 2 x TT Motor with Wheel Bundles. RM 32.00\r\n- 1 Motor controller RM 20.00\r\n- Esp32 - Inhouse\r\n- Board - Inhouse\r\n- Enclosure RM 30.00\r\n- connectivity RM20.00', 'approved', 6, '2026-11-20 11:39:48', '2026-11-19 17:40:00'),
        (3, 7, 850.00, 'Procurement of IoT gateway, industrial sensors, and PLC comm cards.', 'approved', 9, '2026-11-25 15:27:43', '2026-11-25 15:27:43')
    ");

    $pdo->exec('SET FOREIGN_KEY_CHECKS = 1');

    return [
        ['role' => 'admin',      'name' => 'System Administrator',         'email' => 'admin@kismec.org.my',      'password' => 'Admin@123'],
        ['role' => 'manager',    'name' => 'Ts. Mohd Fairuz Bin Ariffin',  'email' => 'manager@kismec.org.my',    'password' => 'Manager@123'],
        ['role' => 'hod',        'name' => 'Dr. Norazlina Binti Hashim',   'email' => 'hod_td9@kismec.org.my',    'password' => 'Hod@123'],
        ['role' => 'supervisor', 'name' => 'Ir. Ahmad Zulkifli Bin Othman','email' => 'supervisor@kismec.org.my', 'password' => 'Supervisor@123'],
        ['role' => 'supervisor', 'name' => 'Azwin',                        'email' => 'azwin@kismec.org.my',      'password' => 'Custom (use Forgot Password to reset)'],
        ['role' => 'staff',      'name' => 'Siti Aminah Binti Yusof',      'email' => 'aminah@kismec.org.my',     'password' => 'Staff@123'],
        ['role' => 'intern',     'name' => 'Nurul Aisyah Binti Razak',     'email' => 'intern@kismec.org.my',     'password' => 'Intern@123'],
        ['role' => 'intern',     'name' => 'Muhammad Danial Bin Hafiz',    'email' => 'danial@kismec.org.my',     'password' => 'Intern@123'],
        ['role' => 'intern',     'name' => 'Kamal Hidayat',                'email' => 'hidayat@kamalharmoni.com', 'password' => 'Custom (use Forgot Password to reset)'],
        ['role' => 'manager',    'name' => 'kamal Harmoni',                'email' => 'kamal@kismec.org.my',      'password' => 'Custom (use Forgot Password to reset)'],
    ];
}

// Handle POST Actions
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $postedCsrf = $_POST['csrf_token'] ?? '';
    $action = $_POST['action'] ?? '';

    if (!hash_equals($csrfToken, $postedCsrf)) {
        $error = 'Invalid security token. Please refresh the page and try again.';
    } elseif ($action === 'restart') {
        unset($_SESSION['install_step'], $_SESSION['install_db'], $_SESSION['install_config_updated'], $_SESSION['install_accounts'], $_SESSION['install_summary']);
        $step = 1;
    } elseif ($action === 'install_schema') {
        $host = trim($_POST['db_host'] ?? '');
        $port = trim($_POST['db_port'] ?? '3306') ?: '3306';
        $user = trim($_POST['db_user'] ?? '');
        $pass = (string) ($_POST['db_pass'] ?? '');
        $dbName = trim($_POST['db_name'] ?? '');

        if ($host === '' || $user === '' || $dbName === '') {
            $error = 'Host, Username, and Database Name are required.';
        } else {
            try {
                $pdo = connectInstallerDb($host, $port, $user, $pass, $dbName, true);
                $existingTables = $pdo->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN);

                if (!empty($existingTables) && !$overwriteTables) {
                    $warning = 'Database "' . $dbName . '" already contains tables (' . implode(', ', $existingTables) . '). Tick "Overwrite existing tables" below to replace them cleanly.';
                } else {
                    installSchemaTables($pdo, !empty($existingTables));
                    $_SESSION['install_db'] = [
                        'host' => $host,
                        'port' => $port,
                        'user' => $user,
                        'pass' => $pass,
                        'name' => $dbName,
                    ];
                    $_SESSION['install_config_updated'] = false;
                    $_SESSION['install_step'] = 2;
                    $step = 2;
                }
            } catch (PDOException $e) {
                $error = 'Database error: ' . $e->getMessage();
            }
        }
    } elseif ($action === 'seed_data') {
        $dbCfg = $_SESSION['install_db'] ?? null;
        if (!$dbCfg) {
            $step = 1;
            $error = 'Session expired. Please enter your database credentials again.';
        } else {
            $insertSamples = (($_POST['sample_choice'] ?? '') === 'yes');
            try {
                $pdo = connectInstallerDb(
                    $dbCfg['host'],
                    $dbCfg['port'],
                    $dbCfg['user'],
                    $dbCfg['pass'],
                    $dbCfg['name'],
                    false
                );
                $installedAccounts = seedSampleData($pdo, $insertSamples);
                $installSummary = $insertSamples
                    ? 'Database schema and full sample dataset (10 users, 6 tasks, 28 logs, 3 media entries, 3 budget requests) installed.'
                    : 'Database schema and default Administrator account installed (clean setup).';
                $_SESSION['install_accounts'] = $installedAccounts;
                $_SESSION['install_summary'] = $installSummary;
                $_SESSION['install_step'] = 3;
                $step = 3;
            } catch (PDOException $e) {
                $error = 'Failed to insert data: ' . $e->getMessage();
                $step = 2;
            }
        }
    } elseif ($action === 'update_config_file') {
        $dbCfg = $_SESSION['install_db'] ?? null;
        $installedAccounts = $_SESSION['install_accounts'] ?? [];
        $installSummary = $_SESSION['install_summary'] ?? '';
        if (!$dbCfg) {
            $step = 1;
            $error = 'Session expired. Please enter your database credentials again.';
        } else {
            $configUpdated = syncDbConfigFile(
                $dbCfg['host'],
                $dbCfg['port'],
                $dbCfg['user'],
                $dbCfg['pass'],
                $dbCfg['name']
            );
            $_SESSION['install_config_updated'] = $configUpdated;
            if (!$configUpdated) {
                $error = 'Unable to write to config/db.php (check file permissions). Please copy the connection settings below manually.';
            }
            $step = 3;
        }
    }
}

if ($step === 3 && empty($installedAccounts)) {
    $installedAccounts = $_SESSION['install_accounts'] ?? [];
    $installSummary = $_SESSION['install_summary'] ?? '';
    $configUpdated = (bool) ($_SESSION['install_config_updated'] ?? false);
}
$savedDb = $_SESSION['install_db'] ?? ['host' => $formHost, 'port' => $formPort, 'user' => $formUser, 'pass' => $formPass, 'name' => $formName];
?>
<!DOCTYPE html>
<html lang="en">

<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0, maximum-scale=5.0, viewport-fit=cover">
  <title>Database Installer | <?= APP_NAME ?></title>

  <link rel="preconnect" href="https://fonts.googleapis.com">
  <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
  <link href="https://fonts.googleapis.com/css2?family=Plus+Jakarta+Sans:wght@400;500;600;700;800&display=swap"
    rel="stylesheet">
  <link rel="stylesheet" href="<?= BASE_URL ?>/assets/css/glass.css">

  <style>
    .installer-container {
      min-height: 100vh;
      display: flex;
      align-items: center;
      justify-content: center;
      padding: 1.5rem;
    }

    .installer-card {
      max-width: 780px;
      width: 100%;
      background: rgba(15, 23, 42, 0.78);
      backdrop-filter: blur(16px);
      -webkit-backdrop-filter: blur(16px);
      border: 1px solid rgba(255, 255, 255, 0.2);
      border-radius: 20px;
      box-shadow: 0 25px 50px -12px rgba(0, 0, 0, 0.6);
      padding: 2.25rem;
    }

    .step-badges {
      display: flex;
      gap: 0.75rem;
      justify-content: center;
      margin-bottom: 1.75rem;
      flex-wrap: wrap;
    }

    .step-badge {
      font-size: 0.78rem;
      font-weight: 700;
      padding: 0.35rem 0.85rem;
      border-radius: 999px;
      border: 1px solid rgba(255, 255, 255, 0.15);
      color: var(--text-muted);
      background: rgba(255, 255, 255, 0.04);
    }

    .step-badge.active {
      color: #fff;
      background: rgba(99, 102, 241, 0.35);
      border-color: #6366f1;
    }

    .step-badge.done {
      color: #86efac;
      background: rgba(34, 197, 94, 0.15);
      border-color: rgba(34, 197, 94, 0.4);
    }

    .grid-2 {
      display: grid;
      grid-template-columns: 1fr 1fr;
      gap: 1rem;
    }

    .cred-table-wrap {
      overflow-x: auto;
      margin-top: 1rem;
      border-radius: 12px;
      border: 1px solid rgba(255, 255, 255, 0.15);
    }

    .cred-table {
      width: 100%;
      border-collapse: collapse;
      font-size: 0.85rem;
    }

    .cred-table th,
    .cred-table td {
      padding: 0.65rem 0.85rem;
      text-align: left;
      border-bottom: 1px solid rgba(255, 255, 255, 0.08);
    }

    .cred-table th {
      background: rgba(255, 255, 255, 0.06);
      color: #cbd5e1;
      font-weight: 700;
      font-size: 0.75rem;
      text-transform: uppercase;
      letter-spacing: 0.04em;
    }

    @media (max-width: 640px) {
      .grid-2 {
        grid-template-columns: 1fr;
      }

      .installer-card {
        padding: 1.5rem 1.25rem;
      }
    }
  </style>
</head>

<body>
  <div class="installer-container">
    <div class="installer-card">
      <div style="text-align:center;margin-bottom:1.5rem;">
        <h1 style="font-size:1.5rem;font-weight:800;color:#fff;letter-spacing:-0.02em;">Database Setup Wizard</h1>
        <p style="font-size:0.85rem;color:var(--text-muted);margin-top:0.35rem;"><?= APP_NAME ?></p>
      </div>

      <div class="step-badges">
        <span class="step-badge <?= $step === 1 ? 'active' : ($step > 1 ? 'done' : '') ?>">1. Connection &amp; Schema</span>
        <span class="step-badge <?= $step === 2 ? 'active' : ($step > 2 ? 'done' : '') ?>">2. Sample Data</span>
        <span class="step-badge <?= $step === 3 ? 'active' : '' ?>">3. Complete &amp; Credentials</span>
      </div>

      <?php if (!empty($error)): ?>
        <div class="glass-toast error" style="margin-bottom:1.25rem;animation:none;max-width:none;">
          <?= htmlspecialchars($error) ?>
        </div>
      <?php endif; ?>

      <?php if (!empty($warning)): ?>
        <div class="glass-toast warning" style="margin-bottom:1.25rem;animation:none;max-width:none;background:rgba(245,158,11,0.18);border-color:rgba(245,158,11,0.45);color:#fde68a;">
          <?= htmlspecialchars($warning) ?>
        </div>
      <?php endif; ?>

      <?php if ($step === 1): ?>
        <form method="POST" action="<?= BASE_URL ?>/install_db.php">
          <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken) ?>">
          <input type="hidden" name="action" value="install_schema">

          <div class="grid-2">
            <div class="form-group">
              <label class="form-label" for="db_host">Database Host</label>
              <input type="text" name="db_host" id="db_host" class="glass-input"
                value="<?= htmlspecialchars($formHost) ?>" placeholder="localhost" required>
            </div>
            <div class="form-group">
              <label class="form-label" for="db_port">Port</label>
              <input type="text" name="db_port" id="db_port" class="glass-input"
                value="<?= htmlspecialchars($formPort) ?>" placeholder="3306" required>
            </div>
          </div>

          <div class="grid-2">
            <div class="form-group">
              <label class="form-label" for="db_user">Database Username</label>
              <input type="text" name="db_user" id="db_user" class="glass-input"
                value="<?= htmlspecialchars($formUser) ?>" placeholder="root" required>
            </div>
            <div class="form-group">
              <label class="form-label" for="db_pass">Database Password</label>
              <input type="password" name="db_pass" id="db_pass" class="glass-input"
                value="<?= htmlspecialchars($formPass) ?>" placeholder="Leave blank if none">
            </div>
          </div>

          <div class="form-group">
            <label class="form-label" for="db_name">Database Name</label>
            <input type="text" name="db_name" id="db_name" class="glass-input"
              value="<?= htmlspecialchars($formName) ?>" placeholder="intern" required>
          </div>

          <div style="display:flex;flex-direction:column;gap:0.65rem;margin:1.25rem 0 1.5rem;">
            <label style="display:flex;align-items:center;gap:0.6rem;font-size:0.88rem;color:#fde68a;cursor:pointer;">
              <input type="checkbox" name="overwrite_tables" value="1" <?= $overwriteTables ? 'checked' : '' ?>>
              Overwrite existing tables if they already exist (drops &amp; recreates all 5 tables)
            </label>
          </div>

          <button type="submit" class="glass-btn glass-btn-primary" style="width:100%;padding:0.8rem;font-size:0.95rem;">
            Test Connection &amp; Install Database Schema
          </button>
        </form>

      <?php elseif ($step === 2): ?>
        <div class="glass-toast success" style="margin-bottom:1.5rem;animation:none;max-width:none;">
          Database tables (<code>users</code>, <code>tasks</code>, <code>task_process_logs</code>, <code>task_media</code>, <code>budget_requests</code>) created successfully in
          <strong><?= htmlspecialchars($_SESSION['install_db']['name'] ?? '') ?></strong>.
        </div>

        <p style="font-size:0.95rem;color:#e2e8f0;margin-bottom:1.25rem;">
          Would you like to insert the sample dataset (10 user accounts across all roles, 6 tasks, 28 audit logs, media records, and budget requests)?
        </p>

        <form method="POST" action="<?= BASE_URL ?>/install_db.php" style="display:flex;flex-direction:column;gap:0.85rem;">
          <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken) ?>">
          <input type="hidden" name="action" value="seed_data">

          <button type="submit" name="sample_choice" value="yes" class="glass-btn glass-btn-primary"
            style="width:100%;padding:0.85rem;font-size:0.95rem;">
            Yes, Insert Full Sample Data (Recommended for Demo/Testing)
          </button>

          <button type="submit" name="sample_choice" value="no" class="glass-btn"
            style="width:100%;padding:0.85rem;font-size:0.95rem;background:rgba(255,255,255,0.08);border:1px solid rgba(255,255,255,0.2);color:#e2e8f0;">
            No, Clean Install (Insert Admin Account Only)
          </button>
        </form>

      <?php elseif ($step === 3): ?>
        <div class="glass-toast success" style="margin-bottom:1.25rem;animation:none;max-width:none;">
          <?= htmlspecialchars($installSummary) ?>
        </div>

        <div style="margin-bottom:1.5rem;padding:1rem 1.15rem;border-radius:12px;background:rgba(15,23,42,0.65);border:1px solid rgba(255,255,255,0.15);">
          <h2 style="font-size:1.05rem;font-weight:700;color:#fff;margin-bottom:0.35rem;">Database Connection Details (<code>config/db.php</code>)</h2>
          <p style="font-size:0.82rem;color:var(--text-muted);margin-bottom:0.75rem;">
            You can update <code>config/db.php</code> manually using these values, or click the button below to update it automatically:
          </p>
          <pre style="margin:0 0 0.9rem;padding:0.85rem;border-radius:8px;background:rgba(2,6,23,0.75);color:#93c5fd;font-size:0.82rem;overflow-x:auto;border:1px solid rgba(255,255,255,0.1);"><?= htmlspecialchars(
              "\$dbHost = " . var_export($savedDb['host'], true) . ";\n"
              . "\$dbName = " . var_export($savedDb['name'], true) . ";\n"
              . "\$dbUser = " . var_export($savedDb['user'], true) . ";\n"
              . "\$dbPass = " . var_export($savedDb['pass'], true) . ";\n"
              . "\$dbPort = " . var_export($savedDb['port'], true) . ";"
          ) ?></pre>

          <?php if ($configUpdated): ?>
            <div class="glass-toast success" style="margin:0;animation:none;max-width:none;">
              <code>config/db.php</code> has been updated with these credentials.
            </div>
          <?php else: ?>
            <form method="POST" action="<?= BASE_URL ?>/install_db.php"
              onsubmit="return confirm('Update config/db.php with these database connection details?');"
              style="margin:0;">
              <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken) ?>">
              <input type="hidden" name="action" value="update_config_file">
              <button type="submit" class="glass-btn"
                style="padding:0.65rem 1rem;font-size:0.85rem;background:rgba(99,102,241,0.25);border:1px solid rgba(99,102,241,0.55);color:#e0e7ff;">
                Update <code>config/db.php</code> Automatically
              </button>
            </form>
          <?php endif; ?>
        </div>

        <h2 style="font-size:1.05rem;font-weight:700;color:#fff;margin-bottom:0.25rem;">Installed User Accounts</h2>
        <p style="font-size:0.82rem;color:var(--text-muted);margin-bottom:0.75rem;">
          Use any of the accounts below to sign in at <code>index.php</code>:
        </p>

        <div class="cred-table-wrap">
          <table class="cred-table">
            <thead>
              <tr>
                <th>Role</th>
                <th>Username (Full Name)</th>
                <th>Email</th>
                <th>Password</th>
              </tr>
            </thead>
            <tbody>
              <?php foreach ($installedAccounts as $acc): ?>
                <tr>
                  <td><span class="badge badge-primary" style="text-transform:uppercase;font-size:0.7rem;"><?= htmlspecialchars($acc['role']) ?></span></td>
                  <td style="color:#f8fafc;font-weight:600;"><?= htmlspecialchars($acc['name']) ?></td>
                  <td><code><?= htmlspecialchars($acc['email']) ?></code></td>
                  <td><code><?= htmlspecialchars($acc['password']) ?></code></td>
                </tr>
              <?php endforeach; ?>
            </tbody>
          </table>
        </div>

        <div class="glass-toast warning" style="margin-top:1.25rem;animation:none;max-width:none;background:rgba(239,68,68,0.15);border-color:rgba(239,68,68,0.4);color:#fecaca;">
          <strong>Security Notice:</strong> Please delete or rename <code>install_db.php</code> from your server once installation is complete.
        </div>

        <div style="display:flex;gap:0.75rem;margin-top:1.25rem;flex-wrap:wrap;">
          <a href="<?= BASE_URL ?>/index.php" class="glass-btn glass-btn-primary"
            style="flex:1;text-align:center;padding:0.8rem;text-decoration:none;">
            Go to Sign In Portal
          </a>
          <form method="POST" action="<?= BASE_URL ?>/install_db.php" style="margin:0;">
            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken) ?>">
            <input type="hidden" name="action" value="restart">
            <button type="submit" class="glass-btn"
              style="padding:0.8rem 1.2rem;background:rgba(255,255,255,0.08);border:1px solid rgba(255,255,255,0.2);color:#cbd5e1;">
              Run Again
            </button>
          </form>
        </div>
      <?php endif; ?>
    </div>
  </div>
</body>

</html>
