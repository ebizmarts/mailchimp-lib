<?php
/**
 * Tests that an answer compressed with gzip is read, even when the request
 * didn't ask for it.
 *
 * Mailchimp has been seen to send a 400 for a list member gzipped, with
 * Content-Encoding: gzip and no Accept-Encoding in the request. Unless curl
 * decodes it, the body can't be read and the error loses its title and
 * detail.
 *
 * Requests go to a php -S server started here, never to Mailchimp.
 *
 * Usage: php tools/tests/test-compressed-answer.php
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

if (!function_exists('gzencode')) {
    echo "no zlib on this PHP, nothing to test\n";
    exit(0);
}

// Always gzipped, whatever the request asked for.
$docroot = sys_get_temp_dir() . '/mc-compressed-' . getmypid();
@mkdir($docroot);
file_put_contents($docroot . '/answer.php', '<?php
if (strpos($_SERVER["REQUEST_URI"], "bad")) {
    http_response_code(400);
    $body = array("title" => "Invalid Resource", "status" => 400, "detail" => "Please provide a valid email address.");
} else {
    $body = array("ok" => true);
}
header("Content-Type: application/problem+json; charset=utf-8");
header("Content-Encoding: gzip");
echo gzencode(json_encode($body));
');
$port = 23000 + mt_rand(0, 999);
// The answer is gzipped by hand. A PHP with zlib.output_compression on would
// compress it a second time, and the test would fail for the wrong reason.
$server = proc_open(
    escapeshellarg(PHP_BINARY) . ' -d zlib.output_compression=0 -S 127.0.0.1:' . $port . ' -t ' . escapeshellarg($docroot),
    array(array('pipe', 'r'), array('file', '/dev/null', 'w'), array('file', '/dev/null', 'w')),
    $pipes
);
usleep(300000);

$api = new QuietMailchimp();
$api->setApiKey(str_repeat('0123456789abcdef', 2) . '-us1');
$root = new ReflectionProperty('Mailchimp', '_root');
if (PHP_VERSION_ID < 80100) {
    $root->setAccessible(true);
}
$root->setValue($api, 'http://127.0.0.1:' . $port . '/answer.php/');

echo "a gzipped 400\n";
$error = null;
try {
    $api->call('lists/x/members/y?bad', array('email_address' => 'a'), Mailchimp::PUT);
} catch (Mailchimp_Error $e) {
    $error = $e;
}
check('raises', $error !== null);
check("Mailchimp's title is read", $error && $error->getTitle() === 'Invalid Resource');
check("Mailchimp's detail is read", $error && $error->getDetail() === 'Please provide a valid email address.');

echo "a gzipped 200\n";
$result = null;
try {
    $result = $api->call('ping', null, Mailchimp::GET);
} catch (Mailchimp_Error $e) {
}
check('the answer is read', is_array($result) && isset($result['ok']) && $result['ok'] === true);

proc_terminate($server);
@unlink($docroot . '/answer.php');
@rmdir($docroot);

echo $failures ? "\n$failures failed\n" : "\nall passed\n";
exit($failures ? 1 : 0);
