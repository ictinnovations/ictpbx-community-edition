<?php

namespace ICT\Core\Api;

use ICT\Core\ApiV1;
use ICT\Core\CoreException;
use ICT\Core\DB;
use ICT\Core\FpbxDomain;
use ICT\Core\FpbxExtension;
use ICT\Core\OutboundCallerId;
use ICT\Core\PbxQuota;
use ICT\Core\V1Format;
use ICT\Core\Webhook;

/**
 * Integration API v1 — extensions and DIDs. Writes go through the same model classes
 * as the portal, so quotas, number conflicts and caller ID ownership apply unchanged.
 */
#[\AllowDynamicProperties]
class V1PbxApi extends ApiV1
{
  const EXT_COLUMNS = "extension_uuid, domain_uuid, extension, effective_caller_id_name,
                       outbound_caller_id_number, call_timeout, enabled, description";

  /**
   * @url GET /v1/extensions
   */
  public function list_extensions($query = array())
  {
    $this->v1_authorize('pbx:read');
    $limit  = $this->limit($query);
    $params = array('after' => (string)$this->cursor($query));
    $where  = array("extension_uuid::text > :after");
    $tenant = $this->scope_tenant();
    if ($tenant === null && !empty($query['customer_id'])) {
      $tenant = (int)$query['customer_id'];
    }
    if ($tenant !== null) {
      $domain = $this->tenant_domain($tenant);
      if ($domain === null) {
        return array('data' => array(), 'next_cursor' => null);
      }
      $where[] = 'domain_uuid = :domain';
      $params['domain'] = $domain;
    }
    if ($params['after'] === '0') {
      $params['after'] = '';
    }
    $stmt = FpbxDomain::fpbx_db()->prepare("SELECT " . self::EXT_COLUMNS . " FROM v_extensions WHERE "
      . implode(' AND ', $where) . " ORDER BY extension_uuid LIMIT " . ($limit + 1));
    $stmt->execute($params);
    $rows = $stmt->fetchAll(\PDO::FETCH_ASSOC);
    $map  = $this->domain_tenants();
    return $this->page($rows, $limit, 'extension_uuid', function ($r) use ($map) {
      return V1Format::extension($r, $map[$r['domain_uuid']] ?? null);
    });
  }

  /**
   * @url GET /v1/extensions/$uuid
   */
  public function get_extension($uuid)
  {
    $this->v1_authorize('pbx:read');
    return array('data' => $this->extension_resource($this->load_extension($uuid)));
  }

  /**
   * Create an extension. A password is generated when none is given and is returned
   * in this response only.
   *
   * @url POST /v1/extensions
   */
  public function create_extension($data = array())
  {
    $this->v1_authorize('pbx:write');
    $data = $this->body($data);
    $tid = $this->target_customer($data);
    return $this->idempotent($data, function () use ($tid, $data) {
      if (!PbxQuota::check($tid, PbxQuota::EXTENSIONS)) {
        throw new CoreException(409, 'Extension quota limit reached for this customer');
      }
      $number = isset($data['extension']) ? trim((string)$data['extension']) : '';
      if (!preg_match('/^[0-9]{2,10}$/', $number)) {
        throw new CoreException(422, 'extension must be 2 to 10 digits');
      }
      $password = isset($data['password']) && $data['password'] !== ''
        ? (string)$data['password'] : bin2hex(random_bytes(8));
      if (strlen($password) < 8) {
        throw new CoreException(422, 'password must be at least 8 characters');
      }
      $domain = $this->tenant_domain($tid);
      if ($domain === null) {
        throw new CoreException(409, 'This customer has no PBX domain yet');
      }
      $oExt = new FpbxExtension();
      $oExt->tenant_id  = $tid;
      $oExt->domain_uuid = $domain;
      $oExt->extension  = $number;
      $oExt->password   = $password;
      $oExt->effective_caller_id_name   = $data['name'] ?? $number;
      $oExt->effective_caller_id_number = $number;
      $oExt->outbound_caller_id_number  = $data['outbound_caller_id'] ?? null;
      $oExt->call_timeout = isset($data['call_timeout']) ? max(5, (int)$data['call_timeout']) : 30;
      $oExt->enabled      = array_key_exists('enabled', $data) ? !empty($data['enabled']) : true;
      $oExt->description  = $data['description'] ?? null;
      $uuid = $oExt->save();
      PbxQuota::increment($tid, PbxQuota::EXTENSIONS);
      $out = $this->extension_resource($this->load_extension($uuid));
      $out['password'] = $password;
      return $this->created(array('data' => $out));
    });
  }

  /**
   * @url PATCH /v1/extensions/$uuid
   */
  public function update_extension($uuid, $data = array())
  {
    $this->v1_authorize('pbx:write');
    $data = $this->body($data);
    $this->load_extension($uuid);
    $oExt = new FpbxExtension($uuid);
    $map  = array('name' => 'effective_caller_id_name', 'password' => 'password',
                  'outbound_caller_id' => 'outbound_caller_id_number', 'call_timeout' => 'call_timeout',
                  'enabled' => 'enabled', 'description' => 'description');
    $changed = false;
    foreach ($map as $in => $prop) {
      if (!array_key_exists($in, $data)) continue;
      $v = $data[$in];
      if ($in === 'password' && strlen((string)$v) < 8) {
        throw new CoreException(422, 'password must be at least 8 characters');
      }
      if ($in === 'enabled') $v = !empty($v);
      if ($in === 'call_timeout') $v = max(5, (int)$v);
      $oExt->$prop = $v;
      $changed = true;
    }
    if (!$changed) {
      throw new CoreException(422, 'No updatable fields supplied');
    }
    $oExt->save();
    return array('data' => $this->extension_resource($this->load_extension($uuid)));
  }

  /**
   * @url GET /v1/dids
   */
  public function list_dids($query = array())
  {
    $this->v1_authorize('pbx:read');
    $limit = $this->limit($query);
    $where = array("type = 'did'", 'account_id > ' . (int)$this->cursor($query));
    $tenant = $this->scope_tenant();
    if ($tenant === null && !empty($query['customer_id'])) {
      $tenant = (int)$query['customer_id'];
    }
    if ($tenant !== null) {
      $where[] = 'tenant_id = ' . (int)$tenant;
    }
    $res = DB::query('account', "SELECT account_id, tenant_id, phone, first_name, active FROM account WHERE "
      . implode(' AND ', $where) . " ORDER BY account_id LIMIT " . ($limit + 1));
    $rows = array();
    while ($res && ($r = mysqli_fetch_assoc($res))) { $rows[] = $r; }
    return $this->page($rows, $limit, 'account_id', array(V1Format::class, 'did'));
  }

  /**
   * Move a DID to a customer, rename or (de)activate it. Administrators only.
   *
   * @url PATCH /v1/dids/$id
   */
  public function update_did($id, $data = array())
  {
    $this->v1_authorize('pbx:write');
    $data = $this->body($data);
    if (!\ICT\Core\can_access('super_admin')) {
      throw new CoreException(403, 'Only administrators can reassign DIDs');
    }
    $did = $this->load_did($id);
    $sets = array(); $values = array();
    if (array_key_exists('customer_id', $data)) {
      $tid = (int)$data['customer_id'];
      $this->assert_customer($tid);
      if (!DB::query_result('tenant', "SELECT tenant_id FROM tenant WHERE tenant_id = $tid", 'tenant_id')) {
        throw new CoreException(404, 'Customer not found');
      }
      $sets[] = "tenant_id = $tid";
    }
    if (array_key_exists('label', $data)) {
      $sets[] = "first_name = '%label%'";
      $values['label'] = trim((string)$data['label']);
    }
    if (array_key_exists('active', $data)) {
      $sets[] = 'active = ' . (empty($data['active']) ? 0 : 1);
    }
    if (empty($sets)) {
      throw new CoreException(422, 'No updatable fields supplied');
    }
    DB::query('account', "UPDATE account SET " . implode(', ', $sets) . " WHERE account_id = " . (int)$id, $values);
    if (array_key_exists('customer_id', $data) || array_key_exists('active', $data)) {
      OutboundCallerId::resync();
    }
    if (array_key_exists('customer_id', $data) && (int)$data['customer_id'] !== (int)$did['tenant_id']) {
      Webhook::emit((int)$data['customer_id'], 'did.assigned', array(
        'did_id' => (string)(int)$id, 'number' => (string)$did['phone'], 'customer_id' => (string)(int)$data['customer_id'],
      ));
    }
    return array('data' => V1Format::did($this->load_did($id)));
  }

  // ── helpers ──────────────────────────────────────────────────────────────

  /** FusionPBX extension row, 404 unless it belongs to a customer the caller may see. */
  private function load_extension($uuid)
  {
    if (!preg_match('/^[0-9a-f-]{36}$/i', (string)$uuid)) {
      throw new CoreException(404, 'Not found');
    }
    $stmt = FpbxDomain::fpbx_db()->prepare("SELECT " . self::EXT_COLUMNS . " FROM v_extensions WHERE extension_uuid = :u");
    $stmt->execute(array('u' => $uuid));
    $row = $stmt->fetch(\PDO::FETCH_ASSOC);
    if (!$row) {
      throw new CoreException(404, 'Not found');
    }
    $tid = FpbxDomain::get_tenant_id($row['domain_uuid']);
    if ($this->scope_tenant() !== null) {
      $this->assert_customer($tid);
    }
    return $row;
  }

  private function extension_resource($row)
  {
    return V1Format::extension($row, FpbxDomain::get_tenant_id($row['domain_uuid']));
  }

  private function load_did($id)
  {
    $res = DB::query('account', "SELECT account_id, tenant_id, phone, first_name, active FROM account
                                  WHERE type = 'did' AND account_id = " . (int)$id);
    $row = $res ? mysqli_fetch_assoc($res) : null;
    if (!$row) {
      throw new CoreException(404, 'Not found');
    }
    if ($this->scope_tenant() !== null) {
      $this->assert_customer((int)$row['tenant_id']);
    }
    return $row;
  }

  /**
   * The tenant's own FusionPBX domain, or null. Read directly: get_domain_uuid() falls
   * back to the first domain for an unmapped tenant, which would list someone else's.
   */
  private function tenant_domain($tenant_id)
  {
    $d = DB::query_result('tenant', "SELECT fpbx_domain_uuid FROM tenant WHERE tenant_id = " . (int)$tenant_id, 'fpbx_domain_uuid');
    return empty($d) ? null : $d;
  }

  /** domain_uuid => tenant_id for every mapped tenant. */
  private function domain_tenants()
  {
    $map = array();
    $res = DB::query('tenant', "SELECT tenant_id, fpbx_domain_uuid FROM tenant WHERE fpbx_domain_uuid IS NOT NULL");
    while ($res && ($r = mysqli_fetch_assoc($res))) {
      $map[$r['fpbx_domain_uuid']] = (int)$r['tenant_id'];
    }
    return $map;
  }
}
