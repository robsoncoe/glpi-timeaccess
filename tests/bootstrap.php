<?php

/**
 * -------------------------------------------------------------------------
 * TimeAccess - plugin para GLPI
 * Inicialização comum dos testes de segurança, falha e datas.
 * -------------------------------------------------------------------------
 *
 * ATENÇÃO: use SOMENTE em ambiente de testes. Os testes criam chamados e agendamentos
 * e alteram a configuração do plugin.
 *
 * Uso:  php plugins/timeaccess/tests/<teste>.php --ambiente-de-teste <raiz_do_glpi>
 *
 * As sessões dos usuários de teste (glpi, tech, normal, post-only) são abertas pelo nome,
 * sem senha: só funciona pela linha de comando, onde quem executa já tem acesso total ao servidor.
 * @license   GPLv2+ https://www.gnu.org/licenses/gpl-2.0.html
 * -------------------------------------------------------------------------
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit(1);
}

$ta_args = array_values(array_diff(array_slice($argv, 1), ['--ambiente-de-teste']));
if (!in_array('--ambiente-de-teste', $argv, true) || count($ta_args) < 1) {
    fwrite(STDERR, "ATENÇÃO: este teste cria dados e altera a configuração do plugin. Use somente em ambiente de testes.\n");
    fwrite(STDERR, 'Uso: php ' . basename($argv[0]) . " --ambiente-de-teste <raiz_do_glpi>\n");
    exit(2);
}

$ta_root = rtrim($ta_args[0], '/');
chdir($ta_root);
require_once $ta_root . '/vendor/autoload.php';
(new \Glpi\Kernel\Kernel())->boot();

// Sem isso, session_regenerate_id() falha depois do primeiro echo ("headers already sent")
ob_start();

/**
 * Abre a sessão do GLPI como o usuário informado (sem senha, somente pela linha de comando).
 */
function ta_login(string $name, ?int $profiles_id = null): bool
{
    if (session_status() !== PHP_SESSION_ACTIVE) {
        @session_start();
    }
    $_SESSION = [];
    $auth = new Auth();
    $auth->user = new User();
    if (!$auth->user->getFromDBbyName($name)) {
        return false;
    }
    $auth->auth_succeded = true;
    Session::init($auth);
    if ($profiles_id !== null) {
        Session::changeProfile($profiles_id);
    }
    Session::loadLanguage('pt_BR');
    return (int) Session::getLoginUserID() === (int) $auth->user->getID();
}
