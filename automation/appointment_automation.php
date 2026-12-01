
<?php
/**
 * PLMUN GUIDANCE SYSTEM
 * Appointment System Notification Automation
 *
 * Tasks:
 * 1. Mark overdue pending/approved appointments as missed.
 * 2. Notify students when an appointment is marked missed.
 * 3. Send system notification approximately 24 hours before an appointment.
 * 4. Send system notification on appointment day.
 * 5. Prevent duplicate reminder notifications.
 *
 * Runs through Windows Task Scheduler using PHP CLI.
 */

date_default_timezone_set('Asia/Manila');

$baseDir = dirname(__DIR__);

require_once $baseDir . '/config/database.php';

if (!isset($conn) || !($conn instanceof mysqli)) {
    die("Database connection variable \$conn is not available.\n");
}

$conn->set_charset("utf8mb4");
$conn->query("SET time_zone = '+08:00'");

/* =========================================================
   LOGGING
========================================================= */

$logFile = __DIR__ . '/automation.log';

function automationLog($message)
{
    global $logFile;

    $timestamp = date('Y-m-d H:i:s');

    file_put_contents(
        $logFile,
        "[$timestamp] $message" . PHP_EOL,
        FILE_APPEND
    );
}

/* =========================================================
   PREVENT SIMULTANEOUS EXECUTION
========================================================= */

$lockFile = __DIR__ . '/automation.lock';
$lockHandle = fopen($lockFile, 'c');

if (!$lockHandle) {
    automationLog("ERROR: Unable to create lock file.");
    exit;
}

if (!flock($lockHandle, LOCK_EX | LOCK_NB)) {
    automationLog("Automation is already running. Skipping.");
    exit;
}

/* =========================================================
   NOTIFICATION HELPER
========================================================= */

function createNotification(
    mysqli $conn,
    int $userId,
    string $title,
    string $message,
    string $type,
    int $relatedId
) {
    $stmt = $conn->prepare("
        INSERT INTO notifications
        (
            user_id,
            notification_title,
            notification_message,
            notification_type,
            related_id,
            is_read,
            created_at
        )
        VALUES (?, ?, ?, ?, ?, 0, NOW())
    ");

    if (!$stmt) {
        throw new Exception(
            "Notification prepare error: " . $conn->error
        );
    }

    $stmt->bind_param(
        "isssi",
        $userId,
        $title,
        $message,
        $type,
        $relatedId
    );

    if (!$stmt->execute()) {
        throw new Exception(
            "Notification execution error: " . $stmt->error
        );
    }

    $stmt->close();
}

/* =========================================================
   AUTOMATION START
========================================================= */

automationLog("========== AUTOMATION STARTED ==========");

/* =========================================================
   1. MARK MISSED APPOINTMENTS AND NOTIFY STUDENTS
========================================================= */

try {

    $conn->begin_transaction();

    $missedQuery = "
        SELECT
            a.appointment_id,
            a.student_id,
            a.appointment_date,
            a.appointment_time,
            sp.user_id
        FROM appointments a
        INNER JOIN student_profiles sp
            ON a.student_id = sp.student_id
        WHERE a.status IN ('pending', 'approved')
          AND TIMESTAMP(a.appointment_date, a.appointment_time) < NOW()
        FOR UPDATE
    ";

    $result = $conn->query($missedQuery);

    if (!$result) {
        throw new Exception($conn->error);
    }

    $missedAppointments = [];

    while ($row = $result->fetch_assoc()) {
        $missedAppointments[] = $row;
    }

    $missedCount = 0;

    foreach ($missedAppointments as $appointment) {

        $appointmentId = (int)$appointment['appointment_id'];
        $userId = (int)$appointment['user_id'];

        $formattedDate = date(
            'F d, Y',
            strtotime($appointment['appointment_date'])
        );

        $formattedTime = date(
            'h:i A',
            strtotime($appointment['appointment_time'])
        );

        $title = "Appointment Marked as Missed";

        $message = "Your guidance appointment scheduled for "
            . "{$formattedDate} at {$formattedTime} has been marked "
            . "as missed because the scheduled time has passed.";

        createNotification(
            $conn,
            $userId,
            $title,
            $message,
            'appointment_missed',
            $appointmentId
        );

        $update = $conn->prepare("
            UPDATE appointments
            SET status = 'missed'
            WHERE appointment_id = ?
              AND status IN ('pending', 'approved')
        ");

        if (!$update) {
            throw new Exception($conn->error);
        }

        $update->bind_param("i", $appointmentId);

        if (!$update->execute()) {
            throw new Exception($update->error);
        }

        if ($update->affected_rows > 0) {
            $missedCount++;

            automationLog(
                "APPOINTMENT MARKED MISSED AND NOTIFIED: #"
                . $appointmentId
            );
        }

        $update->close();
    }

    $conn->commit();

    automationLog(
        "Missed appointments updated: {$missedCount}"
    );

} catch (Throwable $e) {

    $conn->rollback();

    automationLog(
        "MISSED APPOINTMENT ERROR: " . $e->getMessage()
    );
}

/* =========================================================
   2. APPROXIMATELY 24-HOUR REMINDERS
========================================================= */

/*
 * Task Scheduler runs every 15 minutes.
 *
 * Appointment window:
 * 23 hours 45 minutes to 24 hours 15 minutes from NOW.
 *
 * The existing reminder flag prevents duplicates.
 */

try {

    $oneDayQuery = "
        SELECT
            a.appointment_id,
            a.appointment_date,
            a.appointment_time,
            sp.user_id,
            sp.first_name,
            sp.last_name
        FROM appointments a
        INNER JOIN student_profiles sp
            ON a.student_id = sp.student_id
        INNER JOIN users u
            ON sp.user_id = u.user_id
        WHERE a.status = 'approved'
          AND u.account_status = 'active'
          AND a.reminder_1day_sent = 0
          AND TIMESTAMP(a.appointment_date, a.appointment_time)
              BETWEEN DATE_ADD(NOW(), INTERVAL 23 HOUR)
                  + INTERVAL 45 MINUTE
              AND DATE_ADD(NOW(), INTERVAL 24 HOUR)
                  + INTERVAL 15 MINUTE
    ";

    $result = $conn->query($oneDayQuery);

    if (!$result) {
        throw new Exception($conn->error);
    }

    while ($appointment = $result->fetch_assoc()) {

        $appointmentId = (int)$appointment['appointment_id'];
        $userId = (int)$appointment['user_id'];

        $studentName = trim(
            $appointment['first_name'] . ' '
            . $appointment['last_name']
        );

        $formattedDate = date(
            'F d, Y',
            strtotime($appointment['appointment_date'])
        );

        $formattedTime = date(
            'h:i A',
            strtotime($appointment['appointment_time'])
        );

        $title = "Upcoming Guidance Appointment";

        $message = "Hello {$studentName}, your guidance appointment "
            . "is scheduled for tomorrow, approximately 24 hours from "
            . "now, on {$formattedDate} at {$formattedTime}. "
            . "Please be prepared to attend your scheduled session.";

        $conn->begin_transaction();

        try {

            createNotification(
                $conn,
                $userId,
                $title,
                $message,
                'appointment_reminder_1day',
                $appointmentId
            );

            $update = $conn->prepare("
                UPDATE appointments
                SET reminder_1day_sent = 1,
                    reminder_1day_sent_at = NOW()
                WHERE appointment_id = ?
                  AND reminder_1day_sent = 0
                  AND status = 'approved'
            ");

            if (!$update) {
                throw new Exception($conn->error);
            }

            $update->bind_param("i", $appointmentId);

            if (!$update->execute()) {
                throw new Exception($update->error);
            }

            $update->close();

            $conn->commit();

            automationLog(
                "ONE-DAY SYSTEM REMINDER CREATED: Appointment #"
                . $appointmentId . " for " . $studentName
            );

        } catch (Throwable $e) {

            $conn->rollback();

            automationLog(
                "ONE-DAY REMINDER ERROR for Appointment #"
                . $appointmentId . ": " . $e->getMessage()
            );
        }
    }

} catch (Throwable $e) {

    automationLog(
        "ONE-DAY REMINDER QUERY ERROR: " . $e->getMessage()
    );
}

/* =========================================================
   3. SAME-DAY REMINDERS
========================================================= */

/*
 * Generates a reminder for approved appointments scheduled
 * for the current date, provided the appointment time
 * has not yet passed.
 */

try {

    $sameDayQuery = "
        SELECT
            a.appointment_id,
            a.appointment_date,
            a.appointment_time,
            sp.user_id,
            sp.first_name,
            sp.last_name
        FROM appointments a
        INNER JOIN student_profiles sp
            ON a.student_id = sp.student_id
        INNER JOIN users u
            ON sp.user_id = u.user_id
        WHERE a.status = 'approved'
          AND u.account_status = 'active'
          AND a.reminder_day_sent = 0
          AND a.appointment_date = CURDATE()
          AND TIMESTAMP(a.appointment_date, a.appointment_time) > NOW()
    ";

    $result = $conn->query($sameDayQuery);

    if (!$result) {
        throw new Exception($conn->error);
    }

    while ($appointment = $result->fetch_assoc()) {

        $appointmentId = (int)$appointment['appointment_id'];
        $userId = (int)$appointment['user_id'];

        $studentName = trim(
            $appointment['first_name'] . ' '
            . $appointment['last_name']
        );

        $formattedDate = date(
            'F d, Y',
            strtotime($appointment['appointment_date'])
        );

        $formattedTime = date(
            'h:i A',
            strtotime($appointment['appointment_time'])
        );

        $title = "Guidance Appointment Today";

        $message = "Hello {$studentName}, you have a guidance "
            . "appointment scheduled today, {$formattedDate}, "
            . "at {$formattedTime}. Please remember to attend "
            . "your scheduled session.";

        $conn->begin_transaction();

        try {

            createNotification(
                $conn,
                $userId,
                $title,
                $message,
                'appointment_reminder_day',
                $appointmentId
            );

            $update = $conn->prepare("
                UPDATE appointments
                SET reminder_day_sent = 1,
                    reminder_day_sent_at = NOW()
                WHERE appointment_id = ?
                  AND reminder_day_sent = 0
                  AND status = 'approved'
            ");

            if (!$update) {
                throw new Exception($conn->error);
            }

            $update->bind_param("i", $appointmentId);

            if (!$update->execute()) {
                throw new Exception($update->error);
            }

            $update->close();

            $conn->commit();

            automationLog(
                "SAME-DAY SYSTEM REMINDER CREATED: Appointment #"
                . $appointmentId . " for " . $studentName
            );

        } catch (Throwable $e) {

            $conn->rollback();

            automationLog(
                "SAME-DAY REMINDER ERROR for Appointment #"
                . $appointmentId . ": " . $e->getMessage()
            );
        }
    }

} catch (Throwable $e) {

    automationLog(
        "SAME-DAY REMINDER QUERY ERROR: " . $e->getMessage()
    );
}

/* =========================================================
   AUTOMATION END
========================================================= */

automationLog("========== AUTOMATION COMPLETED ==========");

flock($lockHandle, LOCK_UN);
fclose($lockHandle);

echo "Appointment notification automation completed.\n";
?>
