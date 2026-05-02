<?php
ini_set('display_errors', '0');
error_reporting(E_ALL);
ini_set('log_errors', '1');
// ╔══════════════════════════════════════════════════════════════╗
// ║  EduSchedule — REST API Backend (PHP + MySQL)               ║
// ║  File: api/index.php                                        ║
// ║  Place this at your server root inside /api/               ║
// ╚══════════════════════════════════════════════════════════════╝

// ── Static File Support (for PHP Built-In Server) ─────────────────
if (php_sapi_name() === 'cli-server') {
    $file = __DIR__ . parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
    if (is_file($file)) {
        return false; // Serve static file
    }
}

// ── DB Config ────────────────────────────────────────────────────
define('DB_HOST', '127.0.0.1');
define('DB_USER', 'root');        // ← change to your MySQL user
define('DB_PASS', '');            // ← change to your MySQL password
define('DB_NAME', 'eduschedule');
define('WEEKLY_LIMIT', 3);
define('GEMINI_API_KEY', 'AIzaSyCejOws-hqkDN5fLn-8Ee4OXn5y5toVIfg');

// ── New Feature API Keys (configure as needed) ───────────────────
define('SMTP_PASS_CFG',     '');            // ← Gmail App Password (16 chars)
require_once __DIR__ . '/notify.php';

// ── CORS + Headers ───────────────────────────────────────────────
header('Content-Type: application/json; charset=utf-8');
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: GET, POST, PUT, DELETE, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type, Authorization');

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') { http_response_code(204); exit; }

// ── DB Connection ────────────────────────────────────────────────
function db(): PDO {
    static $pdo = null;
    if ($pdo === null) {
        try {
            $dsn = 'mysql:host=' . DB_HOST . ';dbname=' . DB_NAME . ';charset=utf8mb4';
            $pdo = new PDO($dsn, DB_USER, DB_PASS, [
                PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                PDO::ATTR_EMULATE_PREPARES   => false,
            ]);
        } catch (PDOException $e) {
            resp(500, ['error' => 'Database connection failed: ' . $e->getMessage()]);
        }
    }
    return $pdo;
}

// ── Helpers ──────────────────────────────────────────────────────
function resp(int $code, array $data): void {
    http_response_code($code);
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
    exit;
}

function body(): array {
    $raw = file_get_contents('php://input');
    return json_decode($raw, true) ?? [];
}

function q(string $sql, array $params = []): array {
    $stmt = db()->prepare($sql);
    $stmt->execute($params);
    return $stmt->fetchAll();
}

function qOne(string $sql, array $params = []): ?array {
    $rows = q($sql, $params);
    return $rows[0] ?? null;
}

function run(string $sql, array $params = []): int {
    $stmt = db()->prepare($sql);
    $stmt->execute($params);
    $lid = (int) db()->lastInsertId();
    return $lid > 0 ? $lid : $stmt->rowCount();
}

// ── Router ───────────────────────────────────────────────────────
$method = $_SERVER['REQUEST_METHOD'];
$path   = trim(parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH), '/');
$parts  = explode('/', $path);
// Expect: api/<resource>[/<id>]
$resource = $parts[1] ?? '';
$id       = isset($parts[2]) && is_numeric($parts[2]) ? (int)$parts[2] : null;

match ($resource) {
    'faculty'       => routeFaculty($method, $id),
    'students'      => routeStudents($method, $id),
    'slots'         => routeSlots($method, $id),
    'bookings'      => routeBookings($method, $id),
    'stats'         => routeStats($method),
    'calendar'      => routeCalendar($method),
    'demand'        => routeDemand($method),
    'weekly'        => routeWeekly($method),
    'auth'          => routeAuth($method, $parts[2] ?? null),
    'ai'            => routeAI($method, $parts[2] ?? null),
    'meetings'      => routeMeetings($method, $id, $parts[2] ?? null),
    'notifications' => routeNotifications($method, $parts[2] ?? null),
    'profile'       => routeProfile($method),
    'notif-setup'   => routeNotifSetup($method),
    'test-email'    => routeTestEmail($method),
    default         => resp(404, ['error' => "Unknown endpoint: $resource"])
};

// ════════════════════════════════════════════════════════
//  AUTH (LOGIN & SETUP)
// ════════════════════════════════════════════════════════
function routeAuth(string $method, ?string $action): void {
    if ($method === 'PUT' && $action === 'password') {
        changePassword();
        return;
    }
    if ($method !== 'POST') resp(405, ['error' => 'Method not allowed']);
    match ($action) {
        'login' => loginUser(),
        'setup' => setupUser(),
        default => resp(404, ['error' => 'Unknown auth action'])
    };
}

function loginUser(): void {
    $b = body();
    $role = $b['role'] ?? '';
    $user_id = $b['user_id'] ?? '';
    $password = $b['password'] ?? '';

    if (!$role || !$user_id || !$password) resp(400, ['error' => 'Role, User ID, and Password required.']);

    if ($role === 'admin') {
        $user = qOne("SELECT * FROM ADMIN WHERE username = ?", [$user_id]);
        if (!$user) resp(401, ['error' => 'Invalid admin credentials']);
        if (!password_verify($password, $user['password_hash'])) resp(401, ['error' => 'Invalid password']);
        unset($user['password_hash']);
        resp(200, ['message' => 'Login successful', 'user' => $user, 'role' => 'admin']);
    } 
    elseif ($role === 'faculty') {
        $user = qOne("SELECT * FROM FACULTY WHERE email = ?", [$user_id]);
        if (!$user) resp(401, ['error' => 'Faculty member not found. User ID should be Email.']);
        if ($user['password_hash'] === null) {
            resp(200, ['require_setup' => true, 'role' => 'faculty', 'id' => $user['faculty_id']]);
        }
        if (!password_verify($password, $user['password_hash'])) resp(401, ['error' => 'Invalid password']);
        $mustChange = (int)($user['must_change_password'] ?? 0);
        unset($user['password_hash']);
        resp(200, ['message' => 'Login successful', 'user' => $user, 'role' => 'faculty', 'must_change_password' => $mustChange]);
    } 
    elseif ($role === 'student') {
        $user = qOne("SELECT * FROM STUDENT WHERE roll_no = ?", [$user_id]);
        if (!$user) resp(401, ['error' => 'Student not found. User ID should be Roll No.']);
        if ($user['password_hash'] === null) {
            resp(200, ['require_setup' => true, 'role' => 'student', 'id' => $user['student_id']]);
        }
        if (!password_verify($password, $user['password_hash'])) resp(401, ['error' => 'Invalid password']);
        $mustChange = (int)($user['must_change_password'] ?? 0);
        unset($user['password_hash']);
        resp(200, ['message' => 'Login successful', 'user' => $user, 'role' => 'student', 'must_change_password' => $mustChange]);
    } else {
        resp(400, ['error' => 'Invalid role']);
    }
}

function setupUser(): void {
    $b = body();
    $role = $b['role'] ?? '';
    $id = $b['id'] ?? '';
    $new_pass = $b['new_password'] ?? '';

    if (!$role || !$id || !$new_pass) resp(400, ['error' => 'Role, ID, and New Password required']);
    
    $hash = password_hash($new_pass, PASSWORD_DEFAULT);

    if ($role === 'faculty') {
        $user = qOne("SELECT * FROM FACULTY WHERE faculty_id = ?", [$id]);
        if (!$user) resp(404, ['error' => 'User not found']);
        if ($user['password_hash'] !== null) resp(400, ['error' => 'Password already set. Please login normally.']);
        run("UPDATE FACULTY SET password_hash = ? WHERE faculty_id = ?", [$hash, $id]);
        resp(200, ['message' => 'Password setup complete. Please login again.']);
    } 
    elseif ($role === 'student') {
        $user = qOne("SELECT * FROM STUDENT WHERE student_id = ?", [$id]);
        if (!$user) resp(404, ['error' => 'User not found']);
        if ($user['password_hash'] !== null) resp(400, ['error' => 'Password already set. Please login normally.']);
        run("UPDATE STUDENT SET password_hash = ? WHERE student_id = ?", [$hash, $id]);
        resp(200, ['message' => 'Password setup complete. Please login again.']);
    } else {
        resp(400, ['error' => 'Invalid role for setup']);
    }
}

function changePassword(): void {
    $b = body();
    $role = $b['role'] ?? '';
    $id = $b['id'] ?? '';
    $old_pass = $b['old_password'] ?? '';
    $new_pass = $b['new_password'] ?? '';

    if (!$role || !$id || !$old_pass || !$new_pass) resp(400, ['error' => 'All fields required.']);

    if ($role === 'faculty') {
        $user = qOne("SELECT * FROM FACULTY WHERE faculty_id = ?", [$id]);
        if (!$user) resp(404, ['error' => 'User not found']);
        if (!password_verify($old_pass, $user['password_hash'])) resp(401, ['error' => 'Incorrect current password.']);
        $hash = password_hash($new_pass, PASSWORD_DEFAULT);
        run("UPDATE FACULTY SET password_hash = ?, must_change_password = 0 WHERE faculty_id = ?", [$hash, $id]);
        resp(200, ['message' => 'Password updated successfully.']);
    } elseif ($role === 'student') {
        $user = qOne("SELECT * FROM STUDENT WHERE student_id = ?", [$id]);
        if (!$user) resp(404, ['error' => 'User not found']);
        if (!password_verify($old_pass, $user['password_hash'])) resp(401, ['error' => 'Incorrect current password.']);
        $hash = password_hash($new_pass, PASSWORD_DEFAULT);
        run("UPDATE STUDENT SET password_hash = ?, must_change_password = 0 WHERE student_id = ?", [$hash, $id]);
        resp(200, ['message' => 'Password updated successfully.']);
    } elseif ($role === 'admin') {
        $user = qOne("SELECT * FROM ADMIN WHERE admin_id = ?", [$id]);
        if (!$user) resp(404, ['error' => 'Admin not found']);
        if (!password_verify($old_pass, $user['password_hash'])) resp(401, ['error' => 'Incorrect current password.']);
        $hash = password_hash($new_pass, PASSWORD_DEFAULT);
        run("UPDATE ADMIN SET password_hash = ? WHERE admin_id = ?", [$hash, $id]);
        resp(200, ['message' => 'Password updated successfully.']);
    } else {
        resp(400, ['error' => 'Invalid role']);
    }
}

// ════════════════════════════════════════════════════════
//  FACULTY
// ════════════════════════════════════════════════════════
function routeFaculty(string $method, ?int $id): void {
    match ($method) {
        'GET'  => $id ? getFacultyOne($id) : getFacultyAll(),
        'POST' => addFaculty(),
        'DELETE' => deleteFaculty($id),
        default => resp(405, ['error' => 'Method not allowed'])
    };
}

function getFacultyAll(): void {
    $rows = q("
        SELECT f.*,
               COUNT(DISTINCT s.slot_id)  AS slot_count,
               COUNT(DISTINCT b.booking_id) AS booking_count
        FROM   FACULTY f
        LEFT JOIN SLOT    s ON s.faculty_id = f.faculty_id
        LEFT JOIN BOOKING b ON b.slot_id    = s.slot_id AND b.status = 'confirmed'
        GROUP  BY f.faculty_id
        ORDER  BY f.name
    ");
    resp(200, ['data' => $rows]);
}

function getFacultyOne(int $id): void {
    $fac = qOne("SELECT * FROM FACULTY WHERE faculty_id = ?", [$id]);
    if (!$fac) resp(404, ['error' => 'Faculty not found']);
    $slots = q("SELECT * FROM v_slot_detail WHERE faculty_id = ? AND is_active = 1", [$id]);
    resp(200, ['data' => $fac, 'slots' => $slots]);
}

// ── Password Generator ───────────────────────────────────────────
function generateDefaultPassword(string $name, string $dob, string $phone): string {
    // First 4 chars of name (letters only, lowercase)
    $namePart  = strtolower(preg_replace('/[^a-zA-Z]/', '', $name));
    $namePart  = str_pad(substr($namePart, 0, 4), 4, 'x');
    // 4-digit birth year
    $year      = substr(str_replace(['-', '/'], '', $dob), 0, 4);
    if (strlen($year) < 4) $year = '2000';
    // First and last digit of phone (digits only)
    $digits    = preg_replace('/\D/', '', $phone);
    $firstDig  = $digits[0] ?? '0';
    $lastDig   = $digits[strlen($digits) - 1] ?? '0';
    return $namePart . '@' . $year . $firstDig . $lastDig;
}

function addFaculty(): void {
    $b = body();
    $required = ['name','dept','email','designation'];
    foreach ($required as $f) {
        if (empty($b[$f])) resp(400, ['error' => "Field '$f' is required."]);
    }
    if (!filter_var($b['email'], FILTER_VALIDATE_EMAIL))
        resp(400, ['error' => 'Invalid email address.']);

    $exist = qOne("SELECT faculty_id FROM FACULTY WHERE email = ?", [$b['email']]);
    if ($exist) resp(409, ['error' => 'A faculty member with that email already exists.']);

    $colors = ['#5b8cff','#7c5cfc','#3ecf8e','#f5a623','#ff5f6d','#00c9a7'];
    $color  = $colors[array_rand($colors)];

    // Auto-generate password if dob provided
    $plainPwd = null;
    $hashPwd  = null;
    if (!empty($b['dob']) && !empty($b['phone'])) {
        $plainPwd = generateDefaultPassword($b['name'], $b['dob'], $b['phone']);
        $hashPwd  = password_hash($plainPwd, PASSWORD_DEFAULT);
    }

    $mustChange = $plainPwd !== null ? 1 : 0;
    $newId = run(
        "INSERT INTO FACULTY (name, dept, email, phone, designation, avatar_color, password_hash, must_change_password) VALUES (?,?,?,?,?,?,?,?)",
        [$b['name'], $b['dept'], $b['email'], $b['phone'] ?? null, $b['designation'], $color, $hashPwd, $mustChange]
    );
    $row = qOne("SELECT * FROM FACULTY WHERE faculty_id = ?", [$newId]);
    unset($row['password_hash']);
    resp(201, [
        'message'        => 'Faculty added successfully.',
        'data'           => $row,
        'plain_password' => $plainPwd,
        'login_id'       => $b['email'],
    ]);
}

function deleteFaculty(?int $id): void {
    if (!$id) resp(400, ['error' => 'faculty_id required.']);
    $fac = qOne("SELECT faculty_id FROM FACULTY WHERE faculty_id = ?", [$id]);
    if (!$fac) resp(404, ['error' => 'Faculty not found.']);
    run("DELETE FROM FACULTY WHERE faculty_id = ?", [$id]);
    resp(200, ['message' => 'Faculty deleted successfully.']);
}

// ════════════════════════════════════════════════════════
//  STUDENTS
// ════════════════════════════════════════════════════════
function routeStudents(string $method, ?int $id): void {
    match ($method) {
        'GET'  => $id ? getStudentOne($id) : getStudentsAll(),
        'POST' => addStudent(),
        'DELETE' => deleteStudent($id),
        default => resp(405, ['error' => 'Method not allowed'])
    };
}

function getStudentsAll(): void {
    $rows = q("
        SELECT s.*,
               COUNT(b.booking_id) AS confirmed_bookings
        FROM   STUDENT s
        LEFT JOIN BOOKING b ON b.student_id = s.student_id AND b.status = 'confirmed'
        GROUP  BY s.student_id
        ORDER  BY s.name
    ");
    resp(200, ['data' => $rows]);
}

function getStudentOne(int $id): void {
    $stu = qOne("SELECT * FROM STUDENT WHERE student_id = ?", [$id]);
    if (!$stu) resp(404, ['error' => 'Student not found']);
    $bookings = q("SELECT * FROM v_booking_detail WHERE student_id = ? ORDER BY day_of_week, start_time", [$id]);
    resp(200, ['data' => $stu, 'bookings' => $bookings]);
}

function generateRollNo(string $dept): string {
    $deptCodes = [
        'Computer Science'   => 'CS',
        'Mathematics'        => 'MA',
        'Electrical Engg.'   => 'EE',
        'Mechanical Engg.'   => 'ME',
        'Physics'            => 'PH',
    ];
    $code = $deptCodes[$dept] ?? strtoupper(substr(preg_replace('/[^A-Za-z]/','',$dept),0,2));
    $year = date('y'); // 2-digit year e.g. 25
    // Count existing students in this dept to get next number
    $count = qOne("SELECT COUNT(*) AS n FROM STUDENT WHERE dept = ?", [$dept])['n'] ?? 0;
    $num   = str_pad($count + 1, 3, '0', STR_PAD_LEFT);
    // Ensure uniqueness
    $roll  = "{$code}{$year}B{$num}";
    $tries = 0;
    while (qOne("SELECT student_id FROM STUDENT WHERE roll_no = ?", [$roll]) && $tries < 50) {
        $num  = str_pad((int)$num + 1, 3, '0', STR_PAD_LEFT);
        $roll = "{$code}{$year}B{$num}";
        $tries++;
    }
    return $roll;
}

function addStudent(): void {
    $b = body();
    $required = ['name','dept','email','semester'];
    foreach ($required as $f) {
        if (empty($b[$f])) resp(400, ['error' => "Field '$f' is required."]);
    }
    if (!filter_var($b['email'], FILTER_VALIDATE_EMAIL))
        resp(400, ['error' => 'Invalid email address. Please enter a valid Gmail.']);
    if (!is_numeric($b['semester']) || $b['semester'] < 1 || $b['semester'] > 8)
        resp(400, ['error' => 'Semester must be between 1 and 8.']);

    $existEmail = qOne("SELECT student_id FROM STUDENT WHERE email = ?", [$b['email']]);
    if ($existEmail) resp(409, ['error' => 'This email is already registered.']);

    // Auto-generate roll number if not provided
    $rollNo = !empty($b['roll_no']) ? trim($b['roll_no']) : generateRollNo($b['dept']);
    $existRoll = qOne("SELECT student_id FROM STUDENT WHERE roll_no = ?", [$rollNo]);
    if ($existRoll) resp(409, ['error' => 'Roll number already registered.']);

    $colors = ['#5b8cff','#7c5cfc','#3ecf8e','#f5a623','#ff5f6d','#00c9a7'];
    $color  = $colors[array_rand($colors)];

    // Auto-generate password if dob provided
    $plainPwd = null;
    $hashPwd  = null;
    if (!empty($b['dob']) && !empty($b['phone'])) {
        $plainPwd = generateDefaultPassword($b['name'], $b['dob'], $b['phone']);
        $hashPwd  = password_hash($plainPwd, PASSWORD_DEFAULT);
    }

    $mustChange = $plainPwd !== null ? 1 : 0;
    $newId = run(
        "INSERT INTO STUDENT (name, dept, email, roll_no, semester, avatar_color, password_hash, phone, must_change_password) VALUES (?,?,?,?,?,?,?,?,?)",
        [$b['name'], $b['dept'], $b['email'], $rollNo, (int)$b['semester'], $color, $hashPwd, $b['phone'] ?? null, $mustChange]
    );
    $row = qOne("SELECT * FROM STUDENT WHERE student_id = ?", [$newId]);
    unset($row['password_hash']);
    resp(201, [
        'message'        => 'Student registered successfully.',
        'data'           => $row,
        'plain_password' => $plainPwd,
        'login_id'       => $rollNo,
        'auto_roll_no'   => $rollNo,
    ]);
}

function deleteStudent(?int $id): void {
    if (!$id) resp(400, ['error' => 'student_id required.']);
    $stu = qOne("SELECT student_id FROM STUDENT WHERE student_id = ?", [$id]);
    if (!$stu) resp(404, ['error' => 'Student not found.']);
    run("DELETE FROM STUDENT WHERE student_id = ?", [$id]);
    resp(200, ['message' => 'Student deleted successfully.']);
}

// ════════════════════════════════════════════════════════
//  SLOTS
// ════════════════════════════════════════════════════════
function routeSlots(string $method, ?int $id): void {
    match ($method) {
        'GET'    => $id ? getSlotOne($id) : getSlotsAll(),
        'POST'   => addSlot(),
        'DELETE' => deleteSlot($id),
        default  => resp(405, ['error' => 'Method not allowed'])
    };
}

function getSlotsAll(): void {
    $facultyId = isset($_GET['faculty_id']) ? (int)$_GET['faculty_id'] : null;
    $day       = $_GET['day']  ?? null;
    $dept      = $_GET['dept'] ?? null;

    $where  = ['is_active = 1'];
    $params = [];

    if ($facultyId) { $where[] = 'faculty_id = ?'; $params[] = $facultyId; }
    if ($day)       { $where[] = 'day_of_week = ?'; $params[] = $day; }
    if ($dept)      { $where[] = 'faculty_dept = ?'; $params[] = $dept; }

    $sql = "SELECT * FROM v_slot_detail WHERE " . implode(' AND ', $where)
          . " ORDER BY FIELD(day_of_week,'Monday','Tuesday','Wednesday','Thursday','Friday'), start_time";

    $rows = q($sql, $params);
    resp(200, ['data' => $rows]);
}

function getSlotOne(int $id): void {
    $slot = qOne("SELECT * FROM v_slot_detail WHERE slot_id = ?", [$id]);
    if (!$slot) resp(404, ['error' => 'Slot not found']);
    $bookings = q("SELECT * FROM v_booking_detail WHERE slot_id = ?", [$id]);
    resp(200, ['data' => $slot, 'bookings' => $bookings]);
}

function addSlot(): void {
    $b = body();
    $required = ['faculty_id','day_of_week','start_time','end_time','capacity'];
    foreach ($required as $f) {
        if (empty($b[$f])) resp(400, ['error' => "Field '$f' is required."]);
    }

    $validDays = ['Monday','Tuesday','Wednesday','Thursday','Friday'];
    if (!in_array($b['day_of_week'], $validDays))
        resp(400, ['error' => 'Invalid day_of_week.']);
    if ($b['start_time'] >= $b['end_time'])
        resp(400, ['error' => 'end_time must be after start_time.']);
    if ($b['capacity'] < 1 || $b['capacity'] > 30)
        resp(400, ['error' => 'capacity must be between 1 and 30.']);

    // Overlap check
    $overlap = qOne("
        SELECT slot_id FROM SLOT
        WHERE  faculty_id  = ?
          AND  day_of_week = ?
          AND  is_active   = 1
          AND  NOT (end_time <= ? OR start_time >= ?)
    ", [(int)$b['faculty_id'], $b['day_of_week'], $b['start_time'], $b['end_time']]);

    if ($overlap) resp(409, ['error' => 'This faculty already has an overlapping slot on that day.']);

    $newId = run(
        "INSERT INTO SLOT (faculty_id, day_of_week, start_time, end_time, capacity) VALUES (?,?,?,?,?)",
        [(int)$b['faculty_id'], $b['day_of_week'], $b['start_time'], $b['end_time'], (int)$b['capacity']]
    );
    $row = qOne("SELECT * FROM v_slot_detail WHERE slot_id = ?", [$newId]);
    resp(201, ['message' => 'Slot created successfully.', 'data' => $row]);
}

function deleteSlot(?int $id): void {
    if (!$id) resp(400, ['error' => 'slot_id required.']);
    $slot = qOne("SELECT slot_id FROM SLOT WHERE slot_id = ?", [$id]);
    if (!$slot) resp(404, ['error' => 'Slot not found.']);
    run("UPDATE SLOT SET is_active = 0 WHERE slot_id = ?", [$id]);
    resp(200, ['message' => 'Slot deactivated successfully.']);
}

// ════════════════════════════════════════════════════════
//  BOOKINGS
// ════════════════════════════════════════════════════════
function routeBookings(string $method, ?int $id): void {
    match ($method) {
        'GET'    => $id ? getBookingOne($id) : getBookingsAll(),
        'POST'   => createBooking(),
        'PUT'    => updateBooking($id),
        'DELETE' => cancelBooking($id),
        default  => resp(405, ['error' => 'Method not allowed'])
    };
}

function getBookingsAll(): void {
    $studentId = isset($_GET['student_id']) ? (int)$_GET['student_id'] : null;
    $slotId    = isset($_GET['slot_id'])    ? (int)$_GET['slot_id']    : null;
    $facultyId = isset($_GET['faculty_id']) ? (int)$_GET['faculty_id'] : null;
    $status    = $_GET['status'] ?? null;

    $where  = ['1=1'];
    $params = [];

    if ($studentId) { $where[] = 'student_id = ?'; $params[] = $studentId; }
    if ($slotId)    { $where[] = 'slot_id = ?';    $params[] = $slotId; }
    if ($status)    { $where[] = 'status = ?';     $params[] = $status; }

    $sql = "SELECT * FROM v_booking_detail WHERE " . implode(' AND ', $where)
         . " ORDER BY booked_on DESC";

    $rows = q($sql, $params);

    // Filter by faculty_id post-join (view doesn't expose faculty_id directly as column)
    if ($facultyId) {
        $slots = q("SELECT slot_id FROM SLOT WHERE faculty_id = ? AND is_active = 1", [$facultyId]);
        $slotIds = array_column($slots, 'slot_id');
        $rows = array_filter($rows, fn($r) => in_array($r['slot_id'], $slotIds));
        $rows = array_values($rows);
    }

    resp(200, ['data' => $rows]);
}

function getBookingOne(int $id): void {
    $b = qOne("SELECT * FROM v_booking_detail WHERE booking_id = ?", [$id]);
    if (!$b) resp(404, ['error' => 'Booking not found']);
    resp(200, ['data' => $b]);
}

function createBooking(): void {
    $b = body();
    $required = ['slot_id','student_id','sub_start_time','reason'];
    foreach ($required as $f) {
        if (empty($b[$f])) resp(400, ['error' => "Field '$f' is required."]);
    }

    $meetingType = in_array($b['meeting_type'] ?? '', ['offline','online']) ? $b['meeting_type'] : 'offline';

    // Call stored procedure
    $pdo  = db();
    $stmt = $pdo->prepare("CALL book_slot(?, ?, ?, ?, @p_booking_id, @p_error)");
    $stmt->execute([(int)$b['slot_id'], (int)$b['student_id'], $b['sub_start_time'], trim($b['reason'])]);
    $stmt->closeCursor();

    $result = $pdo->query("SELECT @p_booking_id AS booking_id, @p_error AS error_msg")->fetch();
    $newId  = (int)$result['booking_id'];
    $errMsg = $result['error_msg'];

    if ($errMsg) resp(422, ['error' => $errMsg]);

    // Persist meeting_type
    run("UPDATE BOOKING SET meeting_type = ? WHERE booking_id = ?", [$meetingType, $newId]);

    $booking = qOne("SELECT * FROM v_booking_detail WHERE booking_id = ?", [$newId]);

    // 🔔 Notify faculty about new booking request
    $notif = [];
    try { $notif = notifyFacultyBooking($booking ?? []); } catch(Exception $e) {}

    resp(201, [
        'message'  => 'Booking request sent! Awaiting faculty approval.',
        'data'     => $booking,
        'notify'   => $notif,
    ]);
}

function updateBooking(?int $id): void {
    if (!$id) resp(400, ['error' => 'booking_id required.']);
    $b      = body();
    $status = $b['status'] ?? null;
    if (!in_array($status, ['pending','confirmed','cancelled','completed']))
        resp(400, ['error' => "Invalid status. Must be: pending, confirmed, cancelled, or completed."]);

    $existing = qOne("SELECT * FROM BOOKING WHERE booking_id = ?", [$id]);
    if (!$existing) resp(404, ['error' => 'Booking not found.']);

    run("UPDATE BOOKING SET status = ? WHERE booking_id = ?", [$status, $id]);
    $updated = qOne("SELECT * FROM v_booking_detail WHERE booking_id = ?", [$id]);

    // 🔔 Notify student when faculty approves or cancels
    $notif = [];
    if (in_array($status, ['confirmed','cancelled'])) {
        try { $notif = notifyStudentApproved($updated ?? [], $status); } catch(Exception $e) {}
    }

    resp(200, [
        'message' => "Booking $status by faculty.",
        'data'    => $updated,
        'notify'  => $notif,
    ]);
}

function cancelBooking(?int $id): void {
    if (!$id) resp(400, ['error' => 'booking_id required.']);
    $existing = qOne("SELECT * FROM v_booking_detail WHERE booking_id = ?", [$id]);
    if (!$existing) resp(404, ['error' => 'Booking not found.']);
    run("UPDATE BOOKING SET status = 'cancelled' WHERE booking_id = ?", [$id]);
    $notif = [];
    try { $notif = notifyStudentApproved($existing, 'cancelled'); } catch(Exception $e) {}
    resp(200, ['message' => 'Booking cancelled.', 'notify' => $notif]);
}

// ════════════════════════════════════════════════════════
//  PROFILE UPDATE (email + phone)
// ════════════════════════════════════════════════════════
function routeProfile(string $method): void {
    if ($method !== 'PUT') resp(405, ['error' => 'Method not allowed']);
    $b    = body();
    $role = $b['role']    ?? null;
    $uid  = (int)($b['id'] ?? 0);
    $email = trim($b['email']  ?? '');
    $phone = trim($b['phone']  ?? '');
    if (!$role || !$uid) resp(400, ['error' => 'role and id required']);
    if ($role === 'faculty') {
        run("UPDATE FACULTY SET email=COALESCE(NULLIF(?,\'\'),email), phone=COALESCE(NULLIF(?,\'\'),phone) WHERE faculty_id=?", [$email,$phone,$uid]);
        $row = qOne("SELECT faculty_id AS id, name, email, phone, dept FROM FACULTY WHERE faculty_id=?",[$uid]);
    } elseif ($role === 'student') {
        run("UPDATE STUDENT SET email=COALESCE(NULLIF(?,\'\'),email), phone=COALESCE(NULLIF(?,\'\'),phone) WHERE student_id=?", [$email,$phone,$uid]);
        $row = qOne("SELECT student_id AS id, name, email, phone, dept FROM STUDENT WHERE student_id=?",[$uid]);
    } else { resp(400, ['error' => 'Invalid role']); return; }
    resp(200, ['message' => 'Profile updated successfully.', 'data' => $row]);
}

// ════════════════════════════════════════════════════════
//  STATS
// ════════════════════════════════════════════════════════
function routeStats(string $method): void {
    if ($method !== 'GET') resp(405, ['error' => 'Method not allowed']);

    $facultyId = isset($_GET['faculty_id']) ? (int)$_GET['faculty_id'] : null;

    if ($facultyId) {
        $totalSlots    = qOne("SELECT COUNT(*) AS n FROM SLOT WHERE is_active = 1 AND faculty_id = ?", [$facultyId])['n'];
        $slotIds       = array_column(q("SELECT slot_id FROM SLOT WHERE is_active = 1 AND faculty_id = ?", [$facultyId]), 'slot_id');
        if (count($slotIds) > 0) {
            $placeholders  = implode(',', array_fill(0, count($slotIds), '?'));
            $totalBookings = qOne("SELECT COUNT(*) AS n FROM BOOKING WHERE status = 'confirmed' AND slot_id IN ($placeholders)", $slotIds)['n'];
            $pending       = qOne("SELECT COUNT(*) AS n FROM BOOKING WHERE status = 'pending' AND slot_id IN ($placeholders)", $slotIds)['n'];
        } else {
            $totalBookings = 0;
            $pending = 0;
        }
        $totalCap      = qOne("SELECT COALESCE(SUM(capacity),0) AS n FROM SLOT WHERE is_active = 1 AND faculty_id = ?", [$facultyId])['n'];
    } else {
        $totalSlots    = qOne("SELECT COUNT(*) AS n FROM SLOT    WHERE is_active = 1")['n'];
        $totalBookings = qOne("SELECT COUNT(*) AS n FROM BOOKING WHERE status = 'confirmed'")['n'];
        $pending       = qOne("SELECT COUNT(*) AS n FROM BOOKING WHERE status = 'pending'")['n'];
        $totalCap      = qOne("SELECT COALESCE(SUM(capacity),0) AS n FROM SLOT WHERE is_active = 1")['n'];
    }

    $util          = $totalCap > 0 ? round($totalBookings / $totalCap * 100, 1) : 0;
    $facultyCount  = qOne("SELECT COUNT(*) AS n FROM FACULTY")['n'];
    $studentCount  = qOne("SELECT COUNT(*) AS n FROM STUDENT")['n'];

    resp(200, ['data' => [
        'total_slots'     => (int)$totalSlots,
        'total_bookings'  => (int)$totalBookings,
        'pending'         => (int)$pending,
        'utilization_pct' => $util,
        'total_faculty'   => (int)$facultyCount,
        'total_students'  => (int)$studentCount,
        'total_capacity'  => (int)$totalCap,
    ]]);
}

// ════════════════════════════════════════════════════════
//  CALENDAR (grouped by day)
// ════════════════════════════════════════════════════════
function routeCalendar(string $method): void {
    if ($method !== 'GET') resp(405, ['error' => 'Method not allowed']);
    $facultyId = isset($_GET['faculty_id']) ? (int)$_GET['faculty_id'] : null;

    $where  = 'is_active = 1';
    $params = [];
    if ($facultyId) { $where .= ' AND faculty_id = ?'; $params[] = $facultyId; }

    $rows = q("SELECT * FROM v_slot_detail WHERE $where
               ORDER BY FIELD(day_of_week,'Monday','Tuesday','Wednesday','Thursday','Friday'), start_time",
              $params);

    $grouped = [];
    foreach (['Monday','Tuesday','Wednesday','Thursday','Friday'] as $d) $grouped[$d] = [];
    foreach ($rows as $r) $grouped[$r['day_of_week']][] = $r;

    resp(200, ['data' => $grouped]);
}

// ════════════════════════════════════════════════════════
//  DEMAND (analytical)
// ════════════════════════════════════════════════════════
function routeDemand(string $method): void {
    if ($method !== 'GET') resp(405, ['error' => 'Method not allowed']);
    $facultyId = isset($_GET['faculty_id']) ? (int)$_GET['faculty_id'] : null;
    if ($facultyId) {
        $rows = q("SELECT * FROM v_slot_demand WHERE faculty_id = ? LIMIT 20", [$facultyId]);
    } else {
        $rows = q("SELECT * FROM v_slot_demand LIMIT 20");
    }
    resp(200, ['data' => $rows]);
}

// ════════════════════════════════════════════════════════
//  WEEKLY MULTI-BOOKERS (analytical)
// ════════════════════════════════════════════════════════
function routeWeekly(string $method): void {
    if ($method !== 'GET') resp(405, ['error' => 'Method not allowed']);
    $rows = q("SELECT * FROM v_weekly_multi_bookers");
    resp(200, ['data' => $rows]);
}

// ════════════════════════════════════════════════════════
//  AI FEATURES (Gemini)
// ════════════════════════════════════════════════════════
function routeAI(string $method, ?string $action): void {
    if ($method !== 'POST') resp(405, ['error' => 'Method not allowed']);
    match ($action) {
        'summarize'    => aiSummarize(),
        'suggest'      => aiSuggest(),
        'extract_slots'=> aiExtractSlots(),
        default        => resp(404, ['error' => 'Unknown AI action'])
    };
}

function callGemini(string $prompt): string {
    $url = 'https://generativelanguage.googleapis.com/v1beta/models/gemini-2.5-flash:generateContent?key=' . GEMINI_API_KEY;
    $data = [
        'contents' => [
            ['parts' => [['text' => $prompt]]]
        ],
        'generationConfig' => [
            'temperature' => 0.7,
            'maxOutputTokens' => 500,
        ]
    ];
    $ch = curl_init($url);
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_POST, true);
    curl_setopt($ch, CURLOPT_HTTPHEADER, ['Content-Type: application/json']);
    curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($data));
    $response = curl_exec($ch);
    $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    // curl_close($ch); // Deprecated in PHP 8.5

    if ($httpCode !== 200 || !$response) {
        return "AI Error: Could not generate response.";
    }

    $json = json_decode($response, true);
    if (isset($json['candidates'][0]['content']['parts'][0]['text'])) {
        return $json['candidates'][0]['content']['parts'][0]['text'];
    }
    return "AI Error: Unexpected response format.";
}

function aiSummarize(): void {
    $b = body();
    $reasons = $b['reasons'] ?? [];
    if (empty($reasons)) {
        resp(400, ['error' => 'No reasons provided.']);
    }

    $prompt = "You are an AI assistant for a university faculty office hours system. Summarize the following student appointment reasons into a short, concise, and professional bulleted list highlighting the key topics. Keep it under 100 words.\n\nReasons:\n" . implode("\n- ", $reasons);
    $summary = callGemini($prompt);

    resp(200, ['data' => $summary]);
}

function aiSuggest(): void {
    $b = body();
    $query = $b['query'] ?? '';
    $faculty = $b['faculty'] ?? [];
    
    if (empty($query) || empty($faculty)) {
        resp(400, ['error' => 'Query and faculty list are required.']);
    }

    $facultyList = "";
    foreach ($faculty as $f) {
        $facultyList .= "- ID: " . $f['faculty_id'] . ", " . $f['name'] . " (" . $f['dept'] . "): " . ($f['designation'] ?? '') . "\n";
    }

    $prompt = "You are an AI assistant for a university. A student is asking: '{$query}'. Based on the following list of available faculty members, suggest the best professor for the student to talk to. Keep your explanation very concise (under 50 words). Return the response strictly as a JSON object with two keys: \"explanation\" (your string explanation) and \"faculty_id\" (the integer ID of the best matched faculty, or null if no good match). Do not include any markdown formatting like ```json.\n\nFaculty List:\n{$facultyList}";
    $suggestion = callGemini($prompt);

    $parsed = json_decode(trim(str_replace(['```json', '```'], '', $suggestion)), true);
    if (json_last_error() === JSON_ERROR_NONE && is_array($parsed)) {
        resp(200, ['data' => $parsed]);
    }

    resp(200, ['data' => ['explanation' => $suggestion, 'faculty_id' => null]]);
}

function aiExtractSlots(): void {
    $b = body();
    $imageStr = $b['image'] ?? '';
    if (empty($imageStr)) {
        resp(400, ['error' => 'No image data provided.']);
    }

    $parts = explode(',', $imageStr);
    if (count($parts) < 2) {
        resp(400, ['error' => 'Invalid image format.']);
    }
    
    $mime = 'image/jpeg';
    if (preg_match('/data:(image\/[a-zA-Z0-9]+);base64/', $parts[0], $matches)) {
        $mime = $matches[1];
    }
    $base64Data = $parts[1];

    $prompt = "Extract the faculty timetable from the provided image. Output a JSON array of objects representing the office hour slots. Each object must strictly have three string fields: 'day_of_week' (full day name, e.g., 'Monday'), 'start_time' (in HH:MM format, e.g., '10:00'), and 'end_time' (in HH:MM format, e.g., '11:00'). Do not include any markdown formatting like ```json, just the raw JSON array.";

    $url = 'https://generativelanguage.googleapis.com/v1beta/models/gemini-2.5-flash:generateContent?key=' . GEMINI_API_KEY;
    $data = [
        'contents' => [
            [
                'parts' => [
                    ['text' => $prompt],
                    [
                        'inlineData' => [
                            'mimeType' => $mime,
                            'data' => $base64Data
                        ]
                    ]
                ]
            ]
        ],
        'generationConfig' => [
            'temperature' => 0.1,
        ]
    ];

    $ch = curl_init($url);
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_POST, true);
    curl_setopt($ch, CURLOPT_HTTPHEADER, ['Content-Type: application/json']);
    curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($data));
    $response = curl_exec($ch);
    $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    // curl_close($ch); // Deprecated in PHP 8.5

    if ($httpCode !== 200 || !$response) {
        resp(500, ['error' => 'AI Error: Could not parse image.']);
    }

    $json = json_decode($response, true);
    if (isset($json['candidates'][0]['content']['parts'][0]['text'])) {
        $text = $json['candidates'][0]['content']['parts'][0]['text'];
        $parsed = json_decode(trim(str_replace(['```json', '```'], '', $text)), true);
        if (json_last_error() === JSON_ERROR_NONE && is_array($parsed)) {
            resp(200, ['slots' => $parsed]);
        }
        resp(500, ['error' => 'Failed to parse AI response JSON.', 'raw' => $text]);
    }
    
    resp(500, ['error' => 'AI Error: Unexpected response format.']);
}

// ════════════════════════════════════════════════════════
//  MEETINGS (Jitsi Meet Video Conferencing)
// ════════════════════════════════════════════════════════
function routeMeetings(string $method, ?int $id, ?string $action): void {
    // /api/meetings/create  => POST, action='create'
    // /api/meetings/5       => POST/GET, id=5, action='5'
    // Normalize: if $id is null but $action is numeric, treat as id
    if ($id === null && is_numeric($action)) {
        $id     = (int)$action;
        $action = null;
    }
    if ($method === 'POST' && $action === 'create') { createMeeting(); return; }
    if ($method === 'GET'  && $id)                  { getMeeting($id); return; }
    if ($method === 'POST' && $id)                  { createMeetingForBooking($id); return; }
    resp(405, ['error' => 'Method not allowed. Use POST /api/meetings/{booking_id}']);
}

function createMeeting(): void {
    $b = body();
    $bookingId = (int)($b['booking_id'] ?? 0);
    if (!$bookingId) resp(400, ['error' => 'booking_id required']);
    createMeetingForBooking($bookingId);
}

function createMeetingForBooking(int $bookingId): void {
    $booking = qOne("SELECT booking_id, status FROM BOOKING WHERE booking_id = ?", [$bookingId]);
    if (!$booking) resp(404, ['error' => 'Booking not found']);

    // Generate a unique Jitsi room name (URL-safe)
    $roomName    = 'EduSchedule-BK' . $bookingId . '-' . substr(bin2hex(random_bytes(5)), 0, 8);
    $meetingLink = 'https://meet.jit.si/' . $roomName;

    // Try to persist the link (column may not exist yet if migration hasn't been run)
    try {
        run("UPDATE BOOKING SET meeting_link = ? WHERE booking_id = ?", [$meetingLink, $bookingId]);
    } catch (Throwable $e) {
        // Column doesn't exist — migration not yet run. Still return the link to the frontend.
        // The call will work; the link just won't be persisted.
    }

    // Try to fetch enriched booking info; fall back to minimal response
    $updated = null;
    try {
        $updated = qOne("
            SELECT b.booking_id, b.status, b.reason, b.sub_start_time,
                   st.name AS student_name, st.roll_no, st.email AS student_email,
                   f.name  AS faculty_name, f.dept  AS faculty_dept,
                   s.day_of_week, s.start_time, s.end_time
            FROM BOOKING b
            JOIN STUDENT st ON st.student_id = b.student_id
            JOIN SLOT    s  ON s.slot_id     = b.slot_id
            JOIN FACULTY f  ON f.faculty_id  = s.faculty_id
            WHERE b.booking_id = ?
        ", [$bookingId]);
    } catch (Throwable $e) {
        $updated = ['booking_id' => $bookingId];
    }

    resp(200, ['message' => 'Meeting created.', 'data' => [
        'meeting_link' => $meetingLink,
        'room_name'    => $roomName,
        'booking'      => $updated
    ]]);
}

function getMeeting(int $bookingId): void {
    $booking = qOne("SELECT booking_id, meeting_link, status FROM BOOKING WHERE booking_id = ?", [$bookingId]);
    if (!$booking) resp(404, ['error' => 'Booking not found']);
    resp(200, ['data' => $booking]);
}

// ════════════════════════════════════════════════════════
//  NOTIFICATIONS
// ════════════════════════════════════════════════════════
function routeNotifications(string $method, ?string $action): void {
    match ([$method, $action]) {
        ['GET',  'log']   => getNotificationLog(),
        ['POST', 'alert'] => sendAlert(),
        ['POST', 'cron']  => runCron(),
        default           => resp(404, ['error' => 'Unknown notification action'])
    };
}

function getNotificationLog(): void {
    $limit = isset($_GET['limit']) ? min((int)$_GET['limit'], 200) : 50;
    $rows = q("
        SELECT nl.*, b.student_id,
               st.name AS student_name, st.email AS student_email,
               f.name AS faculty_name,
               s.day_of_week, b.sub_start_time
        FROM NOTIFICATION_LOG nl
        LEFT JOIN BOOKING b  ON b.booking_id  = nl.booking_id
        LEFT JOIN STUDENT st ON st.student_id = b.student_id
        LEFT JOIN SLOT    s  ON s.slot_id     = b.slot_id
        LEFT JOIN FACULTY f  ON f.faculty_id  = s.faculty_id
        ORDER BY nl.sent_at DESC
        LIMIT {$limit}
    ");
    resp(200, ['data' => $rows]);
}

function sendAlert(): void {
    $b = body();
    $bookingId = (int)($b['booking_id'] ?? 0);
    $alertType = $b['type']    ?? 'cancelled';
    $message   = $b['message'] ?? 'Your session has been updated by your professor.';

    if (!$bookingId) resp(400, ['error' => 'booking_id required']);
    if (!in_array($alertType, ['cancelled','rescheduled'])) resp(400, ['error' => 'Invalid alert type']);

    $booking = qOne("
        SELECT b.*, st.name AS student_name, st.email AS student_email,
               st.whatsapp AS student_whatsapp,
               f.name AS faculty_name,
               s.day_of_week, s.start_time, s.end_time
        FROM BOOKING b
        JOIN STUDENT st ON st.student_id = b.student_id
        JOIN SLOT    s  ON s.slot_id     = b.slot_id
        JOIN FACULTY f  ON f.faculty_id  = s.faculty_id
        WHERE b.booking_id = ?
    ", [$bookingId]);
    if (!$booking) resp(404, ['error' => 'Booking not found']);

    $results = [];

    // Send WhatsApp
    if (!empty($booking['student_whatsapp'])) {
        $icon  = $alertType === 'cancelled' ? '🚫' : '🔄';
        $waMsg = "{$icon} *EduSchedule Alert*\n\nHi {$booking['student_name']},\n\n{$message}\n\nBooking: *{$booking['day_of_week']}* at " . substr($booking['sub_start_time'], 0, 5) . "\nFaculty: *{$booking['faculty_name']}*\n\n_EduSchedule_";
        $waResult = sendWhatsAppMsg($booking['student_whatsapp'], $waMsg);
        $results['whatsapp'] = $waResult;
        logNotif($bookingId, 'whatsapp', $alertType, $booking['student_email'], $waResult['ok']);
    }

    // Send Email (using PHP mail)
    if (!empty($booking['student_email'])) {
        $label   = $alertType === 'cancelled' ? 'Session Cancelled' : 'Session Rescheduled';
        $subject = "EduSchedule: {$label} — {$booking['faculty_name']}";
        $headers = "MIME-Version: 1.0\r\nContent-Type: text/plain; charset=UTF-8\r\nFrom: EduSchedule <" . GMAIL_FROM . ">\r\n";
        $body    = "Hi {$booking['student_name']},\n\n{$message}\n\nOriginal booking: {$booking['day_of_week']} at " . substr($booking['sub_start_time'], 0, 5) . " with {$booking['faculty_name']}.\n\nEduSchedule — Faculty Office Hours";
        $ok      = @mail($booking['student_email'], $subject, $body, $headers);
        $results['email'] = ['ok' => $ok];
        logNotif($bookingId, 'email', $alertType, $booking['student_email'], $ok);
    }

    resp(200, ['message' => 'Alert sent.', 'results' => $results]);
}

function runCron(): void {
    // Include and run the notifications cron logic
    if (file_exists(__DIR__ . '/notifications.php')) {
        ob_start();
        $_GET['api'] = true; $_GET['action'] = 'send_reminder';
        include __DIR__ . '/notifications.php';
        $output = ob_get_clean();
        resp(200, ['message' => 'Cron executed.', 'output' => $output]);
    } else {
        resp(500, ['error' => 'notifications.php not found']);
    }
}

function sendWhatsAppMsg(string $to, string $message): array {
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
        CURLOPT_HTTPHEADER     => ['Content-Type: application/json', 'Authorization: Bearer ' . WHATSAPP_TOKEN],
        CURLOPT_POSTFIELDS     => json_encode($payload),
        CURLOPT_TIMEOUT        => 10,
    ]);
    $resp = curl_exec($ch);
    $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    // curl_close($ch); // Deprecated in PHP 8.5
    $json = json_decode($resp, true);
    if ($code === 200 && isset($json['messages'])) return ['ok' => true];
    return ['ok' => false, 'error' => $json['error']['message'] ?? "HTTP {$code}"];
}
// logNotif is defined in notify.php

// ════════════════════════════════════════════════════════
//  NOTIFICATION SETUP — saves credentials to notif_config.php
// ════════════════════════════════════════════════════════
function routeNotifSetup(string $method): void {
    if ($method !== 'POST') resp(405, ['error' => 'Method not allowed']);
    $b           = body();
    $smtpPass    = trim($b['smtp_pass']     ?? '');
    $twilioSid   = trim($b['twilio_sid']    ?? '');
    $twilioToken = trim($b['twilio_token']  ?? '');
    $twilioFrom  = trim($b['twilio_from']   ?? '');

    $configFile = __DIR__ . '/notif_config.php';
    $current    = file_get_contents($configFile);
    if ($current === false) resp(500, ['ok' => false, 'error' => 'Cannot read config file']);

    $replace = function(string &$text, string $constName, string $value) {
        $text = preg_replace(
            "/define\('" . preg_quote($constName, '/') . "',\s*'[^']*'\)/",
            "define('$constName', '" . addslashes($value) . "')",
            $text
        );
    };

    if ($smtpPass)    $replace($current, 'SMTP_APP_PASSWORD', $smtpPass);
    if ($twilioSid)   $replace($current, 'TWILIO_ACCOUNT_SID',  $twilioSid);
    if ($twilioToken) $replace($current, 'TWILIO_AUTH_TOKEN',    $twilioToken);
    if ($twilioFrom) {
        if (!str_starts_with($twilioFrom, 'whatsapp:')) $twilioFrom = 'whatsapp:' . $twilioFrom;
        $replace($current, 'TWILIO_WA_FROM', $twilioFrom);
    }

    if (file_put_contents($configFile, $current) === false) {
        resp(500, ['ok' => false, 'error' => 'Could not write config file — check file permissions']);
    }
    resp(200, ['ok' => true, 'message' => 'Notification config saved! Notifications are now automatic.']);
}

// ════════════════════════════════════════════════════════
//  TEST EMAIL — sends a test email
// ════════════════════════════════════════════════════════
function routeTestEmail(string $method): void {
    if ($method !== 'POST') resp(405, ['error' => 'Method not allowed']);
    $b     = body();
    $email = trim($b['email'] ?? '');
    if (!$email) resp(400, ['ok' => false, 'error' => 'email required']);

    $html = emailTemplate(
        'EduSchedule Test Email',
        'Test Notification',
        "This is a test email from <strong>EduSchedule</strong>.<br><br>
         If you received this, your Gmail SMTP is configured correctly! 🎉<br><br>
         Automatic notifications are now active.",
        'http://localhost:8000/index.html',
        'Open EduSchedule →'
    );
    $ok = sendEmail($email, 'EduSchedule User', '✅ EduSchedule — Test Notification', $html);
    if ($ok) {
        resp(200, ['ok' => true, 'message' => 'Test email sent successfully!']);
    } else {
        resp(500, ['ok' => false, 'error' => 'Email failed. Check SMTP_APP_PASSWORD in notif_config.php']);
    }
}
// logNotif is defined in notify.php
