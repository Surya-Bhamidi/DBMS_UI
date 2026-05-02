<?php
// ╔══════════════════════════════════════════════════════════════╗
// ║  EduSchedule — Google OAuth 2.0 Callback Handler           ║
// ║  File: google_oauth.php                                     ║
// ║  Redirect URI: http://localhost:8000/google_oauth.php       ║
// ╚══════════════════════════════════════════════════════════════╝

session_start();

// ── Google OAuth Credentials ─────────────────────────────────────
// Create at console.cloud.google.com → Enable Calendar API + Gmail API
define('GOOGLE_CLIENT_ID',     'YOUR_GOOGLE_CLIENT_ID.apps.googleusercontent.com');
define('GOOGLE_CLIENT_SECRET', 'YOUR_GOOGLE_CLIENT_SECRET');
define('GOOGLE_REDIRECT_URI',  'http://localhost:8000/google_oauth.php');

// ── DB Config ────────────────────────────────────────────────────
define('DB_HOST', '127.0.0.1');
define('DB_USER', 'root');
define('DB_PASS', '');
define('DB_NAME', 'eduschedule');

function db(): PDO {
    static $pdo = null;
    if ($pdo === null) {
        $dsn = 'mysql:host=' . DB_HOST . ';dbname=' . DB_NAME . ';charset=utf8mb4';
        $pdo = new PDO($dsn, DB_USER, DB_PASS, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
    }
    return $pdo;
}

// ── Step 1: Redirect to Google ───────────────────────────────────
if (isset($_GET['action']) && $_GET['action'] === 'auth') {
    $_SESSION['oauth_booking_id']  = $_GET['booking_id']  ?? null;
    $_SESSION['oauth_user_role']   = $_GET['user_role']   ?? 'student';
    $_SESSION['oauth_user_ref_id'] = $_GET['user_ref_id'] ?? null;

    $params = http_build_query([
        'client_id'     => GOOGLE_CLIENT_ID,
        'redirect_uri'  => GOOGLE_REDIRECT_URI,
        'response_type' => 'code',
        'scope'         => 'https://www.googleapis.com/auth/calendar.events https://www.googleapis.com/auth/userinfo.email',
        'access_type'   => 'offline',
        'prompt'        => 'consent',
        'state'         => $_SESSION['oauth_booking_id'] . '|' . $_SESSION['oauth_user_role'] . '|' . $_SESSION['oauth_user_ref_id'],
    ]);
    header('Location: https://accounts.google.com/o/oauth2/auth?' . $params);
    exit;
}

// ── Step 2: Handle Callback ──────────────────────────────────────
if (isset($_GET['code'])) {
    $code = $_GET['code'];
    [$bookingId, $userRole, $userRefId] = explode('|', $_GET['state'] ?? '||');

    // Exchange code for tokens
    $tokenResp = curl_post('https://oauth2.googleapis.com/token', [
        'code'          => $code,
        'client_id'     => GOOGLE_CLIENT_ID,
        'client_secret' => GOOGLE_CLIENT_SECRET,
        'redirect_uri'  => GOOGLE_REDIRECT_URI,
        'grant_type'    => 'authorization_code',
    ]);

    if (!isset($tokenResp['access_token'])) {
        jsonError('Failed to exchange code for token: ' . json_encode($tokenResp));
    }

    $accessToken  = $tokenResp['access_token'];
    $refreshToken = $tokenResp['refresh_token'] ?? null;
    $expiresIn    = $tokenResp['expires_in'] ?? 3600;
    $expiresAt    = date('Y-m-d H:i:s', time() + $expiresIn);

    // Store tokens
    $stmt = db()->prepare("INSERT INTO GOOGLE_TOKENS (user_role, user_ref_id, access_token, refresh_token, expires_at)
                           VALUES (?,?,?,?,?)
                           ON DUPLICATE KEY UPDATE access_token=?, refresh_token=?, expires_at=?");
    $stmt->execute([$userRole, $userRefId, $accessToken, $refreshToken, $expiresAt,
                    $accessToken, $refreshToken, $expiresAt]);

    // Now create the Calendar event if booking_id was passed
    if ($bookingId) {
        $result = createCalendarEvent((int)$bookingId, $accessToken);
        outputCloseWindow($result);
    } else {
        outputCloseWindow(['message' => 'Google account connected!', 'ok' => true]);
    }
    exit;
}

// ── Step 3: Create Calendar Event ────────────────────────────────
if (isset($_GET['action']) && $_GET['action'] === 'create_event' && isset($_GET['booking_id'])) {
    $bookingId = (int)$_GET['booking_id'];
    $userRole  = $_GET['user_role']   ?? 'student';
    $userRefId = (int)($_GET['user_ref_id'] ?? 0);

    // Try to get stored token
    $tokenRow = db()->query("SELECT * FROM GOOGLE_TOKENS WHERE user_role = '{$userRole}' AND user_ref_id = {$userRefId}")->fetch();
    if (!$tokenRow) {
        jsonError('No Google token. Authorize first.');
    }

    $accessToken = $tokenRow['access_token'];

    // Refresh if expired
    if ($tokenRow['refresh_token'] && strtotime($tokenRow['expires_at']) < time() + 60) {
        $refreshed = curl_post('https://oauth2.googleapis.com/token', [
            'client_id'     => GOOGLE_CLIENT_ID,
            'client_secret' => GOOGLE_CLIENT_SECRET,
            'refresh_token' => $tokenRow['refresh_token'],
            'grant_type'    => 'refresh_token',
        ]);
        if (isset($refreshed['access_token'])) {
            $accessToken = $refreshed['access_token'];
            $expAt = date('Y-m-d H:i:s', time() + ($refreshed['expires_in'] ?? 3600));
            db()->prepare("UPDATE GOOGLE_TOKENS SET access_token=?, expires_at=? WHERE user_role=? AND user_ref_id=?")
                ->execute([$accessToken, $expAt, $userRole, $userRefId]);
        }
    }

    $result = createCalendarEvent($bookingId, $accessToken);
    header('Content-Type: application/json');
    echo json_encode($result);
    exit;
}

// ── Create Event Helper ──────────────────────────────────────────
function createCalendarEvent(int $bookingId, string $accessToken): array {
    $pdo = db();
    $row = $pdo->query("
        SELECT b.booking_id, b.sub_start_time, b.reason, b.meeting_link,
               st.name AS student_name, st.email AS student_email,
               f.name AS faculty_name, f.email AS faculty_email,
               s.day_of_week, s.start_time, s.end_time
        FROM BOOKING b
        JOIN STUDENT st ON st.student_id = b.student_id
        JOIN SLOT    s  ON s.slot_id     = b.slot_id
        JOIN FACULTY f  ON f.faculty_id  = s.faculty_id
        WHERE b.booking_id = {$bookingId}
    ")->fetch();

    if (!$row) return ['ok' => false, 'error' => 'Booking not found'];

    // Calculate event date (next occurrence of the day)
    $dayMap = ['Monday'=>1,'Tuesday'=>2,'Wednesday'=>3,'Thursday'=>4,'Friday'=>5];
    $targetDow = $dayMap[$row['day_of_week']] ?? 1;
    $today = (int)date('N'); // 1=Mon … 7=Sun
    $diff  = ($targetDow - $today + 7) % 7;
    if ($diff === 0) $diff = 7; // next week if today
    $eventDate = date('Y-m-d', strtotime("+{$diff} days"));

    $startDt = $eventDate . 'T' . $row['sub_start_time'];
    // Calc end: sub_start + (slot_duration / capacity)
    $slotMins  = (strtotime($row['end_time']) - strtotime($row['start_time'])) / 60;
    $endSub    = date('H:i:s', strtotime($row['sub_start_time']) + $slotMins * 60 / max(1, 1));
    $endDt     = $eventDate . 'T' . $endSub;

    $description = "Office Hours Appointment\n\n"
                 . "Student: {$row['student_name']}\n"
                 . "Faculty: {$row['faculty_name']}\n"
                 . "Topic: {$row['reason']}\n"
                 . ($row['meeting_link'] ? "\nMeeting Link: {$row['meeting_link']}" : '');

    $event = [
        'summary'     => "📚 Office Hours: {$row['faculty_name']}",
        'description' => $description,
        'location'    => $row['meeting_link'] ? 'Virtual (Jitsi Meet)' : 'Faculty Office',
        'start'       => ['dateTime' => $startDt, 'timeZone' => 'Asia/Kolkata'],
        'end'         => ['dateTime' => $endDt,   'timeZone' => 'Asia/Kolkata'],
        'attendees'   => [
            ['email' => $row['student_email'], 'displayName' => $row['student_name']],
            ['email' => $row['faculty_email'], 'displayName' => $row['faculty_name']],
        ],
        'reminders'   => [
            'useDefault' => false,
            'overrides'  => [
                ['method' => 'email', 'minutes' => 30],
                ['method' => 'popup', 'minutes' => 10],
            ],
        ],
    ];
    if ($row['meeting_link']) {
        $event['conferenceData'] = [
            'entryPoints' => [['entryPointType' => 'video', 'uri' => $row['meeting_link'], 'label' => 'Join Meeting']],
        ];
    }

    $ch = curl_init('https://www.googleapis.com/calendar/v3/calendars/primary/events?sendUpdates=all');
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_POST           => true,
        CURLOPT_HTTPHEADER     => ['Content-Type: application/json', 'Authorization: Bearer ' . $accessToken],
        CURLOPT_POSTFIELDS     => json_encode($event),
    ]);
    $resp = curl_exec($ch);
    $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    $json = json_decode($resp, true);
    if ($code === 200 && isset($json['id'])) {
        // Store event ID on the booking
        $pdo->prepare("UPDATE BOOKING SET google_event_id = ? WHERE booking_id = ?")->execute([$json['id'], $bookingId]);
        return ['ok' => true, 'event_id' => $json['id'], 'event_link' => $json['htmlLink'] ?? ''];
    }
    return ['ok' => false, 'error' => $json['error']['message'] ?? "HTTP {$code}"];
}

// ── Helpers ──────────────────────────────────────────────────────
function curl_post(string $url, array $data): array {
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_POST           => true,
        CURLOPT_POSTFIELDS     => http_build_query($data),
        CURLOPT_HTTPHEADER     => ['Content-Type: application/x-www-form-urlencoded'],
    ]);
    $resp = curl_exec($ch);
    curl_close($ch);
    return json_decode($resp, true) ?? [];
}

function jsonError(string $msg): void {
    header('Content-Type: application/json');
    http_response_code(400);
    echo json_encode(['ok' => false, 'error' => $msg]);
    exit;
}

function outputCloseWindow(array $data): void {
    $json = json_encode($data);
    echo <<<HTML
<!DOCTYPE html>
<html>
<head><title>EduSchedule — Google Connected</title></head>
<body>
<script>
  if (window.opener) {
    window.opener.postMessage({type:'google_oauth_done', data:{$json}}, '*');
    window.close();
  } else {
    document.body.innerHTML = '<p style="font-family:sans-serif;text-align:center;padding:40px;">✅ Google Calendar connected! You can close this window.</p>';
  }
</script>
</body>
</html>
HTML;
}
