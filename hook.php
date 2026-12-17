<?php

/**
 * -------------------------------------------------------------------------
 * TimeAccess - plugin para GLPI
 * -------------------------------------------------------------------------
 * @license   GPLv2+ https://www.gnu.org/licenses/gpl-2.0.html
 * -------------------------------------------------------------------------
 */

use GlpiPlugin\Timeaccess\Agendamento;
use GlpiPlugin\Timeaccess\Config;

/**
 * Instalação do plugin.
 */
function plugin_timeaccess_install(): bool
{
    /** @var \DBmysql $DB */
    global $DB;

    $migration = new Migration(PLUGIN_TIMEACCESS_VERSION);

    $charset   = DBConnection::getDefaultCharset();
    $collation = DBConnection::getDefaultCollation();
    $sign      = DBConnection::getDefaultPrimaryKeySignOption();

    $table = Agendamento::getTable();
    if (!$DB->tableExists($table)) {
        $DB->doQuery(
            "CREATE TABLE `$table` (
                `id` int {$sign} NOT NULL AUTO_INCREMENT,
                `tickets_id` int {$sign} NOT NULL DEFAULT '0' COMMENT 'Chamado de origem (liberação)',
                `entities_id` int {$sign} NOT NULL DEFAULT '0',
                `login_usuario` varchar(255) NOT NULL DEFAULT '',
                `users_id_usuario` int {$sign} NOT NULL DEFAULT '0',
                `begin_date` date DEFAULT NULL,
                `end_date` date DEFAULT NULL,
                `grupo_sharepoint` varchar(255) NOT NULL DEFAULT '',
                `caixa_compartilhada` varchar(255) NOT NULL DEFAULT '',
                `comment` text,
                `status` tinyint NOT NULL DEFAULT '1',
                `tickets_id_revogacao` int {$sign} NOT NULL DEFAULT '0' COMMENT 'Chamado de revogação gerado',
                `date_revogacao` timestamp NULL DEFAULT NULL,
                `users_id` int {$sign} NOT NULL DEFAULT '0' COMMENT 'Quem registrou',
                `date_creation` timestamp NULL DEFAULT NULL,
                `date_mod` timestamp NULL DEFAULT NULL,
                PRIMARY KEY (`id`),
                KEY `tickets_id` (`tickets_id`),
                KEY `entities_id` (`entities_id`),
                KEY `users_id_usuario` (`users_id_usuario`),
                KEY `status_end_date` (`status`, `end_date`),
                KEY `tickets_id_revogacao` (`tickets_id_revogacao`),
                KEY `users_id` (`users_id`),
                KEY `date_creation` (`date_creation`),
                KEY `date_mod` (`date_mod`)
            ) ENGINE=InnoDB DEFAULT CHARSET={$charset} COLLATE={$collation} ROW_FORMAT=DYNAMIC;"
        );
    }

    // Colunas padrão da lista Assistência > Agendamento de acessos
    if (countElementsInTable('glpi_displaypreferences', ['itemtype' => Agendamento::class, 'users_id' => 0]) === 0) {
        // 8 = chamado de origem, 3/4 = datas, 5 = grupo SharePoint, 6 = caixa, 7 = status,
        // 9 = chamado de revogação, 14 = status do chamado de revogação
        foreach ([8, 3, 4, 5, 6, 7, 9, 14] as $rank => $num) {
            $DB->insert('glpi_displaypreferences', [
                'itemtype'  => Agendamento::class,
                'num'       => $num,
                'rank'      => $rank + 1,
                'users_id'  => 0,
                'interface' => 'central',
            ]);
        }
    }

    Config::install();

    // Ação automática: roda a cada hora, somente dentro do horário configurado (padrão 08h-12h)
    CronTask::register(
        Agendamento::class,
        'gerarRevogacoes',
        HOUR_TIMESTAMP,
        [
            'state'   => CronTask::STATE_WAITING,
            'hourmin' => Config::HORA_INICIO_PADRAO,
            'hourmax' => Config::HORA_FIM_PADRAO,
            'comment' => 'Gera os chamados de revogação dos agendamentos de acesso',
        ]
    );

    $migration->executeMigration();

    return true;
}

/**
 * Desinstalação do plugin: remove a tabela, a configuração e a ação automática.
 */
function plugin_timeaccess_uninstall(): bool
{
    /** @var \DBmysql $DB */
    global $DB;

    $table = Agendamento::getTable();
    if ($DB->tableExists($table)) {
        $DB->dropTable($table);
    }

    $DB->delete('glpi_logs', ['itemtype' => Agendamento::class]);
    $DB->delete('glpi_displaypreferences', ['itemtype' => Agendamento::class]);

    Config::uninstall();
    CronTask::unregister('timeaccess');

    return true;
}
