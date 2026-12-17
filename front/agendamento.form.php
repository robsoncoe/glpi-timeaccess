<?php

/**
 * -------------------------------------------------------------------------
 * TimeAccess - plugin para GLPI
 * -------------------------------------------------------------------------
 * @license   GPLv2+ https://www.gnu.org/licenses/gpl-2.0.html
 * -------------------------------------------------------------------------
 */

use GlpiPlugin\Timeaccess\Agendamento;

Session::checkLoginUser();

$agendamento = new Agendamento();

if (isset($_POST['add'])) {
    $agendamento->check(-1, CREATE, $_POST);
    $agendamento->add($_POST);
    Html::back();
} elseif (isset($_POST['update'])) {
    $agendamento->check((int) $_POST['id'], UPDATE);
    $agendamento->update($_POST);
    Html::back();
} elseif (isset($_POST['purge'])) {
    $agendamento->check((int) $_POST['id'], PURGE);
    $tickets_id = (int) $agendamento->fields['tickets_id'];
    $agendamento->delete($_POST, true);
    Html::redirect(Ticket::getFormURLWithID($tickets_id));
}

$id = (int) ($_GET['id'] ?? 0);
if ($id <= 0) {
    // Agendamentos são criados somente pela aba do chamado
    Html::redirect(Agendamento::getSearchURL());
}

Html::header(Agendamento::getTabLabel(), '', 'helpdesk', Agendamento::class);
$agendamento->display(['id' => $id]);
Html::footer();
