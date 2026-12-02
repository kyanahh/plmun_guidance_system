
<?php
require_once '../includes/auth.php';
require_once '../config/database.php';

requireLogin();
requireRole('counselor');

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

/*
|--------------------------------------------------------------------------
| DATABASE CONNECTION
|--------------------------------------------------------------------------
*/
$db = $conn ?? $mysqli ?? $connection ?? null;

if (!$db instanceof mysqli) {
    die('Database connection is unavailable.');
}

/*
|--------------------------------------------------------------------------
| CURRENT USER
|--------------------------------------------------------------------------
*/
$userId = (int) currentUserId();

if ($userId <= 0) {
    die('Unable to identify logged-in counselor.');
}

/*
|--------------------------------------------------------------------------
| HELPERS
|--------------------------------------------------------------------------
*/
if (!function_exists('counselorNotificationEscape')) {
    function counselorNotificationEscape($value): string
    {
        return htmlspecialchars(
            (string)($value ?? ''),
            ENT_QUOTES,
            'UTF-8'
        );
    }
}

if (!function_exists('counselorNotificationBind')) {
    function counselorNotificationBind(
        mysqli_stmt $stmt,
        string $types,
        array &$params
    ): void {
        if ($types !== '') {
            $stmt->bind_param($types, ...$params);
        }
    }
}

if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}

$csrfToken = $_SESSION['csrf_token'];

$pageTitle = 'Notifications';
$activePage = 'notifications';

$successMessage = '';
$errorMessage = '';

/*
|--------------------------------------------------------------------------
| FLASH MESSAGES
|--------------------------------------------------------------------------
*/
if (!empty($_SESSION['notification_success'])) {
    $successMessage = $_SESSION['notification_success'];
    unset($_SESSION['notification_success']);
}

if (!empty($_SESSION['notification_error'])) {
    $errorMessage = $_SESSION['notification_error'];
    unset($_SESSION['notification_error']);
}

/*
|--------------------------------------------------------------------------
| REDIRECT HELPER
|--------------------------------------------------------------------------
*/
function counselorNotificationRedirect(): void
{
    header('Location: notifications.php');
    exit;
}

/*
|--------------------------------------------------------------------------
| POST ACTIONS
|--------------------------------------------------------------------------
*/
if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    if (
        !isset($_POST['csrf_token']) ||
        !hash_equals($csrfToken, $_POST['csrf_token'])
    ) {
        $_SESSION['notification_error'] =
            'Invalid security token. Please try again.';

        counselorNotificationRedirect();
    }

    $action = $_POST['action'] ?? '';

    try {

        /*
        |--------------------------------------------------------------------------
        | MARK ONE NOTIFICATION AS READ
        |--------------------------------------------------------------------------
        */
        if ($action === 'mark_read') {

            $notificationId = (int)($_POST['notification_id'] ?? 0);

            if ($notificationId <= 0) {
                throw new Exception('Invalid notification.');
            }

            $stmt = $db->prepare("
                UPDATE notifications
                SET is_read = 1
                WHERE notification_id = ?
                  AND user_id = ?
                  AND is_read = 0
            ");

            if (!$stmt) {
                throw new Exception('Unable to prepare notification update.');
            }

            $stmt->bind_param(
                'ii',
                $notificationId,
                $userId
            );

            $stmt->execute();
            $stmt->close();

            $_SESSION['notification_success'] =
                'Notification marked as read.';

        }

        /*
        |--------------------------------------------------------------------------
        | MARK ALL NOTIFICATIONS AS READ
        |--------------------------------------------------------------------------
        */
        elseif ($action === 'mark_all_read') {

            $stmt = $db->prepare("
                UPDATE notifications
                SET is_read = 1
                WHERE user_id = ?
                  AND is_read = 0
            ");

            if (!$stmt) {
                throw new Exception('Unable to prepare notification update.');
            }

            $stmt->bind_param('i', $userId);
            $stmt->execute();
            $stmt->close();

            $_SESSION['notification_success'] =
                'All notifications marked as read.';

        }

        /*
        |--------------------------------------------------------------------------
        | DELETE NOTIFICATION
        |--------------------------------------------------------------------------
        */
        elseif ($action === 'delete') {

            $notificationId = (int)($_POST['notification_id'] ?? 0);

            if ($notificationId <= 0) {
                throw new Exception('Invalid notification.');
            }

            $stmt = $db->prepare("
                DELETE FROM notifications
                WHERE notification_id = ?
                  AND user_id = ?
            ");

            if (!$stmt) {
                throw new Exception('Unable to prepare notification deletion.');
            }

            $stmt->bind_param(
                'ii',
                $notificationId,
                $userId
            );

            $stmt->execute();

            if ($stmt->affected_rows > 0) {
                $_SESSION['notification_success'] =
                    'Notification deleted successfully.';
            } else {
                $_SESSION['notification_error'] =
                    'Notification was not found or is no longer available.';
            }

            $stmt->close();

        }

        else {
            throw new Exception('Invalid notification action.');
        }

    } catch (Throwable $e) {

        $_SESSION['notification_error'] =
            $e->getMessage();
    }

    counselorNotificationRedirect();
}

/*
|--------------------------------------------------------------------------
| FILTERS
|--------------------------------------------------------------------------
*/
$search = trim($_GET['search'] ?? '');
$readFilter = $_GET['read'] ?? 'all';

if (!in_array($readFilter, ['all', 'unread', 'read'], true)) {
    $readFilter = 'all';
}

/*
|--------------------------------------------------------------------------
| PAGINATION
|--------------------------------------------------------------------------
*/
$page = max(1, (int)($_GET['page'] ?? 1));
$limit = 10;
$offset = ($page - 1) * $limit;

/*
|--------------------------------------------------------------------------
| NOTIFICATION STATISTICS
|--------------------------------------------------------------------------
*/
$stats = [
    'total' => 0,
    'unread' => 0,
    'read' => 0
];

$stmt = $db->prepare("
    SELECT
        COUNT(*) AS total,
        COALESCE(SUM(CASE WHEN is_read = 0 THEN 1 ELSE 0 END), 0) AS unread,
        COALESCE(SUM(CASE WHEN is_read = 1 THEN 1 ELSE 0 END), 0) AS read_count
    FROM notifications
    WHERE user_id = ?
");

if (!$stmt) {
    die('Unable to retrieve notification statistics.');
}

$stmt->bind_param('i', $userId);
$stmt->execute();

$statsResult = $stmt->get_result()->fetch_assoc();

if ($statsResult) {
    $stats['total'] = (int)$statsResult['total'];
    $stats['unread'] = (int)$statsResult['unread'];
    $stats['read'] = (int)$statsResult['read_count'];
}

$stmt->close();

/*
|--------------------------------------------------------------------------
| BUILD FILTER CONDITIONS
|--------------------------------------------------------------------------
*/
$where = ['user_id = ?'];
$params = [$userId];
$types = 'i';

if ($search !== '') {

    $where[] = "(
        notification_title LIKE ?
        OR notification_message LIKE ?
        OR notification_type LIKE ?
    )";

    $searchValue = '%' . $search . '%';

    $params[] = $searchValue;
    $params[] = $searchValue;
    $params[] = $searchValue;

    $types .= 'sss';
}

if ($readFilter === 'unread') {
    $where[] = 'is_read = 0';
} elseif ($readFilter === 'read') {
    $where[] = 'is_read = 1';
}

$whereSQL = implode(' AND ', $where);

/*
|--------------------------------------------------------------------------
| TOTAL FILTERED NOTIFICATIONS
|--------------------------------------------------------------------------
*/
$countSQL = "
    SELECT COUNT(*) AS total
    FROM notifications
    WHERE $whereSQL
";

$countStmt = $db->prepare($countSQL);

if (!$countStmt) {
    die('Unable to count notifications.');
}

$countParams = $params;
counselorNotificationBind($countStmt, $types, $countParams);

$countStmt->execute();

$totalNotifications = (int)$countStmt
    ->get_result()
    ->fetch_assoc()['total'];

$countStmt->close();

$totalPages = max(
    1,
    (int)ceil($totalNotifications / $limit)
);

$page = min($page, $totalPages);
$offset = ($page - 1) * $limit;

/*
|--------------------------------------------------------------------------
| FETCH NOTIFICATIONS
|--------------------------------------------------------------------------
*/
$listSQL = "
    SELECT
        notification_id,
        notification_title,
        notification_message,
        notification_type,
        related_id,
        is_read,
        created_at
    FROM notifications
    WHERE $whereSQL
    ORDER BY created_at DESC, notification_id DESC
    LIMIT ? OFFSET ?
";

$listStmt = $db->prepare($listSQL);

if (!$listStmt) {
    die('Unable to retrieve notifications.');
}

$listParams = $params;
$listTypes = $types . 'ii';

$listParams[] = $limit;
$listParams[] = $offset;

counselorNotificationBind(
    $listStmt,
    $listTypes,
    $listParams
);

$listStmt->execute();

$result = $listStmt->get_result();

$notifications = [];

while ($row = $result->fetch_assoc()) {
    $notifications[] = $row;
}

$listStmt->close();

/*
|--------------------------------------------------------------------------
| NOTIFICATION ICON
|--------------------------------------------------------------------------
*/
function counselorNotificationIcon(string $type): string
{
    $type = strtolower($type);

    if (str_contains($type, 'appointment')) {
        return 'bi-calendar-check';
    }

    if (str_contains($type, 'follow')) {
        return 'bi-arrow-repeat';
    }

    if (str_contains($type, 'case')) {
        return 'bi-clipboard2-pulse';
    }

    if (str_contains($type, 'counsel')) {
        return 'bi-journal-medical';
    }

    if (str_contains($type, 'announcement')) {
        return 'bi-megaphone';
    }

    return 'bi-bell';
}

/*
|--------------------------------------------------------------------------
| DATE FORMAT
|--------------------------------------------------------------------------
*/
function counselorNotificationDate($date): string
{
    if (empty($date)) {
        return 'Date unavailable';
    }

    $timestamp = strtotime($date);

    if (!$timestamp) {
        return 'Date unavailable';
    }

    return date('M d, Y • h:i A', $timestamp);
}

/*
|--------------------------------------------------------------------------
| SHARED LAYOUT
|--------------------------------------------------------------------------
*/
include __DIR__ . '/../includes/header.php';
include __DIR__ . '/../includes/sidebar.php';
include __DIR__ . '/../includes/navbar.php';
?>

<div class="main-wrapper">
    <div class="page-content">

        <!-- PAGE TITLE -->
        <div class="page-title">
            <h1>Notifications</h1>
            <p class="page-subtitle">
                Stay updated with your guidance and counseling activities.
            </p>
        </div>

        <!-- STATISTICS -->
        <div class="dashboard-card-container">

            <div class="dashboard-card">
                <div class="dashboard-card-label">Total Notifications</div>
                <div class="dashboard-card-value">
                    <?= number_format($stats['total']) ?>
                </div>
            </div>

            <div class="dashboard-card">
                <div class="dashboard-card-label">Unread Notifications</div>
                <div class="dashboard-card-value">
                    <?= number_format($stats['unread']) ?>
                </div>
            </div>

            <div class="dashboard-card">
                <div class="dashboard-card-label">Read Notifications</div>
                <div class="dashboard-card-value">
                    <?= number_format($stats['read']) ?>
                </div>
            </div>

        </div>

        <!-- NOTIFICATION MANAGEMENT -->
        <div class="content-card">

            <div class="content-card-header">
                <div>
                    <h2 class="content-card-title">Notification Management</h2>
                    <p class="page-subtitle">
                        View and manage your system notifications.
                    </p>
                </div>

                <?php if ($stats['unread'] > 0): ?>
                    <form method="POST">
                        <input type="hidden" name="csrf_token"
                               value="<?= counselorNotificationEscape($csrfToken) ?>">
                        <input type="hidden" name="action" value="mark_all_read">

                        <button type="submit" class="btn-primary-green">
                            <i class="bi bi-check2-all"></i>
                            Mark All as Read
                        </button>
                    </form>
                <?php endif; ?>
            </div>

            <!-- ALERT MESSAGES -->
            <?php if ($successMessage): ?>
                <div class="notification-alert success">
                    <i class="bi bi-check-circle-fill"></i>
                    <?= counselorNotificationEscape($successMessage) ?>
                </div>
            <?php endif; ?>

            <?php if ($errorMessage): ?>
                <div class="notification-alert error">
                    <i class="bi bi-exclamation-circle-fill"></i>
                    <?= counselorNotificationEscape($errorMessage) ?>
                </div>
            <?php endif; ?>

            <!-- SEARCH AND FILTER -->
            <form method="GET" class="notification-search-form">

                <input
                    type="search"
                    name="search"
                    placeholder="Search notifications..."
                    value="<?= counselorNotificationEscape($search) ?>"
                >

                <select name="read">
                    <option value="all" <?= $readFilter === 'all' ? 'selected' : '' ?>>
                        All Notifications
                    </option>
                    <option value="unread" <?= $readFilter === 'unread' ? 'selected' : '' ?>>
                        Unread
                    </option>
                    <option value="read" <?= $readFilter === 'read' ? 'selected' : '' ?>>
                        Read
                    </option>
                </select>

                <button type="submit" class="btn-primary-green">
                    <i class="fas fa-search"></i>
                    Search
                </button>

                <?php if ($search !== '' || $readFilter !== 'all'): ?>
                    <a href="notifications.php" class="btn-outline-green">
                        <i class="fas fa-times"></i>
                        Clear
                    </a>
                <?php endif; ?>

            </form>

            <!-- NOTIFICATIONS TABLE -->
            <div class="table-container">

                <table class="system-table">

                    <thead>
                        <tr>
                            <th>ID</th>
                            <th>Notification</th>
                            <th>Type</th>
                            <th>Date &amp; Time</th>
                            <th>Status</th>
                            <th>Action</th>
                        </tr>
                    </thead>

                    <tbody>

                        <?php if (empty($notifications)): ?>

                            <tr>
                                <td colspan="6" class="text-center">
                                    <div class="notification-empty">
                                        <i class="bi bi-bell-slash"></i>
                                        <strong>No notifications found</strong>
                                        <span>
                                            You don't have any notifications matching your current filter.
                                        </span>
                                    </div>
                                </td>
                            </tr>

                        <?php else: ?>

                            <?php foreach ($notifications as $notification): ?>

                                <?php
                                    $isRead = (int)$notification['is_read'] === 1;
                                    $type = $notification['notification_type'] ?? '';
                                    $icon = counselorNotificationIcon($type);
                                ?>

                                <tr class="<?= !$isRead ? 'notification-unread-row' : '' ?>">

                                    <!-- ID -->
                                    <td>
                                        #<?= (int)$notification['notification_id'] ?>
                                    </td>

                                    <!-- NOTIFICATION -->
                                    <td class="notification-details">

                                        <div class="notification-heading">
                                            <span class="notification-icon <?= !$isRead ? 'unread' : '' ?>">
                                                <i class="bi <?= counselorNotificationEscape($icon) ?>"></i>
                                            </span>

                                            <strong>
                                                <?= counselorNotificationEscape($notification['notification_title']) ?>
                                            </strong>

                                            <?php if (!$isRead): ?>
                                                <span class="notification-new">New</span>
                                            <?php endif; ?>
                                        </div>

                                        <p>
                                            <?= nl2br(counselorNotificationEscape($notification['notification_message'])) ?>
                                        </p>

                                    </td>

                                    <!-- TYPE -->
                                    <td>
                                        <?php if (!empty($type)): ?>
                                            <span class="notification-type">
                                                <?= counselorNotificationEscape(
                                                    ucwords(str_replace('_', ' ', $type))
                                                ) ?>
                                            </span>
                                        <?php else: ?>
                                            <span class="text-muted">Not specified</span>
                                        <?php endif; ?>
                                    </td>

                                    <!-- DATE -->
                                    <td>
                                        <?= counselorNotificationEscape(
                                            counselorNotificationDate($notification['created_at'] ?? null)
                                        ) ?>
                                    </td>

                                    <!-- STATUS -->
                                    <td>
                                        <span class="notification-status <?= $isRead ? 'read' : 'unread' ?>">
                                            <?= $isRead ? 'Read' : 'Unread' ?>
                                        </span>
                                    </td>

                                    <!-- ACTIONS -->
                                    <td>
                                        <div class="notification-actions">

                                            <?php if (!$isRead): ?>

                                                <form method="POST">
                                                    <input type="hidden" name="csrf_token"
                                                           value="<?= counselorNotificationEscape($csrfToken) ?>">
                                                    <input type="hidden" name="action" value="mark_read">
                                                    <input type="hidden" name="notification_id"
                                                           value="<?= (int)$notification['notification_id'] ?>">

                                                    <button type="submit" class="btn-outline-green">
                                                        <i class="fas fa-check"></i>
                                                        Mark Read
                                                    </button>
                                                </form>

                                            <?php endif; ?>

                                            <form method="POST"
                                                  onsubmit="return confirm('Are you sure you want to delete this notification?');">

                                                <input type="hidden" name="csrf_token"
                                                       value="<?= counselorNotificationEscape($csrfToken) ?>">
                                                <input type="hidden" name="action" value="delete">
                                                <input type="hidden" name="notification_id"
                                                       value="<?= (int)$notification['notification_id'] ?>">

                                                <button type="submit" class="btn-notification-delete">
                                                    <i class="fas fa-trash"></i>
                                                    Delete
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

                <div class="notification-pagination">

                    <small>
                        Showing
                        <?= $totalNotifications > 0 ? $offset + 1 : 0 ?>
                        to
                        <?= min($offset + $limit, $totalNotifications) ?>
                        of
                        <?= number_format($totalNotifications) ?>
                        notifications
                    </small>

                    <div class="notification-pagination-links">

                        <?php
                            $queryParams = [
                                'search' => $search,
                                'read' => $readFilter
                            ];
                        ?>

                        <a class="<?= $page <= 1 ? 'disabled' : '' ?>"
                           href="?<?= http_build_query(array_merge(
                               $queryParams,
                               ['page' => max(1, $page - 1)]
                           )) ?>">
                            Previous
                        </a>

                        <?php for ($i = 1; $i <= $totalPages; $i++): ?>

                            <a class="<?= $page === $i ? 'active' : '' ?>"
                               href="?<?= http_build_query(array_merge(
                                   $queryParams,
                                   ['page' => $i]
                               )) ?>">
                                <?= $i ?>
                            </a>

                        <?php endfor; ?>

                        <a class="<?= $page >= $totalPages ? 'disabled' : '' ?>"
                           href="?<?= http_build_query(array_merge(
                               $queryParams,
                               ['page' => min($totalPages, $page + 1)]
                           )) ?>">
                            Next
                        </a>

                    </div>
                </div>

            <?php endif; ?>

        </div>

    </div>
</div>

<!-- NOTIFICATIONS PAGE CSS -->
<style>

    /* STATISTICS - SAME STRUCTURE AS FOLLOW-UPS */
    .dashboard-card-container {
        display: grid;
        grid-template-columns: repeat(auto-fit, minmax(220px, 1fr));
        gap: 20px;
        margin-bottom: 25px;
    }

    /* SEARCH AND FILTER */
    .notification-search-form {
        display: flex;
        flex-wrap: wrap;
        gap: 10px;
        margin-bottom: 20px;
    }

    .notification-search-form input,
    .notification-search-form select {
        padding: 11px 14px;
        border: 1px solid #d1d5db;
        border-radius: 8px;
        min-width: 180px;
        flex: 1;
        font-size: 14px;
        background: #fff;
    }

    .notification-search-form button,
    .notification-search-form a {
        display: inline-flex;
        align-items: center;
        justify-content: center;
        gap: 8px;
        padding: 10px 15px;
        border-radius: 8px;
        text-decoration: none;
        white-space: nowrap;
    }

    /* ALERTS */
    .notification-alert {
        padding: 13px 16px;
        border-radius: 8px;
        margin-bottom: 18px;
        font-size: 14px;
        display: flex;
        align-items: center;
        gap: 10px;
    }

    .notification-alert.success {
        background: #d1fae5;
        color: #065f46;
    }

    .notification-alert.error {
        background: #fee2e2;
        color: #991b1b;
    }

    /* UNREAD ROW */
    .notification-unread-row {
        background: #f0fdf4;
    }

    /* NOTIFICATION DETAILS */
    .notification-details {
        min-width: 280px;
        max-width: 480px;
    }

    .notification-heading {
        display: flex;
        align-items: center;
        flex-wrap: wrap;
        gap: 9px;
        margin-bottom: 7px;
    }

    .notification-heading strong {
        color: #1f2937;
        overflow-wrap: anywhere;
    }

    .notification-details p {
        margin: 0 0 0 43px;
        color: #6b7280;
        font-size: 13px;
        line-height: 1.6;
        overflow-wrap: anywhere;
    }

    .notification-icon {
        display: inline-flex;
        align-items: center;
        justify-content: center;
        flex-shrink: 0;
        width: 34px;
        height: 34px;
        border-radius: 50%;
        background: #f3f4f6;
        color: #6b7280;
        font-size: 16px;
    }

    .notification-icon.unread {
        background: #d1fae5;
        color: #087b49;
    }

    .notification-new {
        padding: 4px 8px;
        border-radius: 20px;
        background: #d1fae5;
        color: #087b49;
        font-size: 11px;
        font-weight: 700;
    }

    /* TYPE AND STATUS */
    .notification-type {
        display: inline-block;
        padding: 6px 10px;
        border-radius: 20px;
        background: #f3f4f6;
        color: #4b5563;
        font-size: 12px;
        font-weight: 600;
    }

    .notification-status {
        display: inline-block;
        padding: 6px 10px;
        border-radius: 20px;
        font-size: 12px;
        font-weight: 600;
    }

    .notification-status.read {
        background: #f3f4f6;
        color: #4b5563;
    }

    .notification-status.unread {
        background: #d1fae5;
        color: #087b49;
    }

    /* ACTIONS */
    .notification-actions {
        display: flex;
        flex-wrap: wrap;
        gap: 6px;
        min-width: 160px;
    }

    .notification-actions form {
        margin: 0;
    }

    .notification-actions button {
        display: inline-flex;
        align-items: center;
        justify-content: center;
        gap: 6px;
        padding: 7px 10px;
        border-radius: 7px;
        font-size: 12px;
        white-space: nowrap;
        cursor: pointer;
    }

    .btn-notification-delete {
        border: 1px solid #dc3545;
        color: #dc3545;
        background: transparent;
    }

    .btn-notification-delete:hover {
        background: #dc3545;
        color: #fff;
    }

    /* EMPTY STATE */
    .notification-empty {
        display: flex;
        flex-direction: column;
        align-items: center;
        gap: 9px;
        padding: 35px 15px;
        color: #6b7280;
    }

    .notification-empty i {
        font-size: 35px;
        color: #9ca3af;
    }

    .notification-empty strong {
        color: #374151;
        font-size: 15px;
    }

    .notification-empty span {
        font-size: 13px;
    }

    /* PAGINATION - SAME POSITION AS FOLLOW-UPS */
    .notification-pagination {
        display: flex;
        justify-content: space-between;
        align-items: center;
        gap: 15px;
        margin-top: 20px;
        flex-wrap: wrap;
    }

    .notification-pagination small {
        color: #6b7280;
        font-size: 13px;
    }

    .notification-pagination-links {
        display: flex;
        justify-content: flex-end;
        gap: 6px;
        flex-wrap: wrap;
    }

    .notification-pagination-links a {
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
        font-size: 13px;
    }

    .notification-pagination-links a.active {
        background: #198754;
        color: #fff;
        border-color: #198754;
    }

    .notification-pagination-links a.disabled {
        opacity: .45;
        pointer-events: none;
    }

    /* RESPONSIVE */
    @media (max-width: 650px) {
        .notification-search-form {
            flex-direction: column;
        }

        .notification-search-form input,
        .notification-search-form select,
        .notification-search-form button,
        .notification-search-form a {
            width: 100%;
            box-sizing: border-box;
        }

        .notification-pagination {
            align-items: flex-start;
            flex-direction: column;
        }

        .notification-details {
            min-width: 240px;
        }
    }

</style>

<?php include '../includes/footer.php'; ?>
