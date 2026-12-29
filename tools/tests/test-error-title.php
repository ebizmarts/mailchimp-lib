<?php
/**
 * Tests the error title the telemetry reports next to `last_err`.
 *
 * Only a title from Mailchimp's own list is reported, in that list's
 * spelling; anything else is 'other'. The title always belongs to the same
 * error as `last_err`, and a request that got no answer reports none, which
 * is not the same as 'other'.
 *
 * Requests go to a php -S server started here, never to Mailchimp, and the
 * report is read from the library instead of being sent.
 *
 * Usage: php tools/tests/test-error-title.php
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

// Each path answers with the status and title it names.
$docroot = sys_get_temp_dir() . '/mc-error-title-' . getmypid();
@mkdir($docroot);
file_put_contents($docroot . '/answer.php', '<?php
$q = $_SERVER["QUERY_STRING"];
$answers = array(
    "key"     => array(401, array("title" => "API Key Invalid", "detail" => "x@example.com")),
    "dotted"  => array(400, array("title" => "invalid resource.", "detail" => "x@example.com looks fake")),
    "member"  => array(400, array("title" => "Member Exists", "detail" => "x@example.com is already a list member")),
    "unknown" => array(400, array("title" => "Jane Doe <x@example.com>", "detail" => "")),
    "html"    => array(503, null),
    "ok"      => array(200, array("ok" => true)),
);
list($status, $body) = $answers[$q];
http_response_code($status);
if ($body === null) {
    echo "<html>Access Denied</html>";
} else {
    header("Content-Type: application/json");
    echo json_encode($body);
}
');
$port = 21000 + mt_rand(0, 999);
$server = proc_open(
    escapeshellarg(PHP_BINARY) . ' -S 127.0.0.1:' . $port . ' -t ' . escapeshellarg($docroot),
    array(array('pipe', 'r'), array('file', '/dev/null', 'w'), array('file', '/dev/null', 'w')),
    $pipes
);
usleep(300000);

function prop($object, $name)
{
    $p = new ReflectionProperty($object instanceof Mailchimp ? 'Mailchimp' : get_class($object), $name);
    if (PHP_VERSION_ID < 80100) {
        $p->setAccessible(true);
    }

    return $p->getValue($object);
}

function newApi($root)
{
    $api = new QuietMailchimp();
    $api->setApiKey(str_repeat('0123456789abcdef', 2) . '-us1');
    $p = new ReflectionProperty('Mailchimp', '_root');
    if (PHP_VERSION_ID < 80100) {
        $p->setAccessible(true);
    }
    $p->setValue($api, $root);

    return $api;
}

/**
 * The report the telemetry would send now, as an array: the full one, or the
 * lean one a cron process sends when it never saw the account.
 */
function report($api, $lean = false)
{
    $telemetry = prop($api, '_telemetry');
    $buckets = prop($telemetry, '_buckets');
    $bucket = $buckets[prop($telemetry, '_current')];
    $m = new ReflectionMethod('Mailchimp_Telemetry', 'envelope');
    if (PHP_VERSION_ID < 80100) {
        $m->setAccessible(true);
    }

    return $m->invoke($telemetry, $bucket, $lean, $lean);
}

function ask($api, $answer)
{
    try {
        $api->call('lists?' . $answer, null, Mailchimp::GET);
    } catch (Mailchimp_Error $e) {
    }

    return report($api);
}

function title($report)
{
    return array_key_exists('last_err_title', $report) ? $report['last_err_title'] : 'absent';
}

$local = 'http://127.0.0.1:' . $port . '/answer.php/';

echo "before any error\n";
$api = newApi($local);
$r = ask($api, 'ok');
check('no title', title($r) === 'absent');

echo "a 401 with Mailchimp's title\n";
$r = ask($api, 'key');
check('last_err is the 401', isset($r['last_err']) && $r['last_err'] === 'lists:401');
check('the title is "API Key Invalid"', title($r) === 'API Key Invalid');
check('nothing from detail is reported', strpos(json_encode($r), 'example.com') === false);

echo "a title in other case, with a full stop\n";
$r = ask($api, 'dotted');
check('is reported in the list\'s spelling', title($r) === 'Invalid Resource');

echo "a title the module handles that the glossary doesn't list\n";
$r = ask($api, 'member');
check('is reported', title($r) === 'Member Exists');

echo "a title that isn't on the list\n";
$r = ask($api, 'unknown');
check('is reported as "other"', title($r) === 'other');
check('the title itself is never sent', strpos(json_encode($r), 'Jane') === false);

echo "an HTML page with 503\n";
$r = ask($api, 'html');
check('last_err is the 5xx', isset($r['last_err']) && $r['last_err'] === 'lists:5xx');
check('the title is "other"', title($r) === 'other');

echo "a success after an error\n";
$r = ask($api, 'ok');
check('keeps the title of the last error', title($r) === 'other' && $r['last_err'] === 'lists:5xx');

echo "no answer at all\n";
$api = newApi($local);
ask($api, 'key');
$p = new ReflectionProperty('Mailchimp', '_root');
if (PHP_VERSION_ID < 80100) {
    $p->setAccessible(true);
}
$p->setValue($api, 'http://127.0.0.1:1/');
$r = ask($api, 'key');
check('last_err is the network failure', isset($r['last_err']) && $r['last_err'] === 'lists:net');
check('no title, not even the previous one', title($r) === 'absent');

echo "the lean report\n";
$api = newApi($local);
ask($api, 'ok');
$r = report($api, true);
check('without an error: no last_err and no title', !array_key_exists('last_err', $r) && title($r) === 'absent');
ask($api, 'key');
$r = report($api, true);
check('with an error: the same last_err', isset($r['last_err']) && $r['last_err'] === 'lists:401');
check('with an error: the same title', title($r) === 'API Key Invalid');
check('still without the error counts', !array_key_exists('err', $r));
check('nothing from detail is reported', strpos(json_encode($r), 'example.com') === false);
ask($api, 'unknown');
$r = report($api, true);
check('a title that isn\'t on the list is "other"', title($r) === 'other' && strpos(json_encode($r), 'Jane') === false);

echo "errorTitle()\n";
check('exists', method_exists('Mailchimp_Telemetry', 'errorTitle'));
if (method_exists('Mailchimp_Telemetry', 'errorTitle')) {
    check('a missing title is "other"', Mailchimp_Telemetry::errorTitle(null) === 'other');
    check('an empty title is "other"', Mailchimp_Telemetry::errorTitle('') === 'other');
    check('"HTTP 503" is "other"', Mailchimp_Telemetry::errorTitle('HTTP 503') === 'other');
    check('surrounding spaces are ignored', Mailchimp_Telemetry::errorTitle(' Forbidden ') === 'Forbidden');
}

proc_terminate($server);
@unlink($docroot . '/answer.php');
@rmdir($docroot);

echo $failures ? "\n$failures failed\n" : "\nall passed\n";
exit($failures ? 1 : 0);
