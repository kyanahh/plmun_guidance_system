
<?php
// =========================================================
// ADMIN COUNSELING RECORDS
// File: admin/counseling-records.php
// =========================================================

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/auth.php';

$activePage = "counseling_records";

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
// HELPERS
// ---------------------------------------------------------
function counselingRecordEscape($value)
{
    return htmlspecialchars((string)($value ?? ''), ENT_QUOTES, 'UTF-8');
}

function counselingRecordTableExists(mysqli $db, string $table): bool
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

function counselingRecordColumns(mysqli $db, string $table): array
{
    if (!counselingRecordTableExists($db, $table)) {
        return [];
    }

    $result = $db->query("DESCRIBE `$table`");

    if (!$result) {
        return [];
    }

    $columns = [];

    while ($row = $result->fetch_assoc()) {
        $columns[] = $row['Field'];
    }

    return $columns;
}

function counselingRecordPickColumn(array $columns, array $candidates): ?string
{
    foreach ($candidates as $candidate) {
        if (in_array($candidate, $columns, true)) {
            return $candidate;
        }
    }

    return null;
}

function counselingRecordNameExpression(
    string $alias,
    array $columns
): string {

    $parts = [];

    foreach (['first_name', 'middle_name', 'last_name', 'suffix'] as $column) {

        if (!in_array($column, $columns, true)) {
            continue;
        }

        if ($column === 'middle_name' || $column === 'suffix') {
            $parts[] = "NULLIF($alias.`$column`, '')";
        } else {
            $parts[] = "$alias.`$column`";
        }
    }

    if (empty($parts)) {
        return "'Unknown'";
    }

    return "TRIM(CONCAT_WS(' ', " . implode(', ', $parts) . "))";
}

function counselingRecordBindParams(
    mysqli_stmt $stmt,
    string $types,
    array &$params
): bool {

    if (empty($params)) {
        return true;
    }

    $bindArguments = [];
    $bindArguments[] = &$types;

    foreach ($params as $key => &$value) {
        $bindArguments[] = &$value;
    }

    return call_user_func_array(
        [$stmt, 'bind_param'],
        $bindArguments
    );
}

function counselingRecordFormatDate($value, $format = 'M d, Y h:i A')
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

// ---------------------------------------------------------
// SCHEMA CHECK
// ---------------------------------------------------------
if (!counselingRecordTableExists($db, 'counseling_records')) {
    die('The counseling_records table does not exist.');
}

$recordColumns = counselingRecordColumns($db, 'counseling_records');

$studentColumns = counselingRecordColumns($db, 'student_profiles');
$staffColumns   = counselingRecordColumns($db, 'staff_profiles');
$userColumns    = counselingRecordColumns($db, 'users');

$studentPrimary = counselingRecordPickColumn(
    $studentColumns,
    ['student_id']
);

$studentUserFK = counselingRecordPickColumn(
    $studentColumns,
    ['user_id']
);

$studentNumberColumn = counselingRecordPickColumn(
    $studentColumns,
    ['student_number', 'student_no', 'studentnum']
);

$staffPrimary = counselingRecordPickColumn(
    $staffColumns,
    ['staff_id']
);

$staffUserFK = counselingRecordPickColumn(
    $staffColumns,
    ['user_id']
);

$userPrimary = counselingRecordPickColumn(
    $userColumns,
    ['user_id', 'id']
);

// ---------------------------------------------------------
// STUDENT JOIN
// ---------------------------------------------------------
$studentJoin = '';
$studentName = "'Unknown Student'";
$studentNumber = "''";

if ($studentPrimary) {

    $studentJoin = "
        LEFT JOIN student_profiles sp
            ON sp.`$studentPrimary` = cr.student_id
    ";

    $studentName = counselingRecordNameExpression(
        'sp',
        $studentColumns
    );

    if ($studentNumberColumn) {
        $studentNumber = "COALESCE(sp.`$studentNumberColumn`, '')";
    }

    // Fallback to users table if student_profiles
    // does not contain name fields.
    if (
        $studentUserFK &&
        $userPrimary &&
        $studentName === "'Unknown'"
    ) {

        $studentJoin .= "
            LEFT JOIN users su
                ON su.`$userPrimary` = sp.`$studentUserFK`
        ";

        $studentName = counselingRecordNameExpression(
            'su',
            $userColumns
        );
    }
}

// ---------------------------------------------------------
// COUNSELOR JOIN
// ---------------------------------------------------------
$counselorJoin = '';
$counselorName = "'Unknown Counselor'";

if ($staffPrimary) {

    $counselorJoin = "
        LEFT JOIN staff_profiles sf
            ON sf.`$staffPrimary` = cr.counselor_id
    ";

    $counselorName = counselingRecordNameExpression(
        'sf',
        $staffColumns
    );

    if (
        $staffUserFK &&
        $userPrimary &&
        $counselorName === "'Unknown'"
    ) {

        $counselorJoin .= "
            LEFT JOIN users cu
                ON cu.`$userPrimary` = sf.`$staffUserFK`
        ";

        $counselorName = counselingRecordNameExpression(
            'cu',
            $userColumns
        );
    }
}

// ---------------------------------------------------------
// SEARCH AND FILTERS
// ---------------------------------------------------------
$search = trim($_GET['search'] ?? '');
$confidentialityFilter = trim($_GET['confidentiality'] ?? '');
$sessionTypeFilter = trim($_GET['session_type'] ?? '');
$dateFrom = trim($_GET['date_from'] ?? '');
$dateTo = trim($_GET['date_to'] ?? '');

$page = max(1, (int)($_GET['page'] ?? 1));
$limit = 10;
$offset = ($page - 1) * $limit;

$whereConditions = [];
$params = [];
$types = '';

if ($confidentialityFilter !== '') {
    $whereConditions[] = "cr.confidentiality_level = ?";
    $params[] = $confidentialityFilter;
    $types .= 's';
}

if ($sessionTypeFilter !== '') {
    $whereConditions[] = "cr.session_type = ?";
    $params[] = $sessionTypeFilter;
    $types .= 's';
}

if ($dateFrom !== '') {
    $whereConditions[] = "DATE(cr.session_date) >= ?";
    $params[] = $dateFrom;
    $types .= 's';
}

if ($dateTo !== '') {
    $whereConditions[] = "DATE(cr.session_date) <= ?";
    $params[] = $dateTo;
    $types .= 's';
}

if ($search !== '') {

    $searchConditions = [];

    $searchConditions[] = "$studentName LIKE ?";
    $params[] = "%$search%";
    $types .= 's';

    if ($studentNumberColumn) {
        $searchConditions[] = "$studentNumber LIKE ?";
        $params[] = "%$search%";
        $types .= 's';
    }

    $searchConditions[] = "$counselorName LIKE ?";
    $params[] = "%$search%";
    $types .= 's';

    $searchConditions[] = "cr.session_type LIKE ?";
    $params[] = "%$search%";
    $types .= 's';

    $searchConditions[] = "CAST(cr.counseling_record_id AS CHAR) LIKE ?";
    $params[] = "%$search%";
    $types .= 's';

    $whereConditions[] = '(' . implode(' OR ', $searchConditions) . ')';
}

$whereSQL = !empty($whereConditions)
    ? 'WHERE ' . implode(' AND ', $whereConditions)
    : '';

// ---------------------------------------------------------
// SUMMARY CARDS
// ---------------------------------------------------------
$summary = [
    'total' => 0,
    'monthly' => 0,
    'confidential' => 0,
    'restricted' => 0
];

$summaryResult = $db->query("
    SELECT
        COUNT(*) AS total,
        SUM(
            CASE
                WHEN MONTH(session_date) = MONTH(CURRENT_DATE())
                AND YEAR(session_date) = YEAR(CURRENT_DATE())
                THEN 1 ELSE 0
            END
        ) AS monthly,
        SUM(
            CASE
                WHEN confidentiality_level = 'confidential'
                THEN 1 ELSE 0
            END
        ) AS confidential,
        SUM(
            CASE
                WHEN confidentiality_level = 'restricted'
                THEN 1 ELSE 0
            END
        ) AS restricted
    FROM counseling_records
");

if ($summaryResult) {
    $summary = $summaryResult->fetch_assoc();
}

// ---------------------------------------------------------
// SESSION TYPE OPTIONS
// ---------------------------------------------------------
$sessionTypes = [];

$result = $db->query("
    SELECT DISTINCT session_type
    FROM counseling_records
    WHERE session_type IS NOT NULL
      AND session_type != ''
    ORDER BY session_type ASC
");

if ($result) {
    while ($row = $result->fetch_assoc()) {
        $sessionTypes[] = $row['session_type'];
    }
}

// ---------------------------------------------------------
// TOTAL FILTERED RECORDS
// ---------------------------------------------------------
$totalFiltered = 0;

$countSQL = "
    SELECT COUNT(*) AS total
    FROM counseling_records cr
    $studentJoin
    $counselorJoin
    $whereSQL
";

$countStmt = $db->prepare($countSQL);

if ($countStmt) {

    counselingRecordBindParams(
        $countStmt,
        $types,
        $params
    );

    $countStmt->execute();

    $countResult = $countStmt->get_result();
    $countRow = $countResult->fetch_assoc();

    $totalFiltered = (int)($countRow['total'] ?? 0);

    $countStmt->close();
}

$totalPages = max(
    1,
    (int)ceil($totalFiltered / $limit)
);

if ($page > $totalPages) {
    $page = $totalPages;
    $offset = ($page - 1) * $limit;
}

// ---------------------------------------------------------
// FETCH COUNSELING RECORDS
// ---------------------------------------------------------
$records = [];

$sql = "
    SELECT
        cr.*,
        $studentName AS student_name,
        $studentNumber AS student_number,
        $counselorName AS counselor_name
    FROM counseling_records cr
    $studentJoin
    $counselorJoin
    $whereSQL
    ORDER BY cr.session_date DESC
    LIMIT $limit OFFSET $offset
";

$stmt = $db->prepare($sql);

if ($stmt) {

    counselingRecordBindParams(
        $stmt,
        $types,
        $params
    );

    $stmt->execute();

    $result = $stmt->get_result();

    while ($row = $result->fetch_assoc()) {
        $records[] = $row;
    }

    $stmt->close();
}

// ---------------------------------------------------------
// SHARED ADMIN LAYOUT
// ---------------------------------------------------------
include __DIR__ . '/../includes/header.php';
include __DIR__ . '/../includes/sidebar.php';
include __DIR__ . '/../includes/navbar.php';
?>

<style>
.counseling-records-grid {
    display: grid;
    grid-template-columns: repeat(4, minmax(0, 1fr));
    gap: 20px;
    margin-bottom: 25px;
}

.counseling-record-filter {
    display: grid;
    grid-template-columns: 2fr 1fr 1fr 1fr 1fr;
    gap: 15px;
    align-items: end;
    padding: 20px;
}

.counseling-record-filter .filter-group label {
    display: block;
    margin-bottom: 7px;
    font-size: 13px;
    font-weight: 600;
    color: #555;
}

.counseling-record-filter .form-control {
    width: 100%;
}

.counseling-record-actions {
    display: flex;
    gap: 10px;
    padding: 0 20px 20px;
}

.counseling-record-table-wrapper {
    overflow-x: auto;
}

.counseling-record-table-wrapper .system-table {
    min-width: 1000px;
}

.counseling-record-badge {
    display: inline-flex;
    align-items: center;
    gap: 6px;
    padding: 6px 11px;
    border-radius: 20px;
    font-size: 12px;
    font-weight: 600;
    white-space: nowrap;
}

.counseling-record-badge.confidential {
    background: #fff3cd;
    color: #856404;
}

.counseling-record-badge.restricted {
    background: #f8d7da;
    color: #842029;
}

.counseling-record-view-btn {
    display: inline-flex;
    align-items: center;
    gap: 7px;
    padding: 8px 13px;
    border: 1px solid #198754;
    background: transparent;
    color: #198754;
    border-radius: 7px;
    cursor: pointer;
    transition: .2s;
    font-size: 13px;
}

.counseling-record-view-btn:hover {
    background: #198754;
    color: white;
}

.counseling-record-modal {
    display: none;
    position: fixed;
    inset: 0;
    background: rgba(0,0,0,.55);
    z-index: 9999;
    align-items: center;
    justify-content: center;
    padding: 20px;
}

.counseling-record-modal-content {
    background: #fff;
    width: 100%;
    max-width: 850px;
    max-height: 90vh;
    overflow-y: auto;
    border-radius: 15px;
    box-shadow: 0 15px 50px rgba(0,0,0,.2);
}

.counseling-record-modal-header {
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

.counseling-record-modal-header h3 {
    margin: 0;
    font-size: 20px;
}

.counseling-record-modal-close {
    border: none;
    background: none;
    font-size: 26px;
    cursor: pointer;
    color: #666;
}

.counseling-record-modal-body {
    padding: 25px;
}

.counseling-record-detail-grid {
    display: grid;
    grid-template-columns: repeat(2, 1fr);
    gap: 18px;
    margin-bottom: 20px;
}

.counseling-record-detail-item {
    background: #f8f9fa;
    padding: 15px;
    border-radius: 10px;
}

.counseling-record-detail-item label {
    display: block;
    font-size: 12px;
    color: #777;
    font-weight: 600;
    margin-bottom: 7px;
}

.counseling-record-detail-item div {
    font-size: 14px;
    color: #333;
    word-break: break-word;
}

.counseling-record-detail-section {
    margin-top: 20px;
}

.counseling-record-detail-section h4 {
    margin-bottom: 10px;
    color: #198754;
    font-size: 15px;
}

.counseling-record-detail-text {
    background: #f8f9fa;
    padding: 16px;
    border-radius: 10px;
    white-space: pre-wrap;
    overflow-wrap: break-word;
    font-size: 14px;
    line-height: 1.6;
    color: #333;
}

.counseling-record-privacy-notice {
    background: #fff3cd;
    border: 1px solid #ffe69c;
    color: #664d03;
    border-radius: 9px;
    padding: 13px 15px;
    margin-bottom: 20px;
    font-size: 13px;
}

.counseling-record-pagination {
    display: flex;
    justify-content: space-between;
    align-items: center;
    flex-wrap: wrap;
    gap: 15px;
    padding: 20px;
}

.counseling-record-pagination-links {
    display: flex;
    align-items: center;
    gap: 5px;
}

.counseling-record-pagination-links a,
.counseling-record-pagination-links span {
    padding: 8px 12px;
    border: 1px solid #ddd;
    border-radius: 7px;
    text-decoration: none;
    color: #555;
}

.counseling-record-pagination-links .active {
    background: #198754;
    color: white;
    border-color: #198754;
}

.counseling-record-pagination-links .disabled {
    opacity: .5;
    pointer-events: none;
}

@media(max-width:1100px) {
    .counseling-records-grid {
        grid-template-columns: repeat(2, 1fr);
    }

    .counseling-record-filter {
        grid-template-columns: repeat(2, 1fr);
    }
}

@media(max-width:650px) {
    .counseling-records-grid {
        grid-template-columns: 1fr;
    }

    .counseling-record-filter {
        grid-template-columns: 1fr;
    }

    .counseling-record-detail-grid {
        grid-template-columns: 1fr;
    }

    .counseling-record-modal-body {
        padding: 15px;
    }
}
</style>

<div class="main-wrapper">
    <div class="page-content">

        <div class="page-title">
            <h1>Counseling Records</h1>
            <p class="page-subtitle">
                Monitor and review counseling session records maintained by counselors.
            </p>
        </div>

        <!-- SUMMARY CARDS -->
        <div class="counseling-records-grid">

            <div class="dashboard-card">
                <div class="dashboard-card-icon">
                    <i class="fas fa-file-medical"></i>
                </div>
                <div class="dashboard-card-label">
                    Total Records
                </div>
                <div class="dashboard-card-value">
                    <?= number_format((int)$summary['total']) ?>
                </div>
            </div>

            <div class="dashboard-card">
                <div class="dashboard-card-icon">
                    <i class="fas fa-calendar-alt"></i>
                </div>
                <div class="dashboard-card-label">
                    Records This Month
                </div>
                <div class="dashboard-card-value">
                    <?= number_format((int)$summary['monthly']) ?>
                </div>
            </div>

            <div class="dashboard-card">
                <div class="dashboard-card-icon">
                    <i class="fas fa-lock"></i>
                </div>
                <div class="dashboard-card-label">
                    Confidential Records
                </div>
                <div class="dashboard-card-value">
                    <?= number_format((int)$summary['confidential']) ?>
                </div>
            </div>

            <div class="dashboard-card">
                <div class="dashboard-card-icon">
                    <i class="fas fa-shield-alt"></i>
                </div>
                <div class="dashboard-card-label">
                    Restricted Records
                </div>
                <div class="dashboard-card-value">
                    <?= number_format((int)$summary['restricted']) ?>
                </div>
            </div>

        </div>

        <!-- RECORD MANAGEMENT -->
        <div class="content-card">

            <div class="content-card-header">
                <div>
                    <h2 class="content-card-title">
                        <i class="fas fa-clipboard-list"></i>
                        Counseling Record Management
                    </h2>
                </div>
            </div>

            <!-- FILTERS -->
            <form method="GET">

                <div class="counseling-record-filter">

                    <div class="filter-group">
                        <label>Search Records</label>
                        <input
                            type="text"
                            name="search"
                            class="form-control"
                            placeholder="Student, number, counselor, record ID..."
                            value="<?= counselingRecordEscape($search) ?>"
                        >
                    </div>

                    <div class="filter-group">
                        <label>Confidentiality</label>
                        <select name="confidentiality" class="form-control">
                            <option value="">All Levels</option>

                            <option value="confidential"
                                <?= $confidentialityFilter === 'confidential' ? 'selected' : '' ?>>
                                Confidential
                            </option>

                            <option value="restricted"
                                <?= $confidentialityFilter === 'restricted' ? 'selected' : '' ?>>
                                Restricted
                            </option>
                        </select>
                    </div>

                    <div class="filter-group">
                        <label>Session Type</label>
                        <select name="session_type" class="form-control">
                            <option value="">All Types</option>

                            <?php foreach ($sessionTypes as $type): ?>
                                <option value="<?= counselingRecordEscape($type) ?>"
                                    <?= $sessionTypeFilter === $type ? 'selected' : '' ?>>
                                    <?= counselingRecordEscape($type) ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>

                    <div class="filter-group">
                        <label>Date From</label>
                        <input
                            type="date"
                            name="date_from"
                            class="form-control"
                            value="<?= counselingRecordEscape($dateFrom) ?>"
                        >
                    </div>

                    <div class="filter-group">
                        <label>Date To</label>
                        <input
                            type="date"
                            name="date_to"
                            class="form-control"
                            value="<?= counselingRecordEscape($dateTo) ?>"
                        >
                    </div>

                </div>

                <div class="counseling-record-actions">

                    <button type="submit" class="btn-primary-green">
                        <i class="fas fa-search"></i>
                        Search
                    </button>

                    <a href="counseling-records.php"
                       class="btn-outline-green"
                       style="text-decoration:none;">
                        <i class="fas fa-redo"></i>
                        Reset
                    </a>

                </div>

            </form>

            <!-- TABLE -->
            <div class="counseling-record-table-wrapper">

                <table class="system-table">

                    <thead>
                        <tr>
                            <th>Record ID</th>
                            <th>Student</th>
                            <th>Student Number</th>
                            <th>Counselor</th>
                            <th>Session Date</th>
                            <th>Session Type</th>
                            <th>Confidentiality</th>
                            <th>Action</th>
                        </tr>
                    </thead>

                    <tbody>

                    <?php if (!empty($records)): ?>

                        <?php foreach ($records as $record): ?>

                            <tr>

                                <td>
                                    <strong>
                                        #<?= (int)$record['counseling_record_id'] ?>
                                    </strong>
                                </td>

                                <td>
                                    <?= counselingRecordEscape($record['student_name']) ?>
                                </td>

                                <td>
                                    <?= counselingRecordEscape($record['student_number'] ?: 'N/A') ?>
                                </td>

                                <td>
                                    <?= counselingRecordEscape($record['counselor_name']) ?>
                                </td>

                                <td>
                                    <?= counselingRecordEscape(
                                        counselingRecordFormatDate($record['session_date'])
                                    ) ?>
                                </td>

                                <td>
                                    <?= counselingRecordEscape($record['session_type'] ?: 'N/A') ?>
                                </td>

                                <td>

                                    <?php if ($record['confidentiality_level'] === 'restricted'): ?>

                                        <span class="counseling-record-badge restricted">
                                            <i class="fas fa-shield-alt"></i>
                                            Restricted
                                        </span>

                                    <?php else: ?>

                                        <span class="counseling-record-badge confidential">
                                            <i class="fas fa-lock"></i>
                                            Confidential
                                        </span>

                                    <?php endif; ?>

                                </td>

                                <td>

                                    <button
                                        type="button"
                                        class="counseling-record-view-btn"
                                        onclick="openCounselingRecordModal(this)"
                                        data-record="<?= counselingRecordEscape(
                                            json_encode(
                                                $record,
                                                JSON_HEX_TAG |
                                                JSON_HEX_APOS |
                                                JSON_HEX_QUOT |
                                                JSON_HEX_AMP
                                            )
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
                            <td colspan="8" style="text-align:center;padding:40px;">

                                <i class="fas fa-folder-open"
                                   style="font-size:40px;color:#bbb;display:block;margin-bottom:12px;"></i>

                                <strong>No counseling records found.</strong>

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
            <div class="counseling-record-pagination">

                <div>
                    Showing
                    <?= $totalFiltered > 0 ? $offset + 1 : 0 ?>
                    -
                    <?= min($offset + $limit, $totalFiltered) ?>
                    of
                    <?= number_format($totalFiltered) ?>
                    records
                </div>

                <div class="counseling-record-pagination-links">

                    <?php
                    $queryParams = $_GET;
                    ?>

                    <!-- PREVIOUS -->
                    <?php if ($page > 1): ?>

                        <?php
                        $queryParams['page'] = $page - 1;
                        ?>

                        <a href="?<?= counselingRecordEscape(
                            http_build_query($queryParams)
                        ) ?>">
                            <i class="fas fa-chevron-left"></i>
                        </a>

                    <?php else: ?>

                        <span class="disabled">
                            <i class="fas fa-chevron-left"></i>
                        </span>

                    <?php endif; ?>

                    <!-- PAGE NUMBERS -->
                    <?php
                    $startPage = max(1, $page - 2);
                    $endPage = min($totalPages, $page + 2);
                    ?>

                    <?php for ($p = $startPage; $p <= $endPage; $p++): ?>

                        <?php
                        $queryParams['page'] = $p;
                        ?>

                        <?php if ($p === $page): ?>

                            <span class="active">
                                <?= $p ?>
                            </span>

                        <?php else: ?>

                            <a href="?<?= counselingRecordEscape(
                                http_build_query($queryParams)
                            ) ?>">
                                <?= $p ?>
                            </a>

                        <?php endif; ?>

                    <?php endfor; ?>

                    <!-- NEXT -->
                    <?php if ($page < $totalPages): ?>

                        <?php
                        $queryParams['page'] = $page + 1;
                        ?>

                        <a href="?<?= counselingRecordEscape(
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

<!-- =======================================================
     VIEW COUNSELING RECORD MODAL
======================================================= -->
<div class="counseling-record-modal" id="counselingRecordModal">

    <div class="counseling-record-modal-content">

        <div class="counseling-record-modal-header">

            <h3>
                <i class="fas fa-file-medical"></i>
                Counseling Record Details
            </h3>

            <button
                type="button"
                class="counseling-record-modal-close"
                onclick="closeCounselingRecordModal()"
            >
                &times;
            </button>

        </div>

        <div class="counseling-record-modal-body">

            <div class="counseling-record-privacy-notice">
                <i class="fas fa-lock"></i>
                This record contains sensitive counseling information.
                Access and handling must follow institutional privacy
                policies and applicable data privacy requirements.
            </div>

            <div class="counseling-record-detail-grid">

                <div class="counseling-record-detail-item">
                    <label>Record ID</label>
                    <div id="crModalRecordId"></div>
                </div>

                <div class="counseling-record-detail-item">
                    <label>Confidentiality</label>
                    <div id="crModalConfidentiality"></div>
                </div>

                <div class="counseling-record-detail-item">
                    <label>Student Name</label>
                    <div id="crModalStudent"></div>
                </div>

                <div class="counseling-record-detail-item">
                    <label>Student Number</label>
                    <div id="crModalStudentNumber"></div>
                </div>

                <div class="counseling-record-detail-item">
                    <label>Counselor</label>
                    <div id="crModalCounselor"></div>
                </div>

                <div class="counseling-record-detail-item">
                    <label>Session Date</label>
                    <div id="crModalDate"></div>
                </div>

                <div class="counseling-record-detail-item">
                    <label>Session Type</label>
                    <div id="crModalSessionType"></div>
                </div>

                <div class="counseling-record-detail-item">
                    <label>Appointment Reference</label>
                    <div id="crModalAppointment"></div>
                </div>

                <div class="counseling-record-detail-item">
                    <label>Created At</label>
                    <div id="crModalCreated"></div>
                </div>

                <div class="counseling-record-detail-item">
                    <label>Last Updated</label>
                    <div id="crModalUpdated"></div>
                </div>

            </div>

            <div class="counseling-record-detail-section">
                <h4>Session Notes</h4>
                <div class="counseling-record-detail-text"
                     id="crModalNotes"></div>
            </div>

            <div class="counseling-record-detail-section">
                <h4>Assessment Summary</h4>
                <div class="counseling-record-detail-text"
                     id="crModalAssessment"></div>
            </div>

            <div class="counseling-record-detail-section">
                <h4>Recommendations</h4>
                <div class="counseling-record-detail-text"
                     id="crModalRecommendations"></div>
            </div>

        </div>

    </div>

</div>

<script>
function counselingRecordSetText(id, value) {
    const element = document.getElementById(id);

    if (!element) {
        return;
    }

    element.textContent =
        value === null || value === undefined || value === ''
            ? 'N/A'
            : value;
}

function openCounselingRecordModal(button) {

    let record;

    try {
        record = JSON.parse(button.dataset.record);
    } catch (error) {
        console.error('Unable to parse counseling record:', error);
        return;
    }

    counselingRecordSetText(
        'crModalRecordId',
        '#' + record.counseling_record_id
    );

    counselingRecordSetText(
        'crModalConfidentiality',
        record.confidentiality_level
    );

    counselingRecordSetText(
        'crModalStudent',
        record.student_name
    );

    counselingRecordSetText(
        'crModalStudentNumber',
        record.student_number
    );

    counselingRecordSetText(
        'crModalCounselor',
        record.counselor_name
    );

    counselingRecordSetText(
        'crModalDate',
        record.session_date
    );

    counselingRecordSetText(
        'crModalSessionType',
        record.session_type
    );

    counselingRecordSetText(
        'crModalAppointment',
        record.appointment_id
            ? '#' + record.appointment_id
            : 'Not linked'
    );

    counselingRecordSetText(
        'crModalCreated',
        record.created_at
    );

    counselingRecordSetText(
        'crModalUpdated',
        record.updated_at
    );

    counselingRecordSetText(
        'crModalNotes',
        record.session_notes
    );

    counselingRecordSetText(
        'crModalAssessment',
        record.assessment_summary
    );

    counselingRecordSetText(
        'crModalRecommendations',
        record.recommendations
    );

    document.getElementById('counselingRecordModal')
        .style.display = 'flex';
}

function closeCounselingRecordModal() {
    document.getElementById('counselingRecordModal')
        .style.display = 'none';
}

document.addEventListener('click', function(event) {

    const modal = document.getElementById('counselingRecordModal');

    if (event.target === modal) {
        closeCounselingRecordModal();
    }

});

document.addEventListener('keydown', function(event) {

    if (event.key === 'Escape') {
        closeCounselingRecordModal();
    }

});
</script>

<?php include __DIR__ . '/../includes/footer.php'; ?>
