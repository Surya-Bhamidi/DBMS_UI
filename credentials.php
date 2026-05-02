<?php
error_reporting(E_ALL);
ini_set('display_errors', 1);

define('DB_HOST', '127.0.0.1');
define('DB_USER', 'root');
define('DB_PASS', '');
define('DB_NAME', 'eduschedule');

try {
    $dsn = 'mysql:host=' . DB_HOST . ';dbname=' . DB_NAME . ';charset=utf8mb4';
    $pdo = new PDO($dsn, DB_USER, DB_PASS, [
        PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    ]);
} catch (Exception $e) {
    die("Database connection failed: " . $e->getMessage());
}

// Reset passwords to a known default for all students/faculty who don't have one set up
$defaultPassword = 'password123';
$defaultHash = password_hash($defaultPassword, PASSWORD_DEFAULT);

$pdo->exec("UPDATE STUDENT SET password_hash = '$defaultHash' WHERE password_hash IS NULL");
$pdo->exec("UPDATE FACULTY SET password_hash = '$defaultHash' WHERE password_hash IS NULL");

$admin = $pdo->query("SELECT * FROM ADMIN LIMIT 1")->fetch();
$students = $pdo->query("SELECT * FROM STUDENT ORDER BY student_id ASC")->fetchAll();
$faculty = $pdo->query("SELECT * FROM FACULTY ORDER BY faculty_id ASC")->fetchAll();
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>System Credentials</title>
    <style>
        body { font-family: 'Segoe UI', Tahoma, Geneva, Verdana, sans-serif; background: #faf8f4; color: #333; padding: 40px; }
        h1 { color: #0f0d0b; margin-top: 0; }
        .card { background: #fff; border: 1px solid #eaeaea; padding: 25px; border-radius: 12px; margin-bottom: 30px; box-shadow: 0 8px 30px rgba(0,0,0,0.06); }
        table { width: 100%; border-collapse: collapse; margin-top: 15px; }
        th, td { padding: 12px 15px; text-align: left; border-bottom: 1px solid #f0f0f0; }
        th { background: #fbfbfc; text-transform: uppercase; font-size: 13px; color: #666; font-weight: 600; letter-spacing: 0.5px; }
        td { font-size: 14px; }
        code { background: #f0f0f0; padding: 4px 8px; border-radius: 4px; font-family: monospace; color: #c04040; }
        .btn { display: inline-block; padding: 12px 24px; background: #0f0d0b; color: #fff; text-decoration: none; border-radius: 8px; font-weight: 600; transition: background 0.2s; }
        .btn:hover { background: #2a2520; }
    </style>
</head>
<body>
    <h1>EduSchedule Test Credentials</h1>
    <p>Use the following accounts to access the system. Any newly added students or faculty will show up here dynamically.</p>
    
    <div class="card">
        <h2>Admin Account</h2>
        <table>
            <tr><th>Account Type</th><th>Username / ID</th><th>Password</th></tr>
            <tr>
                <td>Administrator</td>
                <td><strong><?php echo htmlspecialchars($admin['username'] ?? ''); ?></strong></td>
                <td><code>admin</code></td>
            </tr>
        </table>
    </div>

    <div class="card">
        <h2>Faculty Accounts</h2>
        <p style="font-size: 13px; color: #666;">These are the faculty members available in the system.</p>
        <table>
            <tr><th>Name</th><th>Email (User ID)</th><th>Designation</th><th>Password</th></tr>
            <?php foreach($faculty as $f): ?>
            <tr>
                <td><?php echo htmlspecialchars($f['name']); ?></td>
                <td><strong><?php echo htmlspecialchars($f['email']); ?></strong></td>
                <td><?php echo htmlspecialchars($f['designation']); ?></td>
                <td><code>password123</code></td>
            </tr>
            <?php endforeach; ?>
        </table>
    </div>

    <div class="card">
        <h2>Student Accounts</h2>
        <p style="font-size: 13px; color: #666;">These are the students available in the system.</p>
        <table>
            <tr><th>Name</th><th>Roll No (User ID)</th><th>Department</th><th>Password</th></tr>
            <?php foreach($students as $s): ?>
            <tr>
                <td><?php echo htmlspecialchars($s['name']); ?></td>
                <td><strong><?php echo htmlspecialchars($s['roll_no']); ?></strong></td>
                <td><?php echo htmlspecialchars($s['dept']); ?></td>
                <td><code>password123</code></td>
            </tr>
            <?php endforeach; ?>
        </table>
    </div>
    
    <div style="margin-top:30px; text-align: center;">
        <a href="index.html" class="btn">Go to Login Portal</a>
    </div>
</body>
</html>
