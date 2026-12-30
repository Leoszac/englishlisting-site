<?php
// Private mailbox bridge for hello@englishlisting.com (used by the site's editor).
// Auth: POST with header X-Token matching ~/el-mail/token (outside docroot). No secrets in this file.
header('Content-Type: application/json; charset=utf-8');
header('X-Robots-Tag: noindex');
$home = dirname(__DIR__, 2);
$tokFile = "$home/el-mail/token";
$tok = is_file($tokFile) ? trim(file_get_contents($tokFile)) : '';
$given = $_SERVER['HTTP_X_TOKEN'] ?? '';
if ($_SERVER['REQUEST_METHOD'] !== 'POST' || strlen($tok) < 32 || !hash_equals($tok, $given)) {
  usleep(300000); http_response_code(404); echo '{}'; exit;
}
$box = "$home/mail/englishlisting.com/hello";
$folders = ['INBOX' => $box, 'Sent' => "$box/.Sent", 'spam' => "$box/.spam", 'Junk' => "$box/.Junk"];
$a = $_POST['a'] ?? 'list';

function files_in($dir) {
  $out = [];
  foreach (['new', 'cur'] as $sub) {
    foreach (glob("$dir/$sub/*") ?: [] as $f) $out[] = ['id' => $sub . '/' . basename($f), 'path' => $f, 'mtime' => filemtime($f), 'size' => filesize($f)];
  }
  usort($out, fn($x, $y) => $y['mtime'] <=> $x['mtime']);
  return $out;
}
function safe_path($dir, $id) {
  if (!preg_match('#^(new|cur)/[A-Za-z0-9._,:=+\-]+$#', $id)) return null;
  $p = "$dir/$id";
  return is_file($p) ? $p : null;
}

if ($a === 'list') {
  $res = [];
  foreach ($folders as $name => $dir) {
    foreach (files_in($dir) as $f) {
      $h = file_get_contents($f['path'], false, null, 0, 12000);
      $cut = strpos($h, "\r\n\r\n"); if ($cut === false) $cut = strpos($h, "\n\n");
      $res[] = ['folder' => $name, 'id' => $f['id'], 'mtime' => $f['mtime'], 'size' => $f['size'], 'headers' => $cut !== false ? substr($h, 0, $cut) : $h];
    }
  }
  echo json_encode(['messages' => $res]); exit;
}
if ($a === 'get') {
  $dir = $folders[$_POST['folder'] ?? 'INBOX'] ?? null;
  $p = $dir ? safe_path($dir, $_POST['id'] ?? '') : null;
  if (!$p) { echo json_encode(['error' => 'not found']); exit; }
  echo json_encode(['raw' => base64_encode(file_get_contents($p))]); exit;
}
if ($a === 'seen') {
  $p = safe_path($box, $_POST['id'] ?? '');
  if ($p && str_starts_with($_POST['id'], 'new/')) { rename($p, "$box/cur/" . basename($p) . ':2,S'); }
  echo json_encode(['ok' => (bool)$p]); exit;
}
if ($a === 'send') {
  $to = trim($_POST['to'] ?? '');
  $subject = trim($_POST['subject'] ?? '');
  $body = (string)($_POST['body'] ?? '');
  if (!filter_var($to, FILTER_VALIDATE_EMAIL) || $subject === '' || $body === '' || preg_match('/[\r\n]/', $to . $subject)) { echo json_encode(['error' => 'bad input']); exit; }
  $mid = '<' . bin2hex(random_bytes(12)) . '@englishlisting.com>';
  $headers = "From: EnglishListing <hello@englishlisting.com>\r\nReply-To: hello@englishlisting.com\r\nMessage-ID: $mid\r\nMIME-Version: 1.0\r\nContent-Type: text/plain; charset=UTF-8\r\nContent-Transfer-Encoding: 8bit";
  $irt = trim($_POST['in_reply_to'] ?? '');
  if ($irt !== '' && preg_match('/^<[^<>\r\n]{3,250}>$/', $irt)) $headers .= "\r\nIn-Reply-To: $irt\r\nReferences: $irt";
  $encSubj = '=?UTF-8?B?' . base64_encode($subject) . '?=';
  $ok = mail($to, $encSubj, $body, $headers, '-fhello@englishlisting.com');
  if ($ok && is_dir("$box/.Sent/cur")) {
    $copy = "To: $to\r\nSubject: $encSubj\r\nDate: " . date('r') . "\r\n$headers\r\n\r\n$body";
    file_put_contents("$box/.Sent/cur/" . time() . '.' . bin2hex(random_bytes(4)) . '.el:2,S', $copy);
  }
  echo json_encode(['ok' => $ok, 'message_id' => $mid]); exit;
}
echo json_encode(['error' => 'unknown action']);
