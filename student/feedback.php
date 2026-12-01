
<?php
// =========================================================
// STUDENT FEEDBACK
// File: student/feedback.php
// =========================================================

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/auth.php';

requireLogin();
requireRole('student');

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

$activePage = 'feedback';

// ---------------------------------------------------------
// DATABASE CONNECTION
// ---------------------------------------------------------
$db = null;

if (isset($conn) && $conn instanceof mysqli) {
    $db = $conn;
} elseif (isset($mysqli) && $mysqli instanceof mysqli) {
    $db = $mysqli;
} elseif (isset($connection) && $connection instanceof mysqli) {
    $db = $connection;
}

if (!$db) {
    die('Database connection unavailable.');
}

// ---------------------------------------------------------
// HELPER
// ---------------------------------------------------------
function feedbackEscape($value)
{
    return htmlspecialchars(
        (string)($value ?? ''),
        ENT_QUOTES,
        'UTF-8'
    );
}

// ---------------------------------------------------------
// CSRF TOKEN
// ---------------------------------------------------------
if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}

$successMessage = '';
$errorMessage = '';

// ---------------------------------------------------------
// GET STUDENT PROFILE
// ---------------------------------------------------------
$userId = currentUserId();

$stmt = $db->prepare("
    SELECT student_id
    FROM student_profiles
    WHERE user_id = ?
    LIMIT 1
");

$stmt->bind_param("i", $userId);
$stmt->execute();

$profileResult = $stmt->get_result();
$studentProfile = $profileResult->fetch_assoc();

$stmt->close();

if (!$studentProfile) {
    die('Student profile not found.');
}

$studentId = (int)$studentProfile['student_id'];

// ---------------------------------------------------------
// SUBMIT FEEDBACK
// ---------------------------------------------------------
if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    $submittedToken = $_POST['csrf_token'] ?? '';

    if (
        !isset($_SESSION['csrf_token']) ||
        !hash_equals($_SESSION['csrf_token'], $submittedToken)
    ) {
        $errorMessage = 'Invalid request. Please refresh the page and try again.';
    } else {

        $appointmentId = (int)($_POST['appointment_id'] ?? 0);
        $rating = (int)($_POST['rating'] ?? 0);
        $comments = trim($_POST['feedback_comments'] ?? '');

        if ($appointmentId <= 0) {
            $errorMessage = 'Invalid appointment.';
        } elseif ($rating < 1 || $rating > 5) {
            $errorMessage = 'Please select a rating from 1 to 5 stars.';
        } else {

            // Verify ownership and completed appointment
            $stmt = $db->prepare("
                SELECT appointment_id
                FROM appointments
                WHERE appointment_id = ?
                  AND student_id = ?
                  AND status = 'completed'
                LIMIT 1
            ");

            $stmt->bind_param("ii", $appointmentId, $studentId);
            $stmt->execute();

            $appointmentResult = $stmt->get_result();
            $eligibleAppointment = $appointmentResult->fetch_assoc();

            $stmt->close();

            if (!$eligibleAppointment) {
                $errorMessage = 'This appointment is not eligible for feedback.';
            } else {

                // Check existing feedback
                $stmt = $db->prepare("
                    SELECT feedback_id
                    FROM appointment_feedback
                    WHERE appointment_id = ?
                    LIMIT 1
                ");

                $stmt->bind_param("i", $appointmentId);
                $stmt->execute();

                $feedbackResult = $stmt->get_result();
                $existingFeedback = $feedbackResult->fetch_assoc();

                $stmt->close();

                if ($existingFeedback) {
                    $errorMessage = 'Feedback has already been submitted for this appointment.';
                } else {

                    // Insert feedback
                    $stmt = $db->prepare("
                        INSERT INTO appointment_feedback
                        (
                            appointment_id,
                            student_id,
                            rating,
                            feedback_comments
                        )
                        VALUES (?, ?, ?, ?)
                    ");

                    $stmt->bind_param(
                        "iiis",
                        $appointmentId,
                        $studentId,
                        $rating,
                        $comments
                    );

                    if ($stmt->execute()) {

                        $stmt->close();

                        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));

                        header("Location: feedback.php?submitted=1");
                        exit;

                    } else {

                        $errorMessage = 'Unable to submit feedback. Please try again.';
                        $stmt->close();
                    }
                }
            }
        }
    }
}

// ---------------------------------------------------------
// SUCCESS MESSAGE
// ---------------------------------------------------------
if (isset($_GET['submitted'])) {
    $successMessage = 'Your feedback has been submitted successfully. Thank you for sharing your experience!';
}

// ---------------------------------------------------------
// FETCH COMPLETED APPOINTMENTS AND FEEDBACK
// ---------------------------------------------------------
$appointments = [];

$stmt = $db->prepare("
    SELECT
        a.appointment_id,
        a.appointment_date,
        a.appointment_time,
        a.appointment_type,
        a.reason,
        a.status,
        f.feedback_id,
        f.rating,
        f.feedback_comments,
        f.submitted_at
    FROM appointments a
    LEFT JOIN appointment_feedback f
        ON f.appointment_id = a.appointment_id
       AND f.student_id = a.student_id
    WHERE a.student_id = ?
      AND a.status = 'completed'
    ORDER BY a.appointment_date DESC,
             a.appointment_time DESC
");

$stmt->bind_param("i", $studentId);
$stmt->execute();

$result = $stmt->get_result();

while ($row = $result->fetch_assoc()) {
    $appointments[] = $row;
}

$stmt->close();

// ---------------------------------------------------------
// SUMMARY
// ---------------------------------------------------------
$totalCompleted = count($appointments);
$totalSubmitted = 0;
$totalPending = 0;

foreach ($appointments as $appointment) {
    if (!empty($appointment['feedback_id'])) {
        $totalSubmitted++;
    } else {
        $totalPending++;
    }
}

// ---------------------------------------------------------
// LAYOUT
// ---------------------------------------------------------
include __DIR__ . '/../includes/header.php';
include __DIR__ . '/../includes/sidebar.php';
include __DIR__ . '/../includes/navbar.php';
?>

<div class="main-wrapper">
    <div class="page-content">

        <!-- PAGE HEADER -->
        <div class="page-title">
            <h1>Feedback</h1>

            <p class="page-subtitle">
                Share your experience after a completed guidance counseling
                appointment and help improve student support services.
            </p>
        </div>

        <!-- SUCCESS MESSAGE -->
        <?php if ($successMessage): ?>

            <div class="feedback-alert feedback-alert-success">
                <div class="feedback-alert-icon">
                    <i class="fas fa-check-circle"></i>
                </div>

                <div>
                    <strong>Feedback Submitted!</strong>
                    <p><?= feedbackEscape($successMessage) ?></p>
                </div>
            </div>

        <?php endif; ?>

        <!-- ERROR MESSAGE -->
        <?php if ($errorMessage): ?>

            <div class="feedback-alert feedback-alert-error">
                <div class="feedback-alert-icon">
                    <i class="fas fa-exclamation-circle"></i>
                </div>

                <div>
                    <strong>Submission Error</strong>
                    <p><?= feedbackEscape($errorMessage) ?></p>
                </div>
            </div>

        <?php endif; ?>

        <!-- INTRO CARD -->
        <div class="feedback-intro-card">

            <div class="feedback-intro-content">

                <div class="feedback-intro-icon">
                    <i class="fas fa-comment-dots"></i>
                </div>

                <div>
                    <h2>Your Experience Matters</h2>

                    <p>
                        Your feedback helps the Guidance Office understand
                        your experience and continuously improve its
                        counseling and student support services.
                    </p>
                </div>

            </div>

        </div>

        <!-- SUMMARY CARDS -->
        <div class="feedback-summary-grid">

            <div class="feedback-summary-card">

                <div class="feedback-summary-icon completed">
                    <i class="fas fa-calendar-check"></i>
                </div>

                <div class="feedback-summary-info">
                    <h3><?= $totalCompleted ?></h3>
                    <p>Completed Appointments</p>
                </div>

            </div>

            <div class="feedback-summary-card">

                <div class="feedback-summary-icon submitted">
                    <i class="fas fa-comment-alt"></i>
                </div>

                <div class="feedback-summary-info">
                    <h3><?= $totalSubmitted ?></h3>
                    <p>Feedback Submitted</p>
                </div>

            </div>

            <div class="feedback-summary-card">

                <div class="feedback-summary-icon pending">
                    <i class="fas fa-edit"></i>
                </div>

                <div class="feedback-summary-info">
                    <h3><?= $totalPending ?></h3>
                    <p>Awaiting Feedback</p>
                </div>

            </div>

        </div>

        <!-- SECTION HEADING -->
        <div class="feedback-section-heading">

            <div>
                <h2>My Completed Appointments</h2>

                <p>
                    Feedback is available for appointments marked as completed.
                </p>
            </div>

            <div class="feedback-total-label">
                <?= $totalCompleted ?>
                <?= $totalCompleted === 1 ? 'appointment' : 'appointments' ?>
            </div>

        </div>

        <!-- APPOINTMENTS -->
        <?php if (empty($appointments)): ?>

            <div class="feedback-empty-state">

                <div class="feedback-empty-icon">
                    <i class="fas fa-calendar-times"></i>
                </div>

                <h3>No Completed Appointments</h3>

                <p>
                    You currently have no completed counseling appointments
                    available for feedback.
                </p>

            </div>

        <?php else: ?>

            <div class="feedback-appointment-list">

                <?php foreach ($appointments as $appointment): ?>

                    <article class="feedback-appointment-card">

                        <!-- CARD HEADER -->
                        <div class="feedback-appointment-header">

                            <div class="feedback-appointment-heading">

                                <div class="feedback-appointment-icon">
                                    <i class="fas fa-user-friends"></i>
                                </div>

                                <div>
                                    <h3>
                                        <?= feedbackEscape(
                                            $appointment['appointment_type']
                                                ?: 'Guidance Counseling'
                                        ) ?>
                                    </h3>

                                    <p>
                                        Appointment #<?= (int)$appointment['appointment_id'] ?>
                                    </p>
                                </div>

                            </div>

                            <?php if (!empty($appointment['feedback_id'])): ?>

                                <span class="feedback-status submitted">
                                    <i class="fas fa-check-circle"></i>
                                    Submitted
                                </span>

                            <?php else: ?>

                                <span class="feedback-status pending">
                                    <i class="fas fa-clock"></i>
                                    Awaiting Feedback
                                </span>

                            <?php endif; ?>

                        </div>

                        <!-- APPOINTMENT DETAILS -->
                        <div class="feedback-appointment-details">

                            <div class="feedback-detail-item">

                                <span class="feedback-detail-label">
                                    <i class="far fa-calendar"></i>
                                    Date
                                </span>

                                <span class="feedback-detail-value">
                                    <?= date(
                                        'F d, Y',
                                        strtotime($appointment['appointment_date'])
                                    ) ?>
                                </span>

                            </div>

                            <div class="feedback-detail-item">

                                <span class="feedback-detail-label">
                                    <i class="far fa-clock"></i>
                                    Time
                                </span>

                                <span class="feedback-detail-value">
                                    <?= date(
                                        'h:i A',
                                        strtotime($appointment['appointment_time'])
                                    ) ?>
                                </span>

                            </div>

                        </div>

                        <!-- FEEDBACK CONTENT -->
                        <div class="feedback-appointment-body">

                            <?php if (!empty($appointment['feedback_id'])): ?>

                                <!-- SUBMITTED FEEDBACK -->
                                <div class="feedback-submitted-content">

                                    <div class="feedback-rating-display">

                                        <span class="feedback-rating-label">
                                            Your Rating
                                        </span>

                                        <div class="feedback-stars-display">

                                            <?php
                                            $ratingValue = (int)$appointment['rating'];

                                            echo str_repeat('★', $ratingValue);
                                            echo str_repeat('☆', 5 - $ratingValue);
                                            ?>

                                        </div>

                                        <span class="feedback-rating-number">
                                            <?= $ratingValue ?>/5
                                        </span>

                                    </div>

                                    <div class="feedback-comments-section">

                                        <span class="feedback-comments-label">
                                            Your Comments
                                        </span>

                                        <?php if (!empty($appointment['feedback_comments'])): ?>

                                            <div class="feedback-comment-box">
                                                <?= nl2br(
                                                    feedbackEscape(
                                                        $appointment['feedback_comments']
                                                    )
                                                ) ?>
                                            </div>

                                        <?php else: ?>

                                            <div class="feedback-no-comment">
                                                No written comments provided.
                                            </div>

                                        <?php endif; ?>

                                    </div>

                                    <div class="feedback-submission-date">

                                        <i class="far fa-calendar-check"></i>

                                        Submitted on
                                        <?= date(
                                            'F d, Y \a\t h:i A',
                                            strtotime($appointment['submitted_at'])
                                        ) ?>

                                    </div>

                                </div>

                            <?php else: ?>

                                <!-- FEEDBACK FORM -->
                                <form
                                    method="POST"
                                    class="feedback-form"
                                >

                                    <input
                                        type="hidden"
                                        name="csrf_token"
                                        value="<?= feedbackEscape(
                                            $_SESSION['csrf_token']
                                        ) ?>"
                                    >

                                    <input
                                        type="hidden"
                                        name="appointment_id"
                                        value="<?= (int)$appointment['appointment_id'] ?>"
                                    >

                                    <div class="feedback-form-section">

                                        <label class="feedback-form-title">
                                            How was your counseling experience?
                                        </label>

                                        <p class="feedback-form-description">
                                            Select a rating from 1 (Poor)
                                            to 5 (Excellent).
                                        </p>

                                        <!-- STAR RATING -->
                                        <div class="feedback-rating-input">

                                            <?php for ($star = 5; $star >= 1; $star--): ?>

                                                <input
                                                    type="radio"
                                                    id="rating_<?= (int)$appointment['appointment_id'] ?>_<?= $star ?>"
                                                    name="rating"
                                                    value="<?= $star ?>"
                                                    required
                                                >

                                                <label
                                                    for="rating_<?= (int)$appointment['appointment_id'] ?>_<?= $star ?>"
                                                    title="<?= $star ?> stars"
                                                >
                                                    ★
                                                </label>

                                            <?php endfor; ?>

                                        </div>

                                        <!-- COMMENTS -->
                                        <label class="feedback-form-title feedback-comments-title">
                                            Comments or Suggestions
                                            <span>Optional</span>
                                        </label>

                                        <textarea
                                            name="feedback_comments"
                                            class="feedback-textarea"
                                            maxlength="5000"
                                            placeholder="Share your thoughts about your counseling experience..."
                                        ></textarea>

                                        <div class="feedback-character-note">
                                            You may provide additional comments
                                            or suggestions to help improve
                                            counseling services.
                                        </div>

                                        <!-- SUBMIT -->
                                        <div class="feedback-form-footer">

                                            <button
                                                type="submit"
                                                class="feedback-submit-button"
                                            >
                                                <i class="fas fa-paper-plane"></i>
                                                Submit Feedback
                                            </button>

                                        </div>

                                    </div>

                                </form>

                            <?php endif; ?>

                        </div>

                    </article>

                <?php endforeach; ?>

            </div>

        <?php endif; ?>

    </div>
</div>

<style>

/* =========================================================
   STUDENT FEEDBACK PAGE
   MATCHED WITH GUIDANCE_RESOURCES.PHP
========================================================= */

.feedback-intro-card {
    background: linear-gradient(135deg, #eaf5ee, #f6fbf8);
    border: 1px solid #dcece2;
    border-radius: 16px;
    padding: 25px;
    margin-bottom: 25px;
}

.feedback-intro-content {
    display: flex;
    align-items: center;
    gap: 20px;
}

.feedback-intro-icon {
    width: 65px;
    height: 65px;
    min-width: 65px;
    display: flex;
    align-items: center;
    justify-content: center;
    background: #d5eadc;
    color: #287a4b;
    border-radius: 16px;
    font-size: 25px;
}

.feedback-intro-card h2 {
    margin: 0 0 8px;
    font-size: 21px;
    color: #245b3d;
}

.feedback-intro-card p {
    margin: 0;
    color: #53675c;
    line-height: 1.6;
}

/* ALERTS */

.feedback-alert {
    display: flex;
    gap: 15px;
    padding: 18px 20px;
    border-radius: 12px;
    margin-bottom: 20px;
}

.feedback-alert-icon {
    font-size: 22px;
    flex-shrink: 0;
}

.feedback-alert p {
    margin: 5px 0 0;
    line-height: 1.6;
}

.feedback-alert-success {
    background: #eaf5ee;
    border: 1px solid #d2e8da;
    color: #245b3d;
}

.feedback-alert-error {
    background: #fff0f0;
    border: 1px solid #f1d2d2;
    color: #a94442;
}

/* SUMMARY */

.feedback-summary-grid {
    display: grid;
    grid-template-columns: repeat(3, 1fr);
    gap: 20px;
    margin-bottom: 35px;
}

.feedback-summary-card {
    background: #fff;
    border: 1px solid #e8e8e8;
    border-radius: 14px;
    padding: 22px;
    display: flex;
    align-items: center;
    gap: 17px;
    transition: .2s;
}

.feedback-summary-card:hover {
    box-shadow: 0 8px 25px rgba(0,0,0,.05);
    transform: translateY(-2px);
}

.feedback-summary-icon {
    width: 50px;
    height: 50px;
    min-width: 50px;
    display: flex;
    align-items: center;
    justify-content: center;
    border-radius: 13px;
    font-size: 20px;
}

.feedback-summary-icon.completed {
    background: #e8f4ec;
    color: #198754;
}

.feedback-summary-icon.submitted {
    background: #edf3ff;
    color: #5277bd;
}

.feedback-summary-icon.pending {
    background: #fff4e5;
    color: #d28a28;
}

.feedback-summary-info h3 {
    margin: 0 0 5px;
    font-size: 27px;
    font-weight: 700;
    color: #2c3330;
}

.feedback-summary-info p {
    margin: 0;
    color: #777;
    font-size: 13px;
}

/* SECTION HEADING */

.feedback-section-heading {
    display: flex;
    justify-content: space-between;
    align-items: center;
    gap: 15px;
    margin-bottom: 20px;
}

.feedback-section-heading h2 {
    margin: 0 0 5px;
    font-size: 22px;
    color: #2c3330;
}

.feedback-section-heading p {
    margin: 0;
    color: #777;
    font-size: 14px;
}

.feedback-total-label {
    color: #777;
    font-size: 13px;
    white-space: nowrap;
}

/* APPOINTMENT CARD */

.feedback-appointment-list {
    display: flex;
    flex-direction: column;
    gap: 22px;
}

.feedback-appointment-card {
    background: #fff;
    border: 1px solid #e8e8e8;
    border-radius: 15px;
    overflow: hidden;
    transition: .2s;
}

.feedback-appointment-card:hover {
    box-shadow: 0 8px 25px rgba(0,0,0,.05);
}

.feedback-appointment-header {
    display: flex;
    justify-content: space-between;
    align-items: center;
    gap: 15px;
    flex-wrap: wrap;
    padding: 22px;
    border-bottom: 1px solid #eee;
}

.feedback-appointment-heading {
    display: flex;
    align-items: center;
    gap: 15px;
}

.feedback-appointment-icon {
    width: 48px;
    height: 48px;
    min-width: 48px;
    display: flex;
    align-items: center;
    justify-content: center;
    background: #e8f4ec;
    color: #198754;
    border-radius: 13px;
    font-size: 20px;
}

.feedback-appointment-heading h3 {
    margin: 0 0 5px;
    font-size: 17px;
    color: #2c3330;
}

.feedback-appointment-heading p {
    margin: 0;
    font-size: 13px;
    color: #888;
}

/* STATUS */

.feedback-status {
    display: inline-flex;
    align-items: center;
    gap: 7px;
    padding: 7px 12px;
    border-radius: 30px;
    font-size: 12px;
    font-weight: 700;
}

.feedback-status.submitted {
    background: #eaf5ee;
    color: #287a4b;
}

.feedback-status.pending {
    background: #fff4e5;
    color: #a66a15;
}

/* APPOINTMENT DETAILS */

.feedback-appointment-details {
    display: flex;
    flex-wrap: wrap;
    gap: 30px;
    padding: 20px 22px;
    background: #fafcfb;
    border-bottom: 1px solid #eee;
}

.feedback-detail-item {
    display: flex;
    flex-direction: column;
    gap: 7px;
}

.feedback-detail-label {
    color: #888;
    font-size: 12px;
}

.feedback-detail-label i {
    margin-right: 6px;
    color: #198754;
}

.feedback-detail-value {
    color: #444;
    font-size: 14px;
    font-weight: 600;
}

/* CARD BODY */

.feedback-appointment-body {
    padding: 25px;
}

/* FORM */

.feedback-form-section {
    display: flex;
    flex-direction: column;
}

.feedback-form-title {
    display: block;
    color: #2c3330;
    font-size: 15px;
    font-weight: 700;
    margin-bottom: 7px;
}

.feedback-form-description {
    margin: 0 0 15px;
    color: #777;
    font-size: 13px;
    line-height: 1.6;
}

/* STAR INPUT */

.feedback-rating-input {
    display: flex;
    flex-direction: row-reverse;
    justify-content: flex-end;
    gap: 5px;
    margin-bottom: 25px;
}

.feedback-rating-input input {
    display: none;
}

.feedback-rating-input label {
    font-size: 38px;
    line-height: 1;
    color: #d5d5d5;
    cursor: pointer;
    transition: .2s;
    user-select: none;
}

.feedback-rating-input label:hover,
.feedback-rating-input label:hover ~ label,
.feedback-rating-input input:checked ~ label {
    color: #ffc107;
}

/* COMMENTS */

.feedback-comments-title {
    margin-bottom: 10px;
}

.feedback-comments-title span {
    display: inline-block;
    margin-left: 8px;
    font-size: 11px;
    font-weight: 500;
    color: #999;
}

.feedback-textarea {
    width: 100%;
    min-height: 140px;
    resize: vertical;
    padding: 14px;
    border: 1px solid #ddd;
    border-radius: 10px;
    background: #fff;
    color: #444;
    font: inherit;
    font-size: 14px;
    line-height: 1.7;
    box-sizing: border-box;
    transition: .2s;
}

.feedback-textarea:focus {
    outline: none;
    border-color: #198754;
    box-shadow: 0 0 0 3px rgba(25,135,84,.10);
}

.feedback-textarea::placeholder {
    color: #aaa;
}

.feedback-character-note {
    margin-top: 9px;
    font-size: 12px;
    color: #999;
    line-height: 1.5;
}

/* SUBMIT */

.feedback-form-footer {
    display: flex;
    justify-content: flex-end;
    margin-top: 20px;
}

.feedback-submit-button {
    display: inline-flex;
    align-items: center;
    justify-content: center;
    gap: 10px;
    padding: 12px 20px;
    background: #198754;
    color: #fff;
    border: none;
    border-radius: 10px;
    font-size: 14px;
    font-weight: 700;
    cursor: pointer;
    transition: .2s;
}

.feedback-submit-button:hover {
    background: #12663e;
    transform: translateY(-1px);
}

.feedback-submit-button:active {
    transform: translateY(0);
}

/* SUBMITTED VIEW */

.feedback-submitted-content {
    display: flex;
    flex-direction: column;
    gap: 25px;
}

.feedback-rating-display {
    display: flex;
    flex-direction: column;
    gap: 8px;
}

.feedback-rating-label,
.feedback-comments-label {
    font-size: 13px;
    font-weight: 700;
    color: #444;
}

.feedback-stars-display {
    font-size: 32px;
    color: #ffc107;
    letter-spacing: 3px;
}

.feedback-rating-number {
    color: #777;
    font-size: 13px;
}

.feedback-comments-section {
    display: flex;
    flex-direction: column;
    gap: 10px;
}

.feedback-comment-box {
    padding: 16px;
    background: #f6fbf8;
    border: 1px solid #e2eee6;
    border-radius: 10px;
    color: #555;
    font-size: 14px;
    line-height: 1.8;
    overflow-wrap: anywhere;
}

.feedback-no-comment {
    color: #999;
    font-size: 13px;
    font-style: italic;
}

.feedback-submission-date {
    color: #888;
    font-size: 12px;
}

.feedback-submission-date i {
    color: #198754;
    margin-right: 5px;
}

/* EMPTY STATE */

.feedback-empty-state {
    text-align: center;
    padding: 60px 20px;
    background: #fff;
    border: 1px solid #eee;
    border-radius: 14px;
}

.feedback-empty-icon {
    font-size: 45px;
    color: #b5c9bd;
    margin-bottom: 20px;
}

.feedback-empty-state h3 {
    margin: 0 0 10px;
    color: #444;
    font-size: 20px;
}

.feedback-empty-state p {
    color: #777;
    margin: 0;
    line-height: 1.7;
}

/* RESPONSIVE */

@media(max-width:900px) {

    .feedback-summary-grid {
        grid-template-columns: 1fr;
    }

}

@media(max-width:768px) {

    .feedback-intro-content {
        align-items: flex-start;
    }

    .feedback-intro-icon {
        width: 50px;
        height: 50px;
        min-width: 50px;
        font-size: 20px;
    }

    .feedback-appointment-header {
        align-items: flex-start;
    }

    .feedback-appointment-details {
        gap: 20px;
    }

    .feedback-section-heading {
        flex-direction: column;
        align-items: flex-start;
    }

    .feedback-appointment-body {
        padding: 20px;
    }

    .feedback-form-footer {
        justify-content: stretch;
    }

    .feedback-submit-button {
        width: 100%;
    }

}

</style>

<?php include __DIR__ . '/../includes/footer.php'; ?>
