<?php

/*
|--------------------------------------------------------------------------
| SESSION SECURITY CONFIGURATION
|--------------------------------------------------------------------------
*/

if (session_status() === PHP_SESSION_NONE) {

    $secure = (
        !empty($_SERVER['HTTPS']) &&
        $_SERVER['HTTPS'] !== 'off'
    );

    ini_set('session.use_strict_mode', '1');
    ini_set('session.use_only_cookies', '1');
    ini_set('session.use_trans_sid', '0');

    session_set_cookie_params([
        'lifetime' => 0,
        'path' => '/',
        'domain' => '',
        'secure' => $secure,
        'httponly' => true,
        'samesite' => 'Strict'
    ]);

    session_start();
}

/*
|--------------------------------------------------------------------------
| SESSION TIMEOUT CONFIGURATION
|--------------------------------------------------------------------------
*/

define('SESSION_TIMEOUT', 1800); // 30 minutes

/*
|--------------------------------------------------------------------------
| SESSION ACTIVITY CHECK
|--------------------------------------------------------------------------
*/

function checkSessionTimeout()
{
    if (!empty($_SESSION['user_id'])) {

        $lastActivity = $_SESSION['last_activity'] ?? null;

        if (
            $lastActivity !== null &&
            (time() - $lastActivity) > SESSION_TIMEOUT
        ) {

            session_unset();
            session_destroy();

            header("Location: ../index.php?timeout=1");
            exit;
        }

        $_SESSION['last_activity'] = time();
    }
}

/*
|--------------------------------------------------------------------------
| REQUIRE LOGIN
|--------------------------------------------------------------------------
*/

function requireLogin()
{
    /*
    |--------------------------------------------------------------------------
    | Prevent Sensitive Page Caching
    |--------------------------------------------------------------------------
    */

    header("Cache-Control: no-store, no-cache, must-revalidate, max-age=0");
    header("Pragma: no-cache");
    header("Expires: 0");

    /*
    |--------------------------------------------------------------------------
    | Authentication Check
    |--------------------------------------------------------------------------
    */

    if (empty($_SESSION['user_id'])) {

        header("Location: ../index.php");
        exit;
    }

    /*
    |--------------------------------------------------------------------------
    | Session Timeout Check
    |--------------------------------------------------------------------------
    */

    checkSessionTimeout();
}

/*
|--------------------------------------------------------------------------
| REQUIRE SPECIFIC ROLE
|--------------------------------------------------------------------------
*/

function requireRole($role)
{
    requireLogin();

    if (
        !isset($_SESSION['role']) ||
        $_SESSION['role'] !== $role
    ) {

        http_response_code(403);

        exit("Access denied.");
    }
}

/*
|--------------------------------------------------------------------------
| REQUIRE ANY SPECIFIED ROLE
|--------------------------------------------------------------------------
*/

function requireAnyRole(array $roles)
{
    requireLogin();

    if (
        !isset($_SESSION['role']) ||
        !in_array($_SESSION['role'], $roles, true)
    ) {

        http_response_code(403);

        exit("Access denied.");
    }
}

/*
|--------------------------------------------------------------------------
| CURRENT USER ID
|--------------------------------------------------------------------------
*/

function currentUserId()
{
    return $_SESSION['user_id'] ?? null;
}

/*
|--------------------------------------------------------------------------
| CURRENT USER ROLE
|--------------------------------------------------------------------------
*/

function currentUserRole()
{
    return $_SESSION['role'] ?? null;
}

/*
|--------------------------------------------------------------------------
| CURRENT USER NAME
|--------------------------------------------------------------------------
*/

function currentUserName()
{
    return $_SESSION['user_name'] ?? 'User';
}

/*
|--------------------------------------------------------------------------
| ROLE-BASED REDIRECT
|--------------------------------------------------------------------------
*/

function redirectByRole()
{
    if (!isset($_SESSION['role'])) {

        header("Location: index.php");
        exit;
    }

    switch ($_SESSION['role']) {

        case 'administrator':

            header("Location: admin/dashboard.php");
            exit;

        case 'counselor':

            header("Location: counselor/dashboard.php");
            exit;

        case 'student':

            header("Location: student/dashboard.php");
            exit;

        default:

            session_unset();
            session_destroy();

            header("Location: index.php");
            exit;
    }
}

/*
|--------------------------------------------------------------------------
| CSRF TOKEN GENERATION
|--------------------------------------------------------------------------
*/

function generateCSRFToken()
{
    if (empty($_SESSION['csrf_token'])) {

        $_SESSION['csrf_token'] = bin2hex(
            random_bytes(32)
        );
    }

    return $_SESSION['csrf_token'];
}

/*
|--------------------------------------------------------------------------
| CSRF TOKEN VALIDATION
|--------------------------------------------------------------------------
*/

function validateCSRFToken($token)
{
    return (
        isset($_SESSION['csrf_token']) &&
        isset($token) &&
        is_string($token) &&
        hash_equals(
            $_SESSION['csrf_token'],
            $token
        )
    );
}

/*
|--------------------------------------------------------------------------
| OUTPUT ESCAPING
|--------------------------------------------------------------------------
*/

function e($value)
{
    return htmlspecialchars(
        (string)$value,
        ENT_QUOTES,
        'UTF-8'
    );
}

/*
|--------------------------------------------------------------------------
| LOGOUT / SESSION CLEANUP HELPER
|--------------------------------------------------------------------------
*/

function destroyUserSession()
{
    $_SESSION = [];

    if (ini_get('session.use_cookies')) {

        $params = session_get_cookie_params();

        setcookie(
            session_name(),
            '',
            time() - 42000,
            $params['path'],
            $params['domain'],
            $params['secure'],
            $params['httponly']
        );
    }

    session_destroy();
}

/**
 * Get the logged-in student's student number.
 *
 * Student accounts use their student number as their username.
 */
function currentStudentNumber()
{
    if (
        currentUserRole() !== 'student' ||
        empty($_SESSION['username'])
    ) {
        return null;
    }

    return $_SESSION['username'];
}

/**
 * Ensure the current user is a student.
 */
function requireStudent()
{
    requireRole('student');

    $studentNumber = currentStudentNumber();

    if ($studentNumber === null) {
        http_response_code(403);
        exit('Student access denied.');
    }

    return $studentNumber;
}