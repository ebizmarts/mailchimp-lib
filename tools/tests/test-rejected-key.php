<?php
/**
 * Tests that the storefront stops calling with a key Mailchimp has just
 * rejected (401), and that nothing else does.
 *
 * - Only a 401, only on the storefront, for REJECTED_KEY_SECONDS.
 * - Never the admin (by area, or by its session cookie when the host names
 *   no area) and never cron (the CLI), and a 401 there isn't remembered.
 * - A skipped call isn't counted as a call.
 * - A call that succeeds, from anywhere, forgets the rejection.
 * - With no state file to read or write, calls go out as before.
 *
 * The CLI never skips, so each storefront or admin request runs inside a
 * php -S server started here, one process per request, like a real one. The
 * Mailchimp answers come from a second local server. Nothing leaves the
 * machine.
 *
 * Usage: php tools/tests/test-rejected-key.php
 * Exit:  0 all passed, 1 failures.
 */

$lib = dirname(dirname(__DIR__)) . '/src/Mailchimp.php';
require $lib;

$failures = 0;

function check($label, $ok)
{
    global $failures;
    printf("  [%s] %s\n", $ok ? 'ok' : 'FAIL', $label);
    if (!$ok) {
        $failures++;
    }
}

$work = sys_get_temp_dir() . '/mc-rejected-key-' . getmypid();
$stateDir = $work . '/state';
$apiDir = $work . '/api';
$webDir = $work . '/web';
foreach (array($work, $stateDir, $apiDir, $webDir) as $dir) {
    @mkdir($dir);
}
$mode = $apiDir . '/mode';
$hits = $apiDir . '/hits';

// Mailchimp: answers with the status in the mode file, and counts requests.
file_put_contents($apiDir . '/api.php', '<?php
file_put_contents(' . var_export($hits, true) . ', "x", FILE_APPEND);
$status = (int)file_get_contents(' . var_export($mode, true) . ');
http_response_code($status);
header("Content-Type: application/json");
echo json_encode($status === 200 ? array("ok" => true) : array("title" => "API Key Invalid", "status" => $status));
');

// The host: one request is one page view, a storefront or an admin one.
file_put_contents($webDir . '/run.php', '<?php
require ' . var_export($lib, true) . ';
class QuietMailchimp extends Mailchimp { public function __destruct() {} }
function setProp($o, $n, $v) {
    $p = new ReflectionProperty("Mailchimp", $n);
    if (PHP_VERSION_ID < 80100) { $p->setAccessible(true); }
    $p->setValue($o, $v);
}
function getProp($o, $c, $n) {
    $p = new ReflectionProperty($c, $n);
    if (PHP_VERSION_ID < 80100) { $p->setAccessible(true); }
    return $p->getValue($o);
}
$api = new QuietMailchimp();
$api->setApiKey($_GET["key"]);
setProp($api, "_root", $_GET["root"]);
setProp($api, "_serviceStatus", new Mailchimp_ServiceStatus(null, $_GET["dir"]));
if (isset($_GET["area"]) && method_exists($api, "setSurface")) {
    $api->setSurface($_GET["area"], "test_action");
}
$out = array("title" => null, "code" => null, "msg" => null);
try {
    $api->call("lists", null, Mailchimp::GET);
} catch (Mailchimp_Error $e) {
    $out = array("title" => $e->getTitle(), "code" => $e->getCode(), "msg" => $e->getMessage());
}
$t = getProp($api, "Mailchimp", "_telemetry");
$buckets = getProp($t, "Mailchimp_Telemetry", "_buckets");
$id = Mailchimp_Telemetry::installId($_GET["key"]);
$out["calls"] = isset($buckets[$id]) ? $buckets[$id]["calls"] : null;
header("Content-Type: application/json");
echo json_encode($out);
');

function serve($dir, $port)
{
    return proc_open(
        escapeshellarg(PHP_BINARY) . ' -S 127.0.0.1:' . $port . ' -t ' . escapeshellarg($dir),
        array(array('pipe', 'r'), array('file', '/dev/null', 'w'), array('file', '/dev/null', 'w')),
        $pipes
    );
}
$apiPort = 22000 + mt_rand(0, 499);
$webPort = 22500 + mt_rand(0, 499);
$servers = array(serve($apiDir, $apiPort), serve($webDir, $webPort));
usleep(400000);
$root = 'http://127.0.0.1:' . $apiPort . '/api.php/';

function answer($status)
{
    global $mode;
    file_put_contents($mode, (string)$status);
}

function hits()
{
    global $hits;
    clearstatcache();
    return is_file($hits) ? filesize($hits) : 0;
}

/**
 * One page view. $area null: the host names none. $admin: send the cookie.
 */
function page($key, $area = null, $admin = false, $dir = null)
{
    global $webPort, $root, $stateDir;
    $query = array('key' => $key, 'root' => $root, 'dir' => $dir === null ? $stateDir : $dir);
    if ($area !== null) {
        $query['area'] = $area;
    }
    $ch = curl_init('http://127.0.0.1:' . $webPort . '/run.php?' . http_build_query($query));
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    if ($admin) {
        curl_setopt($ch, CURLOPT_COOKIE, 'admin=abc123');
    }
    $body = curl_exec($ch);

    return json_decode((string)$body, true);
}

function makeKey($n)
{
    return str_repeat(sprintf('%x', $n), 32) . '-us1';
}

function skipped($before, $r)
{
    return hits() === $before && $r && $r['title'] === 'API Key Invalid'
        && strpos((string)$r['msg'], 'Nothing was sent.') !== false;
}

echo "storefront, a host that names no area\n";
answer(401);
$k = makeKey(1);
$h = hits();
$r = page($k);
check('the first 401 is a real call', hits() === $h + 1 && $r['code'] === 401);
$h = hits();
$r = page($k);
check('the next page view sends nothing', skipped($h, $r));
check('and raises with code 401', $r && $r['code'] === 401);
check('and the skipped call is not counted as a call', $r && $r['calls'] === 0);

echo "the admin\n";
$h = hits();
$r = page($k, null, true);
check('with the admin cookie and no area: calls', hits() === $h + 1);
$h = hits();
page($k, 'adminhtml');
check('area adminhtml: calls', hits() === $h + 1);
$h = hits();
$r = page($k, 'frontend', true);
check('area frontend with the cookie: the area wins, skipped', skipped($h, $r));
$h = hits();
page($k, 'crontab');
check('area crontab: calls', hits() === $h + 1);

echo "a success forgets it\n";
answer(200);
$h = hits();
$r = page($k, 'adminhtml');
check('the admin call succeeds', hits() === $h + 1 && $r['title'] === null);
$h = hits();
$r = page($k);
check('the storefront calls again at once', hits() === $h + 1 && $r['title'] === null);

echo "only a 401\n";
answer(403);
$k = makeKey(2);
page($k);
$h = hits();
page($k);
check('a 403 is not remembered', hits() === $h + 1);

echo "a 401 in the admin is not remembered\n";
answer(401);
$k = makeKey(3);
page($k, 'adminhtml');
$h = hits();
page($k);
check('the storefront still calls', hits() === $h + 1);

echo "cron (the CLI)\n";
$k = makeKey(4);
page($k);
$h = hits();
$api = new Mailchimp();
$api->setApiKey($k);
$p = new ReflectionProperty('Mailchimp', '_root');
if (PHP_VERSION_ID < 80100) {
    $p->setAccessible(true);
}
$p->setValue($api, $root);
$s = new ReflectionProperty('Mailchimp', '_serviceStatus');
if (PHP_VERSION_ID < 80100) {
    $s->setAccessible(true);
}
$s->setValue($api, new Mailchimp_ServiceStatus(null, $stateDir));
try {
    $api->call('lists', null, Mailchimp::GET);
} catch (Mailchimp_Error $e) {
}
check('never skips', hits() === $h + 1);
$k = makeKey(5);
$api->setApiKey($k);
try {
    $api->call('lists', null, Mailchimp::GET);
} catch (Mailchimp_Error $e) {
}
$h = hits();
page($k);
check('and its 401 is not remembered', hits() === $h + 1);
// No report from this process: the destructor would send one.
$t = new ReflectionProperty('Mailchimp', '_telemetry');
if (PHP_VERSION_ID < 80100) {
    $t->setAccessible(true);
}
$t->setValue($api, null);
$s->setValue($api, null);
unset($api);

echo "the window\n";
if (class_exists('Mailchimp_ServiceStatus') && defined('Mailchimp_ServiceStatus::REJECTED_KEY_SECONDS')) {
    $status = new Mailchimp_ServiceStatus(null, $stateDir);
    $id = Mailchimp_Telemetry::installId(makeKey(6));
    $status->rememberRejected($id, 1000);
    check('holds inside the window', $status->rejectedRecently($id, 1000 + Mailchimp_ServiceStatus::REJECTED_KEY_SECONDS - 1));
    check('ends with it', !$status->rejectedRecently($id, 1000 + Mailchimp_ServiceStatus::REJECTED_KEY_SECONDS));
    check('a time beyond the window is not believed', !$status->rejectedRecently($id, 1000 - 2));
    $status->forgetRejected($id, 1001);
    check('forgetRejected() clears it', !$status->rejectedRecently($id, 1002));
} else {
    check('the window exists', false);
}

echo "no state file\n";
answer(401);
$k = makeKey(7);
page($k, null, false, $work . '/does-not-exist');
$h = hits();
page($k, null, false, $work . '/does-not-exist');
check('calls as before', hits() === $h + 1);

foreach ($servers as $server) {
    proc_terminate($server);
}
foreach (glob($stateDir . '/*') as $f) {
    @unlink($f);
}
foreach (array($apiDir . '/api.php', $mode, $hits, $webDir . '/run.php') as $f) {
    @unlink($f);
}
foreach (array($stateDir, $apiDir, $webDir, $work) as $dir) {
    @rmdir($dir);
}

echo $failures ? "\n$failures failed\n" : "\nall passed\n";
exit($failures ? 1 : 0);
