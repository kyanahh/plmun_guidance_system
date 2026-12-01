<?php
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/auth.php';

requireRole('administrator');
$activePage = "users";

if (session_status() !== PHP_SESSION_ACTIVE) {
    session_start();
}

/* =========================================================
   CSRF TOKEN
========================================================= */
if (empty($_SESSION['user_management_csrf'])) {
    $_SESSION['user_management_csrf'] = bin2hex(random_bytes(32));
}

$csrfToken = $_SESSION['user_management_csrf'];

$message = '';
$messageType = 'success';

/* =========================================================
   HELPERS
========================================================= */
function um_escape($value)
{
    return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
}

function um_redirect($query = '')
{
    header('Location: users.php' . ($query ? '?' . $query : ''));
    exit;
}

function um_verify_csrf()
{
    return isset($_SESSION['user_management_csrf'], $_POST['csrf_token'])
        && hash_equals($_SESSION['user_management_csrf'], $_POST['csrf_token']);
}

function um_valid_email($email)
{
    return filter_var($email, FILTER_VALIDATE_EMAIL) !== false;
}

/* =========================================================
   POST ACTIONS
========================================================= */
if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    if (!um_verify_csrf()) {
        $message = 'Invalid request. Please refresh the page and try again.';
        $messageType = 'danger';
    } else {

        $action = $_POST['action'] ?? '';

        /* =================================================
           CREATE STAFF ACCOUNT
        ================================================= */
        if ($action === 'create_staff') {

            $firstName = trim($_POST['first_name'] ?? '');
            $middleName = trim($_POST['middle_name'] ?? '');
            $lastName = trim($_POST['last_name'] ?? '');
            $suffix = trim($_POST['suffix'] ?? '');
            $position = trim($_POST['position'] ?? '');
            $contactNumber = trim($_POST['contact_number'] ?? '');

            $username = trim($_POST['username'] ?? '');
            $email = trim($_POST['email'] ?? '');
            $role = $_POST['role'] ?? '';
            $password = $_POST['password'] ?? '';
            $confirmPassword = $_POST['confirm_password'] ?? '';

            if (
                $firstName === '' ||
                $lastName === '' ||
                $username === '' ||
                $email === '' ||
                $password === ''
            ) {
                $message = 'Please complete all required fields.';
                $messageType = 'danger';

            } elseif (!um_valid_email($email)) {
                $message = 'Please enter a valid email address.';
                $messageType = 'danger';

            } elseif (!in_array($role, ['administrator', 'counselor'], true)) {
                $message = 'Invalid staff role.';
                $messageType = 'danger';

            } elseif (strlen($password) < 8) {
                $message = 'Password must contain at least 8 characters.';
                $messageType = 'danger';

            } elseif ($password !== $confirmPassword) {
                $message = 'Passwords do not match.';
                $messageType = 'danger';

            } else {

                $check = $conn->prepare(
                    "SELECT user_id FROM users
                     WHERE username = ? OR email = ?
                     LIMIT 1"
                );

                $check->bind_param('ss', $username, $email);
                $check->execute();
                $duplicate = $check->get_result()->fetch_assoc();
                $check->close();

                if ($duplicate) {
                    $message = 'Username or email already exists.';
                    $messageType = 'danger';

                } else {

                    $conn->begin_transaction();

                    try {

                        $hashedPassword = password_hash(
                            $password,
                            PASSWORD_DEFAULT
                        );

                        $stmt = $conn->prepare(
                            "INSERT INTO users
                            (username, email, password, role, account_status)
                            VALUES (?, ?, ?, ?, 'active')"
                        );

                        $stmt->bind_param(
                            'ssss',
                            $username,
                            $email,
                            $hashedPassword,
                            $role
                        );

                        $stmt->execute();
                        $userId = $conn->insert_id;
                        $stmt->close();

                        $profile = $conn->prepare(
                            "INSERT INTO staff_profiles
                            (
                                user_id,
                                first_name,
                                middle_name,
                                last_name,
                                suffix,
                                position,
                                contact_number
                            )
                            VALUES (?, ?, ?, ?, ?, ?, ?)"
                        );

                        $profile->bind_param(
                            'issssss',
                            $userId,
                            $firstName,
                            $middleName,
                            $lastName,
                            $suffix,
                            $position,
                            $contactNumber
                        );

                        $profile->execute();
                        $profile->close();

                        $conn->commit();

                        um_redirect('created=1');

                    } catch (Throwable $e) {

                        $conn->rollback();

                        $message = 'Unable to create staff account. Please check the database.';
                        $messageType = 'danger';
                    }
                }
            }
        }

        /* =================================================
           EDIT ACCOUNT AND PROFILE
        ================================================= */
        elseif ($action === 'edit_account') {

            $userId = (int)($_POST['user_id'] ?? 0);

            $username = trim($_POST['username'] ?? '');
            $email = trim($_POST['email'] ?? '');

            $firstName = trim($_POST['first_name'] ?? '');
            $middleName = trim($_POST['middle_name'] ?? '');
            $lastName = trim($_POST['last_name'] ?? '');
            $suffix = trim($_POST['suffix'] ?? '');
            $contactNumber = trim($_POST['contact_number'] ?? '');

            $role = $_POST['role'] ?? '';

            if ($userId <= 0 || $username === '' || $email === '') {
                $message = 'Invalid account information.';
                $messageType = 'danger';

            } elseif (!um_valid_email($email)) {
                $message = 'Please enter a valid email address.';
                $messageType = 'danger';

            } else {

                $accountCheck = $conn->prepare(
                    "SELECT user_id, role
                     FROM users
                     WHERE user_id = ?
                     LIMIT 1"
                );

                $accountCheck->bind_param('i', $userId);
                $accountCheck->execute();
                $account = $accountCheck->get_result()->fetch_assoc();
                $accountCheck->close();

                if (!$account) {
                    $message = 'Account not found.';
                    $messageType = 'danger';

                } else {

                    $originalRole = $account['role'];

                    /* Roles are not changed through this editor */
                    $role = $originalRole;

                    $duplicateCheck = $conn->prepare(
                        "SELECT user_id
                         FROM users
                         WHERE (username = ? OR email = ?)
                         AND user_id != ?
                         LIMIT 1"
                    );

                    $duplicateCheck->bind_param(
                        'ssi',
                        $username,
                        $email,
                        $userId
                    );

                    $duplicateCheck->execute();
                    $duplicate = $duplicateCheck->get_result()->fetch_assoc();
                    $duplicateCheck->close();

                    if ($duplicate) {
                        $message = 'Username or email is already being used by another account.';
                        $messageType = 'danger';

                    } else {

                        $conn->begin_transaction();

                        try {

                            $updateUser = $conn->prepare(
                                "UPDATE users
                                 SET username = ?,
                                     email = ?
                                 WHERE user_id = ?"
                            );

                            $updateUser->bind_param(
                                'ssi',
                                $username,
                                $email,
                                $userId
                            );

                            $updateUser->execute();
                            $updateUser->close();

                            /* ---------------------------------
                               STAFF PROFILE
                            --------------------------------- */
                            if (
                                $originalRole === 'administrator' ||
                                $originalRole === 'counselor'
                            ) {

                                $profileCheck = $conn->prepare(
                                    "SELECT staff_id
                                     FROM staff_profiles
                                     WHERE user_id = ?
                                     LIMIT 1"
                                );

                                $profileCheck->bind_param('i', $userId);
                                $profileCheck->execute();
                                $staffProfile = $profileCheck->get_result()->fetch_assoc();
                                $profileCheck->close();

                                if ($staffProfile) {

                                    $updateProfile = $conn->prepare(
                                        "UPDATE staff_profiles
                                        SET first_name = ?,
                                            middle_name = ?,
                                            last_name = ?,
                                            suffix = ?,
                                            position = ?,
                                            contact_number = ?
                                        WHERE user_id = ?"
                                    );

                                    $updateProfile->bind_param(
                                        'ssssssi',
                                        $firstName,
                                        $middleName,
                                        $lastName,
                                        $suffix,
                                        $position,
                                        $contactNumber,
                                        $userId
                                    );

                                    $updateProfile->execute();
                                    $updateProfile->close();

                                } else {

                                    $insertProfile = $conn->prepare(
                                        "INSERT INTO staff_profiles
                                        (
                                            user_id,
                                            first_name,
                                            middle_name,
                                            last_name,
                                            suffix,
                                            contact_number
                                        )
                                        VALUES (?, ?, ?, ?, ?, ?)"
                                    );

                                    $insertProfile->bind_param(
                                        'isssss',
                                        $userId,
                                        $firstName,
                                        $middleName,
                                        $lastName,
                                        $suffix,
                                        $contactNumber
                                    );

                                    $insertProfile->execute();
                                    $insertProfile->close();
                                }
                            }

                            /* ---------------------------------
                               STUDENT PROFILE
                            --------------------------------- */
                            elseif ($originalRole === 'student') {

                                $sex = trim($_POST['sex'] ?? '');
                                $birthDate = trim($_POST['birth_date'] ?? '');
                                $college = trim($_POST['college'] ?? '');
                                $course = trim($_POST['course'] ?? '');
                                $yearLevel = trim($_POST['year_level'] ?? '');
                                $section = trim($_POST['section'] ?? '');
                                $address = trim($_POST['address'] ?? '');

                                $emergencyName = trim(
                                    $_POST['emergency_contact_name'] ?? ''
                                );

                                $emergencyNumber = trim(
                                    $_POST['emergency_contact_number'] ?? ''
                                );

                                $studentProfileCheck = $conn->prepare(
                                    "SELECT student_id
                                     FROM student_profiles
                                     WHERE user_id = ?
                                     LIMIT 1"
                                );

                                $studentProfileCheck->bind_param('i', $userId);
                                $studentProfileCheck->execute();

                                $studentProfile = $studentProfileCheck
                                    ->get_result()
                                    ->fetch_assoc();

                                $studentProfileCheck->close();

                                if ($studentProfile) {

                                    $updateStudent = $conn->prepare(
                                        "UPDATE student_profiles
                                         SET first_name = ?,
                                             middle_name = ?,
                                             last_name = ?,
                                             suffix = ?,
                                             sex = ?,
                                             birth_date = NULLIF(?, ''),
                                             contact_number = ?,
                                             college = ?,
                                             course = ?,
                                             year_level = ?,
                                             section = ?,
                                             address = ?,
                                             emergency_contact_name = ?,
                                             emergency_contact_number = ?
                                         WHERE user_id = ?"
                                    );

                                    $updateStudent->bind_param(
                                        'ssssssssssssssi',
                                        $firstName,
                                        $middleName,
                                        $lastName,
                                        $suffix,
                                        $sex,
                                        $birthDate,
                                        $contactNumber,
                                        $college,
                                        $course,
                                        $yearLevel,
                                        $section,
                                        $address,
                                        $emergencyName,
                                        $emergencyNumber,
                                        $userId
                                    );

                                    $updateStudent->execute();
                                    $updateStudent->close();

                                } else {

                                    $studentNumber = trim(
                                        $_POST['student_number'] ?? ''
                                    );

                                    if ($studentNumber === '') {
                                        throw new Exception(
                                            'Student number is required for a missing student profile.'
                                        );
                                    }

                                    $insertStudent = $conn->prepare(
                                        "INSERT INTO student_profiles
                                        (
                                            user_id,
                                            student_number,
                                            first_name,
                                            middle_name,
                                            last_name,
                                            suffix,
                                            sex,
                                            birth_date,
                                            contact_number,
                                            college,
                                            course,
                                            year_level,
                                            section,
                                            address,
                                            emergency_contact_name,
                                            emergency_contact_number
                                        )
                                        VALUES
                                        (
                                            ?, ?, ?, ?, ?, ?, ?, NULLIF(?, ''),
                                            ?, ?, ?, ?, ?, ?, ?, ?
                                        )"
                                    );

                                    $insertStudent->bind_param(
                                        'isssssssssssssss',
                                        $userId,
                                        $studentNumber,
                                        $firstName,
                                        $middleName,
                                        $lastName,
                                        $suffix,
                                        $sex,
                                        $birthDate,
                                        $contactNumber,
                                        $college,
                                        $course,
                                        $yearLevel,
                                        $section,
                                        $address,
                                        $emergencyName,
                                        $emergencyNumber
                                    );

                                    $insertStudent->execute();
                                    $insertStudent->close();
                                }
                            }

                            $conn->commit();

                            um_redirect('updated=1');

                        } catch (Throwable $e) {

                            $conn->rollback();

                            $message = 'Unable to update account/profile. ' .
                                $e->getMessage();

                            $messageType = 'danger';
                        }
                    }
                }
            }
        }

        /* =================================================
           RESET PASSWORD
        ================================================= */
        elseif ($action === 'reset_password') {

            $userId = (int)($_POST['user_id'] ?? 0);
            $newPassword = $_POST['new_password'] ?? '';
            $confirmPassword = $_POST['confirm_password'] ?? '';

            if ($userId <= 0) {
                $message = 'Invalid account.';
                $messageType = 'danger';

            } elseif (strlen($newPassword) < 8) {
                $message = 'Password must contain at least 8 characters.';
                $messageType = 'danger';

            } elseif ($newPassword !== $confirmPassword) {
                $message = 'Passwords do not match.';
                $messageType = 'danger';

            } else {

                $hashedPassword = password_hash(
                    $newPassword,
                    PASSWORD_DEFAULT
                );

                $stmt = $conn->prepare(
                    "UPDATE users
                     SET password = ?
                     WHERE user_id = ?"
                );

                $stmt->bind_param(
                    'si',
                    $hashedPassword,
                    $userId
                );

                if ($stmt->execute()) {
                    $stmt->close();
                    um_redirect('password_reset=1');
                } else {
                    $stmt->close();
                    $message = 'Unable to reset password.';
                    $messageType = 'danger';
                }
            }
        }

        /* =================================================
           ACCOUNT STATUS
        ================================================= */
        elseif ($action === 'toggle_status') {

            $userId = (int)($_POST['user_id'] ?? 0);
            $newStatus = $_POST['new_status'] ?? '';

            $allowedStatuses = ['active', 'inactive', 'suspended'];

            if (
                $userId <= 0 ||
                !in_array($newStatus, $allowedStatuses, true)
            ) {
                $message = 'Invalid account status request.';
                $messageType = 'danger';

            } elseif ($userId === currentUserId()) {
                $message = 'You cannot change the status of your own account.';
                $messageType = 'danger';

            } else {

                $stmt = $conn->prepare(
                    "UPDATE users
                     SET account_status = ?
                     WHERE user_id = ?"
                );

                $stmt->bind_param(
                    'si',
                    $newStatus,
                    $userId
                );

                if ($stmt->execute()) {
                    $stmt->close();
                    um_redirect('status_updated=1');
                } else {
                    $stmt->close();
                    $message = 'Unable to update account status.';
                    $messageType = 'danger';
                }
            }
        }
    }
}

/* =========================================================
   FLASH MESSAGES
========================================================= */
if (isset($_GET['created'])) {
    $message = 'Staff account successfully created.';
}

if (isset($_GET['updated'])) {
    $message = 'Account and profile successfully updated.';
}

if (isset($_GET['password_reset'])) {
    $message = 'Password successfully reset.';
}

if (isset($_GET['status_updated'])) {
    $message = 'Account status successfully updated.';
}

/* =========================================================
   FILTERS
========================================================= */
$search = trim($_GET['search'] ?? '');
$roleFilter = $_GET['role'] ?? '';
$statusFilter = $_GET['status'] ?? '';

$where = [];
$params = [];
$types = '';

if ($search !== '') {

    $where[] = "
        (
            u.username LIKE ?
            OR u.email LIKE ?
            OR sp.first_name LIKE ?
            OR sp.middle_name LIKE ?
            OR sp.last_name LIKE ?
            OR sp.position LIKE ?
            OR st.first_name LIKE ?
            OR st.middle_name LIKE ?
            OR st.last_name LIKE ?
            OR st.student_number LIKE ?
            OR st.course LIKE ?
            OR st.college LIKE ?
        )
    ";

    $searchTerm = '%' . $search . '%';

    for ($i = 0; $i < 12; $i++) {
        $params[] = $searchTerm;
        $types .= 's';
    }
}

if (
    in_array(
        $roleFilter,
        ['administrator', 'counselor', 'student'],
        true
    )
) {
    $where[] = 'u.role = ?';
    $params[] = $roleFilter;
    $types .= 's';
}

if (
    in_array(
        $statusFilter,
        ['active', 'inactive', 'suspended'],
        true
    )
) {
    $where[] = 'u.account_status = ?';
    $params[] = $statusFilter;
    $types .= 's';
}

$whereSQL = $where
    ? 'WHERE ' . implode(' AND ', $where)
    : '';

/* =========================================================
   ACCOUNT COUNTS
========================================================= */
$summaryQuery = "
    SELECT
        COUNT(*) AS total_accounts,
        SUM(role = 'administrator') AS administrators,
        SUM(role = 'counselor') AS counselors,
        SUM(role = 'student') AS students,
        SUM(account_status = 'active') AS active_accounts
    FROM users
";

$summaryResult = $conn->query($summaryQuery);
$summary = $summaryResult->fetch_assoc();

/* =========================================================
   ACCOUNT DIRECTORY
========================================================= */
$sql = "
    SELECT
        u.user_id,
        u.username,
        u.email,
        u.role,
        u.account_status,
        u.created_at,

        sp.first_name AS staff_first_name,
        sp.middle_name AS staff_middle_name,
        sp.last_name AS staff_last_name,
        sp.suffix AS staff_suffix,
        sp.position AS staff_position,
        sp.contact_number AS staff_contact,

        st.student_number,
        st.first_name AS student_first_name,
        st.middle_name AS student_middle_name,
        st.last_name AS student_last_name,
        st.suffix AS student_suffix,
        st.sex,
        st.birth_date,
        st.contact_number AS student_contact,
        st.college,
        st.course,
        st.year_level,
        st.section,
        st.address,
        st.emergency_contact_name,
        st.emergency_contact_number

    FROM users u

    LEFT JOIN staff_profiles sp
        ON sp.user_id = u.user_id

    LEFT JOIN student_profiles st
        ON st.user_id = u.user_id

    $whereSQL

    ORDER BY u.created_at DESC
";

$stmt = $conn->prepare($sql);

if ($params) {
    $stmt->bind_param($types, ...$params);
}

$stmt->execute();
$result = $stmt->get_result();

$accounts = [];

while ($row = $result->fetch_assoc()) {
    $accounts[] = $row;
}

$stmt->close();

/* =========================================================
   SHARED ADMIN LAYOUT
========================================================= */
require_once __DIR__ . '/../includes/header.php';
require_once __DIR__ . '/../includes/sidebar.php';
?>

<div class="main-wrapper">
    <?php require_once __DIR__ . '/../includes/navbar.php'; ?>

    <div class="page-content">

        <div class="page-title">
            User Management
        </div>

        <div class="page-subtitle">
            Manage administrator, counselor, and student accounts.
        </div>

        <?php if ($message !== ''): ?>
            <div class="alert alert-<?= um_escape($messageType) ?>"
                 style="margin-bottom:20px;">
                <?= um_escape($message) ?>
            </div>
        <?php endif; ?>

        <!-- SUMMARY -->
        <div class="dashboard-grid"
             style="display:grid;grid-template-columns:repeat(auto-fit,minmax(200px,1fr));gap:20px;margin-bottom:25px;">

            <div class="dashboard-card">
                <div class="dashboard-card-label">Total Accounts</div>
                <div class="dashboard-card-value">
                    <?= (int)$summary['total_accounts'] ?>
                </div>
            </div>

            <div class="dashboard-card">
                <div class="dashboard-card-label">Administrators</div>
                <div class="dashboard-card-value">
                    <?= (int)$summary['administrators'] ?>
                </div>
            </div>

            <div class="dashboard-card">
                <div class="dashboard-card-label">Counselors</div>
                <div class="dashboard-card-value">
                    <?= (int)$summary['counselors'] ?>
                </div>
            </div>

            <div class="dashboard-card">
                <div class="dashboard-card-label">Students</div>
                <div class="dashboard-card-value">
                    <?= (int)$summary['students'] ?>
                </div>
            </div>

            <div class="dashboard-card">
                <div class="dashboard-card-label">Active Accounts</div>
                <div class="dashboard-card-value">
                    <?= (int)$summary['active_accounts'] ?>
                </div>
            </div>

        </div>

        <!-- DIRECTORY -->
        <div class="content-card">

            <div class="content-card-header"
                 style="display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:15px;">

                <div>
                    <div class="content-card-title">All System Accounts</div>
                    <div class="page-subtitle">
                        Administrators, counselors, and students
                    </div>
                </div>

                <button type="button"
                        class="btn-primary-green"
                        onclick="openCreateModal()">
                    <i class="fas fa-user-plus"></i>
                    Create Staff Account
                </button>

            </div>

            <!-- FILTERS -->
            <form method="GET"
                  style="display:flex;gap:10px;flex-wrap:wrap;margin:20px 0;">

                <input type="text"
                       name="search"
                       value="<?= um_escape($search) ?>"
                       placeholder="Search name, username, email, student number..."
                       class="form-control"
                       style="flex:2;min-width:220px;">

                <select name="role"
                        class="form-control"
                        style="flex:1;min-width:150px;">

                    <option value="">All Roles</option>

                    <option value="administrator"
                        <?= $roleFilter === 'administrator' ? 'selected' : '' ?>>
                        Administrator
                    </option>

                    <option value="counselor"
                        <?= $roleFilter === 'counselor' ? 'selected' : '' ?>>
                        Counselor
                    </option>

                    <option value="student"
                        <?= $roleFilter === 'student' ? 'selected' : '' ?>>
                        Student
                    </option>

                </select>

                <select name="status"
                        class="form-control"
                        style="flex:1;min-width:150px;">

                    <option value="">All Statuses</option>

                    <option value="active"
                        <?= $statusFilter === 'active' ? 'selected' : '' ?>>
                        Active
                    </option>

                    <option value="inactive"
                        <?= $statusFilter === 'inactive' ? 'selected' : '' ?>>
                        Inactive
                    </option>

                    <option value="suspended"
                        <?= $statusFilter === 'suspended' ? 'selected' : '' ?>>
                        Suspended
                    </option>

                </select>

                <button type="submit"
                        class="btn-primary-green">
                    Search
                </button>

                <a href="users.php"
                   class="btn-outline-green">
                    Reset
                </a>

            </form>

            <div class="table-container">

                <table class="system-table">

                    <thead>
                        <tr>
                            <th>ID</th>
                            <th>Name</th>
                            <th>Username</th>
                            <th>Email</th>
                            <th>Role</th>
                            <th>Status</th>
                            <th>Date Created</th>
                            <th>Actions</th>
                        </tr>
                    </thead>

                    <tbody>

                    <?php if (empty($accounts)): ?>

                        <tr>
                            <td colspan="8"
                                style="text-align:center;padding:30px;">
                                No accounts found.
                            </td>
                        </tr>

                    <?php else: ?>

                        <?php foreach ($accounts as $account): ?>

                            <?php
                            $isStudent = $account['role'] === 'student';

                            if ($isStudent) {

                                $nameParts = [
                                    $account['student_first_name'],
                                    $account['student_middle_name'],
                                    $account['student_last_name'],
                                    $account['student_suffix']
                                ];

                                $name = trim(
                                    implode(
                                        ' ',
                                        array_filter(
                                            $nameParts,
                                            fn($v) => $v !== null && trim($v) !== ''
                                        )
                                    )
                                );

                                $name = $name !== ''
                                    ? $name
                                    : $account['username'] . ' (Profile incomplete)';

                            } else {

                                $nameParts = [
                                    $account['staff_first_name'],
                                    $account['staff_middle_name'],
                                    $account['staff_last_name'],
                                    $account['staff_suffix']
                                ];

                                $name = trim(
                                    implode(
                                        ' ',
                                        array_filter(
                                            $nameParts,
                                            fn($v) => $v !== null && trim($v) !== ''
                                        )
                                    )
                                );

                                $name = $name !== ''
                                    ? $name
                                    : $account['username'] . ' (Profile incomplete)';
                            }

                            $profileData = $account;

                            $accountJson = htmlspecialchars(
                                json_encode(
                                    $profileData,
                                    JSON_HEX_TAG |
                                    JSON_HEX_APOS |
                                    JSON_HEX_QUOT |
                                    JSON_HEX_AMP
                                ),
                                ENT_QUOTES,
                                'UTF-8'
                            );
                            ?>

                            <tr>

                                <td><?= (int)$account['user_id'] ?></td>

                                <td>
                                    <strong><?= um_escape($name) ?></strong>

                                    <?php if ($isStudent): ?>
                                        <div style="font-size:12px;color:#6c757d;">
                                            <?= um_escape(
                                                $account['student_number'] ?? ''
                                            ) ?>
                                        </div>
                                    <?php elseif (!empty($account['staff_position'])): ?>
                                        <div style="font-size:12px;color:#6c757d;">
                                            <?= um_escape(
                                                $account['staff_position']
                                            ) ?>
                                        </div>
                                    <?php endif; ?>
                                </td>

                                <td><?= um_escape($account['username']) ?></td>

                                <td><?= um_escape($account['email']) ?></td>

                                <td>
                                    <?php
                                    $roleLabels = [
                                        'administrator' => 'Administrator',
                                        'counselor' => 'Counselor',
                                        'student' => 'Student'
                                    ];
                                    ?>
                                    <?= um_escape(
                                        $roleLabels[$account['role']] ??
                                        $account['role']
                                    ) ?>
                                </td>

                                <td>
                                    <span class="status-badge"
                                          style="
                                            padding:5px 10px;
                                            border-radius:20px;
                                            font-size:12px;
                                            font-weight:bold;
                                            background:
                                            <?= $account['account_status'] === 'active'
                                                ? '#d1e7dd'
                                                : ($account['account_status'] === 'suspended'
                                                    ? '#f8d7da'
                                                    : '#fff3cd') ?>;
                                            color:
                                            <?= $account['account_status'] === 'active'
                                                ? '#0f5132'
                                                : ($account['account_status'] === 'suspended'
                                                    ? '#842029'
                                                    : '#664d03') ?>;
                                          ">
                                        <?= um_escape(
                                            ucfirst($account['account_status'])
                                        ) ?>
                                    </span>
                                </td>

                                <td>
                                    <?= $account['created_at']
                                        ? date(
                                            'M d, Y',
                                            strtotime($account['created_at'])
                                        )
                                        : '—' ?>
                                </td>

                                <td>

                                    <div style="display:flex;gap:5px;flex-wrap:wrap;">

                                        <button type="button"
                                                class="btn-outline-green"
                                                onclick="openEditModal(this)"
                                                data-account="<?= $accountJson ?>">
                                            <i class="fas fa-edit"></i>
                                            Edit
                                        </button>

                                        <button type="button"
                                                class="btn-outline-green"
                                                onclick="openPasswordModal(<?= (int)$account['user_id'] ?>, '<?= um_escape(addslashes($name)) ?>')">
                                            <i class="fas fa-key"></i>
                                            Password
                                        </button>

                                        <?php if (
                                            (int)$account['user_id'] !==
                                            (int)currentUserId()
                                        ): ?>

                                            <button type="button"
                                                    class="btn-outline-green"
                                                    onclick="openStatusModal(
                                                        <?= (int)$account['user_id'] ?>,
                                                        '<?= um_escape($name) ?>',
                                                        '<?= um_escape($account['account_status']) ?>'
                                                    )">
                                                <i class="fas fa-user-cog"></i>
                                                Status
                                            </button>

                                        <?php endif; ?>

                                    </div>

                                </td>

                            </tr>

                        <?php endforeach; ?>

                    <?php endif; ?>

                    </tbody>

                </table>

            </div>

            <div style="margin-top:15px;color:#6c757d;font-size:13px;">
                Displaying <?= count($accounts) ?> account(s).
            </div>

        </div>

    </div>

    <?php require_once __DIR__ . '/../includes/footer.php'; ?>
</div>

<!-- =========================================================
     CREATE STAFF MODAL
========================================================= -->
<div id="createModal"
     class="um-modal">

    <div class="um-modal-content">

        <div class="um-modal-header">
            <h3>Create Staff Account</h3>
            <button type="button"
                    onclick="closeModal('createModal')"
                    class="um-close">&times;</button>
        </div>

        <form method="POST">

            <input type="hidden"
                   name="csrf_token"
                   value="<?= um_escape($csrfToken) ?>">

            <input type="hidden"
                   name="action"
                   value="create_staff">

            <div class="um-form-grid">

                <div>
                    <label>First Name *</label>
                    <input type="text"
                           name="first_name"
                           required>
                </div>

                <div>
                    <label>Middle Name</label>
                    <input type="text"
                           name="middle_name">
                </div>

                <div>
                    <label>Last Name *</label>
                    <input type="text"
                           name="last_name"
                           required>
                </div>

                <div>
                    <label>Suffix</label>
                    <input type="text"
                           name="suffix">
                </div>

                <div>
                    <label>Position</label>
                    <input type="text"
                           name="position">
                </div>

                <div>
                    <label>Contact Number</label>
                    <input type="text"
                           name="contact_number">
                </div>

                <div>
                    <label>Username *</label>
                    <input type="text"
                           name="username"
                           required>
                </div>

                <div>
                    <label>Email *</label>
                    <input type="email"
                           name="email"
                           required>
                </div>

                <div>
                    <label>Role *</label>
                    <select name="role"
                            required>
                        <option value="counselor">Counselor</option>
                        <option value="administrator">Administrator</option>
                    </select>
                </div>

                <div>
                    <label>Password *</label>
                    <input type="password"
                           name="password"
                           minlength="8"
                           required>
                </div>

                <div>
                    <label>Confirm Password *</label>
                    <input type="password"
                           name="confirm_password"
                           minlength="8"
                           required>
                </div>

            </div>

            <div class="um-modal-actions">
                <button type="button"
                        class="btn-outline-green"
                        onclick="closeModal('createModal')">
                    Cancel
                </button>

                <button type="submit"
                        class="btn-primary-green">
                    Create Account
                </button>
            </div>

        </form>

    </div>
</div>

<!-- =========================================================
     EDIT ACCOUNT MODAL
========================================================= -->
<div id="editModal"
     class="um-modal">

    <div class="um-modal-content um-modal-wide">

        <div class="um-modal-header">
            <h3>Edit Account</h3>

            <button type="button"
                    onclick="closeModal('editModal')"
                    class="um-close">&times;</button>
        </div>

        <form method="POST">

            <input type="hidden"
                   name="csrf_token"
                   value="<?= um_escape($csrfToken) ?>">

            <input type="hidden"
                   name="action"
                   value="edit_account">

            <input type="hidden"
                   name="user_id"
                   id="edit_user_id">

            <input type="hidden"
                   name="role"
                   id="edit_role">

            <div class="um-section-title">
                Account Information
            </div>

            <div class="um-form-grid">

                <div>
                    <label>Username *</label>
                    <input type="text"
                           name="username"
                           id="edit_username"
                           required>
                </div>

                <div>
                    <label>Email *</label>
                    <input type="email"
                           name="email"
                           id="edit_email"
                           required>
                </div>

            </div>

            <div class="um-section-title">
                Profile Information
            </div>

            <div class="um-form-grid">

                <div>
                    <label>First Name *</label>
                    <input type="text"
                           name="first_name"
                           id="edit_first_name"
                           required>
                </div>

                <div>
                    <label>Middle Name</label>
                    <input type="text"
                           name="middle_name"
                           id="edit_middle_name">
                </div>

                <div>
                    <label>Last Name *</label>
                    <input type="text"
                           name="last_name"
                           id="edit_last_name"
                           required>
                </div>

                <div>
                    <label>Suffix</label>
                    <input type="text"
                           name="suffix"
                           id="edit_suffix">
                </div>

                <div>
                    <label>Contact Number</label>
                    <input type="text"
                           name="contact_number"
                           id="edit_contact_number">
                </div>

                <div id="positionField">
                    <label>Position</label>
                    <input type="text"
                           name="position"
                           id="edit_position">
                </div>

            </div>

            <!-- STUDENT-ONLY FIELDS -->
            <div id="studentFields">

                <div class="um-section-title">
                    Student Information
                </div>

                <div class="um-form-grid">

                    <div>
                        <label>Student Number</label>
                        <input type="text"
                               id="edit_student_number"
                               readonly>
                    </div>

                    <div>
                        <label>Sex</label>
                        <input type="text"
                               name="sex"
                               id="edit_sex">
                    </div>

                    <div>
                        <label>Birth Date</label>
                        <input type="date"
                               name="birth_date"
                               id="edit_birth_date">
                    </div>

                    <div>
                        <label>College</label>
                        <input type="text"
                               name="college"
                               id="edit_college">
                    </div>

                    <div>
                        <label>Course</label>
                        <input type="text"
                               name="course"
                               id="edit_course">
                    </div>

                    <div>
                        <label>Year Level</label>
                        <input type="text"
                               name="year_level"
                               id="edit_year_level">
                    </div>

                    <div>
                        <label>Section</label>
                        <input type="text"
                               name="section"
                               id="edit_section">
                    </div>

                    <div style="grid-column:1/-1;">
                        <label>Address</label>
                        <textarea name="address"
                                  id="edit_address"
                                  rows="3"></textarea>
                    </div>

                    <div>
                        <label>Emergency Contact Name</label>
                        <input type="text"
                               name="emergency_contact_name"
                               id="edit_emergency_contact_name">
                    </div>

                    <div>
                        <label>Emergency Contact Number</label>
                        <input type="text"
                               name="emergency_contact_number"
                               id="edit_emergency_contact_number">
                    </div>

                </div>

            </div>

            <div class="um-modal-actions">

                <button type="button"
                        class="btn-outline-green"
                        onclick="closeModal('editModal')">
                    Cancel
                </button>

                <button type="submit"
                        class="btn-primary-green">
                    Save Changes
                </button>

            </div>

        </form>

    </div>
</div>

<!-- =========================================================
     PASSWORD MODAL
========================================================= -->
<div id="passwordModal"
     class="um-modal">

    <div class="um-modal-content">

        <div class="um-modal-header">
            <h3>Reset Password</h3>

            <button type="button"
                    onclick="closeModal('passwordModal')"
                    class="um-close">&times;</button>
        </div>

        <form method="POST">

            <input type="hidden"
                   name="csrf_token"
                   value="<?= um_escape($csrfToken) ?>">

            <input type="hidden"
                   name="action"
                   value="reset_password">

            <input type="hidden"
                   name="user_id"
                   id="password_user_id">

            <p id="password_account_name"
               style="margin-bottom:15px;"></p>

            <div>
                <label>New Password *</label>

                <input type="password"
                       name="new_password"
                       minlength="8"
                       required>
            </div>

            <div style="margin-top:15px;">
                <label>Confirm New Password *</label>

                <input type="password"
                       name="confirm_password"
                       minlength="8"
                       required>
            </div>

            <div class="um-modal-actions">

                <button type="button"
                        class="btn-outline-green"
                        onclick="closeModal('passwordModal')">
                    Cancel
                </button>

                <button type="submit"
                        class="btn-primary-green">
                    Reset Password
                </button>

            </div>

        </form>

    </div>
</div>

<!-- =========================================================
     STATUS MODAL
========================================================= -->
<div id="statusModal"
     class="um-modal">

    <div class="um-modal-content">

        <div class="um-modal-header">
            <h3>Change Account Status</h3>

            <button type="button"
                    onclick="closeModal('statusModal')"
                    class="um-close">&times;</button>
        </div>

        <form method="POST">

            <input type="hidden"
                   name="csrf_token"
                   value="<?= um_escape($csrfToken) ?>">

            <input type="hidden"
                   name="action"
                   value="toggle_status">

            <input type="hidden"
                   name="user_id"
                   id="status_user_id">

            <p id="status_account_name"
               style="margin-bottom:15px;"></p>

            <label>Account Status</label>

            <select name="new_status"
                    id="status_new_status"
                    required>

                <option value="active">Active</option>
                <option value="inactive">Inactive</option>
                <option value="suspended">Suspended</option>

            </select>

            <div class="um-modal-actions">

                <button type="button"
                        class="btn-outline-green"
                        onclick="closeModal('statusModal')">
                    Cancel
                </button>

                <button type="submit"
                        class="btn-primary-green">
                    Update Status
                </button>

            </div>

        </form>

    </div>
</div>

<style>
.um-modal {
    display:none;
    position:fixed;
    inset:0;
    z-index:9999;
    background:rgba(0,0,0,.5);
    overflow-y:auto;
    padding:30px 15px;
}

.um-modal-content {
    background:#fff;
    width:100%;
    max-width:700px;
    margin:auto;
    border-radius:12px;
    padding:25px;
    box-shadow:0 10px 35px rgba(0,0,0,.15);
}

.um-modal-wide {
    max-width:1000px;
}

.um-modal-header {
    display:flex;
    justify-content:space-between;
    align-items:center;
    gap:15px;
    margin-bottom:25px;
}

.um-modal-header h3 {
    margin:0;
    font-size:20px;
}

.um-close {
    border:none;
    background:none;
    font-size:28px;
    cursor:pointer;
    color:#666;
}

.um-form-grid {
    display:grid;
    grid-template-columns:repeat(2,minmax(0,1fr));
    gap:15px;
}

.um-form-grid > div,
.um-modal-content form > div {
    min-width:0;
}

.um-modal-content label {
    display:block;
    margin-bottom:6px;
    font-size:13px;
    font-weight:600;
}

.um-modal-content input,
.um-modal-content select,
.um-modal-content textarea {
    width:100%;
    padding:10px;
    border:1px solid #ced4da;
    border-radius:6px;
    font-size:14px;
    box-sizing:border-box;
}

.um-section-title {
    font-weight:700;
    color:#087b48;
    border-bottom:1px solid #e5e5e5;
    padding-bottom:8px;
    margin:20px 0 15px;
}

.um-modal-actions {
    display:flex;
    justify-content:flex-end;
    gap:10px;
    margin-top:25px;
    flex-wrap:wrap;
}

#studentFields {
    display:none;
}

@media(max-width:700px) {
    .um-form-grid {
        grid-template-columns:1fr;
    }

    .um-modal-content {
        padding:18px;
    }
}
</style>

<script>
function openModal(id) {
    document.getElementById(id).style.display = 'block';
}

function closeModal(id) {
    document.getElementById(id).style.display = 'none';
}

function openCreateModal() {
    openModal('createModal');
}

function openPasswordModal(userId, name) {
    document.getElementById('password_user_id').value = userId;
    document.getElementById('password_account_name').textContent =
        'Resetting password for: ' + name;

    openModal('passwordModal');
}

function openStatusModal(userId, name, currentStatus) {
    document.getElementById('status_user_id').value = userId;

    document.getElementById('status_account_name').textContent =
        'Account: ' + name;

    document.getElementById('status_new_status').value =
        currentStatus;

    openModal('statusModal');
}

function openEditModal(button) {

    const account = JSON.parse(
        button.getAttribute('data-account')
    );

    document.getElementById('edit_user_id').value =
        account.user_id;

    document.getElementById('edit_role').value =
        account.role;

    document.getElementById('edit_username').value =
        account.username || '';

    document.getElementById('edit_email').value =
        account.email || '';

    const isStudent = account.role === 'student';

    document.getElementById('studentFields').style.display =
        isStudent ? 'block' : 'none';

    document.getElementById('positionField').style.display =
        isStudent ? 'none' : 'block';

    if (isStudent) {

        document.getElementById('edit_first_name').value =
            account.student_first_name || '';

        document.getElementById('edit_middle_name').value =
            account.student_middle_name || '';

        document.getElementById('edit_last_name').value =
            account.student_last_name || '';

        document.getElementById('edit_suffix').value =
            account.student_suffix || '';

        document.getElementById('edit_contact_number').value =
            account.student_contact || '';

        document.getElementById('edit_student_number').value =
            account.student_number || '';

        document.getElementById('edit_sex').value =
            account.sex || '';

        document.getElementById('edit_birth_date').value =
            account.birth_date || '';

        document.getElementById('edit_college').value =
            account.college || '';

        document.getElementById('edit_course').value =
            account.course || '';

        document.getElementById('edit_year_level').value =
            account.year_level || '';

        document.getElementById('edit_section').value =
            account.section || '';

        document.getElementById('edit_address').value =
            account.address || '';

        document.getElementById('edit_emergency_contact_name').value =
            account.emergency_contact_name || '';

        document.getElementById('edit_emergency_contact_number').value =
            account.emergency_contact_number || '';

        document.getElementById('edit_position').value = '';

    } else {

        document.getElementById('edit_first_name').value =
            account.staff_first_name || '';

        document.getElementById('edit_middle_name').value =
            account.staff_middle_name || '';

        document.getElementById('edit_last_name').value =
            account.staff_last_name || '';

        document.getElementById('edit_suffix').value =
            account.staff_suffix || '';

        document.getElementById('edit_contact_number').value =
            account.staff_contact || '';

        document.getElementById('edit_position').value =
            account.staff_position || '';

        document.getElementById('edit_student_number').value = '';

        document.getElementById('edit_sex').value = '';
        document.getElementById('edit_birth_date').value = '';
        document.getElementById('edit_college').value = '';
        document.getElementById('edit_course').value = '';
        document.getElementById('edit_year_level').value = '';
        document.getElementById('edit_section').value = '';
        document.getElementById('edit_address').value = '';
        document.getElementById('edit_emergency_contact_name').value = '';
        document.getElementById('edit_emergency_contact_number').value = '';
    }

    openModal('editModal');
}

window.addEventListener('click', function(event) {

    const modals = document.querySelectorAll('.um-modal');

    modals.forEach(function(modal) {

        if (event.target === modal) {
            modal.style.display = 'none';
        }

    });

});
</script>