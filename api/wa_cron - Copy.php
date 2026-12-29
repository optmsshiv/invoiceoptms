<?php
// ================================================================
//  api/wa_cron.php — Daily WhatsApp Automation Cron Job (multi-tenant)
//
//  Set up in cPanel → Cron Jobs:
//  Command: php /home/youraccount/public_html/api/wa_cron.php
//  Schedule: Daily at 9:00 AM (0 9 * * *) — or more often; each tenant
//  still has its own send-time window guard (reminder_settings.send_hour).
//
//  Loops over every ACTIVE tenant in the master DB and runs the full
//  reminder routine against that tenant's own database, using that
//  tenant's own WhatsApp Business API credentials (settings.wa_token /
//  settings.wa_pid). A tenant with WhatsApp not configured, or with all
//  automation off, is skipped without affecting other tenants.
//
//  Handles per tenant:
//  - Due date reminders (N days before due)        → payment_reminder template
//  - On due date reminder                          → payment_reminder template
//  - Overdue alert (first send)                    → payment_overdue template
//  - Overdue follow-up sequence (every N days)     → invoice_followup template
//
//  Uses existing wa_message_log table (same as browser WA sends)
//  Calls wa_send.php internally — reuses phone sanitization + Meta v22.0
// ================================================================
define('CRON_MODE', true);
ob_start();
error_reporting(E_ALL);

// Flush whatever's been echoed so far to the browser/terminal
// immediately, instead of holding everything in the buffer until
// the script finishes. If something crashes mid-run, you still see
// every tenant that was processed before the crash, instead of a
// blank page with zero information.
function flush_progress(): void {
    if (ob_get_level() > 0) { @ob_flush(); }
    @flush();
}
ini_set('log_errors', 1);
date_default_timezone_set('Asia/Kolkata');

require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../includes/reminder_pause.php';

$today = date('Y-m-d');
$grandLog        = [];   // messages across ALL tenants, for the final summary
$tenantsRun      = 0;
$tenantsSkipped  = 0;

// ================================================================
//  HELPERS
// ================================================================

// ── Get or create portal token link ─────────────────────────────
function waGetPortalLink($db, int $invId, string $portalBase): string {
    try {
        // Reuse existing valid token — matches portal.php logic
        $stmt = $db->prepare("SELECT token FROM portal_tokens WHERE invoice_id=? AND (expires_at IS NULL OR expires_at > NOW()) ORDER BY id DESC LIMIT 1");
        $stmt->execute([$invId]);
        $token = $stmt->fetchColumn();
        if (!$token) {
            $token = bin2hex(random_bytes(16));
            $db->prepare("INSERT INTO portal_tokens (invoice_id, token, created_at) VALUES (?, ?, NOW()) ON DUPLICATE KEY UPDATE token=VALUES(token)")
               ->execute([$invId, $token]);
        }
        return $portalBase . '?t=' . $token;
    } catch (Exception $e) {
        return '';
    }
}

// ── Build template params (matches JS buildWATplParams order) ────
//  reminder  → {{1}}name {{2}}inv# {{3}}amount {{4}}due  {{5}}upi {{6}}company {{7}}link
//  overdue   → {{1}}name {{2}}inv# {{3}}amount {{4}}days {{5}}upi {{6}}company {{7}}link
//  followup  → {{1}}name {{2}}inv# {{3}}amount {{4}}days {{5}}upi {{6}}phone   {{7}}link
function waBuildParams(string $type, array $inv, array $company, string $portalLink, $db = null): array {
    $sym   = $inv['currency'] ?? '₹';
    $grand = (float)($inv['grand_total'] ?? $inv['amount'] ?? 0);
    // For Partial invoices use remaining balance, not full grand_total
    $displayAmt = $grand;
    if (($inv['status'] ?? '') === 'Partial' && $db !== null) {
        try {
            $stmt = $db->prepare("SELECT COALESCE(SUM(amount),0) FROM payments WHERE invoice_id=?");
            $stmt->execute([$inv['id']]);
            $paid = (float)$stmt->fetchColumn();
            $displayAmt = max(0, $grand - $paid);
        } catch (Exception $e) {}
    }
    $amount   = $sym . number_format($displayAmt, 2);
    $dueFmt   = !empty($inv['due_date']) ? date('d M Y', strtotime($inv['due_date'])) : '';
    $daysOver = (string)(int)($inv['days_overdue'] ?? 0);
    $name     = $inv['client_name'] ?? 'Valued Client';
    $invNo    = $inv['invoice_number'] ?? '';

    // Param order must match EXACTLY what is registered in Meta Business Manager
    return match($type) {
        // payment_reminder: {{1}}name {{2}}inv# {{3}}amount {{4}}due_date {{5}}upi {{6}}company {{7}}link
        'reminder' => [$name, $invNo, $amount, $dueFmt,   $company['upi'], $company['company_name'], $portalLink],
        // payment_overdue:  {{1}}name {{2}}inv# {{3}}amount {{4}}days {{5}}upi {{6}}link {{7}}phone {{8}}company
        'overdue'  => [$name, $invNo, $amount, $daysOver, $company['upi'], $portalLink, $company['company_phone'], $company['company_name']],
        // invoice_followup: {{1}}name {{2}}inv# {{3}}amount {{4}}days {{5}}upi {{6}}phone {{7}}link
        'followup' => [$name, $invNo, $amount, $daysOver, $company['upi'], $company['company_phone'], $portalLink],
        default    => [$name, $invNo, $amount],
    };
}
// ── Send via wa_send.php (reuses phone sanitization + Meta v22.0) ─
function waCronSend(string $waToken, string $waPid, string $phone,
                    string $tplName, string $tplLang, array $params): bool {
    $payload = json_encode([
        'token'           => $waToken,
        'pid'             => $waPid,
        'to'              => $phone,
        'type'            => 'template',
        'message'         => '',
        'template_name'   => $tplName,
        'template_lang'   => $tplLang,
        'template_params' => $params,
    ]);

    $url = 'http://localhost' . dirname($_SERVER['SCRIPT_NAME'] ?? '/api/wa_cron.php') . '/wa_send.php';
    // Fallback: call Meta directly if localhost call not possible
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_POST           => true,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_POSTFIELDS     => $payload,
        CURLOPT_HTTPHEADER     => [
            'Content-Type: application/json',
            'X-Cron-Auth: 1',   // wa_send.php auth bypass for cron (see note below)
        ],
        CURLOPT_TIMEOUT        => 15,
    ]);
    $resp   = curl_exec($ch);
    $status = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    // If localhost call fails, call Meta directly as fallback
    if (!$resp || $status !== 200) {
        return waCronSendDirect($waToken, $waPid, $phone, $tplName, $tplLang, $params);
    }

    $data = json_decode($resp, true);
    return !empty($data['success']);
}

// ── Direct Meta API call (fallback if localhost wa_send.php unreachable) ─
function waCronSendDirect(string $token, string $pid, string $toPhone,
                          string $tplName, string $tplLang, array $params, string $headerImage = ''): bool {
    $GLOBALS['wa_last_err'] = '';
    $phone = preg_replace('/\D/', '', $toPhone);
    if (strlen($phone) === 10) $phone = '91' . $phone;
    if (strlen($phone) < 10) return false;

    $components = [];
    if ($headerImage !== '') {
        $components[] = ['type' => 'header', 'parameters' => [['type' => 'image', 'image' => ['link' => $headerImage]]]];
    }
    if (!empty($params)) {
        $components[] = [
            'type'       => 'body',
            'parameters' => array_map(fn($p) => ['type' => 'text', 'text' => (string)$p], $params),
        ];
    }

    $payload = json_encode([
        'messaging_product' => 'whatsapp',
        'recipient_type'    => 'individual',
        'to'                => $phone,
        'type'              => 'template',
        'template'          => [
            'name'       => $tplName,
            'language'   => ['code' => $tplLang],
            'components' => $components,
        ],
    ], JSON_UNESCAPED_UNICODE);

    $ch = curl_init("https://graph.facebook.com/v22.0/{$pid}/messages");
    curl_setopt_array($ch, [
        CURLOPT_POST           => true,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_POSTFIELDS     => $payload,
        CURLOPT_HTTPHEADER     => [
            'Authorization: Bearer ' . $token,
            'Content-Type: application/json',
            'Content-Length: ' . strlen($payload),
        ],
        CURLOPT_TIMEOUT        => 15,
        CURLOPT_SSL_VERIFYPEER => true,
    ]);
    $resp   = curl_exec($ch);
    $status = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $err    = curl_error($ch);
    curl_close($ch);

    if ($err || $status >= 400) {
        error_log("wa_cron direct send error [{$status}]: " . ($err ?: $resp));
        $j = json_decode((string)$resp, true);
        $GLOBALS['wa_last_err'] = $err ?: ($j['error']['message'] ?? ('HTTP ' . $status));
        return false;
    }
    return true;
}

// ── Log to wa_message_log (same table as browser sends) ──────────
function waCronLog($db, int $invId, string $type, array $inv, string $tplName, bool $ok): void {
    // Include hour in entry_id so re-runs in different send windows get new entries
    $entryId = 'cron_' . $invId . '_' . $type . '_' . date('YmdHi');
    $status  = $ok ? 'sent_api' : 'failed';
    $client  = $inv['client_name'] ?? '';
    $phone   = $inv['c_phone']     ?? '';
    $invNum  = $inv['invoice_number'] ?? '';
    $invAmt  = $inv['_display_amt'] ?? ($inv['currency'] ?? '₹') . number_format((float)($inv['grand_total'] ?? $inv['amount'] ?? 0), 2);
    $invSt   = $inv['status'] ?? '';
    $msg     = '[cron] ' . $tplName;
    $error   = $ok ? null : 'Cron send failed';
    try {
        $db->prepare("INSERT INTO wa_message_log
            (entry_id, ts, type, status, client, phone, inv_id, inv_num, inv_amt, inv_status, msg, error)
            VALUES (?, NOW(), ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
            ON DUPLICATE KEY UPDATE status=VALUES(status), ts=NOW(), error=VALUES(error)")
           ->execute([$entryId, $type, $status, $client, $phone, (string)$invId, $invNum, $invAmt, $invSt, $msg, $error]);
    } catch (Exception $e) {
        error_log('waCronLog: ' . $e->getMessage());
    }

    // Fix 2: Also write to reminder_log so UI history tab shows cron sends
    try {
        $logType = match($type) {
            'payment_reminder' => 'due_reminder',
            'payment_overdue'  => 'overdue',
            'invoice_followup' => 'followup',
            default            => 'due_reminder',
        };
        $channel = 'whatsapp';
        $db->prepare("INSERT INTO reminder_log
            (invoice_id, invoice_num, client_name, type, channel, status, message, sent_at)
            VALUES (?, ?, ?, ?, ?, ?, ?, NOW())")
           ->execute([
               $invId,
               $invNum,
               $client,
               $logType,
               $channel,
               $ok ? 'sent' : 'failed',
               '[cron] ' . $tplName . ($ok ? '' : ' — failed'),
           ]);
    } catch (Exception $e) {
        error_log('waCronLog reminder_log: ' . $e->getMessage());
    }
}

// ── The cron's memory must survive "Clear Log" ───────────────────
// Whether a reminder was already sent today / how many were sent / when the last one went is read from
// wa_message_log. Clearing the Message Log therefore made the cron forget, and it re-sent today's reminders
// (duplicates to customers) and restarted the overdue count. Every cron send is also written to reminder_log
// (a separate history), so the checks below look at BOTH tables and use whichever remembers more.
function waRemTypes(string $type): array {
    return match($type) {
        'payment_reminder' => ['due_reminder', 'due_soon', 'due_today'],
        'payment_overdue'  => ['overdue'],
        'invoice_followup' => ['followup'],
        default            => [$type],
    };
}
function waRemPlaceholders(array $t): string { return implode(',', array_fill(0, count($t), '?')); }

// ── Already sent this type today for this invoice? ───────────────
function waAlreadySentToday($db, int $invId, string $type): bool {
    try {
        // ts is written with NOW() and compared with CURDATE(): both use the same DB session time zone,
        // so this works whether the server runs UTC or IST. (CONVERT_TZ needs MySQL time-zone tables, which
        // many cPanel servers don't load — it returned NULL there and the duplicate guard never fired.)
        $stmt = $db->prepare(
            "SELECT id FROM wa_message_log
             WHERE inv_id=? AND type=?
               AND DATE(ts) = CURDATE()
             AND status IN ('sent_api','sent_web') LIMIT 1"
        );
        $stmt->execute([(string)$invId, $type]);
        if ((bool)$stmt->fetch()) return true;
        try {   // second memory: reminder_log (not touched by Clear Log)
            $rt = waRemTypes($type);
            $r = $db->prepare("SELECT id FROM reminder_log WHERE invoice_id=? AND type IN (" . waRemPlaceholders($rt) . ")
                               AND channel='whatsapp' AND status='sent' AND DATE(sent_at)=CURDATE() LIMIT 1");
            $r->execute(array_merge([$invId], $rt));
            if ($r->fetch()) return true;
        } catch (Throwable $e) {}
        return waFailedToday($db, $invId, $type) >= WA_MAX_FAILS_PER_DAY;   // give up for today after 3 failures
    } catch (Exception $e) {
        return false;
    }
}

// ── Failed attempts today (stops a bad number / template being retried all day) ──
function waFailedToday($db, int $invId, string $type): int {
    try {
        $stmt = $db->prepare("SELECT COUNT(*) FROM wa_message_log WHERE inv_id=? AND type=? AND status='failed' AND DATE(ts)=CURDATE()");
        $stmt->execute([(string)$invId, $type]);
        return (int)$stmt->fetchColumn();
    } catch (Exception $e) { return 0; }
}
const WA_MAX_FAILS_PER_DAY = 3;

// ── Count total sends of a type for an invoice ───────────────────
function waCountSent($db, int $invId, string $type): int {
    try {
        $stmt = $db->prepare(
            "SELECT COUNT(*) FROM wa_message_log
             WHERE inv_id=? AND type=? AND status IN ('sent_api','sent_web')"
        );
        $stmt->execute([(string)$invId, $type]);
        $n = (int)$stmt->fetchColumn();
        try {
            $rt = waRemTypes($type);
            $r = $db->prepare("SELECT COUNT(*) FROM reminder_log WHERE invoice_id=? AND type IN (" . waRemPlaceholders($rt) . ")
                               AND channel='whatsapp' AND status='sent'");
            $r->execute(array_merge([$invId], $rt));
            $n = max($n, (int)$r->fetchColumn());
        } catch (Throwable $e) {}
        return $n;
    } catch (Exception $e) {
        return 0;
    }
}

// ── Last sent timestamp for overdue/followup ─────────────────────
function waLastSent($db, int $invId, array $types): ?string {
    $placeholders = implode(',', array_fill(0, count($types), '?'));
    try {
        $stmt = $db->prepare(
            "SELECT MAX(ts) FROM wa_message_log
             WHERE inv_id=? AND type IN ({$placeholders}) AND status IN ('sent_api','sent_web')"
        );
        $stmt->execute(array_merge([(string)$invId], $types));
        $val = $stmt->fetchColumn() ?: null;
        try {
            $rt = [];
            foreach ($types as $t) $rt = array_merge($rt, waRemTypes($t));
            $rt = array_values(array_unique($rt));
            $r = $db->prepare("SELECT MAX(sent_at) FROM reminder_log WHERE invoice_id=? AND type IN (" . waRemPlaceholders($rt) . ")
                               AND channel='whatsapp' AND status='sent'");
            $r->execute(array_merge([$invId], $rt));
            $v2 = $r->fetchColumn() ?: null;
            if ($v2 && (!$val || $v2 > $val)) $val = $v2;
        } catch (Throwable $e) {}
        return $val;
    } catch (Exception $e) {
        return null;
    }
}

// ── Check if invoice has an active promise-to-pay (suppresses overdue/followup) ─
function waHasActivePromise($db, int $invId): bool {
    try {
        $stmt = $db->prepare(
            "SELECT id FROM promise_to_pay
             WHERE invoice_id=? AND status IN ('pending','reminded')
             AND promise_date >= CURDATE() LIMIT 1"
        );
        $stmt->execute([$invId]);
        return (bool)$stmt->fetch();
    } catch (Exception $e) {
        return false;
    }
}

// ================================================================
//  CONSOLIDATED SEND HELPER
//  Groups invoices by client, sends ONE message per client covering
//  all their eligible invoices. Logs per-invoice so state tracking works.
// ================================================================

/**
 * Groups invoice rows by client_id.
 * Returns: [ client_id => [ 'phone'=>..., 'name'=>..., 'invs'=>[...] ], ... ]
 */
function waGroupByClient(array $invs): array {
    $groups = [];
    foreach ($invs as $inv) {
        // Group by client_id if present, else by phone number (never by invoice id)
        $cid = !empty($inv['client_id']) ? (string)$inv['client_id'] : ('phone_' . preg_replace('/\D/', '', $inv['c_phone'] ?? ''));
        if (!isset($groups[$cid])) {
            $groups[$cid] = [
                'phone' => $inv['c_phone'] ?? '',
                'name'  => $inv['client_name'] ?? 'Client',
                'invs'  => [],
            ];
        }
        $groups[$cid]['invs'][] = $inv;
    }
    return $groups;
}

/**
 * For a group of invoices, compute total outstanding amount.
 */
function waGroupTotalAmt($db, array $invs): array {
    $sym   = $invs[0]['currency'] ?? '₹';
    $total = 0;
    foreach ($invs as $inv) {
        $grand = (float)($inv['grand_total'] ?? $inv['amount'] ?? 0);
        if (($inv['status'] ?? '') === 'Partial' && $db !== null) {
            try {
                $stmt = $db->prepare("SELECT COALESCE(SUM(amount),0) FROM payments WHERE invoice_id=?");
                $stmt->execute([$inv['id']]);
                $paid  = (float)$stmt->fetchColumn();
                $total += max(0, $grand - $paid);
            } catch (Exception $e) { $total += $grand; }
        } else {
            $total += $grand;
        }
    }
    return ['sym' => $sym, 'total' => $total, 'fmt' => $sym . number_format($total, 2)];
}

/**
 * Pick anchor invoice for template: oldest due date (most urgent).
 * Returns the anchor inv with overridden amount = total outstanding.
 */
function waPickAnchor(array $invs, array $amtInfo): array {
    usort($invs, fn($a, $b) => strcmp($a['due_date'] ?? '', $b['due_date'] ?? ''));
    $anchor = $invs[0];
    // Override amount fields so template shows total outstanding, not single invoice
    $anchor['grand_total'] = $amtInfo['total'];
    $anchor['amount']      = $amtInfo['total'];
    $anchor['currency']    = $amtInfo['sym'];
    // Summarise invoice numbers in a readable way
    $nums = array_map(fn($i) => '#' . ($i['invoice_number'] ?? ''), $invs);
    if (count($nums) > 1) {
        // If > 2 invoices, Meta template param would exceed character limit — use count instead
        $anchor['invoice_number'] = count($nums) > 2
            ? count($nums) . ' invoices'
            : implode(', ', $nums);
    }
    return $anchor;
}


// ================================================================
//  FESTIVAL / BULK CAMPAIGN (scheduled from WhatsApp → Festival & Bulk Campaign)
//  Reads wa_festival_* settings; when the saved schedule time has passed it sends the
//  approved festival template (+ optional image header) to the selected clients, then
//  moves the schedule forward (weekly / monthly / yearly) or clears it (one-time).
//  Needs this cron to run often (e.g. every 5–15 min) so the time is hit.
// ================================================================
function waSetting($db, string $key, string $value): void {
    $q = $db->prepare("SELECT COUNT(*) FROM settings WHERE `key`=?");
    $q->execute([$key]);
    if ((int)$q->fetchColumn() > 0) {
        $db->prepare("UPDATE settings SET `value`=? WHERE `key`=?")->execute([$value, $key]);
    } else {
        $db->prepare("INSERT INTO settings (`key`,`value`) VALUES (?,?)")->execute([$key, $value]);
    }
}

function waFestivalRecipients($db, string $sendTo): array {
    $cols = $db->query("SHOW COLUMNS FROM clients")->fetchAll(PDO::FETCH_COLUMN);
    $sel  = 'id, name, whatsapp, phone' . (in_array('active', $cols, true) ? ', active' : '') . (in_array('status', $cols, true) ? ', status' : '');
    $rows = $db->query("SELECT {$sel} FROM clients")->fetchAll(PDO::FETCH_ASSOC);

    $allowed = null;   // client ids permitted by the "send to" filter
    if ($sendTo === 'paid') {
        $allowed = array_flip(array_map('strval', $db->query("SELECT DISTINCT client_id FROM invoices WHERE status='Paid'")->fetchAll(PDO::FETCH_COLUMN)));
    } elseif ($sendTo === 'active') {
        $allowed = array_flip(array_map('strval', $db->query("SELECT DISTINCT client_id FROM invoices WHERE issued_date > DATE_SUB(CURDATE(), INTERVAL 90 DAY)")->fetchAll(PDO::FETCH_COLUMN)));
    }
    $out = []; $seen = [];
    foreach ($rows as $r) {
        if (array_key_exists('active', $r) && $r['active'] !== null && (int)$r['active'] === 0) continue;
        if (isset($r['status']) && strtolower((string)$r['status']) === 'inactive') continue;
        if ($allowed !== null && !isset($allowed[(string)$r['id']])) continue;
        $ph = preg_replace('/\D/', '', (string)($r['whatsapp'] ?: $r['phone']));
        if (strlen($ph) < 10) continue;
        $key = substr($ph, -10);
        if (isset($seen[$key])) continue;
        $seen[$key] = true;
        $out[] = ['name' => $r['name'] ?: 'Valued Client', 'phone' => $ph];
    }
    return $out;
}

function waRunFestival($db, array $cfg, string $waToken, string $waPid, string $portalBase): void {
    // Saved campaigns live in festival_campaigns (managed from WhatsApp → Festival & Bulk Campaign).
    try {
        $due = $db->query("SELECT * FROM festival_campaigns WHERE active=1 AND schedule IS NOT NULL AND schedule <= NOW() ORDER BY schedule ASC")->fetchAll(PDO::FETCH_ASSOC);
    } catch (Throwable $e) { return; }   // table not created yet = no campaigns saved
    if (!$due) { echo "[Festival] No campaign due.\n"; return; }

    $tplName = trim($cfg['wa_tpl_name_festival'] ?? '');
    $tplLang = trim($cfg['wa_tpl_lang_festival'] ?? '') ?: 'en_US';
    $company = $cfg['company_name'] ?? '';
    $phone   = $cfg['company_phone'] ?? '';
    $site    = rtrim(preg_replace('#/portal/?$#', '/', $portalBase), '/');

    foreach ($due as $camp) {
        $label = "'{$camp['name']}' (#{$camp['id']})";
        if ($tplName === '') {
            echo "[Festival] {$label} is due, but no festival template name is set (WhatsApp → Templates). Skipped.\n";
            $db->prepare("UPDATE festival_campaigns SET last_result=? WHERE id=?")->execute(['Not sent: no template name set', $camp['id']]);
            continue;
        }
        $img = trim((string)$camp['image']);
        if ($img !== '' && !preg_match('#^https?://#i', $img)) $img = $site . '/' . ltrim($img, '/');
        if ($img !== '' && !preg_match('#^https://#i', $img)) {
            echo "[Festival] {$label}: image link must be https — skipped.\n";
            $db->prepare("UPDATE festival_campaigns SET last_result=? WHERE id=?")->execute(['Not sent: image must be https', $camp['id']]);
            continue;
        }

        // Claim the run first (move the schedule on, or switch a one-time campaign off) so an
        // overlapping cron run can never send the same campaign twice.
        $ts = strtotime($camp['schedule']);
        $next = null;
        if (in_array($camp['repeat_mode'], ['weekly', 'monthly', 'yearly'], true)) {
            $step = ['weekly' => '+1 week', 'monthly' => '+1 month', 'yearly' => '+1 year'][$camp['repeat_mode']];
            $n = $ts; $guard = 0;
            while ($n <= time() && $guard++ < 500) $n = strtotime($step, $n);
            $next = date('Y-m-d H:i:s', $n);
        }
        $claim = $db->prepare("UPDATE festival_campaigns SET schedule=?, active=?, last_run=NOW() WHERE id=? AND schedule=?");
        $claim->execute([$next, $next ? 1 : 0, $camp['id'], $camp['schedule']]);
        if ($claim->rowCount() === 0) { echo "[Festival] {$label} already handled by another run.\n"; continue; }

        $targets = waFestivalRecipients($db, $camp['sendto'] ?: 'all');
        echo "[Festival] Sending {$label} to " . count($targets) . " client(s)" . ($img ? ' with image' : '') . "...\n";
        $sent = 0; $failed = 0; $streak = 0;
        foreach ($targets as $t) {
            $params = [$t['name'] ?: '-', $company ?: '-', $phone ?: '-'];
            $ok = waCronSendDirect($waToken, $waPid, $t['phone'], $tplName, $tplLang, $params, $img);
            try {
                $db->prepare("INSERT INTO wa_message_log (entry_id, ts, type, status, client, phone, inv_id, inv_num, inv_amt, inv_status, msg, error)
                              VALUES (?, NOW(), 'festival', ?, ?, ?, '', '', '', '', ?, ?)")
                   ->execute(['cron_festival_' . $camp['id'] . '_' . date('YmdHis') . '_' . substr($t['phone'], -4), $ok ? 'sent_api' : 'failed', $t['name'], $t['phone'], '[cron] ' . $camp['name'], $ok ? null : ($GLOBALS['wa_last_err'] ?? 'send failed')]);
            } catch (Throwable $e) {}
            if ($ok) { $sent++; $streak = 0; }
            else {
                $failed++; $streak++;
                echo "  ❌ {$t['name']} ({$t['phone']}): " . ($GLOBALS['wa_last_err'] ?? 'failed') . "\n";
                if ($streak >= 5 && $sent === 0) { echo "  Stopping — first 5 sends all failed (check template name / approval / image).\n"; break; }
            }
            usleep(350000);
        }
        $res = "{$sent} sent, {$failed} failed";
        $db->prepare("UPDATE festival_campaigns SET last_result=? WHERE id=?")->execute([$res, $camp['id']]);
        echo "[Festival] {$label} done: {$res}." . ($next ? " Next run: {$next}." : " One-time campaign finished.") . "\n";
    }
}

// ================================================================
//  Resolve active tenants, then run the routine above once per tenant
//  against that tenant's own database + own WhatsApp credentials.
// ================================================================
// NOTE: getMasterDB() does NOT throw on failure — db.php catches the
// PDOException internally and calls _dbError(), which prints its own
// error page and exits the process directly. So this is intentionally
// not wrapped in try/catch (it would never fire).
flush_progress();
$master = getMasterDB();

$tenants = $master->query("SELECT id, slug, company_name, db_name FROM tenants WHERE status='active'")->fetchAll(PDO::FETCH_ASSOC);
if (!$tenants) {
    echo "[" . date('Y-m-d H:i:s') . "] No active tenants found. Nothing to do.\n";
    ob_end_flush();
    exit;
}
echo "[" . date('Y-m-d H:i:s') . "] Found " . count($tenants) . " active tenant(s). Starting WA cron run...\n\n";

foreach ($tenants as $tenant) {
    $tenantLabel = $tenant['company_name'] ?: $tenant['slug'];
    echo "── Tenant: {$tenantLabel} ({$tenant['db_name']}) ───────────────────\n";
    $log = [];   // this tenant's messages, merged into $grandLog at the end

    try {
        $db = getDBByName($tenant['db_name']);
        try { $db->exec("SET time_zone = '+05:30'"); } catch (Throwable $e) {}   // NOW()/CURDATE() in Indian time, same as wa_log.php, so log times and the once-a-day guards agree
    } catch (Throwable $e) {
        echo "  ⚠️  Could not connect to this tenant's database — skipping. (" . $e->getMessage() . ")\n\n";
        $tenantsSkipped++;
        continue;
    }

    try {
        $today = date('Y-m-d');
        $log   = [];

        // ── Load all settings ────────────────────────────────────────────
        $cfgRows = $db->query("SELECT `key`, `value` FROM settings")->fetchAll(PDO::FETCH_ASSOC);
        $cfg = [];
        foreach ($cfgRows as $r) $cfg[$r['key']] = $r['value'];

        // ── Meta API credentials ─────────────────────────────────────────
        $waToken = $cfg['wa_token'] ?? '';
        $waPid   = $cfg['wa_pid']   ?? '';

        if (empty($waToken) || empty($waPid)) {
            echo "[" . date('Y-m-d H:i:s') . "] WhatsApp API not configured (wa_token / wa_pid missing). Exiting.\n";
            continue;
        }

        // ── Festival / bulk campaign (independent of reminder automation & send window) ──
        try {
            $fPortal = rtrim($cfg['portal_base_url'] ?? '', '/');
            if (!$fPortal) $fPortal = 'https://invcs.optms.co.in';
            waRunFestival($db, $cfg, $waToken, $waPid, $fPortal . '/portal/');
        } catch (Throwable $eF) {
            echo "  ⚠️  Festival campaign error: " . $eF->getMessage() . "\n";
            error_log('wa_cron festival: ' . $eF->getMessage());
        }

        // ── Automation flags ─────────────────────────────────────────────
        $autoRemind   = ($cfg['wa_auto_remind']   ?? '1') === '1';
        $autoOverdue  = ($cfg['wa_auto_overdue']  ?? '1') === '1';
        $autoFollowup = ($cfg['wa_auto_followup'] ?? '1') === '1';

        if (!$autoRemind && !$autoOverdue && !$autoFollowup) {
            echo "[" . date('Y-m-d H:i:s') . "] All WhatsApp automation is OFF. Nothing to do.\n";
            continue;
        }

        // ── Paused clients / invoices are left out of every automatic reminder ──
        rpEnsureSchema($db);
        $rpSkip = rpSkipSql('i');

        // ── Timing rules from reminder_settings (single source of truth) ─
        $remSettings = [];
        try {
            $remRow = $db->query("SELECT * FROM reminder_settings WHERE id=1")->fetch(PDO::FETCH_ASSOC);
            if ($remRow) $remSettings = $remRow;
        } catch (Exception $e) {}

        $remindDays   = max(1, (int)($remSettings['before_days']  ?? $cfg['before_days']  ?? 3));
        $followupDays = max(1, (int)($remSettings['overdue_freq'] ?? $cfg['overdue_freq']  ?? 7));
        $maxFollowup  = max(1, (int)($remSettings['max_overdue']  ?? $cfg['max_overdue']   ?? 3));
        $onDue        = ($remSettings['on_due'] ?? $cfg['on_due'] ?? '1') == '1'; // == not === (DB returns int)
        $remChannel   = $remSettings['channel'] ?? 'whatsapp'; // 'whatsapp','email','both'
        // WhatsApp reminders only run when the channel is 'whatsapp' or 'both'.
        // ('email' and 'sms' must not send WhatsApp.)
        if (!in_array($remChannel, ['whatsapp', 'both'], true)) {
            echo "[" . date('Y-m-d H:i:s') . "] Reminder channel is '{$remChannel}' (not WhatsApp). WA cron skipping.\n";
            continue;
        }

        // ── Send-time guard ───────────────────────────────────────────────
        // Only applies if send_hour column exists in reminder_settings.
        // If column missing (migration not run yet), skip guard and always run.
        date_default_timezone_set('Asia/Kolkata');
        $sendHour     = isset($remSettings['send_hour']) ? (int)$remSettings['send_hour']   : null;
        $sendMinute   = isset($remSettings['send_hour']) ? (int)($remSettings['send_minute'] ?? 0) : null;

        if ($sendHour !== null) {
            $nowTotalMin  = (int)date('G') * 60 + (int)date('i');
            $sendTotalMin = $sendHour * 60 + $sendMinute;
            $diffMin      = $nowTotalMin - $sendTotalMin;
            // Catch-up: from the configured time until midnight. If the server or cron was down at the
            // exact time, the reminders still go out later the same day. The per-day duplicate guards
            // (and the failed-attempt cap) stop anything being sent twice.
            if ($diffMin < 0 && !isset($_GET['force']) && !defined('CRON_FORCE')) {
                echo "[" . date('Y-m-d H:i:s') . "] Not yet send time (configured: " .
                     sprintf('%02d:%02d', $sendHour, $sendMinute) . " IST, now: " . date('H:i') . "). Exiting.\n";
                continue;
            }
            echo "[" . date('Y-m-d H:i:s') . "] Send time reached (configured: " .
                 sprintf('%02d:%02d', $sendHour, $sendMinute) . " IST, " . $diffMin . " min ago).\n";
        } else {
            echo "[" . date('Y-m-d H:i:s') . "] send_hour not configured — skipping time guard, running now.\n";
        }

        // ── Invoices that cannot be reminded (no phone number): record why, once ──
        try {
            $nSkip = rpLogNoContact($db, 'whatsapp', $remindDays, $onDue, $autoRemind, $autoOverdue || $autoFollowup);
            if ($nSkip) echo "[WA Skipped] {$nSkip} invoice(s) have no phone number — logged in Reminder history\n";
        } catch (Throwable $eSk) { error_log('wa_cron skip log: ' . $eSk->getMessage()); }

        // ── Template names/langs from settings ───────────────────────────
        $tplReminder = $cfg['wa_tpl_name_reminder'] ?? 'payment_reminder';
        $tplLangRem  = $cfg['wa_tpl_lang_reminder'] ?? 'en_US';
        $tplOverdue  = $cfg['wa_tpl_name_overdue']  ?? 'payment_overdue';
        $tplLangOv   = $cfg['wa_tpl_lang_overdue']  ?? 'en_US';
        $tplFollowup = $cfg['wa_tpl_name_followup'] ?? 'invoice_followup';
        $tplLangFu   = $cfg['wa_tpl_lang_followup'] ?? 'en_US';

        // ── Company info ─────────────────────────────────────────────────
        $company = [
            'company_name'  => $cfg['company_name']  ?? '',
            'company_phone' => $cfg['company_phone'] ?? '',
            'upi'           => $cfg['company_upi']   ?? '',
        ];

        // Portal base URL
        $portalBase = rtrim($cfg['portal_base_url'] ?? '', '/');
        if (!$portalBase) {
            try {
                $domainRow = $db->query("SELECT value FROM settings WHERE `key`='app_url' LIMIT 1")->fetch();
                if ($domainRow) $portalBase = rtrim($domainRow['value'], '/');
            } catch (Exception $e) {}
        }
        if (!$portalBase) {
            $portalBase = 'https://invcs.optms.co.in'; // hard fallback for CLI cron
        }
        $portalBase = rtrim($portalBase, '/') . '/portal/';
        // ================================================================
        //  1. PRE-DUE REMINDER (CONSOLIDATED)
        //     One WA message per client even if they have multiple invoices
        //     due on the same reminder date.
        // ================================================================
        if ($autoRemind) {
            $reminderDate = date('Y-m-d', strtotime("+{$remindDays} days"));
            $stmt = $db->prepare("
                SELECT i.*, COALESCE(NULLIF(c.whatsapp,''), NULLIF(c.phone,''), NULLIF(i.client_wa,'')) AS c_phone, COALESCE(c.name, i.client_name) AS client_name
                FROM invoices i
                LEFT JOIN clients c ON c.id = i.client_id
                WHERE i.due_date = ?
                  AND i.status IN ('Pending','Partial','Overdue')
                  AND (NULLIF(c.whatsapp,'') IS NOT NULL OR NULLIF(c.phone,'') IS NOT NULL OR NULLIF(i.client_wa,'') IS NOT NULL)
                {$rpSkip}
                ORDER BY i.due_date ASC
            ");
            $stmt->execute([$reminderDate]);
            $invs   = $stmt->fetchAll(PDO::FETCH_ASSOC);
            $groups = waGroupByClient($invs);
            $sent   = 0;

            foreach ($groups as $group) {
                // Filter out invoices already reminded today
                $eligible = array_filter($group['invs'],
                    fn($inv) => !waAlreadySentToday($db, (int)$inv['id'], 'payment_reminder'));
                if (empty($eligible)) continue;

                $amtInfo    = waGroupTotalAmt($db, array_values($eligible));
                $anchor     = waPickAnchor(array_values($eligible), $amtInfo);
                $portalLink = waGetPortalLink($db, (int)$anchor['id'], $portalBase);
                $params     = waBuildParams('reminder', $anchor, $company, $portalLink);
                $ok         = waCronSend($waToken, $waPid, $group['phone'], $tplReminder, $tplLangRem, $params);

                // Log once per invoice in the group so per-invoice state is tracked
                $invNums = [];
                foreach ($eligible as $inv) {
                    waCronLog($db, (int)$inv['id'], 'payment_reminder', $inv, $tplReminder, $ok);
                    $invNums[] = '#' . ($inv['invoice_number'] ?? '');
                }
                $label  = $ok ? '✅' : '❌';
                $count  = count($eligible);
                $log[]  = "{$label} WA Reminder → {$group['name']} ({$group['phone']}) — " .
                          ($count > 1 ? "{$count} invoices: " . implode(', ', $invNums) : $invNums[0]) .
                          " — Total: {$amtInfo['fmt']}";
                $sent++;
            }
            $total = array_sum(array_map(fn($g) => count($g['invs']), $groups));
            echo "[WA Reminder] {$sent} client(s) notified covering {$total} invoice(s) (due in {$remindDays} days)\n";
        }

        // ================================================================
        //  1b. ON DUE DATE REMINDER (CONSOLIDATED)
        // ================================================================
        if ($autoRemind && $onDue) {
            $stmt = $db->prepare("
                SELECT i.*, COALESCE(NULLIF(c.whatsapp,''), NULLIF(c.phone,''), NULLIF(i.client_wa,'')) AS c_phone, COALESCE(c.name, i.client_name) AS client_name
                FROM invoices i
                LEFT JOIN clients c ON c.id = i.client_id
                WHERE i.due_date = CURDATE()
                  AND i.status IN ('Pending','Partial','Overdue')
                  AND (NULLIF(c.whatsapp,'') IS NOT NULL OR NULLIF(c.phone,'') IS NOT NULL OR NULLIF(i.client_wa,'') IS NOT NULL)
                {$rpSkip}
                ORDER BY i.due_date ASC
            ");
            $stmt->execute();
            $invs   = $stmt->fetchAll(PDO::FETCH_ASSOC);
            $groups = waGroupByClient($invs);
            $sent   = 0;

            foreach ($groups as $group) {
                $eligible = array_filter($group['invs'],
                    fn($inv) => !waAlreadySentToday($db, (int)$inv['id'], 'payment_reminder'));
                if (empty($eligible)) continue;

                $amtInfo    = waGroupTotalAmt($db, array_values($eligible));
                $anchor     = waPickAnchor(array_values($eligible), $amtInfo);
                $portalLink = waGetPortalLink($db, (int)$anchor['id'], $portalBase);
                $params     = waBuildParams('reminder', $anchor, $company, $portalLink);
                $ok         = waCronSend($waToken, $waPid, $group['phone'], $tplReminder, $tplLangRem, $params);

                $invNums = [];
                foreach ($eligible as $inv) {
                    waCronLog($db, (int)$inv['id'], 'payment_reminder', $inv, $tplReminder, $ok);
                    $invNums[] = '#' . ($inv['invoice_number'] ?? '');
                }
                $label = $ok ? '✅' : '❌';
                $count = count($eligible);
                $log[] = "{$label} WA Due Today → {$group['name']} ({$group['phone']}) — " .
                         ($count > 1 ? "{$count} invoices: " . implode(', ', $invNums) : $invNums[0]) .
                         " — Total: {$amtInfo['fmt']}";
                $sent++;
            }
            $total = array_sum(array_map(fn($g) => count($g['invs']), $groups));
            echo "[WA On Due] {$sent} client(s) notified covering {$total} invoice(s)\n";
        }

        // ================================================================
        //  2. OVERDUE ALERT — CONSOLIDATED (first alert per invoice,
        //     but only ONE WA message per client per day)
        // ================================================================
        if ($autoOverdue) {
            $stmt = $db->prepare("
                SELECT i.*, COALESCE(NULLIF(c.whatsapp,''), NULLIF(c.phone,''), NULLIF(i.client_wa,'')) AS c_phone, COALESCE(c.name, i.client_name) AS client_name,
                       DATEDIFF(CURDATE(), i.due_date) AS days_overdue
                FROM invoices i
                LEFT JOIN clients c ON c.id = i.client_id
                WHERE i.due_date < CURDATE()
                  AND i.status IN ('Pending','Partial','Overdue')
                  AND (NULLIF(c.whatsapp,'') IS NOT NULL OR NULLIF(c.phone,'') IS NOT NULL OR NULLIF(i.client_wa,'') IS NOT NULL)
                {$rpSkip}
                ORDER BY i.due_date ASC
            ");
            $stmt->execute();
            $invs   = $stmt->fetchAll(PDO::FETCH_ASSOC);
            $groups = waGroupByClient($invs);
            $sent   = 0;

            foreach ($groups as $group) {
                // Eligible = never had overdue alert, not already sent today, no active promise
                $eligible = array_filter($group['invs'], function($inv) use ($db) {
                    if (waCountSent($db, (int)$inv['id'], 'payment_overdue') > 0) return false;
                    if (waAlreadySentToday($db, (int)$inv['id'], 'payment_overdue'))  return false;
                    if (waHasActivePromise($db, (int)$inv['id']))                     return false;
                    return true;
                });
                if (empty($eligible)) continue;

                $amtInfo    = waGroupTotalAmt($db, array_values($eligible));
                $anchor     = waPickAnchor(array_values($eligible), $amtInfo);
                $portalLink = waGetPortalLink($db, (int)$anchor['id'], $portalBase);
                $params     = waBuildParams('overdue', $anchor, $company, $portalLink);
                $ok         = waCronSend($waToken, $waPid, $group['phone'], $tplOverdue, $tplLangOv, $params);

                $invNums = [];
                foreach ($eligible as $inv) {
                    waCronLog($db, (int)$inv['id'], 'payment_overdue', $inv, $tplOverdue, $ok);
                    $invNums[] = '#' . ($inv['invoice_number'] ?? '');
                }
                $label = $ok ? '✅' : '❌';
                $count = count($eligible);
                $log[] = "{$label} WA Overdue → {$group['name']} — " .
                         ($count > 1 ? "{$count} invoices: " . implode(', ', $invNums) : $invNums[0]) .
                         " — Total: {$amtInfo['fmt']}";
                $sent++;
            }
            $total = array_sum(array_map(fn($g) => count($g['invs']), $groups));
            echo "[WA Overdue] {$sent} client(s) notified covering {$total} eligible invoice(s)\n";
        }

        // ================================================================
        //  3. OVERDUE FOLLOW-UP SEQUENCE — CONSOLIDATED
        //     Per-invoice cap/timing still respected, but one WA per client.
        // ================================================================
        if ($autoFollowup) {
            $stmt = $db->prepare("
                SELECT i.*, COALESCE(NULLIF(c.whatsapp,''), NULLIF(c.phone,''), NULLIF(i.client_wa,'')) AS c_phone, COALESCE(c.name, i.client_name) AS client_name,
                       DATEDIFF(CURDATE(), i.due_date) AS days_overdue
                FROM invoices i
                LEFT JOIN clients c ON c.id = i.client_id
                WHERE i.due_date < CURDATE()
                  AND i.status IN ('Pending','Partial','Overdue')
                  AND (NULLIF(c.whatsapp,'') IS NOT NULL OR NULLIF(c.phone,'') IS NOT NULL OR NULLIF(i.client_wa,'') IS NOT NULL)
                {$rpSkip}
                ORDER BY i.due_date ASC
            ");
            $stmt->execute();
            $invs   = $stmt->fetchAll(PDO::FETCH_ASSOC);
            $groups = waGroupByClient($invs);
            $sent   = 0;

            foreach ($groups as $group) {
                $eligible = array_filter($group['invs'], function($inv) use ($db, $maxFollowup, $followupDays) {
                    $invId = (int)$inv['id'];
                    if (waCountSent($db, $invId, 'payment_overdue') === 0) return false; // first alert not sent yet
                    $fuCount  = waCountSent($db, $invId, 'invoice_followup');
                    if ($fuCount >= $maxFollowup) return false; // cap reached
                    $lastSent = waLastSent($db, $invId, ['payment_overdue', 'invoice_followup']);
                    // compare calendar days (not clock time) so the interval does not drift later by the time of day
                    if ($lastSent && date('Y-m-d', strtotime($lastSent)) > date('Y-m-d', strtotime("-{$followupDays} days"))) return false; // too soon
                    if (waAlreadySentToday($db, $invId, 'invoice_followup')) return false;
                    if (waHasActivePromise($db, $invId)) return false;
                    return true;
                });
                if (empty($eligible)) continue;

                $amtInfo    = waGroupTotalAmt($db, array_values($eligible));
                $anchor     = waPickAnchor(array_values($eligible), $amtInfo);
                $portalLink = waGetPortalLink($db, (int)$anchor['id'], $portalBase);
                $params     = waBuildParams('followup', $anchor, $company, $portalLink);
                $ok         = waCronSend($waToken, $waPid, $group['phone'], $tplFollowup, $tplLangFu, $params);

                $invNums = [];
                foreach ($eligible as $inv) {
                    $fuCount = waCountSent($db, (int)$inv['id'], 'invoice_followup');
                    waCronLog($db, (int)$inv['id'], 'invoice_followup', $inv, $tplFollowup, $ok);
                    $invNums[] = '#' . ($inv['invoice_number'] ?? '');
                }
                $label = $ok ? '✅' : '❌';
                $count = count($eligible);
                $log[] = "{$label} WA Follow-up → {$group['name']} — " .
                         ($count > 1 ? "{$count} invoices: " . implode(', ', $invNums) : $invNums[0]) .
                         " — Total: {$amtInfo['fmt']}";
                $sent++;
            }
            $total = array_sum(array_map(fn($g) => count($g['invs']), $groups));
            echo "[WA Follow-up] {$sent} client(s) notified covering {$total} eligible invoice(s)\n";
        }
    } catch (Throwable $eTenant) {
        echo "  ⚠️  Error processing this tenant: " . $eTenant->getMessage() . "\n";
        error_log("wa_cron tenant {$tenant['slug']} error: " . $eTenant->getMessage());
    }

    $grandLog = array_merge($grandLog, $log);
    $tenantsRun++;
    echo "\n";
    flush_progress();
}

// ================================================================
echo "\n=== WA Cron complete [" . date('Y-m-d H:i:s') . "] ===\n";
echo "Tenants processed: {$tenantsRun}, skipped (connection error): {$tenantsSkipped}\n";
echo implode("\n", $grandLog) . "\n";
echo "Total WA messages processed: " . count($grandLog) . "\n";
ob_end_flush();