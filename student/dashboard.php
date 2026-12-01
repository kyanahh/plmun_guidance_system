
<?php
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/auth.php';

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

requireLogin();
requireRole('student');

$activePage = 'dashboard';

/* =========================================================
   DATABASE CONNECTION
========================================================= */
$db = null;

if (isset($conn) && $conn instanceof mysqli) {
    $db = $conn;
} elseif (isset($mysqli) && $mysqli instanceof mysqli) {
    $db = $mysqli;
} elseif (isset($connection) && $connection instanceof mysqli) {
    $db = $connection;
}

if (!$db) {
    die("Database connection not found.");
}

/* =========================================================
   HELPER
========================================================= */
if (!function_exists('dashboardEscape')) {
    function dashboardEscape($value) {
        return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
    }
}

$userId = currentUserId();

/* =========================================================
   GET STUDENT PROFILE
========================================================= */
$studentId = 0;
$studentName = currentUserName();
$studentNumber = '';
$course = '';
$yearLevel = '';
$section = '';

$stmt = $db->prepare("
    SELECT
        student_id,
        student_number,
        first_name,
        middle_name,
        last_name,
        suffix,
        college,
        course,
        year_level,
        section
    FROM student_profiles
    WHERE user_id = ?
    LIMIT 1
");

$stmt->bind_param("i", $userId);
$stmt->execute();
$result = $stmt->get_result();

if ($profile = $result->fetch_assoc()) {
    $studentId = (int)$profile['student_id'];
    $studentNumber = $profile['student_number'] ?? '';
    $course = $profile['course'] ?? '';
    $yearLevel = $profile['year_level'] ?? '';
    $section = $profile['section'] ?? '';

    $fullName = trim(
        ($profile['first_name'] ?? '') . ' ' .
        ($profile['middle_name'] ?? '') . ' ' .
        ($profile['last_name'] ?? '') . ' ' .
        ($profile['suffix'] ?? '')
    );

    if (!empty($fullName)) {
        $studentName = $fullName;
    }
}

$stmt->close();

/* =========================================================
   APPOINTMENT STATISTICS
========================================================= */
$totalAppointments = 0;
$pendingAppointments = 0;
$approvedAppointments = 0;
$completedAppointments = 0;
$rejectedAppointments = 0;
$cancelledAppointments = 0;

if ($studentId > 0) {
    $stmt = $db->prepare("
        SELECT
            COUNT(*) AS total,
            SUM(status = 'pending') AS pending,
            SUM(status = 'approved') AS approved,
            SUM(status = 'completed') AS completed,
            SUM(status = 'rejected') AS rejected,
            SUM(status = 'cancelled') AS cancelled
        FROM appointments
        WHERE student_id = ?
    ");

    $stmt->bind_param("i", $studentId);
    $stmt->execute();

    $stats = $stmt->get_result()->fetch_assoc();

    if ($stats) {
        $totalAppointments = (int)$stats['total'];
        $pendingAppointments = (int)$stats['pending'];
        $approvedAppointments = (int)$stats['approved'];
        $completedAppointments = (int)$stats['completed'];
        $rejectedAppointments = (int)$stats['rejected'];
        $cancelledAppointments = (int)$stats['cancelled'];
    }

    $stmt->close();
}

/* =========================================================
   UPCOMING APPROVED APPOINTMENT
========================================================= */
$upcomingAppointment = null;

if ($studentId > 0) {
    $stmt = $db->prepare("
        SELECT
            appointment_id,
            appointment_date,
            appointment_time,
            appointment_type,
            reason,
            status
        FROM appointments
        WHERE student_id = ?
          AND status = 'approved'
          AND appointment_date >= CURDATE()
        ORDER BY appointment_date ASC, appointment_time ASC
        LIMIT 1
    ");

    $stmt->bind_param("i", $studentId);
    $stmt->execute();

    $upcomingAppointment = $stmt->get_result()->fetch_assoc();

    $stmt->close();
}

/* =========================================================
   RECENT APPOINTMENTS
========================================================= */
$recentAppointments = [];

if ($studentId > 0) {
    $stmt = $db->prepare("
        SELECT
            appointment_id,
            appointment_date,
            appointment_time,
            appointment_type,
            status
        FROM appointments
        WHERE student_id = ?
        ORDER BY created_at DESC
        LIMIT 5
    ");

    $stmt->bind_param("i", $studentId);
    $stmt->execute();

    $result = $stmt->get_result();

    while ($row = $result->fetch_assoc()) {
        $recentAppointments[] = $row;
    }

    $stmt->close();
}

/* =========================================================
   RECENT NOTIFICATIONS
========================================================= */
$recentNotifications = [];

$stmt = $db->prepare("
    SELECT
        notification_id,
        notification_title,
        notification_message,
        notification_type,
        is_read,
        created_at
    FROM notifications
    WHERE user_id = ?
    ORDER BY created_at DESC
    LIMIT 5
");

$stmt->bind_param("i", $userId);
$stmt->execute();

$result = $stmt->get_result();

while ($row = $result->fetch_assoc()) {
    $recentNotifications[] = $row;
}

$stmt->close();

/* =========================================================
   FORMAT HELPERS
========================================================= */
function dashboardFormatDate($date) {
    if (!$date) {
        return 'N/A';
    }

    return date('F d, Y', strtotime($date));
}

function dashboardFormatTime($time) {
    if (!$time) {
        return 'N/A';
    }

    return date('h:i A', strtotime($time));
}

function dashboardStatusClass($status) {
    switch (strtolower($status)) {
        case 'approved':
            return 'status-approved';

        case 'completed':
            return 'status-completed';

        case 'pending':
            return 'status-pending';

        case 'rejected':
            return 'status-rejected';

        case 'cancelled':
            return 'status-cancelled';

        case 'rescheduled':
            return 'status-rescheduled';

        default:
            return 'status-default';
    }
}

function dashboardStatusLabel($status) {
    return ucfirst(str_replace('_', ' ', $status));
}
?>

<?php include __DIR__ . '/../includes/header.php'; ?>
<?php include __DIR__ . '/../includes/sidebar.php'; ?>
<?php include __DIR__ . '/../includes/navbar.php'; ?>

<style>
/* =========================================================
   STUDENT DASHBOARD
========================================================= */

.dashboard-page {
    padding: 24px;
    max-width: 1500px;
    margin: 0 auto;
}

.dashboard-page .page-title {
    margin-bottom: 6px;
}

.dashboard-page .page-subtitle {
    color: #6b7280;
    margin-bottom: 25px;
}

/* WELCOME CARD */

.dashboard-welcome {
    background: linear-gradient(135deg, #eaf5ee, #f6fbf8);
    border: 1px solid #dcece2;
    border-radius: 18px;
    padding: 28px;
    margin-bottom: 25px;
    display: flex;
    justify-content: space-between;
    align-items: center;
    gap: 20px;
}

.dashboard-welcome h2 {
    font-size: 26px;
    font-weight: 700;
    color: #234b36;
    margin-bottom: 8px;
}

.dashboard-welcome p {
    color: #5b7465;
    margin-bottom: 0;
    font-size: 14px;
}

.dashboard-welcome-icon {
    width: 70px;
    height: 70px;
    border-radius: 20px;
    background: #d5eadc;
    color: #287a4b;
    display: flex;
    align-items: center;
    justify-content: center;
    font-size: 28px;
    flex-shrink: 0;
}

/* SUMMARY CARDS */

.dashboard-stat-grid {
    display: grid;
    grid-template-columns: repeat(4, minmax(0, 1fr));
    gap: 18px;
    margin-bottom: 25px;
}

.dashboard-stat-card {
    background: #fff;
    border: 1px solid #e5e7eb;
    border-radius: 16px;
    padding: 22px;
    display: flex;
    align-items: center;
    gap: 16px;
    transition: transform .2s ease, box-shadow .2s ease;
}

.dashboard-stat-card:hover {
    transform: translateY(-2px);
    box-shadow: 0 8px 20px rgba(0,0,0,.04);
}

.dashboard-stat-icon {
    width: 52px;
    height: 52px;
    border-radius: 14px;
    display: flex;
    align-items: center;
    justify-content: center;
    font-size: 20px;
    flex-shrink: 0;
}

.stat-total-icon {
    background: #e8f0fe;
    color: #3b82f6;
}

.stat-pending-icon {
    background: #fff7e6;
    color: #d97706;
}

.stat-approved-icon {
    background: #eaf5ee;
    color: #198754;
}

.stat-completed-icon {
    background: #f0eaff;
    color: #7c3aed;
}

.dashboard-stat-label {
    color: #6b7280;
    font-size: 13px;
    font-weight: 500;
    margin-bottom: 5px;
}

.dashboard-stat-number {
    font-size: 28px;
    font-weight: 700;
    color: #1f2937;
    line-height: 1.2;
}

/* DASHBOARD CONTENT GRID */

.dashboard-content-grid {
    display: grid;
    grid-template-columns: minmax(0, 1.3fr) minmax(0, 1fr);
    gap: 22px;
    margin-bottom: 25px;
}

.dashboard-panel {
    background: #fff;
    border: 1px solid #e5e7eb;
    border-radius: 16px;
    overflow: hidden;
}

.dashboard-panel-header {
    padding: 20px 22px;
    border-bottom: 1px solid #f0f1f3;
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 12px;
}

.dashboard-panel-header h3 {
    margin: 0;
    font-size: 17px;
    font-weight: 700;
    color: #1f2937;
}

.dashboard-panel-body {
    padding: 22px;
}

.dashboard-panel-link {
    color: #198754;
    font-size: 13px;
    font-weight: 600;
    text-decoration: none;
}

.dashboard-panel-link:hover {
    color: #146c43;
}

/* UPCOMING APPOINTMENT */

.upcoming-card {
    background: #f6fbf8;
    border: 1px solid #dcece2;
    border-radius: 15px;
    padding: 22px;
}

.upcoming-card-label {
    display: inline-flex;
    align-items: center;
    gap: 7px;
    font-size: 12px;
    font-weight: 600;
    color: #198754;
    margin-bottom: 14px;
}

.upcoming-card-title {
    font-size: 20px;
    font-weight: 700;
    color: #234b36;
    margin-bottom: 16px;
}

.upcoming-details {
    display: flex;
    flex-wrap: wrap;
    gap: 15px;
}

.upcoming-detail {
    display: flex;
    align-items: center;
    gap: 9px;
    color: #52685a;
    font-size: 14px;
}

.upcoming-detail i {
    color: #198754;
}

.upcoming-reason {
    margin-top: 18px;
    padding-top: 15px;
    border-top: 1px solid #dcece2;
    color: #52685a;
    font-size: 14px;
}

.dashboard-empty {
    text-align: center;
    padding: 30px 15px;
}

.dashboard-empty-icon {
    width: 55px;
    height: 55px;
    background: #f3f4f6;
    border-radius: 16px;
    display: flex;
    align-items: center;
    justify-content: center;
    margin: 0 auto 15px;
    font-size: 22px;
    color: #9ca3af;
}

.dashboard-empty h4 {
    font-size: 15px;
    font-weight: 600;
    color: #374151;
    margin-bottom: 6px;
}

.dashboard-empty p {
    font-size: 13px;
    color: #9ca3af;
    margin-bottom: 15px;
}

/* RECENT APPOINTMENTS */

.dashboard-appointment-list {
    display: flex;
    flex-direction: column;
}

.dashboard-appointment-item {
    padding: 16px 0;
    border-bottom: 1px solid #f0f1f3;
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 15px;
}

.dashboard-appointment-item:first-child {
    padding-top: 0;
}

.dashboard-appointment-item:last-child {
    border-bottom: none;
    padding-bottom: 0;
}

.dashboard-appointment-info {
    min-width: 0;
}

.dashboard-appointment-info h4 {
    font-size: 14px;
    font-weight: 600;
    color: #374151;
    margin-bottom: 6px;
}

.dashboard-appointment-meta {
    display: flex;
    flex-wrap: wrap;
    gap: 12px;
    color: #9ca3af;
    font-size: 12px;
}

.dashboard-appointment-meta span {
    display: inline-flex;
    align-items: center;
    gap: 5px;
}

/* STATUS */

.dashboard-status {
    padding: 6px 11px;
    border-radius: 20px;
    font-size: 11px;
    font-weight: 600;
    white-space: nowrap;
}

.status-approved {
    background: #eaf5ee;
    color: #198754;
}

.status-completed {
    background: #f0eaff;
    color: #7c3aed;
}

.status-pending {
    background: #fff7e6;
    color: #d97706;
}

.status-rejected {
    background: #feecec;
    color: #dc2626;
}

.status-cancelled {
    background: #f3f4f6;
    color: #6b7280;
}

.status-rescheduled {
    background: #e8f0fe;
    color: #3b82f6;
}

.status-default {
    background: #f3f4f6;
    color: #6b7280;
}

/* NOTIFICATIONS */

.dashboard-notification-item {
    display: flex;
    gap: 13px;
    padding: 15px 0;
    border-bottom: 1px solid #f0f1f3;
}

.dashboard-notification-item:first-child {
    padding-top: 0;
}

.dashboard-notification-item:last-child {
    border-bottom: none;
    padding-bottom: 0;
}

.dashboard-notification-icon {
    width: 42px;
    height: 42px;
    border-radius: 12px;
    background: #eaf5ee;
    color: #198754;
    display: flex;
    align-items: center;
    justify-content: center;
    flex-shrink: 0;
}

.dashboard-notification-content {
    min-width: 0;
}

.dashboard-notification-content h4 {
    font-size: 14px;
    font-weight: 600;
    color: #374151;
    margin-bottom: 5px;
}

.dashboard-notification-content p {
    font-size: 13px;
    color: #6b7280;
    margin-bottom: 6px;
    line-height: 1.5;
}

.dashboard-notification-time {
    font-size: 11px;
    color: #9ca3af;
}

.notification-unread-dot {
    width: 8px;
    height: 8px;
    background: #198754;
    border-radius: 50%;
    flex-shrink: 0;
    margin-top: 6px;
}

/* QUICK ACCESS */

.dashboard-quick-access {
    display: grid;
    grid-template-columns: repeat(4, minmax(0, 1fr));
    gap: 16px;
    margin-bottom: 25px;
}

.dashboard-quick-card {
    display: flex;
    flex-direction: column;
    text-decoration: none;
    background: #fff;
    border: 1px solid #e5e7eb;
    border-radius: 15px;
    padding: 20px;
    transition: transform .2s ease, box-shadow .2s ease;
}

.dashboard-quick-card:hover {
    transform: translateY(-2px);
    box-shadow: 0 8px 20px rgba(0,0,0,.04);
    text-decoration: none;
}

.dashboard-quick-icon {
    width: 45px;
    height: 45px;
    border-radius: 13px;
    background: #eaf5ee;
    color: #198754;
    display: flex;
    align-items: center;
    justify-content: center;
    font-size: 18px;
    margin-bottom: 14px;
}

.dashboard-quick-card h4 {
    color: #374151;
    font-size: 14px;
    font-weight: 700;
    margin-bottom: 6px;
}

.dashboard-quick-card p {
    color: #9ca3af;
    font-size: 12px;
    margin-bottom: 0;
    line-height: 1.5;
}

/* RESPONSIVE */

@media (max-width: 1100px) {
    .dashboard-stat-grid {
        grid-template-columns: repeat(2, minmax(0, 1fr));
    }

    .dashboard-quick-access {
        grid-template-columns: repeat(2, minmax(0, 1fr));
    }
}

@media (max-width: 900px) {
    .dashboard-content-grid {
        grid-template-columns: 1fr;
    }
}

@media (max-width: 600px) {
    .dashboard-page {
        padding: 15px;
    }

    .dashboard-welcome {
        padding: 20px;
    }

    .dashboard-welcome h2 {
        font-size: 22px;
    }

    .dashboard-welcome-icon {
        width: 55px;
        height: 55px;
        font-size: 22px;
    }

    .dashboard-stat-grid {
        grid-template-columns: 1fr 1fr;
        gap: 12px;
    }

    .dashboard-stat-card {
        padding: 15px;
        gap: 10px;
    }

    .dashboard-stat-icon {
        width: 42px;
        height: 42px;
        font-size: 17px;
    }

    .dashboard-stat-number {
        font-size: 24px;
    }

    .dashboard-quick-access {
        grid-template-columns: 1fr 1fr;
        gap: 12px;
    }

    .dashboard-panel-header,
    .dashboard-panel-body {
        padding: 17px;
    }
}
</style>

<div class="main-wrapper">
    <div class="page-content dashboard-page">

        <!-- PAGE HEADER -->
        <div class="page-title">
            <h1>Student Dashboard</h1>
        </div>

        <div class="page-subtitle">
            Manage your guidance appointments and stay updated with your student support activities.
        </div>

        <!-- WELCOME -->
        <div class="dashboard-welcome">
            <div>
                <h2>
                    Welcome back, <?= dashboardEscape($studentName) ?>!
                </h2>

                <p>
                    Your personal guidance and counseling overview.
                    We're here to support your well-being and academic journey.
                </p>

                <?php if ($studentNumber): ?>
                    <p style="margin-top:10px;">
                        <strong>Student Number:</strong>
                        <?= dashboardEscape($studentNumber) ?>
                    </p>
                <?php endif; ?>
            </div>

            <div class="dashboard-welcome-icon">
                <i class="fas fa-hand-holding-heart"></i>
            </div>
        </div>

        <!-- STATISTICS -->
        <div class="dashboard-stat-grid">

            <div class="dashboard-stat-card">
                <div class="dashboard-stat-icon stat-total-icon">
                    <i class="fas fa-calendar-alt"></i>
                </div>

                <div>
                    <div class="dashboard-stat-label">
                        Total Appointments
                    </div>

                    <div class="dashboard-stat-number">
                        <?= $totalAppointments ?>
                    </div>
                </div>
            </div>

            <div class="dashboard-stat-card">
                <div class="dashboard-stat-icon stat-pending-icon">
                    <i class="fas fa-hourglass-half"></i>
                </div>

                <div>
                    <div class="dashboard-stat-label">
                        Pending
                    </div>

                    <div class="dashboard-stat-number">
                        <?= $pendingAppointments ?>
                    </div>
                </div>
            </div>

            <div class="dashboard-stat-card">
                <div class="dashboard-stat-icon stat-approved-icon">
                    <i class="fas fa-calendar-check"></i>
                </div>

                <div>
                    <div class="dashboard-stat-label">
                        Approved
                    </div>

                    <div class="dashboard-stat-number">
                        <?= $approvedAppointments ?>
                    </div>
                </div>
            </div>

            <div class="dashboard-stat-card">
                <div class="dashboard-stat-icon stat-completed-icon">
                    <i class="fas fa-check-circle"></i>
                </div>

                <div>
                    <div class="dashboard-stat-label">
                        Completed
                    </div>

                    <div class="dashboard-stat-number">
                        <?= $completedAppointments ?>
                    </div>
                </div>
            </div>

        </div>

        <!-- UPCOMING + RECENT APPOINTMENTS -->
        <div class="dashboard-content-grid">

            <!-- UPCOMING APPOINTMENT -->
            <div class="dashboard-panel">

                <div class="dashboard-panel-header">
                    <h3>
                        <i class="fas fa-calendar-day"
                           style="color:#198754;margin-right:8px;"></i>
                        Upcoming Appointment
                    </h3>

                    <a href="appointments.php"
                       class="dashboard-panel-link">
                        View Appointments
                    </a>
                </div>

                <div class="dashboard-panel-body">

                    <?php if ($upcomingAppointment): ?>

                        <div class="upcoming-card">

                            <div class="upcoming-card-label">
                                <i class="fas fa-check-circle"></i>
                                Confirmed Appointment
                            </div>

                            <div class="upcoming-card-title">
                                <?= dashboardEscape(
                                    $upcomingAppointment['appointment_type']
                                    ?: 'Guidance Consultation'
                                ) ?>
                            </div>

                            <div class="upcoming-details">

                                <div class="upcoming-detail">
                                    <i class="fas fa-calendar"></i>

                                    <?= dashboardEscape(
                                        dashboardFormatDate(
                                            $upcomingAppointment['appointment_date']
                                        )
                                    ) ?>
                                </div>

                                <div class="upcoming-detail">
                                    <i class="fas fa-clock"></i>

                                    <?= dashboardEscape(
                                        dashboardFormatTime(
                                            $upcomingAppointment['appointment_time']
                                        )
                                    ) ?>
                                </div>

                            </div>

                            <?php if (!empty($upcomingAppointment['reason'])): ?>
                                <div class="upcoming-reason">
                                    <strong>Appointment Reason:</strong><br>

                                    <?= dashboardEscape(
                                        $upcomingAppointment['reason']
                                    ) ?>
                                </div>
                            <?php endif; ?>

                        </div>

                    <?php else: ?>

                        <div class="dashboard-empty">

                            <div class="dashboard-empty-icon">
                                <i class="fas fa-calendar-plus"></i>
                            </div>

                            <h4>No Upcoming Appointment</h4>

                            <p>
                                You currently have no approved upcoming appointments.
                            </p>

                            <a href="appointments.php"
                               class="btn btn-success btn-sm">
                                <i class="fas fa-plus-circle"></i>
                                Request Appointment
                            </a>

                        </div>

                    <?php endif; ?>

                </div>
            </div>

            <!-- RECENT APPOINTMENTS -->
            <div class="dashboard-panel">

                <div class="dashboard-panel-header">
                    <h3>
                        <i class="fas fa-history"
                           style="color:#198754;margin-right:8px;"></i>
                        Recent Appointments
                    </h3>

                    <a href="appointments.php"
                       class="dashboard-panel-link">
                        View All
                    </a>
                </div>

                <div class="dashboard-panel-body">

                    <?php if (!empty($recentAppointments)): ?>

                        <div class="dashboard-appointment-list">

                            <?php foreach ($recentAppointments as $appointment): ?>

                                <div class="dashboard-appointment-item">

                                    <div class="dashboard-appointment-info">

                                        <h4>
                                            <?= dashboardEscape(
                                                $appointment['appointment_type']
                                                ?: 'Guidance Consultation'
                                            ) ?>
                                        </h4>

                                        <div class="dashboard-appointment-meta">

                                            <span>
                                                <i class="fas fa-calendar"></i>

                                                <?= dashboardEscape(
                                                    dashboardFormatDate(
                                                        $appointment['appointment_date']
                                                    )
                                                ) ?>
                                            </span>

                                            <span>
                                                <i class="fas fa-clock"></i>

                                                <?= dashboardEscape(
                                                    dashboardFormatTime(
                                                        $appointment['appointment_time']
                                                    )
                                                ) ?>
                                            </span>

                                        </div>

                                    </div>

                                    <span class="dashboard-status <?= dashboardStatusClass(
                                        $appointment['status']
                                    ) ?>">
                                        <?= dashboardEscape(
                                            dashboardStatusLabel(
                                                $appointment['status']
                                            )
                                        ) ?>
                                    </span>

                                </div>

                            <?php endforeach; ?>

                        </div>

                    <?php else: ?>

                        <div class="dashboard-empty">

                            <div class="dashboard-empty-icon">
                                <i class="fas fa-calendar"></i>
                            </div>

                            <h4>No Appointment Records</h4>

                            <p>
                                Your appointment activities will appear here.
                            </p>

                        </div>

                    <?php endif; ?>

                </div>
            </div>

        </div>

        <!-- QUICK ACCESS -->
        <div class="dashboard-panel" style="margin-bottom:25px;">

            <div class="dashboard-panel-header">
                <h3>
                    <i class="fas fa-th-large"
                       style="color:#198754;margin-right:8px;"></i>
                    Quick Access
                </h3>
            </div>

            <div class="dashboard-panel-body">

                <div class="dashboard-quick-access">

                    <a href="appointments.php"
                       class="dashboard-quick-card">

                        <div class="dashboard-quick-icon">
                            <i class="fas fa-calendar-plus"></i>
                        </div>

                        <h4>Appointments</h4>

                        <p>
                            Request and manage your counseling appointments.
                        </p>

                    </a>

                    <a href="counseling_history.php"
                       class="dashboard-quick-card">

                        <div class="dashboard-quick-icon">
                            <i class="fas fa-history"></i>
                        </div>

                        <h4>Counseling History</h4>

                        <p>
                            Review accessible records of your counseling sessions.
                        </p>

                    </a>

                    <a href="guidance_resources.php"
                       class="dashboard-quick-card">

                        <div class="dashboard-quick-icon">
                            <i class="fas fa-book-open"></i>
                        </div>

                        <h4>Guidance Resources</h4>

                        <p>
                            Explore educational and wellness resources.
                        </p>

                    </a>

                    <a href="feedback.php"
                       class="dashboard-quick-card">

                        <div class="dashboard-quick-icon">
                            <i class="fas fa-comment-dots"></i>
                        </div>

                        <h4>Feedback</h4>

                        <p>
                            Share your feedback after completed appointments.
                        </p>

                    </a>

                </div>

            </div>
        </div>

        <!-- NOTIFICATIONS -->
        <div class="dashboard-panel">

            <div class="dashboard-panel-header">

                <h3>
                    <i class="fas fa-bell"
                       style="color:#198754;margin-right:8px;"></i>
                    Recent Notifications
                </h3>

                <a href="notifications.php"
                   class="dashboard-panel-link">
                    View All Notifications
                </a>

            </div>

            <div class="dashboard-panel-body">

                <?php if (!empty($recentNotifications)): ?>

                    <?php foreach ($recentNotifications as $notification): ?>

                        <div class="dashboard-notification-item">

                            <div class="dashboard-notification-icon">
                                <i class="fas fa-bell"></i>
                            </div>

                            <div class="dashboard-notification-content"
                                 style="flex:1;">

                                <h4>
                                    <?= dashboardEscape(
                                        $notification['notification_title']
                                    ) ?>
                                </h4>

                                <p>
                                    <?= dashboardEscape(
                                        $notification['notification_message']
                                    ) ?>
                                </p>

                                <div class="dashboard-notification-time">
                                    <?= dashboardEscape(
                                        date(
                                            'M d, Y h:i A',
                                            strtotime(
                                                $notification['created_at']
                                            )
                                        )
                                    ) ?>
                                </div>

                            </div>

                            <?php if ((int)$notification['is_read'] === 0): ?>
                                <div class="notification-unread-dot"></div>
                            <?php endif; ?>

                        </div>

                    <?php endforeach; ?>

                <?php else: ?>

                    <div class="dashboard-empty">

                        <div class="dashboard-empty-icon">
                            <i class="fas fa-bell-slash"></i>
                        </div>

                        <h4>No Notifications Yet</h4>

                        <p>
                            Your system notifications will appear here.
                        </p>

                    </div>

                <?php endif; ?>

            </div>
        </div>

    </div>
</div>

<?php include __DIR__ . '/../includes/footer.php'; ?>
