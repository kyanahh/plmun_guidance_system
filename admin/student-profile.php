
<?php

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/auth.php';

requireRole('administrator');

$pageTitle = "Student Profile";
$activePage = "students";

$userId = filter_input(INPUT_GET, 'id', FILTER_VALIDATE_INT);

if (!$userId || $userId <= 0) {
    header("Location: students.php");
    exit;
}

/*
|--------------------------------------------------------------------------
| FETCH STUDENT PROFILE
|--------------------------------------------------------------------------
*/

$stmt = $conn->prepare("
    SELECT
        u.user_id,
        u.username,
        u.email,
        u.role,
        u.account_status,
        u.created_at,

        sp.student_number,
        sp.first_name,
        sp.middle_name,
        sp.last_name,
        sp.suffix,
        sp.college,
        sp.course,
        sp.year_level,
        sp.section

    FROM users u

    INNER JOIN student_profiles sp
        ON sp.user_id = u.user_id

    WHERE u.user_id = ?
      AND u.role = 'student'

    LIMIT 1
");

$stmt->bind_param("i", $userId);
$stmt->execute();

$result = $stmt->get_result();
$student = $result->fetch_assoc();

$stmt->close();

if (!$student) {
    header("Location: students.php");
    exit;
}

/*
|--------------------------------------------------------------------------
| STUDENT NAME
|--------------------------------------------------------------------------
*/

$fullName = trim(
    $student['first_name'] . ' ' .
    ($student['middle_name'] ?? '') . ' ' .
    $student['last_name'] . ' ' .
    ($student['suffix'] ?? '')
);

require_once "../includes/header.php";
require_once "../includes/sidebar.php";

?>

<div class="main-wrapper">

    <?php require_once "../includes/navbar.php"; ?>

    <main class="page-content">

        <!-- PAGE HEADER -->

        <div class="mb-4">

            <div class="d-flex flex-wrap justify-content-between align-items-center gap-3">

                <div>

                    <h1 class="page-title">
                        Student Profile
                    </h1>

                    <p class="page-subtitle">
                        View registered student information and academic details.
                    </p>

                </div>

                <a
                    href="students.php"
                    class="btn btn-outline-green"
                >

                    <i class="bi bi-arrow-left me-2"></i>
                    Back to Student Directory

                </a>

            </div>

        </div>

        <!-- PROFILE SUMMARY -->

        <div class="content-card mb-4">

            <div class="row g-4 align-items-center">

                <div class="col-12 col-md-auto">

                    <div
                        class="rounded-circle bg-success-subtle text-success d-flex align-items-center justify-content-center"
                        style="width: 100px; height: 100px;"
                    >

                        <i class="bi bi-person-fill fs-1"></i>

                    </div>

                </div>

                <div class="col">

                    <h3 class="mb-2">

                        <?= e($fullName) ?>

                    </h3>

                    <p class="text-muted mb-2">

                        <i class="bi bi-person-badge me-2"></i>

                        <?= e($student['student_number']) ?>

                    </p>

                    <p class="text-muted mb-2">

                        <i class="bi bi-mortarboard me-2"></i>

                        <?= e($student['course'] ?? 'Course not specified') ?>

                    </p>

                    <p class="text-muted mb-0">

                        <i class="bi bi-building me-2"></i>

                        <?= e($student['college'] ?? 'College not specified') ?>

                    </p>

                </div>

                <div class="col-12 col-md-auto">

                    <?php if (
                        strtolower($student['account_status'] ?? '')
                        === 'active'
                    ): ?>

                        <span class="badge bg-success fs-6">
                            Active Account
                        </span>

                    <?php else: ?>

                        <span class="badge bg-secondary fs-6">

                            <?= e($student['account_status'] ?? 'Unknown') ?>

                        </span>

                    <?php endif; ?>

                </div>

            </div>

        </div>

        <!-- STUDENT INFORMATION -->

        <div class="row g-4">

            <!-- PERSONAL INFORMATION -->

            <div class="col-12 col-xl-6">

                <div class="content-card h-100">

                    <div class="content-card-header">

                        <h5 class="content-card-title">

                            <i class="bi bi-person me-2"></i>
                            Student Information

                        </h5>

                    </div>

                    <div class="table-container">

                        <table class="system-table">

                            <tbody>

                                <tr>

                                    <th style="width: 40%;">
                                        Student Number
                                    </th>

                                    <td>
                                        <?= e($student['student_number']) ?>
                                    </td>

                                </tr>

                                <tr>

                                    <th>
                                        First Name
                                    </th>

                                    <td>
                                        <?= e($student['first_name']) ?>
                                    </td>

                                </tr>

                                <tr>

                                    <th>
                                        Middle Name
                                    </th>

                                    <td>
                                        <?= e(
                                            $student['middle_name']
                                            ?: '—'
                                        ) ?>
                                    </td>

                                </tr>

                                <tr>

                                    <th>
                                        Last Name
                                    </th>

                                    <td>
                                        <?= e($student['last_name']) ?>
                                    </td>

                                </tr>

                                <tr>

                                    <th>
                                        Suffix
                                    </th>

                                    <td>
                                        <?= e(
                                            $student['suffix']
                                            ?: '—'
                                        ) ?>
                                    </td>

                                </tr>

                                <tr>

                                    <th>
                                        Email Address
                                    </th>

                                    <td>
                                        <?= e(
                                            $student['email']
                                            ?: '—'
                                        ) ?>
                                    </td>

                                </tr>

                            </tbody>

                        </table>

                    </div>

                </div>

            </div>

            <!-- ACADEMIC INFORMATION -->

            <div class="col-12 col-xl-6">

                <div class="content-card h-100">

                    <div class="content-card-header">

                        <h5 class="content-card-title">

                            <i class="bi bi-mortarboard me-2"></i>
                            Academic Information

                        </h5>

                    </div>

                    <div class="table-container">

                        <table class="system-table">

                            <tbody>

                                <tr>

                                    <th style="width: 40%;">
                                        College
                                    </th>

                                    <td>
                                        <?= e(
                                            $student['college']
                                            ?: '—'
                                        ) ?>
                                    </td>

                                </tr>

                                <tr>

                                    <th>
                                        Course
                                    </th>

                                    <td>
                                        <?= e(
                                            $student['course']
                                            ?: '—'
                                        ) ?>
                                    </td>

                                </tr>

                                <tr>

                                    <th>
                                        Year Level
                                    </th>

                                    <td>
                                        <?= e(
                                            $student['year_level']
                                            ?: '—'
                                        ) ?>
                                    </td>

                                </tr>

                                <tr>

                                    <th>
                                        Section
                                    </th>

                                    <td>
                                        <?= e(
                                            $student['section']
                                            ?: '—'
                                        ) ?>
                                    </td>

                                </tr>

                                <tr>

                                    <th>
                                        Account Status
                                    </th>

                                    <td>

                                        <?= e(
                                            $student['account_status']
                                            ?? 'Unknown'
                                        ) ?>

                                    </td>

                                </tr>

                                <tr>

                                    <th>
                                        Registered
                                    </th>

                                    <td>

                                        <?= !empty($student['created_at'])
                                            ? e(
                                                date(
                                                    'M d, Y',
                                                    strtotime(
                                                        $student['created_at']
                                                    )
                                                )
                                            )
                                            : '—' ?>

                                    </td>

                                </tr>

                            </tbody>

                        </table>

                    </div>

                </div>

            </div>

        </div>

    </main>

    <?php require_once "../includes/footer.php"; ?>

</div>
