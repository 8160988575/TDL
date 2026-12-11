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
    header('Location: ' . ($_SERVER['SCRIPT_NAME'] ?? 'dailytimer.php') . '?month=' . rawurlencode($month));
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
$editSession = null;
$showEditId = 0;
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

    /*
     * Automatic midnight stop:
     * Any running session that crossed midnight is closed at 00:00:00
     * of the day after it started. This also acts as a fallback if the
     * browser was closed or the midnight request was delayed.
     */
    $todayMidnight = $today . ' 00:00:00';
    $expiredSession = $pdo->prepare(
        "SELECT id, start_time FROM work_sessions
         WHERE status='RUNNING' AND start_time < ?
         ORDER BY id DESC LIMIT 1"
    );
    $expiredSession->execute([$todayMidnight]);
    $expiredRow = $expiredSession->fetch();

    if ($expiredRow) {
        $midnightStop = date(
            'Y-m-d 00:00:00',
            strtotime(substr((string)$expiredRow['start_time'], 0, 10) . ' +1 day')
        );
        $midnightSeconds = max(
            0,
            strtotime($midnightStop) - strtotime((string)$expiredRow['start_time'])
        );
        $autoClose = $pdo->prepare(
            "UPDATE work_sessions
             SET stop_time=?, total_seconds=?, status='COMPLETED'
             WHERE id=? AND status='RUNNING'"
        );
        $autoClose->execute([$midnightStop, $midnightSeconds, (int)$expiredRow['id']]);
    }

    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
        $postedToken = (string)($_POST['csrf_token'] ?? '');
        if (!hash_equals($csrfToken, $postedToken)) {
            $errors[] = 'Security check failed. Refresh the page and try again.';
        } else {
            $action = (string)($_POST['action'] ?? '');

            if ($action === 'auto_stop_midnight') {
                $notice = 'Your work session was automatically stopped at midnight.';
            } elseif ($action === 'load_edit') {
                $showEditId = filter_var($_POST['session_id'] ?? null, FILTER_VALIDATE_INT) ?: 0;
                if (!$showEditId) {
                    $errors[] = 'Invalid session selected for editing.';
                }
            } elseif ($action === 'start') {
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
                $manualStartValue = (string)($_POST['manual_start'] ?? '');
                $manualStopValue = (string)($_POST['manual_stop'] ?? '');
                if (isset($_POST['manual_start_date'], $_POST['manual_start_time'])) {
                    $manualStartValue = (string)$_POST['manual_start_date'] . 'T' . (string)$_POST['manual_start_time'];
                    $manualStopValue = (string)($_POST['manual_stop_date'] ?? '') . 'T' . (string)($_POST['manual_stop_time'] ?? '');
                }
                $start = validDateTimeLocal($manualStartValue);
                $stop = validDateTimeLocal($manualStopValue);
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
                $editStartValue = (string)($_POST['edit_start'] ?? '');
                $editStopValue = (string)($_POST['edit_stop'] ?? '');
                if (isset($_POST['edit_start_date'], $_POST['edit_start_time'])) {
                    $editStartValue = (string)$_POST['edit_start_date'] . 'T' . (string)$_POST['edit_start_time'];
                    $editStopValue = (string)($_POST['edit_stop_date'] ?? '') . 'T' . (string)($_POST['edit_stop_time'] ?? '');
                }
                $start = validDateTimeLocal($editStartValue);
                $stop = validDateTimeLocal($editStopValue);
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

        if (!$errors && $action !== 'load_edit') {
            redirectTo($selectedMonth);
        }
    }

    $activeSession = $pdo->query("SELECT * FROM work_sessions WHERE status='RUNNING' ORDER BY id DESC LIMIT 1")->fetch() ?: null;

    $stmt = $pdo->prepare("SELECT * FROM work_sessions WHERE work_date >= ? AND work_date < ? ORDER BY start_time DESC");
    $stmt->execute([$monthStart, $monthEnd]);
    $sessions = $stmt->fetchAll();

    // Group all sessions by work date so each date is displayed with its own total.
    $sessionsByDate = [];
    foreach ($sessions as $sessionRow) {
        $sessionDay = (string)$sessionRow['work_date'];
        $sessionsByDate[$sessionDay][] = $sessionRow;
    }

    // Load the requested session directly by its database ID.
    // Do not depend on the monthly list being populated or on JavaScript.
    $requestedEditId = $showEditId ?: (filter_var($_GET['edit_id'] ?? null, FILTER_VALIDATE_INT) ?: 0);
    if ($requestedEditId) {
        $editLookup = $pdo->prepare(
            "SELECT * FROM work_sessions WHERE id = ? AND status = 'COMPLETED' LIMIT 1"
        );
        $editLookup->execute([(int)$requestedEditId]);
        $editSession = $editLookup->fetch() ?: null;
    }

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
    $todayStmt = $pdo->prepare("SELECT start_time, stop_time, total_seconds, status FROM work_sessions WHERE work_date=?");
    $todayStmt->execute([$today]);
    foreach ($todayStmt->fetchAll() as $todayRow) {
        $todayTotalSeconds += $todayRow['status'] === 'RUNNING'
            ? max(0, time() - strtotime((string)$todayRow['start_time']))
            : (int)$todayRow['total_seconds'];
    }
}
$activeStartTimestamp = $activeSession ? strtotime((string)$activeSession['start_time']) : 0;
$secondsUntilMidnight = max(1, strtotime('tomorrow') - time());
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
.schedule-grid{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:10px}
.schedule-item{border:1px solid #e2ebf5;border-radius:12px;padding:12px;background:#fbfdff}
.schedule-time{font-size:11px;font-weight:900;color:#0874a9}
.schedule-module{font-size:13px;font-weight:900;color:#173b6a;margin:3px 0}
.schedule-task{font-size:12px;color:#63738b}
.schedule-priority{display:inline-block;margin-top:7px;padding:3px 8px;border-radius:20px;background:#fff4d6;color:#795400;font-size:10px;font-weight:900}
.history-scroll{max-height:650px;overflow-y:auto;overflow-x:hidden;padding-right:7px;overscroll-behavior:contain;scrollbar-gutter:stable}.history-scroll::-webkit-scrollbar{width:7px}.history-scroll::-webkit-scrollbar-thumb{background:#c7d7e8;border-radius:10px}.history-scroll::-webkit-scrollbar-track{background:#f1f5f9;border-radius:10px}
.day-group{border:1px solid #dce7f5;border-radius:14px;padding:13px;background:#fff}
.day-group+.day-group{margin-top:13px}
.day-group-head{display:flex;justify-content:space-between;align-items:center;gap:10px;padding-bottom:10px;margin-bottom:10px;border-bottom:1px solid #e8eef5}
.day-group-title{font-size:14px;font-weight:900;color:#173b6a}
.day-group-total{font-size:14px;font-weight:900;color:#08734c;white-space:nowrap}
.day-sessions{display:flex;flex-direction:column;gap:9px}
@media(max-width:650px){.schedule-grid{grid-template-columns:1fr}}

.session{border:1px solid #e2ebf5;border-radius:13px;padding:13px;background:#fbfdff}
.session-top{display:flex;justify-content:space-between;gap:12px;align-items:center}
.session-time{font-size:14px;font-weight:900;color:#173b6a}
.session-date{font-size:11px;color:#75849b;margin-top:3px}
.session-duration{font-size:16px;font-weight:900;color:#08734c;font-variant-numeric:tabular-nums;white-space:nowrap}
.session-actions{display:flex;gap:7px;margin-top:10px;align-items:center}.session-actions form{margin:0}.edit-panel{margin:18px 0;border:2px solid #b8dff2;background:#fff;border-radius:18px;padding:22px;box-shadow:0 12px 32px #0759a715}.edit-panel-head{display:flex;justify-content:space-between;align-items:center;gap:12px;margin-bottom:14px}.edit-panel-head h2{margin:0;font-size:19px;color:#0759a7}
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
.modal-backdrop{display:none;position:fixed;inset:0;background:#09244788;z-index:99999;align-items:center;justify-content:center;padding:16px}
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
<?php if ($activeSession): ?>
<form id="midnightAutoStopForm" method="post" hidden data-seconds-until-midnight="<?= (int)$secondsUntilMidnight ?>">
  <input type="hidden" name="csrf_token" value="<?= e($csrfToken) ?>">
  <input type="hidden" name="action" value="auto_stop_midnight">
</form>
<?php endif; ?>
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

<?php if ($requestedEditId && !$editSession): ?>
  <div class="errors"><strong>Session not found.</strong> This entry may have been deleted or is not a completed session. Please return to the session list and try again.</div>
<?php endif; ?>

<?php if ($editSession): ?>
<section class="edit-panel" id="editForm" aria-labelledby="editTitle">
  <div class="edit-panel-head">
    <h2 id="editTitle">Edit work session #<?= (int)$editSession['id'] ?></h2>
    <a class="small-btn" href="<?= e(($_SERVER['SCRIPT_NAME'] ?? 'dailytimer.php')) ?>?month=<?= e(rawurlencode($selectedMonth)) ?>">Cancel</a>
  </div>
  <p class="sub">Update the session dates, times or notes, then save your changes.</p>
  <form method="post" action="<?= e(($_SERVER['SCRIPT_NAME'] ?? 'dailytimer.php')) ?>?month=<?= e(rawurlencode($selectedMonth)) ?>">
    <input type="hidden" name="csrf_token" value="<?= e($csrfToken) ?>">
    <input type="hidden" name="action" value="edit">
    <input type="hidden" name="session_id" value="<?= (int)$editSession['id'] ?>">
    <div class="fields">
      <div class="field"><label for="edit_start_date">Start date</label><input type="date" name="edit_start_date" id="edit_start_date" value="<?= e(date('Y-m-d', strtotime((string)$editSession['start_time']))) ?>" required></div>
      <div class="field"><label for="edit_start_time">Start time</label><input type="time" name="edit_start_time" id="edit_start_time" step="60" value="<?= e(date('H:i', strtotime((string)$editSession['start_time']))) ?>" required></div>
      <div class="field"><label for="edit_stop_date">Stop date</label><input type="date" name="edit_stop_date" id="edit_stop_date" value="<?= e(date('Y-m-d', strtotime((string)$editSession['stop_time']))) ?>" required></div>
      <div class="field"><label for="edit_stop_time">Stop time</label><input type="time" name="edit_stop_time" id="edit_stop_time" step="60" value="<?= e(date('H:i', strtotime((string)$editSession['stop_time']))) ?>" required></div>
      <div class="field full"><label for="edit_notes">Notes</label><input type="text" name="edit_notes" id="edit_notes" maxlength="500" value="<?= e((string)($editSession['notes'] ?? '')) ?>"></div>
    </div>
    <div class="actions">
      <button class="btn primary" type="submit">Save Changes</button>
      <a class="btn secondary" href="<?= e(($_SERVER['SCRIPT_NAME'] ?? 'dailytimer.php')) ?>?month=<?= e(rawurlencode($selectedMonth)) ?>">Cancel</a>
    </div>
  </form>
</section>
<?php endif; ?>

<div class="top-grid">
  <section class="panel timer-panel">
    <div class="section-title">Today's total working time</div>
    <?php if ($activeSession): ?>
      <span class="timer-state"><span class="dot"></span> WORK SESSION RUNNING</span>
      <div class="timer-value" id="liveTimer" data-start="<?= (int)$activeStartTimestamp ?>" data-total="<?= (int)$todayTotalSeconds ?>"><?= e(sprintf('%02d:%02d:%02d', intdiv($todayTotalSeconds, 3600), intdiv($todayTotalSeconds % 3600, 60), $todayTotalSeconds % 60)) ?></div>
      <div class="timer-caption">Total time worked today · includes all completed sessions and this running session</div>
      <div class="start-info">Started at <?= e(date('h:i A', strtotime((string)$activeSession['start_time']))) ?> · <?= e(date('d M Y', strtotime((string)$activeSession['start_time']))) ?></div>
      <form method="post" class="actions" onsubmit="return confirm('Stop your current work session?')">
        <input type="hidden" name="csrf_token" value="<?= e($csrfToken) ?>">
        <button class="btn stop" type="submit" name="action" value="stop">■ Stop Work</button>
      </form>
    <?php else: ?>
      <span class="timer-state off"><span class="dot"></span> NOT WORKING</span>
      <div class="timer-value" id="liveTimer" data-total="<?= (int)$todayTotalSeconds ?>"><?= e(sprintf('%02d:%02d:%02d', intdiv($todayTotalSeconds, 3600), intdiv($todayTotalSeconds % 3600, 60), $todayTotalSeconds % 60)) ?></div>
      <div class="timer-caption">Your accumulated working time today. Breaks are not counted.</div>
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

<section class="panel" style="margin-top:20px">
  <div class="section-title">Your daily work plan · Read every morning</div>
  <p class="sub">Use this as your default routine. Adjust the blocks when owner meetings, site visits or urgent client work require it.</p>
  <div class="schedule-grid">
    <article class="schedule-item">
      <div class="schedule-time">9:30–10:00 AM</div>
      <div class="schedule-module">Business Development</div>
      <div class="schedule-task">Plan today's target area, 3 priorities and pending follow-ups.</div>
      <span class="schedule-priority">HIGH</span>
    </article>
    <article class="schedule-item">
      <div class="schedule-time">10:00 AM–12:00 PM</div>
      <div class="schedule-module">Direct Land Acquisition</div>
      <div class="schedule-task">Direct owner calls, referrals and owner meetings.</div>
      <span class="schedule-priority">HIGH</span>
    </article>
    <article class="schedule-item">
      <div class="schedule-time">12:00–1:00 PM</div>
      <div class="schedule-module">Broker &amp; Client Management</div>
      <div class="schedule-task">Screen broker leads; confirm actual owner access and chain.</div>
      <span class="schedule-priority">MEDIUM</span>
    </article>
    <article class="schedule-item">
      <div class="schedule-time">2:00–3:30 PM</div>
      <div class="schedule-module">Land Intelligence &amp; Verification</div>
      <div class="schedule-task">Field visit, collect documents and verify site details.</div>
      <span class="schedule-priority">HIGH</span>
    </article>
    <article class="schedule-item">
      <div class="schedule-time">3:30–4:30 PM</div>
      <div class="schedule-module">Broker &amp; Client Management</div>
      <div class="schedule-task">Match qualified lands to active client requirements.</div>
      <span class="schedule-priority">HIGH</span>
    </article>
    <article class="schedule-item">
      <div class="schedule-time">4:30–5:30 PM</div>
      <div class="schedule-module">Land Intelligence &amp; Verification</div>
      <div class="schedule-task">Price comparison, document status and land scoring.</div>
      <span class="schedule-priority">MEDIUM</span>
    </article>
    <article class="schedule-item">
      <div class="schedule-time">5:30–6:30 PM</div>
      <div class="schedule-module">Business Development</div>
      <div class="schedule-task">Update TDL and prepare tomorrow's priorities.</div>
      <span class="schedule-priority">MEDIUM</span>
    </article>
  </div>
</section>

<div class="lower-grid">
  <section class="panel">
    <div class="section-title">Sessions by date · <?= e($monthLabel) ?></div>
    <p class="sub">Every date is grouped separately. The green total is the combined time of all sessions recorded for that date.</p>
    <div class="history-scroll">
    <?php if (!$sessionsByDate): ?>
      <div class="empty">No work sessions recorded for this month yet.</div>
    <?php else: ?>
      <?php foreach ($sessionsByDate as $sessionDay => $daySessions): ?>
        <div class="day-group">
          <div class="day-group-head">
            <div class="day-group-title"><?= e(date('l, d M Y', strtotime($sessionDay))) ?></div>
            <div class="day-group-total">Total: <?= e(formatDurationLong((int)($dailyTotals[$sessionDay] ?? 0))) ?></div>
          </div>
          <div class="day-sessions">
            <?php foreach ($daySessions as $sessionRow):
              $rowSeconds = (int)$sessionRow['total_seconds'];
              if ($sessionRow['status'] === 'RUNNING') {
                  $rowSeconds = max(0, time() - strtotime((string)$sessionRow['start_time']));
              }
            ?>
              <article class="session">
                <div class="session-top">
                  <div>
                    <div class="session-time"><?= e(date('h:i A', strtotime((string)$sessionRow['start_time']))) ?> – <?= $sessionRow['stop_time'] ? e(date('h:i A', strtotime((string)$sessionRow['stop_time']))) : 'Running' ?></div>
                    <div class="session-date">Session #<?= (int)$sessionRow['id'] ?></div>
                  </div>
                  <div class="session-duration"><?= e(formatDurationLong($rowSeconds)) ?></div>
                </div>
                <?php if (!empty($sessionRow['notes'])): ?><div class="notes"><?= e((string)$sessionRow['notes']) ?></div><?php endif; ?>
                <?php if ($sessionRow['status'] === 'COMPLETED'): ?>
                <div class="session-actions">
                  <form method="post">
                    <input type="hidden" name="csrf_token" value="<?= e($csrfToken) ?>">
                    <input type="hidden" name="session_id" value="<?= (int)$sessionRow['id'] ?>">
                    <button class="small-btn" type="submit" name="action" value="load_edit">✎ Edit</button>
                  </form>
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
        </div>
      <?php endforeach; ?>
    <?php endif; ?>
    </div>
  </section>

  <div style="display:flex;flex-direction:column;gap:20px">
    <section class="panel">
      <div class="section-title">Add a past session</div>
      <p class="sub">Choose the exact start date, start time, stop date and stop time. Break periods are excluded.</p>
      <form method="post">
        <input type="hidden" name="csrf_token" value="<?= e($csrfToken) ?>">
        <input type="hidden" name="action" value="add_manual">
        <div class="fields">
          <div class="field"><label for="manual_start_date">Start date</label><input type="date" id="manual_start_date" name="manual_start_date" value="<?= e(date('Y-m-d')) ?>" required></div>
          <div class="field"><label for="manual_start_time">Start time</label><input type="time" id="manual_start_time" name="manual_start_time" step="60" value="<?= e(date('H:i', time() - 3600)) ?>" required></div>
          <div class="field"><label for="manual_stop_date">Stop date</label><input type="date" id="manual_stop_date" name="manual_stop_date" value="<?= e(date('Y-m-d')) ?>" required></div>
          <div class="field"><label for="manual_stop_time">Stop time</label><input type="time" id="manual_stop_time" name="manual_stop_time" step="60" value="<?= e(date('H:i')) ?>" required></div>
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

<script>
(function(){
  const timer = document.getElementById('liveTimer');
  const todayTotal = document.getElementById('todayTotal');
  const activeStart = timer && timer.dataset.start ? Number(timer.dataset.start) : 0;
  const initialToday = timer && timer.dataset.total ? Number(timer.dataset.total) : 0;
  const pageLoadedAt = Math.floor(Date.now() / 1000);

  // If this page stays open, submit once at midnight to close the session.
  // The PHP-side rollover above is the fallback if this request is delayed.
  const midnightForm = document.getElementById('midnightAutoStopForm');
  if (midnightForm) {
    const secondsLeft = Number(midnightForm.dataset.secondsUntilMidnight || 0);
    if (secondsLeft > 0) {
      window.setTimeout(function () {
        midnightForm.submit();
      }, secondsLeft * 1000);
    }
  }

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
    const total = initialToday + (activeStart ? Math.max(0, now-pageLoadedAt) : 0);
    if(timer) timer.textContent = hms(total);
    if(todayTotal) todayTotal.textContent = hm(total);
  }
  tick();
  setInterval(tick,1000);
})();

</script>
</body>
</html>
