
<?php
// ============================================================
// COUNSELOR APPOINTMENTS MANAGEMENT
// File: counselor/appointments.php
// ============================================================

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/auth.php';

$activePage = "appointments";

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
function counselorAppointmentEscape($value)
{
    return htmlspecialchars(
        (string)($value ?? ''),
        ENT_QUOTES,
        'UTF-8'
    );
}

function counselorAppointmentFlash($type, $message)
{
    $_SESSION['counselor_appointment_flash'] = [
        'type' => $type,
        'message' => $message
    ];
}

function counselorAppointmentRedirect()
{
    header('Location: appointments.php');
    exit;
}

function counselorAppointmentColumns(mysqli $db, string $table): array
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

function counselorAppointmentPick(array $columns, array $choices): ?string
{
    foreach ($choices as $choice) {
        if (in_array($choice, $columns, true)) {
            return $choice;
        }
    }

    return null;
}

function counselorAppointmentName(array $columns, string $alias): string
{
    $first = counselorAppointmentPick(
        $columns,
        ['first_name', 'firstname', 'fname']
    );

    $middle = counselorAppointmentPick(
        $columns,
        ['middle_name', 'middlename', 'mname']
    );

    $last = counselorAppointmentPick(
        $columns,
        ['last_name', 'lastname', 'lname']
    );

    $suffix = counselorAppointmentPick(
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
if (empty($_SESSION['counselor_appointments_csrf'])) {
    $_SESSION['counselor_appointments_csrf'] =
        bin2hex(random_bytes(32));
}

$csrfToken = $_SESSION['counselor_appointments_csrf'];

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
$staffColumns = counselorAppointmentColumns(
    $db,
    'staff_profiles'
);

$staffPK = counselorAppointmentPick(
    $staffColumns,
    ['staff_id']
);

$staffUserFK = counselorAppointmentPick(
    $staffColumns,
    ['user_id']
);

if (!$staffPK || !$staffUserFK) {
    die('Unable to identify counselor profile columns.');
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
$studentColumns = counselorAppointmentColumns(
    $db,
    'student_profiles'
);

$studentPK = counselorAppointmentPick(
    $studentColumns,
    ['student_id']
);

if (!$studentPK) {
    die('Student profile structure is not supported.');
}

$studentNameExpression = counselorAppointmentName(
    $studentColumns,
    'sp'
);

$studentNumberColumn = counselorAppointmentPick(
    $studentColumns,
    ['student_number', 'student_no', 'studentnum']
);

$studentNumberExpression = $studentNumberColumn
    ? "COALESCE(sp.`$studentNumberColumn`, '')"
    : "''";

$studentJoin = "
    LEFT JOIN student_profiles sp
        ON sp.`$studentPK` = a.student_id
";


// ------------------------------------------------------------
// SYSTEM NOTIFICATION HELPER
// ------------------------------------------------------------
function counselorAppointmentNotifyStudent(
    mysqli $db,
    int $appointmentId,
    string $title,
    string $message,
    string $type
): bool {
    $lookup = $db->prepare("
        SELECT sp.user_id
        FROM appointments a
        INNER JOIN student_profiles sp ON sp.student_id = a.student_id
        WHERE a.appointment_id = ?
        LIMIT 1
    ");

    if (!$lookup) {
        throw new Exception('Unable to prepare notification recipient lookup: ' . $db->error);
    }

    $lookup->bind_param('i', $appointmentId);
    $lookup->execute();
    $recipient = $lookup->get_result()->fetch_assoc();
    $lookup->close();

    if (!$recipient || empty($recipient['user_id'])) {
        throw new Exception('Student notification recipient not found for appointment #' . $appointmentId);
    }

    $studentUserId = (int)$recipient['user_id'];

    $notification = $db->prepare("
        INSERT INTO notifications
            (user_id, notification_title, notification_message, notification_type, related_id, is_read)
        VALUES (?, ?, ?, ?, ?, 0)
    ");

    if (!$notification) {
        throw new Exception('Unable to prepare notification insert: ' . $db->error);
    }

    $notification->bind_param('isssi', $studentUserId, $title, $message, $type, $appointmentId);
    $ok = $notification->execute();
    $notification->close();

    if (!$ok) {
        throw new Exception('Unable to insert appointment notification.');
    }

    return true;
}

// ------------------------------------------------------------
// POST ACTIONS
// ------------------------------------------------------------
if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    if (!hash_equals(
        $csrfToken,
        $_POST['csrf_token'] ?? ''
    )) {
        counselorAppointmentFlash(
            'error',
            'Invalid security token. Please try again.'
        );

        counselorAppointmentRedirect();
    }

    $action = $_POST['action'] ?? '';
    $appointmentId = (int)($_POST['appointment_id'] ?? 0);

    // ========================================================
    // APPROVE AND ASSIGN TO COUNSELOR
    // ========================================================
    if ($action === 'approve' && $appointmentId > 0) {

        $db->begin_transaction();

        try {

            // Lock pending appointment.
            $stmt = $db->prepare("
                SELECT appointment_id,
                       appointment_date,
                       appointment_time,
                       status,
                       counselor_id
                FROM appointments
                WHERE appointment_id = ?
                FOR UPDATE
            ");

            $stmt->bind_param("i", $appointmentId);
            $stmt->execute();

            $appointment = $stmt->get_result()->fetch_assoc();
            $stmt->close();

            if (
                !$appointment ||
                $appointment['status'] !== 'pending' ||
                $appointment['counselor_id'] !== null
            ) {
                throw new Exception(
                    'This appointment is no longer available for assignment.'
                );
            }

            // Check counselor schedule conflict.
            $stmt = $db->prepare("
                SELECT COUNT(*) AS total
                FROM appointments
                WHERE counselor_id = ?
                  AND appointment_date = ?
                  AND appointment_time = ?
                  AND status = 'approved'
            ");

            $stmt->bind_param(
                "iss",
                $counselorId,
                $appointment['appointment_date'],
                $appointment['appointment_time']
            );

            $stmt->execute();

            $conflictCount = (int)$stmt
                ->get_result()
                ->fetch_assoc()['total'];

            $stmt->close();

            if ($conflictCount > 0) {
                throw new Exception(
                    'You already have an approved appointment at this date and time.'
                );
            }

            // Assign and approve.
            $stmt = $db->prepare("
                UPDATE appointments
                SET
                    counselor_id = ?,
                    status = 'approved',
                    updated_at = CURRENT_TIMESTAMP
                WHERE appointment_id = ?
                  AND status = 'pending'
                  AND counselor_id IS NULL
            ");

            $stmt->bind_param(
                "ii",
                $counselorId,
                $appointmentId
            );

            $stmt->execute();

            if ($stmt->affected_rows !== 1) {
                throw new Exception(
                    'The appointment could not be assigned.'
                );
            }

            $stmt->close();

            counselorAppointmentNotifyStudent(
                $db,
                $appointmentId,
                'Appointment Approved',
                'Your guidance appointment has been approved and assigned to a counselor. Please review your appointment details in the system.',
                'appointment_approved'
            );

            $db->commit();

            counselorAppointmentFlash(
                'success',
                'Appointment approved and successfully assigned to you.'
            );

        } catch (Throwable $e) {

            $db->rollback();

            counselorAppointmentFlash(
                'error',
                $e->getMessage()
            );
        }

        counselorAppointmentRedirect();
    }

    // ========================================================
    // REJECT REQUEST
    // ========================================================
    if ($action === 'reject' && $appointmentId > 0) {

        $rejectionNotes = trim(
            $_POST['counselor_notes'] ?? ''
        );

        $stmt = $db->prepare("
            UPDATE appointments
            SET
                status = 'rejected',
                counselor_notes = ?,
                updated_at = CURRENT_TIMESTAMP
            WHERE appointment_id = ?
              AND status = 'pending'
              AND counselor_id IS NULL
        ");

        $stmt->bind_param(
            "si",
            $rejectionNotes,
            $appointmentId
        );

        if ($stmt->execute() && $stmt->affected_rows === 1) {
            try {
                counselorAppointmentNotifyStudent(
                    $db,
                    $appointmentId,
                    'Appointment Request Rejected',
                    $rejectionNotes !== ''
                        ? 'Your guidance appointment request was rejected. Counselor notes: ' . $rejectionNotes
                        : 'Your guidance appointment request was rejected. Please check the system for details.',
                    'appointment_rejected'
                );
                counselorAppointmentFlash('success', 'Appointment request rejected and student notified.');
            } catch (Throwable $e) {
                counselorAppointmentFlash('error', 'Appointment was rejected, but the notification could not be created: ' . $e->getMessage());
            }
        } else {
            counselorAppointmentFlash(
                'error',
                'Unable to reject this request. It may have already been processed.'
            );
        }

        $stmt->close();

        counselorAppointmentRedirect();
    }

    // ========================================================
    // UPDATE APPOINTMENT
    // ========================================================
    if ($action === 'update' && $appointmentId > 0) {

        $appointmentDate = trim(
            $_POST['appointment_date'] ?? ''
        );

        $appointmentTime = trim(
            $_POST['appointment_time'] ?? ''
        );

        $appointmentType = trim(
            $_POST['appointment_type'] ?? ''
        );

        $reason = trim(
            $_POST['reason'] ?? ''
        );

        $notes = trim(
            $_POST['counselor_notes'] ?? ''
        );

        if (
            $appointmentDate === '' ||
            $appointmentTime === '' ||
            $appointmentType === '' ||
            $reason === ''
        ) {
            counselorAppointmentFlash(
                'error',
                'Please complete all required appointment details.'
            );

            counselorAppointmentRedirect();
        }

        if (
            !preg_match(
                '/^\d{4}-\d{2}-\d{2}$/',
                $appointmentDate
            ) ||
            !preg_match(
                '/^\d{2}:\d{2}$/',
                $appointmentTime
            )
        ) {
            counselorAppointmentFlash(
                'error',
                'Invalid appointment date or time.'
            );

            counselorAppointmentRedirect();
        }

        $allowedTypes = [
            'Individual Counseling',
            'Academic Counseling',
            'Personal Counseling',
            'Career Counseling',
            'Other'
        ];

        if (!in_array($appointmentType, $allowedTypes, true)) {
            counselorAppointmentFlash(
                'error',
                'Invalid appointment type.'
            );

            counselorAppointmentRedirect();
        }

        // Verify ownership.
        $stmt = $db->prepare("
            SELECT appointment_id
            FROM appointments
            WHERE appointment_id = ?
              AND counselor_id = ?
              AND status = 'approved'
        ");

        $stmt->bind_param(
            "ii",
            $appointmentId,
            $counselorId
        );

        $stmt->execute();

        $ownedAppointment = $stmt
            ->get_result()
            ->fetch_assoc();

        $stmt->close();

        if (!$ownedAppointment) {
            counselorAppointmentFlash(
                'error',
                'You are not authorized to modify this appointment.'
            );

            counselorAppointmentRedirect();
        }

        // Check conflicts excluding this appointment.
        $stmt = $db->prepare("
            SELECT COUNT(*) AS total
            FROM appointments
            WHERE counselor_id = ?
              AND appointment_date = ?
              AND appointment_time = ?
              AND status = 'approved'
              AND appointment_id <> ?
        ");

        $stmt->bind_param(
            "issi",
            $counselorId,
            $appointmentDate,
            $appointmentTime,
            $appointmentId
        );

        $stmt->execute();

        $conflictCount = (int)$stmt
            ->get_result()
            ->fetch_assoc()['total'];

        $stmt->close();

        if ($conflictCount > 0) {
            counselorAppointmentFlash(
                'error',
                'You already have another appointment at this date and time.'
            );

            counselorAppointmentRedirect();
        }

        $stmt = $db->prepare("
            UPDATE appointments
            SET
                appointment_date = ?,
                appointment_time = ?,
                appointment_type = ?,
                reason = ?,
                counselor_notes = ?,
                updated_at = CURRENT_TIMESTAMP
            WHERE appointment_id = ?
              AND counselor_id = ?
              AND status = 'approved'
        ");

        $stmt->bind_param(
            "sssssii",
            $appointmentDate,
            $appointmentTime,
            $appointmentType,
            $reason,
            $notes,
            $appointmentId,
            $counselorId
        );

        if ($stmt->execute() && $stmt->affected_rows >= 0) {
            try {
                counselorAppointmentNotifyStudent(
                    $db,
                    $appointmentId,
                    'Appointment Schedule Updated',
                    'Your counselor updated your appointment details. New schedule: ' . date('F d, Y', strtotime($appointmentDate)) . ' at ' . date('h:i A', strtotime($appointmentTime)) . '. Please review the updated appointment in the system.',
                    'appointment_updated'
                );
                counselorAppointmentFlash('success', 'Appointment details updated and student notified.');
            } catch (Throwable $e) {
                counselorAppointmentFlash('error', 'Appointment details were updated, but the notification could not be created: ' . $e->getMessage());
            }
        } else {
            counselorAppointmentFlash(
                'error',
                'Unable to update appointment details.'
            );
        }

        $stmt->close();

        counselorAppointmentRedirect();
    }

    // ========================================================
    // CANCEL APPOINTMENT
    // ========================================================
    if ($action === 'cancel' && $appointmentId > 0) {

        $cancelNotes = trim(
            $_POST['counselor_notes'] ?? ''
        );

        $stmt = $db->prepare("
            UPDATE appointments
            SET
                status = 'cancelled',
                counselor_notes = ?,
                updated_at = CURRENT_TIMESTAMP
            WHERE appointment_id = ?
              AND counselor_id = ?
              AND status = 'approved'
        ");

        $stmt->bind_param(
            "sii",
            $cancelNotes,
            $appointmentId,
            $counselorId
        );

        if ($stmt->execute() && $stmt->affected_rows === 1) {
            try {
                counselorAppointmentNotifyStudent(
                    $db,
                    $appointmentId,
                    'Appointment Cancelled',
                    $cancelNotes !== ''
                        ? 'Your guidance appointment was cancelled by your counselor. Notes: ' . $cancelNotes
                        : 'Your guidance appointment was cancelled by your counselor.',
                    'appointment_cancelled'
                );
                counselorAppointmentFlash('success', 'Appointment cancelled and student notified.');
            } catch (Throwable $e) {
                counselorAppointmentFlash('error', 'Appointment was cancelled, but the notification could not be created: ' . $e->getMessage());
            }
        } else {
            counselorAppointmentFlash(
                'error',
                'Unable to cancel this appointment.'
            );
        }

        $stmt->close();

        counselorAppointmentRedirect();
    }


    // ========================================================
    // MARK APPOINTMENT AS COMPLETED
    // ========================================================
    if ($action === 'complete' && $appointmentId > 0) {

        $stmt = $db->prepare("
            UPDATE appointments
            SET
                status = 'completed',
                updated_at = CURRENT_TIMESTAMP
            WHERE appointment_id = ?
            AND counselor_id = ?
            AND status = 'approved'
            AND appointment_date <= CURDATE()
        ");

        $stmt->bind_param(
            "ii",
            $appointmentId,
            $counselorId
        );

        if ($stmt->execute() && $stmt->affected_rows === 1) {

            try {
                counselorAppointmentNotifyStudent(
                    $db,
                    $appointmentId,
                    'Appointment Completed',
                    'Your guidance appointment has been marked as completed.',
                    'appointment_completed'
                );
                counselorAppointmentFlash('success', 'Appointment marked as completed and student notified.');
            } catch (Throwable $e) {
                counselorAppointmentFlash('error', 'Appointment was marked completed, but the notification could not be created: ' . $e->getMessage());
            }

        } else {

            counselorAppointmentFlash(
                'error',
                'Unable to complete this appointment. Verify that it is assigned to you, is approved, and is not scheduled for a future date.'
            );
        }

        $stmt->close();

        counselorAppointmentRedirect();
    }

    // ========================================================
// MARK APPOINTMENT AS COMPLETED
// ========================================================
if ($action === 'complete' && $appointmentId > 0) {

    $stmt = $db->prepare("
        UPDATE appointments
        SET
            status = 'completed',
            updated_at = CURRENT_TIMESTAMP
        WHERE appointment_id = ?
          AND counselor_id = ?
          AND status = 'approved'
          AND TIMESTAMP(appointment_date, appointment_time) <= NOW()
    ");

    $stmt->bind_param(
        "ii",
        $appointmentId,
        $counselorId
    );

    if ($stmt->execute() && $stmt->affected_rows === 1) {

        try {
            counselorAppointmentNotifyStudent(
                $db,
                $appointmentId,
                'Appointment Completed',
                'Your guidance appointment has been marked as completed.',
                'appointment_completed'
            );

            counselorAppointmentFlash(
                'success',
                'Appointment marked as completed and student notified.'
            );

        } catch (Throwable $e) {

            counselorAppointmentFlash(
                'error',
                'Appointment was marked completed, but the notification could not be created.'
            );
        }

    } else {

        counselorAppointmentFlash(
            'error',
            'Unable to complete this appointment. It must be assigned to you, approved, and scheduled for a time that has already passed.'
        );
    }

    $stmt->close();

    counselorAppointmentRedirect();
}
}

// ------------------------------------------------------------
// SUMMARY
// ------------------------------------------------------------
$summary = [
    'pending' => 0,
    'total' => 0,
    'today' => 0,
    'upcoming' => 0,
    'past' => 0
];

// Pending unassigned requests
$result = $db->query("
    SELECT COUNT(*) AS total
    FROM appointments
    WHERE status = 'pending'
      AND counselor_id IS NULL
");

if ($result) {
    $summary['pending'] = (int)$result->fetch_assoc()['total'];
}

// Assigned appointments summary
$stmt = $db->prepare("
    SELECT
        COUNT(*) AS total,
        SUM(appointment_date = CURDATE()) AS today,
        SUM(appointment_date > CURDATE()) AS upcoming,
        SUM(appointment_date < CURDATE()) AS past
    FROM appointments
    WHERE counselor_id = ?
      AND status = 'approved'
");

$stmt->bind_param("i", $counselorId);
$stmt->execute();

$mySummary = $stmt->get_result()->fetch_assoc();

$stmt->close();

$summary['total'] = (int)($mySummary['total'] ?? 0);
$summary['today'] = (int)($mySummary['today'] ?? 0);
$summary['upcoming'] = (int)($mySummary['upcoming'] ?? 0);
$summary['past'] = (int)($mySummary['past'] ?? 0);

// ------------------------------------------------------------
// PENDING REQUESTS
// ------------------------------------------------------------
$pendingRequests = [];

$pendingQuery = "
    SELECT
        a.*,
        $studentNameExpression AS student_name,
        $studentNumberExpression AS student_number
    FROM appointments a
    $studentJoin
    WHERE a.status = 'pending'
      AND a.counselor_id IS NULL
    ORDER BY a.appointment_date ASC,
             a.appointment_time ASC
";

$result = $db->query($pendingQuery);

if ($result) {
    while ($row = $result->fetch_assoc()) {
        $pendingRequests[] = $row;
    }
}

// ------------------------------------------------------------
// MY APPOINTMENTS FILTERS
// ------------------------------------------------------------
$search = trim($_GET['search'] ?? '');
$dateFilter = trim($_GET['date'] ?? '');
$viewFilter = trim($_GET['view'] ?? 'all');

$allowedViews = [
    'all',
    'today',
    'upcoming',
    'past'
];

if (!in_array($viewFilter, $allowedViews, true)) {
    $viewFilter = 'all';
}

// ------------------------------------------------------------
// MY APPOINTMENTS QUERY
// ------------------------------------------------------------
$where = [
    'a.counselor_id = ?',
    "a.status IN ('approved', 'cancelled', 'completed')"
];

$params = [$counselorId];
$types = 'i';

if ($search !== '') {

    $where[] = "(
        $studentNameExpression LIKE ?
        OR $studentNumberExpression LIKE ?
        OR a.appointment_type LIKE ?
        OR a.reason LIKE ?
    )";

    $searchParam = "%$search%";

    $params[] = $searchParam;
    $params[] = $searchParam;
    $params[] = $searchParam;
    $params[] = $searchParam;

    $types .= 'ssss';
}

if ($dateFilter !== '') {
    $where[] = 'a.appointment_date = ?';
    $params[] = $dateFilter;
    $types .= 's';
}

if ($viewFilter === 'today') {
    $where[] = 'a.appointment_date = CURDATE()';
}

if ($viewFilter === 'upcoming') {
    $where[] = 'a.appointment_date > CURDATE()';
}

if ($viewFilter === 'past') {
    $where[] = 'a.appointment_date < CURDATE()';
}

$whereSQL = 'WHERE ' . implode(' AND ', $where);

// ------------------------------------------------------------
// PAGINATION
// ------------------------------------------------------------
$perPage = 10;
$page = max(1, (int)($_GET['page'] ?? 1));

$countQuery = "
    SELECT COUNT(*) AS total
    FROM appointments a
    $studentJoin
    $whereSQL
";

$stmt = $db->prepare($countQuery);

$stmt->bind_param($types, ...$params);
$stmt->execute();

$totalRecords = (int)$stmt
    ->get_result()
    ->fetch_assoc()['total'];

$stmt->close();

$totalPages = max(1, ceil($totalRecords / $perPage));
$page = min($page, $totalPages);
$offset = ($page - 1) * $perPage;

// ------------------------------------------------------------
// FETCH MY APPOINTMENTS
// ------------------------------------------------------------
$myAppointments = [];

$query = "
    SELECT
        a.*,
        $studentNameExpression AS student_name,
        $studentNumberExpression AS student_number,

        (
            SELECT cr.counseling_record_id
            FROM counseling_records cr
            WHERE cr.appointment_id = a.appointment_id
            LIMIT 1
        ) AS counseling_record_id
    FROM appointments a
    $studentJoin
    $whereSQL
    ORDER BY
        CASE
            WHEN a.appointment_date = CURDATE() THEN 1
            WHEN a.appointment_date > CURDATE() THEN 2
            ELSE 3
        END,
        a.appointment_date ASC,
        a.appointment_time ASC
    LIMIT $perPage OFFSET $offset
";

$stmt = $db->prepare($query);

$stmt->bind_param($types, ...$params);
$stmt->execute();

$result = $stmt->get_result();

while ($row = $result->fetch_assoc()) {
    $myAppointments[] = $row;
}

$stmt->close();

// ------------------------------------------------------------
// FLASH
// ------------------------------------------------------------
$flash = $_SESSION['counselor_appointment_flash'] ?? null;

unset($_SESSION['counselor_appointment_flash']);

// ------------------------------------------------------------
// LAYOUT
// ------------------------------------------------------------
include __DIR__ . '/../includes/header.php';
include __DIR__ . '/../includes/sidebar.php';
include __DIR__ . '/../includes/navbar.php';
?>

<div class="main-wrapper">
    <div class="page-content">

        <div class="page-title">
            <h1>Appointments</h1>
            <p class="page-subtitle">
                Review appointment requests and manage your assigned counseling appointments.
            </p>
        </div>

        <?php if ($flash): ?>
            <div class="counselor-appointment-alert counselor-appointment-alert-<?= counselorAppointmentEscape($flash['type']) ?>">
                <?= counselorAppointmentEscape($flash['message']) ?>
            </div>
        <?php endif; ?>

        <!-- ================================================= -->
        <!-- SUMMARY -->
        <!-- ================================================= -->
        <div class="counselor-appointment-grid">

            <div class="dashboard-card">
                <div class="dashboard-card-label">
                    Pending Requests
                </div>
                <div class="dashboard-card-value">
                    <?= (int)$summary['pending'] ?>
                </div>
            </div>

            <div class="dashboard-card">
                <div class="dashboard-card-label">
                    My Appointments
                </div>
                <div class="dashboard-card-value">
                    <?= (int)$summary['total'] ?>
                </div>
            </div>

            <div class="dashboard-card">
                <div class="dashboard-card-label">
                    Today's Appointments
                </div>
                <div class="dashboard-card-value">
                    <?= (int)$summary['today'] ?>
                </div>
            </div>

            <div class="dashboard-card">
                <div class="dashboard-card-label">
                    Upcoming
                </div>
                <div class="dashboard-card-value">
                    <?= (int)$summary['upcoming'] ?>
                </div>
            </div>

            <div class="dashboard-card">
                <div class="dashboard-card-label">
                    Past
                </div>
                <div class="dashboard-card-value">
                    <?= (int)$summary['past'] ?>
                </div>
            </div>

        </div>

        <!-- ================================================= -->
        <!-- PENDING REQUESTS -->
        <!-- ================================================= -->
        <div class="content-card">

            <div class="content-card-header">
                <h2 class="content-card-title">
                    Pending Appointment Requests
                </h2>
            </div>

            <div class="table-container">

                <table class="system-table">

                    <thead>
                        <tr>
                            <th>Student</th>
                            <th>Date</th>
                            <th>Time</th>
                            <th>Type</th>
                            <th>Reason</th>
                            <th>Status</th>
                            <th>Action</th>
                        </tr>
                    </thead>

                    <tbody>

                    <?php if (empty($pendingRequests)): ?>

                        <tr>
                            <td colspan="7">
                                No unassigned pending requests available.
                            </td>
                        </tr>

                    <?php else: ?>

                        <?php foreach ($pendingRequests as $appointment): ?>

                            <tr>

                                <td>
                                    <strong>
                                        <?= counselorAppointmentEscape(
                                            $appointment['student_name']
                                        ) ?>
                                    </strong>

                                    <div class="counselor-appointment-subtext">
                                        <?= counselorAppointmentEscape(
                                            $appointment['student_number']
                                        ) ?>
                                    </div>
                                </td>

                                <td>
                                    <?= counselorAppointmentEscape(
                                        date(
                                            'M d, Y',
                                            strtotime($appointment['appointment_date'])
                                        )
                                    ) ?>
                                </td>

                                <td>
                                    <?= counselorAppointmentEscape(
                                        date(
                                            'h:i A',
                                            strtotime($appointment['appointment_time'])
                                        )
                                    ) ?>
                                </td>

                                <td>
                                    <?= counselorAppointmentEscape(
                                        $appointment['appointment_type']
                                    ) ?>
                                </td>

                                <td>
                                    <button
                                        type="button"
                                        class="appointment-text-button view-appointment-reason"
                                        data-reason="<?= counselorAppointmentEscape($appointment['reason']) ?>"
                                    >
                                        <i class="fas fa-eye"></i>
                                        View Reason
                                    </button>
                                </td>

                                <td>
                                    <span class="appointment-status appointment-status-pending">
                                        Pending
                                    </span>
                                </td>

                                <td>

                                    <div class="appointment-action-group">

                                        <form method="POST"
                                            onsubmit="return confirm('Approve this appointment and assign it to yourself?');">

                                            <input type="hidden"
                                                name="csrf_token"
                                                value="<?= counselorAppointmentEscape($csrfToken) ?>">

                                            <input type="hidden"
                                                name="action"
                                                value="approve">

                                            <input type="hidden"
                                                name="appointment_id"
                                                value="<?= (int)$appointment['appointment_id'] ?>">

                                            <button
                                                type="button"
                                                class="appointment-action-approve open-approve-modal"
                                                data-appointment-id="<?= (int)$appointment['appointment_id'] ?>"
                                            >
                                                <i class="fas fa-check"></i>
                                                Approve
                                            </button>

                                        </form>

                                        <button
                                            type="button"
                                            class="appointment-action-reject"
                                            onclick="openRejectModal(
                                                <?= (int)$appointment['appointment_id'] ?>
                                            )"
                                        >
                                            <i class="fas fa-times"></i>
                                            Reject
                                        </button>

                                    </div>

                                </td>

                            </tr>

                        <?php endforeach; ?>

                    <?php endif; ?>

                    </tbody>

                </table>

            </div>

        </div>

        <!-- ================================================= -->
        <!-- MY APPOINTMENTS -->
        <!-- ================================================= -->
        <div class="content-card">

            <div class="content-card-header">
                <h2 class="content-card-title">
                    My Appointments
                </h2>
            </div>

            <!-- FILTERS -->
            <form method="GET" class="counselor-appointment-filter">

                <input
                    type="text"
                    name="search"
                    placeholder="Search student or appointment..."
                    value="<?= counselorAppointmentEscape($search) ?>"
                >

                <select name="view">

                    <option value="all"
                        <?= $viewFilter === 'all' ? 'selected' : '' ?>>
                        All
                    </option>

                    <option value="today"
                        <?= $viewFilter === 'today' ? 'selected' : '' ?>>
                        Today
                    </option>

                    <option value="upcoming"
                        <?= $viewFilter === 'upcoming' ? 'selected' : '' ?>>
                        Upcoming
                    </option>

                    <option value="past"
                        <?= $viewFilter === 'past' ? 'selected' : '' ?>>
                        Past
                    </option>

                </select>

                <input
                    type="date"
                    name="date"
                    value="<?= counselorAppointmentEscape($dateFilter) ?>"
                >

                <button
                    type="submit"
                    class="btn-primary-green"
                >
                    <i class="fas fa-search"></i>
                    Search
                </button>

                <a
                    href="appointments.php"
                    class="btn-outline-green"
                >
                    Reset
                </a>

            </form>

            <!-- APPOINTMENT TABLE -->
            <div class="table-container">

                <table class="system-table">

                    <thead>
                        <tr>
                            <th>Student</th>
                            <th>Date</th>
                            <th>Time</th>
                            <th>Type</th>
                            <th>Status</th>
                            <th>Notes</th>
                            <th>Action</th>
                        </tr>
                    </thead>

                    <tbody>

                    <?php if (empty($myAppointments)): ?>

                        <tr>
                            <td colspan="7">
                                No appointments found.
                            </td>
                        </tr>

                    <?php else: ?>

                        <?php foreach ($myAppointments as $appointment): ?>

                            <tr>

                                <td>
                                    <strong>
                                        <?= counselorAppointmentEscape(
                                            $appointment['student_name']
                                        ) ?>
                                    </strong>

                                    <div class="counselor-appointment-subtext">
                                        <?= counselorAppointmentEscape(
                                            $appointment['student_number']
                                        ) ?>
                                    </div>
                                </td>

                                <td>
                                    <?= counselorAppointmentEscape(
                                        date(
                                            'M d, Y',
                                            strtotime($appointment['appointment_date'])
                                        )
                                    ) ?>
                                </td>

                                <td>
                                    <?= counselorAppointmentEscape(
                                        date(
                                            'h:i A',
                                            strtotime($appointment['appointment_time'])
                                        )
                                    ) ?>
                                </td>

                                <td>
                                    <?= counselorAppointmentEscape(
                                        $appointment['appointment_type']
                                    ) ?>
                                </td>

                                <td>

                                    <?php if ($appointment['status'] === 'cancelled'): ?>

                                        <span class="appointment-status appointment-status-cancelled">
                                            Cancelled
                                        </span>

                                    <?php elseif ($appointment['status'] === 'completed'): ?>

                                        <span class="appointment-status appointment-status-completed">
                                            <i class="fas fa-check-circle"></i>
                                            Completed
                                        </span>

                                    <?php elseif ($appointment['status'] === 'approved'): ?>

                                        <span class="appointment-status appointment-status-approved">
                                            Approved
                                        </span>

                                    <?php else: ?>

                                        <span class="appointment-muted">
                                            <?= counselorAppointmentEscape(
                                                ucfirst($appointment['status'])
                                            ) ?>
                                        </span>

                                    <?php endif; ?>

                                </td>

                                <td>
                                    <?= $appointment['counselor_notes']
                                        ? counselorAppointmentEscape(
                                            $appointment['counselor_notes']
                                        )
                                        : '<span class="appointment-muted">No notes</span>' ?>
                                </td>

                                <td>

                                    <?php if ($appointment['status'] === 'approved'): ?>

                                        <div class="appointment-action-group">

                                            <!-- EDIT -->
                                            <button
                                                type="button"
                                                class="appointment-action-edit"
                                                onclick="openEditModal(this)"
                                                data-appointment-id="<?= (int)$appointment['appointment_id'] ?>"
                                                data-appointment-date="<?= counselorAppointmentEscape($appointment['appointment_date']) ?>"
                                                data-appointment-time="<?= counselorAppointmentEscape($appointment['appointment_time']) ?>"
                                                data-appointment-type="<?= counselorAppointmentEscape($appointment['appointment_type']) ?>"
                                                data-appointment-reason="<?= counselorAppointmentEscape($appointment['reason']) ?>"
                                                data-appointment-notes="<?= counselorAppointmentEscape($appointment['counselor_notes'] ?? '') ?>"
                                            >
                                                <i class="fas fa-edit"></i>
                                                Edit
                                            </button>

                                            <!-- CANCEL -->
                                            <button
                                                type="button"
                                                class="appointment-action-reject"
                                                onclick="openCancelModal(
                                                    <?= (int)$appointment['appointment_id'] ?>
                                                )"
                                            >
                                                <i class="fas fa-ban"></i>
                                                Cancel
                                            </button>

                                            <!-- COMPLETE -->
                                            <?php
                                            $appointmentDateTime = strtotime(
                                                $appointment['appointment_date'] . ' ' .
                                                $appointment['appointment_time']
                                            );

                                            $canComplete = $appointmentDateTime <= time();
                                            ?>

                                            <?php if ($canComplete): ?>

                                                <button
                                                    type="button"
                                                    class="appointment-action-complete"
                                                    onclick="openCompleteModal(
                                                        <?= (int)$appointment['appointment_id'] ?>
                                                    )"
                                                >
                                                    <i class="fas fa-check-circle"></i>
                                                    Complete
                                                </button>

                                            <?php endif; ?>

                                        </div>

                                    <?php elseif ($appointment['status'] === 'completed'): ?>

                                        <div class="appointment-action-group">

                                            <span class="appointment-muted">
                                                <i class="fas fa-check-circle"></i>
                                                Completed
                                            </span>

                                            <a
                                                href="counseling_records.php"
                                                class="appointment-action-complete"
                                            >
                                                <i class="fas fa-file-medical"></i>
                                                Counseling Records
                                            </a>

                                        </div>

                                    <?php elseif ($appointment['status'] === 'cancelled'): ?>

                                        <span class="appointment-muted">
                                            No actions available
                                        </span>

                                    <?php else: ?>

                                        <span class="appointment-muted">
                                            No actions available
                                        </span>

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

                <div class="appointment-pagination-container">

                    <div>
                        Showing
                        <?= min($totalRecords, $offset + 1) ?>
                        -
                        <?= min(
                            $totalRecords,
                            $offset + count($myAppointments)
                        ) ?>
                        of
                        <?= number_format($totalRecords) ?>
                    </div>

                    <div class="appointment-pagination">

                        <?php $paginationParams = $_GET; ?>

                        <?php if ($page > 1): ?>

                            <?php
                            $paginationParams['page'] = $page - 1;
                            ?>

                            <a href="?<?= http_build_query($paginationParams) ?>">
                                &laquo;
                            </a>

                        <?php endif; ?>

                        <?php for (
                            $i = max(1, $page - 2);
                            $i <= min($totalPages, $page + 2);
                            $i++
                        ): ?>

                            <?php
                            $paginationParams['page'] = $i;
                            ?>

                            <a
                                href="?<?= http_build_query($paginationParams) ?>"
                                class="<?= $page == $i ? 'active' : '' ?>"
                            >
                                <?= $i ?>
                            </a>

                        <?php endfor; ?>

                        <?php if ($page < $totalPages): ?>

                            <?php
                            $paginationParams['page'] = $page + 1;
                            ?>

                            <a href="?<?= http_build_query($paginationParams) ?>">
                                &raquo;
                            </a>

                        <?php endif; ?>

                    </div>

                </div>

            <?php endif; ?>

        </div>

    </div>
</div>

<!-- ======================================================== -->
<!-- REASON MODAL -->
<!-- ======================================================== -->
<div id="appointmentReasonModal" class="appointment-modal">

    <div class="appointment-modal-box">

        <div class="appointment-modal-header">
            <h3>Appointment Reason</h3>

            <button
                type="button"
                onclick="closeAppointmentModal('appointmentReasonModal')"
            >
                &times;
            </button>
        </div>

        <div class="appointment-modal-body">
            <div id="appointmentReasonContent"></div>
        </div>

    </div>

</div>

<!-- ======================================================== -->
<!-- APPROVE CONFIRMATION MODAL -->
<!-- ======================================================== -->

<div id="appointmentApproveModal" class="appointment-modal">

    <div class="appointment-modal-box appointment-confirm-box">

        <div class="appointment-modal-header">
            <h3>Approve Appointment</h3>

            <button
                type="button"
                onclick="closeAppointmentModal('appointmentApproveModal')"
            >
                &times;
            </button>
        </div>

        <div class="appointment-modal-body">

            <div class="appointment-confirm-icon appointment-confirm-icon-success">
                <i class="fas fa-calendar-check"></i>
            </div>

            <h4 class="appointment-confirm-title">
                Confirm Appointment Approval
            </h4>

            <p class="appointment-confirm-message">
                Are you sure you want to approve this appointment and assign
                it to yourself as the counselor?
            </p>

            <div class="appointment-confirm-actions">

                <button
                    type="button"
                    class="appointment-modal-cancel"
                    onclick="closeAppointmentModal('appointmentApproveModal')"
                >
                    Cancel
                </button>

                <form method="POST" id="approveAppointmentForm">

                    <input
                        type="hidden"
                        name="csrf_token"
                        value="<?= counselorAppointmentEscape($csrfToken) ?>"
                    >

                    <input
                        type="hidden"
                        name="action"
                        value="approve"
                    >

                    <input
                        type="hidden"
                        name="appointment_id"
                        id="approveAppointmentId"
                    >

                    <button
                        type="submit"
                        class="appointment-modal-confirm-success"
                    >
                        <i class="fas fa-check"></i>
                        Confirm Approval
                    </button>

                </form>

            </div>

        </div>

    </div>

</div>

<!-- ======================================================== -->
<!-- COMPLETE APPOINTMENT CONFIRMATION MODAL -->
<!-- ======================================================== -->

<div id="appointmentCompleteModal" class="appointment-modal">

    <div class="appointment-modal-box appointment-confirm-box">

        <div class="appointment-modal-header">
            <h3>Complete Appointment</h3>

            <button
                type="button"
                onclick="closeAppointmentModal('appointmentCompleteModal')"
            >
                &times;
            </button>
        </div>

        <div class="appointment-modal-body">

            <div class="appointment-confirm-icon appointment-confirm-icon-success">
                <i class="fas fa-check-circle"></i>
            </div>

            <h4 class="appointment-confirm-title">
                Confirm Appointment Completion
            </h4>

            <p class="appointment-confirm-message">
                Are you sure you want to mark this appointment as completed?
                This action will update the appointment status.
            </p>

            <div class="appointment-confirm-actions">

                <button
                    type="button"
                    class="appointment-modal-cancel"
                    onclick="closeAppointmentModal('appointmentCompleteModal')"
                >
                    Cancel
                </button>

                <form method="POST" id="completeAppointmentForm">

                    <input
                        type="hidden"
                        name="csrf_token"
                        value="<?= counselorAppointmentEscape($csrfToken) ?>"
                    >

                    <input
                        type="hidden"
                        name="action"
                        value="complete"
                    >

                    <input
                        type="hidden"
                        name="appointment_id"
                        id="completeAppointmentId"
                    >

                    <button
                        type="submit"
                        class="appointment-modal-confirm-success"
                    >
                        <i class="fas fa-check-circle"></i>
                        Confirm Completion
                    </button>

                </form>

            </div>

        </div>

    </div>

</div>

<!-- ======================================================== -->
<!-- EDIT MODAL -->
<!-- ======================================================== -->
<div id="appointmentEditModal" class="appointment-modal">

    <div class="appointment-modal-box appointment-modal-large">

        <div class="appointment-modal-header">
            <h3>Update Appointment</h3>

            <button
                type="button"
                onclick="closeAppointmentModal('appointmentEditModal')"
            >
                &times;
            </button>
        </div>

        <form method="POST">

            <div class="appointment-modal-body">

                <input type="hidden"
                    name="csrf_token"
                    value="<?= counselorAppointmentEscape($csrfToken) ?>">

                <input type="hidden"
                    name="action"
                    value="update">

                <input type="hidden"
                    name="appointment_id"
                    id="editAppointmentId">

                <div class="appointment-edit-grid">

                    <div>
                        <label>Appointment Date *</label>

                        <input
                            type="date"
                            name="appointment_date"
                            id="editAppointmentDate"
                            required
                        >
                    </div>

                    <div>
                        <label>Appointment Time *</label>

                        <input
                            type="time"
                            name="appointment_time"
                            id="editAppointmentTime"
                            required
                        >
                    </div>

                    <div>
                        <label>Appointment Type *</label>

                        <select
                            name="appointment_type"
                            id="editAppointmentType"
                            required
                        >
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

                </div>

                <div class="appointment-modal-field">
                    <label>Reason *</label>

                    <textarea
                        name="reason"
                        id="editAppointmentReason"
                        rows="4"
                        required
                    ></textarea>
                </div>

                <div class="appointment-modal-field">
                    <label>Counselor Notes</label>

                    <textarea
                        name="counselor_notes"
                        id="editAppointmentNotes"
                        rows="5"
                    ></textarea>
                </div>

                <button
                    type="submit"
                    class="btn-primary-green"
                >
                    <i class="fas fa-save"></i>
                    Save Changes
                </button>

            </div>

        </form>

    </div>

</div>

<!-- ======================================================== -->
<!-- CANCEL MODAL -->
<!-- ======================================================== -->
<div id="appointmentCancelModal" class="appointment-modal">

    <div class="appointment-modal-box">

        <div class="appointment-modal-header">
            <h3>Cancel Appointment</h3>

            <button
                type="button"
                onclick="closeAppointmentModal('appointmentCancelModal')"
            >
                &times;
            </button>
        </div>

        <form method="POST">

            <div class="appointment-modal-body">

                <input type="hidden"
                    name="csrf_token"
                    value="<?= counselorAppointmentEscape($csrfToken) ?>">

                <input type="hidden"
                    name="action"
                    value="cancel">

                <input type="hidden"
                    name="appointment_id"
                    id="cancelAppointmentId">

                <label>Cancellation Notes (Optional)</label>

                <textarea
                    name="counselor_notes"
                    rows="4"
                    placeholder="Enter cancellation details..."
                ></textarea>

                <p>
                    Are you sure you want to cancel this appointment?
                </p>

                <button
                    type="submit"
                    class="appointment-action-reject"
                >
                    Confirm Cancellation
                </button>

            </div>

        </form>

    </div>

</div>

<!-- ======================================================== -->
<!-- REJECT APPOINTMENT MODAL -->
<!-- ======================================================== -->

<div id="appointmentRejectModal" class="appointment-modal">

    <div class="appointment-modal-box">

        <div class="appointment-modal-header">
            <h3>Reject Appointment Request</h3>

            <button
                type="button"
                onclick="closeAppointmentModal('appointmentRejectModal')"
            >
                &times;
            </button>
        </div>

        <form method="POST">

            <div class="appointment-modal-body">

                <input
                    type="hidden"
                    name="csrf_token"
                    value="<?= counselorAppointmentEscape($csrfToken) ?>"
                >

                <input
                    type="hidden"
                    name="action"
                    value="reject"
                >

                <!-- THIS WAS MISSING -->
                <input
                    type="hidden"
                    name="appointment_id"
                    id="rejectAppointmentId"
                >

                <p>
                    Are you sure you want to reject this appointment request?
                </p>

                <div class="appointment-modal-field">

                    <label for="rejectAppointmentNotes">
                        Rejection Notes (Optional)
                    </label>

                    <textarea
                        name="counselor_notes"
                        id="rejectAppointmentNotes"
                        rows="4"
                        placeholder="Provide a reason for rejecting this appointment request..."
                    ></textarea>

                </div>

                <div class="appointment-confirm-actions">

                    <button
                        type="button"
                        class="appointment-modal-cancel"
                        onclick="closeAppointmentModal('appointmentRejectModal')"
                    >
                        Cancel
                    </button>

                    <button
                        type="submit"
                        class="appointment-action-reject"
                    >
                        <i class="fas fa-times"></i>
                        Confirm Rejection
                    </button>

                </div>

            </div>

        </form>

    </div>

</div>

<!-- ======================================================== -->
<!-- STYLES -->
<!-- ======================================================== -->
<style>
.counselor-appointment-grid {
    display:grid;
    grid-template-columns:repeat(auto-fit,minmax(170px,1fr));
    gap:18px;
    margin-bottom:25px;
}

.counselor-appointment-subtext {
    font-size:12px;
    opacity:.7;
    margin-top:5px;
}

.counselor-appointment-filter {
    display:flex;
    flex-wrap:wrap;
    gap:12px;
    margin-bottom:20px;
}

.counselor-appointment-filter input,
.counselor-appointment-filter select {
    padding:10px;
    border:1px solid #ddd;
    border-radius:8px;
}

.appointment-action-group {
    display:flex;
    flex-wrap:wrap;
    gap:8px;
}

.appointment-action-approve,
.appointment-action-reject,
.appointment-action-edit {
    display:inline-flex;
    align-items:center;
    gap:6px;
    padding:8px 12px;
    border:none;
    border-radius:6px;
    color:white;
    cursor:pointer;
    font-size:13px;
}

.appointment-action-approve {
    background:#198754;
}

.appointment-action-reject {
    background:#dc3545;
}

.appointment-action-edit {
    background:#0d6efd;
}

.appointment-text-button {
    background:none;
    border:none;
    color:#198754;
    cursor:pointer;
    font-weight:600;
}

.appointment-muted {
    opacity:.6;
    font-size:13px;
}

.appointment-status {
    display:inline-block;
    padding:6px 12px;
    border-radius:20px;
    font-size:12px;
    font-weight:600;
}

.appointment-status-pending {
    background:#fff3cd;
    color:#856404;
}

.appointment-status-approved {
    background:#d4edda;
    color:#155724;
}

.appointment-status-cancelled {
    background:#e2e3e5;
    color:#383d41;
}

.counselor-appointment-alert {
    padding:15px;
    margin-bottom:20px;
    border-radius:8px;
}

.counselor-appointment-alert-success {
    background:#d4edda;
    color:#155724;
}

.counselor-appointment-alert-error {
    background:#f8d7da;
    color:#721c24;
}

.appointment-pagination-container {
    display:flex;
    justify-content:space-between;
    align-items:center;
    flex-wrap:wrap;
    gap:15px;
    margin-top:20px;
}

.appointment-pagination {
    display:flex;
    gap:5px;
}

.appointment-pagination a {
    padding:8px 12px;
    text-decoration:none;
    border:1px solid #ddd;
    border-radius:6px;
    color:inherit;
}

.appointment-pagination a.active {
    background:#198754;
    color:white;
    border-color:#198754;
}

.appointment-modal {
    display:none;
    position:fixed;
    inset:0;
    background:rgba(0,0,0,.5);
    z-index:9999;
    padding:20px;
    overflow:auto;
}

.appointment-modal-box {
    max-width:600px;
    margin:50px auto;
    background:white;
    border-radius:12px;
}

.appointment-modal-large {
    max-width:750px;
}

.appointment-modal-header {
    display:flex;
    justify-content:space-between;
    align-items:center;
    padding:20px;
    border-bottom:1px solid #eee;
}

.appointment-modal-header h3 {
    margin:0;
}

.appointment-modal-header button {
    background:none;
    border:none;
    font-size:28px;
    cursor:pointer;
}

.appointment-modal-body {
    padding:20px;
    white-space:pre-wrap;
    word-break:break-word;
}

.appointment-modal-body label {
    display:block;
    font-weight:600;
    margin-bottom:8px;
}

.appointment-modal-body textarea,
.appointment-modal-body input,
.appointment-modal-body select {
    width:100%;
    padding:12px;
    border:1px solid #ddd;
    border-radius:8px;
    box-sizing:border-box;
    font:inherit;
}

.appointment-modal-field {
    margin-bottom:20px;
}

.appointment-edit-grid {
    display:grid;
    grid-template-columns:repeat(auto-fit,minmax(200px,1fr));
    gap:20px;
    margin-bottom:20px;
}

.appointment-edit-grid > div {
    min-width:0;
}

@media(max-width:768px) {
    .counselor-appointment-filter {
        flex-direction:column;
    }

    .appointment-pagination-container {
        flex-direction:column;
        align-items:flex-start;
    }
}

/* ============================================================
   APPOINTMENT MODAL UI FIXES
   ============================================================ */

.appointment-modal {
    display:none;
    position:fixed;
    inset:0;
    background:rgba(15,23,42,.55);
    backdrop-filter:blur(3px);
    z-index:99999;
    padding:15px;
    overflow-y:auto;
    align-items:center;
    justify-content:center;
}

.appointment-modal[style*="display: block"] {
    display:flex !important;
}

.appointment-modal-box {
    width:100%;
    max-width:480px;
    margin:auto;
    background:#fff;
    border-radius:14px;
    overflow:hidden;
    box-shadow:0 20px 60px rgba(0,0,0,.2);
}

.appointment-modal-large {
    max-width:750px;
}

.appointment-modal-header {
    display:flex;
    justify-content:space-between;
    align-items:center;
    padding:18px 22px;
    border-bottom:1px solid #e5e7eb;
    background:#fff;
}

.appointment-modal-header h3 {
    margin:0;
    font-size:18px;
    font-weight:700;
    color:#1f2937;
}

.appointment-modal-header button {
    border:none;
    background:none;
    font-size:26px;
    line-height:1;
    cursor:pointer;
    color:#6b7280;
    padding:4px;
}

.appointment-modal-body {
    padding:22px;
    white-space:normal;
    word-break:normal;
}

.appointment-modal-body label {
    display:block;
    font-weight:600;
    margin-bottom:8px;
    color:#374151;
}

.appointment-modal-body textarea,
.appointment-modal-body input,
.appointment-modal-body select {
    width:100%;
    padding:12px;
    border:1px solid #d1d5db;
    border-radius:8px;
    box-sizing:border-box;
    font:inherit;
}

.appointment-modal-body textarea {
    resize:vertical;
    min-height:100px;
}

.appointment-confirm-box {
    max-width:450px;
    text-align:center;
}

.appointment-confirm-icon {
    width:65px;
    height:65px;
    border-radius:50%;
    display:flex;
    align-items:center;
    justify-content:center;
    margin:0 auto 15px;
    font-size:26px;
}

.appointment-confirm-icon-success {
    background:#e8f5e9;
    color:#198754;
}

.appointment-confirm-title {
    margin:0 0 10px;
    font-size:20px;
    color:#1f2937;
}

.appointment-confirm-message {
    color:#6b7280;
    line-height:1.6;
    margin-bottom:25px;
}

.appointment-confirm-actions {
    display:flex;
    justify-content:center;
    gap:12px;
    flex-wrap:wrap;
}

.appointment-confirm-actions form {
    margin:0;
}

.appointment-modal-cancel,
.appointment-modal-confirm-success {
    padding:11px 18px;
    border-radius:8px;
    border:none;
    cursor:pointer;
    font-weight:600;
    font-size:14px;
}

.appointment-modal-cancel {
    background:#f3f4f6;
    color:#374151;
}

.appointment-modal-cancel:hover {
    background:#e5e7eb;
}

.appointment-modal-confirm-success {
    background:#198754;
    color:#fff;
}

.appointment-modal-confirm-success:hover {
    background:#157347;
}

/* Reject modal */
#appointmentRejectModal .appointment-modal-box {
    max-width:450px;
}

#appointmentRejectModal .appointment-modal-body {
    padding:22px;
}

#appointmentRejectModal textarea {
    min-height:120px;
}

#appointmentRejectModal button[type="submit"] {
    width:100%;
    justify-content:center;
    margin-top:15px;
    padding:12px;
}

#appointmentRejectModal .appointment-modal-body p {
    color:#6b7280;
    font-size:14px;
    line-height:1.5;
    margin:15px 0;
}

/* Reason modal */
#appointmentReasonModal .appointment-modal-box {
    max-width:500px;
}

#appointmentReasonContent {
    line-height:1.7;
    color:#374151;
    overflow-wrap:anywhere;
}

/* Modal field spacing */
.appointment-modal-field {
    margin-bottom:20px;
}

/* Mobile */
@media(max-width:600px) {

    .appointment-modal {
        padding:12px;
    }

    .appointment-modal-box {
        max-width:100%;
        margin:auto;
    }

    .appointment-confirm-actions {
        flex-direction:column-reverse;
    }

    .appointment-confirm-actions button {
        width:100%;
    }
}

.appointment-status-completed {
    background: #d1e7dd;
    color: #0f5132;
}

.appointment-action-complete {
    display: inline-flex;
    align-items: center;
    gap: 6px;
    padding: 8px 12px;
    border: none;
    border-radius: 6px;
    color: white;
    background: #198754;
    cursor: pointer;
    font-size: 13px;
}

.appointment-action-complete:hover {
    background: #157347;
}

.appointment-action-group form {
    margin: 0;
}
</style>

<script>

/* ============================================================
   MODAL FUNCTIONS
   ============================================================ */

function closeAppointmentModal(id) {

    const modal = document.getElementById(id);

    if (modal) {
        modal.style.display = 'none';
    }
}


/* ============================================================
   VIEW REASON
   ============================================================ */

function showAppointmentReason(reason) {

    document.getElementById('appointmentReasonContent').textContent =
        reason || 'No reason provided.';

    document.getElementById('appointmentReasonModal').style.display =
        'flex';
}


/* ============================================================
   REJECT APPOINTMENT
   ============================================================ */

function openRejectModal(id) {

    document.getElementById('rejectAppointmentId').value = id;

    document.getElementById('appointmentRejectModal').style.display =
        'flex';
}


/* ============================================================
   APPROVE APPOINTMENT
   ============================================================ */

function openApproveModal(id) {

    document.getElementById('approveAppointmentId').value = id;

    document.getElementById('appointmentApproveModal').style.display =
        'flex';
}


/* ============================================================
   CANCEL APPOINTMENT
   ============================================================ */

function openCancelModal(id) {

    document.getElementById('cancelAppointmentId').value = id;

    document.getElementById('appointmentCancelModal').style.display =
        'flex';
}

/* ============================================================
   COMPLETE APPOINTMENT
   ============================================================ */

function openCompleteModal(id) {

    document.getElementById('completeAppointmentId').value = id;

    document.getElementById('appointmentCompleteModal').style.display =
        'flex';
}

/* ============================================================
   EDIT APPOINTMENT
   ============================================================ */

function openEditModal(button) {

    const appointmentId = button.dataset.appointmentId;
    const appointmentDate = button.dataset.appointmentDate;
    const appointmentTime = button.dataset.appointmentTime;
    const appointmentType = button.dataset.appointmentType;
    const appointmentReason = button.dataset.appointmentReason;
    const appointmentNotes = button.dataset.appointmentNotes;

    document.getElementById('editAppointmentId').value =
        appointmentId;

    document.getElementById('editAppointmentDate').value =
        appointmentDate;

    document.getElementById('editAppointmentTime').value =
        String(appointmentTime).substring(0, 5);

    document.getElementById('editAppointmentType').value =
        appointmentType;

    document.getElementById('editAppointmentReason').value =
        appointmentReason || '';

    document.getElementById('editAppointmentNotes').value =
        appointmentNotes || '';

    document.getElementById('appointmentEditModal').style.display =
        'flex';
}

/* ============================================================
   EVENT LISTENERS - VIEW REASON
   ============================================================ */

document.querySelectorAll('.view-appointment-reason').forEach(function(button) {

    button.addEventListener('click', function() {

        showAppointmentReason(
            this.getAttribute('data-reason')
        );

    });

});


/* ============================================================
   EVENT LISTENERS - APPROVE
   ============================================================ */

document.querySelectorAll('.open-approve-modal').forEach(function(button) {

    button.addEventListener('click', function() {

        const appointmentId =
            this.getAttribute('data-appointment-id');

        openApproveModal(appointmentId);

    });

});


/* ============================================================
   CLOSE MODALS WHEN CLICKING OUTSIDE
   ============================================================ */

window.addEventListener('click', function(event) {

    document.querySelectorAll('.appointment-modal').forEach(function(modal) {

        if (event.target === modal) {
            modal.style.display = 'none';
        }

    });

});


/* ============================================================
   CLOSE MODALS WITH ESCAPE KEY
   ============================================================ */

window.addEventListener('keydown', function(event) {

    if (event.key === 'Escape') {

        document.querySelectorAll('.appointment-modal').forEach(function(modal) {

            modal.style.display = 'none';

        });

    }

});

</script>

<?php include __DIR__ . '/../includes/footer.php'; ?>
