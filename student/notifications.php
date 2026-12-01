
<?php
// =========================================================
// STUDENT NOTIFICATIONS
// File: student/notifications.php
// =========================================================

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/auth.php';

$activePage = "notifications";

requireLogin();
requireRole('student');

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
}

if (!$db) {
    die('Database connection unavailable.');
}

// ---------------------------------------------------------
// HELPERS
// ---------------------------------------------------------
function studentNotificationEscape($value)
{
    return htmlspecialchars(
        (string)($value ?? ''),
        ENT_QUOTES,
        'UTF-8'
    );
}

// ---------------------------------------------------------
// CURRENT USER
// ---------------------------------------------------------
$userId = currentUserId();

if (!$userId) {
    die('Unable to identify logged-in student.');
}

// ---------------------------------------------------------
// CSRF
// ---------------------------------------------------------
if (empty($_SESSION['student_notification_csrf'])) {
    $_SESSION['student_notification_csrf'] = bin2hex(random_bytes(32));
}

$csrfToken = $_SESSION['student_notification_csrf'];

// ---------------------------------------------------------
// MARK ALL AS READ
// ---------------------------------------------------------
if (
    $_SERVER['REQUEST_METHOD'] === 'POST'
    && isset($_POST['mark_all_read'])
) {

    if (
        !isset($_POST['csrf_token']) ||
        !hash_equals($csrfToken, $_POST['csrf_token'])
    ) {
        die('Invalid security token.');
    }

    $stmt = $db->prepare("
        UPDATE notifications
        SET is_read = 1
        WHERE user_id = ?
          AND is_read = 0
    ");

    if ($stmt) {
        $stmt->bind_param("i", $userId);
        $stmt->execute();
        $stmt->close();
    }

    header('Location: notifications.php');
    exit;
}

// ---------------------------------------------------------
// MARK SINGLE NOTIFICATION AS READ
// ---------------------------------------------------------
if (isset($_GET['id'])) {

    $notificationId = (int)$_GET['id'];

    if ($notificationId > 0) {

        $stmt = $db->prepare("
            UPDATE notifications
            SET is_read = 1
            WHERE notification_id = ?
              AND user_id = ?
        ");

        if ($stmt) {
            $stmt->bind_param("ii", $notificationId, $userId);
            $stmt->execute();
            $stmt->close();
        }
    }
}

// ---------------------------------------------------------
// FILTER
// ---------------------------------------------------------
$filter = $_GET['filter'] ?? 'all';

if (!in_array($filter, ['all', 'unread'], true)) {
    $filter = 'all';
}

// ---------------------------------------------------------
// TOTAL UNREAD COUNT
// ---------------------------------------------------------
$unreadCount = 0;

$countStmt = $db->prepare("
    SELECT COUNT(*) AS unread_count
    FROM notifications
    WHERE user_id = ?
      AND is_read = 0
");

if ($countStmt) {

    $countStmt->bind_param("i", $userId);
    $countStmt->execute();

    $countResult = $countStmt->get_result();
    $countRow = $countResult->fetch_assoc();

    $unreadCount = (int)($countRow['unread_count'] ?? 0);

    $countStmt->close();
}

// ---------------------------------------------------------
// TOTAL NOTIFICATIONS
// ---------------------------------------------------------
if ($filter === 'unread') {

    $countStmt = $db->prepare("
        SELECT COUNT(*) AS total
        FROM notifications
        WHERE user_id = ?
          AND is_read = 0
    ");

} else {

    $countStmt = $db->prepare("
        SELECT COUNT(*) AS total
        FROM notifications
        WHERE user_id = ?
    ");
}

$totalNotifications = 0;

if ($countStmt) {

    $countStmt->bind_param("i", $userId);
    $countStmt->execute();

    $countResult = $countStmt->get_result();
    $countRow = $countResult->fetch_assoc();

    $totalNotifications = (int)($countRow['total'] ?? 0);

    $countStmt->close();
}

// ---------------------------------------------------------
// PAGINATION
// ---------------------------------------------------------
$recordsPerPage = 10;
$page = max(1, (int)($_GET['page'] ?? 1));

$totalPages = max(
    1,
    (int)ceil($totalNotifications / $recordsPerPage)
);

$page = min($page, $totalPages);
$offset = ($page - 1) * $recordsPerPage;

// ---------------------------------------------------------
// FETCH NOTIFICATIONS
// ---------------------------------------------------------
if ($filter === 'unread') {

    $stmt = $db->prepare("
        SELECT
            notification_id,
            notification_title,
            notification_message,
            notification_type,
            related_id,
            is_read,
            created_at
        FROM notifications
        WHERE user_id = ?
          AND is_read = 0
        ORDER BY created_at DESC
        LIMIT ? OFFSET ?
    ");

} else {

    $stmt = $db->prepare("
        SELECT
            notification_id,
            notification_title,
            notification_message,
            notification_type,
            related_id,
            is_read,
            created_at
        FROM notifications
        WHERE user_id = ?
        ORDER BY created_at DESC
        LIMIT ? OFFSET ?
    ");
}

$notifications = [];

if ($stmt) {

    $stmt->bind_param(
        "iii",
        $userId,
        $recordsPerPage,
        $offset
    );

    $stmt->execute();

    $result = $stmt->get_result();

    while ($row = $result->fetch_assoc()) {
        $notifications[] = $row;
    }

    $stmt->close();
}

// ---------------------------------------------------------
// PAGE LAYOUT
// ---------------------------------------------------------
$pageTitle = 'Notifications';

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
                Stay updated on your guidance and counseling appointments.
            </p>

        </div>

        <!-- SUMMARY -->
        <div class="notification-summary-grid">

            <div class="dashboard-card">

                <div class="dashboard-card-label">
                    Total Notifications
                </div>

                <div class="dashboard-card-value">
                    <?= (int)$totalNotifications ?>
                </div>

            </div>

            <div class="dashboard-card">

                <div class="dashboard-card-label">
                    Unread Notifications
                </div>

                <div class="dashboard-card-value">
                    <?= (int)$unreadCount ?>
                </div>

            </div>

        </div>

        <!-- NOTIFICATION HISTORY -->
        <div class="content-card">

            <div class="content-card-header notification-card-header">

                <div>

                    <h2 class="content-card-title">
                        Notification History
                    </h2>

                    <p class="notification-card-subtitle">
                        View updates and announcements related to your appointments.
                    </p>

                </div>

                <?php if ($unreadCount > 0): ?>

                    <form method="POST">

                        <input
                            type="hidden"
                            name="csrf_token"
                            value="<?= studentNotificationEscape($csrfToken) ?>"
                        >

                        <button
                            type="submit"
                            name="mark_all_read"
                            class="notification-mark-all-button"
                        >

                            <i class="bi bi-check2-all"></i>
                            Mark All as Read

                        </button>

                    </form>

                <?php endif; ?>

            </div>

            <!-- FILTER -->
            <div class="notification-filters">

                <a
                    href="notifications.php?filter=all"
                    class="notification-filter
                    <?= $filter === 'all' ? 'active' : '' ?>"
                >
                    All Notifications
                </a>

                <a
                    href="notifications.php?filter=unread"
                    class="notification-filter
                    <?= $filter === 'unread' ? 'active' : '' ?>"
                >
                    Unread

                    <?php if ($unreadCount > 0): ?>

                        <span class="notification-filter-badge">
                            <?= $unreadCount ?>
                        </span>

                    <?php endif; ?>

                </a>

            </div>

            <!-- LIST -->
            <div class="notification-list">

                <?php if (empty($notifications)): ?>

                    <div class="notification-empty-state">

                        <div class="notification-empty-icon">
                            <i class="bi bi-bell-slash"></i>
                        </div>

                        <h3>No Notifications</h3>

                        <p>

                            <?php if ($filter === 'unread'): ?>

                                You have no unread notifications.

                            <?php else: ?>

                                Your notifications will appear here
                                when there are updates.

                            <?php endif; ?>

                        </p>

                    </div>

                <?php else: ?>

                    <?php foreach ($notifications as $notification): ?>

                        <div class="notification-record
                            <?= $notification['is_read'] == 0
                                ? 'notification-record-unread'
                                : '' ?>">

                            <div class="notification-record-icon">

                                <i class="bi bi-bell"></i>

                            </div>

                            <div class="notification-record-content">

                                <div class="notification-record-heading">

                                    <h3>

                                        <?= studentNotificationEscape(
                                            $notification['notification_title']
                                        ) ?>

                                    </h3>

                                    <?php if ($notification['is_read'] == 0): ?>

                                        <span class="notification-unread-label">
                                            Unread
                                        </span>

                                    <?php else: ?>

                                        <span class="notification-read-label">
                                            Read
                                        </span>

                                    <?php endif; ?>

                                </div>

                                <p class="notification-record-message">

                                    <?= studentNotificationEscape(
                                        $notification['notification_message']
                                    ) ?>

                                </p>

                                <div class="notification-record-meta">

                                    <span>

                                        <i class="bi bi-clock"></i>

                                        <?= date(
                                            'M d, Y h:i A',
                                            strtotime(
                                                $notification['created_at']
                                            )
                                        ) ?>

                                    </span>

                                    <?php if (!empty($notification['notification_type'])): ?>

                                        <span class="notification-type-label">

                                            <?= studentNotificationEscape(
                                                $notification['notification_type']
                                            ) ?>

                                        </span>

                                    <?php endif; ?>

                                </div>

                            </div>

                        </div>

                    <?php endforeach; ?>

                <?php endif; ?>

            </div>

            <!-- PAGINATION -->
            <?php if ($totalPages > 1): ?>

                <div class="notification-pagination">

                    <div class="notification-pagination-info">

                        Showing page <?= $page ?>
                        of <?= $totalPages ?>

                    </div>

                    <div class="notification-pagination-buttons">

                        <?php if ($page > 1): ?>

                            <a
                                href="?filter=<?= urlencode($filter) ?>&page=<?= $page - 1 ?>"
                                class="notification-pagination-button"
                            >

                                <i class="bi bi-chevron-left"></i>
                                Previous

                            </a>

                        <?php endif; ?>

                        <?php if ($page < $totalPages): ?>

                            <a
                                href="?filter=<?= urlencode($filter) ?>&page=<?= $page + 1 ?>"
                                class="notification-pagination-button"
                            >

                                Next
                                <i class="bi bi-chevron-right"></i>

                            </a>

                        <?php endif; ?>

                    </div>

                </div>

            <?php endif; ?>

        </div>

    </div>

</div>

<style>

/* =========================================
   NOTIFICATION PAGE
========================================= */

.notification-summary-grid {
    display: grid;
    grid-template-columns: repeat(auto-fit, minmax(220px, 1fr));
    gap: 18px;
    margin-bottom: 25px;
}

.notification-summary-grid .dashboard-card {
    min-width: 0;
}

.notification-card-header {
    display: flex;
    justify-content: space-between;
    align-items: center;
    gap: 15px;
    flex-wrap: wrap;
}

.notification-card-subtitle {
    color: #6b7280;
    font-size: 13px;
    margin-top: 5px;
    margin-bottom: 0;
}

.notification-mark-all-button {
    display: inline-flex;
    align-items: center;
    gap: 8px;
    padding: 10px 15px;
    border: 1px solid #198754;
    border-radius: 8px;
    background: #fff;
    color: #198754;
    cursor: pointer;
    font-size: 13px;
    font-weight: 600;
    transition: .2s ease;
}

.notification-mark-all-button:hover {
    background: #198754;
    color: #fff;
}

/* FILTERS */

.notification-filters {
    display: flex;
    align-items: center;
    gap: 10px;
    flex-wrap: wrap;
    border-bottom: 1px solid #e9ecef;
    padding: 0 0 15px;
    margin-bottom: 5px;
}

.notification-filter {
    text-decoration: none;
    color: #6b7280;
    padding: 9px 15px;
    border-radius: 8px;
    font-size: 13px;
    font-weight: 600;
    display: inline-flex;
    align-items: center;
    gap: 8px;
    transition: .2s ease;
}

.notification-filter:hover {
    background: #f5f7f6;
    color: #198754;
}

.notification-filter.active {
    background: #e8f5ee;
    color: #198754;
}

.notification-filter-badge {
    background: #198754;
    color: #fff;
    font-size: 11px;
    padding: 2px 7px;
    border-radius: 50px;
}

/* LIST */

.notification-list {
    display: flex;
    flex-direction: column;
}

.notification-record {
    display: flex;
    align-items: flex-start;
    gap: 15px;
    padding: 22px 18px;
    border-bottom: 1px solid #edf0f2;
    transition: .2s ease;
}

.notification-record:last-child {
    border-bottom: none;
}

.notification-record:hover {
    background: #fafcfb;
}

.notification-record-unread {
    background: #f5faf7;
    border-left: 3px solid #198754;
}

.notification-record-icon {
    width: 45px;
    height: 45px;
    min-width: 45px;
    border-radius: 50%;
    display: flex;
    align-items: center;
    justify-content: center;
    background: #e8f5ee;
    color: #198754;
    font-size: 18px;
}

.notification-record-content {
    flex: 1;
    min-width: 0;
}

.notification-record-heading {
    display: flex;
    align-items: center;
    justify-content: space-between;
    flex-wrap: wrap;
    gap: 10px;
}

.notification-record-heading h3 {
    font-size: 15px;
    font-weight: 600;
    margin: 0;
    color: #212529;
}

.notification-record-message {
    font-size: 14px;
    color: #555;
    line-height: 1.7;
    margin: 10px 0;
    overflow-wrap: anywhere;
}

.notification-record-meta {
    display: flex;
    align-items: center;
    gap: 12px;
    flex-wrap: wrap;
    font-size: 12px;
    color: #89919a;
}

.notification-record-meta i {
    margin-right: 4px;
}

.notification-type-label {
    background: #f1f3f5;
    padding: 4px 9px;
    border-radius: 20px;
}

.notification-unread-label {
    background: #e8f5ee;
    color: #198754;
    border-radius: 20px;
    padding: 5px 10px;
    font-size: 11px;
    font-weight: 600;
}

.notification-read-label {
    background: #f1f3f5;
    color: #6c757d;
    border-radius: 20px;
    padding: 5px 10px;
    font-size: 11px;
    font-weight: 600;
}

/* EMPTY */

.notification-empty-state {
    text-align: center;
    padding: 60px 20px;
}

.notification-empty-icon {
    width: 70px;
    height: 70px;
    border-radius: 50%;
    background: #f1f3f5;
    color: #9aa0a6;
    margin: 0 auto 15px;
    display: flex;
    align-items: center;
    justify-content: center;
    font-size: 28px;
}

.notification-empty-state h3 {
    font-size: 18px;
    margin-bottom: 8px;
}

.notification-empty-state p {
    color: #6b7280;
    font-size: 14px;
}

/* PAGINATION */

.notification-pagination {
    display: flex;
    justify-content: space-between;
    align-items: center;
    gap: 15px;
    flex-wrap: wrap;
    padding: 20px 0 5px;
    border-top: 1px solid #edf0f2;
    margin-top: 10px;
}

.notification-pagination-info {
    color: #6b7280;
    font-size: 13px;
}

.notification-pagination-buttons {
    display: flex;
    gap: 8px;
}

.notification-pagination-button {
    text-decoration: none;
    color: #198754;
    border: 1px solid #198754;
    padding: 8px 13px;
    border-radius: 7px;
    font-size: 13px;
    font-weight: 600;
    transition: .2s ease;
}

.notification-pagination-button:hover {
    background: #198754;
    color: #fff;
}

/* RESPONSIVE */

@media (max-width: 768px) {

    .notification-card-header {
        align-items: flex-start;
    }

    .notification-record {
        padding: 17px 12px;
        gap: 12px;
    }

    .notification-record-icon {
        width: 38px;
        height: 38px;
        min-width: 38px;
        font-size: 16px;
    }

    .notification-record-heading h3 {
        font-size: 14px;
    }

    .notification-record-message {
        font-size: 13px;
    }

}

</style>

<?php include __DIR__ . '/../includes/footer.php'; ?>
