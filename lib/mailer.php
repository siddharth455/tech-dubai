<?php
/*
 * Email over SMTP (Google Workspace: smtp.gmail.com:465, SSL) using PHP's cURL — no extra library.
 * Settings: config/env.php → 'mail'.
 */
declare(strict_types=1);

function mail_configured(): bool
{
    $m = cfg('mail') ?? [];
    return !empty($m['host']) && !empty($m['username']) && !empty($m['password']) && !empty($m['from']);
}

/** "=?UTF-8?B?…?=" for headers that may contain non-ASCII (names, ₹, —) */
function mail_encode_header(string $s): string
{
    return preg_match('/[^\x20-\x7E]/', $s) ? '=?UTF-8?B?' . base64_encode($s) . '?=' : $s;
}

function mail_clean_addr(string $a): ?string
{
    $a = trim($a);
    return filter_var($a, FILTER_VALIDATE_EMAIL) && !preg_match('/[\r\n<>]/', $a) ? $a : null;
}

function smtp_curl(array $extra): array
{
    $m = cfg('mail');
    $ch = curl_init(($m['port'] == 465 ? 'smtps://' : 'smtp://') . $m['host'] . ':' . (int) $m['port']);
    curl_setopt_array($ch, $extra + [
        CURLOPT_USERNAME       => $m['username'],
        CURLOPT_PASSWORD       => str_replace(' ', '', (string) $m['password']), // Google shows app passwords with spaces
        CURLOPT_USE_SSL        => CURLUSESSL_ALL,
        CURLOPT_CONNECTTIMEOUT => 8,
        CURLOPT_TIMEOUT        => 20,
        CURLOPT_RETURNTRANSFER => true,
    ]);
    $out = curl_exec($ch);
    $err = $out === false ? curl_error($ch) : '';
    $code = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    curl_close($ch);
    return [$out !== false, $err, $code];
}

/** log in to the SMTP server and say NOOP — checks the settings without sending an email */
function smtp_check(): array
{
    if (!mail_configured()) return ['ok' => false, 'error' => 'Email is not set up in config/env.php'];
    [$ok, $err, $code] = smtp_curl([CURLOPT_CUSTOMREQUEST => 'NOOP', CURLOPT_NOBODY => true]);
    return ['ok' => $ok, 'error' => $err ?: null, 'code' => $code];
}

/**
 * Send one email. $to: list of addresses. Returns ['ok' => bool, 'error' => ?string].
 */
function send_mail(array $to, string $subject, string $html, string $text, ?string $replyTo = null): array
{
    if (!mail_configured()) return ['ok' => false, 'error' => 'Email is not set up in config/env.php'];
    $m = cfg('mail');
    $to = array_values(array_filter(array_map('mail_clean_addr', $to)));
    if (!$to) return ['ok' => false, 'error' => 'No valid recipients'];
    $from = mail_clean_addr((string) $m['from']);
    $replyTo = $replyTo ? mail_clean_addr($replyTo) : null;

    $boundary = 'b' . bin2hex(random_bytes(12));
    $domain = substr(strrchr($from, '@') ?: '@localhost', 1);
    $headers = [
        'Date: ' . date('r'),
        'From: ' . mail_encode_header((string) ($m['from_name'] ?? 'Admissions')) . " <$from>",
        'To: ' . implode(', ', $to),
        'Subject: ' . mail_encode_header($subject),
        'Message-ID: <' . bin2hex(random_bytes(10)) . '@' . $domain . '>',
        'MIME-Version: 1.0',
        "Content-Type: multipart/alternative; boundary=\"$boundary\"",
        'X-Auto-Response-Suppress: All',
    ];
    if ($replyTo) $headers[] = "Reply-To: $replyTo";
    $body = "--$boundary\r\nContent-Type: text/plain; charset=UTF-8\r\nContent-Transfer-Encoding: base64\r\n\r\n" . chunk_split(base64_encode($text))
        . "--$boundary\r\nContent-Type: text/html; charset=UTF-8\r\nContent-Transfer-Encoding: base64\r\n\r\n" . chunk_split(base64_encode($html))
        . "--$boundary--\r\n";
    $message = implode("\r\n", $headers) . "\r\n\r\n" . $body;

    // preview mode ('preview' => true in config): write the email to storage/logs instead of sending it
    if (!empty($m['preview'])) {
        file_put_contents(storage_path('logs') . '/mail-preview-' . date('Ymd-His') . '-' . bin2hex(random_bytes(3)) . '.eml', "X-Envelope-To: " . implode(', ', $to) . "\r\n" . $message);
        return ['ok' => true, 'error' => null];
    }

    // feed the message to cURL from a string (a php://memory stream can't be used as CURLOPT_INFILE on Windows)
    $pos = 0;
    [$ok, $err, $code] = smtp_curl([
        CURLOPT_MAIL_FROM    => "<$from>",
        CURLOPT_MAIL_RCPT    => array_map(fn($a) => "<$a>", $to),
        CURLOPT_UPLOAD       => true,
        CURLOPT_INFILESIZE   => strlen($message),
        CURLOPT_READFUNCTION => function ($ch, $fd, int $len) use ($message, &$pos): string {
            $chunk = (string) substr($message, $pos, $len);
            $pos += strlen($chunk);
            return $chunk;
        },
    ]);

    if (!$ok) app_log('Email failed', ['to' => $to, 'subject' => $subject, 'error' => $err, 'code' => $code]);
    return ['ok' => $ok, 'error' => $ok ? null : ($err ?: "SMTP $code")];
}


/** the branded wrapper used by every portal email */
function mail_layout(string $eyebrow, string $title, string $inner, string $foot): string
{
    return '<!doctype html><html><head><meta charset="utf-8"><meta name="viewport" content="width=device-width"></head><body style="margin:0;background:#f4f6fa;font-family:Segoe UI,Arial,sans-serif">'
        . '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="background:#f4f6fa;padding:24px 0"><tr><td align="center">'
        . '<table role="presentation" width="560" cellpadding="0" cellspacing="0" style="max-width:560px;background:#fff;border-radius:12px;overflow:hidden;border:1px solid #e3e8f0">'
        . '<tr><td style="background:#07111f;padding:18px 24px;color:#fff;font-size:16px;font-weight:700">Career Buddy College<span style="color:#e8e008">+</span> · Admissions</td></tr>'
        . '<tr><td style="padding:24px 24px 8px"><div style="font-size:12px;letter-spacing:.08em;text-transform:uppercase;color:#249038;font-weight:700">' . h($eyebrow) . '</div>'
        . '<div style="font-size:20px;font-weight:700;color:#0e1726;margin-top:6px">' . h($title) . '</div></td></tr>'
        . $inner
        . '</table><div style="font-size:11px;color:#8a97ab;margin-top:12px">' . h($foot) . '</div></td></tr></table></body></html>';
}

function mail_facts_table(array $facts, string $bold = ''): string
{
    $rows = '';
    foreach ($facts as $k => $v) {
        $v = (string) $v;
        $cell = preg_match('#^https?://\S+$#', $v) ? '<a href="' . h($v) . '" style="color:#249038;word-break:break-all">' . h($v) . '</a>' : h($v);
        $rows .= '<tr><td style="padding:8px 12px;color:#5b6b82;font-size:13px;border-bottom:1px solid #eef1f6;white-space:nowrap;vertical-align:top">' . h($k) . '</td>'
            . '<td style="padding:8px 12px;font-size:14px;color:#0e1726;border-bottom:1px solid #eef1f6;' . ($k === $bold ? 'font-weight:700' : '') . '">' . $cell . '</td></tr>';
    }
    return '<tr><td style="padding:8px 12px 4px"><table role="presentation" width="100%" cellpadding="0" cellspacing="0">' . $rows . '</table></td></tr>';
}

function mail_button(string $href, string $label, bool $primary = true): string
{
    return '<a href="' . h($href) . '" style="display:inline-block;background:' . ($primary ? '#249038' : '#07111f') . ';color:#fff;text-decoration:none;padding:11px 18px;border-radius:8px;font-weight:600;font-size:14px;margin:0 8px 8px 0">' . h($label) . '</a>';
}

/** a yellow "action needed" box */
function mail_notice(string $text): string
{
    return '<tr><td style="padding:14px 24px 0"><div style="background:#fff7db;border:1px solid #f2e2a6;border-radius:10px;padding:12px 14px;font-size:14px;color:#6b4e00"><b>Action needed:</b> ' . h($text) . '</div></td></tr>';
}

/** interview length shown in emails and on the student page */
function interview_minutes(): int { return (int) (cfg('interview.minutes') ?? 30); }

/** the facts about a student that the admissions team sees in every interview email */
function interview_team_facts(array $row, int $slotTs): array
{
    $d = app_data($row);
    $de = $d['details'] ?? [];
    $c = $d['cbcat'] ?? [];
    $loc = implode(', ', array_unique(array_filter([$de['city'] ?? '', $de['district'] ?? '', $de['state'] ?? ''])));
    $cbcat = match ($c['status'] ?? '') {
        'completed' => ($c['score'] ?? '?') . ' / ' . ($c['total'] ?? 100),
        'exempt' => 'Exempt (Class 12 ≥ ' . cfg('cbcat_exempt_pct') . '%)',
        default => '—',
    };
    $warn = !empty($c['attempt']) ? count(cbcat_violations((int) $row['id'], (int) $c['attempt'])) : 0;
    $inf = !empty($row['influencer_id']) && function_exists('influencer_by_id') ? influencer_by_id((int) $row['influencer_id']) : null;
    return [
        'Interview slot' => date('l, d F Y \a\t g:i A', $slotTs) . ' (IST) · ' . interview_minutes() . ' min',
        'Google Meet link' => (string) ($d['interview']['link'] ?? '') ?: 'Not added yet',
        'Student' => (string) ($de['name'] ?? $row['name']),
        'Mobile' => '+91 ' . $row['phone'],
        'Email' => (string) (($de['email'] ?? '') ?: $row['email']),
        'Programme' => cfg('programs')[$row['program']]['label'] ?? $row['program'],
        'Location' => $loc ?: '—',
        'Class 12' => !empty($de['pct12']) ? $de['pct12'] . '%' . (!empty($de['board']) ? ' (' . $de['board'] . ')' : '') : '—',
        'CBCAT' => $cbcat . ($warn ? " · $warn proctoring warning" . ($warn > 1 ? 's' : '') : ''),
        'Parent' => trim(($de['parentName'] ?? '') . (!empty($de['parentPhone']) ? ' · +91 ' . $de['parentPhone'] : '')) ?: '—',
        'Source' => $inf ? 'Via ' . $inf['name'] . ' (' . $inf['code'] . ')' : 'Direct',
    ];
}

/** send one email to the admissions team about an interview and record it on the student's activity */
function mail_team_interview(array $row, int $slotTs, string $eyebrow, string $subject, string $lead, bool $askForLink, array $extra = []): void
{
    $rcpt = cfg('mail.interview_alerts') ?: [];
    if (!$rcpt) return;
    $d = app_data($row);
    $meet = (string) ($d['interview']['link'] ?? '');
    $admin = cfg('base_url') . '/admin/applicant.php?id=' . (int) $row['id'] . '#sec-interview';
    $facts = interview_team_facts($row, $slotTs) + $extra;
    $ask = $askForLink && $meet === '' ? 'Please create a Google Meet link for this interview and add it in the admin panel (student page → 6. Interview → Google Meet link → Save). The student is emailed the link automatically.' : '';

    $text = "$eyebrow\n\n$lead\n\n" . ($ask ? "ACTION NEEDED: $ask\n\n" : '');
    foreach ($facts as $k => $v) $text .= "$k: $v\n";
    $text .= ($meet ? "\nJoin the interview: $meet" : '') . "\n" . ($ask ? 'Add the Google Meet link here' : 'Applicant in admin panel') . ": $admin\n";

    $inner = '<tr><td style="padding:4px 24px 0;font-size:14px;color:#334155">' . h($lead) . '</td></tr>'
        . ($ask ? mail_notice($ask) : '')
        . mail_facts_table($facts, 'Interview slot')
        . '<tr><td style="padding:18px 24px 24px">' . ($meet ? mail_button($meet, 'Join interview (Google Meet)') : '')
        . mail_button($admin, $ask ? 'Add Google Meet link in admin panel' : 'Open in admin panel', $meet === '')
        . '<div style="font-size:12px;color:#5b6b82;margin-top:8px">Reply to this email to write to the student.</div></td></tr>';
    $html = mail_layout($eyebrow, $facts['Student'] . ' · ' . date('D d M, g:i A', $slotTs), $inner, 'Automatic message from the application portal.');

    $r = send_mail($rcpt, $subject, $html, $text, $facts['Email']);
    log_activity((int) $row['id'], $r['ok'] ? 'email_interview_sent' : 'email_failed', $r['ok'] ? "$eyebrow — emailed to " . implode(', ', $rcpt) : "$eyebrow — NOT sent: " . $r['error']);
}

/** send one email to the student about their interview and record it on their activity */
function mail_student_interview(array $row, int $slotTs, string $eyebrow, string $subject, string $lead, array $tips = []): void
{
    $d = app_data($row);
    $to = (string) (($d['details']['email'] ?? '') ?: $row['email']);
    if (!mail_clean_addr($to)) return;
    $meet = (string) ($d['interview']['link'] ?? '');
    $first = explode(' ', trim((string) ($d['details']['name'] ?? $row['name'])))[0] ?: 'there';
    $portal = cfg('base_url') . '/application.php';
    $replyTo = (cfg('mail.interview_alerts') ?: [null])[0];
    $facts = [
        'Date & time' => date('l, d F Y', $slotTs) . ' at ' . date('g:i A', $slotTs) . ' (IST)',
        'Duration' => interview_minutes() . ' minutes',
        'Mode' => 'Online — Google Meet',
        'Meeting link' => $meet ?: 'We will email it to you before your interview',
    ];

    $text = "Hi $first,\n\n$lead\n\n";
    foreach ($facts as $k => $v) $text .= "$k: $v\n";
    if ($tips) $text .= "\n" . implode("\n", array_map(fn($t) => "• $t", $tips)) . "\n";
    $text .= "\nYour application: $portal\n\nAll the best!\nAdmissions team, Career Buddy College+\n";

    $inner = '<tr><td style="padding:4px 24px 10px;font-size:14px;color:#334155">Hi ' . h($first) . ', ' . h($lead) . '</td></tr>'
        . mail_facts_table($facts, 'Date & time')
        . '<tr><td style="padding:18px 24px 6px">' . ($meet ? mail_button($meet, 'Join interview') : '') . mail_button($portal, 'Open my application', false) . '</td></tr>'
        . ($tips ? '<tr><td style="padding:6px 24px 24px"><ul style="margin:0;padding-left:18px;font-size:13px;color:#5b6b82;line-height:1.6">' . implode('', array_map(fn($t) => '<li>' . h($t) . '</li>', $tips)) . '</ul></td></tr>' : '<tr><td style="padding:0 0 18px"></td></tr>');
    $html = mail_layout($eyebrow, 'Your interview: ' . date('D d M, g:i A', $slotTs), $inner, 'You received this because you applied at Career Buddy College+. Reply to this email if you have any questions.');

    $r = send_mail([$to], $subject, $html, $text, $replyTo);
    log_activity((int) $row['id'], $r['ok'] ? 'email_student_interview' : 'email_failed', $r['ok'] ? "$eyebrow — emailed to the student ($to)" : "$eyebrow — student email NOT sent: " . $r['error']);
}

function interview_tips(): array
{
    return [
        'Open the link 5 minutes early, on a laptop or phone with a camera and microphone.',
        'Sit in a quiet, well-lit place with a stable internet connection.',
        'Keep your Class 12 marks handy. Parents are welcome to join for the last few minutes.',
        'Need another time? Open your application page and choose “Reschedule”.',
    ];
}

/**
 * Email the admissions team about an interview (booked by the student, or scheduled/changed by an admin).
 * Until a Google Meet link is added, the email asks the team to create one and add it in the admin panel.
 */
function notify_interview_booked(array $row, int $slotTs, bool $rebooked = false, ?string $byAdmin = null, bool $linkAdded = false): void
{
    try {
        $name = (string) (app_data($row)['details']['name'] ?? $row['name']);
        $eyebrow = $byAdmin ? ($rebooked ? 'Interview updated by admin' : 'Interview scheduled by admin') : ($rebooked ? 'Interview re-booked' : 'New interview booking');
        $lead = $byAdmin ? "$byAdmin " . ($rebooked ? 'updated' : 'scheduled') . ' this interview.' : ($rebooked ? 'The student chose a new interview time.' : 'A student has booked an interview slot.');
        if ($linkAdded) { $eyebrow = 'Meeting link added'; $lead = "$byAdmin added the Google Meet link. The student has been emailed the link."; }
        $subject = $linkAdded ? "Meet link added: $name — " . date('d M, g:i A', $slotTs) : str_replace(['New interview booking', ' by admin'], ['Interview booked', ''], $eyebrow) . ": $name — " . date('d M, g:i A', $slotTs);
        mail_team_interview($row, $slotTs, $eyebrow, $subject, $lead, true, $byAdmin ? ['Scheduled by' => $byAdmin . ' (admin)'] : []);
    } catch (Throwable $e) {
        app_log('notify_interview_booked failed', ['error' => $e->getMessage()]);
    }
}

/**
 * Email the student about their interview.
 * $mode: 'booked' (first time) · 'updated' (new time) · 'link' (the Google Meet link was just added)
 */
function notify_student_interview(array $row, int $slotTs, string|bool $mode = 'booked'): void
{
    try {
        $mode = $mode === true ? 'updated' : ($mode === false ? 'booked' : $mode);
        $hasLink = !empty(app_data($row)['interview']['link']);
        [$eyebrow, $subject, $lead] = match ($mode) {
            'link' => ['Your interview link', 'Your interview link — ' . date('D d M, g:i A', $slotTs), 'here is the Google Meet link for your interview. Please keep this email handy.'],
            'updated' => ['Interview updated', 'Updated: your interview — ' . date('D d M, g:i A', $slotTs), 'your interview details have been updated.'],
            default => ['Interview confirmed', 'Your interview is booked — ' . date('D d M, g:i A', $slotTs), 'your interview is booked. We look forward to meeting you!' . ($hasLink ? '' : ' We will email you the Google Meet link before your interview.')],
        };
        mail_student_interview($row, $slotTs, $eyebrow, $subject, $lead, interview_tips());
    } catch (Throwable $e) {
        app_log('notify_student_interview failed', ['error' => $e->getMessage()]);
    }
}

/**
 * Reminder emails to the student and the admissions team.
 * $kind: 'morning' (the morning of the interview day) · 'soon' (about 15 minutes before)
 */
function notify_interview_reminder(array $row, int $slotTs, string $kind): void
{
    try {
        $hasLink = !empty(app_data($row)['interview']['link']);
        $name = (string) (app_data($row)['details']['name'] ?? $row['name']);
        $mins = max(1, (int) round(($slotTs - time()) / 60));
        if ($kind === 'soon') {
            mail_student_interview($row, $slotTs, 'Starting soon', "Starting in $mins minutes: your interview at " . date('g:i A', $slotTs),
                "your interview starts in about $mins minutes" . ($hasLink ? ' — please join using the button below.' : '. Our admissions team will email you the meeting link shortly.'),
                ['Join from a quiet place with your camera and microphone on.', 'If you have trouble joining, reply to this email.']);
            mail_team_interview($row, $slotTs, 'Interview starting soon', "Starting in $mins min: $name — " . date('g:i A', $slotTs),
                "This interview starts in about $mins minutes.", true);
        } else {
            mail_student_interview($row, $slotTs, 'Interview today', 'Reminder: your interview today at ' . date('g:i A', $slotTs),
                'this is a reminder that your interview is today.' . ($hasLink ? '' : ' We will email you the Google Meet link before it starts.'), interview_tips());
            mail_team_interview($row, $slotTs, 'Interview today', "Today at " . date('g:i A', $slotTs) . ": interview with $name",
                'Reminder: this interview is today.', true);
        }
    } catch (Throwable $e) {
        app_log('notify_interview_reminder failed', ['error' => $e->getMessage()]);
    }
}

/**
 * Send the reminder emails that are due. Safe to run as often as you like (every minute is ideal):
 * each reminder is claimed in the database first, so it is never sent twice.
 * Returns how many reminders were sent.
 */
function interview_send_due_reminders(): int
{
    $pdo = db();
    $rows = $pdo->query("SELECT * FROM applicants WHERE JSON_UNQUOTE(JSON_EXTRACT(interview, '$.status')) = 'scheduled'")->fetchAll();
    $now = time();
    $morningAt = (string) (cfg('interview.reminder_morning') ?? '08:00');
    $before = (int) (cfg('interview.reminder_before_minutes') ?? 15);
    $sent = 0;
    foreach ($rows as $row) {
        $iv = app_data($row)['interview'] ?? [];
        $slot = strtotime((string) ($iv['slot'] ?? ''));
        if (!$slot || $slot < $now - 5 * 60) continue; // past interviews get nothing
        $morning = strtotime(date('Y-m-d', $slot) . ' ' . $morningAt);
        $booked = strtotime((string) ($iv['booked_at'] ?? '')) ?: 0;

        $due = [];
        // morning of the interview day — skipped when the interview was booked that same morning or later (they just got the confirmation)
        if (empty($iv['reminded_morning']) && $now >= $morning && $now < $slot - $before * 60 && $booked < $morning) $due[] = 'morning';
        // about 15 minutes before
        if (empty($iv['reminded_soon']) && $now >= $slot - $before * 60 && $now < $slot) $due[] = 'soon';

        foreach ($due as $kind) {
            $flag = $kind === 'soon' ? 'reminded_soon' : 'reminded_morning';
            // claim it first so two runs at the same moment can't both send it
            $claim = $pdo->prepare("UPDATE applicants SET interview = JSON_SET(interview, '$.$flag', ?) WHERE id = ? AND JSON_EXTRACT(interview, '$.$flag') IS NULL AND JSON_UNQUOTE(JSON_EXTRACT(interview, '$.slot')) = ?");
            $claim->execute([date('c'), $row['id'], $iv['slot']]);
            if ($claim->rowCount() !== 1) continue;
            notify_interview_reminder(applicant_by_id((int) $row['id']), $slot, $kind);
            $sent++;
        }
    }
    setting_set('reminders_last_run', date('c')); // shown on the admin Settings page, so you can see the schedule is running
    return $sent;
}
