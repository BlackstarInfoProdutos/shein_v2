<?php
/**
 * Credenciais DirectPag.
 *
 * SEM SEGREDOS NESTE ARQUIVO (em producao). O token vive em variavel de
 * ambiente DIRECTPAG_API_TOKEN (host/Apache/CLI). Este arquivo faz a ponte
 * ambiente -> constantes, igual ao padrao Kupfy/UTMify.
 *
 * Variaveis de ambiente suportadas:
 *   DIRECTPAG_API_TOKEN    (obrigatorio) - api_token enviado na query string
 *   DIRECTPAG_OFFER_HASH   (obrigatorio) - offer_hash da oferta raiz do funil
 *   DIRECTPAG_PRODUCT_HASH (obrigatorio) - product_hash da oferta raiz
 */

$dp_token   = getenv('DIRECTPAG_API_TOKEN');
$dp_offer   = getenv('DIRECTPAG_OFFER_HASH');
$dp_product = getenv('DIRECTPAG_PRODUCT_HASH');

if (!defined('DIRECTPAG_API_TOKEN') && $dp_token !== false && $dp_token !== '') {
    define('DIRECTPAG_API_TOKEN', $dp_token);
}
if (!defined('DIRECTPAG_OFFER_HASH') && $dp_offer !== false && $dp_offer !== '') {
    define('DIRECTPAG_OFFER_HASH', $dp_offer);
}
if (!defined('DIRECTPAG_PRODUCT_HASH') && $dp_product !== false && $dp_product !== '') {
    define('DIRECTPAG_PRODUCT_HASH', $dp_product);
}

/**
 * (Opcional) Mapeamento de ofertas por tipo (upsell/downsell) ou por keyword
 * em products[0].id (ex.: frete SEDEX/PAC). Sobrepoe o offer_hash/product_hash
 * padrao apenas para as transacoes que casarem.
 *
 * A resolucao em api_proxy.php e:
 *   1) metadata.tipo  (ex.: 'upsell_nfe', 'downsell_iof', 'upsell_frete')
 *   2) keyword (chave maiuscula) contida em products[0].id (ex.: 'SEDEX', 'PAC')
 *   3) padrao DIRECTPAG_OFFER_HASH / DIRECTPAG_PRODUCT_HASH
 *
 * Preencha com os hashes reais das suas ofertas na DirectPag. Deixe vazio
 * para usar somente a oferta padrao.
 */
$GLOBALS['DIRECTPAG_OFFER_MAP'] = array(
    // --- Frete da camisa principal (resolvido por keyword no products[0].id) ---
    // 'SEDEX' => array('offer_hash' => '', 'product_hash' => ''),
    // 'PAC'   => array('offer_hash' => '', 'product_hash' => ''),

    // --- Upsells / downsells (resolvido por metadata.tipo) ---
    // 'upsell_iof'     => array('offer_hash' => '', 'product_hash' => ''),
    // 'downsell_iof'   => array('offer_hash' => '', 'product_hash' => ''),
    // 'upsell_nfe'     => array('offer_hash' => '', 'product_hash' => ''),
    // 'downsell_nfe'   => array('offer_hash' => '', 'product_hash' => ''),
    // 'upsell_frete'   => array('offer_hash' => '', 'product_hash' => ''),
    // 'downsell_frete' => array('offer_hash' => '', 'product_hash' => ''),
);
