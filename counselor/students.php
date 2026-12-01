
<?php

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/auth.php';

requireRole('counselor');

$pageTitle = "Student Directory";
$activePage = "students";

$search = trim($_GET['search'] ?? '');
$collegeFilter = trim($_GET['college'] ?? '');
$courseFilter = trim($_GET['course'] ?? '');
$yearFilter = trim($_GET['year_level'] ?? '');

$page = max(1, (int)($_GET['page'] ?? 1));
$limit = 10;
$offset = ($page - 1) * $limit;

$where = [];
$params = [];
$types = "";

/*
|--------------------------------------------------------------------------
| SEARCH
|--------------------------------------------------------------------------
*/

if ($search !== '') {

    $where[] = "(
        sp.student_number LIKE ?
        OR sp.first_name LIKE ?
        OR sp.middle_name LIKE ?
        OR sp.last_name LIKE ?
    )";

    $searchValue = "%" . $search . "%";

    array_push(
        $params,
        $searchValue,
        $searchValue,
        $searchValue,
        $searchValue
    );

    $types .= "ssss";
}

/*
|--------------------------------------------------------------------------
| COLLEGE FILTER
|--------------------------------------------------------------------------
*/

if ($collegeFilter !== '') {

    $where[] = "sp.college = ?";
    $params[] = $collegeFilter;
    $types .= "s";
}

/*
|--------------------------------------------------------------------------
| COURSE FILTER
|--------------------------------------------------------------------------
*/

if ($courseFilter !== '') {

    $where[] = "sp.course = ?";
    $params[] = $courseFilter;
    $types .= "s";
}

/*
|--------------------------------------------------------------------------
| YEAR LEVEL FILTER
|--------------------------------------------------------------------------
*/

if ($yearFilter !== '') {

    $where[] = "sp.year_level = ?";
    $params[] = $yearFilter;
    $types .= "s";
}

$whereSQL = '';

if (!empty($where)) {
    $whereSQL = "WHERE " . implode(" AND ", $where);
}

/*
|--------------------------------------------------------------------------
| TOTAL STUDENTS
|--------------------------------------------------------------------------
*/

$totalStudents = 0;

$totalStmt = $conn->prepare("
    SELECT COUNT(*)
    FROM student_profiles sp
    INNER JOIN users u
        ON u.user_id = sp.user_id
    WHERE u.role = 'student'
");

$totalStmt->execute();
$totalStmt->bind_result($totalStudents);
$totalStmt->fetch();
$totalStmt->close();

/*
|--------------------------------------------------------------------------
| FILTERED COUNT
|--------------------------------------------------------------------------
*/

$countSQL = "
    SELECT COUNT(*)
    FROM student_profiles sp
    INNER JOIN users u
        ON u.user_id = sp.user_id
    $whereSQL
";

$countStmt = $conn->prepare($countSQL);

if (!empty($params)) {
    $countStmt->bind_param($types, ...$params);
}

$countStmt->execute();
$countStmt->bind_result($totalFiltered);
$countStmt->fetch();
$countStmt->close();

$totalFiltered = (int)$totalFiltered;

$totalPages = max(
    1,
    (int)ceil($totalFiltered / $limit)
);

if ($page > $totalPages) {
    $page = $totalPages;
    $offset = ($page - 1) * $limit;
}

/*
|--------------------------------------------------------------------------
| FETCH STUDENTS
|--------------------------------------------------------------------------
*/

$sql = "
    SELECT
        sp.user_id,
        sp.student_number,
        sp.first_name,
        sp.middle_name,
        sp.last_name,
        sp.suffix,
        sp.college,
        sp.course,
        sp.year_level,
        sp.section,
        u.account_status

    FROM student_profiles sp

    INNER JOIN users u
        ON u.user_id = sp.user_id

    $whereSQL

    ORDER BY sp.last_name ASC,
             sp.first_name ASC

    LIMIT ? OFFSET ?
";

$stmt = $conn->prepare($sql);

$finalParams = $params;
$finalTypes = $types . "ii";

$finalParams[] = $limit;
$finalParams[] = $offset;

$stmt->bind_param(
    $finalTypes,
    ...$finalParams
);

$stmt->execute();

$result = $stmt->get_result();

$students = [];

while ($row = $result->fetch_assoc()) {
    $students[] = $row;
}

$stmt->close();

/*
|--------------------------------------------------------------------------
| COLLEGE OPTIONS
|--------------------------------------------------------------------------
*/

$colleges = [];

$collegeStmt = $conn->prepare("
    SELECT DISTINCT sp.college
    FROM student_profiles sp
    INNER JOIN users u
        ON u.user_id = sp.user_id
    WHERE u.role = 'student'
      AND sp.college IS NOT NULL
      AND sp.college != ''
    ORDER BY sp.college
");

$collegeStmt->execute();
$collegeResult = $collegeStmt->get_result();

while ($row = $collegeResult->fetch_assoc()) {
    $colleges[] = $row['college'];
}

$collegeStmt->close();

/*
|--------------------------------------------------------------------------
| COURSE OPTIONS
|--------------------------------------------------------------------------
*/

$courses = [];

$courseStmt = $conn->prepare("
    SELECT DISTINCT sp.course
    FROM student_profiles sp
    INNER JOIN users u
        ON u.user_id = sp.user_id
    WHERE u.role = 'student'
      AND sp.course IS NOT NULL
      AND sp.course != ''
    ORDER BY sp.course
");

$courseStmt->execute();
$courseResult = $courseStmt->get_result();

while ($row = $courseResult->fetch_assoc()) {
    $courses[] = $row['course'];
}

$courseStmt->close();

/*
|--------------------------------------------------------------------------
| YEAR LEVEL OPTIONS
|--------------------------------------------------------------------------
*/

$yearLevels = [];

$yearStmt = $conn->prepare("
    SELECT DISTINCT sp.year_level
    FROM student_profiles sp
    INNER JOIN users u
        ON u.user_id = sp.user_id
    WHERE u.role = 'student'
      AND sp.year_level IS NOT NULL
      AND sp.year_level != ''
    ORDER BY sp.year_level
");

$yearStmt->execute();
$yearResult = $yearStmt->get_result();

while ($row = $yearResult->fetch_assoc()) {
    $yearLevels[] = $row['year_level'];
}

$yearStmt->close();

require_once "../includes/header.php";
require_once "../includes/sidebar.php";

?>

<div class="main-wrapper">

    <?php require_once "../includes/navbar.php"; ?>

    <main class="page-content">

        <!-- PAGE HEADER -->

        <div class="mb-4">

            <h1 class="page-title">
                Student Directory
            </h1>

            <p class="page-subtitle">
                Search and view student profiles for guidance and counseling services.
            </p>

        </div>

        <!-- SUMMARY CARD -->

        <div class="row g-4 mb-4">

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
                        <?= number_format($totalStudents) ?>
                    </div>

                    <small class="text-muted">
                        Student profiles
                    </small>

                </div>

            </div>

        </div>

        <!-- DIRECTORY -->

        <div class="content-card">

            <div class="content-card-header">

                <h5 class="content-card-title">
                    Student Records
                </h5>

            </div>

            <!-- FILTER FORM -->

            <form method="GET" class="mb-4">

                <div class="row g-3">

                    <!-- SEARCH -->

                    <div class="col-12 col-lg-4">

                        <label class="form-label">
                            Search Student
                        </label>

                        <input
                            type="text"
                            name="search"
                            class="form-control"
                            placeholder="Student number or name"
                            value="<?= e($search) ?>"
                        >

                    </div>

                    <!-- COLLEGE -->

                    <div class="col-12 col-md-6 col-lg-2">

                        <label class="form-label">
                            College
                        </label>

                        <select
                            name="college"
                            class="form-select"
                        >

                            <option value="">
                                All Colleges
                            </option>

                            <?php foreach ($colleges as $college): ?>

                                <option
                                    value="<?= e($college) ?>"
                                    <?= $collegeFilter === $college
                                        ? 'selected'
                                        : '' ?>
                                >

                                    <?= e($college) ?>

                                </option>

                            <?php endforeach; ?>

                        </select>

                    </div>

                    <!-- COURSE -->

                    <div class="col-12 col-md-6 col-lg-3">

                        <label class="form-label">
                            Course
                        </label>

                        <select
                            name="course"
                            class="form-select"
                        >

                            <option value="">
                                All Courses
                            </option>

                            <?php foreach ($courses as $course): ?>

                                <option
                                    value="<?= e($course) ?>"
                                    <?= $courseFilter === $course
                                        ? 'selected'
                                        : '' ?>
                                >

                                    <?= e($course) ?>

                                </option>

                            <?php endforeach; ?>

                        </select>

                    </div>

                    <!-- YEAR LEVEL -->

                    <div class="col-12 col-md-6 col-lg-2">

                        <label class="form-label">
                            Year Level
                        </label>

                        <select
                            name="year_level"
                            class="form-select"
                        >

                            <option value="">
                                All Year Levels
                            </option>

                            <?php foreach ($yearLevels as $yearLevel): ?>

                                <option
                                    value="<?= e($yearLevel) ?>"
                                    <?= $yearFilter === (string)$yearLevel
                                        ? 'selected'
                                        : '' ?>
                                >

                                    <?= e($yearLevel) ?>

                                </option>

                            <?php endforeach; ?>

                        </select>

                    </div>

                    <!-- SEARCH BUTTON -->

                    <div class="col-12 col-lg-1 d-flex align-items-end">

                        <button
                            type="submit"
                            class="btn btn-primary-green w-100"
                            title="Search"
                        >

                            <i class="bi bi-search"></i>

                        </button>

                    </div>

                </div>

                <div class="mt-3">

                    <a
                        href="students.php"
                        class="btn btn-outline-green btn-sm"
                    >

                        <i class="bi bi-arrow-counterclockwise me-1"></i>
                        Reset Filters

                    </a>

                </div>

            </form>

            <!-- RECORD COUNT -->

            <div class="text-muted small mb-3">

                Showing
                <?= count($students) ?>
                of
                <?= number_format($totalFiltered) ?>
                matching student records.

            </div>

            <!-- TABLE -->

            <div class="table-container">

                <table class="system-table">

                    <thead>

                        <tr>

                            <th>Student Number</th>
                            <th>Student Name</th>
                            <th>College</th>
                            <th>Course</th>
                            <th>Year</th>
                            <th>Section</th>
                            <th>Status</th>

                        </tr>

                    </thead>

                    <tbody>

                        <?php if (!empty($students)): ?>

                            <?php foreach ($students as $student): ?>

                                <?php

                                $fullName = trim(
                                    $student['last_name'] . ', ' .
                                    $student['first_name'] . ' ' .
                                    ($student['middle_name'] ?? '') . ' ' .
                                    ($student['suffix'] ?? '')
                                );

                                ?>

                                <tr>

                                    <td>

                                        <strong>
                                            <?= e($student['student_number']) ?>
                                        </strong>

                                    </td>

                                    <td>
                                        <?= e($fullName) ?>
                                    </td>

                                    <td>
                                        <?= e($student['college'] ?? '—') ?>
                                    </td>

                                    <td>
                                        <?= e($student['course'] ?? '—') ?>
                                    </td>

                                    <td>
                                        <?= e($student['year_level'] ?? '—') ?>
                                    </td>

                                    <td>
                                        <?= e($student['section'] ?? '—') ?>
                                    </td>

                                    <td>

                                        <?php if (
                                            strtolower(
                                                $student['account_status'] ?? ''
                                            ) === 'active'
                                        ): ?>

                                            <span class="badge bg-success">
                                                Active
                                            </span>

                                        <?php else: ?>

                                            <span class="badge bg-secondary">
                                                <?= e(
                                                    $student['account_status']
                                                    ?? 'Unknown'
                                                ) ?>
                                            </span>

                                        <?php endif; ?>

                                    </td>

                                </tr>

                            <?php endforeach; ?>

                        <?php else: ?>

                            <tr>

                                <td
                                    colspan="7"
                                    class="text-center text-muted py-5"
                                >

                                    <i class="bi bi-people fs-3 d-block mb-2"></i>

                                    No student records found.

                                </td>

                            </tr>

                        <?php endif; ?>

                    </tbody>

                </table>

            </div>

            <!-- PAGINATION -->

            <?php if ($totalPages > 1): ?>

                <nav class="mt-4">

                    <ul class="pagination justify-content-end">

                        <?php

                        $queryParams = [
                            'search' => $search,
                            'college' => $collegeFilter,
                            'course' => $courseFilter,
                            'year_level' => $yearFilter
                        ];

                        ?>

                        <li class="page-item <?= $page <= 1
                            ? 'disabled'
                            : '' ?>">

                            <a
                                class="page-link"
                                href="?<?= http_build_query(
                                    array_merge(
                                        $queryParams,
                                        ['page' => max(1, $page - 1)]
                                    )
                                ) ?>"
                            >

                                Previous

                            </a>

                        </li>

                        <?php for (
                            $pageNumber = 1;
                            $pageNumber <= $totalPages;
                            $pageNumber++
                        ): ?>

                            <li class="page-item <?= $pageNumber === $page
                                ? 'active'
                                : '' ?>">

                                <a
                                    class="page-link"
                                    href="?<?= http_build_query(
                                        array_merge(
                                            $queryParams,
                                            ['page' => $pageNumber]
                                        )
                                    ) ?>"
                                >

                                    <?= $pageNumber ?>

                                </a>

                            </li>

                        <?php endfor; ?>

                        <li class="page-item <?= $page >= $totalPages
                            ? 'disabled'
                            : '' ?>">

                            <a
                                class="page-link"
                                href="?<?= http_build_query(
                                    array_merge(
                                        $queryParams,
                                        ['page' => min(
                                            $totalPages,
                                            $page + 1
                                        )]
                                    )
                                ) ?>"
                            >

                                Next

                            </a>

                        </li>

                    </ul>

                </nav>

            <?php endif; ?>

        </div>

    </main>

    <?php require_once "../includes/footer.php"; ?>

</div>
