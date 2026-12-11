<?php

namespace ICT\Core\Api;

use ICT\Core\ApiV1;
use ICT\Core\CoreException;
use ICT\Core\Corelog;
use ICT\Core\DB;
use ICT\Core\FpbxDomain;
use ICT\Core\PbxQuota;
use ICT\Core\Tenant;
use ICT\Core\User;
use ICT\Core\V1Format;

/**
 * Integration API v1 — customers (tenants), their users, balance and plan.
 */
#[\AllowDynamicProperties]
class V1CustomerApi extends ApiV1
{
  /** Customer fields an administrator may set through the API. */
  const WRITABLE = array('company', 'first_name', 'last_name', 'email', 'phone', 'address',
                         'country_id', 'active', 'outbound_caller_id', 'max_concurrent_calls');

  /**
   * @url GET /v1/customers
   */
  public function list_customers($query = array())
  {
    $this->v1_authorize('customers:read');
    $limit = $this->limit($query);
    $where = array('t.tenant_id > ' . (int)$this->cursor($query));
    $scope = $this->scope_tenant();
    if ($scope !== null) {
      $where[] = 't.tenant_id = ' . (int)$scope;
    }
    if (($since = $this->query_time($query, 'updated_since')) !== null) {
      $ts = strtotime($since . ' UTC');
      $where[] = "GREATEST(COALESCE(t.last_updated,0), COALESCE(t.date_created,0)) >= $ts";
    }
    $res = DB::query('tenant', "SELECT t.* FROM tenant t WHERE " . implode(' AND ', $where)
      . " ORDER BY t.tenant_id LIMIT " . ($limit + 1));
    $rows = array();
    while ($res && ($r = mysqli_fetch_assoc($res))) { $rows[] = $r; }
    return $this->page($rows, $limit, 'tenant_id', array(V1Format::class, 'customer'));
  }

  /**
   * @url GET /v1/customers/$id
   */
  public function get_customer($id)
  {
    $this->v1_authorize('customers:read');
    return array('data' => V1Format::customer($this->load_customer($id)));
  }

  /**
   * Create a customer and its PBX domain. Administrators only.
   *
   * @url POST /v1/customers
   */
  public function create_customer($data = array())
  {
    $this->v1_authorize('customers:write');
    $data = $this->body($data);
    $this->require_global_admin();
    return $this->idempotent($data, function () use ($data) {
      foreach (array('company', 'email') as $f) {
        if (empty($data[$f])) {
          throw new CoreException(422, "$f is required");
        }
      }
      if (!filter_var($data['email'], FILTER_VALIDATE_EMAIL)) {
        throw new CoreException(422, 'email is not a valid address');
      }
      $oTenant = new Tenant();
      foreach (self::WRITABLE as $f) {
        if (array_key_exists($f, $data) && $f !== 'outbound_caller_id') {
          $oTenant->$f = ($f === 'active') ? (empty($data[$f]) ? 0 : 1) : $data[$f];
        }
      }
      if (!array_key_exists('active', $data)) {
        $oTenant->active = 1;
      }
      if (!$oTenant->save()) {
        throw new CoreException(417, 'Customer creation failed');
      }
      $tid = (int)$oTenant->tenant_id;
      PbxQuota::initDefaults($tid);
      // Unique domain name: calls are attributed to a tenant by its SIP domain, so two
      // customers named alike must not share one.
      $slug   = trim(strtolower(preg_replace('/[^a-z0-9]+/i', '-', trim((string)$oTenant->company))), '-');
      $domain = ($slug ?: 'customer') . '.local';
      $taken  = FpbxDomain::fpbx_db()->prepare("SELECT 1 FROM v_domains WHERE lower(domain_name) = lower(:d) LIMIT 1");
      $taken->execute(array('d' => $domain));
      if ($taken->fetchColumn()) {
        $domain = ($slug ?: 'customer') . '-' . $tid . '.local';
      }
      try {
        FpbxDomain::create_domain($tid, $domain, $oTenant->company);
      } catch (\Exception $e) {
        Corelog::log("v1: domain provisioning failed for tenant $tid: " . $e->getMessage(), Corelog::WARNING);
      }
      return $this->created(array('data' => V1Format::customer($this->load_customer($tid))));
    });
  }

  /**
   * Update a customer. Administrators only (customers cannot edit their own record).
   *
   * @url PATCH /v1/customers/$id
   */
  public function update_customer($id, $data = array())
  {
    $this->v1_authorize('customers:write');
    $data = $this->body($data);
    if (!\ICT\Core\can_access('super_admin')) {
      throw new CoreException(403, 'Only administrators can change a customer record');
    }
    $this->load_customer($id);
    if (isset($data['email']) && !filter_var($data['email'], FILTER_VALIDATE_EMAIL)) {
      throw new CoreException(422, 'email is not a valid address');
    }
    $oTenant = new Tenant((int)$id);
    $changed = false;
    foreach (self::WRITABLE as $f) {
      if (array_key_exists($f, $data)) {
        $oTenant->$f = ($f === 'active') ? (empty($data[$f]) ? 0 : 1) : (string)$data[$f];
        $changed = true;
      }
    }
    if (!$changed) {
      throw new CoreException(422, 'No updatable fields supplied');
    }
    $oTenant->save();
    return array('data' => V1Format::customer($this->load_customer($id)));
  }

  /**
   * @url GET /v1/customers/$id/users
   */
  public function list_users($id, $query = array())
  {
    $this->v1_authorize('customers:read');
    $this->load_customer($id);
    $limit = $this->limit($query);
    $res = DB::query('usr',
      "SELECT usr_id, tenant_id, role_id, username, email, first_name, last_name, phone, active
         FROM usr WHERE tenant_id = " . (int)$id . " AND usr_id > " . (int)$this->cursor($query)
      . " ORDER BY usr_id LIMIT " . ($limit + 1));
    $rows = array();
    while ($res && ($r = mysqli_fetch_assoc($res))) { $rows[] = $r; }
    return $this->page($rows, $limit, 'usr_id', array(V1Format::class, 'user'));
  }

  /**
   * Create a portal user under a customer. role: "user" (default) or, for an
   * administrator, "customer_admin".
   *
   * @url POST /v1/customers/$id/users
   */
  public function create_user($id, $data = array())
  {
    $this->v1_authorize('customers:write');
    $data = $this->body($data);
    $this->load_customer($id);
    return $this->idempotent($data, function () use ($id, $data) {
      $role = $data['role'] ?? 'user';
      $role_id = array('user' => 4, 'customer_admin' => 3)[$role] ?? null;
      if ($role_id === null) {
        throw new CoreException(422, 'role must be "user" or "customer_admin"');
      }
      if ($role_id === 3 && !\ICT\Core\can_access('super_admin')) {
        throw new CoreException(403, 'Only administrators can create customer admins');
      }
      if (empty($data['email']) || !filter_var($data['email'], FILTER_VALIDATE_EMAIL)) {
        throw new CoreException(422, 'A valid email is required');
      }
      if (empty($data['password'])) {
        throw new CoreException(422, 'password is required');
      }
      $username = !empty($data['username']) ? (string)$data['username'] : (string)$data['email'];
      $dup = DB::query_result('usr',
        "SELECT usr_id FROM usr WHERE username = '%u%' OR email = '%e%' LIMIT 1", 'usr_id',
        array('u' => $username, 'e' => $data['email']));
      if ($dup) {
        throw new CoreException(409, 'A user with this username or email already exists');
      }
      $oUser = new User();
      $oUser->username   = $username;
      $oUser->email      = $data['email'];
      $oUser->first_name = $data['first_name'] ?? null;
      $oUser->last_name  = $data['last_name'] ?? null;
      $oUser->phone      = $data['phone'] ?? null;
      $oUser->tenant_id  = (int)$id;
      $oUser->active     = 1;
      $oUser->password   = $data['password'];
      $oUser->role_id    = $role_id;   // usr.role_id, as the portal's user form writes it
      $oUser->role_assign($role_id);
      if (!$oUser->save()) {
        throw new CoreException(417, 'User creation failed');
      }
      $res = DB::query('usr',
        "SELECT usr_id, tenant_id, role_id, username, email, first_name, last_name, phone, active
           FROM usr WHERE usr_id = " . (int)$oUser->user_id);
      return $this->created(array('data' => V1Format::user(mysqli_fetch_assoc($res))));
    });
  }

  /**
   * @url GET /v1/customers/$id/balance
   */
  public function balance($id)
  {
    $this->v1_authorize('usage:read');
    $t = $this->load_customer($id);
    return array('data' => array(
      'customer_id' => (string)$t['tenant_id'],
      'balance'     => V1Format::money($t['credit']),
      'currency'    => V1Format::currency(),
      'low_balance_threshold' => V1Format::money($t['credit_alert_threshold'] ?? 0),
    ));
  }

  /**
   * Put a customer on a package. Administrators only.
   *
   * @url PUT /v1/customers/$id/subscription
   */
  public function set_subscription($id, $data = array())
  {
    $this->v1_authorize('plans:write');
    $data = $this->body($data);
    if (!\ICT\Core\can_access('super_admin')) {
      throw new CoreException(403, 'Only administrators can change a customer\'s package');
    }
    $this->require_ee();
    $tid = (int)$this->load_customer($id)['tenant_id'];
    $package_id = (int)($data['package_id'] ?? 0);
    if (!DB::query_result('package', "SELECT package_id FROM package WHERE package_id = $package_id", 'package_id')) {
      throw new CoreException(404, 'Package not found');
    }
    DB::query('subscription', "UPDATE subscription SET active = 0 WHERE tenant_id = $tid AND active = 1");
    $now = time(); $uid = (int)$this->oUser->user_id;
    DB::query('subscription',
      "INSERT INTO subscription (usr_id, tenant_id, package_id, time_start, active, auto_renew, date_created, created_by)
       VALUES ($uid, $tid, $package_id, $now, 1, 1, $now, $uid)");
    PbxQuota::initDefaults($tid);
    return array('data' => array('customer_id' => (string)$tid, 'package_id' => (string)$package_id, 'active' => true));
  }

  // ── helpers ──────────────────────────────────────────────────────────────

  private function load_customer($id)
  {
    $tid = (int)$id;
    $this->assert_customer($tid);
    $res = DB::query('tenant', "SELECT * FROM tenant WHERE tenant_id = $tid");
    $row = $res ? mysqli_fetch_assoc($res) : null;
    if (!$row) {
      throw new CoreException(404, 'Not found');
    }
    return $row;
  }

  private function require_global_admin()
  {
    if (!$this->is_global_admin()) {
      throw new CoreException(403, 'Only an administrator key that is not pinned to a customer can create customers');
    }
    $this->require_ee();
  }

  private function require_ee()
  {
    if (\ICT\Core\is_community_edition()) {
      throw new CoreException(404, 'Not available in Community Edition');
    }
  }
}
