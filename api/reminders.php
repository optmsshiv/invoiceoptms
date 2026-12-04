<?php
// ================================================================
//  api/reminders.php  — Reminder Settings + Reminder Log
// ================================================================

// ── SET TIMEZONE TO INDIA STANDARD TIME (IST) ───────────────────
date_default_timezone_set('Asia/Kolkata');

require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/reminder_pause.php';
requireLogin();

header('Content-Type: application/json');
$method = $_SERVER['REQUEST_METHOD'];
$action = $_GET['action'] ?? '';
$isLog  = isset($_GET['log']);

// Owner and super_admin can always pause/resume reminders; any other role needs
// the permission 'action.reminder.pause' (Team Permissions).
function remCanPause(): bool {
    if (in_array($_SESSION['user_role'] ?? '', ['owner', 'super_admin'], true)) return true;
    return function_exists('can') && can('action.reminder.pause');
}

// Pause / resume are written to the reminder log (and the activity log) so there
// is a record of who stopped reminders for whom, and why.
function remLogPauseEvent(PDO $db, string $kind, string $scope, int $refId, string $name, ?string $until, string $reason, string $by): void {
    try {
        $what = ($scope === 'client' ? 'client ' : 'invoice ') . $name;
        $msg  = ($kind === 'pause' ? 'Reminders paused for ' : 'Reminders resumed for ') . $what
              . ($kind === 'pause' ? ($until ? ' until ' . $until : ' until resumed') : '')
              . ($reason !== '' ? ' — ' . $reason : '')
              . ($by !== '' ? ' (by ' . $by . ')' : '');
        $invId = $scope === 'invoice' ? $refId : null;
        $db->prepare("INSERT INTO reminder_log (invoice_id, invoice_num, client_name, type, channel, status, message)
                      VALUES (?,?,?,?,?,?,?)")
           ->execute([$invId, $scope === 'invoice' ? ltrim($name, '#') : null, $scope === 'client' ? $name : null,
                      $kind === 'pause' ? 'paused' : 'resumed', 'whatsapp', 'skipped', $msg]);
    } catch (Throwable $e) { error_log('remLogPauseEvent: ' . $e->getMessage()); }
    // Also show it on the Activity page (who did it is recorded as the logged-in user)
    try {
        if (function_exists('logActivity')) {
            logActivity((int)($_SESSION['user_id'] ?? 0), $kind === 'pause' ? 'reminder_paused' : 'reminder_resumed',
                        $scope === 'client' ? 'client' : 'invoice', $refId, $msg);
        }
    } catch (Throwable $e) { error_log('remLogPauseEvent activity: ' . $e->getMessage()); }
}

// ── Allowed values — guarded defines prevent fatal on re-include ──
if (!defined('REM_TYPES')) {
    define('REM_TYPES',    'due_reminder,due_soon,due_today,overdue,followup,paid,promise_reminder');
    define('REM_CHANNELS', 'whatsapp,sms,email,both');
    define('REM_STATUSES', 'sent,failed,pending,skipped,promise');
}

try {
    $db = getDB();

    // ── Auto-create tables if migration not run ──────────────────
    $db->exec("CREATE TABLE IF NOT EXISTS `reminder_settings` (
        `id`           INT UNSIGNED NOT NULL AUTO_INCREMENT,
        `before_days`  TINYINT      NOT NULL DEFAULT 3,
        `on_due`       TINYINT(1)   NOT NULL DEFAULT 1,
        `overdue_freq` TINYINT      NOT NULL DEFAULT 7,
        `max_overdue`  TINYINT      NOT NULL DEFAULT 3,
        `channel`      VARCHAR(20)  NOT NULL DEFAULT 'whatsapp',
        `send_hour`    TINYINT      NOT NULL DEFAULT 9,
        `send_minute`  TINYINT      NOT NULL DEFAULT 0,
        `updated_at`   DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        PRIMARY KEY (`id`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    // Auto-add send_hour / send_minute if table existed before this migration
    try { $db->exec("ALTER TABLE `reminder_settings` ADD COLUMN `send_hour`   TINYINT NOT NULL DEFAULT 9"); }  catch (Throwable $e) { /* column already exists */ }
    try { $db->exec("ALTER TABLE `reminder_settings` ADD COLUMN `send_minute` TINYINT NOT NULL DEFAULT 0"); }  catch (Throwable $e) { /* column already exists */ }
    $db->exec("INSERT IGNORE INTO `reminder_settings` (id,before_days,on_due,overdue_freq,max_overdue,channel,send_hour,send_minute) VALUES (1,3,1,7,3,'whatsapp',9,0)");

    // ── Promise to Pay table ──────────────────────────────────────
    $db->exec("CREATE TABLE IF NOT EXISTS `promise_to_pay` (
        `id`           INT UNSIGNED  NOT NULL AUTO_INCREMENT,
        `invoice_id`   INT UNSIGNED  NOT NULL,
        `invoice_num`  VARCHAR(40)   NOT NULL DEFAULT '',
        `client_name`  VARCHAR(200)  NOT NULL DEFAULT '',
        `promise_date` DATE          NOT NULL,
        `amount`       DECIMAL(12,2) NOT NULL DEFAULT 0,
        `note`         TEXT          NULL,
        `channel`      VARCHAR(20)   NOT NULL DEFAULT 'whatsapp',
        `status`       VARCHAR(20)   NOT NULL DEFAULT 'pending',
        `reminded_at`  DATETIME      NULL,
        `created_at`   DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP,
        PRIMARY KEY (`id`),
        INDEX `idx_ptp_inv`  (`invoice_id`),
        INDEX `idx_ptp_date` (`promise_date`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

    rpEnsureSchema($db);   // "Pause reminders" table (self-migrating)

    $db->exec("CREATE TABLE IF NOT EXISTS `reminder_log` (
        `id`          INT UNSIGNED  NOT NULL AUTO_INCREMENT,
        `invoice_id`  INT UNSIGNED  NULL,
        `invoice_num` VARCHAR(40)   NULL,
        `client_name` VARCHAR(200)  NULL,
        `type`        VARCHAR(40)   NOT NULL DEFAULT 'due_reminder',
        `channel`     VARCHAR(20)   NOT NULL DEFAULT 'whatsapp',
        `status`      VARCHAR(20)   NOT NULL DEFAULT 'sent',
        `message`     TEXT          NULL,
        `sent_at`     DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP,
        PRIMARY KEY (`id`),
        INDEX `idx_remlog_inv` (`invoice_id`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

    // ── GET ──────────────────────────────────────────────────────
    if ($method === 'GET') {
        // ── GET promises ─────────────────────────────────────────
        if ($action === 'promises') {
            $stmt = $db->query(
                "SELECT * FROM promise_to_pay
                 WHERE status IN ('pending','reminded')
                 ORDER BY promise_date ASC"
            );
            echo json_encode(['success' => true, 'data' => $stmt->fetchAll(PDO::FETCH_ASSOC)]);
            exit;
        }
        // ── GET active reminder pauses ────────────────────────────
        if ($action === 'pauses') {
            echo json_encode(['success' => true, 'data' => rpListActive($db), 'can_pause' => remCanPause()]);
            exit;
        }
        if ($isLog) {
            // Return reminder log (newest first, max 200)
            $stmt = $db->query(
                'SELECT * FROM reminder_log ORDER BY sent_at DESC LIMIT 200'
            );
            echo json_encode(['success' => true, 'data' => $stmt->fetchAll(PDO::FETCH_ASSOC)]);
        } else {
            // Return settings row + recent log
            $stmt     = $db->query('SELECT * FROM reminder_settings WHERE id=1');
            $settings = $stmt->fetch(PDO::FETCH_ASSOC) ?: [];
            if (empty($settings['channel'])) $settings['channel'] = 'whatsapp';

        
            if (!empty($settings)) {
                $settings['on_due']      = (int)$settings['on_due'];
                $settings['before_days'] = (int)$settings['before_days'];
                $settings['overdue_freq']= (int)$settings['overdue_freq'];
                $settings['max_overdue'] = (int)$settings['max_overdue'];
                $settings['send_hour']   = (int)($settings['send_hour']   ?? 9);
                $settings['send_minute'] = (int)($settings['send_minute'] ?? 0);
            }

            $stmt2 = $db->query(
                'SELECT * FROM reminder_log ORDER BY sent_at DESC LIMIT 50'
            );
            $log = $stmt2->fetchAll(PDO::FETCH_ASSOC);

            $stmt3 = $db->query(
                "SELECT * FROM promise_to_pay
                 WHERE status IN ('pending','reminded')
                 ORDER BY promise_date ASC"
            );
            $promises = $stmt3->fetchAll(PDO::FETCH_ASSOC);

            echo json_encode(['success' => true, 'settings' => $settings, 'log' => $log, 'promises' => $promises,
                              'pauses' => rpListActive($db), 'can_pause' => remCanPause()]);
        }
        exit;
    }

    // ── Read body ────────────────────────────────────────────────
    $body = [];
    if (in_array($method, ['POST', 'PUT', 'PATCH'])) {
        $raw  = file_get_contents('php://input');
        $body = json_decode($raw, true) ?: [];
        if (empty($body)) $body = $_POST;
    }

    // ── POST: log a reminder entry ────────────────────────────────
    if ($method === 'POST' && $action === 'log') {
        $type    = in_array($body['type']    ?? '', explode(',', REM_TYPES))    ? $body['type']    : 'due_reminder';
        $channel = in_array($body['channel'] ?? '', explode(',', REM_CHANNELS)) ? $body['channel'] : 'whatsapp';
        $status  = in_array($body['status']  ?? '', explode(',', REM_STATUSES)) ? $body['status']  : 'sent';

        $stmt = $db->prepare(
            'INSERT INTO reminder_log
               (invoice_id, invoice_num, client_name, type, channel, status, message)
             VALUES (:inv_id, :inv_num, :client, :type, :channel, :status, :msg)'
        );
        $stmt->execute([
            ':inv_id'  => !empty($body['invoice_id']) ? (int)$body['invoice_id'] : null,
            ':inv_num' => substr($body['invoice_num'] ?? '', 0, 40),
            ':client'  => substr($body['client_name'] ?? '', 0, 200),
            ':type'    => $type,
            ':channel' => $channel,
            ':status'  => $status,
            ':msg'     => $body['message'] ?? '',
        ]);

        // Also write to activitys_log (best-effort — don't fail the whole request)
        try {
            $user   = currentUser();
            $uid    = $user['id'] ?? null;
            $ip     = $_SERVER['REMOTE_ADDR'] ?? null;
            $label  = 'Reminder sent: ' . ($body['invoice_num'] ?? '');
            $detail = ($body['client_name'] ?? '') . ' via ' . $channel;
            $aStmt  = $db->prepare(
                'INSERT INTO activitys_log (type, label, detail, invoice_id, user_id, ip)
                 VALUES (:type, :label, :detail, :inv, :uid, :ip)'
            );
            $aStmt->execute([
                ':type'   => 'reminder_sent',
                ':label'  => $label,
                ':detail' => $detail,
                ':inv'    => !empty($body['invoice_id']) ? (int)$body['invoice_id'] : null,
                ':uid'    => $uid,
                ':ip'     => $ip,
            ]);
        } catch (Exception $eAct) {
            error_log('activitys_log write failed (non-fatal): ' . $eAct->getMessage());
        }

        echo json_encode(['success' => true, 'id' => (int)$db->lastInsertId()]);
        exit;
    }

    // ── POST: save a promise-to-pay entry ───────────────────────
    if ($method === 'POST' && $action === 'promise') {
        $invoiceId   = (int)($body['invoice_id']  ?? 0);
        $promiseDate = $body['promise_date'] ?? '';
        $amount      = (float)($body['amount']    ?? 0);
        $note        = substr($body['note']       ?? '', 0, 500);
        $channel     = in_array($body['channel']  ?? '', explode(',', REM_CHANNELS)) ? $body['channel'] : 'whatsapp';
        $invNum      = substr($body['invoice_num']  ?? '', 0, 40);
        $clientName  = substr($body['client_name']  ?? '', 0, 200);

        if (!$invoiceId || !$promiseDate) {
            http_response_code(400);
            echo json_encode(['success' => false, 'error' => 'invoice_id and promise_date are required']);
            exit;
        }
        // Validate date format
        $d = DateTime::createFromFormat('Y-m-d', $promiseDate);
        if (!$d || $d->format('Y-m-d') !== $promiseDate) {
            http_response_code(400);
            echo json_encode(['success' => false, 'error' => 'Invalid date format. Use YYYY-MM-DD']);
            exit;
        }

        $stmt = $db->prepare(
            'INSERT INTO promise_to_pay
               (invoice_id, invoice_num, client_name, promise_date, amount, note, channel, status)
             VALUES (:inv_id, :inv_num, :client, :pdate, :amt, :note, :ch, "pending")'
        );
        $stmt->execute([
            ':inv_id'  => $invoiceId,
            ':inv_num' => $invNum,
            ':client'  => $clientName,
            ':pdate'   => $promiseDate,
            ':amt'     => $amount,
            ':note'    => $note,
            ':ch'      => $channel,
        ]);
        $newId = (int)$db->lastInsertId();

        // Log to reminder_log as well
        $db->prepare(
            'INSERT INTO reminder_log
               (invoice_id, invoice_num, client_name, type, channel, status, message)
             VALUES (:inv_id, :inv_num, :client, "promise_reminder", :ch, "promise",
                     :msg)'
        )->execute([
            ':inv_id'  => $invoiceId,
            ':inv_num' => $invNum,
            ':client'  => $clientName,
            ':ch'      => $channel,
            ':msg'     => 'Promise to pay by ' . $promiseDate . ($note ? ' — ' . $note : ''),
        ]);

        echo json_encode(['success' => true, 'id' => $newId]);
        exit;
    }

    // ── POST: mark promise as fulfilled / cancelled ───────────────
    if ($method === 'POST' && $action === 'promise_update') {
        $pid    = (int)($body['id']     ?? 0);
        $status = $body['status']       ?? 'fulfilled';
        $allowed = ['fulfilled','cancelled','reminded'];
        if (!$pid || !in_array($status, $allowed)) {
            http_response_code(400);
            echo json_encode(['success' => false, 'error' => 'Invalid id or status']);
            exit;
        }
        $set = $status === 'reminded'
            ? 'status=:s, reminded_at=NOW()'
            : 'status=:s';
        $db->prepare("UPDATE promise_to_pay SET {$set} WHERE id=:id")
           ->execute([':s' => $status, ':id' => $pid]);
        echo json_encode(['success' => true]);
        exit;
    }

    // ── POST: pause reminders for a client or one invoice ─────────
    if ($method === 'POST' && $action === 'pause') {
        if (!remCanPause()) {
            http_response_code(403);
            echo json_encode(['success' => false, 'error' => "You don't have permission to pause reminders. Ask the owner."]);
            exit;
        }
        $scope = $body['scope'] ?? '';
        $refId = (int)($body['ref_id'] ?? 0);
        if (!in_array($scope, ['client', 'invoice'], true) || $refId <= 0) {
            http_response_code(400);
            echo json_encode(['success' => false, 'error' => 'Choose a client or an invoice to pause.']);
            exit;
        }
        $until = trim((string)($body['until_date'] ?? ''));
        if ($until === '') {
            $until = null;
        } else {
            $d = DateTime::createFromFormat('Y-m-d', $until);
            if (!$d || $d->format('Y-m-d') !== $until) {
                http_response_code(400);
                echo json_encode(['success' => false, 'error' => 'Invalid end date. Use YYYY-MM-DD.']);
                exit;
            }
            if ($until < date('Y-m-d')) {
                http_response_code(400);
                echo json_encode(['success' => false, 'error' => 'The pause end date cannot be in the past.']);
                exit;
            }
        }
        $reason = mb_substr(trim((string)($body['reason'] ?? '')), 0, 255);

        // Name for the history / badges, and make sure the record exists
        if ($scope === 'client') {
            $q = $db->prepare('SELECT name FROM clients WHERE id=?');
            $q->execute([$refId]);
            $name = $q->fetchColumn();
            $label = 'client';
        } else {
            $q = $db->prepare('SELECT invoice_number, client_name FROM invoices WHERE id=?');
            $q->execute([$refId]);
            $row  = $q->fetch(PDO::FETCH_ASSOC);
            $name = $row ? ('#' . $row['invoice_number']) : false;
            $label = 'invoice';
        }
        if ($name === false || $name === null) {
            http_response_code(404);
            echo json_encode(['success' => false, 'error' => 'That ' . $label . ' was not found.']);
            exit;
        }

        $user = currentUser();
        $uid  = (int)($user['id'] ?? 0) ?: null;
        $uname = mb_substr((string)($user['name'] ?? ''), 0, 120);

        $existing = rpFind($db, $scope, $refId);
        if ($existing) {
            // Already paused — just update the end date / reason
            $db->prepare('UPDATE reminder_pauses SET until_date=?, reason=?, ref_name=? WHERE id=?')
               ->execute([$until, $reason ?: null, $name, $existing['id']]);
            $pid = (int)$existing['id'];
        } else {
            $db->prepare('INSERT INTO reminder_pauses (scope, ref_id, ref_name, until_date, reason, created_by, created_by_name)
                          VALUES (?,?,?,?,?,?,?)')
               ->execute([$scope, $refId, $name, $until, $reason ?: null, $uid, $uname]);
            $pid = (int)$db->lastInsertId();
        }

        remLogPauseEvent($db, 'pause', $scope, $refId, (string)$name, $until, $reason, $uname);
        echo json_encode(['success' => true, 'id' => $pid, 'data' => rpListActive($db)]);
        exit;
    }

    // ── POST: resume reminders (lift a pause now) ─────────────────
    if ($method === 'POST' && $action === 'resume') {
        if (!remCanPause()) {
            http_response_code(403);
            echo json_encode(['success' => false, 'error' => "You don't have permission to resume reminders. Ask the owner."]);
            exit;
        }
        $scope = $body['scope'] ?? '';
        $refId = (int)($body['ref_id'] ?? 0);
        if (!in_array($scope, ['client', 'invoice'], true) || $refId <= 0) {
            http_response_code(400);
            echo json_encode(['success' => false, 'error' => 'Choose a client or an invoice.']);
            exit;
        }
        $user  = currentUser();
        $uname = mb_substr((string)($user['name'] ?? ''), 0, 120);
        $cur   = rpFind($db, $scope, $refId);
        // Also release rows whose end date has already passed (tidy-up) — harmless
        $db->prepare("UPDATE reminder_pauses SET released_at=NOW(), released_by_name=?, release_note='manual'
                      WHERE scope=? AND ref_id=? AND released_at IS NULL")
           ->execute([$uname, $scope, $refId]);
        if ($cur) remLogPauseEvent($db, 'resume', $scope, $refId, (string)($cur['ref_name'] ?? ''), null, '', $uname);
        echo json_encode(['success' => true, 'data' => rpListActive($db)]);
        exit;
    }

    // ── POST: save reminder settings ──────────────────────────────
    if ($method === 'POST') {
        // Only change the fields that were actually sent — a save that carries just one
        // field must not silently reset the others to their defaults.
        $cur = $db->query('SELECT * FROM reminder_settings WHERE id=1')->fetch(PDO::FETCH_ASSOC) ?: [];
        $pick = fn(string $k, $def) => array_key_exists($k, $body) ? $body[$k] : ($cur[$k] ?? $def);
        $chIn    = $pick('channel', 'whatsapp');
        $channel = in_array($chIn, explode(',', REM_CHANNELS)) ? $chIn : 'whatsapp';

        $stmt = $db->prepare(
            'INSERT INTO reminder_settings (id, before_days, on_due, overdue_freq, max_overdue, channel, send_hour, send_minute)
             VALUES (1, :bd, :od, :of, :mo, :ch, :sh, :sm)
             ON DUPLICATE KEY UPDATE
               before_days  = VALUES(before_days),
               on_due       = VALUES(on_due),
               overdue_freq = VALUES(overdue_freq),
               max_overdue  = VALUES(max_overdue),
               channel      = VALUES(channel),
               send_hour    = VALUES(send_hour),
               send_minute  = VALUES(send_minute)'
        );
        $stmt->execute([
            ':bd' => (int)$pick('before_days', 3),
            ':od' => (int)$pick('on_due', 1),
            ':of' => (int)$pick('overdue_freq', 7),
            ':mo' => (int)$pick('max_overdue', 3),
            ':ch' => $channel,
            ':sh' => max(0, min(23, (int)$pick('send_hour', 9))),
            ':sm' => max(0, min(59, (int)$pick('send_minute', 0))),
        ]);
        try {
            if (function_exists('logActivity')) {
                $chg = [];
                foreach (['before_days'=>'before due','on_due'=>'on due date','overdue_freq'=>'overdue every','max_overdue'=>'max overdue','channel'=>'channel','send_hour'=>'hour','send_minute'=>'minute'] as $k => $lbl) {
                    if (array_key_exists($k, $body) && (string)($cur[$k] ?? '') !== (string)$body[$k]) $chg[] = $lbl . ': ' . ($cur[$k] ?? '—') . ' → ' . $body[$k];
                }
                if ($chg) logActivity((int)($_SESSION['user_id'] ?? 0), 'reminder_settings', 'settings', 0, 'Reminder settings changed — ' . implode('; ', $chg));
            }
        } catch (Throwable $e) { error_log('reminder settings activity: ' . $e->getMessage()); }
        echo json_encode(['success' => true]);
        exit;
    }

    // ── DELETE: clear log ─────────────────────────────────────────
    // FIX #2: Removed && $isLog — DELETE always clears the log regardless of query param.
    // There is only one DELETE action in this endpoint, so ?log=1 guard was wrong.
    if ($method === 'DELETE') {
        if (!in_array($_SESSION['user_role'] ?? '', ['owner', 'super_admin', 'admin'], true)) {
            http_response_code(403);
            echo json_encode(['success' => false, 'error' => 'Only the owner or an admin can clear the reminder history.']);
            exit;
        }
        $db->exec('DELETE FROM reminder_log');
        echo json_encode(['success' => true]);
        exit;
    }

    http_response_code(405);
    echo json_encode(['success' => false, 'error' => 'Method not allowed']);

} catch (Exception $e) {
    error_log('reminders.php error: ' . $e->getMessage());
    http_response_code(500);
    echo json_encode(['success' => false, 'error' => 'Server error']);
}