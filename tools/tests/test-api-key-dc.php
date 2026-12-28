<?php
/**
 * Tests that the suffix of an API key can only ever select a Mailchimp data
 * centre, and that any other key is refused before a request is made.
 *
 * Usage: php tools/tests/test-api-key-dc.php
 * Exit:  0 all passed, 1 failures.
 */

require dirname(dirname(__DIR__)) . '/src/Mailchimp.php';

// The keys are made up: no report and no status check may leave a test.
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

function rootOf($api)
{
    $p = new ReflectionProperty('Mailchimp', '_root');
    if (PHP_VERSION_ID < 80100) {
        $p->setAccessible(true);
    }

    return $p->getValue($api);
}

$hex = str_repeat('0123456789abcdef', 2);

// Accepted, and the host each one reaches.
$good = array(
    $hex . '-us1' => 'us1', $hex . '-us21' => 'us21', $hex . '-US13' => 'us13',
    $hex . '-us1 ' => 'us1', $hex . '-' => 'us1', $hex => 'us1', '' => 'us1',
);
foreach ($good as $key => $dc) {
    $api = new QuietMailchimp();
    $api->setApiKey($key);
    check("accepts '" . substr($key, 32) . "'", rootOf($api) === 'https://' . $dc . '.api.mailchimp.com/3.0/');
}

// Refused: setApiKey() stays quiet, call() raises, the host never changes.
$bad = array('example.test/', 'example.test#', 'us1.example.test/x?', 'us1@example.test/', 'us', '1', 'us1-us2', "us1\nx");
foreach ($bad as $suffix) {
    $api = new QuietMailchimp();
    $quiet = true;
    try {
        $api->setApiKey($hex . '-' . $suffix);
    } catch (Exception $e) {
        $quiet = false;
    }
    $error = null;
    try {
        $api->call('lists', null, Mailchimp::GET);
    } catch (Mailchimp_Error $e) {
        $error = $e;
    }
    $label = json_encode($suffix);
    check("setApiKey() does not raise for $label", $quiet);
    check("host stays Mailchimp's for $label", rootOf($api) === 'https://us1.api.mailchimp.com/3.0/');
    check("call() refuses $label", $error && $error->getTitle() === 'API Key Invalid');
    check("the key is not in the message for $label", $error && strpos($error->getMessage(), $hex) === false);
}

// A good key after a bad one works again on the same object.
$api = new QuietMailchimp();
$api->setApiKey($hex . '-example.test/');
$api->setApiKey($hex . '-us5');
$raised = '';
try {
    $api->call('lists', null, Mailchimp::GET);
} catch (Mailchimp_Error $e) {
    $raised = $e->getTitle();
}
check('a good key after a bad one is used', rootOf($api) === 'https://us5.api.mailchimp.com/3.0/' && $raised !== 'API Key Invalid');

echo $failures ? "\n$failures failed\n" : "\nall passed\n";
exit($failures ? 1 : 0);
