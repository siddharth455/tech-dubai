<?php
/*
 * Developer copy only: add / remove made-up applicants so the dashboard can be previewed.
 * Sample records have signup_ip = 'sample' and mobile numbers 90000xxxxx; they are never sent to the CRM.
 */
declare(strict_types=1);
require __DIR__ . '/_inc.php';
$me = require_admin();
if (!is_local()) { http_response_code(404); exit('Not available'); }

$pdo = db();
$count = (int) $pdo->query("SELECT COUNT(*) FROM applicants WHERE signup_ip = 'sample'")->fetchColumn();

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    csrf_check();
    if (($_POST['do'] ?? '') === 'remove') {
        $ids = $pdo->query("SELECT id FROM applicants WHERE signup_ip = 'sample'")->fetchAll(PDO::FETCH_COLUMN);
        if ($ids) {
            $in = implode(',', array_map('intval', $ids));
            $pdo->exec("DELETE FROM activity_log WHERE applicant_id IN ($in)");
            $pdo->exec("DELETE FROM applicants WHERE id IN ($in)");
        }
        flash(count($ids) . ' sample applicants removed.');
        redirect('index.php');
    }
    if (($_POST['do'] ?? '') === 'add') {
        mt_srand((int) ($_POST['seed'] ?? time()));
        $first = ['Aarav', 'Ananya', 'Ishaan', 'Diya', 'Kabir', 'Meera', 'Arjun', 'Sara', 'Vihaan', 'Priya', 'Rohan', 'Kavya', 'Aditya', 'Nisha', 'Harpreet', 'Simran',
            'Rahul', 'Pooja', 'Manav', 'Sneha', 'Gurleen', 'Yash', 'Tanya', 'Karan', 'Riya', 'Aman', 'Jaspreet', 'Neha', 'Dev', 'Isha'];
        $last = ['Sharma', 'Verma', 'Singh', 'Gupta', 'Kaur', 'Mehta', 'Rawat', 'Negi', 'Joshi', 'Bisht', 'Chauhan', 'Thakur', 'Malhotra', 'Arora', 'Bhatt'];
        $places = [['Uttarakhand', 'Dehradun', 'Dehradun'], ['Uttarakhand', 'Haridwar', 'Roorkee'], ['Punjab', 'Ludhiana', 'Ludhiana'], ['Punjab', 'Amritsar', 'Amritsar'],
            ['Uttar Pradesh', 'Saharanpur', 'Saharanpur'], ['Himachal Pradesh', 'Shimla', 'Shimla'], ['Haryana', 'Ambala', 'Ambala'], ['Delhi', 'New Delhi', 'Dwarka'],
            ['Uttarakhand', 'Nainital', 'Haldwani'], ['Uttar Pradesh', 'Meerut', 'Meerut']];
        $boards = ['CBSE', 'CBSE', 'State Board', 'CISCE (ICSE/ISC)'];
        $programs = ['bsc', 'bsc', 'gnm', 'bpt', 'bpt', 'gnm', 'bsc'];
        $vtypes = [['look_away', 'You looked away from the screen.'], ['voice', 'Someone talking was detected.'], ['no_face', 'Your face was not visible to the camera.'],
            ['multi_face', 'Another person was detected in the camera frame.'], ['tab_switch', 'You switched to another tab or application.']];
        $n = 40;
        $made = 0;
        for ($i = 0; $i < $n; $i++) {
            $phone = '90000' . str_pad((string) mt_rand(0, 99999), 5, '0', STR_PAD_LEFT);
            if (applicant_by_phone($phone)) continue;
            $fn = $first[array_rand($first)];
            $name = $fn . ' ' . $last[array_rand($last)];
            $prog = $programs[array_rand($programs)];
            $pl = $places[array_rand($places)];
            $created = time() - mt_rand(0, 29 * 86400) - mt_rand(0, 36000);
            $at = fn(int $plusH) => date('c', min(time() - 60, $created + $plusH * 3600));
            // how far this applicant got: weighted towards the early steps (a realistic funnel)
            $reach = [0, 0, 1, 1, 1, 2, 2, 3, 3, 4, 4, 5, 5, 5, 6, 6, 7, 7][mt_rand(0, 17)];
            $pct12 = mt_rand(55, 95);
            $email = strtolower($fn) . '.' . mt_rand(10, 99) . '@example.com';
            $pdo->prepare("INSERT INTO applicants (phone, name, email, program, signup_ip, created_at, updated_at, last_login_at) VALUES (?, ?, ?, ?, 'sample', ?, ?, ?)")
                ->execute([$phone, $name, $email, $prog, date('Y-m-d H:i:s', $created), date('Y-m-d H:i:s', $created), date('Y-m-d H:i:s', $created + mt_rand(0, 5) * 86400)]);
            $id = (int) $pdo->lastInsertId();
            $log = fn(string $a, string $d, int $h) => $pdo->prepare('INSERT INTO activity_log (applicant_id, action, details, created_at) VALUES (?, ?, ?, ?)')->execute([$id, $a, $d, date('Y-m-d H:i:s', min(time() - 60, $created + $h * 3600))]);
            $log('signup', 'Account created (sample)', 0);

            if ($reach >= 1) {
                save_step($id, 'details', ['name' => $name, 'dob' => (2007 + mt_rand(0, 1)) . '-0' . mt_rand(1, 9) . '-1' . mt_rand(0, 9), 'gender' => mt_rand(0, 2) ? 'Female' : 'Male',
                    'email' => $email, 'state' => $pl[0], 'district' => $pl[1], 'city' => $pl[2], 'parentName' => 'Parent of ' . $fn, 'parentRelation' => mt_rand(0, 1) ? 'Father' : 'Mother',
                    'parentPhone' => '98' . mt_rand(10000000, 99999999), 'parentEmail' => '', 'school' => $pl[2] . ' Public School', 'board' => $boards[array_rand($boards)],
                    'stream' => $prog === 'gnm' && mt_rand(0, 2) === 0 ? 'Commerce' : 'PCB (Physics, Chemistry, Biology)', 'year12' => mt_rand(0, 2) ? '2026' : '2027 (appearing)',
                    'pct12' => (string) $pct12, 'pct10' => (string) mt_rand(60, 96), 'program' => $prog, 'submitted' => true, 'at' => $at(2)]);
                $log('details_submitted', '', 2);
            }
            if ($reach >= 2) { save_step($id, 'fee', ['paid' => true, 'amount' => (int) cfg('app_fee'), 'txn' => 'SAMPLE' . mt_rand(1000, 9999), 'method' => 'UPI', 'at' => $at(20)]); $log('fee_paid', '', 20); }
            if ($reach >= 3) {
                save_step($id, 'profiling', ['why' => str_repeat('I want to build a career in healthcare because I care about people. ', 3), 'achievement' => str_repeat('I led a health camp in my school and volunteered with the NSS. ', 2),
                    'activities' => ['NSS / NCC / Volunteering', 'Sports'], 'countries' => [['Dubai (UAE)', 'Germany', 'Japan', 'Australia'][mt_rand(0, 3)]], 'goal' => 'Working abroad as a healthcare professional',
                    'languages' => 'English, Hindi', 'neet' => mt_rand(0, 1) ? 'Yes' : 'No', 'neetScore' => '', 'influence' => 'Parents / family', 'source' => 'Instagram / YouTube', 'submitted' => true, 'at' => $at(26)]);
                $log('profiling_submitted', '', 26);
            }
            if ($reach >= 4) { save_step($id, 'video', ['submitted' => true, 'method' => 'upload', 'fileName' => 'sample.mp4', 'size' => mt_rand(8, 60) * 1048576, 'duration' => mt_rand(60, 118), 'at' => $at(30)]); $log('video_submitted', 'sample (no file)', 30); }
            if ($reach >= 4 && $reach < 5 && mt_rand(0, 3) === 0) { // a few disqualified
                foreach (array_slice($vtypes, 0, 3) as $k => $v) $pdo->prepare('INSERT INTO cbcat_violations (applicant_id, attempt, type, message, created_at) VALUES (?, 1, ?, ?, ?)')->execute([$id, $v[0], $v[1], date('Y-m-d H:i:s', min(time() - 60, $created + (40 + $k) * 3600))]);
                $dp = cbcat_build_paper($prog); $da = []; foreach (array_slice($dp, 0, 12, true) as $qi => $it) $da[(string) $qi] = mt_rand(0, 3);
                $dc = cbcat_finish(['attempt' => 1, 'track' => cbcat_track($prog), 'startedAt' => $at(40), 'session' => ['paper' => $dp, 'answers' => $da]], 'disqualified'); $dc['at'] = $at(41);
                save_step($id, 'cbcat', $dc);
                $log('cbcat_disqualified', '3 violations', 41);
            }
            if ($reach >= 5) {
                if ($pct12 >= 75 && mt_rand(0, 2) === 0) {
                    save_step($id, 'cbcat', ['status' => 'exempt', 'at' => $at(40)]);
                    $log('cbcat_exempt', "Class 12: $pct12%", 40);
                } else {
                    // a real 100-question paper, answered with a realistic accuracy
                    $paper = cbcat_build_paper($prog);
                    $skill = mt_rand(40, 92) / 100;
                    $answers = [];
                    foreach ($paper as $qi => $it) {
                        if (mt_rand(1, 100) <= 4) continue; // a few left blank
                        $right = array_search(CBCAT_BANK[$it['id']]['a'], $it['p'], true);
                        $answers[(string) $qi] = mt_rand(1, 100) <= $skill * 100 ? $right : ($right + mt_rand(1, 3)) % 4;
                    }
                    $warn = mt_rand(0, 2);
                    for ($w = 0; $w < $warn; $w++) { $v = $vtypes[array_rand($vtypes)]; $pdo->prepare('INSERT INTO cbcat_violations (applicant_id, attempt, type, message, created_at) VALUES (?, 1, ?, ?, ?)')->execute([$id, $v[0], $v[1], date('Y-m-d H:i:s', min(time() - 60, $created + 40 * 3600 + $w * 300))]); }
                    $c = cbcat_finish(['attempt' => 1, 'track' => cbcat_track($prog), 'startedAt' => $at(40), 'session' => ['paper' => $paper, 'answers' => $answers]], 'completed');
                    $c['at'] = $at(41);
                    save_step($id, 'cbcat', $c);
                    $log('cbcat_submitted', "Score {$c['score']}/100", 41);
                }
            }
            if ($reach === 5 && mt_rand(0, 1)) { // some interviews scheduled in the next days
                save_step($id, 'interview', ['status' => 'scheduled', 'slot' => date('c', strtotime('+' . mt_rand(1, 6) . ' day 11:00')), 'link' => 'https://meet.google.com/sample-link']);
                $log('interview_scheduled', 'sample', 42);
            }
            if ($reach >= 6) { save_step($id, 'interview', ['status' => 'completed', 'slot' => $at(60), 'at' => $at(61), 'rating' => (string) mt_rand(3, 5), 'notes' => 'Sample interview notes.']); $log('interview_completed', '', 61); }
            if ($reach >= 7) { $dec = ['accepted', 'accepted', 'waitlist', 'rejected'][mt_rand(0, 3)]; save_step($id, 'result', ['decision' => $dec, 'at' => $at(90)]); $log('result_published', $dec, 90); }
            $lastH = [0 => 0, 1 => 2, 2 => 20, 3 => 26, 4 => 41, 5 => 42, 6 => 61, 7 => 90][$reach];
            $pdo->prepare('UPDATE applicants SET created_at = ?, updated_at = ? WHERE id = ?')
                ->execute([date('Y-m-d H:i:s', $created), date('Y-m-d H:i:s', min(time() - 60, $created + $lastH * 3600)), $id]);
            $made++;
        }
        flash("$made sample applicants added. Remove them any time from Dashboard → Sample data.");
        redirect('index.php');
    }
    redirect('sample.php');
}

page_start('Sample data', $me);
?>
<div class="cp-pagehead"><div><h1>Sample data</h1><p class="cp-muted">Only on this computer (localhost). Not available on the live website.</p></div></div>
<div class="cp-row cp-row--2">
  <section class="cp-card">
    <h2>Add sample applicants</h2>
    <p class="cp-muted">Adds about 40 made-up applicants spread across the last 30 days and all 7 steps — with details, fees, test scores, warnings, interviews and results — so you can see how the dashboard looks with real volume. They are <b>never sent to the CRM</b> and use mobile numbers starting with 90000.</p>
    <form method="post"><?= csrf_field() ?><input type="hidden" name="do" value="add"><input type="hidden" name="seed" value="<?= random_int(1, 999999) ?>"><button class="cp-btn cp-btn--primary">Add 40 sample applicants</button></form>
  </section>
  <section class="cp-card">
    <h2>Remove sample applicants</h2>
    <p class="cp-muted">There <?= $count === 1 ? 'is' : 'are' ?> <b><?= $count ?></b> sample applicant<?= $count === 1 ? '' : 's' ?> right now. Removing them does not touch real applicants.</p>
    <form method="post" onsubmit="return confirm('Remove all sample applicants?')"><?= csrf_field() ?><input type="hidden" name="do" value="remove"><button class="cp-btn" <?= $count ? '' : 'disabled' ?>>Remove all sample applicants</button></form>
  </section>
</div>
<?php page_end();
