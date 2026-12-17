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
use Toolbox;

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
     * Antes de expurgar um chamado: os agendamentos ainda pendentes dele têm a revogação
     * gerada agora, para que nenhum acesso liberado fique sem revogação.
     * Se alguma revogação falhar, o expurgo é cancelado.
     */
    public static function preItemPurge(CommonDBTM $item): void
    {
        if (!$item instanceof Ticket || !is_array($item->input)) {
            return;
        }

        $pendentes = countElementsInTable(Agendamento::getTable(), [
            'tickets_id' => $item->getID(),
            'status'     => Agendamento::STATUS_PENDENTES,
        ]);
        if ($pendentes === 0) {
            return;
        }

        $resultado = Agendamento::revogarPendentesDoChamado($item->getID());
        Toolbox::logInFile('timeaccess', sprintf(
            "Expurgo do chamado %d: %d chamado(s) de revogação gerado(s) antecipadamente, %d erro(s)\n",
            $item->getID(),
            $resultado['criados'],
            $resultado['erros']
        ));

        if ($resultado['criados'] > 0) {
            Session::addMessageAfterRedirect(
                htmlescape(sprintf(
                    _n(
                        '%d revocation ticket was created now because this ticket had a pending access schedule.',
                        '%d revocation tickets were created now because this ticket had pending access schedules.',
                        $resultado['criados'],
                        'timeaccess'
                    ),
                    $resultado['criados']
                )),
                false,
                WARNING
            );
        }

        if ($resultado['erros'] > 0) {
            // Cancela o expurgo: o agendamento pendente não pode se perder
            $item->input = false;
            Session::addMessageAfterRedirect(
                htmlescape(__('The ticket was not purged: it was not possible to create the revocation ticket of a pending access schedule.', 'timeaccess')),
                false,
                ERROR
            );
        }
    }

    /**
     * Quando um chamado é expurgado, os agendamentos dele são MANTIDOS (trilha de auditoria:
     * quem teve acesso, a quê e quando). Só fica registrado no log do plugin.
     */
    public static function itemPurge(CommonDBTM $item): void
    {
        if (!$item instanceof Ticket) {
            return;
        }

        $origem    = Agendamento::countForOrigin($item->getID());
        $revogacao = Agendamento::countForRevogacao($item->getID());
        if ($origem > 0 || $revogacao > 0) {
            Toolbox::logInFile('timeaccess', sprintf(
                "Chamado %d expurgado: %d agendamento(s) de origem e %d de revogação mantidos para auditoria\n",
                $item->getID(),
                $origem,
                $revogacao
            ));
        }
    }
}
