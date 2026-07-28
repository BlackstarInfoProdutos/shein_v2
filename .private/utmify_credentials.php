<?php
/**
 * Credenciais UTMify.
 *
 * SEM SEGREDOS NESTE ARQUIVO. O token vive em variaveis de ambiente
 * (host/Apache) ou em .private/.env (UTMIFY_API_TOKEN / UTMIFY_API_URL).
 * Este arquivo apenas faz a ponte ambiente -> constantes, para compatibilidade.
 *
 * Veja .private/.env.example.
 */

$utmify_token = getenv('UTMIFY_API_TOKEN');
$utmify_url   = getenv('UTMIFY_API_URL');

if (!defined('UTMIFY_API_TOKEN') && $utmify_token !== false) {
    define('UTMIFY_API_TOKEN', $utmify_token);
}
if (!defined('UTMIFY_API_URL') && $utmify_url !== false && $utmify_url !== '') {
    define('UTMIFY_API_URL', $utmify_url);
}
