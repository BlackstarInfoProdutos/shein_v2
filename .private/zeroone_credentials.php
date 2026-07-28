<?php
/**
 * Credenciais ZeroOnePay.
 *
 * SEM SEGREDOS NESTE ARQUIVO (em producao). As credenciais vivem em variaveis
 * de ambiente (host/Apache/CLI). Este arquivo faz a ponte ambiente -> constantes,
 * igual ao padrao Kupfy/UTMify.
 *
 * Gere client_id / client_secret no /painel da ZeroOnePay:
 *   Configuracoes -> Suas Credenciais de API
 *
 * Variaveis de ambiente suportadas:
 *   ZEROONE_CLIENT_ID      (obrigatorio)
 *   ZEROONE_CLIENT_SECRET  (obrigatorio)
 *   ZEROONE_OFFER_UID      (obrigatorio) - uid da oferta raiz do funil
 *   ZEROONE_PRODUCT_UID    (opcional)    - uid do produto raiz
 *   ZEROONE_WEBHOOK_TOKEN  (opcional)    - token devolvido ao cadastrar o webhook;
 *                                          se definido, o proxy valida o postback
 *   ZEROONE_BASE_URL       (opcional)    - default https://api.zeroonepayments.com/api
 *   ZEROONE_MOCK_EMAIL_DOMAIN (opcional) - dominio usado no e-mail mock quando o
 *                                          front nao captura e-mail. Precisa ter
 *                                          registro MX ou A (a ZeroOnePay checa
 *                                          DNS). Sem isso, usa o host do funil.
 */

$zo_client_id     = getenv('ZEROONE_CLIENT_ID');
$zo_client_secret = getenv('ZEROONE_CLIENT_SECRET');
$zo_offer         = getenv('ZEROONE_OFFER_UID');
$zo_product       = getenv('ZEROONE_PRODUCT_UID');
$zo_webhook_token = getenv('ZEROONE_WEBHOOK_TOKEN');
$zo_base_url      = getenv('ZEROONE_BASE_URL');
$zo_mock_domain   = getenv('ZEROONE_MOCK_EMAIL_DOMAIN');

if (!defined('ZEROONE_CLIENT_ID') && $zo_client_id !== false && $zo_client_id !== '') {
    define('ZEROONE_CLIENT_ID', trim($zo_client_id));
}
if (!defined('ZEROONE_CLIENT_SECRET') && $zo_client_secret !== false && $zo_client_secret !== '') {
    define('ZEROONE_CLIENT_SECRET', trim($zo_client_secret));
}
if (!defined('ZEROONE_OFFER_UID') && $zo_offer !== false && $zo_offer !== '') {
    define('ZEROONE_OFFER_UID', trim($zo_offer));
}
if (!defined('ZEROONE_PRODUCT_UID') && $zo_product !== false && $zo_product !== '') {
    define('ZEROONE_PRODUCT_UID', trim($zo_product));
}
if (!defined('ZEROONE_WEBHOOK_TOKEN') && $zo_webhook_token !== false && $zo_webhook_token !== '') {
    define('ZEROONE_WEBHOOK_TOKEN', trim($zo_webhook_token));
}
if (!defined('ZEROONE_BASE_URL') && $zo_base_url !== false && $zo_base_url !== '') {
    define('ZEROONE_BASE_URL', rtrim(trim($zo_base_url), '/'));
}
if (!defined('ZEROONE_MOCK_EMAIL_DOMAIN') && $zo_mock_domain !== false && $zo_mock_domain !== '') {
    define('ZEROONE_MOCK_EMAIL_DOMAIN', trim($zo_mock_domain));
}

/**
 * (Opcional) Mapeamento de ofertas por tipo (upsell/downsell) ou por keyword
 * em products[0].id (ex.: frete SEDEX/PAC). Sobrepoe o offer_uid/product_uid
 * padrao apenas para as transacoes que casarem.
 *
 * A resolucao em api_proxy.php e:
 *   1) metadata.tipo  (ex.: 'upsell_nfe', 'downsell_iof', 'upsell_frete')
 *   2) keyword (chave maiuscula) contida em products[0].id (ex.: 'SEDEX', 'PAC')
 *   3) padrao ZEROONE_OFFER_UID / ZEROONE_PRODUCT_UID
 *
 * Preencha com os UIDs reais das suas ofertas na ZeroOnePay.
 */
$GLOBALS['ZEROONE_OFFER_MAP'] = array(
    // --- Frete da camisa principal (resolvido por keyword no products[0].id) ---
    // 'SEDEX' => array('offer_uid' => '', 'product_uid' => ''),
    // 'PAC'   => array('offer_uid' => '', 'product_uid' => ''),

    // --- Upsells / downsells (resolvido por metadata.tipo) ---
    // 'upsell_iof'     => array('offer_uid' => '', 'product_uid' => ''),
    // 'downsell_iof'   => array('offer_uid' => '', 'product_uid' => ''),
    // 'upsell_nfe'     => array('offer_uid' => '', 'product_uid' => ''),
    // 'downsell_nfe'   => array('offer_uid' => '', 'product_uid' => ''),
    // 'upsell_frete'   => array('offer_uid' => '', 'product_uid' => ''),
    // 'downsell_frete' => array('offer_uid' => '', 'product_uid' => ''),
);
