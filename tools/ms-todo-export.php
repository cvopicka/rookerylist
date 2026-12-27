<?php
/**
 * Microsoft To Do -> JSON export (read-only), via the Microsoft Graph API.
 *
 *   php tools/ms-todo-export.php --client-id=<Application (client) ID> [--out=DIR]
 *
 * Signs in with the device-code flow (you approve a short code in your browser) and requests only
 * the delegated, read-only "Tasks.Read" permission (plus "offline_access", so a long export can
 * renew its one-hour sign-in). Tokens are kept in memory and never written to disk. Output: DIR/ms-todo-export-<UTC timestamp>/
 *     export.json        all lists -> tasks (incl. body/notes, dates, importance, status,
 *                        checklistItems = steps, linkedResources, attachment metadata)
 *     attachments/...    attachment files
 *     manifest.json      counts + SHA-256 of every file (integrity check for the NAS copy)
 * The folder contains your personal data: keep it private (it is gitignored in this repo).
 *
 * Needs only PHP 8.1+ with openssl (no curl). BSD-3-Clause, part of RookeryList.
 */
declare(strict_types=1);

const SCOPE = 'https://graph.microsoft.com/Tasks.Read offline_access';
$LOGIN = rtrim(getenv('MSTODO_LOGIN_BASE') ?: 'https://login.microsoftonline.com/consumers', '/');   // overridable for tests only
$GRAPH = rtrim(getenv('MSTODO_GRAPH_BASE') ?: 'https://graph.microsoft.com/v1.0', '/');
// One reply may take at most this long in total and be at most this big (a page of tasks is ~100 KB,
// the biggest attachment To Do allows is 25 MB, ~34 MB as base64). A reply that trickles in forever
// would otherwise never end: the stream timeout only fires when NOTHING arrives (seen 2026-11-28).
const MAX_REPLY_BYTES = 64 * 1024 * 1024;
$REPLY_SECONDS = max(1, (int) (getenv('MSTODO_REPLY_SECONDS') ?: 300));                              // overridable for tests only

$opts = getopt('', ['client-id:', 'out::', 'help']);
if (isset($opts['help']) || empty($opts['client-id'])) {
    fwrite(STDERR, "Usage: php tools/ms-todo-export.php --client-id=<Application (client) ID> [--out=DIR]\n");
    exit(isset($opts['help']) ? 0 : 1);
}
$clientId = (string) $opts['client-id'];
if (!preg_match('/^[0-9a-f-]{36}$/i', $clientId)) {
    fail('That does not look like an Application (client) ID.');
}
$outBase = rtrim((string) ($opts['out'] ?? '.'), '/');

function out(string $s): void { fwrite(STDOUT, $s . PHP_EOL); }
function fail(string $s): never { fwrite(STDERR, "Error: $s" . PHP_EOL); exit(1); }

/** A Graph request that failed for good; carries what a paged read collected before failing. */
final class GraphError extends RuntimeException
{
    /** @var list<array<string, mixed>> */
    public array $partial = [];
}

/**
 * Minimal HTTPS client on PHP streams. Returns [status, body, headers]. Status 0 = the reply was
 * too slow or too big and was abandoned (the body then says which).
 * @param array<string, string> $headers
 * @return array{int, string, array<string, string>}
 */
function http(string $method, string $url, array $headers = [], ?string $body = null): array
{
    global $REPLY_SECONDS;
    $h = [];
    foreach ($headers as $k => $v) {
        $h[] = "$k: $v";
    }
    $ctx = stream_context_create([
        'http' => ['method' => $method, 'header' => implode("\r\n", $h), 'content' => $body ?? '',
                   'ignore_errors' => true, 'timeout' => 60, 'follow_location' => 0],
        'ssl' => ['verify_peer' => true, 'verify_peer_name' => true],
    ]);
    $start = microtime(true);
    $fp = @fopen($url, 'rb', false, $ctx);
    if ($fp === false) {
        fail("Could not reach $url (network problem?)");
    }
    $raw = stream_get_meta_data($fp)['wrapper_data'] ?? [];
    $raw = is_array($raw) ? $raw : [];
    $res = '';
    $told = false;
    while (!feof($fp)) {
        $chunk = fread($fp, 65536);
        if ($chunk === false) {
            break;
        }
        $res .= $chunk;
        $took = microtime(true) - $start;
        if (strlen($res) > MAX_REPLY_BYTES || $took > $REPLY_SECONDS) {
            fclose($fp);
            return [0, strlen($res) > MAX_REPLY_BYTES ? 'too big' : 'too slow', []];
        }
        if (!$told && $took > 30) {
            fwrite(STDERR, "  (still waiting for Microsoft…)\n");
            $told = true;
        }
        if (stream_get_meta_data($fp)['timed_out']) {   // nothing arrived for 60 s: half a reply is no reply
            fclose($fp);
            return [0, 'too slow', []];
        }
    }
    fclose($fp);
    $status = 0;
    $resHeaders = [];
    foreach ($raw as $line) {
        if (preg_match('#^HTTP/\S+\s+(\d{3})#', $line, $m)) {
            $status = (int) $m[1];   // last status wins (after redirects)
            $resHeaders = [];
        } elseif (str_contains($line, ':')) {
            [$k, $v] = explode(':', $line, 2);
            $resHeaders[strtolower(trim($k))] = trim($v);
        }
    }
    if (getenv('MSTODO_DEBUG')) {   // what was asked and what came back; never the sign-in (it is in a header)
        $page = json_decode($res, true);
        $n = is_array($page) && is_array($page['value'] ?? null) ? ', ' . count($page['value']) . ' items' : '';
        fwrite(STDERR, sprintf("  · %s %s → %d, %s KB%s%s, %.1f s\n", $method, preg_replace('#^https?://[^/]+#', '', $url),
            $status, number_format(strlen($res) / 1024), $n, is_array($page) && isset($page['@odata.nextLink']) ? ', has next' : '',
            microtime(true) - $start));
    }
    return [$status, (string) $res, $resHeaders];
}

/** @return array<string, mixed> */
function form(string $url, array $fields): array
{
    [, $body] = http('POST', $url, ['Content-Type' => 'application/x-www-form-urlencoded'], http_build_query($fields));
    $j = json_decode($body, true);
    return is_array($j) ? $j : [];
}

// ---------------------------------------------------------------- sign in (device code)

$dc = form("$LOGIN/oauth2/v2.0/devicecode", ['client_id' => $clientId, 'scope' => SCOPE]);
if (!isset($dc['device_code'])) {
    fail('Microsoft refused the sign-in request: ' . ($dc['error_description'] ?? $dc['error'] ?? 'unknown error')
        . "\nCheck the app registration: personal accounts, \"Allow public client flows\" = Yes, Tasks.Read added.");
}
out('');
out('  1. Open:  ' . $dc['verification_uri']);
out('  2. Enter: ' . $dc['user_code']);
out('  3. Sign in with the Microsoft account that has your To Do lists and approve READ-ONLY access.');
out('');
out('Waiting for approval…');

$auth = ['token' => null, 'refresh' => null, 'clientId' => $clientId, 'login' => $LOGIN];
$interval = max(1, (int) ($dc['interval'] ?? 5));
$deadline = time() + (int) ($dc['expires_in'] ?? 900);
while (time() < $deadline) {
    sleep($interval);
    $t = form("$LOGIN/oauth2/v2.0/token", [
        'grant_type' => 'urn:ietf:params:oauth:grant-type:device_code',
        'client_id' => $clientId,
        'device_code' => $dc['device_code'],
    ]);
    if (isset($t['access_token'])) {
        $auth['token'] = (string) $t['access_token'];
        $auth['refresh'] = isset($t['refresh_token']) ? (string) $t['refresh_token'] : null;
        break;
    }
    $err = $t['error'] ?? '';
    if ($err === 'authorization_pending') {
        continue;
    }
    if ($err === 'slow_down') {
        $interval += 5;
        continue;
    }
    fail('Sign-in did not complete: ' . ($t['error_description'] ?? $err ?: 'unknown error'));
}
if ($auth['token'] === null) {
    fail('The code expired before it was approved. Run the script again.');
}
out('Signed in. Exporting…');

// ---------------------------------------------------------------- Graph helpers

/** Renew the one-hour access token with the refresh token (memory only). */
function renew(): bool
{
    global $auth;
    if ($auth['refresh'] === null) {
        return false;
    }
    $t = form($auth['login'] . '/oauth2/v2.0/token', [
        'grant_type' => 'refresh_token', 'client_id' => $auth['clientId'],
        'refresh_token' => $auth['refresh'], 'scope' => SCOPE,
    ]);
    if (!isset($t['access_token'])) {
        return false;
    }
    $auth['token'] = (string) $t['access_token'];
    $auth['refresh'] = isset($t['refresh_token']) ? (string) $t['refresh_token'] : $auth['refresh'];
    fwrite(STDERR, "  (sign-in renewed)\n");
    return true;
}

/**
 * GET a Graph URL as JSON, retrying politely on throttling / transient errors and renewing an
 * expired sign-in. With $soft, a 400 returns null instead of stopping (used to probe $expand).
 */
function graph(string $url, bool $soft = false): ?array
{
    global $auth;
    $renewed = false;
    $abandoned = 0;
    for ($attempt = 1; $attempt <= 8; $attempt++) {
        [$status, $body, $headers] = http('GET', $url, ['Authorization' => 'Bearer ' . $auth['token'], 'Accept' => 'application/json']);
        if ($status === 200) {
            $j = json_decode($body, true);
            return is_array($j) ? $j : [];
        }
        if ($status === 401 && !$renewed && renew()) {
            $renewed = true;
            $attempt--;
            continue;
        }
        if ($soft && $status === 400) {
            return null;
        }
        if ($status === 0) {   // too slow / too big: try twice more, then skip it as a problem
            if (++$abandoned >= 3) {
                throw new GraphError("Microsoft's reply was $body (gave up after 3 tries)\n      for "
                    . preg_replace('#^https?://[^/]+#', '', $url), 0);
            }
            fwrite(STDERR, "  (Microsoft's reply was $body; trying again)\n");
            continue;
        }
        if (in_array($status, [429, 500, 502, 503, 504], true)) {
            $wait = (int) ($headers['retry-after'] ?? 0) ?: min(60, 2 ** $attempt);
            fwrite(STDERR, "  (Microsoft asked us to slow down; waiting {$wait}s)\n");
            sleep($wait);
            continue;
        }
        $j = json_decode($body, true);
        $e = is_array($j) && is_array($j['error'] ?? null) ? $j['error'] : [];
        $detail = trim(($e['code'] ?? '') . ': ' . ($e['message'] ?? ''), ': ');
        $reqId = $e['innerError']['request-id'] ?? $headers['request-id'] ?? '';
        throw new GraphError("Microsoft Graph said $status" . ($renewed ? ' (after renewing the sign-in)' : '')
            . ($detail !== '' ? " - $detail" : ($body !== '' ? ' - ' . substr($body, 0, 200) : ''))
            . ($reqId !== '' ? " [request-id $reqId]" : '')
            . "\n      for " . preg_replace('#^https?://[^/]+#', '', $url), $status);
    }
    throw new GraphError("Giving up after repeated throttling on $url", 429);
}

/**
 * Follow @odata.nextLink paging and return all items (null if $soft and the first page got a 400).
 * @return list<array<string, mixed>>|null
 */
function graphAll(string $url, bool $soft = false, string $label = ''): ?array
{
    global $GRAPH;
    $items = [];
    $pages = 0;
    $seen = [$url => true];
    while ($url !== '') {
        try {
            $page = graph($url, $soft && $pages === 0);
        } catch (GraphError $e) {
            $e->partial = $items;
            throw $e;
        }
        if ($page === null) {
            return null;
        }
        foreach ($page['value'] ?? [] as $v) {
            $items[] = $v;
        }
        $url = (string) ($page['@odata.nextLink'] ?? '');
        // The sign-in goes only to Microsoft Graph, and a page Microsoft already sent means a loop.
        $why = match (true) {
            $url === '' => null,
            !str_starts_with($url, $GRAPH . '/') => 'Microsoft sent a next-page link that is not Microsoft Graph; not followed',
            isset($seen[$url]) => 'Microsoft kept sending the same page; stopped',
            default => null,
        };
        if ($why !== null) {
            $e = new GraphError("$why\n      for " . preg_replace('#^https?://[^/?]+#', '', $url), 0);
            $e->partial = $items;
            throw $e;
        }
        $seen[$url] = true;
        if (++$pages % 5 === 0 && $label !== '') {
            out("        … $label: " . count($items) . ' so far');
        }
    }
    return $items;
}

function safeName(string $s): string
{
    $s = preg_replace('/[^A-Za-z0-9._ -]+/', '_', $s) ?? 'file';
    return substr(trim($s, ' .') ?: 'file', 0, 120);
}

// ---------------------------------------------------------------- export

$stamp = gmdate('Ymd-His');
$dir = "$outBase/ms-todo-export-$stamp";
if (!@mkdir("$dir/attachments", 0700, true)) {
    fail("Cannot create $dir");
}
umask(0077);

try {
    $lists = graphAll("$GRAPH/me/todo/lists") ?? [];
} catch (GraphError $e) {
    fail('Could not read your lists. ' . $e->getMessage());
}
$useExpand = true;   // steps + links come with the tasks; falls back to per-task requests if refused
$counts = ['lists' => 0, 'tasks' => 0, 'completed' => 0, 'steps' => 0, 'attachments' => 0, 'linkedResources' => 0, 'problems' => 0];
$problems = [];
/** Note a non-fatal failure; the export carries on. */
$problem = function (string $where, GraphError $e) use (&$problems, &$counts): void {
    $counts['problems']++;
    $problems[] = ['where' => $where, 'status' => $e->getCode(), 'error' => $e->getMessage()];
    fwrite(STDERR, "  ! Skipped $where: " . $e->getMessage() . "\n");
};
$export = ['exportedAt' => gmdate('c'), 'source' => 'Microsoft Graph v1.0 /me/todo', 'lists' => []];

foreach ($lists as $li => $list) {
    $lid = rawurlencode((string) $list['id']);
    out(sprintf('  [%d/%d] %s', $li + 1, count($lists), $list['displayName'] ?? '(no name)'));
    $listName = (string) ($list['displayName'] ?? '(no name)');
    $tasks = null;
    try {
        if ($useExpand) {
            $tasks = graphAll("$GRAPH/me/todo/lists/$lid/tasks?" . rawurlencode('$expand') . '=checklistItems,linkedResources', true, 'tasks');
            if ($tasks === null) {
                $useExpand = false;
                out('        (Microsoft would not send steps with tasks; fetching them one by one, which is slower)');
            }
        }
        $tasks ??= graphAll("$GRAPH/me/todo/lists/$lid/tasks", false, 'tasks');
    } catch (GraphError $e) {
        $tasks = $e->partial;
        $problem("the rest of list \"$listName\" after " . count($tasks) . ' tasks', $e);
        $list['exportIncomplete'] = true;
    }
    foreach ($tasks as $ti => &$task) {
        $tid = rawurlencode((string) $task['id']);
        $taskName = "\"" . (preg_match("/^.{0,60}/us", (string) ($task["title"] ?? ""), $tm) ? $tm[0] : "") . "\" in \"$listName\"";
        foreach (['checklistItems' => 'steps', 'linkedResources' => 'links'] as $rel => $what) {
            if ($useExpand && !isset($task[$rel])) {
                // $expand leaves the key out when a task has none (seen 2026-11-28: asking again
                // task by task meant ~14,000 requests for 15 steps, over an hour with no progress shown).
                $task[$rel] = [];
            }
            if (!isset($task[$rel]) || !is_array($task[$rel])) {
                try {
                    $task[$rel] = graphAll("$GRAPH/me/todo/lists/$lid/tasks/$tid/$rel");
                } catch (GraphError $e) {
                    $task[$rel] = [];
                    $task['exportProblems'][] = "$what: " . $e->getMessage();
                    $problem("$what of $taskName", $e);
                }
            }
        }
        unset($task['checklistItems@odata.context'], $task['linkedResources@odata.context']);
        if (!$useExpand && ($ti + 1) % 100 === 0) {
            out('        … ' . ($ti + 1) . '/' . count($tasks) . ' tasks');
        }
        $counts['steps'] += count($task['checklistItems']);
        $counts['linkedResources'] += count($task['linkedResources']);
        if (($task['status'] ?? '') === 'completed') {
            $counts['completed']++;
        }
        $task['attachments'] = [];
        if (!empty($task['hasAttachments'])) {
            try {
                $atts = graphAll("$GRAPH/me/todo/lists/$lid/tasks/$tid/attachments");
            } catch (GraphError $e) {
                $atts = [];
                $task['exportProblems'][] = 'attachments: ' . $e->getMessage();
                $problem("attachments of $taskName", $e);
            }
            foreach ($atts as $att) {
                try {
                    $full = graph("$GRAPH/me/todo/lists/$lid/tasks/$tid/attachments/" . rawurlencode((string) $att['id'])) ?? [];
                } catch (GraphError $e) {
                    $task['attachments'][] = $att + ['exportProblem' => $e->getMessage()];
                    $problem('attachment "' . ($att['name'] ?? '?') . "\" of $taskName", $e);
                    continue;
                }
                $bytes = base64_decode((string) ($full['contentBytes'] ?? ''), true);
                $meta = array_diff_key($full, ['contentBytes' => 1]);
                if ($bytes !== false && $bytes !== '') {
                    $rel = 'attachments/' . substr(hash('sha256', $task['id'] . $att['id']), 0, 16) . '-' . safeName((string) ($att['name'] ?? 'file'));
                    file_put_contents("$dir/$rel", $bytes);
                    $meta['file'] = $rel;
                    $counts['attachments']++;
                }
                $task['attachments'][] = $meta;
            }
        }
    }
    unset($task);
    $counts['lists']++;
    $counts['tasks'] += count($tasks);
    $list['tasks'] = $tasks;
    $export['lists'][] = $list;
}

$export['problems'] = $problems;
file_put_contents("$dir/export.json", json_encode($export, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));

$files = [];
$it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS));
foreach ($it as $f) {
    $rel = substr($f->getPathname(), strlen($dir) + 1);
    $files[$rel] = hash_file('sha256', $f->getPathname());
}
ksort($files);
file_put_contents("$dir/manifest.json", json_encode(['exportedAt' => $export['exportedAt'], 'counts' => $counts, 'sha256' => $files], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

$auth = null; // drop the tokens
out('');
out(sprintf('Done: %d lists, %d tasks (%d completed), %d steps, %d attachments.', $counts['lists'], $counts['tasks'], $counts['completed'], $counts['steps'], $counts['attachments']));
if ($counts['problems'] > 0) {
    out("{$counts['problems']} item(s) could not be read and were skipped (listed under \"problems\" in export.json):");
    foreach (array_slice($problems, 0, 10) as $p) {
        out('  - ' . $p['where'] . " ({$p['status']})");
    }
}
out("Saved to: $dir");
out('This folder holds your personal data. Copy it to the NAS and keep it private.');
