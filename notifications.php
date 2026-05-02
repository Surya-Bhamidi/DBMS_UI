<?php
// ╔══════════════════════════════════════════════════════════════╗
// ║  EduSchedule — Automated Notification Service               ║
// ║  File: notifications.php                                    ║
// ║  Cron: */5 * * * * php /path/to/notifications.php          ║
// ╚══════════════════════════════════════════════════════════════╝

// ── Configuration ───────────────────────────────────────────────
define('DB_HOST', '127.0.0.1');
define('DB_USER', 'root');
define('DB_PASS', '');
define('DB_NAME', 'eduschedule');

// ── Gmail / SMTP Settings ────────────────────────────────────────
// Option A: Gmail SMTP (using PHPMailer if available, else mail())
define('GMAIL_FROM_EMAIL', 'your-app@gmail.com');       // ← Set your Gmail
define('GMAIL_FROM_NAME',  'EduSchedule');
define('GMAIL_APP_PASS',   'xxxx xxxx xxxx xxxx');      // ← Gmail App Password

// ── WhatsApp Business API (Meta Cloud API) ───────────────────────
define('WHATSAPP_PHONE_ID', 'YOUR_PHONE_NUMBER_ID');    // ← From Meta Developer
define('WHATSAPP_TOKEN',    'YOUR_BEARER_TOKEN');        // ← System user token

// ── DB Connection ────────────────────────────────────────────────
function db(): PDO {
    static $pdo = null;
    if ($pdo === null) {
        $dsn = 'mysql:host=' . DB_HOST . ';dbname=' . DB_NAME . ';charset=utf8mb4';
        $pdo = new PDO($dsn, DB_USER, DB_PASS, [
            PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        ]);
    }
    return $pdo;
}

function q(string $sql, array $params = []): array {
    $stmt = db()->prepare($sql);
    $stmt->execute($params);
    return $stmt->fetchAll();
}

function run(string $sql, array $params = []): int {
    $stmt = db()->prepare($sql);
    $stmt->execute($params);
    return (int) db()->lastInsertId() ?: $stmt->rowCount();
}

// ── Main Cron Logic ──────────────────────────────────────────────
function processReminders(): void {
    $now      = new DateTime();
    $in10min  = (clone $now)->modify('+10 minutes')->format('H:i:s');
    $in30min  = (clone $now)->modify('+30 minutes')->format('H:i:s');
    $today    = strtolower($now->format('l')); // e.g. 'monday'

    // Map day name to ENUM value
    $dayMap = ['monday'=>'Monday','tuesday'=>'Tuesday','wednesday'=>'Wednesday','thursday'=>'Thursday','friday'=>'Friday'];
    $dayEnum = $dayMap[$today] ?? null;
    if (!$dayEnum) { echo "[INFO] No classes on " . $now->format('l') . "\n"; return; }

    // ── 30-minute reminders ──
    $slots30 = q("
        SELECT b.booking_id, b.slot_id, b.student_id, b.sub_start_time,
               b.reason, b.reminder_30_sent,
               st.name AS student_name, st.email AS student_email,
               st.whatsapp AS student_whatsapp,
               f.name AS faculty_name, f.email AS faculty_email,
               s.day_of_week, s.start_time, s.end_time
        FROM BOOKING b
        JOIN STUDENT st ON st.student_id = b.student_id
        JOIN SLOT    s  ON s.slot_id     = b.slot_id
        JOIN FACULTY f  ON f.faculty_id  = s.faculty_id
        WHERE b.status IN ('confirmed','pending')
          AND s.day_of_week = ?
          AND b.sub_start_time = ?
          AND b.reminder_30_sent = 0
    ", [$dayEnum, $in30min]);

    foreach ($slots30 as $row) {
        sendReminder($row, 'reminder_30min');
        run("UPDATE BOOKING SET reminder_30_sent = 1 WHERE booking_id = ?", [$row['booking_id']]);
    }

    // ── 10-minute reminders ──
    $slots10 = q("
        SELECT b.booking_id, b.slot_id, b.student_id, b.sub_start_time,
               b.reason, b.reminder_10_sent,
               st.name AS student_name, st.email AS student_email,
               st.whatsapp AS student_whatsapp,
               f.name AS faculty_name, f.email AS faculty_email,
               s.day_of_week, s.start_time, s.end_time
        FROM BOOKING b
        JOIN STUDENT st ON st.student_id = b.student_id
        JOIN SLOT    s  ON s.slot_id     = b.slot_id
        JOIN FACULTY f  ON f.faculty_id  = s.faculty_id
        WHERE b.status IN ('confirmed','pending')
          AND s.day_of_week = ?
          AND b.sub_start_time = ?
          AND b.reminder_10_sent = 0
    ", [$dayEnum, $in10min]);

    foreach ($slots10 as $row) {
        sendReminder($row, 'reminder_10min');
        run("UPDATE BOOKING SET reminder_10_sent = 1 WHERE booking_id = ?", [$row['booking_id']]);
    }

    echo "[OK] Processed " . (count($slots30) + count($slots10)) . " reminders at " . $now->format('H:i:s') . "\n";
}

// ── Send a Reminder ──────────────────────────────────────────────
function sendReminder(array $row, string $type): void {
    $mins    = ($type === 'reminder_30min') ? 30 : 10;
    $subject = "⏰ Reminder: Office Hour in {$mins} min — EduSchedule";
    $body    = buildEmailBody($row, $type, $mins);

    // Send Email
    if (!empty($row['student_email'])) {
        $emailStatus = sendEmail($row['student_email'], $row['student_name'], $subject, $body);
        logNotification($row['booking_id'], 'email', $type, $row['student_email'], $emailStatus['ok'], $emailStatus['error'] ?? null);
    }

    // Send WhatsApp
    if (!empty($row['student_whatsapp'])) {
        $waMsg = "🎓 *EduSchedule Reminder*\n\n"
               . "Hi {$row['student_name']},\n"
               . "Your appointment with *{$row['faculty_name']}* is in *{$mins} minutes*!\n\n"
               . "📅 {$row['day_of_week']} · ⏰ " . substr($row['sub_start_time'], 0, 5) . "\n"
               . "📝 {$row['reason']}\n\n"
               . "_EduSchedule — Faculty Office Hours_";
        $waStatus = sendWhatsApp($row['student_whatsapp'], $waMsg);
        logNotification($row['booking_id'], 'whatsapp', $type, $row['student_whatsapp'], $waStatus['ok'], $waStatus['error'] ?? null);
    }
}

// ── Send Critical Alert (cancellation/reschedule) ────────────────
function sendCriticalAlert(int $bookingId, string $alertType, string $message): array {
    $row = db()->query("
        SELECT b.booking_id, b.student_id, b.reason, b.sub_start_time,
               st.name AS student_name, st.email AS student_email,
               st.whatsapp AS student_whatsapp,
               f.name AS faculty_name,
               s.day_of_week, s.start_time, s.end_time
        FROM BOOKING b
        JOIN STUDENT st ON st.student_id = b.student_id
        JOIN SLOT    s  ON s.slot_id     = b.slot_id
        JOIN FACULTY f  ON f.faculty_id  = s.faculty_id
        WHERE b.booking_id = {$bookingId}
    ")->fetch();

    if (!$row) return ['ok' => false, 'error' => 'Booking not found'];

    $icon     = $alertType === 'cancelled' ? '🚫' : '🔄';
    $label    = $alertType === 'cancelled' ? 'Cancellation Notice' : 'Rescheduled';
    $subject  = "{$icon} {$label}: {$row['faculty_name']} — EduSchedule";
    $body     = buildAlertBody($row, $alertType, $message);

    $results = [];

    // Email
    if (!empty($row['student_email'])) {
        $st = sendEmail($row['student_email'], $row['student_name'], $subject, $body);
        logNotification($bookingId, 'email', $alertType, $row['student_email'], $st['ok'], $st['error'] ?? null);
        $results['email'] = $st;
    }

    // WhatsApp
    if (!empty($row['student_whatsapp'])) {
        $waMsg = "{$icon} *EduSchedule — {$label}*\n\n"
               . "Hi {$row['student_name']},\n\n"
               . $message . "\n\n"
               . "Booking: *{$row['day_of_week']}* · " . substr($row['sub_start_time'], 0, 5) . "\n"
               . "Faculty: *{$row['faculty_name']}*\n\n"
               . "_EduSchedule — Faculty Office Hours_";
        $st = sendWhatsApp($row['student_whatsapp'], $waMsg);
        logNotification($bookingId, 'whatsapp', $alertType, $row['student_whatsapp'], $st['ok'], $st['error'] ?? null);
        $results['whatsapp'] = $st;
    }

    return $results;
}

// ── Email via PHP mail() (SMTP configured in php.ini) ───────────
function sendEmail(string $to, string $toName, string $subject, string $htmlBody): array {
    $fromEmail = GMAIL_FROM_EMAIL;
    $fromName  = GMAIL_FROM_NAME;

    // Try to send via cURL to Gmail SMTP if smtp_server available,
    // otherwise fall back to PHP mail()
    $headers  = "MIME-Version: 1.0\r\n";
    $headers .= "Content-Type: text/html; charset=UTF-8\r\n";
    $headers .= "From: {$fromName} <{$fromEmail}>\r\n";
    $headers .= "Reply-To: {$fromEmail}\r\n";
    $headers .= "X-Mailer: EduSchedule/2.0\r\n";

    try {
        $ok = mail($to, $subject, $htmlBody, $headers);
        return ['ok' => $ok, 'error' => $ok ? null : 'mail() returned false'];
    } catch (Throwable $e) {
        return ['ok' => false, 'error' => $e->getMessage()];
    }
}

// ── WhatsApp via Meta Cloud API ───────────────────────────────────
function sendWhatsApp(string $to, string $message): array {
    // Sanitize phone: remove spaces, dashes, leading +
    $phone = preg_replace('/[^0-9]/', '', $to);

    $payload = [
        'messaging_product' => 'whatsapp',
        'recipient_type'    => 'individual',
        'to'                => $phone,
        'type'              => 'text',
        'text'              => ['preview_url' => false, 'body' => $message],
    ];

    $url = 'https://graph.facebook.com/v20.0/' . WHATSAPP_PHONE_ID . '/messages';
    $ch  = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_POST           => true,
        CURLOPT_HTTPHEADER     => [
            'Content-Type: application/json',
            'Authorization: Bearer ' . WHATSAPP_TOKEN,
        ],
        CURLOPT_POSTFIELDS => json_encode($payload),
        CURLOPT_TIMEOUT    => 10,
    ]);
    $resp = curl_exec($ch);
    $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    $json = json_decode($resp, true);
    if ($code === 200 && isset($json['messages'])) {
        return ['ok' => true];
    }
    return ['ok' => false, 'error' => $json['error']['message'] ?? "HTTP {$code}"];
}

// ── Log Notification ─────────────────────────────────────────────
function logNotification(int $bookingId, string $channel, string $type, string $recipient, bool $ok, ?string $error): void {
    run("INSERT INTO NOTIFICATION_LOG (booking_id, channel, type, recipient, status, error_msg)
         VALUES (?, ?, ?, ?, ?, ?)",
        [$bookingId, $channel, $type, $recipient, $ok ? 'sent' : 'failed', $error]);
}

// ── Email Templates ───────────────────────────────────────────────
function buildEmailBody(array $row, string $type, int $mins): string {
    $time = substr($row['sub_start_time'], 0, 5);
    return <<<HTML
<!DOCTYPE html>
<html>
<head><meta charset="UTF-8"><style>
  body{font-family:'Segoe UI',sans-serif;background:#0a0a0a;color:#f0f0f0;padding:0;margin:0;}
  .wrap{max-width:560px;margin:0 auto;padding:32px 20px;}
  .card{background:#1a1a1a;border:1px solid #333;border-radius:16px;padding:28px;}
  .logo{font-size:22px;font-weight:700;color:#ff9100;margin-bottom:24px;}
  .badge{background:rgba(255,145,0,0.15);color:#ff9100;padding:6px 14px;border-radius:999px;font-size:12px;font-weight:700;display:inline-block;margin-bottom:16px;}
  h1{font-size:22px;margin:0 0 12px;color:#fff;}
  p{font-size:14px;color:#aaa;line-height:1.7;margin:0 0 16px;}
  .info{background:#0a0a0a;border-radius:10px;padding:16px;margin:16px 0;}
  .info-row{display:flex;justify-content:space-between;padding:6px 0;border-bottom:1px solid #222;font-size:13px;}
  .info-row:last-child{border-bottom:none;}
  .info-k{color:#777;}
  .info-v{color:#fff;font-weight:600;}
  .footer{font-size:11px;color:#555;text-align:center;margin-top:20px;}
</style></head>
<body><div class="wrap"><div class="card">
  <div class="logo">⏰ EduSchedule</div>
  <div class="badge">REMINDER — {$mins} MINUTES</div>
  <h1>Your appointment is coming up!</h1>
  <p>Hi <strong>{$row['student_name']}</strong>, your office hours session with <strong>{$row['faculty_name']}</strong> starts in <strong>{$mins} minutes</strong>.</p>
  <div class="info">
    <div class="info-row"><span class="info-k">Faculty</span><span class="info-v">{$row['faculty_name']}</span></div>
    <div class="info-row"><span class="info-k">Day</span><span class="info-v">{$row['day_of_week']}</span></div>
    <div class="info-row"><span class="info-k">Time</span><span class="info-v">{$time}</span></div>
    <div class="info-row"><span class="info-k">Topic</span><span class="info-v">{$row['reason']}</span></div>
  </div>
  <p style="font-size:12px;">Please join on time. If attending virtually, use the meeting link in your booking details.</p>
</div><div class="footer">EduSchedule · Faculty Office Hours Management · Auto-generated notification</div></div></body></html>
HTML;
}

function buildAlertBody(array $row, string $alertType, string $message): string {
    $icon  = $alertType === 'cancelled' ? '🚫' : '🔄';
    $label = $alertType === 'cancelled' ? 'Session Cancelled' : 'Session Rescheduled';
    $time  = substr($row['sub_start_time'], 0, 5);
    return <<<HTML
<!DOCTYPE html>
<html>
<head><meta charset="UTF-8"><style>
  body{font-family:'Segoe UI',sans-serif;background:#0a0a0a;color:#f0f0f0;padding:0;margin:0;}
  .wrap{max-width:560px;margin:0 auto;padding:32px 20px;}
  .card{background:#1a1a1a;border:1px solid #333;border-radius:16px;padding:28px;}
  .logo{font-size:22px;font-weight:700;color:#ff9100;margin-bottom:24px;}
  .badge{background:rgba(41,121,255,0.15);color:#5b8cff;padding:6px 14px;border-radius:999px;font-size:12px;font-weight:700;display:inline-block;margin-bottom:16px;}
  h1{font-size:22px;margin:0 0 12px;color:#fff;}
  p{font-size:14px;color:#aaa;line-height:1.7;margin:0 0 16px;}
  .alert{background:rgba(41,121,255,0.1);border:1px solid rgba(41,121,255,0.2);border-radius:10px;padding:16px;margin:16px 0;font-size:13px;color:#7aa4ff;}
  .footer{font-size:11px;color:#555;text-align:center;margin-top:20px;}
</style></head>
<body><div class="wrap"><div class="card">
  <div class="logo">{$icon} EduSchedule</div>
  <div class="badge">IMPORTANT UPDATE</div>
  <h1>{$label}</h1>
  <p>Hi <strong>{$row['student_name']}</strong>,</p>
  <div class="alert">{$message}</div>
  <p>Original booking: <strong>{$row['day_of_week']}</strong> at <strong>{$time}</strong> with <strong>{$row['faculty_name']}</strong>.</p>
  <p>Please log in to EduSchedule to view updated appointment details or reschedule.</p>
</div><div class="footer">EduSchedule · Faculty Office Hours Management · Auto-generated notification</div></div></body></html>
HTML;
}

// ── API Mode (called from index.php) ─────────────────────────────
if (isset($_GET['api'])) {
    header('Content-Type: application/json; charset=utf-8');
    $action = $_GET['action'] ?? '';

    if ($action === 'send_reminder' && isset($_GET['booking_id'])) {
        $results = processReminders();
        echo json_encode(['ok' => true, 'message' => 'Reminders processed']);
        exit;
    }

    if ($action === 'alert' && isset($_POST['booking_id'])) {
        $body      = json_decode(file_get_contents('php://input'), true) ?? [];
        $bookingId = (int)($body['booking_id'] ?? 0);
        $alertType = $body['type']    ?? 'cancelled';
        $message   = $body['message'] ?? 'Your session has been updated.';
        if (!$bookingId) { http_response_code(400); echo json_encode(['error' => 'booking_id required']); exit; }
        $results = sendCriticalAlert($bookingId, $alertType, $message);
        echo json_encode(['ok' => true, 'results' => $results]);
        exit;
    }

    if ($action === 'log') {
        $logs = q("SELECT nl.*, b.student_id FROM NOTIFICATION_LOG nl
                   LEFT JOIN BOOKING b ON b.booking_id = nl.booking_id
                   ORDER BY nl.sent_at DESC LIMIT 100");
        echo json_encode(['data' => $logs]);
        exit;
    }

    http_response_code(400);
    echo json_encode(['error' => 'Unknown action']);
    exit;
}

// ── Standalone Cron Mode ─────────────────────────────────────────
if (php_sapi_name() === 'cli') {
    echo "[EduSchedule Notification Cron] " . date('Y-m-d H:i:s') . "\n";
    processReminders();
    echo "[Done]\n";
}
