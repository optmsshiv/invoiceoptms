<?php
date_default_timezone_set('Asia/Kolkata');
// ================================================================
//  api/cash_in_hand.php — Cash Book (shared fund ledger)
//
//  The user-facing name is now "Cash Book". The file name, the table
//  (cash_in_hand_ledger), the stored payment-mode value "Cash in Hand" and
//  the permission keys (action.cash_in_hand.*) are UNCHANGED on purpose, so
//  old data, saved purchases/expenses and Team Permissions keep working.
//
//  A single shared cash pool the Owner tops up, which Sales Managers/
//  Managers can then draw from when making Purchases or Expenses
//  (payment mode / method = "Cash in Hand"). The balance is allowed to go
//  negative — the UI flags this, it isn't blocked here.
//
//  ALL writes go through includes/cash_book.php (locked + transactional).
//
//  GET                          → balance + paginated ledger. With ?from=&to=
//                                 (a session): the session's own running
//                                 balance, a summary strip (Opening, Receipts,
//                                 Payments, Carried forward, Closing), plus
//                                 `forwarded` (was this session carried
//                                 forward?) and `incoming` (money brought in).
//  GET ?breakdown=1&from=&to=   → money in / money out for a period
//  GET ?check_carried=1&to=     → was the session ending `to` carried forward?
//  GET ?carry_options=1         → which earlier sessions can be carried into
//                                 the ACTIVE session, and why not if not
//  POST ?action=topup           → add cash          — action.cash_in_hand.edit
//  POST ?action=correction      → offsetting entry  — action.cash_in_hand.delete
//  POST ?action=carry_forward   → OWNER ONLY: paired entries, one transfer
//  POST ?action=undo_carry_forward → OWNER ONLY: reverse a transfer (reason
//                                 required); the session can be forwarded again
//  PATCH ?action=edit_topup     → edit the single latest top-up only
//
//  Owner and super_admin always pass regardless of role_permissions.
// ================================================================
ob_start();
error_reporting(0);
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/cash_book.php';
requireLogin();
$db     = getDB();
$method = $_SERVER['REQUEST_METHOD'];
$action = $_GET['action'] ?? '';

function cihIsOwner(): bool {
  return in_array($_SESSION['user_role'] ?? 'viewer', ['owner', 'super_admin'], true);
}
function cihRequirePermission(string $key) {
  if (cihIsOwner()) return currentUser();
  if (!can($key)) {
    jsonResponse(['error' => 'You don\'t have permission to manage the Cash Book. Ask the owner to grant this in Team Permissions.'], 403);
  }
  return currentUser();
}
function cihRequireOwner(string $what) {
  if (!cihIsOwner()) jsonResponse(['error' => "Only the owner can {$what}."], 403);
  return currentUser();
}
function cihDisp(?string $ymd): string {
  return $ymd ? date('d-m-Y', strtotime($ymd)) : '';
}
function cihMoney(float $n): string {
  return '₹' . number_format($n, 2);
}
// Blocks an action on a session that was already carried forward (when the
// strict restriction is on). Shared by top-up and correction.
function cihCheckCarriedRestriction(PDO $db, ?string $sessionToDate, string $what): void {
  $msg = cbSessionLockMessage($db, $sessionToDate, $what);
  if ($msg) jsonResponse(['error' => $msg . ' Editing this session further could drift from what was actually carried.'], 400);
}

// Money a session can show in its summary strip. `to`/`from` are the
// session's dates. Identity: closing = brought forward + receipts − payments
// − carried forward. A refund (a deleted purchase payment / expense) lowers
// Payments rather than inflating Receipts.
function cihSessionSummary(PDO $db, string $from, string $to): array {
  $leg    = cbSqlCarryLeg();
  $refund = cbSqlRefund();
  $sql = "SELECT
      COALESCE(SUM(CASE WHEN COALESCE(reference_type,'') IN ('carry_in','carry_forward')
                        THEN (CASE WHEN direction='in' THEN amount ELSE -amount END) ELSE 0 END),0) AS brought,
      COALESCE(SUM(CASE WHEN COALESCE(reference_type,'') = 'carry_out'
                        THEN (CASE WHEN direction='out' THEN amount ELSE -amount END) ELSE 0 END),0) AS carried_out,
      COALESCE(SUM(CASE WHEN NOT {$leg} AND direction='in'  THEN amount ELSE 0 END),0) AS ins,
      COALESCE(SUM(CASE WHEN NOT {$leg} AND direction='out' THEN amount ELSE 0 END),0) AS outs,
      COALESCE(SUM(CASE WHEN NOT {$leg} AND {$refund} AND direction='in' THEN amount ELSE 0 END),0) AS refunds
    FROM cash_in_hand_ledger WHERE entry_date BETWEEN ? AND ?";
  $st = $db->prepare($sql);
  $st->execute([$from, $to]);
  $r = $st->fetch();
  $brought  = round((float)$r['brought'], 2);
  $carried  = round((float)$r['carried_out'], 2);
  $receipts = round((float)$r['ins']  - (float)$r['refunds'], 2);
  $payments = round((float)$r['outs'] - (float)$r['refunds'], 2);
  return [
    'opening'   => $brought,
    'receipts'  => $receipts,
    'payments'  => $payments,
    'carried'   => $carried,
    'closing'   => round($brought + $receipts - $payments - $carried, 2),
  ];
}

try {
  // DDL first — it would silently commit a transaction if it ran later.
  cbEnsureSchema($db);

  // ── GET ?carry_options=1: which earlier sessions can be carried into the
  // ACTIVE session. Everything is decided here, on the server, so the screen
  // can't offer a session the server would refuse.
  if ($method === 'GET' && !empty($_GET['carry_options'])) {
    $target = cbTargetSession($db);
    if (!$target) {
      jsonResponse(['target' => null, 'options' => [], 'is_owner' => cihIsOwner(),
        'message' => 'Activate a session first (Settings → Date Range Presets). Carry forward moves a balance INTO the active session.']);
    }
    $presets = cbPresets($db);
    $earlier = array_values(array_filter($presets, fn($p) => $p['to'] < $target['from']));
    usort($earlier, fn($a, $b) => strcmp($b['to'], $a['to'])); // nearest first

    $options = [];
    foreach ($earlier as $p) {
      $closing = cbBalanceAsOf($db, $p['to']);
      $fwd     = cbForwardedInfo($db, $p['to']);
      $status  = 'ready'; $reason = '';
      if ($fwd) {
        $status = 'forwarded';
        $reason = 'Already carried forward on ' . cihDisp(substr($fwd['when'], 0, 10)) . ' (' . cihMoney($fwd['amount']) . ')';
      } elseif (abs($closing) < 0.01) {
        $status = 'empty'; $reason = 'Nothing to carry forward (₹0.00)';
      } else {
        foreach ($presets as $q) {
          if ($q['to'] >= $p['to'] || $q['id'] === $p['id']) continue;
          if (cbForwardedInfo($db, $q['to'])) continue;
          $qb = cbBalanceAsOf($db, $q['to']);
          if (abs($qb) >= 0.01) { $status = 'blocked'; $reason = 'Carry forward "' . $q['name'] . '" first (it still holds ' . cihMoney($qb) . ')'; break; }
        }
      }
      $options[] = ['id' => $p['id'], 'name' => $p['name'], 'from' => $p['from'], 'to' => $p['to'],
                    'closing' => $closing, 'status' => $status, 'reason' => $reason];
    }
    jsonResponse([
      'target'   => $target,
      'options'  => $options,
      'is_owner' => cihIsOwner(),
      'message'  => $options ? '' : 'No previous session to carry forward from. A session must end before "' . $target['name'] . '" starts (' . cihDisp($target['from']) . ').',
    ]);
  }

  // ── GET ?check_carried=1&to=: was THIS session's closing balance already
  // carried forward elsewhere? Used for the warning banner and to gate
  // Add Cash/Correction when the strict restriction is on.
  if ($method === 'GET' && !empty($_GET['check_carried'])) {
    $to = $_GET['to'] ?? null;
    if (!$to) jsonResponse(['carried' => false]);
    $f = cbForwardedInfo($db, $to);
    if (!$f) jsonResponse(['carried' => false]);
    jsonResponse([
      'carried' => true, 'amount' => $f['amount'], 'to_date' => $f['target_from'],
      'by_name' => $f['by_name'] ?: 'someone', 'when' => $f['when'],
      'restrict_enabled' => getSetting('cih_restrict_carried_sessions', '1') === '1',
      'transfer_id' => $f['transfer_id'], 'legacy' => $f['legacy'], 'target_name' => $f['target_name'],
      'can_undo' => cihIsOwner() && !$f['legacy'],
    ]);
  }

  // ── GET ?breakdown=1&from=&to=: Money In / Money Out + spend breakdown
  // for a date range. Computed from the Cash Book's OWN entries, so it always
  // agrees with the session's ledger (entries are placed into the session
  // being worked in). Carry-forward legs are movements between sessions and
  // are left out. A refund reduces what was spent instead of counting as
  // new money in.
  if ($method === 'GET' && !empty($_GET['breakdown'])) {
    $from = $_GET['from'] ?? date('Y-m-01');
    $to   = $_GET['to']   ?? date('Y-m-d');
    $leg = cbSqlCarryLeg('l.');
    $sgn = "CASE WHEN l.direction='out' THEN l.amount ELSE -l.amount END";

    $inStmt = $db->prepare("SELECT COALESCE(SUM(l.amount),0) FROM cash_in_hand_ledger l
                             WHERE l.direction='in' AND l.entry_date BETWEEN ? AND ? AND NOT {$leg}
                               AND (l.type='topup' OR " . cbSqlCorrectionRow('l.') . ")");
    $inStmt->execute([$from, $to]);
    $totalIn = (float)$inStmt->fetchColumn();

    $purStmt = $db->prepare("SELECT COALESCE(SUM({$sgn}),0) FROM cash_in_hand_ledger l
                              WHERE l.entry_date BETWEEN ? AND ? AND NOT {$leg} AND " . cbSqlPurchaseRow('l.'));
    $purStmt->execute([$from, $to]);
    $purchaseAmt = round((float)$purStmt->fetchColumn(), 2);

    $expRows = [];
    try {
      $expStmt = $db->prepare("SELECT COALESCE(NULLIF(e.category,''),'Other') AS category, SUM({$sgn}) AS amt
                                 FROM cash_in_hand_ledger l LEFT JOIN expenses e ON e.id = l.reference_id
                                WHERE l.entry_date BETWEEN ? AND ? AND NOT {$leg} AND " . cbSqlExpenseRow('l.') . "
                                GROUP BY COALESCE(NULLIF(e.category,''),'Other') HAVING SUM({$sgn}) > 0.004
                                ORDER BY amt DESC");
      $expStmt->execute([$from, $to]);
      $expRows = $expStmt->fetchAll();
    } catch (Throwable $e) {
      // expenses table missing — still show the spend, just not split by category
      $eStmt = $db->prepare("SELECT COALESCE(SUM({$sgn}),0) AS amt FROM cash_in_hand_ledger l
                              WHERE l.entry_date BETWEEN ? AND ? AND NOT {$leg} AND " . cbSqlExpenseRow('l.'));
      $eStmt->execute([$from, $to]);
      $amt = (float)$eStmt->fetchColumn();
      if ($amt > 0.004) $expRows = [['category' => 'Expense', 'amt' => $amt]];
    }

    $adjOutStmt = $db->prepare("SELECT COALESCE(SUM(l.amount),0) FROM cash_in_hand_ledger l
                                 WHERE l.direction='out' AND l.entry_date BETWEEN ? AND ? AND NOT {$leg} AND " . cbSqlCorrectionRow('l.'));
    $adjOutStmt->execute([$from, $to]);
    $adjOutAmt = (float)$adjOutStmt->fetchColumn();

    $breakdown = [];
    if ($purchaseAmt > 0) $breakdown[] = ['bucket' => 'Purchase', 'amount' => $purchaseAmt];
    foreach ($expRows as $r) {
      if ((float)$r['amt'] > 0) $breakdown[] = ['bucket' => $r['category'] ?: 'Other', 'amount' => round((float)$r['amt'], 2)];
    }
    if ($adjOutAmt > 0) $breakdown[] = ['bucket' => 'Correction', 'amount' => $adjOutAmt];
    usort($breakdown, fn($a, $b) => $b['amount'] <=> $a['amount']);
    $totalOut = max(0, $purchaseAmt) + array_sum(array_column($expRows, 'amt')) + $adjOutAmt;

    jsonResponse(['total_in' => $totalIn, 'total_out' => round($totalOut, 2), 'breakdown' => $breakdown]);
  }

  // ── GET: balance + paginated (optionally date-filtered) history ────
  if ($method === 'GET') {
    $balance = cbBalance($db);
    $limit   = min(200, max(1, (int)($_GET['limit'] ?? 50)));
    $offset  = max(0, (int)($_GET['offset'] ?? 0));

    $where = '1=1';
    $params = [];
    if (!empty($_GET['from'])) { $where .= ' AND l.entry_date >= ?'; $params[] = $_GET['from']; }
    if (!empty($_GET['to']))   { $where .= ' AND l.entry_date <= ?'; $params[] = $_GET['to']; }

    $sessionScoped = !empty($_GET['from']) && !empty($_GET['to']);
    // ?include_expenses=1 shows expense-type rows again. Off by default.
    $includeExpenses = !empty($_GET['include_expenses']);

    $summary = null; $forwarded = null; $incoming = null;

    if ($sessionScoped) {
      // A session shows its OWN running balance, starting at ₹0 — money from
      // an earlier session only appears here as an explicit "brought forward"
      // entry. Walk everything in the range chronologically, assign each row
      // its session-relative balance, then paginate newest-first for display.
      $allStmt = $db->prepare("SELECT l.*, u.name AS created_by_name
                             FROM cash_in_hand_ledger l
                             LEFT JOIN users u ON u.id = l.created_by
                             WHERE {$where}
                             ORDER BY l.entry_date ASC, l.created_at ASC, l.id ASC");
      $allStmt->execute($params);
      $allRows = $allStmt->fetchAll();

      $running = 0;
      foreach ($allRows as &$row) {
        $running += ($row['direction'] === 'in' ? 1 : -1) * (float)$row['amount'];
        $row['balance_after'] = $running;
      }
      unset($row);

      // 'expense' rows count toward the running balance above but aren't
      // listed by default (the Expense table already shows them). Filtered
      // AFTER the balance walk so hiding them can't change another row's balance.
      if (!$includeExpenses) {
        $allRows = array_values(array_filter($allRows, fn($r) => $r['type'] !== 'expense'));
      }

      $total = count($allRows);
      $newestFirst = array_reverse($allRows);
      $rows = array_slice($newestFirst, $offset, $limit);

      $summary = cihSessionSummary($db, $_GET['from'], $_GET['to']);

      // Was THIS session carried forward? (drives the "Already forwarded" banner)
      $f = cbForwardedInfo($db, $_GET['to']);
      if ($f) {
        $forwarded = $f + ['can_undo' => cihIsOwner() && !$f['legacy']];
      }
      // Did money come IN from an earlier session?
      try {
        $in = $db->prepare("SELECT t.id, t.source_name, t.amount, t.created_at FROM cash_book_transfers t
                             WHERE t.target_from = ? AND t.status = 'active' ORDER BY t.id DESC LIMIT 1");
        $in->execute([$_GET['from']]);
        $incoming = $in->fetch() ?: null;
        if ($incoming) $incoming['amount'] = (float)$incoming['amount'];
      } catch (Throwable $e) { $incoming = null; }
    } else {
      $listWhere = $where . ($includeExpenses ? '' : " AND l.type <> 'expense'");
      $stmt = $db->prepare("SELECT l.*, u.name AS created_by_name
                             FROM cash_in_hand_ledger l
                             LEFT JOIN users u ON u.id = l.created_by
                             WHERE {$listWhere}
                             ORDER BY l.id DESC LIMIT {$limit} OFFSET {$offset}");
      $stmt->execute($params);
      $rows = $stmt->fetchAll();

      $countStmt = $db->prepare("SELECT COUNT(*) FROM cash_in_hand_ledger l WHERE {$listWhere}");
      $countStmt->execute($params);
      $total = (int)$countStmt->fetchColumn();
    }

    // The single latest row overall — the frontend uses it to know which
    // top-up, if any, is still safely editable (nothing recorded since it).
    $latestId = (int)($db->query('SELECT id FROM cash_in_hand_ledger ORDER BY id DESC LIMIT 1')->fetchColumn() ?: 0);

    // Balance AS OF the 'to' date, for the Global Date Range filter.
    $balanceAsOf = !empty($_GET['to']) ? cbBalanceAsOf($db, $_GET['to']) : null;

    jsonResponse([
      'balance' => $balance, 'balance_as_of' => $balanceAsOf, 'data' => $rows,
      'total' => $total, 'latest_id' => $latestId,
      'summary' => $summary, 'forwarded' => $forwarded, 'incoming' => $incoming,
      'is_owner' => cihIsOwner(),
    ]);
  }

  // ── POST: add cash ──────────────────────────────────────────
  if ($method === 'POST' && $action === 'topup') {
    $user = cihRequirePermission('action.cash_in_hand.edit');

    $d = json_decode(file_get_contents('php://input'), true);
    if (!$d) jsonResponse(['error' => 'Invalid JSON'], 400);

    $amount = (float)($d['amount'] ?? 0);
    if ($amount <= 0) jsonResponse(['error' => 'Enter an amount greater than 0'], 400);
    $askedDate = cbDateOnly($d['date'] ?? null);
    $note = trim($d['note'] ?? '') ?: 'Funds added';
    cihCheckCarriedRestriction($db, $d['session_to_date'] ?? null, 'this top-up');

    // Cash is added to the session you are WORKING in: a date outside the
    // active session is moved to its nearest edge (and the caller is told).
    $entryDate = cbEntryDate($db, $askedDate);
    $id = cbPost($db, [
      'type' => 'topup', 'direction' => 'in', 'amount' => $amount, 'date' => $entryDate,
      'ref_type' => 'topup', 'note' => $note, 'user_id' => (int)($user['id'] ?? 0),
    ]);

    logActivity((int)($user['id'] ?? 0), 'topup', 'cash_in_hand', $id,
      'Cash Book funded: ' . cihMoney($amount));

    jsonResponse(['success' => true, 'balance' => cbBalance($db), 'entry_date' => $entryDate, 'date_adjusted' => $entryDate !== $askedDate]);
  }

  // ── POST: carry forward (OWNER ONLY) ────────────────────────
  // Moves a past session's true closing balance into the ACTIVE session as a
  // LINKED PAIR of entries under one transfer:
  //   • "Carried forward to <target>"   on the source session's last date
  //   • "Brought forward from <source>" on the target session's first date
  // The pair nets to zero overall (no money is created), and the source
  // session genuinely reads ₹0 afterwards. Before this, a single entry was
  // added to the new session while the old session's rows stayed — counting
  // the same money twice.
  if ($method === 'POST' && $action === 'carry_forward') {
    $user = cihRequireOwner('carry the Cash Book forward');

    $d = json_decode(file_get_contents('php://input'), true);
    if (!$d) jsonResponse(['error' => 'Invalid JSON'], 400);

    $reDate = '/^\d{4}-\d{2}-\d{2}$/';
    $sourceTo = trim((string)($d['source_to_date'] ?? ''));
    if (!preg_match($reDate, $sourceTo)) jsonResponse(['error' => 'Missing or invalid source session end date'], 400);

    $target = cbTargetSession($db);
    if (!$target) jsonResponse(['error' => 'Activate the session you want to carry INTO first (Settings → Date Range Presets).'], 400);
    // The browser may say which session it thinks is active. If that disagrees
    // with the saved one, refuse instead of guessing (someone changed it).
    if (!empty($d['entry_date']) && $d['entry_date'] !== $target['from']) {
      jsonResponse(['error' => 'The active session was changed since this window opened. Close it and try again.'], 409);
    }

    $presets = cbPresets($db);
    $source = null;
    foreach ($presets as $p) {
      if ($p['to'] === $sourceTo && (empty($d['source_preset_id']) || $p['id'] === $d['source_preset_id'])) { $source = $p; break; }
    }
    if (!$source) {
      $source = ['id' => '', 'name' => trim((string)($d['source_session_name'] ?? '')) ?: 'a previous session', 'from' => null, 'to' => $sourceTo];
    }

    // A balance can only move FORWARD in time.
    if ($sourceTo >= $target['from']) {
      jsonResponse(['error' => 'A balance can only be carried forward from an EARLIER session. "' . $source['name'] . '" ends on '
        . cihDisp($sourceTo) . ', which is not before "' . $target['name'] . '" starts on ' . cihDisp($target['from']) . '.'], 400);
    }

    $uid = (int)($user['id'] ?? 0);
    try {
      cbBegin($db);

      // One active transfer per source session — blocks a double-click, or a
      // teammate repeating it. (Undone transfers don't count.)
      $dup = cbForwardedInfo($db, $sourceTo);
      if ($dup) {
        throw new CbUserError('Already carried forward from this session on ' . cihDisp(substr($dup['when'], 0, 10)) . ' by '
          . ($dup['by_name'] ?: 'someone') . ' — ' . cihMoney($dup['amount']) . '. Carrying forward again would count that money twice.', 409);
      }

      // In order: an EARLIER session that still holds an un-forwarded balance
      // has to go first, otherwise its money is swallowed into this one's
      // closing balance and could be forwarded a second time later.
      foreach ($presets as $q) {
        if ($q['to'] >= $sourceTo || ($source['id'] !== '' && $q['id'] === $source['id'])) continue;
        if (cbForwardedInfo($db, $q['to'])) continue;
        $qb = cbBalanceAsOf($db, $q['to']);
        if (abs($qb) >= 0.01) {
          throw new CbUserError('"' . $q['name'] . '" (ends ' . cihDisp($q['to']) . ') still holds ' . cihMoney($qb)
            . ' that has not been carried forward. Carry forward in order — do that session first.', 409);
        }
      }

      $closing = cbBalanceAsOf($db, $sourceTo);
      if (abs($closing) < 0.01) throw new CbUserError('That session\'s closing balance is ₹0 — nothing to carry forward', 400);

      $abs   = abs($closing);
      $outDir = $closing >= 0 ? 'out' : 'in';   // leaves the source…
      $inDir  = $closing >= 0 ? 'in'  : 'out';  // …arrives in the target

      $db->prepare("INSERT INTO cash_book_transfers
          (source_preset_id, source_name, source_from, source_to, target_preset_id, target_name, target_from, target_to,
           amount, status, created_by, created_at)
         VALUES (?,?,?,?,?,?,?,?,?, 'active', ?, ?)")
         ->execute([$source['id'] ?: null, $source['name'], $source['from'], $sourceTo,
                    $target['id'] ?: null, $target['name'], $target['from'], $target['to'],
                    $closing, $uid, date('Y-m-d H:i:s')]);
      $tid = (int)$db->lastInsertId();

      $outId = cbPost($db, [
        'type' => 'carry_forward', 'direction' => $outDir, 'amount' => $abs, 'date' => $sourceTo,
        'ref_type' => 'carry_out', 'ref_id' => $tid, 'source_end_date' => $sourceTo, 'transfer_id' => $tid, 'user_id' => $uid,
        'note' => 'Carried forward to ' . $target['name'] . ' (closing balance as of ' . cihDisp($sourceTo) . ')',
      ]);
      $inId = cbPost($db, [
        'type' => 'carry_forward', 'direction' => $inDir, 'amount' => $abs, 'date' => $target['from'],
        'ref_type' => 'carry_in', 'ref_id' => $tid, 'source_end_date' => $sourceTo, 'transfer_id' => $tid, 'user_id' => $uid,
        'note' => 'Brought forward from ' . $source['name'] . ' (closing balance as of ' . cihDisp($sourceTo) . ')',
      ]);
      $db->prepare('UPDATE cash_book_transfers SET out_entry_id = ?, in_entry_id = ? WHERE id = ?')->execute([$outId, $inId, $tid]);
      cbCommit($db);
    } catch (CbUserError $ue) {
      cbRollback($db);
      jsonResponse(array_merge(['error' => $ue->getMessage()], $ue->extra), $ue->httpStatus);
    } catch (Throwable $ex) {
      cbRollback($db);
      throw $ex;
    }

    logActivity($uid, 'carry_forward', 'cash_in_hand', $tid,
      'Cash Book: ' . cihMoney($abs) . ' carried forward from "' . $source['name'] . '" to "' . $target['name'] . '"');

    jsonResponse(['success' => true, 'transfer_id' => $tid, 'balance' => cbBalance($db), 'amount' => $closing,
                  'source_name' => $source['name'], 'target_name' => $target['name']]);
  }

  // ── POST: undo a carry forward (OWNER ONLY) ─────────────────
  // Posts two reversing entries (the original rows stay visible) and marks
  // the transfer reversed, so the session reads its real balance again and can
  // be carried forward correctly. A reason is required.
  if ($method === 'POST' && $action === 'undo_carry_forward') {
    $user = cihRequireOwner('undo a carry forward');

    $d = json_decode(file_get_contents('php://input'), true);
    if (!$d) jsonResponse(['error' => 'Invalid JSON'], 400);
    $tid = (int)($d['transfer_id'] ?? 0);
    $reason = trim((string)($d['reason'] ?? ''));
    $confirm = !empty($d['confirm']);
    if (!$tid) jsonResponse(['error' => 'transfer_id is required'], 400);
    if ($reason === '') jsonResponse(['error' => 'Please give a reason for undoing this carry forward'], 400);
    $reason = mb_substr($reason, 0, 200);
    $uid = (int)($user['id'] ?? 0);

    try {
      cbBegin($db);
      $st = $db->prepare('SELECT * FROM cash_book_transfers WHERE id = ? FOR UPDATE');
      $st->execute([$tid]);
      $tr = $st->fetch();
      if (!$tr) throw new CbUserError('Carry forward not found', 404);
      if ($tr['status'] !== 'active') throw new CbUserError('This carry forward was already undone', 409);

      // Last in, first out: if the money that arrived in the target was itself
      // carried onward, that one has to be undone first.
      if ($tr['target_to']) {
        $onward = cbForwardedInfo($db, $tr['target_to']);
        if ($onward) {
          throw new CbUserError('"' . $tr['target_name'] . '" has itself been carried forward (' . cihMoney($onward['amount'])
            . '). Undo that carry forward first, then this one.', 409);
        }
      }

      // Has the target already spent part of what it was given? Undoing takes
      // the full amount back out of it, so it could go below zero.
      $amount = (float)$tr['amount'];
      $targetBal = cbBalanceAsOf($db, $tr['target_to'] ?: date('Y-m-d'));
      $afterUndo = round($targetBal - $amount, 2);
      if ($afterUndo < -0.004 && !$confirm) {
        throw new CbUserError('"' . $tr['target_name'] . '" has already used part of this money. It is at ' . cihMoney($targetBal)
          . ' now, and undoing would leave it at ' . cihMoney($afterUndo) . '. Confirm to undo anyway.', 409,
          ['needs_confirm' => true, 'target_balance' => $targetBal, 'after_undo' => $afterUndo]);
      }

      $abs = abs($amount);
      $outDirOrig = $amount >= 0 ? 'out' : 'in';
      $inDirOrig  = $amount >= 0 ? 'in'  : 'out';
      $revOut = cbPost($db, [
        'type' => 'adjustment', 'direction' => $inDirOrig === 'in' ? 'out' : 'in', 'amount' => $abs,
        'date' => $tr['target_from'], 'ref_type' => 'carry_in', 'ref_id' => $tid, 'source_end_date' => $tr['source_to'],
        'transfer_id' => $tid, 'user_id' => $uid,
        'note' => 'Undone: brought forward from ' . $tr['source_name'] . ' — ' . $reason,
      ]);
      $revIn = cbPost($db, [
        'type' => 'adjustment', 'direction' => $outDirOrig === 'out' ? 'in' : 'out', 'amount' => $abs,
        'date' => $tr['source_to'], 'ref_type' => 'carry_out', 'ref_id' => $tid, 'source_end_date' => $tr['source_to'],
        'transfer_id' => $tid, 'user_id' => $uid,
        'note' => 'Undone: carried forward to ' . $tr['target_name'] . ' — ' . $reason,
      ]);
      $db->prepare("UPDATE cash_book_transfers SET status='reversed', reversed_by=?, reversed_at=?, reverse_reason=? WHERE id=?")
         ->execute([$uid, date('Y-m-d H:i:s'), $reason, $tid]);
      cbCommit($db);
    } catch (CbUserError $ue) {
      cbRollback($db);
      jsonResponse(array_merge(['error' => $ue->getMessage()], $ue->extra), $ue->httpStatus);
    } catch (Throwable $ex) {
      cbRollback($db);
      throw $ex;
    }

    logActivity($uid, 'undo_carry_forward', 'cash_in_hand', $tid,
      'Cash Book: carry forward of ' . cihMoney(abs($amount)) . ' from "' . $tr['source_name'] . '" undone — ' . $reason);

    jsonResponse(['success' => true, 'balance' => cbBalance($db)]);
  }

  // ── POST: correction — fixes a mistake WITHOUT rewriting history.
  // Posts a standalone offsetting entry (positive or negative) with a
  // required note, so both the mistaken entry and the fix stay visible.
  if ($method === 'POST' && $action === 'correction') {
    $user = cihRequirePermission('action.cash_in_hand.delete');

    $d = json_decode(file_get_contents('php://input'), true);
    if (!$d) jsonResponse(['error' => 'Invalid JSON'], 400);

    $amount = (float)($d['amount'] ?? 0);
    if ($amount == 0) jsonResponse(['error' => 'Enter a non-zero amount (positive to add, negative to remove)'], 400);
    $note = trim($d['note'] ?? '');
    if (!$note) jsonResponse(['error' => 'A note explaining the correction is required'], 400);
    $askedDate = cbDateOnly($d['date'] ?? null);
    cihCheckCarriedRestriction($db, $d['session_to_date'] ?? null, 'this correction');

    $entryDate = cbEntryDate($db, $askedDate);
    $id = cbPost($db, [
      'type' => 'adjustment', 'direction' => $amount > 0 ? 'in' : 'out', 'amount' => abs($amount), 'date' => $entryDate,
      'ref_type' => 'adjustment', 'note' => 'Correction: ' . $note, 'user_id' => (int)($user['id'] ?? 0),
    ]);

    logActivity((int)($user['id'] ?? 0), 'correction', 'cash_in_hand', $id,
      'Cash Book correction: ' . ($amount > 0 ? '+' : '-') . cihMoney(abs($amount)) . ' — ' . $note);

    jsonResponse(['success' => true, 'balance' => cbBalance($db), 'entry_date' => $entryDate, 'date_adjusted' => $entryDate !== $askedDate]);
  }

  // ── PATCH: direct edit of a top-up — ONLY when it's still the single
  // latest row in the whole ledger (nothing recorded since it, so no other
  // balance depends on the value being changed). Otherwise rejected — use a
  // correction entry instead.
  if ($method === 'PATCH' && $action === 'edit_topup') {
    $user = cihRequirePermission('action.cash_in_hand.edit');

    $d = json_decode(file_get_contents('php://input'), true);
    if (!$d) jsonResponse(['error' => 'Invalid JSON'], 400);
    $id = (int)($d['id'] ?? 0);
    if (!$id) jsonResponse(['error' => 'id is required'], 400);
    $newAmount = (float)($d['amount'] ?? 0);
    if ($newAmount <= 0) jsonResponse(['error' => 'Enter an amount greater than 0'], 400);
    $newNote = trim($d['note'] ?? '') ?: 'Funds added';

    $oldAmount = 0.0; $newBalance = 0.0;
    try {
      cbBegin($db); // lock first, THEN decide whether it is still the latest row
      $entryStmt = $db->prepare('SELECT * FROM cash_in_hand_ledger WHERE id = ? FOR UPDATE');
      $entryStmt->execute([$id]);
      $entry = $entryStmt->fetch();
      if (!$entry) throw new CbUserError('Entry not found', 404);
      if ($entry['type'] !== 'topup') throw new CbUserError('Only top-up entries can be edited', 400);

      $latestId = (int)($db->query('SELECT id FROM cash_in_hand_ledger ORDER BY id DESC LIMIT 1')->fetchColumn() ?: 0);
      if ($id !== $latestId) {
        throw new CbUserError('This entry can no longer be edited directly — other activity (a purchase, expense, or another top-up) has happened since it was added, so changing it now would make the balance history inconsistent. Add a correction entry instead.', 409);
      }

      $newDate = cbEntryDate($db, $d['date'] ?? $entry['entry_date']);
      $prevStmt = $db->prepare('SELECT balance_after FROM cash_in_hand_ledger WHERE id < ? ORDER BY id DESC LIMIT 1');
      $prevStmt->execute([$id]);
      $prevBalance = (float)($prevStmt->fetchColumn() ?: 0);
      $newBalance = round($prevBalance + $newAmount, 2);
      $oldAmount = (float)$entry['amount'];

      $db->prepare('UPDATE cash_in_hand_ledger SET entry_date=?, amount=?, balance_after=?, note=? WHERE id=?')
         ->execute([$newDate, $newAmount, $newBalance, $newNote, $id]);
      cbCommit($db);
    } catch (CbUserError $ue) {
      cbRollback($db);
      jsonResponse(array_merge(['error' => $ue->getMessage()], $ue->extra), $ue->httpStatus);
    } catch (Throwable $ex) {
      cbRollback($db);
      throw $ex;
    }

    logActivity((int)($user['id'] ?? 0), 'edit', 'cash_in_hand', $id,
      "Cash Book top-up edited: {$oldAmount} → {$newAmount}");

    jsonResponse(['success' => true, 'balance' => $newBalance]);
  }

  jsonResponse(['error' => 'Unknown request'], 400);

} catch (Throwable $e) {
  cbRollback($db); // no-op unless a Cash Book transaction is still open
  error_log('cash_in_hand.php error: ' . $e->getMessage());
  jsonResponse(['error' => 'Cash Book API error: ' . $e->getMessage()], 500);
}
