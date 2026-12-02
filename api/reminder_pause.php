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
}
