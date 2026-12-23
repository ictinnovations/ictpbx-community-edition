<?php

namespace ICT\Core;

/**
 * Shapes database rows into the Integration API v1 resources. Used by the v1 endpoints
 * and by webhook payloads, so an object looks the same wherever an integration meets it.
 *
 * Conventions: ids as strings, times ISO 8601 UTC, money as 4-decimal strings with a
 * currency, phone numbers as digits.
 */
class V1Format
{
  public static function currency()
  {
    return strtoupper((string)Conf::get('billing:currency', 'USD'));
  }

  public static function money($v)
  {
    return number_format((float)$v, 4, '.', '');
  }

  /** Server times are UTC (php date.timezone and MariaDB both run in UTC). */
  public static function time($v)
  {
    if ($v === null || $v === '' || strpos((string)$v, '0000-00-00') === 0) {
      return null;
    }
    if (is_numeric($v)) {
      return gmdate('Y-m-d\TH:i:s\Z', (int)$v);
    }
    $ts = strtotime($v . ' UTC');
    return $ts === false ? null : gmdate('Y-m-d\TH:i:s\Z', $ts);
  }

  public static function id($v)
  {
    return ($v === null || $v === '') ? null : (string)$v;
  }

  public static function call(array $r)
  {
    return array(
      'id'            => self::id($r['id']),
      'customer_id'   => self::id($r['tenant_id'] ?? null),
      'direction'     => $r['direction'] ?? null,
      'from'          => (string)($r['caller_number'] ?? ''),
      'to'            => (string)($r['destination'] ?? ''),
      'start_time'    => self::time($r['start_time'] ?? null),
      'answer_time'   => self::time($r['answer_time'] ?? null),
      'end_time'      => self::time($r['end_time'] ?? null),
      'duration'      => (int)($r['duration'] ?? 0),
      'billsec'       => (int)($r['billsec'] ?? 0),
      'hangup_cause'  => $r['hangup_cause'] ?? null,
      'rated_seconds' => isset($r['rated_seconds']) ? (int)$r['rated_seconds'] : null,
      'free_seconds'  => isset($r['free_seconds']) ? (int)$r['free_seconds'] : null,
      'destination'   => ($r['destination_prefix'] ?? null) === null ? null : array(
        'prefix' => (string)$r['destination_prefix'],
        'name'   => $r['destination_name'] ?? null,
      ),
      'rate_id'       => self::id($r['rate_id'] ?? null),
      'cost'          => ($r['cost'] ?? null) === null ? null : self::money($r['cost']),
      'currency'      => self::currency(),
      'rate_status'   => $r['rate_status'] ?? null,
    );
  }

  public static function customer(array $t)
  {
    return array(
      'id'         => self::id($t['tenant_id']),
      'company'    => $t['company'] ?? null,
      'first_name' => $t['first_name'] ?? null,
      'last_name'  => $t['last_name'] ?? null,
      'email'      => $t['email'] ?? null,
      'phone'      => isset($t['phone']) ? (string)$t['phone'] : null,
      'address'    => $t['address'] ?? null,
      'country_id' => self::id($t['country_id'] ?? null),
      'active'     => (int)($t['active'] ?? 0) === 1,
      'balance'    => self::money($t['credit'] ?? 0),
      'currency'   => self::currency(),
      'outbound_caller_id' => !empty($t['outbound_caller_id']) ? (string)$t['outbound_caller_id'] : null,
      'max_concurrent_calls' => (int)($t['max_concurrent_calls'] ?? 0),
    );
  }

  public static function user(array $u)
  {
    $roles = array(2 => 'admin', 3 => 'customer_admin', 4 => 'user');
    $role  = isset($u['role_id']) ? ($roles[(int)$u['role_id']] ?? 'user') : null;
    return array(
      'id'          => self::id($u['usr_id'] ?? ($u['user_id'] ?? null)),
      'customer_id' => self::id($u['tenant_id'] ?? null),
      'username'    => $u['username'] ?? null,
      'email'       => $u['email'] ?? null,
      'first_name'  => $u['first_name'] ?? null,
      'last_name'   => $u['last_name'] ?? null,
      'phone'       => isset($u['phone']) ? (string)$u['phone'] : null,
      'role'        => $role,
      'active'      => (int)($u['active'] ?? 0) === 1,
    );
  }

  public static function extension(array $e, $customer_id = null)
  {
    $bool = function ($v) { return $v === true || $v === 't' || $v === 'true' || $v === 1 || $v === '1'; };
    return array(
      'id'                 => (string)$e['extension_uuid'],
      'customer_id'        => self::id($customer_id),
      'extension'          => (string)$e['extension'],
      'name'               => $e['effective_caller_id_name'] ?? null,
      'outbound_caller_id' => !empty($e['outbound_caller_id_number']) ? (string)$e['outbound_caller_id_number'] : null,
      'call_timeout'       => (int)($e['call_timeout'] ?? 0),
      'enabled'            => $bool($e['enabled'] ?? false),
      'description'        => $e['description'] ?? null,
    );
  }

  public static function did(array $d)
  {
    return array(
      'id'          => self::id($d['account_id']),
      'customer_id' => self::id($d['tenant_id'] ?? null),
      'number'      => (string)$d['phone'],
      'label'       => $d['first_name'] ?? null,
      'active'      => (int)($d['active'] ?? 0) === 1,
    );
  }

  public static function payment(array $p)
  {
    return array(
      'id'          => self::id($p['payment_id']),
      'customer_id' => self::id($p['tenant_id'] ?? null),
      'amount'      => self::money($p['paid_amount'] ?? 0),
      'currency'    => self::currency(),
      'type'        => $p['type'] ?? null,
      'description' => $p['description'] ?? null,
      'paid_date'   => $p['paid_date'] ?? null,
      'created'     => self::time($p['date_created'] ?? null),
    );
  }

  public static function webhook(array $w, $with_secret = false)
  {
    $out = array(
      'id'            => self::id($w['webhook_id']),
      'customer_id'   => ((int)$w['tenant_id'] === 0) ? null : self::id($w['tenant_id']),
      'url'           => $w['url'],
      'description'   => $w['description'] ?? null,
      'events'        => array_values(array_filter(explode(',', (string)$w['events']))),
      'active'        => (int)$w['active'] === 1,
      'failing_since' => self::time($w['failing_since'] ?? null),
      'created'       => self::time($w['created'] ?? null),
    );
    if ($with_secret) {
      $out['secret'] = $w['secret'];
    }
    return $out;
  }

  public static function delivery(array $d)
  {
    return array(
      'id'              => self::id($d['delivery_id']),
      'event_id'        => $d['event_id'],
      'event_type'      => $d['type'] ?? null,
      'status'          => $d['status'],
      'attempts'        => (int)$d['attempt'],
      'response_code'   => $d['response_code'] === null ? null : (int)$d['response_code'],
      'duration_ms'     => $d['duration_ms'] === null ? null : (int)$d['duration_ms'],
      'error'           => ($d['error'] ?? '') === '' ? null : $d['error'],
      'next_attempt_at' => self::time($d['next_attempt_at'] ?? null),
      'last_attempt_at' => self::time($d['last_attempt_at'] ?? null),
      'created'         => self::time($d['created'] ?? null),
    );
  }
}
