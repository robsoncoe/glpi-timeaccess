<?php

/**
 * -------------------------------------------------------------------------
 * TimeAccess - plugin para GLPI
 * -------------------------------------------------------------------------
 * Agendamento de acessos: registra no chamado os acessos liberados por
 * tempo determinado (designações, substituições etc.) e gera
 * automaticamente o chamado de revogação após a data fim.
 * -------------------------------------------------------------------------
 * LICENÇA
 *
 * Este programa é software livre: você pode redistribuí-lo e/ou modificá-lo
 * sob os termos da GNU General Public License, conforme publicada pela
 * Free Software Foundation, na versão 2 da Licença ou (a seu critério)
 * qualquer versão posterior.
 * -------------------------------------------------------------------------
 * @license   GPLv2+ https://www.gnu.org/licenses/gpl-2.0.html
 * -------------------------------------------------------------------------
 */

use Glpi\Plugin\Hooks;
use GlpiPlugin\Timeaccess\Agendamento;
use GlpiPlugin\Timeaccess\TicketHooks;

define('PLUGIN_TIMEACCESS_VERSION', '1.1.0');

// Versão mínima do GLPI (inclusiva)
define('PLUGIN_TIMEACCESS_MIN_GLPI', '11.0.0');
// Versão máxima do GLPI (exclusiva)
define('PLUGIN_TIMEACCESS_MAX_GLPI', '11.0.99');

/**
 * Inicialização dos hooks do plugin.
 */
function plugin_init_timeaccess(): void
{
    /** @var array $PLUGIN_HOOKS */
    global $PLUGIN_HOOKS;

    $PLUGIN_HOOKS[Hooks::CSRF_COMPLIANT]['timeaccess'] = true;

    // Aba "Agendamento de acessos" no chamado (exibição conforme as categorias configuradas)
    Plugin::registerClass(Agendamento::class, ['addtabon' => [Ticket::class]]);

    // Impede mover para uma categoria sem a aba um chamado que já tem agendamento registrado
    $PLUGIN_HOOKS[Hooks::PRE_ITEM_UPDATE]['timeaccess'] = [
        Ticket::class => [TicketHooks::class, 'preItemUpdate'],
    ];

    // Antes do expurgo de um chamado: gera a revogação dos agendamentos pendentes (ou cancela o expurgo)
    $PLUGIN_HOOKS[Hooks::PRE_ITEM_PURGE]['timeaccess'] = [
        Ticket::class => [TicketHooks::class, 'preItemPurge'],
    ];

    // Depois do expurgo: os agendamentos são mantidos para auditoria (só registra no log)
    $PLUGIN_HOOKS[Hooks::ITEM_PURGE]['timeaccess'] = [
        Ticket::class => [TicketHooks::class, 'itemPurge'],
    ];

    // Página de configuração (Configurar > Plugins > TimeAccess)
    $PLUGIN_HOOKS[Hooks::CONFIG_PAGE]['timeaccess'] = 'front/config.form.php';

    // Menu Assistência > Agendamento de acessos
    if (Session::getLoginUserID() && Agendamento::canView()) {
        $PLUGIN_HOOKS[Hooks::MENU_TOADD]['timeaccess'] = [
            'helpdesk' => Agendamento::class,
        ];
    }
}

/**
 * Nome e versão do plugin.
 *
 * @return array<string, mixed>
 */
function plugin_version_timeaccess(): array
{
    return [
        'name'          => 'TimeAccess',
        'version'       => PLUGIN_TIMEACCESS_VERSION,
        'author'        => 'Robson Coe',
        'license'       => 'GPLv2+',
        'homepage'      => 'https://github.com/robsoncoe/glpi-timeaccess',
        'csp_compliant' => true,
        'requirements'  => [
            'glpi' => [
                'min' => PLUGIN_TIMEACCESS_MIN_GLPI,
                'max' => PLUGIN_TIMEACCESS_MAX_GLPI,
            ],
            'php' => [
                'min' => '8.2',
            ],
        ],
    ];
}

/**
 * Verificação de pré-requisitos antes da instalação.
 */
function plugin_timeaccess_check_prerequisites(): bool
{
    return true;
}

/**
 * Verificação de configuração.
 *
 * @param bool $verbose
 */
function plugin_timeaccess_check_config($verbose = false): bool
{
    return true;
}
