<?php
/**
 * Tests that a request body that cannot be encoded is never sent empty.
 *
 * json_encode() returns false for a value that is not valid UTF-8, and curl
 * sends false as an empty body. Where PHP can substitute the bad bytes (7.2
 * on), the request goes out with U+FFFD in their place; anything that still
 * cannot be encoded is refused before a request is made.
 *
 * Requests go to a php -S server started here, never to Mailchimp.
 *
 * Usage: php tools/tests/test-request-body.php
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

// A server that answers with what it received.
$docroot = sys_get_temp_dir() . '/mc-request-body-' . getmypid();
@mkdir($docroot);
file_put_contents($docroot . '/echo.php', '<?php
$b = file_get_contents("php://input");
header("Content-Type: application/json");
echo json_encode(array("len" => strlen($b), "body" => $b));
');
$port = 19000 + mt_rand(0, 999);
$server = proc_open(
    escapeshellarg(PHP_BINARY) . ' -S 127.0.0.1:' . $port . ' -t ' . escapeshellarg($docroot),
    array(array('pipe', 'r'), array('file', '/dev/null', 'w'), array('file', '/dev/null', 'w')),
    $pipes
);
usleep(300000);

function api()
{
    global $port;
    $api = new QuietMailchimp();
    $api->setApiKey(str_repeat('0123456789abcdef', 2) . '-us1');
    $root = new ReflectionProperty('Mailchimp', '_root');
    if (PHP_VERSION_ID < 80100) {
        $root->setAccessible(true);
    }
    $root->setValue($api, 'http://127.0.0.1:' . $port . '/');

    return $api;
}

/**
 * What the server received, or the title of the error raised instead.
 */
function send($params)
{
    try {
        $result = api()->call('echo.php', $params, Mailchimp::PUT);
        return array('sent' => $result, 'error' => null);
    } catch (Mailchimp_Error $e) {
        return array('sent' => null, 'error' => $e);
    }
}

echo "valid UTF-8\n";
$r = send(array('merge_fields' => array('FNAME' => "Jos\xc3\xa9")));
check('is sent as it is', $r['sent'] && $r['sent']['body'] === '{"merge_fields":{"FNAME":"Jos\\u00e9"}}');

echo "a value that is not valid UTF-8 (Latin-1)\n";
$r = send(array('merge_fields' => array('FNAME' => "Jos\xe9")));
check('never goes out as an empty body', !($r['sent'] && $r['sent']['len'] === 0));
if (defined('JSON_INVALID_UTF8_SUBSTITUTE')) {
    check('goes out with U+FFFD in place of the bad byte', $r['sent'] && $r['sent']['body'] === '{"merge_fields":{"FNAME":"Jos\\ufffd"}}');
} else {
    check('is refused before sending', $r['error'] && $r['error']->getTitle() === 'Invalid Request Body');
}

echo "a value JSON cannot hold (NAN)\n";
$r = send(array('merge_fields' => array('SCORE' => NAN)));
check('is not sent', $r['sent'] === null);
check('is refused with a clear title', $r['error'] && $r['error']->getTitle() === 'Invalid Request Body');
check('the message says nothing was sent', $r['error'] && strpos($r['error']->getMessage(), 'Nothing was sent.') !== false);

echo "encodeBody()\n";
check('exists', method_exists('Mailchimp', 'encodeBody'));
if (method_exists('Mailchimp', 'encodeBody')) {
    check('returns false, not null or an empty string, when it cannot encode', Mailchimp::encodeBody(array(NAN)) === false);
    check('returns the JSON otherwise', Mailchimp::encodeBody(array('a' => 1)) === '{"a":1}');
}

proc_terminate($server);
@unlink($docroot . '/echo.php');
@rmdir($docroot);

echo $failures ? "\n$failures failed\n" : "\nall passed\n";
exit($failures ? 1 : 0);
