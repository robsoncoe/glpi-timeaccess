<?php
/**
 * Testes de integração do plugin TimeAccess.
 *
 * ATENÇÃO: use SOMENTE em ambiente de testes. O script cria categorias, grupos,
 * usuários e chamados, e redefine a configuração do plugin.
 *
 * Uso:  php plugins/timeaccess/tests/test_integracao.php --ambiente-de-teste <raiz_do_glpi> <usuario> <senha>
 *
 * Só roda pela linha de comando e com a confirmação --ambiente-de-teste, para não ser
 * executado por engano em produção.
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit(1);
}
$args = array_values(array_diff(array_slice($argv, 1), ['--ambiente-de-teste']));
if (!in_array('--ambiente-de-teste', $argv, true) || count($args) < 3) {
    fwrite(STDERR, "ATENÇÃO: este script cria dados e altera a configuração do plugin. Use somente em ambiente de testes.\n");
    fwrite(STDERR, "Uso: php test_integracao.php --ambiente-de-teste <raiz_do_glpi> <usuario> <senha>\n");
    exit(2);
}
$root = rtrim($args[0], '/');
$login = $args[1];
$senha = $args[2];
chdir($root);
require_once $root . '/vendor/autoload.php';
(new \Glpi\Kernel\Kernel())->boot();

use GlpiPlugin\Timeaccess\Agendamento;
use GlpiPlugin\Timeaccess\Config;

$ok = 0; $fail = 0;
function check($cond, $msg) { global $ok, $fail; if ($cond) { $ok++; echo "  [OK]   $msg\n"; } else { $fail++; echo "  [FALHA] $msg\n"; } }

check((new Auth())->login($login, $senha, true), "login $login");
Session::loadLanguage('pt_BR');
global $DB;
$today = date('Y-m-d');
$d = fn($n) => date('Y-m-d', strtotime("$n days"));

// --- Dados de apoio
$cat_desig = (new ITILCategory())->add(['name' => 'Designação de membro - liberação de acessos - N2S-047', 'entities_id' => 0, 'is_recursive' => 1]);
$cat_filha = (new ITILCategory())->add(['name' => 'Subcategoria', 'itilcategories_id' => $cat_desig, 'entities_id' => 0, 'is_recursive' => 1]);
$cat_caixa = (new ITILCategory())->add(['name' => 'Acesso temporário a caixa compartilhada', 'entities_id' => 0, 'is_recursive' => 1]);
$cat_outra = (new ITILCategory())->add(['name' => 'Impressoras', 'entities_id' => 0, 'is_recursive' => 1]);
$cat_revog = (new ITILCategory())->add(['name' => 'Revogação de acesso', 'entities_id' => 0, 'is_recursive' => 1]);
$grp_n2   = (new Group())->add(['name' => 'N2 Suporte', 'entities_id' => 0, 'is_recursive' => 1, 'is_assign' => 1]);
$grp_orig = (new Group())->add(['name' => 'Grupo origem', 'entities_id' => 0, 'is_recursive' => 1, 'is_assign' => 1]);
$u_joao   = (new User())->add(['name' => 'joao.silva', 'realname' => 'Silva', 'firstname' => 'João', '_entities_id' => 0, '_profiles_id' => 1]);
$normal = new User();
if (!$normal->getFromDBbyName('normal')) {
    $normal->getFromDB(Session::getLoginUserID());
}

echo "\n== Configuração inicial\n";
Config::uninstall();
Config::install();
$cfg = Config::get();
check($cfg['itilcategories_ids'] === [$cat_desig], 'install() detectou a categoria N2S-047');
check($cfg['deslocamento_dias'] === 1, 'padrão: gerar 1 dia após a data fim');
check(str_contains($cfg['modelo_descricao'], 'Login de rede do usuário: {login}'), 'texto padrão da descrição instalado (UTF-8 ok)');
check(Config::getHorario() === ['hora_inicio' => 8, 'hora_fim' => 12], 'horário padrão 08h-12h na ação automática');

echo "\n== Várias categorias / todas\n";
Config::save(['_itilcategories_ids_defined' => 1, 'itilcategories_ids' => [$cat_desig, $cat_caixa], 'itilcategories_id_revogacao' => $cat_revog]);
check(Config::get()['itilcategories_ids'] === [$cat_desig, $cat_caixa], 'duas categorias salvas');
check(Config::isCategoriaPermitida($cat_desig) && Config::isCategoriaPermitida($cat_caixa), 'aba nas duas categorias');
check(Config::isCategoriaPermitida($cat_filha), 'aba na subcategoria');
check(!Config::isCategoriaPermitida($cat_outra) && !Config::isCategoriaPermitida(0), 'sem aba em outra categoria / sem categoria');
Config::save(['incluir_subcategorias' => 0]);
check(!Config::isCategoriaPermitida($cat_filha), 'subcategoria desligada');
Config::save(['incluir_subcategorias' => 1, 'modo_categorias' => 1]);
check(Config::isCategoriaPermitida($cat_outra) && Config::isCategoriaPermitida(0), 'modo "todas": aba em qualquer categoria');
Config::save(['modo_categorias' => 0]);
Config::save(['_itilcategories_ids_defined' => 1]);
check(Config::get()['itilcategories_ids'] === [], 'limpar a seleção de categorias');
Config::save(['_itilcategories_ids_defined' => 1, 'itilcategories_ids' => [$cat_desig, $cat_caixa]]);

echo "\n== Chamados e aba\n";
$mk = function ($name, $cat) use ($normal, $grp_orig) {
    return (new Ticket())->add([
        'name' => $name, 'content' => 'Documento', 'entities_id' => 0, 'itilcategories_id' => $cat,
        '_actors' => ['requester' => [['itemtype' => User::class, 'items_id' => $normal->getID(), 'use_notification' => 1, 'alternative_email' => '']],
                      'assign' => [['itemtype' => Group::class, 'items_id' => $grp_orig]]],
    ]);
};
$tA = $mk('Designação - Promotoria X', $cat_desig);
$tB = $mk('Impressora', $cat_outra);
$tC = $mk('Caixa compartilhada temporária', $cat_caixa);
$tA_o = new Ticket(); $tA_o->getFromDB($tA);
$tB_o = new Ticket(); $tB_o->getFromDB($tB);
$tC_o = new Ticket(); $tC_o->getFromDB($tC);
$plug = new Agendamento();
check(str_contains(strip_tags($plug->getTabNameForItem($tA_o)), 'Agendamento de acessos'), 'aba "Agendamento de acessos" no chamado de designação');
check($plug->getTabNameForItem($tC_o) !== '', 'aba no chamado da 2ª categoria');
check($plug->getTabNameForItem($tB_o) === '', 'sem aba em outra categoria');

echo "\n== Validações\n";
$base = ['tickets_id' => $tA, 'login_usuario' => 'joao.silva', 'begin_date' => $d(-10), 'end_date' => $d(5), 'grupo_sharepoint' => 'SP-PROMOTORIA-X', 'caixa_compartilhada' => 'promotoriax@exemplo.br'];
check(!(new Agendamento())->add(array_merge($base, ['login_usuario' => ' '])), 'rejeita login vazio');
check(!(new Agendamento())->add(array_merge($base, ['end_date' => $d(-20)])), 'rejeita fim antes do início');
check(!(new Agendamento())->add(array_merge($base, ['grupo_sharepoint' => '', 'caixa_compartilhada' => ''])), 'rejeita sem grupo e sem caixa');
$a1 = (new Agendamento())->add($base);
$o = new Agendamento(); $o->getFromDB($a1);
check($a1 > 0 && (int) $o->fields['users_id_usuario'] === $u_joao, 'agendamento 1 (fim +5) vinculado ao usuário joao.silva');
$a2 = (new Agendamento())->add(array_merge($base, ['login_usuario' => 'maria.souza', 'begin_date' => $today, 'end_date' => $today, 'grupo_sharepoint' => '', 'caixa_compartilhada' => 'cx@exemplo.br']));
$a3 = (new Agendamento())->add(array_merge($base, ['login_usuario' => 'ana.lima', 'begin_date' => $d(-40), 'end_date' => $d(-1), 'caixa_compartilhada' => '', 'comment' => 'Substituição de férias']));
$a4 = (new Agendamento())->add(array_merge($base, ['tickets_id' => $tC, 'login_usuario' => 'pedro.caixa', 'begin_date' => $d(-30), 'end_date' => $d(-2), 'grupo_sharepoint' => '']));
check($a2 > 0 && $a3 > 0 && $a4 > 0, 'agendamentos 2 (fim hoje), 3 (fim ontem) e 4 (outra categoria, fim -2) criados');

echo "\n== Troca de categoria\n";
$tA_o->update(['id' => $tA, 'itilcategories_id' => $cat_outra]); $tA_o->getFromDB($tA);
check((int) $tA_o->fields['itilcategories_id'] === $cat_desig, 'bloqueia ir para categoria sem a aba');
$tA_o->update(['id' => $tA, 'itilcategories_id' => $cat_caixa]); $tA_o->getFromDB($tA);
check((int) $tA_o->fields['itilcategories_id'] === $cat_caixa, 'permite trocar entre categorias que têm a aba');
$tA_o->update(['id' => $tA, 'itilcategories_id' => $cat_desig]);
$tB_o->update(['id' => $tB, 'itilcategories_id' => $cat_caixa]); $tB_o->getFromDB($tB);
check((int) $tB_o->fields['itilcategories_id'] === $cat_caixa, 'sem agendamento, troca livre');
$tB_o->update(['id' => $tB, 'itilcategories_id' => $cat_outra]);

echo "\n== Solução\n";
check((new ITILSolution())->add(['itemtype' => Ticket::class, 'items_id' => $tA, 'content' => 'Acessos liberados']) > 0, 'chamado A solucionado');
$tA_o->update(['id' => $tA, 'status' => Ticket::CLOSED]);

echo "\n== Geração (padrão: 1 dia após a data fim)\n";
$r = Agendamento::gerarRevogacoes();
check($r['criados'] === 2 && $r['erros'] === 0, 'gera só os vencidos até ontem (ag. 3 e 4), não o que termina hoje -> ' . json_encode($r['criados']));
$rows = iterator_to_array($DB->request(['FROM' => Agendamento::getTable()]));
check((int) $rows[$a2]['status'] === Agendamento::STATUS_AGUARDANDO, 'agendamento que termina hoje continua aguardando');
$rev3 = (int) $rows[$a3]['tickets_id_revogacao'];
$rev4 = (int) $rows[$a4]['tickets_id_revogacao'];
check($rev3 > 0 && $rev4 > 0 && $rev3 !== $rev4, 'um chamado de revogação por agendamento');
$rt = new Ticket(); $rt->getFromDB($rev3);
echo "     título: {$rt->fields['name']}\n";
check($rt->fields['name'] === "Revogação de acesso - ana.lima - chamado $tA", 'título pelo modelo padrão');
$txt = html_entity_decode(strip_tags(str_replace(['<br>', '</p>'], "\n", $rt->fields['content'])));
echo "     descrição:\n" . preg_replace('/^/m', '       | ', trim($txt)) . "\n";
check(str_contains($txt, 'Login de rede do usuário: ana.lima'), 'descrição com o login');
check(str_contains($txt, 'Grupo do SharePoint: SP-PROMOTORIA-X'), 'descrição com o grupo do SharePoint');
check(!str_contains($txt, 'Caixa compartilhada:'), 'linha da caixa removida (vazia)');
check(str_contains($txt, "chamado $tA"), 'descrição com o número do chamado de origem');
check(str_contains($txt, 'Observação: Substituição de férias'), 'comentário incluído');
check((int) $rt->fields['itilcategories_id'] === $cat_revog, 'categoria de revogação aplicada');
check(array_map('intval', array_column($rt->getGroups(CommonITILActor::ASSIGN), 'groups_id')) === [$grp_orig], 'grupo copiado do chamado de origem');
check(count(array_filter(Ticket_Ticket::getLinkedTo(Ticket::class, $rev3), fn($l) => (int) $l['items_id'] === $tA)) === 1, 'relacionado ao chamado de origem (fechado)');
$rt4 = new Ticket(); $rt4->getFromDB($rev4);
$txt4 = html_entity_decode(strip_tags(str_replace(['<br>', '</p>'], "\n", $rt4->fields['content'])));
check(!str_contains($txt4, 'Grupo do SharePoint:') && str_contains($txt4, 'Caixa compartilhada: promotoriax@exemplo.br'), 'ag. 4: só a caixa (linha do grupo removida)');
check(!str_contains($txt4, 'Observação:'), 'linha de observação removida quando vazia');
check(Agendamento::gerarRevogacoes()['criados'] === 0, 'segunda execução não duplica');

echo "\n== Deslocamentos e modelo personalizado\n";
Config::save(['deslocamento_dias' => 0, 'groups_id_revogacao' => $grp_n2, 'modelo_titulo' => "Revogar {login}\n({caixa_compartilhada})", 'modelo_descricao' => "Usuário: {login} ({usuario})\nChamado: {chamado_origem}"]);
check(Agendamento::gerarRevogacoes()['criados'] === 1, 'deslocamento 0: gera o que termina hoje');
$o->getFromDB($a2); $rt->getFromDB((int) $o->fields['tickets_id_revogacao']);
check($rt->fields['name'] === 'Revogar maria.souza (cx@exemplo.br)', 'título personalizado em uma linha: ' . $rt->fields['name']);
check(array_map('intval', array_column($rt->getGroups(CommonITILActor::ASSIGN), 'groups_id')) === [$grp_n2], 'grupo configurado');
Config::save(['deslocamento_dias' => -5]);
check(Agendamento::gerarRevogacoes()['criados'] === 1, 'deslocamento -5: gera o que termina em +5');
check(Config::getDescricaoDeslocamento(1) === '1 dia após a data fim' && Config::getDescricaoDeslocamento(-3) === '3 dias antes da data fim' && Config::getDescricaoDeslocamento(0) === 'na data fim', 'textos do deslocamento em pt-BR');
Config::save(['deslocamento_dias' => 1, 'groups_id_revogacao' => 0, 'modelo_titulo' => '', 'modelo_descricao' => '']);
check(Config::get()['modelo_titulo'] === Config::MODELO_TITULO_PADRAO, 'modelo vazio volta ao padrão');

echo "\n== Dias úteis, calendário e horário\n";
$sabado = strtotime('next saturday 09:00'); $segunda = strtotime('next monday 09:00');
check(!Config::isDiaPermitido($sabado) && Config::isDiaPermitido($segunda), 'sem calendário: só de segunda a sexta');
Config::save(['somente_dias_uteis' => 0]);
check(Config::isDiaPermitido($sabado), 'opção desligada: gera no sábado');
$cal = new Calendar(); $cal->getFromDBByCrit(['name' => 'Default']);
$hol = (new Holiday())->add(['name' => 'Feriado teste', 'begin_date' => date('Y-m-d', $segunda), 'end_date' => date('Y-m-d', $segunda), 'entities_id' => 0, 'is_recursive' => 1]);
(new Calendar_Holiday())->add(['calendars_id' => $cal->getID(), 'holidays_id' => $hol]);
Config::save(['calendars_id' => $cal->getID()]);
check(!Config::isDiaPermitido($segunda), 'calendário: feriado não gera');
check(!Config::isDiaPermitido($sabado) && Config::isDiaPermitido(strtotime('next tuesday 09:00', $segunda)), 'calendário: sábado não, terça sim');
Config::save(['calendars_id' => 0, 'somente_dias_uteis' => 1, 'hora_inicio' => 9, 'hora_fim' => 11]);
check(Config::getHorario() === ['hora_inicio' => 9, 'hora_fim' => 11], 'horário salvo na ação automática (09h-11h)');
Config::save(['hora_inicio' => 14, 'hora_fim' => 10]);
check(Config::getHorario() === ['hora_inicio' => 14, 'hora_fim' => 15], 'horário inválido corrigido (fim > início)');
Config::save(['hora_inicio' => 8, 'hora_fim' => 12]);

echo "\n== Lista / filtros para a gestão\n";
$f = Agendamento::getFiltrosRapidos();
(new Agendamento())->add(array_merge($base, ['login_usuario' => 'futuro.user', 'begin_date' => $d(30), 'end_date' => $d(200)]));
$f = Agendamento::getFiltrosRapidos();
check($f[0]['count'] === 1 && $f[1]['count'] === 4 && $f[2]['count'] === 0 && $f[3]['count'] === 5, sprintf('aguardando=%d concluídos=%d falha=%d todos=%d', $f[0]['count'], $f[1]['count'], $f[2]['count'], $f[3]['count']));

echo "\n== Renderização\n";
foreach ([
    'aba origem' => fn() => Agendamento::showForTicket($tA_o),
    'aba revogação' => fn() => Agendamento::showForTicket($rt),
    'form' => fn() => (new Agendamento())->showForm($a1),
    'config' => fn() => Config::showForm(),
] as $label => $fn) {
    ob_start();
    try { $fn(); $html = ob_get_clean(); check(strlen($html) > 200, "$label renderiza (" . strlen($html) . ' bytes)'); }
    catch (Throwable $e) { ob_end_clean(); check(false, "$label: " . $e->getMessage() . ' @' . $e->getFile() . ':' . $e->getLine()); }
}

echo "\n== Expurgo\n";
$tD = $mk('Para expurgar', $cat_desig);
$aD = (new Agendamento())->add(array_merge($base, ['tickets_id' => $tD]));
check((new Ticket())->delete(['id' => $tD], true), 'chamado com agendamento pendente expurgado');
$agD = new Agendamento();
check($agD->getFromDB($aD), 'agendamento mantido para auditoria após o expurgo');
check((int) $agD->fields['status'] === Agendamento::STATUS_CONCLUIDO && (int) $agD->fields['tickets_id_revogacao'] > 0, 'revogação gerada antes do expurgo (pendente não se perde)');

echo "\nResultado: $ok OK, $fail falha(s)\n";
exit($fail > 0 ? 1 : 0);
