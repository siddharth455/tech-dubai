<?php
/**
 * Interview reminder emails — run this every minute (see SETUP.md → "Interview reminders").
 *
 *   php cron/reminders.php
 *
 * Sends, to the student AND the admissions team:
 *   • a "your interview is today" email on the morning of the interview (config interview.reminder_morning, default 08:00)
 *   • a "starting soon" email about 15 minutes before (config interview.reminder_before_minutes)
 * Each reminder is sent only once, even if this runs many times or twice at the same moment.
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

require __DIR__ . '/../lib/bootstrap.php';
require __DIR__ . '/../lib/applicant.php';
require __DIR__ . '/../lib/referral.php';
require __DIR__ . '/../lib/mailer.php';

try {
    $n = interview_send_due_reminders();
    if ($n || in_array('-v', $argv ?? [], true)) echo date('Y-m-d H:i:s') . " — sent $n interview reminder" . ($n === 1 ? '' : 's') . "\n";
} catch (Throwable $e) {
    app_log('interview reminders failed', ['error' => $e->getMessage()]);
    fwrite(STDERR, $e->getMessage() . "\n");
    exit(1);
}
