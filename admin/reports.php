
<?php
// ============================================================
// ADMIN REPORTS AND ANALYTICS
// File: admin/reports.php
// Database-driven reports for the Guidance and Counseling
// Management System.
// ============================================================

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/auth.php';

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

$activePage = 'reports';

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
// HELPERS
// ------------------------------------------------------------
function adminReportEscape($value): string
{
    return htmlspecialchars(
        (string)($value ?? ''),
        ENT_QUOTES,
        'UTF-8'
    );
}

function adminReportQuery(
    mysqli $db,
    string $sql,
    string $startDate,
    string $endDate
): array {

    $stmt = $db->prepare($sql);

    if (!$stmt) {
        return [];
    }

    $stmt->bind_param(
        'ss',
        $startDate,
        $endDate
    );

    if (!$stmt->execute()) {
        $stmt->close();
        return [];
    }

    $result = $stmt->get_result();

    $rows = [];

    if ($result) {
        while ($row = $result->fetch_assoc()) {
            $rows[] = $row;
        }
    }

    $stmt->close();

    return $rows;
}

function adminReportScalar(
    mysqli $db,
    string $sql,
    string $startDate,
    string $endDate
): int {

    $rows = adminReportQuery(
        $db,
        $sql,
        $startDate,
        $endDate
    );

    return (int)($rows[0]['total'] ?? 0);
}

function adminReportDateValid(string $date): bool
{
    $parsed = DateTime::createFromFormat('!Y-m-d', $date);

    return $parsed !== false &&
        $parsed->format('Y-m-d') === $date;
}

function adminReportPercent(int $part, int $total): float
{
    return $total > 0
        ? round(($part / $total) * 100, 1)
        : 0;
}

// ------------------------------------------------------------
// DATE FILTERS
// ------------------------------------------------------------
$today = date('Y-m-d');

$defaultStart = date('Y-m-01');

$startDate = $_GET['start_date'] ?? $defaultStart;
$endDate = $_GET['end_date'] ?? $today;

$filterError = '';

if (
    !is_string($startDate) ||
    !adminReportDateValid($startDate)
) {
    $startDate = $defaultStart;
    $filterError = 'Invalid start date. Default dates were applied.';
}

if (
    !is_string($endDate) ||
    !adminReportDateValid($endDate)
) {
    $endDate = $today;
    $filterError = 'Invalid end date. Default dates were applied.';
}

if ($startDate > $endDate) {
    $startDate = $defaultStart;
    $endDate = $today;
    $filterError = 'Start date cannot be later than end date.';
}

// Inclusive date filtering for DATETIME columns.
$startDateTime = $startDate . ' 00:00:00';
$endDateTime = $endDate . ' 23:59:59';

// ------------------------------------------------------------
// APPOINTMENT ANALYTICS
// ------------------------------------------------------------
$appointmentTotal = adminReportScalar(
    $db,
    "SELECT COUNT(*) AS total
     FROM appointments
     WHERE appointment_date BETWEEN ? AND ?",
    $startDate,
    $endDate
);

$appointmentStatuses = adminReportQuery(
    $db,
    "SELECT status AS label, COUNT(*) AS total
     FROM appointments
     WHERE appointment_date BETWEEN ? AND ?
     GROUP BY status
     ORDER BY total DESC",
    $startDate,
    $endDate
);

$appointmentStatusMap = [];

foreach ($appointmentStatuses as $row) {
    $appointmentStatusMap[$row['label']] = (int)$row['total'];
}

$appointmentPending = $appointmentStatusMap['pending'] ?? 0;
$appointmentApproved = $appointmentStatusMap['approved'] ?? 0;
$appointmentCompleted = $appointmentStatusMap['completed'] ?? 0;
$appointmentRejected = $appointmentStatusMap['rejected'] ?? 0;
$appointmentCancelled = $appointmentStatusMap['cancelled'] ?? 0;
$appointmentMissed = $appointmentStatusMap['missed'] ?? 0;
$appointmentRescheduled = $appointmentStatusMap['rescheduled'] ?? 0;

$appointmentTypes = adminReportQuery(
    $db,
    "SELECT
        COALESCE(NULLIF(appointment_type, ''), 'Unspecified') AS label,
        COUNT(*) AS total
     FROM appointments
     WHERE appointment_date BETWEEN ? AND ?
     GROUP BY appointment_type
     ORDER BY total DESC",
    $startDate,
    $endDate
);

// ------------------------------------------------------------
// MONTHLY APPOINTMENT TREND
// ------------------------------------------------------------
$monthlyAppointments = adminReportQuery(
    $db,
    "SELECT
        DATE_FORMAT(appointment_date, '%Y-%m') AS month_key,
        DATE_FORMAT(appointment_date, '%b %Y') AS month_label,
        COUNT(*) AS total
     FROM appointments
     WHERE appointment_date BETWEEN ? AND ?
     GROUP BY DATE_FORMAT(appointment_date, '%Y-%m'),
              DATE_FORMAT(appointment_date, '%b %Y')
     ORDER BY month_key ASC",
    $startDate,
    $endDate
);

// ------------------------------------------------------------
// STUDENT CONCERN / CASE ANALYTICS
// ------------------------------------------------------------
$caseTotal = adminReportScalar(
    $db,
    "SELECT COUNT(*) AS total
     FROM cases
     WHERE date_opened BETWEEN ? AND ?",
    $startDate,
    $endDate
);

$caseStatuses = adminReportQuery(
    $db,
    "SELECT
        case_status AS label,
        COUNT(*) AS total
     FROM cases
     WHERE date_opened BETWEEN ? AND ?
     GROUP BY case_status
     ORDER BY total DESC",
    $startDate,
    $endDate
);

$casePriorities = adminReportQuery(
    $db,
    "SELECT
        case_priority AS label,
        COUNT(*) AS total
     FROM cases
     WHERE date_opened BETWEEN ? AND ?
     GROUP BY case_priority
     ORDER BY FIELD(
        case_priority,
        'urgent',
        'high',
        'medium',
        'low'
     )",
    $startDate,
    $endDate
);

$caseCategories = adminReportQuery(
    $db,
    "SELECT
        COALESCE(NULLIF(case_category, ''), 'Uncategorized') AS label,
        COUNT(*) AS total
     FROM cases
     WHERE date_opened BETWEEN ? AND ?
     GROUP BY case_category
     ORDER BY total DESC
     LIMIT 10",
    $startDate,
    $endDate
);

$caseStatusMap = [];

foreach ($caseStatuses as $row) {
    $caseStatusMap[$row['label']] = (int)$row['total'];
}

$caseOpen = $caseStatusMap['open'] ?? 0;
$caseOngoing = $caseStatusMap['ongoing'] ?? 0;
$caseOnHold = $caseStatusMap['on_hold'] ?? 0;
$caseClosed = $caseStatusMap['closed'] ?? 0;

// ------------------------------------------------------------
// COUNSELING SESSION ANALYTICS
// ------------------------------------------------------------
$sessionTotal = adminReportScalar(
    $db,
    "SELECT COUNT(*) AS total
     FROM counseling_records
     WHERE session_date BETWEEN ? AND ?",
    $startDateTime,
    $endDateTime
);

$sessionTypes = adminReportQuery(
    $db,
    "SELECT
        COALESCE(NULLIF(session_type, ''), 'Unspecified') AS label,
        COUNT(*) AS total
     FROM counseling_records
     WHERE session_date BETWEEN ? AND ?
     GROUP BY session_type
     ORDER BY total DESC",
    $startDateTime,
    $endDateTime
);

$monthlySessions = adminReportQuery(
    $db,
    "SELECT
        DATE_FORMAT(session_date, '%Y-%m') AS month_key,
        DATE_FORMAT(session_date, '%b %Y') AS month_label,
        COUNT(*) AS total
     FROM counseling_records
     WHERE session_date BETWEEN ? AND ?
     GROUP BY DATE_FORMAT(session_date, '%Y-%m'),
              DATE_FORMAT(session_date, '%b %Y')
     ORDER BY month_key ASC",
    $startDateTime,
    $endDateTime
);

// ------------------------------------------------------------
// FOLLOW-UP ANALYTICS
// ------------------------------------------------------------
$followupTotal = adminReportScalar(
    $db,
    "SELECT COUNT(*) AS total
     FROM case_followups
     WHERE followup_date BETWEEN ? AND ?",
    $startDateTime,
    $endDateTime
);

$followupStatuses = adminReportQuery(
    $db,
    "SELECT
        followup_status AS label,
        COUNT(*) AS total
     FROM case_followups
     WHERE followup_date BETWEEN ? AND ?
     GROUP BY followup_status
     ORDER BY total DESC",
    $startDateTime,
    $endDateTime
);

$followupStatusMap = [];

foreach ($followupStatuses as $row) {
    $followupStatusMap[$row['label']] = (int)$row['total'];
}

$followupScheduled = $followupStatusMap['scheduled'] ?? 0;
$followupCompleted = $followupStatusMap['completed'] ?? 0;
$followupMissed = $followupStatusMap['missed'] ?? 0;
$followupCancelled = $followupStatusMap['cancelled'] ?? 0;

// ------------------------------------------------------------
// GUIDANCE RESOURCE ANALYTICS
// ------------------------------------------------------------
$resourceTotal = adminReportScalar(
    $db,
    "SELECT COUNT(*) AS total
     FROM guidance_resources
     WHERE created_at BETWEEN ? AND ?",
    $startDateTime,
    $endDateTime
);

$publishedResources = adminReportScalar(
    $db,
    "SELECT COUNT(*) AS total
     FROM guidance_resources
     WHERE created_at BETWEEN ? AND ?
       AND status = 'published'",
    $startDateTime,
    $endDateTime
);

$unpublishedResources = adminReportScalar(
    $db,
    "SELECT COUNT(*) AS total
     FROM guidance_resources
     WHERE created_at BETWEEN ? AND ?
       AND status = 'unpublished'",
    $startDateTime,
    $endDateTime
);

$resourceCategories = adminReportQuery(
    $db,
    "SELECT
        category AS label,
        COUNT(*) AS total
     FROM guidance_resources
     WHERE created_at BETWEEN ? AND ?
     GROUP BY category
     ORDER BY total DESC
     LIMIT 10",
    $startDateTime,
    $endDateTime
);

// ------------------------------------------------------------
// STUDENT FEEDBACK ANALYTICS
// ------------------------------------------------------------
$feedbackTotal = adminReportScalar(
    $db,
    "SELECT COUNT(*) AS total
     FROM appointment_feedback
     WHERE submitted_at BETWEEN ? AND ?",
    $startDateTime,
    $endDateTime
);

$feedbackAverage = adminReportQuery(
    $db,
    "SELECT
        ROUND(AVG(rating), 2) AS average_rating
     FROM appointment_feedback
     WHERE submitted_at BETWEEN ? AND ?",
    $startDateTime,
    $endDateTime
);

$averageRating = (float)(
    $feedbackAverage[0]['average_rating'] ?? 0
);

$feedbackRatings = adminReportQuery(
    $db,
    "SELECT
        rating AS label,
        COUNT(*) AS total
     FROM appointment_feedback
     WHERE submitted_at BETWEEN ? AND ?
     GROUP BY rating
     ORDER BY rating DESC",
    $startDate,
    $endDate
);

// ------------------------------------------------------------
// ACTIVITY LOG ANALYTICS
// ------------------------------------------------------------
$activityTotal = adminReportScalar(
    $db,
    "SELECT COUNT(*) AS total
     FROM activity_logs
     WHERE created_at BETWEEN ? AND ?",
    $startDateTime,
    $endDateTime
);

$activityModules = adminReportQuery(
    $db,
    "SELECT
        module AS label,
        COUNT(*) AS total
     FROM activity_logs
     WHERE created_at BETWEEN ? AND ?
     GROUP BY module
     ORDER BY total DESC
     LIMIT 10",
    $startDateTime,
    $endDateTime
);

// ------------------------------------------------------------
// EXPORT CSV
// Aggregated report only; no student-identifying information.
// ------------------------------------------------------------
if (isset($_GET['export']) && $_GET['export'] === 'csv') {

    $filename = 'guidance_analytics_' .
        $startDate . '_to_' . $endDate . '.csv';

    header('Content-Type: text/csv; charset=utf-8');
    header(
        'Content-Disposition: attachment; filename="' .
        $filename . '"'
    );

    $output = fopen('php://output', 'w');

    // UTF-8 BOM for spreadsheet compatibility.
    fwrite($output, "\xEF\xBB\xBF");

    fputcsv($output, [
        'PLMUN GUIDANCE AND COUNSELING MANAGEMENT SYSTEM'
    ]);

    fputcsv($output, [
        'Analytics Report',
        'From: ' . $startDate,
        'To: ' . $endDate
    ]);

    fputcsv($output, []);

    fputcsv($output, [
        'REPORT SUMMARY',
        'TOTAL'
    ]);

    $summaryRows = [
        ['Appointments', $appointmentTotal],
        ['Pending Appointments', $appointmentPending],
        ['Approved Appointments', $appointmentApproved],
        ['Completed Appointments', $appointmentCompleted],
        ['Rejected Appointments', $appointmentRejected],
        ['Cancelled Appointments', $appointmentCancelled],
        ['Missed Appointments', $appointmentMissed],
        ['Rescheduled Appointments', $appointmentRescheduled],
        ['Student Cases', $caseTotal],
        ['Open Cases', $caseOpen],
        ['Ongoing Cases', $caseOngoing],
        ['On Hold Cases', $caseOnHold],
        ['Closed Cases', $caseClosed],
        ['Counseling Sessions', $sessionTotal],
        ['Follow-ups', $followupTotal],
        ['Completed Follow-ups', $followupCompleted],
        ['Guidance Resources', $resourceTotal],
        ['Published Resources', $publishedResources],
        ['Student Feedback', $feedbackTotal],
        ['Average Feedback Rating', $averageRating],
        ['System Activities', $activityTotal]
    ];

    foreach ($summaryRows as $row) {
        fputcsv($output, $row);
    }

    fputcsv($output, []);
    fputcsv($output, ['APPOINTMENT STATUS', 'TOTAL']);

    foreach ($appointmentStatuses as $row) {
        fputcsv($output, [
            $row['label'],
            $row['total']
        ]);
    }

    fputcsv($output, []);
    fputcsv($output, ['CASE CATEGORIES', 'TOTAL']);

    foreach ($caseCategories as $row) {
        fputcsv($output, [
            $row['label'],
            $row['total']
        ]);
    }

    fputcsv($output, []);
    fputcsv($output, ['CASE PRIORITIES', 'TOTAL']);

    foreach ($casePriorities as $row) {
        fputcsv($output, [
            $row['label'],
            $row['total']
        ]);
    }

    fputcsv($output, []);
    fputcsv($output, ['FOLLOW-UP STATUS', 'TOTAL']);

    foreach ($followupStatuses as $row) {
        fputcsv($output, [
            $row['label'],
            $row['total']
        ]);
    }

    fputcsv($output, []);
    fputcsv($output, ['FEEDBACK RATINGS', 'TOTAL']);

    foreach ($feedbackRatings as $row) {
        fputcsv($output, [
            $row['label'] . ' Stars',
            $row['total']
        ]);
    }

    fclose($output);
    exit;
}

// ------------------------------------------------------------
// CHART DATA
// ------------------------------------------------------------
function adminReportChartData(array $rows): array
{
    $labels = [];
    $values = [];

    foreach ($rows as $row) {
        $labels[] = (string)$row['label'];
        $values[] = (int)$row['total'];
    }

    return [
        'labels' => $labels,
        'values' => $values
    ];
}

$appointmentChart = adminReportChartData($appointmentStatuses);
$caseCategoryChart = adminReportChartData($caseCategories);
$casePriorityChart = adminReportChartData($casePriorities);
$caseStatusChart = adminReportChartData($caseStatuses);
$followupChart = adminReportChartData($followupStatuses);
$sessionTypeChart = adminReportChartData($sessionTypes);
$resourceChart = adminReportChartData($resourceCategories);
$feedbackChart = adminReportChartData($feedbackRatings);
$activityChart = adminReportChartData($activityModules);

$trendLabels = [];
$trendAppointments = [];
$trendSessions = [];

$trendMap = [];

foreach ($monthlyAppointments as $row) {
    $trendMap[$row['month_key']] = [
        'label' => $row['month_label'],
        'appointments' => (int)$row['total'],
        'sessions' => 0
    ];
}

foreach ($monthlySessions as $row) {

    if (!isset($trendMap[$row['month_key']])) {
        $trendMap[$row['month_key']] = [
            'label' => $row['month_label'],
            'appointments' => 0,
            'sessions' => 0
        ];
    }

    $trendMap[$row['month_key']]['sessions'] =
        (int)$row['total'];
}

ksort($trendMap);

foreach ($trendMap as $trend) {
    $trendLabels[] = $trend['label'];
    $trendAppointments[] = $trend['appointments'];
    $trendSessions[] = $trend['sessions'];
}

$chartData = [
    'appointment' => $appointmentChart,
    'caseCategory' => $caseCategoryChart,
    'casePriority' => $casePriorityChart,
    'caseStatus' => $caseStatusChart,
    'followup' => $followupChart,
    'sessionType' => $sessionTypeChart,
    'resource' => $resourceChart,
    'feedback' => $feedbackChart,
    'activity' => $activityChart,
    'trend' => [
        'labels' => $trendLabels,
        'appointments' => $trendAppointments,
        'sessions' => $trendSessions
    ]
];

// ------------------------------------------------------------
// SUMMARY METRICS
// ------------------------------------------------------------
$completionRate = adminReportPercent(
    $appointmentCompleted,
    $appointmentTotal
);

$caseClosureRate = adminReportPercent(
    $caseClosed,
    $caseTotal
);

$followupCompletionRate = adminReportPercent(
    $followupCompleted,
    $followupTotal
);

// ------------------------------------------------------------
// SHARED ADMIN LAYOUT
// ------------------------------------------------------------
include __DIR__ . '/../includes/header.php';
include __DIR__ . '/../includes/sidebar.php';
include __DIR__ . '/../includes/navbar.php';

?>

<style>
/* =========================================================
   ADMIN REPORTS AND ANALYTICS
========================================================= */

.admin-reports-filter {
    display: flex;
    align-items: end;
    flex-wrap: wrap;
    gap: 15px;
    padding: 20px;
}

.admin-reports-filter-group {
    flex: 1;
    min-width: 180px;
}

.admin-reports-filter-group label {
    display: block;
    margin-bottom: 7px;
    color: #555;
    font-size: 13px;
    font-weight: 600;
}

.admin-reports-filter-group input {
    width: 100%;
}

.admin-reports-filter-actions {
    display: flex;
    gap: 9px;
    flex-wrap: wrap;
}

.admin-reports-summary {
    display: grid;
    grid-template-columns: repeat(3, minmax(0, 1fr));
    gap: 18px;
    margin-bottom: 24px;
}

.admin-reports-summary .dashboard-card {
    min-width: 0;
}

.admin-reports-section {
    margin-bottom: 24px;
}

.admin-reports-section .content-card-header {
    padding: 20px 24px;
}

.admin-reports-section .content-card-body {
    padding: 22px;
}

.admin-reports-chart-grid {
    display: grid;
    grid-template-columns: repeat(2, minmax(0, 1fr));
    gap: 20px;
    margin-bottom: 24px;
}

.admin-reports-chart-card {
    background: #fff;
    border: 1px solid #e5e7eb;
    border-radius: 11px;
    padding: 20px;
    min-width: 0;
}

.admin-reports-chart-card h3 {
    color: #333;
    font-size: 15px;
    margin: 0 0 6px;
}

.admin-reports-chart-card p {
    color: #888;
    font-size: 12px;
    margin: 0 0 18px;
    line-height: 1.5;
}

.admin-reports-chart-container {
    position: relative;
    width: 100%;
    height: 290px;
}

.admin-reports-chart-container.large {
    height: 350px;
}

.admin-reports-progress {
    margin-bottom: 20px;
}

.admin-reports-progress:last-child {
    margin-bottom: 0;
}

.admin-reports-progress-heading {
    display: flex;
    justify-content: space-between;
    gap: 12px;
    margin-bottom: 8px;
    font-size: 13px;
}

.admin-reports-progress-heading strong {
    color: #444;
}

.admin-reports-progress-heading span {
    color: #198754;
    font-weight: 700;
}

.admin-reports-progress-track {
    width: 100%;
    height: 9px;
    border-radius: 20px;
    background: #e9ecef;
    overflow: hidden;
}

.admin-reports-progress-fill {
    height: 100%;
    background: #198754;
    border-radius: 20px;
}

.admin-reports-table-wrap {
    width: 100%;
    overflow-x: auto;
}

.admin-reports-table {
    width: 100%;
    border-collapse: collapse;
}

.admin-reports-table th,
.admin-reports-table td {
    padding: 13px 14px;
    border-bottom: 1px solid #eee;
    text-align: left;
    font-size: 13px;
}

.admin-reports-table th {
    background: #f8f9fa;
    color: #555;
    font-weight: 700;
}

.admin-reports-table td:last-child,
.admin-reports-table th:last-child {
    text-align: right;
}

.admin-reports-badge {
    display: inline-block;
    padding: 5px 10px;
    background: #e8f5ed;
    color: #198754;
    border-radius: 20px;
    font-size: 11px;
    font-weight: 700;
    text-transform: capitalize;
}

.admin-reports-muted {
    color: #888;
    font-size: 12px;
}

.admin-reports-metric {
    background: #f8f9fa;
    border-radius: 9px;
    padding: 17px;
    margin-bottom: 12px;
}

.admin-reports-metric:last-child {
    margin-bottom: 0;
}

.admin-reports-metric-label {
    color: #777;
    font-size: 12px;
    margin-bottom: 6px;
}

.admin-reports-metric-value {
    font-size: 24px;
    font-weight: 700;
    color: #198754;
}

.admin-reports-empty {
    text-align: center;
    padding: 25px;
    color: #888;
    font-size: 13px;
}

.admin-reports-actions {
    display: flex;
    flex-wrap: wrap;
    gap: 10px;
}

.admin-reports-actions a,
.admin-reports-actions button {
    text-decoration: none;
}

@media (max-width: 950px) {
    .admin-reports-summary {
        grid-template-columns: repeat(2, minmax(0, 1fr));
    }

    .admin-reports-chart-grid {
        grid-template-columns: 1fr;
    }
}

@media (max-width: 600px) {
    .admin-reports-summary {
        grid-template-columns: 1fr 1fr;
        gap: 10px;
    }

    .admin-reports-filter {
        flex-direction: column;
        align-items: stretch;
    }

    .admin-reports-filter-group {
        width: 100%;
    }

    .admin-reports-filter-actions {
        width: 100%;
    }

    .admin-reports-filter-actions button,
    .admin-reports-filter-actions a {
        flex: 1;
        text-align: center;
    }

    .admin-reports-chart-container {
        height: 250px;
    }

    .admin-reports-chart-container.large {
        height: 290px;
    }
}

/* PRINT */
@media print {

    .sidebar,
    .navbar,
    .admin-reports-filter,
    .admin-reports-actions,
    .btn-primary-green,
    .btn-outline-green {
        display: none !important;
    }

    .main-wrapper {
        margin: 0 !important;
        padding: 0 !important;
        width: 100% !important;
    }

    .page-content {
        padding: 0 !important;
    }

    .admin-reports-section,
    .admin-reports-chart-card,
    .dashboard-card {
        break-inside: avoid;
        box-shadow: none !important;
    }

    body {
        background: white !important;
    }
}
</style>

<div class="main-wrapper">

    <div class="page-content">

        <!-- PAGE TITLE -->
        <div class="page-title">

            <h1>Reports and Analytics</h1>

            <p class="page-subtitle">
                Monitor counseling appointments, student concerns,
                counseling cases, and guidance activities through
                data-driven reports and graphical summaries.
            </p>

        </div>

        <!-- DATE FILTER -->
        <div class="content-card admin-reports-section">

            <div class="content-card-header">
                <div>
                    <h2 class="content-card-title">
                        <i class="fas fa-filter"></i>
                        Report Filters
                    </h2>

                    <p class="page-subtitle">
                        Select a reporting period to update the analytics.
                    </p>
                </div>
            </div>

            <form method="GET" class="admin-reports-filter">

                <div class="admin-reports-filter-group">

                    <label for="start_date">
                        Start Date
                    </label>

                    <input
                        type="date"
                        name="start_date"
                        id="start_date"
                        class="form-control"
                        value="<?= adminReportEscape($startDate) ?>"
                        max="<?= adminReportEscape($today) ?>"
                        required
                    >

                </div>

                <div class="admin-reports-filter-group">

                    <label for="end_date">
                        End Date
                    </label>

                    <input
                        type="date"
                        name="end_date"
                        id="end_date"
                        class="form-control"
                        value="<?= adminReportEscape($endDate) ?>"
                        max="<?= adminReportEscape($today) ?>"
                        required
                    >

                </div>

                <div class="admin-reports-filter-actions">

                    <button
                        type="submit"
                        class="btn-primary-green"
                    >
                        <i class="fas fa-chart-line"></i>
                        Generate Report
                    </button>

                    <a
                        href="reports.php"
                        class="btn-outline-green"
                    >
                        <i class="fas fa-redo"></i>
                        Reset
                    </a>

                </div>

            </form>

        </div>

        <?php if ($filterError !== ''): ?>

            <div class="admin-settings-alert error">
                <?= adminReportEscape($filterError) ?>
            </div>

        <?php endif; ?>

        <!-- REPORT ACTIONS -->
        <div class="admin-reports-actions" style="margin-bottom:20px;">

            <a
                href="?start_date=<?= urlencode($startDate) ?>&end_date=<?= urlencode($endDate) ?>&export=csv"
                class="btn-primary-green"
            >
                <i class="fas fa-file-csv"></i>
                Export CSV
            </a>

            <button
                type="button"
                onclick="window.print()"
                class="btn-outline-green"
            >
                <i class="fas fa-print"></i>
                Print Report
            </button>

        </div>

        <!-- REPORT PERIOD -->
        <p class="admin-reports-muted" style="margin-bottom:18px;">
            <i class="fas fa-calendar-alt"></i>
            Reporting Period:
            <strong>
                <?= date('M d, Y', strtotime($startDate)) ?>
                -
                <?= date('M d, Y', strtotime($endDate)) ?>
            </strong>
        </p>

        <!-- =================================================
             SUMMARY CARDS
        ================================================== -->
        <div class="admin-reports-summary">

            <div class="dashboard-card">

                <div class="dashboard-card-icon">
                    <i class="fas fa-calendar-check"></i>
                </div>

                <div class="dashboard-card-label">
                    Total Appointments
                </div>

                <div class="dashboard-card-value">
                    <?= number_format($appointmentTotal) ?>
                </div>

            </div>

            <div class="dashboard-card">

                <div class="dashboard-card-icon">
                    <i class="fas fa-user-check"></i>
                </div>

                <div class="dashboard-card-label">
                    Completed Appointments
                </div>

                <div class="dashboard-card-value">
                    <?= number_format($appointmentCompleted) ?>
                </div>

            </div>

            <div class="dashboard-card">

                <div class="dashboard-card-icon">
                    <i class="fas fa-folder-open"></i>
                </div>

                <div class="dashboard-card-label">
                    Student Cases
                </div>

                <div class="dashboard-card-value">
                    <?= number_format($caseTotal) ?>
                </div>

            </div>

            <div class="dashboard-card">

                <div class="dashboard-card-icon">
                    <i class="fas fa-comments"></i>
                </div>

                <div class="dashboard-card-label">
                    Counseling Sessions
                </div>

                <div class="dashboard-card-value">
                    <?= number_format($sessionTotal) ?>
                </div>

            </div>

            <div class="dashboard-card">

                <div class="dashboard-card-icon">
                    <i class="fas fa-calendar-plus"></i>
                </div>

                <div class="dashboard-card-label">
                    Follow-up Activities
                </div>

                <div class="dashboard-card-value">
                    <?= number_format($followupTotal) ?>
                </div>

            </div>

            <div class="dashboard-card">

                <div class="dashboard-card-icon">
                    <i class="fas fa-book-open"></i>
                </div>

                <div class="dashboard-card-label">
                    Guidance Resources
                </div>

                <div class="dashboard-card-value">
                    <?= number_format($resourceTotal) ?>
                </div>

            </div>

        </div>

        <!-- =================================================
             APPOINTMENT ANALYTICS
        ================================================== -->
        <div class="content-card admin-reports-section">

            <div class="content-card-header">

                <div>
                    <h2 class="content-card-title">
                        <i class="fas fa-calendar-check"></i>
                        Counseling Appointment Analytics
                    </h2>

                    <p class="page-subtitle">
                        Appointment volume, status distribution,
                        and appointment trends.
                    </p>
                </div>

            </div>

            <div class="content-card-body">

                <div class="admin-reports-chart-grid">

                    <div class="admin-reports-chart-card">

                        <h3>Appointment Status Distribution</h3>

                        <p>
                            Breakdown of appointment records by status.
                        </p>

                        <div class="admin-reports-chart-container">
                            <canvas id="appointmentStatusChart"></canvas>
                        </div>

                    </div>

                    <div class="admin-reports-chart-card">

                        <h3>Monthly Appointment Trend</h3>

                        <p>
                            Number of appointments and recorded
                            counseling sessions by month.
                        </p>

                        <div class="admin-reports-chart-container">
                            <canvas id="monthlyTrendChart"></canvas>
                        </div>

                    </div>

                </div>

                <div class="admin-reports-chart-card">

                    <h3>Appointment Types</h3>

                    <p>
                        Distribution of appointment types recorded
                        during the selected period.
                    </p>

                    <?php if (!empty($appointmentTypes)): ?>

                        <div class="admin-reports-table-wrap">

                            <table class="admin-reports-table">

                                <thead>
                                    <tr>
                                        <th>Appointment Type</th>
                                        <th>Total</th>
                                        <th>Percentage</th>
                                    </tr>
                                </thead>

                                <tbody>

                                    <?php foreach ($appointmentTypes as $row): ?>

                                        <?php
                                        $count = (int)$row['total'];
                                        $percentage = adminReportPercent(
                                            $count,
                                            $appointmentTotal
                                        );
                                        ?>

                                        <tr>
                                            <td>
                                                <?= adminReportEscape($row['label']) ?>
                                            </td>

                                            <td>
                                                <?= number_format($count) ?>
                                            </td>

                                            <td>
                                                <?= $percentage ?>%
                                            </td>
                                        </tr>

                                    <?php endforeach; ?>

                                </tbody>

                            </table>

                        </div>

                    <?php else: ?>

                        <div class="admin-reports-empty">
                            No appointment type records found.
                        </div>

                    <?php endif; ?>

                </div>

                <div style="margin-top:22px;">

                    <div class="admin-reports-progress">

                        <div class="admin-reports-progress-heading">
                            <strong>Appointment Completion Rate</strong>
                            <span><?= $completionRate ?>%</span>
                        </div>

                        <div class="admin-reports-progress-track">
                            <div
                                class="admin-reports-progress-fill"
                                style="width:<?= $completionRate ?>%;"
                            ></div>
                        </div>

                    </div>

                </div>

            </div>

        </div>

        <!-- =================================================
             STUDENT CONCERN AND CASE ANALYTICS
        ================================================== -->
        <div class="content-card admin-reports-section">

            <div class="content-card-header">

                <div>
                    <h2 class="content-card-title">
                        <i class="fas fa-folder-open"></i>
                        Student Concerns and Case Analytics
                    </h2>

                    <p class="page-subtitle">
                        Analyze concern categories, case priorities,
                        and case management status.
                    </p>
                </div>

            </div>

            <div class="content-card-body">

                <div class="admin-reports-chart-grid">

                    <div class="admin-reports-chart-card">

                        <h3>Student Concern Categories</h3>

                        <p>
                            Most frequently recorded case categories.
                            Only aggregated categories are displayed.
                        </p>

                        <div class="admin-reports-chart-container">
                            <canvas id="caseCategoryChart"></canvas>
                        </div>

                    </div>

                    <div class="admin-reports-chart-card">

                        <h3>Case Priority Distribution</h3>

                        <p>
                            Distribution of cases according to
                            recorded priority.
                        </p>

                        <div class="admin-reports-chart-container">
                            <canvas id="casePriorityChart"></canvas>
                        </div>

                    </div>

                    <div class="admin-reports-chart-card">

                        <h3>Case Status Distribution</h3>

                        <p>
                            Current status of cases opened within
                            the selected reporting period.
                        </p>

                        <div class="admin-reports-chart-container">
                            <canvas id="caseStatusChart"></canvas>
                        </div>

                    </div>

                    <div class="admin-reports-chart-card">

                        <h3>Case Management Summary</h3>

                        <p>
                            Summary of case records by status.
                        </p>

                        <div class="admin-reports-metric">

                            <div class="admin-reports-metric-label">
                                Open Cases
                            </div>

                            <div class="admin-reports-metric-value">
                                <?= number_format($caseOpen) ?>
                            </div>

                        </div>

                        <div class="admin-reports-metric">

                            <div class="admin-reports-metric-label">
                                Ongoing Cases
                            </div>

                            <div class="admin-reports-metric-value">
                                <?= number_format($caseOngoing) ?>
                            </div>

                        </div>

                        <div class="admin-reports-metric">

                            <div class="admin-reports-metric-label">
                                On Hold Cases
                            </div>

                            <div class="admin-reports-metric-value">
                                <?= number_format($caseOnHold) ?>
                            </div>

                        </div>

                        <div class="admin-reports-metric">

                            <div class="admin-reports-metric-label">
                                Closed Cases
                            </div>

                            <div class="admin-reports-metric-value">
                                <?= number_format($caseClosed) ?>
                            </div>

                        </div>

                        <div class="admin-reports-progress" style="margin-top:20px;">

                            <div class="admin-reports-progress-heading">
                                <strong>Case Closure Rate</strong>
                                <span><?= $caseClosureRate ?>%</span>
                            </div>

                            <div class="admin-reports-progress-track">

                                <div
                                    class="admin-reports-progress-fill"
                                    style="width:<?= $caseClosureRate ?>%;"
                                ></div>

                            </div>

                        </div>

                    </div>

                </div>

            </div>

        </div>

        <!-- =================================================
             COUNSELING SESSION ANALYTICS
        ================================================== -->
        <div class="content-card admin-reports-section">

            <div class="content-card-header">

                <div>
                    <h2 class="content-card-title">
                        <i class="fas fa-comments"></i>
                        Counseling Session Analytics
                    </h2>

                    <p class="page-subtitle">
                        Monitor recorded counseling sessions and
                        session types.
                    </p>
                </div>

            </div>

            <div class="content-card-body">

                <div class="admin-reports-chart-grid">

                    <div class="admin-reports-chart-card">

                        <h3>Session Types</h3>

                        <p>
                            Distribution of recorded counseling
                            session types.
                        </p>

                        <div class="admin-reports-chart-container">
                            <canvas id="sessionTypeChart"></canvas>
                        </div>

                    </div>

                    <div class="admin-reports-chart-card">

                        <h3>Counseling Session Summary</h3>

                        <p>
                            Recorded counseling sessions within
                            the selected period.
                        </p>

                        <div class="admin-reports-metric">

                            <div class="admin-reports-metric-label">
                                Total Recorded Sessions
                            </div>

                            <div class="admin-reports-metric-value">
                                <?= number_format($sessionTotal) ?>
                            </div>

                        </div>

                        <div class="admin-reports-metric">

                            <div class="admin-reports-metric-label">
                                Completed Appointments
                            </div>

                            <div class="admin-reports-metric-value">
                                <?= number_format($appointmentCompleted) ?>
                            </div>

                        </div>

                        <p class="admin-reports-muted" style="margin-top:15px;">
                            Session totals come from counseling_records.
                            Appointment completion totals come from appointments.
                            They are separate measures and should not be added together.
                        </p>

                    </div>

                </div>

            </div>

        </div>

        <!-- =================================================
             GUIDANCE ACTIVITIES
        ================================================== -->
        <div class="content-card admin-reports-section">

            <div class="content-card-header">

                <div>
                    <h2 class="content-card-title">
                        <i class="fas fa-tasks"></i>
                        Guidance Activities Analytics
                    </h2>

                    <p class="page-subtitle">
                        Review follow-up activities, guidance resources,
                        and student feedback.
                    </p>
                </div>

            </div>

            <div class="content-card-body">

                <div class="admin-reports-chart-grid">

                    <div class="admin-reports-chart-card">

                        <h3>Follow-up Status Distribution</h3>

                        <p>
                            Scheduled, completed, missed, and
                            cancelled follow-up activities.
                        </p>

                        <div class="admin-reports-chart-container">
                            <canvas id="followupChart"></canvas>
                        </div>

                        <div class="admin-reports-progress" style="margin-top:20px;">

                            <div class="admin-reports-progress-heading">
                                <strong>Follow-up Completion Rate</strong>
                                <span><?= $followupCompletionRate ?>%</span>
                            </div>

                            <div class="admin-reports-progress-track">

                                <div
                                    class="admin-reports-progress-fill"
                                    style="width:<?= $followupCompletionRate ?>%;"
                                ></div>

                            </div>

                        </div>

                    </div>

                    <div class="admin-reports-chart-card">

                        <h3>Guidance Resource Categories</h3>

                        <p>
                            Distribution of guidance resources
                            created within the selected period.
                        </p>

                        <div class="admin-reports-chart-container">
                            <canvas id="resourceChart"></canvas>
                        </div>

                        <div style="margin-top:20px;">

                            <div class="admin-reports-metric">

                                <div class="admin-reports-metric-label">
                                    Published Resources
                                </div>

                                <div class="admin-reports-metric-value">
                                    <?= number_format($publishedResources) ?>
                                </div>

                            </div>

                            <div class="admin-reports-metric">

                                <div class="admin-reports-metric-label">
                                    Unpublished Resources
                                </div>

                                <div class="admin-reports-metric-value">
                                    <?= number_format($unpublishedResources) ?>
                                </div>

                            </div>

                        </div>

                    </div>

                    <div class="admin-reports-chart-card">

                        <h3>Student Feedback Ratings</h3>

                        <p>
                            Rating distribution from submitted
                            appointment feedback.
                        </p>

                        <div class="admin-reports-chart-container">
                            <canvas id="feedbackChart"></canvas>
                        </div>

                        <div class="admin-reports-metric" style="margin-top:20px;">

                            <div class="admin-reports-metric-label">
                                Average Student Rating
                            </div>

                            <div class="admin-reports-metric-value">
                                <?= number_format($averageRating, 2) ?>
                                <span style="font-size:14px;">/ 5</span>
                            </div>

                            <small class="admin-reports-muted">
                                Based on <?= number_format($feedbackTotal) ?>
                                submitted feedback records.
                            </small>

                        </div>

                    </div>

                    <div class="admin-reports-chart-card">

                        <h3>System Activity by Module</h3>

                        <p>
                            Recorded system activities grouped
                            by module.
                        </p>

                        <div class="admin-reports-chart-container">
                            <canvas id="activityChart"></canvas>
                        </div>

                        <div class="admin-reports-metric" style="margin-top:20px;">

                            <div class="admin-reports-metric-label">
                                Total Recorded Activities
                            </div>

                            <div class="admin-reports-metric-value">
                                <?= number_format($activityTotal) ?>
                            </div>

                        </div>

                    </div>

                </div>

            </div>

        </div>

        <!-- =================================================
             REPORT SUMMARY TABLE
        ================================================== -->
        <div class="content-card admin-reports-section">

            <div class="content-card-header">

                <div>
                    <h2 class="content-card-title">
                        <i class="fas fa-file-alt"></i>
                        Consolidated Report Summary
                    </h2>

                    <p class="page-subtitle">
                        Overview of all analytics for the selected period.
                    </p>
                </div>

            </div>

            <div class="content-card-body">

                <div class="admin-reports-table-wrap">

                    <table class="admin-reports-table">

                        <thead>
                            <tr>
                                <th>Report Category</th>
                                <th>Metric</th>
                                <th>Total</th>
                            </tr>
                        </thead>

                        <tbody>

                            <tr>
                                <td>
                                    <span class="admin-reports-badge">
                                        Appointments
                                    </span>
                                </td>

                                <td>Total Appointments</td>

                                <td><?= number_format($appointmentTotal) ?></td>
                            </tr>

                            <tr>
                                <td>Appointments</td>
                                <td>Completed Appointments</td>
                                <td><?= number_format($appointmentCompleted) ?></td>
                            </tr>

                            <tr>
                                <td>Appointments</td>
                                <td>Pending Appointments</td>
                                <td><?= number_format($appointmentPending) ?></td>
                            </tr>

                            <tr>
                                <td>Appointments</td>
                                <td>Missed Appointments</td>
                                <td><?= number_format($appointmentMissed) ?></td>
                            </tr>

                            <tr>
                                <td>
                                    <span class="admin-reports-badge">
                                        Student Concerns
                                    </span>
                                </td>

                                <td>Total Cases</td>

                                <td><?= number_format($caseTotal) ?></td>
                            </tr>

                            <tr>
                                <td>Student Concerns</td>
                                <td>Open Cases</td>
                                <td><?= number_format($caseOpen) ?></td>
                            </tr>

                            <tr>
                                <td>Student Concerns</td>
                                <td>Closed Cases</td>
                                <td><?= number_format($caseClosed) ?></td>
                            </tr>

                            <tr>
                                <td>
                                    <span class="admin-reports-badge">
                                        Counseling
                                    </span>
                                </td>

                                <td>Recorded Counseling Sessions</td>

                                <td><?= number_format($sessionTotal) ?></td>
                            </tr>

                            <tr>
                                <td>
                                    <span class="admin-reports-badge">
                                        Guidance Activities
                                    </span>
                                </td>

                                <td>Total Follow-ups</td>

                                <td><?= number_format($followupTotal) ?></td>
                            </tr>

                            <tr>
                                <td>Guidance Activities</td>
                                <td>Completed Follow-ups</td>
                                <td><?= number_format($followupCompleted) ?></td>
                            </tr>

                            <tr>
                                <td>Guidance Resources</td>
                                <td>Total Resources</td>
                                <td><?= number_format($resourceTotal) ?></td>
                            </tr>

                            <tr>
                                <td>Guidance Resources</td>
                                <td>Published Resources</td>
                                <td><?= number_format($publishedResources) ?></td>
                            </tr>

                            <tr>
                                <td>
                                    <span class="admin-reports-badge">
                                        Student Feedback
                                    </span>
                                </td>

                                <td>Total Feedback</td>

                                <td><?= number_format($feedbackTotal) ?></td>
                            </tr>

                            <tr>
                                <td>Student Feedback</td>
                                <td>Average Rating</td>
                                <td>
                                    <?= number_format($averageRating, 2) ?> / 5
                                </td>
                            </tr>

                            <tr>
                                <td>System Activities</td>
                                <td>Total Logged Activities</td>
                                <td><?= number_format($activityTotal) ?></td>
                            </tr>

                        </tbody>

                    </table>

                </div>

            </div>

        </div>

        <!-- REPORT FOOTER -->
        <div style="text-align:center;color:#888;font-size:12px;margin:25px 0;">

            <p>
                PLMUN Guidance and Counseling Management System
            </p>

            <p>
                Generated on <?= date('F d, Y h:i A') ?>
            </p>

        </div>

    </div>

</div>

<!-- CHART.JS -->
<script src="https://cdn.jsdelivr.net/npm/chart.js"></script>

<script>
// ============================================================
// REPORT CHARTS
// ============================================================

const reportData = <?= json_encode(
    $chartData,
    JSON_HEX_TAG |
    JSON_HEX_APOS |
    JSON_HEX_QUOT |
    JSON_HEX_AMP
) ?>;

const reportGreen = '#198754';
const reportColors = [
    '#198754',
    '#0d6efd',
    '#ffc107',
    '#dc3545',
    '#6f42c1',
    '#20c997',
    '#fd7e14',
    '#6c757d'
];

function reportCreateChart(
    elementId,
    type,
    labels,
    values,
    label
) {

    const element = document.getElementById(elementId);

    if (!element) {
        return;
    }

    new Chart(element, {
        type: type,

        data: {
            labels: labels,

            datasets: [{
                label: label,
                data: values,
                backgroundColor:
                    type === 'line'
                        ? 'rgba(25, 135, 84, 0.15)'
                        : reportColors,
                borderColor:
                    type === 'line'
                        ? reportGreen
                        : '#ffffff',
                borderWidth:
                    type === 'line'
                        ? 2
                        : 1,
                borderRadius:
                    type === 'bar'
                        ? 5
                        : 0,
                fill: type === 'line',
                tension: 0.35
            }]
        },

        options: {
            responsive: true,
            maintainAspectRatio: false,

            plugins: {
                legend: {
                    display: type === 'pie' ||
                             type === 'doughnut',
                    position: 'bottom'
                }
            },

            scales:
                type === 'pie' ||
                type === 'doughnut'
                    ? {}
                    : {
                        y: {
                            beginAtZero: true,
                            ticks: {
                                precision: 0
                            }
                        }
                    }
        }
    });
}

// APPOINTMENT STATUS
reportCreateChart(
    'appointmentStatusChart',
    'doughnut',
    reportData.appointment.labels,
    reportData.appointment.values,
    'Appointments'
);

// MONTHLY APPOINTMENTS AND SESSIONS
const trendCanvas = document.getElementById('monthlyTrendChart');

if (trendCanvas) {

    new Chart(trendCanvas, {
        type: 'line',

        data: {
            labels: reportData.trend.labels,

            datasets: [
                {
                    label: 'Appointments',
                    data: reportData.trend.appointments,
                    borderColor: '#198754',
                    backgroundColor: 'rgba(25,135,84,0.12)',
                    tension: 0.35,
                    fill: true
                },
                {
                    label: 'Counseling Sessions',
                    data: reportData.trend.sessions,
                    borderColor: '#0d6efd',
                    backgroundColor: 'rgba(13,110,253,0.10)',
                    tension: 0.35,
                    fill: true
                }
            ]
        },

        options: {
            responsive: true,
            maintainAspectRatio: false,

            plugins: {
                legend: {
                    position: 'bottom'
                }
            },

            scales: {
                y: {
                    beginAtZero: true,
                    ticks: {
                        precision: 0
                    }
                }
            }
        }
    });
}

// STUDENT CONCERNS
reportCreateChart(
    'caseCategoryChart',
    'bar',
    reportData.caseCategory.labels,
    reportData.caseCategory.values,
    'Cases'
);

// CASE PRIORITY
reportCreateChart(
    'casePriorityChart',
    'doughnut',
    reportData.casePriority.labels,
    reportData.casePriority.values,
    'Case Priority'
);

// CASE STATUS
reportCreateChart(
    'caseStatusChart',
    'pie',
    reportData.caseStatus.labels,
    reportData.caseStatus.values,
    'Case Status'
);

// COUNSELING SESSION TYPES
reportCreateChart(
    'sessionTypeChart',
    'doughnut',
    reportData.sessionType.labels,
    reportData.sessionType.values,
    'Sessions'
);

// FOLLOW-UPS
reportCreateChart(
    'followupChart',
    'doughnut',
    reportData.followup.labels,
    reportData.followup.values,
    'Follow-ups'
);

// GUIDANCE RESOURCES
reportCreateChart(
    'resourceChart',
    'bar',
    reportData.resource.labels,
    reportData.resource.values,
    'Resources'
);

// FEEDBACK
reportCreateChart(
    'feedbackChart',
    'bar',
    reportData.feedback.labels.map(
        value => value + ' Stars'
    ),
    reportData.feedback.values,
    'Feedback'
);

// ACTIVITY LOGS
reportCreateChart(
    'activityChart',
    'bar',
    reportData.activity.labels,
    reportData.activity.values,
    'Activities'
);

// VALIDATE DATE FILTER
const reportStartDate = document.getElementById('start_date');
const reportEndDate = document.getElementById('end_date');

if (reportStartDate && reportEndDate) {

    reportStartDate.addEventListener('change', function() {
        reportEndDate.min = this.value;
    });

    reportEndDate.addEventListener('change', function() {
        reportStartDate.max = this.value;
    });
}
</script>

<?php include __DIR__ . '/../includes/footer.php'; ?>
