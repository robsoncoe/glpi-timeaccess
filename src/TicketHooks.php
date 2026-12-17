<?php

/**
 * -------------------------------------------------------------------------
 * TimeAccess - plugin para GLPI
 * -------------------------------------------------------------------------
 * @license   GPLv2+ https://www.gnu.org/licenses/gpl-2.0.html
 * -------------------------------------------------------------------------
 */

namespace GlpiPlugin\Timeaccess;

use CommonDBTM;
use Session;
use Ticket;

/**
 * Hooks aplicados sobre os chamados.
 */
class TicketHooks
{
    /**
     * Um chamado com agendamento registrado não pode ir para uma categoria que não exibe a aba.
     * A troca entre categorias que exibem a aba continua livre, e sem agendamento registrado
     * qualquer troca é permitida.
     */
    public static function preItemUpdate(CommonDBTM $item): void
    {
        if (!$item instanceof Ticket || !is_array($item->input)) {
            return;
        }
        if (!array_key_exists('itilcategories_id', $item->input)) {
            return;
        }

        $nova  = (int) $item->input['itilcategories_id'];
        $atual = (int) ($item->fields['itilcategories_id'] ?? 0);
        if ($nova === $atual || Config::isCategoriaPermitida($nova)) {
            return;
        }

        if (Agendamento::countForOrigin($item->getID()) > 0) {
            // Mantém a categoria atual e deixa o restante da atualização seguir normalmente
            unset($item->input['itilcategories_id']);
            Session::addMessageAfterRedirect(
                htmlescape(__('The category cannot be changed to one without the "Access schedules" tab because this ticket has access schedules registered. Remove them first.', 'timeaccess')),
                false,
                ERROR
            );
        }
    }

    /**
     * Quando um chamado é expurgado, remove os agendamentos registrados nele
     * e desfaz a referência caso ele fosse um chamado de revogação.
     */
    public static function itemPurge(CommonDBTM $item): void
    {
        /** @var \DBmysql $DB */
        global $DB;

        if (!$item instanceof Ticket) {
            return;
        }

        $DB->delete(Agendamento::getTable(), ['tickets_id' => $item->getID()]);
        $DB->update(
            Agendamento::getTable(),
            ['tickets_id_revogacao' => 0],
            ['tickets_id_revogacao' => $item->getID()]
        );
    }
}
