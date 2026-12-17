<?php

/**
 * -------------------------------------------------------------------------
 * TimeAccess - plugin para GLPI
 * -------------------------------------------------------------------------
 * @license   GPLv2+ https://www.gnu.org/licenses/gpl-2.0.html
 * -------------------------------------------------------------------------
 */

use Glpi\Application\View\TemplateRenderer;
use Glpi\Exception\Http\AccessDeniedHttpException;
use GlpiPlugin\Timeaccess\Agendamento;

Session::checkRightsOr('ticket', [Ticket::READALL, Ticket::READMY, Ticket::READGROUP, Ticket::READASSIGN, UPDATE]);

// Perfis fora da lista configurada (e a interface simplificada) não veem a lista nem os contadores
if (!Agendamento::canView()) {
    throw new AccessDeniedHttpException();
}

Html::header(Agendamento::getTabLabel(), '', 'helpdesk', Agendamento::class);

// Atalhos para a gestão: aguardando data fim / concluídos / todos
TemplateRenderer::getInstance()->display('@timeaccess/filtros_rapidos.html.twig', [
    'filtros' => Agendamento::getFiltrosRapidos(),
]);

Search::show(Agendamento::class);
Html::footer();
