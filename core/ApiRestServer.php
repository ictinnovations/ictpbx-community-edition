<?php

namespace ICT\Core;

use Jacwright\RestServer\RestServer;

/**
 * RestServer that renders Integration API v1 errors in the v1 shape.
 *
 * Every error -- a CoreException (it extends RestException, so RestServer catches it
 * itself), a failed login, an unknown route -- ends in handleError(). For /v1 paths the
 * body carries a machine-readable type and the request id; `code` stays the HTTP status,
 * as in the portal API's error body. Other paths are unchanged.
 */
class ApiRestServer extends RestServer
{
  public function handleError($statusCode, $errorMessage = null)
  {
    $path = preg_replace('/\?.*$/', '', (string)($_SERVER['REQUEST_URI'] ?? ''));
    if (!preg_match('#/v1(/|$)#', $path)) {
      parent::handleError($statusCode, $errorMessage);
      return;
    }
    $code = (int)$statusCode;
    if ($code < 400 || $code > 599) {
      $code = 500;
    }
    if (ApiV1::$request_id === null) {  // no v1 class was reached (e.g. unknown route)
      ApiV1::$request_id = 'req_' . bin2hex(random_bytes(8));
      header('X-Request-Id: ' . ApiV1::$request_id);
    }
    if (!$errorMessage) {
      $errorMessage = ucfirst(str_replace('_', ' ', ApiV1::error_type($code)));
    }
    $this->setStatus($code);
    $this->sendData(array('error' => array(
      'code'       => $code,
      'type'       => ApiV1::$error_type ?: ApiV1::error_type($code),
      'message'    => (string)$errorMessage,
      'request_id' => ApiV1::$request_id,
    )));
  }
}
