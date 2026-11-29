<?php
require_once dirname(__DIR__) . '/config.php';
require_once dirname(__DIR__) . '/includes/db.php';
require_once dirname(__DIR__) . '/includes/orders.php';

ini_set('session.cookie_httponly', '1');
ini_set('session.cookie_samesite', 'Strict');
session_start();
encSessionRestore();

header('Content-Type: application/json; charset=utf-8');

function jsonOk($data = null): void
{
    echo json_encode(['success' => true, 'data' => $data]);
    exit;
}

function jsonErr(string $msg, int $code = 400): void
{
    http_response_code($code);
    echo json_encode(['success' => false, 'error' => $msg]);
    exit;
}

set_exception_handler(function (Throwable $e): void {
    error_log('Admin API: ' . $e->getMessage());
    jsonErr('Serverfehler: ' . $e->getMessage(), 500);
});

// Auth
$userId = (int)($_SESSION['user_id'] ?? 0);
if (!$userId) {
    jsonErr('Nicht angemeldet.', 401);
}

$stmt = db()->prepare('SELECT role FROM tm_users WHERE id = ? LIMIT 1');
$stmt->execute([$userId]);
$role = $stmt->fetchColumn();

if ($role !== 'admin') {
    jsonErr('Kein Zugriff.', 403);
}

// CSRF
$token = $_SERVER['HTTP_X_CSRF_TOKEN'] ?? '';
if (empty($_SESSION['csrf_token']) || !hash_equals($_SESSION['csrf_token'], $token)) {
    jsonErr('Ungültiger Sicherheitstoken.', 403);
}

function minutesToHours(int $min): float {
    // Exakte Stunden, keine Rundung
    return $min / 60.0;
}

/** Normalisiert eine Bookmark-URL (nur http(s); fehlt das Schema, https:// voran). */
function bmNormalizeUrl(string $url): string {
    $url = trim($url);
    if ($url === '') jsonErr('Bitte eine URL angeben.');
    if (!preg_match('~^https?://~i', $url)) {
        if (preg_match('~^[a-z][a-z0-9+.\-]*:~i', $url)) jsonErr('Nur http(s)-Links sind erlaubt.');
        $url = 'https://' . ltrim($url, '/');
    }
    if (mb_strlen($url) > 2000) jsonErr('Die URL ist zu lang.');
    return $url;
}

/**
 * SQL-Dump aller Systemtabellen – ausgelagert in includes/db_backup.php,
 * damit dasselbe Format auch das Vor-Update-Backup nutzen kann.
 */
require_once dirname(__DIR__) . '/includes/db_backup.php';
require_once dirname(__DIR__) . '/includes/backup_files.php';

/**
 * Zerlegt einen SQL-Dump in einzelne Statements.
 * Beachtet einfache/doppelte Anführungszeichen, Backslash-Escapes,
 * doppelte Quotes ('') sowie Zeilen- und Blockkommentare, damit
 * Semikolons innerhalb von Werten nicht fälschlich trennen.
 *
 * @return string[]
 */
function splitSqlStatements(string $sql): array {
    $statements = [];
    $buf = '';
    $len = strlen($sql);
    $inString = false;      // aktuell in einem String?
    $quote = '';            // ' oder "
    $i = 0;

    while ($i < $len) {
        $ch = $sql[$i];

        if ($inString) {
            $buf .= $ch;
            if ($ch === '\\') {                 // Backslash-Escape: nächstes Zeichen roh übernehmen
                if ($i + 1 < $len) { $buf .= $sql[$i + 1]; $i += 2; continue; }
            } elseif ($ch === $quote) {
                if ($i + 1 < $len && $sql[$i + 1] === $quote) { // verdoppeltes Quote
                    $buf .= $sql[$i + 1]; $i += 2; continue;
                }
                $inString = false;
            }
            $i++;
            continue;
        }

        // Zeilenkommentar --...  oder #...
        if (($ch === '-' && $i + 1 < $len && $sql[$i + 1] === '-') || $ch === '#') {
            $nl = strpos($sql, "\n", $i);
            if ($nl === false) { break; }
            $i = $nl + 1;
            continue;
        }
        // Blockkommentar /* ... */
        if ($ch === '/' && $i + 1 < $len && $sql[$i + 1] === '*') {
            $end = strpos($sql, '*/', $i + 2);
            if ($end === false) { break; }
            $i = $end + 2;
            continue;
        }

        if ($ch === '\'' || $ch === '"') {
            $inString = true;
            $quote = $ch;
            $buf .= $ch;
            $i++;
            continue;
        }

        if ($ch === ';') {
            $stmt = trim($buf);
            if ($stmt !== '') { $statements[] = $stmt; }
            $buf = '';
            $i++;
            continue;
        }

        $buf .= $ch;
        $i++;
    }

    $stmt = trim($buf);
    if ($stmt !== '') { $statements[] = $stmt; }

    return $statements;
}

function recalcInvoiceTotals(int $invoiceId): array {
    $pdo = db();
    $inv = $pdo->prepare(
        'SELECT i.invoice_mode, i.hourly_rate AS stored_rate, i.tax_rate AS stored_tax,
                i.total_minutes, i.amount_net, i.amount_gross,
                c.hourly_rate AS cust_rate
         FROM tm_invoices i
         LEFT JOIN tm_customers c ON c.id = i.customer_id
         WHERE i.id = ? LIMIT 1'
    );
    $inv->execute([$invoiceId]);
    $invRow = $inv->fetch(PDO::FETCH_ASSOC);
    if (!$invRow) { return []; }

    $rate    = $invRow['stored_rate'] !== null
        ? (float)$invRow['stored_rate']
        : (float)($invRow['cust_rate'] ?: cfg('invoice_hourly_rate', '85.00'));
    $taxRate = $invRow['stored_tax'] !== null
        ? (int)$invRow['stored_tax']
        : (int)cfg('invoice_tax_rate', '19');

    // Text-Modus: Rechnungs-Stammdaten sind Master – NICHT aus Posten neu
    // berechnen oder überschreiben, sondern die gespeicherten Werte liefern.
    if (($invRow['invoice_mode'] ?? 'entries') === 'text') {
        $minutes = (int)$invRow['total_minutes'];
        return [
            'total_minutes'   => $minutes,
            'total_rounded_h' => round($minutes / 60, 2),
            'amount_net'      => (float)$invRow['amount_net'],
            'amount_gross'    => (float)$invRow['amount_gross'],
            'tax_rate'        => $taxRate,
            'rate'            => $rate,
        ];
    }

    $rows  = $pdo->prepare('SELECT duration_minutes FROM tm_invoice_items WHERE invoice_id = ? AND visible = 1');
    $rows->execute([$invoiceId]);

    $amountNet = 0.0; $totalRoundedH = 0.0;
    foreach ($rows->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $h = minutesToHours((int)$r['duration_minutes']);
        $amountNet     += $h * $rate;
        $totalRoundedH += $h;
    }
    $amountNet     = round($amountNet, 2);
    $amountGross   = round($amountNet * (1 + $taxRate / 100), 2);
    $billedMinutes = (int)round($totalRoundedH * 60);

    $pdo->prepare(
        'UPDATE tm_invoices SET total_minutes=?, amount_net=?, amount_gross=? WHERE id=?'
    )->execute([$billedMinutes, $amountNet, $amountGross, $invoiceId]);

    return [
        'total_minutes'   => $billedMinutes,
        'total_rounded_h' => round($totalRoundedH, 2),
        'amount_net'      => $amountNet,
        'amount_gross'    => $amountGross,
        'tax_rate'        => $taxRate,
        'rate'            => $rate,
    ];
}

$action = $_POST['action'] ?? '';

switch ($action) {

    // ----------------------------------------------------------------
    case 'add_customer':
        $name = trim($_POST['name'] ?? '');
        if ($name === '') {
            jsonErr('Name darf nicht leer sein.');
        }
        $stmt = db()->prepare(
            'INSERT INTO tm_customers (name, active) VALUES (?, 1)'
        );
        $stmt->execute([$name]);
        $id = (int)db()->lastInsertId();
        jsonOk(['id' => $id, 'name' => $name]);

    // ----------------------------------------------------------------
    case 'toggle_customer':
        $id = filter_var($_POST['id'] ?? '', FILTER_VALIDATE_INT);
        if (!$id) {
            jsonErr('Ungültige ID.');
        }
        $stmt = db()->prepare(
            'UPDATE tm_customers SET active = IF(active=1, 0, 1) WHERE id = ?'
        );
        $stmt->execute([$id]);

        $stmt = db()->prepare('SELECT active FROM tm_customers WHERE id = ?');
        $stmt->execute([$id]);
        $active = (int)$stmt->fetchColumn();

        jsonOk(['active' => $active]);

    // ----------------------------------------------------------------
    case 'save_config':
        $allowed = [
            'invoice_company', 'invoice_street', 'invoice_zip', 'invoice_city',
            'invoice_email', 'invoice_phone', 'invoice_tax_id', 'invoice_tax_number',
            'invoice_iban', 'invoice_bic', 'invoice_bank', 'invoice_account_holder',
            'invoice_hourly_rate', 'billing_min_amount', 'invoice_tax_rate', 'invoice_payment_days',
            'invoice_number_prefix', 'invoice_number_start', 'invoice_mail_subject',
            'invoice_mail_bcc', 'invoice_general_info', 'invoice_text_template',
            'invoice_mail_template_html', 'invoice_mail_template_plain',
            'github_repo', 'github_token',
            'site_url', 'mail_from', 'mail_name', 'mail_bcc',
            'mail_signature_html', 'mail_signature_plain',
            'smtp_host', 'smtp_port', 'smtp_user', 'smtp_password', 'smtp_encryption',
            'imap_save_sent', 'imap_host', 'imap_port', 'imap_encryption', 'imap_sent_folder',
            'mc_from_name', 'mc_from_email',
            'mc_imap_host', 'mc_imap_port', 'mc_imap_encryption', 'mc_imap_user', 'mc_imap_password',
            'mc_smtp_host', 'mc_smtp_port', 'mc_smtp_encryption', 'mc_smtp_user', 'mc_smtp_password',
            'mc_sent_folder', 'mc_trash_folder', 'mc_drafts_folder', 'mc_save_sent', 'mc_signature',
            'default_lang',
            'payment_reminder_email', 'payment_reminder_days_first',
            'payment_reminder_days_second', 'payment_reminder_days_daily',
        ];
        $stmt = db()->prepare(
            'UPDATE tm_configuration
             SET configuration_value = ?, last_modified = NOW()
             WHERE configuration_key = ?'
        );
        // Passwörter des E-Mail-Clients werden nicht angezeigt; leer heißt „unverändert“.
        $keepIfEmpty = ['mc_imap_password', 'mc_smtp_password'];
        foreach ($allowed as $key) {
            if (array_key_exists($key, $_POST)) {
                if (in_array($key, $keepIfEmpty, true) && trim($_POST[$key]) === '') {
                    continue;
                }
                $stmt->execute([encConfig($key, trim($_POST[$key])), $key]);
            }
        }
        jsonOk();

    // ----------------------------------------------------------------
    case 'update_customer_billing':
        $id            = filter_var($_POST['id'] ?? '', FILTER_VALIDATE_INT);
        $name          = trim($_POST['name'] ?? '');
        $billingName   = trim($_POST['billing_name']   ?? '');
        $billingStreet = trim($_POST['billing_street'] ?? '');
        $billingZip    = trim($_POST['billing_zip']    ?? '');
        $billingCity   = trim($_POST['billing_city']   ?? '');
        $billingEmail  = trim($_POST['billing_email']  ?? '');
        $billingEmailCcRaw = trim($_POST['billing_email_cc'] ?? '');
        $billingTaxId      = trim($_POST['billing_tax_id']      ?? '');
        $buyerReference    = mb_substr(trim($_POST['buyer_reference'] ?? ''), 0, 200);
        $phoneLandline     = trim($_POST['phone_landline']       ?? '');
        $phoneMobile       = trim($_POST['phone_mobile']         ?? '');
        $contactFirstName  = trim($_POST['contact_first_name']  ?? '');
        $contactLastName   = trim($_POST['contact_last_name']   ?? '');
        $contactOnInvoice  = ($_POST['contact_on_invoice'] ?? '0') === '1' ? 1 : 0;
        $hourlyRateRaw     = trim($_POST['hourly_rate']         ?? '');
        $billable          = ($_POST['billable'] ?? '0') === '1' ? 1 : 0;
        $invoiceMode        = ($_POST['invoice_mode'] ?? '') === 'text' ? 'text' : 'entries';
        $invoiceText        = trim($_POST['invoice_text']        ?? '') ?: null;
        $mailTemplateHtml   = trim($_POST['mail_template_html']  ?? '') ?: null;

        if (!$id)       { jsonErr('Ungültige ID.'); }
        if ($name === '') { jsonErr('Name darf nicht leer sein.'); }
        if ($billingEmail !== '' && !filter_var($billingEmail, FILTER_VALIDATE_EMAIL)) {
            jsonErr('Ungültige E-Mail-Adresse.');
        }

        // Kopie-Empfänger (kommagetrennt) validieren und normalisieren
        $ccList = array_values(array_filter(
            array_map('trim', explode(',', $billingEmailCcRaw)),
            fn($e) => $e !== ''
        ));
        foreach ($ccList as $cc) {
            if (!filter_var($cc, FILTER_VALIDATE_EMAIL)) {
                jsonErr('Ungültige Kopie-E-Mail-Adresse: ' . $cc);
            }
        }
        $billingEmailCc = $ccList ? implode(', ', $ccList) : null;

        $hourlyRate = null;
        if ($hourlyRateRaw !== '') {
            $hourlyRate = (float)str_replace(',', '.', $hourlyRateRaw);
            if ($hourlyRate < 0) { jsonErr('Stundensatz darf nicht negativ sein.'); }
        }

        $stmt = db()->prepare(
            'UPDATE tm_customers SET name=?, billable=?, billing_name=?, billing_street=?, billing_zip=?,
             billing_city=?, billing_email=?, billing_email_cc=?, billing_tax_id=?, buyer_reference=?,
             phone_landline=?, phone_mobile=?,
             contact_first_name=?, contact_last_name=?, contact_on_invoice=?,
             hourly_rate=?, invoice_mode=?, invoice_text=?,
             mail_template_html=? WHERE id=?'
        );
        $stmt->execute([
            $name,
            $billable,
            encField($billingName   ?: null),
            encField($billingStreet ?: null),
            encField($billingZip    ?: null),
            encField($billingCity   ?: null),
            encField($billingEmail  ?: null),
            encField($billingEmailCc),
            encField($billingTaxId  ?: null),
            encField($buyerReference !== '' ? $buyerReference : null),
            encField($phoneLandline ?: null),
            encField($phoneMobile   ?: null),
            encField($contactFirstName ?: null),
            encField($contactLastName  ?: null),
            $contactOnInvoice,
            $hourlyRate,
            $invoiceMode,
            encField($invoiceText),
            encField($mailTemplateHtml),
            $id,
        ]);
        jsonOk(['name' => $name, 'billable' => $billable]);

    // ----------------------------------------------------------------
    case 'mark_billed':
        @set_time_limit(120);
        $customerId    = filter_var($_POST['customer_id'] ?? '', FILTER_VALIDATE_INT);
        $filterProject = trim($_POST['project'] ?? '');
        $dateFrom      = trim($_POST['date_from'] ?? '');
        $dateTo        = trim($_POST['date_to'] ?? '');
        // Nur gültige ISO-Datumswerte (JJJJ-MM-TT) akzeptieren
        if ($dateFrom !== '' && !preg_match('/^\d{4}-\d{2}-\d{2}$/', $dateFrom)) { $dateFrom = ''; }
        if ($dateTo   !== '' && !preg_match('/^\d{4}-\d{2}-\d{2}$/', $dateTo))   { $dateTo   = ''; }
        if (!$customerId) { jsonErr('Ungültige Kunden-ID.'); }

        $stmt = db()->prepare(
            'SELECT id, name, billing_name, billing_street, billing_zip, billing_city,
                    billing_email, billing_tax_id, buyer_reference,
                    contact_first_name, contact_last_name, contact_on_invoice,
                    hourly_rate, projects, invoice_mode, invoice_text,
                    mail_template_html, mail_template_plain
             FROM tm_customers WHERE id = ? LIMIT 1'
        );
        $stmt->execute([$customerId]);
        $customer = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$customer) { jsonErr('Kunde nicht gefunden.'); }

        $entrySql    = "SELECT e.id, e.date, e.start_datetime, e.end_datetime,
                               e.activity, e.comment, e.project, e.duration_minutes
                        FROM tm_entries e
                        WHERE e.customer_id = ? AND e.billed_at IS NULL AND e.deleted_at IS NULL
                          AND e.billable = 1";
        $entryParams = [$customerId];
        if ($filterProject !== '') {
            $entrySql    .= ' AND e.project = ?';
            $entryParams[] = $filterProject;
        }
        if ($dateFrom !== '') {
            $entrySql    .= ' AND e.date >= ?';
            $entryParams[] = $dateFrom;
        }
        if ($dateTo !== '') {
            $entrySql    .= ' AND e.date <= ?';
            $entryParams[] = $dateTo;
        }
        $entrySql .= ' ORDER BY e.date ASC, e.start_datetime ASC';

        $stmt = db()->prepare($entrySql);
        $stmt->execute($entryParams);
        $entries = $stmt->fetchAll(PDO::FETCH_ASSOC);

        if (empty($entries)) { jsonErr('Keine abrechenbaren Einträge vorhanden.'); }

        $items = [];
        foreach ($entries as $idx => $e) {
            $items[] = [
                'entry_id'         => (int)$e['id'],
                'date'             => $e['date'],
                'start_datetime'   => $e['start_datetime'],
                'end_datetime'     => $e['end_datetime'],
                'activity'         => $e['activity'],
                'comment'          => $e['comment'],
                'project'          => $e['project'],
                'duration_minutes' => (int)$e['duration_minutes'],
                'sort_order'       => $idx + 1,
            ];
        }

        $totalMin      = (int)array_sum(array_column($entries, 'duration_minutes'));
        $rate          = (float)($customer['hourly_rate'] ?: cfg('invoice_hourly_rate', '85.00'));
        $amountNet     = 0.0;
        $totalRoundedH = 0.0;
        foreach ($items as $item) {
            $h = minutesToHours($item['duration_minutes']);
            $amountNet     += $h * $rate;
            $totalRoundedH += $h;
        }
        $amountNet     = round($amountNet, 2);
        $taxRate       = (int)cfg('invoice_tax_rate', '19');
        $amountGross   = round($amountNet * (1 + $taxRate / 100), 2);

        $invoiceDate  = date('Y-m-d');
        $periodStart  = $entries[0]['date'] ?? $invoiceDate;
        $periodEnd    = $entries[count($entries) - 1]['date'] ?? $invoiceDate;
        $invoiceMode       = $customer['invoice_mode'] ?? 'entries';
        $invoiceText       = null;
        $mailTemplateHtml  = $customer['mail_template_html']  ?? null;
        $mailTemplatePlain = $customer['mail_template_plain'] ?? null;
        if ($invoiceMode === 'text') {
            $rawText      = $customer['invoice_text'] ?? '';
            $custProjects = json_decode($customer['projects'] ?? '[]', true);
            $firstProject = (is_array($custProjects) && !empty($custProjects))
                ? trim($custProjects[0]['name'] ?? '') : '';
            $invoiceText = str_replace('{project}', $firstProject, $rawText) ?: null;
        }

        $prefix = cfg('invoice_number_prefix', 'RE-');
        $start  = max(1, (int)cfg('invoice_number_start', '1'));

        $seqRow  = db()->query('SELECT COALESCE(MAX(invoice_seq), 0) FROM tm_invoices')->fetchColumn();
        $nextSeq = (int)$seqRow > 0 ? (int)$seqRow + 1 : $start;

        $invoiceNumber = $prefix . $nextSeq;

        $billedMinutes = (int)round($totalRoundedH * 60);

        $stmt = db()->prepare(
            'INSERT INTO tm_invoices
             (customer_id, invoice_date, period_start, period_end, invoice_mode, invoice_text,
              mail_template_html, mail_template_plain,
              tax_rate, hourly_rate, invoice_number, invoice_seq, total_minutes,
              amount_net, amount_gross, status, buyer_reference)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
        );
        $stmt->execute([
            $customerId, $invoiceDate, $periodStart, $periodEnd,
            $invoiceMode, encField($invoiceText),
            encField($mailTemplateHtml), encField($mailTemplatePlain),
            $taxRate, $rate,
            $invoiceNumber, $nextSeq, $billedMinutes,
            $amountNet, $amountGross, 'erstellt',
            encField(trim((string)($customer['buyer_reference'] ?? '')) ?: null),
        ]);
        $invoiceId = (int)db()->lastInsertId();

        // Snapshot der Einträge als Rechnungsposten speichern
        $itemStmt = db()->prepare(
            'INSERT INTO tm_invoice_items
             (invoice_id, entry_id, date, start_datetime, end_datetime, activity, comment, project, duration_minutes, sort_order)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
        );
        foreach ($items as $item) {
            $itemStmt->execute([
                $invoiceId, $item['entry_id'], $item['date'],
                $item['start_datetime'], $item['end_datetime'],
                $item['activity'], $item['comment'], $item['project'],
                $item['duration_minutes'], $item['sort_order'],
            ]);
        }

        $updateSql    = 'UPDATE tm_entries SET billed_at = NOW(), invoice_id = ?
                         WHERE customer_id = ? AND billed_at IS NULL AND deleted_at IS NULL
                           AND billable = 1';
        $updateParams = [$invoiceId, $customerId];
        if ($filterProject !== '') {
            $updateSql    .= ' AND project = ?';
            $updateParams[] = $filterProject;
        }
        if ($dateFrom !== '') {
            $updateSql    .= ' AND date >= ?';
            $updateParams[] = $dateFrom;
        }
        if ($dateTo !== '') {
            $updateSql    .= ' AND date <= ?';
            $updateParams[] = $dateTo;
        }
        $stmt = db()->prepare($updateSql);
        $stmt->execute($updateParams);

        jsonOk([
            'invoice_number'  => $invoiceNumber,
            'invoice_id'      => $invoiceId,
            'pdf_file'        => null,
            'total_min'       => $totalMin,
            'total_rounded_h' => round($totalRoundedH, 4),
            'rate'            => $rate,
            'amount_net'      => $amountNet,
        ]);

    // ----------------------------------------------------------------
    case 'save_customer_projects':
        $id          = filter_var($_POST['id'] ?? '', FILTER_VALIDATE_INT);
        $projectsRaw = $_POST['projects'] ?? '[]';
        if (!$id) { jsonErr('Ungültige ID.'); }

        $decoded = json_decode($projectsRaw, true);
        if (!is_array($decoded)) { jsonErr('Ungültige Projektdaten.'); }

        foreach ($decoded as $p) {
            if (!isset($p['id'], $p['name']) || trim($p['name']) === '') {
                jsonErr('Ungültiger Projekteintrag.');
            }
        }

        $clean = json_encode(array_values($decoded), JSON_UNESCAPED_UNICODE);
        $stmt  = db()->prepare('UPDATE tm_customers SET projects = ? WHERE id = ?');
        $stmt->execute([$clean, $id]);
        jsonOk();

    // ----------------------------------------------------------------
    case 'get_customer':
        $id = filter_var($_POST['id'] ?? '', FILTER_VALIDATE_INT);
        if (!$id) { jsonErr('Ungültige ID.'); }
        $stmt = db()->prepare(
            'SELECT id, name, active, billable, projects,
                    billing_name, billing_street, billing_zip, billing_city,
                    billing_email, billing_email_cc, billing_tax_id, buyer_reference,
                    phone_landline, phone_mobile,
                    contact_first_name, contact_last_name, contact_on_invoice,
                    hourly_rate, invoice_mode, invoice_text,
                    mail_template_html, mail_template_plain
             FROM tm_customers WHERE id = ?'
        );
        $stmt->execute([$id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$row) { jsonErr('Kunde nicht gefunden.'); }

        $rstmt = db()->prepare(
            'SELECT id, activity, comment FROM tm_billing_rules
             WHERE customer_id = ? ORDER BY activity ASC, comment ASC'
        );
        $rstmt->execute([$id]);
        $row['billing_rules'] = $rstmt->fetchAll(PDO::FETCH_ASSOC);

        jsonOk($row);

    // ----------------------------------------------------------------
    case 'save_customer_rules':
        $id       = filter_var($_POST['id'] ?? '', FILTER_VALIDATE_INT);
        $rulesRaw = $_POST['rules'] ?? '[]';
        if (!$id) { jsonErr('Ungültige ID.'); }

        $decoded = json_decode($rulesRaw, true);
        if (!is_array($decoded)) { jsonErr('Ungültige Regeldaten.'); }

        $clean = [];
        foreach ($decoded as $r) {
            $act = trim((string)($r['activity'] ?? ''));
            $cmt = trim((string)($r['comment']  ?? ''));
            if ($act === '') { jsonErr('Tätigkeit darf nicht leer sein.'); }
            if (mb_strlen($act) > 100) { jsonErr('Tätigkeit zu lang (max. 100 Zeichen).'); }
            if (mb_strlen($cmt) > 255) { jsonErr('Kommentar zu lang (max. 255 Zeichen).'); }
            $clean[] = ['activity' => $act, 'comment' => $cmt !== '' ? $cmt : null];
        }

        $pdo = db();
        $pdo->beginTransaction();
        try {
            $pdo->prepare('DELETE FROM tm_billing_rules WHERE customer_id = ?')->execute([$id]);

            $ins = $pdo->prepare(
                'INSERT INTO tm_billing_rules (customer_id, activity, comment) VALUES (?, ?, ?)'
            );
            foreach ($clean as $r) {
                $ins->execute([$id, $r['activity'], $r['comment']]);
            }
            $pdo->commit();
        } catch (\Throwable $e) {
            $pdo->rollBack();
            jsonErr('Fehler beim Speichern: ' . $e->getMessage(), 500);
        }

        jsonOk(['count' => count($clean)]);

    // ----------------------------------------------------------------
    case 'find_unbilled_matches':
        $customerId = filter_var($_POST['customer_id'] ?? '', FILTER_VALIDATE_INT);
        $activity   = trim($_POST['activity'] ?? '');
        $comment    = trim($_POST['comment']  ?? '');
        if (!$customerId)   { jsonErr('Ungültige Kunden-ID.'); }
        if ($activity === '') { jsonErr('Tätigkeit fehlt.'); }

        $stmt = db()->prepare(
            "SELECT id, date, start_datetime, end_datetime,
                    activity, comment, duration_minutes
             FROM tm_entries
             WHERE customer_id = ?
               AND deleted_at IS NULL
               AND billable = 1
               AND LOWER(TRIM(activity))               = LOWER(TRIM(?))
               AND LOWER(TRIM(COALESCE(comment, '')))  = LOWER(TRIM(?))
             ORDER BY start_datetime DESC"
        );
        $stmt->execute([$customerId, $activity, $comment]);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        $totalMin = (int)array_sum(array_column($rows, 'duration_minutes'));

        jsonOk([
            'count'   => count($rows),
            'minutes' => $totalMin,
            'preview' => array_slice($rows, 0, 20),
        ]);

    // ----------------------------------------------------------------
    case 'mark_entries_unbillable':
        $customerId = filter_var($_POST['customer_id'] ?? '', FILTER_VALIDATE_INT);
        $activity   = trim($_POST['activity'] ?? '');
        $comment    = trim($_POST['comment']  ?? '');
        if (!$customerId)   { jsonErr('Ungültige Kunden-ID.'); }
        if ($activity === '') { jsonErr('Tätigkeit fehlt.'); }

        $stmt = db()->prepare(
            "UPDATE tm_entries
             SET billable = 0
             WHERE customer_id = ?
               AND deleted_at IS NULL
               AND billable = 1
               AND LOWER(TRIM(activity))               = LOWER(TRIM(?))
               AND LOWER(TRIM(COALESCE(comment, '')))  = LOWER(TRIM(?))"
        );
        $stmt->execute([$customerId, $activity, $comment]);
        jsonOk(['updated' => $stmt->rowCount()]);

    // ----------------------------------------------------------------
    case 'delete_customers':
        $raw = trim($_POST['ids'] ?? '');
        $ids = array_values(array_filter(array_map('intval', explode(',', $raw))));
        if (empty($ids)) { jsonErr('Keine IDs angegeben.'); }
        $placeholders = implode(',', array_fill(0, count($ids), '?'));
        db()->prepare("DELETE FROM tm_billing_rules WHERE customer_id IN ($placeholders)")->execute($ids);
        db()->prepare("DELETE FROM tm_customers     WHERE id          IN ($placeholders)")->execute($ids);
        jsonOk(['deleted' => count($ids)]);

    // ----------------------------------------------------------------
    case 'save_shortcut':
        $customerId   = filter_var($_POST['customer_id'] ?? '', FILTER_VALIDATE_INT) ?: null;
        $activity     = trim($_POST['activity']     ?? '');
        $shortcutText = trim($_POST['shortcut_text'] ?? '');
        if ($activity === '' || $shortcutText === '') jsonErr('Tätigkeit und Text sind Pflichtfelder.');
        db()->prepare('INSERT INTO tm_shortcuts (customer_id, activity, shortcut_text) VALUES (?, ?, ?)')
            ->execute([$customerId, $activity, $shortcutText]);
        jsonOk(['id' => (int)db()->lastInsertId()]);

    // ----------------------------------------------------------------
    case 'delete_shortcut':
        $id = filter_var($_POST['id'] ?? '', FILTER_VALIDATE_INT);
        if (!$id) jsonErr('Ungültige ID.');
        db()->prepare('DELETE FROM tm_shortcuts WHERE id = ?')->execute([$id]);
        jsonOk();

    // ----------------------------------------------------------------
    case 'reset_entry_billing':
        $id = filter_var($_POST['id'] ?? '', FILTER_VALIDATE_INT);
        if (!$id) { jsonErr('Ungültige ID.'); }
        db()->prepare('UPDATE tm_entries SET billed_at = NULL WHERE id = ? AND deleted_at IS NULL')
            ->execute([$id]);
        jsonOk();

    // ----------------------------------------------------------------
    case 'delete_entry':
        $id = filter_var($_POST['id'] ?? '', FILTER_VALIDATE_INT);
        if (!$id) { jsonErr('Ungültige ID.'); }
        $stmt = db()->prepare(
            'UPDATE tm_entries SET deleted_at = NOW() WHERE id = ? AND deleted_at IS NULL'
        );
        $stmt->execute([$id]);
        jsonOk();

    // ----------------------------------------------------------------
    case 'update_entry':
        $id         = filter_var($_POST['id'] ?? '', FILTER_VALIDATE_INT);
        $startDt    = trim($_POST['start_datetime'] ?? '');
        $endDt      = trim($_POST['end_datetime']   ?? '');
        $comment    = trim($_POST['comment']   ?? '') ?: null;
        $activity   = trim($_POST['activity']  ?? '') ?: null;
        $project    = trim($_POST['project']   ?? '') ?: null;
        $customerId = filter_var($_POST['customer_id'] ?? '', FILTER_VALIDATE_INT) ?: null;
        $billedRaw  = trim($_POST['billed_at'] ?? '');
        $billedAt   = preg_match('/^\d{4}-\d{2}-\d{2}$/', $billedRaw) ? $billedRaw . ' 00:00:00' : null;

        if (!$id) { jsonErr('Ungültige ID.'); }
        if (
            !preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $startDt) ||
            !preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $endDt)
        ) {
            jsonErr('Ungültiges Datumsformat. Erwartet: YYYY-MM-DD HH:MM:SS');
        }
        $minutes = (int) round((strtotime($endDt) - strtotime($startDt)) / 60);
        if ($minutes < 1) $minutes = 1;

        // date-Spalte synchron zum Start-Datum halten (sonst driften Vorschau
        // und Abrechnung auseinander, da diese nach e.date filtert/speichert)
        $entryDate = substr($startDt, 0, 10);

        $stmt = db()->prepare('
            UPDATE tm_entries
            SET date = ?, start_datetime = ?, end_datetime = ?, duration_minutes = ?,
                comment = ?, activity = ?, project = ?, customer_id = ?, billed_at = ?
            WHERE id = ? AND deleted_at IS NULL
        ');
        $stmt->execute([$entryDate, $startDt, $endDt, $minutes, $comment, $activity, $project, $customerId, $billedAt, $id]);
        jsonOk(['duration_minutes' => $minutes]);

    // ----------------------------------------------------------------
    case 'import_entries':
        $targetUserId = filter_var($_POST['user_id'] ?? '', FILTER_VALIDATE_INT);
        $rawData      = trim($_POST['raw_data'] ?? '');

        if (!$targetUserId) { jsonErr('Benutzer fehlt.'); }
        if ($rawData === '') { jsonErr('Keine Daten eingegeben.'); }

        $userCheck = db()->prepare('SELECT id FROM tm_users WHERE id = ? LIMIT 1');
        $userCheck->execute([$targetUserId]);
        if (!$userCheck->fetchColumn()) { jsonErr('Benutzer nicht gefunden.'); }

        // Load all customers (including inactive) for name matching
        $custMap = [];
        foreach (db()->query('SELECT id, name, projects FROM tm_customers')->fetchAll() as $row) {
            $projects = json_decode($row['projects'] ?? '[]', true);
            $custMap[mb_strtolower(trim($row['name']))] = [
                'id'      => (int)$row['id'],
                'project' => (is_array($projects) && !empty($projects)) ? trim($projects[0]['name'] ?? '') : null,
            ];
        }

        $insert = db()->prepare(
            'INSERT INTO tm_entries
             (user_id, customer_id, project, activity, comment, date, start_datetime, end_datetime, duration_minutes, billable)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
        );

        $lines    = preg_split('/\r?\n/', $rawData);
        $imported = 0;
        $errors   = [];

        foreach ($lines as $lineIdx => $line) {
            $line = trim($line);
            if ($line === '') continue;

            $lineNum = $lineIdx + 1;
            $parts   = explode("\t", $line);

            if (count($parts) < 5) {
                $errors[] = 'Zeile ' . $lineNum . ': Zu wenig Spalten (gefunden: ' . count($parts) . ', erwartet: 5)';
                continue;
            }

            // Date: DD.MM.YYYY
            $dateParts = explode('.', trim($parts[0]));
            if (count($dateParts) !== 3 || !checkdate((int)$dateParts[1], (int)$dateParts[0], (int)$dateParts[2])) {
                $errors[] = 'Zeile ' . $lineNum . ': Ungültiges Datum „' . trim($parts[0]) . '"';
                continue;
            }
            $dateStr = sprintf('%04d-%02d-%02d', (int)$dateParts[2], (int)$dateParts[1], (int)$dateParts[0]);

            // Time range: HH:MM-HH:MM
            $timeParts = explode('-', trim($parts[1]), 2);
            if (count($timeParts) !== 2
                || !preg_match('/^\d{1,2}:\d{2}$/', trim($timeParts[0]))
                || !preg_match('/^\d{1,2}:\d{2}$/', trim($timeParts[1]))
            ) {
                $errors[] = 'Zeile ' . $lineNum . ': Ungültiger Zeitraum „' . trim($parts[1]) . '"';
                continue;
            }
            $startDt = $dateStr . ' ' . trim($timeParts[0]) . ':00';
            $endDt   = $dateStr . ' ' . trim($timeParts[1]) . ':00';

            // Duration
            $duration = (int)trim($parts[2]);
            if ($duration <= 0) {
                $errors[] = 'Zeile ' . $lineNum . ': Ungültige Dauer „' . trim($parts[2]) . '"';
                continue;
            }

            // Customer lookup (case-insensitive)
            $customerKey = mb_strtolower(trim($parts[3]));
            if (!isset($custMap[$customerKey])) {
                $errors[] = 'Zeile ' . $lineNum . ': Kunde „' . trim($parts[3]) . '" nicht gefunden';
                continue;
            }
            $customerId  = $custMap[$customerKey]['id'];
            $project     = $custMap[$customerKey]['project'] ?: null;

            // Comment: everything from col 4 onwards (guard against tabs in comment)
            $raw = count($parts) > 5
                ? trim(implode("\t", array_slice($parts, 4)))
                : trim($parts[4]);

            // Split on first colon: left = activity, right = comment
            $colonPos = strpos($raw, ':');
            if ($colonPos === false || $colonPos === 0) {
                $errors[] = 'Zeile ' . $lineNum . ': Kein Doppelpunkt im Kommentar gefunden „' . $raw . '"';
                continue;
            }
            $lineActivity = trim(substr($raw, 0, $colonPos));
            $comment      = trim(substr($raw, $colonPos + 1));

            $cleanComment = $comment !== '' ? $comment : null;
            $billable     = entryIsBillable($customerId, $lineActivity, $cleanComment);

            $insert->execute([
                $targetUserId,
                $customerId,
                $project,
                $lineActivity,
                $cleanComment,
                $dateStr,
                $startDt,
                $endDt,
                $duration,
                $billable,
            ]);
            $imported++;
        }

        jsonOk(['imported' => $imported, 'errors' => $errors]);

    // ----------------------------------------------------------------
    case 'restore_entry':
        $id = filter_var($_POST['id'] ?? '', FILTER_VALIDATE_INT);
        if (!$id) {
            jsonErr('Ungültige ID.');
        }
        $stmt = db()->prepare(
            'UPDATE tm_entries SET deleted_at = NULL WHERE id = ? AND deleted_at IS NOT NULL'
        );
        $stmt->execute([$id]);
        jsonOk();

    // ----------------------------------------------------------------
    case 'delete_order':
        $id = filter_var($_POST['id'] ?? '', FILTER_VALIDATE_INT);
        if (!$id) jsonErr('Ungültige ID.');
        db()->prepare('UPDATE tm_orders SET deleted_at = NOW() WHERE id = ? AND deleted_at IS NULL')
            ->execute([$id]);
        jsonOk();

    // ----------------------------------------------------------------
    case 'restore_order':
        $id = filter_var($_POST['id'] ?? '', FILTER_VALIDATE_INT);
        if (!$id) jsonErr('Ungültige ID.');
        db()->prepare('UPDATE tm_orders SET deleted_at = NULL WHERE id = ? AND deleted_at IS NOT NULL')
            ->execute([$id]);
        jsonOk();

    // ----------------------------------------------------------------
    case 'purge_order':
        $id = filter_var($_POST['id'] ?? '', FILTER_VALIDATE_INT);
        if (!$id) jsonErr('Ungültige ID.');
        purgeOrder($id);
        jsonOk();

    // ----------------------------------------------------------------
    // Papierkorb-Sammelaktionen: kommagetrennte ID-Liste -> gültige Ganzzahlen.
    // Alle greifen nur auf bereits gelöschte Datensätze (deleted_at IS NOT NULL).
    case 'restore_entries':
    case 'purge_entries':
    case 'restore_orders':
    case 'purge_orders':
        $ids = array_values(array_unique(array_filter(array_map(
            'intval',
            explode(',', (string) ($_POST['ids'] ?? ''))
        ), fn($v) => $v > 0)));
        if (empty($ids)) jsonErr('Keine gültigen IDs.');
        $ph = implode(',', array_fill(0, count($ids), '?'));

        if ($action === 'restore_entries') {
            $stmt = db()->prepare(
                "UPDATE tm_entries SET deleted_at = NULL WHERE id IN ($ph) AND deleted_at IS NOT NULL"
            );
            $stmt->execute($ids);
            jsonOk(['affected' => $stmt->rowCount()]);
        }

        if ($action === 'purge_entries') {
            // Endgültig löschen – nur, was tatsächlich im Papierkorb liegt.
            $stmt = db()->prepare(
                "DELETE FROM tm_entries WHERE id IN ($ph) AND deleted_at IS NOT NULL"
            );
            $stmt->execute($ids);
            jsonOk(['affected' => $stmt->rowCount()]);
        }

        if ($action === 'restore_orders') {
            $stmt = db()->prepare(
                "UPDATE tm_orders SET deleted_at = NULL WHERE id IN ($ph) AND deleted_at IS NOT NULL"
            );
            $stmt->execute($ids);
            jsonOk(['affected' => $stmt->rowCount()]);
        }

        // purge_orders: nur gelöschte Aufträge, inkl. Datei-Anhänge (purgeOrder).
        $sel = db()->prepare(
            "SELECT id FROM tm_orders WHERE id IN ($ph) AND deleted_at IS NOT NULL"
        );
        $sel->execute($ids);
        $purgeable = $sel->fetchAll(PDO::FETCH_COLUMN);
        foreach ($purgeable as $oid) {
            purgeOrder((int) $oid);
        }
        jsonOk(['affected' => count($purgeable)]);

    // ----------------------------------------------------------------
    case 'add_user':
        $username = trim($_POST['username'] ?? '');
        $email    = trim($_POST['email'] ?? '');
        $password = $_POST['password'] ?? '';
        $userRole = $_POST['role'] ?? '';
        $allowed  = ['admin', 'mitarbeiter', 'kunde'];

        if ($username === '')              { jsonErr('Benutzername darf nicht leer sein.'); }
        if (strlen($username) > 50)        { jsonErr('Benutzername zu lang (max. 50 Zeichen).'); }
        if (mb_strlen($password) < encMinPasswordLength()) {
            jsonErr('Passwort muss mindestens ' . encMinPasswordLength() . ' Zeichen haben.');
        }
        if (!in_array($userRole, $allowed)){ jsonErr('Ungültige Rolle.'); }
        if ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            jsonErr('Ungültige E-Mail-Adresse.');
        }

        $stmt = db()->prepare('SELECT id FROM tm_users WHERE username = ? LIMIT 1');
        $stmt->execute([$username]);
        if ($stmt->fetchColumn()) { jsonErr('Benutzername bereits vergeben.'); }

        if ($email !== '') {
            $stmt = db()->prepare('SELECT id FROM tm_users WHERE email = ? LIMIT 1');
            $stmt->execute([$email]);
            if ($stmt->fetchColumn()) { jsonErr('E-Mail-Adresse bereits vergeben.'); }
        }

        $hash = password_hash($password, PASSWORD_DEFAULT);
        $stmt = db()->prepare(
            'INSERT INTO tm_users (username, email, password, enc_key_envelope, role) VALUES (?, ?, ?, ?, ?)'
        );
        $stmt->execute([$username, $email !== '' ? $email : null, $hash, encEnvelopeForPassword($password), $userRole]);
        $newId = (int)db()->lastInsertId();
        jsonOk(['id' => $newId, 'username' => $username, 'email' => $email, 'role' => $userRole]);

    // ----------------------------------------------------------------
    case 'update_user':
        $id       = filter_var($_POST['id'] ?? '', FILTER_VALIDATE_INT);
        $username = trim($_POST['username'] ?? '');
        $email    = trim($_POST['email'] ?? '');
        $password = $_POST['password'] ?? '';
        $userRole = $_POST['role'] ?? '';
        $allowed  = ['admin', 'mitarbeiter', 'kunde'];

        if (!$id)                          { jsonErr('Ungültige ID.'); }
        if ($username === '')              { jsonErr('Benutzername darf nicht leer sein.'); }
        if (strlen($username) > 50)        { jsonErr('Benutzername zu lang (max. 50 Zeichen).'); }
        if (!in_array($userRole, $allowed)){ jsonErr('Ungültige Rolle.'); }
        if ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            jsonErr('Ungültige E-Mail-Adresse.');
        }

        $stmt = db()->prepare('SELECT id FROM tm_users WHERE username = ? AND id != ? LIMIT 1');
        $stmt->execute([$username, $id]);
        if ($stmt->fetchColumn()) { jsonErr('Benutzername bereits vergeben.'); }

        if ($email !== '') {
            $stmt = db()->prepare('SELECT id FROM tm_users WHERE email = ? AND id != ? LIMIT 1');
            $stmt->execute([$email, $id]);
            if ($stmt->fetchColumn()) { jsonErr('E-Mail-Adresse bereits vergeben.'); }
        }

        if ($password !== '') {
            if (mb_strlen($password) < encMinPasswordLength()) {
                jsonErr('Passwort muss mindestens ' . encMinPasswordLength() . ' Zeichen haben.');
            }
            $hash = password_hash($password, PASSWORD_DEFAULT);
            $stmt = db()->prepare(
                'UPDATE tm_users SET username=?, email=?, password=?, enc_key_envelope=?, role=? WHERE id=?'
            );
            $stmt->execute([$username, $email !== '' ? $email : null, $hash, encEnvelopeForPassword($password), $userRole, $id]);
        } else {
            $stmt = db()->prepare(
                'UPDATE tm_users SET username=?, email=?, role=? WHERE id=?'
            );
            $stmt->execute([$username, $email !== '' ? $email : null, $userRole, $id]);
        }
        jsonOk(['id' => $id, 'username' => $username, 'email' => $email, 'role' => $userRole]);

    // ----------------------------------------------------------------
    case 'delete_user':
        $id = filter_var($_POST['id'] ?? '', FILTER_VALIDATE_INT);
        if (!$id)            { jsonErr('Ungültige ID.'); }
        if ($id === $userId) { jsonErr('Eigenes Konto kann nicht gelöscht werden.'); }

        $stmt = db()->prepare('DELETE FROM tm_users WHERE id = ?');
        $stmt->execute([$id]);
        jsonOk();

    // ----------------------------------------------------------------
    case 'execute_sql':
        $sql = trim($_POST['sql'] ?? '');
        if ($sql === '') {
            jsonErr('Kein SQL angegeben.');
        }

        $statements = array_values(array_filter(array_map('trim', explode(';', $sql))));
        if (empty($statements)) {
            jsonErr('Kein SQL angegeben.');
        }

        $pdo     = db();
        $results = [];
        foreach ($statements as $s) {
            $affected  = $pdo->exec($s);
            $results[] = [
                'preview'  => mb_substr($s, 0, 80),
                'affected' => (int)$affected,
            ];
        }

        jsonOk(['count' => count($results), 'results' => $results]);

    // ----------------------------------------------------------------
    case 'regenerate_invoice':
        @set_time_limit(120);

        $invoiceId = filter_var($_POST['invoice_id'] ?? '', FILTER_VALIDATE_INT);
        if (!$invoiceId) { jsonErr('Ungültige Rechnungs-ID.'); }

        $stmt = db()->prepare(
            'SELECT i.id, i.invoice_number, i.customer_id
             FROM tm_invoices i WHERE i.id = ? LIMIT 1'
        );
        $stmt->execute([$invoiceId]);
        $invoice = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$invoice) { jsonErr('Rechnung nicht gefunden.'); }

        // Stammdaten der Rechnung (nicht aktuelle Kundendaten) verwenden
        $stmt = db()->prepare(
            'SELECT i.invoice_mode, i.invoice_text, i.hourly_rate, i.buyer_reference,
                    c.name, c.billing_name, c.billing_street, c.billing_zip, c.billing_city,
                    c.billing_email, c.billing_tax_id,
                    c.contact_first_name, c.contact_last_name, c.contact_on_invoice,
                    c.projects
             FROM tm_invoices i
             JOIN tm_customers c ON c.id = i.customer_id
             WHERE i.id = ? LIMIT 1'
        );
        $stmt->execute([$invoiceId]);
        $customer = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$customer) { jsonErr('Kunde nicht gefunden.'); }

        $stmt = db()->prepare(
            'SELECT id, date, activity, comment, duration_minutes
             FROM tm_invoice_items WHERE invoice_id = ? AND visible = 1 ORDER BY sort_order, id'
        );
        $stmt->execute([$invoiceId]);
        $items = $stmt->fetchAll(PDO::FETCH_ASSOC);

        if (empty($items)) { jsonErr('Keine Rechnungsposten vorhanden. Bitte zuerst die Posten-Seite öffnen.'); }

        // Text-Modus: Stammdaten sind Master – $totals bleibt unverändert
        $totals = recalcInvoiceTotals($invoiceId);

        require_once dirname(__DIR__) . '/includes/InvoiceGenerator.php';
        $generator = new InvoiceGenerator($customer, $items, $invoice['invoice_number'], $totals);

        $pdfFile = $generator->generatePdf();

        db()->prepare(
            'UPDATE tm_invoices SET pdf_file=?, status=\'pdf_erstellt\', total_minutes=?, amount_net=?, amount_gross=? WHERE id=?'
        )->execute([$pdfFile, $totals['total_minutes'], $totals['amount_net'], $totals['amount_gross'], $invoiceId]);

        db()->prepare(
            'UPDATE tm_mail_spool SET pdf_file=? WHERE invoice_id=? AND sent_at IS NULL'
        )->execute([$pdfFile, $invoiceId]);

        jsonOk([
            'pdf_file' => $pdfFile,
            'errors'   => [],
            'totals'   => $totals,
        ]);

    // ----------------------------------------------------------------
    case 'spool_invoice':
        @set_time_limit(120);
        $invoiceId = filter_var($_POST['invoice_id'] ?? '', FILTER_VALIDATE_INT);
        if (!$invoiceId) { jsonErr('Ungültige Rechnungs-ID.'); }

        $existing = db()->prepare('SELECT id FROM tm_mail_spool WHERE invoice_id = ? LIMIT 1');
        $existing->execute([$invoiceId]);
        if ($existing->fetchColumn()) { jsonErr('Mail-Spool-Eintrag existiert bereits.'); }

        // Load invoice with stored meta (use invoice values, not current customer values)
        $stmt = db()->prepare(
            'SELECT i.id, i.invoice_number, i.invoice_mode, i.invoice_text,
                    i.mail_template_html, i.mail_template_plain,
                    i.hourly_rate, i.amount_gross, i.buyer_reference,
                    c.id AS customer_id,
                    c.name, c.billing_name, c.billing_street, c.billing_zip, c.billing_city,
                    c.billing_email, c.billing_tax_id,
                    c.contact_first_name, c.contact_last_name, c.contact_on_invoice,
                    c.projects
             FROM tm_invoices i
             JOIN tm_customers c ON c.id = i.customer_id
             WHERE i.id = ? LIMIT 1'
        );
        $stmt->execute([$invoiceId]);
        $inv = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$inv) { jsonErr('Rechnung nicht gefunden.'); }

        $recipient = trim((string)($inv['billing_email'] ?? ''));
        if ($recipient === '') { jsonErr('Kunde hat keine E-Mail-Adresse hinterlegt.'); }

        $stmt = db()->prepare(
            'SELECT date, start_datetime, end_datetime, activity, comment, project, duration_minutes
             FROM tm_invoice_items WHERE invoice_id = ? AND visible = 1 ORDER BY sort_order, id'
        );
        $stmt->execute([$invoiceId]);
        $items = $stmt->fetchAll(PDO::FETCH_ASSOC);
        if (empty($items)) { jsonErr('Keine Rechnungsposten vorhanden. Bitte zuerst die Posten-Seite öffnen.'); }

        // Build customer context using invoice-stored values (not current customer data)
        $customerCtx = array_merge($inv, [
            'invoice_mode' => $inv['invoice_mode'],
            'invoice_text' => $inv['invoice_text'],
            'hourly_rate'  => $inv['hourly_rate'],
        ]);

        // Generate PDF (Text-Modus: Stammdaten sind Master – $totals bleibt unverändert)
        $totals  = recalcInvoiceTotals($invoiceId);
        require_once dirname(__DIR__) . '/includes/InvoiceGenerator.php';
        $generator = new InvoiceGenerator($customerCtx, $items, $inv['invoice_number'], $totals);
        $pdfFile   = $generator->generatePdf();

        db()->prepare(
            'UPDATE tm_invoices SET pdf_file=?, status=\'mail_vorbereitet\',
             total_minutes=?, amount_net=?, amount_gross=? WHERE id=?'
        )->execute([$pdfFile, $totals['total_minutes'], $totals['amount_net'], $totals['amount_gross'], $invoiceId]);

        // Build mail body using invoice-stored templates
        $mailCtx = array_merge($customerCtx, [
            'mail_template_html'  => $inv['mail_template_html'],
            'mail_template_plain' => $inv['mail_template_plain'],
        ]);
        require_once dirname(__DIR__) . '/includes/MailHelper.php';
        $mailBody = MailHelper::buildMailBody(
            $mailCtx, $items, $inv['invoice_number'], (float)$totals['amount_gross']
        );

        db()->prepare(
            'INSERT INTO tm_mail_spool
             (invoice_id, subject, recipient, pdf_file, html_body, text_body, spooled_at)
             VALUES (?, ?, ?, ?, ?, ?, NOW())'
        )->execute([
            $invoiceId,
            encField($mailBody['subject']),
            encField($recipient),
            $pdfFile,
            encField($mailBody['html']),
            encField($mailBody['plain']),
        ]);

        jsonOk(['pdf_file' => $pdfFile]);

    // ----------------------------------------------------------------
    case 'spool_invoice_undo':
        $spoolId = filter_var($_POST['id'] ?? '', FILTER_VALIDATE_INT);
        if (!$spoolId) { jsonErr('Ungültige ID.'); }

        $stmt = db()->prepare(
            'SELECT id, invoice_id, pdf_file, sent_at FROM tm_mail_spool WHERE id = ? LIMIT 1'
        );
        $stmt->execute([$spoolId]);
        $spool = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$spool) { jsonErr('Eintrag nicht gefunden.'); }
        if ($spool['sent_at']) { jsonErr('Mail wurde bereits versendet — Rückgängig nicht möglich.'); }

        db()->prepare('DELETE FROM tm_mail_spool WHERE id = ?')->execute([$spoolId]);

        $prevStatus = $spool['pdf_file'] ? 'pdf_erstellt' : 'erstellt';
        if ($spool['invoice_id']) {
            db()->prepare('UPDATE tm_invoices SET status = ? WHERE id = ?')
                ->execute([$prevStatus, $spool['invoice_id']]);
        }

        jsonOk(['prev_status' => $prevStatus]);

    // ----------------------------------------------------------------
    case 'reverse_invoice':
        $invoiceId = filter_var($_POST['invoice_id'] ?? '', FILTER_VALIDATE_INT);
        if (!$invoiceId) { jsonErr('Ungültige Rechnungs-ID.'); }

        $pdo  = db();
        $stmt = $pdo->prepare('SELECT invoice_number, pdf_file FROM tm_invoices WHERE id = ? LIMIT 1');
        $stmt->execute([$invoiceId]);
        $invoice = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$invoice) { jsonErr('Rechnung nicht gefunden.'); }

        $pdo->beginTransaction();
        $pdo->prepare('UPDATE tm_entries SET billed_at = NULL, invoice_id = NULL WHERE invoice_id = ?')
            ->execute([$invoiceId]);
        $pdo->prepare('DELETE FROM tm_mail_spool WHERE invoice_id = ?')
            ->execute([$invoiceId]);
        $pdo->prepare('DELETE FROM tm_invoices WHERE id = ?')
            ->execute([$invoiceId]);
        $pdo->commit();

        if ($invoice['pdf_file'] && preg_match('/^(\d{4}\/)?[a-zA-Z0-9_\-]+\.pdf$/', $invoice['pdf_file'])) {
            $pdfPath = dirname(__DIR__) . '/invoices/pdf/' . $invoice['pdf_file'];
            if (is_file($pdfPath)) { @unlink($pdfPath); }
        }

        jsonOk(['invoice_number' => $invoice['invoice_number']]);

    // ----------------------------------------------------------------
    case 'add_invoice_item':
        $invoiceId = filter_var($_POST['invoice_id'] ?? '', FILTER_VALIDATE_INT);
        $date      = trim($_POST['date'] ?? '');
        $activity  = trim($_POST['activity'] ?? '');
        $comment   = trim($_POST['comment'] ?? '') ?: null;
        $minutes   = filter_var($_POST['duration_minutes'] ?? '', FILTER_VALIDATE_INT);

        if (!$invoiceId)                               { jsonErr('Ungültige Rechnungs-ID.'); }
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) { jsonErr('Ungültiges Datum.'); }
        if ($activity === '')                          { jsonErr('Tätigkeit darf nicht leer sein.'); }
        if (!$minutes || $minutes < 1)                 { jsonErr('Ungültige Dauer.'); }

        $check = db()->prepare('SELECT id FROM tm_invoices WHERE id = ? LIMIT 1');
        $check->execute([$invoiceId]);
        if (!$check->fetchColumn()) { jsonErr('Rechnung nicht gefunden.'); }

        $maxOrd = db()->prepare('SELECT COALESCE(MAX(sort_order),0) FROM tm_invoice_items WHERE invoice_id=?');
        $maxOrd->execute([$invoiceId]);
        $nextOrd = (int)$maxOrd->fetchColumn() + 1;

        $stmt = db()->prepare(
            'INSERT INTO tm_invoice_items (invoice_id, date, activity, comment, duration_minutes, sort_order)
             VALUES (?, ?, ?, ?, ?, ?)'
        );
        $stmt->execute([$invoiceId, $date, $activity, $comment, $minutes, $nextOrd]);
        $newId = (int)db()->lastInsertId();

        jsonOk(['id' => $newId, 'sort_order' => $nextOrd, 'totals' => recalcInvoiceTotals($invoiceId)]);

    // ----------------------------------------------------------------
    case 'update_invoice_item':
        $id       = filter_var($_POST['id'] ?? '', FILTER_VALIDATE_INT);
        $date     = trim($_POST['date'] ?? '');
        $activity = trim($_POST['activity'] ?? '');
        $comment  = trim($_POST['comment'] ?? '') ?: null;
        $minutes  = filter_var($_POST['duration_minutes'] ?? '', FILTER_VALIDATE_INT);

        if (!$id)                                      { jsonErr('Ungültige ID.'); }
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) { jsonErr('Ungültiges Datum.'); }
        if ($activity === '')                          { jsonErr('Tätigkeit darf nicht leer sein.'); }
        if (!$minutes || $minutes < 1)                 { jsonErr('Ungültige Dauer.'); }

        $r = db()->prepare('SELECT invoice_id FROM tm_invoice_items WHERE id = ? LIMIT 1');
        $r->execute([$id]);
        $invoiceId = (int)$r->fetchColumn();
        if (!$invoiceId) { jsonErr('Posten nicht gefunden.'); }

        db()->prepare(
            'UPDATE tm_invoice_items SET date=?, activity=?, comment=?, duration_minutes=? WHERE id=?'
        )->execute([$date, $activity, $comment, $minutes, $id]);

        jsonOk(['totals' => recalcInvoiceTotals($invoiceId)]);

    // ----------------------------------------------------------------
    case 'delete_invoice_item':
        $id = filter_var($_POST['id'] ?? '', FILTER_VALIDATE_INT);
        if (!$id) { jsonErr('Ungültige ID.'); }

        $r = db()->prepare('SELECT invoice_id FROM tm_invoice_items WHERE id = ? LIMIT 1');
        $r->execute([$id]);
        $invoiceId = (int)$r->fetchColumn();
        if (!$invoiceId) { jsonErr('Posten nicht gefunden.'); }

        db()->prepare('DELETE FROM tm_invoice_items WHERE id = ?')->execute([$id]);

        jsonOk(['totals' => recalcInvoiceTotals($invoiceId)]);

    // ----------------------------------------------------------------
    case 'toggle_invoice_item_visible':
        $id      = filter_var($_POST['id'] ?? '', FILTER_VALIDATE_INT);
        $visible = (int)($_POST['visible'] ?? 1) === 1 ? 1 : 0;
        if (!$id) { jsonErr('Ungültige ID.'); }

        $r = db()->prepare('SELECT invoice_id FROM tm_invoice_items WHERE id = ? LIMIT 1');
        $r->execute([$id]);
        $invoiceId = (int)$r->fetchColumn();
        if (!$invoiceId) { jsonErr('Posten nicht gefunden.'); }

        db()->prepare('UPDATE tm_invoice_items SET visible = ? WHERE id = ?')->execute([$visible, $id]);

        jsonOk(['totals' => recalcInvoiceTotals($invoiceId)]);

    // ----------------------------------------------------------------
    case 'update_invoice_meta':
        $invoiceId   = filter_var($_POST['invoice_id'] ?? '', FILTER_VALIDATE_INT);
        if (!$invoiceId) { jsonErr('Ungültige Rechnungs-ID.'); }

        $check = db()->prepare('SELECT id, invoice_mode FROM tm_invoices WHERE id = ? LIMIT 1');
        $check->execute([$invoiceId]);
        $existing = $check->fetch(PDO::FETCH_ASSOC);
        if (!$existing) { jsonErr('Rechnung nicht gefunden.'); }

        $invoiceDateRaw    = trim($_POST['invoice_date'] ?? '');
        $periodStartRaw    = trim($_POST['period_start'] ?? '');
        $periodEndRaw      = trim($_POST['period_end']   ?? '');
        $invoiceMode       = ($_POST['invoice_mode'] ?? '') === 'text' ? 'text' : 'entries';
        $invoiceText       = trim($_POST['invoice_text'] ?? '') ?: null;
        $mailTemplateHtml  = isset($_POST['mail_template_html'])  ? (trim($_POST['mail_template_html'])  ?: null) : false;
        $mailTemplatePlain = isset($_POST['mail_template_plain']) ? (trim($_POST['mail_template_plain']) ?: null) : false;
        $taxRateVal        = filter_var($_POST['tax_rate'] ?? '', FILTER_VALIDATE_INT);
        $hourlyRateRaw     = str_replace(',', '.', trim($_POST['hourly_rate'] ?? ''));
        $hourlyRate        = is_numeric($hourlyRateRaw) ? round((float)$hourlyRateRaw, 2) : null;

        $invoiceDate = preg_match('/^\d{4}-\d{2}-\d{2}$/', $invoiceDateRaw) ? $invoiceDateRaw : null;
        $periodStart = preg_match('/^\d{4}-\d{2}-\d{2}$/', $periodStartRaw) ? $periodStartRaw : null;
        $periodEnd   = preg_match('/^\d{4}-\d{2}-\d{2}$/', $periodEndRaw)   ? $periodEndRaw   : null;
        $taxRate     = ($taxRateVal !== false && $taxRateVal >= 0 && $taxRateVal <= 100) ? $taxRateVal : null;

        $fields = [];
        $values = [];
        if ($invoiceDate !== null)    { $fields[] = 'invoice_date = ?';  $values[] = $invoiceDate; }
        if ($periodStart !== null)    { $fields[] = 'period_start = ?';  $values[] = $periodStart; }
        if ($periodEnd   !== null)    { $fields[] = 'period_end = ?';    $values[] = $periodEnd;   }
        $fields[] = 'invoice_mode = ?';  $values[] = $invoiceMode;
        $fields[] = 'invoice_text = ?';  $values[] = encField($invoiceText);
        if ($mailTemplateHtml  !== false) { $fields[] = 'mail_template_html = ?';  $values[] = encField($mailTemplateHtml);  }
        if ($mailTemplatePlain !== false) { $fields[] = 'mail_template_plain = ?'; $values[] = encField($mailTemplatePlain); }
        if ($taxRate !== null)        { $fields[] = 'tax_rate = ?';      $values[] = $taxRate;     }
        if ($hourlyRate !== null)     { $fields[] = 'hourly_rate = ?';   $values[] = $hourlyRate;  }

        // For text mode: also update total_minutes, amount_net, amount_gross directly if provided
        if ($invoiceMode === 'text') {
            $newMinutes = filter_var($_POST['total_minutes'] ?? '', FILTER_VALIDATE_INT);
            $newNetRaw  = str_replace(',', '.', trim($_POST['amount_net'] ?? ''));
            $newNet     = is_numeric($newNetRaw) ? round((float)$newNetRaw, 2) : null;
            $taxForCalc = $taxRate ?? (int)cfg('invoice_tax_rate', '19');
            if ($newMinutes !== false && $newMinutes > 0) {
                $fields[] = 'total_minutes = ?'; $values[] = $newMinutes;
            }
            if ($newNet !== null) {
                $fields[] = 'amount_net = ?';   $values[] = $newNet;
                $fields[] = 'amount_gross = ?'; $values[] = round($newNet * (1 + $taxForCalc / 100), 2);
            }
        }

        $values[] = $invoiceId;
        db()->prepare('UPDATE tm_invoices SET ' . implode(', ', $fields) . ' WHERE id = ?')
            ->execute($values);

        // For entries mode, recalc from items
        if ($invoiceMode === 'entries') {
            recalcInvoiceTotals($invoiceId);
        }

        $updated = db()->prepare(
            'SELECT invoice_date, period_start, period_end, invoice_mode, invoice_text,
                    tax_rate, hourly_rate, total_minutes, amount_net, amount_gross
             FROM tm_invoices WHERE id = ? LIMIT 1'
        );
        $updated->execute([$invoiceId]);
        jsonOk($updated->fetch(PDO::FETCH_ASSOC));

    // ----------------------------------------------------------------
    case 'preview_spool_mail':
        $spoolId = filter_var($_POST['id'] ?? '', FILTER_VALIDATE_INT);
        if (!$spoolId) { jsonErr('Ungültige ID.'); }

        require_once dirname(__DIR__) . '/includes/MailHelper.php';

        $stmt = db()->prepare(
            'SELECT m.id, m.invoice_id, m.recipient, m.pdf_file,
                    m.subject AS spool_subject, m.html_body, m.text_body,
                    i.invoice_number, i.amount_gross,
                    i.invoice_mode, i.invoice_text,
                    i.mail_template_html, i.mail_template_plain,
                    c.name, c.billing_name, c.projects
             FROM tm_mail_spool m
             JOIN tm_invoices  i ON i.id = m.invoice_id
             JOIN tm_customers c ON c.id = i.customer_id
             WHERE m.id = ?'
        );
        $stmt->execute([$spoolId]);
        $spool = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$spool) { jsonErr('Eintrag nicht gefunden.'); }

        // Bevorzugt den beim "Mail vorbereiten" gespeicherten Text anzeigen
        // (wurde aus den Rechnungs-Stammdaten gebaut).
        if (trim((string)$spool['html_body']) !== '' || trim((string)$spool['text_body']) !== '') {
            jsonOk([
                'subject'   => $spool['spool_subject'] ?? '',
                'html'      => $spool['html_body'] ?? '',
                'plain'     => $spool['text_body'] ?? '',
                'recipient' => $spool['recipient'],
            ]);
        }

        // Fallback (Alt-Einträge ohne gespeicherten Text): aus den
        // Rechnungs-Stammdaten neu aufbauen – NICHT aus aktuellen Kundendaten.
        $itemStmt = db()->prepare(
            'SELECT date, start_datetime, end_datetime, activity, comment, project, duration_minutes
             FROM tm_invoice_items WHERE invoice_id = ? AND visible = 1 ORDER BY sort_order ASC'
        );
        $itemStmt->execute([$spool['invoice_id']]);
        $items = $itemStmt->fetchAll(PDO::FETCH_ASSOC);

        $customer = [
            'name'                => $spool['name'],
            'billing_name'        => $spool['billing_name'],
            'projects'            => $spool['projects'],
            'invoice_mode'        => $spool['invoice_mode'],
            'mail_template_html'  => $spool['mail_template_html'],
            'mail_template_plain' => $spool['mail_template_plain'],
        ];

        $body = MailHelper::buildMailBody(
            $customer,
            $items,
            $spool['invoice_number'],
            (float)$spool['amount_gross']
        );

        jsonOk([
            'subject'   => $body['subject'],
            'html'      => $body['html'],
            'plain'     => $body['plain'],
            'recipient' => $spool['recipient'],
        ]);

    // ----------------------------------------------------------------
    case 'send_spool_mails':
        @set_time_limit(180);
        $idsRaw = trim($_POST['ids'] ?? '');
        $ids    = array_values(array_filter(array_map('intval', explode(',', $idsRaw))));
        if (empty($ids)) { jsonErr('Keine IDs angegeben.'); }

        require_once dirname(__DIR__) . '/includes/MailHelper.php';

        $sent     = 0;
        $errors   = [];
        $warnings = [];

        foreach ($ids as $spoolId) {
            $stmt = db()->prepare(
                'SELECT m.id, m.invoice_id, m.recipient, m.pdf_file,
                        m.subject AS spool_subject, m.html_body, m.text_body,
                        i.invoice_number, i.amount_gross,
                        i.invoice_mode, i.invoice_text,
                        i.mail_template_html, i.mail_template_plain,
                        c.name, c.billing_name, c.projects, c.billing_email_cc
                 FROM tm_mail_spool m
                 JOIN tm_invoices  i ON i.id  = m.invoice_id
                 JOIN tm_customers c ON c.id  = i.customer_id
                 WHERE m.id = ? AND m.sent_at IS NULL AND m.archived_at IS NULL'
            );
            $stmt->execute([$spoolId]);
            $spool = $stmt->fetch(PDO::FETCH_ASSOC);

            if (!$spool) {
                $errors[] = "ID $spoolId nicht gefunden oder bereits versendet/archiviert.";
                continue;
            }

            $recipient = trim((string)$spool['recipient']);
            if ($recipient === '' || !filter_var($recipient, FILTER_VALIDATE_EMAIL)) {
                $errors[] = "Rechnung {$spool['invoice_number']}: ungueltige Empfaenger-E-Mail '$recipient'.";
                continue;
            }

            $itemStmt = db()->prepare(
                'SELECT date, start_datetime, end_datetime, activity, comment, project, duration_minutes
                 FROM tm_invoice_items WHERE invoice_id = ? AND visible = 1 ORDER BY sort_order ASC'
            );
            $itemStmt->execute([$spool['invoice_id']]);
            $items = $itemStmt->fetchAll(PDO::FETCH_ASSOC);

            // Bevorzugt den beim "Mail vorbereiten" gespeicherten Text verwenden
            // (aus den Rechnungs-Stammdaten). Fallback: aus Rechnungs-Stammdaten
            // neu bauen – NICHT aus aktuellen Kundendaten.
            if (trim((string)$spool['html_body']) !== '' || trim((string)$spool['text_body']) !== '') {
                $mailSubject = (string)($spool['spool_subject'] ?? '');
                $mailHtml    = (string)($spool['html_body'] ?? '');
                $mailPlain   = (string)($spool['text_body'] ?? '');
            } else {
                $customer = [
                    'name'                => $spool['name'],
                    'billing_name'        => $spool['billing_name'],
                    'projects'            => $spool['projects'],
                    'invoice_mode'        => $spool['invoice_mode'],
                    'mail_template_html'  => $spool['mail_template_html'],
                    'mail_template_plain' => $spool['mail_template_plain'],
                ];
                $body = MailHelper::buildMailBody(
                    $customer,
                    $items,
                    $spool['invoice_number'],
                    (float)$spool['amount_gross']
                );
                $mailSubject = $body['subject'];
                $mailHtml    = $body['html'];
                $mailPlain   = $body['plain'];
            }

            try {
                $mail = MailHelper::createMailer();
                $mail->addAddress($recipient);
                // Weitere Kopie-Empfänger des Kunden (kommagetrennt) als CC
                foreach (explode(',', (string)($spool['billing_email_cc'] ?? '')) as $ccAddr) {
                    $ccAddr = trim($ccAddr);
                    if ($ccAddr !== '' && filter_var($ccAddr, FILTER_VALIDATE_EMAIL)) {
                        $mail->addCC($ccAddr);
                    }
                }
                // Kopie der Rechnungsmail (BCC) gemäß Rechnungsparameter
                $invBcc = trim(cfg('invoice_mail_bcc'));
                if ($invBcc !== '' && filter_var($invBcc, FILTER_VALIDATE_EMAIL)) {
                    $mail->addBCC($invBcc);
                }
                $mail->Subject = $mailSubject;
                $mail->isHTML(true);
                $mail->Body    = $mailHtml;
                $mail->AltBody = $mailPlain;

                if ($spool['pdf_file']) {
                    $pdfPath = dirname(__DIR__) . '/invoices/pdf/' . $spool['pdf_file'];
                    if (is_file($pdfPath)) {
                        $mail->addStringAttachment(encFileRead($pdfPath), basename((string)$spool['pdf_file']));
                    }
                }

                $mail->send();

                // Kopie im IMAP-Sent-Ordner ablegen (best effort, blockiert nicht)
                try {
                    $imapErr = MailHelper::saveToImapSent($mail->getSentMIMEMessage());
                    if ($imapErr !== '') {
                        $warnings[] = "Rechnung {$spool['invoice_number']}: versendet, aber IMAP-Sent-Ablage fehlgeschlagen – " . $imapErr;
                    }
                } catch (\Throwable $imapEx) {
                    $warnings[] = "Rechnung {$spool['invoice_number']}: IMAP-Sent-Fehler – " . $imapEx->getMessage();
                }

                $upd = db()->prepare(
                    'UPDATE tm_mail_spool
                     SET sent_at = NOW(), subject = ?, html_body = ?, text_body = ?
                     WHERE id = ?'
                );
                $upd->execute([encField($mailSubject), encField($mailHtml), encField($mailPlain), $spoolId]);
                $sent++;
            } catch (\Throwable $e) {
                $errors[] = "Rechnung {$spool['invoice_number']}: " . $e->getMessage();
            }
        }

        jsonOk(['sent' => $sent, 'errors' => array_merge($errors, $warnings)]);

    // ----------------------------------------------------------------
    case 'send_test_mail':
        require_once dirname(__DIR__) . '/includes/MailHelper.php';
        $recipient = trim(cfg('mail_from'));
        if ($recipient === '' || !filter_var($recipient, FILTER_VALIDATE_EMAIL)) {
            jsonErr('Absender-E-Mail (mail_from) ist nicht konfiguriert oder ungültig.');
        }
        try {
            $mail = MailHelper::createMailer();
            $mail->addAddress($recipient);
            $mail->Subject = 'Testmail – SMTP-Konfiguration erfolgreich';
            $mail->isHTML(true);
            $mail->Body    = '<p>Die SMTP-Konfiguration funktioniert korrekt.</p>'
                           . '<p>Server: <strong>' . htmlspecialchars(cfg('smtp_host'), ENT_QUOTES, 'UTF-8') . '</strong> '
                           . 'Port: <strong>' . (int)cfg('smtp_port') . '</strong></p>';
            $mail->AltBody = 'Die SMTP-Konfiguration funktioniert korrekt.'
                           . "\nServer: " . cfg('smtp_host') . ' Port: ' . cfg('smtp_port');
            $mail->send();

            // IMAP-Sent-Ablage testen
            if (cfg('imap_save_sent') === '1') {
                $imapErr = MailHelper::saveToImapSent($mail->getSentMIMEMessage());
                $imapMsg = $imapErr === ''
                    ? 'IMAP-Kopie im Sent-Ordner abgelegt.'
                    : 'IMAP-Sent fehlgeschlagen: ' . $imapErr;
            } else {
                $imapMsg = 'IMAP-Sent-Ablage ist deaktiviert (Schalter auf „Ja" stellen).';
            }

            jsonOk(['recipient' => $recipient, 'imap' => $imapMsg]);
        } catch (\Throwable $e) {
            jsonErr('SMTP-Fehler: ' . $e->getMessage());
        }

    // ----------------------------------------------------------------
    case 'send_spool_testmail':
        $spoolId = filter_var($_POST['id'] ?? '', FILTER_VALIDATE_INT);
        if (!$spoolId) { jsonErr('Ungültige ID.'); }

        $stmt = db()->prepare(
            'SELECT subject, html_body, text_body, pdf_file FROM tm_mail_spool WHERE id = ? LIMIT 1'
        );
        $stmt->execute([$spoolId]);
        $spool = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$spool) { jsonErr('Eintrag nicht gefunden.'); }

        require_once dirname(__DIR__) . '/includes/MailHelper.php';
        $adminMail = trim(cfg('mail_from'));
        if ($adminMail === '' || !filter_var($adminMail, FILTER_VALIDATE_EMAIL)) {
            jsonErr('Admin-E-Mail (Absender-E-Mail unter Konfiguration → System) ist nicht konfiguriert.');
        }

        try {
            $mail = MailHelper::createMailer();
            $mail->addAddress($adminMail);
            $mail->Subject = '[TESTMAIL] ' . $spool['subject'];
            $mail->isHTML(true);
            $mail->Body    = $spool['html_body']  ?? '';
            $mail->AltBody = $spool['text_body']  ?? '';

            if ($spool['pdf_file']) {
                $pdfPath = dirname(__DIR__) . '/invoices/pdf/' . $spool['pdf_file'];
                if (is_file($pdfPath)) {
                    $mail->addStringAttachment(encFileRead($pdfPath), basename((string)$spool['pdf_file']));
                }
            }

            $mail->send();
            jsonOk(['recipient' => $adminMail]);
        } catch (\Throwable $e) {
            jsonErr('SMTP-Fehler: ' . $e->getMessage());
        }

    // ----------------------------------------------------------------
    case 'reset_spool_mails':
        $idsRaw = trim($_POST['ids'] ?? '');
        $ids    = array_values(array_filter(array_map('intval', explode(',', $idsRaw))));
        if (empty($ids)) { jsonErr('Keine IDs angegeben.'); }

        $ph   = implode(',', array_fill(0, count($ids), '?'));
        $stmt = db()->prepare("UPDATE tm_mail_spool SET sent_at = NULL, archived_at = NULL WHERE id IN ($ph)");
        $stmt->execute($ids);
        jsonOk(['reset' => $stmt->rowCount()]);

    // ----------------------------------------------------------------
    case 'unarchive_spool_mails':
        $idsRaw = trim($_POST['ids'] ?? '');
        $ids    = array_values(array_filter(array_map('intval', explode(',', $idsRaw))));
        if (empty($ids)) { jsonErr('Keine IDs angegeben.'); }

        $ph   = implode(',', array_fill(0, count($ids), '?'));
        $stmt = db()->prepare("UPDATE tm_mail_spool SET archived_at = NULL WHERE id IN ($ph)");
        $stmt->execute($ids);
        jsonOk(['unarchived' => $stmt->rowCount()]);

    // ----------------------------------------------------------------
    case 'archive_spool_mails':
        $idsRaw = trim($_POST['ids'] ?? '');
        $ids    = array_values(array_filter(array_map('intval', explode(',', $idsRaw))));
        if (empty($ids)) { jsonErr('Keine IDs angegeben.'); }

        $ph   = implode(',', array_fill(0, count($ids), '?'));
        $stmt = db()->prepare("UPDATE tm_mail_spool SET archived_at = NOW() WHERE id IN ($ph)");
        $stmt->execute($ids);
        jsonOk(['archived' => $stmt->rowCount()]);

    // ----------------------------------------------------------------
    case 'set_billed_until':
        $customerId  = filter_var($_POST['customer_id'] ?? '', FILTER_VALIDATE_INT);
        $cutoffDate  = trim($_POST['cutoff_date'] ?? '');

        if (!$customerId) { jsonErr('Ungültige Kunden-ID.'); }
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $cutoffDate)) { jsonErr('Ungültiges Datum.'); }

        $stmt = db()->prepare('SELECT id FROM tm_customers WHERE id = ? LIMIT 1');
        $stmt->execute([$customerId]);
        if (!$stmt->fetchColumn()) { jsonErr('Kunde nicht gefunden.'); }

        $stmt = db()->prepare(
            'UPDATE tm_entries SET billed_at = NOW()
             WHERE customer_id = ? AND date <= ? AND billed_at IS NULL AND deleted_at IS NULL'
        );
        $stmt->execute([$customerId, $cutoffDate]);
        $marked = $stmt->rowCount();

        jsonOk(['marked' => $marked]);

    // ----------------------------------------------------------------
    case 'save_admin_layout':
        $layout = trim($_POST['layout'] ?? '');
        if ($layout === '' || json_decode($layout) === null) {
            jsonErr('Ungültiges Layout-Format.');
        }
        db()->prepare(
            'UPDATE tm_users SET admin_layout = ? WHERE id = ?'
        )->execute([$layout, $userId]);
        jsonOk();

    // ----------------------------------------------------------------
    case 'check_update':
        $repo  = cfg('github_repo', '');
        $token = cfg('github_token', '');
        if ($repo === '') {
            jsonErr('GitHub Repository nicht konfiguriert. Bitte unter Administration → Konfiguration → System den Wert "GitHub Repository" eintragen (z.B. MartinBuhl/time-manager).');
        }
        $url        = "https://api.github.com/repos/{$repo}/releases/latest";
        $hdrs       = [
            'User-Agent: TimeManager-Updater/' . APP_VERSION,
            'Accept: application/vnd.github+json',
        ];
        if ($token !== '') $hdrs[] = "Authorization: Bearer {$token}";

        // cURL bevorzugt, file_get_contents als Fallback
        $json = false;
        if (function_exists('curl_init')) {
            $ch = curl_init($url);
            curl_setopt_array($ch, [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_TIMEOUT        => 10,
                CURLOPT_HTTPHEADER     => $hdrs,
                CURLOPT_SSL_VERIFYPEER => true,
            ]);
            $body = curl_exec($ch);
            $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
            curl_close($ch);
            if ($body !== false && $code === 200) $json = $body;
        }
        if ($json === false && ini_get('allow_url_fopen')) {
            $ctx  = stream_context_create(['http' => [
                'header'  => implode("\r\n", $hdrs),
                'timeout' => 10,
            ]]);
            $json = @file_get_contents($url, false, $ctx);
        }
        if ($json === false) {
            jsonErr('GitHub API nicht erreichbar. Bitte prüfen: github_repo korrekt gesetzt? Webspace erlaubt ausgehende HTTPS-Verbindungen?');
        }
        $release   = json_decode($json, true);
        $latestTag = ltrim($release['tag_name'] ?? '', 'v');
        $hasUpdate = version_compare($latestTag, APP_VERSION, '>');
        $tag   = $release['tag_name'] ?? '';
        $dlUrl = $tag !== '' ? "https://github.com/{$repo}/archive/refs/tags/{$tag}.zip" : '';
        jsonOk([
            'current'      => APP_VERSION,
            'latest'       => $latestTag,
            'has_update'   => $hasUpdate,
            'download_url' => $dlUrl,
            'release_name' => $release['name'] ?? "v{$latestTag}",
        ]);

    // ----------------------------------------------------------------
    case 'create_backup':
        @set_time_limit(300);
        $withFiles = ($_POST['with_files'] ?? '') === '1';
        try {
            $dir  = backupDir();
            $ts   = date('Y-m-d_His');
            $name = $withFiles ? "tm_backup_{$ts}_full.zip" : "tm_backup_$ts.zip";
            backupWriteZip($dir . '/' . $name, "tm_backup_$ts.sql", $withFiles);
        } catch (RuntimeException $e) {
            jsonErr($e->getMessage());
        }
        jsonOk(backupInfo($dir . '/' . $name));

    // ----------------------------------------------------------------
    case 'mail_backup':
        $name = basename((string)($_POST['file'] ?? ''));
        if (!preg_match('/^tm_backup_[\w\-]+\.zip$/', $name)) {
            jsonErr('Ungültiger Dateiname.');
        }
        $path = dirname(__DIR__) . '/backups/' . $name;
        if (!is_file($path)) { jsonErr('Backup-Datei nicht gefunden.'); }
        if (filesize($path) > BACKUP_MAIL_MAX_BYTES) {
            jsonErr('Das Backup ist größer als 20 MB und kann nicht per Mail versendet werden. Bitte herunterladen.');
        }

        require_once dirname(__DIR__) . '/includes/MailHelper.php';
        // Admin-E-Mail: zuerst Admin-Benutzer, sonst konfigurierte mail_from
        $adminMail = db()->query(
            "SELECT email FROM tm_users
             WHERE role = 'admin' AND email IS NOT NULL AND email <> ''
             ORDER BY id ASC LIMIT 1"
        )->fetchColumn();
        if (!$adminMail) { $adminMail = trim(cfg('mail_from')); }
        if (!$adminMail || !filter_var($adminMail, FILTER_VALIDATE_EMAIL)) {
            jsonErr('Keine Admin-E-Mail hinterlegt (Benutzer mit Rolle „admin" oder Konfiguration → System).');
        }

        try {
            $mail = MailHelper::createMailer();
            $mail->addAddress($adminMail);
            $mail->Subject = 'Time Manager Datenbank-Backup – ' . $name;
            $mail->Body    = "Anbei das Datenbank-Backup.\n\nDatei: $name\nErstellt: "
                           . date('d.m.Y H:i:s', filemtime($path));
            $mail->addAttachment($path, $name);
            $mail->send();
            jsonOk(['recipient' => $adminMail]);
        } catch (\Throwable $e) {
            jsonErr('SMTP-Fehler: ' . $e->getMessage());
        }

    // ----------------------------------------------------------------
    case 'list_imap_folders':
        $host = trim(cfg('imap_host'));
        if ($host === '') {
            jsonErr('Kein IMAP-Server konfiguriert. Bitte IMAP-Server, Port und Verschlüsselung eintragen und speichern.');
        }
        require_once dirname(__DIR__) . '/includes/ImapClient.php';
        $enc  = strtolower(trim(cfg('imap_encryption', 'ssl')));
        $enc  = in_array($enc, ['ssl', 'tls', 'none', 'notls'], true) ? ($enc === 'notls' ? 'none' : $enc) : 'ssl';
        $port = (int)(cfg('imap_port') ?: ($enc === 'ssl' ? '993' : '143'));
        try {
            $imap = new ImapClient($host, $port, $enc);
            $imap->connect();
            $imap->login(cfg('smtp_user'), cfg('smtp_password'));
            $folders = array_column(array_filter($imap->listFolders(), fn($f) => $f['selectable']), 'display');
            $imap->logout();
        } catch (ImapException $e) {
            jsonErr('IMAP-Verbindung fehlgeschlagen: ' . $e->getMessage());
        }
        sort($folders);
        jsonOk(['folders' => array_values($folders)]);

    // ----------------------------------------------------------------
    case 'bulk_assign_project':
        $idsRaw  = trim($_POST['ids'] ?? '');
        $project = trim($_POST['project'] ?? '');
        $ids     = array_values(array_filter(array_map('intval', explode(',', $idsRaw))));
        if (empty($ids))     { jsonErr('Keine Einträge ausgewählt.'); }
        if ($project === '') { jsonErr('Kein Projekt angegeben.'); }

        $ph   = implode(',', array_fill(0, count($ids), '?'));
        $stmt = db()->prepare(
            "UPDATE tm_entries SET project = ? WHERE id IN ($ph) AND deleted_at IS NULL"
        );
        $stmt->execute(array_merge([$project], $ids));
        jsonOk(['updated' => $stmt->rowCount()]);

    // ----------------------------------------------------------------
    case 'bulk_set_billed':
        $idsRaw = trim($_POST['ids'] ?? '');
        $status = $_POST['status'] ?? '';
        $ids    = array_values(array_filter(array_map('intval', explode(',', $idsRaw))));
        if (empty($ids)) { jsonErr('Keine Einträge ausgewählt.'); }
        if (!in_array($status, ['billed', 'open'], true)) { jsonErr('Ungültiger Status.'); }

        $ph = implode(',', array_fill(0, count($ids), '?'));
        if ($status === 'billed') {
            $stmt = db()->prepare(
                "UPDATE tm_entries SET billed_at = NOW() WHERE id IN ($ph) AND deleted_at IS NULL"
            );
        } else {
            $stmt = db()->prepare(
                "UPDATE tm_entries SET billed_at = NULL WHERE id IN ($ph) AND deleted_at IS NULL"
            );
        }
        $stmt->execute($ids);
        jsonOk(['updated' => $stmt->rowCount()]);

    // ----------------------------------------------------------------
    case 'bulk_assign_customer':
        $idsRaw     = trim($_POST['ids'] ?? '');
        $customerId = filter_var($_POST['customer_id'] ?? '', FILTER_VALIDATE_INT);
        $ids        = array_values(array_filter(array_map('intval', explode(',', $idsRaw))));
        if (empty($ids))  { jsonErr('Keine Einträge ausgewählt.'); }
        if (!$customerId) { jsonErr('Kein Kunde angegeben.'); }

        $chk = db()->prepare('SELECT 1 FROM tm_customers WHERE id = ? LIMIT 1');
        $chk->execute([$customerId]);
        if (!$chk->fetchColumn()) { jsonErr('Kunde nicht gefunden.'); }

        $ph   = implode(',', array_fill(0, count($ids), '?'));
        $stmt = db()->prepare(
            "UPDATE tm_entries SET customer_id = ? WHERE id IN ($ph) AND deleted_at IS NULL"
        );
        $stmt->execute(array_merge([$customerId], $ids));
        jsonOk(['updated' => $stmt->rowCount()]);

    // ----------------------------------------------------------------
    case 'delete_backup':
        $name = basename((string)($_POST['file'] ?? ''));
        if (!preg_match('/^tm_backup_[\w\-]+\.zip$/', $name)) {
            jsonErr('Ungültiger Dateiname.');
        }
        $path = dirname(__DIR__) . '/backups/' . $name;
        if (!is_file($path)) { jsonErr('Backup-Datei nicht gefunden.'); }
        if (!@unlink($path)) { jsonErr('Backup-Datei konnte nicht gelöscht werden.'); }
        jsonOk();

    // ----------------------------------------------------------------
    case 'enc_prepare':
    case 'enc_confirm':
    case 'enc_cancel':
    case 'enc_disable':
    case 'enc_step':
    case 'enc_backups':
    case 'enc_resume_files':
    case 'enc_delete_backups':
        require_once dirname(__DIR__) . '/includes/encryption_admin.php';
        try {
            jsonOk(encHandleAction($action, $_POST, $userId));
        } catch (RuntimeException $e) {
            jsonErr($e->getMessage());
        }

    // ----------------------------------------------------------------
    case 'upload_backup':
        if (!isset($_FILES['file']) || $_FILES['file']['error'] !== UPLOAD_ERR_OK) {
            $codes = [
                UPLOAD_ERR_INI_SIZE   => 'Datei überschreitet die Server-Grenze (upload_max_filesize).',
                UPLOAD_ERR_FORM_SIZE  => 'Datei ist zu groß.',
                UPLOAD_ERR_PARTIAL    => 'Upload wurde abgebrochen.',
                UPLOAD_ERR_NO_FILE    => 'Keine Datei ausgewählt.',
                UPLOAD_ERR_NO_TMP_DIR => 'Kein temporäres Verzeichnis auf dem Server.',
                UPLOAD_ERR_CANT_WRITE => 'Datei konnte nicht gespeichert werden.',
            ];
            $err = $_FILES['file']['error'] ?? UPLOAD_ERR_NO_FILE;
            jsonErr($codes[$err] ?? 'Upload fehlgeschlagen.');
        }

        $tmp  = $_FILES['file']['tmp_name'];
        $orig = (string)($_FILES['file']['name'] ?? '');
        if (strtolower((string)pathinfo($orig, PATHINFO_EXTENSION)) !== 'zip') {
            jsonErr('Nur .zip-Backups können hochgeladen werden.');
        }

        // Inhalt prüfen: gültiges ZIP mit .sql-Datei, Dateien nur in den erlaubten Ordnern
        try {
            backupOpen($tmp, false)['zip']->close();
            $dir = backupDir();
        } catch (RuntimeException $e) {
            jsonErr($e->getMessage());
        }

        // Zieldateiname: Originalname übernehmen, wenn er zum Muster passt und
        // noch nicht existiert – sonst einen eindeutigen Namen erzeugen.
        $base = basename($orig);
        if (preg_match('/^tm_backup_[\w\-]+\.zip$/', $base) && !is_file($dir . '/' . $base)) {
            $name = $base;
        } else {
            $name = 'tm_backup_' . date('Y-m-d_His') . '_upload.zip';
            $n = 1;
            while (is_file($dir . '/' . $name)) {
                $name = 'tm_backup_' . date('Y-m-d_His') . '_upload' . (++$n) . '.zip';
            }
        }
        $path = $dir . '/' . $name;

        if (!@move_uploaded_file($tmp, $path)) {
            jsonErr('Hochgeladene Datei konnte nicht gespeichert werden.');
        }

        jsonOk(backupInfo($path));

    // ----------------------------------------------------------------
    case 'restore_backup':
        @set_time_limit(600);
        $name = basename((string)($_POST['file'] ?? ''));
        if (!preg_match(BACKUP_NAME_PATTERN, $name)) {
            jsonErr('Ungültiger Dateiname.');
        }
        $path = dirname(__DIR__) . '/backups/' . $name;
        if (!is_file($path)) { jsonErr('Backup-Datei nicht gefunden.'); }

        try {
            $backup = backupOpen($path);
        } catch (RuntimeException $e) {
            jsonErr($e->getMessage());
        }
        $sql      = $backup['sql'];
        $manifest = $backup['manifest'];

        $statements = splitSqlStatements($sql);
        if (empty($statements)) {
            $backup['zip']->close();
            jsonErr('Backup enthält keine ausführbaren SQL-Anweisungen.');
        }

        $pdo = db();

        // Sicherheits-Backup des AKTUELLEN Standes inkl. Dateien anlegen, bevor wir überschreiben.
        // Schlägt es fehl, brechen wir ab – lieber kein Restore als kein Rückweg.
        $safetyName = 'tm_backup_pre_restore_' . date('Y-m-d_His') . '.zip';
        try {
            backupWriteZip(backupDir() . '/' . $safetyName, str_replace('.zip', '.sql', $safetyName), true);
        } catch (\Throwable $e) {
            $backup['zip']->close();
            jsonErr('Sicherheits-Backup vor dem Einspielen fehlgeschlagen – Restore abgebrochen: '
                . $e->getMessage());
        }

        // Mit Dateien: erst alles entpacken und prüfen, ersetzt wird erst nach der Datenbank.
        // Ohne Dateien: vorhandene Dateien ggf. für den Schlüssel des Backups vorbereiten.
        $staged = [];
        try {
            if ($manifest !== null) {
                $staged = backupStageFiles($backup['zip'], $manifest);
            } else {
                require_once dirname(__DIR__) . '/includes/encryption_admin.php';
                encFilesBeforeRestore($sql);
            }
        } catch (\RuntimeException $e) {
            $backup['zip']->close();
            jsonErr('Dateien konnten nicht vorbereitet werden – Restore abgebrochen: ' . $e->getMessage());
        }
        $backup['zip']->close();

        $applied = 0;
        try {
            $pdo->exec('SET FOREIGN_KEY_CHECKS = 0');
            foreach ($statements as $stmt) {
                $pdo->exec($stmt);
                $applied++;
            }
            $pdo->exec('SET FOREIGN_KEY_CHECKS = 1');
        } catch (\Throwable $e) {
            @$pdo->exec('SET FOREIGN_KEY_CHECKS = 1');
            backupDiscardStaged($staged);
            jsonErr('Fehler beim Einspielen (Anweisung ' . ($applied + 1) . ' von '
                . count($statements) . '). Der vorherige Stand wurde als „' . $safetyName
                . '" gesichert und kann erneut eingespielt werden. Fehler: ' . $e->getMessage());
        }

        $files = null;
        if ($manifest !== null) {
            try {
                $files = backupCommitFiles($staged);
            } catch (\RuntimeException $e) {
                jsonErr('Die Datenbank wurde eingespielt, aber nicht alle Dateien: ' . $e->getMessage()
                    . ' Der vorherige Stand ist als „' . $safetyName . '" gesichert.');
            }
        }

        jsonOk(['statements' => $applied, 'safety' => $safetyName, 'files' => $files]);

    // ----------------------------------------------------------------
    case 'add_activity':
        $name = trim($_POST['name'] ?? '');
        if ($name === '')            { jsonErr('Name darf nicht leer sein.'); }
        if (mb_strlen($name) > 100)  { jsonErr('Name ist zu lang (max. 100 Zeichen).'); }

        $exists = db()->prepare('SELECT id FROM tm_activities WHERE name = ? LIMIT 1');
        $exists->execute([$name]);
        if ($exists->fetchColumn()) { jsonErr('Diese Tätigkeit gibt es bereits.'); }

        $maxSort = (int) db()->query('SELECT COALESCE(MAX(sort_order), 0) FROM tm_activities')->fetchColumn();
        $stmt = db()->prepare('INSERT INTO tm_activities (name, active, sort_order) VALUES (?, 1, ?)');
        $stmt->execute([$name, $maxSort + 1]);
        jsonOk(['id' => (int) db()->lastInsertId(), 'name' => $name, 'sort_order' => $maxSort + 1]);

    // ----------------------------------------------------------------
    case 'rename_activity':
        $id   = filter_var($_POST['id'] ?? '', FILTER_VALIDATE_INT);
        $name = trim($_POST['name'] ?? '');
        if (!$id)                    { jsonErr('Ungültige ID.'); }
        if ($name === '')            { jsonErr('Name darf nicht leer sein.'); }
        if (mb_strlen($name) > 100)  { jsonErr('Name ist zu lang (max. 100 Zeichen).'); }

        $dup = db()->prepare('SELECT id FROM tm_activities WHERE name = ? AND id <> ? LIMIT 1');
        $dup->execute([$name, $id]);
        if ($dup->fetchColumn()) { jsonErr('Diese Tätigkeit gibt es bereits.'); }

        db()->prepare('UPDATE tm_activities SET name = ? WHERE id = ?')->execute([$name, $id]);
        jsonOk(['id' => $id, 'name' => $name]);

    // ----------------------------------------------------------------
    case 'toggle_activity':
        $id = filter_var($_POST['id'] ?? '', FILTER_VALIDATE_INT);
        if (!$id) { jsonErr('Ungültige ID.'); }
        db()->prepare('UPDATE tm_activities SET active = IF(active=1,0,1) WHERE id = ?')->execute([$id]);
        $stmt = db()->prepare('SELECT active FROM tm_activities WHERE id = ?');
        $stmt->execute([$id]);
        jsonOk(['active' => (int) $stmt->fetchColumn()]);

    // ----------------------------------------------------------------
    case 'delete_activity':
        // Löscht nur den Listeneintrag – bestehende Zeiteinträge speichern die
        // Tätigkeit als Freitext und bleiben unverändert erhalten.
        $id = filter_var($_POST['id'] ?? '', FILTER_VALIDATE_INT);
        if (!$id) { jsonErr('Ungültige ID.'); }
        db()->prepare('DELETE FROM tm_activities WHERE id = ?')->execute([$id]);
        jsonOk();

    // ----------------------------------------------------------------
    case 'reorder_activities':
        $idsRaw = trim($_POST['ids'] ?? '');
        $ids    = array_values(array_filter(array_map('intval', explode(',', $idsRaw))));
        if (empty($ids)) { jsonErr('Keine Reihenfolge übergeben.'); }
        $stmt = db()->prepare('UPDATE tm_activities SET sort_order = ? WHERE id = ?');
        $sort = 1;
        foreach ($ids as $aid) {
            $stmt->execute([$sort++, $aid]);
        }
        jsonOk(['count' => count($ids)]);

    // ----------------------------------------------------------------
    case 'update_bookmark':
        $id    = filter_var($_POST['id'] ?? '', FILTER_VALIDATE_INT);
        $title = trim($_POST['title'] ?? '');
        if (!$id) jsonErr('Ungültige ID.');
        if ($title === '') jsonErr('Titel darf nicht leer sein.');
        $title = mb_substr($title, 0, 500);

        $cur = db()->prepare('SELECT type FROM tm_bookmarks WHERE id = ?');
        $cur->execute([$id]);
        $type = $cur->fetchColumn();
        if ($type === false) jsonErr('Eintrag nicht gefunden.');

        if ($type === 'link') {
            $url = bmNormalizeUrl($_POST['url'] ?? '');
            db()->prepare('UPDATE tm_bookmarks SET title = ?, url = ? WHERE id = ?')
                ->execute([$title, $url, $id]);
            jsonOk(['title' => $title, 'url' => $url]);
        } else {
            db()->prepare('UPDATE tm_bookmarks SET title = ? WHERE id = ?')
                ->execute([$title, $id]);
            jsonOk(['title' => $title]);
        }

    // ----------------------------------------------------------------
    case 'delete_bookmark':
        $id = filter_var($_POST['id'] ?? '', FILTER_VALIDATE_INT);
        if (!$id) jsonErr('Ungültige ID.');

        // Ordner rekursiv mit allen Nachkommen löschen.
        $toDelete  = [$id];
        $queue     = [$id];
        $childStmt = db()->prepare('SELECT id FROM tm_bookmarks WHERE parent_id = ?');
        while ($queue) {
            $cur = array_shift($queue);
            $childStmt->execute([$cur]);
            foreach ($childStmt->fetchAll(PDO::FETCH_COLUMN) as $childId) {
                $toDelete[] = (int)$childId;
                $queue[]    = (int)$childId;
            }
        }
        $in = implode(',', array_map('intval', $toDelete));
        db()->exec("DELETE FROM tm_bookmarks WHERE id IN ($in)");
        jsonOk(['deleted' => count($toDelete)]);

    // ----------------------------------------------------------------
    case 'delete_bookmarks':
        $ids = array_values(array_filter(array_map('intval', explode(',', $_POST['ids'] ?? ''))));
        if (empty($ids)) jsonErr('Nichts ausgewählt.');

        // Alle ausgewählten Einträge inkl. Nachkommen (Ordnerinhalte) einsammeln.
        $childStmt = db()->prepare('SELECT id FROM tm_bookmarks WHERE parent_id = ?');
        $toDelete  = [];
        $seen      = [];
        $queue     = $ids;
        while ($queue) {
            $cur = (int)array_shift($queue);
            if (isset($seen[$cur])) continue;
            $seen[$cur]  = true;
            $toDelete[]  = $cur;
            $childStmt->execute([$cur]);
            foreach ($childStmt->fetchAll(PDO::FETCH_COLUMN) as $childId) {
                $queue[] = (int)$childId;
            }
        }
        $in = implode(',', array_map('intval', $toDelete));
        db()->exec("DELETE FROM tm_bookmarks WHERE id IN ($in)");
        jsonOk(['deleted' => count($toDelete)]);

    // ----------------------------------------------------------------
    case 'toggle_bookmark':
        $id = filter_var($_POST['id'] ?? '', FILTER_VALIDATE_INT);
        if (!$id) jsonErr('Ungültige ID.');
        db()->prepare('UPDATE tm_bookmarks SET active = 1 - active WHERE id = ?')->execute([$id]);
        $st = db()->prepare('SELECT active FROM tm_bookmarks WHERE id = ?');
        $st->execute([$id]);
        jsonOk(['active' => (int)$st->fetchColumn()]);

    // ----------------------------------------------------------------
    case 'reorder_bookmarks':
        $ids = array_values(array_filter(array_map('intval', explode(',', $_POST['ids'] ?? ''))));
        if (empty($ids)) jsonErr('Keine Reihenfolge übergeben.');
        $stmt = db()->prepare('UPDATE tm_bookmarks SET sort_order = ? WHERE id = ?');
        $pos  = 1;
        foreach ($ids as $bid) { $stmt->execute([$pos++, $bid]); }
        jsonOk(['count' => count($ids)]);

    // ----------------------------------------------------------------
    case 'add_bookmark':
    case 'add_bookmark_folder':
        $isFolder  = ($action === 'add_bookmark_folder');
        $parentRaw = trim($_POST['parent_id'] ?? '');
        $parentId  = ($parentRaw === '') ? null : (int)$parentRaw;
        $title     = trim($_POST['title'] ?? '');

        if ($isFolder) {
            if ($title === '') jsonErr('Bitte einen Ordnernamen angeben.');
        } else {
            $url = bmNormalizeUrl($_POST['url'] ?? '');
            if ($title === '') $title = $url;
        }
        $title = mb_substr($title, 0, 500);

        // Parent muss ein existierender Ordner sein (oder NULL = oberste Ebene).
        if ($parentId !== null) {
            $c = db()->prepare('SELECT type FROM tm_bookmarks WHERE id = ?');
            $c->execute([$parentId]);
            if ($c->fetchColumn() !== 'folder') jsonErr('Ordner nicht gefunden.');
        }

        // Position: ans Ende (Standard) oder an den Anfang (kleinster sort_order - 1).
        $atStart = ($_POST['position'] ?? 'end') === 'start';
        $agg = $atStart ? 'COALESCE(MIN(sort_order), 0) - 1' : 'COALESCE(MAX(sort_order), -1) + 1';
        if ($parentId === null) {
            $sort = (int)db()->query(
                "SELECT $agg FROM tm_bookmarks WHERE parent_id IS NULL"
            )->fetchColumn();
        } else {
            $s = db()->prepare("SELECT $agg FROM tm_bookmarks WHERE parent_id = ?");
            $s->execute([$parentId]);
            $sort = (int)$s->fetchColumn();
        }

        if ($isFolder) {
            db()->prepare("INSERT INTO tm_bookmarks (parent_id, type, title, url, sort_order) VALUES (?, 'folder', ?, NULL, ?)")
                ->execute([$parentId, $title, $sort]);
            jsonOk(['id' => (int)db()->lastInsertId(), 'title' => $title]);
        } else {
            db()->prepare("INSERT INTO tm_bookmarks (parent_id, type, title, url, sort_order) VALUES (?, 'link', ?, ?, ?)")
                ->execute([$parentId, $title, $url, $sort]);
            jsonOk(['id' => (int)db()->lastInsertId(), 'title' => $title, 'url' => $url]);
        }

    // ----------------------------------------------------------------
    case 'import_bookmarks':
        if (empty($_FILES['file']['tmp_name'])
            || ($_FILES['file']['error'] ?? 1) !== UPLOAD_ERR_OK
            || !is_uploaded_file($_FILES['file']['tmp_name'])) {
            jsonErr('Keine Datei hochgeladen.');
        }
        if (($_FILES['file']['size'] ?? 0) > 25 * 1024 * 1024) {
            jsonErr('Datei zu groß (max. 25 MB).');
        }
        $replace = ($_POST['replace'] ?? '') === '1';
        require_once dirname(__DIR__) . '/includes/BookmarkImporter.php';
        try {
            $res = BookmarkImporter::importFromFile(db(), $_FILES['file']['tmp_name'], $replace);
        } catch (\Throwable $e) {
            jsonErr($e->getMessage());
        }
        jsonOk($res);

    // ----------------------------------------------------------------
    case 'save_expense':
        $id    = filter_var($_POST['id'] ?? '', FILTER_VALIDATE_INT);
        $title = trim($_POST['title'] ?? '');
        if ($title === '') jsonErr('Titel darf nicht leer sein.');

        $description = trim($_POST['description'] ?? '');

        // Betrag robust parsen ("12,50" / "1.234,56" / "12.50").
        $norm = str_replace(' ', '', trim($_POST['amount'] ?? ''));
        if (strpos($norm, ',') !== false) {
            $norm = str_replace(['.', ','], ['', '.'], $norm);
        }
        $amount = is_numeric($norm) ? (float) $norm : 0.0;
        if ($amount < 0) jsonErr('Kosten dürfen nicht negativ sein.');

        $period   = in_array($_POST['period'] ?? '', ['day', 'month', 'year'], true) ? $_POST['period'] : 'month';
        $currency = ($_POST['currency'] ?? '') === 'USD' ? 'USD' : 'EUR';
        $scope    = ($_POST['scope'] ?? '') === 'private' ? 'private' : 'business';
        $category = mb_substr(trim($_POST['category'] ?? ''), 0, 255);
        $url      = mb_substr(trim($_POST['url'] ?? ''), 0, 500);
        $username = mb_substr(trim($_POST['username'] ?? ''), 0, 255);
        $email    = trim($_POST['email'] ?? '');
        $pwInfo   = mb_substr(trim($_POST['pw_info'] ?? ''), 0, 10);
        if ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) jsonErr('Ungültige E-Mail-Adresse.');
        $email = mb_substr($email, 0, 255);

        if ($id) {
            db()->prepare(
                'UPDATE tm_expenses SET title=?, description=?, amount=?, period=?, currency=?, scope=?,
                        category=?, url=?, username=?, email=?, pw_info=? WHERE id=?'
            )->execute([$title, encField($description ?: null), $amount, $period, $currency, $scope,
                        $category ?: null, encField($url ?: null), encField($username ?: null),
                        encField($email ?: null), encField($pwInfo ?: null), $id]);
        } else {
            db()->prepare(
                'INSERT INTO tm_expenses (title, description, amount, period, currency, scope, category, url, username, email, pw_info)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
            )->execute([$title, encField($description ?: null), $amount, $period, $currency, $scope,
                        $category ?: null, encField($url ?: null), encField($username ?: null),
                        encField($email ?: null), encField($pwInfo ?: null)]);
            $id = (int) db()->lastInsertId();
        }
        jsonOk(['id' => $id]);

    // ----------------------------------------------------------------
    case 'copy_expense':
        $id = filter_var($_POST['id'] ?? '', FILTER_VALIDATE_INT);
        if (!$id) jsonErr('Ungültige ID.');
        $src = db()->prepare('SELECT * FROM tm_expenses WHERE id = ?');
        $src->execute([$id]);
        $e = $src->fetch(PDO::FETCH_ASSOC);
        if (!$e) jsonErr('Ausgabe nicht gefunden.');
        db()->prepare(
            'INSERT INTO tm_expenses (title, description, amount, period, currency, scope, category, url, username, email, pw_info)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
        )->execute([
            mb_substr($e['title'] . ' (Kopie)', 0, 255), encField($e['description']), $e['amount'],
            $e['period'], $e['currency'], $e['scope'], $e['category'], encField($e['url']), encField($e['username']),
            encField($e['email']), encField($e['pw_info']),
        ]);
        jsonOk(['id' => (int) db()->lastInsertId()]);

    // ----------------------------------------------------------------
    case 'toggle_expense':
        $id = filter_var($_POST['id'] ?? '', FILTER_VALIDATE_INT);
        if (!$id) jsonErr('Ungültige ID.');
        db()->prepare('UPDATE tm_expenses SET active = 1 - active WHERE id = ?')->execute([$id]);
        $st = db()->prepare('SELECT active FROM tm_expenses WHERE id = ?');
        $st->execute([$id]);
        jsonOk(['active' => (int) $st->fetchColumn()]);

    // ----------------------------------------------------------------
    case 'delete_expense':
        $id = filter_var($_POST['id'] ?? '', FILTER_VALIDATE_INT);
        if (!$id) jsonErr('Ungültige ID.');
        db()->prepare('DELETE FROM tm_expenses WHERE id = ?')->execute([$id]);
        jsonOk();

    // ----------------------------------------------------------------
    case 'create_demo_data':
        require_once dirname(__DIR__) . '/includes/demo_data.php';
        try {
            $summary = createDemoData(db(), $userId);
        } catch (\Throwable $e) {
            jsonErr($e->getMessage());
        }
        jsonOk($summary);

    // ----------------------------------------------------------------
    case 'delete_demo_data':
        require_once dirname(__DIR__) . '/includes/demo_data.php';
        try {
            $deleted = deleteDemoData(db());
        } catch (\Throwable $e) {
            jsonErr($e->getMessage());
        }
        jsonOk(['deleted' => $deleted]);

    // ----------------------------------------------------------------
    case 'save_payment':
        require_once dirname(__DIR__) . '/includes/payments.php';
        $id    = filter_var($_POST['id'] ?? '', FILTER_VALIDATE_INT);
        $title = trim($_POST['title'] ?? '');
        if ($title === '') jsonErr('Bezeichnung darf nicht leer sein.');

        // Betrag robust parsen ("12,50" / "1.234,56" / "12.50").
        $norm = str_replace(' ', '', trim($_POST['amount'] ?? ''));
        if (strpos($norm, ',') !== false) {
            $norm = str_replace(['.', ','], ['', '.'], $norm);
        }
        $amount = is_numeric($norm) ? (float) $norm : 0.0;
        if ($amount < 0) jsonErr('Betrag darf nicht negativ sein.');

        $currency   = ($_POST['currency'] ?? '') === 'USD' ? 'USD' : 'EUR';
        $recurrence = in_array($_POST['recurrence'] ?? '', paymentRecurrences(), true) ? $_POST['recurrence'] : 'once';
        $note       = trim($_POST['note'] ?? '');

        if ($recurrence === 'once') {
            // Einmalig: konkretes Datum erforderlich.
            $due = trim($_POST['due_date'] ?? '');
            $dt  = DateTime::createFromFormat('Y-m-d', $due);
            if (!$dt || $dt->format('Y-m-d') !== $due) jsonErr('Bitte ein gültiges Fälligkeitsdatum angeben.');
            $dueDay = null;
        } else {
            // Wiederkehrend: Fälligkeitstag (+ Monat bei viertel-/jährlich);
            // das nächste Fälligkeitsdatum wird daraus berechnet.
            $dueDay = filter_var($_POST['due_day'] ?? '', FILTER_VALIDATE_INT);
            if ($dueDay === false || $dueDay < 1 || $dueDay > 31) {
                jsonErr('Bitte einen gültigen Fälligkeitstag (1–31) angeben.');
            }
            $month = null; $year = null;
            if ($recurrence === 'quarterly' || $recurrence === 'yearly') {
                $month = filter_var($_POST['due_month'] ?? '', FILTER_VALIDATE_INT);
                if ($month === false || $month < 1 || $month > 12) jsonErr('Bitte einen Monat angeben.');
                $year = filter_var($_POST['due_year'] ?? '', FILTER_VALIDATE_INT);
                if ($year === false || $year < 2000 || $year > 2100) jsonErr('Bitte ein gültiges Jahr angeben.');
            }
            $due = paymentFirstDueFromParts($recurrence, $dueDay, $month, $year);
        }

        if ($id) {
            db()->prepare(
                'UPDATE tm_payments SET title=?, note=?, amount=?, currency=?, recurrence=?, due_date=?, due_day=? WHERE id=?'
            )->execute([encField($title), encField($note ?: null), $amount, $currency, $recurrence, $due, $dueDay, $id]);
        } else {
            db()->prepare(
                'INSERT INTO tm_payments (title, note, amount, currency, recurrence, due_date, due_day)
                 VALUES (?, ?, ?, ?, ?, ?, ?)'
            )->execute([encField($title), encField($note ?: null), $amount, $currency, $recurrence, $due, $dueDay]);
            $id = (int) db()->lastInsertId();
        }
        jsonOk(['id' => $id]);

    // ----------------------------------------------------------------
    case 'complete_payment':
        require_once dirname(__DIR__) . '/includes/payments.php';
        $id = filter_var($_POST['id'] ?? '', FILTER_VALIDATE_INT);
        if (!$id) jsonErr('Ungültige ID.');
        $st = db()->prepare('SELECT due_date, recurrence, due_day FROM tm_payments WHERE id = ?');
        $st->execute([$id]);
        $p = $st->fetch(PDO::FETCH_ASSOC);
        if (!$p) jsonErr('Zahlung nicht gefunden.');
        $next = paymentNextDueDate($p['due_date'], $p['recurrence'], $p['due_day'] !== null ? (int) $p['due_day'] : null);
        if ($next === null) {
            // Einmalige Zahlung -> erledigt.
            db()->prepare('UPDATE tm_payments SET done = 1, last_paid_at = NOW() WHERE id = ?')->execute([$id]);
        } else {
            // Wiederkehrend -> nächster Termin, Erinnerungen zurücksetzen.
            db()->prepare(
                'UPDATE tm_payments SET due_date = ?, reminder_stage = 0, last_reminded_on = NULL, last_paid_at = NOW() WHERE id = ?'
            )->execute([$next, $id]);
        }
        jsonOk(['next_due' => $next]);

    // ----------------------------------------------------------------
    case 'reopen_payment':
        $id = filter_var($_POST['id'] ?? '', FILTER_VALIDATE_INT);
        if (!$id) jsonErr('Ungültige ID.');
        db()->prepare('UPDATE tm_payments SET done = 0, reminder_stage = 0, last_reminded_on = NULL WHERE id = ?')->execute([$id]);
        jsonOk();

    // ----------------------------------------------------------------
    case 'toggle_payment':
        $id = filter_var($_POST['id'] ?? '', FILTER_VALIDATE_INT);
        if (!$id) jsonErr('Ungültige ID.');
        db()->prepare('UPDATE tm_payments SET active = 1 - active WHERE id = ?')->execute([$id]);
        $st = db()->prepare('SELECT active FROM tm_payments WHERE id = ?');
        $st->execute([$id]);
        jsonOk(['active' => (int) $st->fetchColumn()]);

    // ----------------------------------------------------------------
    case 'delete_payment':
        require_once dirname(__DIR__) . '/includes/payments.php';
        $id = filter_var($_POST['id'] ?? '', FILTER_VALIDATE_INT);
        if (!$id) jsonErr('Ungültige ID.');
        // Zugehörige Belege zuerst von der Platte entfernen, dann den Datensatz.
        $stmt = db()->prepare('SELECT files FROM tm_payments WHERE id = ? LIMIT 1');
        $stmt->execute([$id]);
        $frow = $stmt->fetch();
        if ($frow !== false) {
            paymentUnlinkFiles(paymentDecodeFiles($frow['files']));
        }
        db()->prepare('DELETE FROM tm_payments WHERE id = ?')->execute([$id]);
        jsonOk();

    // ---- Datei-Belege einer Zahlung -------------------------------
    case 'upload_payment_file': {
        require_once dirname(__DIR__) . '/includes/payments.php';
        $id = filter_var($_POST['id'] ?? '', FILTER_VALIDATE_INT);
        if (!$id) jsonErr('Ungültige ID.');

        $stmt = db()->prepare('SELECT files FROM tm_payments WHERE id = ? LIMIT 1');
        $stmt->execute([$id]);
        $row = $stmt->fetch();
        if ($row === false) jsonErr('Zahlung nicht gefunden.', 404);

        if (empty($_FILES['file']) || !isset($_FILES['file']['name'])) {
            jsonErr('Keine Datei empfangen.');
        }

        // Ein- und Mehrfach-Upload vereinheitlichen (immer als Liste behandeln).
        $names = $_FILES['file']['name'];
        if (!is_array($names)) {
            $_FILES['file'] = [
                'name'     => [$_FILES['file']['name']],
                'type'     => [$_FILES['file']['type']],
                'tmp_name' => [$_FILES['file']['tmp_name']],
                'error'    => [$_FILES['file']['error']],
                'size'     => [$_FILES['file']['size']],
            ];
        }

        $allowed = paymentAllowedFileTypes();
        $maxSize = paymentMaxFileSize();
        $dir     = paymentEnsureUploadDir();
        $files   = paymentDecodeFiles($row['files']);
        $added   = [];
        $rejected = [];

        $finfo = function_exists('finfo_open') ? finfo_open(FILEINFO_MIME_TYPE) : null;
        $count = count($_FILES['file']['name']);

        for ($i = 0; $i < $count; $i++) {
            $err  = (int) ($_FILES['file']['error'][$i] ?? UPLOAD_ERR_NO_FILE);
            $orig = basename((string) ($_FILES['file']['name'][$i] ?? ''));
            $tmp  = (string) ($_FILES['file']['tmp_name'][$i] ?? '');
            $size = (int) ($_FILES['file']['size'][$i] ?? 0);

            if ($err === UPLOAD_ERR_NO_FILE || $orig === '') continue;
            if ($err !== UPLOAD_ERR_OK || !is_uploaded_file($tmp)) { $rejected[] = $orig; continue; }
            if ($size <= 0 || $size > $maxSize) { $rejected[] = $orig; continue; }

            $ext = strtolower((string) pathinfo($orig, PATHINFO_EXTENSION));
            if ($ext === 'jpeg') $ext = 'jpg';
            if (!isset($allowed[$ext])) { $rejected[] = $orig; continue; }

            // Tatsächlichen MIME-Typ prüfen (nicht dem Client vertrauen).
            $realMime = $finfo ? (finfo_file($finfo, $tmp) ?: '') : $allowed[$ext];
            $okMimes  = $ext === 'jpg' ? ['image/jpeg'] : [$allowed[$ext]];
            if ($finfo && !in_array($realMime, $okMimes, true)) { $rejected[] = $orig; continue; }

            // Verschlüsselter, eindeutiger Dateiname (keine Dubletten).
            do {
                $stored = bin2hex(random_bytes(16)) . '.' . $ext;
            } while (is_file($dir . '/' . $stored));

            if (!@move_uploaded_file($tmp, $dir . '/' . $stored)) { $rejected[] = $orig; continue; }
            @chmod($dir . '/' . $stored, 0644);
            encFileProtect($dir . '/' . $stored);

            $entry = [
                'stored'   => $stored,
                'name'     => $orig,
                'size'     => $size,
                'mime'     => $allowed[$ext],
                'uploaded' => date('Y-m-d H:i:s'),
            ];
            $files[] = $entry;
            $added[] = $entry;
        }
        if ($finfo) finfo_close($finfo);

        if (!$added && $rejected) {
            jsonErr('Keine gültige Datei. Erlaubt: JPG, PNG, PDF (max. 20 MB).');
        }

        db()->prepare('UPDATE tm_payments SET files = ? WHERE id = ?')
            ->execute([encField($files ? json_encode($files, JSON_UNESCAPED_UNICODE) : null), $id]);

        jsonOk(['files' => $files, 'added' => $added, 'rejected' => $rejected]);
    }

    case 'delete_payment_file': {
        require_once dirname(__DIR__) . '/includes/payments.php';
        $id     = filter_var($_POST['id'] ?? '', FILTER_VALIDATE_INT);
        $stored = basename((string) ($_POST['stored'] ?? ''));
        if (!$id) jsonErr('Ungültige ID.');
        if (!paymentValidStoredName($stored)) jsonErr('Ungültiger Dateiname.');

        $stmt = db()->prepare('SELECT files FROM tm_payments WHERE id = ? LIMIT 1');
        $stmt->execute([$id]);
        $row = $stmt->fetch();
        if ($row === false) jsonErr('Zahlung nicht gefunden.', 404);

        $files = paymentDecodeFiles($row['files']);
        $keep  = [];
        $found = false;
        foreach ($files as $f) {
            if (($f['stored'] ?? '') === $stored) {
                $found = true;
            } else {
                $keep[] = $f;
            }
        }
        if ($found) {
            @unlink(paymentUploadDir() . '/' . $stored);
            db()->prepare('UPDATE tm_payments SET files = ? WHERE id = ?')
                ->execute([encField($keep ? json_encode($keep, JSON_UNESCAPED_UNICODE) : null), $id]);
        }
        jsonOk(['files' => $keep]);
    }

    // ----------------------------------------------------------------
    default:
        jsonErr('Unbekannte Aktion.', 404);
}
