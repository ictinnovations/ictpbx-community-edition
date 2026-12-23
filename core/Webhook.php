<?php

namespace ICT\Core;

/**
 * Outbound webhooks: events written to an outbox, delivered by a cron worker.
 *
 * emit() is called inline by the code that causes an event (a payment, a rated call,
 * an inbound fax...). It only writes rows -- the HTTP delivery happens in
 * scripts/webhook_worker.php -- so a slow or broken receiver can never slow down or
 * fail the request that triggered the event. emit() never throws.
 *
 * Deliveries are signed: X-ICTPBX-Signature: t=<unix>,v1=<hex HMAC-SHA256 of "t.body">.
 * Failed deliveries retry on RETRY_DELAYS; a subscription that has failed continuously
 * for DISABLE_AFTER seconds is switched off and its owner emailed.
 */
class Webhook
{
  /** Events a subscription can ask for. ping is sent only by "Send test event". */
  const EVENTS = array(
    'call.completed', 'payment.received', 'balance.low', 'customer.created',
    'did.assigned', 'fax.received', 'sms.received', 'invoice.created',
  );

  /** Seconds to wait before each retry after a failed attempt. */
  const RETRY_DELAYS = array(60, 300, 1800, 7200, 21600, 43200);

  const TIMEOUT       = 10;
  const DISABLE_AFTER = 259200; // 3 days

  /**
   * Record an event and queue a delivery for every subscription that wants it.
   *
   * @param int|null $tenant_id tenant the event belongs to (null = system-wide)
   * @param string   $type      one of EVENTS (or 'ping')
   * @param array    $data      event body; numbers that are money go as strings
   * @param int|null $only_webhook_id deliver to this subscription only (ping); the
   *                  delivery is held back from the worker because the caller sends it
   * @return string|null event id, or null when nothing was recorded
   */
  public static function emit($tenant_id, $type, array $data, $only_webhook_id = null)
  {
    try {
      $tid = ($tenant_id === null) ? null : (int)$tenant_id;

      if ($only_webhook_id !== null) {
        $res = DB::query('webhook', "SELECT webhook_id FROM webhook WHERE webhook_id = %id%",
          array('id' => (int)$only_webhook_id));
      } else {
        // A tenant's own subscriptions, plus administrator subscriptions (tenant_id 0)
        // that receive every tenant's events.
        $where = ($tid === null) ? "tenant_id = 0" : "(tenant_id = $tid OR tenant_id = 0)";
        $res = DB::query('webhook', "SELECT webhook_id, events FROM webhook WHERE active = 1 AND $where");
      }
      $targets = array();
      while ($res && ($row = mysqli_fetch_assoc($res))) {
        if ($only_webhook_id !== null || self::wants($row['events'], $type)) {
          $targets[] = (int)$row['webhook_id'];
        }
      }
      if (empty($targets)) {
        return null; // nobody listens: keep the outbox empty
      }

      $event_id = 'evt_' . bin2hex(random_bytes(10));
      $payload  = json_encode(array(
        'id'          => $event_id,
        'type'        => $type,
        'created'     => gmdate('Y-m-d\TH:i:s\Z'),
        'customer_id' => ($tid === null ? null : (string)$tid),
        'data'        => $data,
      ), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

      // Escaped directly rather than through DB::query placeholders: those are replaced
      // in sequence, so placeholder-like text inside the payload could be rewritten.
      $esc = function ($v) { return mysqli_real_escape_string(DB::$link, (string)$v); };
      mysqli_query(DB::$link,
        "INSERT INTO webhook_event (event_id, tenant_id, type, payload, created)
         VALUES ('" . $esc($event_id) . "', " . ($tid === null ? 'NULL' : $tid) . ", '"
         . $esc($type) . "', '" . $esc($payload) . "', UTC_TIMESTAMP())");
      $due = ($only_webhook_id !== null) ? 'UTC_TIMESTAMP() + INTERVAL 1 HOUR' : 'UTC_TIMESTAMP()';
      foreach ($targets as $webhook_id) {
        DB::query('webhook_delivery',
          "INSERT INTO webhook_delivery (event_id, webhook_id, status, attempt, next_attempt_at, created)
           VALUES ('%event_id%', $webhook_id, 'pending', 0, $due, UTC_TIMESTAMP())",
          array('event_id' => $event_id));
      }
      return $event_id;
    } catch (\Throwable $e) {
      Corelog::log("Webhook emit $type failed: " . $e->getMessage(), Corelog::WARNING);
      return null;
    }
  }

  /** Whether a subscription's comma-separated event list includes $type. */
  public static function wants($events, $type)
  {
    $list = array_map('trim', explode(',', (string)$events));
    return in_array('*', $list, true) || in_array($type, $list, true);
  }

  /**
   * Normalise and validate an event list. Returns the comma-separated form.
   *
   * @throws CoreException 422 on an unknown event name
   */
  public static function clean_events($events)
  {
    if (is_string($events)) {
      $events = explode(',', $events);
    }
    $out = array();
    foreach ((array)$events as $e) {
      $e = trim((string)$e);
      if ($e === '') continue;
      if ($e !== '*' && !in_array($e, self::EVENTS, true)) {
        throw new CoreException(422, "Unknown event: $e");
      }
      $out[] = $e;
    }
    if (empty($out)) {
      throw new CoreException(422, 'At least one event is required');
    }
    return implode(',', array_values(array_unique($out)));
  }

  /**
   * Validate a subscriber URL: https only, and the host must resolve to public
   * addresses only, so a tenant cannot point deliveries at this server's own
   * services or the private network.
   *
   * @return array{host:string,port:int,ip:string} the address to connect to
   * @throws CoreException 422 when the URL is not allowed
   */
  public static function check_url($url)
  {
    $parts = parse_url((string)$url);
    if (empty($parts['scheme']) || strtolower($parts['scheme']) !== 'https' || empty($parts['host'])) {
      throw new CoreException(422, 'Webhook URL must be an https:// URL');
    }
    if (strlen($url) > 512) {
      throw new CoreException(422, 'Webhook URL is too long');
    }
    $host = $parts['host'];
    $port = isset($parts['port']) ? (int)$parts['port'] : 443;
    if (!in_array($port, array(443, 8443), true)) {
      throw new CoreException(422, 'Webhook URL must use port 443 or 8443');
    }
    $ips  = filter_var($host, FILTER_VALIDATE_IP) ? array($host) : (gethostbynamel($host) ?: array());
    if (empty($ips)) {
      throw new CoreException(422, "Webhook host $host does not resolve");
    }
    // Publicly routable addresses only (GLOBAL_RANGE also excludes CGNAT, benchmark and
    // other special ranges), and never this server itself.
    $flags = defined('FILTER_FLAG_GLOBAL_RANGE') ? FILTER_FLAG_GLOBAL_RANGE
                                                 : (FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE);
    $own = self::own_addresses();
    foreach ($ips as $ip) {
      if (!filter_var($ip, FILTER_VALIDATE_IP, $flags) || in_array($ip, $own, true)) {
        throw new CoreException(422, 'Webhook URL must not point to a private or reserved address, or to this server');
      }
    }
    return array('host' => $host, 'port' => $port, 'ip' => $ips[0]);
  }

  /** IPv4 addresses of this server (hostname, configured web host, the request's address). */
  private static function own_addresses()
  {
    $names = array(gethostname(), (string)Conf::get('website:host', ''), (string)Conf::get('domain:name', ''));
    $ips   = array();
    foreach (array_filter($names) as $n) {
      foreach ((filter_var($n, FILTER_VALIDATE_IP) ? array($n) : (gethostbynamel($n) ?: array())) as $ip) {
        $ips[] = $ip;
      }
    }
    if (!empty($_SERVER['SERVER_ADDR'])) {
      $ips[] = $_SERVER['SERVER_ADDR'];
    }
    return array_values(array_unique($ips));
  }

  /** Signature header value for a body sent at $time. */
  public static function signature($secret, $body, $time)
  {
    return 't=' . $time . ',v1=' . hash_hmac('sha256', $time . '.' . $body, $secret);
  }

  /** New random signing secret. */
  public static function new_secret()
  {
    return 'whsec_' . bin2hex(random_bytes(24));
  }

  /**
   * Deliver every due delivery. Called by the worker every minute.
   *
   * @return array{sent:int,failed:int}
   */
  public static function deliver_due($limit = 200)
  {
    $sent = 0; $failed = 0;
    $res = DB::query('webhook_delivery',
      "SELECT delivery_id FROM webhook_delivery
        WHERE status = 'pending' AND next_attempt_at <= UTC_TIMESTAMP()
        ORDER BY next_attempt_at LIMIT " . (int)$limit);
    $ids = array();
    while ($res && ($row = mysqli_fetch_assoc($res))) {
      $ids[] = (int)$row['delivery_id'];
    }
    foreach ($ids as $id) {
      if (self::deliver($id)) { $sent++; } else { $failed++; }
    }
    return array('sent' => $sent, 'failed' => $failed);
  }

  /**
   * Attempt one delivery now and record the outcome. A delivery for a disabled
   * subscription is cancelled instead, unless $force (a test event).
   *
   * @return bool true on a 2xx response
   */
  public static function deliver($delivery_id, $force = false)
  {
    $res = DB::query('webhook_delivery',
      "SELECT d.delivery_id, d.attempt, d.webhook_id, e.payload, w.url, w.secret, w.active,
              w.failing_since, w.tenant_id
         FROM webhook_delivery d
         JOIN webhook_event e ON e.event_id = d.event_id
         JOIN webhook w ON w.webhook_id = d.webhook_id
        WHERE d.delivery_id = " . (int)$delivery_id);
    $row = $res ? mysqli_fetch_assoc($res) : null;
    if (!$row) {
      return false;
    }
    if (!$force && (int)$row['active'] !== 1) {
      DB::query('webhook_delivery', "UPDATE webhook_delivery SET status = 'cancelled', next_attempt_at = NULL,
        error = 'Webhook disabled' WHERE delivery_id = " . (int)$delivery_id);
      return false;
    }
    $attempt = (int)$row['attempt'] + 1;

    $code = 0; $error = ''; $ms = 0;
    try {
      $target = self::check_url($row['url']);
      $time   = time();
      $body   = $row['payload'];
      $received = 0;
      $ch     = curl_init($row['url']);
      curl_setopt_array($ch, array(
        CURLOPT_POST           => true,
        CURLOPT_POSTFIELDS     => $body,
        // The reply body is not used: read at most 64 KB of it, then stop.
        CURLOPT_WRITEFUNCTION  => function ($ch, $chunk) use (&$received) {
          $received += strlen($chunk);
          return $received > 65536 ? 0 : strlen($chunk);
        },
        CURLOPT_TIMEOUT        => self::TIMEOUT,
        CURLOPT_CONNECTTIMEOUT => 5,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_PROTOCOLS      => CURLPROTO_HTTPS,
        // Connect to the address check_url() approved, so a DNS answer that changes
        // between the check and the connection cannot redirect the request inward.
        CURLOPT_RESOLVE        => array($target['host'] . ':' . $target['port'] . ':' . $target['ip']),
        CURLOPT_HTTPHEADER     => array(
          'Content-Type: application/json',
          'User-Agent: ICTPBX-Webhooks/1.0',
          'X-ICTPBX-Signature: ' . self::signature($row['secret'], $body, $time),
          'X-ICTPBX-Delivery: ' . (int)$row['delivery_id'],
        ),
      ));
      $start = microtime(true);
      curl_exec($ch);
      $ms    = (int)round((microtime(true) - $start) * 1000);
      $code  = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
      $error = ($received > 65536) ? '' : curl_error($ch);
      curl_close($ch);
    } catch (\Throwable $e) {
      $error = $e->getMessage();
    }

    $ok = ($code >= 200 && $code < 300);
    $err_sql = substr((string)$error, 0, 255);

    if ($ok) {
      $status = 'success'; $next = 'NULL';
    } else if ($attempt > count(self::RETRY_DELAYS)) {
      $status = 'failed'; $next = 'NULL';
    } else {
      $status = 'pending';
      $next   = 'UTC_TIMESTAMP() + INTERVAL ' . self::RETRY_DELAYS[$attempt - 1] . ' SECOND';
    }
    DB::query('webhook_delivery',
      "UPDATE webhook_delivery
          SET status = '$status', attempt = $attempt, next_attempt_at = $next,
              last_attempt_at = UTC_TIMESTAMP(), response_code = " . ($code ?: 'NULL') . ",
              duration_ms = $ms, error = '%error%'
        WHERE delivery_id = " . (int)$delivery_id,
      array('error' => $ok ? '' : ($err_sql !== '' ? $err_sql : "HTTP $code")));

    self::track_health((int)$row['webhook_id'], $ok, $row);
    return $ok;
  }

  /**
   * Remember when a subscription started failing; switch it off and tell its owner
   * once it has failed continuously for DISABLE_AFTER.
   */
  private static function track_health($webhook_id, $ok, $row)
  {
    if ($ok) {
      if (!empty($row['failing_since'])) {
        DB::query('webhook', "UPDATE webhook SET failing_since = NULL WHERE webhook_id = $webhook_id");
      }
      return;
    }
    if (empty($row['failing_since'])) {
      DB::query('webhook', "UPDATE webhook SET failing_since = UTC_TIMESTAMP() WHERE webhook_id = $webhook_id");
      return;
    }
    if ((int)$row['active'] === 1 && strtotime($row['failing_since'] . ' UTC') < time() - self::DISABLE_AFTER) {
      DB::query('webhook', "UPDATE webhook SET active = 0 WHERE webhook_id = $webhook_id");
      Corelog::log("Webhook $webhook_id disabled after 3 days of failed deliveries", Corelog::WARNING);
      self::notify_disabled($webhook_id, $row);
    }
  }

  private static function notify_disabled($webhook_id, $row)
  {
    try {
      $tid = (int)$row['tenant_id'];
      $res = DB::query('tenant', "SELECT email, company FROM tenant WHERE tenant_id = " . ($tid ?: 1));
      $t   = $res ? mysqli_fetch_assoc($res) : null;
      if (!$t || empty($t['email'])) return;
      $url = htmlspecialchars($row['url']);
      Notification::send($t['email'], 'Webhook disabled after repeated failures',
        '<p>Dear ' . htmlspecialchars((string)$t['company']) . ',</p>'
        . "<p>Deliveries to your webhook <b>$url</b> have failed for 3 days, so it has been disabled.</p>"
        . '<p>Fix the receiver, then re-enable it on the Webhooks page in the portal.</p>');
    } catch (\Throwable $e) {
      Corelog::log('Webhook disable notice failed: ' . $e->getMessage(), Corelog::WARNING);
    }
  }

  /** Delete delivery history, events and API logs past their retention. */
  public static function purge()
  {
    DB::query('webhook_delivery', "DELETE FROM webhook_delivery WHERE status <> 'pending' AND created < UTC_TIMESTAMP() - INTERVAL 30 DAY LIMIT 5000");
    DB::query('webhook_event', "DELETE FROM webhook_event WHERE created < UTC_TIMESTAMP() - INTERVAL 30 DAY
      AND event_id NOT IN (SELECT event_id FROM webhook_delivery WHERE status = 'pending') LIMIT 5000");
    DB::query('api_request_log', "DELETE FROM api_request_log WHERE created < UTC_TIMESTAMP() - INTERVAL 90 DAY LIMIT 5000");
    DB::query('api_idempotency', "DELETE FROM api_idempotency WHERE created < UTC_TIMESTAMP() - INTERVAL 1 DAY LIMIT 5000");
  }
}
