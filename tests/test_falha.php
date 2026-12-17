<?php
/**
 * Testa o status "Falha na revogação" (opção 1). SOMENTE em ambiente de testes.
 * Uso: php plugins/timeaccess/tests/test_falha.php --ambiente-de-teste <raiz_do_glpi>
 */
require __DIR__ . '/bootstrap.php';

use Glpi\Plugin\Hooks;
use GlpiPlugin\Timeaccess\Agendamento;
use GlpiPlugin\Timeaccess\Config;

$ok = 0; $fail = 0;
function check($cond, $msg) { global $ok, $fail; if ($cond) { $ok++; echo "  [OK]    $msg\n"; } else { $fail++; echo "  [FALHA] $msg\n"; } }
function info(string $m): void { echo "     $m\n"; }
function ag(int $id): array { $a = new Agendamento(); $a->getFromDB($id); return $a->fields; }
function followups(int $t): int { return countElementsInTable('glpi_itilfollowups', ['itemtype' => Ticket::class, 'items_id' => $t]); }

ta_login('glpi') or exit("login falhou\n");
Config::save(['modo_categorias' => Config::MODO_TODAS, 'deslocamento_dias' => 1, 'somente_dias_uteis' => 0, 'calendars_id' => 0, 'itilcategories_id_revogacao' => 0]);
$d = fn ($n) => date('Y-m-d', strtotime("$n days"));

echo "== Estrutura (migração 1.1.0)\n";
global $DB;
check($DB->fieldExists(Agendamento::getTable(), 'tentativas') && $DB->fieldExists(Agendamento::getTable(), 'ultimo_erro'), 'colunas tentativas e ultimo_erro existem');

// Chamado de origem já SOLUCIONADO (caso real: liberação concluída)
$t = (int) (new Ticket())->add(['name' => '[FALHA] liberação ' . date('His'), 'content' => 'x', 'entities_id' => 0,
    '_actors' => ['assign' => [['itemtype' => User::class, 'items_id' => 2, 'use_notification' => 0, 'alternative_email' => '']]]]);
$id = (int) (new Agendamento())->add(['tickets_id' => $t, 'login_usuario' => 'joao.falha', 'begin_date' => $d(-20), 'end_date' => $d(-3),
    'grupo_sharepoint' => 'SP-TESTE', 'caixa_compartilhada' => 'cx@exemplo.br']);
(new Ticket())->update(['id' => $t, 'status' => CommonITILObject::SOLVED]);
$tk = new Ticket(); $tk->getFromDB($t);
$status_origem = (int) $tk->fields['status'];
$fu_antes = followups($t);
info("chamado de origem $t com status $status_origem / agendamento $id");

// Faz o GLPI recusar a criação do chamado de revogação, com uma mensagem de erro (como um campo obrigatório faltando)
global $PLUGIN_HOOKS;
$PLUGIN_HOOKS[Hooks::PRE_ITEM_ADD]['timeaccess'][Ticket::class] = static function (CommonDBTM $item): void {
    if (str_contains((string) ($item->input['name'] ?? ''), 'joao.falha')) {
        Session::addMessageAfterRedirect('Campo obrigatório ausente: Localização', false, ERROR);
        $item->input = false;
    }
};

echo "\n== 1ª falha (execução manual)\n";
$r = Agendamento::gerarRevogacoes();
$f = ag($id);
info("cron: criados={$r['criados']} erros={$r['erros']} / " . implode(' | ', $r['mensagens']));
check((int) $f['status'] === Agendamento::STATUS_FALHA, 'status = Falha na revogação');
check((int) $f['tentativas'] === 1, 'tentativas = 1');
check(str_contains((string) $f['ultimo_erro'], 'Localização'), 'motivo gravado: ' . $f['ultimo_erro']);
check(followups($t) === $fu_antes + 1, 'um acompanhamento adicionado no chamado de origem');
$fu = $DB->request(['FROM' => 'glpi_itilfollowups', 'WHERE' => ['itemtype' => Ticket::class, 'items_id' => $t], 'ORDER' => 'id DESC', 'LIMIT' => 1])->current();
check((int) $fu['is_private'] === 1, 'acompanhamento é privado');
info('texto: ' . html_entity_decode(strip_tags(str_replace('<br>', ' / ', $fu['content']))));
$tk->getFromDB($t);
check((int) $tk->fields['status'] === $status_origem, 'chamado de origem NÃO foi reaberto (status continua ' . $status_origem . ')');
check(str_contains(implode(' ', $r['mensagens']), 'Localização'), 'motivo aparece no log da ação automática');

echo "\n== 2ª falha (execução manual)\n";
Agendamento::gerarRevogacoes();
$f = ag($id);
check((int) $f['tentativas'] === 2, 'tentativas = 2 (continua tentando)');
check(followups($t) === $fu_antes + 1, 'não repete o acompanhamento');

echo "\n== 3ª falha em modo cron (mensagem vai para o cron.log)\n";
$_SESSION['glpicronuserrunning'] = 'cron_gerarRevogacoes';
info('Session::isCron() = ' . (Session::isCron() ? 'sim' : 'não'));
Agendamento::gerarRevogacoes();
unset($_SESSION['glpicronuserrunning']);
$f = ag($id);
check((int) $f['tentativas'] === 3, 'tentativas = 3');
check(str_contains((string) $f['ultimo_erro'], 'Localização'), 'motivo capturado do cron.log: ' . $f['ultimo_erro']);

echo "\n== Lista, filtros e telas\n";
$filtros = Agendamento::getFiltrosRapidos();
$falha = array_values(array_filter($filtros, fn ($x) => !empty($x['alerta'])))[0] ?? null;
check($falha !== null && $falha['count'] >= 1, 'filtro "Falha na revogação" com contador ' . ($falha['count'] ?? '?'));
$a = new Agendamento(); $a->getFromDB($id);
check($a->canUpdateItem(), 'agendamento com falha continua editável');
ob_start(); $a->showForm($id); $html = ob_get_clean();
check(str_contains($html, 'alert-danger') && str_contains($html, 'Localização'), 'formulário mostra o alerta com o motivo');
ob_start(); Agendamento::showForTicket($tk); $html = ob_get_clean();
check(str_contains($html, 'bg-red-lt') && str_contains($html, '3 tentativas'), 'aba do chamado mostra o selo vermelho "(3 tentativas)"');
ob_start();
\Glpi\Application\View\TemplateRenderer::getInstance()->display('@timeaccess/filtros_rapidos.html.twig', ['filtros' => $filtros]);
$html = ob_get_clean();
check(str_contains($html, 'btn-outline-danger'), 'atalho da lista em vermelho');

echo "\n== Problema resolvido: próxima execução conclui\n";
unset($PLUGIN_HOOKS[Hooks::PRE_ITEM_ADD]['timeaccess'][Ticket::class]);
$r = Agendamento::gerarRevogacoes();
$f = ag($id);
check((int) $f['status'] === Agendamento::STATUS_CONCLUIDO && (int) $f['tickets_id_revogacao'] > 0, 'status = Concluído, chamado de revogação ' . $f['tickets_id_revogacao']);
check((string) $f['ultimo_erro'] === '', 'motivo limpo após o sucesso');

echo "\nResultado: $ok OK, $fail falha(s)\n";
ob_end_flush();
exit($fail > 0 ? 1 : 0);
