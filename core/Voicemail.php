<?php

namespace ICT\Core;

use ICT\Core\FpbxDomain;
use PDO;

#[\AllowDynamicProperties]
class Voicemail
{
  public $voicemail_uuid                   = null;
  public $domain_uuid                      = null;
  public $tenant_id                        = null;
  public $voicemail_id                     = null;
  public $voicemail_password               = null;
  public $voicemail_mail_to                = null;
  public $voicemail_sms_to                 = null;
  public $voicemail_transcription_enabled  = false;
  public $voicemail_file                   = 'attach';
  public $voicemail_local_after_email      = true;
  public $voicemail_tutorial               = false;
  public $voicemail_recording_instructions = false;
  public $voicemail_recording_options      = false;
  public $voicemail_alternate_greet_id     = null;
  public $voicemail_enabled                = true;
  public $voicemail_description            = null;
  public $greetings                        = [];

  public function __construct($voicemail_uuid = null)
  {
    if ($voicemail_uuid !== null) {
      $pdo = FpbxDomain::fpbx_db();
      $stmt = $pdo->prepare("SELECT * FROM v_voicemails WHERE voicemail_uuid = ?");
      $stmt->execute([$voicemail_uuid]);
      $row = $stmt->fetch(PDO::FETCH_ASSOC);
      if (!$row) {
        throw new CoreException(404, 'Voicemail not found');
      }
      foreach ($row as $k => $v) {
        $this->$k = $v;
      }
      $this->greetings = self::fetch_greetings($voicemail_uuid);
    }
  }

  private static function fetch_greetings($voicemail_uuid)
  {
    $pdo = FpbxDomain::fpbx_db();
    // greetings are linked by voicemail_id + domain_uuid, not voicemail_uuid
    $stmt = $pdo->prepare(
      "SELECT vg.voicemail_greeting_uuid, vg.greeting_id, vg.greeting_name,
              vg.greeting_filename, vg.greeting_description
       FROM v_voicemail_greetings vg
       JOIN v_voicemails vm ON vm.voicemail_id = vg.voicemail_id AND vm.domain_uuid = vg.domain_uuid
       WHERE vm.voicemail_uuid = ?
       ORDER BY vg.greeting_id"
    );
    $stmt->execute([$voicemail_uuid]);
    return $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
  }

  public static function search($aFilter = [])
  {
    $tenant_id   = isset($aFilter['tenant_id']) ? $aFilter['tenant_id'] : null;
    $domain_filter = FpbxDomain::get_domain_filter($tenant_id); /* domain-filter-v2 */
    if ($domain_filter === false) return [];
    $params = $domain_filter ? ['domain_uuid' => $domain_filter] : []; /* params-fix-v3 */
    $where  = $domain_filter ? 'WHERE domain_uuid = :domain_uuid' : '';

    $pdo  = FpbxDomain::fpbx_db();
    $stmt = $pdo->prepare(
      "SELECT v.domain_uuid, voicemail_uuid, voicemail_id, voicemail_mail_to, voicemail_enabled, voicemail_description,
              (SELECT COUNT(*) FROM v_voicemail_greetings g
               WHERE g.voicemail_id = v.voicemail_id AND g.domain_uuid = v.domain_uuid) AS greeting_count
       FROM v_voicemails v
       " . $where . "
       ORDER BY voicemail_id"
    );
    $stmt->execute($params);
    return $stmt->fetchAll(PDO::FETCH_OBJ) ?: [];
  }

  public function save()
  {
    // Resolve the domain only when the box does not already have one. tenant_id is
    // not a v_voicemails column, so it is null on every load; re-resolving here would
    // fall back to "first enabled domain" and silently move a sub-tenant's mailbox
    // into another tenant's domain on any update.
    if (empty($this->domain_uuid)) {
      $domain_uuid = FpbxDomain::get_domain_uuid($this->tenant_id);
      if ($domain_uuid === null) { /* null-domain-guard */
        throw new \ICT\Core\CoreException(409, 'No FusionPBX domain assigned to this tenant. Contact an administrator.');
      }
      $this->domain_uuid = $domain_uuid;
    }
    $domain_uuid = $this->domain_uuid;
    $pdo = FpbxDomain::fpbx_db();

    // Mailbox ids have their own number space (reached at *99<id>), so this only
    // collides with another mailbox -- sharing a number with extension 1001 is the
    // whole point of mailbox 1001.
    $conflict = FpbxDomain::extension_in_use($domain_uuid, $this->voicemail_id, $this->voicemail_uuid, 'voicemail');
    if ($conflict !== null) {
      throw new CoreException(409, "Voicemail box {$this->voicemail_id} already exists in this domain.");
    }

    $bool_fields = [
      'voicemail_transcription_enabled', 'voicemail_local_after_email',
      'voicemail_tutorial', 'voicemail_recording_instructions',
      'voicemail_recording_options', 'voicemail_enabled',
    ];

    $fields = [
      'domain_uuid', 'voicemail_id', 'voicemail_password',
      'voicemail_mail_to', 'voicemail_sms_to',
      'voicemail_transcription_enabled', 'voicemail_file',
      'voicemail_local_after_email', 'voicemail_tutorial',
      'voicemail_recording_instructions', 'voicemail_recording_options',
      'voicemail_alternate_greet_id', 'voicemail_enabled', 'voicemail_description',
    ];

    $values = [];
    foreach ($fields as $f) {
      $val = $this->$f;
      if (in_array($f, $bool_fields)) {
        $val = ($val === true || $val === 'true' || $val === 1 || $val === '1') ? 'true' : 'false';
      }
      $values[$f] = ($val === '') ? null : $val;
    }

    try {
      if (empty($this->voicemail_uuid)) {
        $this->voicemail_uuid = self::generate_uuid();
        $values['voicemail_uuid'] = $this->voicemail_uuid;
        $cols = implode(', ', array_keys($values));
        $phs  = implode(', ', array_fill(0, count($values), '?'));
        $pdo->prepare("INSERT INTO v_voicemails ($cols) VALUES ($phs)")
            ->execute(array_values($values));
      } else {
        $set  = implode(', ', array_map(fn($c) => "$c = ?", array_keys($values)));
        $pdo->prepare("UPDATE v_voicemails SET $set WHERE voicemail_uuid = ?")
            ->execute([...array_values($values), $this->voicemail_uuid]);
      }
    } catch (\PDOException $e) {
      throw new CoreException(500, 'Voicemail save failed: ' . $e->getMessage());
    }

    $this->sync_fs_dialplan();
    return $this->voicemail_uuid;
  }

  public function delete()
  {
    if (empty($this->voicemail_uuid)) {
      throw new CoreException(400, 'Missing voicemail_uuid');
    }
    $pdo = FpbxDomain::fpbx_db();
    // Guard: block deletion if any extension shares this voicemail number
    $stmt = $pdo->prepare(
      "SELECT extension FROM v_extensions WHERE domain_uuid = :domain_uuid AND extension = :ext LIMIT 5"
    );
    $stmt->execute(['domain_uuid' => $this->domain_uuid, 'ext' => $this->voicemail_id]);
    $exts = $stmt->fetchAll(\PDO::FETCH_COLUMN);
    if (!empty($exts)) {
      throw new CoreException(409,
        "Cannot delete: Extension(s) " . implode(', ', $exts) . " use this voicemail. Update those extensions first.");
    }
    // delete greetings first (by voicemail_id + domain_uuid)
    $pdo->prepare(
      "DELETE FROM v_voicemail_greetings WHERE voicemail_id = ? AND domain_uuid = ?"
    )->execute([$this->voicemail_id, $this->domain_uuid]);
    $pdo->prepare("DELETE FROM v_voicemails WHERE voicemail_uuid = ?")
        ->execute([$this->voicemail_uuid]);
    $this->sync_fs_dialplan(true);
    return true;
  }

  private function sync_fs_dialplan($delete = false)
  {
    $dp_dir   = '/usr/ictcore/etc/freeswitch/dialplan/voicemails';
    $dp_file  = $dp_dir . '/' . $this->voicemail_uuid . '.xml';
    // Voicemail users must sit inside the same <domain> block as that tenant's extensions,
    // because mod_voicemail resolves a mailbox with a domain-scoped directory lookup.
    $vm_domain = FpbxDomain::get_domain_name($this->domain_uuid);
    $dir_dir   = FpbxDomain::directory_path('voicemails', $vm_domain);
    $dir_file  = $dir_dir . '/' . $this->voicemail_uuid . '.xml';

    if ($delete) {
      if (file_exists($dp_file))  @unlink($dp_file);
      if (file_exists($dir_file)) @unlink($dir_file);
      // An extension with this number carried the box's settings; drop them.
      self::refresh_extension($this->domain_uuid, (string)$this->voicemail_id);
    } else {
      // mod_voicemail resolves the mailbox with a domain-scoped directory lookup, and
      // every voicemail <user> lives inside the single <domain> wrapper the FreeSWITCH
      // directory declares. Passing the FusionPBX domain name (tenant.local, ...) makes
      // that lookup fail for every sub-tenant, so use the directory's own domain.
      $fpbx_domain = FpbxDomain::get_domain_name($this->domain_uuid) ?: 'localhost';
      $domain      = $fpbx_domain;
      $vm_id    = htmlspecialchars((string)$this->voicemail_id, ENT_XML1, 'UTF-8');
      $e_dom    = htmlspecialchars($domain, ENT_XML1, 'UTF-8');

      // Dialplan entry: route *99<id> to voicemail app
      if (!is_dir($dp_dir)) @mkdir($dp_dir, 0755, true);
      $dp_xml  = '<?xml version="1.0" encoding="utf-8"?>' . "\n<include>\n";
      $dp_xml .= "  <extension name=\"voicemail_{$vm_id}\" continue=\"false\">\n";
      $dp_xml .= "    <condition field=\"destination_number\" expression=\"^\\*99{$vm_id}\$\">\n";
      $dp_xml .= "      <action application=\"answer\"/>\n";
      $dp_xml .= "      <action application=\"voicemail\" data=\"default {$e_dom} {$vm_id}\"/>\n";
      $dp_xml .= "    </condition>\n  </extension>\n</include>\n";
      file_put_contents($dp_file, $dp_xml);

      // Directory entry for the box itself, or its settings on the extension that
      // shares its number (see resync_box()).
      self::resync_box($this->domain_uuid, (string)$this->voicemail_id, true);
    }

    @touch('/etc/freeswitch/dialplan/ictcore.xml');
    // Rewriting the wrapper changes its mtime, which is what makes FreeSWITCH re-expand
    // the include globs -- a touch alone would not pick up a new tenant's domain block.
    FpbxDomain::write_directory_wrapper();

    try {
      if (class_exists('\\ICT\\Core\\Realtime')) {
        \ICT\Core\Realtime::run_cmd('reloadxml');
      }
    } catch (\Throwable $ex) {
      Corelog::log("Voicemail reloadxml failed: " . $ex->getMessage(), Corelog::WARNING);
    }
  }

  /**
   * The box's directory params (vm-password, vm-mailto, ...), or null when the
   * domain has no box with this id.
   */
  public static function directory_params($domain_uuid, string $voicemail_id): ?string
  {
    if (empty($domain_uuid) || $voicemail_id === '') return null;
    $stmt = FpbxDomain::fpbx_db()->prepare(
      "SELECT * FROM v_voicemails WHERE domain_uuid = ? AND voicemail_id = ? LIMIT 1");
    $stmt->execute([$domain_uuid, $voicemail_id]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$row) return null;

    $e      = fn($s) => htmlspecialchars((string)$s, ENT_XML1, 'UTF-8');
    $truthy = fn($v) => ($v === true || $v === 'true' || $v === 1 || $v === '1');
    $pass   = $row['voicemail_password'] ?: $row['voicemail_id'];
    $attach = (($row['voicemail_file'] ?? '') === 'attach') ? 'true' : 'false';
    $keep   = $truthy($row['voicemail_local_after_email'] ?? false) ? 'true' : 'false';
    return "    <param name=\"vm-password\" value=\"{$e($pass)}\"/>\n"
         . "    <param name=\"vm-mailto\" value=\"{$e($row['voicemail_mail_to'] ?? '')}\"/>\n"
         . "    <param name=\"vm-attach-file\" value=\"{$attach}\"/>\n"
         . "    <param name=\"vm-keep-local-after-email\" value=\"{$keep}\"/>\n";
  }

  /**
   * Write the directory entry for box $voicemail_id.
   *
   * A box may share its number with an extension (mailbox 1001 for extension 1001).
   * Two <user id="1001"> in one domain made mod_voicemail check the PIN against the
   * extension's entry, which had no vm-password, so every login failed. When a voice
   * extension with that number has a directory entry, the box's params go on that
   * entry instead (FpbxExtension::sync_fs_directory() asks directory_params()) and
   * the box writes no user of its own. Otherwise the box gets its own entry.
   *
   * @param bool $refresh_extension rewrite the sharing extension's entry too; false
   *             when the extension itself is the caller.
   */
  public static function resync_box($domain_uuid, string $voicemail_id, bool $refresh_extension = true): void
  {
    if (empty($domain_uuid) || $voicemail_id === '') return;
    $stmt = FpbxDomain::fpbx_db()->prepare(
      "SELECT voicemail_uuid FROM v_voicemails WHERE domain_uuid = ? AND voicemail_id = ? LIMIT 1");
    $stmt->execute([$domain_uuid, $voicemail_id]);
    $vm_uuid = $stmt->fetchColumn();
    if (!$vm_uuid) return;

    $domain   = FpbxDomain::get_domain_name($domain_uuid);
    $dir_dir  = FpbxDomain::directory_path('voicemails', $domain);
    $dir_file = $dir_dir . '/' . $vm_uuid . '.xml';

    if (self::extension_entry($domain_uuid, $voicemail_id) !== null) {
      if (file_exists($dir_file)) @unlink($dir_file);
      if ($refresh_extension) self::refresh_extension($domain_uuid, $voicemail_id);
      return;
    }

    $e = fn($s) => htmlspecialchars((string)$s, ENT_XML1, 'UTF-8');
    if (!is_dir($dir_dir)) @mkdir($dir_dir, 0755, true);
    file_put_contents($dir_file,
      "<user id=\"{$e($voicemail_id)}\">\n"
      . "  <params>\n" . self::directory_params($domain_uuid, $voicemail_id) . "  </params>\n"
      . "  <variables>\n"
      . "    <variable name=\"domain_name\" value=\"{$e($domain)}\"/>\n"
      . "    <variable name=\"user_context\" value=\"ictcore\"/>\n"
      . "  </variables>\n"
      . "</user>\n");
  }

  /** uuid of the voice extension with this number that has a directory entry, else null. */
  private static function extension_entry($domain_uuid, string $number): ?string
  {
    $stmt = FpbxDomain::fpbx_db()->prepare(
      "SELECT extension_uuid FROM v_extensions WHERE domain_uuid = ? AND extension = ?");
    $stmt->execute([$domain_uuid, $number]);
    $dir = FpbxDomain::directory_path('fpbx_extensions', FpbxDomain::get_domain_name($domain_uuid));
    foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $uuid) {
      if (file_exists($dir . '/' . $uuid . '.xml')) return $uuid;
    }
    return null;
  }

  /** Rewrite the directory entry of the extension sharing this number, if any. */
  private static function refresh_extension($domain_uuid, string $number): void
  {
    $uuid = self::extension_entry($domain_uuid, $number);
    if ($uuid === null) return;
    try {
      (new FpbxExtension($uuid))->resync_directory();
    } catch (\Throwable $ex) {
      Corelog::log("Voicemail: refreshing extension {$number} failed: " . $ex->getMessage(), Corelog::WARNING);
    }
  }

  private static function generate_uuid()
  {
    return sprintf(
      '%04x%04x-%04x-%04x-%04x-%04x%04x%04x',
      mt_rand(0, 0xffff), mt_rand(0, 0xffff),
      mt_rand(0, 0xffff),
      mt_rand(0, 0x0fff) | 0x4000,
      mt_rand(0, 0x3fff) | 0x8000,
      mt_rand(0, 0xffff), mt_rand(0, 0xffff), mt_rand(0, 0xffff)
    );
  }
}
