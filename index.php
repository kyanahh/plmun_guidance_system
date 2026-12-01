<?php

require_once __DIR__ . '/config/database.php';
require_once __DIR__ . '/includes/auth.php';

/*
|--------------------------------------------------------------------------
| Already authenticated users
|--------------------------------------------------------------------------
*/

if (!empty($_SESSION['user_id'])) {
    redirectByRole();
}

/*
|--------------------------------------------------------------------------
| Login configuration
|--------------------------------------------------------------------------
*/

$error = '';
$csrfToken = generateCSRFToken();

$MAX_ATTEMPTS = 5;
$LOCKOUT_MINUTES = 15;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    $identifier = trim($_POST['identifier'] ?? '');
    $credential = $_POST['credential'] ?? '';
    $submittedToken = $_POST['csrf_token'] ?? '';

    /*
    |--------------------------------------------------------------------------
    | CSRF Validation
    |--------------------------------------------------------------------------
    */

    if (!validateCSRFToken($submittedToken)) {

        $error = "Invalid request. Please refresh the page.";

    } elseif ($identifier === '' || $credential === '') {

        $error = "Please complete all fields.";

    } elseif (strlen($identifier) > 150) {

        $error = "Invalid credentials or inactive account.";

    } else {

        $ipAddress = $_SERVER['REMOTE_ADDR'] ?? 'unknown';

        /*
        |--------------------------------------------------------------------------
        | Login Rate Limiting
        |--------------------------------------------------------------------------
        | Maximum of 5 unsuccessful attempts within 15 minutes.
        | Attempts are counted for the identifier OR IP address.
        |--------------------------------------------------------------------------
        */

        $attemptStmt = $conn->prepare("
            SELECT COUNT(*) AS attempts
            FROM login_attempts
            WHERE attempted_at >= DATE_SUB(
                NOW(),
                INTERVAL ? MINUTE
            )
            AND was_successful = 0
            AND (
                login_identifier = ?
                OR ip_address = ?
            )
        ");

        $attemptStmt->bind_param(
            "iss",
            $LOCKOUT_MINUTES,
            $identifier,
            $ipAddress
        );

        $attemptStmt->execute();

        $attemptResult = $attemptStmt->get_result();
        $attemptData = $attemptResult->fetch_assoc();

        $attemptStmt->close();

        $attemptCount = (int)($attemptData['attempts'] ?? 0);

        if ($attemptCount >= $MAX_ATTEMPTS) {

            $error = "Too many unsuccessful login attempts. Please try again later.";

        } else {

            /*
            |--------------------------------------------------------------------------
            | Find User
            |--------------------------------------------------------------------------
            */

            $user = null;

            /*
            |--------------------------------------------------------------------------
            | STUDENT LOGIN
            |--------------------------------------------------------------------------
            */

            $studentStmt = $conn->prepare("
                SELECT
                    u.user_id,
                    u.username,
                    u.email,
                    u.password,
                    u.role,
                    u.account_status,
                    CONCAT(
                        sp.first_name,
                        ' ',
                        sp.last_name
                    ) AS full_name,
                    sp.student_number

                FROM student_profiles sp

                INNER JOIN users u
                    ON u.user_id = sp.user_id

                WHERE sp.student_number = ?
                AND u.role = 'student'

                LIMIT 1
            ");

            $studentStmt->bind_param(
                "s",
                $identifier
            );

            $studentStmt->execute();

            $studentResult = $studentStmt->get_result();

            if ($studentResult->num_rows === 1) {
                $user = $studentResult->fetch_assoc();
            }

            $studentStmt->close();

            /*
            |--------------------------------------------------------------------------
            | ADMINISTRATOR / COUNSELOR LOGIN
            |--------------------------------------------------------------------------
            */

            if (!$user) {

                $staffStmt = $conn->prepare("
                    SELECT
                        user_id,
                        username,
                        email,
                        password,
                        role,
                        account_status,
                        username AS full_name

                    FROM users

                    WHERE (
                        username = ?
                        OR email = ?
                    )

                    AND role IN (
                        'administrator',
                        'counselor'
                    )

                    LIMIT 1
                ");

                $staffStmt->bind_param(
                    "ss",
                    $identifier,
                    $identifier
                );

                $staffStmt->execute();

                $staffResult = $staffStmt->get_result();

                if ($staffResult->num_rows === 1) {
                    $user = $staffResult->fetch_assoc();
                }

                $staffStmt->close();
            }

            /*
            |--------------------------------------------------------------------------
            | Credential Validation
            |--------------------------------------------------------------------------
            */

            $authenticated = false;

            if (
                $user &&
                $user['account_status'] === 'active'
            ) {

                /*
                |--------------------------------------------------------------------------
                | STUDENT PIN VALIDATION
                |--------------------------------------------------------------------------
                */

                if ($user['role'] === 'student') {

                    if (
                        preg_match(
                            '/^\d{4}$/',
                            $credential
                        )
                    ) {

                        $authenticated = password_verify(
                            $credential,
                            $user['password']
                        );
                    }

                } else {

                    /*
                    |--------------------------------------------------------------------------
                    | ADMINISTRATOR / COUNSELOR PASSWORD
                    |--------------------------------------------------------------------------
                    */

                    $authenticated = password_verify(
                        $credential,
                        $user['password']
                    );
                }
            }

            /*
            |--------------------------------------------------------------------------
            | Record Login Attempt
            |--------------------------------------------------------------------------
            */

            $attemptLog = $conn->prepare("
                INSERT INTO login_attempts (
                    login_identifier,
                    ip_address,
                    attempted_at,
                    was_successful
                )
                VALUES (?, ?, NOW(), ?)
            ");

            $successfulValue = $authenticated ? 1 : 0;

            $attemptLog->bind_param(
                "ssi",
                $identifier,
                $ipAddress,
                $successfulValue
            );

            $attemptLog->execute();
            $attemptLog->close();

            /*
            |--------------------------------------------------------------------------
            | AUTHENTICATED USER
            |--------------------------------------------------------------------------
            */

            if ($authenticated) {

                /*
                |--------------------------------------------------------------------------
                | Regenerate Session ID
                |--------------------------------------------------------------------------
                */

                session_regenerate_id(true);

                /*
                |--------------------------------------------------------------------------
                | Session Data
                |--------------------------------------------------------------------------
                */

                $_SESSION['user_id'] = (int)$user['user_id'];

                $_SESSION['username'] = $user['username'];

                $_SESSION['role'] = $user['role'];

                $_SESSION['user_name'] = $user['full_name'];

                $_SESSION['login_time'] = time();

                /*
                |--------------------------------------------------------------------------
                | Fresh CSRF Token
                |--------------------------------------------------------------------------
                */

                $_SESSION['csrf_token'] = bin2hex(
                    random_bytes(32)
                );

                /*
                |--------------------------------------------------------------------------
                | Log Successful Login
                |--------------------------------------------------------------------------
                */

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
                        'LOGIN',
                        'Authentication',
                        'Successful login',
                        ?
                    )
                ");

                $activityStmt->bind_param(
                    "is",
                    $user['user_id'],
                    $ipAddress
                );

                $activityStmt->execute();
                $activityStmt->close();

                /*
                |--------------------------------------------------------------------------
                | Redirect According to Role
                |--------------------------------------------------------------------------
                */

                redirectByRole();

            } else {

                $error = "Invalid credentials or inactive account.";
            }
        }
    }
}
?>

<!DOCTYPE html>
<html lang="en">

<head>

    <meta charset="UTF-8">

    <meta name="viewport"
          content="width=device-width, initial-scale=1.0">

    <title>PLMUN Guidance | Login</title>

    <link rel="stylesheet"
          href="assets/css/style.css">

    <link rel="stylesheet"
          href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css">

    <link rel="stylesheet"
          href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css">

    <style>

        body {
            min-height: 100vh;
            background: #f4f6f8;
            display: flex;
            align-items: center;
            justify-content: center;
            padding: 20px;
        }

        .login-container {
            width: 100%;
            max-width: 450px;
        }

        .login-card {
            background: #ffffff;
            border-radius: 18px;
            overflow: hidden;
            border: 1px solid #e5e7eb;
            box-shadow: 0 12px 35px rgba(0,0,0,.08);
        }

        .login-header {
            background: #087A45;
            color: white;
            text-align: center;
            padding: 35px 25px;
        }

        .login-header img {
            width: 100px;
            height: 100px;
            object-fit: contain;
            margin-bottom: 15px;
        }

        .login-header h2 {
            font-size: 23px;
            font-weight: 700;
            margin-bottom: 5px;
        }

        .login-header p {
            margin: 0;
            font-size: 14px;
            opacity: .9;
        }

        .login-body {
            padding: 30px;
        }

        .login-label {
            font-weight: 600;
            color: #374151;
            margin-bottom: 8px;
        }

        .login-input {
            height: 48px;
            border-radius: 10px;
        }

        .login-button {
            width: 100%;
            background: #087A45;
            color: white;
            border: none;
            height: 48px;
            border-radius: 10px;
            font-weight: 600;
            transition: .2s;
        }

        .login-button:hover {
            background: #14532D;
            color: white;
        }

        .login-footer {
            text-align: center;
            font-size: 13px;
            color: #6b7280;
            padding: 0 20px 25px;
        }

    </style>

</head>

<body>

<div class="login-container">

    <div class="login-card">

        <div class="login-header">

            <img src="assets/img/plmun-logo.png"
                 alt="PLMUN Logo">

            <h2>PLMUN GUIDANCE</h2>

            <p>
                Guidance and Counseling
                Management System
            </p>

        </div>

        <div class="login-body">

            <h4 class="text-center mb-2">
                Welcome
            </h4>

            <p class="text-center text-muted mb-4">
                Sign in to access the system
            </p>

            <?php if ($error !== ''): ?>

                <div class="alert alert-danger"
                     role="alert">

                    <?= e($error) ?>

                </div>

            <?php endif; ?>

            <form method="POST"
                  action="index.php">

                <input type="hidden"
                       name="csrf_token"
                       value="<?= e($csrfToken) ?>">

                <div class="mb-3">

                    <label class="login-label">
                        Student Number 
                    </label>

                    <input type="text"
                           name="identifier"
                           class="form-control login-input"
                           placeholder="Enter your student number or username"
                           autocomplete="username"
                           maxlength="150"
                           required>

                </div>

                <div class="mb-4">

                    <label class="login-label">
                        PIN / Password
                    </label>

                    <input type="password"
                           name="credential"
                           class="form-control login-input"
                           placeholder="Enter your PIN or password"
                           autocomplete="current-password"
                           required>

                </div>

                <button type="submit"
                        class="login-button">

                    <i class="bi bi-box-arrow-in-right me-2"></i>
                    Sign In

                </button>

            </form>

            <div class="text-center mt-3">

                <span class="text-muted">
                    Don't have an account?
                </span>

                <a href="register.php"
                   class="text-success fw-semibold text-decoration-none">

                    Register here

                </a>

            </div>

        </div>

        <div class="login-footer">

            PLMUN Guidance and Counseling Management System

        </div>

    </div>

</div>

</body>
</html>