<?php
/**
 * webhook_worker.php — delivers queued webhook events. Run every minute by cron
 * (/etc/cron.d/ictcore-webhooks, as the ictcore user). Once an hour it also purges
 * delivery history, events and API logs past their retention.
 */

use ICT\Core\Corelog;
use ICT\Core\Webhook;

chdir(dirname(dirname(__FILE__)) . DIRECTORY_SEPARATOR . 'core');
include_once "Core.php";

// One worker at a time: a slow receiver can hold a run past the next minute.
$lock = fopen('/usr/ictcore/cache/webhook_worker.lock', 'c');
if (!$lock || !flock($lock, LOCK_EX | LOCK_NB)) {
  exit(0);
}

try {
  $total = array('sent' => 0, 'failed' => 0);
  $deadline = time() + 50;
  do {
    $r = Webhook::deliver_due(200);
    $total['sent']   += $r['sent'];
    $total['failed'] += $r['failed'];
  } while (($r['sent'] + $r['failed']) === 200 && time() < $deadline);

  if ((int)date('i') === 0) {
    Webhook::purge();
  }
  if ($total['sent'] || $total['failed']) {
    echo date('c') . " webhook_worker: sent {$total['sent']}, failed {$total['failed']}\n";
  }
} catch (\Throwable $e) {
  Corelog::log('webhook_worker failed: ' . $e->getMessage(), Corelog::ERROR);
  fwrite(STDERR, 'webhook_worker failed: ' . $e->getMessage() . "\n");
}

flock($lock, LOCK_UN);
exit(0);
