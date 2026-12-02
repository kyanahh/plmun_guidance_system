
<?php
// ============================================================
// COUNSELOR FOLLOW-UP MANAGEMENT
// File: counselor/followups.php
// ============================================================

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/auth.php';

$activePage = "followups";

requireLogin();
requireRole('counselor');

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

// ------------------------------------------------------------
// DATABASE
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
// HELPER FUNCTIONS
// ------------------------------------------------------------

function followupEscape($value)
{
    return htmlspecialchars((string) ($value ?? ''), ENT_QUOTES, 'UTF-8');
}

function followupFlash($type, $message)
{
    $_SESSION['counselor_followup_flash'] = [
        'type' => $type,
        'message' => $message
    ];
}

function followupRedirect()
{
    $caseId = (int)($_POST['return_case_id'] ?? 0);

    $url = 'followups.php';

    if ($caseId > 0) {
        $url .= '?case_id=' . $caseId;
    }

    header('Location: ' . $url);
    exit;
}

function followupColumns(mysqli $db, string $table): array
{
    $cols = [];

    $result = $db->query("SHOW COLUMNS FROM `$table`");

    if ($result) {
        while ($row = $result->fetch_assoc()) {
            $cols[] = $row['Field'];
        }
    }

    return $cols;
}

function followupPick(array $columns, array $choices): ?string
{
    foreach ($choices as $choice) {
        if (in_array($choice, $columns, true)) {
            return $choice;
        }
    }

    return null;
}

function followupNameExpression(array $columns, string $alias): string
{
    $first = followupPick($columns, ['first_name', 'firstname', 'fname']);
    $middle = followupPick($columns, ['middle_name', 'middlename', 'mname']);
    $last = followupPick($columns, ['last_name', 'lastname', 'lname']);
    $suffix = followupPick($columns, ['suffix']);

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

function followupDateTimeValid(string $value): bool
{
    $dt = DateTime::createFromFormat('Y-m-d\TH:i', $value);

    return $dt && $dt->format('Y-m-d\TH:i') === $value;
}

// ------------------------------------------------------------
// CSRF
// ------------------------------------------------------------

if (empty($_SESSION['counselor_followups_csrf'])) {
    $_SESSION['counselor_followups_csrf'] = bin2hex(random_bytes(32));
}

$csrfToken = $_SESSION['counselor_followups_csrf'];

// ------------------------------------------------------------
// COUNSELOR PROFILE
// ------------------------------------------------------------

$userId = currentUserId();

if (!$userId) {
    die('Unable to identify logged-in counselor.');
}

$staffColumns = followupColumns($db, 'staff_profiles');

$staffPK = followupPick($staffColumns, ['staff_id']);
$staffUserFK = followupPick($staffColumns, ['user_id']);

if (!$staffPK || !$staffUserFK) {
    die('Unable to identify counselor profile structure.');
}

$stmt = $db->prepare(
    "SELECT *
     FROM staff_profiles
     WHERE `$staffUserFK` = ?
     LIMIT 1"
);

$stmt->bind_param('i', $userId);
$stmt->execute();

$staffProfile = $stmt->get_result()->fetch_assoc();

$stmt->close();

if (!$staffProfile) {
    die('Counselor profile not found.');
}

$counselorId = (int) $staffProfile[$staffPK];

// ------------------------------------------------------------
// STUDENT NAME STRUCTURE
// ------------------------------------------------------------

$studentColumns = followupColumns($db, 'student_profiles');

$studentPK = followupPick($studentColumns, ['student_id']);

if (!$studentPK) {
    die('Student profile structure is not supported.');
}

$studentNameExpr = followupNameExpression($studentColumns, 'sp');

$studentNumberCol = followupPick(
    $studentColumns,
    ['student_number', 'student_no', 'studentnum']
);

$studentNumberExpr = $studentNumberCol
    ? "sp.`$studentNumberCol`"
    : "'N/A'";


// -------------------- FOLLOW-UP TABLE STRUCTURE --------------------

$followupTableColumns = followupColumns($db, 'case_followups');

$hasFollowupUpdatedAt = in_array(
    'updated_at',
    $followupTableColumns,
    true
);

// ------------------------------------------------------------
// POST ACTIONS
// ------------------------------------------------------------

if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    $token = $_POST['csrf_token'] ?? '';

    if (!hash_equals($_SESSION['counselor_followups_csrf'], $token)) {
        followupFlash('error', 'Invalid security token. Please try again.');
        followupRedirect();
    }

    $action = $_POST['action'] ?? '';
    $followupId = (int) ($_POST['followup_id'] ?? 0);
    $caseId = (int) ($_POST['case_id'] ?? 0);

    // --------------------------------------------------------
    // OWNERSHIP CHECK
    // --------------------------------------------------------

    if (
        in_array(
            $action,
            [
                'edit_followup',
                'complete_followup',
                'miss_followup',
                'cancel_followup'
            ],
            true
        )
    ) {

        if ($followupId <= 0) {
            followupFlash('error', 'Invalid follow-up selected.');
            followupRedirect();
        }

        $stmt = $db->prepare("
            SELECT
                cf.followup_id,
                cf.case_id,
                cf.followup_status
            FROM case_followups cf
            INNER JOIN cases c
                ON c.case_id = cf.case_id
            WHERE
                cf.followup_id = ?
                AND cf.counselor_id = ?
                AND c.counselor_id = ?
            LIMIT 1
        ");

        $stmt->bind_param(
            'iii',
            $followupId,
            $counselorId,
            $counselorId
        );

        $stmt->execute();

        $owned = $stmt->get_result()->fetch_assoc();

        $stmt->close();

        if (!$owned) {
            followupFlash(
                'error',
                'Follow-up not found or you are not authorized to modify it.'
            );

            followupRedirect();
        }
    }

    // --------------------------------------------------------
    // SCHEDULE FOLLOW-UP
    // --------------------------------------------------------

    if ($action === 'schedule_followup') {

        $dateInput = trim($_POST['followup_date'] ?? '');
        $method = trim($_POST['followup_method'] ?? '');
        $notes = trim($_POST['followup_notes'] ?? '');

        if ($caseId <= 0 || !followupDateTimeValid($dateInput)) {
            followupFlash(
                'error',
                'Select a valid case and follow-up date/time.'
            );

            followupRedirect();
        }

        $stmt = $db->prepare("
            SELECT case_id
            FROM cases
            WHERE
                case_id = ?
                AND counselor_id = ?
                AND case_status IN ('open', 'ongoing', 'on_hold')
            LIMIT 1
        ");

        $stmt->bind_param('ii', $caseId, $counselorId);
        $stmt->execute();

        $eligibleCase = $stmt->get_result()->fetch_assoc();

        $stmt->close();

        if (!$eligibleCase) {
            followupFlash(
                'error',
                'The selected case is not available or is not assigned to you.'
            );

            followupRedirect();
        }

        $dateValue = str_replace('T', ' ', $dateInput) . ':00';

        $stmt = $db->prepare("
            INSERT INTO case_followups (
                case_id,
                counselor_id,
                followup_date,
                followup_method,
                followup_notes,
                followup_status
            )
            VALUES (?, ?, ?, ?, ?, 'scheduled')
        ");

        $stmt->bind_param(
            'iisss',
            $caseId,
            $counselorId,
            $dateValue,
            $method,
            $notes
        );

        if ($stmt->execute()) {
            followupFlash('success', 'Follow-up successfully scheduled.');
        } else {
            followupFlash('error', 'Unable to schedule follow-up.');
        }

        $stmt->close();

        followupRedirect();
    }

    // --------------------------------------------------------
    // EDIT / RESCHEDULE FOLLOW-UP
    // --------------------------------------------------------

    if ($action === 'edit_followup') {

        $dateInput = trim($_POST['followup_date'] ?? '');
        $method = trim($_POST['followup_method'] ?? '');
        $notes = trim($_POST['followup_notes'] ?? '');

        if ($owned['followup_status'] !== 'scheduled') {
            followupFlash(
                'error',
                'Only scheduled follow-ups can be rescheduled or edited.'
            );

            followupRedirect();
        }

        if (!followupDateTimeValid($dateInput)) {
            followupFlash('error', 'Select a valid follow-up date/time.');
            followupRedirect();
        }

        $dateValue = str_replace('T', ' ', $dateInput) . ':00';

        if ($hasFollowupUpdatedAt) {

    $stmt = $db->prepare("
            UPDATE case_followups
            SET followup_date = ?,
                followup_method = ?,
                followup_notes = ?,
                updated_at = NOW()
            WHERE followup_id = ?
            AND counselor_id = ?
        ");

    } else {

        $stmt = $db->prepare("
            UPDATE case_followups
            SET followup_date = ?,
                followup_method = ?,
                followup_notes = ?
            WHERE followup_id = ?
            AND counselor_id = ?
        ");
    }

        $stmt->bind_param(
            'sssii',
            $dateValue,
            $method,
            $notes,
            $followupId,
            $counselorId
        );

        if ($stmt->execute()) {
            followupFlash(
                'success',
                'Follow-up successfully rescheduled/updated.'
            );
        } else {
            followupFlash('error', 'Unable to update follow-up.');
        }

        $stmt->close();

        followupRedirect();
    }

    // --------------------------------------------------------
    // COMPLETE FOLLOW-UP
    // --------------------------------------------------------

    if ($action === 'complete_followup') {

        $outcome = trim($_POST['followup_notes'] ?? '');
        $nextInput = trim($_POST['next_followup_date'] ?? '');

        if ($owned['followup_status'] !== 'scheduled') {
            followupFlash(
                'error',
                'Only scheduled follow-ups can be completed.'
            );

            followupRedirect();
        }

        if ($outcome === '') {
            followupFlash(
                'error',
                'Follow-up outcome notes are required to complete this activity.'
            );

            followupRedirect();
        }

        if ($hasFollowupUpdatedAt) {

            $stmt = $db->prepare("
                UPDATE case_followups
                SET followup_status = 'completed',
                    followup_notes = ?,
                    next_followup_date = NULL,
                    updated_at = NOW()
                WHERE followup_id = ?
                AND counselor_id = ?
            ");

        } else {

            $stmt = $db->prepare("
                UPDATE case_followups
                SET followup_status = 'completed',
                    followup_notes = ?,
                    next_followup_date = NULL
                WHERE followup_id = ?
                AND counselor_id = ?
            ");
        }

        $stmt->bind_param(
            'sii',
            $outcome,
            $followupId,
            $counselorId
        );

        $updated = $stmt->execute();

        $stmt->close();

        if (!$updated) {
            followupFlash('error', 'Unable to complete follow-up.');
            followupRedirect();
        }

        // ----------------------------------------------------
        // OPTIONAL NEXT FOLLOW-UP
        // ----------------------------------------------------

        if ($nextInput !== '') {

            if (!followupDateTimeValid($nextInput)) {
                followupFlash(
                    'success',
                    'Follow-up completed, but the optional next date was invalid and was not scheduled.'
                );

                followupRedirect();
            }

            $nextDate = str_replace('T', ' ', $nextInput) . ':00';

            $stmt = $db->prepare("
                INSERT INTO case_followups (
                    case_id,
                    counselor_id,
                    followup_date,
                    followup_method,
                    followup_notes,
                    followup_status
                )
                VALUES (?, ?, ?, ?, ?, 'scheduled')
            ");

            $blankMethod = '';
            $blankNotes = 'Scheduled following completed follow-up #' . $followupId;

            $stmt->bind_param(
                'iisss',
                $owned['case_id'],
                $counselorId,
                $nextDate,
                $blankMethod,
                $blankNotes
            );

            $stmt->execute();
            $stmt->close();

            followupFlash(
                'success',
                'Follow-up completed and the next follow-up was scheduled.'
            );

        } else {

            followupFlash(
                'success',
                'Follow-up marked as completed.'
            );
        }

        followupRedirect();
    }

    // --------------------------------------------------------
    // MARK MISSED OR CANCEL FOLLOW-UP
    // --------------------------------------------------------

    if ($action === 'miss_followup' || $action === 'cancel_followup') {

        if ($owned['followup_status'] !== 'scheduled') {
            followupFlash(
                'error',
                'Only scheduled follow-ups can be changed to this status.'
            );

            followupRedirect();
        }

        $status = $action === 'miss_followup'
            ? 'missed'
            : 'cancelled';

        $reason = trim($_POST['status_reason'] ?? '');

        // ----------------------------------------------------
        // UPDATE NOTES IF A REASON WAS PROVIDED
        // ----------------------------------------------------

        if ($reason !== '') {

            $stmt = $db->prepare("
                SELECT followup_notes
                FROM case_followups
                WHERE followup_id = ?
                AND counselor_id = ?
            ");

            $stmt->bind_param('ii', $followupId, $counselorId);
            $stmt->execute();

            $existingNotes = (string)(
                $stmt->get_result()->fetch_assoc()['followup_notes'] ?? ''
            );

            $stmt->close();

            $newNotes = trim(
                $existingNotes .
                "\n\n" .
                ucfirst($status) .
                " reason: " .
                $reason
            );

            if ($hasFollowupUpdatedAt) {

                $stmt = $db->prepare("
                    UPDATE case_followups
                    SET followup_status = ?,
                        followup_notes = ?,
                        updated_at = NOW()
                    WHERE followup_id = ?
                    AND counselor_id = ?
                ");

            } else {

                $stmt = $db->prepare("
                    UPDATE case_followups
                    SET followup_status = ?,
                        followup_notes = ?
                    WHERE followup_id = ?
                    AND counselor_id = ?
                ");
            }

            $stmt->bind_param(
                'ssii',
                $status,
                $newNotes,
                $followupId,
                $counselorId
            );

        } else {

            if ($hasFollowupUpdatedAt) {

                $stmt = $db->prepare("
                    UPDATE case_followups
                    SET followup_status = ?,
                        updated_at = NOW()
                    WHERE followup_id = ?
                    AND counselor_id = ?
                ");

            } else {

                $stmt = $db->prepare("
                    UPDATE case_followups
                    SET followup_status = ?
                    WHERE followup_id = ?
                    AND counselor_id = ?
                ");
            }

            $stmt->bind_param(
                'sii',
                $status,
                $followupId,
                $counselorId
            );
        }

        if ($stmt->execute()) {

            followupFlash(
                'success',
                $status === 'missed'
                    ? 'Follow-up marked as missed.'
                    : 'Follow-up cancelled.'
            );

        } else {

            followupFlash(
                'error',
                'Unable to update follow-up status.'
            );
        }

        $stmt->close();

        followupRedirect();
    }
}

// ------------------------------------------------------------
// FLASH
// ------------------------------------------------------------

$flash = $_SESSION['counselor_followup_flash'] ?? null;

unset($_SESSION['counselor_followup_flash']);

// -------------------- SEARCH/FILTER/PAGINATION --------------------

// -------------------- SEARCH/FILTER/PAGINATION --------------------

$search = trim($_GET['search'] ?? '');
$statusFilter = $_GET['status'] ?? '';
$selectedCaseId = (int)($_GET['case_id'] ?? 0);

$validStatuses = ['scheduled', 'completed', 'missed', 'cancelled'];

if (!in_array($statusFilter, $validStatuses, true)) {
    $statusFilter = '';
}

$page = max(1, (int)($_GET['page'] ?? 1));
$limit = 10;
$offset = ($page - 1) * $limit;

// Base ownership restrictions
$where = [
    'cf.counselor_id = ?',
    'c.counselor_id = ?'
];

$params = [$counselorId, $counselorId];
$types = 'ii';

// Case-specific filter
if ($selectedCaseId > 0) {

    $where[] = 'c.case_id = ?';

    $params[] = $selectedCaseId;
    $types .= 'i';
}

// Status filter
if ($statusFilter !== '') {

    $where[] = 'cf.followup_status = ?';

    $params[] = $statusFilter;
    $types .= 's';
}

// Search filter
if ($search !== '') {

    $where[] = "(
        CAST(cf.followup_id AS CHAR) LIKE ?
        OR c.case_title LIKE ?
        OR $studentNameExpr LIKE ?
        OR $studentNumberExpr LIKE ?
    )";

    $term = '%' . $search . '%';

    array_push(
        $params,
        $term,
        $term,
        $term,
        $term
    );

    $types .= 'ssss';
}

$whereSQL = implode(' AND ', $where);

// ------------------------------------------------------------
// COUNT AND FETCH
// ------------------------------------------------------------

$countSQL = "
    SELECT COUNT(*) total
    FROM case_followups cf
    INNER JOIN cases c
        ON c.case_id = cf.case_id
    LEFT JOIN student_profiles sp
        ON sp.student_id = c.student_id
    WHERE $whereSQL
";

$stmt = $db->prepare($countSQL);

$stmt->bind_param($types, ...$params);
$stmt->execute();

$totalRows = (int) $stmt->get_result()->fetch_assoc()['total'];

$stmt->close();

$totalPages = max(1, (int) ceil($totalRows / $limit));

// ------------------------------------------------------------
// FETCH FOLLOW-UPS
// ------------------------------------------------------------

$sql = "
    SELECT
        cf.*,
        c.case_title,
        c.case_category,
        c.case_priority,
        c.case_status,
        c.case_id,
        $studentNameExpr AS student_name,
        $studentNumberExpr AS student_number
    FROM case_followups cf
    INNER JOIN cases c
        ON c.case_id = cf.case_id
    LEFT JOIN student_profiles sp
        ON sp.student_id = c.student_id
    WHERE $whereSQL
    ORDER BY
        CASE
            WHEN cf.followup_status = 'scheduled' THEN 0
            ELSE 1
        END,
        cf.followup_date ASC
    LIMIT $limit OFFSET $offset
";

$stmt = $db->prepare($sql);

$stmt->bind_param($types, ...$params);
$stmt->execute();

$result = $stmt->get_result();

$followups = [];

while ($row = $result->fetch_assoc()) {
    $followups[] = $row;
}

$stmt->close();

// ------------------------------------------------------------
// COUNTS
// ------------------------------------------------------------

$stmt = $db->prepare("
    SELECT
        SUM(
            CASE
                WHEN followup_status = 'scheduled'
                AND followup_date >= NOW()
                THEN 1
                ELSE 0
            END
        ) upcoming,

        SUM(
            CASE
                WHEN followup_status = 'scheduled'
                AND followup_date < NOW()
                THEN 1
                ELSE 0
            END
        ) overdue,

        SUM(
            CASE
                WHEN followup_status = 'completed'
                THEN 1
                ELSE 0
            END
        ) completed,

        COUNT(*) total

    FROM case_followups
    WHERE counselor_id = ?
");

$stmt->bind_param('i', $counselorId);
$stmt->execute();

$stats = $stmt->get_result()->fetch_assoc() ?: [];

$stmt->close();

$upcomingCount = (int) ($stats['upcoming'] ?? 0);
$overdueCount = (int) ($stats['overdue'] ?? 0);
$completedCount = (int) ($stats['completed'] ?? 0);
$totalCount = (int) ($stats['total'] ?? 0);

// ------------------------------------------------------------
// CASES FOR SCHEDULING
// ------------------------------------------------------------

$stmt = $db->prepare("
    SELECT
        c.case_id,
        c.case_title,
        c.case_priority,
        c.case_status,
        $studentNameExpr AS student_name,
        $studentNumberExpr AS student_number
    FROM cases c
    LEFT JOIN student_profiles sp
        ON sp.student_id = c.student_id
    WHERE
        c.counselor_id = ?
        AND c.case_status IN ('open', 'ongoing', 'on_hold')
    ORDER BY c.updated_at DESC
");

$stmt->bind_param('i', $counselorId);
$stmt->execute();

$caseResult = $stmt->get_result();

$eligibleCases = [];

while ($row = $caseResult->fetch_assoc()) {
    $eligibleCases[] = $row;
}

$stmt->close();

// ------------------------------------------------------------
// PAGE LAYOUT
// ------------------------------------------------------------

include __DIR__ . '/../includes/header.php';
include __DIR__ . '/../includes/sidebar.php';
include __DIR__ . '/../includes/navbar.php';
?>

<div class="main-wrapper">
    <div class="page-content">

        <div class="page-title">
            <h1>Follow-ups</h1>
            <p class="page-subtitle">
                Schedule and monitor follow-up activities for your active counseling cases.
            </p>
        </div>

        <!-- DASHBOARD STATISTICS -->

        <div class="dashboard-card-container">

            <div class="dashboard-card">
                <div class="dashboard-card-label">
                    Upcoming Follow-ups
                </div>

                <div class="dashboard-card-value">
                    <?= $upcomingCount ?>
                </div>
            </div>

            <div class="dashboard-card">
                <div class="dashboard-card-label">
                    Overdue Follow-ups
                </div>

                <div class="dashboard-card-value">
                    <?= $overdueCount ?>
                </div>
            </div>

            <div class="dashboard-card">
                <div class="dashboard-card-label">
                    Completed Follow-ups
                </div>

                <div class="dashboard-card-value">
                    <?= $completedCount ?>
                </div>
            </div>

            <div class="dashboard-card">
                <div class="dashboard-card-label">
                    Total Follow-ups
                </div>

                <div class="dashboard-card-value">
                    <?= $totalCount ?>
                </div>
            </div>

        </div>

        <!-- FOLLOW-UP MANAGEMENT -->

        <div class="content-card">

            <div class="content-card-header">

                <div>
                    <h2 class="content-card-title">Follow-up Management</h2>

                    <p class="page-subtitle">
                        Follow-ups are connected to cases assigned to you.
                    </p>

                    <?php if ($selectedCaseId > 0): ?>

                        <div style="margin-top:10px;">
                            <span style="
                                display:inline-block;
                                padding:8px 12px;
                                background:#e8f5ee;
                                color:#087b49;
                                border-radius:8px;
                                font-size:13px;
                                font-weight:600;
                            ">
                                Viewing follow-ups for Case #<?= $selectedCaseId ?>
                            </span>

                            <a href="followups.php"
                            style="margin-left:8px;color:#087b49;text-decoration:none;font-size:13px;">
                                View All Follow-ups
                            </a>
                        </div>

                    <?php endif; ?>

                </div>

                <button
                    class="btn-primary-green"
                    type="button"
                    onclick="openScheduleModal()"
                >
                    <i class="fas fa-calendar-plus"></i>
                    Schedule Follow-up
                </button>

            </div>

            <!-- SEARCH AND FILTER -->

            <form method="GET" class="followup-search-form">

                <?php if ($selectedCaseId > 0): ?>
                    <input
                        type="hidden"
                        name="case_id"
                        value="<?= $selectedCaseId ?>"
                    >
                <?php endif; ?>

                <input
                    type="text"
                    name="search"
                    placeholder="Search student, case, student number, or follow-up ID..."
                    value="<?= followupEscape($search) ?>"
                >

                <select name="status">

                    <option value="">All Statuses</option>

                    <?php foreach ($validStatuses as $s): ?>

                        <option
                            value="<?= followupEscape($s) ?>"
                            <?= $statusFilter === $s ? 'selected' : '' ?>
                        >
                            <?= ucfirst($s) ?>
                        </option>

                    <?php endforeach; ?>

                </select>

                <button type="submit" class="btn-primary-green">
                    <i class="fas fa-search"></i>
                    Search
                </button>

                <?php if ($search !== '' || $statusFilter !== ''): ?>
                    <a class="btn-outline-green"
                    href="followups.php<?= $selectedCaseId > 0 ? '?case_id=' . $selectedCaseId : '' ?>">
                        Clear
                    </a>
                <?php endif; ?>

            </form>

            <!-- FOLLOW-UP TABLE -->

            <div class="table-container">

                <table class="system-table">

                    <thead>
                        <tr>
                            <th>ID</th>
                            <th>Student</th>
                            <th>Case</th>
                            <th>Date &amp; Time</th>
                            <th>Method</th>
                            <th>Status</th>
                            <th>Action</th>
                        </tr>
                    </thead>

                    <tbody>

                        <?php if (!$followups): ?>

                            <tr>
                                <td colspan="7" class="text-center">
                                    No follow-ups found.
                                </td>
                            </tr>

                        <?php else: ?>

                            <?php foreach ($followups as $f): ?>

                                <tr>

                                    <td>
                                        #<?= (int) $f['followup_id'] ?>
                                    </td>

                                    <td>
                                        <strong>
                                            <?= followupEscape($f['student_name']) ?>
                                        </strong>

                                        <br>

                                        <small>
                                            <?= followupEscape($f['student_number']) ?>
                                        </small>
                                    </td>

                                    <td>
                                        <?= followupEscape($f['case_title']) ?>

                                        <br>

                                        <small>
                                            Case #<?= (int) $f['case_id'] ?>
                                            ·
                                            <?= followupEscape(ucfirst($f['case_priority'])) ?>
                                        </small>
                                    </td>

                                    <td>
                                        <?= date(
                                            'M d, Y h:i A',
                                            strtotime($f['followup_date'])
                                        ) ?>
                                    </td>

                                    <td>
                                        <?= followupEscape(
                                            $f['followup_method'] ?: 'Not specified'
                                        ) ?>
                                    </td>

                                    <td>

                                        <span class="followup-status <?= followupEscape($f['followup_status']) ?>">
                                            <?= ucfirst(followupEscape($f['followup_status'])) ?>
                                        </span>

                                        <?php if (
                                            $f['followup_status'] === 'scheduled'
                                            && strtotime($f['followup_date']) < time()
                                        ): ?>

                                            <small class="overdue-label">
                                                Overdue
                                            </small>

                                        <?php endif; ?>

                                    </td>

                                    <td class="followup-actions">

                                        <!-- VIEW -->

                                        <button
                                            type="button"
                                            class="btn-outline-green view-followup"
                                            data-id="<?= (int) $f['followup_id'] ?>"
                                            data-student="<?= followupEscape($f['student_name']) ?>"
                                            data-number="<?= followupEscape($f['student_number']) ?>"
                                            data-case="<?= followupEscape($f['case_title']) ?>"
                                            data-caseid="<?= (int) $f['case_id'] ?>"
                                            data-date="<?= followupEscape(date('M d, Y h:i A', strtotime($f['followup_date']))) ?>"
                                            data-method="<?= followupEscape($f['followup_method']) ?>"
                                            data-notes="<?= followupEscape($f['followup_notes']) ?>"
                                            data-status="<?= followupEscape($f['followup_status']) ?>"
                                            data-next="<?= followupEscape(
                                                $f['next_followup_date']
                                                    ? date(
                                                        'M d, Y h:i A',
                                                        strtotime($f['next_followup_date'])
                                                    )
                                                    : ''
                                            ) ?>"
                                        >
                                            <i class="fas fa-eye"></i>
                                            View
                                        </button>

                                        <?php if ($f['followup_status'] === 'scheduled'): ?>

                                            <!-- RESCHEDULE -->

                                            <button
                                                type="button"
                                                class="btn-outline-green edit-followup"
                                                data-id="<?= (int) $f['followup_id'] ?>"
                                                data-date="<?= followupEscape(date('Y-m-d\TH:i', strtotime($f['followup_date']))) ?>"
                                                data-method="<?= followupEscape($f['followup_method']) ?>"
                                                data-notes="<?= followupEscape($f['followup_notes']) ?>"
                                            >
                                                <i class="fas fa-edit"></i>
                                                Reschedule
                                            </button>

                                            <!-- COMPLETE -->

                                            <button
                                                type="button"
                                                class="btn-primary-green complete-followup"
                                                data-id="<?= (int) $f['followup_id'] ?>"
                                                data-caseid="<?= (int) $f['case_id'] ?>"
                                            >
                                                <i class="fas fa-check"></i>
                                                Complete
                                            </button>

                                            <!-- MISSED -->

                                            <button
                                                type="button"
                                                class="btn-outline-green status-followup"
                                                data-id="<?= (int) $f['followup_id'] ?>"
                                                data-action="miss_followup"
                                            >
                                                <i class="fas fa-clock"></i>
                                                Missed
                                            </button>

                                            <!-- CANCEL -->

                                            <button
                                                type="button"
                                                class="btn-outline-green status-followup"
                                                data-id="<?= (int) $f['followup_id'] ?>"
                                                data-action="cancel_followup"
                                            >
                                                <i class="fas fa-times"></i>
                                                Cancel
                                            </button>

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
                <div class="followup-pagination">

                    <?php for ($p = 1; $p <= $totalPages; $p++): ?>

                        <a class="<?= $p === $page ? 'active' : '' ?>"
                        href="?<?= http_build_query([
                                'page' => $p,
                                'search' => $search,
                                'status' => $statusFilter,
                                'case_id' => $selectedCaseId > 0 ? $selectedCaseId : null
                        ]) ?>">

                            <?= $p ?>

                        </a>

                    <?php endfor; ?>

                </div>
            <?php endif; ?>

        </div>

    </div>
</div>

<!-- ============================================================
     SCHEDULE MODAL
============================================================ -->

<div id="scheduleFollowupModal" class="followup-modal">

    <div class="followup-modal-box">

        <div class="followup-modal-header">

            <div>
                <h2>Schedule Follow-up</h2>

                <p>
                    Choose one of your open or ongoing cases.
                </p>
            </div>

            <button
                type="button"
                class="followup-close"
                onclick="closeFollowupModal('scheduleFollowupModal')"
            >
                &times;
            </button>

        </div>

        <div class="followup-modal-body">

            <form method="POST" action="followups.php">

                <input
                    type="hidden"
                    name="return_case_id"
                    value="<?= $selectedCaseId ?>"
                >

                <input
                    type="hidden"
                    name="action"
                    value="schedule_followup"
                >

                <input
                    type="hidden"
                    name="csrf_token"
                    value="<?= followupEscape($csrfToken) ?>"
                >

                <div class="followup-form-group">

                    <label>
                        Case <span class="required">*</span>
                    </label>

                    <select name="case_id" required>

                        <option value="">
                            Select a case
                        </option>

                        <?php foreach ($eligibleCases as $c): ?>

                            <option value="<?= (int) $c['case_id'] ?>">

                                #<?= (int) $c['case_id'] ?>

                                ·

                                <?= followupEscape($c['case_title']) ?>

                                —

                                <?= followupEscape($c['student_name']) ?>

                                (<?= followupEscape($c['student_number']) ?>)

                            </option>

                        <?php endforeach; ?>

                    </select>

                    <?php if (!$eligibleCases): ?>

                        <small>
                            No open, ongoing, or on-hold cases are currently available.
                        </small>

                    <?php endif; ?>

                </div>

                <div class="followup-form-group">

                    <label>
                        Follow-up Date &amp; Time
                        <span class="required">*</span>
                    </label>

                    <input
                        type="datetime-local"
                        name="followup_date"
                        required
                    >

                </div>

                <div class="followup-form-group">

                    <label>Method</label>

                    <select name="followup_method">

                        <option value="">
                            Select method (optional)
                        </option>

                        <option>In-person</option>
                        <option>Online</option>
                        <option>Phone Call</option>
                        <option>Email</option>
                        <option>Other</option>

                    </select>

                </div>

                <div class="followup-form-group">

                    <label>Notes / Purpose</label>

                    <textarea
                        name="followup_notes"
                        rows="4"
                        placeholder="Purpose or initial notes for this follow-up..."
                    ></textarea>

                </div>

                <div class="followup-modal-actions">

                    <button
                        type="button"
                        class="followup-btn-cancel"
                        onclick="closeFollowupModal('scheduleFollowupModal')"
                    >
                        Cancel
                    </button>

                    <button
                        type="submit"
                        class="followup-btn-save"
                        <?= !$eligibleCases ? 'disabled' : '' ?>
                    >
                        <i class="fas fa-calendar-check"></i>
                        Schedule
                    </button>

                </div>

            </form>

        </div>

    </div>

</div>

<!-- ============================================================
     EDIT MODAL
============================================================ -->

<div id="editFollowupModal" class="followup-modal">

    <div class="followup-modal-box">

        <div class="followup-modal-header">

            <div>
                <h2>Reschedule Follow-up</h2>

                <p>
                    Update the date, method, or notes.
                </p>
            </div>

            <button
                type="button"
                class="followup-close"
                onclick="closeFollowupModal('editFollowupModal')"
            >
                &times;
            </button>

        </div>

        <div class="followup-modal-body">

            <form
                method="POST"
                action="followups.php"
                id="editFollowupForm"
            >
                <input
                    type="hidden"
                    name="return_case_id"
                    value="<?= $selectedCaseId ?>"
                >

                <input
                    type="hidden"
                    name="action"
                    value="edit_followup"
                >

                <input
                    type="hidden"
                    name="csrf_token"
                    value="<?= followupEscape($csrfToken) ?>"
                >

                <input
                    type="hidden"
                    name="followup_id"
                    id="editFollowupId"
                >

                <div class="followup-form-group">

                    <label>
                        Follow-up Date &amp; Time
                        <span class="required">*</span>
                    </label>

                    <input
                        type="datetime-local"
                        name="followup_date"
                        id="editFollowupDate"
                        required
                    >

                </div>

                <div class="followup-form-group">

                    <label>Method</label>

                    <select
                        name="followup_method"
                        id="editFollowupMethod"
                    >

                        <option value="">
                            Select method (optional)
                        </option>

                        <option>In-person</option>
                        <option>Online</option>
                        <option>Phone Call</option>
                        <option>Email</option>
                        <option>Other</option>

                    </select>

                </div>

                <div class="followup-form-group">

                    <label>Notes / Purpose</label>

                    <textarea
                        name="followup_notes"
                        id="editFollowupNotes"
                        rows="4"
                    ></textarea>

                </div>

                <div class="followup-modal-actions">

                    <button
                        type="button"
                        class="followup-btn-cancel"
                        onclick="closeFollowupModal('editFollowupModal')"
                    >
                        Cancel
                    </button>

                    <button
                        type="submit"
                        class="followup-btn-save"
                    >
                        <i class="fas fa-save"></i>
                        Save Changes
                    </button>

                </div>

            </form>

        </div>

    </div>

</div>

<!-- ============================================================
     COMPLETE MODAL
============================================================ -->

<div id="completeFollowupModal" class="followup-modal">

    <div class="followup-modal-box">

        <div class="followup-modal-header">

            <div>
                <h2>Complete Follow-up</h2>

                <p>
                    Document the outcome of this follow-up activity.
                </p>
            </div>

            <button
                type="button"
                class="followup-close"
                onclick="closeFollowupModal('completeFollowupModal')"
            >
                &times;
            </button>

        </div>

        <div class="followup-modal-body">

            <form method="POST" action="followups.php">

                <input
                    type="hidden"
                    name="return_case_id"
                    value="<?= $selectedCaseId ?>"
                >

                <input
                    type="hidden"
                    name="action"
                    value="complete_followup"
                >

                <input
                    type="hidden"
                    name="csrf_token"
                    value="<?= followupEscape($csrfToken) ?>"
                >

                <input
                    type="hidden"
                    name="followup_id"
                    id="completeFollowupId"
                >

                <div class="followup-form-group">

                    <label>
                        Outcome Notes
                        <span class="required">*</span>
                    </label>

                    <textarea
                        name="followup_notes"
                        rows="5"
                        required
                        placeholder="Document the follow-up outcome..."
                    ></textarea>

                </div>

                <div class="followup-form-group">

                    <label>
                        Next Follow-up (Optional)
                    </label>

                    <input
                        type="datetime-local"
                        name="next_followup_date"
                    >

                    <small>
                        If entered, a new scheduled follow-up will be created under the same case.
                    </small>

                </div>

                <div class="followup-modal-actions">

                    <button
                        type="button"
                        class="followup-btn-cancel"
                        onclick="closeFollowupModal('completeFollowupModal')"
                    >
                        Cancel
                    </button>

                    <button
                        type="submit"
                        class="followup-btn-save"
                    >
                        <i class="fas fa-check"></i>
                        Complete
                    </button>

                </div>

            </form>

        </div>

    </div>

</div>

<!-- ============================================================
     VIEW MODAL
============================================================ -->

<div id="viewFollowupModal" class="followup-modal">

    <div class="followup-modal-box">

        <div class="followup-modal-header">

            <div>
                <h2>Follow-up Details</h2>

                <p>
                    Details of the selected follow-up activity.
                </p>
            </div>

            <button
                type="button"
                class="followup-close"
                onclick="closeFollowupModal('viewFollowupModal')"
            >
                &times;
            </button>

        </div>

        <div class="followup-modal-body">

            <div class="followup-details-grid">

                <div>
                    <label>Follow-up ID</label>
                    <strong id="viewFollowupId">-</strong>
                </div>

                <div>
                    <label>Student</label>
                    <strong id="viewFollowupStudent">-</strong>
                </div>

                <div>
                    <label>Student Number</label>
                    <strong id="viewFollowupNumber">-</strong>
                </div>

                <div>
                    <label>Case</label>
                    <strong id="viewFollowupCase">-</strong>
                </div>

                <div>
                    <label>Case ID</label>
                    <strong id="viewFollowupCaseId">-</strong>
                </div>

                <div>
                    <label>Schedule</label>
                    <strong id="viewFollowupDate">-</strong>
                </div>

                <div>
                    <label>Method</label>
                    <strong id="viewFollowupMethod">-</strong>
                </div>

                <div>
                    <label>Status</label>
                    <strong id="viewFollowupStatus">-</strong>
                </div>

                <div>
                    <label>Next Follow-up</label>
                    <strong id="viewFollowupNext">-</strong>
                </div>

            </div>

            <div class="followup-view-section">

                <label>Notes / Outcome</label>

                <div id="viewFollowupNotes">
                    -
                </div>

            </div>

            <div class="followup-modal-actions">

                <button
                    type="button"
                    class="followup-btn-cancel"
                    onclick="closeFollowupModal('viewFollowupModal')"
                >
                    Close
                </button>

            </div>

        </div>

    </div>

</div>

<!-- ============================================================
     STATUS REASON MODAL
============================================================ -->

<div id="statusFollowupModal" class="followup-modal">

    <div class="followup-modal-box">

        <div class="followup-modal-header">

            <div>
                <h2 id="statusFollowupHeading">
                    Update Follow-up
                </h2>

                <p>
                    Confirm this follow-up status.
                </p>
            </div>

            <button
                type="button"
                class="followup-close"
                onclick="closeFollowupModal('statusFollowupModal')"
            >
                &times;
            </button>

        </div>

        <div class="followup-modal-body">

            <form
                method="POST"
                action="followups.php"
                id="statusFollowupForm"
            >
                <input
                    type="hidden"
                    name="return_case_id"
                    value="<?= $selectedCaseId ?>"
                >

                <input
                    type="hidden"
                    name="action"
                    id="statusFollowupAction"
                >

                <input
                    type="hidden"
                    name="csrf_token"
                    value="<?= followupEscape($csrfToken) ?>"
                >

                <input
                    type="hidden"
                    name="followup_id"
                    id="statusFollowupId"
                >

                <div class="followup-form-group">

                    <label>Reason (Optional)</label>

                    <textarea
                        name="status_reason"
                        rows="3"
                        placeholder="Add a reason, if applicable..."
                    ></textarea>

                </div>

                <div class="followup-modal-actions">

                    <button
                        type="button"
                        class="followup-btn-cancel"
                        onclick="closeFollowupModal('statusFollowupModal')"
                    >
                        Cancel
                    </button>

                    <button
                        type="submit"
                        class="followup-btn-save"
                        id="statusFollowupSubmit"
                    >
                        Confirm
                    </button>

                </div>

            </form>

        </div>

    </div>

</div>

<!-- FLASH MESSAGE -->

<?php if ($flash): ?>

    <div
        id="followupFlash"
        class="followup-flash <?= followupEscape($flash['type']) ?>"
    >
        <?= followupEscape($flash['message']) ?>
    </div>

<?php endif; ?>

<!-- ============================================================
     CSS
============================================================ -->

<style>
    .dashboard-card-container {
        display: grid;
        grid-template-columns: repeat(auto-fit, minmax(220px, 1fr));
        gap: 20px;
        margin-bottom: 25px;
    }

    .followup-search-form {
        display: flex;
        flex-wrap: wrap;
        gap: 10px;
        margin-bottom: 20px;
    }

    .followup-search-form input,
    .followup-search-form select {
        padding: 11px 14px;
        border: 1px solid #d1d5db;
        border-radius: 8px;
        min-width: 180px;
        flex: 1;
    }

    .followup-search-form button,
    .followup-search-form a {
        display: inline-flex;
        align-items: center;
        justify-content: center;
        gap: 8px;
        padding: 10px 15px;
        border-radius: 8px;
        text-decoration: none;
    }

    .followup-status {
        display: inline-block;
        padding: 6px 10px;
        border-radius: 20px;
        font-size: 12px;
        font-weight: 600;
        background: #f3f4f6;
        color: #374151;
    }

    .followup-status.scheduled {
        background: #dbeafe;
        color: #1d4ed8;
    }

    .followup-status.completed {
        background: #d1fae5;
        color: #065f46;
    }

    .followup-status.missed {
        background: #fef3c7;
        color: #92400e;
    }

    .followup-status.cancelled {
        background: #fee2e2;
        color: #991b1b;
    }

    .overdue-label {
        display: block;
        color: #b91c1c;
        font-weight: 700;
        margin-top: 4px;
    }

    .followup-actions {
        display: flex;
        flex-wrap: wrap;
        gap: 6px;
        min-width: 230px;
    }

    .followup-actions button {
        white-space: nowrap;
    }

    .followup-pagination {
        display: flex;
        justify-content: flex-end;
        gap: 6px;
        margin-top: 20px;
        flex-wrap: wrap;
    }

    .followup-pagination a {
        display: inline-flex;
        align-items: center;
        justify-content: center;
        min-width: 36px;
        height: 36px;
        border: 1px solid #d1d5db;
        border-radius: 7px;
        text-decoration: none;
        color: #374151;
        padding: 0 10px;
    }

    .followup-pagination a.active {
        background: #198754;
        color: #fff;
        border-color: #198754;
    }

    .followup-modal {
        display: none;
        position: fixed;
        inset: 0;
        z-index: 9999;
        background: rgba(0, 0, 0, .55);
        padding: 20px;
        overflow-y: auto;
        align-items: center;
        justify-content: center;
    }

    .followup-modal-box {
        background: #fff;
        width: 100%;
        max-width: 800px;
        border-radius: 12px;
        overflow: hidden;
        box-shadow: 0 20px 50px rgba(0, 0, 0, .2);
        margin: auto;
    }

    .followup-modal-header {
        display: flex;
        justify-content: space-between;
        align-items: flex-start;
        gap: 15px;
        padding: 22px 25px;
        border-bottom: 1px solid #e5e7eb;
    }

    .followup-modal-header h2 {
        margin: 0;
        color: #1f2937;
        font-size: 20px;
    }

    .followup-modal-header p {
        margin: 6px 0 0;
        color: #6b7280;
        font-size: 14px;
    }

    .followup-close {
        border: none;
        background: none;
        font-size: 28px;
        cursor: pointer;
        color: #6b7280;
    }

    .followup-modal-body {
        padding: 25px;
    }

    .followup-form-group {
        margin-bottom: 20px;
    }

    .followup-form-group label {
        display: block;
        font-weight: 600;
        color: #374151;
        margin-bottom: 8px;
    }

    .followup-form-group input,
    .followup-form-group select,
    .followup-form-group textarea {
        width: 100%;
        padding: 12px 14px;
        border: 1px solid #d1d5db;
        border-radius: 8px;
        font-size: 14px;
        font-family: inherit;
        box-sizing: border-box;
        outline: none;
    }

    .followup-form-group textarea {
        resize: vertical;
        line-height: 1.6;
    }

    .followup-form-group small {
        display: block;
        color: #6b7280;
        font-size: 12px;
        margin-top: 7px;
    }

    .followup-form-group input:focus,
    .followup-form-group select:focus,
    .followup-form-group textarea:focus {
        border-color: #198754;
        box-shadow: 0 0 0 3px rgba(25, 135, 84, .1);
    }

    .followup-modal-actions {
        display: flex;
        justify-content: flex-end;
        gap: 12px;
        flex-wrap: wrap;
        padding-top: 10px;
    }

    .followup-btn-cancel,
    .followup-btn-save {
        padding: 12px 18px;
        border-radius: 8px;
        border: none;
        cursor: pointer;
        font-size: 14px;
        font-weight: 600;
    }

    .followup-btn-cancel {
        background: #f3f4f6;
        color: #374151;
    }

    .followup-btn-save {
        background: #198754;
        color: #fff;
    }

    .followup-btn-save:disabled {
        opacity: .5;
        cursor: not-allowed;
    }

    .followup-details-grid {
        display: grid;
        grid-template-columns: repeat(2, minmax(0, 1fr));
        gap: 15px;
        padding: 20px;
        background: #f9fafb;
        border: 1px solid #e5e7eb;
        border-radius: 10px;
    }

    .followup-details-grid label,
    .followup-view-section label {
        display: block;
        font-size: 12px;
        font-weight: 600;
        color: #6b7280;
        margin-bottom: 7px;
    }

    .followup-details-grid strong {
        font-size: 14px;
        color: #1f2937;
        overflow-wrap: anywhere;
    }

    .followup-view-section {
        margin-top: 20px;
    }

    .followup-view-section div {
        padding: 18px;
        border: 1px solid #e5e7eb;
        border-radius: 9px;
        background: #fff;
        color: #374151;
        font-size: 14px;
        line-height: 1.8;
        min-height: 50px;
        white-space: pre-wrap;
        overflow-wrap: anywhere;
    }

    .followup-flash {
        position: fixed;
        top: 20px;
        right: 20px;
        z-index: 10000;
        padding: 15px 20px;
        border-radius: 9px;
        box-shadow: 0 5px 20px rgba(0, 0, 0, .15);
        max-width: 400px;
        font-size: 14px;
        font-weight: 500;
    }

    .followup-flash.success {
        background: #d1e7dd;
        color: #0f5132;
    }

    .followup-flash.error {
        background: #f8d7da;
        color: #842029;
    }

    @media (max-width: 650px) {

        .followup-modal {
            padding: 10px;
        }

        .followup-modal-body {
            padding: 18px;
        }

        .followup-modal-actions {
            flex-direction: column-reverse;
        }

        .followup-modal-actions button {
            width: 100%;
        }

        .followup-search-form {
            flex-direction: column;
        }

        .followup-search-form button,
        .followup-search-form a {
            width: 100%;
        }

        .followup-details-grid {
            grid-template-columns: 1fr;
        }
    }
</style>

<!-- ============================================================
     JAVASCRIPT
============================================================ -->

<script>
    function openScheduleModal() {
        document.getElementById('scheduleFollowupModal').style.display = 'flex';
    }

    function closeFollowupModal(id) {
        document.getElementById(id).style.display = 'none';
    }

    // ----------------------------------------------------------
    // VIEW FOLLOW-UP
    // ----------------------------------------------------------

    document.querySelectorAll('.view-followup').forEach(btn => {

        btn.addEventListener('click', function () {

            const d = this.dataset;

            document.getElementById('viewFollowupId').textContent = '#' + d.id;
            document.getElementById('viewFollowupStudent').textContent = d.student || '-';
            document.getElementById('viewFollowupNumber').textContent = d.number || '-';
            document.getElementById('viewFollowupCase').textContent = d.case || '-';
            document.getElementById('viewFollowupCaseId').textContent = '#' + (d.caseid || '-');
            document.getElementById('viewFollowupDate').textContent = d.date || '-';
            document.getElementById('viewFollowupMethod').textContent = d.method || 'Not specified';
            document.getElementById('viewFollowupStatus').textContent = d.status || '-';
            document.getElementById('viewFollowupNext').textContent = d.next || 'Not scheduled';
            document.getElementById('viewFollowupNotes').textContent = d.notes || 'No notes recorded.';

            document.getElementById('viewFollowupModal').style.display = 'flex';
        });

    });

    // ----------------------------------------------------------
    // EDIT / RESCHEDULE FOLLOW-UP
    // ----------------------------------------------------------

    document.querySelectorAll('.edit-followup').forEach(btn => {

        btn.addEventListener('click', function () {

            const d = this.dataset;

            document.getElementById('editFollowupId').value = d.id;
            document.getElementById('editFollowupDate').value = d.date;
            document.getElementById('editFollowupMethod').value = d.method || '';
            document.getElementById('editFollowupNotes').value = d.notes || '';

            document.getElementById('editFollowupModal').style.display = 'flex';
        });

    });

    // ----------------------------------------------------------
    // COMPLETE FOLLOW-UP
    // ----------------------------------------------------------

    document.querySelectorAll('.complete-followup').forEach(btn => {

        btn.addEventListener('click', function () {

            document.getElementById('completeFollowupId').value = this.dataset.id;

            document.getElementById('completeFollowupModal').style.display = 'flex';
        });

    });

    // ----------------------------------------------------------
    // MISSED / CANCEL FOLLOW-UP
    // ----------------------------------------------------------

    document.querySelectorAll('.status-followup').forEach(btn => {

        btn.addEventListener('click', function () {

            const action = this.dataset.action;
            const id = this.dataset.id;

            document.getElementById('statusFollowupAction').value = action;
            document.getElementById('statusFollowupId').value = id;

            const missed = action === 'miss_followup';

            document.getElementById('statusFollowupHeading').textContent =
                missed
                    ? 'Mark Follow-up as Missed'
                    : 'Cancel Follow-up';

            document.getElementById('statusFollowupSubmit').textContent =
                missed
                    ? 'Confirm Missed'
                    : 'Confirm Cancellation';

            document.getElementById('statusFollowupModal').style.display = 'flex';
        });

    });

    // ----------------------------------------------------------
    // CLOSE MODALS WHEN CLICKING OUTSIDE
    // ----------------------------------------------------------

    window.addEventListener('click', e => {

        document.querySelectorAll('.followup-modal').forEach(m => {

            if (e.target === m) {
                m.style.display = 'none';
            }

        });

    });

    // ----------------------------------------------------------
    // CLOSE MODALS WITH ESCAPE
    // ----------------------------------------------------------

    window.addEventListener('keydown', e => {

        if (e.key === 'Escape') {

            document.querySelectorAll('.followup-modal').forEach(m => {
                m.style.display = 'none';
            });

        }

    });

    // ----------------------------------------------------------
    // AUTO-DISMISS FLASH MESSAGE
    // ----------------------------------------------------------

    const followupFlash = document.getElementById('followupFlash');

    if (followupFlash) {

        setTimeout(() => {

            followupFlash.style.opacity = '0';
            followupFlash.style.transition = 'opacity .5s';

            setTimeout(() => {
                followupFlash.remove();
            }, 500);

        }, 4500);

    }
</script>

<?php include __DIR__ . '/../includes/footer.php'; ?>
