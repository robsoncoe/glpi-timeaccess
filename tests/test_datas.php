<?php
/**
 * Testa o motivo obrigatório ao alterar o agendamento (login, datas, grupo, caixa) ou excluí-lo. SOMENTE em ambiente de testes.
 * Uso: php plugins/timeaccess/tests/test_datas.php --ambiente-de-teste <raiz_do_glpi>
 */
require __DIR__ . '/bootstrap.php';

use GlpiPlugin\Timeaccess\Agendamento;
use GlpiPlugin\Timeaccess\Config;

$ok = 0; $fail = 0;
function check($cond, $msg) { global $ok, $fail; if ($cond) { $ok++; echo "  [OK]    $msg\n"; } else { $fail++; echo "  [FALHA] $msg\n"; } }
function info(string $m): void { echo "     $m\n"; }
function ag(int $id): array { $a = new Agendamento(); $a->getFromDB($id); return $a->fields; }
function fus(int $t): array {
    global $DB;
    return iterator_to_array($DB->request(['FROM' => 'glpi_itilfollowups', 'WHERE' => ['itemtype' => Ticket::class, 'items_id' => $t], 'ORDER' => 'id ASC']), false);
}
$d = fn ($n) => date('Y-m-d', strtotime("$n days"));

ta_login('glpi') or exit("login falhou\n");
Config::save(['modo_categorias' => Config::MODO_TODAS]);
$tech = new User(); $tech->getFromDBbyName('tech');
$atrib = fn ($uid) => ['assign' => [['itemtype' => User::class, 'items_id' => $uid, 'use_notification' => 0, 'alternative_email' => '']]];

// Chamado de liberação atribuído ao tech e já solucionado; chamado de prorrogação também do tech; um chamado que ele não vê
$t_origem = (int) (new Ticket())->add(['name' => '[DATAS] liberação', 'content' => 'x', 'entities_id' => 0, '_actors' => $atrib($tech->getID())]);
$t_pedido = (int) (new Ticket())->add(['name' => '[DATAS] pedido de prorrogação', 'content' => 'x', 'entities_id' => 0, '_actors' => $atrib($tech->getID())]);
$t_oculto = (int) (new Ticket())->add(['name' => '[DATAS] chamado de outra fila', 'content' => 'x', 'entities_id' => 0, '_actors' => $atrib(2)]);
$id = (int) (new Agendamento())->add(['tickets_id' => $t_origem, 'login_usuario' => 'maria.prorroga', 'begin_date' => $d(-10), 'end_date' => $d(5),
    'grupo_sharepoint' => 'SP-TESTE', 'caixa_compartilhada' => '']);
(new Ticket())->update(['id' => $t_origem, 'status' => CommonITILObject::SOLVED]);
$fim_original = ag($id)['end_date'];
info("origem $t_origem (solucionado) / pedido $t_pedido / oculto $t_oculto / agendamento $id, fim $fim_original");

ta_login('tech') or exit("login tech falhou\n");
info('perfil: ' . $_SESSION['glpiactiveprofile']['name']);
$a = new Agendamento();
check($a->can($id, UPDATE), 'tech pode editar o agendamento');

echo "\n== Sem motivo\n";
$n = count(fus($t_origem));
(new Agendamento())->update(['id' => $id, 'end_date' => $d(35)]);
check(ag($id)['end_date'] === $fim_original, 'data fim NÃO mudou sem motivo');
check(count(fus($t_origem)) === $n, 'nenhum acompanhamento criado');
(new Agendamento())->update(['id' => $id, 'end_date' => $d(35), '_motivo_alteracao' => "   \n  "]);
check(ag($id)['end_date'] === $fim_original, 'motivo só com espaços também é recusado');

echo "\n== Motivo curto (\"OK\") é aceito\n";
(new Agendamento())->update(['id' => $id, 'end_date' => $d(35), '_motivo_alteracao' => 'OK']);
check(ag($id)['end_date'] === $d(35), 'data fim alterada para ' . $d(35));
$todos = fus($t_origem);
$ultimo = end($todos);
$txt = html_entity_decode(strip_tags(str_replace('<br>', ' / ', $ultimo['content'])));
info('acompanhamento: ' . $txt);
check(count($todos) === $n + 1, 'um acompanhamento no chamado de origem');
check((int) $ultimo['is_private'] === 1 && (int) $ultimo['users_id'] === $tech->getID(), 'privado e com o autor = tech');
check(str_contains($txt, 'Motivo: OK') && str_contains($txt, getUserName($tech->getID())), 'mostra o motivo e quem alterou');
$tk = new Ticket(); $tk->getFromDB($t_origem);
check((int) $tk->fields['status'] === CommonITILObject::SOLVED, 'chamado de origem NÃO foi reaberto');

echo "\n== Com chamado da solicitação\n";
(new Agendamento())->update(['id' => $id, 'end_date' => $d(65), '_motivo_alteracao' => 'Prorrogação pedida pela chefia', '_chamado_solicitacao' => $t_pedido]);
check(ag($id)['end_date'] === $d(65), 'data fim alterada para ' . $d(65));
$ligados = countElementsInTable('glpi_tickets_tickets', ['OR' => [
    ['tickets_id_1' => $t_origem, 'tickets_id_2' => $t_pedido], ['tickets_id_1' => $t_pedido, 'tickets_id_2' => $t_origem]]]);
check($ligados === 1, 'chamado da solicitação relacionado ao de origem');
$todos = fus($t_origem); $ultimo = end($todos);
check(str_contains(strip_tags($ultimo['content']), (string) $t_pedido), 'acompanhamento cita o chamado da solicitação');
(new Agendamento())->update(['id' => $id, 'begin_date' => $d(-9), '_motivo_alteracao' => 'ajuste', '_chamado_solicitacao' => $t_pedido]);
check(countElementsInTable('glpi_tickets_tickets', ['OR' => [
    ['tickets_id_1' => $t_origem, 'tickets_id_2' => $t_pedido], ['tickets_id_1' => $t_pedido, 'tickets_id_2' => $t_origem]]]) === 1, 'não duplica o relacionamento');

echo "\n== Chamado da solicitação que o técnico não pode ver\n";
(new Agendamento())->update(['id' => $id, 'end_date' => $d(90), '_motivo_alteracao' => 'x', '_chamado_solicitacao' => $t_oculto]);
check(ag($id)['end_date'] === $d(65), 'alteração recusada');
(new Agendamento())->update(['id' => $id, 'end_date' => $d(90), '_motivo_alteracao' => 'x', '_chamado_solicitacao' => 999999]);
check(ag($id)['end_date'] === $d(65), 'chamado inexistente também é recusado');

echo "\n== Sem mudança nos campos sensíveis\n";
$n = count(fus($t_origem));
(new Agendamento())->update(['id' => $id, 'comment' => 'só o comentário']);
check(ag($id)['comment'] === 'só o comentário', 'comentário alterado sem pedir motivo');
(new Agendamento())->update(['id' => $id, 'comment' => 'outro', '_mudancas' => ['end_date' => ['2000-01-01', '2099-01-01']], '_motivo_alteracao' => 'falso']);
check(count(fus($t_origem)) === $n, 'nenhum acompanhamento (nem com "_mudancas" forjado)');

echo "\n== Login, grupo e caixa também exigem motivo\n";
(new Agendamento())->update(['id' => $id, 'grupo_sharepoint' => 'SP-TROCADO']);
check(ag($id)['grupo_sharepoint'] === 'SP-TESTE', 'grupo NÃO muda sem motivo');
(new Agendamento())->update(['id' => $id, 'login_usuario' => 'outra.pessoa']);
check(ag($id)['login_usuario'] === 'maria.prorroga', 'login NÃO muda sem motivo');
(new Agendamento())->update(['id' => $id, 'end_date' => $d(70), '_motivo_alteracao' => ['vetor']]);
check(ag($id)['end_date'] === $d(65), 'motivo que não é texto é recusado');
(new Agendamento())->update(['id' => $id, 'end_date' => $d(70), '_motivo_alteracao' => 'x', '_chamado_solicitacao' => ['1']]);
check(ag($id)['end_date'] === $d(65), 'chamado da solicitação que não é número é recusado');
(new Agendamento())->update(['id' => $id, 'grupo_sharepoint' => 'SP-NOVO', 'caixa_compartilhada' => 'caixa@x', '_motivo_alteracao' => 'Grupo renomeado no AD']);
$f = ag($id);
check($f['grupo_sharepoint'] === 'SP-NOVO' && $f['caixa_compartilhada'] === 'caixa@x', 'grupo e caixa alterados com motivo');
$todos = fus($t_origem); $ultimo = end($todos);
$txt = html_entity_decode(strip_tags(str_replace('<br>', ' / ', $ultimo['content'])));
info('acompanhamento: ' . $txt);
check(str_contains($txt, 'SP-TESTE → SP-NOVO') && str_contains($txt, '- → caixa@x') && str_contains($txt, 'Motivo: Grupo renomeado no AD'), 'acompanhamento mostra o antes e depois de cada campo');

echo "\n== Exclusão de agendamento pendente\n";
$n = count(fus($t_origem));
(new Agendamento())->delete(['id' => $id], true);
check(ag($id) !== [], 'NÃO exclui sem motivo');
(new Agendamento())->delete(['id' => $id, '_motivo_alteracao' => 'Usuário desligado; acesso removido manualmente'], true);
check(ag($id) === [], 'exclui com motivo');
$todos = fus($t_origem); $ultimo = end($todos);
$txt = html_entity_decode(strip_tags(str_replace('<br>', ' / ', $ultimo['content'])));
info('acompanhamento: ' . $txt);
check(count($todos) === $n + 1 && str_contains($txt, 'excluído por') && str_contains($txt, 'Motivo: Usuário desligado') && (int) $ultimo['users_id'] === $tech->getID(), 'acompanhamento da exclusão com autor e motivo');
$tk = new Ticket(); $tk->getFromDB($t_origem);
check((int) $tk->fields['status'] === CommonITILObject::SOLVED, 'chamado de origem continua solucionado');

echo "\n== Telas e ação em massa\n";
ta_login('tech');
$id = (int) (new Agendamento())->add(['tickets_id' => $t_origem, 'login_usuario' => 'tela', 'begin_date' => $d(0), 'end_date' => $d(9), 'grupo_sharepoint' => 'SP']);
$a = new Agendamento(); $a->getFromDB($id);
ob_start(); $a->showForm($id); $html = ob_get_clean();
check(str_contains($html, '_motivo_alteracao') && str_contains($html, '_chamado_solicitacao'), 'formulário tem os campos de motivo e chamado da solicitação');
$opcoes = array_column(array_filter($a->rawSearchOptions(), fn ($o) => isset($o['field'])), null, 'field');
check(($opcoes['begin_date']['massiveaction'] ?? true) === false && ($opcoes['end_date']['massiveaction'] ?? true) === false, 'datas fora da ação em massa');

echo "\nResultado: $ok OK, $fail falha(s)\n";
ob_end_flush();
exit($fail > 0 ? 1 : 0);
