<?php
// ================================================================
//  api/welcome.php — Welcome message for a newly onboarded client
//
//  GET  ?action=settings          → welcome settings + default texts
//  POST ?action=settings          → save them (owner / super_admin / admin)
//  GET  ?action=status&client_id= → has this client been welcomed?
//  POST ?action=send              → send the welcome by WhatsApp and/or email
//                                   body: { client_id, force? }
//
//  Sent ONCE per client per channel: a client who was already welcomed on a
//  channel is skipped unless force=1 (the "Send again" button).
//  WhatsApp needs an approved Meta template (settings → WhatsApp Templates →
//  "Client Welcome"); email needs SMTP. A channel that is not set up is skipped
//  with a reason — it never blocks the other one.
// ================================================================
date_default_timezone_set('Asia/Kolkata');

require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../includes/auth.php';
requireLogin();
header('Content-Type: application/json');

// PHPMailer is optional (falls back to mail()); a broken vendor/ folder must not break the app
(function () {
    foreach ([__DIR__ . '/../vendor/autoload.php', __DIR__ . '/../../vendor/autoload.php'] as $p) {
        if (!file_exists($p)) continue;
        try { require_once $p; if (class_exists('PHPMailer\\PHPMailer\\PHPMailer')) return; }
        catch (\Throwable $e) { error_log('welcome.php: vendor/autoload.php failed — ' . $e->getMessage()); }
    }
})();

// ── Default wording (editable in Settings). Tags: {client_name} {company_name}
//    {company_phone} {company_email} {upi} ───────────────────────────────────
function welDefaults(): array {
    $text =
"Dear {client_name},

Welcome to {company_name}! We are delighted to have you on board and thank you for choosing us.

From now on we will share your invoices, payment reminders and receipts with you here on WhatsApp and email.

If you have any questions about your account, services or billing, call us on {company_phone} or write to {company_email} — we are always happy to help.

Warm regards,
{company_name}";
    return ['subject' => 'Welcome to {company_name}', 'service' => $text, 'product' => $text];
}

/** https URL of the welcome picture: the one saved in settings, else festival-img/welcome.png next to the app */
function welImageUrl(array $cfg): string {
    $u = trim((string)($cfg['welcome_image'] ?? ''));
    if ($u !== '') return $u;
    $host = $_SERVER['HTTP_HOST'] ?? '';
    if ($host === '') return '';
    $base = rtrim(str_replace('\\', '/', dirname(dirname($_SERVER['SCRIPT_NAME'] ?? '/api/welcome.php'))), '/');
    return 'https://' . $host . $base . '/festival-img/welcome.png';
}

function welCfg(PDO $db): array {
    $cfg = [];
    foreach ($db->query("SELECT `key`, `value` FROM settings")->fetchAll(PDO::FETCH_ASSOC) as $r) $cfg[$r['key']] = $r['value'];
    return $cfg;
}

function welSetSetting(PDO $db, string $key, string $value): void {
    $q = $db->prepare("SELECT COUNT(*) FROM settings WHERE `key`=?");
    $q->execute([$key]);
    if ((int)$q->fetchColumn() > 0) $db->prepare("UPDATE settings SET `value`=? WHERE `key`=?")->execute([$value, $key]);
    else $db->prepare("INSERT INTO settings (`key`,`value`) VALUES (?,?)")->execute([$key, $value]);
}

// Mixed ("both") businesses use the service wording
function welBizKey(array $cfg): string { return ($cfg['business_type'] ?? 'both') === 'product' ? 'product' : 'service'; }

function welEnsure(PDO $db): void {
    $db->exec("CREATE TABLE IF NOT EXISTS `client_welcome_log` (
        `id`         INT UNSIGNED NOT NULL AUTO_INCREMENT,
        `client_id`  INT UNSIGNED NOT NULL,
        `channel`    VARCHAR(10)  NOT NULL,
        `status`     VARCHAR(10)  NOT NULL,
        `detail`     VARCHAR(255) NULL,
        `sent_by`    VARCHAR(120) NULL,
        `created_at` DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
        PRIMARY KEY (`id`),
        INDEX `idx_cwl_client` (`client_id`, `channel`, `status`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
}

function welReplace(string $s, array $v): string {
    $map = [];
    foreach ($v as $k => $val) $map['{' . $k . '}'] = (string)$val;
    return strtr($s, $map);
}

function welAlready(PDO $db, int $cid, string $channel): ?string {
    $q = $db->prepare("SELECT created_at FROM client_welcome_log WHERE client_id=? AND channel=? AND status='sent' ORDER BY id DESC LIMIT 1");
    $q->execute([$cid, $channel]);
    $r = $q->fetchColumn();
    return $r ?: null;
}

function welLog(PDO $db, int $cid, string $channel, string $status, string $detail, string $by): void {
    try {
        $db->prepare("INSERT INTO client_welcome_log (client_id, channel, status, detail, sent_by) VALUES (?,?,?,?,?)")
           ->execute([$cid, $channel, $status, mb_substr($detail, 0, 255), mb_substr($by, 0, 120)]);
    } catch (Throwable $e) { error_log('welLog: ' . $e->getMessage()); }
}

function welHtml(string $body, string $company, string $image = ''): string {
    $b = nl2br(htmlspecialchars($body, ENT_QUOTES, 'UTF-8'));
    $img = $image !== '' ? '<img src="' . htmlspecialchars($image, ENT_QUOTES, 'UTF-8') . '" alt="Welcome" style="display:block;width:100%;height:auto">' : '';
    $c = htmlspecialchars($company, ENT_QUOTES, 'UTF-8');
    return <<<HTML
<html><head><style>
body{font-family:Arial,sans-serif;background:#f5f5f5;padding:20px;margin:0}
.wrap{max-width:600px;margin:0 auto;background:#fff;border-radius:12px;overflow:hidden;box-shadow:0 2px 16px rgba(0,0,0,.10)}
.hdr{background:#00897B;color:#fff;padding:24px 32px;font-size:18px;font-weight:700}
.bdy{padding:28px 32px;color:#333;font-size:15px;line-height:1.85}
.ftr{background:#f9f9f9;padding:14px 32px;font-size:12px;color:#999;border-top:1px solid #eee;text-align:center}
</style></head><body>
<div class="wrap">
  <div class="hdr">🙏 Welcome to {$c}</div>
  {$img}
  <div class="bdy">{$b}</div>
  <div class="ftr">Sent via Invoice Manager</div>
</div>
</body></html>
HTML;
}

function welSmtp(PDO $db, array $cfg): array {
    $smtp = [];
    try {
        $prof = $db->query("SELECT * FROM smtp_profiles WHERE is_default=1 LIMIT 1")->fetch(PDO::FETCH_ASSOC);
        if ($prof && !empty($prof['host'])) {
            $smtp = ['host' => $prof['host'], 'port' => (int)$prof['port'], 'user' => $prof['username'], 'pass' => $prof['password'],
                     'from' => $prof['from_email'] ?: $prof['username'], 'name' => $prof['from_name'] ?: ($cfg['company_name'] ?? '')];
        }
    } catch (Throwable $e) {}
    if (empty($smtp['host'])) {
        $smtp = ['host' => $cfg['smtp_host'] ?? '', 'port' => (int)($cfg['smtp_port'] ?? 587), 'user' => $cfg['smtp_user'] ?? '',
                 'pass' => $cfg['smtp_pass'] ?? '', 'from' => $cfg['smtp_from'] ?? ($cfg['smtp_user'] ?? ''),
                 'name' => $cfg['smtp_name'] ?? ($cfg['company_name'] ?? '')];
    }
    return $smtp;
}

function welSendEmail(array $smtp, string $to, string $toName, string $subject, string $html): array {
    if (class_exists('PHPMailer\\PHPMailer\\PHPMailer')) {
        $mail = new \PHPMailer\PHPMailer\PHPMailer(true);
        try {
            $mail->isSMTP();
            $mail->Host = $smtp['host']; $mail->SMTPAuth = true;
            $mail->Username = $smtp['user']; $mail->Password = $smtp['pass'];
            $mail->SMTPSecure = ((int)$smtp['port'] === 465) ? \PHPMailer\PHPMailer\PHPMailer::ENCRYPTION_SMTPS : \PHPMailer\PHPMailer\PHPMailer::ENCRYPTION_STARTTLS;
            $mail->Port = (int)$smtp['port'];
            $mail->CharSet = 'UTF-8';
            $mail->setFrom($smtp['from'], $smtp['name']);
            $mail->addAddress($to, $toName);
            $mail->isHTML(true);
            $mail->Subject = $subject; $mail->Body = $html;
            $mail->AltBody = strip_tags(str_replace(['<br>', '<br/>', '<br />', '</p>'], "\n", $html));
            $mail->send();
            return [true, ''];
        } catch (\Throwable $e) { return [false, $e->getMessage()]; }
    }
    $headers = "MIME-Version: 1.0\r\nContent-type: text/html; charset=UTF-8\r\nFrom: {$smtp['name']} <{$smtp['from']}>\r\nReply-To: {$smtp['from']}\r\n";
    $ok = (bool)@mail($to, '=?UTF-8?B?' . base64_encode($subject) . '?=', $html, $headers);
    return [$ok, $ok ? '' : 'mail() failed'];
}

function welSendWAOnce(string $token, string $pid, string $phone, string $tpl, string $lang, array $params, string $headerImage): array {
    $components = [];
    if ($headerImage !== '') $components[] = ['type' => 'header', 'parameters' => [['type' => 'image', 'image' => ['link' => $headerImage]]]];
    $components[] = ['type' => 'body', 'parameters' => array_map(fn($p) => ['type' => 'text', 'text' => (string)$p], $params)];
    $payload = json_encode([
        'messaging_product' => 'whatsapp', 'recipient_type' => 'individual', 'to' => $phone, 'type' => 'template',
        'template' => ['name' => $tpl, 'language' => ['code' => $lang], 'components' => $components],
    ], JSON_UNESCAPED_UNICODE);
    $ch = curl_init("https://graph.facebook.com/v22.0/{$pid}/messages");
    curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_RETURNTRANSFER => true, CURLOPT_POSTFIELDS => $payload, CURLOPT_TIMEOUT => 15,
        CURLOPT_HTTPHEADER => ['Authorization: Bearer ' . $token, 'Content-Type: application/json']]);
    $resp = curl_exec($ch); $status = curl_getinfo($ch, CURLINFO_HTTP_CODE); $err = curl_error($ch); curl_close($ch);
    if ($err || $status >= 400) {
        $j = json_decode((string)$resp, true);
        $e = $j['error'] ?? [];
        $msg = $err ?: (($e['message'] ?? ('HTTP ' . $status)));
        if (!empty($e['error_data']['details'])) $msg .= ' — ' . $e['error_data']['details'];
        return [false, $msg, (int)($e['code'] ?? 0)];
    }
    return [true, '', 0];
}

function welSendWA(string $token, string $pid, string $toPhone, string $tpl, string $lang, array $params, string $headerImage = ''): array {
    $phone = preg_replace('/\D/', '', $toPhone);
    if (strlen($phone) === 10) $phone = '91' . $phone;
    if (strlen($phone) < 10) return [false, 'Invalid phone number'];
    $langMap = ['en' => 'en_US', 'en_us' => 'en_US', 'en_gb' => 'en_GB'];
    $lang = $langMap[strtolower($lang)] ?? $lang;
    // The approved template may or may not have a picture header, and may have
    // a different number of variables. Meta answers 132000 / 132012 (parameter
    // count / format mismatch) in that case, so try the other layouts once.
    $mismatch = [132000, 132012, 132001, 132005, 132007, 132015, 132016];
    $tries = [[$params, $headerImage]];
    if ($headerImage !== '') $tries[] = [$params, ''];
    else $tries[] = [$params, 'try-image'];
    $last = [false, 'Send failed'];
    foreach ($tries as $i => [$pp, $img]) {
        if ($img === 'try-image') { $img = welImageUrl([]); if ($img === '') continue; }
        $r = welSendWAOnce($token, $pid, $phone, $tpl, $lang, $pp, $img);
        if ($r[0]) return [true, ''];
        $last = [false, $r[1] . ($i > 0 ? ' (also tried the other header layout)' : '')];
        if (!in_array($r[2], $mismatch, true) && stripos($r[1], 'param') === false) break;
    }
    return $last;
}

try {
    $db = getDB();
    $method = $_SERVER['REQUEST_METHOD'];
    $action = $_GET['action'] ?? '';
    welEnsure($db);   // DDL first — never inside a transaction
    $cfg = welCfg($db);
    $role = $_SESSION['user_role'] ?? '';
    $canSettings = in_array($role, ['owner', 'super_admin', 'admin'], true);

    $body = [];
    if ($method === 'POST') {
        $body = json_decode(file_get_contents('php://input'), true) ?: $_POST;
    }

    // ── GET settings ────────────────────────────────────────────────
    if ($method === 'GET' && $action === 'settings') {
        $d = welDefaults();
        echo json_encode(['success' => true, 'data' => [
            'auto'        => ($cfg['welcome_auto'] ?? '1') === '1',
            'subject'     => $cfg['welcome_email_subject'] ?? '',
            'body_service'=> $cfg['welcome_body_service']  ?? '',
            'body_product'=> $cfg['welcome_body_product']  ?? '',
            'wa_template' => $cfg['wa_tpl_name_welcome']   ?? '',
            'wa_lang'     => $cfg['wa_tpl_lang_welcome']   ?? 'en_US',
            'image'       => $cfg['welcome_image'] ?? '',
            'image_default' => welImageUrl(array_merge($cfg, ['welcome_image' => ''])),
            'business'    => welBizKey($cfg),
            'defaults'    => ['subject' => $d['subject'], 'service' => $d['service'], 'product' => $d['product']],
            'can_edit'    => $canSettings,
        ]]);
        exit;
    }

    // ── POST settings ───────────────────────────────────────────────
    if ($method === 'POST' && $action === 'settings') {
        if (!$canSettings) { jsonResponse(['success' => false, 'error' => 'Only the owner or an admin can change the welcome message.'], 403); }
        $tpl = trim((string)($body['wa_template'] ?? ''));
        if ($tpl !== '' && !preg_match('/^[a-z0-9_]+$/', $tpl)) {
            jsonResponse(['success' => false, 'error' => 'WhatsApp template name can only have lowercase letters, digits and underscores.'], 400);
        }
        $img = trim((string)($body['image'] ?? ''));
        if ($img !== '' && !preg_match('#^https://#i', $img)) {
            jsonResponse(['success' => false, 'error' => 'The welcome picture link must start with https://'], 400);
        }
        welSetSetting($db, 'welcome_image', $img);
        welSetSetting($db, 'welcome_auto', !empty($body['auto']) ? '1' : '0');
        welSetSetting($db, 'welcome_email_subject', mb_substr(trim((string)($body['subject'] ?? '')), 0, 200));
        welSetSetting($db, 'welcome_body_service', (string)($body['body_service'] ?? ''));
        welSetSetting($db, 'welcome_body_product', (string)($body['body_product'] ?? ''));
        welSetSetting($db, 'wa_tpl_name_welcome', $tpl);
        welSetSetting($db, 'wa_tpl_lang_welcome', trim((string)($body['wa_lang'] ?? '')) ?: 'en_US');
        try { logActivity((int)($_SESSION['user_id'] ?? 0), 'welcome_settings', 'settings', 0,
              'Welcome message settings saved' . ($tpl !== '' ? ' (template ' . $tpl . ')' : '') . (!empty($body['auto']) ? ', auto-send ON' : ', auto-send OFF')); } catch (Throwable $e) {}
        echo json_encode(['success' => true]);
        exit;
    }

    // ── GET status ──────────────────────────────────────────────────
    if ($method === 'GET' && $action === 'status') {
        $cid = (int)($_GET['client_id'] ?? 0);
        echo json_encode(['success' => true, 'whatsapp' => welAlready($db, $cid, 'whatsapp'), 'email' => welAlready($db, $cid, 'email')]);
        exit;
    }

    // ── POST send ───────────────────────────────────────────────────
    if ($method === 'POST' && $action === 'send') {
        $cid   = (int)($body['client_id'] ?? 0);
        $force = !empty($body['force']);
        if ($cid <= 0) jsonResponse(['success' => false, 'error' => 'client_id is required'], 400);

        $q = $db->prepare("SELECT id, name, email, phone, whatsapp FROM clients WHERE id=?");
        $q->execute([$cid]);
        $c = $q->fetch(PDO::FETCH_ASSOC);
        if (!$c) jsonResponse(['success' => false, 'error' => 'Client not found'], 404);

        // One send at a time per client — a double click must not send two welcomes
        $lockName = 'welcome_' . substr(md5((string)$db->query('SELECT DATABASE()')->fetchColumn()), 0, 10) . '_' . $cid;
        $lk = $db->prepare('SELECT GET_LOCK(?, 0)'); $lk->execute([$lockName]);
        if ((int)$lk->fetchColumn() !== 1) {
            jsonResponse(['success' => false, 'error' => 'A welcome message for this client is already being sent.'], 409);
        }

        $user = currentUser();
        $by   = (string)($user['name'] ?? '');
        $biz  = welBizKey($cfg);
        $def  = welDefaults();
        $company = $cfg['company_name'] ?? '';
        $upiRaw  = trim((string)($cfg['company_upi'] ?? ''));
        $imageUrl = welImageUrl($cfg);
        $vars = [
            'client_name'   => $c['name'],
            'company_name'  => $company,
            'company_phone' => $cfg['company_phone'] ?? '',
            'company_email' => $cfg['company_email'] ?? '',
            'upi'           => $upiRaw !== '' ? 'UPI ' . $upiRaw : 'the payment details on your invoice',
        ];
        $result = ['whatsapp' => ['status' => 'skipped', 'reason' => ''], 'email' => ['status' => 'skipped', 'reason' => '']];

        try {
            // ── WhatsApp ───────────────────────────────────────────
            $phone = trim((string)($c['whatsapp'] ?: $c['phone']));
            $tplName = trim((string)($cfg['wa_tpl_name_welcome'] ?? ''));
            $token = $cfg['wa_token'] ?? ''; $pid = $cfg['wa_pid'] ?? '';
            if (!$force && ($when = welAlready($db, $cid, 'whatsapp'))) {
                $result['whatsapp'] = ['status' => 'already', 'reason' => 'Already sent on ' . date('d M Y', strtotime($when))];
            } elseif ($phone === '')                { $result['whatsapp']['reason'] = 'No WhatsApp / phone number on file'; }
            elseif (!$token || !$pid)               { $result['whatsapp']['reason'] = 'WhatsApp Business API is not set up'; }
            elseif ($tplName === '')                { $result['whatsapp']['reason'] = 'No "Client Welcome" WhatsApp template name saved yet'; }
            else {
                // Template has an IMAGE header. Body: {{1}} client name  {{2}} firm  {{3}} mobile  {{4}} email
                $params = [$c['name'], $company ?: 'us', ($cfg['company_phone'] ?? '') ?: '-', ($cfg['company_email'] ?? '') ?: '-'];
                [$ok, $err] = welSendWA($token, $pid, $phone, $tplName, $cfg['wa_tpl_lang_welcome'] ?? 'en_US', $params, preg_match('#^https://#i', $imageUrl) ? $imageUrl : '');
                $result['whatsapp'] = $ok ? ['status' => 'sent', 'reason' => ''] : ['status' => 'failed', 'reason' => $err];
                welLog($db, $cid, 'whatsapp', $ok ? 'sent' : 'failed', $ok ? $tplName : $err, $by);
                try {   // also visible in the WhatsApp message log
                    $db->prepare("INSERT INTO wa_message_log (entry_id, ts, type, status, client, phone, inv_id, inv_num, inv_amt, inv_status, msg, error)
                                  VALUES (?, ?, 'welcome', ?, ?, ?, '', '', '', '', ?, ?)")
                       ->execute(['welcome_' . $cid . '_' . date('YmdHis'), date('Y-m-d H:i:s'), $ok ? 'sent_api' : 'failed', $c['name'], $phone, '[welcome] ' . $tplName, $ok ? null : $err]);
                } catch (Throwable $e) { error_log('welcome wa log: ' . $e->getMessage()); }
            }

            // ── Email ─────────────────────────────────────────────
            $email = trim((string)$c['email']);
            $smtp  = welSmtp($db, $cfg);
            if (!$force && ($when = welAlready($db, $cid, 'email'))) {
                $result['email'] = ['status' => 'already', 'reason' => 'Already sent on ' . date('d M Y', strtotime($when))];
            } elseif ($email === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) { $result['email']['reason'] = 'No valid email address on file'; }
            elseif (empty($smtp['host']) || empty($smtp['user']) || empty($smtp['pass']))   { $result['email']['reason'] = 'Email (SMTP) is not set up'; }
            else {
                $text = trim((string)($cfg['welcome_body_' . $biz] ?? '')) ?: $def[$biz];
                $subj = trim((string)($cfg['welcome_email_subject'] ?? '')) ?: $def['subject'];
                $subject = welReplace($subj, $vars);
                $html = welHtml(welReplace($text, $vars), $company, preg_match('#^https://#i', $imageUrl) ? $imageUrl : '');
                [$ok, $err] = welSendEmail($smtp, $email, $c['name'], $subject, $html);
                $result['email'] = $ok ? ['status' => 'sent', 'reason' => ''] : ['status' => 'failed', 'reason' => $err];
                welLog($db, $cid, 'email', $ok ? 'sent' : 'failed', $ok ? $subject : $err, $by);
                try {
                    $db->prepare("INSERT INTO email_logs (invoice_id, type, to_email, to_name, subject, status, error_msg, created_at) VALUES (NULL, 'welcome', ?, ?, ?, ?, ?, ?)")
                       ->execute([$email, $c['name'], $subject, $ok ? 'sent' : 'failed', $ok ? null : $err, date('Y-m-d H:i:s')]);
                } catch (Throwable $e) { error_log('welcome email log: ' . $e->getMessage()); }
            }
        } finally {
            $rl = $db->prepare('SELECT RELEASE_LOCK(?)'); $rl->execute([$lockName]);
        }

        $anySent = $result['whatsapp']['status'] === 'sent' || $result['email']['status'] === 'sent';
        try { logActivity((int)($_SESSION['user_id'] ?? 0), 'welcome_sent', 'client', $cid,
              'Welcome message for ' . $c['name'] . ' — WhatsApp: ' . $result['whatsapp']['status'] . ', Email: ' . $result['email']['status']); } catch (Throwable $e) {}
        echo json_encode(['success' => true, 'sent' => $anySent, 'result' => $result]);
        exit;
    }

    jsonResponse(['success' => false, 'error' => 'Unknown action'], 400);

} catch (Throwable $e) {
    error_log('welcome.php: ' . $e->getMessage());
    jsonResponse(['success' => false, 'error' => 'Server error'], 500);
}
