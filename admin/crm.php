<?php
/* All CRM lead pushes, with retry for failed ones. */
declare(strict_types=1);
require __DIR__ . '/_inc.php';
$me = require_admin();

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    csrf_check();
    if (($_POST['do'] ?? '') === 'retry_all') {
        $ids = db()->query('SELECT id FROM crm_leads WHERE ok = 0 ORDER BY id LIMIT 50')->fetchAll(PDO::FETCH_COLUMN);
        $ok = 0;
        foreach ($ids as $lid) if (crm_send((int) $lid)) $ok++;
        log_activity(null, 'crm_retry_all', "$ok of " . count($ids) . ' sent', (int) $me['id']);
        flash("$ok of " . count($ids) . ' leads sent.', $ok === count($ids) ? 'ok' : 'err');
    }
    redirect('crm.php' . (!empty($_GET['failed']) ? '?failed=1' : ''));
}

$failedOnly = !empty($_GET['failed']);
$rows = db()->query('SELECT l.*, a.name, a.phone FROM crm_leads l JOIN applicants a ON a.id = l.applicant_id ' . ($failedOnly ? 'WHERE l.ok = 0 ' : '') . 'ORDER BY l.id DESC LIMIT 300')->fetchAll();
$sum = db()->query("SELECT COUNT(*) total, SUM(ok = 1) sent, SUM(ok = 0) failed, SUM(created_at >= CURDATE()) today, MAX(CASE WHEN ok = 1 THEN updated_at END) last_ok FROM crm_leads")->fetch();
$fails = (int) $sum['failed'];
$on = !empty(cfg('crm.enabled'));

page_start('CRM leads', $me);
?>
<div class="cp-pagehead">
  <div><h1>CRM leads</h1><p class="cp-muted">Every applicant is sent to ExtraaEdge when they sign up and again when they submit Student Details. Failed sends are retried automatically.</p></div>
  <div class="cp-pagehead-actions">
    <a class="cp-btn" href="crm.php<?= $failedOnly ? '' : '?failed=1' ?>"><?= $failedOnly ? 'Show all' : "Show not sent ($fails)" ?></a>
    <?php if ($fails): ?><form method="post"><?= csrf_field() ?><input type="hidden" name="do" value="retry_all"><button class="cp-btn cp-btn--primary">Retry not sent</button></form><?php endif; ?>
  </div>
</div>
<?php if (!$on): ?><div class="cp-flash cp-flash--err">Sending to the CRM is turned OFF in config/env.php — new leads are saved here but not sent.</div><?php endif; ?>

<section class="cp-kpis">
  <div class="cp-kpi"><small>Leads sent</small><b><?= (int) $sum['sent'] ?></b><span>of <?= (int) $sum['total'] ?> in total</span></div>
  <div class="cp-kpi"><small>Not sent yet</small><b class="<?= $fails ? 'cp-no' : '' ?>"><?= $fails ?></b><span><?= $fails ? 'retried automatically' : 'everything reached the CRM' ?></span></div>
  <div class="cp-kpi"><small>Created today</small><b><?= (int) $sum['today'] ?></b><span>sign-ups and student details</span></div>
  <div class="cp-kpi"><small>Last successful send</small><b style="font-size:1.25rem"><?= h($sum['last_ok'] ? ago($sum['last_ok']) : '—') ?></b><span><?= $on ? 'CRM sending is ON' : 'CRM sending is OFF' ?></span></div>
</section>

<div class="cp-card cp-table-wrap">
<table class="cp-table cp-table--list">
  <thead><tr><th>Applicant</th><th>Sent at stage</th><th>Status</th><th>CRM reply</th><th class="cp-num">Tries</th><th>Created</th></tr></thead>
  <tbody>
  <?php if (!$rows): ?><tr><td colspan="6" class="cp-empty"><?= $failedOnly ? 'No failed leads — everything reached the CRM.' : 'No leads yet. They appear here as soon as someone signs up.' ?></td></tr><?php endif; ?>
  <?php foreach ($rows as $r): ?>
    <tr data-href="applicant.php?id=<?= (int) $r['applicant_id'] ?>">
      <td><div class="cp-who"><span class="cp-avatar"><?= h(initials($r['name'])) ?></span><span><a href="applicant.php?id=<?= (int) $r['applicant_id'] ?>"><b><?= h($r['name']) ?></b></a><small><?= h($r['phone']) ?></small></span></div></td>
      <td><?= h(['signup' => 'Sign-up', 'details' => 'Student details'][$r['stage']] ?? ucfirst($r['stage'])) ?></td>
      <td><span class="cp-pill <?= $r['ok'] ? 'cp-pill--ok' : 'cp-pill--err' ?>"><?= $r['ok'] ? '✓ Sent' : 'Not sent' ?></span></td>
      <td><small><?= h(mb_strimwidth((string) $r['response'], 0, 120, '…')) ?></small></td>
      <td class="cp-num"><?= (int) $r['attempts'] ?></td>
      <td class="cp-nowrap"><?= h(dt($r['created_at'], 'd M, g:i A')) ?></td>
    </tr>
  <?php endforeach; ?>
  </tbody>
</table>
</div>
<?php page_end();
