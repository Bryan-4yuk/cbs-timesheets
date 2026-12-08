<?php
/**
 * Demo data for CBS Timesheets — fictional people, clients and figures.
 *
 * Run from the command line against an EMPTY database that already has
 * portal/database/schema.sql and migrate_v2.sql imported:
 *
 *     php demo/seed_demo.php "mysql:host=127.0.0.1;dbname=cbs_demo" user pass [logins.txt]
 *
 * It refuses to run on a database that already has timesheets.
 * Sign-in passwords are random; they are printed (or written to logins.txt).
 */

if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
[$_, $dsn, $dbUser, $dbPass] = $argv + [null, null, null, null];
if (!$dsn) { exit("Usage: php seed_demo.php DSN USER PASS [logins.txt]\n"); }
$pdo = new PDO($dsn . ';charset=utf8mb4', $dbUser, $dbPass, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
if ((int) $pdo->query('SELECT COUNT(*) FROM timesheets')->fetchColumn() > 0) { exit("Database is not empty. Stopping.\n"); }

$today = new DateTimeImmutable('today');
// Sunday that starts the current week
$thisWeek = $today->modify('-' . (int) $today->format('w') . ' days');

/* ---- People ------------------------------------------------------- */
$logins = '';
$user = function (string $name, string $email, string $role, string $pos, string $status = 'active', ?string $lastLogin = null) use ($pdo, &$logins): int {
    $pw = 'Demo-' . bin2hex(random_bytes(5)) . '7';
    $pdo->prepare('INSERT INTO users (full_name, email, password_hash, role, position, is_active, account_status, must_change_password, last_login_at)
                   VALUES (?,?,?,?,?,?,?,0,?)')
        ->execute([$name, $email, password_hash($pw, PASSWORD_BCRYPT), $role, $pos, $status === 'active' ? 1 : 0, $status, $lastLogin]);
    if ($status === 'active') { $logins .= str_pad(ucfirst($role), 11) . "$email / $pw\n"; }
    return (int) $pdo->lastInsertId();
};
$ago = fn(string $m) => $today->modify($m)->format('Y-m-d H:i:s');

$admin  = $user('Dana Whitford',   'dana@example.com',   'admin',      'Operations Manager', 'active', $ago('+8 hours'));
$sup    = $user('Marcus Okafor',   'marcus@example.com', 'supervisor', 'Site Supervisor',    'active', $ago('-1 day +7 hours'));
$priya  = $user('Priya Natarajan', 'priya@example.com',  'employee',   'HSE Coordinator',    'active', $ago('+6 hours'));
$tom    = $user('Tom Belanger',    'tom@example.com',    'employee',   'Safety Officer',     'active', $ago('+7 hours'));
$sofia  = $user('Sofia Reyes',     'sofia@example.com',  'employee',   'Safety Watch',       'active', $ago('-1 day +19 hours'));
$daniel = $user('Daniel Kim',      'daniel@example.com', 'employee',   'Site Medic',         'active', $ago('-9 days'));
$user('Jordan Ellis', 'jordan@example.com', 'employee', 'Scaffolder',     'pending');
$user('Aisha Mensah', 'aisha@example.com',  'employee', 'Safety Officer', 'pending');
$pdo->exec("UPDATE users SET created_at = NOW() - INTERVAL 3 HOUR WHERE account_status = 'pending'");

/* ---- Clients and jobs --------------------------------------------- */
$client = function (string $name, string $contact, string $email, string $addr, float $rate, int $next) use ($pdo): int {
    $pdo->prepare('INSERT INTO clients (company_name, contact_person, contact_email, address, hourly_rate, gst_rate, next_invoice_no, is_active)
                   VALUES (?,?,?,?,?,5,?,1)')->execute([$name, $contact, $email, $addr, $rate, $next]);
    return (int) $pdo->lastInsertId();
};
$north   = $client('Northline Energy Ltd.',   'Site Manager', 'site@northline.example',  'Fort McMurray, Alberta, Canada', 72, 11);
$prairie = $client('Prairie Civil Works Inc.', 'Project Lead', 'projects@prairie.example', 'Red Deer, Alberta, Canada',      65, 4);

$job = function (int $cid, string $name, string $no, string $site, string $pos, ?float $rate, string $start, string $end, string $days) use ($pdo): int {
    $pdo->prepare('INSERT INTO projects (client_id, project_name, project_number, location_address, site_location, position_title,
                   hourly_rate, default_start, default_end, default_break_minutes, default_days, is_active)
                   VALUES (?,?,?,?,?,?,?,?,?,30,?,1)')->execute([$cid, $name, $no, $site, $site, $pos, $rate, $start, $end, $days]);
    return (int) $pdo->lastInsertId();
};
$turn   = $job($north,   'Plant turnaround HSE', '24117', 'Fort McMurray, AB', 'HSE Coordinator', null,  '06:00:00', '18:30:00', '0,1,2,3,4,5,6');
$bridge = $job($prairie, 'Bridge rehabilitation', '3310', 'Red Deer, AB',      'Safety Officer',  null,  '07:00:00', '17:30:00', '1,2,3,4,5');
$tank   = $job($north,   'Tank farm maintenance', '24152', 'Fort McMurray, AB', 'Safety Watch',    58.0, '07:00:00', '19:00:00', '1,2,3,4,5,6');
foreach ([$turn, $bridge, $tank] as $p) {
    $pdo->prepare('INSERT INTO project_supervisors (project_id, supervisor_id) VALUES (?,?)')->execute([$p, $sup]);
}

/* ---- Weeks -------------------------------------------------------- */
$week = function (int $emp, int $pid, DateTimeImmutable $sun, array $days, string $start, string $end, string $status,
                  array $short = []) use ($pdo, $sup): int {
    $sat = $sun->modify('+6 days');
    $submitted = in_array($status, ['submitted', 'supervisor_approved'], true) ? $sat->format('Y-m-d') . ' 18:20:00' : null;
    $approved  = $status === 'supervisor_approved' ? $sat->modify('+2 days')->format('Y-m-d') . ' 08:45:00' : null;
    $pdo->prepare('INSERT INTO timesheets (employee_id, period_start_date, period_end_date, status, supervisor_id, supervisor_approval_at, submitted_at)
                   VALUES (?,?,?,?,?,?,?)')
        ->execute([$emp, $sun->format('Y-m-d'), $sat->format('Y-m-d'), $status, $approved ? $sup : null, $approved, $submitted]);
    $tid = (int) $pdo->lastInsertId();
    $hours = 0.0;
    foreach ($days as $dow) {
        $d = $sun->modify("+$dow days")->format('Y-m-d');
        $e = $short[$dow] ?? $end;
        $net = (strtotime("$d $e") - strtotime("$d $start")) / 3600 - 0.5;
        $hours += $net;
        $pdo->prepare('INSERT INTO timesheet_entries (timesheet_id, project_id, work_date, start_at, end_at, break_minutes, net_hours)
                       VALUES (?,?,?,?,?,30,?)')->execute([$tid, $pid, $d, "$d $start", "$d $e", $net]);
    }
    return $tid;
};
$invoice = function (int $tid) use ($pdo, $admin): void {
    $r = $pdo->query("SELECT t.employee_id, t.period_start_date, t.period_end_date, e.project_id, SUM(e.net_hours) h,
                             p.client_id, COALESCE(p.hourly_rate, c.hourly_rate) rate, c.gst_rate, c.next_invoice_no
                        FROM timesheets t JOIN timesheet_entries e ON e.timesheet_id = t.id
                        JOIN projects p ON p.id = e.project_id JOIN clients c ON c.id = p.client_id
                       WHERE t.id = $tid GROUP BY e.project_id")->fetch(PDO::FETCH_ASSOC);
    $sub = round($r['h'] * $r['rate'], 2); $gst = round($sub * $r['gst_rate'] / 100, 2);
    $issue = (new DateTimeImmutable($r['period_end_date']))->modify('+3 days')->format('Y-m-d');
    $pdo->prepare('INSERT INTO invoices (client_id, invoice_number, timesheet_id, project_id, employee_id, issue_date, period_start, period_end,
                   hours, rate, gst_rate, subtotal, gst, total, created_by) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)')
        ->execute([$r['client_id'], $r['next_invoice_no'], $tid, $r['project_id'], $r['employee_id'], $issue, $r['period_start_date'],
                   $r['period_end_date'], $r['h'], $r['rate'], $r['gst_rate'], $sub, $gst, $sub + $gst, $admin]);
    $pdo->prepare('UPDATE clients SET next_invoice_no = next_invoice_no + 1 WHERE id = ?')->execute([$r['client_id']]);
};

$all = [0, 1, 2, 3, 4, 5, 6]; $weekdays = [1, 2, 3, 4, 5]; $sixDays = [1, 2, 3, 4, 5, 6];
// Six finished weeks: invoiced except the most recent ones
for ($i = 6; $i >= 1; $i--) {
    $sun = $thisWeek->modify('-' . (7 * $i) . ' days');
    $last = $i === 1;
    $p = $week($priya, $turn, $sun, $all, '06:00', '18:30', 'supervisor_approved', $i === 3 ? [6 => '14:30'] : []);
    if (!$last) { $invoice($p); }
    $t = $week($tom, $bridge, $sun, $weekdays, '07:00', '17:30', $last ? 'submitted' : 'supervisor_approved', $i === 4 ? [5 => '15:00'] : []);
    if (!$last) { $invoice($t); }
    if ($i <= 4) {
        $s = $week($sofia, $tank, $sun, $sixDays, '07:00', '19:00', $last ? 'submitted' : 'supervisor_approved');
        if ($i >= 3) { $invoice($s); }
        if ($last) {
            $pdo->prepare("UPDATE timesheets SET reopen_requested_at = NOW() - INTERVAL 2 HOUR,
                           reopen_reason = 'Saturday finish was 17:00, not 19:00' WHERE id = ?")->execute([$s]);
        }
    }
    if ($i >= 5) { $invoice($week($daniel, $tank, $sun, $sixDays, '07:00', '19:00', 'supervisor_approved')); }
}
// This week, still being filled in
$daysSoFar = range(0, (int) $today->format('w'));
$week($priya, $turn,   $thisWeek, $daysSoFar, '06:00', '18:30', 'draft');
$week($tom,   $bridge, $thisWeek, array_values(array_filter($daysSoFar, fn($d) => $d >= 1 && $d <= 5)), '07:00', '17:30', 'draft');
$week($sofia, $tank,   $thisWeek, array_values(array_filter($daysSoFar, fn($d) => $d >= 1)), '07:00', '19:00', 'draft');

$out = "CBS Timesheets demo logins (fictional data)\n" . $logins;
if (!empty($argv[4])) { file_put_contents($argv[4], $out); echo "Seeded. Logins written to {$argv[4]}\n"; }
else { echo $out; }
