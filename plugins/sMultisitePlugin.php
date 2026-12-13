<?php
/**
 * Seiger Multisite Tools plugin for Evolution CMS.
 *
 * Provides multisite runtime configuration and Manager UX improvements:
 * - Switches Evolution config (site_key/start pages) by the current domain.
 * - Namespaces page cache keys per site_key.
 * - Rebuilds cached multi-domain tree on cache refresh.
 * - Adjusts Manager document URLs to point to the owning domain.
 * - Enhances Manager tree with extra domain roots and special node icons.
 *
 * Also provides optional cross-domain Manager SSO (single sign-on):
 * - After Manager login: propagates the session SID to other domains.
 * - After Manager logout: clears the session SID on other domains.
 * - Uses short-lived signed tokens (HS256) and a per-run "plan" (steps).
 * - Executes in the same tab via location.replace() to avoid popup blockers.
 * - Service endpoints are handled by src/Http/routes.php and SsoController.
 */

use EvolutionCMS\Facades\UrlProcessor;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Schema;
use Seiger\sCommerce\Facades\sCommerce;
use Seiger\sMultisite\Facades\sMultisite;

if (!function_exists('ms_multisite_table_ready')) {
    /**
     * Check whether the package table is available before querying it.
     *
     * During CLI package installation the plugin can be booted before its
     * migrations have created the table. SQLite fails immediately in that
     * state, so runtime listeners must stay in default-mode until migrations
     * finish.
     * Positive checks use a database-scoped shared cache invalidated by
     * migrations and cache flush. Missing tables are never cached, so
     * installation can create the table and retry in the same PHP process.
     *
     * @return bool
     */
    function ms_multisite_table_ready(): bool {
        try {
            return \Seiger\sMultisite\Support\ActiveDomainCache::tableReady();
        } catch (\Throwable) {
            return false;
        }
    }
}

// Load SSO functions if needed
if (!function_exists('ms_sso_load_functions')) {
    /**
     * Load SSO helper functions once.
     *
     * The helpers are expected at: ../functions/sso.php
     * - ms_sso_token_make()
     * - ms_sso_token_parse()
     * - ms_run_put(), ms_run_get(), ms_run_touch(), ms_run_del()
     *
     * @return void
     */
    function ms_sso_load_functions(): void {
        static $loaded = false;
        if (!$loaded) {
            $ssoFile = __DIR__ . '/../functions/sso.php';
            if (file_exists($ssoFile)) {
                require_once $ssoFile;
                $loaded = true;
            }
        }
    }
}

if (!function_exists('ms_sso_resolve_start_url')) {
    /**
     * Resolve and consume pending SSO run (login/logout), returning the first redirect URL.
     *
     * @return string
     */
    function ms_sso_resolve_start_url(): string {
        static $dispatchedInRequest = false;
        if ($dispatchedInRequest) {
            return '';
        }

        ms_sso_load_functions();

        if (session_status() !== PHP_SESSION_ACTIVE) {
            @session_start();
        }

        $loginRun = $_SESSION['ms_run_login'] ?? null;
        $logoutRun = $_COOKIE['ms_run_logout'] ?? null;
        if (!$loginRun && !$logoutRun) {
            return '';
        }

        // Parallel manager requests can race and dispatch the same run twice.
        if ($loginRun && !ms_run_claim_start((string)$loginRun, 30)) {
            unset($_SESSION['ms_run_login']);
            $loginRun = null;
        }
        if ($logoutRun && !ms_run_claim_start((string)$logoutRun, 30)) {
            setcookie('ms_run_logout', '', time() - 3600, '/');
            unset($_COOKIE['ms_run_logout']);
            $logoutRun = null;
        }
        if (!$loginRun && !$logoutRun) {
            return '';
        }

        // Login has priority. If both exist, drop stale logout run.
        if ($loginRun && $logoutRun) {
            ms_run_del((string)$logoutRun);
            setcookie('ms_run_logout', '', time() - 3600, '/');
            unset($_COOKIE['ms_run_logout']);
            $logoutRun = null;
        }

        $suffix = (string)evo()->getConfig('friendly_url_suffix', '');
        $isHttps = (!empty($_SERVER['HTTPS']) && strtolower($_SERVER['HTTPS']) === 'on')
            || (($_SERVER['SERVER_PORT'] ?? 0) == 443)
            || (isset($_SERVER['HTTP_X_FORWARDED_PROTO']) && $_SERVER['HTTP_X_FORWARDED_PROTO'] === 'https');
        $scheme = $isHttps ? 'https' : 'http';
        $finalReturn = $scheme . '://' . ($_SERVER['HTTP_HOST'] ?? '') . ($_SERVER['REQUEST_URI'] ?? '/manager/?a=2');

        $startLoginUrl = '';
        if ($loginRun) {
            $run = ms_run_get((string)$loginRun);
            if (is_array($run) && !empty($run['home']) && !empty($run['steps'][0])) {
                $first = $run['steps'][0];
                $return = $scheme . '://' . $run['home'] . '/_ms-run' . $suffix . '?run=' . $loginRun . '&i=1&ret=' . rawurlencode($finalReturn);
                $startLoginUrl = $scheme . '://' . $first['host'] . '/_ms-sso' . $suffix . '?c=' . rawurlencode($first['code']) . '&return=' . rawurlencode($return);
            } else {
                error_log('[sMultisite SSO] START login run missing/invalid runId=' . (string)$loginRun);
            }
        }

        $startLogoutUrl = '';
        if ($logoutRun) {
            $run = ms_run_get((string)$logoutRun);
            if (is_array($run) && !empty($run['home']) && !empty($run['steps'][0])) {
                $first = $run['steps'][0];
                $return = $scheme . '://' . $run['home'] . '/_ms-run-logout' . $suffix . '?run=' . $logoutRun . '&i=1&ret=' . rawurlencode($finalReturn);
                $startLogoutUrl = $scheme . '://' . $first['host'] . '/_ms-sso-logout' . $suffix . '?c=' . rawurlencode($first['code']) . '&return=' . rawurlencode($return);
            } else {
                error_log('[sMultisite SSO] START logout run missing/invalid runId=' . (string)$logoutRun);
            }
        }

        unset($_SESSION['ms_run_login']);
        if ($logoutRun) {
            setcookie('ms_run_logout', '', time() - 3600, '/');
        }

        $start = $startLoginUrl ?: $startLogoutUrl;
        if ($start !== '') {
            $dispatchedInRequest = true;
            error_log('[sMultisite SSO] START redirect=' . $start);
        }

        return $start;
    }
}

if (!function_exists('ms_sso_current_session_id')) {
    /**
     * Resolve current canonical session ID used by middleware.
     *
     * Prefer Laravel session ID; fallback to native PHP session ID.
     *
     * @return string
     */
    function ms_sso_current_session_id(): string {
        try {
            if (function_exists('app')) {
                $sessionManager = app('session');
                $store = (is_object($sessionManager) && method_exists($sessionManager, 'driver'))
                    ? $sessionManager->driver()
                    : $sessionManager;
                if (is_object($store) && method_exists($store, 'getId')) {
                    $sid = (string)$store->getId();
                    if ($sid !== '') {
                        return $sid;
                    }
                }
            }
        } catch (\Throwable) {
        }

        $sid = (string)session_id();
        return $sid;
    }
}

/**
 * OnLoadSettings
 *
 * Switches Evolution configuration by domain:
 * - site_key, site_root, site_name
 * - site_start, error_page, unauthorized_page
 * - site_color
 *
 * Also hydrates UrlProcessor::documentListing from cache for the selected site_key.
 *
 * @param array $params Event payload (may include ['config']['setHost'] override)
 *
 * @return void
 */
Event::listen('evolution.OnLoadSettings', function($params) {
    $host = $_SERVER['HTTP_HOST'] ?? null;
    if (isset($params['config']['setHost']) && trim($params['config']['setHost']) !== '') {
        $host = trim($params['config']['setHost']);
    }
    evo()->setConfig('site_key', 'default');
    evo()->setConfig('site_root', 0);
    evo()->setConfig('site_color', '#60a5fa');
    if (!ms_multisite_table_ready()) {
        return;
    }
    $domain = \Seiger\sMultisite\Support\ActiveDomainCache::find($host);
    if ($domain) {
        evo()->setConfig('site_key', $domain->key);
        evo()->setConfig('site_name', $domain->site_name);
        evo()->setConfig('site_start', $domain->site_start);
        evo()->setConfig('error_page', $domain->error_page);
        evo()->setConfig('unauthorized_page', $domain->unauthorized_page);
        evo()->setConfig('site_root', (int)$domain->resource);
        evo()->setConfig('site_color', $domain->site_color);
    }
    $aliasListing = Cache::get('sMultisite-' . evo()->getConfig('site_key', 'default') . '-resources') ?? [];
    if (is_array($aliasListing)) {
        UrlProcessor::getFacadeRoot()->documentListing = $aliasListing;
    }
});

/**
 * OnWebPageInit
 *
 * Enforces resource access per domain on the front-end:
 * - Compares evo()->documentIdentifier against cached allowed resource IDs for the current site_key.
 * - Whitelists SSO service endpoints to avoid accidental 404 / access blocks.
 * - Leaves API entrypoints without an HTTP request binding outside page access checks.
 *
 * @return void
 */
Event::listen('evolution.OnWebPageInit', function () {
    if (!app()->bound('request')) {
        return;
    }

    $uri = strtok($_SERVER['REQUEST_URI'] ?? '/', '?');
    $suffix = (string) evo()->getConfig('friendly_url_suffix', '');
    $path = $uri;
    if ($suffix && str_ends_with($path, $suffix)) $path = substr($path, 0, -strlen($suffix));
    if (in_array($path, ['/_ms-run', '/_ms-run-logout', '/_ms-sso', '/_ms-sso-logout'], true)) return;

    $domainIds = Cache::get('sMultisite-' . evo()->getConfig('site_key', 'default') . '-resources') ?? [];
    if (!in_array(evo()->documentIdentifier, $domainIds)) {
        evo()->sendErrorPage();
    }
});

/**
 * OnMakeDocUrl
 *
 * For Manager links, prefixes document URLs with the domain that owns the resource root.
 * This allows correct cross-domain navigation from Manager UI.
 *
 * @param array $params Event payload:
 *                     - int    $params['id']  Document ID
 *                     - string $params['url'] Generated (relative) URL
 *
 * @return string|null Prefixed URL for Manager context, otherwise null to keep default behavior
 */
Event::listen('evolution.OnMakeDocUrl', function($params) {
    if (!ms_multisite_table_ready()) {
        return null;
    }
    if (evo()->isBackend()) {
        $roots = evo()->getParentIds($params['id']);
        if (count($roots)) {
            $root = array_pop($roots);

            $domainUrl = Cache::rememberForever('sMultisite-' . $root . '-url', function () use ($root) {
                $url = '';
                $domain = \Seiger\sMultisite\Models\sMultisite::whereResource($root)->first();
                if ($domain) {
                    $url = evo()->getConfig('server_protocol', 'https') . '://' . $domain->domain;
                }
                return $url;
            });

            return $domainUrl . $params['url'];
        }
    }
});

/**
 * OnMakePageCacheKey
 *
 * Namespaces page cache keys by site_key to prevent collisions across domains.
 *
 * @param array $params Event payload:
 *                     - string $params['hash'] Base cache key hash
 *
 * @return string
 */
Event::listen('evolution.OnMakePageCacheKey', function($params) {
    return evo()->getConfig('site_key', 'default') . '_' . $params['hash'];
});

/**
 * OnCacheUpdate
 *
 * Rebuilds the cached multi-domain tree/listings.
 *
 * @param array $params Event payload (unused)
 *
 * @return void
 */
Event::listen('evolution.OnCacheUpdate', function($params) {
    if (!ms_multisite_table_ready()) {
        return;
    }
    sMultisite::domainsTree();
});

/**
 * OnDocFormPrerender
 *
 * Ensures the System Settings panel loads values for the domain the document belongs to.
 * It resolves a host for the given document ID and triggers OnLoadSettings with setHost override.
 *
 * @param array $params Event payload:
 *                     - int|string $params['id'] Document ID being edited
 *
 * @return void
 */
Event::listen('evolution.OnDocFormPrerender', function($params) {
    $config = array_merge(evo()->config, ['setHost' => parse_url(url($params['id']), PHP_URL_HOST)]);
    evo()->invokeEvent('OnLoadSettings', ['config' => &$config]);
});

/**
 * OnManagerMenuPrerender
 *
 * Adds “sMultisite” entry to Tools for users with 'settings' permission.
 *
 * @param array $params Event payload:
 *                     - array $params['menu'] Current Manager menu structure
 *
 * @return string|null Serialized updated menu, or null to keep default behavior
 */
Event::listen('evolution.OnManagerMenuPrerender', function($params) {
    if (evo()->hasPermission('settings')) {
        $iconHtml = '<i class="' . __('sMultisite::global.icon') . '"></i>';
        if (function_exists('svg')) {
            // The 3.6 manager ships no Font Awesome: a Tabler icon, in the menu colour.
            $iconHtml = svg('tabler-world-www', '', [
                'aria-hidden' => 'true',
                'focusable' => 'false',
                'style' => 'flex:0 0 auto;display:inline-block;',
            ])->toHtml();
        }

        $menu['smultisite'] = [
            'smultisite',
            'tools',
            $iconHtml . __('sMultisite::global.title'),
            sMultisite::route('sMultisite.configure'),
            __('sMultisite::global.title'),
            "",
            "",
            "main",
            0,
            8,
        ];

        return serialize(array_merge($params['menu'], $menu));
    }
});

/**
 * OnManagerLogin
 *
 * After successful Manager login, builds a "run plan" to authenticate on other domains.
 * Stores runId in PHP session; the plan is executed from the first authenticated
 * Manager page event after login.
 *
 * Notes:
 * - Propagates both Laravel and native PHP session identifiers.
 * - Includes the Manager user ID so the receiver can create a local session.
 *
 * @return void
 */
Event::listen('evolution.OnManagerLogin', function () {
    if (!ms_multisite_table_ready()) {
        return;
    }
    ms_sso_load_functions();

    if (session_status() !== PHP_SESSION_ACTIVE) @session_start();
    if (session_status() !== PHP_SESSION_ACTIVE) return;

    $sid = ms_sso_current_session_id(); // Laravel session id (canonical for EVO_SESSION=true)
    $nativeSid = (string)session_id(); // Native PHP session id (legacy fallback)
    if ($sid === '' && $nativeSid === '') return;
    $uid = (int)($_SESSION['mgrInternalKey'] ?? 0);
    $home = strtolower(parse_url((($_SERVER['HTTPS']??'')==='on'?'https':'http').'://'.($_SERVER['HTTP_HOST']??''), PHP_URL_HOST));

    // Normalize host strings.
    $canon = function($h){
        $h = trim($h);
        $h = preg_replace('~^https?://~i','',$h);
        $h = rtrim($h, '/');
        return strtolower($h);
    };

    $targets = \Seiger\sMultisite\Models\sMultisite::query()
        ->whereActive(1)
        ->pluck('domain')
        ->filter()
        ->map($canon)
        ->unique()
        ->reject(fn($h)=>$h === $canon($home) || $h === '')
        ->values()
        ->all();

    error_log('[sMultisite SSO] LOGIN targets=' . json_encode($targets, JSON_UNESCAPED_SLASHES));

    if (!$targets) return;

    $steps = [];
    foreach ($targets as $host) {
        $token = ms_sso_token_make([
            'mode' => 'login',
            'sid' => $sid,
            'sid_native' => $nativeSid,
            'uid' => $uid,
            'host' => $host,
        ], 180);
        $steps[] = ['host' => $host, 'code' => $token];
    }

    $runId = rtrim(strtr(base64_encode(random_bytes(12)), '+/', '-_'), '=');
    ms_run_put($runId, ['home' => $canon($home), 'steps' => $steps], 300);

    error_log('[sMultisite SSO] LOGIN runId=' . $runId . ' steps_count=' . count($steps) . ' home=' . $canon($home) . ' uid=' . $uid);
    $_SESSION['ms_run_login'] = $runId;

    // Ensure stale logout run does not cancel fresh login propagation.
    if (!empty($_COOKIE['ms_run_logout'])) {
        ms_run_del((string)$_COOKIE['ms_run_logout']);
        setcookie('ms_run_logout', '', time() - 3600, '/');
        unset($_COOKIE['ms_run_logout']);
    }
});

/**
 * OnManagerLogout
 *
 * Builds a "run plan" to logout on other domains.
 * Stores runId in a cookie so the next Manager render event can start the run
 * after the local session has been destroyed.
 *
 * Notes:
 * - Tokens are short-lived and include mode/logout and host.
 * - Cookie is intentionally not HttpOnly to allow JS-less redirections.
 *
 * @return void
 */
Event::listen('evolution.OnManagerLogout', function () {
    if (!ms_multisite_table_ready()) {
        return;
    }
    ms_sso_load_functions();

    $canon = function($h) {
        $h = trim($h);
        $h = preg_replace('~^https?://~i', '', $h);
        $h = rtrim($h, '/');
        return strtolower($h);
    };
    $home = $canon(parse_url((($_SERVER['HTTPS'] ?? '') === 'on' ? 'https' : 'http') . '://' . ($_SERVER['HTTP_HOST'] ?? ''), PHP_URL_HOST));

    $targets = \Seiger\sMultisite\Models\sMultisite::query()
        ->whereActive(1)
        ->pluck('domain')->filter()->map($canon)->unique()
        ->reject(fn($h) => $h === $home || $h === '')->values()->all();

    error_log('[sMultisite SSO] LOGOUT targets=' . json_encode($targets, JSON_UNESCAPED_SLASHES));

    if (!$targets) return;

    $steps = [];
    foreach ($targets as $host) {
        $token = ms_sso_token_make(['mode' => 'logout', 'host' => $host], 180);
        $steps[] = ['host' => $host, 'code' => $token];
    }
    $runId = rtrim(strtr(base64_encode(random_bytes(12)), '+/', '-_'), '=');
    ms_run_put($runId, ['home' => $home, 'steps' => $steps], 300);

    error_log('[sMultisite SSO] LOGOUT runId=' . $runId . ' steps_count=' . count($steps) . ' home=' . $home);

    $secure = (!empty($_SERVER['HTTPS']) && strtolower($_SERVER['HTTPS'])==='on') || (($_SERVER['SERVER_PORT'] ?? 0) == 443)
        || (isset($_SERVER['HTTP_X_FORWARDED_PROTO']) && $_SERVER['HTTP_X_FORWARDED_PROTO'] === 'https');
    setcookie('ms_run_logout', $runId, [
        'expires' => time()+180, 'path' => '/', 'secure' => $secure, 'httponly' => false, 'samesite' => 'Lax',
    ]);
});

/**
 * OnManagerWelcomeHome
 *
 * Kept intentionally empty for compatibility with older Evolution installs.
 * SSO redirects are injected through OnManagerMainFrameHeaderHTMLBlock, because
 * some Manager events render returned/echoed HTML as an alert message.
 *
 * @return void
 */
Event::listen('evolution.OnManagerWelcomeHome', function () {
    return;
});

Event::listen('evolution.OnManagerMainFrameHeaderHTMLBlock', function () {
    $start = ms_sso_resolve_start_url();
    if (!$start) {
        return '';
    }

    $jsStart = json_encode($start, JSON_UNESCAPED_SLASHES);
    return "<script>if(!window.__msSsoStarted){window.__msSsoStarted=1;location.replace($jsStart);}</script>";
});

Event::listen('evolution.OnManagerLoginFormPrerender', function () {
    $start = ms_sso_resolve_start_url();
    if (!$start) {
        return '';
    }

    $jsStart = json_encode($start, JSON_UNESCAPED_SLASHES);
    return "<script>if(!window.__msSsoStarted){window.__msSsoStarted=1;location.replace($jsStart);}</script>";
});

/**
 * OnManagerPageInit
 *
 * Modern Evolution can return a Manager user to the last opened page instead
 * of the welcome page. Login SSO can be started here with a real HTTP redirect
 * before Manager renders; logout is handled by the login form event.
 */
Event::listen('evolution.OnManagerPageInit', function () {
    if (session_status() !== PHP_SESSION_ACTIVE) {
        @session_start();
    }

    if (empty($_SESSION['ms_run_login'])) {
        return;
    }

    $start = ms_sso_resolve_start_url();
    if ($start === '') {
        return;
    }

    header('Location: ' . $start, true, 303);
    exit;
});

/**
 * OnManagerTreePrerender
 *
 * Forces Manager tree context to the "default" domain settings.
 * This avoids Manager tree inconsistencies when switching documents/domains.
 *
 * @param array $params Event payload (unused)
 *
 * @return void
 */
Event::listen('evolution.OnManagerTreePrerender', function($params) {
    if (!ms_multisite_table_ready()) {
        return;
    }
    $domain = \Seiger\sMultisite\Models\sMultisite::where('key', 'default')->first();
    if ($domain) {
        evo()->setConfig('site_key', $domain->key);
        evo()->setConfig('site_name', $domain->site_name);
        evo()->setConfig('site_start', $domain->site_start);
        evo()->setConfig('error_page', $domain->error_page);
        evo()->setConfig('unauthorized_page', $domain->unauthorized_page);
        evo()->setConfig('site_root', (int)$domain->resource);
        evo()->setConfig('site_color', $domain->site_color);
    }
});

/**
 * OnManagerTreeRender
 *
 * Renders extra root nodes for each domain in the Resources tree (except default).
 * Each domain is rendered as a "rootNode" container with its own treeRoot placeholder.
 *
 * @param array $params Event payload (unused)
 *
 * @return string|null HTML markup for extra roots, or null to keep default behavior
 */
Event::listen('evolution.OnManagerTreeRender', function($params) {
    if (!ms_multisite_table_ready()) {
        return null;
    }
    $tree = '';
    $_style = ManagerTheme::getStyle();
    $domains = \Seiger\sMultisite\Models\sMultisite::where('hide_from_tree', 0)->whereNot('key', 'default')->get();
    if ($domains) {
        foreach ($domains as $domain) {
            $tree .= '<div id="node'.$domain->resource.'" class="rootNode" style="position:initial;">';
            $tree .= '<a class="node" onclick="modx.tree.treeAction(event, '.$domain->resource.')" data-id="'.$domain->resource.'" data-title-esc="'.$domain->site_name.'">';
            $tree .= '<span class="icon"><i class="'.$_style['icon_sitemap'].'"></i></span>';
            if ($domain->active) {
                $tree .= '<span class="title">';
            } else {
                $tree .= '<span class="title" style="color:#d0726b;">';
            }
            $tree .= $domain->site_name.'</span></a></div>';
            $tree .= '<div id="treeRoot'.$domain->resource.'" class="treeRoot"></div>';
        }
        return $tree;
    }
});

/**
 * OnManagerNodePrerender
 *
 * Sets special icons and disables move for domain key pages:
 * - home (site_start)
 * - error_page
 * - unauthorized_page
 *
 * Also optionally marks sCommerce catalog root categories if enabled (check_sCommerce).
 *
 * @param array $params Event payload:
 *                     - array $params['ph'] Placeholder array for a node (must be returned serialized)
 *
 * @return string|null Serialized placeholders, or null to keep default behavior
 */
Event::listen('evolution.OnManagerNodePrerender', function($params) {
    if (!ms_multisite_table_ready()) {
        return null;
    }
    $domains = \Seiger\sMultisite\Models\sMultisite::where('hide_from_tree', 0)->get();
    if ($domains) {
        $_style = ManagerTheme::getStyle();
        $startResources = $domains->pluck('site_start')->toArray();
        $errorResources = $domains->pluck('error_page')->toArray();
        $unauthorizedResources = $domains->pluck('unauthorized_page')->toArray();
        $rootCategoryResources = [];

        if (evo()->getConfig('check_sCommerce', false)) {
            foreach (sCommerce::config('basic', []) as $name => $id) {
                if (str_starts_with($name, 'catalog_root')) {
                    $rootCategoryResources[] = $id;
                }
            }
        }

        switch (true) {
            case in_array($params['ph']['id'], $startResources) :
                $params['ph']['icon'] = '<i class="' . $_style['icon_home'] . '"></i>';
                $params['ph']['icon_folder_open'] = "<i class='" . $_style['icon_home'] . "'></i>";
                $params['ph']['icon_folder_close'] = "<i class='" . $_style['icon_home'] . "'></i>";
                break;
            case in_array($params['ph']['id'], $errorResources) :
                $params['ph']['icon'] = '<i class="' . $_style['icon_info_triangle'] . '"></i>';
                $params['ph']['icon_folder_open'] = "<i class='" . $_style['icon_info_triangle'] . "'></i>";
                $params['ph']['icon_folder_close'] = "<i class='" . $_style['icon_info_triangle'] . "'></i>";
                break;
            case in_array($params['ph']['id'], $unauthorizedResources) :
                $params['ph']['icon'] = '<i class="' . $_style['unauthorized_page'] . '"></i>';
                $params['ph']['icon_folder_open'] = "<i class='" . $_style['unauthorized_page'] . "'></i>";
                $params['ph']['icon_folder_close'] = "<i class='" . $_style['unauthorized_page'] . "'></i>";
                break;
            case in_array($params['ph']['id'], $rootCategoryResources) :
                $params['ph']['icon'] = '<i class="fa fa-store"></i>';
                $params['ph']['icon_folder_open'] = "<i class='fa fa-store'></i>";
                $params['ph']['icon_folder_close'] = "<i class='fa fa-store'></i>";
                break;
        }
        return serialize($params['ph']);
    }
});

/**
 * OnManagerNodeRender
 *
 * Hides domain container root resources from the tree.
 * If the current node ID is one of sMultisite domain container resources, returns a blank string.
 *
 * @param array $params Event payload:
 *                     - int $params['id'] Node document ID
 *
 * @return string|null Blank string to hide, or null to keep default behavior
 */
Event::listen('evolution.OnManagerNodeRender', function($params) {
    if (!ms_multisite_table_ready()) {
        return null;
    }
    $domains = \Seiger\sMultisite\Models\sMultisite::all();
    if ($domains) {
        $multisiteResources = $domains->pluck('resource')->toArray();
        if (is_array($multisiteResources) && in_array($params['id'], $multisiteResources)) {
            return ' ';
        }
    }
});
