<?php

/**
 * -------------------------------------------------------------------------
 * TimeAccess - plugin para GLPI
 * -------------------------------------------------------------------------
 * @license   GPLv2+ https://www.gnu.org/licenses/gpl-2.0.html
 * -------------------------------------------------------------------------
 */

use GlpiPlugin\Timeaccess\Config;

Session::checkRight('config', UPDATE);

if (isset($_POST['update'])) {
    Config::save($_POST);
    Session::addMessageAfterRedirect(htmlescape(__('Configuration saved.', 'timeaccess')));
    Html::back();
}

if (isset($_POST['restaurar_modelos'])) {
    Config::save([
        'modelo_titulo'    => Config::MODELO_TITULO_PADRAO,
        'modelo_descricao' => Config::MODELO_DESCRICAO_PADRAO,
    ]);
    Session::addMessageAfterRedirect(htmlescape(__('Default texts restored.', 'timeaccess')));
    Html::back();
}

Html::header('TimeAccess', '', 'config', 'plugin');
Config::showForm();
Html::footer();
