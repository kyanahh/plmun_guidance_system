<?php
// =========================================================
// STUDENT PROFILE
// File: student/profile.php
// =========================================================

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/auth.php';

$activePage = 'profile';
$pageTitle = 'My Profile';

requireLogin();
requireRole('student');

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

// ---------------------------------------------------------
// DATABASE CONNECTION
// ---------------------------------------------------------
$db = null;

if (isset($conn) && $conn instanceof mysqli) {
    $db = $conn;
} elseif (isset($mysqli) && $mysqli instanceof mysqli) {
    $db = $mysqli;
} elseif (isset($connection) && $connection instanceof mysqli) {
    $db = $connection;
}

if (!$db) {
    die('Database connection unavailable.');
}

// ---------------------------------------------------------
// HELPERS
// ---------------------------------------------------------
function studentProfileEscape($value): string
{
    return htmlspecialchars((string)($value ?? ''), ENT_QUOTES, 'UTF-8');
}

function studentProfileFlash($type, $message): void
{
    $_SESSION['student_profile_flash'] = [
        'type' => $type,
        'message' => $message
    ];
}

function studentProfileRedirect(): void
{
    header('Location: profile.php');
    exit;
}

function studentProfileGetColumns(mysqli $db, string $table): array
{
    $columns = [];

    $result = $db->query("SHOW COLUMNS FROM `$table`");

    if ($result) {
        while ($row = $result->fetch_assoc()) {
            $columns[] = $row['Field'];
        }
    }

    return $columns;
}

// ---------------------------------------------------------
// CSRF
// ---------------------------------------------------------
if (empty($_SESSION['student_profile_csrf'])) {
    $_SESSION['student_profile_csrf'] = bin2hex(random_bytes(32));
}

$csrfToken = $_SESSION['student_profile_csrf'];

// ---------------------------------------------------------
// CURRENT USER
// ---------------------------------------------------------
$userId = currentUserId();

if (!$userId) {
    die('Unable to identify logged-in student.');
}

// ---------------------------------------------------------
// LOAD SCHEMA
// ---------------------------------------------------------
$studentColumns = studentProfileGetColumns($db, 'student_profiles');
$userColumns = studentProfileGetColumns($db, 'users');

// ---------------------------------------------------------
// LOAD STUDENT PROFILE
// ---------------------------------------------------------
if (!in_array('user_id', $studentColumns, true) ||
    !in_array('student_id', $studentColumns, true)) {
    die('Student profile structure is not supported.');
}

$stmt = $db->prepare("
    SELECT *
    FROM student_profiles
    WHERE user_id = ?
    LIMIT 1
");

$stmt->bind_param("i", $userId);
$stmt->execute();

$profile = $stmt->get_result()->fetch_assoc();
$stmt->close();

if (!$profile) {
    die('Student profile not found.');
}

$studentId = (int)$profile['student_id'];

// ---------------------------------------------------------
// LOAD ACCOUNT INFORMATION
// ---------------------------------------------------------
$userAccount = [];

if (!empty($userColumns)) {
    $stmt = $db->prepare("
        SELECT *
        FROM users
        WHERE user_id = ?
        LIMIT 1
    ");

    $stmt->bind_param("i", $userId);
    $stmt->execute();

    $userAccount = $stmt->get_result()->fetch_assoc() ?? [];
    $stmt->close();
}

// ---------------------------------------------------------
// EDITABLE PROFILE FIELDS
// Only fields that actually exist in the database are used.
// ---------------------------------------------------------
$editableFields = [
    'sex' => [
        'label' => 'Sex',
        'type' => 'select',
        'options' => ['Male', 'Female'],
        'section' => 'personal'
    ],
    'birth_date' => [
        'label' => 'Birth Date',
        'type' => 'date',
        'section' => 'personal'
    ],
    'contact_number' => [
        'label' => 'Contact Number',
        'type' => 'text',
        'section' => 'personal'
    ],
    'address' => [
        'label' => 'Home Address',
        'type' => 'textarea',
        'section' => 'personal'
    ],
    'emergency_contact_name' => [
        'label' => 'Emergency Contact Name',
        'type' => 'text',
        'section' => 'emergency'
    ],
    'emergency_contact_number' => [
        'label' => 'Emergency Contact Number',
        'type' => 'text',
        'section' => 'emergency'
    ],
    'emergency_contact_relationship' => [
        'label' => 'Relationship to Student',
        'type' => 'text',
        'section' => 'emergency'
    ],
    'emergency_contact' => [
        'label' => 'Emergency Contact',
        'type' => 'text',
        'section' => 'emergency'
    ],
    'emergency_contact_phone' => [
        'label' => 'Emergency Contact Phone',
        'type' => 'text',
        'section' => 'emergency'
    ],
    'emergency_contact_address' => [
        'label' => 'Emergency Contact Address',
        'type' => 'textarea',
        'section' => 'emergency'
    ]
];

$availableEditableFields = [];

foreach ($editableFields as $field => $config) {
    if (in_array($field, $studentColumns, true)) {
        $availableEditableFields[$field] = $config;
    }
}

// ---------------------------------------------------------
// HANDLE PROFILE UPDATE
// ---------------------------------------------------------
if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    if (!hash_equals(
        $csrfToken,
        $_POST['csrf_token'] ?? ''
    )) {
        studentProfileFlash('error', 'Invalid security token.');
        studentProfileRedirect();
    }

    $updates = [];
    $errors = [];

    foreach ($availableEditableFields as $field => $config) {

        $value = trim($_POST[$field] ?? '');

        // Validate sex
        if ($field === 'sex' && $value !== '') {
            if (!in_array($value, $config['options'], true)) {
                $errors[] = 'Invalid sex selection.';
                continue;
            }
        }

        // Validate birth date
        if ($field === 'birth_date' && $value !== '') {

            $date = DateTime::createFromFormat('Y-m-d', $value);

            if (!$date || $date->format('Y-m-d') !== $value) {
                $errors[] = 'Invalid birth date.';
                continue;
            }

            if ($value > date('Y-m-d')) {
                $errors[] = 'Birth date cannot be in the future.';
                continue;
            }
        }

        // Validate contact numbers
        if (
            in_array($field, [
                'contact_number',
                'emergency_contact_number',
                'emergency_contact_phone'
            ], true)
            && $value !== ''
        ) {
            if (!preg_match('/^[0-9+\-\s()]{7,25}$/', $value)) {
                $errors[] = $config['label'] . ' is invalid.';
                continue;
            }
        }

        // Basic length validation
        if (strlen($value) > 5000) {
            $errors[] = $config['label'] . ' is too long.';
            continue;
        }

        $updates[$field] = $value;
    }

    if (!empty($errors)) {
        studentProfileFlash('error', implode(' ', $errors));
        studentProfileRedirect();
    }

    if (!empty($updates)) {

        $setParts = [];
        $types = '';
        $values = [];

        foreach ($updates as $field => $value) {
            $setParts[] = "`$field` = ?";
            $types .= 's';
            $values[] = $value;
        }

        $types .= 'i';
        $values[] = $studentId;

        $sql = "
            UPDATE student_profiles
            SET " . implode(', ', $setParts) . "
            WHERE student_id = ?
        ";

        $stmt = $db->prepare($sql);

        $bindParams = [$types];

        foreach ($values as $key => $value) {
            $bindParams[] = &$values[$key];
        }

        call_user_func_array(
            [$stmt, 'bind_param'],
            $bindParams
        );

        if ($stmt->execute()) {
            studentProfileFlash(
                'success',
                'Your profile has been updated successfully.'
            );
        } else {
            studentProfileFlash(
                'error',
                'Unable to update your profile. Please try again.'
            );
        }

        $stmt->close();

    } else {
        studentProfileFlash(
            'error',
            'No editable profile fields are available.'
        );
    }

    studentProfileRedirect();
}

// ---------------------------------------------------------
// RELOAD PROFILE AFTER UPDATE / GET
// ---------------------------------------------------------
$stmt = $db->prepare("
    SELECT *
    FROM student_profiles
    WHERE student_id = ?
    LIMIT 1
");

$stmt->bind_param("i", $studentId);
$stmt->execute();

$profile = $stmt->get_result()->fetch_assoc();
$stmt->close();

// ---------------------------------------------------------
// STUDENT NAME
// ---------------------------------------------------------
$firstName = $profile['first_name'] ?? '';
$middleName = $profile['middle_name'] ?? '';
$lastName = $profile['last_name'] ?? '';
$suffix = $profile['suffix'] ?? '';

$studentName = trim(
    $firstName . ' ' .
    ($middleName ? $middleName . ' ' : '') .
    $lastName . ' ' .
    $suffix
);

$initials = strtoupper(
    substr($firstName, 0, 1) .
    substr($lastName, 0, 1)
);

// ---------------------------------------------------------
// FLASH
// ---------------------------------------------------------
$flash = $_SESSION['student_profile_flash'] ?? null;
unset($_SESSION['student_profile_flash']);

// ---------------------------------------------------------
// LAYOUT
// ---------------------------------------------------------
include __DIR__ . '/../includes/header.php';
include __DIR__ . '/../includes/sidebar.php';
include __DIR__ . '/../includes/navbar.php';
?>

<div class="main-wrapper">
    <div class="page-content">

        <!-- PAGE TITLE -->
        <div class="page-title">
            <h1>My Profile</h1>
            <p class="page-subtitle">
                View and manage your personal information and student details.
            </p>
        </div>

        <?php if ($flash): ?>
            <div class="profile-alert profile-alert-<?= studentProfileEscape($flash['type']) ?>">
                <?= studentProfileEscape($flash['message']) ?>
            </div>
        <?php endif; ?>

        <!-- PROFILE HEADER -->
        <div class="profile-header-card">

            <div class="profile-avatar">
                <?= studentProfileEscape($initials ?: 'ST') ?>
            </div>

            <div class="profile-header-info">

                <h2><?= studentProfileEscape($studentName) ?></h2>

                <p>
                    <?= studentProfileEscape(
                        $profile['student_number'] ?? 'Student'
                    ) ?>
                </p>

                <div class="profile-header-tags">
                    <span>
                        <i class="fas fa-graduation-cap"></i>
                        <?= studentProfileEscape(
                            $profile['course'] ?? 'Course not specified'
                        ) ?>
                    </span>

                    <span>
                        <i class="fas fa-building"></i>
                        <?= studentProfileEscape(
                            $profile['college'] ?? 'College not specified'
                        ) ?>
                    </span>
                </div>

            </div>

            <button
                type="button"
                class="profile-edit-button"
                onclick="toggleProfileEdit()"
                id="editProfileButton"
            >
                <i class="fas fa-edit"></i>
                Edit Profile
            </button>

        </div>

        <!-- PROFILE FORM -->
        <form method="POST" id="profileForm">

            <input type="hidden"
                   name="csrf_token"
                   value="<?= studentProfileEscape($csrfToken) ?>">

            <!-- PERSONAL INFORMATION -->
            <div class="content-card">

                <div class="content-card-header">
                    <h2 class="content-card-title">
                        <i class="fas fa-user"></i>
                        Personal Information
                    </h2>
                </div>

                <div class="profile-grid">

                    <div class="profile-field">
                        <label>First Name</label>
                        <div class="profile-readonly">
                            <?= studentProfileEscape($profile['first_name'] ?? '') ?>
                        </div>
                    </div>

                    <div class="profile-field">
                        <label>Middle Name</label>
                        <div class="profile-readonly">
                            <?= studentProfileEscape($profile['middle_name'] ?? '') ?>
                        </div>
                    </div>

                    <div class="profile-field">
                        <label>Last Name</label>
                        <div class="profile-readonly">
                            <?= studentProfileEscape($profile['last_name'] ?? '') ?>
                        </div>
                    </div>

                    <div class="profile-field">
                        <label>Suffix</label>
                        <div class="profile-readonly">
                            <?= studentProfileEscape($profile['suffix'] ?? '') ?>
                        </div>
                    </div>

                    <?php foreach ($availableEditableFields as $field => $config): ?>
                        <?php if ($config['section'] === 'personal'): ?>

                            <div class="profile-field <?= $config['type'] === 'textarea' ? 'profile-field-full' : '' ?>">

                                <label>
                                    <?= studentProfileEscape($config['label']) ?>
                                </label>

                                <?php if ($config['type'] === 'select'): ?>

                                    <select
                                        name="<?= studentProfileEscape($field) ?>"
                                        class="profile-editable-input"
                                        disabled
                                    >
                                        <option value="">Select</option>

                                        <?php foreach ($config['options'] as $option): ?>
                                            <option
                                                value="<?= studentProfileEscape($option) ?>"
                                                <?= (($profile[$field] ?? '') === $option) ? 'selected' : '' ?>
                                            >
                                                <?= studentProfileEscape($option) ?>
                                            </option>
                                        <?php endforeach; ?>
                                    </select>

                                <?php elseif ($config['type'] === 'textarea'): ?>

                                    <textarea
                                        name="<?= studentProfileEscape($field) ?>"
                                        rows="3"
                                        class="profile-editable-input"
                                        disabled
                                    ><?= studentProfileEscape($profile[$field] ?? '') ?></textarea>

                                <?php else: ?>

                                    <input
                                        type="<?= studentProfileEscape($config['type']) ?>"
                                        name="<?= studentProfileEscape($field) ?>"
                                        value="<?= studentProfileEscape($profile[$field] ?? '') ?>"
                                        class="profile-editable-input"
                                        disabled
                                    >

                                <?php endif; ?>

                            </div>

                        <?php endif; ?>
                    <?php endforeach; ?>

                </div>

            </div>

            <!-- ACADEMIC INFORMATION -->
            <div class="content-card">

                <div class="content-card-header">
                    <h2 class="content-card-title">
                        <i class="fas fa-graduation-cap"></i>
                        Academic Information
                    </h2>
                </div>

                <div class="profile-grid">

                    <div class="profile-field">
                        <label>Student Number</label>
                        <div class="profile-readonly">
                            <?= studentProfileEscape($profile['student_number'] ?? '') ?>
                        </div>
                    </div>

                    <div class="profile-field">
                        <label>College</label>
                        <div class="profile-readonly">
                            <?= studentProfileEscape($profile['college'] ?? '') ?>
                        </div>
                    </div>

                    <div class="profile-field">
                        <label>Course</label>
                        <div class="profile-readonly">
                            <?= studentProfileEscape($profile['course'] ?? '') ?>
                        </div>
                    </div>

                    <div class="profile-field">
                        <label>Year Level</label>
                        <div class="profile-readonly">
                            <?= studentProfileEscape($profile['year_level'] ?? '') ?>
                        </div>
                    </div>

                    <div class="profile-field">
                        <label>Section</label>
                        <div class="profile-readonly">
                            <?= studentProfileEscape($profile['section'] ?? '') ?>
                        </div>
                    </div>

                </div>

                <div class="profile-info-notice">
                    <i class="fas fa-info-circle"></i>
                    Academic information is managed through the student records
                    and masterlist. Contact the administrator if these details
                    need correction.
                </div>

            </div>

            <!-- EMERGENCY CONTACT -->
            <?php
            $hasEmergencyFields = false;

            foreach ($availableEditableFields as $config) {
                if ($config['section'] === 'emergency') {
                    $hasEmergencyFields = true;
                    break;
                }
            }
            ?>

            <?php if ($hasEmergencyFields): ?>

                <div class="content-card">

                    <div class="content-card-header">
                        <h2 class="content-card-title">
                            <i class="fas fa-phone-alt"></i>
                            Emergency Contact Information
                        </h2>
                    </div>

                    <div class="profile-grid">

                        <?php foreach ($availableEditableFields as $field => $config): ?>

                            <?php if ($config['section'] === 'emergency'): ?>

                                <div class="profile-field <?= $config['type'] === 'textarea' ? 'profile-field-full' : '' ?>">

                                    <label>
                                        <?= studentProfileEscape($config['label']) ?>
                                    </label>

                                    <?php if ($config['type'] === 'textarea'): ?>

                                        <textarea
                                            name="<?= studentProfileEscape($field) ?>"
                                            rows="3"
                                            class="profile-editable-input"
                                            disabled
                                        ><?= studentProfileEscape($profile[$field] ?? '') ?></textarea>

                                    <?php else: ?>

                                        <input
                                            type="text"
                                            name="<?= studentProfileEscape($field) ?>"
                                            value="<?= studentProfileEscape($profile[$field] ?? '') ?>"
                                            class="profile-editable-input"
                                            disabled
                                        >

                                    <?php endif; ?>

                                </div>

                            <?php endif; ?>

                        <?php endforeach; ?>

                    </div>

                </div>

            <?php endif; ?>

            <!-- ACCOUNT INFORMATION -->
            <div class="content-card">

                <div class="content-card-header">
                    <h2 class="content-card-title">
                        <i class="fas fa-lock"></i>
                        Account Information
                    </h2>
                </div>

                <div class="profile-grid">

                    <div class="profile-field">
                        <label>Username</label>
                        <div class="profile-readonly">
                            <?= studentProfileEscape($userAccount['username'] ?? '') ?>
                        </div>
                    </div>

                    <div class="profile-field">
                        <label>Email Address</label>
                        <div class="profile-readonly">
                            <?= studentProfileEscape($userAccount['email'] ?? '') ?>
                        </div>
                    </div>

                    <div class="profile-field">
                        <label>Account Role</label>
                        <div class="profile-readonly">
                            Student
                        </div>
                    </div>

                    <div class="profile-field">
                        <label>Account Status</label>
                        <div class="profile-readonly">
                            <?= studentProfileEscape(
                                ucfirst($userAccount['account_status'] ?? 'Active')
                            ) ?>
                        </div>
                    </div>

                </div>

            </div>

            <!-- SAVE CONTROLS -->
            <div class="profile-save-controls mt-3" id="profileSaveControls">

                <button
                    type="button"
                    class="profile-cancel-button"
                    onclick="cancelProfileEdit()"
                >
                    Cancel
                </button>

                <button
                    type="submit"
                    class="profile-save-button"
                >
                    <i class="fas fa-save"></i>
                    Save Changes
                </button>

            </div>

        </form>

    </div>
</div>

<style>
/* =========================================================
   PROFILE PAGE
========================================================= */

.profile-header-card {
    display:flex;
    align-items:center;
    gap:25px;
    padding:25px;
    background:white;
    border:1px solid #e5e7eb;
    border-radius:14px;
    margin-bottom:25px;
    box-shadow:0 3px 10px rgba(0,0,0,.03);
}

.profile-avatar {
    width:90px;
    height:90px;
    border-radius:50%;
    background:#087647;
    color:white;
    display:flex;
    align-items:center;
    justify-content:center;
    font-size:30px;
    font-weight:700;
    flex-shrink:0;
}

.profile-header-info {
    flex:1;
    min-width:0;
}

.profile-header-info h2 {
    margin:0 0 5px;
    font-size:23px;
    font-weight:700;
}

.profile-header-info > p {
    color:#6b7280;
    margin:0 0 12px;
}

.profile-header-tags {
    display:flex;
    flex-wrap:wrap;
    gap:12px;
}

.profile-header-tags span {
    font-size:13px;
    color:#087647;
    background:#edf7f1;
    padding:7px 12px;
    border-radius:20px;
}

.profile-header-tags i {
    margin-right:5px;
}

.profile-edit-button {
    background:#087647;
    color:white;
    border:none;
    padding:11px 16px;
    border-radius:8px;
    cursor:pointer;
    font-weight:600;
    white-space:nowrap;
}

.profile-edit-button:hover {
    background:#066339;
}

.profile-grid {
    display:grid;
    grid-template-columns:repeat(2,minmax(0,1fr));
    gap:22px;
}

.profile-field {
    display:flex;
    flex-direction:column;
    min-width:0;
}

.profile-field-full {
    grid-column:1/-1;
}

.profile-field label {
    font-size:13px;
    font-weight:600;
    margin-bottom:8px;
    color:#374151;
}

.profile-readonly,
.profile-editable-input {
    width:100%;
    box-sizing:border-box;
    min-height:44px;
    padding:11px 13px;
    border:1px solid #e5e7eb;
    border-radius:8px;
    background:#f9fafb;
    color:#374151;
    font:inherit;
}

.profile-readonly {
    display:flex;
    align-items:center;
    overflow-wrap:anywhere;
}

.profile-editable-input {
    background:white;
}

.profile-editable-input:disabled {
    background:#f9fafb;
    color:#6b7280;
    cursor:not-allowed;
}

.profile-editable-input:not(:disabled):focus {
    border-color:#087647;
    outline:none;
    box-shadow:0 0 0 3px rgba(8,118,71,.1);
}

.profile-field textarea {
    resize:vertical;
}

.profile-info-notice {
    margin-top:20px;
    padding:14px 16px;
    background:#f0f7f3;
    border-radius:8px;
    color:#216e46;
    font-size:13px;
    line-height:1.6;
}

.profile-info-notice i {
    margin-right:7px;
}

.profile-alert {
    padding:15px;
    border-radius:8px;
    margin-bottom:20px;
}

.profile-alert-success {
    background:#d4edda;
    color:#155724;
}

.profile-alert-error {
    background:#f8d7da;
    color:#721c24;
}

.profile-save-controls {
    display:none;
    justify-content:flex-end;
    gap:12px;
    margin-bottom:25px;
}

.profile-save-controls.active {
    display:flex;
}

.profile-save-button,
.profile-cancel-button {
    padding:11px 18px;
    border:none;
    border-radius:8px;
    cursor:pointer;
    font-weight:600;
}

.profile-save-button {
    background:#087647;
    color:white;
}

.profile-save-button:hover {
    background:#066339;
}

.profile-cancel-button {
    background:#e5e7eb;
    color:#374151;
}

@media(max-width:768px) {

    .profile-header-card {
        flex-direction:column;
        align-items:flex-start;
    }

    .profile-edit-button {
        width:100%;
    }

    .profile-grid {
        grid-template-columns:1fr;
    }

    .profile-field-full {
        grid-column:auto;
    }
}
</style>

<script>
let profileEditMode = false;

function toggleProfileEdit() {

    profileEditMode = true;

    document.querySelectorAll('.profile-editable-input').forEach(function(input) {
        input.disabled = false;
    });

    document.getElementById('profileSaveControls').classList.add('active');

    document.getElementById('editProfileButton').style.display = 'none';
}

function cancelProfileEdit() {

    window.location.reload();
}
</script>

<?php include __DIR__ . '/../includes/footer.php'; ?>