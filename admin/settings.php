
<?php
// ============================================================
// ADMIN SYSTEM SETTINGS
// File: admin/settings.php
// Manage database-backed appointment settings.
// ============================================================

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/auth.php';

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

$activePage = 'settings';

requireLogin();
requireRole('administrator');

// ------------------------------------------------------------
// DATABASE CONNECTION
// ------------------------------------------------------------
$db = null;

if (isset($conn) && $conn instanceof mysqli) {
    $db = $conn;
} elseif (isset($mysqli) && $mysqli instanceof mysqli) {
    $db = $mysqli;
} elseif (isset($connection) && $connection instanceof mysqli) {
    $db = $connection;
} elseif (isset($db_connection) && $db_connection instanceof mysqli) {
    $db = $db_connection;
}

if (!$db) {
    die('Database connection unavailable.');
}

$db->set_charset('utf8mb4');

// ------------------------------------------------------------
// HELPER FUNCTIONS
// ------------------------------------------------------------
function adminSettingsEscape($value): string
{
    return htmlspecialchars(
        (string)($value ?? ''),
        ENT_QUOTES,
        'UTF-8'
    );
}

function adminSettingsGetUserId(): ?int
{
    $userId = (int)($_SESSION['user_id'] ?? 0);

    return $userId > 0 ? $userId : null;
}

// ------------------------------------------------------------
// CSRF TOKEN
// ------------------------------------------------------------
if (empty($_SESSION['admin_settings_csrf'])) {
    $_SESSION['admin_settings_csrf'] = bin2hex(random_bytes(32));
}

$csrfToken = $_SESSION['admin_settings_csrf'];

// ------------------------------------------------------------
// DEFAULT SETTINGS
// ------------------------------------------------------------
$defaultSettings = [
    'appointment_booking_enabled' => [
        'value' => '1',
        'description' => 'Controls whether students can submit new appointment requests.'
    ],
    'appointment_max_advance_days' => [
        'value' => '30',
        'description' => 'Maximum number of days in advance that students can book appointments.'
    ],
    'student_cancellation_enabled' => [
        'value' => '1',
        'description' => 'Controls whether students can cancel eligible pending appointments.'
    ]
];

// ------------------------------------------------------------
// INITIALIZE MISSING SETTINGS
// ------------------------------------------------------------
$initializeStmt = $db->prepare("
    INSERT IGNORE INTO system_settings
        (setting_key, setting_value, setting_description)
    VALUES (?, ?, ?)
");

if (!$initializeStmt) {
    die('Unable to initialize system settings: ' . adminSettingsEscape($db->error));
}

foreach ($defaultSettings as $key => $setting) {
    $value = $setting['value'];
    $description = $setting['description'];

    $initializeStmt->bind_param(
        'sss',
        $key,
        $value,
        $description
    );

    $initializeStmt->execute();
}

$initializeStmt->close();

// ------------------------------------------------------------
// FLASH MESSAGE
// ------------------------------------------------------------
$successMessage = '';
$errorMessage = '';

if (!empty($_SESSION['admin_settings_flash'])) {
    $flash = $_SESSION['admin_settings_flash'];

    $successMessage = $flash['success'] ?? '';
    $errorMessage = $flash['error'] ?? '';

    unset($_SESSION['admin_settings_flash']);
}

// ------------------------------------------------------------
// SAVE SETTINGS
// ------------------------------------------------------------
if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    $submittedToken = $_POST['csrf_token'] ?? '';

    if (
        !is_string($submittedToken) ||
        !hash_equals($csrfToken, $submittedToken)
    ) {
        $errorMessage = 'Invalid or expired security token. Please refresh the page and try again.';

    } else {

        $bookingEnabled = $_POST['appointment_booking_enabled'] ?? '';
        $advanceDays = filter_var(
            $_POST['appointment_max_advance_days'] ?? null,
            FILTER_VALIDATE_INT
        );
        $cancellationEnabled = $_POST['student_cancellation_enabled'] ?? '';

        $validationErrors = [];

        if (!in_array($bookingEnabled, ['0', '1'], true)) {
            $validationErrors[] = 'Invalid appointment booking setting.';
        }

        if (
            $advanceDays === false ||
            $advanceDays < 1 ||
            $advanceDays > 365
        ) {
            $validationErrors[] = 'Maximum advance booking must be between 1 and 365 days.';
        }

        if (!in_array($cancellationEnabled, ['0', '1'], true)) {
            $validationErrors[] = 'Invalid student cancellation setting.';
        }

        if (!empty($validationErrors)) {

            $errorMessage = implode(' ', $validationErrors);

        } else {

            $settingsToSave = [
                'appointment_booking_enabled' => [
                    'value' => $bookingEnabled,
                    'description' => $defaultSettings['appointment_booking_enabled']['description']
                ],
                'appointment_max_advance_days' => [
                    'value' => (string)$advanceDays,
                    'description' => $defaultSettings['appointment_max_advance_days']['description']
                ],
                'student_cancellation_enabled' => [
                    'value' => $cancellationEnabled,
                    'description' => $defaultSettings['student_cancellation_enabled']['description']
                ]
            ];

            $updatedBy = adminSettingsGetUserId();

            $saveStmt = $db->prepare("
                INSERT INTO system_settings
                    (
                        setting_key,
                        setting_value,
                        setting_description,
                        updated_by
                    )
                VALUES (?, ?, ?, ?)
                ON DUPLICATE KEY UPDATE
                    setting_value = VALUES(setting_value),
                    setting_description = VALUES(setting_description),
                    updated_by = VALUES(updated_by)
            ");

            if (!$saveStmt) {

                $errorMessage = 'Unable to prepare settings update.';

            } else {

                $db->begin_transaction();

                try {

                    foreach ($settingsToSave as $key => $setting) {

                        $value = $setting['value'];
                        $description = $setting['description'];

                        $saveStmt->bind_param(
                            'sssi',
                            $key,
                            $value,
                            $description,
                            $updatedBy
                        );

                        if (!$saveStmt->execute()) {
                            throw new Exception('A setting could not be saved.');
                        }
                    }

                    $db->commit();

                    $_SESSION['admin_settings_flash'] = [
                        'success' => 'System settings have been saved successfully.'
                    ];

                    $saveStmt->close();

                    header('Location: settings.php');
                    exit;

                } catch (Throwable $e) {

                    $db->rollback();

                    $errorMessage = 'Unable to save system settings. Please try again.';

                    $saveStmt->close();
                }
            }
        }
    }
}

// ------------------------------------------------------------
// LOAD SAVED SETTINGS
// ------------------------------------------------------------
$currentSettings = [];

$result = $db->query("
    SELECT setting_key, setting_value
    FROM system_settings
");

if ($result) {
    while ($row = $result->fetch_assoc()) {
        $currentSettings[$row['setting_key']] = $row['setting_value'];
    }

    $result->free();
}

// Use saved database values.
$bookingEnabled = $currentSettings['appointment_booking_enabled'] ?? '1';

$advanceDays = (int)(
    $currentSettings['appointment_max_advance_days'] ?? 30
);

$cancellationEnabled = $currentSettings['student_cancellation_enabled'] ?? '1';

// ------------------------------------------------------------
// SHARED ADMIN LAYOUT
// ------------------------------------------------------------
include __DIR__ . '/../includes/header.php';
include __DIR__ . '/../includes/sidebar.php';
include __DIR__ . '/../includes/navbar.php';

?>

<style>
/* =========================================================
   ADMIN SYSTEM SETTINGS
========================================================= */

.admin-settings-section {
    margin-bottom: 22px;
}

.admin-settings-section .content-card-header {
    padding: 20px 24px;
}

.admin-settings-section .content-card-body {
    padding: 24px;
}

.admin-settings-description {
    color: #777;
    font-size: 13px;
    line-height: 1.6;
    margin-top: 5px;
}

.admin-settings-group {
    margin-bottom: 24px;
}

.admin-settings-group:last-child {
    margin-bottom: 0;
}

.admin-settings-group label {
    display: block;
    color: #444;
    font-size: 14px;
    font-weight: 600;
    margin-bottom: 8px;
}

.admin-settings-group .form-control {
    width: 100%;
    max-width: 500px;
}

.admin-settings-help {
    color: #888;
    display: block;
    font-size: 12px;
    margin-top: 7px;
    line-height: 1.5;
}

.admin-settings-toggle {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 20px;
    padding: 17px 0;
    border-bottom: 1px solid #eee;
}

.admin-settings-toggle:last-child {
    border-bottom: none;
}

.admin-settings-toggle-info {
    flex: 1;
}

.admin-settings-toggle-info strong {
    display: block;
    color: #444;
    font-size: 14px;
    margin-bottom: 5px;
}

.admin-settings-toggle-info small {
    display: block;
    color: #888;
    font-size: 12px;
    line-height: 1.5;
}

.admin-settings-select {
    width: 145px;
    min-width: 145px;
}

.admin-settings-actions {
    display: flex;
    justify-content: flex-end;
    gap: 10px;
    flex-wrap: wrap;
    margin-top: 22px;
}

.admin-settings-alert {
    padding: 14px 18px;
    border-radius: 8px;
    margin-bottom: 20px;
    font-size: 14px;
    line-height: 1.5;
}

.admin-settings-alert.success {
    background: #d1fae5;
    color: #065f46;
    border: 1px solid #a7f3d0;
}

.admin-settings-alert.error {
    background: #fee2e2;
    color: #991b1b;
    border: 1px solid #fecaca;
}

.admin-settings-info {
    display: flex;
    gap: 12px;
    align-items: flex-start;
    padding: 15px 18px;
    border-radius: 8px;
    background: #eff6ff;
    color: #1e40af;
    font-size: 13px;
    line-height: 1.6;
    margin-top: 20px;
}

.admin-settings-info i {
    margin-top: 3px;
}

@media (max-width: 650px) {
    .admin-settings-toggle {
        align-items: flex-start;
        flex-direction: column;
    }

    .admin-settings-select {
        width: 100%;
        max-width: 100%;
    }

    .admin-settings-actions {
        justify-content: stretch;
    }

    .admin-settings-actions button {
        width: 100%;
    }
}
</style>

<div class="main-wrapper">

    <div class="page-content">

        <!-- PAGE TITLE -->
        <div class="page-title">

            <h1>System Settings</h1>

            <p class="page-subtitle">
                Manage appointment booking and student cancellation
                settings for the Guidance and Counseling Management System.
            </p>

        </div>

        <!-- SUCCESS MESSAGE -->
        <?php if ($successMessage !== ''): ?>

            <div class="admin-settings-alert success">
                <i class="fas fa-check-circle"></i>
                <?= adminSettingsEscape($successMessage) ?>
            </div>

        <?php endif; ?>

        <!-- ERROR MESSAGE -->
        <?php if ($errorMessage !== ''): ?>

            <div class="admin-settings-alert error">
                <i class="fas fa-exclamation-circle"></i>
                <?= adminSettingsEscape($errorMessage) ?>
            </div>

        <?php endif; ?>

        <form method="POST" action="settings.php">

            <input
                type="hidden"
                name="csrf_token"
                value="<?= adminSettingsEscape($csrfToken) ?>"
            >

            <!-- =========================================
                 APPOINTMENT SETTINGS
            ========================================== -->
            <div class="content-card admin-settings-section">

                <div class="content-card-header">

                    <div>
                        <h2 class="content-card-title">
                            <i class="fas fa-calendar-check"></i>
                            Appointment Settings
                        </h2>

                        <p class="admin-settings-description">
                            Control how students submit and manage appointment requests.
                        </p>
                    </div>

                </div>

                <div class="content-card-body">

                    <!-- BOOKING AVAILABILITY -->
                    <div class="admin-settings-toggle">

                        <div class="admin-settings-toggle-info">

                            <strong>
                                Allow Appointment Booking
                            </strong>

                            <small>
                                Enable or disable new appointment requests
                                submitted by students.
                            </small>

                        </div>

                        <select
                            name="appointment_booking_enabled"
                            class="form-control admin-settings-select"
                            required
                        >
                            <option
                                value="1"
                                <?= $bookingEnabled === '1' ? 'selected' : '' ?>
                            >
                                Enabled
                            </option>

                            <option
                                value="0"
                                <?= $bookingEnabled === '0' ? 'selected' : '' ?>
                            >
                                Disabled
                            </option>

                        </select>

                    </div>

                    <!-- MAXIMUM ADVANCE BOOKING -->
                    <div class="admin-settings-group" style="margin-top:25px;">

                        <label for="appointment_max_advance_days">
                            Maximum Advance Booking Period
                        </label>

                        <input
                            type="number"
                            name="appointment_max_advance_days"
                            id="appointment_max_advance_days"
                            class="form-control"
                            min="1"
                            max="365"
                            value="<?= (int)$advanceDays ?>"
                            required
                        >

                        <small class="admin-settings-help">
                            Set how many days ahead students are allowed
                            to request an appointment. Minimum: 1 day.
                            Maximum: 365 days.
                        </small>

                    </div>

                    <!-- STUDENT CANCELLATION -->
                    <div class="admin-settings-toggle">

                        <div class="admin-settings-toggle-info">

                            <strong>
                                Allow Student Appointment Cancellation
                            </strong>

                            <small>
                                Enable or disable cancellation of eligible
                                pending appointments by students.
                            </small>

                        </div>

                        <select
                            name="student_cancellation_enabled"
                            class="form-control admin-settings-select"
                            required
                        >
                            <option
                                value="1"
                                <?= $cancellationEnabled === '1' ? 'selected' : '' ?>
                            >
                                Enabled
                            </option>

                            <option
                                value="0"
                                <?= $cancellationEnabled === '0' ? 'selected' : '' ?>
                            >
                                Disabled
                            </option>

                        </select>

                    </div>

                </div>

            </div>

            <!-- =========================================
                 SAVE BUTTON
            ========================================== -->
            <div class="content-card">

                <div class="content-card-body">

                    <div class="admin-settings-actions">

                        <a
                            href="settings.php"
                            class="btn-outline-green"
                            style="text-decoration:none;"
                        >
                            <i class="fas fa-redo"></i>
                            Reset
                        </a>

                        <button
                            type="submit"
                            class="btn-primary-green"
                        >
                            <i class="fas fa-save"></i>
                            Save Settings
                        </button>

                    </div>

                </div>

            </div>

        </form>

        <!-- INFORMATION -->
        <div class="admin-settings-info">

            <i class="fas fa-info-circle"></i>

            <div>
                <strong>Important:</strong>
                Changes are saved in the database. Appointment booking
                and cancellation controls must also be checked by the
                student appointment module for these settings to affect
                student actions.
            </div>

        </div>

    </div>

</div>

<?php include __DIR__ . '/../includes/footer.php'; ?>
