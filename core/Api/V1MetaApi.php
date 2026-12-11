<?php

namespace ICT\Core\Api;

use ICT\Core\ApiKey;
use ICT\Core\ApiV1;
use ICT\Core\CoreException;
use ICT\Core\V1Format;

/**
 * Integration API v1 — who am I, and the OpenAPI description of the whole API.
 */
#[\AllowDynamicProperties]
class V1MetaApi extends ApiV1
{
  /** Where the hand-written OpenAPI 3 spec lives (shipped with the backend). */
  const SPEC = '/usr/ictcore/doc/openapi-v1.json';

  /**
   * The caller as v1 sees it: user, customer reach and the key's scopes. Needs no
   * particular scope, so an integration can check its key before anything else.
   *
   * @url GET /v1/me
   */
  public function me()
  {
    if (empty($this->oUser)) {
      throw new CoreException(401, 'Missing or invalid credentials');
    }
    $admin = \ICT\Core\can_access('super_admin');
    if (!$admin && (string)$this->oUser->is_tenant !== '1') {
      throw new CoreException(403, 'The Integration API is available to administrators and customer admins only');
    }
    $key = ApiKey::is_key_auth();
    return array('data' => array(
      'user_id'     => (string)$this->oUser->user_id,
      'username'    => $this->oUser->username,
      'role'        => $admin ? 'admin' : 'customer_admin',
      'customer_id' => V1Format::id($this->scope_tenant()),
      'auth'        => $key ? 'api_key' : 'session',
      'api_key_id'  => V1Format::id(ApiKey::current_id()),
      'scopes'      => $key ? ApiKey::current_scopes() : self::SCOPES,
      'edition'     => \ICT\Core\is_community_edition() ? 'community' : 'service_provider',
    ));
  }

  /**
   * OpenAPI 3 description of v1, for Swagger UI, Postman and code generators.
   *
   * @noAuth
   * @url GET /v1/openapi
   */
  public function openapi()
  {
    $spec = is_readable(self::SPEC) ? json_decode(file_get_contents(self::SPEC), true) : null;
    if (!is_array($spec)) {
      throw new CoreException(404, 'API description not installed');
    }
    header('Access-Control-Allow-Origin: *');
    return $spec;
  }
}
