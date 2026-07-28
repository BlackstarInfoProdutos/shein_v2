<?php
/**
 * Funil Brasil 2026 - Proxy server-side para ZeroOnePay (PIX ONE-TIME).
 *
 * Mantem credenciais fora do JS, resolve CORS, devolve JSON em qualquer cenario.
 *
 * Rotas:
 *  - POST api_proxy.php?action=create_pix        -> POST /api/v1/transactions
 *  - GET  api_proxy.php?action=check_status&id=  -> GET  /api/v1/transactions/{uid}
 *  - GET  api_proxy.php?action=ping              -> Health check (nao chama ZeroOnePay)
 *  - GET  api_proxy.php?action=version           -> Build deployado
 *  - GET  api_proxy.php?action=debug_last        -> Ultimo payload enviado
 *  - POST api_proxy.php?action=webhook           -> Recebe postback ZeroOnePay (cacheia status)
 *  - GET  api_proxy.php?action=list_webhooks     -> GET  /api/v1/webhooks
 *  - POST api_proxy.php?action=register_webhook  -> POST /api/v1/webhooks (cadastra esta URL)
 *
 * Autenticacao ZeroOnePay: OAuth client credentials.
 *   POST /api/v1/authentication/token {client_id, client_secret} -> access_token (Bearer, ~3600s)
 * O token e cacheado em .private/cache/zeroone_token.json e renovado sozinho.
 * Credenciais vem de variaveis de ambiente (ponte em .private/zeroone_credentials.php).
 *
 * IMPORTANTE: a criacao de transacao na ZeroOnePay e ASSINCRONA (HTTP 202). O
 * QR Code PIX nao vem na resposta do POST — o proxy faz um poll curto em
 * GET /v1/transactions/{uid} ate o PIX aparecer.
 *
 * Aprovacao de pagamento chega via webhook cadastrado na conta (POST /v1/webhooks)
 * -> cacheada em .private/cache para o frontend pegar instantaneo.
 */

// =============================================================================
// BOOTSTRAP DEFENSIVO - sempre JSON, mesmo em fatal/warning
// =============================================================================
ob_start();

@ini_set('display_errors', '0');
@ini_set('display_startup_errors', '0');
@ini_set('html_errors', '0');
error_reporting(E_ALL);

if (!headers_sent()) {
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
    header('Pragma: no-cache');
}

send_cors_headers_early();

if (isset($_SERVER['REQUEST_METHOD']) && strtoupper($_SERVER['REQUEST_METHOD']) === 'OPTIONS') {
    http_response_code(204);
    @ob_end_clean();
    exit;
}

set_error_handler(function ($errno, $errstr, $errfile, $errline) {
    if (!(error_reporting() & $errno)) return false;
    throw new ErrorException($errstr, 0, $errno, $errfile, $errline);
});

set_exception_handler(function ($e) {
    error_log('[api_proxy] Exception: ' . $e->getMessage() . ' em ' . $e->getFile() . ':' . $e->getLine());
    if (!headers_sent()) {
        header('Content-Type: application/json; charset=utf-8');
        http_response_code(500);
    }
    @ob_end_clean();
    echo json_encode(array(
        'ok'      => false,
        'error'   => 'Erro interno no proxy.',
        'detail'  => $e->getMessage(),
        'file'    => basename($e->getFile()),
        'line'    => $e->getLine()
    ), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
});

register_shutdown_function(function () {
    $err = error_get_last();
    if ($err !== null && in_array($err['type'], array(E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR, E_USER_ERROR), true)) {
        error_log('[api_proxy] Fatal: ' . $err['message'] . ' em ' . $err['file'] . ':' . $err['line']);
        if (!headers_sent()) {
            header('Content-Type: application/json; charset=utf-8');
            http_response_code(500);
        }
        @ob_end_clean();
        echo json_encode(array(
            'ok'      => false,
            'error'   => 'Erro fatal no proxy PHP.',
            'detail'  => $err['message'],
            'file'    => basename($err['file']),
            'line'    => $err['line']
        ), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }
});

// =============================================================================
// CREDENCIAIS
// =============================================================================
load_zeroone_credentials();
load_utmify_credentials();

define('ZEROONE_TOKEN_PATH', '/v1/authentication/token');
define('ZEROONE_TRANSACTIONS_PATH', '/v1/transactions');
define('ZEROONE_WEBHOOKS_PATH', '/v1/webhooks');

define('ZEROONE_CURL_TIMEOUT', 30);
define('ZEROONE_CURL_CONNECT_TIMEOUT', 10);

// Poll do PIX apos o 202 (criacao assincrona). ~9s no pior caso.
define('ZEROONE_PIX_POLL_ATTEMPTS', 12);
define('ZEROONE_PIX_POLL_INTERVAL_US', 750000);

// =============================================================================
// ROTEAMENTO
// =============================================================================
$action = isset($_GET['action']) ? trim($_GET['action']) : '';

if (!function_exists('curl_init') && $action !== 'ping') {
    send_json(array(
        'ok'    => false,
        'error' => 'Extensao PHP cURL nao esta habilitada no servidor.'
    ), 500);
}

switch ($action) {
    case 'ping':
        send_json(array(
            'ok'                  => true,
            'message'             => 'api_proxy.php OK.',
            'php_version'         => PHP_VERSION,
            'curl_enabled'        => function_exists('curl_init'),
            'gateway'             => 'zeroonepay',
            'base_url'            => ZEROONE_BASE_URL,
            'client_id_loaded'    => defined('ZEROONE_CLIENT_ID') && trim(ZEROONE_CLIENT_ID) !== '',
            'client_secret_loaded'=> defined('ZEROONE_CLIENT_SECRET') && trim(ZEROONE_CLIENT_SECRET) !== '',
            'offer_uid_loaded'    => defined('ZEROONE_OFFER_UID') && trim(ZEROONE_OFFER_UID) !== '',
            'credentials_source'  => defined('ZEROONE_CREDENTIALS_SOURCE') ? ZEROONE_CREDENTIALS_SOURCE : 'unknown',
            'server_time'         => date('c')
        ), 200);
        break;

    case 'version':
        // Endpoint pra confirmar se o codigo novo foi deployado (vs. opcache antigo)
        send_json(array(
            'ok'                  => true,
            'build'               => 'v18-zeroonepay-utmify',
            'build_date'          => '2026-07-18T21:00:00Z',
            'gateway'             => 'zeroonepay',
            'tracking_strategy'   => 'whitelist-only',
            'tracking_allowed'    => array('isUpsell','fbc','fbp','utm_id','utm_source','utm_campaign','utm_medium','utm_content','utm_term','ip','user_agent'),
            'tracking_count'      => 11,
            'utmify_direct_api'   => defined('UTMIFY_API_TOKEN') && trim(UTMIFY_API_TOKEN) !== '',
            'utmify_endpoint'     => defined('UTMIFY_API_URL') ? UTMIFY_API_URL : null,
            'opcache_enabled'     => function_exists('opcache_get_status') ? (opcache_get_status(false) !== false) : false,
            'server_time'         => date('c')
        ), 200);
        break;

    case 'auth_test':
        // Confere se client_id/client_secret geram token (sem criar transacao).
        $tok = zeroone_get_access_token(true);
        send_json(array(
            'ok'           => is_string($tok) && $tok !== '',
            'token_loaded' => is_string($tok) && $tok !== '',
            'token_prefix' => is_string($tok) ? substr($tok, 0, 12) . '...' : null,
            'server_time'  => date('c')
        ), 200);
        break;

    case 'email_test':
        // Diagnostico: mostra o e-mail que o proxy enviaria pro gateway.
        // Uso: ?action=email_test&email=foo@bar.com (email vazio = mock puro).
        $emIn = isset($_GET['email']) ? trim($_GET['email']) : '';
        send_json(array(
            'ok'                => true,
            'build'             => 'v18-zeroonepay-utmify',
            'input'             => $emIn,
            'output'            => sanitize_customer_email($emIn, 'emailtest'),
            'checkdnsrr'        => function_exists('checkdnsrr'),
            'mock_domain_used'  => preg_replace('/^[^@]+@/', '', mock_customer_email('emailtest')),
        ), 200);
        break;

    case 'create_pix':
        ensure_method('POST');
        $rawBody = read_json_body();
        $payload = validate_pix_payload($rawBody);

        // Tracking (11 campos whitelist) — guardado em metadata pra alimentar o
        // pedido enviado a UTMify e o metadata.tracking da ZeroOnePay.
        $trackProps = build_track_props($rawBody);
        @error_log('[tracking] final: ' . json_encode($trackProps, JSON_UNESCAPED_UNICODE));
        if (!empty($trackProps)) {
            $payload['metadata'] = isset($payload['metadata']) && is_array($payload['metadata'])
                ? array_merge($payload['metadata'], $trackProps)
                : $trackProps;
        }
        // Preserva metadata.tipo vindo do cliente (usado pra resolver a oferta).
        if (isset($rawBody['metadata']['tipo'])) {
            if (!isset($payload['metadata']) || !is_array($payload['metadata'])) $payload['metadata'] = array();
            $payload['metadata']['tipo'] = $rawBody['metadata']['tipo'];
        }

        call_zeroone_create_pix($payload, $rawBody);
        break;

    case 'debug_last':
        // Le o ultimo create_pix capturado para investigar o que esta sendo enviado
        $debugFile = __DIR__ . '/.private/last_create_pix.json';
        if (!@is_readable($debugFile)) {
            send_json(array('ok' => false, 'error' => 'Nenhuma chamada create_pix capturada ainda.'), 404);
        }
        $content = @file_get_contents($debugFile);
        $decoded = json_decode($content, true);
        if (!is_array($decoded)) {
            send_json(array('ok' => false, 'error' => 'Arquivo de debug invalido.'), 500);
        }
        send_json(array('ok' => true, 'data' => $decoded), 200);
        break;

    case 'check_status':
        ensure_method('GET');
        $transactionId = isset($_GET['id']) ? trim($_GET['id']) : '';
        $clientIdentifier = isset($_GET['clientIdentifier']) ? trim($_GET['clientIdentifier']) : '';
        if ($transactionId === '' && $clientIdentifier === '') {
            send_json(array('ok' => false, 'error' => 'Parametro id ou clientIdentifier eh obrigatorio.'), 400);
        }
        $query = array();
        if ($transactionId !== '') $query['id'] = $transactionId;
        if ($clientIdentifier !== '') $query['clientIdentifier'] = $clientIdentifier;
        call_zeroone_check_status($query);
        break;

    case 'webhook':
        // Recebe postback da ZeroOnePay e cacheia status para o frontend pegar instantaneamente.
        // O postback e tratado como DICA, nao como verdade: o uid recebido e
        // re-consultado na API autenticada e o status usado e o da API. Por isso
        // token invalido/ausente NAO bloqueia (a ZeroOne nao documenta como envia
        // o token do webhook — exigir header dropava todos os postbacks com 401).
        $rawBody = @file_get_contents('php://input');
        @error_log('[webhook] payload: ' . substr((string)$rawBody, 0, 2000));
        handle_zeroone_webhook($rawBody);
        send_json(array('ok' => true, 'received' => true), 200);
        break;

    case 'list_webhooks':
        ensure_method('GET');
        $res = zeroone_request('GET', ZEROONE_WEBHOOKS_PATH);
        send_json(array(
            'ok'     => $res['http_status'] < 400 && !$res['transport_error'],
            'status' => $res['http_status'],
            'data'   => $res['decoded'],
            'detail' => $res['transport_error'] ? $res['curl_error'] : null
        ), $res['http_status'] >= 400 ? $res['http_status'] : 200);
        break;

    case 'register_webhook':
        // Cadastra ESTA URL (?action=webhook) como webhook da conta ZeroOnePay.
        ensure_method('POST');
        $statusesParam = isset($_GET['statuses']) ? trim($_GET['statuses']) : '';
        $statuses = $statusesParam !== ''
            ? array_values(array_filter(array_map('trim', explode(',', $statusesParam))))
            : array('pending', 'approved', 'paid', 'refused', 'refunded', 'chargeback', 'canceled', 'expired');
        $url = zeroone_public_webhook_url();
        if ($url === null) {
            send_json(array('ok' => false, 'error' => 'Nao foi possivel montar uma URL HTTPS publica para o webhook.'), 400);
        }
        $res = zeroone_request('POST', ZEROONE_WEBHOOKS_PATH, array('url' => $url, 'statuses' => $statuses));
        send_json(array(
            'ok'       => $res['http_status'] < 400 && !$res['transport_error'],
            'status'   => $res['http_status'],
            'url_sent' => $url,
            'data'     => $res['decoded'],
            'hint'     => 'Guarde data.token em ZEROONE_WEBHOOK_TOKEN para validar os postbacks.',
            'detail'   => $res['transport_error'] ? $res['curl_error'] : null
        ), $res['http_status'] >= 400 ? $res['http_status'] : 200);
        break;

    default:
        send_json(array(
            'ok' => false,
            'error' => 'Acao invalida. Use action=create_pix | check_status | ping | version | auth_test | email_test | debug_last | webhook | list_webhooks | register_webhook.'
        ), 400);
}

// =============================================================================
// CREDENCIAIS
// =============================================================================
function load_zeroone_credentials() {
    // 1) Ponte ambiente -> constantes via .private/zeroone_credentials.php
    //    (mesmo padrao do Kupfy/UTMify: getenv -> define). Pode tambem definir
    //    $GLOBALS['ZEROONE_OFFER_MAP'] pra mapear ofertas (upsells/downsells).
    $primary = __DIR__ . '/.private/zeroone_credentials.php';
    if (@is_readable($primary)) {
        require_once($primary);
        if (defined('ZEROONE_CLIENT_ID')) {
            define('ZEROONE_CREDENTIALS_SOURCE', 'private:' . realpath($primary));
        }
    }

    // 2) Fallback direto pras variaveis de ambiente (host/Apache/CLI).
    $envMap = array(
        'ZEROONE_CLIENT_ID'     => true,
        'ZEROONE_CLIENT_SECRET' => true,
        'ZEROONE_OFFER_UID'     => false,
        'ZEROONE_PRODUCT_UID'   => false,
        'ZEROONE_WEBHOOK_TOKEN' => false,
        'ZEROONE_MOCK_EMAIL_DOMAIN' => false,
    );
    foreach ($envMap as $const => $required) {
        if (defined($const)) continue;
        $v = getenv($const);
        define($const, ($v !== false) ? trim($v) : '');
        if ($required && trim((string)constant($const)) === '') {
            error_log('[api_proxy] ' . $const . ' nao configurado. Defina a variavel de ambiente.');
        }
    }

    if (!defined('ZEROONE_BASE_URL')) {
        define('ZEROONE_BASE_URL', 'https://api.zeroonepayments.com/api');
    }
    if (!defined('ZEROONE_CREDENTIALS_SOURCE')) {
        define('ZEROONE_CREDENTIALS_SOURCE', trim(ZEROONE_CLIENT_ID) !== '' ? 'env' : 'missing');
    }
}

function load_utmify_credentials() {
    $primary = __DIR__ . '/.private/utmify_credentials.php';
    if (@is_readable($primary)) {
        require_once($primary);
    }
    if (!defined('UTMIFY_API_URL')) {
        define('UTMIFY_API_URL', 'https://api.utmify.com.br/api-credentials/orders');
    }
    if (!defined('UTMIFY_API_TOKEN')) {
        // Sem token configurado, o envio pra UTMify e silenciosamente pulado.
        define('UTMIFY_API_TOKEN', '');
    }
}

// =============================================================================
// CORS
// =============================================================================
function send_cors_headers_early() {
    if (headers_sent()) return;
    header('Access-Control-Allow-Origin: *');
    header('Vary: Origin');
    header('Access-Control-Allow-Methods: GET, POST, OPTIONS');
    $requested = isset($_SERVER['HTTP_ACCESS_CONTROL_REQUEST_HEADERS']) ? $_SERVER['HTTP_ACCESS_CONTROL_REQUEST_HEADERS'] : '';
    if ($requested !== '') {
        header('Access-Control-Allow-Headers: ' . $requested);
    } else {
        header('Access-Control-Allow-Headers: Content-Type, Accept, X-Requested-With, Authorization');
    }
    header('Access-Control-Max-Age: 86400');
}

function ensure_method($expected) {
    $actual = isset($_SERVER['REQUEST_METHOD']) ? strtoupper($_SERVER['REQUEST_METHOD']) : 'GET';
    if ($actual !== strtoupper($expected)) {
        header('Allow: ' . $expected);
        send_json(array('ok' => false, 'error' => 'Metodo nao permitido. Use ' . $expected . '.'), 405);
    }
}

// =============================================================================
// VALIDACAO
// =============================================================================
function read_json_body() {
    $raw = file_get_contents('php://input');
    if ($raw === false || trim($raw) === '') {
        send_json(array('ok' => false, 'error' => 'Body JSON obrigatorio.'), 400);
    }
    $payload = json_decode($raw, true);
    if (json_last_error() !== JSON_ERROR_NONE || !is_array($payload)) {
        send_json(array('ok' => false, 'error' => 'JSON invalido.', 'detail' => function_exists('json_last_error_msg') ? json_last_error_msg() : ''), 400);
    }
    return $payload;
}

function validate_pix_payload($payload) {
    require_string($payload, 'identifier');
    require_number($payload, 'amount');

    if (!isset($payload['client']) || !is_array($payload['client'])) {
        send_json(array('ok' => false, 'error' => 'Campo client eh obrigatorio.'), 400);
    }
    require_string($payload['client'], 'name', 'client.name');
    require_string($payload['client'], 'phone', 'client.phone');
    require_string($payload['client'], 'document', 'client.document');
    // client.email NAO e obrigatorio: paginas sem captura de e-mail recebem um
    // mock em dominio que resolve (ver sanitize_customer_email).

    // products: aceita array (formato funil_brasil_2026) ou usa default
    $products = isset($payload['products']) && is_array($payload['products']) && count($payload['products']) > 0
        ? $payload['products']
        : array(array(
            'id' => 'CAMISA-BR-2026',
            'name' => 'Camisa Selecao Brasileira 2026',
            'quantity' => 1,
            'price' => (float)$payload['amount']
        ));

    // Normaliza produtos
    $cleanProducts = array();
    foreach ($products as $p) {
        if (!is_array($p)) continue;
        $cleanProducts[] = array(
            'id'       => isset($p['id']) ? (string)$p['id'] : 'PROD-' . substr(md5(json_encode($p)), 0, 8),
            'name'     => isset($p['name']) ? (string)$p['name'] : 'Produto',
            'quantity' => isset($p['quantity']) ? (int)$p['quantity'] : 1,
            'price'    => isset($p['price']) ? (float)$p['price'] : (float)$payload['amount']
        );
    }

    $clean = array(
        'identifier' => (string)$payload['identifier'],
        'amount'     => (float)$payload['amount'],
        'client' => array(
            'name'     => trim((string)$payload['client']['name']),
            'email'    => sanitize_customer_email(isset($payload['client']['email']) ? $payload['client']['email'] : '', $payload['identifier']),
            'phone'    => preg_replace('/\D/', '', (string)$payload['client']['phone']),
            'document' => preg_replace('/\D/', '', (string)$payload['client']['document']),
        ),
        'products' => $cleanProducts
    );

    return $clean;
}

// =============================================================================
// E-MAIL DO CLIENTE
// A ZeroOnePay valida o e-mail com checagem de DNS do dominio (retorna 422
// "metadata.customer.email: O valor informado e invalido"). Varias paginas do
// funil nao capturam e-mail e fabricam um placeholder no front — o
// checkout/js/pix.js usa @shein-premios.com, dominio que nao existe, o que
// derrubava a transacao inteira.
//
// Aqui tudo passa por um unico ponto: e-mail ausente, malformado ou em dominio
// que nao resolve vira um mock em dominio valido (o proprio host do funil, que
// obviamente resolve, ou ZEROONE_MOCK_EMAIL_DOMAIN se voce quiser um dedicado).
// =============================================================================

// Dominios placeholder conhecidos do funil — sempre substituidos.
function placeholder_email_domains() {
    return array('shein-premios.com', 'email.com', 'example.com', 'teste.com', 'test.com');
}

function sanitize_customer_email($email, $identifier = '') {
    $email = strtolower(trim((string)$email));

    if ($email === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
        return mock_customer_email($identifier);
    }

    $parts = explode('@', $email);
    $domain = end($parts);

    if (in_array($domain, placeholder_email_domains(), true)) {
        @error_log('[email] dominio placeholder (' . $domain . '), trocando por mock');
        return mock_customer_email($identifier);
    }

    // Dominio precisa ter MX. Validadores Laravel/Egulias v3 (que o gateway
    // aparenta usar, dado o formato dos erros) exigem MX — registro A sozinho
    // NAO passa. Se checkdnsrr nao estiver disponivel, confia no formato e segue.
    if (function_exists('checkdnsrr')) {
        if (!@checkdnsrr($domain . '.', 'MX')) {
            @error_log('[email] dominio sem MX (' . $domain . '), trocando por mock');
            return mock_customer_email($identifier);
        }
    }

    return $email;
}

/**
 * Mock em dominio que a ZeroOnePay aceita. Teste empirico (2026-07-18) contra
 * POST /v1/transactions: dominio com MX passa; dominio so com registro A (ex.:
 * api.zeroonepayments.com) e dominio inexistente sao rejeitados com 422 em
 * metadata.customer.email. Ou seja: a validacao exige MX.
 *
 * Prioridade: ZEROONE_MOCK_EMAIL_DOMAIN -> host do funil -> gmail.com.
 * Candidato so e usado se tiver MX confirmado; gmail.com e o unico garantido
 * (host de site estatico normalmente NAO tem MX).
 *
 * O local-part deriva do identifier, entao a mesma transacao gera sempre o
 * mesmo e-mail (idempotencia em retry).
 */
function mock_customer_email($identifier = '') {
    $candidates = array();
    if (defined('ZEROONE_MOCK_EMAIL_DOMAIN') && trim(ZEROONE_MOCK_EMAIL_DOMAIN) !== '') {
        $candidates[] = strtolower(trim(ZEROONE_MOCK_EMAIL_DOMAIN));
    }
    if (!empty($_SERVER['HTTP_HOST'])) {
        $host = strtolower((string)$_SERVER['HTTP_HOST']);
        $host = preg_replace('/:\d+$/', '', $host);
        if ($host !== '' && strpos($host, 'localhost') === false && filter_var($host, FILTER_VALIDATE_IP) === false) {
            $candidates[] = $host;
        }
    }

    $domain = 'gmail.com';
    if (function_exists('checkdnsrr')) {
        foreach ($candidates as $c) {
            if (@checkdnsrr($c . '.', 'MX')) { $domain = $c; break; }
        }
    }

    $seed = (string)$identifier !== '' ? (string)$identifier : uniqid('', true);
    return 'cliente' . substr(md5($seed), 0, 10) . '@' . $domain;
}

function require_string($source, $key, $label = null) {
    $field = $label ?: $key;
    if (!isset($source[$key]) || trim((string)$source[$key]) === '') {
        send_json(array('ok' => false, 'error' => 'Campo ' . $field . ' eh obrigatorio.'), 400);
    }
}

function require_number($source, $key, $label = null) {
    $field = $label ?: $key;
    if (!isset($source[$key]) || !is_numeric($source[$key])) {
        send_json(array('ok' => false, 'error' => 'Campo ' . $field . ' deve ser numerico.'), 400);
    }
}

// =============================================================================
// TRACKING (espelhar EXATAMENTE oferta que funciona na UTMify)
// Campos (ordem): isUpsell, fbc, fbp, utm_id, utm_source, utm_campaign,
// utm_medium, utm_content, utm_term, ip, user_agent
// =============================================================================
function build_track_props($rawBody) {
    $candidates = array();
    if (isset($rawBody['trackProps']))         $candidates[] = $rawBody['trackProps'];
    if (isset($rawBody['tracking']))           $candidates[] = $rawBody['tracking'];
    if (isset($rawBody['trackingParameters'])) $candidates[] = $rawBody['trackingParameters'];

    $merged = array();
    foreach ($candidates as $c) {
        if (is_array($c)) $merged = array_merge($merged, $c);
    }

    // IP e User-Agent server-side (mais confiaveis que client-side)
    $ip = client_ip();
    if ($ip !== '') $merged['ip'] = $ip;
    if (empty($merged['user_agent']) && !empty($_SERVER['HTTP_USER_AGENT'])) {
        $merged['user_agent'] = $_SERVER['HTTP_USER_AGENT'];
    }

    // isUpsell sempre presente como boolean (igual a oferta que funciona)
    $merged['isUpsell'] = !empty($merged['isUpsell']);

    $allowed = array(
        'isUpsell',
        'fbc', 'fbp',
        'utm_id', 'utm_source', 'utm_campaign', 'utm_medium', 'utm_content', 'utm_term',
        'ip', 'user_agent'
    );
    $track = array();
    foreach ($allowed as $k) {
        if (!array_key_exists($k, $merged)) continue;
        $v = $merged[$k];
        if ($k === 'isUpsell') { $track[$k] = (bool)$v; continue; }
        if ($v === '' || $v === null) continue;
        $track[$k] = is_string($v) ? trim($v) : $v;
    }

    return $track;
}

// =============================================================================
// OFFER UID + PRODUCT UID (ZeroOnePay)
// Resolve a oferta da transacao. Os UIDs ficam em variaveis de ambiente
// (ZEROONE_OFFER_UID / ZEROONE_PRODUCT_UID = oferta raiz) e, opcionalmente,
// num mapa $GLOBALS['ZEROONE_OFFER_MAP'] definido em
// .private/zeroone_credentials.php para upsells/downsells/fretes:
//   $GLOBALS['ZEROONE_OFFER_MAP'] = array(
//     'upsell_iof' => array('offer_uid' => '...', 'product_uid' => '...'),
//     'SEDEX'      => array('offer_uid' => '...', 'product_uid' => '...'),
//   );
// Resolucao: 1) metadata.tipo  2) keyword em products[0].id  3) padrao.
// =============================================================================
function determine_offer_mapping($payload) {
    $default = array(
        'offer_uid'   => defined('ZEROONE_OFFER_UID') ? ZEROONE_OFFER_UID : '',
        'product_uid' => defined('ZEROONE_PRODUCT_UID') ? ZEROONE_PRODUCT_UID : '',
    );

    $map = (isset($GLOBALS['ZEROONE_OFFER_MAP']) && is_array($GLOBALS['ZEROONE_OFFER_MAP']))
        ? $GLOBALS['ZEROONE_OFFER_MAP']
        : array();

    // 1) Resolve por metadata.tipo (upsells/downsells)
    if (!empty($payload['metadata']['tipo'])) {
        $tipo = strtolower((string)$payload['metadata']['tipo']);
        if (isset($map[$tipo]) && is_array($map[$tipo])) {
            return merge_offer_mapping($default, $map[$tipo]);
        }
    }

    // 2) Resolve por keyword em products[0].id (ex.: ...-SEDEX / ...-PAC)
    if (!empty($payload['products'][0]['id'])) {
        $pid = strtoupper((string)$payload['products'][0]['id']);
        foreach ($map as $key => $m) {
            if (!is_array($m)) continue;
            if (strpos($pid, strtoupper((string)$key)) !== false) {
                return merge_offer_mapping($default, $m);
            }
        }
    }

    return $default;
}

// Sobrepoe o padrao apenas com valores nao-vazios do mapeamento especifico.
function merge_offer_mapping($default, $specific) {
    $out = $default;
    foreach (array('offer_uid', 'product_uid') as $k) {
        if (isset($specific[$k]) && trim((string)$specific[$k]) !== '') {
            $out[$k] = (string)$specific[$k];
        }
    }
    return $out;
}

function is_uuid($value) {
    return (bool)preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i', (string)$value);
}

function client_ip() {
    $sources = array('HTTP_X_FORWARDED_FOR', 'HTTP_X_REAL_IP', 'HTTP_CF_CONNECTING_IP', 'HTTP_TRUE_CLIENT_IP', 'HTTP_FORWARDED', 'REMOTE_ADDR');
    foreach ($sources as $key) {
        if (empty($_SERVER[$key])) continue;
        $value = $_SERVER[$key];
        if (strpos($value, ',') !== false) $value = trim(explode(',', $value)[0]);
        if (filter_var($value, FILTER_VALIDATE_IP)) return $value;
    }
    return '';
}

// =============================================================================
// AUTENTICACAO ZEROONEPAY (client credentials -> bearer token cacheado)
// =============================================================================
function zeroone_token_cache_file() {
    return cache_dir() . '/zeroone_token.json';
}

/**
 * Devolve um access_token valido. Usa cache em disco enquanto faltar > 60s
 * para expirar; caso contrario emite um novo em POST /v1/authentication/token.
 * $force = true ignora o cache (usado no auth_test e no retry pos-401).
 */
function zeroone_get_access_token($force = false) {
    static $memo = null;
    if (!$force && $memo !== null) return $memo;

    if (trim(ZEROONE_CLIENT_ID) === '' || trim(ZEROONE_CLIENT_SECRET) === '') {
        send_json(array(
            'ok'    => false,
            'error' => 'Credenciais ZeroOnePay nao configuradas. Defina ZEROONE_CLIENT_ID e ZEROONE_CLIENT_SECRET.'
        ), 500);
    }

    if (!$force) {
        $cached = @file_get_contents(zeroone_token_cache_file());
        if ($cached !== false && trim($cached) !== '') {
            $data = json_decode($cached, true);
            if (is_array($data)
                && !empty($data['access_token'])
                && isset($data['expires_at_ts'])
                && (int)$data['expires_at_ts'] - 60 > time()) {
                $memo = (string)$data['access_token'];
                return $memo;
            }
        }
    }

    $url = rtrim(ZEROONE_BASE_URL, '/') . ZEROONE_TOKEN_PATH;
    $body = json_encode(array(
        'client_id'     => ZEROONE_CLIENT_ID,
        'client_secret' => ZEROONE_CLIENT_SECRET,
    ), JSON_UNESCAPED_SLASHES);

    $ch = curl_init($url);
    if ($ch === false) {
        send_json(array('ok' => false, 'error' => 'Falha ao iniciar cURL para autenticacao.'), 502);
    }
    curl_setopt_array($ch, array(
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_POST           => true,
        CURLOPT_POSTFIELDS     => $body,
        CURLOPT_HTTPHEADER     => array(
            'Content-Type: application/json',
            'Accept: application/json',
        ),
        CURLOPT_CONNECTTIMEOUT => ZEROONE_CURL_CONNECT_TIMEOUT,
        CURLOPT_TIMEOUT        => ZEROONE_CURL_TIMEOUT,
        CURLOPT_SSL_VERIFYPEER => true,
        CURLOPT_SSL_VERIFYHOST => 2,
        CURLOPT_USERAGENT      => 'funil-brasil-2026-proxy/1.0',
    ));
    $resp   = curl_exec($ch);
    $errno  = curl_errno($ch);
    $err    = curl_error($ch);
    $status = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    curl_close($ch);

    if ($resp === false || $errno !== 0) {
        error_log('[zeroone] auth cURL falhou errno=' . $errno . ' err=' . $err);
        send_json(array('ok' => false, 'error' => 'Falha de conexao ao autenticar no gateway.', 'detail' => $err), 502);
    }

    $decoded = json_decode((string)$resp, true);
    if ($status >= 400 || !is_array($decoded)) {
        error_log('[zeroone] auth http=' . $status . ' body=' . substr((string)$resp, 0, 400));
        send_json(array(
            'ok'     => false,
            'error'  => zeroone_error_message($decoded, 'Falha ao autenticar na ZeroOnePay.'),
            'status' => $status
        ), $status >= 400 ? $status : 502);
    }

    $data  = isset($decoded['data']) && is_array($decoded['data']) ? $decoded['data'] : $decoded;
    $token = isset($data['access_token']) ? (string)$data['access_token'] : '';
    if ($token === '') {
        send_json(array('ok' => false, 'error' => 'Resposta de autenticacao sem access_token.'), 502);
    }

    $expiresIn = isset($data['expires_in']) && is_numeric($data['expires_in']) ? (int)$data['expires_in'] : 3600;
    $expiresTs = time() + $expiresIn;
    if (!empty($data['expires_at'])) {
        $t = strtotime((string)$data['expires_at']);
        if ($t) $expiresTs = $t;
    }

    @file_put_contents(zeroone_token_cache_file(), json_encode(array(
        'access_token'  => $token,
        'expires_at_ts' => $expiresTs,
        'cached_at'     => date('c'),
    ), JSON_UNESCAPED_SLASHES), LOCK_EX);

    $memo = $token;
    return $memo;
}

function zeroone_invalidate_token() {
    @unlink(zeroone_token_cache_file());
}

// =============================================================================
// CHAMADA ZEROONEPAY
// =============================================================================
function call_zeroone_create_pix($payload, $rawBody) {
    $mapping = determine_offer_mapping($payload);
    if (trim((string)$mapping['offer_uid']) === '' && trim((string)$mapping['product_uid']) === '') {
        send_json(array('ok' => false, 'error' => 'offer_uid da ZeroOnePay nao configurado. Defina ZEROONE_OFFER_UID (ou ZEROONE_OFFER_MAP).'), 500);
    }

    // Falha rapido com mensagem clara em vez do 422 generico do gateway.
    // A ZeroOnePay exige UUID nesses campos (format: uuid no swagger).
    foreach (array('offer_uid', 'product_uid') as $k) {
        $v = trim((string)$mapping[$k]);
        if ($v !== '' && !is_uuid($v)) {
            send_json(array(
                'ok'    => false,
                'error' => $k . ' invalido: "' . $v . '". A ZeroOnePay espera um UUID (ex.: 33333333-3333-3333-3333-333333333333), nao um hash/slug.',
                'hint'  => 'Pegue o UID da oferta no painel ZeroOnePay e ajuste ZEROONE_OFFER_UID / ZEROONE_OFFER_MAP.'
            ), 500);
        }
    }

    $body = build_zeroone_body($payload, $mapping);

    // DEBUG: salva o ultimo payload enviado (credenciais NUNCA entram aqui).
    $debugDir = __DIR__ . '/.private';
    if (!@is_dir($debugDir)) @mkdir($debugDir, 0755, true);
    $debugData = array(
        'timestamp'               => date('c'),
        'client_raw_body'         => $rawBody,
        'offer_mapping'           => $mapping,
        'payload_sent_to_zeroone' => $body,
    );
    @file_put_contents($debugDir . '/last_create_pix.json', json_encode($debugData, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));

    $result = zeroone_request('POST', ZEROONE_TRANSACTIONS_PATH, $body);
    $httpStatus = $result['http_status'];
    $decoded    = $result['decoded'];

    if (!empty($result['transport_error'])) {
        send_json(array(
            'ok'     => false,
            'error'  => 'Falha de conexao com gateway',
            'detail' => $result['curl_error']
        ), 502);
    }

    if ($httpStatus >= 400) {
        send_json(array(
            'ok'     => false,
            'error'  => zeroone_error_message($decoded, 'Erro ao gerar PIX'),
            'errors' => is_array($decoded) && isset($decoded['error']['details']) ? $decoded['error']['details'] : null,
            'status' => $httpStatus
        ), $httpStatus);
    }

    if (!is_array($decoded)) {
        send_json(array('ok' => false, 'error' => 'Resposta invalida da ZeroOnePay.', 'raw' => $result['raw']), 502);
    }

    $txId = zeroone_extract_txid($decoded);
    $pix  = zeroone_extract_pix($decoded);
    $statusRaw = zeroone_extract_status($decoded);

    // A criacao e assincrona (HTTP 202): o PIX normalmente NAO vem no POST.
    // Faz um poll curto em GET /v1/transactions/{uid} ate o QR aparecer.
    if ($txId !== null && $pix['code'] === null && $pix['base64'] === null && $pix['image'] === null) {
        $polled = zeroone_wait_for_pix($txId);
        if ($polled !== null) {
            $pix = $polled['pix'];
            if (!empty($polled['status'])) $statusRaw = $polled['status'];
            if (is_array($polled['decoded'])) $decoded = array_merge($decoded, $polled['decoded']);
        }
    }

    if ($txId === null) {
        send_json(array('ok' => false, 'error' => 'Resposta da ZeroOnePay sem uid da transacao.', 'raw_keys' => array_keys($decoded)), 502);
    }

    if ($pix['code'] === null && $pix['image'] === null && $pix['base64'] === null) {
        @error_log('[zeroone] resposta sem PIX apos poll. uid=' . $txId . ' keys=' . implode(',', array_keys($decoded)));
    }

    // Armazena o pedido + envia para UTMify com status "waiting_payment".
    // O webhook da ZeroOnePay depois atualiza para paid/refused/refunded/etc.
    try {
        $order = store_order_for_utmify($txId, $payload, $decoded);
        send_utmify_order($order);
    } catch (\Throwable $e) {
        @error_log('[utmify] erro no fluxo create_pix: ' . $e->getMessage());
    }

    // Envelope esperado pelo frontend (pix.code + pix.base64/pix.image).
    send_json(array(
        'ok'            => true,
        'transactionId' => $txId,
        'identifier'    => $payload['identifier'],
        'status'        => $statusRaw,
        'pix'           => array(
            'code'   => $pix['code'],
            'base64' => $pix['base64'],
            'image'  => $pix['image'],
        ),
        'pixPending'    => ($pix['code'] === null && $pix['base64'] === null && $pix['image'] === null),
        'amount'        => $payload['amount']
    ), 200);
}

/**
 * Poll curto pos-202: consulta a transacao ate o PIX ser emitido.
 * Devolve array(pix, status, decoded) ou null se nada aparecer.
 */
function zeroone_wait_for_pix($uid) {
    $last = null;
    for ($i = 0; $i < ZEROONE_PIX_POLL_ATTEMPTS; $i++) {
        usleep(ZEROONE_PIX_POLL_INTERVAL_US);

        $res = zeroone_request('GET', ZEROONE_TRANSACTIONS_PATH . '/' . rawurlencode((string)$uid));
        if (!empty($res['transport_error']) || $res['http_status'] >= 400 || !is_array($res['decoded'])) {
            continue;
        }

        $tx  = extract_transaction_object($res['decoded']);
        $pix = zeroone_extract_pix($res['decoded']);
        $last = array(
            'pix'     => $pix,
            'status'  => isset($tx['status']) ? $tx['status'] : null,
            'decoded' => $tx,
        );

        if ($pix['code'] !== null || $pix['base64'] !== null || $pix['image'] !== null) {
            @error_log('[zeroone] PIX obtido no poll #' . ($i + 1) . ' uid=' . $uid);
            return $last;
        }

        // Transacao ja terminou sem PIX (recusada/cancelada) -> nao adianta insistir.
        $st = strtoupper((string)(isset($tx['status']) ? $tx['status'] : ''));
        if (in_array($st, array('REFUSED','REJECTED','FAILED','CANCELED','CANCELLED','EXPIRED'), true)) {
            break;
        }
    }
    @error_log('[zeroone] poll do PIX esgotado uid=' . $uid);
    return $last;
}

// Monta o corpo da transacao no formato ZeroOnePay (valores em centavos).
// StoreTransactionRequest: payment_method, amount, product_uid, offer_uid,
// buyer_uid, idempotency_key, metadata. Cliente e carrinho vao em metadata
// (mesmo shape do checkout publico: metadata.customer).
function build_zeroone_body($payload, $mapping) {
    $amountCents = (int)round(((float)$payload['amount']) * 100);
    $client   = $payload['client'];
    $document = preg_replace('/\D/', '', (string)$client['document']);

    $customer = array(
        'name'            => (string)$client['name'],
        'email'           => (string)$client['email'],
        'phone'           => (string)$client['phone'],
        'document_number' => $document,
    );
    if (strlen($document) === 14) {
        $customer['cnpj'] = $document;
    } else {
        $customer['cpf'] = $document;
    }

    $items = array();
    if (!empty($payload['products']) && is_array($payload['products'])) {
        foreach ($payload['products'] as $p) {
            if (!is_array($p)) continue;
            $items[] = array(
                'id'       => isset($p['id']) ? (string)$p['id'] : 'PROD',
                'title'    => isset($p['name']) ? (string)$p['name'] : 'Produto',
                'price'    => isset($p['price']) ? (int)round(((float)$p['price']) * 100) : $amountCents,
                'quantity' => isset($p['quantity']) ? max(1, (int)$p['quantity']) : 1,
            );
        }
    }
    if (empty($items)) {
        $items[] = array('id' => 'PROD', 'title' => 'Produto', 'price' => $amountCents, 'quantity' => 1);
    }

    $metadata = array(
        'customer'    => $customer,
        'items'       => $items,
        'external_id' => (string)$payload['identifier'],
        'identifier'  => (string)$payload['identifier'],
    );

    // Tracking (utms/fbc/fbp) — vai junto no metadata pra reconciliacao.
    $tracking = build_zeroone_tracking($payload);
    if (!empty($tracking)) {
        $metadata['tracking'] = $tracking;
    }
    if (!empty($payload['metadata']['tipo'])) {
        $metadata['tipo'] = (string)$payload['metadata']['tipo'];
    }

    $body = array(
        'payment_method'  => 'pix',
        'amount'          => $amountCents,
        'idempotency_key' => substr((string)$payload['identifier'], 0, 64),
        'external_id'     => (string)$payload['identifier'],
        'metadata'        => $metadata,
    );
    if (trim((string)$mapping['offer_uid']) !== '')   $body['offer_uid']   = (string)$mapping['offer_uid'];
    if (trim((string)$mapping['product_uid']) !== '') $body['product_uid'] = (string)$mapping['product_uid'];

    return $body;
}

// Tracking (utms) enviado no metadata. Apenas chaves nao-vazias.
function build_zeroone_tracking($payload) {
    $t = isset($payload['metadata']) && is_array($payload['metadata']) ? $payload['metadata'] : array();
    $out = array();
    foreach (array('src','sck','utm_source','utm_campaign','utm_medium','utm_content','utm_term','utm_id','fbc','fbp','ip','user_agent') as $k) {
        if (isset($t[$k]) && trim((string)$t[$k]) !== '') {
            $out[$k] = (string)$t[$k];
        }
    }
    return $out;
}

function call_zeroone_check_status($query) {
    // FAST PATH: se o webhook ja cacheou um status terminal, retorna instantaneo.
    $cacheTxId = isset($query['id']) ? $query['id'] : (isset($query['clientIdentifier']) ? $query['clientIdentifier'] : '');
    if ($cacheTxId !== '') {
        $cached = read_status_cache($cacheTxId);
        if (is_array($cached) && isset($cached['status'])) {
            if (zeroone_is_paid_status($cached['status']) || zeroone_is_failed_status($cached['status'])) {
                @error_log('[check_status] FAST PATH hit cache id=' . $cacheTxId . ' status=' . $cached['status']);
                // Garante UTMify mesmo se o notify original falhou (idempotente:
                // se o pedido ja esta no status certo, nao reenvia nada).
                utmify_notify_status(
                    array($cacheTxId, isset($cached['id']) ? $cached['id'] : null),
                    $cached['status'],
                    isset($cached['payedAt']) ? $cached['payedAt'] : null,
                    'check_status_cache'
                );
                send_json(array(
                    'ok'               => true,
                    'id'               => isset($cached['id']) ? $cached['id'] : $cacheTxId,
                    'status'           => zeroone_public_status($cached['status']),
                    '_status_raw'      => $cached['status'],
                    'paymentMethod'    => isset($cached['paymentMethod']) ? $cached['paymentMethod'] : null,
                    'amount'           => isset($cached['amount']) ? $cached['amount'] : null,
                    'payedAt'          => isset($cached['payedAt']) ? $cached['payedAt'] : (zeroone_is_paid_status($cached['status']) ? date('c') : null),
                    'createdAt'        => isset($cached['createdAt']) ? $cached['createdAt'] : null,
                    'pixInformation'   => isset($cached['pixInformation']) ? $cached['pixInformation'] : null,
                    'errorDescription' => isset($cached['errorDescription']) ? $cached['errorDescription'] : null,
                    '_source'          => 'webhook_cache'
                ), 200);
            }
        }
    }

    // GET ZeroOnePay /v1/transactions/{uid}. Se nao houver uid (so clientIdentifier),
    // depende exclusivamente do cache do webhook.
    $uid = isset($query['id']) ? $query['id'] : '';
    if ($uid === '') {
        send_json(array(
            'ok'      => true,
            'id'      => $cacheTxId,
            'status'  => 'pending',
            'payedAt' => null,
            '_source' => 'pending_no_uid'
        ), 200);
    }

    $result = zeroone_request('GET', ZEROONE_TRANSACTIONS_PATH . '/' . rawurlencode((string)$uid));
    $httpStatus = $result['http_status'];
    $decoded    = $result['decoded'];

    if (!empty($result['transport_error'])) {
        send_json(array('ok' => false, 'error' => 'Falha de conexao com gateway', 'detail' => $result['curl_error']), 502);
    }

    if ($httpStatus >= 400) {
        send_json(array(
            'ok'     => false,
            'error'  => zeroone_error_message($decoded, 'Erro ao buscar transacao'),
            'status' => $httpStatus
        ), $httpStatus);
    }

    if (!is_array($decoded)) {
        send_json(array('ok' => false, 'error' => 'Resposta invalida da ZeroOnePay.'), 502);
    }

    $tx = extract_transaction_object($decoded);
    @error_log('[check_status] raw decoded keys=' . implode(',', array_keys($decoded)) . ' resolved status=' . (isset($tx['status']) ? $tx['status'] : '(none)'));

    $statusRaw = isset($tx['status']) ? $tx['status'] : null;
    $payedAt   = zeroone_extract_paid_at($tx);

    // Cacheia status terminal pra evitar polls repetidos na ZeroOnePay.
    if ($statusRaw !== null && $cacheTxId !== '') {
        if (zeroone_is_paid_status($statusRaw) || zeroone_is_failed_status($statusRaw) || !empty($payedAt)) {
            write_status_cache($cacheTxId, array(
                'id'               => isset($tx['uid']) ? $tx['uid'] : $cacheTxId,
                'status'           => $statusRaw,
                'paymentMethod'    => isset($tx['payment_method']) ? $tx['payment_method'] : null,
                'amount'           => isset($tx['amount']) ? $tx['amount'] : null,
                'payedAt'          => $payedAt,
                'createdAt'        => isset($tx['created_at']) ? $tx['created_at'] : null,
                'pixInformation'   => isset($tx['pix']) ? $tx['pix'] : null,
                'errorDescription' => isset($tx['refusal_reason']) ? $tx['refusal_reason'] : null,
                '_source_orig'     => 'zeroone_get'
            ));

            // Venda confirmada pelo polling tambem precisa chegar na UTMify
            // (sem depender do webhook — que pode falhar/atrasar/nao existir).
            utmify_notify_status(
                array($cacheTxId, isset($tx['uid']) ? $tx['uid'] : null),
                $statusRaw,
                $payedAt,
                'check_status'
            );
        }
    }

    send_json(array(
        'ok'               => true,
        'id'               => isset($tx['uid']) ? $tx['uid'] : (isset($tx['id']) ? $tx['id'] : null),
        'status'           => zeroone_public_status($statusRaw),
        '_status_raw'      => $statusRaw,
        'paymentMethod'    => isset($tx['payment_method']) ? $tx['payment_method'] : null,
        'amount'           => isset($tx['amount']) ? $tx['amount'] : null,
        // Fallback: as paginas tambem aceitam !!payedAt como sinal de pago.
        'payedAt'          => ($payedAt === null && zeroone_is_paid_status($statusRaw)) ? date('c') : $payedAt,
        'createdAt'        => isset($tx['created_at']) ? $tx['created_at'] : null,
        'pixInformation'   => isset($tx['pix']) ? $tx['pix'] : null,
        'errorDescription' => isset($tx['refusal_reason']) ? $tx['refusal_reason'] : null,
        '_raw_keys'        => array_keys($decoded),
        '_source'          => 'zeroone_get'
    ), 200);
}

// =============================================================================
// EXTRACAO DE CAMPOS DA RESPOSTA ZEROONEPAY
// =============================================================================
function zeroone_is_paid_status($status) {
    return in_array(strtoupper((string)$status), array(
        'APPROVED','PAID','PAYED','COMPLETED','SUCCESS','CONFIRMED','AUTHORIZED','SETTLED'
    ), true);
}

function zeroone_is_failed_status($status) {
    return in_array(strtoupper((string)$status), array(
        'REFUSED','REJECTED','FAILED','CANCELED','CANCELLED','EXPIRED','REFUNDED',
        'CHARGEBACK','CHARGED_BACK','CHARGEDBACK'
    ), true);
}

/**
 * Normaliza o status devolvido ao frontend.
 *
 * As paginas do funil comparam d.status contra uma lista fixa
 * (['COMPLETED','PAID','APPROVED',...,'paid','approved']). Se a ZeroOnePay usar
 * qualquer outra grafia de "pago", a confirmacao nunca dispararia e o cliente
 * ficaria preso na tela do QR. Entao qualquer status pago vira 'APPROVED'
 * (presente em todas as listas). Os demais passam crus.
 */
function zeroone_public_status($raw) {
    if ($raw === null) return null;
    return zeroone_is_paid_status($raw) ? 'APPROVED' : $raw;
}

function zeroone_extract_txid($decoded) {
    $tx = extract_transaction_object($decoded);
    foreach (array('uid', 'id', 'transaction_uid', 'transaction_id') as $k) {
        if (isset($tx[$k]) && trim((string)$tx[$k]) !== '') return (string)$tx[$k];
        if (isset($decoded[$k]) && trim((string)$decoded[$k]) !== '') return (string)$decoded[$k];
    }
    return null;
}

function zeroone_extract_status($decoded) {
    $tx = extract_transaction_object($decoded);
    if (isset($tx['status']))      return $tx['status'];
    if (isset($decoded['status'])) return $decoded['status'];
    return null;
}

function zeroone_extract_paid_at($tx) {
    foreach (array('date_approved','approved_at','paid_at','payed_at','paidAt','payedAt') as $k) {
        if (isset($tx[$k]) && trim((string)$tx[$k]) !== '') return $tx[$k];
    }
    return null;
}

/**
 * Extrai code (copia e cola), base64 e/ou image url do PIX, varrendo a resposta
 * recursivamente (a ZeroOnePay pode aninhar em data / pix / charge / payment).
 */
function zeroone_extract_pix($decoded) {
    $codeKeys = array(
        'pix_qr_code','pix_code','pix_emv','pix_copia_cola','pix_payload','copy_paste','copia_cola',
        'emv','qr_code','qrcode','qr_code_text','brcode','br_code','payload','copypaste','copy_and_paste'
    );
    $b64Keys  = array('pix_qr_code_base64','qr_code_base64','qrcode_base64','pix_base64','qr_code_image_base64','base64_image');
    $imgKeys  = array('pix_qr_code_url','qr_code_url','pix_qr_code_image_url','qrcode_image_url','pix_qr_code_image','qr_code_image_url','qr_code_image');

    $found = array('code' => null, 'base64' => null, 'image' => null);

    $walk = function ($node) use (&$walk, &$found, $codeKeys, $b64Keys, $imgKeys) {
        if (!is_array($node)) return;
        foreach ($node as $k => $v) {
            if (is_array($v)) { $walk($v); continue; }
            if (!is_string($v) && !is_numeric($v)) continue;
            $lk = strtolower((string)$k);
            $sv = (string)$v;
            if ($sv === '') continue;
            if (in_array($lk, $b64Keys, true)) {
                if ($found['base64'] === null) $found['base64'] = $sv;
            } elseif (in_array($lk, $imgKeys, true)) {
                if ($found['image'] === null) $found['image'] = $sv;
            } elseif (in_array($lk, $codeKeys, true)) {
                // valores http* sao imagem (url), nao o copia-e-cola
                if (stripos($sv, 'http') === 0) {
                    if ($found['image'] === null) $found['image'] = $sv;
                } elseif (stripos($sv, 'data:image') === 0) {
                    if ($found['base64'] === null) $found['base64'] = $sv;
                } elseif ($found['code'] === null) {
                    $found['code'] = $sv;
                }
            }
        }
    };
    $walk($decoded);
    return $found;
}

// Erros ZeroOnePay: {"error":{"message":"...","details":{campo:[msgs]}}}
function zeroone_error_message($decoded, $fallback) {
    if (!is_array($decoded)) return $fallback;
    if (isset($decoded['error']) && is_array($decoded['error'])) {
        if (!empty($decoded['error']['message'])) return (string)$decoded['error']['message'];
        if (isset($decoded['error']['details']) && is_array($decoded['error']['details'])) {
            $first = reset($decoded['error']['details']);
            if (is_array($first)) $first = reset($first);
            if (is_string($first) && trim($first) !== '') return $first;
        }
    }
    if (isset($decoded['error']) && is_string($decoded['error']) && trim($decoded['error']) !== '') return (string)$decoded['error'];
    if (isset($decoded['message']) && trim((string)$decoded['message']) !== '') return (string)$decoded['message'];
    return $fallback;
}

// =============================================================================
// CACHE DE STATUS via WEBHOOK
// =============================================================================
function cache_dir() {
    // 1) .private/cache/ (ja bloqueado por .htaccess)  2) fallback /tmp
    $dir = __DIR__ . '/.private/cache';
    if (!is_dir($dir)) {
        @mkdir($dir, 0775, true);
    }
    if (is_dir($dir) && is_writable($dir)) {
        return $dir;
    }
    $tmp = sys_get_temp_dir() . '/funil_brasil_2026_cache';
    if (!is_dir($tmp)) @mkdir($tmp, 0775, true);
    return $tmp;
}

function cache_filename($txid) {
    $safe = preg_replace('/[^A-Za-z0-9_\-]/', '_', (string)$txid);
    if ($safe === '') $safe = 'unknown';
    return cache_dir() . '/tx_' . $safe . '.json';
}

function write_status_cache($txid, $data) {
    $file = cache_filename($txid);
    $data['_cached_at'] = date('c');
    @file_put_contents($file, json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), LOCK_EX);
    @error_log('[cache] wrote ' . $file . ' status=' . (isset($data['status']) ? $data['status'] : ''));
}

function read_status_cache($txid) {
    $file = cache_filename($txid);
    if (!is_file($file)) return null;
    $raw = @file_get_contents($file);
    if ($raw === false || trim($raw) === '') return null;
    $data = json_decode($raw, true);
    if (!is_array($data)) return null;
    return $data;
}

/**
 * Confere o token do postback quando ZEROONE_WEBHOOK_TOKEN estiver configurado.
 * Aceita header, query string ou campo `token` no body. NAO e mais eliminatorio:
 * serve apenas de sinal de confianca quando a re-consulta na API falhar
 * (a ZeroOne nao documenta como transmite o token do webhook).
 */
function zeroone_webhook_token_ok($payload = null) {
    if (!defined('ZEROONE_WEBHOOK_TOKEN') || trim(ZEROONE_WEBHOOK_TOKEN) === '') return true;

    $expected = trim(ZEROONE_WEBHOOK_TOKEN);
    $candidates = array();
    foreach (array('HTTP_X_WEBHOOK_TOKEN', 'HTTP_X_ZEROONE_TOKEN', 'HTTP_X_API_TOKEN', 'HTTP_AUTHORIZATION') as $h) {
        if (!empty($_SERVER[$h])) $candidates[] = preg_replace('/^Bearer\s+/i', '', trim($_SERVER[$h]));
    }
    if (!empty($_GET['token'])) $candidates[] = trim($_GET['token']);
    if (is_array($payload)) {
        foreach (array('token', 'webhook_token') as $k) {
            if (!empty($payload[$k]) && is_string($payload[$k])) $candidates[] = trim($payload[$k]);
        }
    }

    foreach ($candidates as $c) {
        if (hash_equals($expected, $c)) return true;
    }
    return false;
}

function handle_zeroone_webhook($rawBody) {
    if ($rawBody === false || trim((string)$rawBody) === '') return;
    $payload = json_decode($rawBody, true);
    if (!is_array($payload)) {
        @error_log('[webhook] body nao-JSON, ignorando');
        return;
    }

    // A ZeroOnePay pode envelopar a transacao em `data` / `transaction` e mandar
    // o status tambem no topo (evento). Olhamos os dois.
    $txObj = array();
    foreach (array('transaction', 'data') as $k) {
        if (isset($payload[$k]) && is_array($payload[$k])) { $txObj = $payload[$k]; break; }
    }
    $tx = extract_transaction_object($payload);
    if (!is_array($tx)) $tx = $payload;

    // Procura o uid: primeiro no objeto aninhado, depois no topo.
    $txid = null;
    $idKeys = array('uid', 'transaction_uid', 'id', 'transaction_id', 'transactionId', 'external_id', 'idempotency_key');
    foreach (array($txObj, $tx, $payload) as $src) {
        if (!is_array($src)) continue;
        foreach ($idKeys as $k) {
            if (isset($src[$k]) && trim((string)$src[$k]) !== '') { $txid = (string)$src[$k]; break 2; }
        }
    }
    if ($txid === null) {
        @error_log('[webhook] sem uid, payload-keys=' . implode(',', array_keys($payload)));
        return;
    }

    // ------------------------------------------------------------------
    // VERIFICACAO: o postback e so uma dica. Re-consulta a transacao na
    // API autenticada e usa o status DELA. Assim postback forjado nao
    // consegue marcar pagamento, e o token deixa de ser eliminatorio.
    // ------------------------------------------------------------------
    $verified = null;
    $uidCandidates = array();
    foreach (array($txObj, $tx, $payload) as $src) {
        if (!is_array($src)) continue;
        foreach (array('uid', 'transaction_uid', 'id', 'transaction_id', 'transactionId') as $k) {
            if (isset($src[$k]) && is_uuid($src[$k])) $uidCandidates[] = (string)$src[$k];
        }
    }
    foreach (array_unique($uidCandidates) as $uid) {
        $res = zeroone_request('GET', ZEROONE_TRANSACTIONS_PATH . '/' . rawurlencode($uid));
        if (empty($res['transport_error']) && $res['http_status'] < 400 && is_array($res['decoded'])) {
            $verified = extract_transaction_object($res['decoded']);
            $txid = isset($verified['uid']) ? (string)$verified['uid'] : $uid;
            break;
        }
        if (!empty($res['transport_error'])) break; // API fora do ar: nao adianta tentar os outros
    }

    if (is_array($verified)) {
        $status  = isset($verified['status']) ? $verified['status'] : null;
        $payedAt = zeroone_extract_paid_at($verified);
        $txObj   = $verified;
        $source  = 'webhook_verified';
    } elseif (zeroone_webhook_token_ok($payload)) {
        // API indisponivel mas token confere: confia no payload (melhor que perder o evento).
        $status = isset($txObj['status']) ? $txObj['status']
            : (isset($tx['status']) ? $tx['status']
            : (isset($payload['status']) ? $payload['status'] : null));
        $payedAt = zeroone_extract_paid_at($txObj);
        if ($payedAt === null) $payedAt = zeroone_extract_paid_at($tx);
        if ($payedAt === null) $payedAt = zeroone_extract_paid_at($payload);
        $source = 'webhook_token';
    } else {
        @error_log('[webhook] nao verificavel (API falhou/uid invalido) e token nao confere. tx=' . $txid);
        return;
    }

    // Guarda tambem external_id/idempotency_key caso o frontend polle por eles.
    $identifiers = array($txid);
    foreach (array($txObj, $tx, $payload) as $src) {
        if (!is_array($src)) continue;
        foreach (array('uid', 'id', 'external_id', 'idempotency_key') as $k) {
            if (isset($src[$k]) && trim((string)$src[$k]) !== '' && (string)$src[$k] !== $txid) {
                $identifiers[] = (string)$src[$k];
            }
        }
    }

    $cache = array(
        'id'               => $txid,
        'status'           => $status,
        'paymentMethod'    => isset($txObj['payment_method']) ? $txObj['payment_method']
            : (isset($tx['payment_method']) ? $tx['payment_method'] : null),
        'amount'           => isset($txObj['amount']) ? $txObj['amount'] : (isset($tx['amount']) ? $tx['amount'] : null),
        'payedAt'          => $payedAt,
        'createdAt'        => isset($txObj['created_at']) ? $txObj['created_at']
            : (isset($payload['created_at']) ? $payload['created_at'] : null),
        'pixInformation'   => isset($txObj['pix']) ? $txObj['pix'] : (isset($tx['pix']) ? $tx['pix'] : null),
        'errorDescription' => isset($txObj['refusal_reason']) ? $txObj['refusal_reason'] : null,
        '_source_orig'     => $source
    );

    foreach (array_unique($identifiers) as $key) {
        write_status_cache($key, $cache);
    }

    utmify_notify_status($identifiers, $status, $payedAt, 'webhook');
}

/**
 * Extrai o objeto da transacao independente de como a ZeroOnePay envelopa a
 * resposta. Aceita: objeto direto, {data: {...}}, {data: [{...}]},
 * {transaction: {...}}, ou array direto.
 */
function extract_transaction_object($decoded) {
    if (!is_array($decoded)) return array();

    // Caso 1: objeto direto.
    if (isset($decoded['uid']) || isset($decoded['status']) || isset($decoded['payment_method'])) {
        return $decoded;
    }

    // Caso 2: envelopes comuns.
    foreach (array('data', 'transaction', 'transactions', 'result', 'item') as $key) {
        if (isset($decoded[$key])) {
            $inner = $decoded[$key];
            if (is_array($inner)) {
                if (isset($inner['uid']) || isset($inner['id']) || isset($inner['status'])) return $inner;
                if (isset($inner[0]) && is_array($inner[0])) return $inner[0];
            }
        }
    }

    // Caso 3: array indexado puro no topo.
    if (isset($decoded[0]) && is_array($decoded[0])) return $decoded[0];

    return $decoded;
}

/**
 * Monta a URL publica HTTPS desta rota de webhook. Devolve null em
 * localhost/IP/HTTP (a ZeroOnePay so aceita URL publica).
 */
function zeroone_public_webhook_url() {
    $host   = isset($_SERVER['HTTP_HOST']) ? $_SERVER['HTTP_HOST'] : '';
    $scheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
    if ($scheme !== 'https' || $host === '' || stripos($host, 'localhost') !== false || filter_var($host, FILTER_VALIDATE_IP) !== false) {
        return null;
    }
    $path = isset($_SERVER['SCRIPT_NAME']) ? $_SERVER['SCRIPT_NAME'] : '/api_proxy.php';
    return $scheme . '://' . $host . $path . '?action=webhook';
}

/**
 * Chamada autenticada na ZeroOnePay. Renova o bearer token e refaz a chamada
 * uma vez se o gateway responder 401 (token expirado/rotacionado).
 */
function zeroone_request($method, $path, $payload = null, $query = array(), $isRetry = false) {
    $token = zeroone_get_access_token($isRetry);

    $url = rtrim(ZEROONE_BASE_URL, '/') . $path;
    if (!empty($query)) $url .= '?' . http_build_query($query);

    $headers = array(
        'Accept: application/json',
        'Authorization: Bearer ' . $token,
    );

    $options = array(
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HEADER         => false,
        CURLOPT_CUSTOMREQUEST  => strtoupper($method),
        CURLOPT_HTTPHEADER     => $headers,
        CURLOPT_CONNECTTIMEOUT => ZEROONE_CURL_CONNECT_TIMEOUT,
        CURLOPT_TIMEOUT        => ZEROONE_CURL_TIMEOUT,
        CURLOPT_SSL_VERIFYPEER => true,
        CURLOPT_SSL_VERIFYHOST => 2,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_USERAGENT      => 'funil-brasil-2026-proxy/1.0'
    );

    if (in_array(strtoupper($method), array('POST', 'PUT', 'PATCH'), true)) {
        $jsonPayload = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if ($jsonPayload === false) {
            send_json(array('ok' => false, 'error' => 'Falha ao serializar payload JSON.'), 400);
        }
        @error_log('[zeroone_request] ' . strtoupper($method) . ' ' . $url . ' payload=' . substr($jsonPayload, 0, 3000));
        $headers[] = 'Content-Type: application/json';
        $options[CURLOPT_HTTPHEADER] = $headers;
        $options[CURLOPT_POSTFIELDS] = $jsonPayload;
    }

    $ch = curl_init($url);
    if ($ch === false) {
        return array('http_status' => 502, 'decoded' => null, 'raw' => '', 'url' => $url, 'curl_errno' => -1, 'curl_error' => 'curl_init failed', 'transport_error' => true);
    }

    curl_setopt_array($ch, $options);
    $responseBody = curl_exec($ch);
    $curlErrno    = curl_errno($ch);
    $curlError    = curl_error($ch);
    $httpStatus   = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    curl_close($ch);

    if ($responseBody === false || $curlErrno !== 0) {
        error_log('[api_proxy] cURL falhou ' . $url . ' errno=' . $curlErrno . ' err=' . $curlError);
        return array('http_status' => 502, 'decoded' => null, 'raw' => '', 'url' => $url, 'curl_errno' => $curlErrno, 'curl_error' => $curlError, 'transport_error' => true);
    }

    // Token expirado -> limpa cache e tenta de novo (uma unica vez).
    if ($httpStatus === 401 && !$isRetry) {
        @error_log('[zeroone_request] 401 em ' . $url . ', renovando token e repetindo');
        zeroone_invalidate_token();
        return zeroone_request($method, $path, $payload, $query, true);
    }

    if ($httpStatus <= 0) $httpStatus = 502;
    $decoded = trim($responseBody) === '' ? null : json_decode($responseBody, true);
    if (json_last_error() !== JSON_ERROR_NONE) $decoded = null;

    if ($httpStatus >= 400) {
        error_log('[api_proxy] ZeroOnePay ' . $url . ' http=' . $httpStatus . ' body=' . substr((string)$responseBody, 0, 400));
    }

    return array('http_status' => $httpStatus, 'decoded' => $decoded, 'raw' => $responseBody, 'url' => $url, 'curl_errno' => 0, 'curl_error' => '', 'transport_error' => false);
}

// =============================================================================
// UTMIFY DIRECT API
// =============================================================================
// O UTMify oferece uma API REST onde o backend envia o pedido (com utm_source
// etc.) toda vez que o status muda. Sem isso, vendas geradas via API ficam com
// 'Vendas por Fonte: N/A' na dashboard. Aqui chamamos:
//   POST https://api.utmify.com.br/api-credentials/orders
//   Header: x-api-token: <token>
// Status validos: waiting_payment | paid | refused | refunded | chargedback
// Datas em UTC, formato 'Y-m-d H:i:s'. Precos em centavos (int).
// =============================================================================
/**
 * Atualiza o pedido salvo e reenvia pra UTMify quando o status muda.
 * Chamado tanto pelo webhook quanto pelo check_status (polling) — antes so o
 * webhook notificava, entao venda confirmada via polling nunca virava 'paid'
 * na UTMify. Idempotente: se o pedido ja esta no status mapeado, nao reenvia.
 */
function utmify_notify_status($identifiers, $status, $payedAt = null, $origin = '') {
    if ($status === null) return;
    try {
        $orderFound = null;
        $foundKey   = null;
        foreach (array_unique(array_filter($identifiers)) as $key) {
            $f = utmify_order_filename($key);
            if (is_file($f)) {
                $raw = @file_get_contents($f);
                if ($raw !== false) {
                    $tmp = json_decode($raw, true);
                    if (is_array($tmp)) { $orderFound = $tmp; $foundKey = $key; break; }
                }
            }
        }
        if (!$orderFound) {
            @error_log('[utmify] ' . $origin . ': pedido nao encontrado em cache para ids=' . implode(',', array_unique(array_filter($identifiers))));
            return;
        }

        $utmifyStatus = utmify_map_status($status);
        if (isset($orderFound['status']) && $orderFound['status'] === $utmifyStatus) {
            return; // ja enviado nesse status, nada a fazer
        }

        $orderFound['status'] = $utmifyStatus;
        if ($utmifyStatus === 'paid') {
            $orderFound['approvedDate'] = utmify_format_date_utc($payedAt);
        } elseif ($utmifyStatus === 'refunded') {
            $orderFound['refundedAt'] = utmify_format_date_utc();
        }

        @file_put_contents(utmify_order_filename($foundKey), json_encode($orderFound, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));
        send_utmify_order($orderFound);
    } catch (\Throwable $e) {
        @error_log('[utmify] erro no notify (' . $origin . '): ' . $e->getMessage());
    }
}

function utmify_order_filename($txid) {
    $safe = preg_replace('/[^A-Za-z0-9_\-]/', '_', (string)$txid);
    if ($safe === '') $safe = 'unknown';
    return cache_dir() . '/order_' . $safe . '.json';
}

function utmify_format_date_utc($timestampOrIso = null) {
    if ($timestampOrIso === null || $timestampOrIso === '') {
        return gmdate('Y-m-d H:i:s');
    }
    if (is_numeric($timestampOrIso)) {
        return gmdate('Y-m-d H:i:s', (int)$timestampOrIso);
    }
    $t = strtotime((string)$timestampOrIso);
    return $t ? gmdate('Y-m-d H:i:s', $t) : gmdate('Y-m-d H:i:s');
}

function utmify_map_status($gatewayStatus) {
    if (zeroone_is_paid_status($gatewayStatus)) return 'paid';
    $up = strtoupper((string)$gatewayStatus);
    if ($up === 'REFUNDED') return 'refunded';
    if (in_array($up, array('CHARGED_BACK','CHARGEDBACK','CHARGEBACK'), true)) return 'chargedback';
    if (in_array($up, array('FAILED','REFUSED','REJECTED','CANCELLED','CANCELED','EXPIRED'), true)) return 'refused';
    return 'waiting_payment';
}

/**
 * Monta o pedido no formato esperado pela UTMify e salva em arquivo (cache),
 * para ser atualizado depois no webhook. Retorna o array do pedido.
 */
function store_order_for_utmify($txid, $payload, $gatewayResponse) {
    $tracking = isset($payload['metadata']) && is_array($payload['metadata']) ? $payload['metadata'] : array();
    $customer = isset($payload['client']) && is_array($payload['client']) ? $payload['client'] : array();

    $products = array();
    if (!empty($payload['products']) && is_array($payload['products'])) {
        foreach ($payload['products'] as $p) {
            if (!is_array($p)) continue;
            $sku = isset($p['id']) ? (string)$p['id'] : 'SKU';
            $name = isset($p['name']) ? (string)$p['name'] : 'Produto';
            $qty  = isset($p['quantity']) ? (int)$p['quantity'] : 1;
            $priceCents = isset($p['price']) ? (int)round(((float)$p['price']) * 100) : 0;
            $products[] = array(
                'id'           => $sku,
                'name'         => $name,
                'planId'       => null,
                'planName'     => null,
                'quantity'     => $qty,
                'priceInCents' => $priceCents,
            );
        }
    }

    $amountCents = isset($payload['amount']) ? (int)round(((float)$payload['amount']) * 100) : 0;
    // Taxa do gateway (ZeroOnePay devolve amount_fee em centavos).
    $feeCents = 0;
    $txObj = is_array($gatewayResponse) ? extract_transaction_object($gatewayResponse) : array();
    foreach (array($txObj, is_array($gatewayResponse) ? $gatewayResponse : array()) as $src) {
        foreach (array('amount_fee','fee','feeInCents','gatewayFee','taxes','tax') as $k) {
            if (isset($src[$k]) && is_numeric($src[$k])) {
                $feeCents = (int)round((float)$src[$k]);
                break 2;
            }
        }
    }

    $order = array(
        'orderId'       => (string)$txid,
        'platform'      => 'ZeroOnePay',
        'paymentMethod' => 'pix',
        'status'        => 'waiting_payment',
        'createdAt'     => utmify_format_date_utc(),
        'approvedDate'  => null,
        'refundedAt'    => null,
        'isTest'        => false,
        'customer' => array(
            'name'     => isset($customer['name']) ? (string)$customer['name'] : '',
            'email'    => isset($customer['email']) ? (string)$customer['email'] : '',
            'phone'    => isset($customer['phone']) ? (string)$customer['phone'] : '',
            'document' => isset($customer['document']) ? (string)$customer['document'] : '',
            'country'  => 'BR',
            'ip'       => isset($tracking['ip']) ? (string)$tracking['ip'] : '',
        ),
        'products' => $products,
        'trackingParameters' => array(
            'src'          => isset($tracking['src'])          ? (string)$tracking['src']          : null,
            'sck'          => isset($tracking['sck'])          ? (string)$tracking['sck']          : null,
            'utm_source'   => isset($tracking['utm_source'])   ? (string)$tracking['utm_source']   : null,
            'utm_campaign' => isset($tracking['utm_campaign']) ? (string)$tracking['utm_campaign'] : null,
            'utm_medium'   => isset($tracking['utm_medium'])   ? (string)$tracking['utm_medium']   : null,
            'utm_content'  => isset($tracking['utm_content'])  ? (string)$tracking['utm_content']  : null,
            'utm_term'     => isset($tracking['utm_term'])     ? (string)$tracking['utm_term']     : null,
            'utm_id'       => isset($tracking['utm_id'])       ? (string)$tracking['utm_id']       : null,
            'fbc'          => isset($tracking['fbc'])          ? (string)$tracking['fbc']          : null,
            'fbp'          => isset($tracking['fbp'])          ? (string)$tracking['fbp']          : null,
        ),
        'commission' => array(
            'totalPriceInCents'    => $amountCents,
            'gatewayFeeInCents'    => $feeCents,
            'userCommissionInCents'=> max(0, $amountCents - $feeCents),
            'currency'             => 'BRL',
        ),
    );

    $file = utmify_order_filename($txid);
    @file_put_contents($file, json_encode($order, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));
    @error_log('[utmify] order salvo para tx=' . $txid . ' utm_source=' . (string)$order['trackingParameters']['utm_source']);
    return $order;
}

/**
 * Envia o pedido para a UTMify via API REST. Erros sao silenciosos
 * (apenas loga) para nao quebrar o fluxo principal de criacao do PIX.
 */
function send_utmify_order($order) {
    if (!defined('UTMIFY_API_URL') || !defined('UTMIFY_API_TOKEN') || trim(UTMIFY_API_TOKEN) === '') {
        @error_log('[utmify] token nao configurado, pulando envio (orderId=' . (isset($order['orderId']) ? $order['orderId'] : '?') . ')');
        return array('skipped' => true, 'reason' => 'no_token');
    }

    $json = json_encode($order, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    if ($json === false) {
        @error_log('[utmify] falha ao serializar pedido');
        return array('skipped' => true, 'reason' => 'json_encode_failed');
    }

    $ch = curl_init(UTMIFY_API_URL);
    if ($ch === false) {
        return array('http_status' => 0, 'error' => 'curl_init_failed');
    }
    curl_setopt_array($ch, array(
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_POST           => true,
        CURLOPT_POSTFIELDS     => $json,
        CURLOPT_HTTPHEADER     => array(
            'Content-Type: application/json',
            'Accept: application/json',
            'x-api-token: ' . UTMIFY_API_TOKEN,
        ),
        CURLOPT_TIMEOUT        => 15,
        CURLOPT_CONNECTTIMEOUT => 5,
        CURLOPT_SSL_VERIFYPEER => true,
        CURLOPT_SSL_VERIFYHOST => 2,
        CURLOPT_USERAGENT      => 'funil-brasil-2026-utmify/1.0',
    ));
    $body = curl_exec($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    $err  = curl_error($ch);
    curl_close($ch);
    @error_log('[utmify] POST status=' . (isset($order['status']) ? $order['status'] : '?')
        . ' orderId=' . (isset($order['orderId']) ? $order['orderId'] : '?')
        . ' http=' . $code
        . ' body=' . substr((string)$body, 0, 500)
        . ($err !== '' ? ' err=' . $err : ''));
    return array('http_status' => $code, 'body' => $body, 'error' => $err);
}

// =============================================================================
// HELPERS
// =============================================================================
function send_json($payload, $statusCode = 200) {
    while (ob_get_level() > 0) @ob_end_clean();
    if (!headers_sent()) {
        header('Content-Type: application/json; charset=utf-8');
        http_response_code($statusCode);
    }
    echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}
