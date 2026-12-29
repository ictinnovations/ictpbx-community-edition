<?php
// RestServer getMime() must drop a "; charset=utf-8" suffix from Content-Type,
// or JSON bodies are never decoded and every POST saves an empty row.
// Same patch the installers re-apply after every composer run.
$f = $argv[1];
$s = file_get_contents($f);
if (strpos($s, 'strpos($mime') !== false) {
  exit(0); // already patched
}
$n = '$mime = strtolower(trim($_SERVER["CONTENT_TYPE"]));';
$r = $n . "\n\t\t\tif ((\$sc = strpos(\$mime, \";\")) !== false) { \$mime = trim(substr(\$mime, 0, \$sc)); }";
if (strpos($s, $n) === false) {
  fwrite(STDERR, "RestServer getMime() not found\n");
  exit(1);
}
file_put_contents($f, str_replace($n, $r, $s));
