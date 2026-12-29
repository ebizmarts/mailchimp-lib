<?php
/**
 * mailchimp-lib Magento Component
 *
 * @category Ebizmarts
 * @package mailchimp-lib
 * @author Ebizmarts Team <info@ebizmarts.com>
 * @copyright Ebizmarts (http://ebizmarts.com)
 * @license     http://opensource.org/licenses/osl-3.0.php  Open Software License (OSL 3.0)
 * @date: 4/27/16 4:36 PM
 * @file: Mailchimp.php
 */

require_once 'Mailchimp/Abstract.php';
require_once 'Mailchimp/Root.php';
require_once 'Mailchimp/Telemetry.php';
require_once 'Mailchimp/ServiceStatus.php';
require_once 'Mailchimp/Automation.php';
require_once 'Mailchimp/AutomationEmails.php';
require_once 'Mailchimp/AutomationEmailsQueue.php';
require_once 'Mailchimp/AutomationRemovedSubscribers.php';
require_once 'Mailchimp/Error.php';
require_once 'Mailchimp/HttpError.php';
require_once 'Mailchimp/AuthorizedApps.php';
require_once 'Mailchimp/BatchOperations.php';
require_once 'Mailchimp/CampaignFolders.php';
require_once 'Mailchimp/Campaigns.php';
require_once 'Mailchimp/CampaignsContent.php';
require_once 'Mailchimp/CampaignsFeedback.php';
require_once 'Mailchimp/CampaignsSendChecklist.php';
require_once 'Mailchimp/Conversations.php';
require_once 'Mailchimp/ConversationsMessages.php';
require_once 'Mailchimp/Ecommerce.php';
require_once 'Mailchimp/EcommerceStores.php';
require_once 'Mailchimp/EcommerceStore.php';
require_once 'Mailchimp/EcommerceCarts.php';
require_once 'Mailchimp/EcommerceCustomers.php';
require_once 'Mailchimp/EcommerceOrders.php';
require_once 'Mailchimp/EcommerceOrdersLines.php';
require_once 'Mailchimp/EcommerceProducts.php';
require_once 'Mailchimp/EcommerceProductsVariants.php';
require_once 'Mailchimp/EcommercePromoRules.php';
require_once 'Mailchimp/EcommercePromoCodes.php';
require_once 'Mailchimp/FileManagerFiles.php';
require_once 'Mailchimp/FileManagerFolders.php';
require_once 'Mailchimp/Lists.php';
require_once 'Mailchimp/ListsAbuseReports.php';
require_once 'Mailchimp/ListsActivity.php';
require_once 'Mailchimp/ListsClients.php';
require_once 'Mailchimp/ListsGrowthHistory.php';
require_once 'Mailchimp/ListsInterestCategory.php';
require_once 'Mailchimp/ListsInterestCategoryInterests.php';
require_once 'Mailchimp/ListsMembers.php';
require_once 'Mailchimp/ListsMembersActivity.php';
require_once 'Mailchimp/ListsMembersGoals.php';
require_once 'Mailchimp/ListsMembersNotes.php';
require_once 'Mailchimp/ListsMembersEvent.php';
require_once 'Mailchimp/ListsMergeFields.php';
require_once 'Mailchimp/ListsSegments.php';
require_once 'Mailchimp/ListsSegmentsMembers.php';
require_once 'Mailchimp/ListsWebhooks.php';
require_once 'Mailchimp/Reports.php';
require_once 'Mailchimp/ReportsCampaignAdvice.php';
require_once 'Mailchimp/ReportsClickReports.php';
require_once 'Mailchimp/ReportsClickReportsMembers.php';
require_once 'Mailchimp/ReportsDomainPerformance.php';
require_once 'Mailchimp/ReportsEapURLReport.php';
require_once 'Mailchimp/ReportsEmailActivity.php';
require_once 'Mailchimp/ReportsLocation.php';
require_once 'Mailchimp/ReportsSentTo.php';
require_once 'Mailchimp/ReportsSubReports.php';
require_once 'Mailchimp/ReportsUnsubscribes.php';
require_once 'Mailchimp/TemplateFolders.php';
require_once 'Mailchimp/Templates.php';
require_once 'Mailchimp/TemplatesDefaultContent.php';

class Mailchimp
{
    protected $_apiKey = '';
    protected $_ch = null;
    protected $_root    = 'https://api.mailchimp.com/3.0';
    /**
     * @var bool whether the key in use ends with a usable data centre
     */
    protected $_validKey = true;
    protected $_debug   = false;
    protected $helper = null;
    protected $storeURL = null;

    /**
     * @var Mailchimp_Telemetry
     */
    protected $_telemetry = null;

    /**
     * @var Mailchimp_ServiceStatus
     */
    protected $_serviceStatus = null;

    /**
     * @var string|null installation id of the key in use
     */
    protected $_installId = null;

    /**
     * @var array install_id => dc, every key set in this process (capped)
     */
    protected $_installs = array();

    /**
     * @var string|null the area the host named in setSurface(), null if it did not
     */
    protected $_area = null;


    public $root;
    public $authorizedApps;
    public $automation;
    public $batchOperation;
    public $campaignFolders;
    public $campaigns;
    public $conversations;
    public $ecommerce;
    public $fileManagerFiles;
    public $fileManagerFolders;
    public $lists;
    public $reports;
    public $templateFolders;
    public $templates;

    const POST      = 'POST';
    const GET       = 'GET';
    const PATCH     = 'PATCH';
    const DELETE    = 'DELETE';
    const PUT       = 'PUT';

    const SUBSCRIBED = 'subscribed';
    const UNSUBSCRIBED = 'unsubscribed';


    /**
     * Mailchimp constructor.
     *
     * Takes no arguments: the key arrives through setApiKey(), and the helper,
     * store URL and user agent through their own setters.
     */
    public function __construct()
    {
        $this->_ch = curl_init();

        $this->_telemetry = new Mailchimp_Telemetry();
        $this->_serviceStatus = new Mailchimp_ServiceStatus();
        $this->_telemetry->setServiceStatus($this->_serviceStatus);
        $this->_telemetry->setUserAgent('Ebizmart-MailChimp-PHP/3.0.0');
        curl_setopt($this->_ch, CURLOPT_USERAGENT, 'Ebizmart-MailChimp-PHP/3.0.0');
        curl_setopt($this->_ch, CURLOPT_HEADER, false);
        curl_setopt($this->_ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($this->_ch, CURLOPT_CONNECTTIMEOUT, 10);
        curl_setopt($this->_ch, CURLOPT_TIMEOUT, 10);

        $this->root                                         = new Mailchimp_Root($this);
        $this->authorizedApps                               = new Mailchimp_AuthorizedApps($this);
        $this->automation                                   = new Mailchimp_Automation($this);
        $this->automation->emails                           = new Mailchimp_AutomationEmails($this);
        $this->automation->emails->queue                    = new Mailchimp_AutomationEmailsQueue($this);
        $this->automation->removedSubscribers               = new Mailchimp_AutomationRemovedSubscribers($this);
        $this->batchOperation                               = new Mailchimp_BatchOperations($this);
        $this->campaignFolders                              = new Mailchimp_CampaignFolders($this);
        $this->campaigns                                    = new Mailchimp_Campaigns($this);
        $this->campaigns->content                           = new Mailchimp_CampaignsContent($this);
        $this->campaigns->feedback                          = new Mailchimp_CampaignsFeedback($this);
        $this->campaigns->sendChecklist                     = new Mailchimp_CampaignsSendChecklist($this);
        $this->conversations                                = new Mailchimp_Conversations($this);
        $this->conversations->messages                      = new Mailchimp_ConversationsMessages($this);
        $this->ecommerce                                    = new Mailchimp_Ecommerce($this);
        $this->ecommerce->stores                            = new Mailchimp_EcommerceStores($this);
        $this->ecommerce->carts                             = new Mailchimp_EcommerceCarts($this);
        $this->ecommerce->customers                         = new Mailchimp_EcommerceCustomers($this);
        $this->ecommerce->orders                            = new Mailchimp_EcommerceOrders($this);
        $this->ecommerce->orders->lines                     = new Mailchimp_EcommerceOrdersLines($this);
        $this->ecommerce->products                          = new Mailchimp_EcommerceProducts($this);
        $this->ecommerce->products->variants                = new Mailchimp_EcommerceProductsVariants($this);
        $this->ecommerce->promoRules                        = new Mailchimp_EcommercePromoRules($this);
        $this->ecommerce->promoCodes                        = new Mailchimp_EcommercePromoCodes($this);
        $this->fileManagerFiles                             = new Mailchimp_FileManagerFiles($this);
        $this->fileManagerFolders                           = new Mailchimp_FileManagerFolders($this);
        $this->lists                                        = new Mailchimp_Lists($this);
        $this->lists->abuseReports                          = new Mailchimp_ListsAbuseReports($this);
        $this->lists->activity                              = new Mailchimp_ListsActivity($this);
        $this->lists->clients                               = new Mailchimp_ListsClients($this);
        $this->lists->growthHistory                         = new Mailchimp_ListsGrowthHistory($this);
        $this->lists->interestCategory                      = new Mailchimp_ListsInterestCategory($this);
        $this->lists->interestCategory->interests           = new Mailchimp_ListsInterestCategoryInterests($this);
        $this->lists->members                               = new Mailchimp_ListsMembers($this);
        $this->lists->members->memberActivity               = new Mailchimp_ListsMembersActivity($this);
        $this->lists->members->memberGoal                   = new Mailchimp_ListsMembersGoals($this);
        $this->lists->members->memberNotes                  = new Mailchimp_ListsMembersNotes($this);
        $this->lists->members->memberEvent                  = new Mailchimp_ListsMemberEvent($this);
        $this->lists->mergeFields                           = new Mailchimp_ListsMergeFields($this);
        $this->lists->segments                              = new Mailchimp_ListsSegments($this);
        $this->lists->segments->segmentMembers              = new Mailchimp_ListsSegmentsMembers($this);
        $this->lists->webhooks                              = new Mailchimp_ListsWebhooks($this);
        $this->reports                                      = new Mailchimp_Reports($this);
        $this->reports->campaignAdvice                      = new Mailchimp_ReportsCampaignAdvice($this);
        $this->reports->clickReports                        = new Mailchimp_ReportsClickReports($this);
        $this->reports->clickReports->clickReportMembers    = new Mailchimp_ReportsClickReportsMembers($this);
        $this->reports->domainPerformance                   = new Mailchimp_ReportsDomainPerformance($this);
        $this->reports->eapURLReport                        = new Mailchimp_ReportsEapURLReport($this);
        $this->reports->emailActivity                       = new Mailchimp_ReportsEmailActivity($this);
        $this->reports->location                            = new Mailchimp_ReportsLocation($this);
        $this->reports->sentTo                              = new Mailchimp_ReportsSentTo($this);
        $this->reports->subReports                          = new Mailchimp_ReportsSubReports($this);
        $this->reports->unsubscribes                        = new Mailchimp_ReportsUnsubscribes($this);
        $this->templateFolders                              = new Mailchimp_TemplateFolders($this);
        $this->templates                                    = new Mailchimp_Templates($this);
        $this->templates->defaultContent                    = new Mailchimp_TemplatesDefaultContent($this);
    }
    public function setApiKey($apiKey)
    {
        $this->_root    = 'https://api.mailchimp.com/3.0';
        if (!$this->_ch) {
            $this->_ch = curl_init();
        }
        $this->_apiKey   = (string)$apiKey;
        $dc             = 'us1';
        if (strstr($this->_apiKey, "-")){
            list(, $dc) = explode("-", $this->_apiKey, 2);
            if (!$dc) {
                $dc = "us1";
            }
        }
        // The suffix becomes the API host, so only a data centre may get there.
        // Remembered here and raised in call(): hosts set the key outside any
        // try, while every call() already expects a Mailchimp_Error.
        $validDc = Mailchimp_Telemetry::validDc($dc);
        $this->_validKey = $validDc !== null;
        $dc = $this->_validKey ? $validDc : 'us1';
        // The host needs a data centre to point at; the reports do not. A key
        // that was refused reports none, as it did before it was refused.
        $reportDc = $this->_validKey ? $validDc : null;
        $this->_root = str_replace('https://api', 'https://' . $dc . '.api', $this->_root);
        $this->_root = rtrim($this->_root, '/') . '/';
        curl_setopt($this->_ch, CURLOPT_USERPWD, "noname:" . $this->_apiKey);
        $this->_telemetry->switchKey($this->_apiKey, $reportDc);

        $this->_installId = null;
        if ($this->_apiKey !== '') {
            $this->_installId = Mailchimp_Telemetry::installId($this->_apiKey);
            if (isset($this->_installs[$this->_installId])
                || count($this->_installs) < Mailchimp_ServiceStatus::MAX_CHECKS
            ) {
                $this->_installs[$this->_installId] = $reportDc;
            }
        }
    }

    /**
     * The service status the QoS service returned for the key in use, or null
     * when there is none.
     *
     * Also returned while it only warns (`blocks_from` still ahead), so the
     * host can show the date; `blocking` says whether calls are paused yet.
     * Mailchimp_ServiceStatus::report() turns it into the svc_* fields.
     *
     * @return array|null code, reason, ref, iat, exp, blocks_from, blocking, since
     */
    public function getServiceStatus()
    {
        if (!$this->_installId) {
            return null;
        }

        return $this->_serviceStatus->get($this->_installId);
    }

    /**
     * Hand this library a control the host received from the QoS service, for
     * the key in use. It is verified here, never by the host.
     *
     * @param  mixed $control array claim, sig, kid
     * @return bool whether it was applied
     */
    public function applyControl($control)
    {
        if (!$this->_installId) {
            return false;
        }

        return $this->_serviceStatus->apply($control, $this->_installId);
    }

    /**
     * @return string
     */
    public function getAdminUrl()
    {
        $url = str_replace('.api', '.admin', $this->_root);
        $url = rtrim(str_replace('/3.0', '', $url), '/') . '/';

        return $url;
    }
    public function setHelper($helper)
    {
        $this->helper = $helper;
        $this->_telemetry->setHelper($helper);
    }
    public function setStoreURL($storeURL)
    {
        $this->storeURL = $storeURL;
        $this->_telemetry->setStoreUrl($storeURL);
    }

    /**
     * The Mailchimp store this store view syncs into.
     *
     * Passed through to the telemetry, which cannot observe it: the ecommerce
     * sync posts its per-store work to `batches` with the store id in the body,
     * and the telemetry only ever looks at the path.
     *
     * @param  string $mailchimpStoreId
     * @return void
     */
    public function setMailchimpStoreId($mailchimpStoreId)
    {
        $this->_telemetry->setMailchimpStoreId($mailchimpStoreId);
    }

    /**
     * The surface the host is serving while it talks to us.
     *
     * Passed through, like the Mailchimp store id and for the same reason: the
     * telemetry cannot observe it. Nothing on the wire between this library
     * and Mailchimp says whether the process behind a call is a storefront
     * render, an admin click or a cron, and PHP_SAPI cannot be made to say it
     * either -- Magento's own cron entry point refuses to run under the CLI
     * SAPI, so an installation running cron over HTTP reports as web today.
     *
     * @param  string $area
     * @param  string $action
     * @return void
     */
    public function setSurface($area, $action)
    {
        $this->_area = is_string($area) ? $area : null;
        $this->_telemetry->setSurface($area, $action);
    }

    /**
     * Whether this request is a storefront one, the only kind that skips a
     * key Mailchimp has just rejected.
     *
     * Never the CLI, where cron runs. With an area from setSurface(), anything
     * but the admin and cron. Without one (modules that predate it), anything
     * that does not carry Magento's admin session cookie, which is named
     * `admin` and is only sent to the admin's path.
     *
     * @return bool
     */
    protected function onStorefront()
    {
        if (PHP_SAPI === 'cli') {
            return false;
        }
        if ($this->_area !== null && $this->_area !== '') {
            return !in_array($this->_area, array('adminhtml', 'crontab'), true);
        }

        return !isset($_COOKIE['admin']);
    }

    public function setUserAgent($userAgent)
    {
        if (!$this->_ch) {
            $this->_ch = curl_init();
        }
        curl_setopt($this->_ch, CURLOPT_USERAGENT, $userAgent);
        $this->_telemetry->setUserAgent($userAgent);
    }
    public function setTimeOut($timeout)
    {
        curl_setopt($this->_ch, CURLOPT_TIMEOUT, $timeout);
    }
    /**
     * The JSON body for a request, or false when it cannot be built.
     *
     * Where PHP can (7.2 on), bytes that are not valid UTF-8 become U+FFFD
     * instead of failing the whole body.
     *
     * @param  mixed $params
     * @return string|false
     */
    public static function encodeBody($params)
    {
        if (defined('JSON_INVALID_UTF8_SUBSTITUTE')) {
            $json = json_encode($params, JSON_INVALID_UTF8_SUBSTITUTE);
        } else {
            $json = json_encode($params);
        }

        return is_string($json) ? $json : false;
    }

    public function call($url,$params,$method=Mailchimp::GET)
    {
        if (!$this->_validKey) {
            throw new Mailchimp_Error(
                $this->_root . $url,
                $method,
                '',
                'API Key Invalid',
                'The API key must end with a data center, for example -us1. Nothing was sent.',
                null,
                null,
                $this->helper,
                $this->storeURL
            );
        }

        // Before anything is built: a paused installation sends nothing.
        if ($this->_installId) {
            $this->_serviceStatus->assertOpen($this->_installId, $this->_root . $url, $method);
        }

        // Mailchimp rejected this key a few minutes ago: the storefront doesn't
        // ask again until the window ends or a call with it succeeds. Nothing
        // is recorded, so the report doesn't count a call that never happened,
        // and no helper, so the host doesn't store one notice per skipped call.
        if ($this->_installId && $this->onStorefront()
            && $this->_serviceStatus->rejectedRecently($this->_installId)
        ) {
            throw new Mailchimp_Error(
                $this->_root . $url,
                $method,
                '',
                'API Key Invalid',
                'Mailchimp rejected this API key less than 10 minutes ago. Nothing was sent.',
                null,
                null,
                null,
                null,
                401
            );
        }

        // Captured here, before the query string is appended below, so what is
        // recorded is the resource addressed and never the arguments.
        $telemetryPath = $url;

        $hasParams = true;
        if(is_array($params)&&count($params)==0||$params == null)
        {
            $hasParams = false;
        }
        if($hasParams&&$method!=Mailchimp::GET)
        {
            $params = self::encodeBody($params);
            if ($params === false) {
                // json_encode() returns false for a value that is not valid
                // UTF-8, and curl would send that as an empty body.
                throw new Mailchimp_Error(
                    $this->_root . $url,
                    $method,
                    '',
                    'Invalid Request Body',
                    'A value could not be encoded as JSON. Nothing was sent.',
                    null,
                    null,
                    $this->helper,
                    $this->storeURL
                );
            }
        }

        $ch = $this->_ch;
        if($hasParams&&$method!=Mailchimp::GET)
        {
            curl_setopt($ch, CURLOPT_POSTFIELDS, $params);
        }
        else {
            curl_setopt($ch, CURLOPT_POSTFIELDS, null);
            if ($hasParams) {
                $_params = http_build_query($params);
                $url .= '?' . $_params;
            }
        }
        curl_setopt($ch, CURLOPT_URL, $this->_root . $url);
        curl_setopt($ch, CURLOPT_HTTPHEADER, array('Content-Type: application/json'));
        curl_setopt($ch, CURLOPT_VERBOSE, $this->_debug);
        curl_setopt($ch, CURLOPT_CUSTOMREQUEST,$method);
        curl_setopt($ch, CURLOPT_HTTP_VERSION, CURL_HTTP_VERSION_1_1);
        // Mailchimp can compress an error answer even when nothing asked for it
        // (seen on a 400 for a list member), and curl only decodes when this is
        // set. Without it that body can't be read, and the error loses its title
        // and detail. '' lets curl offer and decode every encoding it supports.
        curl_setopt($ch, CURLOPT_ENCODING, '');


        $response_body = curl_exec($ch);

        $info = curl_getinfo($ch);
        // Recorded before the failure paths below raise: a tally that only
        // counts what succeeded describes the opposite of what it is for.
        $this->_telemetry->record($telemetryPath, $info, curl_errno($ch));

        if ($this->_installId) {
            $answered = isset($info['http_code']) ? (int)$info['http_code'] : 0;
            if ($answered === 401) {
                // Cron keeps calling as before: its reports are sampled, so a
                // retry from there would often go unreported.
                if ($this->onStorefront()) {
                    $this->_serviceStatus->rememberRejected($this->_installId);
                }
            } elseif ($answered >= 200 && $answered < 400) {
                // From anywhere, the admin included: a merchant who fixes the
                // key on Mailchimp's side only has to open the admin.
                $this->_serviceStatus->forgetRejected($this->_installId);
            }
        }

        if(curl_error($ch)) {
            throw new Mailchimp_HttpError($this->_root . $url, $method, $params, '', curl_error($ch),null,null, $this->helper,  $this->storeURL);
        }
        $result = json_decode($response_body, true);

        if(floor($info['http_code'] / 100) >= 4) {
            $status = (int)$info['http_code'];
            // When the answer is not Mailchimp's JSON (an HTML page from a
            // proxy, or no body at all), the status is all there is to say.
            // The body itself is never quoted.
            $fallback = 'HTTP ' . $status;
            if(is_array($result)) {
                $detail = array_key_exists('detail', $result) ? $result['detail'] : '';
                $errors = array_key_exists('errors', $result) ? $result['errors'] : null;
                $title = isset($result['title']) && $result['title'] !== '' ? $result['title'] : $fallback;
                $instance = array_key_exists('instance', $result) ? $result['instance'] : null;
                $this->_telemetry->noteErrorTitle($title);
                throw new Mailchimp_Error($this->_root . $url, $method, $params, $title, $detail, $errors, $instance, $this->helper,  $this->storeURL, $status);
            } else {
                $this->_telemetry->noteErrorTitle($fallback);
                throw new Mailchimp_Error($this->_root . $url, $method, $params, $fallback, '', null, null, $this->helper,  $this->storeURL, $status);
            }
        }
        if (Mailchimp_Telemetry::family($telemetryPath) === 'root') {
            $this->_telemetry->observeRoot($result);
        }

        // Same shape, one family over: a single-audience response carries its
        // own counts, and observeList() ignores anything that is not one --
        // the collection endpoint answers with `lists` and no `stats`.
        if (Mailchimp_Telemetry::family($telemetryPath) === 'lists') {
            $this->_telemetry->observeList($telemetryPath, $result);
            $this->_telemetry->observeListCollection($telemetryPath, $result);
        }

        if ($this->helper) {
            $curlinfo = [];
            if (array_key_exists('total_time', $info)) {
                $total_time = $info['total_time'];
            } else {
                $total_time = 0;
            }
            if ($this->storeURL) {
                $curlinfo['storeURL'] = $this->storeURL;
            }
            if (method_exists($this->helper, 'getGmtDate')) {
                $curlinfo['time'] = $this->helper->getGmtDate();
            }
            $curlinfo['info']['total_time'] = $total_time;
            $curlinfo['info']['url'] = $this->_root . $url;
            $curlinfo['info']['method'] = $method;
            $curlinfo['info']['params'] = $params;
            $curlinfo['info']['response'] = $result;
            // Same guard and the same reason as the one in
            // Mailchimp_Error::getFriendlyMessage(), one lane over: this is
            // the call that succeeded rather than the one that failed, and a
            // module that predates `saveNotification()` fatals on both. Which
            // means, without this, the pairing takes down every API call an
            // installation makes, not merely its reporting.
            if (method_exists($this->helper, 'saveNotification')) {
                $this->helper->saveNotification($curlinfo);
            }
        }

        return $result;
    }

    /**
     * Report on the way out.
     *
     * Wrapped because a destructor that raises during shutdown produces an
     * error the merchant sees, about a feature that is only meant to observe.
     */
    public function __destruct()
    {
        try {
            if ($this->_telemetry) {
                $this->_telemetry->flush();
            }
        } catch (Exception $e) {
            // Diagnostics must never be the reason a request fails.
        } catch (Throwable $t) {
            // An error is not an Exception. Letting one escape a destructor
            // during shutdown is fatal, which is the one outcome this whole
            // path exists to avoid.
        }

        // After the report, whose reply may already have carried the answer.
        // Rate-limited inside: at most once an hour per key.
        try {
            if ($this->_serviceStatus && $this->_telemetry) {
                $cli = (PHP_SAPI === 'cli');
                foreach ($this->_installs as $installId => $dc) {
                    $identity = $this->_telemetry->identity($installId);
                    $identity['install_id'] = $installId;
                    $identity['dc'] = $dc;
                    $this->_serviceStatus->check($identity, $cli);
                }
            }
        } catch (Exception $e) {
            // Same rule as above.
        } catch (Throwable $t) {
            // Same rule as above.
        }
    }
}
