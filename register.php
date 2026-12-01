<?php

require_once __DIR__ . '/config/database.php';
require_once __DIR__ . '/includes/auth.php';

if (session_status() !== PHP_SESSION_ACTIVE) {
    session_start();
}

/*
|--------------------------------------------------------------------------
| STUDENT SELF-REGISTRATION
|--------------------------------------------------------------------------
| Student must exist in the imported masterlist.
| Accounts are created immediately.
| No administrator approval is required.
|--------------------------------------------------------------------------
*/

if (!function_exists('registration_escape')) {
    function registration_escape($value): string {
        return htmlspecialchars(
            (string)$value,
            ENT_QUOTES,
            'UTF-8'
        );
    }
}

$error = '';
$success = '';
$step = 'lookup';
$student = null;

if (empty($_SESSION['registration_csrf'])) {
    $_SESSION['registration_csrf'] =
        bin2hex(random_bytes(32));
}

$csrfToken = $_SESSION['registration_csrf'];

/*
|--------------------------------------------------------------------------
| STEP 1: VERIFY STUDENT NUMBER
|--------------------------------------------------------------------------
*/

if (
    $_SERVER['REQUEST_METHOD'] === 'POST' &&
    ($_POST['action'] ?? '') === 'lookup'
) {

    if (
        !isset($_POST['csrf_token']) ||
        !hash_equals(
            $_SESSION['registration_csrf'],
            $_POST['csrf_token']
        )
    ) {

        $error =
            "Invalid request. Please refresh the page.";

    } else {

        $studentNumber = trim(
            $_POST['student_number'] ?? ''
        );

        if (
            $studentNumber === '' ||
            !preg_match(
                '/^[A-Za-z0-9\-]{1,50}$/',
                $studentNumber
            )
        ) {

            $error =
                "Please enter a valid student number.";

        } else {

            /*
             * Lookup masterlist.
             */
            $stmt = $conn->prepare("
                SELECT
                    masterlist_id,
                    student_number,
                    first_name,
                    middle_name,
                    last_name,
                    suffix,
                    college,
                    course,
                    year_level,
                    section,
                    registration_status,
                    is_active

                FROM student_masterlist

                WHERE student_number = ?

                LIMIT 1
            ");

            $stmt->bind_param(
                "s",
                $studentNumber
            );

            $stmt->execute();

            $student = $stmt
                ->get_result()
                ->fetch_assoc();

            $stmt->close();

            /*
             * Generic response for invalid,
             * inactive or already claimed records.
             */
            if (
                !$student ||
                (int)$student['is_active'] !== 1 ||
                $student['registration_status']
                    !== 'unregistered' ||
                !empty($student['registered_user_id'])
            ) {

                $error =
                    "This student record cannot be used for registration. Please contact the Guidance Office if you need assistance.";

                $student = null;

            } else {

                /*
                 * Store server-side verification.
                 */
                $_SESSION[
                    'verified_masterlist_id'
                ] = (int)$student['masterlist_id'];

                $_SESSION[
                    'verified_student_number'
                ] = $student['student_number'];

                $_SESSION[
                    'registration_verified_at'
                ] = time();

                $_SESSION[
                    'registration_nonce'
                ] = bin2hex(random_bytes(32));

                $step = 'register';
            }
        }
    }
}

/*
|--------------------------------------------------------------------------
| STEP 2: CREATE ACCOUNT
|--------------------------------------------------------------------------
*/

if (
    $_SERVER['REQUEST_METHOD'] === 'POST' &&
    ($_POST['action'] ?? '') === 'register'
) {

    if (
        !isset($_POST['csrf_token']) ||
        !hash_equals(
            $_SESSION['registration_csrf'],
            $_POST['csrf_token']
        )
    ) {

        $error =
            "Invalid request. Please refresh the page.";

    } elseif (
        empty($_SESSION['verified_masterlist_id']) ||
        empty($_SESSION['registration_nonce']) ||
        empty($_SESSION['registration_verified_at'])
    ) {

        $error =
            "Verification session expired. Please start again.";

    } elseif (
        time() -
        (int)$_SESSION[
            'registration_verified_at'
        ] > 900
    ) {

        unset(
            $_SESSION['verified_masterlist_id'],
            $_SESSION['verified_student_number'],
            $_SESSION['registration_verified_at'],
            $_SESSION['registration_nonce']
        );

        $error =
            "Verification session expired. Please start again.";

    } else {

        $masterlistId = (int)$_SESSION[
            'verified_masterlist_id'
        ];

        $verifiedNumber = $_SESSION[
            'verified_student_number'
        ];

        $email = trim(
            $_POST['email'] ?? ''
        );

        $pin = $_POST['pin'] ?? '';
        $confirmPin = $_POST['confirm_pin'] ?? '';

        if (
            !filter_var(
                $email,
                FILTER_VALIDATE_EMAIL
            )
        ) {

            $error =
                "Please enter a valid email address.";

        } elseif (
            !preg_match(
                '/^[0-9]{4}$/',
                $pin
            )
        ) {

            $error =
                "PIN must contain exactly four digits.";

        } elseif (
            !hash_equals(
                $pin,
                $confirmPin
            )
        ) {

            $error =
                "PIN confirmation does not match.";

        } else {

            try {

                $conn->begin_transaction();

                /*
                 * LOCK masterlist row.
                 * This prevents simultaneous registration
                 * from claiming the same student record.
                 */
                $lockStmt = $conn->prepare("
                    SELECT
                        masterlist_id,
                        student_number,
                        first_name,
                        middle_name,
                        last_name,
                        suffix,
                        college,
                        course,
                        year_level,
                        section,
                        registration_status,
                        registered_user_id,
                        is_active

                    FROM student_masterlist

                    WHERE masterlist_id = ?

                    FOR UPDATE
                ");

                $lockStmt->bind_param(
                    "i",
                    $masterlistId
                );

                $lockStmt->execute();

                $lockedStudent = $lockStmt
                    ->get_result()
                    ->fetch_assoc();

                $lockStmt->close();

                /*
                 * Revalidate everything.
                 */
                if (
                    !$lockedStudent ||
                    (int)$lockedStudent['is_active'] !== 1 ||
                    $lockedStudent[
                        'registration_status'
                    ] !== 'unregistered' ||
                    !empty(
                        $lockedStudent[
                            'registered_user_id'
                        ]
                    ) ||
                    !hash_equals(
                        $verifiedNumber,
                        $lockedStudent[
                            'student_number'
                        ]
                    )
                ) {

                    throw new Exception(
                        "This student record is no longer available."
                    );
                }

                /*
                 * Check whether student number
                 * already exists in users.
                 */
                $userCheck = $conn->prepare("
                    SELECT user_id

                    FROM users

                    WHERE username = ?

                    LIMIT 1
                ");

                $userCheck->bind_param(
                    "s",
                    $verifiedNumber
                );

                $userCheck->execute();

                $existingUser = $userCheck
                    ->get_result()
                    ->fetch_assoc();

                $userCheck->close();

                if ($existingUser) {

                    throw new Exception(
                        "An account already exists for this student number."
                    );
                }

                /*
                 * Check email duplication.
                 */
                $emailCheck = $conn->prepare("
                    SELECT user_id

                    FROM users

                    WHERE email = ?

                    LIMIT 1
                ");

                $emailCheck->bind_param(
                    "s",
                    $email
                );

                $emailCheck->execute();

                $existingEmail = $emailCheck
                    ->get_result()
                    ->fetch_assoc();

                $emailCheck->close();

                if ($existingEmail) {

                    throw new Exception(
                        "This email address is already being used."
                    );
                }

                /*
                 * Check duplicate student profile.
                 */
                $profileCheck = $conn->prepare("
                    SELECT user_id

                    FROM student_profiles

                    WHERE student_number = ?

                    LIMIT 1
                ");

                $profileCheck->bind_param(
                    "s",
                    $verifiedNumber
                );

                $profileCheck->execute();

                $existingProfile = $profileCheck
                    ->get_result()
                    ->fetch_assoc();

                $profileCheck->close();

                if ($existingProfile) {

                    throw new Exception(
                        "A student profile already exists for this student number."
                    );
                }

                /*
                 * Hash the 4-digit PIN.
                 */
                $pinHash = password_hash(
                    $pin,
                    PASSWORD_DEFAULT
                );

                if (!$pinHash) {
                    throw new Exception(
                        "Unable to secure PIN."
                    );
                }

                /*
                 * CREATE USERS ACCOUNT
                 */
                $username =
                    $lockedStudent['student_number'];

                $role = 'student';
                $accountStatus = 'active';

                $userInsert = $conn->prepare("
                    INSERT INTO users (
                        username,
                        email,
                        password,
                        role,
                        account_status
                    )
                    VALUES (?, ?, ?, ?, ?)
                ");

                $userInsert->bind_param(
                    "sssss",
                    $username,
                    $email,
                    $pinHash,
                    $role,
                    $accountStatus
                );

                $userInsert->execute();

                $userId =
                    $userInsert->insert_id;

                $userInsert->close();

                /*
                 * CREATE STUDENT PROFILE
                 */
                $studentNumber =
                    $lockedStudent[
                        'student_number'
                    ];

                $firstName =
                    $lockedStudent[
                        'first_name'
                    ];

                $middleName =
                    $lockedStudent[
                        'middle_name'
                    ];

                $lastName =
                    $lockedStudent[
                        'last_name'
                    ];

                $college =
                    $lockedStudent[
                        'college'
                    ];

                $course =
                    $lockedStudent[
                        'course'
                    ];

                $yearLevel =
                    $lockedStudent[
                        'year_level'
                    ];

                $section =
                    $lockedStudent[
                        'section'
                    ];

                /*
                 * This assumes the student_profiles
                 * schema from our database foundation.
                 */
                $profileInsert = $conn->prepare("
                    INSERT INTO student_profiles (
                        user_id,
                        student_number,
                        first_name,
                        middle_name,
                        last_name,
                        college,
                        course,
                        year_level,
                        section
                    )
                    VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)
                ");

                $profileInsert->bind_param(
                    "issssssss",
                    $userId,
                    $studentNumber,
                    $firstName,
                    $middleName,
                    $lastName,
                    $college,
                    $course,
                    $yearLevel,
                    $section
                );

                $profileInsert->execute();
                $profileInsert->close();

                /*
                 * MARK MASTERLIST AS REGISTERED.
                 */
                $masterlistUpdate = $conn->prepare("
                    UPDATE student_masterlist

                    SET
                        registration_status = 'registered',
                        registered_user_id = ?

                    WHERE masterlist_id = ?
                    AND registration_status = 'unregistered'
                    AND is_active = 1
                ");

                $masterlistUpdate->bind_param(
                    "ii",
                    $userId,
                    $masterlistId
                );

                $masterlistUpdate->execute();

                if (
                    $masterlistUpdate->affected_rows
                    !== 1
                ) {

                    $masterlistUpdate->close();

                    throw new Exception(
                        "Masterlist registration update failed."
                    );
                }

                $masterlistUpdate->close();

                /*
                 * LOG ACCOUNT CREATION.
                 */
                $ipAddress =
                    $_SERVER['REMOTE_ADDR']
                    ?? 'unknown';

                $logStmt = $conn->prepare("
                    INSERT INTO activity_logs (
                        user_id,
                        action,
                        module,
                        description,
                        ip_address
                    )
                    VALUES (
                        ?,
                        'CREATE',
                        'Student Registration',
                        'Student account created through masterlist registration',
                        ?
                    )
                ");

                $logStmt->bind_param(
                    "is",
                    $userId,
                    $ipAddress
                );

                $logStmt->execute();
                $logStmt->close();

                /*
                 * COMMIT EVERYTHING.
                 */
                $conn->commit();

                /*
                 * Clear verification session.
                 */
                unset(
                    $_SESSION[
                        'verified_masterlist_id'
                    ],
                    $_SESSION[
                        'verified_student_number'
                    ],
                    $_SESSION[
                        'registration_verified_at'
                    ],
                    $_SESSION[
                        'registration_nonce'
                    ]
                );

                /*
                 * Regenerate CSRF token.
                 */
                $_SESSION[
                    'registration_csrf'
                ] = bin2hex(random_bytes(32));

                $csrfToken = $_SESSION[
                    'registration_csrf'
                ];

                $success =
                    "Your student account has been successfully created. You may now log in using your student number and PIN.";

                $step = 'success';

            } catch (Throwable $e) {

                try {
                    $conn->rollback();
                } catch (Throwable $rollbackError) {
                }

                error_log(
                    "Student account creation error: " .
                    $e->getMessage()
                );

                $error =
                    $e->getMessage() ===
                    "This student record is no longer available."
                    ? $e->getMessage()
                    : (
                        $e->getMessage() ===
                        "An account already exists for this student number."
                        ? $e->getMessage()
                        : (
                            $e->getMessage() ===
                            "This email address is already being used."
                            ? $e->getMessage()
                            : (
                                $e->getMessage() ===
                                "A student profile already exists for this student number."
                                ? $e->getMessage()
                                : "Registration failed. Please try again or contact the Guidance Office."
                            )
                        )
                    );

                /*
                 * Restore register form if verification
                 * session remains valid.
                 */
                if (
                    !empty(
                        $_SESSION[
                            'verified_masterlist_id'
                        ]
                    ) &&
                    time() -
                    (int)$_SESSION[
                        'registration_verified_at'
                    ] <= 900
                ) {

                    $step = 'register';

                    $restoreStmt = $conn->prepare("
                        SELECT
                            student_number,
                            first_name,
                            middle_name,
                            last_name

                        FROM student_masterlist

                        WHERE masterlist_id = ?
                    ");

                    $restoreStmt->bind_param(
                        "i",
                        $masterlistId
                    );

                    $restoreStmt->execute();

                    $student = $restoreStmt
                        ->get_result()
                        ->fetch_assoc();

                    $restoreStmt->close();
                }
            }
        }
    }
}

/*
|--------------------------------------------------------------------------
| PAGE
|--------------------------------------------------------------------------
*/

?>

<!DOCTYPE html>
<html lang="en">

<head>

    <meta charset="UTF-8">

    <meta name="viewport"
          content="width=device-width, initial-scale=1.0">

    <title>
        Student Registration | PLMUN Guidance
    </title>

    <link rel="stylesheet"
          href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css">

    <link rel="stylesheet"
          href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css">

    <style>

        :root {
            --primary-green: #087A45;
            --dark-green: #14532D;
            --light-green: #E8F5EE;
        }

        body {
            background: #f4f6f8;
            min-height: 100vh;
            display: flex;
            align-items: center;
            justify-content: center;
            padding: 20px;
            font-family: Arial, sans-serif;
        }

        .registration-container {
            width: 100%;
            max-width: 480px;
        }

        .registration-card {
            background: #ffffff;
            border: 1px solid #e5e7eb;
            border-radius: 18px;
            overflow: hidden;
            box-shadow: 0 10px 35px rgba(0,0,0,.08);
        }

        .registration-header {
            background: var(--primary-green);
            color: #ffffff;
            text-align: center;
            padding: 30px 25px;
        }

        .registration-header img {
            width: 95px;
            height: 95px;
            object-fit: contain;
            margin-bottom: 12px;
        }

        .registration-header h2 {
            font-size: 23px;
            font-weight: 700;
            margin-bottom: 5px;
        }

        .registration-body {
            padding: 30px;
        }

        .form-label {
            font-weight: 600;
            color: #374151;
        }

        .form-control {
            min-height: 46px;
            border-radius: 10px;
        }

        .btn-registration {
            background: var(--primary-green);
            color: white;
            border: none;
            border-radius: 10px;
            width: 100%;
            min-height: 48px;
            font-weight: 600;
        }

        .btn-registration:hover {
            background: var(--dark-green);
            color: white;
        }

        .student-details {
            background: var(--light-green);
            border: 1px solid #cce5d5;
            border-radius: 12px;
            padding: 15px;
            margin-bottom: 20px;
        }

        .registration-footer {
            text-align: center;
            padding: 0 20px 25px;
            color: #6b7280;
            font-size: 13px;
        }

        .registration-footer a {
            color: var(--primary-green);
            text-decoration: none;
            font-weight: 600;
        }

    </style>

</head>

<body>

<div class="registration-container">

    <div class="registration-card">

        <div class="registration-header">

            <img src="assets/img/plmun-logo.png"
                 alt="PLMUN Logo">

            <h2>PLMUN GUIDANCE</h2>

            <p class="mb-0">
                Student Account Registration
            </p>

        </div>

        <div class="registration-body">

            <?php if ($success): ?>

                <div class="alert alert-success">

                    <i class="bi bi-check-circle-fill me-2"></i>

                    <?= registration_escape($success) ?>

                </div>

                <a href="index.php"
                   class="btn btn-registration">

                    Proceed to Login

                </a>

            <?php else: ?>

                <?php if ($error): ?>

                    <div class="alert alert-danger">

                        <?= registration_escape($error) ?>

                    </div>

                <?php endif; ?>

                <?php if ($step === 'lookup'): ?>

                    <h5 class="text-center mb-2">
                        Verify Your Student Record
                    </h5>

                    <p class="text-muted text-center mb-4">

                        Enter your student number
                        to verify your eligibility
                        for registration.

                    </p>

                    <form method="POST">

                        <input type="hidden"
                               name="action"
                               value="lookup">

                        <input type="hidden"
                               name="csrf_token"
                               value="<?= registration_escape($csrfToken) ?>">

                        <div class="mb-4">

                            <label class="form-label">

                                Student Number

                            </label>

                            <input type="text"
                                   name="student_number"
                                   class="form-control"
                                   maxlength="50"
                                   autocomplete="off"
                                   required>

                        </div>

                        <button type="submit"
                                class="btn-registration">

                            <i class="bi bi-search me-2"></i>

                            Verify Student Record

                        </button>

                    </form>

                <?php elseif (
                    $step === 'register' &&
                    $student
                ): ?>

                    <h5 class="text-center mb-2">

                        Complete Your Registration

                    </h5>

                    <p class="text-muted text-center mb-4">

                        Your student record has been
                        verified. Set up your account.

                    </p>

                    <div class="student-details">

                        <div>
                            <strong>Student Number:</strong>
                            <?= registration_escape(
                                $student['student_number']
                            ) ?>
                        </div>

                        <div>
                            <strong>Name:</strong>
                            <?= registration_escape(
                                $student['first_name']
                            ) ?>
                            <?= registration_escape(
                                $student['middle_name'] ?? ''
                            ) ?>
                            <?= registration_escape(
                                $student['last_name']
                            ) ?>
                        </div>

                    </div>

                    <form method="POST">

                        <input type="hidden"
                               name="action"
                               value="register">

                        <input type="hidden"
                               name="csrf_token"
                               value="<?= registration_escape($csrfToken) ?>">

                        <div class="mb-3">

                            <label class="form-label">

                                Email Address

                            </label>

                            <input type="email"
                                   name="email"
                                   class="form-control"
                                   maxlength="150"
                                   required>

                        </div>

                        <div class="mb-3">

                            <label class="form-label">

                                Create 4-digit PIN

                            </label>

                            <input type="password"
                                   name="pin"
                                   class="form-control"
                                   inputmode="numeric"
                                   autocomplete="new-password"
                                   pattern="[0-9]{4}"
                                   maxlength="4"
                                   minlength="4"
                                   required>

                        </div>

                        <div class="mb-4">

                            <label class="form-label">

                                Confirm 4-digit PIN

                            </label>

                            <input type="password"
                                   name="confirm_pin"
                                   class="form-control"
                                   inputmode="numeric"
                                   autocomplete="new-password"
                                   pattern="[0-9]{4}"
                                   maxlength="4"
                                   minlength="4"
                                   required>

                        </div>

                        <button type="submit"
                                class="btn-registration">

                            <i class="bi bi-person-plus me-2"></i>

                            Create My Account

                        </button>

                    </form>

                <?php endif; ?>

            <?php endif; ?>

        </div>

        <div class="registration-footer">

            <p class="mb-2">

                Student registration is restricted
                to records imported by the administrator.

            </p>

            <a href="index.php">

                <i class="bi bi-arrow-left me-1"></i>
                Back to Login

            </a>

        </div>

    </div>

</div>

</body>

</html>