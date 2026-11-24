<?php
declare(strict_types=1);

/*
|--------------------------------------------------------------------------
| THE DIVINE LANDS — PERSONAL DAILY WORK TIME TRACKER
| Core PHP + existing MySQLi connection from dbcon.php
| File: dailytimer.php
|--------------------------------------------------------------------------
| Keep this file in the same folder as dbcon.php.
| The work_sessions table is created automatically.
*/

date_default_timezone_set('Asia/Kolkata');

/* Database connection is loaded from your existing dbcon.php. */

/*
 * Lightweight adapter around the existing MySQLi connection.
 * This lets the page reuse $con from dbcon.php while keeping the
 * tracker queries and page logic in one standalone file.
 */
class TrackerMysqliResult
{
    private mysqli_result|false $result;

    public function __construct(mysqli_result|false $result)
    {
        $this->result = $result;
    }

    public function fetch(): array|false
    {
        return $this->result ? ($this->result->fetch_assoc() ?: false) : false;
    }

    public function fetchAll(): array
    {
        return $this->result ? $this->result->fetch_all(MYSQLI_ASSOC) : [];
    }

    public function fetchColumn(): mixed
    {
        if (!$this->result) return false;
        $row = $this->result->fetch_row();
        return $row[0] ?? false;
    }
}

class TrackerMysqliStatement
{
    private mysqli_stmt $statement;

    public function __construct(mysqli_stmt $statement)
    {
        $this->statement = $statement;
    }

    public function execute(array $params = []): bool
    {
        if ($params) {
            $types = '';
            $values = [];
            foreach ($params as $value) {
                if (is_int($value)) $types .= 'i';
                elseif (is_float($value)) $types .= 'd';
                else $types .= 's';
                $values[] = $value;
            }

            $references = [];
            foreach ($values as $key => &$value) {
                $references[$key] = &$value;
            }
            unset($value);
            $this->statement->bind_param($types, ...$references);
        }

        return $this->statement->execute();
    }

    public function fetch(): array|false
    {
        $result = $this->statement->get_result();
        return $result ? ($result->fetch_assoc() ?: false) : false;
    }

    public function fetchAll(): array
    {
        $result = $this->statement->get_result();
        return $result ? $result->fetch_all(MYSQLI_ASSOC) : [];
    }

    public function fetchColumn(): mixed
    {
        $result = $this->statement->get_result();
        if (!$result) return false;
        $row = $result->fetch_row();
        return $row[0] ?? false;
    }

    public function rowCount(): int
    {
        return $this->statement->affected_rows;
    }
}

class TrackerMysqliAdapter
{
    private mysqli $connection;

    public function __construct(mysqli $connection)
    {
        $this->connection = $connection;
    }

    public function exec(string $sql): int|false
    {
        $result = $this->connection->query($sql);
        return $result === true ? $this->connection->affected_rows : false;
    }

    public function query(string $sql): TrackerMysqliResult
    {
        return new TrackerMysqliResult($this->connection->query($sql));
    }

    public function prepare(string $sql): TrackerMysqliStatement
    {
        $statement = $this->connection->prepare($sql);
        if (!$statement) {
            throw new RuntimeException('Could not prepare database query: ' . $this->connection->error);
        }
        return new TrackerMysqliStatement($statement);
    }

    public function beginTransaction(): bool
    {
        return $this->connection->begin_transaction();
    }

    public function commit(): bool
    {
        return $this->connection->commit();
    }

    public function rollBack(): bool
    {
        return $this->connection->rollback();
    }
}

function e(string $value): string
{
    return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function redirectTo(string $month): never
{
    header('Location: ' . basename($_SERVER['PHP_SELF'] ?? 'dailytimer.php') . '?month=' . rawurlencode($month));
    exit;
}

function validDate(string $value): bool
{
    $date = DateTime::createFromFormat('!Y-m-d', $value);
    return $date !== false && $date->format('Y-m-d') === $value;
}

function validDateTimeLocal(string $value): ?string
{
    $date = DateTime::createFromFormat('!Y-m-d\TH:i', $value);
    if (!$date || $date->format('Y-m-d\TH:i') !== $value) {
        return null;
    }
    return $date->format('Y-m-d H:i:s');
}

function formatDuration(int $seconds): string
{
    $seconds = max(0, $seconds);
    $hours = intdiv($seconds, 3600);
    $minutes = intdiv($seconds % 3600, 60);
    return sprintf('%02d:%02d', $hours, $minutes);
}

function formatDurationLong(int $seconds): string
{
    $seconds = max(0, $seconds);
    $hours = intdiv($seconds, 3600);
    $minutes = intdiv($seconds % 3600, 60);
    return $hours . 'h ' . $minutes . 'm';
}

$today = date('Y-m-d');
$selectedMonth = (string)($_GET['month'] ?? date('Y-m'));
if (!preg_match('/^\d{4}-\d{2}$/', $selectedMonth)) {
    $selectedMonth = date('Y-m');
}
$monthStart = $selectedMonth . '-01';
$monthDate = DateTime::createFromFormat('!Y-m-d', $monthStart);
if (!$monthDate || $monthDate->format('Y-m') !== $selectedMonth) {
    $selectedMonth = date('Y-m');
    $monthStart = $selectedMonth . '-01';
    $monthDate = new DateTime($monthStart);
}
$monthEnd = (clone $monthDate)->modify('first day of next month')->format('Y-m-d');

$errors = [];
$notice = '';
$pdo = null;
$activeSession = null;
$sessions = [];
$dailyTotals = [];
$monthTotalSeconds = 0;
$monthWorkingDays = 0;
$monthAverageSeconds = 0;

try {
    require_once __DIR__ . '/dbcon.php';

    if (!isset($con) || !($con instanceof mysqli)) {
        throw new RuntimeException('dbcon.php did not provide a valid MySQLi connection in $con.');
    }
    if ($con->connect_errno) {
        throw new RuntimeException('Database connection failed: ' . $con->connect_error);
    }
    $con->set_charset('utf8mb4');
    $pdo = new TrackerMysqliAdapter($con);

    $pdo->exec("
        CREATE TABLE IF NOT EXISTS work_sessions (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            work_date DATE NOT NULL,
            start_time DATETIME NOT NULL,
            stop_time DATETIME NULL,
            total_seconds INT UNSIGNED NOT NULL DEFAULT 0,
            status ENUM('RUNNING','COMPLETED') NOT NULL DEFAULT 'COMPLETED',
            notes VARCHAR(500) NULL,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            KEY idx_work_date (work_date),
            KEY idx_status (status),
            KEY idx_start_time (start_time)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ");

    if (session_status() !== PHP_SESSION_ACTIVE) {
        session_start();
    }
    if (empty($_SESSION['work_tracker_csrf'])) {
        $_SESSION['work_tracker_csrf'] = bin2hex(random_bytes(32));
    }
    $csrfToken = $_SESSION['work_tracker_csrf'];

    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
        $postedToken = (string)($_POST['csrf_token'] ?? '');
        if (!hash_equals($csrfToken, $postedToken)) {
            $errors[] = 'Security check failed. Refresh the page and try again.';
        } else {
            $action = (string)($_POST['action'] ?? '');

            if ($action === 'start') {
                $running = $pdo->query("SELECT id FROM work_sessions WHERE status='RUNNING' LIMIT 1")->fetch();
                if ($running) {
                    $errors[] = 'A work session is already running. Stop it before starting another session.';
                } else {
                    $now = date('Y-m-d H:i:s');
                    $stmt = $pdo->prepare("INSERT INTO work_sessions (work_date, start_time, status) VALUES (?, ?, 'RUNNING')");
                    $stmt->execute([date('Y-m-d'), $now]);
                    $notice = 'Work session started. Have a productive day!';
                }
            } elseif ($action === 'stop') {
                $pdo->beginTransaction();
                $stmt = $pdo->prepare("SELECT id, start_time FROM work_sessions WHERE status='RUNNING' ORDER BY id DESC LIMIT 1 FOR UPDATE");
                $running = $stmt->execute() ? $stmt->fetch() : false;
                if (!$running) {
                    $pdo->rollBack();
                    $errors[] = 'There is no active work session to stop.';
                } else {
                    $stop = date('Y-m-d H:i:s');
                    $seconds = max(0, strtotime($stop) - strtotime((string)$running['start_time']));
                    $update = $pdo->prepare("UPDATE work_sessions SET stop_time=?, total_seconds=?, status='COMPLETED' WHERE id=? AND status='RUNNING'");
                    $update->execute([$stop, $seconds, $running['id']]);
                    $pdo->commit();
                    $notice = 'Work session stopped. Your working time has been saved.';
                }
            } elseif ($action === 'add_manual') {
                $start = validDateTimeLocal((string)($_POST['manual_start'] ?? ''));
                $stop = validDateTimeLocal((string)($_POST['manual_stop'] ?? ''));
                $notes = trim((string)($_POST['manual_notes'] ?? ''));
                if (!$start || !$stop) {
                    $errors[] = 'Enter a valid start time and stop time.';
                } elseif (strtotime($stop) <= strtotime($start)) {
                    $errors[] = 'Stop time must be later than start time.';
                } elseif (strtotime($start) > time()) {
                    $errors[] = 'A manual session cannot start in the future.';
                } else {
                    $check = $pdo->prepare("SELECT COUNT(*) FROM work_sessions WHERE start_time < ? AND COALESCE(stop_time, '9999-12-31 23:59:59') > ?");
                    $check->execute([$stop, $start]);
                    if ((int)$check->fetchColumn() > 0) {
                        $errors[] = 'This time overlaps an existing session. Please check your entries.';
                    } else {
                        $seconds = strtotime($stop) - strtotime($start);
                        $insert = $pdo->prepare("INSERT INTO work_sessions (work_date, start_time, stop_time, total_seconds, status, notes) VALUES (?, ?, ?, ?, 'COMPLETED', ?)");
                        $insert->execute([substr($start, 0, 10), $start, $stop, $seconds, $notes !== '' ? (function_exists('mb_substr') ? mb_substr($notes, 0, 500) : substr($notes, 0, 500)) : null]);
                        $notice = 'Past work session added successfully.';
                    }
                }
            } elseif ($action === 'edit') {
                $id = filter_var($_POST['session_id'] ?? null, FILTER_VALIDATE_INT);
                $start = validDateTimeLocal((string)($_POST['edit_start'] ?? ''));
                $stop = validDateTimeLocal((string)($_POST['edit_stop'] ?? ''));
                $notes = trim((string)($_POST['edit_notes'] ?? ''));
                if (!$id || !$start || !$stop) {
                    $errors[] = 'Please enter valid session details.';
                } elseif (strtotime($stop) <= strtotime($start)) {
                    $errors[] = 'Stop time must be later than start time.';
                } else {
                    $existing = $pdo->prepare("SELECT id, status FROM work_sessions WHERE id=?");
                    $existing->execute([$id]);
                    $row = $existing->fetch();
                    if (!$row || $row['status'] !== 'COMPLETED') {
                        $errors[] = 'Only completed sessions can be edited.';
                    } else {
                        $check = $pdo->prepare("SELECT COUNT(*) FROM work_sessions WHERE id<>? AND start_time < ? AND COALESCE(stop_time, '9999-12-31 23:59:59') > ?");
                        $check->execute([$id, $stop, $start]);
                        if ((int)$check->fetchColumn() > 0) {
                            $errors[] = 'The edited time overlaps another session.';
                        } else {
                            $seconds = strtotime($stop) - strtotime($start);
                            $update = $pdo->prepare("UPDATE work_sessions SET work_date=?, start_time=?, stop_time=?, total_seconds=?, notes=? WHERE id=? AND status='COMPLETED'");
                            $update->execute([substr($start, 0, 10), $start, $stop, $seconds, $notes !== '' ? (function_exists('mb_substr') ? mb_substr($notes, 0, 500) : substr($notes, 0, 500)) : null, $id]);
                            $notice = 'Session updated successfully.';
                        }
                    }
                }
            } elseif ($action === 'delete') {
                $id = filter_var($_POST['session_id'] ?? null, FILTER_VALIDATE_INT);
                if (!$id) {
                    $errors[] = 'Invalid session selected.';
                } else {
                    $delete = $pdo->prepare("DELETE FROM work_sessions WHERE id=? AND status='COMPLETED'");
                    $delete->execute([$id]);
                    $notice = $delete->rowCount() ? 'Session deleted.' : 'The session could not be deleted.';
                }
            } else {
                $errors[] = 'Unknown action.';
            }
        }

        if (!$errors) {
            redirectTo($selectedMonth);
        }
    }

    $activeSession = $pdo->query("SELECT * FROM work_sessions WHERE status='RUNNING' ORDER BY id DESC LIMIT 1")->fetch() ?: null;

    $stmt = $pdo->prepare("SELECT * FROM work_sessions WHERE work_date >= ? AND work_date < ? ORDER BY start_time DESC");
    $stmt->execute([$monthStart, $monthEnd]);
    $sessions = $stmt->fetchAll();

    foreach ($sessions as $sessionRow) {
        $day = (string)$sessionRow['work_date'];
        $seconds = (int)$sessionRow['total_seconds'];
        if ($sessionRow['status'] === 'RUNNING') {
            $seconds = max(0, time() - strtotime((string)$sessionRow['start_time']));
        }
        $dailyTotals[$day] = ($dailyTotals[$day] ?? 0) + $seconds;
        $monthTotalSeconds += $seconds;
    }
    $monthWorkingDays = count(array_filter($dailyTotals, static fn($seconds) => $seconds > 0));
    $monthAverageSeconds = $monthWorkingDays > 0 ? (int)round($monthTotalSeconds / $monthWorkingDays) : 0;

} catch (Throwable $exception) {
    $errors[] = $exception->getMessage();
    $csrfToken = '';
}

$todayTotalSeconds = 0;
if ($pdo) {
    $todayStmt = $pdo->prepare("SELECT COALESCE(SUM(CASE WHEN status='RUNNING' THEN GREATEST(0, TIMESTAMPDIFF(SECOND,start_time,NOW())) ELSE total_seconds END),0) FROM work_sessions WHERE work_date=?");
    $todayStmt->execute([$today]);
    $todayTotalSeconds = (int)$todayStmt->fetchColumn();
}
$activeStartTimestamp = $activeSession ? strtotime((string)$activeSession['start_time']) : 0;
$monthLabel = $monthDate ? $monthDate->format('F Y') : date('F Y');
$previousMonth = (clone ($monthDate ?: new DateTime()))->modify('-1 month')->format('Y-m');
$nextMonth = (clone ($monthDate ?: new DateTime()))->modify('+1 month')->format('Y-m');
$canGoNext = $selectedMonth < date('Y-m');
?>
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Daily Work Timer | The Divine Lands</title>
<style>
:root{--ink:#102b55;--blue:#0759a7;--cyan:#0ea5b7;--gold:#ffc83d;--paper:#f1f7ff;--muted:#63738b;--line:#dce7f5;--green:#08734c;--red:#b42318}
*{box-sizing:border-box}
body{margin:0;color:var(--ink);font:15px/1.5 Inter,system-ui,-apple-system,"Segoe UI",sans-serif;background:radial-gradient(circle at 0% 0%,#d9f0ff 0,transparent 30%),radial-gradient(circle at 100% 10%,#fff0c2 0,transparent 27%),#f5f8fe}
.wrap{max-width:1250px;margin:auto;padding:26px 20px 48px}
.hero{position:relative;overflow:hidden;display:flex;justify-content:space-between;align-items:center;gap:20px;padding:30px 34px;border-radius:24px;color:white;background:linear-gradient(115deg,#073b8c,#0879b9 58%,#10a5b2);box-shadow:0 20px 48px #0759a729}
.hero:before{content:"";position:absolute;width:350px;height:350px;right:65px;top:-245px;border:1px solid #ffffff30;border-radius:50%;box-shadow:0 0 0 28px #ffffff0c,0 0 0 58px #ffffff0a;pointer-events:none}
.brandline{font-size:11px;letter-spacing:.22em;font-weight:900;color:#ffdf82}
.hero h1{font-size:clamp(27px,3.5vw,40px);letter-spacing:-.04em;line-height:1.08;margin:12px 0 9px}
.hero p{margin:0;color:#d9efff;max-width:620px}
.hero-right{z-index:1;display:flex;align-items:center;gap:12px}
.hero-mark{width:76px;height:76px;border-radius:15px;display:grid;place-items:center;overflow:hidden;border:1px solid #ffffff50;background:#ffffff12;font-size:22px;font-weight:900}
.hero-mark img{max-width:100%;max-height:100%;object-fit:contain}
.panel{min-width:0;background:#ffffffed;border:1px solid var(--line);border-radius:20px;padding:23px;box-shadow:0 16px 44px #153b6810}
.panel h2{font-size:19px;margin:0;letter-spacing:-.02em}
.sub{font-size:13px;color:var(--muted);margin:5px 0 18px}
.top-grid{display:grid;grid-template-columns:1.2fr .8fr;gap:20px;margin-top:22px;align-items:stretch}
.timer-panel{border-top:4px solid var(--gold)}
.timer-state{display:inline-flex;align-items:center;gap:8px;border-radius:30px;padding:7px 11px;font-size:10px;font-weight:900;letter-spacing:.1em;background:#e7f8ef;color:var(--green)}
.timer-state.off{background:#edf3fa;color:#61738d}
.dot{width:8px;height:8px;border-radius:50%;background:#10a56a}
.timer-state.off .dot{background:#8b9bb0}
.timer-value{font-size:clamp(42px,7vw,66px);font-weight:900;letter-spacing:-.055em;line-height:1.1;margin:15px 0 5px;font-variant-numeric:tabular-nums;color:#073b8c}
.timer-caption{font-size:12px;color:var(--muted)}
.start-info{font-size:12px;color:#59708d;margin-top:14px}
.actions{display:flex;flex-wrap:wrap;gap:10px;margin-top:21px}
.btn{border:0;border-radius:11px;padding:12px 17px;display:inline-flex;align-items:center;justify-content:center;gap:8px;cursor:pointer;text-decoration:none;font:inherit;font-size:12px;font-weight:900;transition:transform .15s,box-shadow .15s}
.btn:hover{transform:translateY(-1px);box-shadow:0 7px 18px #0c396b20}
.primary{color:#fff;background:linear-gradient(110deg,#0759a7,#087fbd)}
.stop{color:#fff;background:linear-gradient(110deg,#bd3028,#e04b3e)}
.secondary{background:#eaf4ff;color:#0759a7;border:1px solid #d2e9ff}
.goldbtn{background:linear-gradient(110deg,#ffda65,#ffb800);color:#402e00}
.btn:disabled{opacity:.5;cursor:not-allowed;transform:none;box-shadow:none}
.stats{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:12px}
.stat{padding:16px;border:1px solid #e1ebf6;border-radius:14px;background:linear-gradient(135deg,#f5faff,#fff)}
.stat-label{font-size:10px;font-weight:900;letter-spacing:.1em;color:#75849b;text-transform:uppercase}
.stat-value{font-size:27px;font-weight:900;letter-spacing:-.04em;color:#073b8c;margin-top:6px;font-variant-numeric:tabular-nums}
.stat-note{font-size:11px;color:var(--muted);margin-top:2px}
.section-title{font-size:10px;letter-spacing:.16em;text-transform:uppercase;font-weight:900;color:#0874a9;margin:0 0 13px;display:flex;align-items:center;gap:10px}
.section-title:after{content:"";height:1px;flex:1;background:linear-gradient(90deg,#a9d8ee,transparent)}
.lower-grid{display:grid;grid-template-columns:minmax(0,1.2fr) minmax(300px,.8fr);gap:20px;margin-top:20px;align-items:start}
.fields{display:grid;grid-template-columns:1fr 1fr;gap:13px}
.field{min-width:0}.full{grid-column:1/-1}
label{display:block;font-size:12px;font-weight:800;margin-bottom:6px;color:#304461}
input,textarea{width:100%;padding:11px 12px;border:1px solid #d8e3f1;border-radius:10px;background:#fbfdff;color:#102b55;font:inherit;font-size:13px;outline:none}
input:focus,textarea:focus{border-color:#1396cb;box-shadow:0 0 0 4px #dff4ff;background:white}
.hint{font-size:11px;color:#6d7b91;margin-top:6px}
.notice{padding:12px 15px;border:1px solid #a7e5c5;border-radius:12px;background:#e9fff2;color:#12653f;font-weight:800;font-size:13px;margin-top:15px}
.errors{background:#fff0f0;border:1px solid #ffc9c9;color:#9c2820;padding:12px 15px;border-radius:10px;margin:15px 0}
.session-list{display:flex;flex-direction:column;gap:10px}
.session{border:1px solid #e2ebf5;border-radius:13px;padding:13px;background:#fbfdff}
.session-top{display:flex;justify-content:space-between;gap:12px;align-items:center}
.session-time{font-size:14px;font-weight:900;color:#173b6a}
.session-date{font-size:11px;color:#75849b;margin-top:3px}
.session-duration{font-size:16px;font-weight:900;color:#08734c;font-variant-numeric:tabular-nums;white-space:nowrap}
.session-actions{display:flex;gap:7px;margin-top:10px}
.small-btn{border:1px solid #d5e4f3;border-radius:8px;background:#fff;color:#0759a7;padding:6px 10px;font-size:10px;font-weight:900;cursor:pointer}
.small-btn.delete{color:#b42318;border-color:#f3d1cf}
.notes{font-size:11px;color:#6d7b91;margin-top:6px;overflow-wrap:anywhere}
.month-nav{display:flex;justify-content:space-between;align-items:center;gap:10px;margin-bottom:15px}
.month-nav strong{font-size:17px;color:#173b6a}
.month-nav a{color:#0759a7;text-decoration:none;font-weight:900;background:#edf6ff;border:1px solid #dbeaf8;border-radius:9px;padding:7px 11px;font-size:12px}
.day-row{display:grid;grid-template-columns:105px minmax(0,1fr) 78px;gap:10px;align-items:center;padding:10px 0;border-bottom:1px solid #edf1f6;font-size:12px}
.day-date{font-weight:800;color:#304461}
.bar-track{height:8px;border-radius:20px;background:#edf2f8;overflow:hidden}
.bar-fill{height:100%;border-radius:20px;background:linear-gradient(90deg,#0879b9,#10a5b2)}
.day-total{text-align:right;font-weight:900;color:#0759a7;font-variant-numeric:tabular-nums}
.empty{padding:22px;text-align:center;color:#8190a4;background:#f7faff;border:1px dashed #d5e2f0;border-radius:12px;font-size:12px}
.modal-backdrop{display:none;position:fixed;inset:0;background:#09244788;z-index:10;align-items:center;justify-content:center;padding:16px}
.modal-backdrop.open{display:flex}
.modal{width:min(100%,470px);background:#fff;border-radius:18px;padding:22px;box-shadow:0 25px 80px #001c3c55}
.modal-head{display:flex;justify-content:space-between;align-items:center;margin-bottom:16px}
.modal-head h3{margin:0;font-size:18px}
.close{border:0;background:#edf3fa;border-radius:8px;padding:6px 10px;cursor:pointer}
.foot{text-align:center;color:#8390a4;font-size:11px;margin-top:22px}
@media(max-width:850px){.top-grid,.lower-grid{grid-template-columns:1fr}.hero{padding:25px}.hero-mark{display:none}}
@media(max-width:560px){.wrap{padding:12px 10px 28px}.hero{padding:22px 19px;border-radius:17px}.panel{padding:17px}.fields{grid-template-columns:1fr}.full{grid-column:auto}.day-row{grid-template-columns:83px minmax(0,1fr) 62px;gap:7px}.stat-value{font-size:23px}.actions .btn{flex:1}}
</style>
</head>
<body>
<div class="wrap">
<header class="hero">
  <div>
    <div class="brandline">THE DIVINE LANDS · PERSONAL WORK TRACKER</div>
    <h1>Make every working hour count.</h1>
    <p>Track your work sessions, calculate daily hours and review your monthly productivity.</p>
  </div>
  <div class="hero-right">
    <div class="hero-mark"><img src="logo.png" alt="The Divine Lands logo" onerror="this.style.display='none';this.parentElement.textContent='DL'"></div>
    <a href="index.php" class="btn secondary" style="background:#ffffff18;color:#fff;border-color:#ffffff55">ALL</a>
  </div>
</header>

<?php if ($errors): ?>
<div class="errors"><strong>Please check:</strong><ul><?php foreach ($errors as $error): ?><li><?= e($error) ?></li><?php endforeach; ?></ul></div>
<?php endif; ?>
<?php if ($notice !== ''): ?><div class="notice" role="status"><?= e($notice) ?></div><?php endif; ?>

<div class="top-grid">
  <section class="panel timer-panel">
    <div class="section-title">Today's work session</div>
    <?php if ($activeSession): ?>
      <span class="timer-state"><span class="dot"></span> WORK SESSION RUNNING</span>
      <div class="timer-value" id="liveTimer" data-start="<?= (int)$activeStartTimestamp ?>">00:00:00</div>
      <div class="timer-caption">Your current session · live elapsed time</div>
      <div class="start-info">Started at <?= e(date('h:i A', strtotime((string)$activeSession['start_time']))) ?> · <?= e(date('d M Y', strtotime((string)$activeSession['start_time']))) ?></div>
      <form method="post" class="actions" onsubmit="return confirm('Stop your current work session?')">
        <input type="hidden" name="csrf_token" value="<?= e($csrfToken) ?>">
        <button class="btn stop" type="submit" name="action" value="stop">■ Stop Work</button>
      </form>
    <?php else: ?>
      <span class="timer-state off"><span class="dot"></span> NOT WORKING</span>
      <div class="timer-value" id="liveTimer">00:00:00</div>
      <div class="timer-caption">Start a session when you begin working.</div>
      <form method="post" class="actions">
        <input type="hidden" name="csrf_token" value="<?= e($csrfToken) ?>">
        <button class="btn primary" type="submit" name="action" value="start">▶ Start Work</button>
      </form>
    <?php endif; ?>
  </section>

  <section class="panel">
    <div class="section-title">Work summary · <?= e(date('d M Y')) ?></div>
    <div class="stats">
      <div class="stat"><div class="stat-label">Today's hours</div><div class="stat-value" id="todayTotal"><?= e(formatDuration($todayTotalSeconds)) ?></div><div class="stat-note">HH:MM total</div></div>
      <div class="stat"><div class="stat-label">This month</div><div class="stat-value"><?= e(formatDuration($monthTotalSeconds)) ?></div><div class="stat-note"><?= e($monthLabel) ?></div></div>
      <div class="stat"><div class="stat-label">Working days</div><div class="stat-value"><?= (int)$monthWorkingDays ?></div><div class="stat-note">Days with recorded time</div></div>
      <div class="stat"><div class="stat-label">Daily average</div><div class="stat-value"><?= e(formatDuration($monthAverageSeconds)) ?></div><div class="stat-note">Per working day</div></div>
    </div>
  </section>
</div>

<div class="lower-grid">
  <section class="panel">
    <div class="section-title">Sessions · <?= e($monthLabel) ?></div>
    <?php if (!$sessions): ?>
      <div class="empty">No work sessions recorded for this month yet.</div>
    <?php else: ?>
      <div class="session-list">
      <?php foreach ($sessions as $sessionRow):
        $rowSeconds = (int)$sessionRow['total_seconds'];
        if ($sessionRow['status'] === 'RUNNING') $rowSeconds = max(0, time() - strtotime((string)$sessionRow['start_time']));
      ?>
        <article class="session">
          <div class="session-top">
            <div>
              <div class="session-time"><?= e(date('h:i A', strtotime((string)$sessionRow['start_time']))) ?> – <?= $sessionRow['stop_time'] ? e(date('h:i A', strtotime((string)$sessionRow['stop_time']))) : 'Running' ?></div>
              <div class="session-date"><?= e(date('D, d M Y', strtotime((string)$sessionRow['work_date']))) ?></div>
            </div>
            <div class="session-duration"><?= e(formatDurationLong($rowSeconds)) ?></div>
          </div>
          <?php if (!empty($sessionRow['notes'])): ?><div class="notes"><?= e((string)$sessionRow['notes']) ?></div><?php endif; ?>
          <?php if ($sessionRow['status'] === 'COMPLETED'): ?>
          <div class="session-actions">
            <button class="small-btn" type="button" onclick="openEdit(<?= (int)$sessionRow['id'] ?>,<?= json_encode(date('Y-m-d\TH:i', strtotime((string)$sessionRow['start_time']))) ?>,<?= json_encode(date('Y-m-d\TH:i', strtotime((string)$sessionRow['stop_time']))) ?>,<?= json_encode((string)($sessionRow['notes'] ?? '')) ?>)">✎ Edit</button>
            <form method="post" onsubmit="return confirm('Delete this work session permanently?')">
              <input type="hidden" name="csrf_token" value="<?= e($csrfToken) ?>">
              <input type="hidden" name="session_id" value="<?= (int)$sessionRow['id'] ?>">
              <button class="small-btn delete" type="submit" name="action" value="delete">Delete</button>
            </form>
          </div>
          <?php else: ?><div class="notes">This session is currently active. Stop it to complete the entry.</div><?php endif; ?>
        </article>
      <?php endforeach; ?>
      </div>
    <?php endif; ?>
  </section>

  <div style="display:flex;flex-direction:column;gap:20px">
    <section class="panel">
      <div class="section-title">Add a past session</div>
      <p class="sub">Forgot to start or stop the timer? Add a completed session manually.</p>
      <form method="post">
        <input type="hidden" name="csrf_token" value="<?= e($csrfToken) ?>">
        <input type="hidden" name="action" value="add_manual">
        <div class="fields">
          <div class="field"><label for="manual_start">Start date & time</label><input type="datetime-local" id="manual_start" name="manual_start" required></div>
          <div class="field"><label for="manual_stop">Stop date & time</label><input type="datetime-local" id="manual_stop" name="manual_stop" required></div>
          <div class="field full"><label for="manual_notes">Notes (optional)</label><input type="text" id="manual_notes" name="manual_notes" maxlength="500" placeholder="e.g. Client meeting, site visit"></div>
        </div>
        <div class="actions"><button class="btn secondary" type="submit">＋ Add Session</button></div>
      </form>
    </section>

    <section class="panel">
      <div class="section-title">Monthly overview</div>
      <div class="month-nav">
        <a href="?month=<?= e($previousMonth) ?>">← Prev</a>
        <strong><?= e($monthLabel) ?></strong>
        <?php if ($canGoNext): ?><a href="?month=<?= e($nextMonth) ?>">Next →</a><?php else: ?><span style="font-size:11px;color:#9aa7b8">Current</span><?php endif; ?>
      </div>
      <?php if (!$dailyTotals): ?>
        <div class="empty">Your daily totals will appear here.</div>
      <?php else:
        $maxSeconds = max($dailyTotals);
        krsort($dailyTotals);
      ?>
        <?php foreach ($dailyTotals as $day => $seconds):
          $width = $maxSeconds > 0 ? max(2, (int)round(($seconds / $maxSeconds) * 100)) : 0;
        ?>
          <div class="day-row">
            <div class="day-date"><?= e(date('d M · D', strtotime($day))) ?></div>
            <div class="bar-track"><div class="bar-fill" style="width:<?= $width ?>%"></div></div>
            <div class="day-total"><?= e(formatDuration($seconds)) ?></div>
          </div>
        <?php endforeach; ?>
      <?php endif; ?>
    </section>
  </div>
</div>
<div class="foot">THE DIVINE LANDS · Personal working hours · Asia/Kolkata</div>
</div>

<div class="modal-backdrop" id="editModal" role="dialog" aria-modal="true" aria-labelledby="editTitle">
  <div class="modal">
    <div class="modal-head"><h3 id="editTitle">Edit work session</h3><button type="button" class="close" onclick="closeEdit()">✕</button></div>
    <form method="post">
      <input type="hidden" name="csrf_token" value="<?= e($csrfToken) ?>">
      <input type="hidden" name="action" value="edit">
      <input type="hidden" name="session_id" id="edit_id">
      <div class="fields">
        <div class="field full"><label for="edit_start">Start date & time</label><input type="datetime-local" name="edit_start" id="edit_start" required></div>
        <div class="field full"><label for="edit_stop">Stop date & time</label><input type="datetime-local" name="edit_stop" id="edit_stop" required></div>
        <div class="field full"><label for="edit_notes">Notes</label><input type="text" name="edit_notes" id="edit_notes" maxlength="500"></div>
      </div>
      <div class="actions"><button class="btn primary" type="submit">Save Changes</button><button class="btn secondary" type="button" onclick="closeEdit()">Cancel</button></div>
    </form>
  </div>
</div>

<script>
(function(){
  const timer = document.getElementById('liveTimer');
  const todayTotal = document.getElementById('todayTotal');
  const activeStart = timer && timer.dataset.start ? Number(timer.dataset.start) : 0;
  const initialToday = <?= (int)$todayTotalSeconds ?>;
  const pageLoadedAt = Math.floor(Date.now() / 1000);

  function pad(n){ return String(n).padStart(2,'0'); }
  function hms(seconds){
    seconds = Math.max(0, Math.floor(seconds));
    return pad(Math.floor(seconds/3600)) + ':' + pad(Math.floor((seconds%3600)/60)) + ':' + pad(seconds%60);
  }
  function hm(seconds){
    seconds = Math.max(0, Math.floor(seconds));
    return pad(Math.floor(seconds/3600)) + ':' + pad(Math.floor((seconds%3600)/60));
  }
  function tick(){
    const now = Math.floor(Date.now()/1000);
    if(activeStart && timer){
      timer.textContent = hms(now-activeStart);
      if(todayTotal) todayTotal.textContent = hm(initialToday + Math.max(0, now-pageLoadedAt));
    }
  }
  tick();
  if(activeStart) setInterval(tick,1000);
})();

function openEdit(id,start,stop,notes){
  document.getElementById('edit_id').value=id;
  document.getElementById('edit_start').value=start;
  document.getElementById('edit_stop').value=stop;
  document.getElementById('edit_notes').value=notes;
  document.getElementById('editModal').classList.add('open');
}
function closeEdit(){ document.getElementById('editModal').classList.remove('open'); }
document.getElementById('editModal').addEventListener('click',function(event){
  if(event.target===this) closeEdit();
});
document.addEventListener('keydown',function(event){
  if(event.key==='Escape') closeEdit();
});
</script>
</body>
</html>
