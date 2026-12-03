<?php
ini_set('display_errors', 1);
error_reporting(E_ALL);
set_exception_handler(function($e) {
    header('Content-Type: text/plain', true, 500);
    echo get_class($e) . ": " . $e->getMessage() . "\n";
    echo "File: " . $e->getFile() . " Line: " . $e->getLine() . "\n";
    echo $e->getTraceAsString();
    exit;
});
// ================================================================
//  api/pdf.php  — Server-side PDF generation using mPDF
//
//  GET /api/pdf.php?t=TOKEN           → download PDF for invoice
//  GET /api/pdf.php?t=TOKEN&inline=1  → view in browser instead
//
//  No login required — uses same portal token as portal/index.php
//  mPDF must be installed via Composer in: /api/vendor/
// ================================================================

// Never echo errors — any stray output before PDF headers corrupts the binary
error_reporting(E_ALL);
ini_set('display_errors', 0);
ini_set('log_errors', 1);
ini_set('memory_limit', '128M');

require_once __DIR__ . '/../config/db.php';

// ── Locate mPDF via autoloader ────────────────────────────────
// Looks in every place Composer's vendor/ folder is commonly uploaded to
// (project root, api/, one level above the project) instead of one fixed path.
$autoloadCandidates = [
    __DIR__ . '/../vendor/autoload.php',        // <project>/vendor
    __DIR__ . '/vendor/autoload.php',           // <project>/api/vendor
    __DIR__ . '/../../vendor/autoload.php',     // one level above the project
    __DIR__ . '/../../../vendor/autoload.php',
    (isset($_SERVER['DOCUMENT_ROOT']) ? rtrim($_SERVER['DOCUMENT_ROOT'], '/') : '') . '/vendor/autoload.php',
];
$autoloadPath = null;
foreach ($autoloadCandidates as $cand) {
    if ($cand !== '/vendor/autoload.php' && is_file($cand)) { $autoloadPath = $cand; break; }
}
// ── ?check=1 → tiny health probe used by the app's "Download PDF" button. If the PDF library is
//    missing or incomplete the app opens the browser print view instead of showing an error page.
if (isset($_GET['check'])) {
    header('Content-Type: application/json');
    header('Cache-Control: no-store');
    $ok = false;
    if ($autoloadPath && extension_loaded('mbstring')) {
        try { require_once $autoloadPath; $ok = class_exists('\\Mpdf\\Mpdf'); } catch (\Throwable $e) { $ok = false; }
    }
    echo json_encode(['ok' => $ok]);
    exit;
}
if (!$autoloadPath) {
    http_response_code(500);
    header('Content-Type: application/json');
    echo json_encode([
        'error' => 'PDF library (mPDF) not found on the server. Upload the Composer "vendor" folder (it must contain vendor/autoload.php and vendor/mpdf/) to the project root, next to the api folder.',
        'looked_in' => array_map(function ($c) { $r = realpath(dirname($c)); return $r ? $r : dirname($c); }, array_filter($autoloadCandidates, function ($c) { return $c !== '/vendor/autoload.php'; })),
    ]);
    exit;
}
try {
    require_once $autoloadPath;
} catch (\Throwable $e) {
    http_response_code(500);
    header('Content-Type: application/json');
    echo json_encode(['error' => 'The PDF library on the server is incomplete (' . basename($e->getFile()) . '). Re-upload a complete vendor folder or run: composer install --no-dev --optimize-autoloader']);
    exit;
}

if (!class_exists('\Mpdf\Mpdf')) {
    // The autoloader itself is fine (loaded above with no fatal error), but it has
    // no knowledge of Mpdf\Mpdf — meaning mpdf/mpdf was never actually installed
    // via Composer in this vendor/ directory (only other packages were).
    http_response_code(500);
    header('Content-Type: application/json');
    echo json_encode(['error' => 'mPDF library not installed. From the project folder run: composer require mpdf/mpdf — then confirm vendor/mpdf/mpdf/ exists on the server.']);
    exit;
}

// ── Helpers ───────────────────────────────────────────────────
function pdf_fmt_date($d) {
    if (!$d) return '—';
    $ts = strtotime($d);
    return $ts ? date('d M Y', $ts) : $d;
}
/** Effective discount percentage as a short label: 9.09, 10, 12.5 (never rounds 9.09 down to 9). */
function pdf_pct_label(float $pct): string {
    return rtrim(rtrim(number_format($pct, 2, '.', ''), '0'), '.');
}

/** Totals summary for Paid / Partial invoices: settlement discount, amount received, balance. Returns [lines, balance]. */
function pdf_pay_lines(array $payments, float $grand): array {
    $cash = 0.0; $settle = 0.0;
    foreach ($payments as $p) { $cash += (float)$p['amount']; $settle += (float)($p['settlement_discount'] ?? 0); }
    return ['cash' => $cash, 'settle' => $settle, 'balance' => max(0, $grand - $cash - $settle)];
}

/**
 * Make an image reference safe for mPDF. mPDF shows a red cross when it cannot read the image
 * (relative path, https link it cannot fetch, WebP/odd data URI...). So: resolve it ourselves
 * (data URI, file under the project, or a downloaded URL), check it really is an image, convert
 * WebP etc. to PNG with GD, and hand mPDF a clean data URI. Returns '' if it cannot be used.
 */
function pdf_image_src(string $src): string {
    $src = trim($src);
    if ($src === '') return '';
    $bytes = '';
    if (preg_match('#^data:image/[a-z0-9.+-]+;base64,(.*)$#is', $src, $m)) {
        $bytes = base64_decode(str_replace(' ', '+', $m[1]), true) ?: '';
    } else {
        $root = realpath(__DIR__ . '/..') ?: '';
        $path = parse_url($src, PHP_URL_PATH) ?: $src;
        $isUrl = preg_match('#^https?://#i', $src);
        // 1) file inside this project (relative path, or a URL of this same site)
        $cand = [];
        if ($root !== '') {
            $rel = ltrim($path, '/');
            $cand[] = $root . '/' . $rel;
            $base = trim(dirname(dirname($_SERVER['SCRIPT_NAME'] ?? '')), '/\\.');
            if ($base !== '' && strpos($rel, $base . '/') === 0) $cand[] = $root . '/' . substr($rel, strlen($base) + 1);
            if (!empty($_SERVER['DOCUMENT_ROOT'])) $cand[] = rtrim($_SERVER['DOCUMENT_ROOT'], '/') . '/' . $rel;
        }
        foreach ($cand as $f) {
            $rf = realpath($f);
            if ($rf && is_file($rf) && is_readable($rf) && filesize($rf) < 8 * 1024 * 1024) { $bytes = (string)file_get_contents($rf); break; }
        }
        // 2) any other https/http URL: download it
        if ($bytes === '' && $isUrl && function_exists('curl_init')) {
            $ch = curl_init($src);
            curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_FOLLOWLOCATION => true, CURLOPT_MAXREDIRS => 3,
                CURLOPT_TIMEOUT => 8, CURLOPT_CONNECTTIMEOUT => 5, CURLOPT_USERAGENT => 'Mozilla/5.0 (invoice-pdf)']);
            $r = curl_exec($ch);
            $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
            curl_close($ch);
            if ($r !== false && $code === 200 && strlen($r) < 8 * 1024 * 1024) $bytes = $r;
        }
    }
    if ($bytes === '') return '';
    $info = @getimagesizefromstring($bytes);
    if ($info === false) {
        // SVG is not detected by getimagesize; mPDF can draw it from a data URI
        if (stripos(ltrim($bytes), '<svg') !== false || stripos(substr($bytes, 0, 300), '<svg') !== false) {
            return 'data:image/svg+xml;base64,' . base64_encode($bytes);
        }
        return '';
    }
    $type = $info[2];
    if (in_array($type, [IMAGETYPE_PNG, IMAGETYPE_JPEG, IMAGETYPE_GIF], true)) {
        return 'data:' . $info['mime'] . ';base64,' . base64_encode($bytes);
    }
    // WebP / BMP etc. -> PNG through GD
    if (function_exists('imagecreatefromstring') && ($im = @imagecreatefromstring($bytes))) {
        imagealphablending($im, false); imagesavealpha($im, true);
        ob_start(); imagepng($im); $png = ob_get_clean(); imagedestroy($im);
        if ($png) return 'data:image/png;base64,' . base64_encode($png);
    }
    return '';
}

/** "Bank: Axis Bank | A/C: 123 | IFSC: X | Name: Y" (or one item per line) -> tidy label/value lines. */
function pdf_bank_html(string $text, string $labelColor = '#888', string $valColor = '#444', $size = 10, int $gap = 5): string {
    $parts = preg_split('/\r\n|\r|\n|\s\|\s|\|/', $text);
    $rows = '';
    foreach ($parts as $ln) {
        $ln = trim($ln);
        if ($ln === '') continue;
        $pad = 'padding:0 0 ' . ($gap + 2) . 'px 0;font-size:' . $size . 'px;line-height:1.4;color:' . $valColor;
        if (preg_match('/^([^:]{1,24}):\s*(.+)$/u', $ln, $m)) {
            $rows .= '<tr><td valign="top" style="' . $pad . ';padding-right:10px;color:' . $labelColor . ';white-space:nowrap">' . htmlspecialchars(trim($m[1])) . '</td>'
                   . '<td valign="top" style="' . $pad . ';font-weight:bold">' . htmlspecialchars(trim($m[2])) . '</td></tr>';
        } else {
            $rows .= '<tr><td colspan="2" valign="top" style="' . $pad . '">' . htmlspecialchars($ln) . '</td></tr>';
        }
    }
    return '<table cellpadding="0" cellspacing="0" width="100%">' . $rows . '</table>';
}

function pdf_fmt_money($n, $sym = '₹') {
    return $sym . number_format((float)$n, 2, '.', ',');
}
// Billing-cycle labels — keep in sync with SERVICE_CYCLE_LABELS in index.php.
function pdf_format_service_cycle($code) {
    $labels = ['onetime'=>'One-time','monthly'=>'Monthly','quarterly'=>'Quarterly','halfyearly'=>'Half-yearly','yearly'=>'Yearly'];
    return $labels[$code] ?? '—';
}
// Port of formatServiceSubtitle() in index.php — keep both in sync.
// e.g. "Monthly · 01 Oct 2026 – 30 Oct 2026". '' when the line has no cycle/date.
function pdf_format_service_subtitle($item) {
    $cycle = $item['service_cycle'] ?? '';
    $start = $item['date_start'] ?? '';
    if ($start === '0000-00-00') $start = '';
    $end = $item['date_end'] ?? '';
    if ($end === '0000-00-00') $end = '';
    if (!$cycle && !$start) return '';
    $cycleLabel = $cycle ? pdf_format_service_cycle(strtolower($cycle)) : '';
    if (!$start) return $cycleLabel;
    $startTs = strtotime($start);
    if (!$startTs) return $cycleLabel;
    if (strtolower($cycle) === 'onetime') {
        return $cycleLabel . ' &middot; ' . date('d M Y', $startTs);
    }
    $endLabel = $end && strtotime($end) ? date('d M Y', strtotime($end)) : 'ongoing';
    return ($cycleLabel ? $cycleLabel . ' &middot; ' : '') . date('d M Y', $startTs) . ' &ndash; ' . $endLabel;
}
// Warranty line under the item name, e.g. "Warranty: 12 months · valid till 04 Nov 2027".
// Start = the line's own start date, else the invoice date. End = start + period − 1 day
// (month-end clamped, so 31 Jan + 1 month ends 27 Feb). Port of svc_warranty() in portal/index.php.
function pdf_warranty_line($item, $issueDate = '') {
    $v = (int)($item['warranty_value'] ?? 0);
    if ($v < 1) return '';
    $unit = in_array($item['warranty_unit'] ?? '', ['days', 'months', 'years'], true) ? $item['warranty_unit'] : 'months';
    $label = $v . ' ' . ($v === 1 ? rtrim($unit, 's') : $unit);
    $start = $item['warranty_start'] ?? '';
    if (!$start || $start === '0000-00-00') $start = $issueDate;
    $ts = $start ? strtotime($start) : false;
    if (!$ts) return 'Warranty: ' . $label;
    $d = new DateTime(date('Y-m-d', $ts));
    if ($unit === 'days') {
        $d->modify("+$v days");
    } else {
        $months = $unit === 'years' ? $v * 12 : $v;
        $day = (int)$d->format('j');
        $d->modify('first day of this month')->modify("+$months months");
        $d->setDate((int)$d->format('Y'), (int)$d->format('n'), min($day, (int)$d->format('t')));
    }
    $d->modify('-1 day');
    return 'Warranty: ' . $label . ' &middot; valid till ' . $d->format('d M Y');
}
// Port of the JS numToWordsINR() in index.php — keep both in sync.
function pdf_num_to_words_inr($amount) {
    $amount = (int)round((float)$amount);
    if ($amount === 0) return 'Zero Rupees Only';
    $ones = ['','One','Two','Three','Four','Five','Six','Seven','Eight','Nine','Ten','Eleven','Twelve','Thirteen','Fourteen','Fifteen','Sixteen','Seventeen','Eighteen','Nineteen'];
    $tens = ['','','Twenty','Thirty','Forty','Fifty','Sixty','Seventy','Eighty','Ninety'];
    $two = function($n) use ($ones, $tens) {
        return $n < 20 ? $ones[$n] : $tens[intdiv($n, 10)] . ($n % 10 ? ' ' . $ones[$n % 10] : '');
    };
    $threeFn = function($n) use ($ones, $two) {
        $out = '';
        if ($n >= 100) { $out .= $ones[intdiv($n, 100)] . ' Hundred '; }
        $out .= $two($n % 100);
        return $out;
    };
    $n = $amount; $parts = [];
    $crore = intdiv($n, 10000000); $n %= 10000000;
    $lakh  = intdiv($n, 100000);   $n %= 100000;
    $thousand = intdiv($n, 1000);  $n %= 1000;
    if ($crore)    $parts[] = trim($threeFn($crore)) . ' Crore';
    if ($lakh)     $parts[] = trim($threeFn($lakh)) . ' Lakh';
    if ($thousand) $parts[] = trim($threeFn($thousand)) . ' Thousand';
    if ($n)        $parts[] = trim($threeFn($n));
    $joined = trim(implode(' ', $parts));
    return ($joined ?: 'Zero') . ' Rupees Only';
}
// Tax Summary section — groups items by HSN/SAC + GST rate, shows post-discount taxable
// base with an even CGST/SGST split, plus a bold Total row. Mirrors buildTaxSummaryHTML()
// in index.php exactly so the JS preview and the downloaded PDF always match.
// $items: array of ['hsn'=>, 'item_type'=>, 'gst'=>, 'qty'=>, 'rate'=>]. $mono: true for
// the monochrome/serif Formal Letterhead template, false for the colorful Template 2.
function pdf_tax_summary_html($items, $discFactor, $sym, $mono = false, $itemDiscMode = false) {
    if (empty($items)) return '';
    $font = $mono ? "'DejaVu Serif',Georgia,serif" : "'DejaVu Sans',Arial,sans-serif";
    $buckets = [];
    foreach ($items as $item) {
        $rate = (float)($item['gst'] ?? 0);
        $hsn  = $item['hsn'] ?: '—';
        $type = $item['item_type'] ?: 'Service';
        $key  = $hsn . '|' . $rate;
        $lineAmt = ((float)($item['qty'] ?? 1)) * ((float)($item['rate'] ?? 0));
        if ($itemDiscMode) {
            $iDisc = (float)($item['item_discount'] ?? 0);
            $iDiscAmt = (($item['item_discount_type'] ?? '') === 'fixed') ? min($iDisc, $lineAmt) : $lineAmt * $iDisc / 100;
            $base = $lineAmt - $iDiscAmt;
        } else {
            $base = $lineAmt * $discFactor;
        }
        if (!isset($buckets[$key])) $buckets[$key] = ['hsn' => $hsn, 'type' => $type, 'rate' => $rate, 'taxable' => 0];
        $buckets[$key]['taxable'] += $base;
    }
    // Non-taxable (0% / exempt) groups are omitted entirely — blank like the empty state.
    $buckets = array_filter($buckets, fn($r) => $r['rate'] > 0);
    if (empty($buckets)) return '';
    usort($buckets, fn($a, $b) => $a['hsn'] === $b['hsn'] ? $a['rate'] <=> $b['rate'] : strcmp($a['hsn'], $b['hsn']));
    $totTaxable = 0; $totCgst = 0; $totSgst = 0; $totGst = 0;
    $rowsHtml = '';
    foreach ($buckets as $r) {
        $gstAmt = $r['taxable'] * $r['rate'] / 100;
        $half   = $gstAmt / 2;
        $totTaxable += $r['taxable']; $totCgst += $half; $totSgst += $half; $totGst += $gstAmt;
        $rateLabel = $r['rate'] == 0 ? '0% Exempt' : $r['rate'] . '%';
        if ($mono) {
            $rateCell = '<span style="font-size:9.5px;font-weight:bold">' . htmlspecialchars($rateLabel) . '</span>';
            $gstColor = '#1a1a1a';
        } else {
            if ($r['rate'] == 0)      [$bg,$color,$border] = ['#F1F5F9','#475569','#CBD5E1'];
            elseif ($r['rate'] <= 5)  [$bg,$color,$border] = ['#F0FDF4','#166534','#86EFAC'];
            elseif ($r['rate'] <= 12) [$bg,$color,$border] = ['#EFF6FF','#1D4ED8','#BFDBFE'];
            else                      [$bg,$color,$border] = ['#FEF3C7','#92400E','#FDE68A'];
            $rateCell = '<span style="display:inline-block;padding:2px 7px;border-radius:9px;font-size:9.5px;font-weight:bold;background:' . $bg . ';color:' . $color . ';border:1px solid ' . $border . '">' . htmlspecialchars($rateLabel) . '</span>';
            $gstColor = $r['rate'] > 0 ? '#166534' : '#9CA3AF';
        }
        $rowsHtml .= '<tr style="border-bottom:' . ($mono ? '0.5px solid #ddd' : '1px solid #E5E7EB') . '">
          <td style="padding:7px 8px;font-family:' . $font . '">
            <div style="font-family:\'DejaVu Sans Mono\',monospace;font-size:10px;font-weight:bold;color:' . ($mono?'#1a1a1a':'#111') . '">' . htmlspecialchars($r['hsn']) . '</div>
          </td>
          <td style="padding:7px 8px;text-align:center;font-family:' . $font . '">' . $rateCell . '</td>
          <td style="padding:7px 8px;text-align:right;font-family:\'DejaVu Sans Mono\',monospace;font-size:11px">' . pdf_fmt_money($r['taxable'], $sym) . '</td>
          <td style="padding:7px 8px;text-align:right;font-family:\'DejaVu Sans Mono\',monospace;font-size:11px;color:' . $gstColor . '">' . pdf_fmt_money($half, $sym) . '</td>
          <td style="padding:7px 8px;text-align:right;font-family:\'DejaVu Sans Mono\',monospace;font-size:11px;color:' . $gstColor . '">' . pdf_fmt_money($half, $sym) . '</td>
          <td style="padding:7px 8px;text-align:right;font-family:\'DejaVu Sans Mono\',monospace;font-size:11px;font-weight:bold;color:' . $gstColor . '">' . pdf_fmt_money($gstAmt, $sym) . '</td>
        </tr>';
    }
    $headBg   = $mono ? 'transparent' : '#F8F9FC';
    $headBdr  = $mono ? '1.5px solid #1a1a1a' : '1px solid #E5E7EB';
    $wrapBdr  = $mono ? '1.5px solid #1a1a1a' : '1px solid #E5E7EB';
    $titleClr = $mono ? '#1a1a1a' : '#374151';
    $accent   = $mono ? '' : '<span style="width:4px;height:12px;background:#4F46E5;display:inline-block;border-radius:2px"></span>';
    $footTotClr = $mono ? '#1a1a1a' : '#166534';
    return '
    <div style="margin:14px 0;font-family:' . $font . '">
      <div style="display:flex;align-items:center;gap:7px;margin-bottom:7px">
        ' . $accent . '
        <span style="font-size:10px;font-weight:bold;letter-spacing:.5px;text-transform:uppercase;color:' . $titleClr . '">Tax Summary &mdash; Intra-State Supply</span>
      </div>
      <table style="width:100%;border-collapse:collapse;border:' . $wrapBdr . '">
        <thead>
          <tr style="background:' . $headBg . ';border-bottom:' . $headBdr . '">
            <th style="padding:7px 8px;text-align:left;font-size:8.5px;font-weight:bold;text-transform:uppercase;color:' . ($mono?'#1a1a1a':'#6B7280') . '">HSN/SAC</th>
            <th style="padding:7px 8px;text-align:center;font-size:8.5px;font-weight:bold;text-transform:uppercase;color:' . ($mono?'#1a1a1a':'#6B7280') . '">Tax Rate</th>
            <th style="padding:7px 8px;text-align:right;font-size:8.5px;font-weight:bold;text-transform:uppercase;color:' . ($mono?'#1a1a1a':'#6B7280') . '">Taxable Amt</th>
            <th style="padding:7px 8px;text-align:right;font-size:8.5px;font-weight:bold;text-transform:uppercase;color:' . ($mono?'#1a1a1a':'#6B7280') . '">CGST</th>
            <th style="padding:7px 8px;text-align:right;font-size:8.5px;font-weight:bold;text-transform:uppercase;color:' . ($mono?'#1a1a1a':'#6B7280') . '">SGST</th>
            <th style="padding:7px 8px;text-align:right;font-size:8.5px;font-weight:bold;text-transform:uppercase;color:' . ($mono?'#1a1a1a':'#6B7280') . '">Total GST</th>
          </tr>
        </thead>
        <tbody>' . $rowsHtml . '</tbody>
        <tfoot>
          <tr style="background:' . $headBg . ';' . ($mono ? 'border-top:1.5px solid #1a1a1a' : '') . '">
            <td style="padding:7px 8px;font-weight:bold;font-size:11px;color:' . ($mono?'#1a1a1a':'#111') . '">Total</td>
            <td></td>
            <td style="padding:7px 8px;text-align:right;font-family:\'DejaVu Sans Mono\',monospace;font-weight:bold;font-size:11px">' . pdf_fmt_money($totTaxable, $sym) . '</td>
            <td style="padding:7px 8px;text-align:right;font-family:\'DejaVu Sans Mono\',monospace;font-weight:bold;font-size:11px;color:' . $footTotClr . '">' . pdf_fmt_money($totCgst, $sym) . '</td>
            <td style="padding:7px 8px;text-align:right;font-family:\'DejaVu Sans Mono\',monospace;font-weight:bold;font-size:11px;color:' . $footTotClr . '">' . pdf_fmt_money($totSgst, $sym) . '</td>
            <td style="padding:7px 8px;text-align:right;font-family:\'DejaVu Sans Mono\',monospace;font-weight:bold;font-size:11px;color:' . $footTotClr . '">' . pdf_fmt_money($totGst, $sym) . '</td>
          </tr>
        </tfoot>
      </table>
    </div>';
}
// Small prefix icons for Billed To / Issued By lines — inline SVG, same paths as the JS template.
// Note: mPDF's inline-SVG support is more limited than a browser's — verify these render
// correctly in an actual downloaded PDF; if glyphs look off, drop this helper's calls and
// fall back to plain label text (the JS/browser-preview version is unaffected either way).
// ── Black & white / ink-saver mode (?bw=1) ─────────────────────────────────────────────
// Re-colours the finished HTML in greys: backgrounds become very light (no heavy dark header
// block), text becomes dark-grey so it stays readable on any B&W printer, borders stay visible.
function pdf_bw_gray($r, $g, $b, $mode) {
    $L = (0.299 * $r + 0.587 * $g + 0.114 * $b) / 255;
    if ($mode === 'bg')      $v = 232 + $L * 23;                       // 232..255  (faded)
    elseif ($mode === 'bd')  $v = 90 + $L * 110;                       // 90..200   (visible lines)
    else                     $v = ($L > 0.82) ? 31 : 30 + $L * 95;     // text: dark; was-white-on-dark -> near black
    $v = (int)round(max(0, min(255, $v)));
    return sprintf('#%02X%02X%02X', $v, $v, $v);
}
function pdf_bw_value($val, $mode) {
    $val = preg_replace_callback('/#([0-9a-f]{6}|[0-9a-f]{3})\b/i', function ($m) use ($mode) {
        $h = $m[1]; if (strlen($h) === 3) $h = $h[0].$h[0].$h[1].$h[1].$h[2].$h[2];
        return pdf_bw_gray(hexdec(substr($h,0,2)), hexdec(substr($h,2,2)), hexdec(substr($h,4,2)), $mode);
    }, $val);
    $val = preg_replace_callback('/rgba?\(\s*(\d+)\s*,\s*(\d+)\s*,\s*(\d+)\s*(?:,\s*[\d.]+\s*)?\)/i', function ($m) use ($mode) {
        return pdf_bw_gray((int)$m[1], (int)$m[2], (int)$m[3], $mode);
    }, $val);
    $val = preg_replace_callback('/(?<![\w#-])(white|black)(?![\w-])/i', function ($m) use ($mode) {
        return strtolower($m[1]) === 'white' ? pdf_bw_gray(255,255,255,$mode) : pdf_bw_gray(0,0,0,$mode);
    }, $val);
    return $val;
}
function pdf_bw_html($html) {
    // CSS declarations (both <style> blocks and style="" attributes)
    $html = preg_replace_callback(
        '/(?<![\w-])(background-color|background|border(?:-(?:top|bottom|left|right))?(?:-color)?|outline|color)\s*:\s*([^;}"\']+)/i',
        function ($m) {
            $prop = strtolower($m[1]);
            $mode = strpos($prop, 'background') === 0 ? 'bg' : ($prop === 'color' ? 'tx' : 'bd');
            if (preg_match('/gradient/i', $m[2])) return $m[1] . ':' . ($mode === 'bg' ? '#EEEEEE' : $m[2]);
            return $m[1] . ':' . pdf_bw_value($m[2], $mode);
        }, $html);
    // legacy bgcolor="#xxxxxx" attributes
    $html = preg_replace_callback('/bgcolor\s*=\s*(["\'])([^"\']*)\1/i', function ($m) {
        return 'bgcolor=' . $m[1] . pdf_bw_value($m[2], 'bg') . $m[1];
    }, $html);
    // Printable version: header block is plain white with a thin rule under it (saves ink).
    // Done after the colour conversion so the light colour-PDF header does not turn into an off-white tint.
    $html = preg_replace('/(\.hdr-wrap\s*\{[^}]*?)background:\s*#[0-9a-f]{6}/i', '$1background:#FFFFFF', $html, 1);
    $html = preg_replace('/(\.hdr-wrap\s*\{[^}]*?)border-bottom:\s*[^;]+;/i', '$1border-bottom:1.5px solid #707070;', $html, 1);
    $html = preg_replace('/(\.hdr-cell\s*\{[^}]*?)background:\s*#[0-9a-f]{6}/i', '$1background:#FFFFFF', $html, 1);
    return $html;
}

// Notes / Terms text -> tidy lines. Numbered or bulleted lines ("1. …", "- …") get a hanging indent
// so wrapped text lines up under the words, not under the number.
function pdf_lines_html($text, $size = 10, $color = '#374151', $gap = 4) {
    $out = '';
    foreach (preg_split('/\r\n|\r|\n/', (string)$text) as $ln) {
        $ln = trim($ln);
        if ($ln === '') continue;
        if (preg_match('/^(\d+[.)]|[-•*])\s+(.*)$/u', $ln, $m)) {
            $out .= '<table width="100%" cellpadding="0" cellspacing="0" style="margin-bottom:' . $gap . 'px"><tr>'
                 . '<td width="16" valign="top" style="font-size:' . $size . 'px;color:' . $color . ';font-weight:bold">' . htmlspecialchars($m[1]) . '</td>'
                 . '<td valign="top" style="font-size:' . $size . 'px;color:' . $color . ';line-height:1.5">' . htmlspecialchars($m[2]) . '</td></tr></table>';
        } else {
            $out .= '<div style="font-size:' . $size . 'px;color:' . $color . ';line-height:1.5;margin-bottom:' . $gap . 'px">' . htmlspecialchars($ln) . '</div>';
        }
    }
    return $out;
}
function pdf_picon($type, $color = '#888', $alignTop = false) {
    // mPDF cannot draw inline SVG (it printed black squares), so use small text labels instead.
    $labels = ['mail' => 'Email:', 'phone' => 'Phone:'];
    return isset($labels[$type]) ? '<span style="color:#9CA3AF;font-size:8.5px">' . $labels[$type] . '</span>' : '';
}

// ── Resolve invoice from token OR from invoice_id (internal, authenticated) ──
$rawToken        = $_GET['t'] ?? '';
$invoiceIdParam  = isset($_GET['invoice_id']) ? (int)$_GET['invoice_id'] : 0;
$inline          = !empty($_GET['inline']);
$invoiceId       = 0;
$error           = '';

if ($invoiceIdParam > 0) {
    // ── Internal download — used by the app's own "Print / Download PDF" buttons.
    //    Requires an active login session (no public token needed).
    require_once __DIR__ . '/../includes/auth.php';
    requireLogin();
    $invoiceId = $invoiceIdParam;
} elseif (!$rawToken) {
    $error = 'Missing token';
} elseif (preg_match('/^[0-9a-f]{32}$/', $rawToken)) {
    // Format A: hex token stored in portal_tokens
    try {
        $db   = getDB();
        $stmt = $db->prepare(
            'SELECT invoice_id FROM portal_tokens
             WHERE token = :t AND (expires_at IS NULL OR expires_at > NOW()) LIMIT 1'
        );
        $stmt->execute([':t' => $rawToken]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($row) {
            $invoiceId = (int)$row['invoice_id'];
        } else {
            $error = 'Invalid or expired link';
        }
    } catch (Exception $e) {
        $error = 'Server error';
        error_log('pdf.php token lookup: ' . $e->getMessage());
    }
} else {
    // Format B: base64(id:num)
    $decoded = base64_decode(strtr($rawToken, '-_', '+/'), true);
    if ($decoded && strpos($decoded, ':') !== false) {
        $parts     = explode(':', $decoded, 2);
        $invoiceId = (int)$parts[0];
    } else {
        $error = 'Invalid token format';
    }
}

if ($error || $invoiceId <= 0) {
    http_response_code(400);
    header('Content-Type: application/json');
    echo json_encode(['error' => $error ?: 'Invalid invoice ID']);
    exit;
}

// ── Fetch all data ─────────────────────────────────────────────
try {
    $db = getDB();

    // Invoice — discount_mode may not exist on every tenant's invoices table
    // yet, so detect it first rather than assuming (same defensive pattern
    // used below for invoice_items' hsn/item_type columns).
    $invCols = $db->query("SHOW COLUMNS FROM invoices")->fetchAll(PDO::FETCH_COLUMN);
    $hasDiscMode = in_array('discount_mode', $invCols, true);
    $discModeSelect = $hasDiscMode ? ', i.discount_mode' : '';
    // Details typed on the invoice itself (used for one-time / walk-in clients with no client record)
    foreach (['client_name', 'client_email', 'client_wa', 'client_addr', 'client_gst'] as $_c) {
        if (in_array($_c, $invCols, true)) $discModeSelect .= ', i.' . $_c;
    }
    $stmt = $db->prepare("
        SELECT i.id AS invoice_id, i.invoice_number, i.issued_date AS issue_date,
               i.due_date, i.grand_total AS amount, i.subtotal,
               i.discount_pct, i.discount_amt, i.gst_amount,
               i.status, i.client_id, i.service_type,
               i.notes, i.terms, i.bank_details, i.currency,
               i.company_logo, i.signature$discModeSelect
        FROM invoices i WHERE i.id = :id LIMIT 1
    ");
    $stmt->execute([':id' => $invoiceId]);
    $inv = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$inv) {
        http_response_code(404);
        header('Content-Type: application/json');
        echo json_encode(['error' => 'Invoice not found']);
        exit;
    }

    // Client
    $cStmt = $db->prepare('SELECT name, email, phone, address, gst_number FROM clients WHERE id = :id');
    $cStmt->execute([':id' => $inv['client_id']]);
    $client = $cStmt->fetch(PDO::FETCH_ASSOC) ?: [];
    // (placeholder values such as "na" / "n/a" / "-" typed into optional fields are treated as empty)
    $_isBlank = function ($v) { return in_array(strtolower(trim((string)$v)), ['', 'na', 'n/a', 'n.a.', 'nil', 'none', 'null', '-', '--'], true); };
    foreach (['email', 'phone', 'address', 'gst_number'] as $_f) { if ($_isBlank($client[$_f] ?? '')) $client[$_f] = ''; }
    // One-time / walk-in clients have no row in `clients` (client_id empty) — their details live on
    // the invoice itself. Use those whenever the client record is missing or a field is blank.
    foreach ([
        'name'       => ['client_name'],
        'email'      => ['client_email'],
        'phone'      => ['client_wa', 'client_phone'],
        'address'    => ['client_addr', 'client_address'],
        'gst_number' => ['client_gst'],
    ] as $_f => $_srcs) {
        if (trim((string)($client[$_f] ?? '')) !== '') continue;
        foreach ($_srcs as $_s) {
            if (!$_isBlank($inv[$_s] ?? '')) { $client[$_f] = $inv[$_s]; break; }
        }
    }

    // Line items — hsn/item_type/item_discount columns may not exist on every
    // tenant's invoice_items table yet, so detect them first rather than
    // assuming; an unconditional SELECT of missing columns would break PDF
    // generation entirely for anyone who hasn't added them.
    $iiCols   = $db->query("SHOW COLUMNS FROM invoice_items")->fetchAll(PDO::FETCH_COLUMN);
    $hasHsn   = in_array('hsn', $iiCols, true);
    $hasIType = in_array('item_type', $iiCols, true);
    $hasIDisc = in_array('item_discount', $iiCols, true);
    $hasIDiscType = in_array('item_discount_type', $iiCols, true);
    $extraCols = ($hasHsn ? ', hsn' : '') . ($hasIType ? ', item_type' : '')
        . ($hasIDisc ? ', item_discount' : '') . ($hasIDiscType ? ', item_discount_type' : '');
    // Service duration + warranty columns (auto-created by api/invoices.php) — only
    // selected when present so older tenants without them still produce a PDF.
    foreach (['service_cycle', 'date_start', 'date_end', 'warranty_value', 'warranty_unit', 'warranty_start'] as $_c) {
        if (in_array($_c, $iiCols, true)) $extraCols .= ', ' . $_c;
    }
    $iStmt = $db->prepare("SELECT description, quantity AS qty, rate, gst_rate AS gst, line_total$extraCols FROM invoice_items WHERE invoice_id = :id ORDER BY sort_order ASC");
    $iStmt->execute([':id' => $inv['invoice_id']]);
    $items = $iStmt->fetchAll(PDO::FETCH_ASSOC);

    // Payments
    $pStmt = $db->prepare('SELECT amount, COALESCE(settlement_discount,0) AS settlement_discount, payment_date, method, transaction_id FROM payments WHERE invoice_id = :id ORDER BY payment_date ASC');
    $pStmt->execute([':id' => $inv['invoice_id']]);
    $payments = $pStmt->fetchAll(PDO::FETCH_ASSOC);

    // Settings
    $settings = [];
    $sRows = $db->query("SELECT `key`, value FROM settings")->fetchAll(PDO::FETCH_ASSOC);
    foreach ($sRows as $r) $settings[$r['key']] = $r['value'];

} catch (Exception $e) {
    http_response_code(500);
    header('Content-Type: application/json');
    echo json_encode(['error' => 'Database error: ' . $e->getMessage()]);
    exit;
}

// ── Which template was selected for this invoice? ──────────────
// Isolated on purpose: if the column name ever differs, this silently
// falls back to '2' (canonical) rather than breaking the whole PDF.
$templateId = '2';
try {
    $tStmt = $db->prepare('SELECT template_id FROM invoices WHERE id = :id LIMIT 1');
    $tStmt->execute([':id' => $invoiceId]);
    $tRow = $tStmt->fetch(PDO::FETCH_ASSOC);
    if ($tRow && !empty($tRow['template_id'])) {
        $templateId = (string)$tRow['template_id'];
    }
} catch (Exception $e) {
    // column missing or any other issue — keep default '2'
}
$isFormal = ($templateId === 'F');

// ── Computed values ────────────────────────────────────────────
$sym          = $inv['currency'] ?: '₹';
$isEstimate   = ($inv['status'] ?? '') === 'Estimate';
$totalAmt     = (float)($inv['amount'] ?? 0);
$totalCash    = array_sum(array_column($payments, 'amount'));
$totalSettle  = array_sum(array_column($payments, 'settlement_discount'));
$totalCovered = $totalCash + $totalSettle;

if ($inv['status'] === 'Paid' && $totalCovered < 0.01) $totalCovered = $totalAmt;
$remaining = max(0, $totalAmt - $totalCovered);
$lastPaymentDate = $payments ? pdf_fmt_date(end($payments)['payment_date'] ?? '') : '';

// Line item totals
$discMode = ($hasDiscMode && ($inv['discount_mode'] ?? '') === 'item') ? 'item' : 'invoice';
$calcSubtotal = 0; $calcGst = 0; $itemDiscTotal = 0;
foreach ($items as $item) {
    $lineAmt = (float)$item['qty'] * (float)$item['rate'];
    $calcSubtotal += $lineAmt;
    if ($discMode === 'item') {
        $iDisc = $hasIDisc ? (float)($item['item_discount'] ?? 0) : 0;
        $iDiscType = $hasIDiscType ? ($item['item_discount_type'] ?? 'pct') : 'pct';
        $iDiscAmt = ($iDiscType === 'fixed') ? min($iDisc, $lineAmt) : $lineAmt * $iDisc / 100;
        $itemDiscTotal += $iDiscAmt;
        $calcGst += ($lineAmt - $iDiscAmt) * (float)$item['gst'] / 100;
    } else {
        $calcGst += $lineAmt * (float)$item['gst'] / 100;
    }
}
if ($discMode === 'item') {
    $discountAmt = $itemDiscTotal;
    $discountPct = $calcSubtotal > 0 ? ($discountAmt / $calcSubtotal * 100) : 0;
} else {
    $discountAmt = (float)($inv['discount_amt'] ?? 0);
    $discountPct = (float)($inv['discount_pct'] ?? 0);
    if ($discountAmt == 0 && $discountPct > 0) $discountAmt = $calcSubtotal * $discountPct / 100;
}
$discFactor   = $calcSubtotal > 0 ? (1 - $discountAmt / $calcSubtotal) : 1;
$calcGstFinal = $discMode === 'item' ? $calcGst : ($discountAmt > 0 ? $calcGst * $discFactor : $calcGst);
$calcGrand    = $calcSubtotal - $discountAmt + $calcGstFinal;

// Company info
$companyName    = $settings['company_name']    ?? 'OPTMS Tech';
$companyAddress = $settings['company_address'] ?? '';
// Notes & Terms & Conditions are no longer per-invoice customizable — always
// resolved live from Settings (Default Notes / Default T&C), matching the
// in-app JS template so both stay in sync with whatever Settings has right now.
$liveNotes = str_replace('{due_days}', $settings['due_days'] ?? '15', $settings['default_notes'] ?? '');
$liveTnc   = $settings['default_tnc'] ?? '';
$companyGST     = $settings['company_gst']     ?? '';
$companyPhone   = $settings['company_phone']   ?? '';
$companyEmail   = $settings['company_email']   ?? '';
$companyWebsite = $settings['company_website'] ?? '';
$companyTagline = $settings['company_tagline'] ?? '';
// Logo / signature: made mPDF-safe (a bad link used to print as a red cross in the header).
// Try the invoice's own copy first, then the current Settings copy, else fall back to the monogram.
$companyLogo = pdf_image_src((string)($inv['company_logo'] ?? ''));
if ($companyLogo === '') $companyLogo = pdf_image_src((string)($settings['company_logo'] ?? ''));
$companySign = pdf_image_src((string)($inv['signature'] ?? ''));
if ($companySign === '') $companySign = pdf_image_src((string)($settings['company_sign'] ?? ''));
$companyUpi     = $settings['company_upi'] ?? '';

// Dynamic UPI QR — always reflects the current invoice amount, mirrors the
// JS preview's qrUrl logic (upi://pay deep link rendered via qrserver.com).
$qrCode = '';
if ($companyUpi && $calcGrand > 0) {
    $upiString = 'upi://pay?pa=' . urlencode($companyUpi) . '&pn=' . urlencode($companyName ?: 'Merchant')
        . '&am=' . number_format($calcGrand, 2, '.', '') . '&cu=INR&tn=' . urlencode($inv['invoice_number'] ?: 'Invoice');
    $qrCode = 'https://api.qrserver.com/v1/create-qr-code/?size=200x200&ecc=M&data=' . urlencode($upiString);
}

// ── Status badge colours ───────────────────────────────────────
$statusColors = [
    'Paid'      => ['bg' => '#E8F5E9', 'fg' => '#2E7D32'],
    'Pending'   => ['bg' => '#FFF8E1', 'fg' => '#F57F17'],
    'Overdue'   => ['bg' => '#FFEBEE', 'fg' => '#C62828'],
    'Partial'   => ['bg' => '#FFF3E0', 'fg' => '#E65100'],
    'Draft'     => ['bg' => '#F5F5F5', 'fg' => '#757575'],
    'Cancelled' => ['bg' => '#EEEEEE', 'fg' => '#616161'],
    'Estimate'  => ['bg' => '#E8EAF6', 'fg' => '#3949AB'],
];
$sc     = $statusColors[$inv['status']] ?? ['bg' => '#F5F5F5', 'fg' => '#888'];
$stBg   = $sc['bg'];
$stFg   = $sc['fg'];
$stLabel = match($inv['status']) {
    'Paid'      => 'PAID',
    'Pending'   => 'PENDING',
    'Overdue'   => 'OVERDUE',
    'Partial'   => 'PARTIALLY PAID',
    'Draft'     => 'DRAFT',
    'Cancelled' => 'CANCELLED',
    'Estimate'  => 'ESTIMATE',
    default     => strtoupper($inv['status'] ?? '')
};

// ── Top accent bar colour — mirrors the status band used in the in-app preview ──
$accentColors = [
    'Paid'      => '#16A34A',
    'Pending'   => '#00897B',
    'Overdue'   => '#DC2626',
    'Partial'   => '#D97706',
    'Draft'     => '#2563EB',
    'Cancelled' => '#6B7280',
    'Estimate'  => '#3949AB',
];
$accentColor = $accentColors[$inv['status']] ?? '#00897B';

// ── Build HTML for mPDF ───────────────────────────────────────
ob_start();
?>
<!DOCTYPE html>
<html>
<head>
<meta charset="UTF-8">
<style>
* { margin: 0; padding: 0; box-sizing: border-box; }
body { font-family: 'DejaVu Sans', Arial, sans-serif; font-size: 11px; color: #1A1A2E; background: #fff; }

/* Header — full Slate Dark panel (canonical design, matches in-app preview) */
.hdr-accent { height: 5px; background: <?= $accentColor ?>; }
.hdr-wrap { width: 100%; border-collapse: collapse; margin-bottom: 16px; background: #EEF2FF; border-bottom: 1px solid #C7D2FE; }
.hdr-cell { background: #EEF2FF; padding: 16px 22px; vertical-align: top; }
.hdr-logo-cell { width: 124px; text-align: center; vertical-align: middle; padding-right: 20px; }
.hdr-logo-img { max-width: 112px; max-height: 120px; }
.hdr-logo-mono { width: 60px; height: 60px; color: #1E293B; font-size: 22px; font-weight: bold; text-align: center; line-height: 60px; margin: 0 auto; }
.hdr-co-name { font-size: 21px; font-weight: bold; color: #1E293B; margin-bottom: 2px; }
.hdr-co-tagline { font-size: 10.5px; font-weight: bold; color: #4F46E5; letter-spacing: .3px; margin-bottom: 11px; }
.hdr-contact-line { font-size: 11.5px; font-weight: 600; color: #475569; line-height: 1.9; }
.hdr-inv-num { font-size: 21px; font-weight: bold; color: #1E293B; font-family: 'DejaVu Sans Mono', monospace; text-align: right; }
.hdr-badges { text-align: right; margin-bottom: 13px; }
.hdr-pill { display: inline-block; padding: 5px 11px; border-radius: 6px; font-size: 9px; font-weight: bold; letter-spacing: .7px; margin-left: 7px; }
.hdr-pill-outline { border: 1.3px solid #64748B; color: #334155; }
.hdr-date-lbl { font-size: 8.5px; font-weight: bold; text-transform: uppercase; letter-spacing: 1.2px; color: #64748B; text-align: right; margin-bottom: 2px; }
.hdr-date-val { font-size: 13px; font-weight: bold; color: #1E293B; text-align: right; margin-bottom: 9px; }
.hdr-date-val-due { color: #1D4ED8; }

/* Cards
   NOTE: no `overflow:hidden` here on purpose — mPDF cannot paginate a block
   with overflow:hidden + border-radius across a page break, so any card
   taller than one page (most often the Line Items card on invoices with
   many items) would get silently clipped at the bottom instead of flowing
   onto the next page. border-radius alone renders fine in mPDF without it. */
.card { border: 1px solid #E5E7EB; border-radius: 8px; margin-bottom: 12px; }
.card-head { padding: 10px 14px; line-height: 1.5; background: #F8F9FA; border-bottom: 1px solid #E5E7EB; font-size: 10px; font-weight: bold; text-transform: uppercase; letter-spacing: .5px; color: #6B7280; border-radius: 7px 7px 0 0; }
.card-body { padding: 12px 14px; }

/* Two-column info grid */
.info-grid { width: 100%; }
.info-grid td { padding: 4px 8px 4px 0; vertical-align: top; width: 25%; }
.info-lbl { font-size: 9px; font-weight: bold; text-transform: uppercase; letter-spacing: .5px; color: #9CA3AF; display: block; margin-bottom: 2px; }
.info-val { font-size: 11px; font-weight: 600; color: #1A1A2E; }

/* Two-column layout for billed-to / issued-by */
.two-col { width: 100%; }
.two-col td { vertical-align: top; width: 50%; padding: 0 8px 0 0; }
.two-col td:last-child { padding-left: 16px; border-left: 1px solid #E5E7EB; }

/* Line items table */
.items-table { width: 100%; border-collapse: collapse; font-size: 11px; }
.items-table th { padding: 11px 10px 10px; line-height: 1.5; vertical-align: middle; white-space: nowrap; background: #F8F9FA; border-bottom: 2px solid #E5E7EB; text-align: left; font-size: 9px; font-weight: bold; text-transform: uppercase; letter-spacing: .5px; color: #6B7280; }
.items-table th.r, .items-table td.r { text-align: right; }
.items-table td { padding: 9px 10px; border-bottom: 1px solid #F3F4F6; vertical-align: top; }
.items-table tr:last-child td { border-bottom: none; }
.item-name { font-weight: 600; font-size: 12px; }
.item-type { font-size: 9px; color: #9CA3AF; margin-top: 2px; }
.mono { font-family: 'DejaVu Sans Mono', monospace; }

/* Totals footer */
.tfoot-row { width: 100%; margin-top: 2px; }
.tfoot-row td { padding: 4px 10px; text-align: right; }
.tfoot-lbl { font-size: 10px; color: #6B7280; }
.tfoot-val { font-size: 11px; font-family: 'DejaVu Sans Mono', monospace; min-width: 90px; display: inline-block; }
.tfoot-grand td { padding: 8px 10px; background: #1E293B; border-top: 2px solid #E5E7EB; }
.tfoot-grand td:first-child { border-bottom-left-radius: 7px; }
.tfoot-grand td:last-child { border-bottom-right-radius: 7px; }
.tfoot-grand .tfoot-lbl { font-size: 12px; font-weight: bold; color: #2DD4BF; text-transform: uppercase; letter-spacing: .5px; }
.tfoot-grand .tfoot-val { font-size: 14px; font-weight: bold; color: #2DD4BF; }
.disc-val { color: #C62828; }

/* Payment history */
.pmt-row { padding: 7px 0; border-bottom: 1px solid #F3F4F6; }
.pmt-row:last-child { border-bottom: none; }
.pmt-method { font-weight: 600; font-size: 11px; }
.pmt-date { font-size: 10px; color: #6B7280; }
.pmt-txn { font-size: 9px; color: #9CA3AF; font-family: 'DejaVu Sans Mono', monospace; }
.pmt-amt { font-weight: bold; color: #388E3C; font-family: 'DejaVu Sans Mono', monospace; }

/* Notes / Terms */
.notes-box { font-size: 11px; line-height: 1.6; color: #374151; }
.section-lbl { font-size: 9px; font-weight: bold; text-transform: uppercase; letter-spacing: .5px; color: #9CA3AF; margin-bottom: 5px; }

/* Watermark for Paid */
.watermark { position: fixed; top: 50%; left: 50%; transform: translate(-50%, -50%) rotate(-30deg); font-size: 72px; font-weight: bold; color: rgba(56,142,60,0.08); z-index: -1; letter-spacing: 8px; }

/* Signature */
.signature-block { text-align: right; padding-top: 16px; margin-top: 8px; border-top: 1px dashed #E5E7EB; }
.sig-line { width: 160px; border-bottom: 1.5px solid #9CA3AF; margin-left: auto; margin-bottom: 5px; height: 40px; }
.sig-label { font-size: 9px; color: #9CA3AF; font-weight: bold; text-transform: uppercase; letter-spacing: .5px; }

/* Footer */
.pdf-footer { text-align: center; font-size: 9px; color: #9CA3AF; padding-top: 12px; margin-top: 8px; border-top: 1px solid #E5E7EB; line-height: 1.8; }

/* Balance section */
.balance-bar { background: <?= $remaining > 0 ? '#FFEBEE' : '#E8F5E9' ?>; border: 1px solid <?= $remaining > 0 ? '#FFCDD2' : '#C8E6C9' ?>; border-radius: 8px; padding: 12px 16px; margin-bottom: 12px; }
.balance-lbl { font-size: 9px; font-weight: bold; text-transform: uppercase; letter-spacing: .5px; color: <?= $remaining > 0 ? '#C62828' : '#2E7D32' ?>; margin-bottom: 4px; }
.balance-val { font-size: 16px; font-weight: bold; color: <?= $remaining > 0 ? '#C62828' : '#2E7D32' ?>; font-family: 'DejaVu Sans Mono', monospace; }

/* Logo */
.logo-img { max-height: 48px; max-width: 140px; }

/* Estimate banner */
.estimate-banner { background: #E8EAF6; border: 1px solid #9FA8DA; border-radius: 8px; padding: 10px 14px; margin-bottom: 12px; font-size: 11px; color: #3949AB; }
.estimate-banner strong { color: #1A237E; }

/* ── Formal Letterhead template (template_id = 'F') ──
     Serif, monochrome, ruled — table-based layout for mPDF safety. */
.flh-body { font-family: 'DejaVu Serif', Georgia, 'Times New Roman', serif; color: #1a1a1a; }
.flh-head { text-align: center; padding: 24px 32px 14px; border-bottom: 2px solid #1a1a1a; }
.flh-co-name { font-size: 17px; font-weight: bold; letter-spacing: 2px; text-transform: uppercase; }
.flh-co-meta { font-size: 9px; letter-spacing: .5px; color: #555; line-height: 1.9; margin-top: 5px; font-family: 'DejaVu Sans', Arial, sans-serif; }
.flh-ref { width: 100%; padding: 14px 32px 11px; border-bottom: 0.5px solid #ccc; }
.flh-ref-lbl { font-size: 9.5px; color: #444; line-height: 2; font-family: 'DejaVu Sans', Arial, sans-serif; }
.flh-ref-lbl strong { color: #1a1a1a; font-family: 'DejaVu Sans Mono', monospace; }
.flh-inv-type { font-size: 9px; letter-spacing: 2px; text-transform: uppercase; color: #888; font-family: 'DejaVu Sans', Arial, sans-serif; text-align: right; }
.flh-inv-num { font-size: 18px; font-weight: bold; font-family: 'DejaVu Sans Mono', monospace; letter-spacing: .5px; text-align: right; }
.flh-status-outline { display: inline-block; margin-top: 5px; padding: 2px 10px; border: 1px solid #374151; font-size: 8px; letter-spacing: 2px; text-transform: uppercase; font-family: 'DejaVu Sans', Arial, sans-serif; }
.flh-parties { width: 100%; padding: 12px 32px; border-bottom: 0.5px solid #ccc; }
.flh-parties td { width: 50%; vertical-align: top; padding-right: 20px; }
.flh-parties td:last-child { padding-right: 0; padding-left: 20px; border-left: 0.5px solid #ccc; }
.flh-party-lbl { font-size: 8px; font-weight: bold; letter-spacing: 2px; text-transform: uppercase; color: #888; margin-bottom: 5px; font-family: 'DejaVu Sans', Arial, sans-serif; }
.flh-party-name { font-size: 12px; font-weight: bold; }
.flh-party-line { font-size: 10px; color: #555; line-height: 1.8; margin-top: 2px; font-family: 'DejaVu Sans', Arial, sans-serif; }
.flh-items { width: 100%; border-collapse: collapse; padding: 0 32px; font-family: 'DejaVu Sans', Arial, sans-serif; }
.flh-items th { padding: 6px 6px; font-size: 8px; letter-spacing: 1.2px; text-transform: uppercase; font-weight: bold; text-align: left; border-top: 1.5px solid #1a1a1a; border-bottom: 1px solid #1a1a1a; }
.flh-items th.r, .flh-items td.r { text-align: right; }
.flh-items td { padding: 6px 6px; font-size: 10px; border-bottom: 0.5px solid #ddd; }
.flh-tot-wrap { width: 100%; }
.flh-tot-row td { padding: 4px 0; font-size: 10px; border-bottom: 0.5px solid #ddd; font-family: 'DejaVu Sans', Arial, sans-serif; }
.flh-tot-row td.r { text-align: right; font-family: 'DejaVu Sans Mono', monospace; font-weight: 600; }
.flh-tot-grand td { padding: 7px 0; border-top: 1.5px solid #333; border-bottom: none; font-family: 'DejaVu Sans', Arial, sans-serif; }
.flh-tot-grand .flh-grand-lbl { font-size: 12px; font-weight: bold; }
.flh-tot-grand .flh-grand-val { font-size: 14px; font-weight: bold; font-family: 'DejaVu Sans Mono', monospace; text-align: right; }
.flh-pmt-title { font-size: 8px; font-weight: bold; letter-spacing: 2px; text-transform: uppercase; color: #555; margin-bottom: 7px; font-family: 'DejaVu Sans', Arial, sans-serif; }
.flh-pmt-table { width: 100%; border-collapse: collapse; border-top: 1.5px solid #333; border-bottom: 1px solid #333; font-family: 'DejaVu Sans', Arial, sans-serif; }
.flh-pmt-table th { padding: 5px 6px; font-size: 8px; letter-spacing: 1px; text-transform: uppercase; text-align: left; border-bottom: 1px solid #333; }
.flh-pmt-table th.r, .flh-pmt-table td.r { text-align: right; }
.flh-pmt-table td { padding: 5px 6px; font-size: 10px; border-bottom: 0.5px solid #e5e5e5; }
.flh-section { padding: 10px 32px 0; }
.flh-bank-box { background: #fafafa; border: 0.5px solid #ccc; padding: 10px 12px; font-size: 10px; line-height: 1.7; color: #333; font-family: 'DejaVu Sans', Arial, sans-serif; margin-bottom: 10px; }
.flh-notes-lbl { font-size: 8px; font-weight: bold; letter-spacing: 1.5px; text-transform: uppercase; color: #888; margin-bottom: 4px; font-family: 'DejaVu Sans', Arial, sans-serif; }
.flh-sig-block { text-align: right; padding-top: 30px; }
.flh-sig-line { width: 150px; border-bottom: 1px solid #666; margin-left: auto; margin-bottom: 4px; }
.flh-sig-label { font-size: 9px; color: #888; font-family: 'DejaVu Sans', Arial, sans-serif; }
.flh-footer-rule { margin: 14px 32px 0; padding-top: 10px; border-top: 0.5px solid #ccc; }
.flh-footer-bar { height: 3px; background: #1a1a1a; margin-top: 8px; }
</style>
</head>
<body>

<?php if ($isFormal):
    // ── Computed values specific to the Formal Letterhead template ──
    $refNo = ($isEstimate ? 'EST' : 'INV') . '/' . date('Y') . '/' .
             str_pad(preg_replace('/[^0-9]/', '', $inv['invoice_number']) ?: '0', 4, '0', STR_PAD_LEFT);
    $lastPaymentDate = $payments ? pdf_fmt_date(end($payments)['payment_date'] ?? '') : '';
    $statusBorders = [
        'Paid' => '#166534', 'Pending' => '#92400E', 'Overdue' => '#991B1B',
        'Draft' => '#374151', 'Partial' => '#D97706', 'Cancelled' => '#6B7280', 'Estimate' => '#1E40AF',
    ];
    $sBdr = $statusBorders[$inv['status']] ?? '#374151';
?>
<div class="flh-body">

  <!-- LETTERHEAD -->
  <div class="flh-head">
    <?php if ($companyLogo): ?>
      <img src="<?= htmlspecialchars($companyLogo) ?>" style="height:44px;max-width:200px;object-fit:contain;display:block;margin:0 auto 8px" alt="Logo">
    <?php else: ?>
      <div class="flh-co-name"><?= htmlspecialchars($companyName) ?></div>
    <?php endif; ?>
    <?php if ($companyTagline): ?><div style="font-size:9px;font-style:italic;color:#666;margin-top:2px;font-family:'DejaVu Sans',Arial,sans-serif"><?= htmlspecialchars($companyTagline) ?></div><?php endif; ?>
    <div class="flh-co-meta">
      <?= $companyAddress ? htmlspecialchars(str_replace("\n", ' · ', $companyAddress)) . ' &nbsp;|&nbsp; ' : '' ?>
      <?= $companyGST ? 'GSTIN: ' . htmlspecialchars($companyGST) . ' &nbsp;|&nbsp; ' : '' ?>
      <?= $companyPhone ? htmlspecialchars($companyPhone) : '' ?>
      <?= $companyEmail ? ' &nbsp;|&nbsp; ' . htmlspecialchars($companyEmail) : '' ?>
    </div>
  </div>

  <!-- REF BLOCK -->
  <table class="flh-ref">
    <tr>
      <td style="width:60%;vertical-align:top">
        <div class="flh-ref-lbl">Ref. No. &nbsp;<strong><?= htmlspecialchars($refNo) ?></strong></div>
        <div class="flh-ref-lbl">Issue Date &nbsp;<strong><?= pdf_fmt_date($inv['issue_date']) ?></strong></div>
        <div class="flh-ref-lbl"><?= $isEstimate ? 'Valid Until' : 'Due Date' ?> &nbsp;<strong><?= pdf_fmt_date($inv['due_date']) ?></strong></div>
        <?php if ($inv['status'] === 'Paid' && $lastPaymentDate): ?>
        <div class="flh-ref-lbl">Paid On &nbsp;<strong style="color:#166534"><?= $lastPaymentDate ?></strong></div>
        <?php endif; ?>
      </td>
      <td style="width:40%;vertical-align:top;text-align:right">
        <div class="flh-inv-type"><?= $isEstimate ? 'Estimate' : 'Invoice' ?></div>
        <div class="flh-inv-num">#<?= htmlspecialchars($inv['invoice_number']) ?></div>
        <div><span class="flh-status-outline" style="color:<?= $sBdr ?>;border-color:<?= $sBdr ?>"><?= $stLabel ?></span></div>
      </td>
    </tr>
  </table>

  <!-- BILLED BY / BILLED TO -->
  <table class="flh-parties">
    <tr>
      <td>
        <div class="flh-party-lbl">Billed By</div>
        <div class="flh-party-name"><?= htmlspecialchars($companyName) ?></div>
        <div class="flh-party-line">
          <?php if ($companyGST): ?><div>GSTIN: <?= htmlspecialchars($companyGST) ?></div><?php endif; ?>
          <?php if ($companyAddress): ?><div><?= htmlspecialchars(str_replace("\n", ', ', $companyAddress)) ?></div><?php endif; ?>
        </div>
      </td>
      <td>
        <div class="flh-party-lbl">Billed To</div>
        <div class="flh-party-name"><?= htmlspecialchars($client['name'] ?? '—') ?></div>
        <div class="flh-party-line">
          <?php if (!empty($client['email'])): ?><div><?= htmlspecialchars($client['email']) ?></div><?php endif; ?>
          <?php if (!empty($client['phone'])): ?><div><?= htmlspecialchars($client['phone']) ?></div><?php endif; ?>
          <?php if (!empty($client['address'])): ?><div><?= nl2br(htmlspecialchars($client['address'])) ?></div><?php endif; ?>
          <?php if (!empty($client['gst_number'])): ?><div>GSTIN: <?= htmlspecialchars($client['gst_number']) ?></div><?php endif; ?>
        </div>
      </td>
    </tr>
  </table>

  <!-- ITEMS TABLE -->
  <div class="flh-section">
    <table class="flh-items">
      <thead>
        <tr>
          <th style="width:22px">#</th>
          <th>Description</th>
          <th style="width:52px">HSN/SAC</th>
          <th class="r" style="width:40px">Qty</th>
          <th class="r" style="width:68px">Rate</th>
          <th class="r" style="width:68px">Amount</th>
          <th class="r" style="width:60px">Discount</th>
          <th class="r" style="width:56px">GST</th>
          <th class="r" style="width:76px">Total</th>
        </tr>
      </thead>
      <tbody>
      <?php foreach ($items as $idx => $item):
          $q   = (float)$item['qty'];
          $r   = (float)$item['rate'];
          $g   = (float)$item['gst'];
          $lineAmt = $q * $r;
          $iDisc = ($discMode==='item' && $hasIDisc) ? (float)($item['item_discount'] ?? 0) : 0;
          $iDiscType = $hasIDiscType ? ($item['item_discount_type'] ?? 'pct') : 'pct';
          $iDiscAmt = ($discMode==='item') ? (($iDiscType==='fixed') ? min($iDisc,$lineAmt) : $lineAmt*$iDisc/100) : 0;
          $amt = $lineAmt - $iDiscAmt;
          $gstAmtLine = $amt * $g / 100;
          $tot = $amt + $gstAmtLine;
          $itemHsn = $hasHsn ? ($item['hsn'] ?: '') : '';
          $cycleSubtitle = pdf_format_service_subtitle($item);
          $warrantyLine = pdf_warranty_line($item, $inv['issue_date'] ?? '');
          $gLabel = $g == (int)$g ? (string)(int)$g : rtrim(rtrim(number_format($g, 2), '0'), '.');
      ?>
      <tr>
        <td><?= $idx + 1 ?></td>
        <td>
          <?= htmlspecialchars($item['description']) ?>
          <?php if ($cycleSubtitle): ?><div style="font-size:8.5px;color:#888;font-style:italic;margin-top:1px"><?= $cycleSubtitle ?></div><?php endif; ?>
          <?php if ($warrantyLine): ?><div style="font-size:8.5px;color:#2E7D32;margin-top:1px"><?= $warrantyLine ?></div><?php endif; ?>
        </td>
        <td style="font-size:9px;color:#555;font-family:'DejaVu Sans Mono',monospace"><?= htmlspecialchars($itemHsn ?: '—') ?></td>
        <td class="r"><?= number_format($q, 2) ?></td>
        <td class="r"><?= pdf_fmt_money($r, '') ?></td>
        <td class="r"><?= pdf_fmt_money($lineAmt, '') ?></td>
        <td class="r" style="font-size:9px"><?php if ($iDiscAmt > 0): $discPctEff = $lineAmt > 0 ? ($iDiscAmt / $lineAmt * 100) : 0; $discPctLbl = $discPctEff == (int)$discPctEff ? (string)(int)$discPctEff : number_format($discPctEff, 1); ?><div style="color:#b91c1c"><?= pdf_fmt_money($iDiscAmt, '') ?></div><div style="font-size:8px;color:#b91c1c;opacity:.75"><?= $discPctLbl ?>%</div><?php else: ?><span style="color:#bbb">&mdash;</span><?php endif; ?></td>
        <td class="r" style="font-size:9px"><?php if ($g > 0): ?><div><?= pdf_fmt_money($gstAmtLine, '') ?></div><div style="font-size:8px;color:#888"><?= $gLabel ?>%</div><?php else: ?><span style="font-style:italic;color:#999">Exempt</span><?php endif; ?></td>
        <td class="r" style="font-weight:bold"><?= pdf_fmt_money($tot, $sym) ?></td>
      </tr>
      <?php endforeach; ?>
      </tbody>
    </table>

    <?= pdf_tax_summary_html($items, $discFactor, $sym, true, $discMode === 'item') ?>

    <!-- TOTALS -->
    <table class="flh-tot-wrap">
      <tr><td style="width:65%"></td><td class="flh-tot-row" style="width:35%">
        <table width="100%"><tr class="flh-tot-row"><td>Subtotal</td><td class="r"><?= pdf_fmt_money($calcSubtotal, $sym) ?></td></tr></table>
      </td></tr>
      <?php if ($discountAmt > 0): ?>
      <tr><td></td><td>
        <table width="100%"><tr class="flh-tot-row"><td><?php if ($discMode === 'item'): ?>Total Discount<?php else: ?>Discount<?= $discountPct > 0 ? ' (' . pdf_pct_label($calcSubtotal > 0 ? $discountAmt / $calcSubtotal * 100 : $discountPct) . '%)' : '' ?><?php endif; ?></td><td class="r" style="color:#b91c1c">− <?= pdf_fmt_money($discountAmt, $sym) ?></td></tr></table>
      </td></tr>
      <?php endif; ?>
      <tr><td></td><td>
        <table width="100%"><tr class="flh-tot-row"><td>Total GST<br><span style="font-size:7.5px;color:#888">CGST <?= pdf_fmt_money($calcGstFinal/2, $sym) ?> + SGST <?= pdf_fmt_money($calcGstFinal/2, $sym) ?></span></td><td class="r">+ <?= pdf_fmt_money($calcGstFinal, $sym) ?></td></tr></table>
      </td></tr>
      <tr><td></td><td>
        <table width="100%" class="flh-tot-grand"><tr><td class="flh-grand-lbl">Total Due</td><td class="flh-grand-val"><?= pdf_fmt_money($calcGrand, $sym) ?></td></tr></table>
      </td></tr>
      <tr><td></td><td style="padding-top:6px;border-top:0.5px solid #ddd">
        <div style="font-size:7.5px;font-weight:bold;text-transform:uppercase;letter-spacing:1px;color:#888;font-family:'DejaVu Sans',Arial,sans-serif">Amount in Words</div>
        <div style="font-size:9px;font-style:italic;color:#444;margin-top:2px;font-family:'DejaVu Sans',Arial,sans-serif"><?= htmlspecialchars(pdf_num_to_words_inr($calcGrand)) ?></div>
      </td></tr>
      <?php if ($payments && in_array($inv['status'], ['Paid', 'Partial'], true)):
          $pl = pdf_pay_lines($payments, $calcGrand);
          $balDue = ($inv['status'] === 'Paid') ? 0.0 : $pl['balance'];
      ?>
      <?php if ($pl['settle'] > 0.004): ?>
      <tr><td></td><td>
        <table width="100%"><tr class="flh-tot-row"><td style="color:#92400E">Less: Settlement discount</td><td class="r" style="color:#92400E">− <?= pdf_fmt_money($pl['settle'], $sym) ?></td></tr></table>
      </td></tr>
      <?php endif; ?>
      <tr><td></td><td>
        <table width="100%"><tr class="flh-tot-row"><td>Amount received</td><td class="r">− <?= pdf_fmt_money($pl['cash'], $sym) ?></td></tr></table>
      </td></tr>
      <tr><td></td><td style="padding-top:4px;border-top:0.5px solid #999">
        <table width="100%"><tr class="flh-tot-row" style="font-weight:bold"><td style="font-weight:bold;color:<?= $balDue > 0.004 ? '#92400E' : '#166534' ?>">Balance due</td><td class="r" style="font-weight:bold;color:<?= $balDue > 0.004 ? '#92400E' : '#166534' ?>"><?= pdf_fmt_money($balDue, $sym) ?></td></tr></table>
      </td></tr>
      <?php endif; ?>
    </table>

    <!-- PAYMENT RECORD -->
    <?php if ($payments && in_array($inv['status'], ['Paid', 'Partial'])): ?>
    <div style="margin-top:16px;padding-top:12px;border-top:1px solid #ccc">
      <div class="flh-pmt-title"><?= $inv['status'] === 'Paid' ? 'Payment Record' : 'Partial Payment Record' ?></div>
      <table class="flh-pmt-table">
        <thead><tr><th>Date</th><th>Mode</th><th>Ref / Txn ID</th><th class="r">Amount</th></tr></thead>
        <tbody>
        <?php foreach ($payments as $pmt): ?>
        <tr>
          <td><?= pdf_fmt_date($pmt['payment_date'] ?? '') ?></td>
          <td><?= htmlspecialchars($pmt['method'] ?? '—') ?></td>
          <td style="font-family:'DejaVu Sans Mono',monospace"><?= htmlspecialchars($pmt['transaction_id'] ?? '—') ?></td>
          <td class="r" style="font-weight:bold;font-family:'DejaVu Sans Mono',monospace"><?= pdf_fmt_money((float)$pmt['amount'], $sym) ?><?php if ((float)$pmt['settlement_discount'] > 0): ?><div style="font-size:8px;font-weight:normal;color:#6B7280;font-family:'DejaVu Sans',Arial,sans-serif">+ Settlement discount <?= pdf_fmt_money((float)$pmt['settlement_discount'], $sym) ?></div><?php endif; ?></td>
        </tr>
        <?php endforeach; ?>
        </tbody>
      </table>
      <?php if ($inv['status'] === 'Partial'): ?>
      <div style="margin-top:6px;font-size:10px;font-family:'DejaVu Sans',Arial,sans-serif;color:#92400E">
        Balance outstanding: <strong><?= pdf_fmt_money($remaining, $sym) ?></strong>
      </div>
      <?php endif; ?>
    </div>
    <?php endif; ?>
  </div>

  <!-- BANK / UPI / NOTES / TERMS / SIGNATURE -->
  <table class="flh-section" width="100%">
    <tr>
      <td style="width:60%;vertical-align:top;padding-right:24px">
        <?php if (!empty($inv['bank_details']) || $companyUpi): ?>
        <table width="100%" cellpadding="0" cellspacing="0" style="border:0.5px solid #ccc;margin-bottom:12px">
          <tr>
            <?php if (!empty($inv['bank_details'])): ?>
            <td style="vertical-align:top;padding:10px 12px;<?= $companyUpi ? 'width:60%;border-right:0.5px solid #ccc' : '' ?>">
              <div style="font-size:8px;font-weight:bold;text-transform:uppercase;letter-spacing:1px;color:#888;font-family:'DejaVu Sans',Arial,sans-serif">Bank Details</div>
              <table width="100%" cellpadding="0" cellspacing="0"><tr><td height="10" style="height:10px;font-size:1px;line-height:1px">&nbsp;</td></tr></table>
              <div style="font-family:'DejaVu Sans',Arial,sans-serif"><?= pdf_bank_html($inv['bank_details'], '#888', '#333', 9.5, 5) ?></div>
            </td>
            <?php endif; ?>
            <?php if ($companyUpi): ?>
            <td style="vertical-align:top;padding:10px 12px;text-align:center;<?= !empty($inv['bank_details']) ? 'width:40%' : '' ?>">
              <div style="font-size:8px;font-weight:bold;text-transform:uppercase;letter-spacing:1px;color:#888;font-family:'DejaVu Sans',Arial,sans-serif">Pay via UPI</div>
              <table width="100%" cellpadding="0" cellspacing="0"><tr><td height="8" style="height:8px;font-size:1px;line-height:1px">&nbsp;</td></tr></table>
              <?php if ($qrCode): ?><img src="<?= htmlspecialchars($qrCode) ?>" style="width:84px;height:84px;border:0.5px solid #ccc;display:block;margin:0 auto 5px" alt="UPI QR"><?php endif; ?>
              <?php if ($qrCode): ?><div style="font-size:8px;color:#888;margin-bottom:3px;font-family:'DejaVu Sans',Arial,sans-serif">Scan with any UPI app</div><?php endif; ?>
              <div style="font-size:9px;font-weight:bold;color:#1a1a1a;font-family:'DejaVu Sans Mono',monospace"><?= htmlspecialchars($companyUpi) ?></div>
            </td>
            <?php endif; ?>
          </tr>
        </table>
        <?php endif; ?>
        <?php if (!empty($liveNotes)): ?>
        <div class="flh-notes-lbl">Notes</div>
        <div><?= pdf_lines_html($liveNotes, 10, '#444444', 6) ?></div>
        <?php endif; ?>
        <?php if (!empty($liveTnc)): ?>
        <table width="100%" cellpadding="0" cellspacing="0"><tr><td height="16" style="height:16px;font-size:1px;line-height:1px">&nbsp;</td></tr></table>
        <div class="flh-notes-lbl">Terms &amp; Conditions</div>
        <div><?= pdf_lines_html($liveTnc, 9.5, '#777777', 1) ?></div>
        <?php endif; ?>
      </td>
      <td style="width:40%;vertical-align:bottom">
        <?php if ($companySign): ?>
        <div class="flh-sig-block">
          <img src="<?= htmlspecialchars($companySign) ?>" style="max-height:42px;max-width:140px;display:block;margin-left:auto;margin-bottom:4px" alt="Signature">
          <div class="flh-sig-label">Authorised Signatory · <?= htmlspecialchars($companyName) ?></div>
        </div>
        <?php else: ?>
        <div class="flh-sig-block">
          <div class="flh-sig-line"></div>
          <div class="flh-sig-label">Authorised Signatory · <?= htmlspecialchars($companyName) ?></div>
        </div>
        <?php endif; ?>
      </td>
    </tr>
  </table>

  <!-- FOOTER -->
  <div class="flh-footer-rule">
    <div style="font-size:9px;color:#999;font-family:'DejaVu Sans',Arial,sans-serif">
      This is a computer-generated <?= $isEstimate ? 'estimate' : 'invoice' ?> and is valid without a physical signature. ·
      Generated by <strong><?= htmlspecialchars($companyName) ?></strong> · OPTMS Invoice Manager · <?= date('d M Y') ?>
    </div>
  </div>
  <div class="flh-footer-bar"></div>

</div>
<?php else: ?>

<!-- Header: accent strip + full Slate Dark panel -->
<div class="hdr-accent"></div>
<table class="hdr-wrap" cellpadding="0" cellspacing="0">
  <tr>
    <td class="hdr-cell">
      <table cellpadding="0" cellspacing="0">
        <tr>
          <td class="hdr-logo-cell">
            <?php if ($companyLogo): ?>
              <img src="<?= htmlspecialchars($companyLogo) ?>" class="hdr-logo-img" alt="Logo">
            <?php else: ?>
              <div class="hdr-logo-mono"><?= htmlspecialchars(strtoupper(substr($companyName, 0, 2))) ?></div>
            <?php endif; ?>
          </td>
          <td style="vertical-align:top">
            <div class="hdr-co-name" style="<?= $companyTagline ? '' : 'margin-bottom:11px' ?>"><?= htmlspecialchars($companyName) ?></div>
            <?php if ($companyTagline): ?><div class="hdr-co-tagline"><?= htmlspecialchars($companyTagline) ?></div><?php endif; ?>
            <?php if ($companyPhone): ?><div class="hdr-contact-line"><?= htmlspecialchars($companyPhone) ?></div><?php endif; ?>
            <?php if ($companyEmail): ?><div class="hdr-contact-line"><?= htmlspecialchars($companyEmail) ?></div><?php endif; ?>
            <?php if ($companyGST): ?><div class="hdr-contact-line">GSTIN: <?= htmlspecialchars($companyGST) ?></div><?php endif; ?>
            <?php if ($companyWebsite): ?><div class="hdr-contact-line"><?= htmlspecialchars($companyWebsite) ?></div><?php endif; ?>
            <?php if ($companyAddress): ?><div class="hdr-contact-line"><?= htmlspecialchars(str_replace("\n", ', ', $companyAddress)) ?></div><?php endif; ?>
          </td>
        </tr>
      </table>
    </td>
    <td class="hdr-cell" style="text-align:right;white-space:nowrap">
      <table align="right" cellpadding="0" cellspacing="0" style="margin-bottom:10px"><tr>
        <td style="border:1px solid #64748B;color:#334155;font-size:9px;font-weight:bold;letter-spacing:.7px;padding:5px 11px"><?= $isEstimate ? 'ESTIMATE' : 'TAX INVOICE' ?></td>
        <td width="6"></td>
        <td style="background-color:<?= $stBg ?>;color:<?= $stFg ?>;font-size:9px;font-weight:bold;letter-spacing:.7px;padding:5px 11px"><?= $stLabel ?></td>
      </tr></table>
      <div style="clear:both"></div>
      <div class="hdr-inv-num" style="margin-bottom:15px"><?= htmlspecialchars($inv['invoice_number']) ?></div>
      <div class="hdr-date-lbl">Issue Date</div>
      <div class="hdr-date-val"><?= pdf_fmt_date($inv['issue_date']) ?></div>
      <?php if ($inv['status'] === 'Paid'): ?>
      <div class="hdr-date-lbl">Paid On</div>
      <div class="hdr-date-val" style="color:#15803D"><?= $lastPaymentDate ?: '—' ?></div>
      <?php else: ?>
      <div class="hdr-date-lbl"><?= $isEstimate ? 'Valid Until' : 'Due Date' ?></div>
      <div class="hdr-date-val hdr-date-val-due"><?= pdf_fmt_date($inv['due_date']) ?></div>
      <?php endif; ?>
    </td>
  </tr>
</table>

<?php if ($isEstimate): ?>
<div class="estimate-banner">
  <strong>This is an Estimate / Quotation — not a final invoice.</strong>
  Valid until: <strong><?= pdf_fmt_date($inv['due_date']) ?></strong>
</div>
<?php endif; ?>

<!-- Billed To / Issued By — two separate colour-coded cards with a clear gap and inner margins -->
<table width="100%" cellpadding="0" cellspacing="0" style="margin-bottom:12px">
  <tr>
    <td width="49%" valign="top" bgcolor="#EEF2FF" style="background-color:#EEF2FF;border:1px solid #C7D2FE;border-left:4px solid #4F46E5;padding:12px 16px 12px 16px">
      <div style="font-size:8.5px;font-weight:bold;letter-spacing:1.3px;color:#4F46E5;text-transform:uppercase;margin-bottom:6px">Billed To</div>
      <div style="font-size:13.5px;font-weight:bold;color:#1E1B4B;margin-bottom:4px"><?= htmlspecialchars($client['name'] ?? '—') ?></div>
      <?php if (!empty($client['email'])): ?><div style="font-size:10px;color:#4B5563;margin-top:2px"><?= pdf_picon('mail') ?> <?= htmlspecialchars($client['email']) ?></div><?php endif; ?>
      <?php if (!empty($client['phone'])): ?><div style="font-size:10px;color:#4B5563;margin-top:2px"><?= pdf_picon('phone') ?> <?= htmlspecialchars($client['phone']) ?></div><?php endif; ?>
      <?php if (!empty($client['address'])): ?><div style="font-size:10px;color:#4B5563;margin-top:2px;line-height:1.45"><?= nl2br(htmlspecialchars($client['address'])) ?></div><?php endif; ?>
      <?php if (!empty($client['gst_number'])): ?><div style="font-size:10px;color:#4B5563;margin-top:2px">GSTIN: <?= htmlspecialchars($client['gst_number']) ?></div><?php endif; ?>
    </td>
    <td width="2%">&nbsp;</td>
    <td width="49%" valign="top" bgcolor="#ECFDF5" style="background-color:#ECFDF5;border:1px solid #A7F3D0;border-left:4px solid #0D9488;padding:12px 16px 12px 16px">
      <div style="font-size:8.5px;font-weight:bold;letter-spacing:1.3px;color:#0F766E;text-transform:uppercase;margin-bottom:6px">Issued By</div>
      <div style="font-size:13.5px;font-weight:bold;color:#064E3B;margin-bottom:4px"><?= htmlspecialchars($companyName) ?></div>
      <?php if ($companyEmail): ?><div style="font-size:10px;color:#4B5563;margin-top:2px"><?= pdf_picon('mail') ?> <?= htmlspecialchars($companyEmail) ?></div><?php endif; ?>
      <?php if ($companyPhone): ?><div style="font-size:10px;color:#4B5563;margin-top:2px"><?= pdf_picon('phone') ?> <?= htmlspecialchars($companyPhone) ?></div><?php endif; ?>
      <?php if ($companyAddress): ?><div style="font-size:10px;color:#4B5563;margin-top:2px;line-height:1.45"><?= nl2br(htmlspecialchars($companyAddress)) ?></div><?php endif; ?>
      <?php if ($companyGST): ?><div style="font-size:10px;color:#4B5563;margin-top:2px">GSTIN: <?= htmlspecialchars($companyGST) ?></div><?php endif; ?>
    </td>
  </tr>
</table>

<!-- Line Items -->
<?php if ($items): ?>
<div class="card" style="padding:0">
  <table class="items-table" width="100%">
    <thead>
      <tr>
        <th style="width:20px">#</th>
        <th>Description</th>
        <th style="width:60px">HSN/SAC</th>
        <th class="r" style="width:50px">Qty</th>
        <th class="r" style="width:80px">Rate</th>
        <th class="r" style="width:80px">Amount</th>
        <th class="r" style="width:75px">Discount</th>
        <th class="r" style="width:70px">GST</th>
        <th class="r" style="width:85px">Total</th>
      </tr>
    </thead>
    <tbody>
    <?php foreach ($items as $idx => $item):
        $q   = (float)$item['qty'];
        $r   = (float)$item['rate'];
        $g   = (float)$item['gst'];
        $lineAmt = $q * $r;
        $iDisc = ($discMode==='item' && $hasIDisc) ? (float)($item['item_discount'] ?? 0) : 0;
        $iDiscType = $hasIDiscType ? ($item['item_discount_type'] ?? 'pct') : 'pct';
        $iDiscAmt = ($discMode==='item') ? (($iDiscType==='fixed') ? min($iDisc,$lineAmt) : $lineAmt*$iDisc/100) : 0;
        $amt = $lineAmt - $iDiscAmt;
        $gstAmtLine = $amt * $g / 100;
        $tot = $amt + $gstAmtLine;
        $itemHsn  = $hasHsn   ? ($item['hsn'] ?: '')          : '';
        $cycleSubtitle = pdf_format_service_subtitle($item);
          $warrantyLine = pdf_warranty_line($item, $inv['issue_date'] ?? '');
    ?>
    <tr>
      <td style="color:#9CA3AF"><?= $idx + 1 ?></td>
      <td>
        <div class="item-name"><?= htmlspecialchars($item['description']) ?></div>
        <?php if ($cycleSubtitle): ?><div style="font-size:9px;color:#9CA3AF;font-style:italic;margin-top:2px"><?= $cycleSubtitle ?></div><?php endif; ?>
        <?php if ($warrantyLine): ?><div style="font-size:9px;color:#2E7D32;margin-top:2px"><?= $warrantyLine ?></div><?php endif; ?>
      </td>
      <td style="font-size:10px;color:#555;font-family:'DejaVu Sans Mono',monospace"><?= htmlspecialchars($itemHsn ?: '—') ?></td>
      <td class="r mono"><?= number_format($q, 2) ?></td>
      <td class="r mono"><?= pdf_fmt_money($r, '') ?></td>
      <td class="r mono"><?= pdf_fmt_money($lineAmt, '') ?></td>
      <td class="r mono" style="font-size:9.5px"><?php if ($iDiscAmt > 0): $discPctEff = $lineAmt > 0 ? ($iDiscAmt / $lineAmt * 100) : 0; $discPctLbl = $discPctEff == (int)$discPctEff ? (string)(int)$discPctEff : number_format($discPctEff, 1); ?><div style="color:#DC2626"><?= pdf_fmt_money($iDiscAmt, '') ?></div><div style="font-size:8px;color:#DC2626;opacity:.75"><?= $discPctLbl ?>%</div><?php else: ?><span style="color:#CBD5E1">&mdash;</span><?php endif; ?></td>
      <td class="r mono" style="font-size:9.5px"><?php if ($g > 0): $gLabel = $g == (int)$g ? (string)(int)$g : rtrim(rtrim(number_format($g, 2), '0'), '.'); ?><div style="color:#166534"><?= pdf_fmt_money($gstAmtLine, '') ?></div><div style="font-size:8px;color:#166534;opacity:.75"><?= $gLabel ?>%</div><?php else: ?><span style="font-style:italic;color:#9CA3AF">Exempt</span><?php endif; ?></td>
      <td class="r mono" style="font-weight:bold;color:#1D4ED8"><?= pdf_fmt_money($tot, $sym) ?></td>
    </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
</div>
<?php endif; ?>

<!-- Payment History -->
<?php if ($payments): ?>
<div class="card">
  <div class="card-head">Payment History</div>
  <div class="card-body">
    <?php foreach ($payments as $pmt):
        $pAmt  = (float)$pmt['amount'];
        $pDisc = (float)$pmt['settlement_discount'];
    ?>
    <table width="100%" style="margin-bottom:6px">
      <tr>
        <td>
          <div class="pmt-method"><?= htmlspecialchars($pmt['method'] ?? 'Payment') ?></div>
          <div class="pmt-date"><?= pdf_fmt_date($pmt['payment_date'] ?? '') ?></div>
          <?php if (!empty($pmt['transaction_id'])): ?><div class="pmt-txn">Ref: <?= htmlspecialchars($pmt['transaction_id']) ?></div><?php endif; ?>
        </td>
        <td style="text-align:right">
          <div class="pmt-amt"><?= pdf_fmt_money($pAmt, $sym) ?></div>
          <?php if ($pDisc > 0): ?><div style="font-size:9px;color:#B45309;margin-top:2px">Less: Settlement discount &minus; <?= pdf_fmt_money($pDisc, $sym) ?></div><?php endif; ?>
        </td>
      </tr>
    </table>
    <?php endforeach; ?>
  </div>
</div>
<?php endif; ?>

<!-- TAX SUMMARY + BANK/UPI/NOTES/TNC (left) paired with TOTALS (right, full row height) -->
<?php if ($items || !empty($inv['bank_details']) || !empty($liveNotes) || !empty($liveTnc)): ?>
<div class="card" style="padding:0">
  <table width="100%" cellpadding="0" cellspacing="0" style="table-layout:fixed">
    <tr>
      <!-- LEFT: Tax Summary, then Bank Details+UPI, Notes, T&C -->
      <td rowspan="2" style="vertical-align:top;width:64%;padding:14px">
        <?php if ($items): ?>
          <?= pdf_tax_summary_html($items, $discFactor, $sym, false, $discMode === 'item') ?>
        <?php endif; ?>

        <?php if (!empty($inv['bank_details']) || $companyUpi): ?>
        <table width="100%" cellpadding="14" cellspacing="0" bgcolor="#FFFBEB" style="background-color:#FFFBEB;border:1px solid #FDE68A;margin-top:<?= $items ? '12px' : '0' ?>"><tr><td>
          <table width="100%" cellpadding="0" cellspacing="0">
            <tr>
              <?php if (!empty($inv['bank_details'])): ?>
              <td style="vertical-align:top;<?= $companyUpi ? 'width:60%;padding-right:14px' : '' ?>">
                <div style="font-size:8px;font-weight:bold;text-transform:uppercase;letter-spacing:1.2px;color:#92400E">Bank Details</div>
                <table width="100%" cellpadding="0" cellspacing="0"><tr><td height="12" style="height:12px;font-size:1px;line-height:1px">&nbsp;</td></tr></table>
                <?= pdf_bank_html($inv['bank_details'], '#B45309', '#78350F', 10, 6) ?>
              </td>
              <?php endif; ?>
              <?php if ($companyUpi): ?>
              <td style="vertical-align:top;<?= !empty($inv['bank_details']) ? 'width:40%;border-left:1px solid #FDE68A;padding-left:14px' : '' ?>;text-align:center">
                <div style="font-size:8px;font-weight:bold;text-transform:uppercase;letter-spacing:1.2px;color:#92400E">Pay via UPI</div>
                <table width="100%" cellpadding="0" cellspacing="0"><tr><td height="8" style="height:8px;font-size:1px;line-height:1px">&nbsp;</td></tr></table>
                <?php if ($qrCode): ?><img src="<?= htmlspecialchars($qrCode) ?>" style="width:84px;height:84px;border:1px solid #FDE68A;display:block;margin:0 auto 5px" alt="UPI QR"><?php endif; ?>
                <?php if ($qrCode): ?><div style="font-size:8px;color:#92400E;margin-bottom:3px">Scan with any UPI app</div><?php endif; ?>
                <div style="font-size:9px;font-weight:bold;color:#78350F;font-family:'DejaVu Sans Mono',monospace"><?= htmlspecialchars($companyUpi) ?></div>
              </td>
              <?php endif; ?>
            </tr>
          </table>
        </td></tr></table>
        <?php endif; ?>

        <?php if (!empty($liveNotes)): ?>
        <table width="100%" cellpadding="9" cellspacing="0" bgcolor="#F8FAFC" style="margin-top:18px;background-color:#F8FAFC;border:1px solid #E5E7EB;border-left:3px solid #4F46E5"><tr><td style="padding:12px 12px 8px 12px">
          <div style="font-size:8px;font-weight:bold;letter-spacing:1.2px;color:#4F46E5;margin-bottom:8px">NOTES</div>
          <?= pdf_lines_html($liveNotes, 10, '#374151', 6) ?>
        </td></tr></table>
        <?php endif; ?>

        <?php if (!empty($liveTnc)): ?>
        <table width="100%" cellpadding="0" cellspacing="0"><tr><td height="18" style="height:18px;font-size:1px;line-height:1px">&nbsp;</td></tr></table>
        <div>
          <div style="font-size:8px;font-weight:bold;letter-spacing:1.2px;color:#6B7280;border-bottom:1px solid #E5E7EB;padding-bottom:5px;margin-bottom:8px">TERMS &amp; CONDITIONS</div>
          <?= pdf_lines_html($liveTnc, 9, '#6B7280', 1) ?>
        </div>
        <?php endif; ?>
      </td>

      <!-- RIGHT: Totals, full row height (table cells stretch to match the taller sibling) -->
      <td style="vertical-align:top;width:36%;background:#EEF2FF;padding:0">
        <?php if ($items): ?>
        <table width="100%" style="border-collapse:collapse">
          <tr class="tfoot-row">
            <td class="tfoot-lbl" style="padding:10px 14px 4px">Subtotal</td>
            <td class="tfoot-val r" style="padding:10px 14px 4px;text-align:right"><?= pdf_fmt_money($calcSubtotal, $sym) ?></td>
          </tr>
          <?php if ($discountAmt > 0): ?>
          <tr class="tfoot-row">
            <td class="tfoot-lbl" style="padding:4px 14px"><?php if ($discMode === 'item'): ?>Total Discount<?php else: ?>Discount<?= $discountPct > 0 ? ' (' . pdf_pct_label($calcSubtotal > 0 ? $discountAmt / $calcSubtotal * 100 : $discountPct) . '%)' : '' ?><?php endif; ?></td>
            <td class="tfoot-val r disc-val" style="padding:4px 14px;text-align:right">- <?= pdf_fmt_money($discountAmt, $sym) ?></td>
          </tr>
          <tr class="tfoot-row">
            <td class="tfoot-lbl" style="padding:4px 14px">Taxable Amount</td>
            <td class="tfoot-val r" style="padding:4px 14px;text-align:right"><?= pdf_fmt_money($calcSubtotal - $discountAmt, $sym) ?></td>
          </tr>
          <?php endif; ?>
          <tr class="tfoot-row">
            <td class="tfoot-lbl" style="padding:4px 14px 10px">Total GST<br><span style="font-size:8px;color:#9CA3AF;font-weight:normal">CGST <?= pdf_fmt_money($calcGstFinal/2, $sym) ?> + SGST <?= pdf_fmt_money($calcGstFinal/2, $sym) ?></span></td>
            <td class="tfoot-val r" style="padding:4px 14px 10px;text-align:right"><?= pdf_fmt_money($calcGstFinal, $sym) ?></td>
          </tr>
          <tr class="tfoot-grand">
            <td class="tfoot-lbl" style="padding:10px 14px">Grand Total</td>
            <td class="tfoot-val r" style="padding:10px 14px;text-align:right"><?= pdf_fmt_money($calcGrand, $sym) ?></td>
          </tr>
          <tr>
            <td colspan="2" style="padding:9px 14px;border-bottom:1px solid #DDE1FA">
              <div style="font-size:7.5px;font-weight:bold;text-transform:uppercase;letter-spacing:1px;color:#4338CA;opacity:.8;margin-bottom:2px">Amount in Words</div>
              <div style="font-size:9.5px;font-style:italic;color:#312E81;line-height:1.4"><?= htmlspecialchars(pdf_num_to_words_inr($calcGrand)) ?></div>
            </td>
          </tr>
          <?php if ($payments && in_array($inv['status'], ['Paid', 'Partial'], true)):
              $pl = pdf_pay_lines($payments, $calcGrand);
              $balDue = ($inv['status'] === 'Paid') ? 0.0 : $pl['balance'];
          ?>
          <?php if ($pl['settle'] > 0.004): ?>
          <tr class="tfoot-row">
            <td class="tfoot-lbl" style="padding:8px 14px 3px;color:#B45309">Less: Settlement discount</td>
            <td class="tfoot-val r" style="padding:8px 14px 3px;text-align:right;color:#B45309">- <?= pdf_fmt_money($pl['settle'], $sym) ?></td>
          </tr>
          <?php endif; ?>
          <tr class="tfoot-row">
            <td class="tfoot-lbl" style="padding:<?= $pl['settle'] > 0.004 ? '3px' : '8px' ?> 14px 3px;color:#166534">Amount received</td>
            <td class="tfoot-val r" style="padding:<?= $pl['settle'] > 0.004 ? '3px' : '8px' ?> 14px 3px;text-align:right;color:#166534">- <?= pdf_fmt_money($pl['cash'], $sym) ?></td>
          </tr>
          <tr>
            <td style="padding:6px 14px 10px;border-top:1px solid #C7D2FE;font-weight:bold;font-size:10px;color:<?= $balDue > 0.004 ? '#B45309' : '#166534' ?>">Balance due</td>
            <td style="padding:6px 14px 10px;border-top:1px solid #C7D2FE;text-align:right;font-weight:bold;font-size:11px;color:<?= $balDue > 0.004 ? '#B45309' : '#166534' ?>"><?= pdf_fmt_money($balDue, $sym) ?></td>
          </tr>
          <?php endif; ?>
        </table>
        <?php endif; ?>

      </td>
    </tr>
    <tr>
      <!-- Signature: bottom-right corner of the totals panel -->
      <td style="vertical-align:bottom;text-align:right;width:36%;background:#EEF2FF;padding:24px 14px 14px 14px">
        <?php if ($companySign): ?>
          <img src="<?= htmlspecialchars($companySign) ?>" style="max-height:44px;max-width:150px;display:block;margin:0 0 4px auto" alt="Signature">
        <?php else: ?>
          <table align="right" cellpadding="0" cellspacing="0"><tr><td style="width:140px;height:30px;border-bottom:1px solid #C7D2FE;font-size:1px">&nbsp;</td></tr></table>
          <div style="clear:both;height:5px;font-size:1px">&nbsp;</div>
        <?php endif; ?>
        <div style="font-size:8.5px;color:#9CA3AF;font-weight:bold;text-transform:uppercase;letter-spacing:.5px;text-align:right">Authorised Signatory</div>
        <div style="font-size:8px;color:#9CA3AF;margin-top:1px;text-align:right"><?= htmlspecialchars($companyName) ?></div>
      </td>
    </tr>
  </table>
</div>
<?php endif; ?>

<!-- Footer -->
<table width="100%" style="background:#1E293B;margin-top:8px" cellpadding="0" cellspacing="0">
  <tr>
    <td style="padding:10px 16px;font-size:9px;color:#fff;font-weight:bold">
      <?= htmlspecialchars($companyName) ?><?= $companyGST ? ' &middot; GSTIN: ' . htmlspecialchars($companyGST) : '' ?><?= $companyWebsite ? ' &middot; ' . htmlspecialchars($companyWebsite) : '' ?>
    </td>
    <td style="padding:10px 16px;font-size:8.5px;color:#94A3B8;text-align:right">
      Computer-generated <?= $isEstimate ? 'estimate' : 'invoice' ?> &middot; No physical signature required
    </td>
  </tr>
</table>

<?php endif; ?>

</body>
</html>
<?php
// Capture the HTML, then flush ALL output buffers before sending PDF binary
$html = ob_get_clean();
while (ob_get_level() > 0) {
    ob_end_clean();
}

// ── Generate PDF with mPDF ─────────────────────────────────────
try {
    $mpdf = new \Mpdf\Mpdf([
        'mode'          => 'utf-8',
        'format'        => 'A4',
        'tempDir'       => '/tmp',
        'margin_left'   => 12,
        'margin_right'  => 12,
        'margin_top'    => 12,
        'margin_bottom' => 16,
        'margin_header' => 0,
        'margin_footer' => 0,
        'default_font'  => 'dejavusans',
    ]);

    // Faint diagonal watermark showing the document status on every invoice / estimate.
    $_wm = ['paid' => 'PAID', 'partial' => 'PARTIAL', 'pending' => 'PENDING', 'overdue' => 'OVERDUE',
            'draft' => 'DRAFT', 'estimate' => 'ESTIMATE', 'cancelled' => 'CANCELLED', 'canceled' => 'CANCELLED'];
    $_wmText = $_wm[strtolower(trim((string)($inv['status'] ?? '')))] ?? '';
    if ($_wmText !== '') {
        $mpdf->SetWatermarkText($_wmText, in_array($_wmText, ['CANCELLED', 'DRAFT'], true) ? 0.09 : 0.06);
        $mpdf->showWatermarkText = true;
        $mpdf->watermark_font = 'dejavusans';
    }
    $mpdf->SetTitle(($isEstimate ? 'Estimate' : 'Invoice') . ' ' . $inv['invoice_number']);
    $mpdf->SetAuthor($companyName);
    $mpdf->SetCreator('OPTMS Invoice Manager');
    $mpdf->autoScriptToLang         = true;
    $mpdf->autoLangToFont           = true;
    $mpdf->allow_charset_conversion = false;

    if (!empty($_GET['bw'])) $html = pdf_bw_html($html);
    $mpdf->WriteHTML($html);

    $filename = ($isEstimate ? 'Estimate' : 'Invoice') . '-' . preg_replace('/[^A-Za-z0-9\-_]/', '-', $inv['invoice_number']) . (!empty($_GET['bw']) ? '-BW' : '') . '.pdf';
    $dest     = $inline ? 'I' : 'D'; // I = inline browser view, D = force download

    $mpdf->Output($filename, $dest);

} catch (\Throwable $e) {
    error_log('pdf.php mPDF error: ' . $e->getMessage());
    http_response_code(500);
    header('Content-Type: application/json');
    echo json_encode(['error' => 'PDF generation failed: ' . $e->getMessage()]);
}