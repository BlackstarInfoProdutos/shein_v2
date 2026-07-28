<?php
/**
 * Credenciais Kupfy.
 *
 * SEM SEGREDOS NESTE ARQUIVO. As chaves vivem em variaveis de ambiente
 * (host/Apache) ou em .private/.env (KUPFY_PUBLIC_KEY / KUPFY_SECRET_KEY).
 * Este arquivo apenas faz a ponte ambiente -> constantes, para compatibilidade.
 *
 * Veja .private/.env.example.
 */

$kupfy_pub = getenv('KUPFY_PUBLIC_KEY');
$kupfy_sec = getenv('KUPFY_SECRET_KEY');

if (!defined('KUPFY_PUBLIC_KEY') && $kupfy_pub !== false && $kupfy_pub !== '') {
    define('KUPFY_PUBLIC_KEY', $kupfy_pub);
}
if (!defined('KUPFY_SECRET_KEY') && $kupfy_sec !== false && $kupfy_sec !== '') {
    define('KUPFY_SECRET_KEY', $kupfy_sec);
}
