
<?php
// ============================================================
// ADMIN FOLLOW-UP MONITORING
// File: admin/followups.php
// Read-only monitoring of all counselor follow-ups.
// ============================================================

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/auth.php';

$activePage = 'followups';

requireLogin();
requireRole('administrator');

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
} elseif (isset($db_connection) && $db_connection instanceof mysqli) {
    $db = $db_connection;
}

if (!$db) {
    die('Database connection unavailable.');
}

// ------------------------------------------------------------
// HELPER FUNCTIONS
// ------------------------------------------------------------
function adminFollowupEscape($value): string
{
    return htmlspecialchars(
        (string)($value ?? ''),
        ENT_QUOTES,
        'UTF-8'
    );
}

function adminFollowupColumns(mysqli $db, string $table): array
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

function adminFollowupPick(array $columns, array $choices): ?string
{
    foreach ($choices as $choice) {
        if (in_array($choice, $columns, true)) {
            return $choice;
        }
    }

    return null;
}

function adminFollowupNameExpression(
    array $columns,
    string $alias
): string {

    $first = adminFollowupPick(
        $columns,
        ['first_name', 'firstname', 'fname']
    );

    $middle = adminFollowupPick(
        $columns,
        ['middle_name', 'middlename', 'mname']
    );

    $last = adminFollowupPick(
        $columns,
        ['last_name', 'lastname', 'lname']
    );

    $suffix = adminFollowupPick(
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

function adminFollowupBindParams(
    mysqli_stmt $stmt,
    string $types,
    array &$params
): bool {

    if (empty($params)) {
        return true;
    }

    $arguments = [];
    $arguments[] = &$types;

    foreach ($params as &$value) {
        $arguments[] = &$value;
    }

    return call_user_func_array(
        [$stmt, 'bind_param'],
        $arguments
    );
}

function adminFollowupDate(
    $value,
    string $format = 'M d, Y h:i A'
): string {

    if (empty($value)) {
        return 'N/A';
    }

    $timestamp = strtotime($value);

    return $timestamp
        ? date($format, $timestamp)
        : 'N/A';
}

function adminFollowupStatusLabel(string $status): string
{
    return ucfirst(str_replace('_', ' ', $status));
}

function adminFollowupStatusClass(string $status): string
{
    $classes = [
        'scheduled' => 'scheduled',
        'completed' => 'completed',
        'missed' => 'missed',
        'cancelled' => 'cancelled'
    ];

    return $classes[$status] ?? 'default';
}

// ------------------------------------------------------------
// DETECT DATABASE STRUCTURE
// ------------------------------------------------------------
$followupColumns = adminFollowupColumns(
    $db,
    'case_followups'
);

$caseColumns = adminFollowupColumns(
    $db,
    'cases'
);

$studentColumns = adminFollowupColumns(
    $db,
    'student_profiles'
);

$staffColumns = adminFollowupColumns(
    $db,
    'staff_profiles'
);

$userColumns = adminFollowupColumns(
    $db,
    'users'
);

// Follow-up columns
$followupPK = adminFollowupPick(
    $followupColumns,
    ['followup_id']
);

$followupCaseFK = adminFollowupPick(
    $followupColumns,
    ['case_id']
);

$followupCounselorFK = adminFollowupPick(
    $followupColumns,
    ['counselor_id']
);

$followupDateColumn = adminFollowupPick(
    $followupColumns,
    ['followup_date']
);

$followupMethodColumn = adminFollowupPick(
    $followupColumns,
    ['followup_method']
);

$followupNotesColumn = adminFollowupPick(
    $followupColumns,
    ['followup_notes']
);

$followupStatusColumn = adminFollowupPick(
    $followupColumns,
    ['followup_status']
);

$nextDateColumn = adminFollowupPick(
    $followupColumns,
    ['next_followup_date']
);

// Case columns
$casePK = adminFollowupPick(
    $caseColumns,
    ['case_id']
);

$caseStudentFK = adminFollowupPick(
    $caseColumns,
    ['student_id']
);

$caseCounselorFK = adminFollowupPick(
    $caseColumns,
    ['counselor_id']
);

$caseTitleColumn = adminFollowupPick(
    $caseColumns,
    ['case_title']
);

$caseCategoryColumn = adminFollowupPick(
    $caseColumns,
    ['case_category']
);

$casePriorityColumn = adminFollowupPick(
    $caseColumns,
    ['case_priority']
);

$caseStatusColumn = adminFollowupPick(
    $caseColumns,
    ['case_status']
);

// Student columns
$studentPK = adminFollowupPick(
    $studentColumns,
    ['student_id']
);

$studentUserFK = adminFollowupPick(
    $studentColumns,
    ['user_id']
);

$studentNumberColumn = adminFollowupPick(
    $studentColumns,
    ['student_number', 'student_no', 'studentnum']
);

// Staff columns
$staffPK = adminFollowupPick(
    $staffColumns,
    ['staff_id']
);

$staffUserFK = adminFollowupPick(
    $staffColumns,
    ['user_id']
);

// User columns
$userPK = adminFollowupPick(
    $userColumns,
    ['user_id', 'id']
);

// Validate required structure
if (
    !$followupPK ||
    !$followupCaseFK ||
    !$followupCounselorFK ||
    !$followupDateColumn ||
    !$followupStatusColumn ||
    !$casePK ||
    !$caseStudentFK ||
    !$caseCounselorFK ||
    !$studentPK ||
    !$staffPK
) {
    die('Required follow-up database columns are missing.');
}

// ------------------------------------------------------------
// STUDENT DISPLAY JOIN
// ------------------------------------------------------------
$studentJoin = "
    LEFT JOIN student_profiles sp
        ON sp.`$studentPK` = c.`$caseStudentFK`
";

$studentName = adminFollowupNameExpression(
    $studentColumns,
    'sp'
);

if (
    $studentName === "'Unknown'" &&
    $studentUserFK &&
    $userPK
) {
    $studentJoin .= "
        LEFT JOIN users su
            ON su.`$userPK` = sp.`$studentUserFK`
    ";

    $studentName = adminFollowupNameExpression(
        $userColumns,
        'su'
    );
}

$studentNumber = $studentNumberColumn
    ? "COALESCE(sp.`$studentNumberColumn`, '')"
    : "''";

// ------------------------------------------------------------
// COUNSELOR DISPLAY JOIN
// ------------------------------------------------------------
$counselorJoin = "
    LEFT JOIN staff_profiles sf
        ON sf.`$staffPK` = cf.`$followupCounselorFK`
";

$counselorName = adminFollowupNameExpression(
    $staffColumns,
    'sf'
);

if (
    $counselorName === "'Unknown'" &&
    $staffUserFK &&
    $userPK
) {
    $counselorJoin .= "
        LEFT JOIN users cu
            ON cu.`$userPK` = sf.`$staffUserFK`
    ";

    $counselorName = adminFollowupNameExpression(
        $userColumns,
        'cu'
    );
}

// ------------------------------------------------------------
// STATUS VALUES
// ------------------------------------------------------------
$validStatuses = [
    'scheduled',
    'completed',
    'missed',
    'cancelled'
];

// ------------------------------------------------------------
// SEARCH AND FILTERS
// ------------------------------------------------------------
$search = trim($_GET['search'] ?? '');
$statusFilter = trim($_GET['status'] ?? '');

$selectedCaseId = max(
    0,
    (int)($_GET['case_id'] ?? 0)
);

if (!in_array($statusFilter, $validStatuses, true)) {
    $statusFilter = '';
}

// ------------------------------------------------------------
// BUILD WHERE CONDITIONS
// ------------------------------------------------------------
$whereConditions = [];
$params = [];
$types = '';

if ($selectedCaseId > 0) {
    $whereConditions[] = "c.`$casePK` = ?";
    $params[] = $selectedCaseId;
    $types .= 'i';
}

if ($statusFilter !== '') {
    $whereConditions[] = "cf.`$followupStatusColumn` = ?";
    $params[] = $statusFilter;
    $types .= 's';
}

if ($search !== '') {

    $term = '%' . $search . '%';

    $searchConditions = [
        "CAST(cf.`$followupPK` AS CHAR) LIKE ?",
        "CAST(c.`$casePK` AS CHAR) LIKE ?",
        "c.`$caseTitleColumn` LIKE ?",
        "$studentName LIKE ?",
        "$studentNumber LIKE ?",
        "$counselorName LIKE ?"
    ];

    foreach ($searchConditions as $condition) {
        $whereConditions[] = '';
    }

    $whereConditions[] = '(' . implode(' OR ', $searchConditions) . ')';

    for ($i = 0; $i < count($searchConditions); $i++) {
        $params[] = $term;
        $types .= 's';
    }
}

$whereSQL = !empty($whereConditions)
    ? 'WHERE ' . implode(' AND ', $whereConditions)
    : '';

// ------------------------------------------------------------
// SUMMARY CARDS
// System-wide statistics, independent of filters.
// ------------------------------------------------------------
$stats = [
    'total' => 0,
    'upcoming' => 0,
    'overdue' => 0,
    'completed' => 0,
    'missed' => 0,
    'cancelled' => 0
];

$statsSQL = "
    SELECT
        COUNT(*) AS total,

        SUM(
            CASE
                WHEN `$followupStatusColumn` = 'scheduled'
                 AND `$followupDateColumn` >= NOW()
                THEN 1 ELSE 0
            END
        ) AS upcoming,

        SUM(
            CASE
                WHEN `$followupStatusColumn` = 'scheduled'
                 AND `$followupDateColumn` < NOW()
                THEN 1 ELSE 0
            END
        ) AS overdue,

        SUM(
            CASE
                WHEN `$followupStatusColumn` = 'completed'
                THEN 1 ELSE 0
            END
        ) AS completed,

        SUM(
            CASE
                WHEN `$followupStatusColumn` = 'missed'
                THEN 1 ELSE 0
            END
        ) AS missed,

        SUM(
            CASE
                WHEN `$followupStatusColumn` = 'cancelled'
                THEN 1 ELSE 0
            END
        ) AS cancelled

    FROM case_followups
";

$statsResult = $db->query($statsSQL);

if ($statsResult) {
    $row = $statsResult->fetch_assoc();

    foreach ($stats as $key => $value) {
        $stats[$key] = (int)($row[$key] ?? 0);
    }
}

// ------------------------------------------------------------
// PAGINATION
// ------------------------------------------------------------
$page = max(1, (int)($_GET['page'] ?? 1));
$limit = 10;
$offset = ($page - 1) * $limit;

// ------------------------------------------------------------
// COUNT FILTERED FOLLOW-UPS
// ------------------------------------------------------------
$countSQL = "
    SELECT COUNT(*) AS total
    FROM case_followups cf

    INNER JOIN cases c
        ON c.`$casePK` = cf.`$followupCaseFK`

    $studentJoin
    $counselorJoin

    $whereSQL
";

$countStmt = $db->prepare($countSQL);

if (!$countStmt) {
    die('Unable to prepare follow-up count query.');
}

adminFollowupBindParams(
    $countStmt,
    $types,
    $params
);

$countStmt->execute();

$countRow = $countStmt->get_result()->fetch_assoc();

$totalRows = (int)($countRow['total'] ?? 0);

$countStmt->close();

$totalPages = max(
    1,
    (int)ceil($totalRows / $limit)
);

if ($page > $totalPages) {
    $page = $totalPages;
    $offset = ($page - 1) * $limit;
}

// ------------------------------------------------------------
// FETCH FOLLOW-UP RECORDS
// ------------------------------------------------------------
$selectFields = [
    'cf.*',
    "c.`$casePK` AS linked_case_id",
    "$studentName AS student_name",
    "$studentNumber AS student_number",
    "$counselorName AS counselor_name"
];

if ($caseTitleColumn) {
    $selectFields[] = "c.`$caseTitleColumn` AS case_title";
}

if ($caseCategoryColumn) {
    $selectFields[] = "c.`$caseCategoryColumn` AS case_category";
}

if ($casePriorityColumn) {
    $selectFields[] = "c.`$casePriorityColumn` AS case_priority";
}

if ($caseStatusColumn) {
    $selectFields[] = "c.`$caseStatusColumn` AS case_status";
}

$sql = "
    SELECT
        " . implode(",\n", $selectFields) . "

    FROM case_followups cf

    INNER JOIN cases c
        ON c.`$casePK` = cf.`$followupCaseFK`

    $studentJoin
    $counselorJoin

    $whereSQL

    ORDER BY
        CASE
            WHEN cf.`$followupStatusColumn` = 'scheduled'
             AND cf.`$followupDateColumn` < NOW()
            THEN 0

            WHEN cf.`$followupStatusColumn` = 'scheduled'
            THEN 1

            ELSE 2
        END,

        cf.`$followupDateColumn` ASC

    LIMIT $limit OFFSET $offset
";

$stmt = $db->prepare($sql);

if (!$stmt) {
    die('Unable to prepare follow-up listing query.');
}

adminFollowupBindParams(
    $stmt,
    $types,
    $params
);

$stmt->execute();

$result = $stmt->get_result();

$followups = [];

while ($row = $result->fetch_assoc()) {
    $followups[] = $row;
}

$stmt->close();

// ------------------------------------------------------------
// SHARED ADMIN LAYOUT
// ------------------------------------------------------------
include __DIR__ . '/../includes/header.php';
include __DIR__ . '/../includes/sidebar.php';
include __DIR__ . '/../includes/navbar.php';

?>

<style>
/* =========================================================
   ADMIN FOLLOW-UP MONITORING
========================================================= */

.admin-followup-summary {
    display: grid;
    grid-template-columns: repeat(3, minmax(0, 1fr));
    gap: 18px;
    margin-bottom: 25px;
}

.admin-followup-filter {
    display: grid;
    grid-template-columns: 2fr 1fr;
    gap: 15px;
    align-items: end;
    padding: 20px;
}

.admin-followup-filter label {
    display: block;
    margin-bottom: 7px;
    color: #555;
    font-size: 13px;
    font-weight: 600;
}

.admin-followup-filter .form-control {
    width: 100%;
}

.admin-followup-filter-actions {
    display: flex;
    gap: 10px;
    flex-wrap: wrap;
    padding: 0 20px 20px;
}

.admin-followup-table-wrap {
    width: 100%;
    overflow-x: auto;
}

.admin-followup-table-wrap .system-table {
    min-width: 1050px;
}

.admin-followup-status {
    display: inline-block;
    padding: 6px 11px;
    border-radius: 20px;
    font-size: 12px;
    font-weight: 600;
    white-space: nowrap;
}

.admin-followup-status.scheduled {
    background: #dbeafe;
    color: #1d4ed8;
}

.admin-followup-status.completed {
    background: #d1fae5;
    color: #065f46;
}

.admin-followup-status.missed {
    background: #fef3c7;
    color: #92400e;
}

.admin-followup-status.cancelled {
    background: #fee2e2;
    color: #991b1b;
}

.admin-followup-overdue {
    display: block;
    color: #b91c1c;
    font-size: 11px;
    font-weight: 700;
    margin-top: 5px;
}

.admin-followup-view-btn {
    display: inline-flex;
    align-items: center;
    justify-content: center;
    gap: 7px;
    padding: 8px 13px;
    border: 1px solid #198754;
    background: transparent;
    color: #198754;
    border-radius: 7px;
    cursor: pointer;
    font-size: 12px;
    font-weight: 600;
    white-space: nowrap;
    transition: .2s;
}

.admin-followup-view-btn:hover {
    background: #198754;
    color: white;
}

.admin-followup-pagination {
    display: flex;
    justify-content: space-between;
    align-items: center;
    gap: 15px;
    flex-wrap: wrap;
    padding: 20px;
}

.admin-followup-pagination-links {
    display: flex;
    gap: 6px;
    align-items: center;
}

.admin-followup-pagination-links a,
.admin-followup-pagination-links span {
    display: inline-flex;
    justify-content: center;
    align-items: center;
    min-width: 36px;
    height: 36px;
    padding: 0 10px;
    border: 1px solid #d1d5db;
    border-radius: 7px;
    color: #374151;
    text-decoration: none;
}

.admin-followup-pagination-links .active {
    background: #198754;
    border-color: #198754;
    color: white;
}

.admin-followup-pagination-links .disabled {
    opacity: .5;
    pointer-events: none;
}

.admin-followup-modal {
    display: none;
    position: fixed;
    inset: 0;
    z-index: 9999;
    background: rgba(0, 0, 0, .55);
    padding: 20px;
    align-items: center;
    justify-content: center;
}

.admin-followup-modal-box {
    width: 100%;
    max-width: 800px;
    max-height: 90vh;
    overflow-y: auto;
    background: white;
    border-radius: 14px;
    box-shadow: 0 15px 50px rgba(0, 0, 0, .2);
}

.admin-followup-modal-header {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 15px;
    padding: 20px 25px;
    border-bottom: 1px solid #e5e7eb;
    position: sticky;
    top: 0;
    background: white;
    z-index: 2;
}

.admin-followup-modal-header h3 {
    margin: 0;
    color: #198754;
    font-size: 19px;
}

.admin-followup-close {
    border: none;
    background: none;
    color: #64748b;
    font-size: 28px;
    cursor: pointer;
}

.admin-followup-modal-body {
    padding: 25px;
}

.admin-followup-detail-grid {
    display: grid;
    grid-template-columns: repeat(2, minmax(0, 1fr));
    gap: 15px;
}

.admin-followup-detail {
    background: #f8f9fa;
    border-radius: 9px;
    padding: 15px;
    min-width: 0;
}

.admin-followup-detail label {
    display: block;
    margin-bottom: 7px;
    color: #777;
    font-size: 12px;
    font-weight: 600;
}

.admin-followup-detail div {
    color: #333;
    font-size: 14px;
    overflow-wrap: anywhere;
}

.admin-followup-notes-section {
    margin-top: 20px;
}

.admin-followup-notes-section h4 {
    margin-bottom: 10px;
    color: #198754;
    font-size: 15px;
}

.admin-followup-notes {
    padding: 17px;
    border: 1px solid #e5e7eb;
    border-radius: 9px;
    background: #fff;
    color: #374151;
    font-size: 14px;
    line-height: 1.7;
    white-space: pre-wrap;
    overflow-wrap: anywhere;
}

.admin-followup-empty {
    padding: 35px;
    text-align: center;
    color: #888;
}

@media (max-width: 900px) {
    .admin-followup-summary {
        grid-template-columns: repeat(2, minmax(0, 1fr));
    }
}

@media (max-width: 650px) {
    .admin-followup-summary {
        grid-template-columns: 1fr 1fr;
        gap: 12px;
    }

    .admin-followup-filter {
        grid-template-columns: 1fr;
    }

    .admin-followup-detail-grid {
        grid-template-columns: 1fr;
    }

    .admin-followup-modal {
        padding: 10px;
    }

    .admin-followup-modal-body {
        padding: 15px;
    }
}
</style>

<div class="main-wrapper">

    <div class="page-content">

        <!-- PAGE TITLE -->
        <div class="page-title">
            <h1>Follow-up Monitoring</h1>

            <p class="page-subtitle">
                Monitor scheduled, completed, missed, and cancelled
                student case follow-ups across all counselors.
            </p>
        </div>

        <!-- =================================================
             SUMMARY CARDS
        ================================================== -->
        <div class="admin-followup-summary">

            <div class="dashboard-card">
                <div class="dashboard-card-icon">
                    <i class="fas fa-calendar-alt"></i>
                </div>

                <div class="dashboard-card-label">
                    Total Follow-ups
                </div>

                <div class="dashboard-card-value">
                    <?= number_format($stats['total']) ?>
                </div>
            </div>

            <div class="dashboard-card">
                <div class="dashboard-card-icon">
                    <i class="fas fa-calendar-check"></i>
                </div>

                <div class="dashboard-card-label">
                    Upcoming
                </div>

                <div class="dashboard-card-value">
                    <?= number_format($stats['upcoming']) ?>
                </div>
            </div>

            <div class="dashboard-card">
                <div class="dashboard-card-icon">
                    <i class="fas fa-exclamation-circle"></i>
                </div>

                <div class="dashboard-card-label">
                    Overdue
                </div>

                <div class="dashboard-card-value">
                    <?= number_format($stats['overdue']) ?>
                </div>
            </div>

            <div class="dashboard-card">
                <div class="dashboard-card-icon">
                    <i class="fas fa-check-circle"></i>
                </div>

                <div class="dashboard-card-label">
                    Completed
                </div>

                <div class="dashboard-card-value">
                    <?= number_format($stats['completed']) ?>
                </div>
            </div>

            <div class="dashboard-card">
                <div class="dashboard-card-icon">
                    <i class="fas fa-clock"></i>
                </div>

                <div class="dashboard-card-label">
                    Missed
                </div>

                <div class="dashboard-card-value">
                    <?= number_format($stats['missed']) ?>
                </div>
            </div>

            <div class="dashboard-card">
                <div class="dashboard-card-icon">
                    <i class="fas fa-times-circle"></i>
                </div>

                <div class="dashboard-card-label">
                    Cancelled
                </div>

                <div class="dashboard-card-value">
                    <?= number_format($stats['cancelled']) ?>
                </div>
            </div>

        </div>

        <!-- =================================================
             FOLLOW-UP HISTORY
        ================================================== -->
        <div class="content-card">

            <div class="content-card-header">
                <div>
                    <h2 class="content-card-title">
                        <i class="fas fa-history"></i>
                        Follow-up History
                    </h2>

                    <p class="page-subtitle">
                        Review follow-up activities recorded by counselors.
                    </p>
                </div>
            </div>

            <!-- SEARCH AND FILTER -->
            <form method="GET">

                <div class="admin-followup-filter">

                    <div>
                        <label>Search Follow-ups</label>

                        <input
                            type="text"
                            name="search"
                            class="form-control"
                            placeholder="Follow-up ID, case, student, counselor..."
                            value="<?= adminFollowupEscape($search) ?>"
                        >
                    </div>

                    <div>
                        <label>Follow-up Status</label>

                        <select
                            name="status"
                            class="form-control"
                        >
                            <option value="">All Statuses</option>

                            <?php foreach ($validStatuses as $status): ?>

                                <option
                                    value="<?= adminFollowupEscape($status) ?>"
                                    <?= $statusFilter === $status ? 'selected' : '' ?>
                                >
                                    <?= adminFollowupEscape(
                                        adminFollowupStatusLabel($status)
                                    ) ?>
                                </option>

                            <?php endforeach; ?>

                        </select>
                    </div>

                </div>

                <div class="admin-followup-filter-actions">

                    <button
                        type="submit"
                        class="btn-primary-green"
                    >
                        <i class="fas fa-search"></i>
                        Search
                    </button>

                    <a
                        href="followups.php"
                        class="btn-outline-green"
                        style="text-decoration:none;"
                    >
                        <i class="fas fa-redo"></i>
                        Reset
                    </a>

                </div>

            </form>

            <!-- FOLLOW-UP TABLE -->
            <div class="admin-followup-table-wrap">

                <table class="system-table">

                    <thead>
                        <tr>
                            <th>ID</th>
                            <th>STUDENT</th>
                            <th>CASE</th>
                            <th>COUNSELOR</th>
                            <th>DATE &amp; TIME</th>
                            <th>METHOD</th>
                            <th>STATUS</th>
                            <th>ACTION</th>
                        </tr>
                    </thead>

                    <tbody>

                    <?php if (!empty($followups)): ?>

                        <?php foreach ($followups as $followup): ?>

                            <?php
                            $followupId = (int)$followup[$followupPK];

                            $followupStatus = (string)$followup[$followupStatusColumn];

                            $followupDateValue = $followup[$followupDateColumn] ?? '';

                            $isOverdue = (
                                $followupStatus === 'scheduled' &&
                                !empty($followupDateValue) &&
                                strtotime($followupDateValue) < time()
                            );

                            $followupData = [
                                'followup_id' => $followupId,
                                'case_id' => $followup['linked_case_id'] ?? '',
                                'student_name' => $followup['student_name'] ?? '',
                                'student_number' => $followup['student_number'] ?? '',
                                'counselor_name' => $followup['counselor_name'] ?? '',
                                'case_title' => $followup['case_title'] ?? '',
                                'case_category' => $followup['case_category'] ?? '',
                                'case_priority' => $followup['case_priority'] ?? '',
                                'case_status' => $followup['case_status'] ?? '',
                                'followup_date' => $followupDateValue,
                                'followup_method' => $followupMethodColumn
                                    ? ($followup[$followupMethodColumn] ?? '')
                                    : '',
                                'followup_notes' => $followupNotesColumn
                                    ? ($followup[$followupNotesColumn] ?? '')
                                    : '',
                                'followup_status' => $followupStatus,
                                'next_followup_date' => $nextDateColumn
                                    ? ($followup[$nextDateColumn] ?? '')
                                    : '',
                                'created_at' => $followup['created_at'] ?? '',
                                'updated_at' => $followup['updated_at'] ?? ''
                            ];

                            $encodedFollowup = json_encode(
                                $followupData,
                                JSON_HEX_TAG |
                                JSON_HEX_APOS |
                                JSON_HEX_QUOT |
                                JSON_HEX_AMP
                            );
                            ?>

                            <tr>

                                <td>
                                    <strong>
                                        #<?= $followupId ?>
                                    </strong>
                                </td>

                                <td>
                                    <strong>
                                        <?= adminFollowupEscape(
                                            $followup['student_name']
                                        ) ?>
                                    </strong>

                                    <br>

                                    <small>
                                        <?= adminFollowupEscape(
                                            $followup['student_number'] ?: 'N/A'
                                        ) ?>
                                    </small>
                                </td>

                                <td>
                                    <?= adminFollowupEscape(
                                        $followup['case_title'] ?? 'N/A'
                                    ) ?>

                                    <br>

                                    <small>
                                        Case #<?= (int)$followup['linked_case_id'] ?>

                                        <?php if (!empty($followup['case_priority'])): ?>
                                            · <?= adminFollowupEscape(
                                                ucfirst($followup['case_priority'])
                                            ) ?>
                                        <?php endif; ?>
                                    </small>
                                </td>

                                <td>
                                    <?= adminFollowupEscape(
                                        $followup['counselor_name']
                                    ) ?>
                                </td>

                                <td>
                                    <?= adminFollowupEscape(
                                        adminFollowupDate($followupDateValue)
                                    ) ?>
                                </td>

                                <td>
                                    <?= adminFollowupEscape(
                                        $followupMethodColumn
                                            ? ($followup[$followupMethodColumn] ?: 'Not specified')
                                            : 'Not specified'
                                    ) ?>
                                </td>

                                <td>

                                    <span class="admin-followup-status <?= adminFollowupEscape(
                                        adminFollowupStatusClass($followupStatus)
                                    ) ?>">
                                        <?= adminFollowupEscape(
                                            adminFollowupStatusLabel($followupStatus)
                                        ) ?>
                                    </span>

                                    <?php if ($isOverdue): ?>

                                        <span class="admin-followup-overdue">
                                            <i class="fas fa-exclamation-circle"></i>
                                            Overdue
                                        </span>

                                    <?php endif; ?>

                                </td>

                                <td>

                                    <button
                                        type="button"
                                        class="admin-followup-view-btn"
                                        onclick="adminViewFollowup(this)"
                                        data-followup="<?= adminFollowupEscape(
                                            $encodedFollowup
                                        ) ?>"
                                    >
                                        <i class="fas fa-eye"></i>
                                        View
                                    </button>

                                </td>

                            </tr>

                        <?php endforeach; ?>

                    <?php else: ?>

                        <tr>
                            <td colspan="8" class="text-center">

                                <div class="admin-followup-empty">

                                    <i
                                        class="fas fa-calendar-times"
                                        style="font-size:38px;color:#bbb;display:block;margin-bottom:12px;"
                                    ></i>

                                    <strong>No follow-ups found.</strong>

                                    <p>
                                        There are no follow-up records matching your search or filter.
                                    </p>

                                </div>

                            </td>
                        </tr>

                    <?php endif; ?>

                    </tbody>

                </table>

            </div>

            <!-- PAGINATION -->
            <div class="admin-followup-pagination">

                <div>
                    Showing
                    <?= $totalRows > 0 ? $offset + 1 : 0 ?>
                    -
                    <?= min($offset + $limit, $totalRows) ?>
                    of
                    <?= number_format($totalRows) ?>
                    follow-ups
                </div>

                <div class="admin-followup-pagination-links">

                    <?php
                    $queryParams = $_GET;
                    ?>

                    <?php if ($page > 1): ?>

                        <?php $queryParams['page'] = $page - 1; ?>

                        <a href="?<?= adminFollowupEscape(
                            http_build_query($queryParams)
                        ) ?>">
                            <i class="fas fa-chevron-left"></i>
                        </a>

                    <?php else: ?>

                        <span class="disabled">
                            <i class="fas fa-chevron-left"></i>
                        </span>

                    <?php endif; ?>

                    <?php
                    $startPage = max(1, $page - 2);
                    $endPage = min($totalPages, $page + 2);
                    ?>

                    <?php for ($p = $startPage; $p <= $endPage; $p++): ?>

                        <?php $queryParams['page'] = $p; ?>

                        <?php if ($p === $page): ?>

                            <span class="active">
                                <?= $p ?>
                            </span>

                        <?php else: ?>

                            <a href="?<?= adminFollowupEscape(
                                http_build_query($queryParams)
                            ) ?>">
                                <?= $p ?>
                            </a>

                        <?php endif; ?>

                    <?php endfor; ?>

                    <?php if ($page < $totalPages): ?>

                        <?php $queryParams['page'] = $page + 1; ?>

                        <a href="?<?= adminFollowupEscape(
                            http_build_query($queryParams)
                        ) ?>">
                            <i class="fas fa-chevron-right"></i>
                        </a>

                    <?php else: ?>

                        <span class="disabled">
                            <i class="fas fa-chevron-right"></i>
                        </span>

                    <?php endif; ?>

                </div>

            </div>

        </div>

    </div>

</div>

<!-- =========================================================
     FOLLOW-UP DETAILS MODAL
========================================================= -->
<div
    class="admin-followup-modal"
    id="adminFollowupDetailsModal"
>

    <div class="admin-followup-modal-box">

        <div class="admin-followup-modal-header">

            <h3>
                <i class="fas fa-calendar-check"></i>
                Follow-up Details
            </h3>

            <button
                type="button"
                class="admin-followup-close"
                onclick="adminCloseFollowup()"
            >
                &times;
            </button>

        </div>

        <div class="admin-followup-modal-body">

            <div class="admin-followup-detail-grid">

                <div class="admin-followup-detail">
                    <label>Follow-up ID</label>
                    <div id="afId"></div>
                </div>

                <div class="admin-followup-detail">
                    <label>Follow-up Status</label>
                    <div id="afStatus"></div>
                </div>

                <div class="admin-followup-detail">
                    <label>Student Name</label>
                    <div id="afStudent"></div>
                </div>

                <div class="admin-followup-detail">
                    <label>Student Number</label>
                    <div id="afStudentNumber"></div>
                </div>

                <div class="admin-followup-detail">
                    <label>Assigned Counselor</label>
                    <div id="afCounselor"></div>
                </div>

                <div class="admin-followup-detail">
                    <label>Case</label>
                    <div id="afCase"></div>
                </div>

                <div class="admin-followup-detail">
                    <label>Case Category</label>
                    <div id="afCategory"></div>
                </div>

                <div class="admin-followup-detail">
                    <label>Case Priority</label>
                    <div id="afPriority"></div>
                </div>

                <div class="admin-followup-detail">
                    <label>Follow-up Date &amp; Time</label>
                    <div id="afDate"></div>
                </div>

                <div class="admin-followup-detail">
                    <label>Follow-up Method</label>
                    <div id="afMethod"></div>
                </div>

                <div class="admin-followup-detail">
                    <label>Next Follow-up Date</label>
                    <div id="afNextDate"></div>
                </div>

                <div class="admin-followup-detail">
                    <label>Case Status</label>
                    <div id="afCaseStatus"></div>
                </div>

            </div>

            <div class="admin-followup-notes-section">

                <h4>Follow-up Notes / Outcome</h4>

                <div
                    class="admin-followup-notes"
                    id="afNotes"
                ></div>

            </div>

        </div>

    </div>

</div>

<script>
// ============================================================
// FOLLOW-UP DETAILS
// ============================================================

function adminFollowupSetText(id, value) {

    const element = document.getElementById(id);

    if (!element) {
        return;
    }

    element.textContent =
        value === null || value === undefined || value === ''
            ? 'N/A'
            : value;
}

function adminFollowupFormatDate(value) {

    if (!value) {
        return 'N/A';
    }

    const date = new Date(
        String(value).replace(' ', 'T')
    );

    if (Number.isNaN(date.getTime())) {
        return value;
    }

    return date.toLocaleString(undefined, {
        year: 'numeric',
        month: 'short',
        day: '2-digit',
        hour: '2-digit',
        minute: '2-digit'
    });
}

function adminViewFollowup(button) {

    let data;

    try {
        data = JSON.parse(button.dataset.followup);
    } catch (error) {
        console.error('Unable to load follow-up details:', error);
        return;
    }

    adminFollowupSetText(
        'afId',
        '#' + data.followup_id
    );

    adminFollowupSetText(
        'afStatus',
        data.followup_status
            ? data.followup_status
                .replace(/_/g, ' ')
                .replace(/\b\w/g, c => c.toUpperCase())
            : 'N/A'
    );

    adminFollowupSetText('afStudent', data.student_name);
    adminFollowupSetText('afStudentNumber', data.student_number);
    adminFollowupSetText('afCounselor', data.counselor_name);

    adminFollowupSetText(
        'afCase',
        data.case_title
            ? data.case_title + ' (#' + data.case_id + ')'
            : 'Case #' + data.case_id
    );

    adminFollowupSetText('afCategory', data.case_category);

    adminFollowupSetText(
        'afPriority',
        data.case_priority
            ? data.case_priority.charAt(0).toUpperCase() +
              data.case_priority.slice(1)
            : 'N/A'
    );

    adminFollowupSetText(
        'afDate',
        adminFollowupFormatDate(data.followup_date)
    );

    adminFollowupSetText('afMethod', data.followup_method);

    adminFollowupSetText(
        'afNextDate',
        adminFollowupFormatDate(data.next_followup_date)
    );

    adminFollowupSetText(
        'afCaseStatus',
        data.case_status
            ? data.case_status
                .replace(/_/g, ' ')
                .replace(/\b\w/g, c => c.toUpperCase())
            : 'N/A'
    );

    adminFollowupSetText(
        'afNotes',
        data.followup_notes || 'No follow-up notes recorded.'
    );

    document.getElementById(
        'adminFollowupDetailsModal'
    ).style.display = 'flex';
}

function adminCloseFollowup() {

    document.getElementById(
        'adminFollowupDetailsModal'
    ).style.display = 'none';
}

// Close modal by clicking outside.
document.addEventListener('click', function(event) {

    const modal = document.getElementById(
        'adminFollowupDetailsModal'
    );

    if (event.target === modal) {
        adminCloseFollowup();
    }
});

// Close modal using Escape.
document.addEventListener('keydown', function(event) {

    if (event.key === 'Escape') {
        adminCloseFollowup();
    }
});
</script>

<?php include __DIR__ . '/../includes/footer.php'; ?>
