
<?php
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/auth.php';

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

requireLogin();
requireRole('counselor');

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
   HELPER FUNCTIONS
========================================================= */
if (!function_exists('counselorDashboardEscape')) {
    function counselorDashboardEscape($value) {
        return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
    }
}

if (!function_exists('counselorDashboardDate')) {
    function counselorDashboardDate($date) {
        if (!$date) {
            return 'N/A';
        }

        return date('F d, Y', strtotime($date));
    }
}

if (!function_exists('counselorDashboardTime')) {
    function counselorDashboardTime($time) {
        if (!$time) {
            return 'N/A';
        }

        return date('h:i A', strtotime($time));
    }
}

if (!function_exists('counselorDashboardStatusClass')) {
    function counselorDashboardStatusClass($status) {
        switch (strtolower((string)$status)) {
            case 'approved':
                return 'cd-status-approved';

            case 'completed':
                return 'cd-status-completed';

            case 'pending':
                return 'cd-status-pending';

            case 'rejected':
                return 'cd-status-rejected';

            case 'cancelled':
                return 'cd-status-cancelled';

            case 'rescheduled':
                return 'cd-status-rescheduled';

            case 'active':
                return 'cd-status-active';

            default:
                return 'cd-status-default';
        }
    }
}

/* =========================================================
   COUNSELOR INFORMATION
========================================================= */

$userId = (int) currentUserId();
$counselorName = currentUserName();
$counselorId = 0;

// Get the counselor's staff profile ID.
$stmt = $db->prepare("
    SELECT sp.staff_id
    FROM staff_profiles sp
    INNER JOIN users u
        ON u.user_id = sp.user_id
    WHERE sp.user_id = ?
      AND LOWER(u.role) = 'counselor'
    LIMIT 1
");

if (!$stmt) {
    die("Unable to retrieve counselor information.");
}

$stmt->bind_param("i", $userId);
$stmt->execute();

$counselorProfile = $stmt->get_result()->fetch_assoc();
$stmt->close();

if (!$counselorProfile) {
    die("Counselor profile not found. Please contact the administrator.");
}

$counselorId = (int) $counselorProfile['staff_id'];

/* =========================================================
   APPOINTMENT STATISTICS
========================================================= */
$totalAppointments = 0;
$pendingAppointments = 0;
$approvedAppointments = 0;
$completedAppointments = 0;
$todayAppointmentsCount = 0;

$stmt = $db->prepare("
    SELECT
        COUNT(*) AS total,
        SUM(status = 'pending') AS pending,
        SUM(status = 'approved') AS approved,
        SUM(status = 'completed') AS completed
    FROM appointments
    WHERE counselor_id = ?
");

$stmt->bind_param("i", $counselorId);
$stmt->execute();

$stats = $stmt->get_result()->fetch_assoc();

if ($stats) {
    $totalAppointments = (int)$stats['total'];
    $pendingAppointments = (int)$stats['pending'];
    $approvedAppointments = (int)$stats['approved'];
    $completedAppointments = (int)$stats['completed'];
}

$stmt->close();

/* =========================================================
   TODAY'S APPOINTMENTS
========================================================= */
$todayAppointments = [];

$stmt = $db->prepare("
    SELECT
        a.appointment_id,
        a.student_id,
        a.appointment_date,
        a.appointment_time,
        a.appointment_type,
        a.reason,
        a.status,
        sp.student_number,
        sp.first_name,
        sp.middle_name,
        sp.last_name,
        sp.suffix,
        sp.course,
        sp.year_level,
        sp.section
    FROM appointments a
    LEFT JOIN student_profiles sp
        ON a.student_id = sp.student_id
    WHERE a.counselor_id = ?
      AND a.appointment_date = CURDATE()
      AND a.status IN ('approved', 'pending', 'rescheduled')
    ORDER BY a.appointment_time ASC
");

$stmt->bind_param("i", $counselorId);
$stmt->execute();

$result = $stmt->get_result();

while ($row = $result->fetch_assoc()) {
    $todayAppointments[] = $row;
}

$todayAppointmentsCount = count($todayAppointments);

$stmt->close();

/* =========================================================
   UPCOMING APPOINTMENTS
========================================================= */
$upcomingAppointments = [];

$stmt = $db->prepare("
    SELECT
        a.appointment_id,
        a.student_id,
        a.appointment_date,
        a.appointment_time,
        a.appointment_type,
        a.status,
        sp.student_number,
        sp.first_name,
        sp.middle_name,
        sp.last_name,
        sp.suffix,
        sp.course,
        sp.year_level,
        sp.section
    FROM appointments a
    LEFT JOIN student_profiles sp
        ON a.student_id = sp.student_id
    WHERE a.counselor_id = ?
      AND a.status IN ('approved', 'rescheduled')
      AND (
          a.appointment_date > CURDATE()
          OR (
              a.appointment_date = CURDATE()
              AND a.appointment_time >= CURTIME()
          )
      )
    ORDER BY a.appointment_date ASC, a.appointment_time ASC
    LIMIT 5
");

$stmt->bind_param("i", $counselorId);
$stmt->execute();

$result = $stmt->get_result();

while ($row = $result->fetch_assoc()) {
    $upcomingAppointments[] = $row;
}

$stmt->close();

/* =========================================================
   RECENT APPOINTMENT ACTIVITY
========================================================= */
$recentAppointments = [];

$stmt = $db->prepare("
    SELECT
        a.appointment_id,
        a.appointment_date,
        a.appointment_time,
        a.appointment_type,
        a.status,
        a.created_at,
        sp.student_number,
        sp.first_name,
        sp.middle_name,
        sp.last_name,
        sp.suffix,
        sp.course,
        sp.year_level,
        sp.section
    FROM appointments a
    LEFT JOIN student_profiles sp
        ON a.student_id = sp.student_id
    WHERE a.counselor_id = ?
    ORDER BY a.created_at DESC
    LIMIT 5
");

$stmt->bind_param("i", $counselorId);
$stmt->execute();

$result = $stmt->get_result();

while ($row = $result->fetch_assoc()) {
    $recentAppointments[] = $row;
}

$stmt->close();

/* =========================================================
   ACTIVE CASE COUNT

   Uses the counselor's assigned cases.
========================================================= */
$activeCasesCount = 0;

try {
    $stmt = $db->prepare("
        SELECT COUNT(*) AS total
        FROM cases
        WHERE counselor_id = ?
    ");

    $stmt->bind_param("i", $counselorId);
    $stmt->execute();

    $caseStats = $stmt->get_result()->fetch_assoc();

    if ($caseStats) {
        $activeCasesCount = (int)$caseStats['total'];
    }

    $stmt->close();
} catch (Throwable $e) {
    $activeCasesCount = 0;
}

/* =========================================================
   UPCOMING FOLLOW-UPS

   Based on case_followups table.
========================================================= */
$upcomingFollowups = [];
$upcomingFollowupsCount = 0;

try {
    $stmt = $db->prepare("
        SELECT
            cf.followup_id,
            cf.case_id,
            cf.followup_date,
            cf.followup_method,
            cf.followup_notes,
            cf.followup_status,
            cf.next_followup_date,
            sp.student_number,
            sp.first_name,
            sp.middle_name,
            sp.last_name,
            sp.suffix
        FROM case_followups cf
        LEFT JOIN cases c
            ON cf.case_id = c.case_id
        LEFT JOIN student_profiles sp
            ON c.student_id = sp.student_id
        WHERE cf.counselor_id = ?
          AND cf.followup_date >= CURDATE()
          AND cf.followup_status NOT IN ('completed', 'cancelled')
        ORDER BY cf.followup_date ASC
        LIMIT 5
    ");

    $stmt->bind_param("i", $counselorId);
    $stmt->execute();

    $result = $stmt->get_result();

    while ($row = $result->fetch_assoc()) {
        $upcomingFollowups[] = $row;
    }

    $upcomingFollowupsCount = count($upcomingFollowups);

    $stmt->close();

} catch (Throwable $e) {
    $upcomingFollowups = [];
    $upcomingFollowupsCount = 0;
}

/* =========================================================
   GREETING
========================================================= */
$currentHour = (int)date('H');

if ($currentHour < 12) {
    $greeting = 'Good morning';
} elseif ($currentHour < 18) {
    $greeting = 'Good afternoon';
} else {
    $greeting = 'Good evening';
}

/* =========================================================
   STUDENT NAME FORMATTER
========================================================= */
function counselorDashboardStudentName($row) {
    $name = trim(
        ($row['first_name'] ?? '') . ' ' .
        ($row['middle_name'] ?? '') . ' ' .
        ($row['last_name'] ?? '') . ' ' .
        ($row['suffix'] ?? '')
    );

    return $name ?: 'Student';
}

?>

<?php include __DIR__ . '/../includes/header.php'; ?>
<?php include __DIR__ . '/../includes/sidebar.php'; ?>
<?php include __DIR__ . '/../includes/navbar.php'; ?>

<style>

/* =========================================================
   COUNSELOR DASHBOARD
========================================================= */

.counselor-dashboard {
    max-width: 1500px;
    margin: 0 auto;
    padding: 24px;
}

.counselor-dashboard .page-title {
    margin-bottom: 6px;
}

.counselor-dashboard .page-subtitle {
    color: #6b7280;
    margin-bottom: 25px;
}

/* WELCOME */

.cd-welcome {
    background: linear-gradient(135deg, #eaf5ee, #f6fbf8);
    border: 1px solid #dcece2;
    border-radius: 18px;
    padding: 28px;
    display: flex;
    justify-content: space-between;
    align-items: center;
    gap: 20px;
    margin-bottom: 25px;
}

.cd-welcome h2 {
    font-size: 26px;
    font-weight: 700;
    color: #234b36;
    margin-bottom: 8px;
}

.cd-welcome p {
    color: #5b7465;
    font-size: 14px;
    margin-bottom: 0;
}

.cd-welcome-icon {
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

/* STATISTICS */

.cd-stat-grid {
    display: grid;
    grid-template-columns: repeat(4, minmax(0, 1fr));
    gap: 18px;
    margin-bottom: 25px;
}

.cd-stat-card {
    background: #fff;
    border: 1px solid #e5e7eb;
    border-radius: 16px;
    padding: 22px;
    display: flex;
    align-items: center;
    gap: 16px;
    transition: .2s ease;
}

.cd-stat-card:hover {
    transform: translateY(-2px);
    box-shadow: 0 8px 20px rgba(0,0,0,.04);
}

.cd-stat-icon {
    width: 52px;
    height: 52px;
    border-radius: 14px;
    display: flex;
    align-items: center;
    justify-content: center;
    font-size: 20px;
    flex-shrink: 0;
}

.cd-total-icon {
    background: #e8f0fe;
    color: #3b82f6;
}

.cd-pending-icon {
    background: #fff7e6;
    color: #d97706;
}

.cd-approved-icon {
    background: #eaf5ee;
    color: #198754;
}

.cd-completed-icon {
    background: #f0eaff;
    color: #7c3aed;
}

.cd-stat-label {
    color: #6b7280;
    font-size: 13px;
    font-weight: 500;
    margin-bottom: 5px;
}

.cd-stat-number {
    font-size: 28px;
    font-weight: 700;
    color: #1f2937;
    line-height: 1.2;
}

/* MAIN GRID */

.cd-main-grid {
    display: grid;
    grid-template-columns: minmax(0, 1.3fr) minmax(0, 1fr);
    gap: 22px;
    margin-bottom: 25px;
}

.cd-panel {
    background: #fff;
    border: 1px solid #e5e7eb;
    border-radius: 16px;
    overflow: hidden;
}

.cd-panel-header {
    padding: 20px 22px;
    border-bottom: 1px solid #f0f1f3;
    display: flex;
    justify-content: space-between;
    align-items: center;
    gap: 12px;
}

.cd-panel-header h3 {
    font-size: 17px;
    font-weight: 700;
    color: #1f2937;
    margin: 0;
}

.cd-panel-body {
    padding: 22px;
}

.cd-panel-link {
    color: #198754;
    font-size: 13px;
    font-weight: 600;
    text-decoration: none;
}

.cd-panel-link:hover {
    color: #146c43;
}

.cd-panel-link:focus {
    outline: none;
}

/* TODAY'S APPOINTMENTS */

.cd-appointment-list {
    display: flex;
    flex-direction: column;
}

.cd-appointment-item {
    display: flex;
    justify-content: space-between;
    align-items: center;
    gap: 15px;
    padding: 16px 0;
    border-bottom: 1px solid #f0f1f3;
}

.cd-appointment-item:first-child {
    padding-top: 0;
}

.cd-appointment-item:last-child {
    border-bottom: none;
    padding-bottom: 0;
}

.cd-appointment-info {
    min-width: 0;
}

.cd-appointment-info h4 {
    font-size: 14px;
    font-weight: 600;
    color: #374151;
    margin-bottom: 6px;
}

.cd-appointment-info p {
    font-size: 12px;
    color: #6b7280;
    margin-bottom: 6px;
}

.cd-meta {
    display: flex;
    flex-wrap: wrap;
    gap: 12px;
    color: #9ca3af;
    font-size: 12px;
}

.cd-meta span {
    display: inline-flex;
    align-items: center;
    gap: 5px;
}

/* STATUS */

.cd-status {
    padding: 6px 11px;
    border-radius: 20px;
    font-size: 11px;
    font-weight: 600;
    white-space: nowrap;
}

.cd-status-approved {
    background: #eaf5ee;
    color: #198754;
}

.cd-status-completed {
    background: #f0eaff;
    color: #7c3aed;
}

.cd-status-pending {
    background: #fff7e6;
    color: #d97706;
}

.cd-status-rejected {
    background: #feecec;
    color: #dc2626;
}

.cd-status-cancelled {
    background: #f3f4f6;
    color: #6b7280;
}

.cd-status-rescheduled {
    background: #e8f0fe;
    color: #3b82f6;
}

.cd-status-active {
    background: #eaf5ee;
    color: #198754;
}

.cd-status-default {
    background: #f3f4f6;
    color: #6b7280;
}

/* STUDENT INFO */

.cd-student-number {
    color: #9ca3af;
    font-size: 12px;
}

/* EMPTY STATE */

.cd-empty {
    text-align: center;
    padding: 30px 15px;
}

.cd-empty-icon {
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

.cd-empty h4 {
    font-size: 15px;
    font-weight: 600;
    color: #374151;
    margin-bottom: 6px;
}

.cd-empty p {
    font-size: 13px;
    color: #9ca3af;
    margin-bottom: 15px;
}

/* QUICK STATS */

.cd-extra-grid {
    display: grid;
    grid-template-columns: repeat(2, minmax(0, 1fr));
    gap: 18px;
    margin-bottom: 25px;
}

.cd-extra-card {
    background: #fff;
    border: 1px solid #e5e7eb;
    border-radius: 16px;
    padding: 22px;
    display: flex;
    align-items: center;
    gap: 16px;
}

.cd-extra-icon {
    width: 52px;
    height: 52px;
    border-radius: 14px;
    display: flex;
    align-items: center;
    justify-content: center;
    background: #eaf5ee;
    color: #198754;
    font-size: 20px;
}

.cd-extra-label {
    font-size: 13px;
    color: #6b7280;
    margin-bottom: 5px;
}

.cd-extra-number {
    font-size: 25px;
    font-weight: 700;
    color: #1f2937;
}

/* FOLLOW UPS */

.cd-followup-item {
    padding: 16px 0;
    border-bottom: 1px solid #f0f1f3;
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 15px;
}

.cd-followup-item:first-child {
    padding-top: 0;
}

.cd-followup-item:last-child {
    border-bottom: none;
    padding-bottom: 0;
}

.cd-followup-info h4 {
    font-size: 14px;
    font-weight: 600;
    color: #374151;
    margin-bottom: 6px;
}

.cd-followup-info p {
    color: #9ca3af;
    font-size: 12px;
    margin-bottom: 0;
}

/* RESPONSIVE */

@media (max-width: 1100px) {
    .cd-stat-grid {
        grid-template-columns: repeat(2, minmax(0, 1fr));
    }
}

@media (max-width: 900px) {
    .cd-main-grid {
        grid-template-columns: 1fr;
    }
}

@media (max-width: 600px) {
    .counselor-dashboard {
        padding: 15px;
    }

    .cd-welcome {
        padding: 20px;
    }

    .cd-welcome h2 {
        font-size: 22px;
    }

    .cd-welcome-icon {
        width: 55px;
        height: 55px;
        font-size: 22px;
    }

    .cd-stat-grid {
        grid-template-columns: 1fr 1fr;
        gap: 12px;
    }

    .cd-stat-card {
        padding: 15px;
        gap: 10px;
    }

    .cd-stat-icon {
        width: 42px;
        height: 42px;
        font-size: 17px;
    }

    .cd-stat-number {
        font-size: 24px;
    }

    .cd-extra-grid {
        grid-template-columns: 1fr;
    }

    .cd-panel-header,
    .cd-panel-body {
        padding: 17px;
    }
}

</style>

<div class="main-wrapper">

    <div class="page-content counselor-dashboard">

        <!-- PAGE TITLE -->
        <div class="page-title">
            <h1>Counselor Dashboard</h1>
        </div>

        <div class="page-subtitle">
            Monitor your appointments, cases, and follow-up activities.
        </div>

        <!-- WELCOME -->
        <div class="cd-welcome">

            <div>
                <h2>
                    <?= counselorDashboardEscape($greeting) ?>,
                    <?= counselorDashboardEscape($counselorName) ?>!
                </h2>

                <p>
                    Here's an overview of your counseling activities
                    and student support responsibilities.
                </p>
            </div>

            <div class="cd-welcome-icon">
                <i class="fas fa-hand-holding-heart"></i>
            </div>

        </div>

        <!-- APPOINTMENT STATISTICS -->
        <div class="cd-stat-grid">

            <div class="cd-stat-card">

                <div class="cd-stat-icon cd-total-icon">
                    <i class="fas fa-calendar-alt"></i>
                </div>

                <div>
                    <div class="cd-stat-label">
                        Total Appointments
                    </div>

                    <div class="cd-stat-number">
                        <?= $totalAppointments ?>
                    </div>
                </div>

            </div>

            <div class="cd-stat-card">

                <div class="cd-stat-icon cd-pending-icon">
                    <i class="fas fa-hourglass-half"></i>
                </div>

                <div>
                    <div class="cd-stat-label">
                        Pending
                    </div>

                    <div class="cd-stat-number">
                        <?= $pendingAppointments ?>
                    </div>
                </div>

            </div>

            <div class="cd-stat-card">

                <div class="cd-stat-icon cd-approved-icon">
                    <i class="fas fa-calendar-check"></i>
                </div>

                <div>
                    <div class="cd-stat-label">
                        Approved
                    </div>

                    <div class="cd-stat-number">
                        <?= $approvedAppointments ?>
                    </div>
                </div>

            </div>

            <div class="cd-stat-card">

                <div class="cd-stat-icon cd-completed-icon">
                    <i class="fas fa-check-circle"></i>
                </div>

                <div>
                    <div class="cd-stat-label">
                        Completed
                    </div>

                    <div class="cd-stat-number">
                        <?= $completedAppointments ?>
                    </div>
                </div>

            </div>

        </div>

        <!-- CASE AND FOLLOW-UP COUNTS -->
        <div class="cd-extra-grid">

            <div class="cd-extra-card">

                <div class="cd-extra-icon">
                    <i class="fas fa-folder-open"></i>
                </div>

                <div>
                    <div class="cd-extra-label">
                        Assigned Cases
                    </div>

                    <div class="cd-extra-number">
                        <?= $activeCasesCount ?>
                    </div>
                </div>

            </div>

            <div class="cd-extra-card">

                <div class="cd-extra-icon">
                    <i class="fas fa-calendar-check"></i>
                </div>

                <div>
                    <div class="cd-extra-label">
                        Upcoming Follow-ups
                    </div>

                    <div class="cd-extra-number">
                        <?= $upcomingFollowupsCount ?>
                    </div>
                </div>

            </div>

        </div>

        <!-- TODAY + UPCOMING -->
        <div class="cd-main-grid">

            <!-- TODAY'S APPOINTMENTS -->
            <div class="cd-panel">

                <div class="cd-panel-header">

                    <h3>
                        <i class="fas fa-calendar-day"
                           style="color:#198754;margin-right:8px;"></i>
                        Today's Appointments
                    </h3>

                    <a href="appointments.php"
                       class="cd-panel-link">
                        View All
                    </a>

                </div>

                <div class="cd-panel-body">

                    <?php if (!empty($todayAppointments)): ?>

                        <div class="cd-appointment-list">

                            <?php foreach ($todayAppointments as $appointment): ?>

                                <div class="cd-appointment-item">

                                    <div class="cd-appointment-info">

                                        <h4>
                                            <?= counselorDashboardEscape(
                                                counselorDashboardStudentName(
                                                    $appointment
                                                )
                                            ) ?>
                                        </h4>

                                        <p>
                                            <?= counselorDashboardEscape(
                                                $appointment['student_number']
                                                ?? ''
                                            ) ?>

                                            <?php if (!empty($appointment['course'])): ?>
                                                &middot;
                                                <?= counselorDashboardEscape(
                                                    $appointment['course']
                                                ) ?>
                                            <?php endif; ?>

                                            <?php if (!empty($appointment['year_level'])): ?>
                                                &middot;
                                                <?= counselorDashboardEscape(
                                                    $appointment['year_level']
                                                ) ?>
                                            <?php endif; ?>
                                        </p>

                                        <div class="cd-meta">

                                            <span>
                                                <i class="fas fa-clock"></i>

                                                <?= counselorDashboardEscape(
                                                    counselorDashboardTime(
                                                        $appointment['appointment_time']
                                                    )
                                                ) ?>
                                            </span>

                                            <span>
                                                <i class="fas fa-clipboard"></i>

                                                <?= counselorDashboardEscape(
                                                    $appointment['appointment_type']
                                                    ?: 'Consultation'
                                                ) ?>
                                            </span>

                                        </div>

                                    </div>

                                    <span class="cd-status <?= counselorDashboardStatusClass(
                                        $appointment['status']
                                    ) ?>">
                                        <?= counselorDashboardEscape(
                                            ucfirst(
                                                $appointment['status']
                                            )
                                        ) ?>
                                    </span>

                                </div>

                            <?php endforeach; ?>

                        </div>

                    <?php else: ?>

                        <div class="cd-empty">

                            <div class="cd-empty-icon">
                                <i class="fas fa-calendar"></i>
                            </div>

                            <h4>No Appointments Today</h4>

                            <p>
                                You currently have no appointments scheduled for today.
                            </p>

                        </div>

                    <?php endif; ?>

                </div>

            </div>

            <!-- UPCOMING APPOINTMENTS -->
            <div class="cd-panel">

                <div class="cd-panel-header">

                    <h3>
                        <i class="fas fa-calendar-week"
                           style="color:#198754;margin-right:8px;"></i>
                        Upcoming Appointments
                    </h3>

                    <a href="appointments.php"
                       class="cd-panel-link">
                        View All
                    </a>

                </div>

                <div class="cd-panel-body">

                    <?php if (!empty($upcomingAppointments)): ?>

                        <div class="cd-appointment-list">

                            <?php foreach ($upcomingAppointments as $appointment): ?>

                                <div class="cd-appointment-item">

                                    <div class="cd-appointment-info">

                                        <h4>
                                            <?= counselorDashboardEscape(
                                                counselorDashboardStudentName(
                                                    $appointment
                                                )
                                            ) ?>
                                        </h4>

                                        <p>
                                            <?= counselorDashboardEscape(
                                                $appointment['student_number']
                                                ?? ''
                                            ) ?>
                                        </p>

                                        <div class="cd-meta">

                                            <span>
                                                <i class="fas fa-calendar"></i>

                                                <?= counselorDashboardEscape(
                                                    counselorDashboardDate(
                                                        $appointment['appointment_date']
                                                    )
                                                ) ?>
                                            </span>

                                            <span>
                                                <i class="fas fa-clock"></i>

                                                <?= counselorDashboardEscape(
                                                    counselorDashboardTime(
                                                        $appointment['appointment_time']
                                                    )
                                                ) ?>
                                            </span>

                                        </div>

                                    </div>

                                    <span class="cd-status <?= counselorDashboardStatusClass(
                                        $appointment['status']
                                    ) ?>">
                                        <?= counselorDashboardEscape(
                                            ucfirst(
                                                $appointment['status']
                                            )
                                        ) ?>
                                    </span>

                                </div>

                            <?php endforeach; ?>

                        </div>

                    <?php else: ?>

                        <div class="cd-empty">

                            <div class="cd-empty-icon">
                                <i class="fas fa-calendar-alt"></i>
                            </div>

                            <h4>No Upcoming Appointments</h4>

                            <p>
                                Your upcoming appointments will appear here.
                            </p>

                        </div>

                    <?php endif; ?>

                </div>

            </div>

        </div>

        <!-- RECENT APPOINTMENT ACTIVITY -->
        <div class="cd-panel" style="margin-bottom:25px;">

            <div class="cd-panel-header">

                <h3>
                    <i class="fas fa-history"
                       style="color:#198754;margin-right:8px;"></i>
                    Recent Appointment Activity
                </h3>

                <a href="appointments.php"
                   class="cd-panel-link">
                    View All
                </a>

            </div>

            <div class="cd-panel-body">

                <?php if (!empty($recentAppointments)): ?>

                    <div class="cd-appointment-list">

                        <?php foreach ($recentAppointments as $appointment): ?>

                            <div class="cd-appointment-item">

                                <div class="cd-appointment-info">

                                    <h4>
                                        <?= counselorDashboardEscape(
                                            counselorDashboardStudentName(
                                                $appointment
                                            )
                                        ) ?>
                                    </h4>

                                    <p>
                                        <?= counselorDashboardEscape(
                                            $appointment['student_number']
                                            ?? ''
                                        ) ?>

                                        <?php if (!empty($appointment['course'])): ?>
                                            &middot;
                                            <?= counselorDashboardEscape(
                                                $appointment['course']
                                            ) ?>
                                        <?php endif; ?>
                                    </p>

                                    <div class="cd-meta">

                                        <span>
                                            <i class="fas fa-calendar"></i>

                                            <?= counselorDashboardEscape(
                                                counselorDashboardDate(
                                                    $appointment['appointment_date']
                                                )
                                            ) ?>
                                        </span>

                                        <span>
                                            <i class="fas fa-clock"></i>

                                            <?= counselorDashboardEscape(
                                                counselorDashboardTime(
                                                    $appointment['appointment_time']
                                                )
                                            ) ?>
                                        </span>

                                        <span>
                                            <i class="fas fa-clipboard"></i>

                                            <?= counselorDashboardEscape(
                                                $appointment['appointment_type']
                                                ?: 'Consultation'
                                            ) ?>
                                        </span>

                                    </div>

                                </div>

                                <span class="cd-status <?= counselorDashboardStatusClass(
                                    $appointment['status']
                                ) ?>">
                                    <?= counselorDashboardEscape(
                                        ucfirst(
                                            $appointment['status']
                                        )
                                    ) ?>
                                </span>

                            </div>

                        <?php endforeach; ?>

                    </div>

                <?php else: ?>

                    <div class="cd-empty">

                        <div class="cd-empty-icon">
                            <i class="fas fa-history"></i>
                        </div>

                        <h4>No Recent Activity</h4>

                        <p>
                            Your appointment activity will appear here.
                        </p>

                    </div>

                <?php endif; ?>

            </div>

        </div>

        <!-- FOLLOW-UPS -->
        <div class="cd-panel" style="margin-bottom:25px;">

            <div class="cd-panel-header">

                <h3>
                    <i class="fas fa-calendar-check"
                       style="color:#198754;margin-right:8px;"></i>
                    Upcoming Follow-ups
                </h3>

                <a href="followups.php"
                   class="cd-panel-link">
                    Manage Follow-ups
                </a>

            </div>

            <div class="cd-panel-body">

                <?php if (!empty($upcomingFollowups)): ?>

                    <?php foreach ($upcomingFollowups as $followup): ?>

                        <div class="cd-followup-item">

                            <div class="cd-followup-info">

                                <h4>
                                    <?= counselorDashboardEscape(
                                        counselorDashboardStudentName(
                                            $followup
                                        )
                                    ) ?>
                                </h4>

                                <p>
                                    <?= counselorDashboardEscape(
                                        $followup['student_number']
                                        ?? ''
                                    ) ?>

                                    &middot;

                                    <?= counselorDashboardEscape(
                                        $followup['followup_method']
                                        ?: 'Follow-up'
                                    ) ?>
                                </p>

                                <p style="margin-top:6px;">
                                    <i class="fas fa-calendar"
                                       style="margin-right:5px;"></i>

                                    <?= counselorDashboardEscape(
                                        counselorDashboardDate(
                                            $followup['followup_date']
                                        )
                                    ) ?>
                                </p>

                            </div>

                            <span class="cd-status cd-status-pending">
                                <?= counselorDashboardEscape(
                                    ucfirst(
                                        str_replace(
                                            '_',
                                            ' ',
                                            $followup['followup_status']
                                        )
                                    )
                                ) ?>
                            </span>

                        </div>

                    <?php endforeach; ?>

                <?php else: ?>

                    <div class="cd-empty">

                        <div class="cd-empty-icon">
                            <i class="fas fa-calendar-check"></i>
                        </div>

                        <h4>No Upcoming Follow-ups</h4>

                        <p>
                            Scheduled follow-up activities will appear here.
                        </p>

                    </div>

                <?php endif; ?>

            </div>

        </div>

        <!-- QUICK ACCESS -->
        <div class="cd-panel">

            <div class="cd-panel-header">

                <h3>
                    <i class="fas fa-th-large"
                       style="color:#198754;margin-right:8px;"></i>
                    Quick Access
                </h3>

            </div>

            <div class="cd-panel-body">

                <div style="
                    display:grid;
                    grid-template-columns:repeat(auto-fit,minmax(180px,1fr));
                    gap:15px;
                ">

                    <a href="appointments.php"
                       style="
                        text-decoration:none;
                        border:1px solid #e5e7eb;
                        border-radius:14px;
                        padding:20px;
                        color:#374151;
                       ">

                        <div style="
                            width:45px;
                            height:45px;
                            border-radius:13px;
                            background:#eaf5ee;
                            color:#198754;
                            display:flex;
                            align-items:center;
                            justify-content:center;
                            margin-bottom:14px;
                            font-size:18px;
                        ">
                            <i class="fas fa-calendar-alt"></i>
                        </div>

                        <h4 style="
                            font-size:14px;
                            font-weight:700;
                            margin-bottom:6px;
                        ">
                            Appointments
                        </h4>

                        <p style="
                            font-size:12px;
                            color:#9ca3af;
                            margin:0;
                        ">
                            Manage student appointment schedules.
                        </p>

                    </a>

                    <a href="counseling_records.php"
                       style="
                        text-decoration:none;
                        border:1px solid #e5e7eb;
                        border-radius:14px;
                        padding:20px;
                        color:#374151;
                       ">

                        <div style="
                            width:45px;
                            height:45px;
                            border-radius:13px;
                            background:#eaf5ee;
                            color:#198754;
                            display:flex;
                            align-items:center;
                            justify-content:center;
                            margin-bottom:14px;
                            font-size:18px;
                        ">
                            <i class="fas fa-clipboard-list"></i>
                        </div>

                        <h4 style="
                            font-size:14px;
                            font-weight:700;
                            margin-bottom:6px;
                        ">
                            Counseling Records
                        </h4>

                        <p style="
                            font-size:12px;
                            color:#9ca3af;
                            margin:0;
                        ">
                            Document counseling sessions.
                        </p>

                    </a>

                    <a href="cases.php"
                       style="
                        text-decoration:none;
                        border:1px solid #e5e7eb;
                        border-radius:14px;
                        padding:20px;
                        color:#374151;
                       ">

                        <div style="
                            width:45px;
                            height:45px;
                            border-radius:13px;
                            background:#eaf5ee;
                            color:#198754;
                            display:flex;
                            align-items:center;
                            justify-content:center;
                            margin-bottom:14px;
                            font-size:18px;
                        ">
                            <i class="fas fa-folder-open"></i>
                        </div>

                        <h4 style="
                            font-size:14px;
                            font-weight:700;
                            margin-bottom:6px;
                        ">
                            Case Management
                        </h4>

                        <p style="
                            font-size:12px;
                            color:#9ca3af;
                            margin:0;
                        ">
                            Monitor assigned student cases.
                        </p>

                    </a>

                    <a href="followups.php"
                       style="
                        text-decoration:none;
                        border:1px solid #e5e7eb;
                        border-radius:14px;
                        padding:20px;
                        color:#374151;
                       ">

                        <div style="
                            width:45px;
                            height:45px;
                            border-radius:13px;
                            background:#eaf5ee;
                            color:#198754;
                            display:flex;
                            align-items:center;
                            justify-content:center;
                            margin-bottom:14px;
                            font-size:18px;
                        ">
                            <i class="fas fa-calendar-check"></i>
                        </div>

                        <h4 style="
                            font-size:14px;
                            font-weight:700;
                            margin-bottom:6px;
                        ">
                            Follow-ups
                        </h4>

                        <p style="
                            font-size:12px;
                            color:#9ca3af;
                            margin:0;
                        ">
                            Track follow-up schedules.
                        </p>

                    </a>

                </div>

            </div>

        </div>

    </div>

</div>

<?php include __DIR__ . '/../includes/footer.php'; ?>
