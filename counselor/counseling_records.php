
<?php
// ============================================================
// COUNSELOR COUNSELING RECORDS
// File: counselor/counseling_records.php
// ============================================================

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/auth.php';

$activePage = "counseling_records";

requireLogin();
requireRole('counselor');

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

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
}

if (!$db) {
    die('Database connection unavailable.');
}

// ------------------------------------------------------------
// HELPERS
// ------------------------------------------------------------

function counselorRecordEscape($value)
{
    return htmlspecialchars(
        (string)($value ?? ''),
        ENT_QUOTES,
        'UTF-8'
    );
}

function counselorRecordFlash($type, $message)
{
    $_SESSION['counselor_record_flash'] = [
        'type' => $type,
        'message' => $message
    ];
}

function counselorRecordRedirect()
{
    header('Location: counseling_records.php');
    exit;
}

function counselorRecordColumns(mysqli $db, string $table): array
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

function counselorRecordPick(array $columns, array $choices): ?string
{
    foreach ($choices as $choice) {
        if (in_array($choice, $columns, true)) {
            return $choice;
        }
    }

    return null;
}

function counselorRecordName(array $columns, string $alias): string
{
    $first = counselorRecordPick(
        $columns,
        ['first_name', 'firstname', 'fname']
    );

    $middle = counselorRecordPick(
        $columns,
        ['middle_name', 'middlename', 'mname']
    );

    $last = counselorRecordPick(
        $columns,
        ['last_name', 'lastname', 'lname']
    );

    $suffix = counselorRecordPick(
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

    if (!$parts) {
        return "'Unknown Student'";
    }

    return "TRIM(CONCAT_WS(' ', " . implode(', ', $parts) . "))";
}

// ------------------------------------------------------------
// CSRF
// ------------------------------------------------------------

if (empty($_SESSION['counselor_records_csrf'])) {
    $_SESSION['counselor_records_csrf'] =
        bin2hex(random_bytes(32));
}

$csrfToken = $_SESSION['counselor_records_csrf'];

// ------------------------------------------------------------
// CURRENT COUNSELOR
// ------------------------------------------------------------

$userId = currentUserId();

if (!$userId) {
    die('Unable to identify logged-in counselor.');
}

// ------------------------------------------------------------
// COUNSELOR PROFILE
// ------------------------------------------------------------

$staffColumns = counselorRecordColumns(
    $db,
    'staff_profiles'
);

$staffPK = counselorRecordPick(
    $staffColumns,
    ['staff_id']
);

$staffUserFK = counselorRecordPick(
    $staffColumns,
    ['user_id']
);

if (!$staffPK || !$staffUserFK) {
    die('Unable to identify counselor profile structure.');
}

$stmt = $db->prepare("
    SELECT *
    FROM staff_profiles
    WHERE `$staffUserFK` = ?
    LIMIT 1
");

$stmt->bind_param("i", $userId);
$stmt->execute();

$staffProfile = $stmt->get_result()->fetch_assoc();
$stmt->close();

if (!$staffProfile) {
    die('Counselor profile not found.');
}

$counselorId = (int)$staffProfile[$staffPK];

// ------------------------------------------------------------
// STUDENT PROFILE STRUCTURE
// ------------------------------------------------------------

$studentColumns = counselorRecordColumns(
    $db,
    'student_profiles'
);

$studentPK = counselorRecordPick(
    $studentColumns,
    ['student_id']
);

$studentNameExpression = counselorRecordName(
    $studentColumns,
    'sp'
);

$studentNumberColumn = counselorRecordPick(
    $studentColumns,
    ['student_number', 'student_no', 'studentnum']
);

if (!$studentPK) {
    die('Student profile structure is not supported.');
}

$studentNumberExpression = $studentNumberColumn
    ? "sp.`$studentNumberColumn`"
    : "'N/A'";

// ------------------------------------------------------------
// COUNSELING RECORD STRUCTURE
// ------------------------------------------------------------

$recordColumns = counselorRecordColumns(
    $db,
    'counseling_records'
);

$requiredRecordColumns = [
    'counseling_record_id',
    'appointment_id',
    'student_id',
    'counselor_id',
    'session_date',
    'session_type',
    'session_notes',
    'assessment_summary',
    'recommendations',
    'confidentiality_level',
    'created_at'
];

foreach ($requiredRecordColumns as $requiredColumn) {

    if (!in_array($requiredColumn, $recordColumns, true)) {
        die(
            'Counseling records database structure is missing: '
            . $requiredColumn
        );
    }
}

// ------------------------------------------------------------
// POST ACTIONS
// ------------------------------------------------------------

if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    $token = $_POST['csrf_token'] ?? '';

    if (
        !hash_equals(
            $_SESSION['counselor_records_csrf'],
            $token
        )
    ) {
        counselorRecordFlash(
            'error',
            'Invalid security token. Please try again.'
        );

        counselorRecordRedirect();
    }

    $action = $_POST['action'] ?? '';

    // --------------------------------------------------------
    // CREATE COUNSELING RECORD
    // --------------------------------------------------------

    if ($action === 'create_record') {

        $appointmentId = (int)(
            $_POST['appointment_id'] ?? 0
        );

        $sessionType = trim(
            $_POST['session_type'] ?? ''
        );

        $sessionNotes = trim(
            $_POST['session_notes'] ?? ''
        );

        $assessmentSummary = trim(
            $_POST['assessment_summary'] ?? ''
        );

        $recommendations = trim(
            $_POST['recommendations'] ?? ''
        );

        $confidentialityLevel = trim(
            $_POST['confidentiality_level'] ?? 'confidential'
        );

        // ----------------------------------------------------
        // VALIDATION
        // ----------------------------------------------------

        if ($appointmentId <= 0) {

            counselorRecordFlash(
                'error',
                'Invalid appointment selected.'
            );

            counselorRecordRedirect();
        }

        if ($sessionNotes === '') {

            counselorRecordFlash(
                'error',
                'Session notes are required.'
            );

            counselorRecordRedirect();
        }

        if (
            !in_array(
                $confidentialityLevel,
                ['confidential', 'restricted'],
                true
            )
        ) {

            counselorRecordFlash(
                'error',
                'Invalid confidentiality level.'
            );

            counselorRecordRedirect();
        }

        // ----------------------------------------------------
        // VERIFY APPOINTMENT OWNERSHIP AND STATUS
        // ----------------------------------------------------

        $stmt = $db->prepare("
            SELECT
                appointment_id,
                student_id,
                counselor_id,
                appointment_date,
                appointment_time,
                status
            FROM appointments
            WHERE appointment_id = ?
              AND counselor_id = ?
              AND status = 'completed'
            LIMIT 1
        ");

        $stmt->bind_param(
            "ii",
            $appointmentId,
            $counselorId
        );

        $stmt->execute();

        $appointment = $stmt->get_result()->fetch_assoc();

        $stmt->close();

        if (!$appointment) {

            counselorRecordFlash(
                'error',
                'Appointment not found, is not completed, or is not assigned to you.'
            );

            counselorRecordRedirect();
        }

        $studentId = (int)$appointment['student_id'];

        // ----------------------------------------------------
        // DUPLICATE PREVENTION
        // ----------------------------------------------------

        $stmt = $db->prepare("
            SELECT counseling_record_id
            FROM counseling_records
            WHERE appointment_id = ?
            LIMIT 1
        ");

        $stmt->bind_param(
            "i",
            $appointmentId
        );

        $stmt->execute();

        $existingRecord = $stmt->get_result()->fetch_assoc();

        $stmt->close();

        if ($existingRecord) {

            counselorRecordFlash(
                'error',
                'A counseling record already exists for this appointment.'
            );

            counselorRecordRedirect();
        }

        // ----------------------------------------------------
        // SESSION DATE BINDING
        // ----------------------------------------------------

        $sessionDate = $appointment['appointment_date'];

        if (!empty($appointment['appointment_time'])) {

            $sessionDate .= ' ' .
                $appointment['appointment_time'];
        } else {

            $sessionDate .= ' 00:00:00';
        }

        // ----------------------------------------------------
        // INSERT RECORD
        // ----------------------------------------------------

        $stmt = $db->prepare("
            INSERT INTO counseling_records (
                appointment_id,
                student_id,
                counselor_id,
                session_date,
                session_type,
                session_notes,
                assessment_summary,
                recommendations,
                confidentiality_level
            )
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)
        ");

        $stmt->bind_param(
            "iiissssss",
            $appointmentId,
            $studentId,
            $counselorId,
            $sessionDate,
            $sessionType,
            $sessionNotes,
            $assessmentSummary,
            $recommendations,
            $confidentialityLevel
        );

        if ($stmt->execute()) {

            counselorRecordFlash(
                'success',
                'Counseling record successfully created.'
            );

        } else {

            counselorRecordFlash(
                'error',
                'Unable to create counseling record. Please try again.'
            );
        }

        $stmt->close();

        counselorRecordRedirect();
    }

    // --------------------------------------------------------
    // CREATE CASE FROM COUNSELING RECORD
    // --------------------------------------------------------

    if ($action === 'create_case_from_record') {

        $recordId = (int)($_POST['record_id'] ?? 0);
        $caseTitle = trim($_POST['case_title'] ?? '');
        $caseCategory = trim($_POST['case_category'] ?? '');
        $casePriority = trim($_POST['case_priority'] ?? 'medium');

        $allowedCaseCategories = [
            'Academic',
            'Personal/Emotional',
            'Social/Interpersonal',
            'Family',
            'Career',
            'Behavioral',
            'Health',
            'Financial',
            'Crisis',
            'Other'
        ];

        $allowedPriorities = [
            'low',
            'medium',
            'high',
            'urgent'
        ];

        // --------------------------------------------------------
        // VALIDATION
        // --------------------------------------------------------

        if ($recordId <= 0 || $caseTitle === '') {

            counselorRecordFlash(
                'error',
                'A valid counseling record and case title are required.'
            );

            counselorRecordRedirect();
        }

        if (!in_array($caseCategory, $allowedCaseCategories, true)) {

            counselorRecordFlash(
                'error',
                'Please select a valid case category.'
            );

            counselorRecordRedirect();
        }

        if (!in_array($casePriority, $allowedPriorities, true)) {

            counselorRecordFlash(
                'error',
                'Invalid case priority.'
            );

            counselorRecordRedirect();
        }

        // --------------------------------------------------------
        // VERIFY COUNSELING RECORD OWNERSHIP
        // --------------------------------------------------------

        $stmt = $db->prepare("
            SELECT counseling_record_id, student_id
            FROM counseling_records
            WHERE counseling_record_id = ?
            AND counselor_id = ?
            LIMIT 1
        ");

        $stmt->bind_param(
            'ii',
            $recordId,
            $counselorId
        );

        $stmt->execute();

        $recordOwner = $stmt->get_result()->fetch_assoc();

        $stmt->close();

        if (!$recordOwner) {

            counselorRecordFlash(
                'error',
                'Counseling record not found or unauthorized.'
            );

            counselorRecordRedirect();
        }

        // --------------------------------------------------------
        // INSPECT CASE TABLE
        // --------------------------------------------------------

        $caseColumns = counselorRecordColumns(
            $db,
            'cases'
        );

        $requiredCaseColumns = [
            'case_id',
            'counseling_record_id',
            'student_id',
            'counselor_id',
            'case_title',
            'case_status'
        ];

        foreach ($requiredCaseColumns as $requiredColumn) {

            if (!in_array($requiredColumn, $caseColumns, true)) {

                counselorRecordFlash(
                    'error',
                    'The cases table is missing required field: ' . $requiredColumn
                );

                counselorRecordRedirect();
            }
        }

        // --------------------------------------------------------
        // PREVENT DUPLICATE CASE
        // --------------------------------------------------------

        $stmt = $db->prepare("
            SELECT case_id
            FROM cases
            WHERE counseling_record_id = ?
            LIMIT 1
        ");

        $stmt->bind_param(
            'i',
            $recordId
        );

        $stmt->execute();

        $existingCase = $stmt->get_result()->fetch_assoc();

        $stmt->close();

        if ($existingCase) {

            counselorRecordFlash(
                'error',
                'A case has already been created from this counseling record.'
            );

            counselorRecordRedirect();
        }

        // --------------------------------------------------------
        // PREPARE CASE DATA
        // --------------------------------------------------------

        $candidateValues = [

            'counseling_record_id' => $recordId,

            'student_id' => (int)$recordOwner['student_id'],

            'counselor_id' => $counselorId,

            'case_title' => $caseTitle,

            'case_category' => $caseCategory,

            'case_priority' => $casePriority,

            'case_status' => 'open',

            'date_opened' => date('Y-m-d'),

            'created_at' => date('Y-m-d H:i:s'),

            'updated_at' => date('Y-m-d H:i:s')
        ];

        $insertFields = [];
        $insertValues = [];
        $insertTypes = '';

        foreach ($candidateValues as $field => $value) {

            if (in_array($field, $caseColumns, true)) {

                $insertFields[] = '`' . $field . '`';

                $insertValues[] = $value;

                $insertTypes .= is_int($value) ? 'i' : 's';
            }
        }

        // --------------------------------------------------------
        // INSERT CASE
        // --------------------------------------------------------

        $sql = "
            INSERT INTO cases (
                " . implode(',', $insertFields) . "
            )
            VALUES (
                " . implode(',', array_fill(0, count($insertFields), '?')) . "
            )
        ";

        $stmt = $db->prepare($sql);

        if (!$stmt) {

            counselorRecordFlash(
                'error',
                'Unable to prepare case creation.'
            );

            counselorRecordRedirect();
        }

        $stmt->bind_param(
            $insertTypes,
            ...$insertValues
        );

        if ($stmt->execute()) {

            counselorRecordFlash(
                'success',
                'Case successfully created. You can now monitor the case and schedule follow-ups.'
            );

        } else {

            counselorRecordFlash(
                'error',
                'Unable to create the case. Please try again.'
            );
        }

        $stmt->close();

        counselorRecordRedirect();
    }

    // --------------------------------------------------------
    // EDIT COUNSELING RECORD
    // --------------------------------------------------------

    if ($action === 'edit_counseling_record') {

        $recordId = (int)($_POST['record_id'] ?? 0);

        $sessionType = trim($_POST['session_type'] ?? '');
        $sessionNotes = trim($_POST['session_notes'] ?? '');
        $assessmentSummary = trim($_POST['assessment_summary'] ?? '');
        $recommendations = trim($_POST['recommendations'] ?? '');
        $confidentialityLevel = trim($_POST['confidentiality_level'] ?? 'confidential');

        // --------------------------------------------------------
        // VALIDATION
        // --------------------------------------------------------

        if ($recordId <= 0 || $sessionNotes === '') {

            counselorRecordFlash(
                'error',
                'Record ID is invalid or session notes are required.'
            );

            counselorRecordRedirect();
        }

        $allowedSessionTypes = [
            '',
            'Individual Counseling',
            'Academic Counseling',
            'Personal Counseling',
            'Career Counseling',
            'Psychosocial Counseling',
            'Crisis Counseling',
            'Other'
        ];

        if (!in_array($sessionType, $allowedSessionTypes, true)) {

            counselorRecordFlash(
                'error',
                'Invalid session type selected.'
            );

            counselorRecordRedirect();
        }

        if (!in_array($confidentialityLevel, ['confidential', 'restricted'], true)) {

            counselorRecordFlash(
                'error',
                'Invalid confidentiality level.'
            );

            counselorRecordRedirect();
        }

        // --------------------------------------------------------
        // VERIFY RECORD OWNERSHIP
        // --------------------------------------------------------

        $stmt = $db->prepare("
            SELECT counseling_record_id
            FROM counseling_records
            WHERE counseling_record_id = ?
            AND counselor_id = ?
            LIMIT 1
        ");

        $stmt->bind_param(
            'ii',
            $recordId,
            $counselorId
        );

        $stmt->execute();

        $ownedRecord = $stmt->get_result()->fetch_assoc();

        $stmt->close();

        if (!$ownedRecord) {

            counselorRecordFlash(
                'error',
                'Record not found or you are not authorized to edit it.'
            );

            counselorRecordRedirect();
        }

        // --------------------------------------------------------
        // CHECK IF UPDATED_AT COLUMN EXISTS
        // --------------------------------------------------------

        $recordColumns = counselorRecordColumns(
            $db,
            'counseling_records'
        );

        // --------------------------------------------------------
        // UPDATE RECORD
        // --------------------------------------------------------

        if (in_array('updated_at', $recordColumns, true)) {

            $stmt = $db->prepare("
                UPDATE counseling_records
                SET
                    session_type = ?,
                    session_notes = ?,
                    assessment_summary = ?,
                    recommendations = ?,
                    confidentiality_level = ?,
                    updated_at = NOW()
                WHERE counseling_record_id = ?
                AND counselor_id = ?
            ");

        } else {

            $stmt = $db->prepare("
                UPDATE counseling_records
                SET
                    session_type = ?,
                    session_notes = ?,
                    assessment_summary = ?,
                    recommendations = ?,
                    confidentiality_level = ?
                WHERE counseling_record_id = ?
                AND counselor_id = ?
            ");
        }

        if (!$stmt) {

            counselorRecordFlash(
                'error',
                'Unable to prepare the counseling record update.'
            );

            counselorRecordRedirect();
        }

        $stmt->bind_param(
            'sssssii',
            $sessionType,
            $sessionNotes,
            $assessmentSummary,
            $recommendations,
            $confidentialityLevel,
            $recordId,
            $counselorId
        );

        if ($stmt->execute()) {

            counselorRecordFlash(
                'success',
                'Counseling record successfully updated.'
            );

        } else {

            counselorRecordFlash(
                'error',
                'Unable to update counseling record. Please try again.'
            );
        }

        $stmt->close();

        counselorRecordRedirect();
    }
}

// ------------------------------------------------------------
// FLASH MESSAGE
// ------------------------------------------------------------

$flash = $_SESSION['counselor_record_flash'] ?? null;

unset($_SESSION['counselor_record_flash']);

// ------------------------------------------------------------
// SEARCH AND FILTER
// ------------------------------------------------------------

$search = trim($_GET['search'] ?? '');

$page = max(
    1,
    (int)($_GET['page'] ?? 1)
);

$limit = 10;
$offset = ($page - 1) * $limit;

// ------------------------------------------------------------
// EXISTING COUNSELING RECORDS
// ------------------------------------------------------------

$where = [
    'cr.counselor_id = ?'
];

$params = [$counselorId];
$types = 'i';

if ($search !== '') {

    $where[] = "
        (
            CAST(cr.counseling_record_id AS CHAR) LIKE ?
            OR $studentNameExpression LIKE ?
            OR $studentNumberExpression LIKE ?
            OR cr.session_type LIKE ?
        )
    ";

    $searchTerm = '%' . $search . '%';

    $params[] = $searchTerm;
    $params[] = $searchTerm;
    $params[] = $searchTerm;
    $params[] = $searchTerm;

    $types .= 'ssss';
}

$whereSQL = implode(' AND ', $where);

// ------------------------------------------------------------
// COUNT RECORDS
// ------------------------------------------------------------

$countSQL = "
    SELECT COUNT(*) AS total
    FROM counseling_records cr
    LEFT JOIN student_profiles sp
        ON sp.student_id = cr.student_id
    WHERE $whereSQL
";

$stmt = $db->prepare($countSQL);

$stmt->bind_param(
    $types,
    ...$params
);

$stmt->execute();

$totalRecords = (int)$stmt->get_result()
    ->fetch_assoc()['total'];

$stmt->close();

$totalPages = max(
    1,
    (int)ceil($totalRecords / $limit)
);

// ------------------------------------------------------------
// FETCH RECORDS
// ------------------------------------------------------------

$sql = "
    SELECT
        cr.*,
        $studentNameExpression AS student_name,
        $studentNumberExpression AS student_number,

        (
            SELECT c.case_id
            FROM cases c
            WHERE c.counseling_record_id = cr.counseling_record_id
              AND c.counselor_id = cr.counselor_id
            LIMIT 1
        ) AS linked_case_id

    FROM counseling_records cr

    LEFT JOIN student_profiles sp
        ON sp.student_id = cr.student_id

    WHERE $whereSQL

    ORDER BY cr.session_date DESC

    LIMIT $limit OFFSET $offset
";

$stmt = $db->prepare($sql);

$stmt->bind_param(
    $types,
    ...$params
);

$stmt->execute();

$recordsResult = $stmt->get_result();

$records = [];

while ($row = $recordsResult->fetch_assoc()) {
    $records[] = $row;
}

$stmt->close();

// ------------------------------------------------------------
// COMPLETED APPOINTMENTS WITHOUT RECORDS
// ------------------------------------------------------------

$eligibleAppointments = [];

$eligibleSQL = "
    SELECT
        a.appointment_id,
        a.student_id,
        a.appointment_date,
        a.appointment_time,
        a.appointment_type,
        a.reason,
        $studentNameExpression AS student_name,
        $studentNumberExpression AS student_number
    FROM appointments a
    LEFT JOIN student_profiles sp
        ON sp.student_id = a.student_id
    LEFT JOIN counseling_records cr
        ON cr.appointment_id = a.appointment_id
    WHERE a.counselor_id = ?
      AND a.status = 'completed'
      AND cr.counseling_record_id IS NULL
    ORDER BY a.appointment_date DESC,
             a.appointment_time DESC
";

$stmt = $db->prepare($eligibleSQL);

$stmt->bind_param(
    "i",
    $counselorId
);

$stmt->execute();

$eligibleResult = $stmt->get_result();

while ($row = $eligibleResult->fetch_assoc()) {
    $eligibleAppointments[] = $row;
}

$stmt->close();

// ------------------------------------------------------------
// SUMMARY STATISTICS
// ------------------------------------------------------------

$stmt = $db->prepare("
    SELECT
        COUNT(*) AS total_records,
        SUM(
            CASE
                WHEN confidentiality_level = 'restricted'
                THEN 1 ELSE 0
            END
        ) AS restricted_records
    FROM counseling_records
    WHERE counselor_id = ?
");

$stmt->bind_param(
    "i",
    $counselorId
);

$stmt->execute();

$summary = $stmt->get_result()->fetch_assoc();

$stmt->close();

$totalCounselingRecords = (int)(
    $summary['total_records'] ?? 0
);

$restrictedRecords = (int)(
    $summary['restricted_records'] ?? 0
);

$pendingRecordAppointments = count(
    $eligibleAppointments
);

// ------------------------------------------------------------
// PAGE
// ------------------------------------------------------------

include __DIR__ . '/../includes/header.php';
include __DIR__ . '/../includes/sidebar.php';
include __DIR__ . '/../includes/navbar.php';

?>

<div class="main-wrapper">
<div class="page-content">

<div class="page-title">
    <h1>Counseling Records</h1>
    <p class="page-subtitle">
        Manage counseling session documentation and confidential student records.
    </p>
</div>

<!-- --------------------------------------------------------
     SUMMARY CARDS
--------------------------------------------------------- -->

<div class="dashboard-card-container">

    <div class="dashboard-card">
        <div class="dashboard-card-label">
            Total Records
        </div>

        <div class="dashboard-card-value">
            <?= $totalCounselingRecords ?>
        </div>
    </div>

    <div class="dashboard-card">
        <div class="dashboard-card-label">
            Completed Appointments Without Records
        </div>

        <div class="dashboard-card-value">
            <?= $pendingRecordAppointments ?>
        </div>
    </div>

    <div class="dashboard-card">
        <div class="dashboard-card-label">
            Restricted Records
        </div>

        <div class="dashboard-card-value">
            <?= $restrictedRecords ?>
        </div>
    </div>

</div>

<!-- --------------------------------------------------------
     COMPLETED APPOINTMENTS
--------------------------------------------------------- -->

<div class="content-card">

    <div class="content-card-header">
        <div>
            <h2 class="content-card-title">
                Completed Appointments
            </h2>

            <p class="page-subtitle">
                Create a counseling record for a completed appointment.
            </p>
        </div>
    </div>

    <div class="table-container">

        <table class="system-table">

            <thead>
                <tr>
                    <th>Student</th>
                    <th>Student Number</th>
                    <th>Date</th>
                    <th>Time</th>
                    <th>Appointment Type</th>
                    <th>Action</th>
                </tr>
            </thead>

            <tbody>

            <?php if (empty($eligibleAppointments)): ?>

                <tr>
                    <td colspan="6" class="text-center">
                        No completed appointments awaiting counseling records.
                    </td>
                </tr>

            <?php else: ?>

                <?php foreach ($eligibleAppointments as $appointment): ?>

                    <tr>

                        <td>
                            <?= counselorRecordEscape(
                                $appointment['student_name']
                            ) ?>
                        </td>

                        <td>
                            <?= counselorRecordEscape(
                                $appointment['student_number']
                            ) ?>
                        </td>

                        <td>
                            <?= date(
                                'F d, Y',
                                strtotime($appointment['appointment_date'])
                            ) ?>
                        </td>

                        <td>
                            <?= date(
                                'h:i A',
                                strtotime($appointment['appointment_time'])
                            ) ?>
                        </td>

                        <td>
                            <?= counselorRecordEscape(
                                $appointment['appointment_type']
                            ) ?>
                        </td>

                        <td>

                            <button
                                type="button"
                                class="btn-primary-green open-record-modal"
                                data-appointment-id="<?= (int)$appointment['appointment_id'] ?>"
                                data-student-name="<?= counselorRecordEscape($appointment['student_name']) ?>"
                                data-student-number="<?= counselorRecordEscape($appointment['student_number']) ?>"
                                data-session-date="<?= counselorRecordEscape($appointment['appointment_date']) ?>"
                                data-session-time="<?= counselorRecordEscape($appointment['appointment_time']) ?>"
                                data-appointment-type="<?= counselorRecordEscape($appointment['appointment_type']) ?>"
                            >
                                <i class="fas fa-file-medical"></i>
                                Create Record
                            </button>

                        </td>

                    </tr>

                <?php endforeach; ?>

            <?php endif; ?>

            </tbody>

        </table>

    </div>

</div>

<!-- --------------------------------------------------------
     COUNSELING RECORDS
--------------------------------------------------------- -->

<div class="content-card">

    <div class="content-card-header">

        <div>
            <h2 class="content-card-title">
                Counseling Record History
            </h2>
        </div>

    </div>

    <!-- SEARCH -->

    <form method="GET" class="record-search-form">

        <input
            type="text"
            name="search"
            placeholder="Search student, student number, session type, or record ID..."
            value="<?= counselorRecordEscape($search) ?>"
        >

        <button type="submit" class="btn-primary-green">
            <i class="fas fa-search"></i>
            Search
        </button>

        <?php if ($search !== ''): ?>

            <a
                href="counseling_records.php"
                class="btn-outline-green"
            >
                Clear
            </a>

        <?php endif; ?>

    </form>

    <div class="table-container">

        <table class="system-table">

            <thead>

                <tr>
                    <th>Record ID</th>
                    <th>Student</th>
                    <th>Student Number</th>
                    <th>Session Date</th>
                    <th>Session Type</th>
                    <th>Confidentiality</th>
                    <th>Created</th>
                    <th>Action</th>
                </tr>

            </thead>

            <tbody>

            <?php if (empty($records)): ?>

                <tr>
                    <td colspan="8" class="text-center">
                        No counseling records found.
                    </td>
                </tr>

            <?php else: ?>

                <?php foreach ($records as $record): ?>

                    <tr>

                        <td>
                            #<?= (int)$record['counseling_record_id'] ?>
                        </td>

                        <td>
                            <?= counselorRecordEscape(
                                $record['student_name']
                            ) ?>
                        </td>

                        <td>
                            <?= counselorRecordEscape(
                                $record['student_number']
                            ) ?>
                        </td>

                        <td>
                            <?= date(
                                'M d, Y h:i A',
                                strtotime($record['session_date'])
                            ) ?>
                        </td>

                        <td>
                            <?= counselorRecordEscape(
                                $record['session_type'] ?: 'Not specified'
                            ) ?>
                        </td>

                        <td>

                            <?php if ($record['confidentiality_level'] === 'restricted'): ?>

                                <span class="record-badge restricted">
                                    Restricted
                                </span>

                            <?php else: ?>

                                <span class="record-badge confidential">
                                    Confidential
                                </span>

                            <?php endif; ?>

                        </td>

                        <td>
                            <?= date(
                                'M d, Y',
                                strtotime($record['created_at'])
                            ) ?>
                        </td>

                        <td>
                            <button
                                type="button"
                                class="btn-primary-green view-counseling-record"
                                data-record-id="<?= (int)$record['counseling_record_id'] ?>"
                                data-student-name="<?= counselorRecordEscape($record['student_name']) ?>"
                                data-student-number="<?= counselorRecordEscape($record['student_number']) ?>"
                                data-session-date="<?= counselorRecordEscape(date('M d, Y h:i A', strtotime($record['session_date']))) ?>"
                                data-session-type="<?= counselorRecordEscape($record['session_type'] ?: 'Not specified') ?>"
                                data-session-notes="<?= counselorRecordEscape($record['session_notes']) ?>"
                                data-assessment="<?= counselorRecordEscape($record['assessment_summary']) ?>"
                                data-recommendations="<?= counselorRecordEscape($record['recommendations']) ?>"
                                data-confidentiality="<?= counselorRecordEscape($record['confidentiality_level']) ?>"
                                data-created="<?= counselorRecordEscape(date('M d, Y', strtotime($record['created_at']))) ?>"
                            >
                                <i class="fas fa-eye"></i>
                                View
                            </button>

                            <button
                                type="button"
                                class="btn-outline-green edit-counseling-record"
                                data-record-id="<?= (int)$record['counseling_record_id'] ?>"
                                data-session-type="<?= counselorRecordEscape($record['session_type']) ?>"
                                data-session-notes="<?= counselorRecordEscape($record['session_notes']) ?>"
                                data-assessment="<?= counselorRecordEscape($record['assessment_summary']) ?>"
                                data-recommendations="<?= counselorRecordEscape($record['recommendations']) ?>"
                                data-confidentiality="<?= counselorRecordEscape($record['confidentiality_level']) ?>"
                            >
                                <i class="fas fa-edit"></i>
                                Edit
                            </button>
                                <?php if (!empty($record['linked_case_id'])): ?>

                                    <a
                                        href="followups.php?case_id=<?= (int)$record['linked_case_id'] ?>"
                                        class="btn-primary-green mt-1"
                                        style="display:inline-block;text-decoration:none;"
                                    >
                                        <i class="fas fa-folder-open"></i>
                                        Open Follow-ups
                                    </a>

                                <?php else: ?>

                                    <button
                                        type="button"
                                        class="btn-primary-green create-case-record mt-1"
                                        data-record-id="<?= (int)$record['counseling_record_id'] ?>"
                                        data-student-name="<?= counselorRecordEscape($record['student_name']) ?>"
                                    >
                                        <i class="fas fa-folder-plus"></i>
                                        Create Case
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

        <div class="record-pagination">

            <?php for ($p = 1; $p <= $totalPages; $p++): ?>

                <a
                    href="?page=<?= $p ?>&search=<?= urlencode($search) ?>"
                    class="<?= $p === $page ? 'active' : '' ?>"
                >
                    <?= $p ?>
                </a>

            <?php endfor; ?>

        </div>

    <?php endif; ?>

</div>

</div>
</div>

<!-- ========================================================
     CREATE RECORD MODAL
========================================================= -->

<div id="createRecordModal" class="record-modal">

    <div class="record-modal-box">

        <div class="record-modal-header">

            <div>
                <h2>Create Counseling Record</h2>

                <p>
                    Document the counseling session.
                </p>
            </div>

            <button
                type="button"
                class="record-modal-close"
                onclick="closeRecordModal()"
            >
                &times;
            </button>

        </div>

        <div class="record-modal-body">

            <div class="record-warning">

                <i class="fas fa-lock"></i>

                <div>
                    <strong>Confidential Information</strong>

                    <p>
                        Counseling records contain sensitive personal information.
                        Enter only information relevant to the counseling session
                        and ensure that the confidentiality level is appropriate.
                    </p>
                </div>

            </div>

            <div class="record-student-information">

                <div class="record-information-item">

                    <label>Student Name</label>

                    <div id="recordStudentName">
                        -
                    </div>

                </div>

                <div class="record-information-item">

                    <label>Student Number</label>

                    <div id="recordStudentNumber">
                        -
                    </div>

                </div>

                <div class="record-information-item">

                    <label>Appointment Date</label>

                    <div id="recordAppointmentDate">
                        -
                    </div>

                </div>

                <div class="record-information-item">

                    <label>Appointment Type</label>

                    <div id="recordAppointmentType">
                        -
                    </div>

                </div>

            </div>

            <form
                method="POST"
                action="counseling_records.php"
                id="createRecordForm"
            >

                <input
                    type="hidden"
                    name="action"
                    value="create_record"
                >

                <input
                    type="hidden"
                    name="csrf_token"
                    value="<?= counselorRecordEscape($csrfToken) ?>"
                >

                <input
                    type="hidden"
                    name="appointment_id"
                    id="recordAppointmentId"
                >

                <!-- SESSION TYPE -->

                <div class="record-form-group">

                    <label for="sessionType">
                        Session Type
                    </label>

                    <select
                        name="session_type"
                        id="sessionType"
                    >

                        <option value="">
                            Select session type
                        </option>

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

                        <option value="Psychosocial Counseling">
                            Psychosocial Counseling
                        </option>

                        <option value="Crisis Counseling">
                            Crisis Counseling
                        </option>

                        <option value="Other">
                            Other
                        </option>

                    </select>

                </div>

                <!-- SESSION NOTES -->

                <div class="record-form-group">

                    <label for="sessionNotes">
                        Session Notes
                        <span class="required">*</span>
                    </label>

                    <textarea
                        name="session_notes"
                        id="sessionNotes"
                        rows="6"
                        required
                        placeholder="Document relevant details of the counseling session..."
                    ></textarea>

                </div>

                <!-- ASSESSMENT -->

                <div class="record-form-group">

                    <label for="assessmentSummary">
                        Assessment Summary
                    </label>

                    <textarea
                        name="assessment_summary"
                        id="assessmentSummary"
                        rows="4"
                        placeholder="Summarize the counselor's assessment..."
                    ></textarea>

                </div>

                <!-- RECOMMENDATIONS -->

                <div class="record-form-group">

                    <label for="recommendations">
                        Recommendations
                    </label>

                    <textarea
                        name="recommendations"
                        id="recommendations"
                        rows="4"
                        placeholder="Record recommendations, interventions, or suggested actions..."
                    ></textarea>

                </div>

                <!-- CONFIDENTIALITY -->

                <div class="record-form-group">

                    <label for="confidentialityLevel">
                        Confidentiality Level
                        <span class="required">*</span>
                    </label>

                    <select
                        name="confidentiality_level"
                        id="confidentialityLevel"
                        required
                    >

                        <option value="confidential">
                            Confidential
                        </option>

                        <option value="restricted">
                            Restricted
                        </option>

                    </select>

                    <small>
                        Restricted records should be treated as highly sensitive.
                    </small>

                </div>

                <!-- FORM ACTIONS -->

                <div class="record-modal-actions">

                    <button
                        type="button"
                        class="record-btn-cancel"
                        onclick="closeRecordModal()"
                    >
                        Cancel
                    </button>

                    <button
                        type="submit"
                        class="record-btn-save"
                    >
                        <i class="fas fa-save"></i>
                        Save Counseling Record
                    </button>

                </div>

            </form>

        </div>

    </div>

</div>

<!-- ========================================================
     VIEW COUNSELING RECORD MODAL
========================================================= -->

<div id="viewCounselingRecordModal" class="record-modal">

    <div class="record-modal-box view-record-modal-box">

        <div class="record-modal-header">

            <div>
                <h2>View Counseling Record</h2>

                <p>
                    Confidential counseling session documentation.
                </p>
            </div>

            <button
                type="button"
                class="record-modal-close"
                onclick="closeViewRecordModal()"
            >
                &times;
            </button>

        </div>

        <div class="record-modal-body">

            <!-- CONFIDENTIALITY WARNING -->

            <div class="record-warning">

                <i class="fas fa-lock"></i>

                <div>
                    <strong>Confidential Counseling Record</strong>

                    <p>
                        This record contains sensitive student information.
                        Access and handling must comply with the confidentiality
                        requirements of the guidance and counseling office.
                    </p>
                </div>

            </div>

            <!-- RECORD IDENTIFICATION -->

            <div class="view-record-information">

                <div class="view-record-information-item">
                    <label>Record ID</label>
                    <div id="viewRecordId">-</div>
                </div>

                <div class="view-record-information-item">
                    <label>Student Name</label>
                    <div id="viewRecordStudentName">-</div>
                </div>

                <div class="view-record-information-item">
                    <label>Student Number</label>
                    <div id="viewRecordStudentNumber">-</div>
                </div>

                <div class="view-record-information-item">
                    <label>Session Date</label>
                    <div id="viewRecordSessionDate">-</div>
                </div>

                <div class="view-record-information-item">
                    <label>Session Type</label>
                    <div id="viewRecordSessionType">-</div>
                </div>

                <div class="view-record-information-item">
                    <label>Confidentiality Level</label>
                    <div id="viewRecordConfidentiality">-</div>
                </div>

            </div>

            <!-- SESSION NOTES -->

            <div class="view-record-section">

                <h3>
                    <i class="fas fa-file-alt"></i>
                    Session Notes
                </h3>

                <div
                    class="view-record-content"
                    id="viewRecordSessionNotes"
                >
                    -
                </div>

            </div>

            <!-- ASSESSMENT -->

            <div class="view-record-section">

                <h3>
                    <i class="fas fa-clipboard-check"></i>
                    Assessment Summary
                </h3>

                <div
                    class="view-record-content"
                    id="viewRecordAssessment"
                >
                    -
                </div>

            </div>

            <!-- RECOMMENDATIONS -->

            <div class="view-record-section">

                <h3>
                    <i class="fas fa-lightbulb"></i>
                    Recommendations
                </h3>

                <div
                    class="view-record-content"
                    id="viewRecordRecommendations"
                >
                    -
                </div>

            </div>

            <!-- CREATED DATE -->

            <div class="view-record-created">

                <i class="fas fa-calendar-alt"></i>

                <span>
                    Record created:
                    <strong id="viewRecordCreated">-</strong>
                </span>

            </div>

            <!-- ACTION -->

            <div class="record-modal-actions">

                <button
                    type="button"
                    class="record-btn-cancel"
                    onclick="closeViewRecordModal()"
                >
                    Close
                </button>

            </div>

        </div>

    </div>

</div>

<!-- ========================================================
     EDIT COUNSELING RECORD MODAL
========================================================= -->

<div id="editCounselingRecordModal" class="record-modal">
    <div class="record-modal-box">
        <div class="record-modal-header">
            <div>
                <h2>Edit Counseling Record</h2>
                <p>Update session documentation. Appointment and student details are locked.</p>
            </div>
            <button type="button" class="record-modal-close" onclick="closeEditRecordModal()">&times;</button>
        </div>

        <div class="record-modal-body">
            <div class="record-warning">
                <i class="fas fa-lock"></i>
                <div>
                    <strong>Confidential Information</strong>
                    <p>Only edit information relevant to the counseling session. Student, appointment, counselor, and session date cannot be changed here.</p>
                </div>
            </div>

            <form method="POST" action="counseling_records.php" id="editRecordForm">
                <input type="hidden" name="action" value="edit_counseling_record">
                <input type="hidden" name="csrf_token" value="<?= counselorRecordEscape($csrfToken) ?>">
                <input type="hidden" name="record_id" id="editRecordId">

                <div class="record-form-group">
                    <label for="editSessionType">Session Type</label>
                    <select name="session_type" id="editSessionType">
                        <option value="">Select session type</option>
                        <option value="Individual Counseling">Individual Counseling</option>
                        <option value="Academic Counseling">Academic Counseling</option>
                        <option value="Personal Counseling">Personal Counseling</option>
                        <option value="Career Counseling">Career Counseling</option>
                        <option value="Psychosocial Counseling">Psychosocial Counseling</option>
                        <option value="Crisis Counseling">Crisis Counseling</option>
                        <option value="Other">Other</option>
                    </select>
                </div>

                <div class="record-form-group">
                    <label for="editSessionNotes">Session Notes <span class="required">*</span></label>
                    <textarea name="session_notes" id="editSessionNotes" rows="6" required></textarea>
                </div>

                <div class="record-form-group">
                    <label for="editAssessmentSummary">Assessment Summary</label>
                    <textarea name="assessment_summary" id="editAssessmentSummary" rows="4"></textarea>
                </div>

                <div class="record-form-group">
                    <label for="editRecommendations">Recommendations</label>
                    <textarea name="recommendations" id="editRecommendations" rows="4"></textarea>
                </div>

                <div class="record-form-group">
                    <label for="editConfidentialityLevel">Confidentiality Level <span class="required">*</span></label>
                    <select name="confidentiality_level" id="editConfidentialityLevel" required>
                        <option value="confidential">Confidential</option>
                        <option value="restricted">Restricted</option>
                    </select>
                    <small>Restricted records should be treated as highly sensitive.</small>
                </div>

                <div class="record-modal-actions">
                    <button type="button" class="record-btn-cancel" onclick="closeEditRecordModal()">Cancel</button>
                    <button type="submit" class="record-btn-save"><i class="fas fa-save"></i> Save Changes</button>
                </div>
            </form>
        </div>
    </div>
</div>

<!-- CREATE CASE FROM RECORD MODAL -->
<div id="createCaseModal" class="record-modal">
 <div class="record-modal-box" style="max-width:650px">
  <div class="record-modal-header"><div><h2>Create Case</h2><p>Create an ongoing case to enable follow-up scheduling.</p></div><button type="button" class="record-modal-close" onclick="closeCreateCaseModal()">&times;</button></div>
  <div class="record-modal-body">
   <form method="POST" action="counseling_records.php" id="createCaseForm">
    <input type="hidden" name="action" value="create_case_from_record"><input type="hidden" name="csrf_token" value="<?= counselorRecordEscape($csrfToken) ?>"><input type="hidden" name="record_id" id="createCaseRecordId">
    <div class="record-form-group"><label>Student</label><input id="createCaseStudent" type="text" readonly style="width:100%;padding:12px;border:1px solid #ddd;border-radius:8px;background:#f8fafc"></div>
    <div class="record-form-group"><label>Case Title <span class="required">*</span></label><input name="case_title" required maxlength="255" placeholder="e.g. Academic Performance Support" style="width:100%;padding:12px;border:1px solid #ddd;border-radius:8px"></div>
    <div class="record-form-group"><label>Category <span class="required">*</span></label><select name="case_category" required style="width:100%;padding:12px;border:1px solid #ddd;border-radius:8px"><option value="">Select category</option><option value="Academic">Academic</option><option value="Personal/Emotional">Personal/Emotional</option><option value="Social/Interpersonal">Social/Interpersonal</option><option value="Family">Family</option><option value="Career">Career</option><option value="Behavioral">Behavioral</option><option value="Health">Health</option><option value="Financial">Financial</option><option value="Crisis">Crisis</option><option value="Other">Other</option></select></div>
    <div class="record-form-group"><label>Priority</label><select name="case_priority" style="width:100%;padding:12px;border:1px solid #ddd;border-radius:8px"><option value="low">Low</option><option value="medium" selected>Medium</option><option value="high">High</option><option value="urgent">Urgent</option></select></div>
    <div class="record-modal-actions"><button type="button" class="record-btn-cancel" onclick="closeCreateCaseModal()">Cancel</button><button type="submit" class="record-btn-save"><i class="fas fa-folder-plus"></i> Create Case</button></div>
   </form>
  </div>
 </div>
</div>

<!-- --------------------------------------------------------
     FLASH MESSAGE
--------------------------------------------------------- -->

<?php if ($flash): ?>

    <div id="recordFlashMessage"
        class="record-flash <?= counselorRecordEscape($flash['type']) ?>">

        <?= counselorRecordEscape($flash['message']) ?>

    </div>

<?php endif; ?>

<style>

/* =========================================================
   COUNSELING RECORDS
========================================================= */

.dashboard-card-container {
    display:grid;
    grid-template-columns:repeat(auto-fit,minmax(220px,1fr));
    gap:20px;
    margin-bottom:25px;
}

.record-search-form {
    display:flex;
    flex-wrap:wrap;
    gap:10px;
    margin-bottom:20px;
}

.record-search-form input {
    flex:1;
    min-width:250px;
    padding:11px 14px;
    border:1px solid #d1d5db;
    border-radius:8px;
    outline:none;
}

.record-search-form input:focus {
    border-color:#198754;
}

.record-search-form button,
.record-search-form a {
    display:inline-flex;
    align-items:center;
    justify-content:center;
    gap:8px;
    padding:10px 15px;
    border-radius:8px;
    text-decoration:none;
}

.record-badge {
    display:inline-block;
    padding:6px 10px;
    border-radius:20px;
    font-size:12px;
    font-weight:600;
}

.record-badge.confidential {
    background:#dbeafe;
    color:#1e40af;
}

.record-badge.restricted {
    background:#fce7f3;
    color:#9d174d;
}

.record-pagination {
    display:flex;
    justify-content:flex-end;
    gap:6px;
    margin-top:20px;
    flex-wrap:wrap;
}

.record-pagination a {
    display:inline-flex;
    align-items:center;
    justify-content:center;
    min-width:36px;
    height:36px;
    border:1px solid #d1d5db;
    border-radius:7px;
    text-decoration:none;
    color:#374151;
    padding:0 10px;
}

.record-pagination a.active {
    background:#198754;
    color:#fff;
    border-color:#198754;
}

/* =========================================================
   MODAL
========================================================= */

.record-modal {
    display:none;
    position:fixed;
    inset:0;
    z-index:9999;
    background:rgba(0,0,0,.55);
    padding:20px;
    overflow-y:auto;
    align-items:center;
    justify-content:center;
}

.record-modal-box {
    background:#fff;
    width:100%;
    max-width:850px;
    border-radius:12px;
    overflow:hidden;
    box-shadow:0 20px 50px rgba(0,0,0,.2);
    margin:auto;
}

.record-modal-header {
    display:flex;
    justify-content:space-between;
    align-items:flex-start;
    gap:15px;
    padding:22px 25px;
    border-bottom:1px solid #e5e7eb;
}

.record-modal-header h2 {
    margin:0;
    color:#1f2937;
    font-size:20px;
}

.record-modal-header p {
    margin:6px 0 0;
    color:#6b7280;
    font-size:14px;
}

.record-modal-close {
    border:none;
    background:none;
    font-size:28px;
    cursor:pointer;
    color:#6b7280;
}

.record-modal-body {
    padding:25px;
}

.record-warning {
    display:flex;
    gap:15px;
    padding:16px;
    background:#fff7ed;
    border:1px solid #fed7aa;
    border-radius:9px;
    margin-bottom:22px;
    color:#9a3412;
}

.record-warning i {
    font-size:20px;
    margin-top:2px;
}

.record-warning p {
    margin:6px 0 0;
    font-size:13px;
    line-height:1.6;
}

.record-student-information {
    display:grid;
    grid-template-columns:repeat(2,minmax(0,1fr));
    gap:15px;
    padding:18px;
    background:#f9fafb;
    border:1px solid #e5e7eb;
    border-radius:9px;
    margin-bottom:25px;
}

.record-information-item label {
    display:block;
    font-size:12px;
    color:#6b7280;
    margin-bottom:6px;
    font-weight:600;
}

.record-information-item div {
    color:#1f2937;
    font-size:14px;
    font-weight:500;
    overflow-wrap:anywhere;
}

.record-form-group {
    margin-bottom:20px;
}

.record-form-group label {
    display:block;
    font-weight:600;
    color:#374151;
    margin-bottom:8px;
}

.record-form-group select,
.record-form-group textarea {
    width:100%;
    padding:12px 14px;
    border:1px solid #d1d5db;
    border-radius:8px;
    font-size:14px;
    font-family:inherit;
    box-sizing:border-box;
    outline:none;
}

.record-form-group textarea {
    resize:vertical;
    line-height:1.6;
}

.record-form-group select:focus,
.record-form-group textarea:focus {
    border-color:#198754;
    box-shadow:0 0 0 3px rgba(25,135,84,.1);
}

.record-form-group small {
    display:block;
    color:#6b7280;
    font-size:12px;
    margin-top:7px;
}

.required {
    color:#dc2626;
}

.record-modal-actions {
    display:flex;
    justify-content:flex-end;
    gap:12px;
    flex-wrap:wrap;
    padding-top:10px;
}

.record-btn-cancel,
.record-btn-save {
    padding:12px 18px;
    border-radius:8px;
    border:none;
    cursor:pointer;
    font-size:14px;
    font-weight:600;
}

.record-btn-cancel {
    background:#f3f4f6;
    color:#374151;
}

.record-btn-cancel:hover {
    background:#e5e7eb;
}

.record-btn-save {
    background:#198754;
    color:#fff;
}

.record-btn-save:hover {
    background:#157347;
}

/* =========================================================
   FLASH
========================================================= */

.record-flash {
    position:fixed;
    top:20px;
    right:20px;
    z-index:10000;
    padding:15px 20px;
    border-radius:9px;
    box-shadow:0 5px 20px rgba(0,0,0,.15);
    max-width:400px;
    font-size:14px;
    font-weight:500;
}

.record-flash.success {
    background:#d1e7dd;
    color:#0f5132;
}

.record-flash.error {
    background:#f8d7da;
    color:#842029;
}

/* =========================================================
   MOBILE
========================================================= */

@media(max-width:650px) {

    .record-student-information {
        grid-template-columns:1fr;
    }

    .record-modal {
        padding:10px;
    }

    .record-modal-body {
        padding:18px;
    }

    .record-modal-actions {
        flex-direction:column-reverse;
    }

    .record-modal-actions button {
        width:100%;
    }

    .record-search-form {
        flex-direction:column;
    }

    .record-search-form button,
    .record-search-form a {
        width:100%;
    }
}

/* =========================================================
   VIEW COUNSELING RECORD MODAL
========================================================= */

.view-record-modal-box {
    max-width: 900px;
}

.view-record-information {
    display:grid;
    grid-template-columns:repeat(2, minmax(0, 1fr));
    gap:15px;
    padding:20px;
    background:#f9fafb;
    border:1px solid #e5e7eb;
    border-radius:10px;
    margin-bottom:25px;
}

.view-record-information-item label {
    display:block;
    font-size:12px;
    font-weight:600;
    color:#6b7280;
    margin-bottom:7px;
}

.view-record-information-item div {
    color:#1f2937;
    font-size:14px;
    font-weight:500;
    overflow-wrap:anywhere;
}

.view-record-section {
    margin-bottom:22px;
}

.view-record-section h3 {
    display:flex;
    align-items:center;
    gap:10px;
    font-size:15px;
    color:#374151;
    margin:0 0 12px;
}

.view-record-section h3 i {
    color:#198754;
}

.view-record-content {
    padding:18px;
    border:1px solid #e5e7eb;
    border-radius:9px;
    background:#fff;
    color:#374151;
    font-size:14px;
    line-height:1.8;
    min-height:50px;
    white-space:pre-wrap;
    overflow-wrap:anywhere;
}

.view-record-created {
    display:flex;
    align-items:center;
    gap:10px;
    padding:14px 16px;
    background:#f9fafb;
    border-radius:8px;
    color:#6b7280;
    font-size:13px;
    margin-top:20px;
}

.view-record-created i {
    color:#198754;
}

.view-record-modal-box .record-modal-actions {
    margin-top:20px;
}

@media(max-width:650px) {

    .view-record-information {
        grid-template-columns:1fr;
    }

    .view-record-modal-box {
        max-width:100%;
    }
}

</style>

<script>

// ============================================================
// CREATE RECORD MODAL
// ============================================================

function openRecordModal(button) {

    const appointmentId =
        button.dataset.appointmentId;

    const studentName =
        button.dataset.studentName;

    const studentNumber =
        button.dataset.studentNumber;

    const sessionDate =
        button.dataset.sessionDate;

    const sessionTime =
        button.dataset.sessionTime;

    const appointmentType =
        button.dataset.appointmentType;

    document.getElementById('recordAppointmentId').value =
        appointmentId;

    document.getElementById('recordStudentName').textContent =
        studentName || '-';

    document.getElementById('recordStudentNumber').textContent =
        studentNumber || '-';

    document.getElementById('recordAppointmentDate').textContent =
        sessionDate + ' ' + sessionTime;

    document.getElementById('recordAppointmentType').textContent =
        appointmentType || '-';

    document.getElementById('createRecordModal').style.display =
        'flex';
}

function closeRecordModal() {

    document.getElementById('createRecordModal').style.display =
        'none';
}

// ============================================================
// VIEW COUNSELING RECORD
// ============================================================

function openViewRecordModal(button) {

    document.getElementById('viewRecordId').textContent =
        '#' + (button.dataset.recordId || '-');

    document.getElementById('viewRecordStudentName').textContent =
        button.dataset.studentName || '-';

    document.getElementById('viewRecordStudentNumber').textContent =
        button.dataset.studentNumber || '-';

    document.getElementById('viewRecordSessionDate').textContent =
        button.dataset.sessionDate || '-';

    document.getElementById('viewRecordSessionType').textContent =
        button.dataset.sessionType || '-';

    document.getElementById('viewRecordSessionNotes').textContent =
        button.dataset.sessionNotes || 'No session notes recorded.';

    document.getElementById('viewRecordAssessment').textContent =
        button.dataset.assessment || 'No assessment summary recorded.';

    document.getElementById('viewRecordRecommendations').textContent =
        button.dataset.recommendations || 'No recommendations recorded.';

    document.getElementById('viewRecordCreated').textContent =
        button.dataset.created || '-';

    const confidentiality =
        button.dataset.confidentiality || 'confidential';

    document.getElementById('viewRecordConfidentiality').textContent =
        confidentiality.charAt(0).toUpperCase() +
        confidentiality.slice(1);

    document.getElementById('viewCounselingRecordModal').style.display =
        'flex';
}


function closeViewRecordModal() {

    document.getElementById('viewCounselingRecordModal').style.display =
        'none';
}


// ============================================================
// EDIT COUNSELING RECORD MODAL
// ============================================================

function openEditRecordModal(button) {
    document.getElementById('editRecordId').value = button.dataset.recordId || '';
    document.getElementById('editSessionType').value = button.dataset.sessionType || '';
    document.getElementById('editSessionNotes').value = button.dataset.sessionNotes || '';
    document.getElementById('editAssessmentSummary').value = button.dataset.assessment || '';
    document.getElementById('editRecommendations').value = button.dataset.recommendations || '';
    document.getElementById('editConfidentialityLevel').value = button.dataset.confidentiality || 'confidential';
    document.getElementById('editCounselingRecordModal').style.display = 'flex';
}

function closeEditRecordModal() {
    document.getElementById('editCounselingRecordModal').style.display = 'none';
}

document.querySelectorAll('.edit-counseling-record').forEach(function(button) {
    button.addEventListener('click', function() {
        openEditRecordModal(this);
    });
});

window.addEventListener('click', function(event) {
    const editModal = document.getElementById('editCounselingRecordModal');
    if (event.target === editModal) closeEditRecordModal();
});

// ============================================================
// VIEW RECORD BUTTON EVENTS
// ============================================================

document.querySelectorAll('.view-counseling-record').forEach(function(button) {

    button.addEventListener('click', function() {

        openViewRecordModal(this);

    });

});


// ============================================================
// CLOSE VIEW MODAL WHEN CLICKING OUTSIDE
// ============================================================

window.addEventListener('click', function(event) {

    const viewModal =
        document.getElementById('viewCounselingRecordModal');

    if (event.target === viewModal) {
        closeViewRecordModal();
    }

});


// ============================================================
// ESCAPE KEY - CLOSE MODALS
// ============================================================

window.addEventListener('keydown', function(event) {

    if (event.key === 'Escape') {

        closeRecordModal();
        closeViewRecordModal();
        closeEditRecordModal();

    }

});

// ============================================================
// OPEN MODAL BUTTONS
// ============================================================

document.querySelectorAll('.open-record-modal').forEach(function(button) {

    button.addEventListener('click', function() {

        openRecordModal(this);

    });

});

// ============================================================
// CLOSE OUTSIDE MODAL
// ============================================================

window.addEventListener('click', function(event) {

    const modal = document.getElementById('createRecordModal');

    if (event.target === modal) {
        closeRecordModal();
    }

});

// ============================================================
// ESCAPE KEY
// ============================================================

window.addEventListener('keydown', function(event) {

    if (event.key === 'Escape') {
        closeRecordModal();
        closeEditRecordModal();
    }

});

// ============================================================
// FLASH MESSAGE
// ============================================================

const recordFlash = document.getElementById('recordFlashMessage');

if (recordFlash) {

    setTimeout(function() {

        recordFlash.style.opacity = '0';

        recordFlash.style.transition = 'opacity .5s';

        setTimeout(function() {
            recordFlash.remove();
        }, 500);

    }, 4500);

}


function openCreateCaseModal(button){
 document.getElementById('createCaseRecordId').value=button.dataset.recordId||'';
 document.getElementById('createCaseStudent').value=button.dataset.studentName||'';
 document.getElementById('createCaseModal').style.display='flex';
}
function closeCreateCaseModal(){document.getElementById('createCaseModal').style.display='none';}
document.querySelectorAll('.create-case-record').forEach(function(button){button.addEventListener('click',function(){openCreateCaseModal(this);});});
window.addEventListener('click',function(event){const modal=document.getElementById('createCaseModal');if(event.target===modal)closeCreateCaseModal();});
</script>

<?php include __DIR__ . '/../includes/footer.php'; ?>
