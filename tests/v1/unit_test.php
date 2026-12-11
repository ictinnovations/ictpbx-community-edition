<?php
/**
 * Unit tests for the parts of call rating and webhooks that need no database:
 * interval rounding, pricing, number normalisation, signatures and URL screening.
 *
 *   php /usr/ictcore/tests/v1/unit_test.php      (exit code 0 = all passed)
 */

use ICT\Core\CallRating;
use ICT\Core\CoreException;
use ICT\Core\Webhook;

chdir(dirname(dirname(dirname(__FILE__))) . DIRECTORY_SEPARATOR . 'core');
include_once "Core.php";

$failed = 0; $passed = 0;
function check($name, $got, $want) {
  global $failed, $passed;
  if ($got === $want) { $passed++; return; }
  $failed++;
  echo "FAIL $name: got " . var_export($got, true) . ", want " . var_export($want, true) . "\n";
}

// 60/60 billing: 1 s -> 60, 61 s -> 120; 30/6: 31 s -> 36; free-under: 5 s with unit_free 6 -> 0
$r6060 = array('unit_first_block' => 60, 'unit_increment' => 60, 'unit_free' => 0,
               'unit_billing_block' => 60, 'unit_block_rate' => '0.0200', 'cost_connection' => '0', 'cost_minimum' => '0');
$r306  = array_merge($r6060, array('unit_first_block' => 30, 'unit_increment' => 6));
check('60/60 1s',   CallRating::rated_seconds(1, $r6060), 60);
check('60/60 60s',  CallRating::rated_seconds(60, $r6060), 60);
check('60/60 61s',  CallRating::rated_seconds(61, $r6060), 120);
check('30/6 10s',   CallRating::rated_seconds(10, $r306), 30);
check('30/6 31s',   CallRating::rated_seconds(31, $r306), 36);
check('30/6 37s',   CallRating::rated_seconds(37, $r306), 42);
check('0s',         CallRating::rated_seconds(0, $r306), 0);
check('free under', CallRating::rated_seconds(5, array_merge($r306, array('unit_free' => 6))), 0);
check('1/1 per-second', CallRating::rated_seconds(47, array_merge($r6060, array('unit_first_block' => 1, 'unit_increment' => 1))), 47);
check('first block 0 treated as 1', CallRating::rated_seconds(3, array_merge($r6060, array('unit_first_block' => 0, 'unit_increment' => 0))), 3);

// price = connection + rated minutes * rate (per minute), floored at the minimum; free seconds pro rata
check('price 120s @0.02/min', CallRating::price(120, 0, $r6060), 0.04);
check('price fully free',     CallRating::price(120, 120, $r6060), 0.0);
check('price half free',      CallRating::price(120, 60, $r6060), 0.02);
check('price connection',     CallRating::price(60, 0, array_merge($r6060, array('cost_connection' => '0.10'))), 0.12);
check('price minimum',        CallRating::price(60, 0, array_merge($r6060, array('cost_minimum' => '0.05'))), 0.05);
check('billing block ignored', CallRating::price(60, 0, array_merge($r6060, array('unit_billing_block' => 1))), 0.02);
check('per-second rounding',   CallRating::price(61, 0, array_merge($r6060, array('unit_block_rate' => '0.0600'))), 0.061);
check('price nothing rated',  CallRating::price(0, 0, $r6060), 0.0);

// normalisation without a tenant (no home-country lookup)
check('plus',      CallRating::normalize('+44 20 7946 0000'), '442079460000');
check('00 exit',   CallRating::normalize('00442079460000'), '442079460000');
check('011 exit',  CallRating::normalize('011442079460000'), '442079460000');
check('digits',    CallRating::normalize('12125550100'), '12125550100');
check('feature',   CallRating::normalize('*99'), '99');

// longest-prefix match
$rates = array(
  array('rate_id' => 1, 'prefix' => '',     'name' => 'any'),
  array('rate_id' => 2, 'prefix' => '1',    'name' => 'nanp'),
  array('rate_id' => 3, 'prefix' => '1212', 'name' => 'nyc'),
  array('rate_id' => 4, 'prefix' => '44',   'name' => 'uk'),
);
$best = function ($number) use ($rates) { return CallRating::match_rate($rates, $number)['rate_id']; };
check('prefix nyc',      $best('12125550100'), 3);
check('prefix nanp',     $best('13105550100'), 2);
check('prefix uk',       $best('442079460000'), 4);
check('prefix wildcard', $best('923001234567'), 1);
check('no wildcard, no match', CallRating::match_rate(array_slice($rates, 1), '923001234567'), null);

// webhook signature: t=<time>,v1=hmac_sha256("<time>.<body>", secret)
check('signature', Webhook::signature('whsec_test', '{"a":1}', 1700000000),
      't=1700000000,v1=' . hash_hmac('sha256', '1700000000.{"a":1}', 'whsec_test'));
check('secret prefix', strpos(Webhook::new_secret(), 'whsec_'), 0);

// URL screening: https only, no private / loopback / link-local targets
foreach (array('http://example.com/x', 'https://127.0.0.1/x', 'https://10.0.0.5/x', 'https://192.168.1.1/x',
               'https://169.254.169.254/latest', 'ftp://example.com/', 'not a url') as $bad) {
  $refused = false;
  try { Webhook::check_url($bad); } catch (CoreException $e) { $refused = ($e->getCode() == 422); }
  check("refuse $bad", $refused, true);
}
check('allow public ip', Webhook::check_url('https://8.8.8.8/hook')['ip'], '8.8.8.8');

// event lists
check('events clean', Webhook::clean_events(array('payment.received', 'call.completed', 'payment.received')),
      'payment.received,call.completed');
check('wants *',     Webhook::wants('*', 'fax.received'), true);
check('wants list',  Webhook::wants('payment.received,balance.low', 'balance.low'), true);
check('wants not',   Webhook::wants('payment.received', 'balance.low'), false);
$refused = false;
try { Webhook::clean_events(array('nope.event')); } catch (CoreException $e) { $refused = true; }
check('unknown event refused', $refused, true);

echo "unit_test: $passed passed, $failed failed\n";
exit($failed ? 1 : 0);
