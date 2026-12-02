
<?php
// =========================================================
// STUDENT APPOINTMENTS
// File: student/appointments.php
// =========================================================

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/auth.php';

$activePage = "appointments";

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
function studentAppointmentEscape($value)
{
    return htmlspecialchars((string)($value ?? ''), ENT_QUOTES, 'UTF-8');
}

function studentAppointmentFlash($type, $message)
{
    $_SESSION['student_appointment_flash'] = [
        'type' => $type,
        'message' => $message
    ];
}

function studentAppointmentRedirect()
{
    header('Location: appointments.php');
    exit;
}

function studentAppointmentColumns(mysqli $db, string $table): array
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

function studentAppointmentPick(array $columns, array $options): ?string
{
    foreach ($options as $option) {
        if (in_array($option, $columns, true)) {
            return $option;
        }
    }

    return null;
}

// ---------------------------------------------------------
// NOTIFY ALL COUNSELORS ABOUT A NEW APPOINTMENT REQUEST
// ---------------------------------------------------------
function studentAppointmentNotifyCounselors(
    mysqli $db,
    int $appointmentId,
    string $studentName,
    string $appointmentDate,
    string $appointmentTime,
    string $appointmentType
): int {

    // Get registered counselor accounts that have staff profiles.
    $counselorQuery = $db->prepare("
        SELECT DISTINCT u.user_id
        FROM users u
        INNER JOIN staff_profiles sp
            ON sp.user_id = u.user_id
        WHERE LOWER(u.role) = 'counselor'
    ");

    if (!$counselorQuery) {
        error_log(
            'Counselor notification lookup failed: ' . $db->error
        );
        return 0;
    }

    if (!$counselorQuery->execute()) {
        error_log(
            'Counselor notification lookup execution failed: ' .
            $counselorQuery->error
        );

        $counselorQuery->close();
        return 0;
    }

    $result = $counselorQuery->get_result();

    $counselorUserIds = [];

    while ($row = $result->fetch_assoc()) {
        $counselorUserIds[] = (int)$row['user_id'];
    }

    $counselorQuery->close();

    if (empty($counselorUserIds)) {
        return 0;
    }

    // Prepare notification insertion.
    $notificationStmt = $db->prepare("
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

    if (!$notificationStmt) {
        error_log(
            'Counselor notification insert preparation failed: ' .
            $db->error
        );
        return 0;
    }

    $title = 'New Appointment Request';

    $message = $studentName .
        ' submitted a new ' . $appointmentType .
        ' appointment request for ' .
        date('F d, Y', strtotime($appointmentDate)) .
        ' at ' .
        date('h:i A', strtotime($appointmentTime)) .
        '. Please review the pending appointment request.';

    $type = 'appointment_request';

    $successfulNotifications = 0;

    foreach ($counselorUserIds as $counselorUserId) {

        $notificationStmt->bind_param(
            'isssi',
            $counselorUserId,
            $title,
            $message,
            $type,
            $appointmentId
        );

        if ($notificationStmt->execute()) {
            $successfulNotifications++;
        } else {
            error_log(
                'Unable to notify counselor user ID ' .
                $counselorUserId . ': ' .
                $notificationStmt->error
            );
        }
    }

    $notificationStmt->close();

    return $successfulNotifications;
}

// ---------------------------------------------------------
// CSRF
// ---------------------------------------------------------
if (empty($_SESSION['student_appointments_csrf'])) {
    $_SESSION['student_appointments_csrf'] = bin2hex(random_bytes(32));
}

$csrfToken = $_SESSION['student_appointments_csrf'];

// ---------------------------------------------------------
// CURRENT USER
// ---------------------------------------------------------
$userId = currentUserId();

if (!$userId) {
    die('Unable to identify logged-in student.');
}

// ---------------------------------------------------------
// STUDENT PROFILE
// ---------------------------------------------------------
$studentColumns = studentAppointmentColumns($db, 'student_profiles');
$userColumns = studentAppointmentColumns($db, 'users');

$studentPK = studentAppointmentPick(
    $studentColumns,
    ['student_id']
);

$studentUserFK = studentAppointmentPick(
    $studentColumns,
    ['user_id']
);

if (!$studentPK || !$studentUserFK) {
    die('Student profile structure is not supported.');
}

$stmt = $db->prepare("
    SELECT *
    FROM student_profiles
    WHERE `$studentUserFK` = ?
    LIMIT 1
");

$stmt->bind_param("i", $userId);
$stmt->execute();

$studentProfile = $stmt->get_result()->fetch_assoc();
$stmt->close();

if (!$studentProfile) {
    die('Student profile not found.');
}

$studentId = (int)$studentProfile[$studentPK];

// ---------------------------------------------------------
// STUDENT DISPLAY NAME
// ---------------------------------------------------------
$firstName = $studentProfile['first_name'] ?? '';
$middleName = $studentProfile['middle_name'] ?? '';
$lastName = $studentProfile['last_name'] ?? '';
$suffix = $studentProfile['suffix'] ?? '';

$studentName = trim(
    $firstName . ' ' .
    ($middleName ? $middleName . ' ' : '') .
    $lastName . ' ' .
    $suffix
);

// ---------------------------------------------------------
// POST ACTIONS
// ---------------------------------------------------------
if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    if (!hash_equals(
        $csrfToken,
        $_POST['csrf_token'] ?? ''
    )) {
        studentAppointmentFlash(
            'error',
            'Invalid security token.'
        );

        studentAppointmentRedirect();
    }

    $action = $_POST['action'] ?? '';

    // -----------------------------------------------------
    // CREATE APPOINTMENT
    // -----------------------------------------------------
    if ($action === 'create') {

        $appointmentDate = trim($_POST['appointment_date'] ?? '');
        $appointmentTime = trim($_POST['appointment_time'] ?? '');
        $appointmentType = trim($_POST['appointment_type'] ?? '');
        $reason = trim($_POST['reason'] ?? '');

        if (
            $appointmentDate === '' ||
            $appointmentTime === '' ||
            $appointmentType === '' ||
            $reason === ''
        ) {
            studentAppointmentFlash(
                'error',
                'Please complete all required fields.'
            );

            studentAppointmentRedirect();
        }

        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $appointmentDate)) {
            studentAppointmentFlash(
                'error',
                'Invalid appointment date.'
            );

            studentAppointmentRedirect();
        }

        if (!preg_match('/^\d{2}:\d{2}$/', $appointmentTime)) {
            studentAppointmentFlash(
                'error',
                'Invalid appointment time.'
            );

            studentAppointmentRedirect();
        }

        if ($appointmentDate < date('Y-m-d')) {
            studentAppointmentFlash(
                'error',
                'You cannot request an appointment on a past date.'
            );

            studentAppointmentRedirect();
        }

        $allowedTypes = [
            'Individual Counseling',
            'Academic Counseling',
            'Personal Counseling',
            'Career Counseling',
            'Other'
        ];

        if (!in_array($appointmentType, $allowedTypes, true)) {
            studentAppointmentFlash(
                'error',
                'Invalid appointment type.'
            );

            studentAppointmentRedirect();
        }

        // Prevent duplicate pending requests for the same slot.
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
            studentAppointmentFlash(
                'error',
                'You already have an appointment request for this date and time.'
            );

            studentAppointmentRedirect();
        }

        // Counselor assignment is handled by administrator.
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

        $stmt->bind_param(
            "issss",
            $studentId,
            $appointmentDate,
            $appointmentTime,
            $appointmentType,
            $reason
        );

        if ($stmt->execute()) {

            // Get the newly created appointment ID.
            $newAppointmentId = (int)$db->insert_id;

            // Notify all counselors about the new request.
            $notifiedCounselors = studentAppointmentNotifyCounselors(
                $db,
                $newAppointmentId,
                $studentName,
                $appointmentDate,
                $appointmentTime,
                $appointmentType
            );

            // Appointment submission remains successful even if
            // notification delivery encounters an issue.
            studentAppointmentFlash(
                'success',
                'Your appointment request has been submitted successfully. ' .
                'Please wait for confirmation.'
            );

        } else {

            studentAppointmentFlash(
                'error',
                'Unable to submit appointment request.'
            );

        }

        $stmt->close();

        studentAppointmentRedirect();
    }

    // -----------------------------------------------------
    // CANCEL PENDING REQUEST
    // -----------------------------------------------------
    if ($action === 'cancel') {

        $appointmentId = (int)($_POST['appointment_id'] ?? 0);

        if ($appointmentId <= 0) {
            studentAppointmentFlash(
                'error',
                'Invalid appointment.'
            );

            studentAppointmentRedirect();
        }

        $stmt = $db->prepare("
            UPDATE appointments
            SET
                status = 'cancelled',
                updated_at = CURRENT_TIMESTAMP
            WHERE appointment_id = ?
              AND student_id = ?
              AND status = 'pending'
        ");

        $stmt->bind_param(
            "ii",
            $appointmentId,
            $studentId
        );

        if ($stmt->execute() && $stmt->affected_rows > 0) {
            studentAppointmentFlash(
                'success',
                'Your appointment request has been cancelled.'
            );
        } else {
            studentAppointmentFlash(
                'error',
                'The appointment could not be cancelled. Only pending appointments can be cancelled.'
            );
        }

        $stmt->close();

        studentAppointmentRedirect();
    }
}

// ---------------------------------------------------------
// APPOINTMENT SUMMARY
// ---------------------------------------------------------
$summary = [
    'total' => 0,
    'pending' => 0,
    'approved' => 0,
    'rejected' => 0,
    'cancelled' => 0
];

$stmt = $db->prepare("
    SELECT
        COUNT(*) AS total,
        SUM(status = 'pending') AS pending,
        SUM(status = 'approved') AS approved,
        SUM(status = 'rejected') AS rejected,
        SUM(status = 'cancelled') AS cancelled
    FROM appointments
    WHERE student_id = ?
");

$stmt->bind_param("i", $studentId);
$stmt->execute();

$summary = array_merge(
    $summary,
    $stmt->get_result()->fetch_assoc()
);

$stmt->close();

// ---------------------------------------------------------
// APPOINTMENT HISTORY
// ---------------------------------------------------------
$appointments = [];

$stmt = $db->prepare("
    SELECT
        appointment_id,
        appointment_date,
        appointment_time,
        appointment_type,
        reason,
        status,
        counselor_notes,
        counselor_id,
        created_at
    FROM appointments
    WHERE student_id = ?
    ORDER BY appointment_date DESC, appointment_time DESC
");

$stmt->bind_param("i", $studentId);
$stmt->execute();

$result = $stmt->get_result();

while ($row = $result->fetch_assoc()) {
    $appointments[] = $row;
}

$stmt->close();

// ---------------------------------------------------------
// FLASH
// ---------------------------------------------------------
$flash = $_SESSION['student_appointment_flash'] ?? null;
unset($_SESSION['student_appointment_flash']);

// ---------------------------------------------------------
// LAYOUT
// ---------------------------------------------------------
include __DIR__ . '/../includes/header.php';
include __DIR__ . '/../includes/sidebar.php';
include __DIR__ . '/../includes/navbar.php';
?>

<div class="main-wrapper">
    <div class="page-content">

        <div class="page-title">
            <h1>My Appointments</h1>
            <p class="page-subtitle">
                Request and monitor your guidance and counseling appointments.
            </p>
        </div>

        <?php if ($flash): ?>
            <div class="appointment-alert appointment-alert-<?= studentAppointmentEscape($flash['type']) ?>">
                <?= studentAppointmentEscape($flash['message']) ?>
            </div>
        <?php endif; ?>

        <!-- SUMMARY -->
        <div class="appointment-summary-grid">

            <div class="dashboard-card">
                <div class="dashboard-card-label">Total</div>
                <div class="dashboard-card-value">
                    <?= (int)$summary['total'] ?>
                </div>
            </div>

            <div class="dashboard-card">
                <div class="dashboard-card-label">Pending</div>
                <div class="dashboard-card-value">
                    <?= (int)$summary['pending'] ?>
                </div>
            </div>

            <div class="dashboard-card">
                <div class="dashboard-card-label">Approved</div>
                <div class="dashboard-card-value">
                    <?= (int)$summary['approved'] ?>
                </div>
            </div>

            <div class="dashboard-card">
                <div class="dashboard-card-label">Rejected</div>
                <div class="dashboard-card-value">
                    <?= (int)$summary['rejected'] ?>
                </div>
            </div>

            <div class="dashboard-card">
                <div class="dashboard-card-label">Cancelled</div>
                <div class="dashboard-card-value">
                    <?= (int)$summary['cancelled'] ?>
                </div>
            </div>

        </div>

        <!-- REQUEST FORM -->
        <div class="content-card">

            <div class="content-card-header">
                <h2 class="content-card-title">
                    Request an Appointment
                </h2>
            </div>

            <form method="POST" id="appointmentRequestForm">

                <input type="hidden" name="csrf_token"
                    value="<?= studentAppointmentEscape($csrfToken) ?>">

                <input type="hidden" name="action" value="create">

                <div class="appointment-form-grid">

                    <div class="appointment-form-field">
                        <label>Appointment Date *</label>

                        <input
                            type="date"
                            name="appointment_date"
                            min="<?= date('Y-m-d') ?>"
                            required
                        >
                    </div>

                    <div class="appointment-form-field">
                        <label>Appointment Time *</label>

                        <input
                            type="time"
                            name="appointment_time"
                            required
                        >
                    </div>

                    <div class="appointment-form-field">
                        <label>Appointment Type *</label>

                        <select name="appointment_type" required>
                            <option value="">Select appointment type</option>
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

                <div class="appointment-form-field">
                    <label>Reason for Appointment *</label>

                    <textarea
                        name="reason"
                        rows="5"
                        required
                        maxlength="5000"
                        placeholder="Briefly describe the reason for your appointment..."
                    ></textarea>
                </div>

                <div class="appointment-info">
                    <i class="fas fa-info-circle"></i>
                    Your request will remain pending until it is reviewed
                    and confirmed by the guidance administrator.
                </div>

                <button
                    type="submit"
                    class="btn-primary-green"
                >
                    <i class="fas fa-calendar-plus"></i>
                    Submit Appointment Request
                </button>

            </form>

        </div>

        <!-- HISTORY -->
        <div class="content-card">

            <div class="content-card-header">
                <h2 class="content-card-title">
                    Appointment History
                </h2>
            </div>

            <div class="table-container">

                <table class="system-table">

                    <thead>
                        <tr>
                            <th>Date</th>
                            <th>Time</th>
                            <th>Type</th>
                            <th>Reason</th>
                            <th>Status</th>
                            <th>Counselor Notes</th>
                            <th>Action</th>
                        </tr>
                    </thead>

                    <tbody>

                    <?php if (empty($appointments)): ?>

                        <tr>
                            <td colspan="7">
                                You have not submitted any appointment requests.
                            </td>
                        </tr>

                    <?php else: ?>

                        <?php foreach ($appointments as $appointment): ?>

                            <?php
                            $statusClass = match ($appointment['status']) {
                                'pending' => 'pending',
                                'approved' => 'approved',
                                'rejected' => 'rejected',
                                'cancelled' => 'cancelled',
                                default => 'pending'
                            };
                            ?>

                            <tr>

                                <td>
                                    <?= studentAppointmentEscape(
                                        date(
                                            'M d, Y',
                                            strtotime($appointment['appointment_date'])
                                        )
                                    ) ?>
                                </td>

                                <td>
                                    <?= studentAppointmentEscape(
                                        date(
                                            'h:i A',
                                            strtotime($appointment['appointment_time'])
                                        )
                                    ) ?>
                                </td>

                                <td>
                                    <?= studentAppointmentEscape($appointment['appointment_type']) ?>
                                </td>

                                <td>
                                    <button
                                        type="button"
                                        class="appointment-text-button"
                                        onclick="showReason(
                                            <?= json_encode(
                                                $appointment['reason'],
                                                JSON_HEX_TAG |
                                                JSON_HEX_APOS |
                                                JSON_HEX_QUOT |
                                                JSON_HEX_AMP
                                            ) ?>
                                        )"
                                    >
                                        View Reason
                                    </button>
                                </td>

                                <td>
                                    <span class="appointment-status appointment-status-<?= studentAppointmentEscape($statusClass) ?>">
                                        <?= ucfirst(studentAppointmentEscape($appointment['status'])) ?>
                                    </span>
                                </td>

                                <td>
                                    <?= $appointment['counselor_notes']
                                        ? studentAppointmentEscape($appointment['counselor_notes'])
                                        : '<span class="muted-text">No notes</span>' ?>
                                </td>

                                <td>

                                    <?php if ($appointment['status'] === 'pending'): ?>

                                        <form method="POST"
                                            onsubmit="return confirm('Cancel this appointment request?');">

                                            <input type="hidden"
                                                name="csrf_token"
                                                value="<?= studentAppointmentEscape($csrfToken) ?>">

                                            <input type="hidden"
                                                name="action"
                                                value="cancel">

                                            <input type="hidden"
                                                name="appointment_id"
                                                value="<?= (int)$appointment['appointment_id'] ?>">

                                            <button
                                                type="submit"
                                                class="appointment-cancel-button"
                                            >
                                                Cancel
                                            </button>

                                        </form>

                                    <?php else: ?>

                                        <span class="muted-text">
                                            —
                                        </span>

                                    <?php endif; ?>

                                </td>

                            </tr>

                        <?php endforeach; ?>

                    <?php endif; ?>

                    </tbody>

                </table>

            </div>

        </div>

    </div>
</div>

<!-- REASON MODAL -->
<div id="reasonModal" class="appointment-modal">

    <div class="appointment-modal-box">

        <div class="appointment-modal-header">
            <h3>Appointment Reason</h3>

            <button
                type="button"
                class="appointment-modal-close"
                onclick="closeReasonModal()"
            >
                &times;
            </button>
        </div>

        <div class="appointment-modal-body">
            <div id="reasonContent"></div>
        </div>

    </div>

</div>

<style>
.appointment-summary-grid {
    display:grid;
    grid-template-columns:repeat(auto-fit,minmax(170px,1fr));
    gap:18px;
    margin-bottom:25px;
}

.appointment-form-grid {
    display:grid;
    grid-template-columns:repeat(auto-fit,minmax(220px,1fr));
    gap:20px;
}

.appointment-form-field {
    margin-bottom:20px;
}

.appointment-form-field label {
    display:block;
    font-weight:600;
    margin-bottom:8px;
}

.appointment-form-field input,
.appointment-form-field select,
.appointment-form-field textarea {
    width:100%;
    padding:12px;
    border:1px solid #ddd;
    border-radius:8px;
    font:inherit;
    box-sizing:border-box;
}

.appointment-info {
    padding:15px;
    background:#f0f7f3;
    color:#216e46;
    border-radius:8px;
    margin-bottom:20px;
}

.appointment-alert {
    padding:15px;
    margin-bottom:20px;
    border-radius:8px;
}

.appointment-alert-success {
    background:#d4edda;
    color:#155724;
}

.appointment-alert-error {
    background:#f8d7da;
    color:#721c24;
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

.appointment-status-rejected {
    background:#f8d7da;
    color:#721c24;
}

.appointment-status-cancelled {
    background:#e2e3e5;
    color:#383d41;
}

.appointment-text-button {
    border:none;
    background:none;
    color:#198754;
    cursor:pointer;
    font-weight:600;
}

.appointment-cancel-button {
    background:#dc3545;
    color:white;
    border:none;
    padding:8px 12px;
    border-radius:6px;
    cursor:pointer;
}

.muted-text {
    opacity:.6;
    font-size:13px;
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

.appointment-modal-close {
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
</style>

<script>
function showReason(reason) {
    document.getElementById('reasonContent').textContent = reason;
    document.getElementById('reasonModal').style.display = 'block';
}

function closeReasonModal() {
    document.getElementById('reasonModal').style.display = 'none';
}

window.addEventListener('click', function(event) {
    const modal = document.getElementById('reasonModal');

    if (event.target === modal) {
        closeReasonModal();
    }
});
</script>

<?php include __DIR__ . '/../includes/footer.php'; ?>
