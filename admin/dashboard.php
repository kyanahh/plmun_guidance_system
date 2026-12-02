
<?php

require_once __DIR__ . '/../includes/auth.php';

requireRole('administrator');

// Establish the actual database connection
require_once __DIR__ . '/../config/database.php';

$pageTitle = "Dashboard";
$activePage = "dashboard";

/*
|--------------------------------------------------------------------------
| DASHBOARD DATA
|--------------------------------------------------------------------------
*/

$totalStudents = 0;
$pendingAppointments = 0;
$activeCases = 0;
$scheduledFollowups = 0;

$recentAppointments = [];

/*
|--------------------------------------------------------------------------
| DATABASE COUNT HELPER
|--------------------------------------------------------------------------
*/

function adminDashboardCount(mysqli $conn, string $sql): int
{
    try {
        $result = $conn->query($sql);
        $row = $result->fetch_assoc();

        return (int) ($row['total'] ?? 0);

    } catch (Throwable $e) {
        error_log('Admin dashboard count error: ' . $e->getMessage());
        return 0;
    }
}

/*
|--------------------------------------------------------------------------
| REGISTERED STUDENTS
|--------------------------------------------------------------------------
*/

$totalStudents = adminDashboardCount(
    $conn,
    "SELECT COUNT(*) AS total
     FROM student_profiles"
);

/*
|--------------------------------------------------------------------------
| PENDING APPOINTMENTS
|--------------------------------------------------------------------------
*/

$pendingAppointments = adminDashboardCount(
    $conn,
    "SELECT COUNT(*) AS total
     FROM appointments
     WHERE status = 'pending'"
);

/*
|--------------------------------------------------------------------------
| ACTIVE CASES
|--------------------------------------------------------------------------
*/

$activeCases = adminDashboardCount(
    $conn,
    "SELECT COUNT(*) AS total
     FROM cases
     WHERE case_status IN ('open', 'ongoing')"
);

/*
|--------------------------------------------------------------------------
| SCHEDULED FOLLOW-UPS
|--------------------------------------------------------------------------
*/

$scheduledFollowups = adminDashboardCount(
    $conn,
    "SELECT COUNT(*) AS total
     FROM case_followups
     WHERE followup_status = 'scheduled'"
);

/*
|--------------------------------------------------------------------------
| RECENT APPOINTMENTS
|--------------------------------------------------------------------------
*/

try {

    $sql = "
        SELECT
            a.appointment_id,
            a.appointment_date,
            a.appointment_time,
            a.status,
            sp.student_number,
            sp.first_name,
            sp.middle_name,
            sp.last_name,
            sp.suffix

        FROM appointments a

        INNER JOIN student_profiles sp
            ON a.student_id = sp.student_id

        ORDER BY
            a.created_at DESC,
            a.appointment_id DESC

        LIMIT 5
    ";

    $result = $conn->query($sql);

    while ($row = $result->fetch_assoc()) {
        $recentAppointments[] = $row;
    }

} catch (Throwable $e) {

    error_log(
        'Admin dashboard appointments error: ' . $e->getMessage()
    );

}

/*
|--------------------------------------------------------------------------
| FORMAT STUDENT NAME
|--------------------------------------------------------------------------
*/

function adminDashboardStudentName(array $student): string
{
    $parts = [];

    if (!empty($student['first_name'])) {
        $parts[] = $student['first_name'];
    }

    if (!empty($student['middle_name'])) {
        $parts[] = $student['middle_name'];
    }

    if (!empty($student['last_name'])) {
        $parts[] = $student['last_name'];
    }

    $name = implode(' ', $parts);

    if (!empty($student['suffix'])) {
        $name .= ' ' . $student['suffix'];
    }

    return trim($name);
}

/*
|--------------------------------------------------------------------------
| APPOINTMENT STATUS BADGE
|--------------------------------------------------------------------------
*/

function adminDashboardStatusClass(string $status): string
{
    switch (strtolower($status)) {

        case 'approved':
            return 'bg-success';

        case 'completed':
            return 'bg-primary';

        case 'pending':
            return 'bg-warning text-dark';

        case 'rejected':
        case 'cancelled':
        case 'missed':
            return 'bg-danger';

        case 'rescheduled':
            return 'bg-info text-dark';

        default:
            return 'bg-secondary';
    }
}

/*
|--------------------------------------------------------------------------
| PAGE LAYOUT
|--------------------------------------------------------------------------
*/

require_once __DIR__ . '/../includes/header.php';
require_once __DIR__ . '/../includes/sidebar.php';

?>

<div class="main-wrapper">

    <?php require_once __DIR__ . '/../includes/navbar.php'; ?>

    <main class="page-content">

        <!-- PAGE HEADER -->
        <div class="mb-4">

            <h1 class="page-title">
                Dashboard
            </h1>

            <p class="page-subtitle">
                Overview of the Guidance and Counseling Office activities.
            </p>

        </div>

        <!-- SUMMARY CARDS -->
        <div class="row g-4 mb-4">

            <!-- REGISTERED STUDENTS -->
            <div class="col-12 col-sm-6 col-xl-3">

                <div class="dashboard-card">

                    <div class="d-flex justify-content-between align-items-center mb-3">

                        <div class="dashboard-card-icon">
                            <i class="bi bi-people"></i>
                        </div>

                    </div>

                    <div class="dashboard-card-label">
                        Registered Students
                    </div>

                    <div class="dashboard-card-value">
                        <?= number_format($totalStudents); ?>
                    </div>

                    <small class="text-muted">
                        Student profiles
                    </small>

                </div>

            </div>

            <!-- PENDING APPOINTMENTS -->
            <div class="col-12 col-sm-6 col-xl-3">

                <div class="dashboard-card">

                    <div class="d-flex justify-content-between align-items-center mb-3">

                        <div class="dashboard-card-icon">
                            <i class="bi bi-calendar-check"></i>
                        </div>

                    </div>

                    <div class="dashboard-card-label">
                        Pending Appointments
                    </div>

                    <div class="dashboard-card-value">
                        <?= number_format($pendingAppointments); ?>
                    </div>

                    <small class="text-muted">
                        Awaiting approval
                    </small>

                </div>

            </div>

            <!-- ACTIVE CASES -->
            <div class="col-12 col-sm-6 col-xl-3">

                <div class="dashboard-card">

                    <div class="d-flex justify-content-between align-items-center mb-3">

                        <div class="dashboard-card-icon">
                            <i class="bi bi-clipboard2-pulse"></i>
                        </div>

                    </div>

                    <div class="dashboard-card-label">
                        Active Cases
                    </div>

                    <div class="dashboard-card-value">
                        <?= number_format($activeCases); ?>
                    </div>

                    <small class="text-muted">
                        Open and ongoing cases
                    </small>

                </div>

            </div>

            <!-- SCHEDULED FOLLOW-UPS -->
            <div class="col-12 col-sm-6 col-xl-3">

                <div class="dashboard-card">

                    <div class="d-flex justify-content-between align-items-center mb-3">

                        <div class="dashboard-card-icon">
                            <i class="bi bi-arrow-repeat"></i>
                        </div>

                    </div>

                    <div class="dashboard-card-label">
                        Scheduled Follow-ups
                    </div>

                    <div class="dashboard-card-value">
                        <?= number_format($scheduledFollowups); ?>
                    </div>

                    <small class="text-muted">
                        Scheduled follow-up activities
                    </small>

                </div>

            </div>

        </div>

        <!-- MAIN CONTENT -->
        <div class="row g-4">

            <!-- RECENT APPOINTMENTS -->
            <div class="col-12 col-xl-8">

                <div class="content-card">

                    <div class="content-card-header">

                        <h5 class="content-card-title">
                            Recent Appointments
                        </h5>

                        <a href="appointments.php"
                           class="btn btn-outline-green btn-sm">

                            View All

                        </a>

                    </div>

                    <div class="table-container">

                        <table class="system-table">

                            <thead>

                                <tr>
                                    <th>Student</th>
                                    <th>Date</th>
                                    <th>Time</th>
                                    <th>Status</th>
                                </tr>

                            </thead>

                            <tbody>

                                <?php if (!empty($recentAppointments)): ?>

                                    <?php foreach ($recentAppointments as $appointment): ?>

                                        <tr>

                                            <td>

                                                <div class="fw-semibold">

                                                    <?= htmlspecialchars(
                                                        adminDashboardStudentName($appointment),
                                                        ENT_QUOTES,
                                                        'UTF-8'
                                                    ); ?>

                                                </div>

                                                <small class="text-muted">

                                                    <?= htmlspecialchars(
                                                        $appointment['student_number'],
                                                        ENT_QUOTES,
                                                        'UTF-8'
                                                    ); ?>

                                                </small>

                                            </td>

                                            <td>

                                                <?= date(
                                                    'M d, Y',
                                                    strtotime($appointment['appointment_date'])
                                                ); ?>

                                            </td>

                                            <td>

                                                <?= date(
                                                    'h:i A',
                                                    strtotime($appointment['appointment_time'])
                                                ); ?>

                                            </td>

                                            <td>

                                                <span class="badge <?= adminDashboardStatusClass($appointment['status']); ?>">

                                                    <?= htmlspecialchars(
                                                        ucfirst($appointment['status']),
                                                        ENT_QUOTES,
                                                        'UTF-8'
                                                    ); ?>

                                                </span>

                                            </td>

                                        </tr>

                                    <?php endforeach; ?>

                                <?php else: ?>

                                    <tr>

                                        <td colspan="4"
                                            class="text-center text-muted py-5">

                                            <i class="bi bi-calendar2-x fs-3 d-block mb-2"></i>

                                            No appointments available.

                                        </td>

                                    </tr>

                                <?php endif; ?>

                            </tbody>

                        </table>

                    </div>

                </div>

            </div>

            <!-- QUICK ACTIONS -->
            <div class="col-12 col-xl-4">

                <div class="content-card">

                    <div class="content-card-header">

                        <h5 class="content-card-title">
                            Quick Actions
                        </h5>

                    </div>

                    <div class="d-grid gap-3">

                        <a href="students.php"
                           class="btn btn-primary-green">

                            <i class="bi bi-person-plus me-2"></i>
                            Manage Student Profiles

                        </a>

                        <a href="appointments.php"
                           class="btn btn-outline-green">

                            <i class="bi bi-calendar-plus me-2"></i>
                            Manage Appointments

                        </a>

                        <a href="cases.php"
                           class="btn btn-outline-green">

                            <i class="bi bi-clipboard2-plus me-2"></i>
                            Manage Cases

                        </a>

                        <a href="reports.php"
                           class="btn btn-outline-green">

                            <i class="bi bi-file-earmark-bar-graph me-2"></i>
                            View Reports

                        </a>

                    </div>

                </div>

            </div>

        </div>

    </main>

    <?php require_once __DIR__ . '/../includes/footer.php'; ?>

</div>
