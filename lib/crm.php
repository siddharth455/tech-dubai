<?php
/*
 * ExtraaEdge CRM — same API, token and field format as the working lead form (form/action.php).
 * Every push is stored in the crm_leads table; failed ones are retried automatically and can be
 * retried from the admin panel.
 */
declare(strict_types=1);

function crm_payload(array $app, string $stage): array
{
    $c = cfg('crm');
    $d = jdecode($app['details']) ?? [];
    $program = $d['program'] ?? $app['program'];
    $p = cfg('programs')[$program] ?? cfg('programs')['bsc'];

    $gender = ['Female' => 'F', 'Male' => 'M', 'Other' => 'O', 'Prefer not to say' => 'D'][$d['gender'] ?? ''] ?? '';
    $streamIn = (string) ($d['stream'] ?? '');
    $stream = str_starts_with($streamIn, 'PC') ? 'Science' : (str_starts_with($streamIn, 'Commerce') ? 'Commerce' : (str_starts_with($streamIn, 'Arts') ? 'Arts' : ''));
    $parent = (string) ($d['parentPhone'] ?? '');
    if (!valid_mobile($parent) || $parent === $app['phone']) $parent = '';

    $r = [$stage === 'signup' ? 'Website application: account created' : 'Website application: student details submitted'];
    $r[] = 'Programme: ' . $p['crm_label'] . ' (Career Buddy College+ 2027)';
    foreach ([['pct12', 'Class 12: ', '%'], ['board', 'Board: ', ''], ['year12', 'Passing year: ', ''], ['pct10', 'Class 10: ', '%'], ['stream', 'Subjects: ', ''], ['dob', 'DOB: ', '']] as [$k, $pre, $post]) {
        if (!empty($d[$k])) $r[] = $pre . $d[$k] . $post;
    }
    if (!empty($d['parentName'])) $r[] = 'Parent: ' . $d['parentName'] . (!empty($d['parentRelation']) ? " ({$d['parentRelation']})" : '');
    if (!empty($d['parentEmail'])) $r[] = 'Parent email: ' . $d['parentEmail'];
    if (!empty($app['influencer_id'])) {
        $st = db()->prepare('SELECT name, code FROM influencers WHERE id = ?');
        $st->execute([$app['influencer_id']]);
        if ($inf = $st->fetch()) $r[] = 'Referred by consultant: ' . $inf['name'] . ' (' . $inf['code'] . ')';
    }

    $city = (string) ($d['city'] ?? '');
    $district = (string) ($d['district'] ?? '');
    $state = (string) ($d['state'] ?? '');

    return [
        'AuthToken'             => (string) $c['auth_token'],
        'Source'                => (string) $c['source'],
        'FirstName'             => (string) ($d['name'] ?? $app['name']),
        'Email'                 => (string) ($d['email'] ?? $app['email']),
        'MobileNumber'          => $app['phone'],
        'Field4'                => '',
        'Remarks'               => implode(' | ', $r),
        'AlternateMobileNumber' => $parent,
        'Gender'                => $gender,
        'Field5'                => $stream,
        'Field6'                => '',
        'BatchApplied'          => $stage === 'details' ? '12th' : '',
        'Field7'                => '',
        'Field8'                => '',
        'Field3'                => '',
        'Field9'                => '',
        'Field1'                => '',
        'sourceTo'              => (string) ($d['school'] ?? ''),
        'Address'               => implode(', ', array_filter([$city, $district, $state])),
        'States'                => $state,
        'Districts'             => $district,
        'City'                  => $city,
        'Course'                => (string) $c['college'],
        'Center'                => $p['crm_level'],
        'Location'              => $p['crm_program'],
        'LeadSource'            => (string) $c['lead_source'],
        'leadCampaign'          => (string) $c['campaign'],
    ];
}

/** create a lead record and try to send it right away */
function crm_queue(array $app, string $stage): void
{
    try {
        $payload = crm_payload($app, $stage);
        unset($payload['AuthToken']); // token is added at send time, never stored
        db()->prepare('INSERT INTO crm_leads (applicant_id, stage, payload) VALUES (?, ?, ?)')
            ->execute([$app['id'], $stage, jencode($payload)]);
        crm_send((int) db()->lastInsertId());
    } catch (Throwable $e) {
        app_log('crm_queue failed', ['applicant' => $app['id'], 'error' => $e->getMessage()]);
    }
}

function crm_send(int $leadId): bool
{
    $st = db()->prepare('SELECT * FROM crm_leads WHERE id = ?');
    $st->execute([$leadId]);
    $lead = $st->fetch();
    if (!$lead || $lead['ok']) return (bool) ($lead['ok'] ?? false);

    $c = cfg('crm');
    if (empty($c['enabled']) || empty($c['auth_token'])) {
        db()->prepare('UPDATE crm_leads SET response = ? WHERE id = ?')->execute(['CRM sending is turned off in config/env.php', $leadId]);
        return false;
    }
    $payload = ['AuthToken' => $c['auth_token']] + (jdecode($lead['payload']) ?? []);

    $ch = curl_init($c['endpoint']);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_POST           => true,
        CURLOPT_HTTPHEADER     => ['Content-Type: application/json'],
        CURLOPT_POSTFIELDS     => json_encode($payload, JSON_UNESCAPED_UNICODE),
        CURLOPT_CONNECTTIMEOUT => 5,
        CURLOPT_TIMEOUT        => 10,
    ]);
    $body = curl_exec($ch);
    $err = $body === false ? curl_error($ch) : '';
    $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    $ok = $body !== false && $code >= 200 && $code < 300;
    db()->prepare('UPDATE crm_leads SET ok = ?, http_code = ?, response = ?, attempts = attempts + 1 WHERE id = ?')
        ->execute([$ok ? 1 : 0, $code, mb_substr($err ?: (string) $body, 0, 1000), $leadId]);
    if (!$ok) app_log('CRM push failed', ['lead' => $leadId, 'http' => $code, 'error' => $err, 'body' => mb_substr((string) $body, 0, 300)]);
    return $ok;
}

/** retry a few failed leads (called opportunistically, so no cron job is needed) */
function crm_retry_pending(int $limit = 2): void
{
    if (empty(cfg('crm.enabled'))) return;
    try {
        $ids = db()->query("SELECT id FROM crm_leads WHERE ok = 0 AND attempts < 8 AND updated_at < (NOW() - INTERVAL 2 MINUTE) ORDER BY id LIMIT " . (int) $limit)->fetchAll(PDO::FETCH_COLUMN);
        foreach ($ids as $id) crm_send((int) $id);
    } catch (Throwable $e) {
        app_log('crm retry failed: ' . $e->getMessage());
    }
}
