<?php
// ================================================================
//  api/statement.php — shareable Client Onboarding Statement
//
//  POST ?action=create   (logged in)  body: { client_id, days? | expires_date? }
//        → creates a private link, returns { url, expires_at, expires_label }
//          default validity is 5 days; or send days (1-365) or expires_date (YYYY-MM-DD)
//  GET  ?t=TOKEN         (PUBLIC, no login) → the statement page (mobile friendly, printable)
//
//  The page always shows LIVE figures, calculated here with the same rules as the
//  Onboarding Statement pop-up in the app:
//    Billed  = invoices issued in the month (Cancelled / Draft / Estimate are not counted)
//    Paid    = payments received in the month
//    Balance = billed − paid − settlement discount, carried forward month to month
// ================================================================
date_default_timezone_set('Asia/Kolkata');
require_once __DIR__ . '/../config/db.php';

// Public route (no session) — same single database the customer portal is pinned to.
if (!defined('STATEMENT_TENANT_DB')) define('STATEMENT_TENANT_DB', 'edrppymy_optms_invoice');

function stmtEnsureSchema(PDO $db): void {
    $db->exec("CREATE TABLE IF NOT EXISTS `statement_links` (
        `id`           INT UNSIGNED NOT NULL AUTO_INCREMENT,
        `token`        VARCHAR(64)  NOT NULL,
        `client_id`    INT UNSIGNED NOT NULL,
        `expires_at`   DATETIME     NOT NULL,
        `created_by`   VARCHAR(120) NULL,
        `created_at`   DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
        `views`        INT UNSIGNED NOT NULL DEFAULT 0,
        `last_viewed`  DATETIME     NULL,
        PRIMARY KEY (`id`),
        UNIQUE KEY `uk_stmt_token` (`token`),
        INDEX `idx_stmt_client` (`client_id`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
}

function h($v): string { return htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8'); }
function money($v): string { return '₹' . number_format((float)$v, 2, '.', ','); }  // Indian grouping below
function moneyIN($v): string {
    $v = round((float)$v, 2); $neg = $v < 0; $v = abs($v);
    $int = (string)floor($v); $dec = sprintf('%02d', round(($v - floor($v)) * 100));
    $last3 = substr($int, -3); $rest = substr($int, 0, -3);
    if ($rest !== '') $rest = preg_replace('/\B(?=(\d{2})+(?!\d))/', ',', $rest) . ',';
    return ($neg ? '-' : '') . '₹' . $rest . $last3 . '.' . $dec;
}
function dispDate(string $ymd): string { return $ymd === '' ? '—' : date('j M Y', strtotime($ymd)); }

/** Whole months from $from to $to plus leftover days (same rule as the app's tenure()). */
function stmtTenureText(string $from, string $to): string {
    $a = new DateTime($from); $b = new DateTime($to);
    if ($b < $a) $b = clone $a;
    $diff = $a->diff($b);
    $months = $diff->y * 12 + $diff->m;
    $y = intdiv($months, 12); $m = $months % 12; $d = $diff->d;
    $out = [];
    if ($y) $out[] = $y . ($y === 1 ? ' yr' : ' yrs');
    if ($m) $out[] = $m . ($m === 1 ? ' month' : ' months');
    if (!$out) $out[] = $d . ($d === 1 ? ' day' : ' days');
    return implode(' ', $out);
}

/** The statement numbers for one client, up to today. Returns null if the client does not exist. */
function stmtBuild(PDO $db, int $clientId): ?array {
    $today = date('Y-m-d');
    $cs = $db->prepare('SELECT * FROM clients WHERE id = ? LIMIT 1');
    $cs->execute([$clientId]);
    $c = $cs->fetch(PDO::FETCH_ASSOC);
    if (!$c) return null;

    $is = $db->prepare("SELECT id, DATE(issued_date) AS d, grand_total AS amount FROM invoices
                        WHERE client_id = ? AND status NOT IN ('Cancelled','Draft','Estimate')");
    $is->execute([$clientId]);
    $invAll = $is->fetchAll(PDO::FETCH_ASSOC);
    $ids = array_map(fn($r) => (int)$r['id'], $invAll);

    $invs = [];
    foreach ($invAll as $r) { if ($r['d'] && $r['d'] <= $today) $invs[] = ['date' => $r['d'], 'amount' => (float)$r['amount']]; }

    $pays = [];
    if ($ids) {
        $in = implode(',', array_fill(0, count($ids), '?'));
        $ps = $db->prepare("SELECT DATE(payment_date) AS d, amount, COALESCE(settlement_discount,0) AS disc
                            FROM payments WHERE invoice_id IN ($in) ORDER BY payment_date ASC");
        $ps->execute($ids);
        foreach ($ps->fetchAll(PDO::FETCH_ASSOC) as $r) {
            if ($r['d'] && $r['d'] <= $today) $pays[] = ['date' => $r['d'], 'amount' => (float)$r['amount'], 'disc' => (float)$r['disc']];
        }
    }

    // Onboarded on = earliest of: client added, first invoice, first payment
    $cands = [];
    foreach (['created_at', 'created', 'added_on', 'onboarded_on', 'onboarded_at', 'since'] as $col) {
        if (!empty($c[$col]) && preg_match('/^\d{4}-\d{2}-\d{2}/', (string)$c[$col])) { $cands[] = substr((string)$c[$col], 0, 10); break; }
    }
    if ($invs) $cands[] = min(array_column($invs, 'date'));
    if ($pays) $cands[] = min(array_column($pays, 'date'));
    sort($cands);
    $since = $cands[0] ?? '';

    $rows = []; $tot = ['inv' => 0, 'billed' => 0.0, 'paid' => 0.0, 'disc' => 0.0];
    if ($since !== '') {
        $by = [];
        for ($k = substr($since, 0, 7); $k <= substr($today, 0, 7); $k = date('Y-m', strtotime($k . '-01 +1 month'))) {
            $by[$k] = ['key' => $k, 'label' => date('M Y', strtotime($k . '-01')), 'inv' => 0, 'billed' => 0.0, 'paid' => 0.0, 'disc' => 0.0, 'closing' => 0.0];
        }
        foreach ($invs as $i)  { if ($i['date'] >= $since) { $k = substr($i['date'], 0, 7); $by[$k]['inv']++; $by[$k]['billed'] += $i['amount']; } }
        foreach ($pays as $p)  { if ($p['date'] >= $since) { $k = substr($p['date'], 0, 7); $by[$k]['paid'] += $p['amount']; $by[$k]['disc'] += $p['disc']; } }
        $run = 0.0;
        foreach ($by as $r) {
            $run += $r['billed'] - $r['paid'] - $r['disc'];
            $r['closing'] = $run;
            $tot['inv'] += $r['inv']; $tot['billed'] += $r['billed']; $tot['paid'] += $r['paid']; $tot['disc'] += $r['disc'];
            $rows[] = $r;
        }
    }
    $tot['closing'] = $tot['billed'] - $tot['paid'] - $tot['disc'];
    $monthsPaid = count(array_filter($rows, fn($r) => $r['paid'] > 0));
    return ['client' => $c, 'today' => $today, 'since' => $since, 'rows' => $rows, 'totals' => $tot,
            'monthsPaid' => $monthsPaid, 'avgPaid' => $rows ? $tot['paid'] / count($rows) : 0];
}

function stmtSettings(PDO $db): array {
    $out = [];
    foreach ($db->query("SELECT `key`, value FROM settings")->fetchAll(PDO::FETCH_ASSOC) as $r) $out[$r['key']] = $r['value'];
    return $out;
}

function stmtPage(string $title, string $inner): void {
    header('Content-Type: text/html; charset=utf-8');
    header('X-Robots-Tag: noindex, nofollow');
    header('Cache-Control: no-store');
    echo '<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">'
       . '<meta name="robots" content="noindex,nofollow"><title>' . h($title) . '</title>'
       . '<style>
:root{--ink:#0f172a;--mut:#64748b;--line:#e2e8f0;--bg:#f1f5f9;--card:#fff;--teal:#0f766e;--green:#15803d;--red:#b91c1c}
*{box-sizing:border-box}body{margin:0;background:var(--bg);color:var(--ink);font:15px/1.5 -apple-system,Segoe UI,Roboto,Helvetica,Arial,sans-serif}
.wrap{max-width:760px;margin:0 auto;padding:16px}
.card{background:var(--card);border:1px solid var(--line);border-radius:14px;padding:18px;margin-bottom:14px}
.head{display:flex;gap:14px;align-items:center}.logo{max-height:52px;max-width:140px;object-fit:contain}
.co{font-size:18px;font-weight:700}.sub{color:var(--mut);font-size:13px}
h1{font-size:20px;margin:0 0 2px}.tiles{display:grid;grid-template-columns:repeat(3,1fr);gap:10px;margin-bottom:14px}
.tile{background:var(--card);border:1px solid var(--line);border-radius:12px;padding:12px}.tl{font-size:11px;text-transform:uppercase;letter-spacing:.6px;color:var(--mut);font-weight:600}
.tv{font-size:19px;font-weight:700;margin-top:2px}.tv.g{color:var(--green)}.tv.r{color:var(--red)}
.scroll{overflow-x:auto}table{width:100%;border-collapse:collapse;min-width:480px}th{font-size:11px;text-transform:uppercase;letter-spacing:.5px;color:var(--mut);text-align:right;padding:9px 8px;border-bottom:2px solid var(--line);background:#f8fafc}
th:first-child,td:first-child{text-align:left}td{padding:9px 8px;border-bottom:1px solid var(--line);text-align:right;font-variant-numeric:tabular-nums}
td.p{color:var(--green);font-weight:600}tr.q td{color:#94a3b8}tfoot td{font-weight:700;background:#f8fafc;border-top:2px solid var(--line)}
.note{color:var(--mut);font-size:12.5px;font-style:italic;margin-top:8px}.foot{color:var(--mut);font-size:12px;text-align:center;margin:6px 0 24px}
.btn{display:inline-block;background:var(--teal);color:#fff;border:0;border-radius:9px;padding:10px 16px;font:600 14px inherit;cursor:pointer}
.err{text-align:center;padding:40px 16px}.err h1{font-size:19px}
@media(max-width:520px){.tiles{grid-template-columns:1fr}.wrap{padding:10px}}
@media print{body{background:#fff}.btn,.noprint{display:none}.card,.tile{border-color:#cbd5e1}.wrap{max-width:none;padding:0}}
</style></head><body><div class="wrap">' . $inner . '</div></body></html>';
}

/* ───────────────────────── PUBLIC: view a statement ───────────────────────── */
if (isset($_GET['t'])) {
    $tok = (string)$_GET['t'];
    if (!preg_match('/^[0-9a-f]{32}$/', $tok)) {
        http_response_code(404);
        stmtPage('Statement', '<div class="card err"><h1>Link not valid</h1><p class="sub">Please ask for a new statement link.</p></div>');
        exit;
    }
    try {
        $db = getDBByName(STATEMENT_TENANT_DB);
        $db->exec("SET time_zone = '+05:30'");
        stmtEnsureSchema($db);
        $q = $db->prepare('SELECT client_id, expires_at FROM statement_links WHERE token = ? LIMIT 1');
        $q->execute([$tok]);
        $link = $q->fetch(PDO::FETCH_ASSOC);
        if (!$link) {
            http_response_code(404);
            stmtPage('Statement', '<div class="card err"><h1>Link not valid</h1><p class="sub">Please ask for a new statement link.</p></div>');
            exit;
        }
        if (strtotime($link['expires_at']) < time()) {
            http_response_code(410);
            stmtPage('Statement', '<div class="card err"><h1>This link has expired</h1><p class="sub">Please ask for a new statement link.</p></div>');
            exit;
        }
        $d = stmtBuild($db, (int)$link['client_id']);
        if (!$d) {
            http_response_code(404);
            stmtPage('Statement', '<div class="card err"><h1>Statement not available</h1></div>');
            exit;
        }
        $db->prepare('UPDATE statement_links SET views = views + 1, last_viewed = NOW() WHERE token = ?')->execute([$tok]);
        $st = stmtSettings($db);
    } catch (Throwable $e) {
        error_log('statement.php view: ' . $e->getMessage());
        http_response_code(500);
        stmtPage('Statement', '<div class="card err"><h1>Something went wrong</h1><p class="sub">Please try again later.</p></div>');
        exit;
    }

    $co   = (string)($st['company_name'] ?? '');
    $logo = (string)($st['company_logo'] ?? '');
    $logoOk = preg_match('#^(https?://|data:image/)#i', $logo);
    $c = $d['client']; $t = $d['totals']; $bal = $t['closing'];

    if ($d['since'] === '') {
        stmtPage('Statement', '<div class="card"><div class="co">' . h($co) . '</div><h1>Account statement</h1><p class="sub">No invoices or payments yet for ' . h($c['name']) . '.</p></div>');
        exit;
    }

    $in = '<div class="card"><div class="head">' . ($logoOk ? '<img class="logo" src="' . h($logo) . '" alt="">' : '')
        . '<div><div class="co">' . h($co) . '</div><div class="sub">Account statement for <b>' . h($c['name']) . '</b></div></div></div>'
        . '<div class="sub" style="margin-top:10px">With us since <b>' . h(dispDate($d['since'])) . '</b> (' . h(stmtTenureText($d['since'], $d['today'])) . ') · Statement date ' . h(dispDate($d['today'])) . '</div></div>';

    $in .= '<div class="tiles">'
        . '<div class="tile"><div class="tl">Total paid</div><div class="tv g">' . h(moneyIN($t['paid'])) . '</div><div class="sub">' . $d['monthsPaid'] . ' of ' . count($d['rows']) . ' months with a payment</div></div>'
        . '<div class="tile"><div class="tl">Total billed</div><div class="tv">' . h(moneyIN($t['billed'])) . '</div><div class="sub">' . $t['inv'] . ' invoice' . ($t['inv'] === 1 ? '' : 's') . '</div></div>'
        . '<div class="tile"><div class="tl">Balance due</div><div class="tv ' . ($bal > 0.004 ? 'r' : 'g') . '">' . h(moneyIN(max(0, $bal))) . '</div><div class="sub">'
        . ($bal > 0.004 ? 'as of ' . h(dispDate($d['today'])) : ($bal < -0.004 ? 'advance ' . h(moneyIN(-$bal)) : 'all settled')) . '</div></div></div>';

    $showDisc = $t['disc'] > 0.004;
    $tr = '';
    foreach ($d['rows'] as $r) {
        $quiet = ($r['billed'] || $r['paid']) ? '' : ' class="q"';
        $tr .= '<tr' . $quiet . '><td>' . h($r['label']) . '</td><td>' . ($r['inv'] ?: '—') . '</td><td>' . ($r['billed'] ? h(moneyIN($r['billed'])) : '—') . '</td>'
             . '<td' . ($r['paid'] ? ' class="p"' : '') . '>' . ($r['paid'] ? h(moneyIN($r['paid'])) : '—') . '</td>'
             . ($showDisc ? '<td>' . ($r['disc'] ? h(moneyIN($r['disc'])) : '—') . '</td>' : '')
             . '<td>' . h(moneyIN($r['closing'])) . '</td></tr>';
    }
    $in .= '<div class="card"><div class="scroll"><table><thead><tr><th>Month</th><th>Invoices</th><th>Billed</th><th>Paid</th>'
        . ($showDisc ? '<th>Discount</th>' : '') . '<th>Balance</th></tr></thead><tbody>' . $tr . '</tbody><tfoot><tr><td>Total</td><td>' . $t['inv'] . '</td><td>' . h(moneyIN($t['billed'])) . '</td><td>' . h(moneyIN($t['paid'])) . '</td>'
        . ($showDisc ? '<td>' . h(moneyIN($t['disc'])) . '</td>' : '') . '<td>' . h(moneyIN($t['closing'])) . '</td></tr></tfoot></table></div>'
        . '<div class="note">Each payment appears in the month it was received, not in the month of its invoice.</div>'
        . '<div class="note">Billed = invoices issued in the month. Paid = payments received in the month. Balance = billed − paid − settlement discount, carried forward month to month.</div></div>';

    $in .= '<div class="noprint" style="text-align:center;margin-bottom:10px"><button class="btn" onclick="window.print()">Print / Save as PDF</button></div>'
        . '<div class="foot">This is a computer-generated statement from ' . h($co) . '. This link is valid until ' . h(date('j M Y', strtotime($link['expires_at']))) . '.</div>';
    stmtPage('Statement — ' . $c['name'], $in);
    exit;
}

/* ───────────────────────── LOGGED IN: create a link ───────────────────────── */
require_once __DIR__ . '/../includes/auth.php';
requireLogin();
header('Content-Type: application/json');

function stmtJson(array $a, int $code = 200): void { http_response_code($code); echo json_encode($a); exit; }

$action = $_GET['action'] ?? '';
if ($_SERVER['REQUEST_METHOD'] !== 'POST' || $action !== 'create') stmtJson(['success' => false, 'error' => 'Unknown request'], 400);

try {
    $db = getDB();
    $db->exec("SET time_zone = '+05:30'");
    stmtEnsureSchema($db);
    $in = json_decode(file_get_contents('php://input'), true) ?: [];
    $cid = (int)($in['client_id'] ?? 0);
    $cs = $db->prepare('SELECT id, name FROM clients WHERE id = ? LIMIT 1');
    $cs->execute([$cid]);
    if (!$cs->fetch()) stmtJson(['success' => false, 'error' => 'Client not found'], 404);

    // Validity: a custom end date, or a number of days (default 5)
    $today = new DateTime('today');
    if (!empty($in['expires_date'])) {
        $dt = DateTime::createFromFormat('Y-m-d', (string)$in['expires_date']);
        if (!$dt || $dt->format('Y-m-d') !== $in['expires_date']) stmtJson(['success' => false, 'error' => 'Invalid date'], 400);
        $dt->setTime(23, 59, 59);
        if ($dt < new DateTime('now')) stmtJson(['success' => false, 'error' => 'The end date must be today or later'], 400);
        if ($dt > (clone $today)->modify('+365 days')->setTime(23, 59, 59)) stmtJson(['success' => false, 'error' => 'The link can be valid for at most 365 days'], 400);
        $exp = $dt;
    } else {
        $days = (int)($in['days'] ?? 5);
        if ($days < 1 || $days > 365) stmtJson(['success' => false, 'error' => 'Days must be between 1 and 365'], 400);
        $exp = (clone $today)->modify('+' . ($days - 1) . ' days')->setTime(23, 59, 59);   // "5 days" = today + the next 4 days, through midnight
    }

    $token = bin2hex(random_bytes(16));
    $by = (string)($_SESSION['user_name'] ?? $_SESSION['name'] ?? '');
    $db->prepare('INSERT INTO statement_links (token, client_id, expires_at, created_by) VALUES (?,?,?,?)')
       ->execute([$token, $cid, $exp->format('Y-m-d H:i:s'), $by]);

    try {
        if (function_exists('logActivity')) {
            $cn = $db->prepare('SELECT name FROM clients WHERE id=?'); $cn->execute([$cid]);
            logActivity((int)($_SESSION['user_id'] ?? 0), 'statement_link', 'client', $cid,
                'Statement link created for ' . ((string)$cn->fetchColumn() ?: ('client #' . $cid)) . ' — valid until ' . $exp->format('j M Y'));
        }
    } catch (Throwable $e) { error_log('statement activity: ' . $e->getMessage()); }

    $host = $_SERVER['HTTP_HOST'] ?? '';
    $base = rtrim(str_replace('\\', '/', dirname($_SERVER['SCRIPT_NAME'] ?? '/api/statement.php')), '/');   // …/api
    $url  = 'https://' . $host . $base . '/statement.php?t=' . $token;
    stmtJson(['success' => true, 'url' => $url, 'expires_at' => $exp->format('Y-m-d H:i:s'), 'expires_label' => $exp->format('j M Y')]);
} catch (Throwable $e) {
    error_log('statement.php create: ' . $e->getMessage());
    stmtJson(['success' => false, 'error' => 'Could not create the link'], 500);
}
