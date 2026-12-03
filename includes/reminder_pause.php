<?php
// ================================================================
//  includes/reminder_pause.php — "Pause reminders" for a client or one invoice
//
//  Shared by api/reminders.php (set / resume / list), api/wa_cron.php and
//  api/email_cron.php (skip paused clients/invoices).
//
//  A pause is a row in `reminder_pauses`. It is ACTIVE while
//     released_at IS NULL  AND  (until_date IS NULL OR until_date >= today)
//  so a pause with an end date lifts itself; nothing has to run to resume it.
//  Rows are never deleted — resuming only stamps released_at, so there is a
//  history of who paused what, and why.
//
//  Only AUTOMATIC reminders are blocked. Invoices, statements, festival
//  campaigns and recurring-invoice emails are not reminders and are untouched.
// ================================================================

if (!function_exists('rpEnsureSchema')) {

    /** Create the table on first use (self-migrating, like the other tables). */
    function rpEnsureSchema(PDO $db): void {
        static $done = [];
        $key = spl_object_id($db);
        if (isset($done[$key])) return;
        $db->exec("CREATE TABLE IF NOT EXISTS `reminder_pauses` (
            `id`               INT UNSIGNED NOT NULL AUTO_INCREMENT,
            `scope`            VARCHAR(10)  NOT NULL,
            `ref_id`           INT UNSIGNED NOT NULL,
            `ref_name`         VARCHAR(200) NULL,
            `until_date`       DATE         NULL,
            `reason`           VARCHAR(255) NULL,
            `created_by`       INT UNSIGNED NULL,
            `created_by_name`  VARCHAR(120) NULL,
            `created_at`       DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
            `released_at`      DATETIME     NULL,
            `released_by_name` VARCHAR(120) NULL,
            `release_note`     VARCHAR(40)  NULL,
            PRIMARY KEY (`id`),
            INDEX `idx_rp_scope_ref` (`scope`, `ref_id`, `released_at`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        $done[$key] = true;
    }

    /**
     * SQL to append to a reminder query's WHERE clause so paused clients and
     * paused invoices are left out. $alias is the invoices table alias.
     */
    function rpSkipSql(string $alias = 'i'): string {
        return " AND NOT EXISTS (
                    SELECT 1 FROM reminder_pauses rp
                    WHERE rp.released_at IS NULL
                      AND (rp.until_date IS NULL OR rp.until_date >= CURDATE())
                      AND ( (rp.scope='invoice' AND rp.ref_id = {$alias}.id)
                         OR (rp.scope='client'  AND rp.ref_id = {$alias}.client_id) )
                 ) ";
    }

    /** Is this client / invoice paused right now? Returns the pause row or null. */
    function rpFind(PDO $db, string $scope, int $refId): ?array {
        $st = $db->prepare("SELECT * FROM reminder_pauses
                            WHERE scope=? AND ref_id=? AND released_at IS NULL
                              AND (until_date IS NULL OR until_date >= CURDATE())
                            ORDER BY id DESC LIMIT 1");
        $st->execute([$scope, $refId]);
        $r = $st->fetch(PDO::FETCH_ASSOC);
        return $r ?: null;
    }

    /** All currently active pauses (for the Reminders page, badges and the manual-send warning). */
    function rpListActive(PDO $db): array {
        return $db->query("SELECT id, scope, ref_id, ref_name, until_date, reason, created_by_name, created_at
                           FROM reminder_pauses
                           WHERE released_at IS NULL AND (until_date IS NULL OR until_date >= CURDATE())
                           ORDER BY created_at DESC")->fetchAll(PDO::FETCH_ASSOC);
    }

    /**
     * Log invoices that SHOULD get an automatic reminder but cannot, because the client
     * has no WhatsApp/phone (channel 'whatsapp') or no email (channel 'email').
     * Written once per invoice and type to reminder_log as status 'skipped', so the
     * Reminder history shows the reason instead of the invoice silently never being reminded.
     * Returns the number of rows written.
     */
    function rpLogNoContact(PDO $db, string $channel, int $remindDays, bool $onDue, bool $autoRemind, bool $autoOverdue): int {
        if (!$autoRemind && !$autoOverdue) return 0;
        $isWa  = ($channel === 'whatsapp');
        $noWho = $isWa
            ? "NULLIF(c.whatsapp,'') IS NULL AND NULLIF(c.phone,'') IS NULL AND NULLIF(i.client_wa,'') IS NULL"
            : "NULLIF(c.email,'') IS NULL AND NULLIF(i.client_email,'') IS NULL";
        $when = [];
        if ($autoRemind)  $when[] = "i.due_date = DATE_ADD(CURDATE(), INTERVAL " . max(1, $remindDays) . " DAY)";
        if ($autoRemind && $onDue) $when[] = "i.due_date = CURDATE()";
        if ($autoOverdue) $when[] = "i.due_date < CURDATE()";
        $sql = "SELECT i.id, i.invoice_number, i.due_date, COALESCE(c.name, i.client_name) AS client_name
                FROM invoices i LEFT JOIN clients c ON c.id = i.client_id
                WHERE i.status IN ('Pending','Partial','Overdue')
                  AND (" . implode(' OR ', $when) . ")
                  AND {$noWho}" . rpSkipSql('i') . "
                ORDER BY i.due_date ASC LIMIT 200";
        $rows = $db->query($sql)->fetchAll(PDO::FETCH_ASSOC);
        $label = $isWa ? 'no WhatsApp / phone number on file' : 'no email address on file';
        $chk = $db->prepare("SELECT 1 FROM reminder_log WHERE invoice_id=? AND type=? AND channel=? AND status='skipped' AND message LIKE ? LIMIT 1");
        $ins = $db->prepare("INSERT INTO reminder_log (invoice_id, invoice_num, client_name, type, channel, status, message, sent_at)
                             VALUES (?,?,?,?,?,?,?,NOW())");
        $n = 0;
        $today = date('Y-m-d');
        foreach ($rows as $r) {
            $type = ($r['due_date'] < $today) ? 'overdue' : 'due_reminder';
            $chk->execute([$r['id'], $type, $channel, '%' . $label . '%']);
            if ($chk->fetchColumn()) continue;
            $ins->execute([$r['id'], $r['invoice_number'], $r['client_name'], $type, $channel, 'skipped',
                           '[cron] Reminder not sent — ' . $label . ' (add it on the client to enable reminders)']);
            $n++;
        }
        return $n;
    }
}
