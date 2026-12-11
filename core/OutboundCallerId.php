<?php

namespace ICT\Core;

/**
 * Outbound caller ID ownership.
 *
 * A tenant may only present a DID it owns (account.type='did' assigned to that tenant).
 * Carriers sign outbound calls (STIR/SHAKEN) with full "A" attestation only when the
 * caller ID is a number on their account, and reject unknown numbers outright, so every
 * caller ID chosen in ICTPBX -- per extension or as a tenant default -- is checked here
 * both when it is saved and again whenever the FreeSWITCH directory is regenerated. A
 * number that stops being owned (DID deleted or moved to another tenant) silently drops
 * out, and the call falls back to the trunk's own caller ID.
 */
class OutboundCallerId
{
  /** Digits only: the form carriers expect and the form trunk caller IDs are stored in. */
  public static function normalize($number): string
  {
    return preg_replace('/[^0-9]/', '', (string)$number);
  }

  /**
   * Active DIDs owned by a tenant.
   *
   * @return array normalized number => number as stored on the DID
   */
  public static function owned($tenant_id): array
  {
    $owned = [];
    if (empty($tenant_id)) {
      return $owned;
    }
    $res = DB::query('account',
      "SELECT phone FROM account WHERE type = 'did' AND active = 1 AND tenant_id = %tid% ORDER BY phone",
      ['tid' => (int)$tenant_id]);
    while ($res && ($row = mysqli_fetch_assoc($res))) {
      $n = self::normalize($row['phone']);
      if ($n !== '') {
        $owned[$n] = $row['phone'];
      }
    }
    return $owned;
  }

  /**
   * The normalized caller ID when the tenant owns it, otherwise null.
   */
  public static function resolve($tenant_id, $number): ?string
  {
    $n = self::normalize($number);
    if ($n === '') {
      return null;
    }
    return array_key_exists($n, self::owned($tenant_id)) ? $n : null;
  }

  /**
   * Re-check every stored caller ID after DIDs change.
   *
   * Rewrites the directory wrapper (tenant defaults) and the directory entry of each
   * extension that has an outbound caller ID, so a number the tenant no longer owns
   * stops being presented, then reloads FreeSWITCH once.
   */
  public static function resync(): void
  {
    try {
      $pdo  = FpbxDomain::fpbx_db();
      $uuids = $pdo->query(
        "SELECT extension_uuid FROM v_extensions
          WHERE outbound_caller_id_number IS NOT NULL AND outbound_caller_id_number <> ''"
      )->fetchAll(\PDO::FETCH_COLUMN);
      foreach ($uuids as $uuid) {
        try {
          (new FpbxExtension($uuid))->resync_directory();
        } catch (\Throwable $e) {
          Corelog::log("Caller ID resync failed for extension $uuid: " . $e->getMessage(), Corelog::WARNING);
        }
      }
    } catch (\Throwable $e) {
      Corelog::log('Caller ID resync: extension list failed: ' . $e->getMessage(), Corelog::WARNING);
    }
    FpbxDomain::write_directory_wrapper();
    try {
      Realtime::run_cmd('reloadxml');
    } catch (\Throwable $e) {
      Corelog::log('Caller ID resync reloadxml failed: ' . $e->getMessage(), Corelog::WARNING);
    }
  }
}
