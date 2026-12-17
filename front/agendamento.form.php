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

/**
 * Repassa somente os campos que o formulário pode alterar (lista fechada).
 * Campos de controle (status, chamado de revogação, entidade, autor...) nunca vêm do POST.
 *
 * @param string[] $extras
 *
 * @return array<string, mixed>
 */
$filtrar = static function (array $post, array $extras): array {
    return array_intersect_key($post, array_flip(array_merge(Agendamento::CAMPOS_EDITAVEIS, $extras)));
};

if (isset($_POST['add'])) {
    $input = $filtrar($_POST, ['tickets_id']);
    $agendamento->check(-1, CREATE, $input);
    $agendamento->add($input);
    Html::back();
} elseif (isset($_POST['update'])) {
    // Motivo e chamado da solicitação: exigidos quando a data início ou fim muda
    $input = $filtrar($_POST, ['id', '_motivo_alteracao', '_chamado_solicitacao']);
    $agendamento->check((int) ($input['id'] ?? 0), UPDATE);
    $agendamento->update($input);
    Html::back();
} elseif (isset($_POST['purge'])) {
    $agendamento->check((int) ($_POST['id'] ?? 0), PURGE);
    $tickets_id = (int) $agendamento->fields['tickets_id'];
    // Excluir um agendamento pendente exige motivo (registrado no chamado de origem)
    $agendamento->delete([
        'id'                => $agendamento->getID(),
        '_motivo_alteracao' => $_POST['_motivo_alteracao'] ?? '',
    ], true);
    if ($agendamento->getFromDB($agendamento->getID())) {
        // Não excluído (ex.: sem motivo): volta ao formulário com a mensagem
        Html::back();
    }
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
