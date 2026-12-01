
<?php

require_once __DIR__ . '/../includes/auth.php';

requireRole('administrator');

$pageTitle = "Dashboard";
$activePage = "dashboard";

require_once "../includes/header.php";
require_once "../includes/sidebar.php";
?>

<div class="main-wrapper">

    <?php require_once "../includes/navbar.php"; ?>

    <main class="page-content">

        <!-- PAGE HEADER -->
        <div class="mb-4">

            <h1 class="page-title">
                Dashboard
            </h1>

            <p class="page-subtitle">
                Overview of the Guidance and Counseling Office activities.
            </p>

        </div>

        <!-- SUMMARY CARDS -->
        <div class="row g-4 mb-4">

            <!-- STUDENTS -->
            <div class="col-12 col-sm-6 col-xl-3">

                <div class="dashboard-card">

                    <div class="d-flex justify-content-between align-items-center mb-3">

                        <div class="dashboard-card-icon">
                            <i class="bi bi-people"></i>
                        </div>

                    </div>

                    <div class="dashboard-card-label">
                        Registered Students
                    </div>

                    <div class="dashboard-card-value">
                        0
                    </div>

                    <small class="text-muted">
                        Student profiles
                    </small>

                </div>

            </div>

            <!-- APPOINTMENTS -->
            <div class="col-12 col-sm-6 col-xl-3">

                <div class="dashboard-card">

                    <div class="d-flex justify-content-between align-items-center mb-3">

                        <div class="dashboard-card-icon">
                            <i class="bi bi-calendar-check"></i>
                        </div>

                    </div>

                    <div class="dashboard-card-label">
                        Pending Appointments
                    </div>

                    <div class="dashboard-card-value">
                        0
                    </div>

                    <small class="text-muted">
                        Awaiting approval
                    </small>

                </div>

            </div>

            <!-- CASES -->
            <div class="col-12 col-sm-6 col-xl-3">

                <div class="dashboard-card">

                    <div class="d-flex justify-content-between align-items-center mb-3">

                        <div class="dashboard-card-icon">
                            <i class="bi bi-clipboard2-pulse"></i>
                        </div>

                    </div>

                    <div class="dashboard-card-label">
                        Active Cases
                    </div>

                    <div class="dashboard-card-value">
                        0
                    </div>

                    <small class="text-muted">
                        Ongoing monitoring
                    </small>

                </div>

            </div>

            <!-- FOLLOWUPS -->
            <div class="col-12 col-sm-6 col-xl-3">

                <div class="dashboard-card">

                    <div class="d-flex justify-content-between align-items-center mb-3">

                        <div class="dashboard-card-icon">
                            <i class="bi bi-arrow-repeat"></i>
                        </div>

                    </div>

                    <div class="dashboard-card-label">
                        Scheduled Follow-ups
                    </div>

                    <div class="dashboard-card-value">
                        0
                    </div>

                    <small class="text-muted">
                        Follow-up activities
                    </small>

                </div>

            </div>

        </div>

        <!-- MAIN CONTENT -->
        <div class="row g-4">

            <!-- RECENT APPOINTMENTS -->
            <div class="col-12 col-xl-8">

                <div class="content-card">

                    <div class="content-card-header">

                        <h5 class="content-card-title">
                            Recent Appointments
                        </h5>

                        <a href="appointments.php"
                           class="btn btn-outline-green btn-sm">

                            View All

                        </a>

                    </div>

                    <div class="table-container">

                        <table class="system-table">

                            <thead>

                                <tr>
                                    <th>Student</th>
                                    <th>Date</th>
                                    <th>Time</th>
                                    <th>Status</th>
                                </tr>

                            </thead>

                            <tbody>

                                <tr>

                                    <td colspan="4"
                                        class="text-center text-muted py-5">

                                        <i class="bi bi-calendar2-x fs-3 d-block mb-2"></i>

                                        No appointments available.

                                    </td>

                                </tr>

                            </tbody>

                        </table>

                    </div>

                </div>

            </div>

            <!-- QUICK ACTIONS -->
            <div class="col-12 col-xl-4">

                <div class="content-card">

                    <div class="content-card-header">

                        <h5 class="content-card-title">
                            Quick Actions
                        </h5>

                    </div>

                    <div class="d-grid gap-3">

                        <a href="students.php"
                           class="btn btn-primary-green">

                            <i class="bi bi-person-plus me-2"></i>
                            Manage Student Profiles

                        </a>

                        <a href="appointments.php"
                           class="btn btn-outline-green">

                            <i class="bi bi-calendar-plus me-2"></i>
                            Manage Appointments

                        </a>

                        <a href="cases.php"
                           class="btn btn-outline-green">

                            <i class="bi bi-clipboard2-plus me-2"></i>
                            Manage Cases

                        </a>

                        <a href="reports.php"
                           class="btn btn-outline-green">

                            <i class="bi bi-file-earmark-bar-graph me-2"></i>
                            View Reports

                        </a>

                    </div>

                </div>

            </div>

        </div>

        <!-- RECENT ACTIVITY -->
        <div class="content-card mt-4">

            <div class="content-card-header">

                <h5 class="content-card-title">
                    Recent System Activity
                </h5>

            </div>

            <div class="table-container">

                <table class="system-table">

                    <thead>

                        <tr>
                            <th>User</th>
                            <th>Activity</th>
                            <th>Module</th>
                            <th>Date</th>
                        </tr>

                    </thead>

                    <tbody>

                        <tr>

                            <td colspan="4"
                                class="text-center text-muted py-5">

                                <i class="bi bi-clock-history fs-3 d-block mb-2"></i>

                                No recent activities.

                            </td>

                        </tr>

                    </tbody>

                </table>

            </div>

        </div>

    </main>

    <?php require_once "../includes/footer.php"; ?>

</div>
