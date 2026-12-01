
<?php
// ============================================================
// STUDENT COUNSELING HISTORY
// File: student/counseling_history.php
// ============================================================

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/auth.php';

$activePage = "counseling_history";

requireLogin();
requireRole('student');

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
function studentHistoryEscape($value)
{
    return htmlspecialchars((string)($value ?? ''), ENT_QUOTES, 'UTF-8');
}

function studentHistoryColumns(mysqli $db, string $table): array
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

function studentHistoryPick(array $columns, array $options): ?string
{
    foreach ($options as $option) {
        if (in_array($option, $columns, true)) {
            return $option;
        }
    }

    return null;
}

function studentHistoryNameExpression(array $columns, string $alias): string
{
    $first = studentHistoryPick($columns, ['first_name', 'firstname', 'fname']);
    $middle = studentHistoryPick($columns, ['middle_name', 'middlename', 'mname']);
    $last = studentHistoryPick($columns, ['last_name', 'lastname', 'lname']);
    $suffix = studentHistoryPick($columns, ['suffix']);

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
        return "'Counselor'";
    }

    return "TRIM(CONCAT_WS(' ', " . implode(', ', $parts) . "))";
}

// ------------------------------------------------------------
// CURRENT STUDENT
// ------------------------------------------------------------
$userId = currentUserId();

if (!$userId) {
    die('Unable to identify logged-in student.');
}

$studentColumns = studentHistoryColumns($db, 'student_profiles');

$studentPK = studentHistoryPick($studentColumns, ['student_id']);
$studentUserFK = studentHistoryPick($studentColumns, ['user_id']);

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

// ------------------------------------------------------------
// COUNSELOR NAME EXPRESSION
// ------------------------------------------------------------
$staffColumns = studentHistoryColumns($db, 'staff_profiles');

$counselorNameExpression = studentHistoryNameExpression(
    $staffColumns,
    'staff'
);

// ------------------------------------------------------------
// SEARCH AND PAGINATION
// ------------------------------------------------------------
$search = trim($_GET['search'] ?? '');

$page = max(1, (int)($_GET['page'] ?? 1));
$limit = 10;
$offset = ($page - 1) * $limit;

// ------------------------------------------------------------
// PRIVACY FILTER
// Only confidential records belonging to this student.
// Restricted records are excluded at the database level.
// ------------------------------------------------------------
$where = [
    "cr.student_id = ?",
    "cr.confidentiality_level = 'confidential'"
];

$params = [$studentId];
$types = "i";

if ($search !== '') {
    $where[] = "
        (
            cr.session_type LIKE ?
            OR CAST(cr.counseling_record_id AS CHAR) LIKE ?
            OR $counselorNameExpression LIKE ?
        )
    ";

    $searchTerm = '%' . $search . '%';

    $params[] = $searchTerm;
    $params[] = $searchTerm;
    $params[] = $searchTerm;

    $types .= "sss";
}

$whereSQL = implode(' AND ', $where);

// ------------------------------------------------------------
// TOTAL RECORDS
// ------------------------------------------------------------
$countSQL = "
    SELECT COUNT(*) AS total
    FROM counseling_records cr
    LEFT JOIN staff_profiles staff
        ON staff.staff_id = cr.counselor_id
    WHERE $whereSQL
";

$stmt = $db->prepare($countSQL);
$stmt->bind_param($types, ...$params);
$stmt->execute();

$totalRecords = (int)$stmt->get_result()->fetch_assoc()['total'];
$stmt->close();

$totalPages = max(1, (int)ceil($totalRecords / $limit));

if ($page > $totalPages) {
    $page = $totalPages;
    $offset = ($page - 1) * $limit;
}

// ------------------------------------------------------------
// COUNSELING HISTORY
// ------------------------------------------------------------
$sql = "
    SELECT
        cr.counseling_record_id,
        cr.session_date,
        cr.session_type,
        cr.session_notes,
        cr.assessment_summary,
        cr.recommendations,
        cr.confidentiality_level,
        cr.created_at,
        $counselorNameExpression AS counselor_name
    FROM counseling_records cr
    LEFT JOIN staff_profiles staff
        ON staff.staff_id = cr.counselor_id
    WHERE $whereSQL
    ORDER BY cr.session_date DESC
    LIMIT $limit OFFSET $offset
";

$stmt = $db->prepare($sql);
$stmt->bind_param($types, ...$params);
$stmt->execute();

$result = $stmt->get_result();

$records = [];

while ($row = $result->fetch_assoc()) {
    $records[] = $row;
}

$stmt->close();

// ------------------------------------------------------------
// SUMMARY
// ------------------------------------------------------------
$stmt = $db->prepare("
    SELECT COUNT(*) AS total
    FROM counseling_records
    WHERE student_id = ?
      AND confidentiality_level = 'confidential'
");

$stmt->bind_param("i", $studentId);
$stmt->execute();

$visibleRecordCount = (int)$stmt->get_result()->fetch_assoc()['total'];
$stmt->close();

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
        <h1>My Counseling History</h1>
        <p class="page-subtitle">
            Review your accessible counseling session records and recommendations.
        </p>
    </div>

    <!-- SUMMARY -->
    <div class="history-summary-grid">

        <div class="dashboard-card">
            <div class="dashboard-card-label">
                Available Counseling Records
            </div>

            <div class="dashboard-card-value">
                <?= $visibleRecordCount ?>
            </div>
        </div>

    </div>

    <!-- INFORMATION -->
    <div class="history-information">
        <i class="fas fa-info-circle"></i>

        <div>
            <strong>Your Counseling Records</strong>

            <p>
                This page contains counseling records that your counselor
                has made available for student viewing. Some records may
                not appear here because of confidentiality restrictions.
            </p>
        </div>
    </div>

    <!-- HISTORY CARD -->
    <div class="content-card">

        <div class="content-card-header">
            <div>
                <h2 class="content-card-title">
                    Counseling Sessions
                </h2>

                <p class="page-subtitle">
                    Your accessible session history.
                </p>
            </div>
        </div>

        <!-- SEARCH -->
        <form method="GET" class="history-search-form">

            <div class="history-search-wrapper">

                <i class="fas fa-search"></i>

                <input
                    type="text"
                    name="search"
                    value="<?= studentHistoryEscape($search) ?>"
                    placeholder="Search session type, counselor, or record ID..."
                >

            </div>

            <button type="submit" class="btn-primary-green">
                Search
            </button>

            <?php if ($search !== ''): ?>
                <a href="counseling_history.php"
                   class="history-reset-button">
                    Reset
                </a>
            <?php endif; ?>

        </form>

        <!-- TABLE -->
        <div class="table-container">

            <table class="system-table">

                <thead>
                    <tr>
                        <th>Session Date</th>
                        <th>Session Type</th>
                        <th>Counselor</th>
                        <th>Record</th>
                        <th>Action</th>
                    </tr>
                </thead>

                <tbody>

                <?php if (empty($records)): ?>

                    <tr>
                        <td colspan="5" class="text-center">
                            <?php if ($search !== ''): ?>
                                No counseling records matched your search.
                            <?php else: ?>
                                No counseling records are currently available.
                            <?php endif; ?>
                        </td>
                    </tr>

                <?php else: ?>

                    <?php foreach ($records as $record): ?>

                        <tr>

                            <td>
                                <?= studentHistoryEscape(
                                    date(
                                        'M d, Y',
                                        strtotime($record['session_date'])
                                    )
                                ) ?>

                                <div class="history-time">
                                    <?= studentHistoryEscape(
                                        date(
                                            'h:i A',
                                            strtotime($record['session_date'])
                                        )
                                    ) ?>
                                </div>
                            </td>

                            <td>
                                <?= studentHistoryEscape(
                                    $record['session_type'] ?: 'General Counseling'
                                ) ?>
                            </td>

                            <td>
                                <?= studentHistoryEscape(
                                    $record['counselor_name'] ?: 'Counselor'
                                ) ?>
                            </td>

                            <td>
                                <span class="history-record-badge">
                                    <i class="fas fa-file-medical"></i>
                                    Available
                                </span>
                            </td>

                            <td>

                                <button
                                    type="button"
                                    class="btn-primary-green history-view-button"
                                    data-session-type="<?= studentHistoryEscape($record['session_type'] ?: 'General Counseling') ?>"
                                    data-session-date="<?= studentHistoryEscape(date('M d, Y h:i A', strtotime($record['session_date']))) ?>"
                                    data-counselor="<?= studentHistoryEscape($record['counselor_name'] ?: 'Counselor') ?>"
                                    data-session-notes="<?= studentHistoryEscape($record['session_notes'] ?? '') ?>"
                                    data-assessment="<?= studentHistoryEscape($record['assessment_summary'] ?? '') ?>"
                                    data-recommendations="<?= studentHistoryEscape($record['recommendations'] ?? '') ?>"
                                >
                                    <i class="fas fa-eye"></i>
                                    View Details
                                </button>

                            </td>

                        </tr>

                    <?php endforeach; ?>

                <?php endif; ?>

                </tbody>

            </table>

        </div>

        <!-- PAGINATION -->
        <?php if ($totalPages > 1): ?>

            <div class="history-pagination">

                <div class="history-pagination-info">
                    Page <?= $page ?> of <?= $totalPages ?>
                </div>

                <div class="history-pagination-buttons">

                    <?php if ($page > 1): ?>
                        <a href="?page=<?= $page - 1 ?>&search=<?= urlencode($search) ?>"
                           class="history-page-button">
                            <i class="fas fa-chevron-left"></i>
                            Previous
                        </a>
                    <?php endif; ?>

                    <?php if ($page < $totalPages): ?>
                        <a href="?page=<?= $page + 1 ?>&search=<?= urlencode($search) ?>"
                           class="history-page-button">
                            Next
                            <i class="fas fa-chevron-right"></i>
                        </a>
                    <?php endif; ?>

                </div>

            </div>

        <?php endif; ?>

    </div>

</div>
</div>

<!-- ---------------------------------------------------------
     DETAILS MODAL
---------------------------------------------------------- -->
<div id="historyModal" class="history-modal">

    <div class="history-modal-box">

        <div class="history-modal-header">

            <div>
                <h3>Counseling Session Details</h3>

                <p>
                    Review the details of your counseling session.
                </p>
            </div>

            <button
                type="button"
                class="history-modal-close"
                onclick="closeHistoryModal()"
            >
                &times;
            </button>

        </div>

        <div class="history-modal-body">

            <div class="history-detail-grid">

                <div class="history-detail-item">
                    <label>Session Type</label>
                    <div id="modalSessionType"></div>
                </div>

                <div class="history-detail-item">
                    <label>Session Date</label>
                    <div id="modalSessionDate"></div>
                </div>

                <div class="history-detail-item">
                    <label>Counselor</label>
                    <div id="modalCounselor"></div>
                </div>

            </div>

            <div class="history-detail-section">
                <h4>
                    <i class="fas fa-notes-medical"></i>
                    Session Notes
                </h4>

                <div class="history-detail-content"
                     id="modalSessionNotes"></div>
            </div>

            <div class="history-detail-section">
                <h4>
                    <i class="fas fa-clipboard-check"></i>
                    Assessment Summary
                </h4>

                <div class="history-detail-content"
                     id="modalAssessment"></div>
            </div>

            <div class="history-detail-section">
                <h4>
                    <i class="fas fa-lightbulb"></i>
                    Recommendations
                </h4>

                <div class="history-detail-content"
                     id="modalRecommendations"></div>
            </div>

            <div class="history-modal-privacy">
                <i class="fas fa-lock"></i>
                This record is available for student viewing based on
                its confidentiality setting.
            </div>

        </div>

    </div>

</div>

<style>
.history-summary-grid {
    display:grid;
    grid-template-columns:repeat(auto-fit,minmax(220px,300px));
    gap:18px;
    margin-bottom:25px;
}

.history-information {
    display:flex;
    align-items:flex-start;
    gap:15px;
    padding:18px;
    border-radius:10px;
    background:#f0f7f3;
    color:#216e46;
    margin-bottom:25px;
}

.history-information > i {
    font-size:20px;
    margin-top:2px;
}

.history-information p {
    margin:5px 0 0;
    line-height:1.6;
}

.history-search-form {
    display:flex;
    gap:10px;
    align-items:center;
    flex-wrap:wrap;
    margin-bottom:20px;
}

.history-search-wrapper {
    position:relative;
    flex:1;
    min-width:240px;
}

.history-search-wrapper i {
    position:absolute;
    left:14px;
    top:50%;
    transform:translateY(-50%);
    color:#777;
}

.history-search-wrapper input {
    width:100%;
    box-sizing:border-box;
    padding:12px 12px 12px 40px;
    border:1px solid #ddd;
    border-radius:8px;
    font:inherit;
}

.history-reset-button {
    color:#198754;
    text-decoration:none;
    padding:10px;
}

.history-time {
    font-size:12px;
    opacity:.65;
    margin-top:5px;
}

.history-record-badge {
    display:inline-flex;
    align-items:center;
    gap:6px;
    background:#e8f5ee;
    color:#198754;
    padding:7px 10px;
    border-radius:20px;
    font-size:12px;
    font-weight:600;
}

.history-view-button {
    white-space:nowrap;
}

.history-pagination {
    display:flex;
    justify-content:space-between;
    align-items:center;
    gap:15px;
    margin-top:20px;
    flex-wrap:wrap;
}

.history-pagination-info {
    color:#777;
    font-size:14px;
}

.history-pagination-buttons {
    display:flex;
    gap:10px;
}

.history-page-button {
    display:inline-flex;
    align-items:center;
    gap:8px;
    padding:9px 14px;
    border:1px solid #ddd;
    border-radius:8px;
    color:#198754;
    text-decoration:none;
    transition:.2s;
}

.history-page-button:hover {
    background:#f0f7f3;
}

.history-modal {
    display:none;
    position:fixed;
    inset:0;
    background:rgba(0,0,0,.5);
    z-index:9999;
    padding:20px;
    overflow-y:auto;
}

.history-modal-box {
    max-width:850px;
    margin:40px auto;
    background:#fff;
    border-radius:14px;
    overflow:hidden;
}

.history-modal-header {
    display:flex;
    justify-content:space-between;
    align-items:flex-start;
    padding:24px;
    border-bottom:1px solid #eee;
}

.history-modal-header h3 {
    margin:0;
    color:#216e46;
}

.history-modal-header p {
    margin:6px 0 0;
    color:#777;
    font-size:14px;
}

.history-modal-close {
    background:none;
    border:none;
    font-size:30px;
    cursor:pointer;
    color:#777;
}

.history-modal-body {
    padding:24px;
}

.history-detail-grid {
    display:grid;
    grid-template-columns:repeat(auto-fit,minmax(200px,1fr));
    gap:20px;
    margin-bottom:25px;
}

.history-detail-item label {
    display:block;
    font-size:12px;
    font-weight:600;
    text-transform:uppercase;
    color:#777;
    margin-bottom:8px;
}

.history-detail-item div {
    font-weight:600;
    color:#333;
}

.history-detail-section {
    margin-bottom:25px;
}

.history-detail-section h4 {
    display:flex;
    align-items:center;
    gap:10px;
    color:#216e46;
    margin-bottom:12px;
}

.history-detail-content {
    background:#f8f9fa;
    border:1px solid #eee;
    border-radius:10px;
    padding:16px;
    min-height:40px;
    white-space:pre-wrap;
    word-break:break-word;
    line-height:1.7;
}

.history-modal-privacy {
    display:flex;
    align-items:flex-start;
    gap:10px;
    background:#f0f7f3;
    color:#216e46;
    padding:15px;
    border-radius:10px;
    font-size:13px;
}

@media(max-width:768px) {
    .history-modal-box {
        margin:10px auto;
    }

    .history-modal-header,
    .history-modal-body {
        padding:18px;
    }

    .history-search-form {
        align-items:stretch;
    }

    .history-search-form button {
        width:100%;
    }
}
</style>

<script>
(function () {
    const modal = document.getElementById('historyModal');

    function openHistoryModal(data) {
        document.getElementById('modalSessionType').textContent = data.sessionType || 'General Counseling';
        document.getElementById('modalSessionDate').textContent = data.sessionDate || 'Not specified';
        document.getElementById('modalCounselor').textContent = data.counselor || 'Counselor';
        document.getElementById('modalSessionNotes').textContent = data.sessionNotes || 'No session notes available.';
        document.getElementById('modalAssessment').textContent = data.assessment || 'No assessment summary available.';
        document.getElementById('modalRecommendations').textContent = data.recommendations || 'No recommendations available.';
        modal.style.display = 'block';
        document.body.style.overflow = 'hidden';
    }

    function closeHistoryModal() {
        modal.style.display = 'none';
        document.body.style.overflow = '';
    }

    document.addEventListener('click', function (event) {
        const button = event.target.closest('.history-view-button');
        if (button) {
            openHistoryModal({
                sessionType: button.dataset.sessionType,
                sessionDate: button.dataset.sessionDate,
                counselor: button.dataset.counselor,
                sessionNotes: button.dataset.sessionNotes,
                assessment: button.dataset.assessment,
                recommendations: button.dataset.recommendations
            });
            return;
        }

        if (event.target === modal) closeHistoryModal();
        if (event.target.closest('.history-modal-close')) closeHistoryModal();
    });

    document.addEventListener('keydown', function (event) {
        if (event.key === 'Escape' && modal.style.display === 'block') closeHistoryModal();
    });
})();
</script>

<?php include __DIR__ . '/../includes/footer.php'; ?>
