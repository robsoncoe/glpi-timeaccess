<?php
/**
 * Provas de conceito das falhas de segurança do TimeAccess.
 * SOMENTE em ambiente de testes (cria chamados e altera a configuração).
 * Uso: php plugins/timeaccess/tests/test_seguranca.php --ambiente-de-teste <raiz_do_glpi>
 */
require __DIR__ . '/bootstrap.php';

use GlpiPlugin\Timeaccess\Agendamento;
use GlpiPlugin\Timeaccess\Config;

global $DB;
$vuln = 0; $seguro = 0;
// "VULNERÁVEL" = a falha foi reproduzida; "PROTEGIDO" = o ataque não funcionou
function prova(bool $falha_reproduzida, string $msg): void
{
    global $vuln, $seguro;
    if ($falha_reproduzida) { $vuln++; echo "  [VULNERÁVEL] $msg\n"; } else { $seguro++; echo "  [PROTEGIDO]  $msg\n"; }
}
function info(string $msg): void { echo "     $msg\n"; }
function agend(int $id): array { $a = new Agendamento(); $a->getFromDB($id); return $a->fields; }

$d = fn ($n) => date('Y-m-d', strtotime("$n days"));
$sufixo = date('His');

// ------------------------------------------------------------------ preparação (admin)
ta_login('glpi') or exit("login glpi falhou\n");
Config::save(['modo_categorias' => Config::MODO_TODAS, 'deslocamento_dias' => 1, 'somente_dias_uteis' => 0, 'calendars_id' => 0]);

$normal = new User(); $normal->getFromDBbyName('normal');
$postonly = new User(); $postonly->getFromDBbyName('post-only');
$mk = function (string $nome, int $requerente) {
    return (int) (new Ticket())->add([
        'name' => $nome, 'content' => 'Teste de segurança TimeAccess', 'entities_id' => 0,
        '_actors' => [
            'requester' => [['itemtype' => User::class, 'items_id' => $requerente, 'use_notification' => 0, 'alternative_email' => '']],
            // Atribuído ao glpi: sai do status "Novo", então o tech não o vê por READNEWTICKET
            'assign'    => [['itemtype' => User::class, 'items_id' => 2, 'use_notification' => 0, 'alternative_email' => '']],
        ],
    ]);
};
$base = fn (int $t, string $login, int $fim) => [
    'tickets_id' => $t, 'login_usuario' => $login, 'begin_date' => $d(-30), 'end_date' => $d($fim),
    'grupo_sharepoint' => 'SP-SEGREDO-' . $login, 'caixa_compartilhada' => "$login@exemplo.br", 'comment' => 'dado sensível',
];

$t1 = $mk("[SEC] chamado 1 $sufixo", $normal->getID());
$t2 = $mk("[SEC] chamado 2 lixeira $sufixo", $normal->getID());
$t3 = $mk("[SEC] chamado 3 expurgo $sufixo", $normal->getID());
$t4 = $mk("[SEC] chamado 4 solicitante $sufixo", $postonly->getID());

$a_bypass = (int) (new Agendamento())->add($base($t1, 'alvo.bypass', -3));   // já venceu
$a_lixo   = (int) (new Agendamento())->add($base($t2, 'alvo.lixeira', -3));  // já venceu
$a_purge  = (int) (new Agendamento())->add($base($t3, 'alvo.expurgo', 10));  // ainda vai vencer
$a_solic  = (int) (new Agendamento())->add($base($t4, 'alvo.solicitante', 10));
echo "Preparação: chamados $t1, $t2, $t3, $t4 / agendamentos $a_bypass, $a_lixo, $a_purge, $a_solic\n";
// Chamado 2 vai para a lixeira antes de qualquer execução do cron
(new Ticket())->delete(['id' => $t2]);

// ------------------------------------------------------------------ Falha 1
echo "\n== Falha 1: campo _timeaccess_internal enviado pelo formulário\n";
ta_login('glpi');
// Reproduz exatamente front/agendamento.form.php: check(UPDATE) e update($_POST)
$_POST_ataque = ['id' => $a_bypass, 'update' => 1, '_timeaccess_internal' => 1,
    'status' => Agendamento::STATUS_CONCLUIDO, 'users_id' => $postonly->getID(), 'end_date' => '2099-12-31', 'begin_date' => '2100-01-01'];
$ag = new Agendamento();
info('check(UPDATE) passa? ' . ($ag->can($a_bypass, UPDATE) ? 'sim' : 'não'));
$ag->update($_POST_ataque);
$f = agend($a_bypass);
info(sprintf('status=%d tickets_id_revogacao=%d users_id=%d begin=%s end=%s', $f['status'], $f['tickets_id_revogacao'], $f['users_id'], $f['begin_date'], $f['end_date']));
prova((int) $f['status'] === Agendamento::STATUS_CONCLUIDO && (int) $f['tickets_id_revogacao'] === 0, 'marca como "Concluído" sem chamado de revogação');
prova((int) $f['users_id'] === $postonly->getID(), 'altera "Registrado por" (trilha de auditoria)');
prova($f['end_date'] < $f['begin_date'], 'grava data fim antes da data início (validação ignorada)');
$r = Agendamento::gerarRevogacoes();
prova(countElementsInTable('glpi_tickets', ['name' => ['LIKE', '%alvo.bypass%']]) === 0, 'o cron NÃO gera a revogação do acesso alvo.bypass');

// Comparação: a mesma tentativa sem o campo é bloqueada
$a_ctrl = (int) (new Agendamento())->add($base($t1, 'controle', 10));
(new Agendamento())->update(['id' => $a_ctrl, 'status' => Agendamento::STATUS_CONCLUIDO]);
info('controle sem o campo interno: status=' . agend($a_ctrl)['status'] . ' (esperado 1 = bloqueado)');

// ------------------------------------------------------------------ Falha 3a
echo "\n== Falha 3a: chamado de origem na lixeira\n";
$r = Agendamento::gerarRevogacoes();
$f = agend($a_lixo);
info("cron: criados={$r['criados']} erros={$r['erros']} / agendamento status={$f['status']}");
prova((int) $f['status'] === Agendamento::STATUS_AGUARDANDO || countElementsInTable('glpi_tickets', ['name' => ['LIKE', '%alvo.lixeira%']]) === 0,
    'acesso vencido não é revogado enquanto o chamado está na lixeira (e nenhum erro é registrado)');

// ------------------------------------------------------------------ Falha 3b
echo "\n== Falha 3b: expurgo do chamado de origem\n";
(new Ticket())->delete(['id' => $t3], true);
$existe = countElementsInTable(Agendamento::getTable(), ['id' => $a_purge]) > 0;
$revog  = countElementsInTable('glpi_tickets', ['name' => ['LIKE', '%alvo.expurgo%']]);
$log    = countElementsInTable('glpi_logs', ['itemtype' => Agendamento::class, 'items_id' => $a_purge, 'linked_action' => Log::HISTORY_DELETE_ITEM]);
info("agendamento ainda existe? " . ($existe ? 'sim' : 'não') . " / chamados de revogação: $revog / registro de exclusão no histórico: $log");
prova(!$existe || $revog === 0, 'agendamento pendente some ou fica sem revogação após o expurgo');
if ($existe) {
    $f = agend($a_purge);
    info("agendamento mantido: status={$f['status']} tickets_id_revogacao={$f['tickets_id_revogacao']}");
}

// ------------------------------------------------------------------ Falha 2
echo "\n== Falha 2: lista de agendamentos para quem não vê o chamado\n";
ta_login('glpi');
$tech = new User(); $tech->getFromDBbyName('tech');
// Chamado atribuído ao tech e chamado em que ele é só observador: esses ele DEVE continuar vendo
$t5 = (int) (new Ticket())->add(['name' => "[SEC] atribuído ao tech $sufixo", 'content' => 'x', 'entities_id' => 0,
    '_actors' => ['assign' => [['itemtype' => User::class, 'items_id' => $tech->getID(), 'use_notification' => 0, 'alternative_email' => '']]]]);
$t6 = (int) (new Ticket())->add(['name' => "[SEC] tech observador $sufixo", 'content' => 'x', 'entities_id' => 0,
    '_actors' => ['assign' => [['itemtype' => User::class, 'items_id' => 2, 'use_notification' => 0, 'alternative_email' => '']],
                  'observer' => [['itemtype' => User::class, 'items_id' => $tech->getID(), 'use_notification' => 0, 'alternative_email' => '']]]]);
(new Agendamento())->add($base($t5, 'visivel.atribuido', 10));
(new Agendamento())->add($base($t6, 'visivel.observador', 10));

ta_login('tech') or exit("login tech falhou\n");
$tk = new Ticket(); $tk->getFromDB($t1);
info('perfil: ' . $_SESSION['glpiactiveprofile']['name'] . ' / tech pode ver o chamado ' . $t1 . '? ' . ($tk->canViewItem() ? 'sim' : 'não'));
$dados = Search::getDatas(Agendamento::class, ['criteria' => [], 'list_limit' => 500]);
$logins = [];
foreach ($dados['data']['rows'] ?? [] as $row) {
    foreach ($row as $col) {
        if (is_array($col) && isset($col[0]['name']) && is_string($col[0]['name']) && preg_match('/^(controle|alvo\.|visivel\.)/', $col[0]['name'])) {
            $logins[] = $col[0]['name'];
        }
    }
}
sort($logins);
info('logins na lista do tech: ' . implode(', ', array_unique($logins)));
$filtros = Agendamento::getFiltrosRapidos();
info('contadores dos filtros rápidos: ' . implode(' / ', array_map(fn ($x) => $x['label'] . '=' . $x['count'], $filtros)));
prova(in_array('controle', $logins, true), 'tech vê na lista o agendamento "controle" de um chamado que ele não pode abrir');
prova(!in_array('visivel.atribuido', $logins, true), '[regressão] tech deixou de ver o agendamento do chamado atribuído a ele');
prova(!in_array('visivel.observador', $logins, true), '[regressão] tech deixou de ver o agendamento do chamado em que é observador');
info('total de linhas da lista: ' . $dados['data']['totalcount']);
prova(end($filtros)['count'] !== (int) $dados['data']['totalcount'], 'contador "Todos" diferente do total da lista');

// ------------------------------------------------------------------ Falha 7
echo "\n== Falha 7: solicitante (interface simplificada) e perfis permitidos\n";
ta_login('post-only') or exit("login post-only falhou\n");
$tk = new Ticket(); $tk->getFromDB($t4);
$aba = (new Agendamento())->getTabNameForItem($tk);
info('perfil: ' . $_SESSION['glpiactiveprofile']['name'] . ' / interface: ' . Session::getCurrentInterface());
prova($aba !== '' || (new Agendamento())->can($a_solic, READ), 'solicitante vê a aba e os dados (grupo SharePoint, caixa, comentário)');
prova((new Agendamento())->can($a_solic, UPDATE), 'solicitante consegue alterar o agendamento');
prova(Agendamento::canView(), 'solicitante tem acesso ao menu/lista de agendamentos');

ta_login('glpi');
Config::save(['_profiles_ids_defined' => 1, 'profiles_ids' => [7]]); // somente Supervisor
ta_login('tech');
info('configuração: somente o perfil Supervisor; tech está como ' . $_SESSION['glpiactiveprofile']['name']);
$tk = new Ticket(); $tk->getFromDB($t5);
prova(Agendamento::canView() || (new Agendamento())->getTabNameForItem($tk) !== '', 'perfil fora da lista configurada ainda vê os agendamentos');
ta_login('glpi');
Config::save(['_profiles_ids_defined' => 1]); // volta para "todos os perfis da interface padrão"
ta_login('tech');
prova(!Agendamento::canView(), '[regressão] com a lista vazia, o tech (interface padrão) perdeu o acesso');

// ------------------------------------------------------------------ Falha 8
echo "\n== Falha 8: validação dos campos\n";
ta_login('glpi');
$tenta = function (array $extra) use ($base, $t1): int {
    try {
        return (int) (new Agendamento())->add(array_merge($base($t1, 'x', 5), $extra));
    } catch (Throwable $e) {
        info('erro de banco: ' . substr($e->getMessage(), 0, 100));
        return -1;
    }
};
prova($tenta(['login_usuario' => 'a b']) !== 0, 'aceita login com espaço');
prova($tenta(['login_usuario' => "abc\ndef"]) !== 0, 'aceita login com quebra de linha');
prova($tenta(['login_usuario' => str_repeat('a', 300)]) !== 0, 'login de 300 caracteres: não é recusado de forma amigável');
prova($tenta(['login_usuario' => str_repeat('a', 101)]) !== 0, 'login de 101 caracteres passa do limite de 100');
prova($tenta(['login_usuario' => str_repeat('á', 100)]) <= 0, '[regressão] login de 100 caracteres (com acento) foi recusado');
prova($tenta(['login_usuario' => 'nome.sobrenome@empresa.com.br']) <= 0, '[regressão] login no formato UPN foi recusado');
prova($tenta(['grupo_sharepoint' => str_repeat('g', 256)]) !== 0, 'grupo SharePoint de 256 caracteres não é recusado de forma amigável');
prova($tenta(['comment' => str_repeat('c', 5001)]) !== 0, 'comentário acima de 5000 caracteres não é recusado');

// ------------------------------------------------------------------ Verificação 2
echo "\n== Verificação 2a: campos de controle por chamada direta (API REST, ação em massa)\n";
ta_login('tech');
$alvo = (int) (new Agendamento())->add($base($t5, 'v2.api', 20) + ['tentativas' => 7, 'ultimo_erro' => 'forjado', 'status' => 2,
    'tickets_id_revogacao' => 1, 'users_id' => 2, 'date_creation' => '2000-01-01 00:00:00']);
$f = agend($alvo);
prova((int) $f['tentativas'] !== 0 || (string) $f['ultimo_erro'] !== '' || (int) $f['status'] !== 1 || (int) $f['users_id'] === 2 || str_starts_with((string) $f['date_creation'], '2000'),
    'criação aceita campos de controle (tentativas, erro, status, autor, data de registro)');
(new Agendamento())->update(['id' => $alvo, 'tentativas' => 99, 'ultimo_erro' => 'forjado', 'date_creation' => '2000-01-01 00:00:00']);
$f = agend($alvo);
prova((int) $f['tentativas'] !== 0 || (string) $f['ultimo_erro'] !== '' || str_starts_with((string) $f['date_creation'], '2000'), 'alteração aceita tentativas/erro/data de registro forjados');

echo "\n== Verificação 2b: lista para perfil fora da lista de perfis permitidos\n";
ta_login('glpi');
Config::save(['_profiles_ids_defined' => 1, 'profiles_ids' => [7]]); // somente Supervisor
ta_login('tech');
$_GET = $_POST = $_REQUEST = [];
$nivel = ob_get_level(); ob_start(); $negado = false;
try { include __DIR__ . '/../front/agendamento.php'; } catch (Glpi\Exception\Http\AccessDeniedHttpException $e) { $negado = true; }
$html = ''; while (ob_get_level() > $nivel) { $html = ob_get_clean() . $html; }
prova(!$negado, 'a página da lista abre e mostra os contadores');
ta_login('glpi');
Config::save(['_profiles_ids_defined' => 1]);

echo "\nResultado: $vuln falha(s) reproduzida(s), $seguro protegido(s)\n";
ob_end_flush();
exit($vuln > 0 ? 1 : 0);
