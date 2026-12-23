<?php

namespace ICT\Core;

use Jacwright\RestServer\RestException;

/**
 * Base class for the Integration API v1 (/api/v1/...).
 *
 * v1 is a published contract for third-party systems, kept apart from the portal's own
 * endpoints so the UI can change freely. Every v1 class extends this one and calls
 * v1_authorize() with the scope it needs.
 *
 * Access: administrators and customer (tenant) admins only. Through an API key the key
 * must carry the scope; a key made before v1 carries none and is refused. Through a
 * portal session (Bearer JWT) the user's role decides, as in the portal.
 *
 * Every v1 request gets an X-Request-Id and a row in api_request_log.
 */
class ApiV1 extends Api
{
  const SCOPES = array(
    'customers:read', 'customers:write', 'pbx:read', 'pbx:write', 'cdr:read',
    'usage:read', 'payments:write', 'plans:write', 'webhooks:manage',
  );

  const MAX_LIMIT     = 500;
  const DEFAULT_LIMIT = 50;

  /** @var string|null id of the current request, also used in error bodies */
  public static $request_id = null;
  /** @var string|null error type for the error about to be thrown, when more specific than the status */
  public static $error_type = null;
  private static $started   = null;

  public function __construct()
  {
    if (self::$request_id === null) {
      self::$request_id = 'req_' . bin2hex(random_bytes(8));
      self::$started    = microtime(true);
      header('X-Request-Id: ' . self::$request_id);
      register_shutdown_function(array(__CLASS__, 'log_request'));
    }
  }

  /**
   * Unlike the portal endpoints, a failed v1 login is reported through
   * Api::send_error, so it carries the same error shape as every other v1 error.
   */
  public function authenticate($credentials, $auth_type)
  {
    try {
      $ok = parent::authenticate($credentials, $auth_type);
    } catch (RestException $e) {
      throw new CoreException($e->getCode(), $e->getMessage());
    }
    if (!$ok) {
      throw new CoreException(401, 'Missing or invalid credentials');
    }
    return true;
  }

  /**
   * Gate a v1 call.
   *
   * @param string $scope one of SCOPES
   * @throws CoreException 403 when the caller may not use v1 or lacks the scope
   */
  protected function v1_authorize($scope)
  {
    if (empty($this->oUser)) {
      throw new CoreException(401, 'Missing or invalid credentials');
    }
    if (!can_access('super_admin') && (string)$this->oUser->is_tenant !== '1') {
      throw new CoreException(403, 'The Integration API is available to administrators and customer admins only');
    }
    if (ApiKey::is_key_auth()) {
      $scopes = ApiKey::current_scopes();
      if (!in_array($scope, $scopes, true)) {
        self::$error_type = 'insufficient_scope';
        throw new CoreException(403, "This API key lacks the $scope scope");
      }
    }
    return true;
  }

  /** True for an administrator acting across all customers (not pinned to one). */
  protected function is_global_admin()
  {
    return can_access('super_admin') && ApiKey::current_pin() === null;
  }

  /**
   * The one customer the caller is confined to, or null for an unpinned administrator.
   */
  protected function scope_tenant()
  {
    if (can_access('super_admin')) {
      return ApiKey::current_pin();
    }
    return (int)$this->oUser->tenant_id;
  }

  /** 404 (not 403) for a customer outside the caller's reach, so ids are not probed. */
  protected function assert_customer($tenant_id)
  {
    $scope = $this->scope_tenant();
    if ($tenant_id === null || ($scope !== null && (int)$tenant_id !== (int)$scope)) {
      throw new CoreException(404, 'Not found');
    }
  }

  /**
   * Customer a write applies to: the caller's own, or for an administrator the
   * customer_id in the request.
   */
  protected function target_customer($data)
  {
    $scope = $this->scope_tenant();
    if ($scope !== null) {
      if (isset($data['customer_id']) && (int)$data['customer_id'] !== (int)$scope) {
        throw new CoreException(404, 'Not found');
      }
      return (int)$scope;
    }
    if (empty($data['customer_id'])) {
      throw new CoreException(422, 'customer_id is required');
    }
    $tid = (int)$data['customer_id'];
    if (!DB::query_result('tenant', "SELECT tenant_id FROM tenant WHERE tenant_id = $tid", 'tenant_id')) {
      throw new CoreException(404, 'Customer not found');
    }
    return $tid;
  }

  /**
   * The request body as an array. A body that is not a JSON object (empty, a string,
   * a list) is refused here rather than failing deep inside a handler.
   */
  protected function body($data)
  {
    if (!is_array($data) || ($data !== array() && array_keys($data) === range(0, count($data) - 1))) {
      throw new CoreException(400, 'The request body must be a JSON object');
    }
    return $data;
  }

  protected function limit($query)
  {
    $l = isset($query['limit']) ? (int)$query['limit'] : self::DEFAULT_LIMIT;
    if ($l < 1 || $l > self::MAX_LIMIT) {
      throw new CoreException(422, 'limit must be between 1 and ' . self::MAX_LIMIT);
    }
    return $l;
  }

  /** Decode a cursor into the last id of the previous page (0 for the first page). */
  protected function cursor($query)
  {
    if (empty($query['cursor'])) {
      return 0;
    }
    $v = json_decode(base64_decode(strtr((string)$query['cursor'], '-_', '+/'), true), true);
    if (!is_array($v) || !isset($v['after'])) {
      throw new CoreException(422, 'Invalid cursor');
    }
    return $v['after'];
  }

  /**
   * Build a page from rows fetched with LIMIT limit+1, keyed in ascending order.
   *
   * @param array    $rows   raw rows, one more than $limit when another page exists
   * @param string   $key    column the cursor follows
   * @param callable $format row => resource
   */
  protected function page(array $rows, $limit, $key, callable $format)
  {
    $more = count($rows) > $limit;
    if ($more) {
      $rows = array_slice($rows, 0, $limit);
    }
    $next = null;
    if ($more && !empty($rows)) {
      $last = end($rows);
      $next = rtrim(strtr(base64_encode(json_encode(array('after' => $last[$key]))), '+/', '-_'), '=');
    }
    return array('data' => array_map($format, $rows), 'next_cursor' => $next);
  }

  /** ISO 8601 / date string from a query parameter as a UTC 'Y-m-d H:i:s', or null. */
  protected function query_time($query, $name)
  {
    if (!isset($query[$name]) || $query[$name] === '') {
      return null;
    }
    $ts = strtotime((string)$query[$name]);
    if ($ts === false) {
      throw new CoreException(422, "$name must be an ISO 8601 date or time");
    }
    return gmdate('Y-m-d H:i:s', $ts);
  }

  protected function created($body)
  {
    http_response_code(201);
    return $body;
  }

  /**
   * Run a POST at most once per Idempotency-Key (24 hours). A retry with the same key
   * and body gets the first response; the same key with a different body is refused.
   *
   * @param array    $data     request body
   * @param callable $action   performs the request, returns the response body
   * @param bool     $required refuse requests without a key
   */
  protected function idempotent($data, callable $action, $required = false)
  {
    $key = isset($_SERVER['HTTP_IDEMPOTENCY_KEY']) ? trim((string)$_SERVER['HTTP_IDEMPOTENCY_KEY']) : '';
    if ($key === '') {
      if ($required) {
        throw new CoreException(422, 'An Idempotency-Key header is required for this request');
      }
      return $action();
    }
    if (strlen($key) > 128) {
      throw new CoreException(422, 'Idempotency-Key must be 128 characters or less');
    }
    $owner = ApiKey::current_id() !== null ? 'k' . ApiKey::current_id() : 'u' . (int)$this->oUser->user_id;
    $hash  = hash('sha256', $_SERVER['REQUEST_METHOD'] . ' ' . $_SERVER['REQUEST_URI'] . ' ' . json_encode($data));
    $esc = function ($v) { return mysqli_real_escape_string(DB::$link, (string)$v); };
    $who = "owner = '" . $esc($owner) . "' AND idem_key = '" . $esc($key) . "'";

    // Reserve the key first (status 0 = in progress). The unique (owner, idem_key) index
    // makes this the lock: of two parallel requests, only one inserts and runs.
    mysqli_query(DB::$link,
      "INSERT IGNORE INTO api_idempotency (owner, idem_key, request_hash, status, response, created)
       VALUES ('" . $esc($owner) . "', '" . $esc($key) . "', '" . $esc($hash) . "', 0, NULL, UTC_TIMESTAMP())");
    if (mysqli_affected_rows(DB::$link) !== 1) {
      $res  = mysqli_query(DB::$link, "SELECT request_hash, status, response FROM api_idempotency WHERE $who");
      $prev = $res ? mysqli_fetch_assoc($res) : null;
      if ($prev && $prev['request_hash'] !== $hash) {
        self::$error_type = 'idempotency_key_reused';
        throw new CoreException(422, 'This Idempotency-Key was already used with a different request');
      }
      if (!$prev || (int)$prev['status'] === 0) {
        throw new CoreException(409, 'A request with this Idempotency-Key is still being processed');
      }
      http_response_code((int)$prev['status']);
      header('Idempotent-Replayed: true');
      return json_decode($prev['response'], true);
    }

    try {
      $body = $action();
    } catch (\Throwable $e) {
      // Nothing was done: free the key so the client can retry.
      mysqli_query(DB::$link, "DELETE FROM api_idempotency WHERE $who AND status = 0");
      throw $e;
    }
    $status = http_response_code() ?: 200;
    mysqli_query(DB::$link,
      "UPDATE api_idempotency SET status = " . (int)$status . ", response = '" . $esc(json_encode($body)) . "'
        WHERE $who");
    return $body;
  }

  /** Shutdown hook: one api_request_log row per v1 request. */
  public static function log_request()
  {
    try {
      if (empty(DB::$link)) return;
      $user   = null; $tenant = null;
      if (class_exists('\ICT\Core\Session')) {
        $session = Session::get_instance();
        if (!empty($session->user)) {
          $user   = (int)$session->user->user_id;
          $tenant = (int)$session->user->tenant_id;
        }
      }
      $path = substr(preg_replace('/\?.*$/', '', (string)($_SERVER['REQUEST_URI'] ?? '')), 0, 255);
      $ms   = (int)round((microtime(true) - (self::$started ?: microtime(true))) * 1000);
      $esc  = function ($v) { return mysqli_real_escape_string(DB::$link, (string)$v); };
      mysqli_query(DB::$link,
        "INSERT INTO api_request_log (request_id, api_key_id, usr_id, tenant_id, method, path, status, duration_ms, ip, created)
         VALUES ('" . $esc(self::$request_id) . "', "
         . (ApiKey::current_id() === null ? 'NULL' : (int)ApiKey::current_id()) . ", "
         . ($user === null ? 'NULL' : $user) . ", " . ($tenant === null ? 'NULL' : $tenant) . ", '"
         . $esc(substr((string)($_SERVER['REQUEST_METHOD'] ?? ''), 0, 8)) . "', '" . $esc($path) . "', "
         . (int)(http_response_code() ?: 200) . ", $ms, '" . $esc($_SERVER['REMOTE_ADDR'] ?? '') . "', UTC_TIMESTAMP())");
    } catch (\Throwable $e) {
      // logging must never break a response
    }
  }

  /** Short machine-readable error type for an HTTP status. */
  public static function error_type($status)
  {
    $map = array(
      400 => 'bad_request', 401 => 'unauthenticated', 403 => 'forbidden', 404 => 'not_found',
      409 => 'conflict', 412 => 'invalid_request', 417 => 'failed', 422 => 'invalid_request',
      423 => 'locked', 429 => 'rate_limited',
    );
    return $map[(int)$status] ?? ((int)$status >= 500 ? 'server_error' : 'error');
  }
}
