<?php

namespace ICT\Core\Api;

use ICT\Core\ApiV1;
use ICT\Core\CoreException;
use ICT\Core\DB;
use ICT\Core\V1Format;

/**
 * Integration API v1 — call records. Each outbound call carries its rated cost once
 * the rating pass has priced it (see CallRating).
 */
#[\AllowDynamicProperties]
class V1CallApi extends ApiV1
{
  /**
   * Call records with their rated cost. Filters: customer_id (administrators),
   * start_from, start_to, direction, rate_status.
   *
   * @url GET /v1/calls
   */
  public function list_calls($query = array())
  {
    $this->v1_authorize('cdr:read');
    $limit = $this->limit($query);
    $where = array('id > ' . (int)$this->cursor($query));
    $tenant = $this->scope_tenant();
    if ($tenant === null && !empty($query['customer_id'])) {
      $tenant = (int)$query['customer_id'];
    }
    if ($tenant !== null) {
      $where[] = 'tenant_id = ' . (int)$tenant;
    }
    if (($from = $this->query_time($query, 'start_from')) !== null) {
      $where[] = "start_time >= '$from'";
    }
    if (($to = $this->query_time($query, 'start_to')) !== null) {
      $where[] = "start_time < '$to'";
    }
    if (!empty($query['direction'])) {
      if (!in_array($query['direction'], array('inbound', 'outbound', 'internal'), true)) {
        throw new CoreException(422, 'direction must be inbound, outbound or internal');
      }
      $where[] = "direction = '" . $query['direction'] . "'";
    }
    if (!empty($query['rate_status'])) {
      if (!in_array($query['rate_status'], array('rated', 'unrated', 'not_billable', 'unattributed'), true)) {
        throw new CoreException(422, 'rate_status must be rated, unrated, not_billable or unattributed');
      }
      $where[] = "rate_status = '" . $query['rate_status'] . "'";
    }
    $res = DB::query('cdr_lega', "SELECT * FROM cdr_lega WHERE " . implode(' AND ', $where)
      . " ORDER BY id LIMIT " . ($limit + 1));
    $rows = array();
    while ($res && ($r = mysqli_fetch_assoc($res))) { $rows[] = $r; }
    return $this->page($rows, $limit, 'id', array(V1Format::class, 'call'));
  }

  /**
   * @url GET /v1/calls/$id
   */
  public function get_call($id)
  {
    $this->v1_authorize('cdr:read');
    $res = DB::query('cdr_lega', "SELECT * FROM cdr_lega WHERE id = " . (int)$id);
    $row = $res ? mysqli_fetch_assoc($res) : null;
    if (!$row) {
      throw new CoreException(404, 'Not found');
    }
    if ($this->scope_tenant() !== null) {
      $this->assert_customer($row['tenant_id'] === null ? null : (int)$row['tenant_id']);
    }
    return array('data' => V1Format::call($row));
  }
}
