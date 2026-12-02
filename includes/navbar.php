
<?php

$userName = $_SESSION['name'] ?? 'User';
$userRole = $_SESSION['role'] ?? 'student';
$userId   = $_SESSION['user_id'] ?? null;

$firstLetter = strtoupper(substr($userName, 0, 1));

/* Database connection */
if (!isset($conn) || !($conn instanceof mysqli)) {
    require_once __DIR__ . '/../config/database.php';
}

/* Notifications */
$notifications = [];
$unreadCount = 0;

if (
    in_array(strtolower($userRole), ['student', 'counselor'], true) &&
    !empty($userId) &&
    isset($conn) &&
    $conn instanceof mysqli
) {

    // Unread count
    $countStmt = $conn->prepare("
        SELECT COUNT(*) AS unread_count
        FROM notifications
        WHERE user_id = ?
          AND is_read = 0
    ");

    if ($countStmt) {
        $countStmt->bind_param("i", $userId);
        $countStmt->execute();

        $countRow = $countStmt->get_result()->fetch_assoc();

        $unreadCount = (int)($countRow['unread_count'] ?? 0);

        $countStmt->close();
    }

    // Latest 5 notifications
    $notificationStmt = $conn->prepare("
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
        LIMIT 5
    ");

    if ($notificationStmt) {
        $notificationStmt->bind_param("i", $userId);
        $notificationStmt->execute();

        $notificationResult = $notificationStmt->get_result();

        while ($notificationRow = $notificationResult->fetch_assoc()) {
            $notifications[] = $notificationRow;
        }

        $notificationStmt->close();
    }
}

?>

<nav class="top-navbar">

    <!-- LEFT -->
    <div class="navbar-left">

        <button class="sidebar-toggle"
                id="sidebarToggle"
                type="button"
                aria-label="Toggle sidebar">
            <i class="bi bi-list"></i>
        </button>

        <h6 class="navbar-page-title">
            <?= htmlspecialchars($pageTitle ?? 'Dashboard') ?>
        </h6>

    </div>

    <!-- RIGHT -->
    <div class="navbar-right">

        <?php if (in_array(strtolower($userRole), ['student', 'counselor'], true)): ?>

        <!-- NOTIFICATIONS -->
        <div class="dropdown">

            <button class="navbar-icon-button position-relative"
                    type="button"
                    data-bs-toggle="dropdown"
                    data-bs-auto-close="outside"
                    aria-expanded="false"
                    title="Notifications">

                <i class="bi bi-bell"></i>

                <?php if ($unreadCount > 0): ?>
                    <span class="notification-badge">
                        <?= $unreadCount > 99 ? '99+' : $unreadCount ?>
                    </span>
                <?php endif; ?>

            </button>

            <div class="dropdown-menu dropdown-menu-end notification-dropdown">

                <div class="notification-dropdown-header">

                    <div>
                        <strong>Notifications</strong>

                        <?php if ($unreadCount > 0): ?>
                            <span class="text-muted small">
                                (<?= $unreadCount ?> unread)
                            </span>
                        <?php endif; ?>
                    </div>

                </div>

                <div class="notification-dropdown-list">

                    <?php if (empty($notifications)): ?>

                        <div class="notification-empty">

                            <i class="bi bi-bell-slash"></i>

                            <p>No notifications yet.</p>

                        </div>

                    <?php else: ?>

                        <?php foreach ($notifications as $notification): ?>

                            <?php
                                $notificationPage = strtolower($userRole) === 'counselor'
                                    ? '../counselor/notifications.php'
                                    : '../student/notifications.php';
                            ?>

                            <a class="notification-item
                                <?= (int)$notification['is_read'] === 0
                                    ? 'notification-unread'
                                    : '' ?>"
                            href="<?= $notificationPage ?>?id=<?= (int)$notification['notification_id'] ?>">

                                <div class="notification-item-icon">
                                    <i class="bi bi-bell"></i>
                                </div>

                                <div class="notification-item-content">

                                    <div class="notification-item-title">
                                        <?= htmlspecialchars(
                                            $notification['notification_title']
                                        ) ?>
                                    </div>

                                    <div class="notification-item-message">
                                        <?= htmlspecialchars(
                                            $notification['notification_message']
                                        ) ?>
                                    </div>

                                    <div class="notification-item-date">
                                        <?= !empty($notification['created_at'])
                                            ? date(
                                                'M d, Y h:i A',
                                                strtotime($notification['created_at'])
                                            )
                                            : '' ?>
                                    </div>

                                </div>

                                <?php if ((int)$notification['is_read'] === 0): ?>
                                    <span class="notification-dot"></span>
                                <?php endif; ?>

                            </a>

                        <?php endforeach; ?>

                    <?php endif; ?>

                </div>

                <div class="notification-dropdown-footer">

                    <a href="<?= strtolower($userRole) === 'counselor'
                        ? '../counselor/notifications.php'
                        : '../student/notifications.php' ?>">
                        View All Notifications
                    </a>

                </div>

            </div>

        </div>

    <?php endif; ?>

        <!-- USER -->
        <div class="navbar-user">

            <div class="navbar-user-avatar">
                <i class="bi bi-person"></i>
            </div>

            <div class="navbar-user-info">

                <div class="navbar-user-name">
                    <?= htmlspecialchars($userName) ?>
                </div>

                <div class="navbar-user-role">
                    <?= htmlspecialchars(ucfirst($userRole)) ?>
                </div>

            </div>

            <div class="dropdown">

                <button class="btn btn-sm border-0"
                        type="button"
                        data-bs-toggle="dropdown"
                        aria-expanded="false">

                    <i class="bi bi-chevron-down"></i>

                </button>

                <ul class="dropdown-menu dropdown-menu-end">

                    <li>
                        <a class="dropdown-item text-danger"
                           href="../logout.php">

                            <i class="bi bi-box-arrow-right me-2"></i>
                            Logout

                        </a>
                    </li>

                </ul>

            </div>

        </div>

    </div>

</nav>
