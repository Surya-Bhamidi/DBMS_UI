<?php
/**
 * EduSchedule Notification Service
 * Automatic WhatsApp (Twilio) + Gmail SMTP
 */
require_once __DIR__ . '/notif_config.php';

// ════════════════════════════════════════════════════
//  WHATSAPP — CallMeBot
// ════════════════════════════════════════════════════
function sendWhatsApp(string $toPhone, string $message, string $apiKey = ''): bool {
    // Normalize phone
    $toPhone = preg_replace('/[^0-9+]/', '', $toPhone);
    if (!str_starts_with($toPhone, '+')) {
        $toPhone = '+91' . ltrim($toPhone, '0');
    }

    if (!$apiKey) {
        error_log("[EduSchedule] WhatsApp SKIPPED for $toPhone — API Key not set");
        return false;
    }

    $url = "https://api.callmebot.com/whatsapp.php?phone=" . urlencode($toPhone) . "&text=" . urlencode($message) . "&apikey=" . urlencode($apiKey);

    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT        => 15,
        CURLOPT_SSL_VERIFYPEER => false,
    ]);
    $response = curl_exec($ch);
    $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $curlErr  = curl_error($ch);
    // curl_close($ch); // Deprecated in PHP 8.5

    if ($curlErr) {
        error_log("[EduSchedule] WhatsApp cURL error: $curlErr");
        return false;
    }

    $success = in_array($httpCode, [200, 201]);
    error_log("[EduSchedule] WhatsApp to $toPhone: HTTP $httpCode");
    return $success;
}

// ════════════════════════════════════════════════════
//  EMAIL — Gmail SMTP (TLS on port 587)
// ════════════════════════════════════════════════════
function sendEmail(string $toEmail, string $toName, string $subject, string $htmlBody): bool {
    if (!SMTP_APP_PASSWORD) {
        error_log("[EduSchedule] Email SKIPPED to $toEmail — no SMTP_APP_PASSWORD in notif_config.php");
        return false;
    }
    return smtpSendMail(SMTP_SENDER_EMAIL, $toEmail, $toName, $subject, $htmlBody);
}

function smtpSendMail(string $from, string $toEmail, string $toName, string $subject, string $htmlBody): bool {
    $host     = 'smtp.gmail.com';
    $port     = 587;
    $user     = SMTP_SENDER_EMAIL;
    $pass     = SMTP_APP_PASSWORD;
    $fromName = SMTP_SENDER_NAME;
    $boundary = 'edu_' . md5(uniqid());

    $errno = $errstr = '';
    $sock  = @fsockopen($host, $port, $errno, $errstr, 15);
    if (!$sock) {
        error_log("[EduSchedule] SMTP connect failed: $errstr ($errno)");
        return false;
    }
    stream_set_timeout($sock, 15);

    $ok    = true;
    $recv  = function() use ($sock) {
        $r = '';
        while ($l = fgets($sock, 512)) { $r .= $l; if (strlen($l) >= 4 && $l[3] === ' ') break; }
        return trim($r);
    };
    $send  = function(string $cmd, string $expect) use ($sock, $recv, &$ok) {
        fwrite($sock, "$cmd\r\n");
        $r = ($recv)();
        if (!str_starts_with($r, $expect)) {
            error_log("[EduSchedule] SMTP expected $expect got: $r");
            $ok = false;
        }
        return $r;
    };

    ($recv)();                                          // greeting
    ($send)("EHLO localhost",            '250');
    ($send)("STARTTLS",                  '220');
    stream_socket_enable_crypto($sock, true, STREAM_CRYPTO_METHOD_TLS_CLIENT);
    ($send)("EHLO localhost",            '250');
    ($send)("AUTH LOGIN",                '334');
    ($send)(base64_encode($user),        '334');
    ($send)(base64_encode($pass),        '235');
    ($send)("MAIL FROM:<$from>",         '250');
    ($send)("RCPT TO:<$toEmail>",        '250');
    ($send)("DATA",                      '354');

    $encodedFrom    = "=?UTF-8?B?" . base64_encode($fromName)  . "?=";
    $encodedTo      = "=?UTF-8?B?" . base64_encode($toName)    . "?=";
    $encodedSubject = "=?UTF-8?B?" . base64_encode($subject)   . "?=";
    $plainText      = wordwrap(strip_tags(str_replace(['<br>','<br/>','<br />'],"\n",$htmlBody)), 76, "\n");

    $headers = implode("\r\n", [
        "From: $encodedFrom <$from>",
        "To: $encodedTo <$toEmail>",
        "Subject: $encodedSubject",
        "MIME-Version: 1.0",
        "Content-Type: multipart/alternative; boundary=\"$boundary\"",
        "X-Mailer: EduSchedule/1.0",
    ]);

    $body = "--$boundary\r\nContent-Type: text/plain; charset=UTF-8\r\n\r\n$plainText\r\n"
          . "--$boundary\r\nContent-Type: text/html; charset=UTF-8\r\n\r\n$htmlBody\r\n"
          . "--$boundary--";

    fwrite($sock, "$headers\r\n\r\n$body\r\n.\r\n");
    $resp = ($recv)();
    if (!str_starts_with($resp, '250')) { $ok = false; error_log("[EduSchedule] SMTP DATA failed: $resp"); }
    fwrite($sock, "QUIT\r\n");
    fclose($sock);

    error_log("[EduSchedule] Email to $toEmail: " . ($ok ? 'SENT ✓' : 'FAILED ✗'));
    return $ok;
}

// ════════════════════════════════════════════════════
//  NOTIFY FACULTY — student booked a slot
// ════════════════════════════════════════════════════
function notifyFacultyBooking(array $booking): array {
    if (empty($booking)) return ['email'=>false,'whatsapp'=>false];

    $pdo    = db();
    $slotId = (int)($booking['slot_id'] ?? 0);
    $fac    = $pdo->query("
        SELECT f.name, f.email, f.phone FROM FACULTY f
        JOIN SLOT s ON s.faculty_id = f.faculty_id
        WHERE s.slot_id = $slotId LIMIT 1"
    )->fetch(PDO::FETCH_ASSOC);
    if (!$fac) return ['email'=>false,'whatsapp'=>false];

    $stuName = $booking['student_name'] ?? 'A student';
    $rollNo  = $booking['roll_no']      ?? '';
    $day     = $booking['day_of_week']  ?? '';
    $time    = substr($booking['booking_time'] ?? $booking['sub_start_time'] ?? '', 0, 5);
    $reason  = $booking['reason']       ?? '';
    $mt      = ($booking['meeting_type'] ?? 'offline') === 'online'
             ? '📹 Online (Video Call)' : '🏫 Offline (In-Person)';
    $appUrl  = 'http://localhost:8000/index.html';
    $bid     = $booking['booking_id']   ?? 0;

    // ── Email ────────────────────────────────
    $subject = "📚 New Appointment Request — $stuName ($rollNo)";
    $html = emailTemplate($subject, "New Appointment Request",
        "Dear <strong>{$fac['name']}</strong>,<br><br>
        <strong>$stuName</strong> ($rollNo) has requested an appointment.<br><br>
        <table style='border-collapse:collapse;width:100%;'>
          <tr style='background:#f8f9fa'><td style='padding:10px;font-weight:700;'>📅 Day</td><td style='padding:10px;'>$day</td></tr>
          <tr><td style='padding:10px;font-weight:700;'>⏰ Time</td><td style='padding:10px;'>$time</td></tr>
          <tr style='background:#f8f9fa'><td style='padding:10px;font-weight:700;'>🤝 Mode</td><td style='padding:10px;'>$mt</td></tr>
          <tr><td style='padding:10px;font-weight:700;'>📝 Reason</td><td style='padding:10px;'>$reason</td></tr>
        </table>",
        $appUrl, "✓ Open EduSchedule to Approve"
    );
    $emailOk = sendEmail($fac['email'], $fac['name'], $subject, $html);

    // ── WhatsApp ─────────────────────────────
    $waMsg = "📚 *EduSchedule — New Request*\n\n"
           . "👤 *$stuName* ($rollNo) wants an appointment\n"
           . "📅 $day  ⏰ $time\n"
           . "🤝 $mt\n"
           . "📝 $reason\n\n"
           . "👉 Approve at: $appUrl";

    // Use the faculty's stored phone, or fall back to config constant
    $facPhone = $fac['phone'] ?? '';
    if (!$facPhone || $facPhone === WA_TEACHER_PHONE || str_ends_with(WA_TEACHER_PHONE, substr(preg_replace('/\D/','',$facPhone), -10))) {
        $facPhone = WA_TEACHER_PHONE;
    }
    $waOk = sendWhatsApp($facPhone, $waMsg, CALLMEBOT_TEACHER_APIKEY);

    logNotif($bid, 'faculty', 'email',    $subject, $emailOk ? 'sent' : 'failed');
    logNotif($bid, 'faculty', 'whatsapp', $waMsg,   $waOk    ? 'sent' : 'failed');
    return ['email'=>$emailOk, 'whatsapp'=>$waOk];
}

// ════════════════════════════════════════════════════
//  NOTIFY STUDENT — faculty approved / cancelled
// ════════════════════════════════════════════════════
function notifyStudentApproved(array $booking, string $status = 'confirmed'): array {
    if (empty($booking)) return ['email'=>false,'whatsapp'=>false];

    $pdo = db();
    $sid = (int)($booking['student_id'] ?? 0);
    $stu = $pdo->query("SELECT name, email, phone FROM STUDENT WHERE student_id = $sid LIMIT 1")->fetch(PDO::FETCH_ASSOC);
    if (!$stu) return ['email'=>false,'whatsapp'=>false];

    $approved = $status === 'confirmed';
    $icon     = $approved ? '✅' : '❌';
    $word     = $approved ? 'Approved' : 'Cancelled';
    $facName  = $booking['faculty_name'] ?? 'Your Faculty';
    $day      = $booking['day_of_week']  ?? '';
    $time     = substr($booking['booking_time'] ?? $booking['sub_start_time'] ?? '', 0, 5);
    $mt       = ($booking['meeting_type'] ?? 'offline') === 'online'
              ? '📹 Online (Video Call via Jitsi)' : '🏫 Offline (In-Person)';
    $appUrl   = 'http://localhost:8000/index.html';
    $bid      = (int)($booking['booking_id'] ?? 0);

    // ── Email ────────────────────────────────
    $subject = "$icon Appointment $word — $facName";
    $color   = $approved ? '#059669' : '#dc2626';
    $next    = $approved
        ? '<br><strong>Next:</strong> ' . (str_contains($mt,'Online') ? 'Check Video Sessions in the portal.' : 'Visit the faculty office at the scheduled time.')
        : '<br>You may book another available slot.';
    $html = emailTemplate($subject, "Appointment $word",
        "Dear <strong>{$stu['name']}</strong>,<br><br>
        Your appointment with <strong>$facName</strong> is
        <strong style='color:$color;'>$word</strong>.<br><br>
        <table style='border-collapse:collapse;width:100%;'>
          <tr style='background:#f8f9fa'><td style='padding:10px;font-weight:700;'>👩‍🏫 Faculty</td><td style='padding:10px;'>$facName</td></tr>
          <tr><td style='padding:10px;font-weight:700;'>📅 Day</td><td style='padding:10px;'>$day</td></tr>
          <tr style='background:#f8f9fa'><td style='padding:10px;font-weight:700;'>⏰ Time</td><td style='padding:10px;'>$time</td></tr>
          <tr><td style='padding:10px;font-weight:700;'>🤝 Mode</td><td style='padding:10px;'>$mt</td></tr>
        </table>$next",
        $appUrl, "View My Bookings →"
    );
    $emailOk = sendEmail($stu['email'], $stu['name'], $subject, $html);

    // ── WhatsApp ─────────────────────────────
    $waMsg = "$icon *EduSchedule — Appointment $word!*\n\n"
           . "👩‍🏫 *$facName*\n"
           . "📅 $day  ⏰ $time\n"
           . "🤝 $mt\n\n"
           . ($approved ? "✨ See you there!\n$appUrl" : "Book another slot: $appUrl");

    $stuPhone = $stu['phone'] ?? WA_STUDENT_PHONE;
    if (!$stuPhone) $stuPhone = WA_STUDENT_PHONE;
    $waOk = sendWhatsApp($stuPhone, $waMsg, CALLMEBOT_STUDENT_APIKEY);

    logNotif($bid, 'student', 'email',    $subject, $emailOk ? 'sent' : 'failed');
    logNotif($bid, 'student', 'whatsapp', $waMsg,   $waOk    ? 'sent' : 'failed');
    return ['email'=>$emailOk, 'whatsapp'=>$waOk];
}

// ════════════════════════════════════════════════════
//  EMAIL HTML TEMPLATE
// ════════════════════════════════════════════════════
function emailTemplate(string $title, string $heading, string $body, string $btnUrl='', string $btnText=''): string {
    $btn = $btnUrl
        ? "<div style='text-align:center;margin:28px 0;'><a href='$btnUrl'
            style='display:inline-block;background:linear-gradient(135deg,#6366f1,#8b5cf6);color:#fff;
            padding:14px 32px;border-radius:50px;text-decoration:none;font-weight:700;font-size:15px;
            font-family:Arial,sans-serif;'>$btnText</a></div>" : '';
    return "<!DOCTYPE html><html><head><meta charset='UTF-8'></head>
<body style='margin:0;padding:0;background:#f1f5f9;font-family:Arial,sans-serif;'>
<div style='max-width:580px;margin:40px auto;background:#fff;border-radius:20px;overflow:hidden;box-shadow:0 4px 24px rgba(0,0,0,.1);'>
  <div style='background:linear-gradient(135deg,#0f0d1a,#1e1b4b);padding:32px;text-align:center;'>
    <div style='color:#eab308;font-size:12px;letter-spacing:3px;font-weight:700;'>● EduSchedule</div>
    <div style='color:#fff;font-size:22px;font-weight:800;margin-top:10px;'>$heading</div>
  </div>
  <div style='padding:32px 36px;color:#334155;line-height:1.75;font-size:15px;'>$body$btn</div>
  <div style='background:#f8fafc;padding:18px 36px;text-align:center;color:#94a3b8;font-size:12px;border-top:1px solid #e2e8f0;'>
    EduSchedule — Academic Appointment Portal · Automated notification
  </div>
</div></body></html>";
}

// ════════════════════════════════════════════════════
//  LOG
// ════════════════════════════════════════════════════
function logNotif(int $bookingId, string $recipient, string $channel, string $message, string $status='pending'): void {
    try {
        db()->prepare("INSERT INTO NOTIFICATION_LOG (booking_id,recipient,channel,message,status) VALUES(?,?,?,?,?)")
           ->execute([$bookingId ?: null, $recipient, $channel, substr($message,0,1000), $status]);
    } catch(Exception $e) { /* silent */ }
}
