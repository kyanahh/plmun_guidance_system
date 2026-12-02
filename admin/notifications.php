
<?php
// ============================================================
// ADMIN NOTIFICATION MONITORING
// File: admin/notifications.php
// Read-only monitoring of system notifications.
// ============================================================

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/auth.php';

requireLogin();
requireRole('administrator');

$activePage = 'notifications';

// ------------------------------------------------------------
// HELPER FUNCTIONS
// ------------------------------------------------------------
function adminNotificationEscape($value): string
{
    return htmlspecialchars(
        (string)($value ?? ''),
        ENT_QUOTES,
        'UTF-8'
    );
}

function adminNotificationPrepare(
    mysqli $conn,
    string $sql,
    string $types = '',
    array $params = []
): mysqli_stmt {

    $stmt = $conn->prepare($sql);

    if (!$stmt) {
        throw new Exception('Unable to prepare notification query.');
    }

    if (!empty($params)) {
        $bindParams = [];
        $bindParams[] = &$types;

        foreach ($params as &$param) {
            $bindParams[] = &$param;
        }

        call_user_func_array(
            [$stmt, 'bind_param'],
            $bindParams
        );
    }

    if (!$stmt->execute()) {
        $error = $stmt->error;
        $stmt->close();

        throw new Exception('Notification query failed: ' . $error);
    }

    return $stmt;
}

// ------------------------------------------------------------
// FILTERS
// ------------------------------------------------------------
$search = trim($_GET['search'] ?? '');
$roleFilter = trim($_GET['role'] ?? '');
$typeFilter = trim($_GET['type'] ?? '');
$readFilter = trim($_GET['read'] ?? '');

$page = max(1, (int)($_GET['page'] ?? 1));
$limit = 10;

// ------------------------------------------------------------
// VALIDATE FILTERS
// ------------------------------------------------------------
$allowedRoles = [
    'administrator',
    'counselor',
    'student'
];

if (!in_array($roleFilter, $allowedRoles, true)) {
    $roleFilter = '';
}

if (!in_array($readFilter, ['read', 'unread'], true)) {
    $readFilter = '';
}

// ------------------------------------------------------------
// NOTIFICATION TYPE OPTIONS
// ------------------------------------------------------------
$typeOptions = [];

$typeResult = $conn->query("
    SELECT DISTINCT notification_type
    FROM notifications
    WHERE notification_type IS NOT NULL
      AND notification_type <> ''
    ORDER BY notification_type ASC
");

if ($typeResult) {
    while ($row = $typeResult->fetch_assoc()) {
        $typeOptions[] = $row['notification_type'];
    }
}

// ------------------------------------------------------------
// BUILD FILTER CONDITIONS
// ------------------------------------------------------------
$where = [];
$params = [];
$types = '';

if ($search !== '') {

    $where[] = "(
        n.notification_title LIKE ?
        OR n.notification_message LIKE ?
        OR u.username LIKE ?
        OR u.email LIKE ?
        OR sp.first_name LIKE ?
        OR sp.last_name LIKE ?
        OR st.first_name LIKE ?
        OR st.last_name LIKE ?
        OR st.student_number LIKE ?
    )";

    $searchTerm = '%' . $search . '%';

    for ($i = 0; $i < 9; $i++) {
        $params[] = $searchTerm;
        $types .= 's';
    }
}

if ($roleFilter !== '') {
    $where[] = 'u.role = ?';
    $params[] = $roleFilter;
    $types .= 's';
}

if ($typeFilter !== '') {
    $where[] = 'n.notification_type = ?';
    $params[] = $typeFilter;
    $types .= 's';
}

if ($readFilter === 'read') {
    $where[] = 'n.is_read = 1';
}

if ($readFilter === 'unread') {
    $where[] = 'n.is_read = 0';
}

$whereSQL = '';

if (!empty($where)) {
    $whereSQL = 'WHERE ' . implode(' AND ', $where);
}

// ------------------------------------------------------------
// SHARED RECIPIENT JOINS
// ------------------------------------------------------------
$recipientJoins = "
    LEFT JOIN users u
        ON n.user_id = u.user_id

    LEFT JOIN staff_profiles sp
        ON sp.user_id = u.user_id

    LEFT JOIN student_profiles st
        ON st.user_id = u.user_id
";

// ------------------------------------------------------------
// NOTIFICATION STATISTICS
// These are system-wide totals.
// ------------------------------------------------------------
$stats = [
    'total' => 0,
    'unread' => 0,
    'read' => 0
];

$statsResult = $conn->query("
    SELECT
        COUNT(*) AS total,
        COALESCE(SUM(is_read = 0), 0) AS unread,
        COALESCE(SUM(is_read = 1), 0) AS read_count
    FROM notifications
");

if ($statsResult) {
    $statsRow = $statsResult->fetch_assoc();

    $stats['total'] = (int)$statsRow['total'];
    $stats['unread'] = (int)$statsRow['unread'];
    $stats['read'] = (int)$statsRow['read_count'];
}

// ------------------------------------------------------------
// COUNT FILTERED NOTIFICATIONS
// ------------------------------------------------------------
$countSQL = "
    SELECT COUNT(*) AS total
    FROM notifications n
    $recipientJoins
    $whereSQL
";

$countStmt = adminNotificationPrepare(
    $conn,
    $countSQL,
    $types,
    $params
);

$countResult = $countStmt->get_result();
$totalNotifications = (int)$countResult->fetch_assoc()['total'];

$countStmt->close();

$totalPages = max(
    1,
    (int)ceil($totalNotifications / $limit)
);

if ($page > $totalPages) {
    $page = $totalPages;
}

$offset = ($page - 1) * $limit;


// ------------------------------------------------------------
// FETCH NOTIFICATIONS
// ------------------------------------------------------------
$dataSQL = "
    SELECT
        n.notification_id,
        n.user_id,
        n.notification_title,
        n.notification_message,
        n.notification_type,
        n.related_id,
        n.is_read,
        n.created_at,

        u.username,
        u.email,
        u.role,

        sp.first_name AS staff_first_name,
        sp.middle_name AS staff_middle_name,
        sp.last_name AS staff_last_name,
        sp.suffix AS staff_suffix,
        sp.position AS staff_position,

        st.student_number,
        st.first_name AS student_first_name,
        st.middle_name AS student_middle_name,
        st.last_name AS student_last_name,
        st.suffix AS student_suffix

    FROM notifications n

    LEFT JOIN users u
        ON n.user_id = u.user_id

    LEFT JOIN staff_profiles sp
        ON sp.user_id = u.user_id

    LEFT JOIN student_profiles st
        ON st.user_id = u.user_id

    $whereSQL

    ORDER BY n.created_at DESC

    LIMIT $limit OFFSET $offset
";

$dataStmt = $conn->prepare($dataSQL);

if (!$dataStmt) {
    die('Notification query preparation failed: ' . $conn->error);
}

if (!empty($params)) {

    $bindParams = [];
    $bindParams[] = &$types;

    foreach ($params as $key => $value) {
        $params[$key] = $value;
        $bindParams[] = &$params[$key];
    }

    call_user_func_array(
        [$dataStmt, 'bind_param'],
        $bindParams
    );
}

if (!$dataStmt->execute()) {
    die('Notification query execution failed: ' . $dataStmt->error);
}

$dataResult = $dataStmt->get_result();

if (!$dataResult) {
    die('Unable to retrieve notification results: ' . $dataStmt->error);
}

$adminSystemNotifications = [];

while ($row = $dataResult->fetch_assoc()) {

    if (($row['role'] ?? '') === 'student') {

        $firstName = $row['student_first_name'] ?? '';
        $middleName = $row['student_middle_name'] ?? '';
        $lastName = $row['student_last_name'] ?? '';
        $suffix = $row['student_suffix'] ?? '';

    } else {

        $firstName = $row['staff_first_name'] ?? '';
        $middleName = $row['staff_middle_name'] ?? '';
        $lastName = $row['staff_last_name'] ?? '';
        $suffix = $row['staff_suffix'] ?? '';

    }

    $fullName = trim(
        $firstName . ' ' .
        $middleName . ' ' .
        $lastName . ' ' .
        $suffix
    );

    $row['recipient_name'] = $fullName !== ''
        ? $fullName
        : 'Profile incomplete';

    $row['recipient_position'] =
        $row['staff_position'] ?? '';

    $adminSystemNotifications[] = $row;
}


$dataStmt->close();

// ------------------------------------------------------------
// SHARED ADMIN LAYOUT
// ------------------------------------------------------------
require_once __DIR__ . '/../includes/header.php';
require_once __DIR__ . '/../includes/sidebar.php';
?>

<div class="main-wrapper">

    <?php require_once __DIR__ . '/../includes/navbar.php'; ?>

    <div class="page-content">

        <!-- PAGE HEADER -->
        <div class="page-title">
            <h1>Notification Monitoring</h1>

            <p class="page-subtitle">
                Monitor system notifications sent to students,
                counselors, and administrators.
            </p>
        </div>

        <!-- =================================================
             STATISTICS
        ================================================== -->
        <div class="row g-3 mb-4">

            <div class="col-md-4">
                <div class="dashboard-card">

                    <div class="dashboard-card-icon">
                        <i class="fas fa-bell"></i>
                    </div>

                    <div class="dashboard-card-label">
                        Total Notifications
                    </div>

                    <div class="dashboard-card-value">
                        <?= number_format($stats['total']) ?>
                    </div>

                </div>
            </div>

            <div class="col-md-4">
                <div class="dashboard-card">

                    <div class="dashboard-card-icon">
                        <i class="fas fa-envelope"></i>
                    </div>

                    <div class="dashboard-card-label">
                        Unread Notifications
                    </div>

                    <div class="dashboard-card-value">
                        <?= number_format($stats['unread']) ?>
                    </div>

                </div>
            </div>

            <div class="col-md-4">
                <div class="dashboard-card">

                    <div class="dashboard-card-icon">
                        <i class="fas fa-envelope-open"></i>
                    </div>

                    <div class="dashboard-card-label">
                        Read Notifications
                    </div>

                    <div class="dashboard-card-value">
                        <?= number_format($stats['read']) ?>
                    </div>

                </div>
            </div>

        </div>

        <!-- =================================================
             SYSTEM NOTIFICATIONS
        ================================================== -->
        <div class="content-card">

            <div class="content-card-header">

                <div>
                    <div class="content-card-title">
                        <i class="fas fa-bell"></i>
                        System Notifications
                    </div>

                    <p class="text-muted small mb-0">
                        All notifications generated by the system,
                        including student and counselor notifications.
                    </p>
                </div>

            </div>

            <!-- FILTERS -->
            <div class="p-3">

                <form method="GET">

                    <div class="row g-2">

                        <div class="col-lg-4">

                            <input
                                type="text"
                                name="search"
                                class="form-control"
                                placeholder="Search notification or recipient..."
                                value="<?= adminNotificationEscape($search) ?>"
                            >

                        </div>

                        <div class="col-lg-2">

                            <select
                                name="role"
                                class="form-select"
                            >

                                <option value="">
                                    All Roles
                                </option>

                                <option
                                    value="administrator"
                                    <?= $roleFilter === 'administrator' ? 'selected' : '' ?>
                                >
                                    Administrator
                                </option>

                                <option
                                    value="counselor"
                                    <?= $roleFilter === 'counselor' ? 'selected' : '' ?>
                                >
                                    Counselor
                                </option>

                                <option
                                    value="student"
                                    <?= $roleFilter === 'student' ? 'selected' : '' ?>
                                >
                                    Student
                                </option>

                            </select>

                        </div>

                        <div class="col-lg-2">

                            <select
                                name="type"
                                class="form-select"
                            >

                                <option value="">
                                    All Types
                                </option>

                                <?php foreach ($typeOptions as $type): ?>

                                    <option
                                        value="<?= adminNotificationEscape($type) ?>"
                                        <?= $typeFilter === $type ? 'selected' : '' ?>
                                    >
                                        <?= adminNotificationEscape(
                                            ucwords(str_replace('_', ' ', $type))
                                        ) ?>
                                    </option>

                                <?php endforeach; ?>

                            </select>

                        </div>

                        <div class="col-lg-2">

                            <select
                                name="read"
                                class="form-select"
                            >

                                <option value="">
                                    All Read Status
                                </option>

                                <option
                                    value="unread"
                                    <?= $readFilter === 'unread' ? 'selected' : '' ?>
                                >
                                    Unread
                                </option>

                                <option
                                    value="read"
                                    <?= $readFilter === 'read' ? 'selected' : '' ?>
                                >
                                    Read
                                </option>

                            </select>

                        </div>

                        <div class="col-lg-2">

                            <button
                                type="submit"
                                class="btn btn-primary-green w-100"
                            >
                                <i class="fas fa-search"></i>
                                Search
                            </button>

                        </div>

                    </div>

                    <div class="mt-2">

                        <a
                            href="notifications.php"
                            class="btn btn-sm btn-outline-secondary"
                        >
                            <i class="fas fa-redo"></i>
                            Reset Filters
                        </a>

                    </div>

                </form>

            </div>

            <!-- NOTIFICATIONS TABLE -->
            <div class="table-container">

                <table class="system-table">

                    <thead>
                        <tr>
                            <th>ID</th>
                            <th>RECIPIENT</th>
                            <th>ROLE</th>
                            <th>NOTIFICATION</th>
                            <th>TYPE</th>
                            <th>STATUS</th>
                            <th>DATE</th>
                            <th>ACTION</th>
                        </tr>
                    </thead>

                    <tbody>

                    <?php if (empty($adminSystemNotifications)): ?>

                        <tr>
                            <td colspan="8" class="text-center py-4">

                                <div class="py-4">

                                    <i
                                        class="fas fa-bell-slash"
                                        style="font-size:38px;color:#bbb;display:block;margin-bottom:12px;"
                                    ></i>

                                    <strong>No notifications found.</strong>

                                    <p class="text-muted mb-0">
                                        There are no notifications matching your search or filters.
                                    </p>

                                </div>

                            </td>
                        </tr>

                    <?php else: ?>

                        <?php foreach ($adminSystemNotifications as $notification): ?>

                            <?php
                            $role = $notification['role'] ?? 'Unknown';

                            $roleLabel = ucfirst($role);

                            $notificationType = $notification['notification_type']
                                ?? 'General';

                            $notificationDate = !empty($notification['created_at'])
                                ? date(
                                    'M d, Y h:i A',
                                    strtotime($notification['created_at'])
                                )
                                : 'N/A';

                            $notificationData = [
                                'id' => $notification['notification_id'],
                                'title' => $notification['notification_title'],
                                'message' => $notification['notification_message'],
                                'recipient' => $notification['recipient_name'],
                                'email' => $notification['email'] ?? '',
                                'username' => $notification['username'] ?? '',
                                'role' => $roleLabel,
                                'type' => ucwords(
                                    str_replace('_', ' ', $notificationType)
                                ),
                                'status' => (int)$notification['is_read'] === 1
                                    ? 'Read'
                                    : 'Unread',
                                'date' => $notificationDate,
                                'related_id' => $notification['related_id']
                            ];

                            $encodedNotification = json_encode(
                                $notificationData,
                                JSON_HEX_TAG |
                                JSON_HEX_APOS |
                                JSON_HEX_QUOT |
                                JSON_HEX_AMP
                            );
                            ?>

                            <tr>

                                <td>
                                    <strong>
                                        #<?= (int)$notification['notification_id'] ?>
                                    </strong>
                                </td>

                                <td>

                                    <strong>
                                        <?= adminNotificationEscape(
                                            $notification['recipient_name']
                                        ) ?>
                                    </strong>

                                    <div class="small text-muted">
                                        <?= adminNotificationEscape(
                                            $notification['username'] ?? ''
                                        ) ?>
                                    </div>

                                    <div class="small text-muted">
                                        <?= adminNotificationEscape(
                                            $notification['email'] ?? ''
                                        ) ?>
                                    </div>

                                    <?php if ($role === 'student'): ?>

                                        <div class="small text-muted">
                                            <?= adminNotificationEscape(
                                                $notification['student_number'] ?? ''
                                            ) ?>
                                        </div>

                                    <?php elseif (!empty($notification['recipient_position'])): ?>

                                        <div class="small text-muted">
                                            <?= adminNotificationEscape(
                                                $notification['recipient_position']
                                            ) ?>
                                        </div>

                                    <?php endif; ?>

                                </td>

                                <td>
                                    <?= adminNotificationEscape($roleLabel) ?>
                                </td>

                                <td>

                                    <strong>
                                        <?= adminNotificationEscape(
                                            $notification['notification_title']
                                        ) ?>
                                    </strong>

                                    <div
                                        class="small text-muted"
                                        style="max-width:300px;"
                                    >
                                        <?= adminNotificationEscape(
                                            mb_strimwidth(
                                                $notification['notification_message'] ?? '',
                                                0,
                                                100,
                                                '...'
                                            )
                                        ) ?>
                                    </div>

                                </td>

                                <td>
                                    <?= adminNotificationEscape(
                                        ucwords(str_replace('_', ' ', $notificationType))
                                    ) ?>
                                </td>

                                <td>

                                    <?php if ((int)$notification['is_read'] === 1): ?>

                                        <span class="badge bg-secondary">
                                            Read
                                        </span>

                                    <?php else: ?>

                                        <span class="badge bg-warning text-dark">
                                            Unread
                                        </span>

                                    <?php endif; ?>

                                </td>

                                <td>
                                    <?= adminNotificationEscape($notificationDate) ?>
                                </td>

                                <td>

                                    <button
                                        type="button"
                                        class="btn btn-sm btn-outline-green"
                                        title="View notification"
                                        onclick="adminViewNotification(this)"
                                        data-notification="<?= adminNotificationEscape(
                                            $encodedNotification
                                        ) ?>"
                                    >
                                        <i class="fas fa-eye"></i>
                                        View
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

                <div class="p-3 d-flex justify-content-between align-items-center flex-wrap gap-2">

                    <div class="small text-muted">
                        Showing
                        <?= $totalNotifications > 0 ? $offset + 1 : 0 ?>
                        -
                        <?= min($offset + $limit, $totalNotifications) ?>
                        of
                        <?= number_format($totalNotifications) ?>
                        notifications
                    </div>

                    <div class="d-flex gap-2">

                        <?php if ($page > 1): ?>

                            <a
                                href="?<?= adminNotificationEscape(
                                    http_build_query(
                                        array_merge(
                                            $_GET,
                                            ['page' => $page - 1]
                                        )
                                    )
                                ) ?>"
                                class="btn btn-sm btn-outline-green"
                            >
                                <i class="fas fa-chevron-left"></i>
                                Previous
                            </a>

                        <?php endif; ?>

                        <span class="btn btn-sm btn-primary-green">
                            Page <?= $page ?> of <?= $totalPages ?>
                        </span>

                        <?php if ($page < $totalPages): ?>

                            <a
                                href="?<?= adminNotificationEscape(
                                    http_build_query(
                                        array_merge(
                                            $_GET,
                                            ['page' => $page + 1]
                                        )
                                    )
                                ) ?>"
                                class="btn btn-sm btn-outline-green"
                            >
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

<!-- =========================================================
     NOTIFICATION DETAILS MODAL
========================================================= -->
<div
    class="modal fade"
    id="notificationModal"
    tabindex="-1"
    aria-hidden="true"
>

    <div class="modal-dialog modal-lg modal-dialog-centered">

        <div class="modal-content">

            <div class="modal-header">

                <h5 class="modal-title">
                    <i class="fas fa-bell"></i>
                    Notification Details
                </h5>

                <button
                    type="button"
                    class="btn-close"
                    data-bs-dismiss="modal"
                ></button>

            </div>

            <div class="modal-body">

                <div class="row g-3">

                    <div class="col-md-6">
                        <label class="form-label fw-bold">
                            Notification ID
                        </label>

                        <div id="modalId"></div>
                    </div>

                    <div class="col-md-6">
                        <label class="form-label fw-bold">
                            Recipient
                        </label>

                        <div id="modalRecipient"></div>
                    </div>

                    <div class="col-md-6">
                        <label class="form-label fw-bold">
                            Username
                        </label>

                        <div id="modalUsername"></div>
                    </div>

                    <div class="col-md-6">
                        <label class="form-label fw-bold">
                            Email
                        </label>

                        <div id="modalEmail"></div>
                    </div>

                    <div class="col-md-6">
                        <label class="form-label fw-bold">
                            Recipient Role
                        </label>

                        <div id="modalRole"></div>
                    </div>

                    <div class="col-md-6">
                        <label class="form-label fw-bold">
                            Notification Type
                        </label>

                        <div id="modalType"></div>
                    </div>

                    <div class="col-md-6">
                        <label class="form-label fw-bold">
                            Read Status
                        </label>

                        <div id="modalStatus"></div>
                    </div>

                    <div class="col-md-6">
                        <label class="form-label fw-bold">
                            Date Created
                        </label>

                        <div id="modalDate"></div>
                    </div>

                    <div class="col-12">
                        <label class="form-label fw-bold">
                            Notification Title
                        </label>

                        <div
                            id="modalTitle"
                            class="fw-semibold"
                        ></div>
                    </div>

                    <div class="col-12">
                        <label class="form-label fw-bold">
                            Notification Message
                        </label>

                        <div
                            id="modalMessage"
                            class="p-3 rounded"
                            style="background:#f8f9fa;white-space:pre-wrap;line-height:1.7;"
                        ></div>
                    </div>

                    <div class="col-md-6">
                        <label class="form-label fw-bold">
                            Related Record ID
                        </label>

                        <div id="modalRelatedId"></div>
                    </div>

                </div>

                <div class="alert alert-info mt-4 mb-0">

                    <i class="fas fa-info-circle"></i>

                    This is a read-only administrator view.
                    Opening a notification here does not change
                    its read status.

                </div>

            </div>

            <div class="modal-footer">

                <button
                    type="button"
                    class="btn btn-secondary"
                    data-bs-dismiss="modal"
                >
                    Close
                </button>

            </div>

        </div>

    </div>

</div>

<script>
// ============================================================
// ADMIN NOTIFICATION DETAILS
// Read-only modal.
// ============================================================

function adminNotificationSetText(id, value) {

    const element = document.getElementById(id);

    if (!element) {
        return;
    }

    element.textContent =
        value === null || value === undefined || value === ''
            ? 'N/A'
            : value;
}

function adminViewNotification(button) {

    let data;

    try {
        data = JSON.parse(button.dataset.notification);
    } catch (error) {
        console.error(
            'Unable to load notification details:',
            error
        );

        return;
    }

    adminNotificationSetText('modalId', '#' + data.id);
    adminNotificationSetText('modalRecipient', data.recipient);
    adminNotificationSetText('modalUsername', data.username);
    adminNotificationSetText('modalEmail', data.email);
    adminNotificationSetText('modalRole', data.role);
    adminNotificationSetText('modalType', data.type);
    adminNotificationSetText('modalStatus', data.status);
    adminNotificationSetText('modalDate', data.date);
    adminNotificationSetText('modalTitle', data.title);
    adminNotificationSetText('modalMessage', data.message);
    adminNotificationSetText(
        'modalRelatedId',
        data.related_id
    );

    const modalElement = document.getElementById(
        'notificationModal'
    );

    if (typeof bootstrap !== 'undefined') {

        const modal = bootstrap.Modal.getOrCreateInstance(
            modalElement
        );

        modal.show();

    } else {

        console.error('Bootstrap modal is unavailable.');

    }
}
</script>

<?php require_once __DIR__ . '/../includes/footer.php'; ?>
