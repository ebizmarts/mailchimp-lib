<?php
/**
 * mailchimp-lib Magento Component
 *
 * @category Ebizmarts
 * @package mailchimp-lib
 * @author Ebizmarts Team <info@ebizmarts.com>
 * @copyright Ebizmarts (http://ebizmarts.com)
 * @license http://opensource.org/licenses/osl-3.0.php  Open Software License (OSL 3.0)
 */

/**
 * Counts how the Mailchimp API behaves for this installation and reports a
 * summary once, at the end of the process.
 *
 * WHAT IT MEASURES. Per endpoint family: how many requests were made, how many
 * failed, how long they took in total and what the slowest one was. Plus a
 * breakdown of failures by kind. It never records what a request contained or
 * what came back, so no customer or order data can reach the report.
 *
 * WHY IT LIVES HERE. Every request this library makes passes through one
 * method, so this is the only place that can see all of them. Measuring from
 * outside would mean re-implementing the accounting a caller cannot observe.
 *
 * WHY THE TALLY IS BUCKETED. A caller may hand this object a different API key
 * part-way through a process — one Magento installation can hold several
 * Mailchimp accounts, one per store view, and the key is re-set on each use.
 * A single flat counter would blend those accounts into one report that
 * describes none of them. So the tally is keyed by account: changing the key
 * closes the open bucket and opens (or resumes) another, and each bucket
 * reports separately.
 *
 * EVERY FAILURE HERE IS SILENT. This is diagnostics: it must never turn a
 * working store into a broken one. A missing helper, an old helper that does
 * not know the opt-out, a store URL that was never set, no network, a refused
 * connection, a PHP build without curl — all degrade to reporting less, or
 * nothing, and never to an error the merchant sees.
 */
class Mailchimp_Telemetry
{
    const ENDPOINT       = 'https://apps.ebizmarts.com/mc4magento/v1/qos';
    const SCHEMA         = 1;
    const CONTACT_CONFIG = 'mailchimp/telemetry/share_contact';
    const KILL_ENV       = 'MC_TELEMETRY';

    /**
     * Value of KILL_ENV that skips the sampling instead of switching reporting
     * off. `MC_TELEMETRY=0` disables; `MC_TELEMETRY=force` reports on every
     * eligible process.
     *
     * For testing. Without it the only way to see this work end to end is to
     * leave cron running for hours: a hand-run sync is one process, so one roll
     * at 1 in 72, and five of them have a 93% chance of producing nothing at
     * all. That has already cost a tester a day and the reasonable conclusion
     * that the feature was broken.
     *
     * It skips the sampling and nothing else. An empty bucket still does not
     * report, the per-process send cap still applies, and the time budget and
     * timeouts are unchanged — so it cannot make a test pass that would fail
     * in production for any reason other than luck.
     */
    const FORCE_ENV_VALUE = 'force';

    /** A report over this size is not worth sending; the receiver rejects it anyway. */
    const MAX_BYTES = 8192;

    /**
     * The longest area or action this will carry.
     *
     * Stock Magento's longest route id is 32 characters and its longest
     * controller/action pair is 47, so a real action name runs to about 81.
     * The number is not chosen to fit those, though -- it is chosen to bound
     * what an untrusted value can cost. 128 is the ceiling a value has to fit
     * for it to land, so anything above it is bytes spent on a token that does
     * not arrive. Anyone changing it should move the bound, not the fit.
     */
    const MAX_SURFACE_BYTES = 128;

    /**
     * Buckets held per process. Beyond this the overflow is counted and
     * discarded rather than grown without bound.
     */
    const MAX_BUCKETS = 16;

    /** Reports sent per process, whatever the bucket count. */
    const MAX_SENDS = 4;

    /**
     * How often a process that saw the account root reports.
     *
     * The extension's sync cron asks for the account root every five minutes,
     * so ~288 processes a day are eligible. Reporting from all of them would
     * cost about three hundred reports per installation per day to say very
     * nearly the same thing three hundred times. This divisor turns that into
     * roughly twenty-four — one an hour.
     *
     * Deterministic on the store and the window rather than a die roll, so an
     * installation reports on a regular, predictable cadence and the resulting
     * series are comparable across installations. That only works because
     * these processes are regular: one occurs in every window.
     *
     * A note for whoever tunes this next: the gap between reports does not
     * keep the network path warm. Even at one an hour a report can find DNS
     * cold, so the connect budget below has to absorb a cold lookup on its
     * own and cadence is not a substitute for it.
     *
     * Processes that never asked for the account root are sampled differently
     * — see SAMPLE_OTHER_IN.
     */
    const SAMPLE_ROOT = 12;

    /**
     * How often a process that did NOT see the account root reports: one in
     * this many, drawn per process.
     *
     * A die roll rather than the window hash, and the difference matters more
     * than it looks. These processes are sporadic — webhook runs, cleanups —
     * so a window-based rule would require them to coincide with a firing
     * window on top of being selected, and a store running ten of them a day
     * would report about once a week instead of once a day. The roll asks only
     * that the process happen.
     *
     * It also means these two lanes share nothing, so neither can be a subset
     * of the other and there is no divisor to keep coprime.
     */
    const SAMPLE_OTHER_IN = 8;

    /** The window the sampling hash is stable within. */
    const SAMPLE_WINDOW_SEC = 300;

    /**
     * Audiences carried per report.
     *
     * The count of audiences an account holds is reported separately and is
     * never capped, so the denominator survives even when the roster does not.
     * This bounds only how many are described individually.
     *
     * Twelve rather than a larger number because an unpaged `GET /lists`
     * answers ten, so twelve carries a default observation whole and leaves
     * headroom, and because the receiver drops an oversized roster rather than
     * truncating it -- which would cost the denominator too, and that is the
     * one figure nothing else can supply.
     */
    const MAX_AUDIENCES = 12;

    /**
     * Bytes the serialised roster may occupy.
     *
     * Over this the receiver drops the roster whole rather than storing it
     * truncated, so the cap above is what keeps it inside -- and this is the
     * backstop for an account whose ids are longer than any seen.
     */
    const MAX_AUDIENCES_BYTES = 4096;

    /**
     * Milliseconds the whole reporting step may spend, by context.
     *
     * Must stay at or above the matching TOTAL below, or it — not the per-request
     * limit — becomes the effective ceiling from the second bucket onward.
     */
    const BUDGET_WEB_MS = 400;
    const BUDGET_CLI_MS = 8000;

    /**
     * Per-request curl limits, by context.
     *
     * The gap between the two lanes is deliberate rather than an oversight to
     * be tidied up.
     *
     * WEB spends latency a merchant is waiting on, and it is unsampled, so its
     * budget is a latency cap first and a delivery budget second. It stays
     * tight, and a web report on a cold path is dropped on purpose.
     *
     * CLI runs in cron, where nobody is waiting and a longer budget costs only
     * that a background process exits a moment later. Its budget is sized to
     * absorb a cold DNS resolution on a slow resolver, with room to spare: the
     * two failure modes are not comparable, since too tight loses the report
     * silently and too generous costs nothing anyone notices.
     *
     * CONNECT covers DNS, TCP and TLS, and it is the one that decides whether
     * the request happens at all — when it expires, nothing has been
     * transmitted. TOTAL is the gentler failure, because by then the body is
     * already on the wire, so it sits only far enough above CONNECT to
     * transmit rather than trying to cover the answer as well.
     */
    const CONNECT_WEB_MS = 150;
    const TOTAL_WEB_MS   = 250;
    const CONNECT_CLI_MS = 2000;
    const TOTAL_CLI_MS   = 2500;

    /**
     * @var array bucket rows keyed by install id
     */
    private $_buckets = array();

    /**
     * @var string|null install id of the bucket currently accumulating
     */
    private $_current = null;

    /**
     * @var int buckets discarded after MAX_BUCKETS
     */
    private $_dropped = 0;

    /**
     * @var string|null the application area this process dispatched in
     */
    private $_area = null;

    /**
     * @var string|null the action this process dispatched
     */
    private $_action = null;

    /**
     * @var bool
     */
    private $_enabled = true;

    /**
     * @var bool a process reports once
     */
    private $_reported = false;

    /**
     * @var mixed|null host helper, may be absent or older than this feature
     */
    private $_helper = null;

    /**
     * @var bool|null latched when the helper is set
     */
    private $_contactAllowed = null;

    /**
     * Sends attempted in this process that did not arrive.
     *
     * Carried on the NEXT envelope rather than the failing one, because a send
     * that does not arrive cannot report itself. That bounds what this can ever
     * see: a process whose every send fails reports nothing, and no counter can
     * change that. What it does make visible is the partial case -- a store
     * where some buckets report and others do not -- which is where multi
     * store-view installations sit, and MAX_SENDS makes routine.
     *
     * THE CONTRACT, because the obvious reading of it is wrong. This is a
     * running total for the emitting process and nothing resets it, so one
     * failure on the first bucket is repeated by every envelope after it:
     * three surviving sends after one loss all carry sfail=1, and adding them
     * up says three. **Take the maximum per process, never a sum.** Every
     * envelope from one flush() shares essentially the same ts, which is what
     * makes a burst identifiable.
     *
     * Not reset on write, deliberately. Resetting would mean a final envelope
     * that itself fails takes its count to the grave, and carrying the count
     * forward is the entire reason it rides the next send rather than its own.
     *
     * WHAT A NON-ZERO VALUE MEANS. A 2xx says the send arrived, not that the
     * report was used: the status is chosen so that a beacon never costs a
     * merchant a retry, whatever became of the envelope. So a report that was
     * declined cannot reach this counter, and what remains is transport
     * failure and whatever a proxy, WAF or intermediary injects. A non-zero
     * value is not "we were turned away"; it is a send that never got there.
     *
     * @var int
     */
    private $_sendsFailed = 0;

    /**
     * @var string|null latched when the helper is set
     */
    private $_moduleVersion = null;

    /**
     * @var string|null
     */
    private $_userAgent = null;

    /**
     * @var bool sampling is skipped for this process
     */
    private $_forced = false;

    /**
     * @var Mailchimp_ServiceStatus|null receives a control carried on a report's reply
     */
    private $_serviceStatus = null;

    /**
     * Reads the operator escape hatch, and nothing else.
     *
     * Deliberately does no work: an installation that never reports should not
     * pay for this object existing.
     */
    public function __construct()
    {
        $kill = getenv(self::KILL_ENV);
        if ($kill === false) {
            return;
        }

        $kill = trim($kill);
        if ($kill === '0') {
            $this->_enabled = false;
        } elseif ($kill === self::FORCE_ENV_VALUE) {
            $this->_forced = true;
        }
    }

    /**
     * @param  mixed $helper
     * @return void
     */
    public function setHelper($helper)
    {
        $this->_helper = $helper;

        // Read now rather than at shutdown. A read that throws during shutdown
        // is indistinguishable from no preference at all, and the fallback is
        // to allow — so a merchant who declined could have the contact pair
        // sent anyway. Asking while the host is healthy removes that. It also
        // moves an uncached module lookup out of the destructor.
        // Once only: the helper is handed over on every API construction, and
        // both answers are process-wide.
        if ($this->_contactAllowed === null) {
            $this->_contactAllowed = $this->readContactAllowed();
        }
        if ($this->_moduleVersion === null) {
            $this->_moduleVersion = $this->readModuleVersion();
        }
    }

    /**
     * Where a control carried on a report's reply goes.
     *
     * @param  Mailchimp_ServiceStatus $serviceStatus
     * @return void
     */
    public function setServiceStatus($serviceStatus)
    {
        $this->_serviceStatus = $serviceStatus;
    }

    /**
     * What the hourly status check sends besides the installation id and dc.
     *
     * account_id, module_version and lib_version answer whether or not
     * reporting is on: the module version is read when the helper is set
     * either way, and the account id is whatever this process learnt, or null.
     *
     * domain, first_payment and member_since only describe the store and the
     * account, and the status does not need them, so they are added only while
     * reporting is on. With MC_TELEMETRY=0 the keys are absent and the check
     * sends none of them.
     *
     * @param  string $installId
     * @return array account_id, module_version, lib_version; and, with reporting
     *               on, domain, first_payment, member_since (each null if unknown)
     */
    public function identity($installId)
    {
        $bucket = isset($this->_buckets[$installId]) ? $this->_buckets[$installId] : null;

        $identity = array(
            'account_id'     => ($bucket && $bucket['account_id']) ? $bucket['account_id'] : null,
            'module_version' => $this->moduleVersion(),
            'lib_version'    => self::libVersion(),
        );

        if ($this->_enabled) {
            $domain = $bucket ? self::domainKey($bucket['store_url']) : '';
            $identity['domain']        = ($domain !== '') ? $domain : null;
            $identity['first_payment'] = $bucket ? $bucket['first_payment'] : null;
            $identity['member_since']  = $bucket ? $bucket['member_since'] : null;
        }

        return $identity;
    }

    /**
     * A store URL reduced to the key the QoS service files it under: the host
     * without `www.`, an optional port, and an optional path, lowercased, with
     * no scheme, query or fragment. The same reduction the service applies to
     * the `store_url` of a report, so the two name the store alike.
     *
     * @param  mixed $url
     * @return string '' when there is no usable host
     */
    public static function domainKey($url)
    {
        if (!is_string($url)) {
            return '';
        }
        $raw = trim($url);
        $raw = preg_replace('#\A[a-z]+://#i', '', $raw);
        $cut = strcspn($raw, '?#');
        $raw = substr($raw, 0, $cut);

        $slash = strpos($raw, '/');
        $host  = ($slash === false) ? $raw : substr($raw, 0, $slash);
        $path  = ($slash === false) ? '' : substr($raw, $slash);

        $at = strrpos($host, '@');
        if ($at !== false) {
            $host = substr($host, $at + 1);
        }
        $host = strtolower(preg_replace('#\Awww\.#i', '', $host));
        $host = preg_replace('#:(80|443)\z#', '', $host);
        $path = strtolower(trim($path, '/'));

        if ($host === '') {
            return '';
        }

        return ($path !== '') ? $host . '/' . $path : $host;
    }

    /**
     * @param  string $storeUrl
     * @return void
     */
    public function setStoreUrl($storeUrl)
    {
        // The URL is re-set per store view, so it belongs to the open bucket
        // rather than to the process: two store views in one process would
        // otherwise both report whichever URL happened to be set last. Keeping
        // a copy on the instance would be the bug this guards against, so there
        // is none.
        if ($this->_current !== null && isset($this->_buckets[$this->_current])) {
            if (!$this->_buckets[$this->_current]['store_url']) {
                $this->_buckets[$this->_current]['store_url'] = $storeUrl;
            }
        }
    }

    /**
     * The Mailchimp store this store view syncs into, told by the host.
     *
     * Not harvested from a request path, and deliberately so. It IS visible in
     * a path when the caller addresses a store directly — `ecommerce/stores/<id>`
     * — but the ecommerce sync submits all of its per-store work as one POST to
     * `batches`, with the store id inside each operation in the body. So a
     * healthy cron process doing a full sync would observe nothing, and a null
     * would come to mean both "this install has no Mailchimp store" and "this
     * process never addressed one by path".
     *
     * Reading it out of the body would close that, and would also cost the
     * promise at the top of this file, which says no part of a request's
     * contents is recorded. That promise is worth more absolute than qualified:
     * an exception for a store id is defensible, and so is the next one.
     *
     * The host already knows this value, exactly as it knows the store URL, so
     * it is passed in for the same reason and by the same route.
     *
     * @param  string $mailchimpStoreId
     * @return void
     */
    public function setMailchimpStoreId($mailchimpStoreId)
    {
        // First non-empty wins, and here that matters more than it does for the
        // path: a host that calls this once per store view would otherwise
        // re-point the open bucket at whichever store it configured last.
        if ($this->_current !== null && isset($this->_buckets[$this->_current])) {
            if (!$this->_buckets[$this->_current]['mc_store_id'] && $mailchimpStoreId) {
                $this->_buckets[$this->_current]['mc_store_id'] = (string)$mailchimpStoreId;
            }
        }
    }

    /**
     * The surface this process is serving: the application area and the action
     * it dispatched.
     *
     * Instance-scoped, like the user agent and unlike everything that lives on
     * a bucket. A bucket only exists once an API key has been seen, and
     * `$_current` is null for a store view with no key configured and for
     * every bucket past MAX_BUCKETS -- but the dispatch happened regardless,
     * and those are the processes whose surface we would most want named. A
     * process serves one surface; a bucket is an account it talked to.
     *
     * First non-empty wins, per token and independently, so a valid area
     * survives an action that does not pass and a second reading cannot
     * overwrite the first.
     *
     * **The action can be attacker-controlled.** `getFullActionName()` is
     * built from the route, controller and action of the current request, and
     * Magento's own page-cache block renderer writes all three from an
     * unauthenticated query parameter for the duration of a block render. The
     * pattern below therefore bounds what may be carried, and the receiver
     * validates again rather than trusting that this happened. Neither can
     * tell a forged but well-formed action name from a real one: what both
     * bound is the shape, so the worst case is an action attributed to the
     * wrong surface, not an action that carries anything into a consumer.
     *
     * @param  string $area   application area, e.g. frontend or adminhtml
     * @param  string $action full action name, e.g. checkout_index_index
     * @return void
     */
    public function setSurface($area, $action)
    {
        $area = self::surfaceToken($area);
        if ($area !== null && $this->_area === null) {
            $this->_area = $area;
        }

        $action = self::surfaceToken($action);
        if ($action !== null && $this->_action === null) {
            $this->_action = $action;
        }
    }

    /**
     * An area or action as it may be carried, or null to carry nothing.
     *
     * Rejected whole, never repaired. Stripping the characters that fail out
     * of a value that failed leaves a value nobody sent: `sales_order\x00view`
     * cleaned is `sales_orderview`, which is not what arrived and may well be
     * a route that exists. Absent says what happened; cleaned does not.
     *
     * Length is measured on the raw bytes and before the charset test, so the
     * value tested is the value given -- there is no intermediate form whose
     * length could differ from what arrived.
     *
     * `\z` rather than `$`: PHP's `$` also matches immediately before a final
     * newline, so `/^[A-Za-z0-9_]+$/` accepts "checkout_index\n" -- verified,
     * it returns 1. `\z` is the anchor that means what it looks like. A rule
     * anchored at `$` accepts a token no dispatch ever produced, differing
     * from one that a dispatch did by a byte that does not print.
     *
     * The pattern is ASCII-only, which settles a second problem as a
     * consequence rather than as a separate guard: json_encode() returns false
     * on malformed UTF-8, and flush() drops a body that is not a string. One
     * hostile byte would therefore have cost the entire report -- every count,
     * every timing, for every bucket -- and not merely this field.
     *
     * Last, a token has to carry at least one character that is not a
     * separator. `getFullActionName()` composes route, controller and action
     * with underscores between them, so a request that was never routed
     * composes the separators alone -- `__`. That passes the charset test, and
     * has to: underscore is in the set because it *is* the separator. What
     * would arrive is a token that names nothing, byte-identical on every
     * installation that produces one, and indistinguishable from a route name
     * to anything reading it later.
     *
     * The rule is "something that is not a separator", not "not two
     * underscores". `mailchimp__` is **kept**: it carries a real route id, so
     * it says the route resolved and the controller and action did not, which
     * is both true and worth reporting.
     *
     * @param  mixed $value
     * @return string|null
     */
    private static function surfaceToken($value)
    {
        if (!is_string($value) || $value === '') {
            return null;
        }
        if (strlen($value) > self::MAX_SURFACE_BYTES) {
            return null;
        }

        if (preg_match('/^[A-Za-z0-9_]+\z/', $value) !== 1) {
            return null;
        }

        return preg_match('/[A-Za-z0-9]/', $value) === 1 ? $value : null;
    }

    /**
     * @param  string $userAgent
     * @return void
     */
    public function setUserAgent($userAgent)
    {
        $this->_userAgent = $userAgent;
    }

    /**
     * Point the tally at the account this key belongs to.
     *
     * Resuming an already-seen key rather than starting over is what keeps a
     * process that alternates between two store views from reporting each of
     * them in fragments.
     *
     * @param  string $apiKey
     * @param  string $dc
     * @return void
     */
    public function switchKey($apiKey, $dc)
    {
        if (!$this->_enabled) {
            return;
        }
        if (!$apiKey) {
            // Same discipline as the cap path below: with no account to attribute
            // to, later calls must not land in whichever bucket was last open.
            $this->_current = null;
            return;
        }

        $id = self::installId($apiKey);

        if (isset($this->_buckets[$id])) {
            $this->_current = $id;
            return;
        }

        if (count($this->_buckets) >= self::MAX_BUCKETS) {
            $this->_dropped++;
            $this->_current = null;
            return;
        }

        $this->_buckets[$id] = array(
            'install_id'        => $id,
            'dc'                => self::validDc($dc),
            'store_url'         => null,
            'calls'             => 0,
            'errors'            => 0,
            'time_ms'           => 0,
            'max_ms'            => 0,
            'bytes_up'          => 0,
            'bytes_down'        => 0,
            'err'               => array(),
            'last_err'          => null,
            'last_err_title'    => null,
            'families'          => array(),
            'mc_store_id'       => null,
            'list_id'           => null,
            'saw_root'          => false,
            'account_id'        => null,
            'owner_name'        => null,
            'owner_email'       => null,
            'total_subscribers' => null,
            'pricing_plan_type'         => null,
            'first_payment'          => null,
            'member_since'           => null,
            'list_member_count'      => null,
            'list_unsubscribe_count' => null,
            'list_cleaned_count'     => null,
            'list_total_contacts'    => null,
            'audience_count'         => null,
            'audiences'              => array(),
        );
        $this->_current = $id;
    }

    /**
     * Record one completed request.
     *
     * Called before the library raises on a failed response, because a report
     * that only counts successes describes the opposite of what it is for.
     *
     * @param  string $path     request path, captured before any query string
     * @param  array  $info     curl_getinfo output
     * @param  int    $curlErr  curl_errno, 0 when the transport succeeded
     * @return void
     */
    public function record($path, $info, $curlErr)
    {
        if (!$this->_enabled || $this->_current === null) {
            return;
        }
        if (!isset($this->_buckets[$this->_current])) {
            return;
        }

        $bucket = &$this->_buckets[$this->_current];
        $family = self::family($path);

        // Recorded on the attempt, not on the answer. Asking for the account
        // is what says this process is the kind that can be identified; whether
        // the answer came back is a separate fact, and one that fails exactly
        // for the installations most worth hearing from. Latching on success
        // would drop a store whose key has expired into the anonymous, less
        // detailed branch, and make it report far more often than a healthy one.
        if ($family === 'root') {
            $bucket['saw_root'] = true;
        }

        // The store and audience a request addressed are part of the path, so
        // they cost nothing to observe. First non-empty wins: an installation
        // that later touches a second audience must not have its record
        // re-pointed at whichever one it happened to use last.
        $ids = self::harvest($path);
        if (!$bucket['mc_store_id'] && $ids['mc_store_id']) {
            $bucket['mc_store_id'] = $ids['mc_store_id'];
        }
        if (!$bucket['list_id'] && $ids['list_id']) {
            $bucket['list_id'] = $ids['list_id'];
        }

        $status = isset($info['http_code']) ? (int)$info['http_code'] : 0;
        $ms     = isset($info['total_time']) ? (int)round($info['total_time'] * 1000) : 0;

        $bucket['calls']++;
        $bucket['time_ms'] += $ms;
        if ($ms > $bucket['max_ms']) {
            $bucket['max_ms'] = $ms;
        }
        if (isset($info['size_upload'])) {
            $bucket['bytes_up'] += (int)$info['size_upload'];
        }
        if (isset($info['size_download'])) {
            $bucket['bytes_down'] += (int)$info['size_download'];
        }

        if (!isset($bucket['families'][$family])) {
            $bucket['families'][$family] = array('c' => 0, 'e' => 0, 'ms' => 0, 'mx' => 0);
        }
        $bucket['families'][$family]['c']++;
        $bucket['families'][$family]['ms'] += $ms;
        if ($ms > $bucket['families'][$family]['mx']) {
            $bucket['families'][$family]['mx'] = $ms;
        }

        $key = self::errorKey($status, $curlErr);
        if ($key !== null) {
            $bucket['errors']++;
            $bucket['families'][$family]['e']++;
            if (!isset($bucket['err'][$key])) {
                $bucket['err'][$key] = 0;
            }
            $bucket['err'][$key]++;
            // A composed literal, never free text: an error message can quote
            // the request that produced it.
            $bucket['last_err'] = $family . ':' . $key;
            // Belongs to the error before this one until noteErrorTitle() says
            // otherwise, and a request that got no answer has no title at all.
            $bucket['last_err_title'] = null;
        }
    }

    /**
     * Name the title Mailchimp gave the error record() has just counted.
     *
     * Called only for an answer with a 4xx or 5xx status, after record(), so
     * the title always belongs to the same error as `last_err`. A request
     * that got no answer never reaches here and reports no title.
     *
     * @param  mixed $title the `title` of the answer, as the library has it
     * @return void
     */
    public function noteErrorTitle($title)
    {
        if (!$this->_enabled || $this->_current === null) {
            return;
        }
        if (!isset($this->_buckets[$this->_current])) {
            return;
        }
        if (!$this->_buckets[$this->_current]['last_err']) {
            return;
        }

        $this->_buckets[$this->_current]['last_err_title'] = self::errorTitle($title);
    }

    /**
     * One of Mailchimp's error titles, or 'other'.
     *
     * A closed set like the other error fields: the title is the part of an
     * error that never quotes the request, but only a known title is sure not
     * to, and free-form values cannot be compared anyway. Compared without
     * case or a trailing full stop, returned in the spelling listed here.
     *
     * @param  mixed $title
     * @return string
     */
    public static function errorTitle($title)
    {
        static $known = array(
            'Bad Request',
            'Invalid Resource',
            'Invalid Action',
            'JSON Parse Exception',
            'API Key Invalid',
            'Forbidden',
            'User Disabled',
            'Authorization Failure',
            'Resource Not Found',
            'Method Not Allowed',
            'Payload Too Large',
            'Resource Nesting Too Deep',
            'Too Many Requests',
            'Internal Server Error',
            'Member Exists',
            'Member In Compliance State',
            'Forgotten Email Not Subscribed',
        );

        if (!is_string($title)) {
            return 'other';
        }
        $wanted = strtolower(rtrim(trim($title), '.'));
        foreach ($known as $name) {
            if (strtolower($name) === $wanted) {
                return $name;
            }
        }

        return 'other';
    }

    /**
     * Latch account facts from a response the caller happened to ask for.
     *
     * This never triggers a request of its own — spending a merchant's API
     * quota to label our own diagnostics would not be a fair trade.
     *
     * @param  array $result decoded body of a successful root request
     * @return void
     */
    /**
     * Take an audience's counts off a response the caller already asked for.
     *
     * Passive, exactly like observeRoot(): this never issues a request. The
     * extension's statistics job already reads `lists/{id}` every twelve hours,
     * so these numbers arrive on a response that was going to be fetched
     * anyway -- no call, no quota, no latency added to anything.
     *
     * total_contacts is only present when the caller asked for it with
     * include_total_contacts. Absent is the normal state and is left as null
     * rather than guessed at, because it is the only one of these that is the
     * billable figure and a fabricated one would be worse than none.
     *
     * The counts are tied to the audience the bucket has already latched. A
     * process that reads several audiences would otherwise report one
     * audience's identity with another's numbers, which is a wrong answer
     * wearing a correct one's shape.
     *
     * @param  string $path   the request path the response came from
     * @param  mixed  $result decoded response
     * @return void
     */
    public function observeList($path, $result)
    {
        if (!$this->_enabled || $this->_current === null || !is_array($result)) {
            return;
        }
        if (!isset($this->_buckets[$this->_current]) || !isset($result['stats'])) {
            return;
        }
        if (!is_array($result['stats'])) {
            return;
        }

        // lists/{id} and nothing below it. Raised in review, and the reason is
        // that everything else here is guarded on what we asked for while this
        // was guarded on what came back: family() answers `lists` for every
        // path under lists/, and harvest() yields an id for any of them, so
        // lists/{id}/members/{hash} reached this too -- on the subscriber sync,
        // which is a hot path. It wrote nothing only because a member's own
        // stats object carries avg_open_rate and avg_click_rate rather than any
        // of the four keys read below. That is a property of Mailchimp's
        // responses, not of anything we control, and the day a member's stats
        // gained a key named member_count this would have written one
        // subscriber's numbers into the audience fields, silently and with the
        // right-looking shape.
        // The query string is cut first, the way harvest() does it just below.
        // No caller builds a path that needs it -- getLists() produces
        // 'lists/'.$id with nothing after -- but the two would otherwise
        // disagree about `lists/{id}/?x=1`, and a guard that reads a path
        // differently from the function it sits next to is a trap for whoever
        // changes either one.
        $bare = (string)$path;
        $cut = strpos($bare, '?');
        if ($cut !== false) {
            $bare = substr($bare, 0, $cut);
        }
        $parts = explode('/', trim($bare, '/'));
        if (count($parts) !== 2) {
            return;
        }

        $harvested = self::harvest($path);
        $listId = $harvested['list_id'];
        if (!$listId) {
            return;
        }

        $bucket = &$this->_buckets[$this->_current];

        $this->recordAudience($bucket, $listId, $result['stats']);

        // The flat fields describe the first audience the process saw, and are
        // kept alongside the map rather than replaced by it: a consumer reading
        // them predates the map and must not lose its value to this change.
        if ($bucket['list_id'] && $bucket['list_id'] !== $listId) {
            return;
        }
        if (!$bucket['list_id']) {
            $bucket['list_id'] = $listId;
        }

        $stats = $result['stats'];
        foreach (array(
            'list_member_count'      => 'member_count',
            'list_unsubscribe_count' => 'unsubscribe_count',
            'list_cleaned_count'     => 'cleaned_count',
            'list_total_contacts'    => 'total_contacts',
        ) as $field => $key) {
            if (isset($stats[$key])) {
                $bucket[$field] = (int)$stats[$key];
            }
        }
    }

    /**
     * Take the audience collection off a `lists` response the caller already
     * asked for.
     *
     * This is where the denominator comes from. Observing one audience at a
     * time can only ever say how many we hold, never how many exist, so
     * coverage was unanswerable -- and that is what made a large contact fall
     * on a real account undiagnosable: we could prove no audience we knew about
     * had been deleted, and say nothing about the rest of the account.
     *
     * The collection carries each audience's stats as well as the count, so one
     * response answers both. Nothing here is requested: the collection is
     * fetched by the admin when it offers the audience dropdown.
     *
     * @param  string $path
     * @param  mixed  $result
     * @return void
     */
    public function observeListCollection($path, $result)
    {
        if (!$this->_enabled || $this->_current === null || !is_array($result)) {
            return;
        }
        if (!isset($this->_buckets[$this->_current]) || !isset($result['lists'])) {
            return;
        }
        if (!is_array($result['lists'])) {
            return;
        }

        $bare = (string)$path;
        $cut = strpos($bare, '?');
        if ($cut !== false) {
            $bare = substr($bare, 0, $cut);
        }
        if (trim($bare, '/') !== 'lists') {
            return;
        }

        $bucket = &$this->_buckets[$this->_current];

        // The count is never capped and never overwritten downwards by a page:
        // it is the one figure nothing else can supply, and a truncated array
        // beside an intact count still answers the coverage question.
        if (isset($result['total_items'])) {
            $bucket['audience_count'] = (int)$result['total_items'];
        }

        foreach ($result['lists'] as $list) {
            if (!is_array($list) || !isset($list['id']) || !isset($list['stats'])) {
                continue;
            }
            if (!is_array($list['stats'])) {
                continue;
            }
            $this->recordAudience($bucket, (string)$list['id'], $list['stats']);
        }
    }

    /**
     * Record one audience's counts in the per-audience map.
     *
     * Keyed by audience id, so a process that reads several reports each of
     * them rather than the first one it happened to see. Later readings of the
     * same audience replace earlier ones, which is what makes a single-audience
     * response carrying total_contacts able to complete an entry the collection
     * left without it.
     *
     * Nothing counts what was offered: the account-wide count is reported
     * separately and uncapped, so comparing it with the roster's size already
     * says whether anything was left out.
     *
     * @param  array  $bucket by reference
     * @param  string $listId
     * @param  array  $stats
     * @return void
     */
    /**
     * The roster as it goes on the wire: short keys, and inside the byte bound.
     *
     * Trimming here rather than while recording keeps the decision in one
     * place, and keeps the bound about what is sent rather than about what was
     * observed -- a roster that fits is unaffected by how it was assembled.
     *
     * @param  array $audiences
     * @return array
     */
    private function roster($audiences)
    {
        $out = array();
        foreach ($audiences as $listId => $entry) {
            $row = array();
            foreach (array(
                'mem' => 'member_count',
                'uns' => 'unsubscribe_count',
                'cln' => 'cleaned_count',
                'tot' => 'total_contacts',
            ) as $short => $long) {
                if (isset($entry[$long])) {
                    $row[$short] = $entry[$long];
                }
            }
            $out[$listId] = $row;
        }

        // Dropped one at a time from the end rather than all at once: an
        // oversized roster is refused whole by the receiver, so carrying fewer
        // audiences is strictly better than carrying none, and the count beside
        // it still says how many were left out.
        while ($out && strlen(json_encode($out)) > self::MAX_AUDIENCES_BYTES) {
            array_pop($out);
        }

        return $out;
    }

    private function recordAudience(&$bucket, $listId, $stats)
    {
        if (!$listId) {
            return;
        }

        $known = isset($bucket['audiences'][$listId]);
        if (!$known) {
            if (count($bucket['audiences']) >= self::MAX_AUDIENCES) {
                return;
            }
            $bucket['audiences'][$listId] = array('id' => substr($listId, 0, 32));
        }

        foreach (array(
            'member_count',
            'unsubscribe_count',
            'cleaned_count',
            'total_contacts',
        ) as $key) {
            if (isset($stats[$key])) {
                $bucket['audiences'][$listId][$key] = (int)$stats[$key];
            }
        }
    }

    public function observeRoot($result)
    {
        if (!$this->_enabled || $this->_current === null || !is_array($result)) {
            return;
        }
        if (!isset($this->_buckets[$this->_current])) {
            return;
        }

        $bucket = &$this->_buckets[$this->_current];

        // First non-empty wins: identity must not move under a report that has
        // already been attributed.
        if (!$bucket['account_id'] && isset($result['account_id'])) {
            $bucket['account_id'] = (string)$result['account_id'];
        }
        if (isset($result['total_subscribers'])) {
            $bucket['total_subscribers'] = (int)$result['total_subscribers'];
        }
        if (!$bucket['owner_name'] && isset($result['account_name'])) {
            $bucket['owner_name'] = (string)$result['account_name'];
        }
        if (!$bucket['owner_email'] && isset($result['email'])) {
            $bucket['owner_email'] = (string)$result['email'];
        }

        // Which billing arrangement the account is on, off the same response as
        // everything above it. Mailchimp answers one of a small set --
        // `monthly`, `forever_free`, `pay_as_you_go` -- and it is the
        // difference between an account that pays for a plan and one that pays
        // nothing at all, which is not derivable from any other field here.
        //
        // NOT the plan tier. Nothing on this response distinguishes Essentials
        // from Standard from Premium, and reading this as though it did would
        // be worse than not having it. Left as the string the API gave rather
        // than mapped to an enum, so a value we have not seen arrives intact
        // instead of collapsing into whatever our default happened to be.
        if (!$bucket['pricing_plan_type'] && isset($result['pricing_plan_type'])) {
            $bucket['pricing_plan_type'] = substr((string)$result['pricing_plan_type'], 0, 32);
        }

        // When the account first paid and when it joined, for the hourly
        // status check only (see identity()), never the report. As UTC
        // `YYYY-MM-DDTHH:MM:SSZ`; anything that does not parse stays null.
        if (!$bucket['first_payment'] && isset($result['first_payment'])) {
            $bucket['first_payment'] = Mailchimp_ServiceStatus::isoUtc($result['first_payment']);
        }
        if (!$bucket['member_since'] && isset($result['member_since'])) {
            $bucket['member_since'] = Mailchimp_ServiceStatus::isoUtc($result['member_since']);
        }
    }

    /**
     * Send one report per bucket, within the process budget.
     *
     * @return void
     */
    public function flush()
    {
        if (!$this->_enabled || $this->_reported) {
            return;
        }
        $this->_reported = true;

        $cli     = (PHP_SAPI === 'cli');
        $budget  = $cli ? self::BUDGET_CLI_MS : self::BUDGET_WEB_MS;
        $started = microtime(true);
        $sent    = 0;

        foreach ($this->_buckets as $bucket) {
            if ($sent >= self::MAX_SENDS) {
                break;
            }
            if ((microtime(true) - $started) * 1000 >= $budget) {
                break;
            }
            if (!$bucket['calls']) {
                continue;
            }

            $mode = $this->sendMode($bucket, $cli);
            if ($mode === 'skip') {
                continue;
            }

            $body = json_encode($this->envelope($bucket, $cli, $mode === 'lean'));
            if (!is_string($body) || strlen($body) > self::MAX_BYTES) {
                continue;
            }

            // Counted before the attempt, and the attempt is contained: post()
            // guards curl_init() but nothing after it, and flush() is reached
            // from a destructor, so anything raised while reporting one bucket
            // would otherwise abandon the loop and cost every remaining bucket
            // its report -- silently, on a feature that only observes.
            $sent++;
            try {
                $this->post($body, $cli, $bucket['install_id']);
            } catch (Exception $e) {
                // Deliberately swallowed: see above.
            } catch (Throwable $t) {
                // Same, for errors outside the Exception hierarchy.
            }
        }
    }

    /**
     * Whether this bucket reports on this run, and how much.
     *
     * A web request reports every time: there are few of them, they are the
     * ones a merchant is waiting on, and their timing is the signal.
     *
     * Background processes are the opposite — hundreds a day, all saying much
     * the same thing — so they report on a schedule derived from the store
     * itself. The same store lands in the same window, which keeps a busy
     * installation from reporting far more often than a quiet one, and keeps
     * the whole population from reporting at the same moment.
     *
     * A background process that never asked for the account root has no
     * identity to attach, so it reports just as seldom but says less: enough
     * to show the installation is working, not enough to pay for detail nobody
     * can join to anything.
     *
     * @param  array $bucket
     * @param  bool  $cli
     * @return string full, lean or skip
     */
    private function sendMode($bucket, $cli)
    {
        if (!$cli) {
            return 'full';
        }

        if ($this->_forced) {
            // Sampling skipped, not the guards around it. A forced process
            // still reports what it would have reported.
            return $bucket['saw_root'] ? 'full' : 'lean';
        }

        if (!$bucket['saw_root']) {
            // Sporadic processes: one roll each, so being rare does not also
            // mean being invisible.
            return mt_rand(1, self::SAMPLE_OTHER_IN) === 1 ? 'lean' : 'skip';
        }

        $seed   = $bucket['store_url'] ? $bucket['store_url'] : $bucket['install_id'];
        $window = (int)floor(time() / self::SAMPLE_WINDOW_SEC);

        if ((crc32($seed . $window) & 0x7fffffff) % self::SAMPLE_ROOT !== 0) {
            return 'skip';
        }

        return 'full';
    }

    /**
     * @param  array $bucket
     * @param  bool  $cli
     * @param  bool  $lean  omit everything that is not always present
     * @return array
     */
    private function envelope($bucket, $cli, $lean = false)
    {
        $out = array(
            'v'          => self::SCHEMA,
            'lib'        => self::libVersion(),
            'ts'         => time(),
            'sapi'       => PHP_SAPI,
            'bid'        => md5(uniqid('', true)),
            'install_id' => $bucket['install_id'],
            'dc'         => $bucket['dc'],
            'php'        => self::phpVersion(),
            'calls'      => $bucket['calls'],
            'errors'     => $bucket['errors'],
            'time_ms'    => $bucket['time_ms'],
            'max_ms'     => $bucket['max_ms'],
            'bytes_up'   => $bucket['bytes_up'],
            'bytes_down' => $bucket['bytes_down'],
        );

        if ($this->_dropped > 0) {
            $out['bdrop'] = $this->_dropped;
        }

        if ($this->_sendsFailed > 0) {
            $out['sfail'] = $this->_sendsFailed;
        }

        // The sampler's two constants, on the lane the sampler governs. A
        // consumer that wants to know which windows this installation should
        // have reported in has to model crc32(seed . window) % SAMPLE_ROOT with
        // window = floor(time / SAMPLE_WINDOW_SEC) -- and until now it could
        // only do that by hardcoding both numbers. Changing either here would
        // then have made every modelled installation look like it had stopped
        // reporting, silently and from our side. Sending them makes the
        // coupling explicit and lets it survive a change.
        //
        // Not sent on the web lane: sendMode() does not sample there, so there
        // is no cadence to predict and nothing for these to describe.
        if ($cli) {
            $out['sr'] = self::SAMPLE_ROOT;
            $out['sw'] = self::SAMPLE_WINDOW_SEC;
        }

        // Above the lean cut, with the other facts about the reporting process
        // rather than about the account it reached. A lean report is one this
        // process sends having never seen the account root, and what that
        // process was doing is the one thing such a report can still say.
        //
        // It costs the lean lane nothing to be wrong about this, either:
        // sendMode() never returns lean off the CLI lane, and both reasons
        // this field exists -- separating an HTTP cron from real web traffic,
        // and separating the storefront campaign check from the admin one --
        // are web.
        if ($this->_area !== null) {
            $out['area'] = $this->_area;
        }

        if ($this->_action !== null) {
            $out['action'] = $this->_action;
        }

        // The last error, in the lean report too: without it a process that
        // never saw the account says that something failed but not what, and
        // the edge cannot tell one failure from another. It identifies
        // nothing: a family and an error key, both composed here, and a title
        // from a closed list.
        if ($bucket['last_err']) {
            $out['last_err'] = $bucket['last_err'];
            if ($bucket['last_err_title'] !== null) {
                $out['last_err_title'] = $bucket['last_err_title'];
            }
        }

        // A lean report says the installation is alive and how much work it
        // did. Everything below identifies or explains, and none of it can be
        // joined to anything without an account, which this one never saw.
        if ($lean) {
            return $out;
        }
        if ($bucket['store_url']) {
            $out['store_url'] = $bucket['store_url'];
        }
        if ($bucket['account_id']) {
            $out['account_id'] = $bucket['account_id'];
        }
        if ($bucket['mc_store_id']) {
            $out['mc_store_id'] = $bucket['mc_store_id'];
        }
        if ($bucket['list_id']) {
            $out['list_id'] = $bucket['list_id'];
        }
        if ($bucket['total_subscribers'] !== null) {
            $out['total_subscribers'] = $bucket['total_subscribers'];
        }
        if ($bucket['pricing_plan_type'] !== null) {
            $out['pricing_plan_type'] = $bucket['pricing_plan_type'];
        }

        // Per audience, and never to be added to total_subscribers above: that
        // one is account-wide and counts differently, and on a real account the
        // two differ by orders of magnitude rather than by a rounding error.
        //
        // total_contacts is, as Mailchimp defines it, an approximate count of
        // subscribed, unsubscribed and transactional contacts. It does NOT
        // include cleaned, archived or pending contacts, nor those that need
        // to be reconfirmed, so cleaned must not be subtracted from it.
        foreach (array(
            'list_member_count',
            'list_unsubscribe_count',
            'list_cleaned_count',
            'list_total_contacts',
        ) as $field) {
            if ($bucket[$field] !== null) {
                $out[$field] = $bucket[$field];
            }
        }

        // `lac` is how many audiences the account holds; `la` is the roster of
        // the ones this report describes. Without the first, coverage is a
        // tautology -- audiences we hold over audiences we hold -- and the
        // question that matters, whether an audience we never saw has changed,
        // cannot be asked at all.
        //
        // No separate truncation flag: `lac` is the offered count and the
        // roster's size is the carried one, so the comparison already says it
        // and there is nothing to forget to set.
        //
        // A map rather than a list, keyed by audience id. Object keys are
        // unique, so a repeated id is impossible by construction instead of
        // resolved by a rule nobody reads.
        if ($bucket['audience_count'] !== null) {
            $out['lac'] = $bucket['audience_count'];
        }
        if ($bucket['audiences']) {
            $out['la'] = $this->roster($bucket['audiences']);
        }
        if ($bucket['err']) {
            $out['err'] = $bucket['err'];
        }
        if ($bucket['families']) {
            $out['m'] = $bucket['families'];
        }
        if ($this->_userAgent) {
            $out['ua'] = $this->_userAgent;
        }

        $moduleVersion = $this->moduleVersion();
        if ($moduleVersion) {
            $out['module_version'] = $moduleVersion;
        }

        // The contact pair is the only part a merchant can decline, and a flag
        // travels so the receiver can tell a refusal from "this request
        // happened not to carry it".
        //
        // contact_unconfigured is emitted alongside the pair rather than
        // instead of it. Since sharing is now on wherever nobody declined,
        // contactAllowed() can only be false after reading config, which needs
        // the helper — so an else branch here would be unreachable and the
        // field would quietly stop existing. It still reports a real fact about
        // the installation: no switch in its admin, which an extension upgrade
        // changes. Anyone counting installs without a switch keeps their
        // number; what it no longer implies is that no contact was sent.
        if ($this->contactAllowed()) {
            if ($bucket['owner_name']) {
                $out['owner_name'] = $bucket['owner_name'];
            }
            if ($bucket['owner_email']) {
                $out['owner_email'] = $bucket['owner_email'];
            }
            if (!$this->contactSwitchExists()) {
                $out['contact_unconfigured'] = true;
            }
        } else {
            $out['contact_opt_out'] = true;
        }

        return $out;
    }

    /**
     * Whether the host has a setting the merchant could answer.
     *
     * Cheap and cannot throw, so it is asked when the report is built rather
     * than latched. It distinguishes a merchant who declined from an
     * installation that was never able to ask.
     *
     * @return bool
     */
    private function contactSwitchExists()
    {
        return $this->_helper && method_exists($this->_helper, 'getConfigValue');
    }

    /**
     * Whether the contact pair may be sent.
     *
     * Sharing is ON unless the merchant has declined. Only an answer that says
     * no is a refusal; every other state — an unanswered setting, a setting
     * that cannot be read, a host with no setting at all — means nobody has
     * declined, and all of them read as permitted.
     *
     * This is a deliberate reversal of the rule this function used to carry,
     * which withheld from hosts that had no switch on the grounds that their
     * merchant had no way to say no. The reversal is the product directive,
     * recorded on the issue that requested it: sharing is on by default, and a
     * merchant who wants it off installs the current extension and flips the
     * switch. The argument against was made and answered rather than missed —
     * a host too old to have the switch cannot acquire one from this library,
     * only from an extension upgrade — and the directive accepts that.
     *
     * The distinction between the two absences is not lost, it moves: an
     * install with no switch still says so with contact_unconfigured, now
     * alongside the pair rather than instead of it.
     *
     * @return bool
     */
    private function contactAllowed()
    {
        if ($this->_contactAllowed !== null) {
            return $this->_contactAllowed;
        }

        return $this->readContactAllowed();
    }

    /**
     * @return bool
     */
    private function readContactAllowed()
    {
        // No way to ask means nobody has declined, which is the same answer the
        // three branches below give to every other kind of silence.
        if (!$this->_helper || !method_exists($this->_helper, 'getConfigValue')) {
            return true;
        }

        try {
            $value = $this->_helper->getConfigValue(self::CONTACT_CONFIG);
        } catch (Exception $e) {
            return true;
        } catch (Throwable $t) {
            // On PHP 7+ an Error is not an Exception, and a host that is broken
            // enough to raise one must not take the store's request with it.
            return true;
        }

        if ($value === null || $value === '') {
            return true;
        }

        return !in_array((string)$value, array('0', 'false', 'no'), true);
    }

    /**
     * @return string|null
     */
    private function moduleVersion()
    {
        if ($this->_moduleVersion !== null) {
            return $this->_moduleVersion;
        }

        return $this->readModuleVersion();
    }

    /**
     * @return string|null
     */
    private function readModuleVersion()
    {
        if (!$this->_helper || !method_exists($this->_helper, 'getModuleVersion')) {
            return null;
        }
        try {
            $version = $this->_helper->getModuleVersion();
        } catch (Exception $e) {
            return null;
        } catch (Throwable $t) {
            return null;
        }

        return $version ? (string)$version : null;
    }

    /**
     * Post one report and forget it.
     *
     * A fresh handle every time: the library's own handle carries the
     * merchant's Mailchimp credentials, and those must never be presented to
     * anything but Mailchimp.
     *
     * A 202 that carries a body is the QoS service handing back a service
     * status for this installation; it goes to Mailchimp_ServiceStatus, which
     * verifies it. Every other reply
     * is read for its status only, as before.
     *
     * @param  string $body
     * @param  bool   $cli
     * @param  string $installId the bucket this report describes
     * @return void
     */
    private function post($body, $cli, $installId = null)
    {
        if (!function_exists('curl_init')) {
            return;
        }

        $ch = false;
        try {
            $ch = curl_init();
        } catch (Exception $e) {
            return;
        } catch (Throwable $t) {
            return;
        }
        if (!$ch) {
            return;
        }

        curl_setopt($ch, CURLOPT_URL, self::ENDPOINT);
        curl_setopt($ch, CURLOPT_POST, true);
        curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
        curl_setopt($ch, CURLOPT_HTTPHEADER, array('Content-Type: application/json'));
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_HEADER, false);
        curl_setopt($ch, CURLOPT_FOLLOWLOCATION, false);
        // Without this the millisecond timeouts below are unreliable on builds
        // that resolve DNS synchronously, and the timeout fence is the whole
        // safety argument for reporting from inside a web request.
        if (defined('CURLOPT_NOSIGNAL')) {
            curl_setopt($ch, CURLOPT_NOSIGNAL, true);
        }

        $connect = $cli ? self::CONNECT_CLI_MS : self::CONNECT_WEB_MS;
        $total   = $cli ? self::TOTAL_CLI_MS : self::TOTAL_WEB_MS;
        if (defined('CURLOPT_CONNECTTIMEOUT_MS')) {
            curl_setopt($ch, CURLOPT_CONNECTTIMEOUT_MS, $connect);
            curl_setopt($ch, CURLOPT_TIMEOUT_MS, $total);
        } else {
            curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 1);
            curl_setopt($ch, CURLOPT_TIMEOUT, 1);
        }

        $body = curl_exec($ch);
        $errno = curl_errno($ch);
        $status = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);

        // The transport result and the status, read before the handle is
        // closed. Neither was looked at, so a refused connection, a timeout at
        // the fence and a rejected envelope were all indistinguishable from
        // delivery -- from inside, the only place they can be seen at all,
        // since what never arrives is exactly what the receiver cannot record.
        if ($body === false || $errno !== 0 || $status < 200 || $status > 299) {
            $this->_sendsFailed++;
        } elseif ($status === 202 && $this->_serviceStatus && $installId && is_string($body) && $body !== ''
            && strlen($body) <= Mailchimp_ServiceStatus::MAX_REPLY_BYTES
        ) {
            $reply = json_decode($body, true);
            if (is_array($reply) && isset($reply['control'])) {
                $this->_serviceStatus->apply($reply['control'], $installId);
            }
        }

        // Guarded rather than removed: the library still declares php >=5.2.0,
        // where the handle is a resource that this call is what frees. On PHP 8
        // the handle is an object released by refcount, the call does nothing,
        // and 8.5 deprecates it. Every other version-sensitive line in this
        // function is guarded the same way rather than assumed away.
        if (PHP_VERSION_ID < 80000) {
            curl_close($ch);
        }
    }

    /**
     * The PHP version, without the distribution's build suffix.
     *
     * Packaged builds report things like 8.1.2-1ubuntu2.14, which is longer
     * than the field allows and carries nothing worth comparing across stores.
     *
     * @return string
     */
    public static function phpVersion()
    {
        if (defined('PHP_MAJOR_VERSION')) {
            return PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION . '.' . PHP_RELEASE_VERSION;
        }

        $parts = explode('-', PHP_VERSION, 2);

        return $parts[0];
    }

    /**
     * Version of this package, read from its own composer.json.
     *
     * Read rather than hardcoded so there is one place to bump at release
     * time: a constant in the source is a second copy that goes stale the
     * first time someone tags without touching it, and a wrong version in a
     * diagnostics report is worse than none — it sends whoever reads it
     * looking at the wrong code.
     *
     * Cached for the process: this is a file read on a path that runs inside
     * web requests.
     *
     * @return string empty when the file is absent or unreadable
     */
    public static function libVersion()
    {
        static $version = null;

        if ($version !== null) {
            return $version;
        }
        $version = '';

        // dirname(__FILE__) rather than __DIR__, which this package's declared
        // PHP floor of 5.2 predates.
        $path = dirname(dirname(dirname(__FILE__))) . '/composer.json';
        if (!is_readable($path)) {
            return $version;
        }

        $raw = @file_get_contents($path);
        if (!is_string($raw) || $raw === '') {
            return $version;
        }

        $data = json_decode($raw, true);
        if (is_array($data) && isset($data['version']) && is_string($data['version'])) {
            $version = $data['version'];
        }

        return $version;
    }

    /**
     * Endpoint family of a request path.
     *
     * Parsed from the path before any query string is appended, so the value
     * is the resource and never the arguments. Two spellings that address one
     * resource are folded together; an empty path is the account root, which
     * needs a name of its own because it is the request that carries identity.
     *
     * @param  string $path
     * @return string
     */
    public static function family($path)
    {
        $path = (string)$path;
        $cut  = strpos($path, '?');
        if ($cut !== false) {
            $path = substr($path, 0, $cut);
        }
        $path = ltrim($path, '/');

        if ($path === '') {
            return 'root';
        }

        $slash  = strpos($path, '/');
        $family = ($slash === false) ? $path : substr($path, 0, $slash);
        $family = strtolower($family);

        if ($family === 'automation') {
            return 'automations';
        }
        if ($family === 'conversation') {
            return 'conversations';
        }

        return $family === '' ? 'root' : $family;
    }

    /**
     * Identifiers a request path addressed, if any.
     *
     * Both are structural: `ecommerce/stores/<store>` and `lists/<audience>`.
     * Reading them from the path means the beacon can say which store and which
     * audience an installation actually uses without asking Mailchimp for
     * anything, and without touching what a request contained.
     *
     * HOW TO READ AN ABSENT mc_store_id. Because it is read from the path and
     * from nowhere else, a null does NOT mean "this installation has no
     * Mailchimp store". The ecommerce cron submits all of its per-store work as
     * one POST to `batches`, and the store id lives inside each operation in
     * the request body, which this deliberately never reads. So a process can
     * do a great deal of work against a store and observe nothing about it.
     *
     * The report already carries the discriminator. Families are counted per
     * call and emitted as `m`, so:
     *
     *   - mc_store_id present            -> store known, addressed by path
     *   - null AND m.batches present     -> ecommerce work happened; the store
     *                                       was simply never named in a path.
     *                                       NOT evidence of absence.
     *   - null AND m has no batches      -> a genuine candidate for "no store"
     *
     * One trap for anyone counting installations that way: a lean report
     * carries no `m` block at all, so "no batches" and "no families" are
     * different facts and only the first supports the third reading. A census
     * has to require that `m` is present as its own condition rather than
     * inferring it from the other identifying fields being absent, because a
     * lean report can still be attributed to a real installation afterwards.
     *
     * @param  string $path
     * @return array  keys mc_store_id and list_id, either may be null
     */
    public static function harvest($path)
    {
        $out = array('mc_store_id' => null, 'list_id' => null);

        $path = (string)$path;
        $cut  = strpos($path, '?');
        if ($cut !== false) {
            $path = substr($path, 0, $cut);
        }
        $parts = explode('/', trim($path, '/'));

        if (isset($parts[2]) && $parts[0] === 'ecommerce' && $parts[1] === 'stores' && $parts[2] !== '') {
            $out['mc_store_id'] = substr($parts[2], 0, 128);
        }
        if (isset($parts[1]) && $parts[0] === 'lists' && $parts[1] !== '') {
            $out['list_id'] = substr($parts[1], 0, 32);
        }

        return $out;
    }

    /**
     * The datacenter suffix, or null when it does not look like one.
     *
     * It is derived by splitting the API key, so a malformed key yields a
     * malformed value. Reporting nothing is better than reporting a fragment
     * of somebody's key under a field name that says datacenter.
     *
     * @param  string $dc
     * @return string|null
     */
    public static function validDc($dc)
    {
        $dc = strtolower(trim((string)$dc));

        return preg_match('/^[a-z]{2,4}[0-9]{1,3}$/', $dc) ? $dc : null;
    }

    /**
     * Stable, non-reversible identifier for the account a key belongs to.
     *
     * The key itself never leaves the store. Normalising inside the hash means
     * the same key written with stray whitespace or different case resolves to
     * one identity instead of splitting an installation in two.
     *
     * @param  string $apiKey
     * @return string
     */
    public static function installId($apiKey)
    {
        return substr(hash('sha256', 'ebz-t-v1|' . strtolower(trim($apiKey))), 0, 32);
    }

    /**
     * Which kind of failure this was, or null when the request succeeded.
     *
     * A closed set: the point is to see the shape of failures across many
     * stores, and free-form values cannot be compared.
     *
     * @param  int $status
     * @param  int $curlErr
     * @return string|null
     */
    public static function errorKey($status, $curlErr)
    {
        if ($curlErr) {
            return 'net';
        }
        if ($status < 400) {
            return null;
        }
        if (in_array($status, array(400, 401, 403, 404, 422, 429), true)) {
            return (string)$status;
        }

        return $status < 500 ? '4xx' : '5xx';
    }
}
