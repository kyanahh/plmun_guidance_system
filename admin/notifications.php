<?php
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/auth.php';

requireRole('administrator');

$activePage = "notifications";

if (empty($_SESSION['admin_notifications_csrf'])) {
    $_SESSION['admin_notifications_csrf'] = bin2hex(random_bytes(32));
}

$csrfToken = $_SESSION['admin_notifications_csrf'];

$message = '';
$messageType = 'success';

/* =========================================================
   HELPER: PREPARED STATEMENT
========================================================= */
function notificationPrepare($conn, $sql, $types = '', $params = [])
{
    $stmt = $conn->prepare($sql);

    if (!$stmt) {
        throw new Exception("Database query preparation failed.");
    }

    if (!empty($params)) {
        $stmt->bind_param($types, ...$params);
    }

    $stmt->execute();

    return $stmt;
}

/* =========================================================
   POST ACTIONS
========================================================= */
if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    $submittedToken = $_POST['csrf_token'] ?? '';

    if (!hash_equals($csrfToken, $submittedToken)) {
        $message = "Invalid request. Please refresh the page.";
        $messageType = 'danger';
    } else {

        $action = $_POST['action'] ?? '';

        try {

            /* MARK AS READ */
            if ($action === 'mark_read') {

                $notificationId = (int)($_POST['notification_id'] ?? 0);

                $stmt = notificationPrepare(
                    $conn,
                    "UPDATE notifications
                     SET is_read = 1
                     WHERE notification_id = ?",
                    'i',
                    [$notificationId]
                );

                $stmt->close();

                $message = "Notification marked as read.";
            }

            /* MARK ALL AS READ */
            elseif ($action === 'mark_all_read') {

                $conn->query(
                    "UPDATE notifications SET is_read = 1 WHERE is_read = 0"
                );

                $message = "All notifications marked as read.";
            }

            /* DELETE NOTIFICATION */
            elseif ($action === 'delete_notification') {

                $notificationId = (int)($_POST['notification_id'] ?? 0);

                if ($notificationId <= 0) {
                    throw new Exception("Invalid notification.");
                }

                $conn->begin_transaction();

                try {

                    /*
                     * Remove related delivery logs first.
                     * This avoids possible foreign-key conflicts.
                     */

                    $stmt = notificationPrepare(
                        $conn,
                        "DELETE FROM notification_delivery_logs
                         WHERE notification_id = ?",
                        'i',
                        [$notificationId]
                    );

                    $stmt->close();

                    $stmt = notificationPrepare(
                        $conn,
                        "DELETE FROM notifications
                         WHERE notification_id = ?",
                        'i',
                        [$notificationId]
                    );

                    $stmt->close();

                    $conn->commit();

                    $message = "Notification deleted successfully.";

                } catch (Exception $e) {

                    $conn->rollback();

                    throw $e;
                }
            }

            /* DELETE DELIVERY LOG */
            elseif ($action === 'delete_delivery') {

                $deliveryId = (int)($_POST['delivery_id'] ?? 0);

                if ($deliveryId <= 0) {
                    throw new Exception("Invalid delivery record.");
                }

                $stmt = notificationPrepare(
                    $conn,
                    "DELETE FROM notification_delivery_logs
                     WHERE delivery_id = ?",
                    'i',
                    [$deliveryId]
                );

                $stmt->close();

                $message = "Delivery log deleted successfully.";
            }

        } catch (Exception $e) {

            $message = $e->getMessage();
            $messageType = 'danger';
        }
    }
}

/* =========================================================
   FILTERS
========================================================= */
$search = trim($_GET['search'] ?? '');
$roleFilter = trim($_GET['role'] ?? '');
$typeFilter = trim($_GET['type'] ?? '');
$readFilter = trim($_GET['read'] ?? '');
$deliveryFilter = trim($_GET['delivery'] ?? '');

$page = max(1, (int)($_GET['page'] ?? 1));
$limit = 10;
$offset = ($page - 1) * $limit;

/* =========================================================
   VALIDATE FILTERS
========================================================= */
$allowedRoles = ['administrator', 'counselor', 'student'];

if (!in_array($roleFilter, $allowedRoles, true)) {
    $roleFilter = '';
}

if (!in_array($readFilter, ['read', 'unread'], true)) {
    $readFilter = '';
}

if (!in_array($deliveryFilter, ['pending', 'sent', 'failed'], true)) {
    $deliveryFilter = '';
}

/* =========================================================
   NOTIFICATION TYPE OPTIONS
========================================================= */
$typeOptions = [];

$typeResult = $conn->query(
    "SELECT DISTINCT notification_type
     FROM notifications
     WHERE notification_type IS NOT NULL
       AND notification_type <> ''
     ORDER BY notification_type"
);

if ($typeResult) {
    while ($row = $typeResult->fetch_assoc()) {
        $typeOptions[] = $row['notification_type'];
    }
}

/* =========================================================
   WHERE CONDITIONS
========================================================= */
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
    $where[] = "u.role = ?";
    $params[] = $roleFilter;
    $types .= 's';
}

if ($typeFilter !== '') {
    $where[] = "n.notification_type = ?";
    $params[] = $typeFilter;
    $types .= 's';
}

if ($readFilter === 'read') {
    $where[] = "n.is_read = 1";
}

if ($readFilter === 'unread') {
    $where[] = "n.is_read = 0";
}

if ($deliveryFilter !== '') {
    $where[] = "EXISTS (
        SELECT 1
        FROM notification_delivery_logs ndl
        WHERE ndl.notification_id = n.notification_id
          AND ndl.delivery_status = ?
    )";

    $params[] = $deliveryFilter;
    $types .= 's';
}

$whereSQL = '';

if (!empty($where)) {
    $whereSQL = ' WHERE ' . implode(' AND ', $where);
}

/* =========================================================
   TOTAL NOTIFICATIONS
========================================================= */
$countSQL = "
    SELECT COUNT(*) AS total
    FROM notifications n
    LEFT JOIN users u ON n.user_id = u.user_id
    LEFT JOIN staff_profiles sp ON sp.user_id = u.user_id
    LEFT JOIN student_profiles st ON st.user_id = u.user_id
    $whereSQL
";

$countStmt = notificationPrepare(
    $conn,
    $countSQL,
    $types,
    $params
);

$countResult = $countStmt->get_result();
$totalNotifications = (int)$countResult->fetch_assoc()['total'];
$countStmt->close();

$totalPages = max(1, ceil($totalNotifications / $limit));

/* =========================================================
   NOTIFICATION DATA
========================================================= */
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
        u.account_status,

        sp.first_name AS staff_first_name,
        sp.middle_name AS staff_middle_name,
        sp.last_name AS staff_last_name,
        sp.suffix AS staff_suffix,
        sp.position AS staff_position,

        st.student_number,
        st.first_name AS student_first_name,
        st.middle_name AS student_middle_name,
        st.last_name AS student_last_name,
        st.suffix AS student_suffix,
        st.college,
        st.course,
        st.year_level,
        st.section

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

$dataStmt = notificationPrepare(
    $conn,
    $dataSQL,
    $types,
    $params
);

$dataResult = $dataStmt->get_result();

$notifications = [];

while ($row = $dataResult->fetch_assoc()) {

    if ($row['role'] === 'student') {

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

    $row['recipient_position'] = $row['staff_position'] ?? '';

    $notifications[] = $row;
}

$dataStmt->close();

/* =========================================================
   STATISTICS
========================================================= */
$stats = [
    'total' => 0,
    'unread' => 0,
    'read' => 0,
    'pending' => 0,
    'sent' => 0,
    'failed' => 0
];

$result = $conn->query("
    SELECT
        COUNT(*) AS total,
        SUM(is_read = 0) AS unread,
        SUM(is_read = 1) AS read_count
    FROM notifications
");

if ($result) {
    $row = $result->fetch_assoc();

    $stats['total'] = (int)$row['total'];
    $stats['unread'] = (int)$row['unread'];
    $stats['read'] = (int)$row['read_count'];
}

$result = $conn->query("
    SELECT
        SUM(delivery_status = 'pending') AS pending,
        SUM(delivery_status = 'sent') AS sent,
        SUM(delivery_status = 'failed') AS failed
    FROM notification_delivery_logs
");

if ($result) {
    $row = $result->fetch_assoc();

    $stats['pending'] = (int)$row['pending'];
    $stats['sent'] = (int)$row['sent'];
    $stats['failed'] = (int)$row['failed'];
}

/* =========================================================
   DELIVERY LOGS
========================================================= */
$deliveryPage = max(1, (int)($_GET['delivery_page'] ?? 1));
$deliveryLimit = 10;
$deliveryOffset = ($deliveryPage - 1) * $deliveryLimit;

$deliveryWhere = [];
$deliveryParams = [];
$deliveryTypes = '';

if ($search !== '') {

    $deliveryWhere[] = "(
        ndl.recipient_email LIKE ?
        OR ndl.subject LIKE ?
        OR u.username LIKE ?
        OR u.email LIKE ?
    )";

    $searchTerm = '%' . $search . '%';

    $deliveryParams[] = $searchTerm;
    $deliveryParams[] = $searchTerm;
    $deliveryParams[] = $searchTerm;
    $deliveryParams[] = $searchTerm;

    $deliveryTypes .= 'ssss';
}

if ($roleFilter !== '') {
    $deliveryWhere[] = "u.role = ?";
    $deliveryParams[] = $roleFilter;
    $deliveryTypes .= 's';
}

if ($deliveryFilter !== '') {
    $deliveryWhere[] = "ndl.delivery_status = ?";
    $deliveryParams[] = $deliveryFilter;
    $deliveryTypes .= 's';
}

$deliveryWhereSQL = '';

if (!empty($deliveryWhere)) {
    $deliveryWhereSQL = ' WHERE ' . implode(' AND ', $deliveryWhere);
}

/* DELIVERY COUNT */
$deliveryCountSQL = "
    SELECT COUNT(*) AS total
    FROM notification_delivery_logs ndl
    LEFT JOIN users u ON ndl.user_id = u.user_id
    $deliveryWhereSQL
";

$deliveryCountStmt = notificationPrepare(
    $conn,
    $deliveryCountSQL,
    $deliveryTypes,
    $deliveryParams
);

$deliveryCountResult = $deliveryCountStmt->get_result();
$totalDeliveries = (int)$deliveryCountResult->fetch_assoc()['total'];
$deliveryCountStmt->close();

$deliveryTotalPages = max(
    1,
    ceil($totalDeliveries / $deliveryLimit)
);

/* DELIVERY DATA */
$deliverySQL = "
    SELECT
        ndl.delivery_id,
        ndl.notification_id,
        ndl.user_id,
        ndl.recipient_email,
        ndl.subject,
        ndl.delivery_status,
        ndl.attempts,
        ndl.last_attempt_at,
        ndl.sent_at,
        ndl.error_message,
        ndl.created_at,

        u.username,
        u.role

    FROM notification_delivery_logs ndl

    LEFT JOIN users u
        ON ndl.user_id = u.user_id

    $deliveryWhereSQL

    ORDER BY ndl.created_at DESC

    LIMIT $deliveryLimit OFFSET $deliveryOffset
";

$deliveryStmt = notificationPrepare(
    $conn,
    $deliverySQL,
    $deliveryTypes,
    $deliveryParams
);

$deliveryResult = $deliveryStmt->get_result();

$deliveryLogs = [];

while ($row = $deliveryResult->fetch_assoc()) {
    $deliveryLogs[] = $row;
}

$deliveryStmt->close();

/* =========================================================
   PAGE
========================================================= */
require_once __DIR__ . '/../includes/header.php';
require_once __DIR__ . '/../includes/sidebar.php';
?>

<div class="main-wrapper">

    <?php require_once __DIR__ . '/../includes/navbar.php'; ?>

    <div class="page-content">

        <div class="page-title">
            Notifications
        </div>

        <div class="page-subtitle">
            Monitor system notifications and email delivery records.
        </div>

        <?php if ($message !== ''): ?>

            <div class="alert alert-<?= e($messageType) ?> mb-3">
                <?= e($message) ?>
            </div>

        <?php endif; ?>

        <!-- =================================================
             STATISTICS
        ================================================== -->

        <div class="row g-3 mb-4">

            <div class="col-md-4 col-lg-2">
                <div class="dashboard-card">
                    <div class="dashboard-card-label">
                        Total Notifications
                    </div>

                    <div class="dashboard-card-value">
                        <?= $stats['total'] ?>
                    </div>
                </div>
            </div>

            <div class="col-md-4 col-lg-2">
                <div class="dashboard-card">
                    <div class="dashboard-card-label">
                        Unread
                    </div>

                    <div class="dashboard-card-value">
                        <?= $stats['unread'] ?>
                    </div>
                </div>
            </div>

            <div class="col-md-4 col-lg-2">
                <div class="dashboard-card">
                    <div class="dashboard-card-label">
                        Read
                    </div>

                    <div class="dashboard-card-value">
                        <?= $stats['read'] ?>
                    </div>
                </div>
            </div>

            <div class="col-md-4 col-lg-2">
                <div class="dashboard-card">
                    <div class="dashboard-card-label">
                        Email Sent
                    </div>

                    <div class="dashboard-card-value">
                        <?= $stats['sent'] ?>
                    </div>
                </div>
            </div>

            <div class="col-md-4 col-lg-2">
                <div class="dashboard-card">
                    <div class="dashboard-card-label">
                        Pending
                    </div>

                    <div class="dashboard-card-value">
                        <?= $stats['pending'] ?>
                    </div>
                </div>
            </div>

            <div class="col-md-4 col-lg-2">
                <div class="dashboard-card">
                    <div class="dashboard-card-label">
                        Failed
                    </div>

                    <div class="dashboard-card-value">
                        <?= $stats['failed'] ?>
                    </div>
                </div>
            </div>

        </div>

        <!-- =================================================
             NOTIFICATIONS
        ================================================== -->

        <div class="content-card mb-4">

            <div class="content-card-header d-flex justify-content-between align-items-center flex-wrap gap-2">

                <div>
                    <div class="content-card-title">
                        System Notifications
                    </div>

                    <div class="text-muted small">
                        Notifications sent to system users
                    </div>
                </div>

                <form method="POST" class="m-0">

                    <input type="hidden" name="csrf_token"
                           value="<?= e($csrfToken) ?>">

                    <input type="hidden" name="action"
                           value="mark_all_read">

                    <button type="submit"
                            class="btn btn-outline-green btn-sm"
                            onclick="return confirm('Mark all notifications as read?')">

                        <i class="fas fa-check-double"></i>
                        Mark All Read

                    </button>

                </form>

            </div>

            <!-- FILTERS -->

            <div class="p-3">

                <form method="GET">

                    <div class="row g-2">

                        <div class="col-lg-4">

                            <input type="text"
                                   name="search"
                                   class="form-control"
                                   placeholder="Search notification or recipient..."
                                   value="<?= e($search) ?>">

                        </div>

                        <div class="col-lg-2">

                            <select name="role"
                                    class="form-select">

                                <option value="">
                                    All Roles
                                </option>

                                <option value="administrator"
                                    <?= $roleFilter === 'administrator' ? 'selected' : '' ?>>
                                    Administrator
                                </option>

                                <option value="counselor"
                                    <?= $roleFilter === 'counselor' ? 'selected' : '' ?>>
                                    Counselor
                                </option>

                                <option value="student"
                                    <?= $roleFilter === 'student' ? 'selected' : '' ?>>
                                    Student
                                </option>

                            </select>

                        </div>

                        <div class="col-lg-2">

                            <select name="type"
                                    class="form-select">

                                <option value="">
                                    All Types
                                </option>

                                <?php foreach ($typeOptions as $type): ?>

                                    <option value="<?= e($type) ?>"
                                        <?= $typeFilter === $type ? 'selected' : '' ?>>

                                        <?= e(ucwords(str_replace('_', ' ', $type))) ?>

                                    </option>

                                <?php endforeach; ?>

                            </select>

                        </div>

                        <div class="col-lg-2">

                            <select name="read"
                                    class="form-select">

                                <option value="">
                                    All Read Status
                                </option>

                                <option value="unread"
                                    <?= $readFilter === 'unread' ? 'selected' : '' ?>>
                                    Unread
                                </option>

                                <option value="read"
                                    <?= $readFilter === 'read' ? 'selected' : '' ?>>
                                    Read
                                </option>

                            </select>

                        </div>

                        <div class="col-lg-2">

                            <button type="submit"
                                    class="btn btn-primary-green w-100">

                                <i class="fas fa-search"></i>
                                Search

                            </button>

                        </div>

                    </div>

                    <div class="mt-2">

                        <a href="notifications.php"
                           class="btn btn-sm btn-outline-secondary">

                            Reset Filters

                        </a>

                    </div>

                </form>

            </div>

            <!-- TABLE -->

            <div class="table-container">

                <table class="system-table">

                    <thead>

                        <tr>

                            <th>ID</th>
                            <th>Recipient</th>
                            <th>Role</th>
                            <th>Notification</th>
                            <th>Type</th>
                            <th>Status</th>
                            <th>Date</th>
                            <th>Action</th>

                        </tr>

                    </thead>

                    <tbody>

                        <?php if (empty($notifications)): ?>

                            <tr>

                                <td colspan="8"
                                    class="text-center py-4">

                                    No notifications found.

                                </td>

                            </tr>

                        <?php else: ?>

                            <?php foreach ($notifications as $notification): ?>

                                <tr>

                                    <td>
                                        <?= (int)$notification['notification_id'] ?>
                                    </td>

                                    <td>

                                        <strong>
                                            <?= e($notification['recipient_name']) ?>
                                        </strong>

                                        <div class="small text-muted">

                                            <?= e($notification['username'] ?? '') ?>

                                        </div>

                                        <div class="small text-muted">

                                            <?= e($notification['email'] ?? '') ?>

                                        </div>

                                        <?php if ($notification['role'] === 'student'): ?>

                                            <div class="small text-muted">

                                                <?= e($notification['student_number'] ?? '') ?>

                                            </div>

                                        <?php elseif (!empty($notification['recipient_position'])): ?>

                                            <div class="small text-muted">

                                                <?= e($notification['recipient_position']) ?>

                                            </div>

                                        <?php endif; ?>

                                    </td>

                                    <td>

                                        <?php
                                        $roleLabel = ucfirst(
                                            $notification['role'] ?? 'Unknown'
                                        );
                                        ?>

                                        <?= e($roleLabel) ?>

                                    </td>

                                    <td>

                                        <strong>
                                            <?= e($notification['notification_title']) ?>
                                        </strong>

                                        <div class="small text-muted"
                                             style="max-width:300px;">

                                            <?= e(mb_strimwidth(
                                                $notification['notification_message'],
                                                0,
                                                100,
                                                '...'
                                            )) ?>

                                        </div>

                                    </td>

                                    <td>

                                        <?= e(
                                            ucwords(
                                                str_replace(
                                                    '_',
                                                    ' ',
                                                    $notification['notification_type'] ?? 'General'
                                                )
                                            )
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

                                        <?= e(date(
                                            'M d, Y h:i A',
                                            strtotime($notification['created_at'])
                                        )) ?>

                                    </td>

                                    <td>

                                        <div class="d-flex gap-1 flex-wrap">

                                            <button type="button"
                                                    class="btn btn-sm btn-outline-green"
                                                    onclick="viewNotification(
                                                        <?= htmlspecialchars(json_encode(
                                                            $notification['notification_title'],
                                                            JSON_HEX_TAG |
                                                            JSON_HEX_APOS |
                                                            JSON_HEX_QUOT |
                                                            JSON_HEX_AMP
                                                        ), ENT_QUOTES, 'UTF-8') ?>,
                                                        <?= htmlspecialchars(json_encode(
                                                            $notification['notification_message'],
                                                            JSON_HEX_TAG |
                                                            JSON_HEX_APOS |
                                                            JSON_HEX_QUOT |
                                                            JSON_HEX_AMP
                                                        ), ENT_QUOTES, 'UTF-8') ?>,
                                                        <?= htmlspecialchars(json_encode(
                                                            $notification['recipient_name'],
                                                            JSON_HEX_TAG |
                                                            JSON_HEX_APOS |
                                                            JSON_HEX_QUOT |
                                                            JSON_HEX_AMP
                                                        ), ENT_QUOTES, 'UTF-8') ?>,
                                                        <?= htmlspecialchars(json_encode(
                                                            $notification['email'] ?? '',
                                                            JSON_HEX_TAG |
                                                            JSON_HEX_APOS |
                                                            JSON_HEX_QUOT |
                                                            JSON_HEX_AMP
                                                        ), ENT_QUOTES, 'UTF-8') ?>
                                                    )">

                                                <i class="fas fa-eye"></i>

                                            </button>

                                            <?php if ((int)$notification['is_read'] === 0): ?>

                                                <form method="POST">

                                                    <input type="hidden"
                                                           name="csrf_token"
                                                           value="<?= e($csrfToken) ?>">

                                                    <input type="hidden"
                                                           name="action"
                                                           value="mark_read">

                                                    <input type="hidden"
                                                           name="notification_id"
                                                           value="<?= (int)$notification['notification_id'] ?>">

                                                    <button type="submit"
                                                            class="btn btn-sm btn-outline-success"
                                                            title="Mark as read">

                                                        <i class="fas fa-check"></i>

                                                    </button>

                                                </form>

                                            <?php endif; ?>

                                            <form method="POST">

                                                <input type="hidden"
                                                       name="csrf_token"
                                                       value="<?= e($csrfToken) ?>">

                                                <input type="hidden"
                                                       name="action"
                                                       value="delete_notification">

                                                <input type="hidden"
                                                       name="notification_id"
                                                       value="<?= (int)$notification['notification_id'] ?>">

                                                <button type="submit"
                                                        class="btn btn-sm btn-outline-danger"
                                                        title="Delete"
                                                        onclick="return confirm('Delete this notification and its delivery logs?')">

                                                    <i class="fas fa-trash"></i>

                                                </button>

                                            </form>

                                        </div>

                                    </td>

                                </tr>

                            <?php endforeach; ?>

                        <?php endif; ?>

                    </tbody>

                </table>

            </div>

            <!-- PAGINATION -->

            <?php if ($totalPages > 1): ?>

                <div class="p-3 d-flex justify-content-between align-items-center flex-wrap">

                    <div class="small text-muted">

                        Page <?= $page ?> of <?= $totalPages ?>

                    </div>

                    <div class="d-flex gap-2">

                        <?php if ($page > 1): ?>

                            <a href="?<?= e(http_build_query(array_merge(
                                $_GET,
                                ['page' => $page - 1]
                            ))) ?>"
                               class="btn btn-sm btn-outline-green">

                                Previous

                            </a>

                        <?php endif; ?>

                        <?php if ($page < $totalPages): ?>

                            <a href="?<?= e(http_build_query(array_merge(
                                $_GET,
                                ['page' => $page + 1]
                            ))) ?>"
                               class="btn btn-sm btn-outline-green">

                                Next

                            </a>

                        <?php endif; ?>

                    </div>

                </div>

            <?php endif; ?>

        </div>

        <!-- =================================================
             EMAIL DELIVERY LOGS
        ================================================== -->

        <div class="content-card">

            <div class="content-card-header">

                <div class="content-card-title">
                    Email Delivery Logs
                </div>

                <div class="text-muted small">
                    Monitor outgoing email attempts and delivery status.
                </div>

            </div>

            <div class="p-3">

                <form method="GET">

                    <input type="hidden"
                           name="search"
                           value="<?= e($search) ?>">

                    <input type="hidden"
                           name="role"
                           value="<?= e($roleFilter) ?>">

                    <input type="hidden"
                           name="type"
                           value="<?= e($typeFilter) ?>">

                    <input type="hidden"
                           name="read"
                           value="<?= e($readFilter) ?>">

                    <div class="row g-2">

                        <div class="col-md-4">

                            <select name="delivery"
                                    class="form-select">

                                <option value="">
                                    All Delivery Statuses
                                </option>

                                <option value="pending"
                                    <?= $deliveryFilter === 'pending' ? 'selected' : '' ?>>
                                    Pending
                                </option>

                                <option value="sent"
                                    <?= $deliveryFilter === 'sent' ? 'selected' : '' ?>>
                                    Sent
                                </option>

                                <option value="failed"
                                    <?= $deliveryFilter === 'failed' ? 'selected' : '' ?>>
                                    Failed
                                </option>

                            </select>

                        </div>

                        <div class="col-md-3">

                            <button type="submit"
                                    class="btn btn-primary-green w-100">

                                Filter Delivery

                            </button>

                        </div>

                        <div class="col-md-3">

                            <a href="notifications.php"
                               class="btn btn-outline-secondary w-100">

                                Reset

                            </a>

                        </div>

                    </div>

                </form>

            </div>

            <div class="table-container">

                <table class="system-table">

                    <thead>

                        <tr>

                            <th>ID</th>
                            <th>Recipient</th>
                            <th>Email</th>
                            <th>Subject</th>
                            <th>Status</th>
                            <th>Attempts</th>
                            <th>Last Attempt</th>
                            <th>Sent At</th>
                            <th>Error</th>
                            <th>Action</th>

                        </tr>

                    </thead>

                    <tbody>

                        <?php if (empty($deliveryLogs)): ?>

                            <tr>

                                <td colspan="10"
                                    class="text-center py-4">

                                    No delivery logs found.

                                </td>

                            </tr>

                        <?php else: ?>

                            <?php foreach ($deliveryLogs as $log): ?>

                                <tr>

                                    <td>
                                        <?= (int)$log['delivery_id'] ?>
                                    </td>

                                    <td>

                                        <?= e($log['username'] ?? 'Unknown') ?>

                                        <div class="small text-muted">

                                            <?= e(ucfirst($log['role'] ?? 'Unknown')) ?>

                                        </div>

                                    </td>

                                    <td>

                                        <?= e($log['recipient_email']) ?>

                                    </td>

                                    <td>

                                        <?= e($log['subject']) ?>

                                    </td>

                                    <td>

                                        <?php if ($log['delivery_status'] === 'sent'): ?>

                                            <span class="badge bg-success">
                                                Sent
                                            </span>

                                        <?php elseif ($log['delivery_status'] === 'failed'): ?>

                                            <span class="badge bg-danger">
                                                Failed
                                            </span>

                                        <?php else: ?>

                                            <span class="badge bg-warning text-dark">
                                                Pending
                                            </span>

                                        <?php endif; ?>

                                    </td>

                                    <td>

                                        <?= (int)$log['attempts'] ?>

                                    </td>

                                    <td>

                                        <?= $log['last_attempt_at']
                                            ? e(date(
                                                'M d, Y h:i A',
                                                strtotime($log['last_attempt_at'])
                                            ))
                                            : '—' ?>

                                    </td>

                                    <td>

                                        <?= $log['sent_at']
                                            ? e(date(
                                                'M d, Y h:i A',
                                                strtotime($log['sent_at'])
                                            ))
                                            : '—' ?>

                                    </td>

                                    <td>

                                        <div style="max-width:200px;">

                                            <?= e(
                                                $log['error_message']
                                                    ? mb_strimwidth(
                                                        $log['error_message'],
                                                        0,
                                                        80,
                                                        '...'
                                                    )
                                                    : '—'
                                            ) ?>

                                        </div>

                                    </td>

                                    <td>

                                        <form method="POST">

                                            <input type="hidden"
                                                   name="csrf_token"
                                                   value="<?= e($csrfToken) ?>">

                                            <input type="hidden"
                                                   name="action"
                                                   value="delete_delivery">

                                            <input type="hidden"
                                                   name="delivery_id"
                                                   value="<?= (int)$log['delivery_id'] ?>">

                                            <button type="submit"
                                                    class="btn btn-sm btn-outline-danger"
                                                    onclick="return confirm('Delete this delivery log?')">

                                                <i class="fas fa-trash"></i>

                                            </button>

                                        </form>

                                    </td>

                                </tr>

                            <?php endforeach; ?>

                        <?php endif; ?>

                    </tbody>

                </table>

            </div>

            <!-- DELIVERY PAGINATION -->

            <?php if ($deliveryTotalPages > 1): ?>

                <div class="p-3 d-flex justify-content-between align-items-center flex-wrap">

                    <div class="small text-muted">

                        Page <?= $deliveryPage ?> of <?= $deliveryTotalPages ?>

                    </div>

                    <div class="d-flex gap-2">

                        <?php if ($deliveryPage > 1): ?>

                            <a href="?<?= e(http_build_query(array_merge(
                                $_GET,
                                ['delivery_page' => $deliveryPage - 1]
                            ))) ?>"
                               class="btn btn-sm btn-outline-green">

                                Previous

                            </a>

                        <?php endif; ?>

                        <?php if ($deliveryPage < $deliveryTotalPages): ?>

                            <a href="?<?= e(http_build_query(array_merge(
                                $_GET,
                                ['delivery_page' => $deliveryPage + 1]
                            ))) ?>"
                               class="btn btn-sm btn-outline-green">

                                Next

                            </a>

                        <?php endif; ?>

                    </div>

                </div>

            <?php endif; ?>

        </div>

    </div>

</div>

<!-- =================================================
     NOTIFICATION DETAILS MODAL
================================================== -->

<div class="modal fade"
     id="notificationModal"
     tabindex="-1"
     aria-hidden="true">

    <div class="modal-dialog modal-lg modal-dialog-centered">

        <div class="modal-content">

            <div class="modal-header">

                <h5 class="modal-title">
                    Notification Details
                </h5>

                <button type="button"
                        class="btn-close"
                        data-bs-dismiss="modal">
                </button>

            </div>

            <div class="modal-body">

                <div class="mb-3">

                    <label class="form-label fw-bold">
                        Recipient
                    </label>

                    <div id="modalRecipient"></div>

                </div>

                <div class="mb-3">

                    <label class="form-label fw-bold">
                        Email
                    </label>

                    <div id="modalEmail"></div>

                </div>

                <div class="mb-3">

                    <label class="form-label fw-bold">
                        Title
                    </label>

                    <div id="modalTitle"
                         class="fw-semibold">
                    </div>

                </div>

                <div class="mb-3">

                    <label class="form-label fw-bold">
                        Message
                    </label>

                    <div id="modalMessage"
                         style="white-space:pre-wrap;">
                    </div>

                </div>

            </div>

            <div class="modal-footer">

                <button type="button"
                        class="btn btn-secondary"
                        data-bs-dismiss="modal">

                    Close

                </button>

            </div>

        </div>

    </div>

</div>

<script>

function viewNotification(title, message, recipient, email) {

    document.getElementById('modalTitle').textContent = title;
    document.getElementById('modalMessage').textContent = message;
    document.getElementById('modalRecipient').textContent = recipient;
    document.getElementById('modalEmail').textContent = email;

    const modalElement = document.getElementById('notificationModal');

    const modal = new bootstrap.Modal(modalElement);

    modal.show();
}

</script>

<?php require_once __DIR__ . '/../includes/footer.php'; ?>