<?php
/**
 * Ribalta — AI generation of "lettura" scripts through the Claude API.
 *
 *   POST generate.php          body {job, passphrase, description, num_characters, characters?}
 *                              -> {id} or {error}
 *   GET  generate.php?job=XXX  -> {status: running|done|error, id, title, error}
 *
 * A generation takes minutes, so the POST keeps the connection alive by sending
 * spaces (valid JSON whitespace) before the final object. The script is saved
 * here, not by the browser: if the connection drops, the work still completes
 * and the client finds the result through the job id it chose itself.
 *
 * Once the spaces have started the HTTP status is already 200: from then on,
 * errors are reported only through the "error" field.
 *
 * The system prompt, prompts/lettura.md, is the server-side copy of the Claude Code
 * skill .claude/skills/ribalta-lettura/SKILL.md: change a writing rule in both.
 *
 * Credentials live in secrets.php, which is NOT in the repo (the repo is public):
 * the deploy workflow writes it from the GitHub secrets ANTHROPIC_API_KEY and
 * RIBALTA_AI_PASSPHRASE. It returns array('anthropic_key' => ..., 'passphrase' => ...).
 */

const MODEL          = 'claude-opus-5-5';
const EFFORT         = 'medium';
const MAX_TOKENS     = 32000;
const COLLECTION     = 'AI';
const AUTHOR         = 'Claude';
const DAILY_LIMIT    = 20;   // generations per 24h, across all users
const MAX_RUNNING    = 3;    // at the same time: each one keeps a PHP process busy for minutes
const MIN_CHARACTERS = 2;
const MAX_CHARACTERS = 8;
const MAX_SCENES     = 3;

ini_set('display_errors', '0'); // a PHP notice in the output would break the JSON
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

function fail($code, $msg) {
  http_response_code($code);
  echo json_encode(array('error' => $msg), JSON_UNESCAPED_UNICODE);
  exit;
}

function connectDb() {
  $config = require __DIR__ . '/config.php';
  return new PDO($config['dsn'], $config['user'], $config['pass'], array(
    PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
  ));
}

function isJobId($v) {
  return is_string($v) && preg_match('/^[0-9a-f]{32}$/', $v) === 1;
}

/** Trimmed, length-capped string from untrusted input; '' when it isn't a string. */
function cleanStr($v, $max) {
  return is_string($v) ? mb_substr(trim($v), 0, $max) : '';
}

// ---------- Claude API ----------

/** An error whose message is meant for the user. */
class GenerationError extends Exception {}

function scriptSchema() {
  $str = array('type' => 'string');
  $obj = function ($properties, $required) {
    return array(
      'type' => 'object',
      'properties' => $properties,
      'required' => $required,
      'additionalProperties' => false,
    );
  };
  $line = $obj(array(
    'type'    => array('type' => 'string', 'const' => 'line'),
    'speaker' => $str,
    'to'      => array('type' => 'array', 'items' => $str),
    'line'    => $str,
  ), array('type', 'speaker', 'to', 'line'));
  $stage = $obj(array(
    'type'    => array('type' => 'string', 'const' => 'stage_direction'),
    'action'  => $str,
    'context' => $str,
  ), array('type', 'action'));
  return $obj(array(
    'title'       => $str,
    'language'    => $str,
    'description' => $str,
    'characters'  => array('type' => 'array', 'items' =>
      $obj(array('name' => $str, 'description' => $str), array('name', 'description'))),
    'scenes'      => array('type' => 'array', 'items' =>
      $obj(array(
        'title'   => $str,
        'setting' => $str,
        'music'   => $str,
        'beats'   => array('type' => 'array', 'items' => array('anyOf' => array($line, $stage))),
      ), array('title', 'setting', 'beats'))),
  ), array('title', 'language', 'description', 'characters', 'scenes'));
}

/** Keeps the browser and any proxy from timing out while Claude works. */
function heartbeat() {
  static $last = 0;
  if (time() - $last < 2) return;
  $last = time();
  echo ' ';
  flush();
}

/** One streamed request. Returns array(text, input_tokens, output_tokens). */
function callClaude($apiKey, $userMessage) {
  $body = json_encode(array(
    'model'         => MODEL,
    'max_tokens'    => MAX_TOKENS,
    'stream'        => true,
    'system'        => file_get_contents(__DIR__ . '/prompts/lettura.md'),
    'messages'      => array(array('role' => 'user', 'content' => $userMessage)),
    'output_config' => array(
      'effort' => EFFORT,
      'format' => array('type' => 'json_schema', 'schema' => scriptSchema()),
    ),
    // If a safety classifier declines by mistake, the API retries on another model.
    'fallbacks'     => 'default',
  ), JSON_UNESCAPED_UNICODE);

  $text = '';
  $stopReason = null;
  $streamError = null;
  $inputTokens = 0;
  $outputTokens = 0;
  $buffer = '';   // incomplete SSE line
  $head = '';     // start of the raw body, for non-200 responses

  $ch = curl_init('https://api.anthropic.com/v1/messages');
  curl_setopt_array($ch, array(
    CURLOPT_POST           => true,
    CURLOPT_POSTFIELDS     => $body,
    CURLOPT_HTTPHEADER     => array(
      'Content-Type: application/json',
      'x-api-key: ' . $apiKey,
      'anthropic-version: 2026-10-21',
      'anthropic-beta: server-side-fallback-2026-07-01',
    ),
    CURLOPT_CONNECTTIMEOUT => 15,
    CURLOPT_TIMEOUT        => 600,
    // Called about once a second even when no data arrives (Claude is thinking).
    CURLOPT_NOPROGRESS     => false,
    CURLOPT_PROGRESSFUNCTION => function () { heartbeat(); return 0; },
    CURLOPT_WRITEFUNCTION  => function ($ch, $chunk) use (
      &$buffer, &$head, &$text, &$stopReason, &$streamError, &$inputTokens, &$outputTokens
    ) {
      if (strlen($head) < 4096) $head .= $chunk;
      $buffer .= $chunk;
      while (($nl = strpos($buffer, "\n")) !== false) {
        $row = trim(substr($buffer, 0, $nl));
        $buffer = substr($buffer, $nl + 1);
        if (strncmp($row, 'data:', 5) !== 0) continue;
        $ev = json_decode(substr($row, 5), true);
        if (!is_array($ev) || !isset($ev['type'])) continue;
        if ($ev['type'] === 'content_block_delta') {
          if (isset($ev['delta']['type']) && $ev['delta']['type'] === 'text_delta') $text .= $ev['delta']['text'];
        } elseif ($ev['type'] === 'message_start') {
          if (isset($ev['message']['usage']['input_tokens'])) $inputTokens = (int)$ev['message']['usage']['input_tokens'];
        } elseif ($ev['type'] === 'message_delta') {
          if (isset($ev['delta']['stop_reason'])) $stopReason = $ev['delta']['stop_reason'];
          if (isset($ev['usage']['output_tokens'])) $outputTokens = (int)$ev['usage']['output_tokens'];
        } elseif ($ev['type'] === 'error') {
          $streamError = isset($ev['error']['type']) ? $ev['error']['type'] : 'unknown';
        }
      }
      return strlen($chunk);
    },
  ));
  $ok = curl_exec($ch);
  $curlError = curl_error($ch);
  $status = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);

  if ($status !== 0 && $status !== 200) {
    error_log("Ribalta AI: HTTP $status from Claude API: " . substr($head, 0, 1000));
    if ($status === 401 || $status === 403) throw new GenerationError('La chiave API di Claude non è valida.');
    if ($status === 402) throw new GenerationError('Il credito dell’API di Claude è esaurito.');
    if ($status === 429) throw new GenerationError('Limite di utilizzo dell’API raggiunto: riprova più tardi.');
    if ($status >= 500) throw new GenerationError('Claude è sovraccarico in questo momento: riprova fra poco.');
    throw new GenerationError('La richiesta a Claude è stata rifiutata (errore ' . $status . ').');
  }
  if (!$ok || $streamError !== null || $stopReason === null) {
    error_log("Ribalta AI: interrupted response. curl: $curlError, stream: $streamError");
    throw new GenerationError('La risposta di Claude si è interrotta: riprova.');
  }
  if ($stopReason === 'refusal') throw new GenerationError('Claude non può scrivere un copione su questo tema.');
  if ($stopReason === 'max_tokens') throw new GenerationError('Il copione è venuto troppo lungo: prova con una descrizione più semplice.');
  return array('text' => $text, 'input_tokens' => $inputTokens, 'output_tokens' => $outputTokens);
}

// ---------- Script checks (PHP side of the skill's validate.py) ----------

/** Fixes what can be fixed without rewriting the text. Expects schema-valid input. */
function normalizeScript($script) {
  $byKey = array();
  foreach ($script['characters'] as $i => $c) {
    $name = trim($c['name']);
    $script['characters'][$i] = array('name' => $name, 'description' => trim($c['description']));
    $byKey[mb_strtolower($name)] = $name;
  }
  $canon = function ($name) use ($byKey) {
    $name = trim($name);
    $key = mb_strtolower($name);
    return isset($byKey[$key]) ? $byKey[$key] : $name;
  };

  $scenes = array();
  foreach ($script['scenes'] as $i => $scene) {
    $beats = array();
    foreach ($scene['beats'] as $beat) {
      if ($beat['type'] === 'stage_direction') {
        if (trim($beat['action']) === '') continue;
        $out = array('type' => 'stage_direction', 'action' => trim($beat['action']));
        if (isset($beat['context']) && trim($beat['context']) !== '') $out['context'] = trim($beat['context']);
        $beats[] = $out;
        continue;
      }
      if (trim($beat['line']) === '') continue;
      $speaker = $canon($beat['speaker']);
      $to = array_values(array_unique(array_filter(array_map($canon, $beat['to']), 'strlen')));
      $prev = count($beats) - 1;
      if ($prev >= 0 && $beats[$prev]['type'] === 'line' && $beats[$prev]['speaker'] === $speaker) {
        // Same actor twice in a row: one beat, addressed to everyone.
        $beats[$prev]['line'] .= ' ' . trim($beat['line']);
        $beats[$prev]['to'] = array_values(array_unique(array_merge($beats[$prev]['to'], $to)));
        continue;
      }
      $beats[] = array('type' => 'line', 'speaker' => $speaker, 'to' => $to, 'line' => trim($beat['line']));
    }
    foreach ($beats as $b => $beat) {
      if ($beat['type'] !== 'line') continue;
      if (count($beat['to']) === 0) $beats[$b]['to'] = 'Gruppo';
      elseif (count($beat['to']) === 1) $beats[$b]['to'] = $beat['to'][0];
    }
    $out = array('id' => 'scene_' . ($i + 1), 'title' => trim($scene['title']), 'setting' => trim($scene['setting']));
    if (isset($scene['music']) && trim($scene['music']) !== '') $out['music'] = trim($scene['music']);
    $out['beats'] = $beats;
    $scenes[] = $out;
  }
  $script['scenes'] = $scenes;
  return $script;
}

/** Returns the list of problems, worded for Claude. Empty = good to save. */
function scriptProblems($script, $numCharacters, $givenNames) {
  $problems = array();
  if (trim($script['title']) === '') $problems[] = 'The title is empty.';
  $names = array_map(function ($c) { return $c['name']; }, $script['characters']);
  if (count($names) !== $numCharacters) {
    $problems[] = "The cast has " . count($names) . " characters instead of exactly $numCharacters.";
  }
  if (count(array_unique($names)) !== count($names)) $problems[] = 'Two characters have the same name.';
  foreach (array_diff($givenNames, $names) as $missing) {
    $problems[] = "The character \"$missing\" requested by the user is missing (the name must be identical).";
  }
  $n = count($script['scenes']);
  if ($n < 1 || $n > MAX_SCENES) $problems[] = "There are $n scenes; the allowed range is 1 to " . MAX_SCENES . '.';
  $speaking = array();
  foreach ($script['scenes'] as $scene) {
    if (count($scene['beats']) === 0) $problems[] = $scene['id'] . ' has no beats.';
    foreach ($scene['beats'] as $beat) {
      if ($beat['type'] === 'line') $speaking[$beat['speaker']] = true;
    }
  }
  $speaking = array_map('strval', array_keys($speaking));
  foreach (array_diff($speaking, $names) as $unknown) {
    $problems[] = "The speaker \"$unknown\" is not one of the characters.";
  }
  foreach (array_diff($names, $speaking) as $silent) {
    $problems[] = "The character \"$silent\" never speaks.";
  }
  return $problems;
}

/** Generates a script, asking for one correction if it breaks a hard rule. */
function generateScript($apiKey, $brief, $givenNames) {
  $request = "Write the script for this brief.\n\n"
    . json_encode($brief, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
  $message = $request;
  $usage = array('input_tokens' => 0, 'output_tokens' => 0);
  for ($attempt = 0; $attempt < 2; $attempt++) {
    $res = callClaude($apiKey, $message);
    $usage['input_tokens'] += $res['input_tokens'];
    $usage['output_tokens'] += $res['output_tokens'];
    $script = json_decode($res['text'], true);
    if (!is_array($script) || !isset($script['characters'], $script['scenes'])) {
      $problems = array('The output was not a valid script object.');
      continue;
    }
    $script = normalizeScript($script);
    $problems = scriptProblems($script, $brief['num_characters'], $givenNames);
    if (count($problems) === 0) return array($script, $usage);
    $message = $request
      . "\n\nThis draft breaks some rules. Return the complete script with the problems fixed, changing nothing else.\n\n"
      . "Problems:\n- " . implode("\n- ", $problems)
      . "\n\nDraft:\n" . json_encode($script, JSON_UNESCAPED_UNICODE);
  }
  error_log('Ribalta AI: draft still invalid after correction: ' . implode(' | ', $problems));
  throw new GenerationError('Il copione generato non rispettava le regole: riprova.');
}

// ---------- Request handling ----------

try {
  $pdo = connectDb();
} catch (PDOException $e) {
  fail(500, 'Connessione al database fallita');
}

if ($_SERVER['REQUEST_METHOD'] === 'GET') {
  $job = isset($_GET['job']) ? $_GET['job'] : '';
  if (!isJobId($job)) fail(400, 'Parametro job non valido');
  $stmt = $pdo->prepare(
    'SELECT g.status, g.script_id, g.error, s.title
     FROM ai_generations g LEFT JOIN scripts s ON s.id = g.script_id
     WHERE g.job = ?');
  $stmt->execute(array($job));
  $row = $stmt->fetch();
  if (!$row) fail(404, 'Generazione non trovata');
  echo json_encode(array(
    'status' => $row['status'],
    'id'     => $row['script_id'] === null ? null : (int)$row['script_id'],
    'title'  => $row['title'],
    'error'  => $row['error'],
  ), JSON_UNESCAPED_UNICODE);
  exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') fail(405, 'Usa GET o POST');

$secrets = is_file(__DIR__ . '/secrets.php') ? require __DIR__ . '/secrets.php' : array();
// Without a passphrase anyone could spend the API credit: refuse to run.
if (empty($secrets['anthropic_key']) || empty($secrets['passphrase'])) {
  fail(503, 'La generazione con AI non è configurata su questo server.');
}

$body = json_decode(file_get_contents('php://input'), true);
if (!is_array($body)) fail(400, 'Body JSON non valido');

$passphrase = isset($body['passphrase']) && is_string($body['passphrase']) ? $body['passphrase'] : '';
if (!hash_equals((string)$secrets['passphrase'], $passphrase)) {
  sleep(1); // slow down guessing
  fail(403, 'Parola d’ordine sbagliata.');
}

$job = isset($body['job']) ? $body['job'] : '';
if (!isJobId($job)) fail(400, 'Parametro job non valido');

$description = cleanStr(isset($body['description']) ? $body['description'] : '', 4000);
if (mb_strlen($description) < 10) fail(400, 'Descrivi il copione con almeno una frase.');

$numCharacters = isset($body['num_characters']) ? (int)$body['num_characters'] : 0;
if ($numCharacters < MIN_CHARACTERS || $numCharacters > MAX_CHARACTERS) {
  fail(400, 'Il numero di personaggi va da ' . MIN_CHARACTERS . ' a ' . MAX_CHARACTERS . '.');
}

$characters = array();
$givenNames = array();
foreach (isset($body['characters']) && is_array($body['characters']) ? $body['characters'] : array() as $c) {
  if (!is_array($c)) continue;
  $name = cleanStr(isset($c['name']) ? $c['name'] : '', 80);
  $desc = cleanStr(isset($c['description']) ? $c['description'] : '', 500);
  if ($name === '' && $desc === '') continue;
  $entry = array();
  if ($name !== '') { $entry['name'] = $name; $givenNames[] = $name; }
  if ($desc !== '') $entry['description'] = $desc;
  $characters[] = $entry;
}
if (count($characters) > $numCharacters) fail(400, 'Hai descritto più personaggi di quelli richiesti.');
if (count(array_unique(array_map('mb_strtolower', $givenNames))) !== count($givenNames)) {
  fail(400, 'Due personaggi hanno lo stesso nome.');
}

$today = (int)$pdo->query('SELECT COUNT(*) FROM ai_generations WHERE created_at > NOW() - INTERVAL 1 DAY')->fetchColumn();
if ($today >= DAILY_LIMIT) fail(429, 'Limite giornaliero di copioni AI raggiunto: riprova domani.');

// A job still "running" after 20 minutes was cut off by the server: it doesn't count.
$running = (int)$pdo->query("SELECT COUNT(*) FROM ai_generations
  WHERE status = 'running' AND created_at > NOW() - INTERVAL 20 MINUTE")->fetchColumn();
if ($running >= MAX_RUNNING) {
  fail(429, 'Ci sono già ' . MAX_RUNNING . ' copioni in scrittura: riprova fra qualche minuto.');
}

try {
  $pdo->prepare('INSERT INTO ai_generations (job) VALUES (?)')->execute(array($job));
} catch (PDOException $e) {
  if ($e->getCode() === '23000') fail(409, 'Generazione già avviata');
  throw $e;
}
$pdo = null; // reopened at the end: the server would close an idle connection anyway

// From here on the work completes even if the browser goes away.
ignore_user_abort(true);
set_time_limit(0);
ini_set('zlib.output_compression', '0');
header('X-Accel-Buffering: no');
while (ob_get_level() > 0) ob_end_flush();

function finishJob($job, $scriptId, $error, $usage) {
  connectDb()->prepare(
    'UPDATE ai_generations SET status = ?, script_id = ?, error = ?, input_tokens = ?, output_tokens = ? WHERE job = ?'
  )->execute(array(
    $error === null ? 'done' : 'error', $scriptId, $error, $usage['input_tokens'], $usage['output_tokens'], $job,
  ));
}

$noUsage = array('input_tokens' => 0, 'output_tokens' => 0);
try {
  $brief = array('description' => $description, 'num_characters' => $numCharacters);
  if (count($characters) > 0) $brief['characters'] = $characters;
  list($script, $usage) = generateScript($secrets['anthropic_key'], $brief, $givenNames);

  $title = mb_substr(trim($script['title']), 0, 255);
  $language = trim($script['language']) !== '' ? mb_substr(trim($script['language']), 0, 8) : 'it';
  unset($script['title'], $script['language']); // row columns, not part of the document
  $pdo = connectDb();
  $pdo->prepare(
    'INSERT INTO scripts (title, mode, language, collection, actors, scenes, author, content)
     VALUES (?, ?, ?, ?, ?, ?, ?, ?)'
  )->execute(array(
    $title, 'lettura', $language, COLLECTION, count($script['characters']), count($script['scenes']), AUTHOR,
    json_encode($script, JSON_UNESCAPED_UNICODE),
  ));
  $id = (int)$pdo->lastInsertId();
  finishJob($job, $id, null, $usage);
  echo json_encode(array('id' => $id));
} catch (Throwable $e) {
  $msg = $e instanceof GenerationError ? $e->getMessage() : 'Errore interno durante la generazione.';
  if (!($e instanceof GenerationError)) error_log('Ribalta AI: ' . $e);
  try { finishJob($job, null, $msg, $noUsage); } catch (Throwable $e2) { error_log('Ribalta AI: ' . $e2); }
  echo json_encode(array('error' => $msg), JSON_UNESCAPED_UNICODE);
}
