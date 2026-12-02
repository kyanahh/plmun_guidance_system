
<?php
// =========================================================
// ADMIN APPOINTMENTS MANAGEMENT
// File: admin/appointments.php
// =========================================================

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/auth.php';

$activePage = "appointments";

requireLogin();
requireRole('administrator');

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

// ---------------------------------------------------------
// DATABASE CONNECTION DETECTION
// ---------------------------------------------------------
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
    die('Database connection was not found. Check config/database.php.');
}

// ---------------------------------------------------------
// CSRF TOKEN
// ---------------------------------------------------------
if (empty($_SESSION['admin_appointments_csrf'])) {
    $_SESSION['admin_appointments_csrf'] = bin2hex(random_bytes(32));
}

$csrfToken = $_SESSION['admin_appointments_csrf'];

// ---------------------------------------------------------
// HELPERS
// ---------------------------------------------------------
function appointmentEscape($value)
{
    return htmlspecialchars((string)($value ?? ''), ENT_QUOTES, 'UTF-8');
}

function appointmentTableExists(mysqli $db, string $table): bool
{
    $stmt = $db->prepare("
        SELECT COUNT(*)
        FROM information_schema.tables
        WHERE table_schema = DATABASE()
        AND table_name = ?
    ");

    if (!$stmt) {
        return false;
    }

    $stmt->bind_param("s", $table);
    $stmt->execute();

    $result = $stmt->get_result()->fetch_row();
    $stmt->close();

    return !empty($result[0]);
}

function appointmentColumns(mysqli $db, string $table): array
{
    if (!appointmentTableExists($db, $table)) {
        return [];
    }

    $columns = [];

    $result = $db->query("SHOW COLUMNS FROM `$table`");

    if ($result) {
        while ($row = $result->fetch_assoc()) {
            $columns[] = $row['Field'];
        }
    }

    return $columns;
}

function appointmentPickColumn(array $columns, array $choices): ?string
{
    foreach ($choices as $choice) {
        if (in_array($choice, $columns, true)) {
            return $choice;
        }
    }

    return null;
}

function appointmentNameExpression(
    string $alias,
    array $columns
): string {
    $first = appointmentPickColumn(
        $columns,
        ['first_name', 'firstname', 'fname']
    );

    $middle = appointmentPickColumn(
        $columns,
        ['middle_name', 'middlename', 'mname']
    );

    $last = appointmentPickColumn(
        $columns,
        ['last_name', 'lastname', 'lname']
    );

    $suffix = appointmentPickColumn(
        $columns,
        ['suffix']
    );

    $parts = [];

    if ($first) {
        $parts[] = "COALESCE($alias.`$first`, '')";
    }

    if ($middle) {
        $parts[] = "NULLIF($alias.`$middle`, '')";
    }

    if ($last) {
        $parts[] = "COALESCE($alias.`$last`, '')";
    }

    if ($suffix) {
        $parts[] = "NULLIF($alias.`$suffix`, '')";
    }

    if (empty($parts)) {
        return "'Unknown'";
    }

    return "TRIM(CONCAT_WS(' ', " . implode(', ', $parts) . "))";
}

function appointmentFlash($type, $message)
{
    $_SESSION['appointment_flash'] = [
        'type' => $type,
        'message' => $message
    ];
}

function appointmentRedirect()
{
    header("Location: appointments.php");
    exit;
}

// ---------------------------------------------------------
// NOTIFICATION HELPER
// notifications.user_id references users.user_id
// ---------------------------------------------------------
function appointmentNotifyUser(
    mysqli $db,
    int $userId,
    string $title,
    string $message,
    string $type,
    int $relatedId
): bool {

    if ($userId <= 0 || !appointmentTableExists($db, 'notifications')) {
        return false;
    }

    $stmt = $db->prepare("
        INSERT INTO notifications (
            user_id,
            notification_title,
            notification_message,
            notification_type,
            related_id,
            is_read
        )
        VALUES (?, ?, ?, ?, ?, 0)
    ");

    if (!$stmt) {
        error_log('Appointment notification prepare error: ' . $db->error);
        return false;
    }

    $stmt->bind_param(
        "isssi",
        $userId,
        $title,
        $message,
        $type,
        $relatedId
    );

    $success = $stmt->execute();

    if (!$success) {
        error_log('Appointment notification error: ' . $stmt->error);
    }

    $stmt->close();

    return $success;
}


// ---------------------------------------------------------
// NOTIFY THE STUDENT ASSOCIATED WITH AN APPOINTMENT
// ---------------------------------------------------------
function appointmentNotifyStudent(
    mysqli $db,
    int $appointmentId,
    string $title,
    string $message,
    string $type
): bool {

    $stmt = $db->prepare("
        SELECT sp.user_id
        FROM appointments a
        INNER JOIN student_profiles sp
            ON sp.student_id = a.student_id
        WHERE a.appointment_id = ?
        LIMIT 1
    ");

    if (!$stmt) {
        return false;
    }

    $stmt->bind_param("i", $appointmentId);
    $stmt->execute();

    $student = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    if (!$student || empty($student['user_id'])) {
        return false;
    }

    return appointmentNotifyUser(
        $db,
        (int)$student['user_id'],
        $title,
        $message,
        $type,
        $appointmentId
    );
}


// ---------------------------------------------------------
// NOTIFY ALL REGISTERED COUNSELORS
// ---------------------------------------------------------
function appointmentNotifyCounselors(
    mysqli $db,
    int $appointmentId,
    string $title,
    string $message,
    string $type
): int {

    $stmt = $db->prepare("
        SELECT DISTINCT u.user_id
        FROM users u
        INNER JOIN staff_profiles sp
            ON sp.user_id = u.user_id
        WHERE LOWER(u.role) = 'counselor'
    ");

    if (!$stmt) {
        return 0;
    }

    $stmt->execute();
    $result = $stmt->get_result();

    $count = 0;

    while ($row = $result->fetch_assoc()) {

        if (appointmentNotifyUser(
            $db,
            (int)$row['user_id'],
            $title,
            $message,
            $type,
            $appointmentId
        )) {
            $count++;
        }
    }

    $stmt->close();

    return $count;
}


// ---------------------------------------------------------
// NOTIFY THE ASSIGNED COUNSELOR
// ---------------------------------------------------------
function appointmentNotifyAssignedCounselor(
    mysqli $db,
    int $appointmentId,
    string $title,
    string $message,
    string $type
): bool {

    $stmt = $db->prepare("
        SELECT u.user_id
        FROM appointments a
        INNER JOIN staff_profiles sp
            ON sp.staff_id = a.counselor_id
        INNER JOIN users u
            ON u.user_id = sp.user_id
        WHERE a.appointment_id = ?
        LIMIT 1
    ");

    if (!$stmt) {
        return false;
    }

    $stmt->bind_param("i", $appointmentId);
    $stmt->execute();

    $counselor = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    if (!$counselor) {
        return false;
    }

    return appointmentNotifyUser(
        $db,
        (int)$counselor['user_id'],
        $title,
        $message,
        $type,
        $appointmentId
    );
}

// ---------------------------------------------------------
// DETECT DATABASE STRUCTURE
// ---------------------------------------------------------
$studentColumns = appointmentColumns($db, 'student_profiles');
$userColumns = appointmentColumns($db, 'users');
$staffColumns = appointmentColumns($db, 'staff_profiles');

$studentPrimary = appointmentPickColumn(
    $studentColumns,
    ['student_id']
);

$studentUserFK = appointmentPickColumn(
    $studentColumns,
    ['user_id']
);

$userPrimary = appointmentPickColumn(
    $userColumns,
    ['user_id', 'id']
);

$staffPrimary = appointmentPickColumn(
    $staffColumns,
    ['staff_id']
);

$staffUserFK = appointmentPickColumn(
    $staffColumns,
    ['user_id']
);

// ---------------------------------------------------------
// STUDENT DISPLAY JOIN
// ---------------------------------------------------------
$studentJoin = '';
$studentName = "'Unknown Student'";
$studentNumber = "''";

if (
    $studentPrimary &&
    in_array('student_id', appointmentColumns($db, 'appointments'), true)
) {
    $studentJoin = "
        LEFT JOIN student_profiles sp
            ON sp.`$studentPrimary` = a.student_id
    ";

    $studentName = appointmentNameExpression('sp', $studentColumns);

    $studentNumberColumn = appointmentPickColumn(
        $studentColumns,
        ['student_number', 'student_no', 'studentnum']
    );

    if ($studentNumberColumn) {
        $studentNumber = "COALESCE(sp.`$studentNumberColumn`, '')";
    }

    if ($studentUserFK && $userPrimary) {
        $studentJoin .= "
            LEFT JOIN users su
                ON su.`$userPrimary` = sp.`$studentUserFK`
        ";

        if ($studentName === "'Unknown Student'") {
            $studentName = appointmentNameExpression('su', $userColumns);
        }
    }
}

// ---------------------------------------------------------
// COUNSELOR DISPLAY JOIN
// ---------------------------------------------------------
$counselorJoin = '';
$counselorName = "'Unassigned'";

if ($staffPrimary) {
    $counselorJoin = "
        LEFT JOIN staff_profiles cp
            ON cp.`$staffPrimary` = a.counselor_id
    ";

    $counselorName = appointmentNameExpression('cp', $staffColumns);

    if ($staffUserFK && $userPrimary) {
        $counselorJoin .= "
            LEFT JOIN users cu
                ON cu.`$userPrimary` = cp.`$staffUserFK`
        ";

        if ($counselorName === "'Unknown'") {
            $counselorName = appointmentNameExpression('cu', $userColumns);
        }
    }
}

// ---------------------------------------------------------
// COUNSELOR LIST
// ---------------------------------------------------------
$counselors = [];

if ($staffPrimary) {
    $counselorListQuery = "
        SELECT
            cp.`$staffPrimary` AS counselor_id,
            $counselorName AS counselor_name
        FROM staff_profiles cp
        INNER JOIN users cu
            ON cu.`$userPrimary` = cp.`$staffUserFK`
        WHERE LOWER(cu.role) = 'counselor'
        ORDER BY counselor_name ASC
    ";

    $counselorListResult = $db->query($counselorListQuery);

    if ($counselorListResult) {
        while ($row = $counselorListResult->fetch_assoc()) {
            $counselors[] = $row;
        }
    }
}

// ---------------------------------------------------------
// STUDENT LIST FOR ADMINISTRATOR-CREATED APPOINTMENTS
// ---------------------------------------------------------
$students = [];

if ($studentPrimary) {

    $studentListQuery = "
        SELECT
            sp.`$studentPrimary` AS student_id,
            $studentName AS student_name,
            $studentNumber AS student_number
        FROM student_profiles sp
    ";

    // Join users only if student_profiles has a user_id column.
    if ($studentUserFK && $userPrimary) {
        $studentListQuery .= "
            LEFT JOIN users su
                ON su.`$userPrimary` = sp.`$studentUserFK`
        ";
    }

    $studentListQuery .= "
        ORDER BY student_name ASC
    ";

    $studentListResult = $db->query($studentListQuery);

    if ($studentListResult) {
        while ($row = $studentListResult->fetch_assoc()) {
            $students[] = $row;
        }
    }
}

// ---------------------------------------------------------
// POST ACTIONS
// ---------------------------------------------------------
if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    $submittedToken = $_POST['csrf_token'] ?? '';

    if (!hash_equals($csrfToken, $submittedToken)) {
        appointmentFlash('error', 'Invalid security token. Please try again.');
        appointmentRedirect();
    }

    $action = $_POST['action'] ?? '';
    $appointmentId = (int)($_POST['appointment_id'] ?? 0);

    if ($appointmentId <= 0) {
        appointmentFlash('error', 'Invalid appointment ID.');
        appointmentRedirect();
    }

    // -----------------------------------------------------
// CREATE APPOINTMENT ON BEHALF OF A STUDENT
// -----------------------------------------------------
if ($action === 'create') {

    $studentId = (int)($_POST['student_id'] ?? 0);
    $appointmentDate = trim($_POST['appointment_date'] ?? '');
    $appointmentTime = trim($_POST['appointment_time'] ?? '');
    $appointmentType = trim($_POST['appointment_type'] ?? '');
    $reason = trim($_POST['reason'] ?? '');

    if (
        $studentId <= 0 ||
        $appointmentDate === '' ||
        $appointmentTime === '' ||
        $appointmentType === '' ||
        $reason === ''
    ) {
        appointmentFlash(
            'error',
            'Please complete all required appointment fields.'
        );

        appointmentRedirect();
    }

    // Validate date and time.
    $dateObject = DateTime::createFromFormat(
        '!Y-m-d',
        $appointmentDate
    );

    $timeObject = DateTime::createFromFormat(
        '!H:i',
        $appointmentTime
    );

    if (
        !$dateObject ||
        $dateObject->format('Y-m-d') !== $appointmentDate ||
        !$timeObject ||
        $timeObject->format('H:i') !== $appointmentTime
    ) {
        appointmentFlash('error', 'Invalid appointment date or time.');
        appointmentRedirect();
    }

    if ($appointmentDate < date('Y-m-d')) {
        appointmentFlash(
            'error',
            'Appointment date cannot be in the past.'
        );

        appointmentRedirect();
    }

    $allowedTypes = [
        'Individual Counseling',
        'Academic Counseling',
        'Personal Counseling',
        'Career Counseling',
        'Other'
    ];

    if (!in_array($appointmentType, $allowedTypes, true)) {
        appointmentFlash('error', 'Invalid appointment type.');
        appointmentRedirect();
    }

    // Verify that the selected student exists.
    $studentCheck = $db->prepare("
        SELECT student_id
        FROM student_profiles
        WHERE student_id = ?
        LIMIT 1
    ");

    $studentCheck->bind_param("i", $studentId);
    $studentCheck->execute();

    $studentExists = $studentCheck->get_result()->fetch_assoc();
    $studentCheck->close();

    if (!$studentExists) {
        appointmentFlash('error', 'Selected student was not found.');
        appointmentRedirect();
    }

    // Prevent duplicate pending or approved appointments.
    $duplicateStmt = $db->prepare("
        SELECT COUNT(*) AS total
        FROM appointments
        WHERE student_id = ?
          AND appointment_date = ?
          AND appointment_time = ?
          AND status IN ('pending', 'approved')
    ");

    $duplicateStmt->bind_param(
        "iss",
        $studentId,
        $appointmentDate,
        $appointmentTime
    );

    $duplicateStmt->execute();

    $duplicateCount = (int)$duplicateStmt
        ->get_result()
        ->fetch_assoc()['total'];

    $duplicateStmt->close();

    if ($duplicateCount > 0) {
        appointmentFlash(
            'error',
            'The student already has a pending or approved appointment for this date and time.'
        );

        appointmentRedirect();
    }

    // Insert using the same structure as student appointment requests.
    $stmt = $db->prepare("
        INSERT INTO appointments (
            student_id,
            counselor_id,
            appointment_date,
            appointment_time,
            appointment_type,
            reason,
            status
        )
        VALUES (?, NULL, ?, ?, ?, ?, 'pending')
    ");

    if (!$stmt) {
        appointmentFlash('error', 'Unable to prepare appointment creation.');
        appointmentRedirect();
    }

    $stmt->bind_param(
        "issss",
        $studentId,
        $appointmentDate,
        $appointmentTime,
        $appointmentType,
        $reason
    );

    if ($stmt->execute()) {

        $newAppointmentId = (int)$db->insert_id;

        appointmentNotifyStudent(
            $db,
            $newAppointmentId,
            'Appointment Created',
            'The administrator created a guidance appointment request on your behalf for ' .
                date('F d, Y', strtotime($appointmentDate)) .
                ' at ' .
                date('h:i A', strtotime($appointmentTime)) .
                '. The appointment is currently pending review.',
            'appointment_request'
        );

        appointmentNotifyCounselors(
            $db,
            $newAppointmentId,
            'New Appointment Request',
            'A new appointment request has been created by the administrator and is awaiting review.',
            'appointment_request'
        );

        appointmentFlash(
            'success',
            'Appointment successfully created. The request is now pending.'
        );

    } else {

        appointmentFlash(
            'error',
            'Unable to create appointment: ' . $stmt->error
        );
    }

    $stmt->close();

    appointmentRedirect();
}

    // -----------------------------------------------------
    // FETCH CURRENT APPOINTMENT
    // -----------------------------------------------------
    $checkStmt = $db->prepare("
        SELECT appointment_id, status
        FROM appointments
        WHERE appointment_id = ?
        LIMIT 1
    ");

    $checkStmt->bind_param("i", $appointmentId);
    $checkStmt->execute();

    $currentAppointment = $checkStmt->get_result()->fetch_assoc();
    $checkStmt->close();

    if (!$currentAppointment) {
        appointmentFlash('error', 'Appointment not found.');
        appointmentRedirect();
    }

    $currentStatus = $currentAppointment['status'];
// -----------------------------------------------------
// APPROVE APPOINTMENT
// -----------------------------------------------------
if ($action === 'approve') {

    $counselorId = (int)($_POST['counselor_id'] ?? 0);
    $notes = trim($_POST['counselor_notes'] ?? '');

    if ($currentStatus !== 'pending') {
        appointmentFlash(
            'error',
            'Only pending appointments can be approved.'
        );

        appointmentRedirect();
    }

    if ($counselorId <= 0) {
        appointmentFlash(
            'error',
            'Please select a counselor before approving this appointment.'
        );

        appointmentRedirect();
    }

    // Verify that the selected staff profile belongs to a counselor.
    $counselorCheck = $db->prepare("
        SELECT sp.staff_id
        FROM staff_profiles sp
        INNER JOIN users u
            ON u.user_id = sp.user_id
        WHERE sp.staff_id = ?
          AND LOWER(u.role) = 'counselor'
        LIMIT 1
    ");

    $counselorCheck->bind_param("i", $counselorId);
    $counselorCheck->execute();

    $validCounselor = $counselorCheck->get_result()->fetch_assoc();
    $counselorCheck->close();

    if (!$validCounselor) {
        appointmentFlash('error', 'Invalid counselor selected.');
        appointmentRedirect();
    }

    // Prevent assignment conflicts.
    $conflictStmt = $db->prepare("
        SELECT COUNT(*) AS total
        FROM appointments
        WHERE counselor_id = ?
          AND appointment_date = (
              SELECT appointment_date
              FROM appointments
              WHERE appointment_id = ?
          )
          AND appointment_time = (
              SELECT appointment_time
              FROM appointments
              WHERE appointment_id = ?
          )
          AND status = 'approved'
    ");

    $conflictStmt->bind_param(
        "iii",
        $counselorId,
        $appointmentId,
        $appointmentId
    );

    $conflictStmt->execute();

    $conflictCount = (int)$conflictStmt
        ->get_result()
        ->fetch_assoc()['total'];

    $conflictStmt->close();

    if ($conflictCount > 0) {
        appointmentFlash(
            'error',
            'The selected counselor already has an approved appointment at that date and time.'
        );

        appointmentRedirect();
    }

    $stmt = $db->prepare("
        UPDATE appointments
        SET
            status = 'approved',
            counselor_id = ?,
            counselor_notes = ?,
            updated_at = CURRENT_TIMESTAMP
        WHERE appointment_id = ?
          AND status = 'pending'
    ");

    $stmt->bind_param(
        "isi",
        $counselorId,
        $notes,
        $appointmentId
    );

    if ($stmt->execute() && $stmt->affected_rows === 1) {

        appointmentNotifyStudent(
            $db,
            $appointmentId,
            'Appointment Approved',
            'Your guidance appointment has been approved and assigned to a counselor. Please review your appointment details.',
            'appointment_approved'
        );

        appointmentNotifyAssignedCounselor(
            $db,
            $appointmentId,
            'Appointment Assigned',
            'An appointment has been approved and assigned to you by the administrator.',
            'appointment_assigned'
        );

        appointmentFlash(
            'success',
            'Appointment approved and counselor successfully assigned.'
        );

    } else {

        appointmentFlash(
            'error',
            'Failed to approve appointment. It may have already been processed.'
        );
    }

    $stmt->close();

    appointmentRedirect();
}

    // -----------------------------------------------------
    // REJECT APPOINTMENT
    // -----------------------------------------------------
    if ($action === 'reject') {

        $notes = trim($_POST['counselor_notes'] ?? '');

        if ($currentStatus !== 'pending') {
            appointmentFlash(
                'error',
                'Only pending appointments can be rejected.'
            );

            appointmentRedirect();
        }

        $stmt = $db->prepare("
            UPDATE appointments
            SET
                status = 'rejected',
                counselor_notes = ?,
                updated_at = CURRENT_TIMESTAMP
            WHERE appointment_id = ?
        ");

        $stmt->bind_param(
            "si",
            $notes,
            $appointmentId
        );

        if ($stmt->execute()) {
            appointmentFlash(
                'success',
                'Appointment request rejected.'
            );
        } else {
            appointmentFlash(
                'error',
                'Failed to reject appointment.'
            );
        }

        $stmt->close();

        appointmentRedirect();
    }

    // -----------------------------------------------------
    // CANCEL APPOINTMENT
    // -----------------------------------------------------
    if ($action === 'cancel') {

        if ($currentStatus !== 'approved') {
            appointmentFlash(
                'error',
                'Only approved appointments can be cancelled.'
            );

            appointmentRedirect();
        }

        $stmt = $db->prepare("
            UPDATE appointments
            SET
                status = 'cancelled',
                updated_at = CURRENT_TIMESTAMP
            WHERE appointment_id = ?
        ");

        $stmt->bind_param("i", $appointmentId);

        if ($stmt->execute()) {
            appointmentFlash(
                'success',
                'Appointment successfully cancelled.'
            );
        } else {
            appointmentFlash(
                'error',
                'Failed to cancel appointment.'
            );
        }

        $stmt->close();

        appointmentRedirect();
    }

    // -----------------------------------------------------
    // UPDATE COUNSELOR / NOTES
    // -----------------------------------------------------
    if ($action === 'update_details') {

        $counselorId = isset($_POST['counselor_id'])
            && $_POST['counselor_id'] !== ''
            ? (int)$_POST['counselor_id']
            : null;

        $notes = trim($_POST['counselor_notes'] ?? '');

        if (!in_array($currentStatus, ['pending', 'approved'], true)) {
            appointmentFlash(
                'error',
                'Only pending or approved appointments can be updated.'
            );

            appointmentRedirect();
        }

        if ($counselorId !== null && $staffPrimary) {

            $stmt = $db->prepare("
                UPDATE appointments
                SET
                    counselor_id = ?,
                    counselor_notes = ?,
                    updated_at = CURRENT_TIMESTAMP
                WHERE appointment_id = ?
            ");

            $stmt->bind_param(
                "isi",
                $counselorId,
                $notes,
                $appointmentId
            );

        } else {

            $stmt = $db->prepare("
                UPDATE appointments
                SET
                    counselor_id = NULL,
                    counselor_notes = ?,
                    updated_at = CURRENT_TIMESTAMP
                WHERE appointment_id = ?
            ");

            $stmt->bind_param(
                "si",
                $notes,
                $appointmentId
            );
        }

        if ($stmt && $stmt->execute()) {
            appointmentFlash(
                'success',
                'Appointment details updated.'
            );
        } else {
            appointmentFlash(
                'error',
                'Failed to update appointment details.'
            );
        }

        if ($stmt) {
            $stmt->close();
        }

        appointmentRedirect();
    }

    appointmentFlash('error', 'Invalid action.');
    appointmentRedirect();
}

// ---------------------------------------------------------
// FILTERS
// ---------------------------------------------------------
$search = trim($_GET['search'] ?? '');
$statusFilter = trim($_GET['status'] ?? '');
$typeFilter = trim($_GET['type'] ?? '');
$dateFilter = trim($_GET['date'] ?? '');

$allowedStatuses = [
    'pending',
    'approved',
    'completed',
    'rejected',
    'cancelled'
];

if (!in_array($statusFilter, $allowedStatuses, true)) {
    $statusFilter = '';
}

// ---------------------------------------------------------
// SUMMARY COUNTS
// ---------------------------------------------------------
$summary = [
    'total' => 0,
    'pending' => 0,
    'approved' => 0,
    'completed' => 0,
    'rejected' => 0,
    'cancelled' => 0
];

$summaryQuery = $db->query("
    SELECT
        COUNT(*) AS total,
        SUM(status = 'pending') AS pending,
        SUM(status = 'approved') AS approved,
        SUM(status = 'completed') AS completed,
        SUM(status = 'rejected') AS rejected,
        SUM(status = 'cancelled') AS cancelled
    FROM appointments
");

if ($summaryQuery) {
    $summary = array_merge(
        $summary,
        $summaryQuery->fetch_assoc()
    );
}

// ---------------------------------------------------------
// APPOINTMENT TYPES
// ---------------------------------------------------------
$appointmentTypes = [];

$typeQuery = $db->query("
    SELECT DISTINCT appointment_type
    FROM appointments
    WHERE appointment_type IS NOT NULL
      AND appointment_type != ''
    ORDER BY appointment_type ASC
");

if ($typeQuery) {
    while ($row = $typeQuery->fetch_assoc()) {
        $appointmentTypes[] = $row['appointment_type'];
    }
}

// ---------------------------------------------------------
// BUILD FILTER QUERY
// ---------------------------------------------------------
$where = [];
$params = [];
$types = '';

if ($search !== '') {

    $where[] = "(
        $studentName LIKE ?
        OR $studentNumber LIKE ?
        OR a.reason LIKE ?
        OR a.appointment_type LIKE ?
    )";

    $searchParam = "%$search%";

    $params[] = $searchParam;
    $params[] = $searchParam;
    $params[] = $searchParam;
    $params[] = $searchParam;

    $types .= 'ssss';
}

if ($statusFilter !== '') {
    $where[] = "a.status = ?";
    $params[] = $statusFilter;
    $types .= 's';
}

if ($typeFilter !== '') {
    $where[] = "a.appointment_type = ?";
    $params[] = $typeFilter;
    $types .= 's';
}

if ($dateFilter !== '') {
    $where[] = "a.appointment_date = ?";
    $params[] = $dateFilter;
    $types .= 's';
}

$whereSQL = '';

if (!empty($where)) {
    $whereSQL = 'WHERE ' . implode(' AND ', $where);
}

// ---------------------------------------------------------
// PAGINATION
// ---------------------------------------------------------
$perPage = 10;
$page = max(1, (int)($_GET['page'] ?? 1));

$countQuery = "
    SELECT COUNT(*) AS total
    FROM appointments a
    $studentJoin
    $counselorJoin
    $whereSQL
";

$countStmt = $db->prepare($countQuery);

if ($countStmt && !empty($params)) {
    $countStmt->bind_param($types, ...$params);
}

if ($countStmt) {
    $countStmt->execute();
    $totalRecords = (int)$countStmt->get_result()->fetch_assoc()['total'];
    $countStmt->close();
} else {
    $totalRecords = 0;
}

$totalPages = max(1, ceil($totalRecords / $perPage));
$page = min($page, $totalPages);
$offset = ($page - 1) * $perPage;

// ---------------------------------------------------------
// FETCH APPOINTMENTS
// ---------------------------------------------------------
$appointments = [];

$query = "
    SELECT
        a.*,
        $studentName AS student_name,
        $studentNumber AS student_number,
        $counselorName AS counselor_name
    FROM appointments a
    $studentJoin
    $counselorJoin
    $whereSQL
    ORDER BY
        CASE a.status
            WHEN 'pending' THEN 1
            WHEN 'approved' THEN 2
            WHEN 'completed' THEN 3
            WHEN 'rejected' THEN 4
            WHEN 'cancelled' THEN 5
            ELSE 6
        END,
        a.appointment_date DESC,
        a.appointment_time DESC
    LIMIT $perPage OFFSET $offset
";

$stmt = $db->prepare($query);

if ($stmt) {

    if (!empty($params)) {
        $stmt->bind_param($types, ...$params);
    }

    $stmt->execute();

    $result = $stmt->get_result();

    while ($row = $result->fetch_assoc()) {
        $appointments[] = $row;
    }

    $stmt->close();
}

// ---------------------------------------------------------
// FLASH MESSAGE
// ---------------------------------------------------------
$flash = $_SESSION['appointment_flash'] ?? null;
unset($_SESSION['appointment_flash']);

// ---------------------------------------------------------
// SHARED LAYOUT
// ---------------------------------------------------------
include __DIR__ . '/../includes/header.php';
include __DIR__ . '/../includes/sidebar.php';
include __DIR__ . '/../includes/navbar.php';
?>

<div class="main-wrapper">
    <div class="page-content">

        <div class="page-title">
            <h1>Appointments</h1>
            <p class="page-subtitle">
                Manage, review, and monitor student counseling appointments.
            </p>
        </div>

        <?php if ($flash): ?>
            <div class="alert alert-<?= appointmentEscape($flash['type']) ?>">
                <?= appointmentEscape($flash['message']) ?>
            </div>
        <?php endif; ?>

        <!-- SUMMARY CARDS -->
        <div class="dashboard-grid">

            <div class="dashboard-card">
                <div class="dashboard-card-icon">
                    <i class="fas fa-calendar-alt"></i>
                </div>
                <div class="dashboard-card-label">
                    Total Appointments
                </div>
                <div class="dashboard-card-value">
                    <?= number_format((int)$summary['total']) ?>
                </div>
            </div>

            <div class="dashboard-card">
                <div class="dashboard-card-icon">
                    <i class="fas fa-clock"></i>
                </div>
                <div class="dashboard-card-label">
                    Pending
                </div>
                <div class="dashboard-card-value">
                    <?= number_format((int)$summary['pending']) ?>
                </div>
            </div>

            <div class="dashboard-card">
                <div class="dashboard-card-icon">
                    <i class="fas fa-check-circle"></i>
                </div>
                <div class="dashboard-card-label">
                    Approved
                </div>
                <div class="dashboard-card-value">
                    <?= number_format((int)$summary['approved']) ?>
                </div>
            </div>

            <div class="dashboard-card">
                <div class="dashboard-card-icon">
                    <i class="fas fa-calendar-check"></i>
                </div>
                <div class="dashboard-card-label">
                    Completed
                </div>
                <div class="dashboard-card-value">
                    <?= number_format((int)$summary['completed']) ?>
                </div>
            </div>

            <div class="dashboard-card">
                <div class="dashboard-card-icon">
                    <i class="fas fa-times-circle"></i>
                </div>
                <div class="dashboard-card-label">
                    Rejected
                </div>
                <div class="dashboard-card-value">
                    <?= number_format((int)$summary['rejected']) ?>
                </div>
            </div>

            <div class="dashboard-card">
                <div class="dashboard-card-icon">
                    <i class="fas fa-ban"></i>
                </div>
                <div class="dashboard-card-label">
                    Cancelled
                </div>
                <div class="dashboard-card-value">
                    <?= number_format((int)$summary['cancelled']) ?>
                </div>
            </div>

        </div>

        <!-- FILTERS -->
        <div class="content-card">

            <div class="content-card-header">
                <div>
                    <h2 class="content-card-title">
                        Appointment Management
                    </h2>

                    <p class="page-subtitle">
                        Create, review, update, and manage student appointments.
                    </p>
                </div>

                <button
                    type="button"
                    class="btn-primary-green"
                    onclick="openModal('createAppointmentModal')"
                >
                    <i class="fas fa-plus"></i>
                    Create Appointment
                </button>
            </div>

            <form method="GET" class="filter-form">

                <div class="filter-group">
                    <input
                        type="text"
                        name="search"
                        class="form-control"
                        placeholder="Search student, number, or reason..."
                        value="<?= appointmentEscape($search) ?>"
                    >
                </div>

                <div class="filter-group">
                    <select name="status" class="form-control">
                        <option value="">All Statuses</option>

                        <?php foreach ($allowedStatuses as $status): ?>
                            <option
                                value="<?= appointmentEscape($status) ?>"
                                <?= $statusFilter === $status ? 'selected' : '' ?>
                            >
                                <?= ucfirst($status) ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>

                <div class="filter-group">
                    <select name="type" class="form-control">
                        <option value="">All Appointment Types</option>

                        <?php foreach ($appointmentTypes as $type): ?>
                            <option
                                value="<?= appointmentEscape($type) ?>"
                                <?= $typeFilter === $type ? 'selected' : '' ?>
                            >
                                <?= appointmentEscape($type) ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>

                <div class="filter-group">
                    <input
                        type="date"
                        name="date"
                        class="form-control"
                        value="<?= appointmentEscape($dateFilter) ?>"
                    >
                </div>

                <div class="filter-actions">
                    <button type="submit" class="btn-primary-green">
                        <i class="fas fa-search"></i>
                        Search
                    </button>

                    <a href="appointments.php" class="btn-outline-green">
                        <i class="fas fa-redo"></i>
                        Reset
                    </a>
                </div>

            </form>

            <!-- TABLE -->
            <div class="table-container">

                <table class="system-table">

                    <thead>
                        <tr>
                            <th>Student</th>
                            <th>Date</th>
                            <th>Time</th>
                            <th>Type</th>
                            <th>Counselor</th>
                            <th>Status</th>
                            <th>Actions</th>
                        </tr>
                    </thead>

                    <tbody>

                    <?php if (empty($appointments)): ?>

                        <tr>
                            <td colspan="7" class="text-center">
                                No appointments found.
                            </td>
                        </tr>

                    <?php else: ?>

                        <?php foreach ($appointments as $appointment): ?>

                            <?php
                            $status = $appointment['status'];

                            $statusClass = match ($status) {
                                'pending' => 'warning',
                                'approved' => 'success',
                                'completed' => 'success',
                                'rejected' => 'danger',
                                'cancelled' => 'secondary',
                                default => 'secondary'
                            };

                            $dateFormatted = date(
                                'F d, Y',
                                strtotime($appointment['appointment_date'])
                            );

                            $timeFormatted = date(
                                'h:i A',
                                strtotime($appointment['appointment_time'])
                            );
                            ?>

                            <tr>

                                <td>
                                    <strong>
                                        <?= appointmentEscape($appointment['student_name']) ?>
                                    </strong>

                                    <div class="table-subtext">
                                        <?= appointmentEscape($appointment['student_number']) ?>
                                    </div>
                                </td>

                                <td>
                                    <?= appointmentEscape($dateFormatted) ?>
                                </td>

                                <td>
                                    <?= appointmentEscape($timeFormatted) ?>
                                </td>

                                <td>
                                    <?= appointmentEscape($appointment['appointment_type'] ?: 'Not specified') ?>
                                </td>

                                <td>
                                    <?= appointmentEscape($appointment['counselor_name']) ?>
                                </td>

                                <td>
                                    <span class="status-badge status-<?= appointmentEscape($statusClass) ?>">
                                        <?= ucfirst(appointmentEscape($status)) ?>
                                    </span>
                                </td>

                                <td>

                                    <button
                                        type="button"
                                        class="btn-outline-green btn-sm"
                                        onclick="viewAppointment(<?= (int)$appointment['appointment_id'] ?>)"
                                    >
                                        <i class="fas fa-eye"></i>
                                        View
                                    </button>

                                    <?php if ($status === 'pending'): ?>

                                        <button
                                            type="button"
                                            class="btn-primary-green btn-sm"
                                            onclick="manageAppointment(<?= (int)$appointment['appointment_id'] ?>)"
                                        >
                                            <i class="fas fa-edit"></i>
                                            Manage
                                        </button>

                                    <?php elseif ($status === 'approved'): ?>

                                        <button
                                            type="button"
                                            class="btn-outline-green btn-sm"
                                            onclick="manageAppointment(<?= (int)$appointment['appointment_id'] ?>)"
                                        >
                                            <i class="fas fa-edit"></i>
                                            Manage
                                        </button>

                                    <?php endif; ?>

                                </td>

                            </tr>

                        <?php endforeach; ?>

                    <?php endif; ?>

                    </tbody>

                </table>

            </div>

            <!-- PAGINATION -->
            <?php if ($totalPages > 1): ?>

                <div class="pagination-container">

                    <div class="pagination-info">
                        Showing
                        <?= min($totalRecords, $offset + 1) ?>
                        -
                        <?= min($totalRecords, $offset + count($appointments)) ?>
                        of
                        <?= number_format($totalRecords) ?>
                        appointments
                    </div>

                    <div class="pagination">

                        <?php
                        $queryParams = $_GET;
                        ?>

                        <?php if ($page > 1): ?>
                            <?php
                            $queryParams['page'] = $page - 1;
                            ?>
                            <a href="?<?= http_build_query($queryParams) ?>">
                                &laquo;
                            </a>
                        <?php endif; ?>

                        <?php for (
                            $i = max(1, $page - 2);
                            $i <= min($totalPages, $page + 2);
                            $i++
                        ): ?>

                            <?php
                            $queryParams['page'] = $i;
                            ?>

                            <a
                                href="?<?= http_build_query($queryParams) ?>"
                                class="<?= $page == $i ? 'active' : '' ?>"
                            >
                                <?= $i ?>
                            </a>

                        <?php endfor; ?>

                        <?php if ($page < $totalPages): ?>

                            <?php
                            $queryParams['page'] = $page + 1;
                            ?>

                            <a href="?<?= http_build_query($queryParams) ?>">
                                &raquo;
                            </a>

                        <?php endif; ?>

                    </div>

                </div>

            <?php endif; ?>

        </div>

    </div>
</div>

<!-- ===================================================== -->
<!-- VIEW APPOINTMENT MODAL -->
<!-- ===================================================== -->
<div id="viewAppointmentModal" class="appointment-modal">

    <div class="appointment-modal-content">

        <div class="appointment-modal-header">
            <h2>Appointment Details</h2>

            <button
                type="button"
                class="modal-close"
                onclick="closeModal('viewAppointmentModal')"
            >
                &times;
            </button>
        </div>

        <div id="viewAppointmentContent">
            Loading...
        </div>

    </div>

</div>

<!-- ===================================================== -->
<!-- CREATE APPOINTMENT MODAL -->
<!-- ===================================================== -->
<div id="createAppointmentModal" class="appointment-modal">

    <div class="appointment-modal-content">

        <div class="appointment-modal-header">
            <h2>Create Appointment</h2>

            <button
                type="button"
                class="modal-close"
                onclick="closeModal('createAppointmentModal')"
            >
                &times;
            </button>
        </div>

        <form method="POST">

            <div class="modal-body">

                <input
                    type="hidden"
                    name="csrf_token"
                    value="<?= appointmentEscape($csrfToken) ?>"
                >

                <input
                    type="hidden"
                    name="action"
                    value="create"
                >

                <div class="modal-field">
                    <label for="create_student_id">
                        Select Student
                    </label>

                    <select
                        name="student_id"
                        id="create_student_id"
                        required
                    >
                        <option value="">Choose Student</option>

                        <?php foreach ($students as $student): ?>

                            <option value="<?= (int)$student['student_id'] ?>">
                                <?= appointmentEscape($student['student_name']) ?>

                                <?php if (!empty($student['student_number'])): ?>
                                    - <?= appointmentEscape($student['student_number']) ?>
                                <?php endif; ?>

                            </option>

                        <?php endforeach; ?>

                    </select>
                </div>

                <div class="modal-field">
                    <label for="create_appointment_date">
                        Appointment Date
                    </label>

                    <input
                        type="date"
                        name="appointment_date"
                        id="create_appointment_date"
                        min="<?= date('Y-m-d') ?>"
                        required
                    >
                </div>

                <div class="modal-field">
                    <label for="create_appointment_time">
                        Appointment Time
                    </label>

                    <input
                        type="time"
                        name="appointment_time"
                        id="create_appointment_time"
                        required
                    >
                </div>

                <div class="modal-field">
                    <label for="create_appointment_type">
                        Appointment Type
                    </label>

                    <select
                        name="appointment_type"
                        id="create_appointment_type"
                        required
                    >
                        <option value="">Select Appointment Type</option>
                        <option value="Individual Counseling">
                            Individual Counseling
                        </option>
                        <option value="Academic Counseling">
                            Academic Counseling
                        </option>
                        <option value="Personal Counseling">
                            Personal Counseling
                        </option>
                        <option value="Career Counseling">
                            Career Counseling
                        </option>
                        <option value="Other">
                            Other
                        </option>
                    </select>
                </div>

                <div class="modal-field">
                    <label for="create_reason">
                        Reason for Appointment
                    </label>

                    <textarea
                        name="reason"
                        id="create_reason"
                        placeholder="Enter the reason for the appointment..."
                        required
                    ></textarea>
                </div>

                <p class="table-subtext">
                    The appointment will initially be saved as Pending.
                    A counselor must review and approve the request.
                </p>

            </div>

            <div class="modal-footer">

                <button
                    type="button"
                    class="btn-outline-green"
                    onclick="closeModal('createAppointmentModal')"
                >
                    Cancel
                </button>

                <button
                    type="submit"
                    class="btn-primary-green"
                >
                    <i class="fas fa-save"></i>
                    Create Appointment
                </button>

            </div>

        </form>

    </div>

</div>

<!-- ===================================================== -->
<!-- MANAGE APPOINTMENT MODAL -->
<!-- ===================================================== -->
<div id="manageAppointmentModal" class="appointment-modal">

    <div class="appointment-modal-content">

        <div class="appointment-modal-header">
            <h2>Manage Appointment</h2>

            <button
                type="button"
                class="modal-close"
                onclick="closeModal('manageAppointmentModal')"
            >
                &times;
            </button>
        </div>

        <div id="manageAppointmentContent">
            Loading...
        </div>

    </div>

</div>

<style>
/* ---------------------------------------------------------
   APPOINTMENT PAGE SUPPORT STYLES
   --------------------------------------------------------- */

.dashboard-grid {
    display: grid;
    grid-template-columns: repeat(auto-fit, minmax(180px, 1fr));
    gap: 20px;
    margin-bottom: 25px;
}

.filter-form {
    display: flex;
    flex-wrap: wrap;
    gap: 12px;
    margin-bottom: 20px;
}

.filter-group {
    flex: 1;
    min-width: 180px;
}

.filter-group .form-control {
    width: 100%;
    padding: 10px 12px;
    border: 1px solid #ddd;
    border-radius: 8px;
}

.filter-actions {
    display: flex;
    gap: 10px;
    align-items: center;
}

.table-subtext {
    font-size: 12px;
    opacity: .7;
    margin-top: 4px;
}

.status-badge {
    display: inline-block;
    padding: 5px 10px;
    border-radius: 20px;
    font-size: 12px;
    font-weight: 600;
}

.status-warning {
    background: #fff3cd;
    color: #856404;
}

.status-success {
    background: #d4edda;
    color: #155724;
}

.status-danger {
    background: #f8d7da;
    color: #721c24;
}

.status-secondary {
    background: #e2e3e5;
    color: #383d41;
}

.btn-sm {
    padding: 6px 10px;
    font-size: 12px;
    margin: 2px;
    cursor: pointer;
}

.pagination-container {
    display: flex;
    justify-content: space-between;
    align-items: center;
    flex-wrap: wrap;
    gap: 15px;
    margin-top: 20px;
}

.pagination {
    display: flex;
    gap: 5px;
}

.pagination a {
    padding: 8px 12px;
    text-decoration: none;
    border: 1px solid #ddd;
    border-radius: 6px;
    color: inherit;
}

.pagination a.active {
    background: #198754;
    color: white;
    border-color: #198754;
}

.appointment-modal {
    display: none;
    position: fixed;
    inset: 0;
    z-index: 9999;
    background: rgba(0,0,0,.5);
    overflow-y: auto;
    padding: 30px 15px;
}

.appointment-modal-content {
    background: white;
    width: 100%;
    max-width: 700px;
    margin: 30px auto;
    border-radius: 12px;
    overflow: hidden;
}

.appointment-modal-header {
    padding: 20px;
    display: flex;
    justify-content: space-between;
    align-items: center;
    border-bottom: 1px solid #eee;
}

.appointment-modal-header h2 {
    margin: 0;
    font-size: 20px;
}

.modal-close {
    background: none;
    border: none;
    font-size: 28px;
    cursor: pointer;
}

.modal-body {
    padding: 20px;
}

.modal-footer {
    padding: 20px;
    border-top: 1px solid #eee;
    display: flex;
    justify-content: flex-end;
    flex-wrap: wrap;
    gap: 10px;
}

.modal-field {
    margin-bottom: 15px;
}

.modal-field label {
    display: block;
    font-weight: 600;
    margin-bottom: 7px;
}

.modal-field input,
.modal-field select,
.modal-field textarea {
    width: 100%;
    padding: 10px;
    border: 1px solid #ddd;
    border-radius: 8px;
}

.modal-field textarea {
    min-height: 100px;
    resize: vertical;
}

.appointment-detail-row {
    margin-bottom: 15px;
}

.appointment-detail-label {
    font-weight: 600;
    margin-bottom: 5px;
}

.appointment-detail-value {
    padding: 10px;
    background: #f8f9fa;
    border-radius: 8px;
}

.alert {
    padding: 14px 18px;
    margin-bottom: 20px;
    border-radius: 8px;
}

.alert-success {
    background: #d4edda;
    color: #155724;
}

.alert-error {
    background: #f8d7da;
    color: #721c24;
}

@media(max-width:768px) {
    .filter-form {
        flex-direction: column;
    }

    .filter-actions {
        width: 100%;
    }

    .pagination-container {
        flex-direction: column;
        align-items: flex-start;
    }
}
</style>

<script>
const appointmentData = <?= json_encode(
    $appointments,
    JSON_HEX_TAG |
    JSON_HEX_APOS |
    JSON_HEX_QUOT |
    JSON_HEX_AMP
) ?>;

const counselorData = <?= json_encode(
    $counselors,
    JSON_HEX_TAG |
    JSON_HEX_APOS |
    JSON_HEX_QUOT |
    JSON_HEX_AMP
) ?>;

const csrfToken = <?= json_encode($csrfToken) ?>;

function closeModal(id) {
    document.getElementById(id).style.display = 'none';
}

function openModal(id) {
    document.getElementById(id).style.display = 'block';
}

function escapeHTML(value) {
    const div = document.createElement('div');
    div.textContent = value ?? '';
    return div.innerHTML;
}

function getAppointment(id) {
    return appointmentData.find(
        appointment => parseInt(appointment.appointment_id) === parseInt(id)
    );
}

function viewAppointment(id) {

    const appointment = getAppointment(id);

    if (!appointment) {
        return;
    }

    const content = `
        <div class="modal-body">

            <div class="appointment-detail-row">
                <div class="appointment-detail-label">Student</div>
                <div class="appointment-detail-value">
                    ${escapeHTML(appointment.student_name)}
                </div>
            </div>

            <div class="appointment-detail-row">
                <div class="appointment-detail-label">Student Number</div>
                <div class="appointment-detail-value">
                    ${escapeHTML(appointment.student_number)}
                </div>
            </div>

            <div class="appointment-detail-row">
                <div class="appointment-detail-label">Appointment Date</div>
                <div class="appointment-detail-value">
                    ${escapeHTML(appointment.appointment_date)}
                </div>
            </div>

            <div class="appointment-detail-row">
                <div class="appointment-detail-label">Appointment Time</div>
                <div class="appointment-detail-value">
                    ${escapeHTML(appointment.appointment_time)}
                </div>
            </div>

            <div class="appointment-detail-row">
                <div class="appointment-detail-label">Appointment Type</div>
                <div class="appointment-detail-value">
                    ${escapeHTML(appointment.appointment_type)}
                </div>
            </div>

            <div class="appointment-detail-row">
                <div class="appointment-detail-label">Status</div>
                <div class="appointment-detail-value">
                    ${escapeHTML(appointment.status)}
                </div>
            </div>

            <div class="appointment-detail-row">
                <div class="appointment-detail-label">Assigned Counselor</div>
                <div class="appointment-detail-value">
                    ${escapeHTML(appointment.counselor_name)}
                </div>
            </div>

            <div class="appointment-detail-row">
                <div class="appointment-detail-label">Reason</div>
                <div class="appointment-detail-value">
                    ${escapeHTML(appointment.reason)}
                </div>
            </div>

            <div class="appointment-detail-row">
                <div class="appointment-detail-label">Counselor Notes</div>
                <div class="appointment-detail-value">
                    ${escapeHTML(appointment.counselor_notes)}
                </div>
            </div>

        </div>
    `;

    document.getElementById('viewAppointmentContent').innerHTML = content;

    openModal('viewAppointmentModal');
}

function manageAppointment(id) {

    const appointment = getAppointment(id);

    if (!appointment) {
        return;
    }

    let counselorOptions = `
        <option value="">Unassigned</option>
    `;

    counselorData.forEach(counselor => {

        const selected =
            String(counselor.counselor_id) ===
            String(appointment.counselor_id)
            ? 'selected'
            : '';

        counselorOptions += `
            <option
                value="${escapeHTML(counselor.counselor_id)}"
                ${selected}
            >
                ${escapeHTML(counselor.counselor_name)}
            </option>
        `;
    });

    let actionButtons = '';

    if (appointment.status === 'pending') {

        actionButtons = `
            <button
                type="submit"
                name="action"
                value="approve"
                class="btn-primary-green"
            >
                <i class="fas fa-check"></i>
                Approve
            </button>

            <button
                type="submit"
                name="action"
                value="reject"
                class="btn-outline-green"
                style="color:#dc3545"
            >
                <i class="fas fa-times"></i>
                Reject
            </button>
        `;

    } else if (appointment.status === 'approved') {

        actionButtons = `
            <button
                type="submit"
                name="action"
                value="update_details"
                class="btn-primary-green"
            >
                <i class="fas fa-save"></i>
                Save Changes
            </button>

            <button
                type="submit"
                name="action"
                value="cancel"
                class="btn-outline-green"
                style="color:#dc3545"
                onclick="return confirm('Are you sure you want to cancel this appointment?')"
            >
                <i class="fas fa-ban"></i>
                Cancel Appointment
            </button>
        `;
    }

    const content = `
        <form method="POST">

            <div class="modal-body">

                <input
                    type="hidden"
                    name="csrf_token"
                    value="${escapeHTML(csrfToken)}"
                >

                <input
                    type="hidden"
                    name="appointment_id"
                    value="${escapeHTML(appointment.appointment_id)}"
                >

                <div class="appointment-detail-row">
                    <div class="appointment-detail-label">
                        Student
                    </div>

                    <div class="appointment-detail-value">
                        ${escapeHTML(appointment.student_name)}
                    </div>
                </div>

                <div class="appointment-detail-row">
                    <div class="appointment-detail-label">
                        Appointment
                    </div>

                    <div class="appointment-detail-value">
                        ${escapeHTML(appointment.appointment_date)}
                        at
                        ${escapeHTML(appointment.appointment_time)}
                    </div>
                </div>

                <div class="appointment-detail-row">
                    <div class="appointment-detail-label">
                        Appointment Type
                    </div>

                    <div class="appointment-detail-value">
                        ${escapeHTML(appointment.appointment_type)}
                    </div>
                </div>

                <div class="appointment-detail-row">
                    <div class="appointment-detail-label">
                        Reason
                    </div>

                    <div class="appointment-detail-value">
                        ${escapeHTML(appointment.reason)}
                    </div>
                </div>

                <div class="modal-field">
                    <label for="counselor_id">
                        Assign Counselor
                    </label>

                    <select
                        name="counselor_id"
                        id="counselor_id"
                    >
                        ${counselorOptions}
                    </select>
                </div>

                <div class="modal-field">
                    <label for="counselor_notes">
                        Counselor Notes
                    </label>

                    <textarea
                        name="counselor_notes"
                        id="counselor_notes"
                        placeholder="Enter notes or remarks..."
                    >${escapeHTML(appointment.counselor_notes)}</textarea>
                </div>

            </div>

            <div class="modal-footer">
                ${actionButtons}
            </div>

        </form>
    `;

    document.getElementById('manageAppointmentContent').innerHTML = content;

    openModal('manageAppointmentModal');
}

window.addEventListener('click', function(event) {

    const modalIds = [
        'createAppointmentModal',
        'viewAppointmentModal',
        'manageAppointmentModal'
    ];

    modalIds.forEach(function(id) {

        const modal = document.getElementById(id);

        if (event.target === modal) {
            closeModal(id);
        }

    });

});

</script>

<?php include __DIR__ . '/../includes/footer.php'; ?>
