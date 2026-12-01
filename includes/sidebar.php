<?php
$activePage = $activePage ?? 'dashboard';
$userRole = strtolower($_SESSION['role'] ?? 'administrator');

$menuItems = [];

if ($userRole === 'administrator') {

    $menuItems = [
        'main' => [
            ['dashboard', 'dashboard.php', 'bi-grid-1x2', 'Dashboard'],
            ['students', 'students.php', 'bi-people', 'Student Profiles'],
            ['appointments', 'appointments.php', 'bi-calendar-check', 'Appointments'],
            ['counseling_records', 'counseling_records.php', 'bi-journal-medical', 'Counseling Records'],
            ['cases', 'cases.php', 'bi-clipboard2-pulse', 'Case Monitoring'],
            ['followups', 'followups.php', 'bi-arrow-repeat', 'Follow-ups'],
        ],

        'management' => [
            ['users', 'users.php', 'bi-person-gear', 'User Management'],
            ['notifications', 'notifications.php', 'bi-bell', 'Notifications'],
            ['reports', 'reports.php', 'bi-bar-chart', 'Analytics & Reports'],
            ['settings', 'settings.php', 'bi-gear', 'Settings'],
            ['student_masterlist', 'student-masterlist-import.php', 'bi-file-earmark-spreadsheet', 'Student Masterlist'],
        ]
    ];

} elseif ($userRole === 'counselor') {

    $menuItems = [
        'main' => [
            ['dashboard', 'dashboard.php', 'bi-grid-1x2', 'Dashboard'],
            ['students', 'students.php', 'bi-people', 'Student Directory'],
            ['appointments', 'appointments.php', 'bi-calendar-check', 'Appointments'],
            ['counseling_records', 'counseling_records.php', 'bi-journal-medical', 'Counseling Records'],
            ['cases', 'cases.php', 'bi-clipboard2-pulse', 'Case Monitoring'],
            ['followups', 'followups.php', 'bi-arrow-repeat', 'Follow-ups'],
            ['notifications', 'notifications.php', 'bi-bell', 'Notifications'],
        ]
    ];

} elseif ($userRole === 'student') {

    $menuItems = [
        'main' => [
            ['dashboard', 'dashboard.php', 'bi-grid-1x2', 'Dashboard'],
            ['appointments', 'appointments.php', 'bi-calendar-check', 'Appointments'],
            ['counseling_history', 'counseling_history.php', 'bi-clock', 'Counseling History'],
            ['guidance_resources', 'guidance_resources.php', 'bi-book', 'Guidance Resources'],
            ['notifications', 'notifications.php', 'bi-bell', 'Notifications'],
            ['feedback', 'feedback.php', 'bi-pen', 'Feedback'],
            ['profile', 'profile.php', 'bi-person', 'Profile'],
            
        ]
    ];

}
?>

<div class="sidebar-overlay" id="sidebarOverlay"></div>

<aside class="sidebar" id="sidebar">

    <!-- SIDEBAR BRAND -->
    <div class="sidebar-brand">

        <div class="sidebar-logo-wrapper">
            <img src="../assets/img/plmun-logo.png"
                 alt="PLMUN Official Seal"
                 class="sidebar-logo">
        </div>

        <h5>PLMUN GUIDANCE</h5>

        <p>
            Guidance and Counseling<br>
            Management System
        </p>

    </div>

    <!-- SIDEBAR MENU -->
    <div class="sidebar-menu">

        <div class="sidebar-section-label">
            Main Menu
        </div>

        <?php foreach ($menuItems['main'] ?? [] as $item): ?>

            <a href="<?= htmlspecialchars($item[1]) ?>"
               class="sidebar-link <?= $activePage === $item[0] ? 'active' : '' ?>">

                <i class="bi <?= htmlspecialchars($item[2]) ?>"></i>

                <span><?= htmlspecialchars($item[3]) ?></span>

            </a>

        <?php endforeach; ?>


        <?php if (!empty($menuItems['management'])): ?>

            <div class="sidebar-section-label">
                Management
            </div>

            <?php foreach ($menuItems['management'] as $item): ?>

                <a href="<?= htmlspecialchars($item[1]) ?>"
                   class="sidebar-link <?= $activePage === $item[0] ? 'active' : '' ?>">

                    <i class="bi <?= htmlspecialchars($item[2]) ?>"></i>

                    <span><?= htmlspecialchars($item[3]) ?></span>

                </a>

            <?php endforeach; ?>

        <?php endif; ?>

    </div>

    <!-- SIDEBAR FOOTER -->
    <div class="sidebar-footer">

        PLMUN Guidance System<br>
        Student Support Services

    </div>

</aside>