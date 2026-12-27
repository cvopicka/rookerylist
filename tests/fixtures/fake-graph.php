<?php
// Router for `php -S`: a tiny fake of Microsoft's sign-in and Graph, for testing tools/ms-todo-export.php.
// The first path segment picks the scenario: /<scenario>/consumers/... (sign-in) and /<scenario>/v1.0/... (Graph).
// Every request is logged to $LOG as "<path> auth=<yes|no>" so tests can see where the sign-in was sent.
declare(strict_types=1);

$path = (string) parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
$query = (string) parse_url($_SERVER['REQUEST_URI'], PHP_URL_QUERY);
file_put_contents((string) getenv('FAKE_GRAPH_LOG'), $path . ' auth=' . (isset($_SERVER['HTTP_AUTHORIZATION']) ? 'yes' : 'no') . "\n", FILE_APPEND);
[, $scenario, $rest] = explode('/', $path, 3) + [null, '', ''];
$base = 'http://' . $_SERVER['HTTP_HOST'] . "/$scenario/v1.0";
header('Content-Type: application/json');

/** Like Microsoft with $expand: a task with no steps or links has no checklistItems / linkedResources key at all. */
function task(int $n): array
{
    $t = ['id' => "t$n", 'title' => "Task $n", 'status' => 'notStarted', 'importance' => 'normal', 'createdDateTime' => '2026-11-01T10:00:00Z'];
    return $n === 2 ? $t + ['checklistItems' => [['id' => 's1', 'displayName' => 'Big pack', 'isChecked' => false]]] : $t;
}

switch (true) {
    case $rest === 'consumers/oauth2/v2.0/devicecode':
        echo json_encode(['device_code' => 'dc', 'user_code' => 'ABC123', 'verification_uri' => 'https://example.invalid/link', 'interval' => 1, 'expires_in' => 60]);
        break;
    case $rest === 'consumers/oauth2/v2.0/token':
        echo json_encode(['access_token' => 'fake-token', 'refresh_token' => 'fake-refresh']);
        break;
    case $rest === 'v1.0/me/todo/lists':
        echo json_encode(['value' => [['id' => 'L1', 'displayName' => 'Groceries'], ['id' => 'L2', 'displayName' => 'Hardware']]]);
        break;
    case $rest === 'v1.0/me/todo/lists/L2/tasks':   // the second list always works
        echo json_encode(['value' => [task(100)]]);
        break;
    case $rest === 'v1.0/me/todo/lists/L1/tasks':
        $page = (int) ($_GET['page'] ?? 1);
        $next = match ($scenario) {
            'loop'    => $page < 2 ? "$base/me/todo/lists/L1/tasks?page=2" : "$base/me/todo/lists/L1/tasks?page=2",
            'foreign' => 'http://' . $_SERVER['HTTP_HOST'] . '/elsewhere/v1.0/steal?page=2',
            default   => $page < 3 ? "$base/me/todo/lists/L1/tasks?page=" . ($page + 1) : null,
        };
        if ($scenario === 'slow' && $page === 2) {
            // Trickles in forever: never idle long enough for a stream timeout.
            echo '{"value":[';
            for ($i = 0; $i < 200 && !connection_aborted(); $i++) {
                echo ' ';
                @ob_flush();
                flush();
                usleep(100_000);
            }
            echo ']}';
            break;
        }
        echo json_encode(['value' => [task($page * 2 - 1), task($page * 2)]] + ($next !== null ? ['@odata.nextLink' => $next] : []));
        break;
    default:
        http_response_code(404);
        echo json_encode(['error' => ['code' => 'notFound', 'message' => "fake: no $rest" . ($query !== '' ? "?$query" : '')]]);
}
