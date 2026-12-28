<?php
/**
 * Tests that an error from an answer carries its HTTP status, and says
 * something when the answer is not Mailchimp's JSON.
 *
 * The status is the exception code, so a caller can tell a 401 from a 503
 * without reading text. A body that is not JSON (a proxy's HTML page, or
 * nothing at all) gives "HTTP <status>" as the title, and is never quoted.
 *
 * Requests go to a php -S server started here, never to Mailchimp.
 *
 * Usage: php tools/tests/test-error-status.php
 * Exit:  0 all passed, 1 failures.
 */

require dirname(dirname(__DIR__)) . '/src/Mailchimp.php';

// The key is made up: no report and no status check may leave a test.
class QuietMailchimp extends Mailchimp
{
    public function __destruct()
    {
    }
}

$failures = 0;

function check($label, $ok)
{
    global $failures;
    printf("  [%s] %s\n", $ok ? 'ok' : 'FAIL', $label);
    if (!$ok) {
        $failures++;
    }
}

// Each path answers with the status and body it names.
$docroot = sys_get_temp_dir() . '/mc-error-status-' . getmypid();
@mkdir($docroot);
file_put_contents($docroot . '/answer.php', '<?php
$uri = $_SERVER["REQUEST_URI"];
if (strpos($uri, "html503")) {
    http_response_code(503);
    echo "<html><body>Access Denied</body></html>";
} elseif (strpos($uri, "empty502")) {
    http_response_code(502);
} elseif (strpos($uri, "json401")) {
    http_response_code(401);
    header("Content-Type: application/problem+json");
    echo json_encode(array("title" => "API Key Invalid", "status" => 401, "detail" => "Your API key may be invalid."));
} elseif (strpos($uri, "notitle400")) {
    http_response_code(400);
    header("Content-Type: application/json");
    echo json_encode(array("detail" => "no title here"));
} else {
    header("Content-Type: application/json");
    echo json_encode(array("ok" => true));
}
');
$port = 20000 + mt_rand(0, 999);
$server = proc_open(
    escapeshellarg(PHP_BINARY) . ' -S 127.0.0.1:' . $port . ' -t ' . escapeshellarg($docroot),
    array(array('pipe', 'r'), array('file', '/dev/null', 'w'), array('file', '/dev/null', 'w')),
    $pipes
);
usleep(300000);

function ask($path)
{
    global $port;
    $api = new QuietMailchimp();
    $api->setApiKey(str_repeat('0123456789abcdef', 2) . '-us1');
    $root = new ReflectionProperty('Mailchimp', '_root');
    if (PHP_VERSION_ID < 80100) {
        $root->setAccessible(true);
    }
    $root->setValue($api, 'http://127.0.0.1:' . $port . '/');
    try {
        $api->call('answer.php?' . $path, null, Mailchimp::GET);
    } catch (Mailchimp_Error $e) {
        return $e;
    }

    return null;
}

echo "an HTML page with 503\n";
$e = ask('html503');
check('raises', $e !== null);
check('the code is 503', $e && $e->getCode() === 503);
check('the title is "HTTP 503"', $e && $e->getTitle() === 'HTTP 503');
check('the page is not in the message', $e && strpos($e->getMessage(), 'Access Denied') === false);

echo "no body with 502\n";
$e = ask('empty502');
check('the code is 502', $e && $e->getCode() === 502);
check('the title is "HTTP 502"', $e && $e->getTitle() === 'HTTP 502');

echo "Mailchimp's JSON with 401\n";
$e = ask('json401');
check('the code is 401', $e && $e->getCode() === 401);
check("Mailchimp's title is kept", $e && $e->getTitle() === 'API Key Invalid');
check("Mailchimp's detail is kept", $e && $e->getDetail() === 'Your API key may be invalid.');

echo "JSON with no title, 400\n";
$e = ask('notitle400');
check('the code is 400', $e && $e->getCode() === 400);
check('the title is "HTTP 400"', $e && $e->getTitle() === 'HTTP 400');

echo "a 200\n";
check('raises nothing', ask('ok200') === null);

echo "the constructor\n";
$e = new Mailchimp_Error('u', 'GET', '', 'T', 'D');
check('existing callers still get code 0', $e->getCode() === 0);

proc_terminate($server);
@unlink($docroot . '/answer.php');
@rmdir($docroot);

echo $failures ? "\n$failures failed\n" : "\nall passed\n";
exit($failures ? 1 : 0);
