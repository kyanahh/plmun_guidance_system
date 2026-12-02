
<?php
// =========================================================
// ADMIN CASE MONITORING
// File: admin/cases.php
// =========================================================

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/auth.php';

$activePage = 'cases';

requireLogin();
requireRole('administrator');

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
} elseif (isset($db_connection) && $db_connection instanceof mysqli) {
    $db = $db_connection;
}

if (!$db) {
    die('Database connection was not found.');
}

// ---------------------------------------------------------
// HELPERS
// ---------------------------------------------------------
function adminCaseEscape($value): string
{
    return htmlspecialchars((string)($value ?? ''), ENT_QUOTES, 'UTF-8');
}

function adminCaseColumns(mysqli $db, string $table): array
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

function adminCasePickColumn(array $columns, array $choices): ?string
{
    foreach ($choices as $choice) {
        if (in_array($choice, $columns, true)) {
            return $choice;
        }
    }

    return null;
}

function adminCaseNameExpression(array $columns, string $alias): string
{
    $parts = [];

    $first = adminCasePickColumn(
        $columns,
        ['first_name', 'firstname', 'fname']
    );

    $middle = adminCasePickColumn(
        $columns,
        ['middle_name', 'middlename', 'mname']
    );

    $last = adminCasePickColumn(
        $columns,
        ['last_name', 'lastname', 'lname']
    );

    $suffix = adminCasePickColumn(
        $columns,
        ['suffix']
    );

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

function adminCaseBindParams(
    mysqli_stmt $stmt,
    string $types,
    array &$params
): bool {

    if (empty($params)) {
        return true;
    }

    $arguments = [];
    $arguments[] = &$types;

    foreach ($params as $key => &$value) {
        $arguments[] = &$value;
    }

    return call_user_func_array(
        [$stmt, 'bind_param'],
        $arguments
    );
}

function adminCaseDate($value, string $format = 'M d, Y h:i A'): string
{
    if (empty($value)) {
        return 'N/A';
    }

    $timestamp = strtotime($value);

    if (!$timestamp) {
        return 'N/A';
    }

    return date($format, $timestamp);
}

function adminCaseStatusLabel(string $status): string
{
    return ucwords(str_replace('_', ' ', $status));
}

function adminCaseStatusClass(string $status): string
{
    $classes = [
        'open'       => 'open',
        'ongoing'    => 'ongoing',
        'on_hold'    => 'on-hold',
        'closed'     => 'closed',
        'scheduled'  => 'scheduled',
        'completed'  => 'completed',
        'missed'     => 'missed',
        'cancelled'  => 'cancelled'
    ];

    return $classes[$status] ?? 'default';
}

// ---------------------------------------------------------
// DATABASE SCHEMA
// ---------------------------------------------------------
$caseColumns = adminCaseColumns($db, 'cases');
$studentColumns = adminCaseColumns($db, 'student_profiles');
$staffColumns = adminCaseColumns($db, 'staff_profiles');
$userColumns = adminCaseColumns($db, 'users');
$followupColumns = adminCaseColumns($db, 'case_followups');

$casePK = adminCasePickColumn($caseColumns, ['case_id']);
$studentFK = adminCasePickColumn($caseColumns, ['student_id']);
$counselorFK = adminCasePickColumn($caseColumns, ['counselor_id']);

$studentPK = adminCasePickColumn($studentColumns, ['student_id']);
$studentUserFK = adminCasePickColumn($studentColumns, ['user_id']);

$staffPK = adminCasePickColumn($staffColumns, ['staff_id']);
$staffUserFK = adminCasePickColumn($staffColumns, ['user_id']);

$userPK = adminCasePickColumn($userColumns, ['user_id', 'id']);

$titleColumn = adminCasePickColumn($caseColumns, ['case_title']);
$categoryColumn = adminCasePickColumn($caseColumns, ['case_category']);
$descriptionColumn = adminCasePickColumn($caseColumns, ['case_description']);
$priorityColumn = adminCasePickColumn($caseColumns, ['case_priority']);
$statusColumn = adminCasePickColumn($caseColumns, ['case_status']);

if (
    !$casePK ||
    !$studentFK ||
    !$counselorFK ||
    !$studentPK ||
    !$staffPK ||
    !$titleColumn ||
    !$statusColumn
) {
    die('The cases table or related profile tables are missing required columns.');
}

if (empty($followupColumns)) {
    die('The case_followups table does not exist or has no accessible columns.');
}

$followupPK = adminCasePickColumn($followupColumns, ['followup_id']);
$followupCaseFK = adminCasePickColumn($followupColumns, ['case_id']);
$followupDateColumn = adminCasePickColumn($followupColumns, ['followup_date']);
$followupMethodColumn = adminCasePickColumn($followupColumns, ['followup_method']);
$followupNotesColumn = adminCasePickColumn($followupColumns, ['followup_notes']);
$followupStatusColumn = adminCasePickColumn($followupColumns, ['followup_status']);

if (
    !$followupPK ||
    !$followupCaseFK ||
    !$followupDateColumn ||
    !$followupStatusColumn
) {
    die('The case_followups table is missing required columns.');
}

// ---------------------------------------------------------
// STUDENT AND COUNSELOR NAME EXPRESSIONS
// ---------------------------------------------------------
$studentName = adminCaseNameExpression($studentColumns, 'sp');
$counselorName = adminCaseNameExpression($staffColumns, 'sf');

$studentJoin = "
    LEFT JOIN student_profiles sp
        ON sp.`$studentPK` = c.`$studentFK`
";

$counselorJoin = "
    LEFT JOIN staff_profiles sf
        ON sf.`$staffPK` = c.`$counselorFK`
";

// Fallback to users table when profile tables do not
// contain name fields.
if ($studentName === "'Unknown'" && $studentUserFK && $userPK) {
    $studentJoin .= "
        LEFT JOIN users su
            ON su.`$userPK` = sp.`$studentUserFK`
    ";

    $studentName = adminCaseNameExpression($userColumns, 'su');
}

if ($counselorName === "'Unknown'" && $staffUserFK && $userPK) {
    $counselorJoin .= "
        LEFT JOIN users cu
            ON cu.`$userPK` = sf.`$staffUserFK`
    ";

    $counselorName = adminCaseNameExpression($userColumns, 'cu');
}

$studentNumberColumn = adminCasePickColumn(
    $studentColumns,
    ['student_number', 'student_no', 'studentnum']
);

$studentNumber = $studentNumberColumn
    ? "COALESCE(sp.`$studentNumberColumn`, '')"
    : "''";

// ---------------------------------------------------------
// SEARCH AND FILTERS
// ---------------------------------------------------------
$search = trim($_GET['search'] ?? '');
$statusFilter = trim($_GET['status'] ?? '');
$priorityFilter = trim($_GET['priority'] ?? '');
$categoryFilter = trim($_GET['category'] ?? '');

$validStatuses = [
    'open',
    'ongoing',
    'on_hold',
    'closed'
];

$validPriorities = [
    'low',
    'medium',
    'high',
    'urgent'
];

if (!in_array($statusFilter, $validStatuses, true)) {
    $statusFilter = '';
}

if (!in_array($priorityFilter, $validPriorities, true)) {
    $priorityFilter = '';
}

// ---------------------------------------------------------
// WHERE CONDITIONS
// ---------------------------------------------------------
$whereConditions = [];
$params = [];
$types = '';

if ($statusFilter !== '') {
    $whereConditions[] = "c.`$statusColumn` = ?";
    $params[] = $statusFilter;
    $types .= 's';
}

if ($priorityFilter !== '' && $priorityColumn) {
    $whereConditions[] = "c.`$priorityColumn` = ?";
    $params[] = $priorityFilter;
    $types .= 's';
}

if ($categoryFilter !== '' && $categoryColumn) {
    $whereConditions[] = "c.`$categoryColumn` = ?";
    $params[] = $categoryFilter;
    $types .= 's';
}

if ($search !== '') {
    $searchConditions = [];

    $searchConditions[] = "CAST(c.`$casePK` AS CHAR) LIKE ?";
    $params[] = "%$search%";
    $types .= 's';

    $searchConditions[] = "c.`$titleColumn` LIKE ?";
    $params[] = "%$search%";
    $types .= 's';

    $searchConditions[] = "$studentName LIKE ?";
    $params[] = "%$search%";
    $types .= 's';

    $searchConditions[] = "$counselorName LIKE ?";
    $params[] = "%$search%";
    $types .= 's';

    $searchConditions[] = "$studentNumber LIKE ?";
    $params[] = "%$search%";
    $types .= 's';

    $whereConditions[] = '(' . implode(' OR ', $searchConditions) . ')';
}

$whereSQL = !empty($whereConditions)
    ? 'WHERE ' . implode(' AND ', $whereConditions)
    : '';

// ---------------------------------------------------------
// SUMMARY CARDS
// System-wide counts, independent of active filters.
// ---------------------------------------------------------
$stats = [
    'total' => 0,
    'open' => 0,
    'ongoing' => 0,
    'on_hold' => 0,
    'closed' => 0
];

$statsSQL = "
    SELECT
        COUNT(*) AS total,
        SUM(CASE WHEN `$statusColumn` = 'open' THEN 1 ELSE 0 END) AS open_count,
        SUM(CASE WHEN `$statusColumn` = 'ongoing' THEN 1 ELSE 0 END) AS ongoing_count,
        SUM(CASE WHEN `$statusColumn` = 'on_hold' THEN 1 ELSE 0 END) AS hold_count,
        SUM(CASE WHEN `$statusColumn` = 'closed' THEN 1 ELSE 0 END) AS closed_count
    FROM cases
";

$statsResult = $db->query($statsSQL);

if ($statsResult) {
    $row = $statsResult->fetch_assoc();

    $stats['total'] = (int)($row['total'] ?? 0);
    $stats['open'] = (int)($row['open_count'] ?? 0);
    $stats['ongoing'] = (int)($row['ongoing_count'] ?? 0);
    $stats['on_hold'] = (int)($row['hold_count'] ?? 0);
    $stats['closed'] = (int)($row['closed_count'] ?? 0);
}

// ---------------------------------------------------------
// CATEGORY OPTIONS
// ---------------------------------------------------------
$categories = [];

if ($categoryColumn) {
    $categoryResult = $db->query("
        SELECT DISTINCT `$categoryColumn` AS category
        FROM cases
        WHERE `$categoryColumn` IS NOT NULL
          AND `$categoryColumn` != ''
        ORDER BY `$categoryColumn` ASC
    ");

    if ($categoryResult) {
        while ($row = $categoryResult->fetch_assoc()) {
            $categories[] = $row['category'];
        }
    }
}

// ---------------------------------------------------------
// PAGINATION
// ---------------------------------------------------------
$page = max(1, (int)($_GET['page'] ?? 1));
$limit = 10;
$offset = ($page - 1) * $limit;

// ---------------------------------------------------------
// TOTAL FILTERED CASES
// ---------------------------------------------------------
$countSQL = "
    SELECT COUNT(*) AS total
    FROM cases c
    $studentJoin
    $counselorJoin
    $whereSQL
";

$countStmt = $db->prepare($countSQL);

if (!$countStmt) {
    die('Unable to prepare case count query.');
}

adminCaseBindParams($countStmt, $types, $params);
$countStmt->execute();

$countRow = $countStmt->get_result()->fetch_assoc();
$totalCases = (int)($countRow['total'] ?? 0);

$countStmt->close();

$totalPages = max(1, (int)ceil($totalCases / $limit));

if ($page > $totalPages) {
    $page = $totalPages;
    $offset = ($page - 1) * $limit;
}

// ---------------------------------------------------------
// FETCH CASES
// ---------------------------------------------------------
$cases = [];

$selectFields = [
    "c.*",
    "$studentName AS student_name",
    "$studentNumber AS student_number",
    "$counselorName AS counselor_name"
];

$sql = "
    SELECT
        " . implode(",\n", $selectFields) . "
    FROM cases c
    $studentJoin
    $counselorJoin
    $whereSQL
    ORDER BY c.`$casePK` DESC
    LIMIT $limit OFFSET $offset
";

$stmt = $db->prepare($sql);

if (!$stmt) {
    die('Unable to prepare case listing query.');
}

adminCaseBindParams($stmt, $types, $params);
$stmt->execute();

$result = $stmt->get_result();

while ($row = $result->fetch_assoc()) {
    $cases[] = $row;
}

$stmt->close();

// ---------------------------------------------------------
// FETCH FOLLOW-UP HISTORY FOR DISPLAYED CASES
// ---------------------------------------------------------
$followupsByCase = [];

$caseIds = array_map(
    static fn($case) => (int)$case[$casePK],
    $cases
);

if (!empty($caseIds)) {
    $placeholders = implode(
        ',',
        array_fill(0, count($caseIds), '?')
    );

    $followupSelect = "
        cf.*,
        c.`$casePK` AS linked_case_id
    ";

    $followupSQL = "
        SELECT $followupSelect
        FROM case_followups cf
        INNER JOIN cases c
            ON c.`$casePK` = cf.`$followupCaseFK`
        WHERE c.`$casePK` IN ($placeholders)
        ORDER BY cf.`$followupDateColumn` DESC
    ";

    $followupStmt = $db->prepare($followupSQL);

    if ($followupStmt) {
        $followupTypes = str_repeat('i', count($caseIds));
        $followupParams = $caseIds;

        adminCaseBindParams(
            $followupStmt,
            $followupTypes,
            $followupParams
        );

        $followupStmt->execute();
        $followupResult = $followupStmt->get_result();

        while ($followup = $followupResult->fetch_assoc()) {
            $linkedCaseId = (int)$followup['linked_case_id'];

            $followupsByCase[$linkedCaseId][] = $followup;
        }

        $followupStmt->close();
    }
}

// ---------------------------------------------------------
// SHARED ADMIN LAYOUT
// ---------------------------------------------------------
include __DIR__ . '/../includes/header.php';
include __DIR__ . '/../includes/sidebar.php';
include __DIR__ . '/../includes/navbar.php';

?>

<style>
/* =========================================================
   ADMIN CASE MONITORING
========================================================= */

.admin-cases-grid {
    display: grid;
    grid-template-columns: repeat(5, minmax(0, 1fr));
    gap: 18px;
    margin-bottom: 25px;
}

.admin-case-filter {
    display: grid;
    grid-template-columns: 2fr repeat(3, 1fr);
    gap: 15px;
    align-items: end;
    padding: 20px;
}

.admin-case-filter .filter-group label {
    display: block;
    margin-bottom: 7px;
    font-size: 13px;
    font-weight: 600;
    color: #555;
}

.admin-case-filter .form-control {
    width: 100%;
}

.admin-case-filter-actions {
    display: flex;
    gap: 10px;
    flex-wrap: wrap;
    padding: 0 20px 20px;
}

.admin-case-table-wrapper {
    width: 100%;
    overflow-x: auto;
}

.admin-case-table-wrapper .system-table {
    min-width: 1150px;
}

.admin-case-badge {
    display: inline-flex;
    align-items: center;
    gap: 6px;
    padding: 6px 11px;
    border-radius: 20px;
    font-size: 12px;
    font-weight: 600;
    white-space: nowrap;
}

.admin-case-badge.open {
    background: #cff4fc;
    color: #055160;
}

.admin-case-badge.ongoing {
    background: #d1e7dd;
    color: #0f5132;
}

.admin-case-badge.on-hold {
    background: #fff3cd;
    color: #856404;
}

.admin-case-badge.closed {
    background: #e2e3e5;
    color: #41464b;
}

.admin-case-badge.low {
    background: #e2e3e5;
    color: #41464b;
}

.admin-case-badge.medium {
    background: #cff4fc;
    color: #055160;
}

.admin-case-badge.high {
    background: #fff3cd;
    color: #856404;
}

.admin-case-badge.urgent {
    background: #f8d7da;
    color: #842029;
}

.admin-case-badge.scheduled {
    background: #cff4fc;
    color: #055160;
}

.admin-case-badge.completed {
    background: #d1e7dd;
    color: #0f5132;
}

.admin-case-badge.missed {
    background: #f8d7da;
    color: #842029;
}

.admin-case-badge.cancelled {
    background: #e2e3e5;
    color: #41464b;
}

.admin-case-actions {
    display: flex;
    gap: 7px;
    flex-wrap: wrap;
}

.admin-case-action-btn {
    display: inline-flex;
    align-items: center;
    justify-content: center;
    gap: 7px;
    padding: 8px 12px;
    border: 1px solid #198754;
    background: transparent;
    color: #198754;
    border-radius: 7px;
    cursor: pointer;
    text-decoration: none;
    font-size: 12px;
    font-weight: 600;
    transition: .2s;
    white-space: nowrap;
}

.admin-case-action-btn:hover {
    background: #198754;
    color: white;
}

.admin-case-pagination {
    display: flex;
    justify-content: space-between;
    align-items: center;
    flex-wrap: wrap;
    gap: 15px;
    padding: 20px;
}

.admin-case-pagination-links {
    display: flex;
    align-items: center;
    gap: 5px;
}

.admin-case-pagination-links a,
.admin-case-pagination-links span {
    padding: 8px 12px;
    border: 1px solid #ddd;
    border-radius: 7px;
    text-decoration: none;
    color: #555;
}

.admin-case-pagination-links .active {
    background: #198754;
    color: white;
    border-color: #198754;
}

.admin-case-pagination-links .disabled {
    opacity: .5;
    pointer-events: none;
}

/* =========================================================
   MODALS
========================================================= */

.admin-case-modal {
    display: none;
    position: fixed;
    inset: 0;
    background: rgba(0, 0, 0, .55);
    z-index: 9999;
    align-items: center;
    justify-content: center;
    padding: 20px;
}

.admin-case-modal-content {
    background: #fff;
    width: 100%;
    max-width: 900px;
    max-height: 90vh;
    overflow-y: auto;
    border-radius: 15px;
    box-shadow: 0 15px 50px rgba(0, 0, 0, .2);
}

.admin-case-modal-header {
    padding: 20px 25px;
    display: flex;
    justify-content: space-between;
    align-items: center;
    border-bottom: 1px solid #eee;
    position: sticky;
    top: 0;
    background: white;
    z-index: 2;
}

.admin-case-modal-header h3 {
    margin: 0;
    font-size: 20px;
    color: #198754;
}

.admin-case-modal-close {
    border: none;
    background: none;
    font-size: 26px;
    cursor: pointer;
    color: #666;
}

.admin-case-modal-body {
    padding: 25px;
}

.admin-case-detail-grid {
    display: grid;
    grid-template-columns: repeat(2, minmax(0, 1fr));
    gap: 15px;
    margin-bottom: 20px;
}

.admin-case-detail-item {
    background: #f8f9fa;
    padding: 15px;
    border-radius: 10px;
    min-width: 0;
}

.admin-case-detail-item label {
    display: block;
    font-size: 12px;
    color: #777;
    font-weight: 600;
    margin-bottom: 7px;
}

.admin-case-detail-item div {
    font-size: 14px;
    color: #333;
    overflow-wrap: anywhere;
}

.admin-case-detail-section {
    margin-top: 20px;
}

.admin-case-detail-section h4 {
    margin-bottom: 10px;
    color: #198754;
    font-size: 15px;
}

.admin-case-detail-text {
    background: #f8f9fa;
    padding: 16px;
    border-radius: 10px;
    white-space: pre-wrap;
    overflow-wrap: break-word;
    font-size: 14px;
    line-height: 1.6;
    color: #333;
}

.admin-followup-list {
    display: flex;
    flex-direction: column;
    gap: 13px;
}

.admin-followup-item {
    border: 1px solid #e5e7eb;
    border-radius: 10px;
    padding: 16px;
    background: #fff;
}

.admin-followup-item h5 {
    margin: 0 0 9px;
    font-size: 14px;
    color: #198754;
}

.admin-followup-meta {
    display: flex;
    flex-wrap: wrap;
    gap: 12px;
    font-size: 12px;
    color: #64748b;
    margin-bottom: 10px;
}

.admin-followup-notes {
    white-space: pre-wrap;
    overflow-wrap: anywhere;
    font-size: 13px;
    line-height: 1.6;
    color: #444;
}

.admin-case-empty {
    padding: 30px;
    text-align: center;
    color: #888;
    background: #f8f9fa;
    border-radius: 10px;
}

@media (max-width: 1200px) {
    .admin-cases-grid {
        grid-template-columns: repeat(3, minmax(0, 1fr));
    }

    .admin-case-filter {
        grid-template-columns: repeat(2, minmax(0, 1fr));
    }
}

@media (max-width: 650px) {
    .admin-cases-grid {
        grid-template-columns: repeat(2, minmax(0, 1fr));
        gap: 12px;
    }

    .admin-case-filter {
        grid-template-columns: 1fr;
    }

    .admin-case-detail-grid {
        grid-template-columns: 1fr;
    }

    .admin-case-modal-body {
        padding: 15px;
    }

    .admin-case-modal {
        padding: 10px;
    }
}
</style>

<div class="main-wrapper">
    <div class="page-content">

        <!-- PAGE TITLE -->
        <div class="page-title">
            <h1>Case Monitoring</h1>
            <p class="page-subtitle">
                Monitor and review student cases managed by the Guidance and Counseling Office.
            </p>
        </div>

        <!-- =================================================
             SUMMARY CARDS
        ================================================== -->
        <div class="admin-cases-grid">

            <div class="dashboard-card">
                <div class="dashboard-card-icon">
                    <i class="fas fa-folder-open"></i>
                </div>
                <div class="dashboard-card-label">
                    Total Cases
                </div>
                <div class="dashboard-card-value">
                    <?= number_format($stats['total']) ?>
                </div>
            </div>

            <div class="dashboard-card">
                <div class="dashboard-card-icon">
                    <i class="fas fa-folder"></i>
                </div>
                <div class="dashboard-card-label">
                    Open Cases
                </div>
                <div class="dashboard-card-value">
                    <?= number_format($stats['open']) ?>
                </div>
            </div>

            <div class="dashboard-card">
                <div class="dashboard-card-icon">
                    <i class="fas fa-spinner"></i>
                </div>
                <div class="dashboard-card-label">
                    Ongoing Cases
                </div>
                <div class="dashboard-card-value">
                    <?= number_format($stats['ongoing']) ?>
                </div>
            </div>

            <div class="dashboard-card">
                <div class="dashboard-card-icon">
                    <i class="fas fa-pause-circle"></i>
                </div>
                <div class="dashboard-card-label">
                    On Hold
                </div>
                <div class="dashboard-card-value">
                    <?= number_format($stats['on_hold']) ?>
                </div>
            </div>

            <div class="dashboard-card">
                <div class="dashboard-card-icon">
                    <i class="fas fa-check-circle"></i>
                </div>
                <div class="dashboard-card-label">
                    Closed Cases
                </div>
                <div class="dashboard-card-value">
                    <?= number_format($stats['closed']) ?>
                </div>
            </div>

        </div>

        <!-- =================================================
             CASE MANAGEMENT
        ================================================== -->
        <div class="content-card">

            <div class="content-card-header">
                <div>
                    <h2 class="content-card-title">
                        <i class="fas fa-clipboard-list"></i>
                        Case History
                    </h2>
                    <p class="page-subtitle">
                        View and monitor all student cases and assigned counselors.
                    </p>
                </div>
            </div>

            <!-- FILTERS -->
            <form method="GET">

                <div class="admin-case-filter">

                    <div class="filter-group">
                        <label>Search Cases</label>
                        <input
                            type="text"
                            name="search"
                            class="form-control"
                            placeholder="Case ID, student, counselor, title..."
                            value="<?= adminCaseEscape($search) ?>"
                        >
                    </div>

                    <div class="filter-group">
                        <label>Case Status</label>
                        <select name="status" class="form-control">
                            <option value="">All Statuses</option>

                            <?php foreach ($validStatuses as $status): ?>
                                <option
                                    value="<?= adminCaseEscape($status) ?>"
                                    <?= $statusFilter === $status ? 'selected' : '' ?>
                                >
                                    <?= adminCaseEscape(adminCaseStatusLabel($status)) ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>

                    <div class="filter-group">
                        <label>Priority</label>
                        <select name="priority" class="form-control">
                            <option value="">All Priorities</option>

                            <?php foreach ($validPriorities as $priority): ?>
                                <option
                                    value="<?= adminCaseEscape($priority) ?>"
                                    <?= $priorityFilter === $priority ? 'selected' : '' ?>
                                >
                                    <?= ucfirst($priority) ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>

                    <div class="filter-group">
                        <label>Category</label>
                        <select name="category" class="form-control">
                            <option value="">All Categories</option>

                            <?php foreach ($categories as $category): ?>
                                <option
                                    value="<?= adminCaseEscape($category) ?>"
                                    <?= $categoryFilter === $category ? 'selected' : '' ?>
                                >
                                    <?= adminCaseEscape($category) ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>

                </div>

                <div class="admin-case-filter-actions">

                    <button type="submit" class="btn-primary-green">
                        <i class="fas fa-search"></i>
                        Search
                    </button>

                    <a
                        href="cases.php"
                        class="btn-outline-green"
                        style="text-decoration:none;"
                    >
                        <i class="fas fa-redo"></i>
                        Reset
                    </a>

                </div>

            </form>

            <!-- CASE TABLE -->
            <div class="admin-case-table-wrapper">

                <table class="system-table">

                    <thead>
                        <tr>
                            <th>CASE ID</th>
                            <th>STUDENT</th>
                            <th>STUDENT NUMBER</th>
                            <th>COUNSELOR</th>
                            <th>CASE TITLE</th>
                            <th>CATEGORY</th>
                            <th>PRIORITY</th>
                            <th>STATUS</th>
                            <th>DATE OPENED</th>
                            <th>ACTION</th>
                        </tr>
                    </thead>

                    <tbody>

                    <?php if (!empty($cases)): ?>

                        <?php foreach ($cases as $case): ?>

                            <?php
                            $caseId = (int)$case[$casePK];

                            $status = (string)$case[$statusColumn];

                            $priority = $priorityColumn
                                ? (string)$case[$priorityColumn]
                                : 'medium';

                            $caseFollowups = $followupsByCase[$caseId] ?? [];

                            $caseData = [
                                'case_id' => $caseId,
                                'student_name' => $case['student_name'],
                                'student_number' => $case['student_number'],
                                'counselor_name' => $case['counselor_name'],
                                'case_title' => $case[$titleColumn],
                                'case_category' => $categoryColumn
                                    ? $case[$categoryColumn]
                                    : '',
                                'case_description' => $descriptionColumn
                                    ? $case[$descriptionColumn]
                                    : '',
                                'case_priority' => $priority,
                                'case_status' => $status,
                                'date_opened' => $case['date_opened'] ?? '',
                                'date_closed' => $case['date_closed'] ?? '',
                                'counseling_record_id' => $case['counseling_record_id'] ?? null,
                                'created_at' => $case['created_at'] ?? '',
                                'updated_at' => $case['updated_at'] ?? ''
                            ];

                            $encodedCase = json_encode(
                                $caseData,
                                JSON_HEX_TAG |
                                JSON_HEX_APOS |
                                JSON_HEX_QUOT |
                                JSON_HEX_AMP
                            );

                            $encodedFollowups = json_encode(
                                $caseFollowups,
                                JSON_HEX_TAG |
                                JSON_HEX_APOS |
                                JSON_HEX_QUOT |
                                JSON_HEX_AMP
                            );
                            ?>

                            <tr>

                                <td>
                                    <strong>
                                        #<?= $caseId ?>
                                    </strong>
                                </td>

                                <td>
                                    <?= adminCaseEscape($case['student_name']) ?>
                                </td>

                                <td>
                                    <?= adminCaseEscape(
                                        $case['student_number'] ?: 'N/A'
                                    ) ?>
                                </td>

                                <td>
                                    <?= adminCaseEscape($case['counselor_name']) ?>
                                </td>

                                <td>
                                    <?= adminCaseEscape($case[$titleColumn]) ?>
                                </td>

                                <td>
                                    <?= adminCaseEscape(
                                        $categoryColumn
                                            ? ($case[$categoryColumn] ?: 'N/A')
                                            : 'N/A'
                                    ) ?>
                                </td>

                                <td>
                                    <span class="admin-case-badge <?= adminCaseEscape(adminCaseStatusClass($priority)) ?>">
                                        <?= adminCaseEscape(ucfirst($priority)) ?>
                                    </span>
                                </td>

                                <td>
                                    <span class="admin-case-badge <?= adminCaseEscape(adminCaseStatusClass($status)) ?>">
                                        <?= adminCaseEscape(adminCaseStatusLabel($status)) ?>
                                    </span>
                                </td>

                                <td>
                                    <?= adminCaseEscape(
                                        adminCaseDate(
                                            $case['date_opened'] ?? '',
                                            'M d, Y'
                                        )
                                    ) ?>
                                </td>

                                <td>
                                    <div class="admin-case-actions">

                                        <button
                                            type="button"
                                            class="admin-case-action-btn"
                                            onclick="adminOpenCase(this)"
                                            data-case="<?= adminCaseEscape($encodedCase) ?>"
                                        >
                                            <i class="fas fa-eye"></i>
                                            View
                                        </button>

                                        <button
                                            type="button"
                                            class="admin-case-action-btn"
                                            onclick="adminOpenFollowups(this)"
                                            data-followups="<?= adminCaseEscape($encodedFollowups) ?>"
                                        >
                                            <i class="fas fa-history"></i>
                                            Follow-ups (<?= count($caseFollowups) ?>)
                                        </button>

                                    </div>
                                </td>

                            </tr>

                        <?php endforeach; ?>

                    <?php else: ?>

                        <tr>
                            <td colspan="10" style="text-align:center;padding:40px;">

                                <i
                                    class="fas fa-folder-open"
                                    style="font-size:40px;color:#bbb;display:block;margin-bottom:12px;"
                                ></i>

                                <strong>No cases found.</strong>

                                <div style="color:#888;margin-top:5px;">
                                    Try adjusting your search or filters.
                                </div>

                            </td>
                        </tr>

                    <?php endif; ?>

                    </tbody>

                </table>

            </div>

            <!-- PAGINATION -->
            <div class="admin-case-pagination">

                <div>
                    Showing
                    <?= $totalCases > 0 ? $offset + 1 : 0 ?>
                    -
                    <?= min($offset + $limit, $totalCases) ?>
                    of
                    <?= number_format($totalCases) ?>
                    cases
                </div>

                <div class="admin-case-pagination-links">

                    <?php
                    $queryParams = $_GET;
                    ?>

                    <?php if ($page > 1): ?>

                        <?php $queryParams['page'] = $page - 1; ?>

                        <a href="?<?= adminCaseEscape(http_build_query($queryParams)) ?>">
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

                            <span class="active"><?= $p ?></span>

                        <?php else: ?>

                            <a href="?<?= adminCaseEscape(http_build_query($queryParams)) ?>">
                                <?= $p ?>
                            </a>

                        <?php endif; ?>

                    <?php endfor; ?>

                    <?php if ($page < $totalPages): ?>

                        <?php $queryParams['page'] = $page + 1; ?>

                        <a href="?<?= adminCaseEscape(http_build_query($queryParams)) ?>">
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
     CASE DETAILS MODAL
========================================================= -->
<div class="admin-case-modal" id="adminCaseModal">

    <div class="admin-case-modal-content">

        <div class="admin-case-modal-header">

            <h3>
                <i class="fas fa-folder-open"></i>
                Case Details
            </h3>

            <button
                type="button"
                class="admin-case-modal-close"
                onclick="adminCloseCase()"
            >
                &times;
            </button>

        </div>

        <div class="admin-case-modal-body">

            <div class="admin-case-detail-grid">

                <div class="admin-case-detail-item">
                    <label>Case ID</label>
                    <div id="acCaseId"></div>
                </div>

                <div class="admin-case-detail-item">
                    <label>Case Status</label>
                    <div id="acStatus"></div>
                </div>

                <div class="admin-case-detail-item">
                    <label>Student Name</label>
                    <div id="acStudent"></div>
                </div>

                <div class="admin-case-detail-item">
                    <label>Student Number</label>
                    <div id="acStudentNumber"></div>
                </div>

                <div class="admin-case-detail-item">
                    <label>Assigned Counselor</label>
                    <div id="acCounselor"></div>
                </div>

                <div class="admin-case-detail-item">
                    <label>Case Title</label>
                    <div id="acTitle"></div>
                </div>

                <div class="admin-case-detail-item">
                    <label>Category</label>
                    <div id="acCategory"></div>
                </div>

                <div class="admin-case-detail-item">
                    <label>Priority</label>
                    <div id="acPriority"></div>
                </div>

                <div class="admin-case-detail-item">
                    <label>Date Opened</label>
                    <div id="acDateOpened"></div>
                </div>

                <div class="admin-case-detail-item">
                    <label>Date Closed</label>
                    <div id="acDateClosed"></div>
                </div>

                <div class="admin-case-detail-item">
                    <label>Counseling Record Reference</label>
                    <div id="acRecord"></div>
                </div>

                <div class="admin-case-detail-item">
                    <label>Last Updated</label>
                    <div id="acUpdated"></div>
                </div>

            </div>

            <div class="admin-case-detail-section">
                <h4>Case Description</h4>
                <div
                    class="admin-case-detail-text"
                    id="acDescription"
                ></div>
            </div>

        </div>

    </div>

</div>

<!-- =========================================================
     FOLLOW-UP HISTORY MODAL
========================================================= -->
<div class="admin-case-modal" id="adminFollowupModal">

    <div class="admin-case-modal-content">

        <div class="admin-case-modal-header">

            <h3>
                <i class="fas fa-history"></i>
                Follow-up History
            </h3>

            <button
                type="button"
                class="admin-case-modal-close"
                onclick="adminCloseFollowups()"
            >
                &times;
            </button>

        </div>

        <div class="admin-case-modal-body">

            <div
                id="adminFollowupContainer"
                class="admin-followup-list"
            ></div>

        </div>

    </div>

</div>

<script>
// =========================================================
// CASE DETAILS MODAL
// =========================================================
function adminSetCaseText(id, value) {
    const element = document.getElementById(id);

    if (!element) {
        return;
    }

    element.textContent =
        value === null || value === undefined || value === ''
            ? 'N/A'
            : value;
}

function adminOpenCase(button) {

    let record;

    try {
        record = JSON.parse(button.dataset.case);
    } catch (error) {
        console.error('Unable to load case details:', error);
        return;
    }

    adminSetCaseText(
        'acCaseId',
        '#' + record.case_id
    );

    adminSetCaseText(
        'acStatus',
        record.case_status
            ? record.case_status.replace(/_/g, ' ').replace(/\b\w/g, c => c.toUpperCase())
            : 'N/A'
    );

    adminSetCaseText('acStudent', record.student_name);
    adminSetCaseText('acStudentNumber', record.student_number);
    adminSetCaseText('acCounselor', record.counselor_name);
    adminSetCaseText('acTitle', record.case_title);
    adminSetCaseText('acCategory', record.case_category);
    adminSetCaseText('acPriority', record.case_priority);
    adminSetCaseText('acDateOpened', record.date_opened);
    adminSetCaseText('acDateClosed', record.date_closed);

    adminSetCaseText(
        'acRecord',
        record.counseling_record_id
            ? '#' + record.counseling_record_id
            : 'Not linked'
    );

    adminSetCaseText('acUpdated', record.updated_at);
    adminSetCaseText('acDescription', record.case_description);

    document.getElementById('adminCaseModal').style.display = 'flex';
}

function adminCloseCase() {
    document.getElementById('adminCaseModal').style.display = 'none';
}

// =========================================================
// FOLLOW-UP HISTORY MODAL
// =========================================================
function adminOpenFollowups(button) {

    let followups;

    try {
        followups = JSON.parse(button.dataset.followups);
    } catch (error) {
        console.error('Unable to load follow-up history:', error);
        return;
    }

    const container = document.getElementById(
        'adminFollowupContainer'
    );

    container.replaceChildren();

    if (!Array.isArray(followups) || followups.length === 0) {

        const empty = document.createElement('div');
        empty.className = 'admin-case-empty';
        empty.textContent = 'No follow-up records are available for this case.';

        container.appendChild(empty);

    } else {

        followups.forEach(function(item) {

            const card = document.createElement('div');
            card.className = 'admin-followup-item';

            const heading = document.createElement('h5');
            heading.textContent =
                'Follow-up #' + (item.followup_id ?? '');

            card.appendChild(heading);

            const meta = document.createElement('div');
            meta.className = 'admin-followup-meta';

            const date = document.createElement('span');
            date.textContent =
                'Date: ' + (item.followup_date ?? 'N/A');

            const method = document.createElement('span');
            method.textContent =
                'Method: ' + (item.followup_method || 'N/A');

            const status = document.createElement('span');
            status.textContent =
                'Status: ' +
                (item.followup_status || 'N/A')
                    .replace(/_/g, ' ')
                    .replace(/\b\w/g, c => c.toUpperCase());

            meta.appendChild(date);
            meta.appendChild(method);
            meta.appendChild(status);

            card.appendChild(meta);

            const notes = document.createElement('div');
            notes.className = 'admin-followup-notes';
            notes.textContent =
                item.followup_notes || 'No follow-up notes recorded.';

            card.appendChild(notes);

            container.appendChild(card);
        });
    }

    document.getElementById('adminFollowupModal').style.display = 'flex';
}

function adminCloseFollowups() {
    document.getElementById('adminFollowupModal').style.display = 'none';
}

// =========================================================
// MODAL EVENTS
// =========================================================
document.addEventListener('click', function(event) {

    const caseModal = document.getElementById('adminCaseModal');
    const followupModal = document.getElementById('adminFollowupModal');

    if (event.target === caseModal) {
        adminCloseCase();
    }

    if (event.target === followupModal) {
        adminCloseFollowups();
    }
});

document.addEventListener('keydown', function(event) {

    if (event.key === 'Escape') {
        adminCloseCase();
        adminCloseFollowups();
    }
});
</script>

<?php include __DIR__ . '/../includes/footer.php'; ?>
