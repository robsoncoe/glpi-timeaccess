<?php

/**
 * -------------------------------------------------------------------------
 * TimeAccess - plugin para GLPI
 * -------------------------------------------------------------------------
 * @license   GPLv2+ https://www.gnu.org/licenses/gpl-2.0.html
 * -------------------------------------------------------------------------
 */

namespace GlpiPlugin\Timeaccess;

use Calendar;
use Config as CoreConfig;
use CronTask;
use Glpi\Application\View\TemplateRenderer;
use ITILCategory;
use Session;

use function getSonsOf;

/**
 * Configuração do plugin, armazenada na tabela glpi_configs (contexto "plugin:timeaccess").
 * O horário de execução é guardado na própria ação automática (glpi_crontasks).
 */
class Config
{
    public const CONTEXT = 'plugin:timeaccess';

    /** Trecho do nome da categoria procurada automaticamente na instalação. */
    public const CATEGORIA_PADRAO = 'N2S-047';

    public const MODO_SELECIONADAS = 0;
    public const MODO_TODAS        = 1;

    public const DESLOCAMENTO_MIN = -30;
    public const DESLOCAMENTO_MAX = 30;

    public const HORA_INICIO_PADRAO = 8;
    public const HORA_FIM_PADRAO    = 12;

    /** Variáveis aceitas nos modelos de título e descrição. */
    public const VARIAVEIS = [
        '{login}',
        '{usuario}',
        '{grupo_sharepoint}',
        '{caixa_compartilhada}',
        '{data_inicio}',
        '{data_fim}',
        '{chamado_origem}',
        '{titulo_origem}',
        '{comentario}',
    ];

    public const MODELO_TITULO_PADRAO = 'Revogação de acesso - {login} - chamado {chamado_origem}';

    public const MODELO_DESCRICAO_PADRAO = <<<TXT
        Revogação de acesso agendada no chamado {chamado_origem}.

        Login de rede do usuário: {login}
        Grupo do SharePoint: {grupo_sharepoint}
        Caixa compartilhada: {caixa_compartilhada}
        Período do acesso: {data_inicio} a {data_fim}
        Observação: {comentario}

        Revogar os acessos acima no Active Directory (SharePoint) e no Admin Center (caixa compartilhada) e solucionar este chamado.
        TXT;

    /**
     * Valores padrão.
     *
     * - modo_categorias: 0 = só nas categorias selecionadas, 1 = em todas as categorias
     * - itilcategories_ids: categorias que exibem a aba (JSON)
     * - incluir_subcategorias: a aba também aparece nas subcategorias das selecionadas
     * - itilcategories_id_revogacao: categoria do chamado de revogação (0 = nenhuma)
     * - groups_id_revogacao: grupo técnico do chamado de revogação (0 = copia do chamado de origem)
     * - deslocamento_dias: dias em relação à data fim (negativo = antes, 0 = na data fim, 1 = no dia seguinte)
     * - calendars_id: calendário do GLPI usado para gerar só em dias úteis/não feriados (0 = nenhum)
     * - somente_dias_uteis: sem calendário, gera apenas de segunda a sexta
     * - modelo_titulo / modelo_descricao: texto padrão do chamado de revogação
     * - profiles_ids: perfis que podem ver/usar os agendamentos (JSON; vazio = todos os perfis
     *   da interface padrão). A interface simplificada (solicitante) nunca tem acesso.
     *
     * @return array<string, mixed>
     */
    public static function getDefaults(): array
    {
        return [
            'modo_categorias'             => self::MODO_SELECIONADAS,
            'itilcategories_ids'          => '[]',
            'incluir_subcategorias'       => 1,
            'itilcategories_id_revogacao' => 0,
            'groups_id_revogacao'         => 0,
            'deslocamento_dias'           => 1,
            'calendars_id'                => 0,
            'somente_dias_uteis'          => 1,
            'modelo_titulo'               => self::MODELO_TITULO_PADRAO,
            'modelo_descricao'            => self::MODELO_DESCRICAO_PADRAO,
            'profiles_ids'                => '[]',
        ];
    }

    private const CAMPOS_TEXTO = ['itilcategories_ids', 'modelo_titulo', 'modelo_descricao', 'profiles_ids'];

    /**
     * Configuração atual. "itilcategories_ids" é devolvido como lista de inteiros.
     *
     * @return array<string, mixed>
     */
    public static function get(): array
    {
        $values = CoreConfig::getConfigurationValues(self::CONTEXT);
        $config = self::getDefaults();
        foreach ($config as $key => $default) {
            if (!isset($values[$key])) {
                continue;
            }
            $config[$key] = in_array($key, self::CAMPOS_TEXTO, true) ? (string) $values[$key] : (int) $values[$key];
        }

        $ids = json_decode((string) $config['itilcategories_ids'], true);
        $config['itilcategories_ids'] = is_array($ids) ? array_values(array_unique(array_map('intval', $ids))) : [];

        $perfis = json_decode((string) $config['profiles_ids'], true);
        $config['profiles_ids'] = is_array($perfis) ? array_values(array_unique(array_map('intval', $perfis))) : [];

        if (trim($config['modelo_titulo']) === '') {
            $config['modelo_titulo'] = self::MODELO_TITULO_PADRAO;
        }
        if (trim($config['modelo_descricao']) === '') {
            $config['modelo_descricao'] = self::MODELO_DESCRICAO_PADRAO;
        }

        return $config;
    }

    /**
     * Salva os valores enviados pelo formulário de configuração.
     *
     * @param array<string, mixed> $input
     */
    public static function save(array $input): void
    {
        $values = [];

        // Categorias (seleção múltipla)
        if (array_key_exists('itilcategories_ids', $input) || isset($input['_itilcategories_ids_defined'])) {
            $ids = $input['itilcategories_ids'] ?? [];
            $ids = is_array($ids) ? $ids : [$ids];
            $ids = array_values(array_unique(array_filter(array_map('intval', $ids), static fn ($id) => $id > 0)));
            $values['itilcategories_ids'] = json_encode($ids);
        }

        // Perfis com acesso (seleção múltipla)
        if (array_key_exists('profiles_ids', $input) || isset($input['_profiles_ids_defined'])) {
            $ids = $input['profiles_ids'] ?? [];
            $ids = is_array($ids) ? $ids : [$ids];
            $ids = array_values(array_unique(array_filter(array_map('intval', $ids), static fn ($id) => $id > 0)));
            $values['profiles_ids'] = json_encode($ids);
        }

        foreach (['modo_categorias', 'incluir_subcategorias', 'somente_dias_uteis'] as $key) {
            if (array_key_exists($key, $input)) {
                $values[$key] = (int) $input[$key] ? 1 : 0;
            }
        }

        foreach (['itilcategories_id_revogacao', 'groups_id_revogacao', 'calendars_id'] as $key) {
            if (array_key_exists($key, $input)) {
                $values[$key] = max(0, (int) $input[$key]);
            }
        }

        if (array_key_exists('deslocamento_dias', $input)) {
            $values['deslocamento_dias'] = max(self::DESLOCAMENTO_MIN, min(self::DESLOCAMENTO_MAX, (int) $input['deslocamento_dias']));
        }

        foreach (['modelo_titulo', 'modelo_descricao'] as $key) {
            if (array_key_exists($key, $input)) {
                $values[$key] = trim((string) $input[$key]);
            }
        }
        if (isset($values['modelo_titulo'])) {
            // Título em uma linha só
            $values['modelo_titulo'] = preg_replace('/\s+/', ' ', $values['modelo_titulo']);
        }

        CoreConfig::setConfigurationValues(self::CONTEXT, $values);

        if (array_key_exists('hora_inicio', $input) || array_key_exists('hora_fim', $input)) {
            self::saveHorario((int) ($input['hora_inicio'] ?? self::HORA_INICIO_PADRAO), (int) ($input['hora_fim'] ?? self::HORA_FIM_PADRAO));
        }
    }

    /**
     * Grava os valores padrão que ainda não existem e tenta localizar a categoria
     * "Designação de membro - liberação de acessos - N2S-047" automaticamente.
     */
    public static function install(): void
    {
        /** @var \DBmysql $DB */
        global $DB;

        $existing = CoreConfig::getConfigurationValues(self::CONTEXT);
        $missing  = array_diff_key(self::getDefaults(), $existing);

        if (array_key_exists('itilcategories_ids', $missing)) {
            $ids = [];
            foreach (
                $DB->request([
                    'SELECT' => ['id'],
                    'FROM'   => ITILCategory::getTable(),
                    'WHERE'  => ['name' => ['LIKE', '%' . self::CATEGORIA_PADRAO . '%']],
                    'ORDER'  => ['level ASC', 'id ASC'],
                    'LIMIT'  => 1,
                ]) as $row
            ) {
                $ids[] = (int) $row['id'];
            }
            $missing['itilcategories_ids'] = json_encode($ids);
        }

        if ($missing !== []) {
            CoreConfig::setConfigurationValues(self::CONTEXT, $missing);
        }
    }

    public static function uninstall(): void
    {
        CoreConfig::deleteConfigurationValues(self::CONTEXT, array_keys(self::getDefaults()));
    }

    // ---------------------------------------------------------------------
    // Categorias
    // ---------------------------------------------------------------------

    public static function isTodasCategorias(): bool
    {
        return self::get()['modo_categorias'] === self::MODO_TODAS;
    }

    /**
     * Indica se a aba deve aparecer para a categoria informada.
     */
    public static function isCategoriaPermitida(int $itilcategories_id): bool
    {
        $config = self::get();
        if ($config['modo_categorias'] === self::MODO_TODAS) {
            return true;
        }
        if ($itilcategories_id <= 0 || $config['itilcategories_ids'] === []) {
            return false;
        }
        if (in_array($itilcategories_id, $config['itilcategories_ids'], true)) {
            return true;
        }
        if ($config['incluir_subcategorias']) {
            foreach ($config['itilcategories_ids'] as $pai) {
                if (in_array($itilcategories_id, array_map('intval', getSonsOf(ITILCategory::getTable(), $pai)), true)) {
                    return true;
                }
            }
        }
        return false;
    }

    // ---------------------------------------------------------------------
    // Perfis
    // ---------------------------------------------------------------------

    /**
     * O perfil ativo da sessão pode ver/usar os agendamentos?
     *
     * - Interface simplificada (solicitante): nunca.
     * - Nenhum perfil selecionado na configuração: todos os perfis da interface padrão.
     * - Caso contrário: somente os perfis selecionados.
     */
    public static function isPerfilPermitido(): bool
    {
        if (Session::getCurrentInterface() !== 'central') {
            return false;
        }
        $perfis = self::get()['profiles_ids'];
        if ($perfis === []) {
            return true;
        }
        return in_array((int) ($_SESSION['glpiactiveprofile']['id'] ?? 0), $perfis, true);
    }

    // ---------------------------------------------------------------------
    // Quando gerar
    // ---------------------------------------------------------------------

    /**
     * Texto do momento de geração, ex.: "1 dia após a data fim".
     */
    public static function getDescricaoDeslocamento(int $dias): string
    {
        if ($dias === 0) {
            return __('on the end date', 'timeaccess');
        }
        if ($dias > 0) {
            return sprintf(_n('%d day after the end date', '%d days after the end date', $dias, 'timeaccess'), $dias);
        }
        $dias = abs($dias);
        return sprintf(_n('%d day before the end date', '%d days before the end date', $dias, 'timeaccess'), $dias);
    }

    /**
     * @return array<int, string>
     */
    public static function getOpcoesDeslocamento(): array
    {
        $opcoes = [];
        for ($dias = self::DESLOCAMENTO_MIN; $dias <= self::DESLOCAMENTO_MAX; $dias++) {
            $opcoes[$dias] = self::getDescricaoDeslocamento($dias);
        }
        return $opcoes;
    }

    /**
     * A ação automática pode gerar chamados agora? (dia útil / calendário)
     */
    public static function isDiaPermitido(?int $timestamp = null): bool
    {
        $timestamp ??= strtotime(Session::getCurrentTime() ?? 'now');
        $config = self::get();

        if ($config['calendars_id'] > 0) {
            $calendar = new Calendar();
            if ($calendar->getFromDB($config['calendars_id'])) {
                return $calendar->isAWorkingDay($timestamp);
            }
        }
        if ($config['somente_dias_uteis']) {
            return (int) date('N', $timestamp) <= 5;
        }
        return true;
    }

    public static function getCronTask(): ?CronTask
    {
        $task = new CronTask();
        return $task->getFromDBbyName(Agendamento::class, 'gerarRevogacoes') ? $task : null;
    }

    /**
     * @return array{hora_inicio: int, hora_fim: int}
     */
    public static function getHorario(): array
    {
        $task = self::getCronTask();
        return [
            'hora_inicio' => $task !== null ? (int) $task->fields['hourmin'] : self::HORA_INICIO_PADRAO,
            'hora_fim'    => $task !== null ? (int) $task->fields['hourmax'] : self::HORA_FIM_PADRAO,
        ];
    }

    public static function saveHorario(int $inicio, int $fim): void
    {
        $inicio = max(0, min(23, $inicio));
        $fim    = max(1, min(24, $fim));
        if ($fim <= $inicio) {
            $fim = min(24, $inicio + 1);
        }
        $task = self::getCronTask();
        if ($task !== null) {
            $task->update(['id' => $task->getID(), 'hourmin' => $inicio, 'hourmax' => $fim]);
        }
    }

    // ---------------------------------------------------------------------
    // Formulário
    // ---------------------------------------------------------------------

    public static function canConfigure(): bool
    {
        return Session::haveRight('config', UPDATE);
    }

    public static function getFormUrl(): string
    {
        /** @var array $CFG_GLPI */
        global $CFG_GLPI;

        return $CFG_GLPI['root_doc'] . '/plugins/timeaccess/front/config.form.php';
    }

    public static function showForm(): void
    {
        $horas_inicio = [];
        for ($h = 0; $h <= 23; $h++) {
            $horas_inicio[$h] = sprintf('%02d:00', $h);
        }
        $horas_fim = [];
        for ($h = 1; $h <= 24; $h++) {
            $horas_fim[$h] = sprintf('%02d:00', $h);
        }

        TemplateRenderer::getInstance()->display('@timeaccess/config.html.twig', [
            'config'       => self::get(),
            'horario'      => self::getHorario(),
            'horas_inicio' => $horas_inicio,
            'horas_fim'    => $horas_fim,
            'deslocamento' => self::getOpcoesDeslocamento(),
            'modos'        => [
                self::MODO_SELECIONADAS => __('Only in the selected categories', 'timeaccess'),
                self::MODO_TODAS        => __('In all categories', 'timeaccess'),
            ],
            'variaveis'    => implode(' ', self::VARIAVEIS),
            'action'       => self::getFormUrl(),
            'cron_url'     => ($task = self::getCronTask()) !== null ? $task->getLinkURL() : '',
        ]);
    }
}
