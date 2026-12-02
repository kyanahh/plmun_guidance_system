
<?php
// COUNSELOR CASE MONITORING | counselor/cases.php

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/auth.php';

$activePage = 'cases';

requireLogin();
requireRole('counselor');

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

$db = $conn ?? $mysqli ?? $connection ?? null;

if (!$db instanceof mysqli) {
    die('Database connection unavailable.');
}

// --------------------------------------------------
// HELPER FUNCTIONS
// --------------------------------------------------

function cm_e($v)
{
    return htmlspecialchars((string) ($v ?? ''), ENT_QUOTES, 'UTF-8');
}

function cm_cols(mysqli $db, string $table): array
{
    $a = [];

    $r = $db->query("SHOW COLUMNS FROM `$table`");

    if ($r) {
        while ($x = $r->fetch_assoc()) {
            $a[] = $x['Field'];
        }
    }

    return $a;
}

function cm_pick(array $a, array $choices): ?string
{
    foreach ($choices as $c) {
        if (in_array($c, $a, true)) {
            return $c;
        }
    }

    return null;
}

function cm_name(array $c, string $a): string
{
    $f = cm_pick($c, ['first_name', 'firstname', 'fname']);
    $m = cm_pick($c, ['middle_name', 'middlename', 'mname']);
    $l = cm_pick($c, ['last_name', 'lastname', 'lname']);
    $s = cm_pick($c, ['suffix']);

    $p = [];

    if ($f) {
        $p[] = "COALESCE($a.`$f`,'')";
    }

    if ($m) {
        $p[] = "NULLIF($a.`$m`,'')";
    }

    if ($l) {
        $p[] = "COALESCE($a.`$l`,'')";
    }

    if ($s) {
        $p[] = "NULLIF($a.`$s`,'')";
    }

    return $p
        ? "TRIM(CONCAT_WS(' '," . implode(',', $p) . "))"
        : "'Unknown Student'";
}

function cm_flash($t, $m)
{
    $_SESSION['cm_flash'] = [
        'type' => $t,
        'message' => $m
    ];
}

function cm_redirect()
{
    header('Location: cases.php');
    exit;
}

// --------------------------------------------------
// COUNSELOR PROFILE
// --------------------------------------------------

$staffCols = cm_cols($db, 'staff_profiles');

$staffPK = cm_pick($staffCols, ['staff_id']);
$staffUF = cm_pick($staffCols, ['user_id']);

$uid = currentUserId();

if (!$staffPK || !$staffUF || !$uid) {
    die('Counselor profile structure unavailable.');
}

$stmt = $db->prepare(
    "SELECT `$staffPK`
     FROM staff_profiles
     WHERE `$staffUF` = ?
     LIMIT 1"
);

$stmt->bind_param('i', $uid);
$stmt->execute();

$prof = $stmt->get_result()->fetch_assoc();

$stmt->close();

if (!$prof) {
    die('Counselor profile not found.');
}

$cid = (int) $prof[$staffPK];

// --------------------------------------------------
// CASE TABLE STRUCTURE
// --------------------------------------------------

$cc = cm_cols($db, 'cases');

$casePK = cm_pick($cc, ['case_id']);
$titleCol = cm_pick($cc, ['case_title']);
$catCol = cm_pick($cc, ['case_category']);
$priorityCol = cm_pick($cc, ['case_priority']);
$statusCol = cm_pick($cc, ['case_status']);
$studentFK = cm_pick($cc, ['student_id']);
$counselorFK = cm_pick($cc, ['counselor_id']);
$recordFK = cm_pick($cc, ['counseling_record_id']);

if (!$casePK || !$titleCol || !$statusCol || !$studentFK || !$counselorFK) {
    die('Cases table is missing required fields.');
}

// --------------------------------------------------
// STUDENT TABLE STRUCTURE
// --------------------------------------------------

$sc = cm_cols($db, 'student_profiles');

$spPK = cm_pick($sc, ['student_id']);
$sn = cm_name($sc, 'sp');

$snc = cm_pick($sc, ['student_number', 'student_no', 'studentnum']);

$snExpr = $snc
    ? "COALESCE(sp.`$snc`,'')"
    : "'N/A'";

// --------------------------------------------------
// CSRF TOKEN
// --------------------------------------------------

if (empty($_SESSION['cm_csrf'])) {
    $_SESSION['cm_csrf'] = bin2hex(random_bytes(32));
}

$csrf = $_SESSION['cm_csrf'];

// --------------------------------------------------
// POST ACTIONS
// --------------------------------------------------

if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    if (!hash_equals($csrf, $_POST['csrf_token'] ?? '')) {
        cm_flash('error', 'Security token invalid.');
        cm_redirect();
    }

    $act = $_POST['action'] ?? '';
    $id = (int) ($_POST['case_id'] ?? 0);

    // ----------------------------------------------
    // EDIT CASE
    // ----------------------------------------------

    if ($act === 'edit' && $id > 0) {

    $t   = trim($_POST['case_title'] ?? '');
    $cat = trim($_POST['case_category'] ?? '');
    $pri = trim($_POST['case_priority'] ?? 'medium');
    $st  = trim($_POST['case_status'] ?? 'open');

    $allowedStatus = ['open', 'ongoing', 'on_hold', 'closed'];
    $allowedPriority = ['low', 'medium', 'high', 'urgent'];

    $allowedCategories = [
        'Academic',
        'Personal/Emotional',
        'Social/Interpersonal',
        'Family',
        'Career',
        'Behavioral',
        'Health',
        'Financial',
        'Crisis',
        'Other'
    ];

    if (
        $t === '' ||
        !in_array($pri, $allowedPriority, true) ||
        !in_array($st, $allowedStatus, true) ||
        ($catCol && !in_array($cat, $allowedCategories, true))
    ) {
        cm_flash('error', 'Please provide valid case details and status.');
        cm_redirect();
    }

    // Build update query based on available columns
    $sets = ["`$titleCol` = ?"];
    $types = 's';
    $vals = [$t];

    if ($catCol) {
        $sets[] = "`$catCol` = ?";
        $types .= 's';
        $vals[] = $cat;
    }

    if ($priorityCol) {
        $sets[] = "`$priorityCol` = ?";
        $types .= 's';
        $vals[] = $pri;
    }

    $sets[] = "`$statusCol` = ?";
    $types .= 's';
    $vals[] = $st;

    // Update timestamp only when the column exists
   if (in_array('updated_at', $cc, true)) {
        $sets[] = 'updated_at=NOW()';
    }
    // Counselor ownership restriction
    $sql = "
        UPDATE cases
        SET " . implode(', ', $sets) . "
        WHERE `$casePK` = ?
          AND `$counselorFK` = ?
    ";

    $types .= 'ii';
    $vals[] = $id;
    $vals[] = $cid;

    $stmt = $db->prepare($sql);

    if (!$stmt) {
        cm_flash('error', 'Unable to prepare case update.');
        cm_redirect();
    }

    $stmt->bind_param($types, ...$vals);

    if ($stmt->execute()) {

        cm_flash('success', 'Case updated successfully.');

    } else {

        cm_flash('error', 'Failed to update case. Please try again.');
    }

    $stmt->close();

    cm_redirect();
}
}

// --------------------------------------------------
// SEARCH AND FILTER
// --------------------------------------------------

$search = trim($_GET['q'] ?? '');
$filter = $_GET['status'] ?? '';

$valid = [
    'open',
    'ongoing',
    'on_hold',
    'closed'
];

$where = "c.`$counselorFK` = ?";
$types = 'i';
$params = [$cid];

if ($filter && in_array($filter, $valid, true)) {
    $where .= " AND c.`$statusCol` = ?";
    $types .= 's';
    $params[] = $filter;
}

if ($search !== '') {
    $where .= " AND (
        c.`$titleCol` LIKE ?
        OR $sn LIKE ?
        OR $snExpr LIKE ?
    )";

    $types .= 'sss';

    $like = '%' . $search . '%';

    array_push($params, $like, $like, $like);
}

// --------------------------------------------------
// TOTAL CASE COUNT
// --------------------------------------------------

$join = "LEFT JOIN student_profiles sp
         ON sp.`$spPK` = c.`$studentFK`";

$stmt = $db->prepare(
    "SELECT COUNT(*) total
     FROM cases c
     $join
     WHERE $where"
);

$stmt->bind_param($types, ...$params);
$stmt->execute();

$total = (int) $stmt->get_result()->fetch_assoc()['total'];

$stmt->close();

// --------------------------------------------------
// PAGINATION
// --------------------------------------------------

$page = max(1, (int) ($_GET['page'] ?? 1));

$limit = 10;

$pages = max(1, (int) ceil($total / $limit));

$page = min($page, $pages);

$offset = ($page - 1) * $limit;

// --------------------------------------------------
// FETCH CASES
// --------------------------------------------------

$fields = "c.*, $sn AS student_name, $snExpr AS student_number";

$sql = "SELECT $fields
        FROM cases c
        $join
        WHERE $where
        ORDER BY c.`$casePK` DESC
        LIMIT $limit OFFSET $offset";

$stmt = $db->prepare($sql);

$stmt->bind_param($types, ...$params);
$stmt->execute();

$cases = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);

$stmt->close();

// --------------------------------------------------
// CASE STATISTICS
// --------------------------------------------------

$stats = [];

foreach ($valid as $v) {
    $stats[$v] = 0;
}

$stmt = $db->prepare(
    "SELECT `$statusCol` st, COUNT(*) n
     FROM cases
     WHERE `$counselorFK` = ?
     GROUP BY `$statusCol`"
);

$stmt->bind_param('i', $cid);
$stmt->execute();

$r = $stmt->get_result();

while ($x = $r->fetch_assoc()) {
    if (isset($stats[$x['st']])) {
        $stats[$x['st']] = (int) $x['n'];
    }
}

$stmt->close();

// --------------------------------------------------
// PAGE LAYOUT
// --------------------------------------------------

include __DIR__ . '/../includes/header.php';
include __DIR__ . '/../includes/sidebar.php';
include __DIR__ . '/../includes/navbar.php';
?>

<style>
    .cm-page {
        padding: 24px;
        max-width: 100%;
        box-sizing: border-box;
    }

    .cm-page-title {
        margin-bottom: 22px;
    }

    .cm-page-title h1 {
        margin: 0 0 7px;
        color: #087b49;
        font-size: 28px;
    }

    .cm-page-title p {
        margin: 0;
        color: #64748b;
    }

    .cm-summary {
        display: grid;
        grid-template-columns: repeat(auto-fit, minmax(220px, 1fr));
        gap: 20px;
        margin-bottom: 25px;
    }

    .cm-summary-card,
    .cm-content-card {
        background: #fff;
        border: 1px solid #e2e8f0;
        border-radius: 14px;
        box-shadow: 0 2px 8px rgba(15, 23, 42, .04);
    }

    .cm-summary-card {
        padding: 20px;
    }

    .cm-summary-label {
        color: #64748b;
        font-size: 14px;
    }

    .cm-summary-value {
        font-size: 28px;
        font-weight: 700;
        color: #087b49;
        margin-top: 9px;
    }

    .cm-content-card {
        padding: 22px;
        margin-bottom: 22px;
    }

    .cm-card-heading {
        margin-bottom: 18px;
    }

    .cm-card-heading h2 {
        font-size: 18px;
        color: #087b49;
        margin: 0 0 5px;
    }

    .cm-card-heading p {
        margin: 0;
        color: #64748b;
        font-size: 14px;
    }

    .cm-search {
        display: flex;
        gap: 10px;
        flex-wrap: wrap;
        margin-bottom: 18px;
    }

    .cm-search input {
        flex: 1;
        min-width: 250px;
    }

    .cm-search input,
    .cm-search select,
    .cm-modal input,
    .cm-modal select {
        padding: 11px 13px;
        border: 1px solid #cbd5e1;
        border-radius: 8px;
        box-sizing: border-box;
    }

    .cm-search button,
    .cm-btn {
        padding: 10px 16px;
        border-radius: 8px;
        cursor: pointer;
        font-weight: 600;
    }

    .cm-primary {
        background: #087b49;
        color: white;
        border: 1px solid #087b49;
    }

    .cm-outline {
        background: white;
        color: #087b49;
        border: 1px solid #087b49;
        text-decoration: none;
        display: inline-block;
    }

    .cm-table-wrap {
        overflow-x: auto;
    }

    .cm-table {
        width: 100%;
        border-collapse: collapse;
        min-width: 850px;
    }

    .cm-table th {
        background: #f8fafc;
        color: #475569;
        font-size: 12px;
        letter-spacing: .04em;
        text-align: left;
        padding: 13px 12px;
        border-bottom: 1px solid #e2e8f0;
    }

    .cm-table td {
        padding: 13px 12px;
        border-bottom: 1px solid #e2e8f0;
        color: #334155;
    }

    .cm-actions {
        display: flex;
        gap: 7px;
        flex-wrap: wrap;
    }

    .cm-alert {
        padding: 13px 16px;
        border-radius: 9px;
        margin-bottom: 18px;
    }

    .cm-alert-success {
        background: #d1e7dd;
        color: #0f5132;
    }

    .cm-alert-error {
        background: #f8d7da;
        color: #842029;
    }

    .cm-pagination {
        display: flex;
        justify-content: flex-end;
        gap: 10px;
        align-items: center;
        margin-top: 18px;
        flex-wrap: wrap;
    }

    .cm-pagination a {
        color: #087b49;
        text-decoration: none;
        padding: 8px 12px;
        border: 1px solid #cbd5e1;
        border-radius: 7px;
    }

    .cm-modal {
        display: none;
        position: fixed;
        inset: 0;
        background: rgba(15, 23, 42, .55);
        z-index: 9999;
        overflow: auto;
        padding: 20px;
    }

    .cm-modal-box {
        max-width: 600px;
        margin: 40px auto;
        background: white;
        border-radius: 14px;
        padding: 24px;
        box-shadow: 0 15px 50px rgba(0, 0, 0, .2);
    }

    .cm-modal-box h3 {
        margin-top: 0;
        color: #087b49;
    }

    .cm-modal label {
        display: block;
        font-weight: 600;
        margin-top: 13px;
    }

    .cm-modal input,
    .cm-modal select {
        width: 100%;
        margin-top: 7px;
    }

    .cm-modal-actions {
        display: flex;
        justify-content: flex-end;
        gap: 10px;
        margin-top: 22px;
    }

    @media (max-width: 700px) {
        .cm-page {
            padding: 15px;
        }

        .cm-content-card {
            padding: 15px;
        }

        .cm-summary {
            grid-template-columns: 1fr 1fr;
        }
    }
</style>

<div class="main-wrapper">
    <div class="page-content cm-page">

        <div class="page-title cm-page-title">
            <h1>Case Monitoring</h1>
            <p>Manage and monitor your assigned student cases and interventions.</p>
        </div>

        <?php
        if (!empty($_SESSION['cm_flash'])) {
            $f = $_SESSION['cm_flash'];
            unset($_SESSION['cm_flash']);
        ?>
            <div class="cm-alert cm-alert-<?= cm_e($f['type']) ?>">
                <?= cm_e($f['message']) ?>
            </div>
        <?php } ?>

        <!-- CASE SUMMARY -->
        <div class="cm-summary">

            <?php
            foreach ([
                'open' => 'Open',
                'ongoing' => 'Ongoing',
                'on_hold' => 'On Hold',
                'closed' => 'Closed'
            ] as $k => $label):
            ?>

                <div class="cm-summary-card">
                    <div class="cm-summary-label">
                        <?= cm_e($label) ?>
                    </div>

                    <div class="cm-summary-value">
                        <?= (int) $stats[$k] ?>
                    </div>
                </div>

            <?php endforeach; ?>

        </div>

        <!-- CASE HISTORY -->
        <div class="cm-content-card">

            <div class="cm-card-heading">
                <h2>Case History</h2>
                <p>Review, update, and manage your assigned student cases.</p>
            </div>

            <!-- SEARCH AND FILTER -->
            <form method="get" class="cm-search">

                <input
                    name="q"
                    value="<?= cm_e($search) ?>"
                    placeholder="Search case, student, student number..."
                >

                <select name="status">
                    <option value="">All statuses</option>

                    <?php foreach ($valid as $v): ?>
                        <option
                            value="<?= cm_e($v) ?>"
                            <?= $filter === $v ? 'selected' : '' ?>
                        >
                            <?= cm_e(ucwords(str_replace('_', ' ', $v))) ?>
                        </option>
                    <?php endforeach; ?>

                </select>

                <button class="cm-primary">
                    Search
                </button>

                <?php if ($search !== '' || $filter !== ''): ?>
                    <a class="cm-btn cm-outline" href="cases.php">
                        Reset
                    </a>
                <?php endif; ?>

            </form>

            <!-- CASE TABLE -->
            <div class="cm-table-wrap">

                <table class="cm-table">

                    <thead>
                        <tr>
                            <th>CASE ID</th>
                            <th>STUDENT</th>
                            <th>STUDENT NUMBER</th>
                            <th>CASE TITLE</th>
                            <th>CATEGORY</th>
                            <th>PRIORITY</th>
                            <th>STATUS</th>
                            <th>ACTION</th>
                        </tr>
                    </thead>

                    <tbody>

                        <?php if (!$cases): ?>

                            <tr>
                                <td colspan="8" style="text-align:center;padding:30px">
                                    No cases found.
                                </td>
                            </tr>

                        <?php endif; ?>

                        <?php foreach ($cases as $c): ?>

                            <tr>

                                <td>
                                    #<?= (int) $c[$casePK] ?>
                                </td>

                                <td>
                                    <?= cm_e($c['student_name']) ?>
                                </td>

                                <td>
                                    <?= cm_e($c['student_number']) ?>
                                </td>

                                <td>
                                    <?= cm_e($c[$titleCol]) ?>
                                </td>

                                <td>
                                    <?= cm_e($catCol ? $c[$catCol] : '—') ?>
                                </td>

                                <td>
                                    <?= cm_e($priorityCol ? ucfirst($c[$priorityCol]) : '—') ?>
                                </td>

                                <td>
                                    <?= cm_e(ucwords(str_replace('_', ' ', $c[$statusCol]))) ?>
                                </td>

                                <td>

                                    <div class="cm-actions">

                                        <button
                                            type="button"
                                            class="cm-btn cm-outline cm-edit"
                                            data-case="<?= (int) $c[$casePK] ?>"
                                            data-title="<?= cm_e($c[$titleCol]) ?>"
                                            data-category="<?= cm_e($catCol ? $c[$catCol] : '') ?>"
                                            data-priority="<?= cm_e($priorityCol ? $c[$priorityCol] : 'medium') ?>"
                                            data-status="<?= cm_e($c[$statusCol]) ?>"
                                        >
                                            Edit
                                        </button>

                                        <a class="cm-btn cm-outline"
                                        href="followups.php?case_id=<?= (int)$c[$casePK] ?>">
                                            Follow-ups
                                        </a>

                                    </div>

                                </td>

                            </tr>

                        <?php endforeach; ?>

                    </tbody>

                </table>

            </div>

            <!-- PAGINATION -->
            <div class="cm-pagination">

                <span>
                    Showing <?= count($cases) ?> of <?= $total ?> case(s)
                    · Page <?= $page ?> of <?= $pages ?>
                </span>

                <?php if ($page > 1): ?>

                    <a href="?<?= http_build_query([
                        'q' => $search,
                        'status' => $filter,
                        'page' => $page - 1
                    ]) ?>">
                        &laquo; Previous
                    </a>

                <?php endif; ?>

                <?php if ($page < $pages): ?>

                    <a href="?<?= http_build_query([
                        'q' => $search,
                        'status' => $filter,
                        'page' => $page + 1
                    ]) ?>">
                        Next &raquo;
                    </a>

                <?php endif; ?>

            </div>

        </div>

    </div>
</div>

<!-- EDIT CASE MODAL -->
<div id="cmEditModal" class="cm-modal">

    <div class="cm-modal-box">

        <h3>Edit Case</h3>

        <form method="post">

            <input
                type="hidden"
                name="csrf_token"
                value="<?= cm_e($csrf) ?>"
            >

            <input
                type="hidden"
                name="action"
                value="edit"
            >

            <input
                type="hidden"
                name="case_id"
                id="cmCaseId"
            >

            <label>Case Title</label>

            <input
                required
                name="case_title"
                id="cmTitle"
            >

            <label>Category</label>

            <select name="case_category" id="cmCategory">
                <option>Academic</option>
                <option>Personal/Emotional</option>
                <option>Social/Interpersonal</option>
                <option>Family</option>
                <option>Career</option>
                <option>Behavioral</option>
                <option>Health</option>
                <option>Financial</option>
                <option>Crisis</option>
                <option>Other</option>
            </select>

            <label>Priority</label>

            <select name="case_priority" id="cmPriority">
                <option value="low">Low</option>
                <option value="medium">Medium</option>
                <option value="high">High</option>
                <option value="urgent">Urgent</option>
            </select>

            <label>Status</label>

            <select name="case_status" id="cmStatus">
                <option value="open">Open</option>
                <option value="ongoing">Ongoing</option>
                <option value="on_hold">On Hold</option>
                <option value="closed">Closed</option>
            </select>

            <div class="cm-modal-actions">

                <button
                    type="button"
                    class="cm-btn cm-outline"
                    onclick="cmClose()"
                >
                    Cancel
                </button>

                <button class="cm-btn cm-primary">
                    Save Changes
                </button>

            </div>

        </form>

    </div>

</div>

<script>
    const cmModal = document.getElementById('cmEditModal');

    function cmClose() {
        cmModal.style.display = 'none';
    }

    document.querySelectorAll('.cm-edit').forEach(b => {
        b.addEventListener('click', () => {

            document.getElementById('cmCaseId').value = b.dataset.case;
            document.getElementById('cmTitle').value = b.dataset.title;
            document.getElementById('cmCategory').value = b.dataset.category;
            document.getElementById('cmPriority').value = b.dataset.priority;
            document.getElementById('cmStatus').value = b.dataset.status;

            cmModal.style.display = 'block';
        });
    });

    cmModal.addEventListener('click', e => {
        if (e.target === cmModal) {
            cmClose();
        }
    });

    window.addEventListener('keydown', e => {
        if (e.key === 'Escape') {
            cmClose();
        }
    });
</script>

<?php include __DIR__ . '/../includes/footer.php'; ?>
