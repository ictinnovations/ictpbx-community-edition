<?php

namespace ICT\Core\Api;

use ICT\Core\ApiV1;
use ICT\Core\CoreException;
use ICT\Core\DB;
use ICT\Core\V1Format;
use ICT\Core\Webhook;

/**
 * Integration API v1 — webhook subscriptions, their delivery log and test events.
 * Also serves the portal's Webhooks page (through the portal session).
 *
 * A customer admin's subscriptions receive that customer's events. An administrator's
 * subscription made without customer_id receives every customer's events.
 */
#[\AllowDynamicProperties]
class V1WebhookApi extends ApiV1
{
  /**
   * @url GET /v1/webhooks
   */
  public function list_webhooks($query = array())
  {
    $this->v1_authorize('webhooks:manage');
    $limit = $this->limit($query);
    $where = array('webhook_id > ' . (int)$this->cursor($query));
    $scope = $this->scope_tenant();
    if ($scope !== null) {
      $where[] = 'tenant_id = ' . (int)$scope;
    }
    $res = DB::query('webhook', "SELECT * FROM webhook WHERE " . implode(' AND ', $where)
      . " ORDER BY webhook_id LIMIT " . ($limit + 1));
    $rows = array();
    while ($res && ($r = mysqli_fetch_assoc($res))) { $rows[] = $r; }
    return $this->page($rows, $limit, 'webhook_id', function ($r) { return V1Format::webhook($r); });
  }

  /**
   * Create a subscription. The signing secret is returned in this response only.
   *
   * @url POST /v1/webhooks
   */
  public function create_webhook($data = array())
  {
    $this->v1_authorize('webhooks:manage');
    $data = $this->body($data);
    $url    = trim((string)($data['url'] ?? ''));
    Webhook::check_url($url);
    $events = Webhook::clean_events($data['events'] ?? array());
    $tid    = $this->subscription_tenant($data);
    $secret = Webhook::new_secret();
    $count  = (int)DB::query_result('webhook', "SELECT COUNT(*) AS c FROM webhook WHERE tenant_id = $tid", 'c');
    if ($count >= 20) {
      throw new CoreException(409, 'A customer can have at most 20 webhook subscriptions');
    }
    DB::query('webhook',
      "INSERT INTO webhook (tenant_id, url, description, secret, events, active, created_by, created)
       VALUES ($tid, '%url%', '%description%', '%secret%', '%events%', 1, " . (int)$this->oUser->user_id . ", UTC_TIMESTAMP())",
      array('url' => $url, 'description' => substr((string)($data['description'] ?? ''), 0, 255),
            'secret' => $secret, 'events' => $events));
    $id = mysqli_insert_id(DB::$link);
    return $this->created(array('data' => V1Format::webhook($this->load_webhook($id), true)));
  }

  /**
   * @url GET /v1/webhooks/$id
   */
  public function get_webhook($id)
  {
    $this->v1_authorize('webhooks:manage');
    return array('data' => V1Format::webhook($this->load_webhook($id)));
  }

  /**
   * Change the URL, events, description or active flag. Re-enabling a subscription
   * clears its failure clock.
   *
   * @url PATCH /v1/webhooks/$id
   */
  public function update_webhook($id, $data = array())
  {
    $this->v1_authorize('webhooks:manage');
    $data = $this->body($data);
    $this->load_webhook($id);
    $sets = array(); $values = array();
    if (array_key_exists('url', $data)) {
      Webhook::check_url((string)$data['url']);
      $sets[] = "url = '%url%'"; $values['url'] = trim((string)$data['url']);
    }
    if (array_key_exists('events', $data)) {
      $sets[] = "events = '%events%'"; $values['events'] = Webhook::clean_events($data['events']);
    }
    if (array_key_exists('description', $data)) {
      $sets[] = "description = '%description%'"; $values['description'] = substr((string)$data['description'], 0, 255);
    }
    if (array_key_exists('active', $data)) {
      $sets[] = 'active = ' . (empty($data['active']) ? 0 : 1);
      if (!empty($data['active'])) {
        $sets[] = 'failing_since = NULL';
      }
    }
    if (empty($sets)) {
      throw new CoreException(422, 'No updatable fields supplied');
    }
    DB::query('webhook', "UPDATE webhook SET " . implode(', ', $sets) . " WHERE webhook_id = " . (int)$id, $values);
    return array('data' => V1Format::webhook($this->load_webhook($id)));
  }

  /**
   * @url DELETE /v1/webhooks/$id
   */
  public function delete_webhook($id)
  {
    $this->v1_authorize('webhooks:manage');
    $this->load_webhook($id);
    DB::query('webhook_delivery', "DELETE FROM webhook_delivery WHERE webhook_id = " . (int)$id);
    DB::query('webhook', "DELETE FROM webhook WHERE webhook_id = " . (int)$id);
    return array('data' => array('id' => (string)(int)$id, 'deleted' => true));
  }

  /**
   * Send a ping event now and report the receiver's answer.
   *
   * @url POST /v1/webhooks/$id/test
   */
  public function test_webhook($id, $data = array())
  {
    $this->v1_authorize('webhooks:manage');
    $w = $this->load_webhook($id);
    $tid = (int)$w['tenant_id'] ?: null;
    $event_id = Webhook::emit($tid, 'ping', array('message' => 'Test event from ICTPBX', 'webhook_id' => (string)(int)$id), (int)$id);
    if ($event_id === null) {
      throw new CoreException(500, 'Could not queue the test event');
    }
    $delivery_id = DB::query_result('webhook_delivery',
      "SELECT delivery_id FROM webhook_delivery WHERE event_id = '%e%' AND webhook_id = " . (int)$id, 'delivery_id',
      array('e' => $event_id));
    Webhook::deliver((int)$delivery_id, true);
    return array('data' => $this->delivery((int)$delivery_id));
  }

  /**
   * Delivery log, newest first (30 days).
   *
   * @url GET /v1/webhooks/$id/deliveries
   */
  public function list_deliveries($id, $query = array())
  {
    $this->v1_authorize('webhooks:manage');
    $this->load_webhook($id);
    $limit  = $this->limit($query);
    $before = (int)$this->cursor($query);
    $res = DB::query('webhook_delivery',
      "SELECT d.*, e.type FROM webhook_delivery d JOIN webhook_event e ON e.event_id = d.event_id
        WHERE d.webhook_id = " . (int)$id . ($before > 0 ? " AND d.delivery_id < $before" : '')
      . " ORDER BY d.delivery_id DESC LIMIT " . ($limit + 1));
    $rows = array();
    while ($res && ($r = mysqli_fetch_assoc($res))) { $rows[] = $r; }
    return $this->page($rows, $limit, 'delivery_id', array(V1Format::class, 'delivery'));
  }

  /**
   * Queue a delivery again (for example after fixing the receiver).
   *
   * @url POST /v1/webhooks/$id/deliveries/$delivery_id/resend
   */
  public function resend_delivery($id, $delivery_id, $data = array())
  {
    $this->v1_authorize('webhooks:manage');
    $this->load_webhook($id);
    $this->delivery((int)$delivery_id, (int)$id);
    DB::query('webhook_delivery',
      "UPDATE webhook_delivery SET status = 'pending', attempt = 0, next_attempt_at = UTC_TIMESTAMP(), error = NULL
        WHERE delivery_id = " . (int)$delivery_id);
    return array('data' => $this->delivery((int)$delivery_id));
  }

  // ── helpers ──────────────────────────────────────────────────────────────

  /** Owner of a new subscription: the caller's customer, or 0 for an administrator's all-customer feed. */
  private function subscription_tenant($data)
  {
    $scope = $this->scope_tenant();
    if ($scope !== null) {
      if (!empty($data['customer_id']) && (int)$data['customer_id'] !== (int)$scope) {
        throw new CoreException(404, 'Not found');
      }
      return (int)$scope;
    }
    if (!empty($data['customer_id'])) {
      $tid = (int)$data['customer_id'];
      if (!DB::query_result('tenant', "SELECT tenant_id FROM tenant WHERE tenant_id = $tid", 'tenant_id')) {
        throw new CoreException(404, 'Customer not found');
      }
      return $tid;
    }
    return 0;
  }

  private function load_webhook($id)
  {
    $res = DB::query('webhook', "SELECT * FROM webhook WHERE webhook_id = " . (int)$id);
    $row = $res ? mysqli_fetch_assoc($res) : null;
    if (!$row) {
      throw new CoreException(404, 'Not found');
    }
    $scope = $this->scope_tenant();
    if ($scope !== null && (int)$row['tenant_id'] !== (int)$scope) {
      throw new CoreException(404, 'Not found');
    }
    return $row;
  }

  private function delivery($delivery_id, $webhook_id = null)
  {
    $res = DB::query('webhook_delivery',
      "SELECT d.*, e.type FROM webhook_delivery d JOIN webhook_event e ON e.event_id = d.event_id
        WHERE d.delivery_id = " . (int)$delivery_id . ($webhook_id === null ? '' : " AND d.webhook_id = " . (int)$webhook_id));
    $row = $res ? mysqli_fetch_assoc($res) : null;
    if (!$row) {
      throw new CoreException(404, 'Not found');
    }
    return V1Format::delivery($row);
  }
}
