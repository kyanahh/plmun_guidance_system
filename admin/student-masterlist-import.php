<?php

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/auth.php';

$activePage = 'student_masterlist';

requireRole('administrator');

$success = '';
$error = '';
$importSummary = null;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    if (!validateCSRFToken($_POST['csrf_token'] ?? '')) {
        $error = "Invalid request. Please refresh the page.";
    } elseif (
        !isset($_FILES['masterlist']) ||
        $_FILES['masterlist']['error'] !== UPLOAD_ERR_OK
    ) {
        $error = "Please select a valid CSV file.";
    } else {

        $file = $_FILES['masterlist'];

        if ($file['size'] > 5 * 1024 * 1024) {
            $error = "File exceeds the 5 MB limit.";
        } else {

            $extension = strtolower(
                pathinfo(
                    $file['name'],
                    PATHINFO_EXTENSION
                )
            );

            if ($extension !== 'csv') {
                $error = "Only CSV files are allowed.";
            } else {

                $handle = fopen(
                    $file['tmp_name'],
                    'r'
                );

                if (!$handle) {
                    $error = "Unable to read the uploaded file.";
                } else {

                    $headers = fgetcsv($handle);

                    $expectedHeaders = [
                        'student_number',
                        'first_name',
                        'middle_name',
                        'last_name',
                        'suffix',
                        'college',
                        'course',
                        'year_level',
                        'section'
                    ];

                    if ($headers !== $expectedHeaders) {

                        $error =
                            "Invalid CSV header format. " .
                            "Please use the required template.";

                        fclose($handle);

                    } else {

                        $batchName =
                            'IMPORT-' .
                            date('Ymd-His') .
                            '-' .
                            bin2hex(random_bytes(3));

                        $totalRows = 0;
                        $insertedRows = 0;
                        $updatedRows = 0;
                        $skippedRows = 0;
                        $failedRows = 0;

                        $rowErrors = [];

                        try {

                            $conn->begin_transaction();

                            $insertStmt = $conn->prepare("
                                INSERT INTO student_masterlist (
                                    student_number,
                                    first_name,
                                    middle_name,
                                    last_name,
                                    suffix,
                                    college,
                                    course,
                                    year_level,
                                    section,
                                    import_batch,
                                    registration_status,
                                    is_active
                                )
                                VALUES (
                                    ?, ?, ?, ?, ?, ?, ?, ?, ?, ?,
                                    'unregistered',
                                    1
                                )
                                ON DUPLICATE KEY UPDATE
                                    first_name =
                                        IF(
                                            registration_status = 'unregistered',
                                            VALUES(first_name),
                                            first_name
                                        ),
                                    middle_name =
                                        IF(
                                            registration_status = 'unregistered',
                                            VALUES(middle_name),
                                            middle_name
                                        ),
                                    last_name =
                                        IF(
                                            registration_status = 'unregistered',
                                            VALUES(last_name),
                                            last_name
                                        ),
                                    suffix =
                                        IF(
                                            registration_status = 'unregistered',
                                            VALUES(suffix),
                                            suffix
                                        ),
                                    college =
                                        IF(
                                            registration_status = 'unregistered',
                                            VALUES(college),
                                            college
                                        ),
                                    course =
                                        IF(
                                            registration_status = 'unregistered',
                                            VALUES(course),
                                            course
                                        ),
                                    year_level =
                                        IF(
                                            registration_status = 'unregistered',
                                            VALUES(year_level),
                                            year_level
                                        ),
                                    section =
                                        IF(
                                            registration_status = 'unregistered',
                                            VALUES(section),
                                            section
                                        ),
                                    import_batch =
                                        IF(
                                            registration_status = 'unregistered',
                                            VALUES(import_batch),
                                            import_batch
                                        ),
                                    is_active =
                                        IF(
                                            registration_status = 'unregistered',
                                            1,
                                            is_active
                                        )
                            ");

                            while (
                                ($row = fgetcsv($handle)) !== false
                            ) {

                                $totalRows++;

                                if (count($row) !== 9) {
                                    $failedRows++;

                                    $rowErrors[] =
                                        "Row " .
                                        ($totalRows + 1) .
                                        ": Incorrect column count.";

                                    continue;
                                }

                                $row = array_map(
                                    'trim',
                                    $row
                                );

                                [
                                    $studentNumber,
                                    $firstName,
                                    $middleName,
                                    $lastName,
                                    $suffix,
                                    $college,
                                    $course,
                                    $yearLevel,
                                    $section
                                ] = $row;

                                if (
                                    $studentNumber === '' ||
                                    $firstName === '' ||
                                    $lastName === ''
                                ) {

                                    $failedRows++;

                                    $rowErrors[] =
                                        "Row " .
                                        ($totalRows + 1) .
                                        ": Student number, first name, " .
                                        "and last name are required.";

                                    continue;
                                }

                                if (
                                    !preg_match(
                                        '/^[A-Za-z0-9\-]+$/',
                                        $studentNumber
                                    )
                                ) {

                                    $failedRows++;

                                    $rowErrors[] =
                                        "Row " .
                                        ($totalRows + 1) .
                                        ": Invalid student number.";

                                    continue;
                                }

                                /*
                                 * Check whether the student
                                 * already exists in masterlist.
                                 */
                                $checkStmt = $conn->prepare("
                                    SELECT
                                        registration_status
                                    FROM student_masterlist
                                    WHERE student_number = ?
                                    LIMIT 1
                                ");

                                $checkStmt->bind_param(
                                    "s",
                                    $studentNumber
                                );

                                $checkStmt->execute();

                                $existing =
                                    $checkStmt->get_result()
                                    ->fetch_assoc();

                                $checkStmt->close();

                                if (
                                    $existing &&
                                    $existing[
                                        'registration_status'
                                    ] === 'registered'
                                ) {

                                    $skippedRows++;

                                    $rowErrors[] =
                                        "Row " .
                                        ($totalRows + 1) .
                                        ": Registered student " .
                                        $studentNumber .
                                        " was not overwritten.";

                                    continue;
                                }

                                $insertStmt->bind_param(
                                    "ssssssssss",
                                    $studentNumber,
                                    $firstName,
                                    $middleName,
                                    $lastName,
                                    $suffix,
                                    $college,
                                    $course,
                                    $yearLevel,
                                    $section,
                                    $batchName
                                );

                                $insertStmt->execute();

                                if ($existing) {
                                    $updatedRows++;
                                } else {
                                    $insertedRows++;
                                }
                            }

                            $insertStmt->close();

                            fclose($handle);

                            $importStatus =
                                $failedRows > 0 ||
                                $skippedRows > 0
                                ? 'completed_with_errors'
                                : 'completed';

                            $errorSummary = null;

                            if (!empty($rowErrors)) {
                                $errorSummary = implode(
                                    "\n",
                                    array_slice(
                                        $rowErrors,
                                        0,
                                        100
                                    )
                                );
                            }

                            $importStmt = $conn->prepare("
                                INSERT INTO
                                student_masterlist_imports (
                                    imported_by,
                                    original_filename,
                                    import_batch,
                                    total_rows,
                                    inserted_rows,
                                    updated_rows,
                                    skipped_rows,
                                    failed_rows,
                                    import_status,
                                    error_summary
                                )
                                VALUES (
                                    ?, ?, ?, ?, ?, ?, ?, ?, ?, ?
                                )
                            ");

                            $userId =
                                currentUserId();

                            $originalFilename =
                                basename($file['name']);

                            $importStmt->bind_param(
                                "issiiiiiss",
                                $userId,
                                $originalFilename,
                                $batchName,
                                $totalRows,
                                $insertedRows,
                                $updatedRows,
                                $skippedRows,
                                $failedRows,
                                $importStatus,
                                $errorSummary
                            );

                            $importStmt->execute();
                            $importStmt->close();

                            $conn->commit();

                            $importSummary = [
                                'batch' => $batchName,
                                'total' => $totalRows,
                                'inserted' => $insertedRows,
                                'updated' => $updatedRows,
                                'skipped' => $skippedRows,
                                'failed' => $failedRows,
                                'errors' => $rowErrors
                            ];

                            $success =
                                "Masterlist import completed.";

                        } catch (Throwable $e) {

                            $conn->rollback();

                            if (is_resource($handle)) {
                                fclose($handle);
                            }

                            error_log(
                                "Masterlist import error: " .
                                $e->getMessage()
                            );

                            $error =
                                "Import failed. " .
                                "No changes were committed.";
                        }
                    }
                }
            }
        }
    }
}

$csrfToken = generateCSRFToken();

$totalMasterlist = 0;
$unregistered = 0;
$registered = 0;

$countResult = $conn->query("
    SELECT
        COUNT(*) AS total,
        SUM(
            registration_status = 'unregistered'
            AND is_active = 1
        ) AS unregistered,
        SUM(
            registration_status = 'registered'
        ) AS registered

    FROM student_masterlist
");

$countData = $countResult->fetch_assoc();

$totalMasterlist = (int)$countData['total'];
$unregistered = (int)$countData['unregistered'];
$registered = (int)$countData['registered'];

$recentImports = $conn->query("
    SELECT
        i.*,
        u.username

    FROM student_masterlist_imports i

    LEFT JOIN users u
        ON u.user_id = i.imported_by

    ORDER BY i.imported_at DESC

    LIMIT 10
");

/* =========================================================
   MASTERLIST RECORDS - SEARCH AND PAGINATION
========================================================= */

$search = trim($_GET['search'] ?? '');

$page = max(1, (int)($_GET['page'] ?? 1));

$recordsPerPage = 10;

$offset = ($page - 1) * $recordsPerPage;

$searchCondition = '';
$searchParams = [];
$searchTypes = '';

if ($search !== '') {

    $searchCondition = "
        WHERE student_number LIKE ?
        OR first_name LIKE ?
        OR middle_name LIKE ?
        OR last_name LIKE ?
        OR college LIKE ?
        OR course LIKE ?
        OR year_level LIKE ?
        OR section LIKE ?
        OR import_batch LIKE ?
    ";

    $searchTerm = '%' . $search . '%';

    $searchParams = array_fill(0, 9, $searchTerm);

    $searchTypes = 'sssssssss';
}

/* Get filtered total count */

$countRecordsStmt = $conn->prepare("
    SELECT COUNT(*) AS total
    FROM student_masterlist
    $searchCondition
");

if ($search !== '') {
    $countRecordsStmt->bind_param(
        $searchTypes,
        ...$searchParams
    );
}

$countRecordsStmt->execute();

$filteredTotal = (int)$countRecordsStmt
    ->get_result()
    ->fetch_assoc()['total'];

$countRecordsStmt->close();

$totalPages = max(
    1,
    (int)ceil($filteredTotal / $recordsPerPage)
);

$page = min($page, $totalPages);

$offset = ($page - 1) * $recordsPerPage;

/* Fetch actual masterlist records */

$recordsStmt = $conn->prepare("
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
        import_batch,
        registration_status,
        registered_user_id,
        is_active,
        imported_at
    FROM student_masterlist
    $searchCondition
    ORDER BY last_name ASC, first_name ASC
    LIMIT ? OFFSET ?
");

if ($search !== '') {

    $bindTypes = $searchTypes . 'ii';

    $bindValues = array_merge(
        $searchParams,
        [$recordsPerPage, $offset]
    );

    $bindArguments = [];

    $bindArguments[] = $bindTypes;

    foreach ($bindValues as $key => $value) {
        $bindValues[$key] = $value;
        $bindArguments[] = &$bindValues[$key];
    }

    call_user_func_array(
        [$recordsStmt, 'bind_param'],
        $bindArguments
    );

} else {

    $recordsStmt->bind_param(
        'ii',
        $recordsPerPage,
        $offset
    );
}

$recordsStmt->execute();

$masterlistRecords = $recordsStmt
    ->get_result();

$recordsStmt->close();

?>

<!DOCTYPE html>
<html lang="en">

<head>

    <meta charset="UTF-8">

    <meta name="viewport"
          content="width=device-width, initial-scale=1">

    <title>Student Masterlist Import</title>

    <?php include __DIR__ . '/../includes/header.php'; ?>

</head>

<body>

<?php include __DIR__ . '/../includes/sidebar.php'; ?>

<div class="main-wrapper">

    <?php include __DIR__ . '/../includes/navbar.php'; ?>

    <div class="page-content">

        <div class="page-title">
            Student Masterlist
        </div>

        <div class="page-subtitle">
            Import and manage the official student
            eligibility records.
        </div>

        <?php if ($success): ?>

            <div class="alert alert-success">
                <?= e($success) ?>
            </div>

        <?php endif; ?>

        <?php if ($error): ?>

            <div class="alert alert-danger">
                <?= e($error) ?>
            </div>

        <?php endif; ?>

        <div class="row g-3 mb-4">

            <div class="col-md-4">

                <div class="content-card">

                    <h6>Total Masterlist</h6>

                    <h2>
                        <?= number_format($totalMasterlist) ?>
                    </h2>

                </div>

            </div>

            <div class="col-md-4">

                <div class="content-card">

                    <h6>Eligible to Register</h6>

                    <h2>
                        <?= number_format($unregistered) ?>
                    </h2>

                </div>

            </div>

            <div class="col-md-4">

                <div class="content-card">

                    <h6>Registered Students</h6>

                    <h2>
                        <?= number_format($registered) ?>
                    </h2>

                </div>

            </div>

        </div>

        <div class="content-card mb-4">

            <h5 class="mb-3">
                Upload Student Masterlist
            </h5>

            <p class="text-muted">
                Upload a CSV file containing
                student enrollment records.
            </p>

            <form method="POST"
                  enctype="multipart/form-data">

                <input type="hidden"
                       name="csrf_token"
                       value="<?= e($csrfToken) ?>">

                <div class="mb-3">

                    <label class="form-label">
                        CSV File
                    </label>

                    <input type="file"
                           name="masterlist"
                           class="form-control"
                           accept=".csv"
                           required>

                </div>

                <button type="submit"
                        class="btn btn-success">

                    <i class="bi bi-upload"></i>
                    Import Masterlist

                </button>

            </form>

        </div>

        <!-- =====================================================
            MASTERLIST RECORDS
        ===================================================== -->

        <div class="content-card mb-4">

            <div class="d-flex flex-wrap justify-content-between
                        align-items-center gap-3 mb-3">

                <div>

                    <h5 class="mb-1">
                        Masterlist Records
                    </h5>

                    <p class="text-muted mb-0">
                        Review the actual student records stored
                        in the system.
                    </p>

                </div>

                <span class="badge bg-success">
                    <?= number_format($filteredTotal) ?>
                    Records
                </span>

            </div>

            <!-- SEARCH -->

            <form method="GET"
                class="mb-3">

                <div class="row g-2">

                    <div class="col-md-9">

                        <input
                            type="text"
                            name="search"
                            class="form-control"
                            placeholder="Search student number, name, course, college..."
                            value="<?= e($search) ?>"
                        >

                    </div>

                    <div class="col-md-3">

                        <button
                            type="submit"
                            class="btn btn-success w-100">

                            <i class="bi bi-search"></i>
                            Search

                        </button>

                    </div>

                </div>

            </form>

            <?php if ($search !== ''): ?>

                <div class="mb-3">

                    <span class="text-muted">
                        Search results for:
                    </span>

                    <strong>
                        <?= e($search) ?>
                    </strong>

                    <a href="student-masterlist-import.php"
                    class="btn btn-sm btn-outline-secondary ms-2">

                        Clear Search

                    </a>

                </div>

            <?php endif; ?>

            <!-- TABLE -->

            <div class="table-responsive">

                <table class="table table-hover align-middle">

                    <thead class="table-light">

                        <tr>

                            <th>Student Number</th>

                            <th>Student Name</th>

                            <th>College</th>

                            <th>Course</th>

                            <th>Year</th>

                            <th>Section</th>

                            <th>Registration</th>

                            <th>Eligibility</th>

                            <th>Import Batch</th>

                        </tr>

                    </thead>

                    <tbody>

                        <?php if (
                            $masterlistRecords->num_rows === 0
                        ): ?>

                            <tr>

                                <td colspan="9"
                                    class="text-center py-4">

                                    <i class="bi bi-search
                                            text-muted fs-3"></i>

                                    <p class="mb-0 mt-2">

                                        No masterlist records found.

                                    </p>

                                </td>

                            </tr>

                        <?php else: ?>

                            <?php while (
                                $student = $masterlistRecords
                                    ->fetch_assoc()
                            ): ?>

                                <?php

                                $fullName = trim(
                                    $student['first_name'] . ' ' .
                                    ($student['middle_name']
                                        ? $student['middle_name'] . ' '
                                        : '') .
                                    $student['last_name'] . ' ' .
                                    ($student['suffix'] ?? '')
                                );

                                ?>

                                <tr>

                                    <!-- STUDENT NUMBER -->

                                    <td>

                                        <strong>

                                            <?= e(
                                                $student[
                                                    'student_number'
                                                ]
                                            ) ?>

                                        </strong>

                                    </td>

                                    <!-- NAME -->

                                    <td>

                                        <?= e($fullName) ?>

                                    </td>

                                    <!-- COLLEGE -->

                                    <td>

                                        <?= e(
                                            $student['college']
                                            ?? '-'
                                        ) ?>

                                    </td>

                                    <!-- COURSE -->

                                    <td>

                                        <?= e(
                                            $student['course']
                                            ?? '-'
                                        ) ?>

                                    </td>

                                    <!-- YEAR -->

                                    <td>

                                        <?= e(
                                            $student['year_level']
                                            ?? '-'
                                        ) ?>

                                    </td>

                                    <!-- SECTION -->

                                    <td>

                                        <?= e(
                                            $student['section']
                                            ?? '-'
                                        ) ?>

                                    </td>

                                    <!-- REGISTRATION STATUS -->

                                    <td>

                                        <?php if (
                                            $student[
                                                'registration_status'
                                            ] === 'registered'
                                        ): ?>

                                            <span class="badge bg-primary">

                                                Registered

                                            </span>

                                        <?php else: ?>

                                            <span class="badge bg-warning
                                                        text-dark">

                                                Unregistered

                                            </span>

                                        <?php endif; ?>

                                    </td>

                                    <!-- ELIGIBILITY -->

                                    <td>

                                        <?php if (
                                            (int)$student[
                                                'is_active'
                                            ] === 1
                                        ): ?>

                                            <span class="badge bg-success">

                                                Active

                                            </span>

                                        <?php else: ?>

                                            <span class="badge bg-danger">

                                                Inactive

                                            </span>

                                        <?php endif; ?>

                                    </td>

                                    <!-- IMPORT BATCH -->

                                    <td>

                                        <small>

                                            <?= e(
                                                $student[
                                                    'import_batch'
                                                ] ?? '-'
                                            ) ?>

                                        </small>

                                    </td>

                                </tr>

                            <?php endwhile; ?>

                        <?php endif; ?>

                    </tbody>

                </table>

            </div>

            <!-- RECORD INFORMATION -->

            <?php if ($filteredTotal > 0): ?>

                <div class="d-flex flex-wrap
                            justify-content-between
                            align-items-center mt-3">

                    <small class="text-muted">

                        Showing

                        <?= number_format(
                            min(
                                $offset + 1,
                                $filteredTotal
                            )
                        ) ?>

                        to

                        <?= number_format(
                            min(
                                $offset + $recordsPerPage,
                                $filteredTotal
                            )
                        ) ?>

                        of

                        <?= number_format($filteredTotal) ?>

                        records

                    </small>

                    <!-- PAGINATION -->

                    <?php if ($totalPages > 1): ?>

                        <nav aria-label="Masterlist pagination">

                            <ul class="pagination
                                    pagination-sm mb-0">

                                <!-- PREVIOUS -->

                                <li class="page-item
                                    <?= $page <= 1
                                        ? 'disabled'
                                        : '' ?>">

                                    <a class="page-link"
                                    href="?search=<?= urlencode($search) ?>&page=<?= $page - 1 ?>">

                                        Previous

                                    </a>

                                </li>

                                <!-- PAGE NUMBERS -->

                                <?php

                                $startPage = max(
                                    1,
                                    $page - 2
                                );

                                $endPage = min(
                                    $totalPages,
                                    $page + 2
                                );

                                ?>

                                <?php for (
                                    $i = $startPage;
                                    $i <= $endPage;
                                    $i++
                                ): ?>

                                    <li class="page-item
                                        <?= $i === $page
                                            ? 'active'
                                            : '' ?>">

                                        <a class="page-link"
                                        href="?search=<?= urlencode($search) ?>&page=<?= $i ?>">

                                            <?= $i ?>

                                        </a>

                                    </li>

                                <?php endfor; ?>

                                <!-- NEXT -->

                                <li class="page-item
                                    <?= $page >= $totalPages
                                        ? 'disabled'
                                        : '' ?>">

                                    <a class="page-link"
                                    href="?search=<?= urlencode($search) ?>&page=<?= $page + 1 ?>">

                                        Next

                                    </a>

                                </li>

                            </ul>

                        </nav>

                    <?php endif; ?>

                </div>

            <?php endif; ?>

        </div>

        <?php if ($importSummary): ?>

            <div class="content-card mb-4">

                <h5>Import Summary</h5>

                <p>
                    <strong>Batch:</strong>
                    <?= e($importSummary['batch']) ?>
                </p>

                <div class="row g-3">

                    <?php
                    $summaryItems = [
                        'Total Rows' => $importSummary['total'],
                        'Inserted' => $importSummary['inserted'],
                        'Updated' => $importSummary['updated'],
                        'Skipped' => $importSummary['skipped'],
                        'Failed' => $importSummary['failed']
                    ];
                    ?>

                    <?php foreach (
                        $summaryItems as $label => $value
                    ): ?>

                        <div class="col-md-2">

                            <div class="border rounded p-3">

                                <small>
                                    <?= e($label) ?>
                                </small>

                                <h4>
                                    <?= number_format($value) ?>
                                </h4>

                            </div>

                        </div>

                    <?php endforeach; ?>

                </div>

                <?php if (
                    !empty($importSummary['errors'])
                ): ?>

                    <hr>

                    <h6>Row Warnings</h6>

                    <ul>

                        <?php foreach (
                            $importSummary['errors']
                            as $rowError
                        ): ?>

                            <li>
                                <?= e($rowError) ?>
                            </li>

                        <?php endforeach; ?>

                    </ul>

                <?php endif; ?>

            </div>

        <?php endif; ?>

        <div class="content-card">

            <h5 class="mb-3">
                Recent Imports
            </h5>

            <div class="table-responsive">

                <table class="table table-hover">

                    <thead>

                        <tr>
                            <th>Filename</th>
                            <th>Batch</th>
                            <th>Imported By</th>
                            <th>Total</th>
                            <th>Inserted</th>
                            <th>Updated</th>
                            <th>Skipped</th>
                            <th>Failed</th>
                            <th>Status</th>
                            <th>Date</th>
                        </tr>

                    </thead>

                    <tbody>

                        <?php if (
                            $recentImports->num_rows === 0
                        ): ?>

                            <tr>
                                <td colspan="10"
                                    class="text-center">
                                    No imports yet.
                                </td>
                            </tr>

                        <?php else: ?>

                            <?php while (
                                $import = $recentImports->fetch_assoc()
                            ): ?>

                                <tr>

                                    <td>
                                        <?= e(
                                            $import[
                                                'original_filename'
                                            ]
                                        ) ?>
                                    </td>

                                    <td>
                                        <?= e(
                                            $import[
                                                'import_batch'
                                            ]
                                        ) ?>
                                    </td>

                                    <td>
                                        <?= e(
                                            $import['username']
                                            ?? 'Unknown'
                                        ) ?>
                                    </td>

                                    <td>
                                        <?= e(
                                            $import['total_rows']
                                        ) ?>
                                    </td>

                                    <td>
                                        <?= e(
                                            $import['inserted_rows']
                                        ) ?>
                                    </td>

                                    <td>
                                        <?= e(
                                            $import['updated_rows']
                                        ) ?>
                                    </td>

                                    <td>
                                        <?= e(
                                            $import['skipped_rows']
                                        ) ?>
                                    </td>

                                    <td>
                                        <?= e(
                                            $import['failed_rows']
                                        ) ?>
                                    </td>

                                    <td>
                                        <?= e(
                                            $import[
                                                'import_status'
                                            ]
                                        ) ?>
                                    </td>

                                    <td>
                                        <?= e(
                                            $import[
                                                'imported_at'
                                            ]
                                        ) ?>
                                    </td>

                                </tr>

                            <?php endwhile; ?>

                        <?php endif; ?>

                    </tbody>

                </table>

            </div>

        </div>

    </div>

    <?php include __DIR__ . '/../includes/footer.php'; ?>

</div>

</body>
</html>