<?php

require_once __DIR__ . '/config/database.php';
require_once __DIR__ . '/includes/auth.php';

/*
|--------------------------------------------------------------------------
| Prevent Caching
|--------------------------------------------------------------------------
*/

header("Cache-Control: no-store, no-cache, must-revalidate, max-age=0");
header("Pragma: no-cache");
header("Expires: 0");

/*
|--------------------------------------------------------------------------
| Record Logout Activity
|--------------------------------------------------------------------------
*/

if (!empty($_SESSION['user_id'])) {

    $userId = (int)$_SESSION['user_id'];
    $ipAddress = $_SERVER['REMOTE_ADDR'] ?? 'unknown';

    try {

        $activityStmt = $conn->prepare("
            INSERT INTO activity_logs (
                user_id,
                action,
                module,
                description,
                ip_address
            )
            VALUES (
                ?,
                'LOGOUT',
                'Authentication',
                'User logged out',
                ?
            )
        ");

        $activityStmt->bind_param(
            "is",
            $userId,
            $ipAddress
        );

        $activityStmt->execute();
        $activityStmt->close();

    } catch (Throwable $e) {

        error_log(
            "Logout activity logging error: " .
            $e->getMessage()
        );
    }
}

/*
|--------------------------------------------------------------------------
| Destroy Session
|--------------------------------------------------------------------------
*/

destroyUserSession();

/*
|--------------------------------------------------------------------------
| Redirect to Login
|--------------------------------------------------------------------------
*/

header("Location: index.php");
exit;