<?php

/**
 * -------------------------------------------------------------------------
 * TimeAccess - plugin para GLPI
 * -------------------------------------------------------------------------
 * @license   GPLv2+ https://www.gnu.org/licenses/gpl-2.0.html
 * -------------------------------------------------------------------------
 */

namespace GlpiPlugin\Timeaccess;

use CommonDBChild;
use CommonGLPI;
use CommonITILActor;
use CommonITILObject_CommonITILObject;
use CronTask;
use DateTime;
use Dropdown;
use Glpi\Application\View\TemplateRenderer;
use Glpi\DBAL\QuerySubQuery;
use Glpi\Search\Provider\SQLProvider;
use Group;
use Html;
use ITILFollowup;
use Session;
use Throwable;
use Ticket;
use Ticket_Ticket;
use Toolbox;
use User;

/**
 * Agendamento de acesso registrado em um chamado.
 *
 * Fluxo:
 *  1. O técnico registra o agendamento na aba "Agendamento de acessos" do chamado de liberação.
 *  2. O chamado de liberação é solucionado/fechado normalmente.
 *  3. Na data configurada (por padrão, 1 dia após a data fim), a ação automática
 *     "gerarRevogacoes" abre um chamado de revogação relacionado ao chamado de origem.
 */
class Agendamento extends CommonDBChild
{
    // Relação com o chamado de origem
    public static $itemtype = Ticket::class;
    public static $items_id = 'tickets_id';

    // Basta poder VER o chamado para ver/registrar agendamentos nele
    // (permite corrigir datas mesmo com o chamado de origem já fechado)
    public static $checkParentRights = self::HAVE_VIEW_RIGHT_ON_ITEM;

    // A entidade é copiada do chamado em prepareInputForAdd()
    public static $disableAutoEntityForwarding = true;

    public static $rightname = 'ticket';

    public $dohistory = true;

    public const STATUS_AGUARDANDO = 1;
    public const STATUS_CONCLUIDO  = 2;
    /** A ação automática tentou e não conseguiu gerar o chamado de revogação (continua tentando). */
    public const STATUS_FALHA      = 3;

    /** Status em que o acesso ainda não foi revogado (editável e processado pela ação automática). */
    public const STATUS_PENDENTES = [self::STATUS_AGUARDANDO, self::STATUS_FALHA];

    /**
     * Liberado somente pelo próprio plugin (concluir()) para gravar os campos de controle.
     * Fica fora do $input de propósito: nada que venha do formulário consegue ativá-lo.
     */
    private bool $atualizacaoInterna = false;

    /**
     * Tamanho máximo de cada campo de texto (caracteres). O login fica bem acima do
     * sAMAccountName do AD (20) e cobre logins no formato UPN (usuario@dominio).
     */
    public const LIMITES = [
        'login_usuario'       => 100,
        'grupo_sharepoint'    => 255,
        'caixa_compartilhada' => 255,
        'comment'             => 5000,
    ];

    /** Campos que o usuário pode informar pelo formulário. */
    public const CAMPOS_EDITAVEIS = ['login_usuario', 'begin_date', 'end_date', 'grupo_sharepoint', 'caixa_compartilhada', 'comment'];

    /**
     * Campos que definem O QUE será revogado e QUANDO: alterá-los (ou excluir o agendamento)
     * exige um motivo, registrado no chamado de origem.
     */
    public const CAMPOS_COM_MOTIVO = ['login_usuario', 'begin_date', 'end_date', 'grupo_sharepoint', 'caixa_compartilhada'];

    public static function getTypeName($nb = 0)
    {
        return _n('Access schedule', 'Access schedules', $nb, 'timeaccess');
    }

    public static function getIcon()
    {
        return 'ti ti-calendar-time';
    }

    public static function getNameField()
    {
        return 'login_usuario';
    }

    // ---------------------------------------------------------------------
    // Direitos
    // ---------------------------------------------------------------------

    // Além do direito sobre chamados, o perfil ativo precisa estar liberado na configuração
    // (a interface simplificada / solicitante nunca tem acesso).

    public static function canView(): bool
    {
        return Config::isPerfilPermitido() && Ticket::canView();
    }

    public static function canCreate(): bool
    {
        return Config::isPerfilPermitido() && Session::haveRight('ticket', UPDATE);
    }

    public static function canUpdate(): bool
    {
        return Config::isPerfilPermitido() && Session::haveRight('ticket', UPDATE);
    }

    public static function canPurge(): bool
    {
        return Config::isPerfilPermitido() && Session::haveRight('ticket', UPDATE);
    }

    /**
     * Restrição de visibilidade da lista: o usuário só vê agendamentos cujo chamado de origem
     * (ou o chamado de revogação) ele pode ver, pelas mesmas regras de chamados do GLPI
     * (filas/grupos, observador, requerente, atribuído...). Quem vê todos os chamados não tem restrição.
     *
     * @return array<int|string, mixed> Critério para o WHERE (vazio = sem restrição)
     */
    public static function getVisibilityCriteria(): array
    {
        if (Session::haveRight(Ticket::$rightname, Ticket::READALL)) {
            return [];
        }

        $tickets = Ticket::getTable();
        $linked  = [];
        $query   = [
            'SELECT' => ["$tickets.id"],
            'FROM'   => $tickets,
            'WHERE'  => getEntitiesRestrictCriteria($tickets),
        ];
        $where = SQLProvider::getDefaultWhereCriteria(Ticket::class);
        if ($where !== []) {
            $query['WHERE'][] = $where;
        }
        $join = SQLProvider::getDefaultJoinCriteria(Ticket::class, $tickets, $linked);
        if ($join !== []) {
            $query = array_merge_recursive($query, $join);
        }

        $table = self::getTable();
        return [
            'OR' => [
                "$table.tickets_id"           => new QuerySubQuery($query),
                "$table.tickets_id_revogacao" => new QuerySubQuery($query),
            ],
        ];
    }

    public static function canDelete(): bool
    {
        // Sem lixeira: o agendamento é removido (expurgado) diretamente
        return false;
    }

    public function canUpdateItem(): bool
    {
        // Depois que o chamado de revogação é gerado, o agendamento fica somente leitura
        return $this->isPendente() && parent::canUpdateItem();
    }

    public function canPurgeItem(): bool
    {
        return $this->isPendente() && parent::canPurgeItem();
    }

    /** Acesso ainda não revogado: aguardando a data ou com falha na geração da revogação. */
    public function isPendente(): bool
    {
        return in_array((int) ($this->fields['status'] ?? self::STATUS_AGUARDANDO), self::STATUS_PENDENTES, true);
    }

    public static function getForbiddenActionsForMenu()
    {
        // Agendamentos são criados apenas a partir da aba do chamado
        return ['add', 'template'];
    }

    // ---------------------------------------------------------------------
    // Status
    // ---------------------------------------------------------------------

    /**
     * @return array<int, string>
     */
    public static function getAllStatus(): array
    {
        return [
            self::STATUS_AGUARDANDO => __('Waiting for end date', 'timeaccess'),
            self::STATUS_CONCLUIDO  => __('Completed - revocation ticket created', 'timeaccess'),
            self::STATUS_FALHA      => __('Revocation failed', 'timeaccess'),
        ];
    }

    public static function getStatusName(int $status): string
    {
        return self::getAllStatus()[$status] ?? (string) $status;
    }

    public static function getSpecificValueToDisplay($field, $values, array $options = [])
    {
        if (!is_array($values)) {
            $values = [$field => $values];
        }
        if ($field === 'status') {
            return htmlescape(self::getStatusName((int) $values[$field]));
        }
        return parent::getSpecificValueToDisplay($field, $values, $options);
    }

    public static function getSpecificValueToSelect($field, $name = '', $values = '', array $options = [])
    {
        if (!is_array($values)) {
            $values = [$field => $values];
        }
        if ($field === 'status') {
            $options['display'] = false;
            $options['value']   = $values[$field];
            return Dropdown::showFromArray($name, self::getAllStatus(), $options);
        }
        return parent::getSpecificValueToSelect($field, $name, $values, $options);
    }

    // ---------------------------------------------------------------------
    // Busca (Assistência > Agendamento de acessos)
    // ---------------------------------------------------------------------

    public const SO_LOGIN          = 1;
    public const SO_DATA_INICIO    = 3;
    public const SO_DATA_FIM       = 4;
    public const SO_STATUS         = 7;
    public const SO_CHAMADO_ORIGEM = 8;
    public const SO_CHAMADO_REVOG  = 9;
    public const SO_STATUS_REVOG   = 14;

    public function rawSearchOptions()
    {
        $tab = [];

        $tab[] = [
            'id'   => 'common',
            'name' => self::getTypeName(1),
        ];

        $tab[] = [
            'id'            => (string) self::SO_LOGIN,
            'table'         => self::getTable(),
            'field'         => 'login_usuario',
            'name'          => __('User network login', 'timeaccess'),
            'datatype'      => 'itemlink',
            'massiveaction' => false,
        ];

        $tab[] = [
            'id'            => '2',
            'table'         => self::getTable(),
            'field'         => 'id',
            'name'          => __('ID'),
            'datatype'      => 'number',
            'massiveaction' => false,
        ];

        $tab[] = [
            'id'       => (string) self::SO_DATA_INICIO,
            'table'    => self::getTable(),
            'field'    => 'begin_date',
            'name'     => __('Start date'),
            'datatype' => 'date',
            // Alterar datas exige motivo: só pelo formulário do agendamento
            'massiveaction' => false,
        ];

        $tab[] = [
            'id'       => (string) self::SO_DATA_FIM,
            'table'    => self::getTable(),
            'field'    => 'end_date',
            'name'     => __('End date'),
            'datatype' => 'date',
            'massiveaction' => false,
        ];

        $tab[] = [
            'id'       => '5',
            'table'    => self::getTable(),
            'field'    => 'grupo_sharepoint',
            'name'     => __('SharePoint group', 'timeaccess'),
            'datatype' => 'string',
        ];

        $tab[] = [
            'id'       => '6',
            'table'    => self::getTable(),
            'field'    => 'caixa_compartilhada',
            'name'     => __('Shared mailbox', 'timeaccess'),
            'datatype' => 'string',
        ];

        $tab[] = [
            'id'            => (string) self::SO_STATUS,
            'table'         => self::getTable(),
            'field'         => 'status',
            'name'          => __('Status'),
            'datatype'      => 'specific',
            'searchtype'    => ['equals', 'notequals'],
            'massiveaction' => false,
        ];

        $tab[] = [
            'id'            => (string) self::SO_CHAMADO_ORIGEM,
            'table'         => Ticket::getTable(),
            'field'         => 'id',
            'linkfield'     => 'tickets_id',
            'name'          => __('Origin ticket', 'timeaccess'),
            'datatype'      => 'itemlink',
            'massiveaction' => false,
        ];

        $tab[] = [
            'id'            => (string) self::SO_CHAMADO_REVOG,
            'table'         => Ticket::getTable(),
            'field'         => 'id',
            'linkfield'     => 'tickets_id_revogacao',
            'name'          => __('Revocation ticket', 'timeaccess'),
            'datatype'      => 'itemlink',
            'massiveaction' => false,
        ];

        $tab[] = [
            'id'            => (string) self::SO_STATUS_REVOG,
            'table'         => Ticket::getTable(),
            'field'         => 'status',
            'linkfield'     => 'tickets_id_revogacao',
            'name'          => __('Revocation ticket status', 'timeaccess'),
            'datatype'      => 'specific',
            'searchtype'    => ['equals', 'notequals'],
            'massiveaction' => false,
        ];

        $tab[] = [
            'id'            => '10',
            'table'         => self::getTable(),
            'field'         => 'date_revogacao',
            'name'          => __('Revocation ticket creation date', 'timeaccess'),
            'datatype'      => 'datetime',
            'massiveaction' => false,
        ];

        $tab[] = [
            'id'            => '15',
            'table'         => self::getTable(),
            'field'         => 'tentativas',
            'name'          => __('Failed revocation attempts', 'timeaccess'),
            'datatype'      => 'number',
            'massiveaction' => false,
        ];

        $tab[] = [
            'id'            => '16',
            'table'         => self::getTable(),
            'field'         => 'ultimo_erro',
            'name'          => __('Last revocation error', 'timeaccess'),
            'datatype'      => 'text',
            'massiveaction' => false,
        ];

        $tab[] = [
            'id'            => '11',
            'table'         => User::getTable(),
            'field'         => 'name',
            'linkfield'     => 'users_id_usuario',
            'name'          => __('User (GLPI)', 'timeaccess'),
            'datatype'      => 'dropdown',
            'right'         => 'all',
            'massiveaction' => false,
        ];

        $tab[] = [
            'id'       => '12',
            'table'    => self::getTable(),
            'field'    => 'comment',
            'name'     => __('Comments'),
            'datatype' => 'text',
        ];

        $tab[] = [
            'id'            => '13',
            'table'         => User::getTable(),
            'field'         => 'name',
            'linkfield'     => 'users_id',
            'name'          => __('Registered by', 'timeaccess'),
            'datatype'      => 'dropdown',
            'right'         => 'all',
            'massiveaction' => false,
        ];

        $tab[] = [
            'id'            => '80',
            'table'         => 'glpi_entities',
            'field'         => 'completename',
            'name'          => \Entity::getTypeName(1),
            'datatype'      => 'dropdown',
            'massiveaction' => false,
        ];

        $tab[] = [
            'id'            => '19',
            'table'         => self::getTable(),
            'field'         => 'date_mod',
            'name'          => __('Last update'),
            'datatype'      => 'datetime',
            'massiveaction' => false,
        ];

        $tab[] = [
            'id'            => '121',
            'table'         => self::getTable(),
            'field'         => 'date_creation',
            'name'          => __('Creation date'),
            'datatype'      => 'datetime',
            'massiveaction' => false,
        ];

        return $tab;
    }

    /**
     * Atalhos da lista para a gestão: aguardando, concluídos e todos.
     *
     * @return array<int, array{label: string, url: string, icon: string, count: int}>
     */
    public static function getFiltrosRapidos(): array
    {
        $base = self::getSearchURL();
        $url  = static function (?int $status) use ($base): string {
            $params = [
                'reset' => 'reset',
                'sort'  => [self::SO_DATA_FIM],
                'order' => ['ASC'],
            ];
            if ($status !== null) {
                $params['criteria'] = [[
                    'field'      => self::SO_STATUS,
                    'searchtype' => 'equals',
                    'value'      => $status,
                ]];
            }
            return $base . '?' . Toolbox::append_params($params);
        };

        // Mesmas restrições da lista: entidade + chamados que o usuário pode ver
        $table  = self::getTable();
        $where  = getEntitiesRestrictCriteria($table);
        $visib  = self::getVisibilityCriteria();
        if ($visib !== []) {
            $where[] = $visib;
        }
        $contar = static fn (array $extra): int => countElementsInTable($table, array_merge($where, $extra));

        return [
            [
                'label' => __('Waiting for end date', 'timeaccess'),
                'url'   => $url(self::STATUS_AGUARDANDO),
                'icon'  => 'ti ti-hourglass',
                'count' => $contar(["$table.status" => self::STATUS_AGUARDANDO]),
            ],
            [
                'label' => __('Completed', 'timeaccess'),
                'url'   => $url(self::STATUS_CONCLUIDO),
                'icon'  => 'ti ti-circle-check',
                'count' => $contar(["$table.status" => self::STATUS_CONCLUIDO]),
            ],
            [
                'label' => __('Revocation failed', 'timeaccess'),
                'url'   => $url(self::STATUS_FALHA),
                'icon'  => 'ti ti-alert-triangle',
                'count' => $contar(["$table.status" => self::STATUS_FALHA]),
                'alerta' => true,
            ],
            [
                'label' => __('All'),
                'url'   => $url(null),
                'icon'  => 'ti ti-list',
                'count' => $contar([]),
            ],
        ];
    }

    // ---------------------------------------------------------------------
    // Aba no chamado
    // ---------------------------------------------------------------------

    public static function countForOrigin(int $tickets_id): int
    {
        return countElementsInTable(self::getTable(), ['tickets_id' => $tickets_id]);
    }

    public static function countForRevogacao(int $tickets_id): int
    {
        return countElementsInTable(self::getTable(), ['tickets_id_revogacao' => $tickets_id]);
    }

    public static function getTabLabel(): string
    {
        return _n('Access schedule', 'Access schedules', Session::getPluralNumber(), 'timeaccess');
    }

    public function getTabNameForItem(CommonGLPI $item, $withtemplate = 0)
    {
        if (!$item instanceof Ticket || $item->isNewItem() || !self::canView()) {
            return '';
        }

        $nb_origem = self::countForOrigin($item->getID());
        $nb_revog  = self::countForRevogacao($item->getID());

        // A aba aparece nas categorias configuradas (ou em todas), ou se o chamado
        // já tem agendamentos (como origem ou como chamado de revogação)
        if (
            $nb_origem === 0
            && $nb_revog === 0
            && !Config::isCategoriaPermitida((int) $item->fields['itilcategories_id'])
        ) {
            return '';
        }

        $nb = $_SESSION['glpishow_count_on_tabs'] ? $nb_origem + $nb_revog : 0;
        return self::createTabEntry(self::getTabLabel(), $nb, self::class);
    }

    public static function displayTabContentForItem(CommonGLPI $item, $tabnum = 1, $withtemplate = 0)
    {
        if ($item instanceof Ticket) {
            self::showForTicket($item);
            return true;
        }
        return false;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private static function getRowsForDisplay(array $where): array
    {
        /** @var \DBmysql $DB */
        global $DB;

        $rows = [];
        $iterator = $DB->request([
            'FROM'  => self::getTable(),
            'WHERE' => $where,
            'ORDER' => ['end_date ASC', 'id ASC'],
        ]);

        $agendamento = new self();
        foreach ($iterator as $data) {
            $agendamento->getFromResultSet($data);

            $usuario = $data['login_usuario'];
            if ((int) $data['users_id_usuario'] > 0) {
                $nome = getUserName((int) $data['users_id_usuario']);
                if ($nome !== '' && $nome !== $data['login_usuario']) {
                    $usuario = sprintf('%s (%s)', $data['login_usuario'], $nome);
                }
            }

            $rows[] = [
                'id'                   => (int) $data['id'],
                'usuario'              => $usuario,
                'begin_date'           => Html::convDate($data['begin_date']),
                'end_date'             => Html::convDate($data['end_date']),
                'grupo_sharepoint'     => $data['grupo_sharepoint'],
                'caixa_compartilhada'  => $data['caixa_compartilhada'],
                'comment'              => $data['comment'],
                'status'               => (int) $data['status'],
                'status_label'         => self::getStatusName((int) $data['status'])
                    . ((int) $data['status'] === self::STATUS_FALHA ? ' (' . sprintf(_n('%d attempt', '%d attempts', (int) $data['tentativas'], 'timeaccess'), (int) $data['tentativas']) . ')' : ''),
                'ultimo_erro'          => (string) ($data['ultimo_erro'] ?? ''),
                'tickets_id'           => (int) $data['tickets_id'],
                'tickets_id_revogacao' => (int) $data['tickets_id_revogacao'],
                'form_url'             => self::getFormURLWithID((int) $data['id']),
                'can_update'           => $agendamento->canUpdateItem(),
            ];
        }
        return $rows;
    }

    public static function showForTicket(Ticket $ticket): void
    {
        $tickets_id = $ticket->getID();

        $origem    = self::getRowsForDisplay(['tickets_id' => $tickets_id]);
        $revogacao = self::getRowsForDisplay(['tickets_id_revogacao' => $tickets_id]);

        $permitida = Config::isCategoriaPermitida((int) $ticket->fields['itilcategories_id']);
        $can_add   = self::canCreate() && $ticket->canViewItem() && ($permitida || $origem !== []);

        // No chamado de revogação, só mostra o formulário se a categoria dele também tiver a aba
        if ($revogacao !== [] && $origem === [] && !$permitida) {
            $can_add = false;
        }

        TemplateRenderer::getInstance()->display('@timeaccess/ticket_tab.html.twig', [
            'ticket'      => $ticket,
            'origem'      => $origem,
            'revogacao'   => $revogacao,
            'can_add'     => $can_add,
            'form_action' => self::getFormURL(),
            'ticket_url'  => Ticket::getFormURL() . '?id=',
            'aguardando'  => self::STATUS_AGUARDANDO,
            'falha'       => self::STATUS_FALHA,
            'quando'      => Config::getDescricaoDeslocamento(Config::get()['deslocamento_dias']),
            'limites'     => self::LIMITES,
        ]);
    }

    // ---------------------------------------------------------------------
    // Formulário completo (edição)
    // ---------------------------------------------------------------------

    public function getFormFields(): array
    {
        return [];
    }

    public function showForm($ID, array $options = [])
    {
        $this->initForm($ID, $options);

        TemplateRenderer::getInstance()->display('@timeaccess/agendamento_form.html.twig', [
            'item'        => $this,
            'params'      => $options,
            'field_order' => [],
            'no_header'   => false,
            'readonly'    => !$this->isNewItem() && !$this->canUpdateItem(),
            'status_name' => self::getStatusName((int) ($this->fields['status'] ?? self::STATUS_AGUARDANDO)),
            'falha'       => (int) ($this->fields['status'] ?? 0) === self::STATUS_FALHA,
            'ticket_url'  => Ticket::getFormURL() . '?id=',
            'limites'     => self::LIMITES,
        ]);
        return true;
    }

    // ---------------------------------------------------------------------
    // Validação
    // ---------------------------------------------------------------------

    /**
     * Valida e normaliza os campos editáveis.
     *
     * @param array<string, mixed> $input
     * @param array<string, mixed> $current Valores atuais (vazio na criação)
     *
     * @return array<string, mixed>|false
     */
    private function validateInput(array $input, array $current)
    {
        foreach (['login_usuario', 'grupo_sharepoint', 'caixa_compartilhada'] as $campo) {
            if (array_key_exists($campo, $input)) {
                $input[$campo] = trim((string) $input[$campo]);
            }
        }

        $valores = array_merge($current, $input);

        if (($valores['login_usuario'] ?? '') === '') {
            Session::addMessageAfterRedirect(htmlescape(__('The user network login is required.', 'timeaccess')), false, ERROR);
            return false;
        }

        // Login em uma linha só, sem espaços nem caracteres de controle
        if (array_key_exists('login_usuario', $input) && preg_match('/[\s\x00-\x1F\x7F]/u', $input['login_usuario'])) {
            Session::addMessageAfterRedirect(htmlescape(__('The user network login cannot contain spaces or line breaks.', 'timeaccess')), false, ERROR);
            return false;
        }

        // Tamanho máximo de cada campo (evita erro de banco e dados truncados)
        foreach (self::LIMITES as $campo => $limite) {
            if (array_key_exists($campo, $input) && mb_strlen((string) $input[$campo]) > $limite) {
                Session::addMessageAfterRedirect(
                    htmlescape(sprintf(__('The field "%1$s" accepts at most %2$d characters.', 'timeaccess'), self::getNomeCampo($campo), $limite)),
                    false,
                    ERROR
                );
                return false;
            }
        }

        $begin = self::normalizeDate($valores['begin_date'] ?? null);
        $end   = self::normalizeDate($valores['end_date'] ?? null);
        if ($begin === null || $end === null) {
            Session::addMessageAfterRedirect(htmlescape(__('Start date and end date are required.', 'timeaccess')), false, ERROR);
            return false;
        }
        if ($end < $begin) {
            Session::addMessageAfterRedirect(htmlescape(__('The end date must be equal to or after the start date.', 'timeaccess')), false, ERROR);
            return false;
        }
        if (array_key_exists('begin_date', $input)) {
            $input['begin_date'] = $begin;
        }
        if (array_key_exists('end_date', $input)) {
            $input['end_date'] = $end;
        }

        if (($valores['grupo_sharepoint'] ?? '') === '' && ($valores['caixa_compartilhada'] ?? '') === '') {
            Session::addMessageAfterRedirect(
                htmlescape(__('Inform at least the SharePoint group or the shared mailbox that was granted.', 'timeaccess')),
                false,
                ERROR
            );
            return false;
        }

        // Tenta vincular o login a um usuário do GLPI (usuários importados do AD)
        if (array_key_exists('login_usuario', $input)) {
            $user = new User();
            $input['users_id_usuario'] = $user->getFromDBbyName($input['login_usuario']) ? $user->getID() : 0;
        }

        if (self::getDataGeracao($end) < self::today()) {
            Session::addMessageAfterRedirect(
                htmlescape(__('The revocation date has already passed: the revocation ticket will be created on the next run of the automatic action.', 'timeaccess')),
                false,
                WARNING
            );
        }

        return $input;
    }

    public function prepareInputForAdd($input)
    {
        // Lista fechada: campos de controle (status, tentativas, autor, datas de registro...) nunca vêm
        // de fora, seja pelo formulário, pela API REST ou por qualquer outro caminho
        $input = array_intersect_key($input, array_flip([...self::CAMPOS_EDITAVEIS, 'tickets_id']));

        $ticket = new Ticket();
        if (!$ticket->getFromDB((int) ($input['tickets_id'] ?? 0))) {
            Session::addMessageAfterRedirect(htmlescape(__('Invalid ticket.', 'timeaccess')), false, ERROR);
            return false;
        }
        $input['entities_id'] = $ticket->fields['entities_id'];
        $input['status']      = self::STATUS_AGUARDANDO;
        $input['users_id']    = Session::getLoginUserID() ?: 0;

        $input = $this->validateInput($input, []);
        if ($input === false) {
            return false;
        }

        return parent::prepareInputForAdd($input);
    }

    public function prepareInputForUpdate($input)
    {
        if ($this->atualizacaoInterna) {
            // Atualização feita pelo próprio plugin (concluir()): grava somente os campos de controle
            return parent::prepareInputForUpdate(array_intersect_key(
                $input,
                array_flip(['id', 'status', 'tickets_id_revogacao', 'date_revogacao', 'tentativas', 'ultimo_erro'])
            ));
        }

        // Lista fechada: o chamado de origem e os campos de controle não podem ser alterados
        // (formulário, API REST, ação em massa...). "_mudancas" é calculado aqui, nunca aceito de fora.
        $input = array_intersect_key(
            $input,
            array_flip([...self::CAMPOS_EDITAVEIS, 'id', '_motivo_alteracao', '_chamado_solicitacao'])
        );

        if (!$this->isPendente()) {
            Session::addMessageAfterRedirect(
                htmlescape(__('This access schedule can no longer be changed: the revocation ticket was already created.', 'timeaccess')),
                false,
                ERROR
            );
            return false;
        }

        $input = $this->validateInput($input, $this->fields);
        if ($input === false) {
            return false;
        }

        // Alterar o login, as datas, o grupo ou a caixa exige um motivo (fica registrado no chamado de origem)
        $mudancas = [];
        foreach (self::CAMPOS_COM_MOTIVO as $campo) {
            if (array_key_exists($campo, $input) && (string) $input[$campo] !== (string) ($this->fields[$campo] ?? '')) {
                $mudancas[$campo] = [(string) ($this->fields[$campo] ?? ''), (string) $input[$campo]];
            }
        }
        if ($mudancas === []) {
            unset($input['_motivo_alteracao'], $input['_chamado_solicitacao']);
        } else {
            $motivo = self::lerMotivo($input);
            if ($motivo === '') {
                Session::addMessageAfterRedirect(
                    htmlescape(__('Inform the reason for the change (user login, dates, SharePoint group or shared mailbox).', 'timeaccess')),
                    false,
                    ERROR
                );
                return false;
            }

            // Número do chamado da solicitação: vazio ou só dígitos
            $bruto = $input['_chamado_solicitacao'] ?? '';
            $bruto = is_scalar($bruto) ? trim((string) $bruto) : 'x';
            if ($bruto !== '' && !ctype_digit($bruto)) {
                Session::addMessageAfterRedirect(htmlescape(__('Invalid ticket.', 'timeaccess')), false, ERROR);
                return false;
            }
            $solicitacao = (int) $bruto;
            if ($solicitacao > 0) {
                $ticket = new Ticket();
                if (!$ticket->getFromDB($solicitacao) || !$ticket->canViewItem()) {
                    Session::addMessageAfterRedirect(
                        htmlescape(sprintf(__('Request ticket %d was not found or you cannot see it.', 'timeaccess'), $solicitacao)),
                        false,
                        ERROR
                    );
                    return false;
                }
            }

            $input['_motivo_alteracao']    = $motivo;
            $input['_chamado_solicitacao'] = $solicitacao;
            $input['_mudancas']            = $mudancas;
        }

        return parent::prepareInputForUpdate($input);
    }

    /** Motivo informado (texto simples; qualquer outro tipo conta como vazio). */
    private static function lerMotivo(array $input): string
    {
        $motivo = $input['_motivo_alteracao'] ?? '';
        return is_string($motivo) ? trim($motivo) : '';
    }

    public function post_updateItem($history = true)
    {
        parent::post_updateItem($history);

        $mudancas = $this->input['_mudancas'] ?? [];
        if ($this->atualizacaoInterna || $mudancas === [] || array_intersect(array_keys($mudancas), $this->updates) === []) {
            return;
        }
        $this->registrarNoChamadoDeOrigem(
            $mudancas,
            (string) $this->input['_motivo_alteracao'],
            (int) ($this->input['_chamado_solicitacao'] ?? 0)
        );
    }

    /**
     * Excluir um agendamento pendente cancela a revogação: exige motivo, como as alterações.
     */
    public function pre_deleteItem()
    {
        if (!$this->isPendente()) {
            return true;
        }
        if (self::lerMotivo((array) $this->input) === '') {
            Session::addMessageAfterRedirect(
                htmlescape(__('Inform the reason for deleting this access schedule: its revocation ticket will no longer be created.', 'timeaccess')),
                false,
                ERROR
            );
            return false;
        }
        return true;
    }

    public function post_purgeItem()
    {
        parent::post_purgeItem();

        $motivo = self::lerMotivo((array) $this->input);
        if ($motivo !== '' && in_array((int) ($this->fields['status'] ?? 0), self::STATUS_PENDENTES, true)) {
            $this->registrarNoChamadoDeOrigem(null, $motivo, 0);
        }
    }

    /**
     * Registra no chamado de origem (acompanhamento privado) quem alterou ou excluiu o agendamento,
     * o que mudou e por quê. Se informado, relaciona o chamado da solicitação.
     *
     * @param array<string, array{0: string, 1: string}>|null $mudancas null = exclusão
     */
    private function registrarNoChamadoDeOrigem(?array $mudancas, string $motivo, int $solicitacao): void
    {
        $origem = new Ticket();
        if (!$origem->getFromDB((int) $this->fields['tickets_id'])) {
            return;
        }

        $usuario = getUserName((int) Session::getLoginUserID());
        if ($mudancas === null) {
            $linhas = [
                sprintf(__('Access schedule of %1$s deleted by %2$s. Its revocation ticket will not be created.', 'timeaccess'), $this->fields['login_usuario'], $usuario),
                sprintf(__('Period: %1$s to %2$s', 'timeaccess'), Html::convDate($this->fields['begin_date']), Html::convDate($this->fields['end_date'])),
            ];
            foreach (['grupo_sharepoint', 'caixa_compartilhada'] as $campo) {
                if (trim((string) $this->fields[$campo]) !== '') {
                    $linhas[] = self::getNomeCampo($campo) . ': ' . $this->fields[$campo];
                }
            }
        } else {
            $linhas = [sprintf(__('Access schedule of %1$s changed by %2$s.', 'timeaccess'), $mudancas['login_usuario'][0] ?? $this->fields['login_usuario'], $usuario)];
            foreach ($mudancas as $campo => [$antes, $depois]) {
                if (in_array($campo, ['begin_date', 'end_date'], true)) {
                    $antes  = Html::convDate($antes);
                    $depois = Html::convDate($depois);
                }
                $linhas[] = sprintf('%1$s: %2$s → %3$s', self::getNomeCampo($campo), $antes !== '' ? $antes : '-', $depois !== '' ? $depois : '-');
            }
        }
        $linhas[] = __('Reason', 'timeaccess') . ': ' . $motivo;
        if ($solicitacao > 0) {
            $linhas[] = sprintf(__('Request ticket: %d', 'timeaccess'), $solicitacao);
        }

        try {
            (new ITILFollowup())->add([
                'itemtype'   => Ticket::class,
                'items_id'   => (int) $origem->getID(),
                'content'    => '<p>' . implode('<br>', array_map('htmlescape', $linhas)) . '</p>',
                'is_private' => 1,
                '_no_reopen' => 1,
            ]);

            // Relaciona o chamado da solicitação ao chamado de origem (se ainda não estiverem)
            if ($solicitacao > 0 && $solicitacao !== (int) $origem->getID()) {
                $ja_ligados = countElementsInTable(Ticket_Ticket::getTable(), [
                    'OR' => [
                        ['tickets_id_1' => $origem->getID(), 'tickets_id_2' => $solicitacao],
                        ['tickets_id_1' => $solicitacao, 'tickets_id_2' => $origem->getID()],
                    ],
                ]);
                if ($ja_ligados === 0) {
                    (new Ticket_Ticket())->add([
                        'tickets_id_1' => (int) $origem->getID(),
                        'tickets_id_2' => $solicitacao,
                        'link'         => CommonITILObject_CommonITILObject::LINK_TO,
                    ]);
                }
            }
        } catch (Throwable $e) {
            Toolbox::logInFile('timeaccess', sprintf("Agendamento %d: não foi possível registrar a alteração no chamado de origem: %s\n", $this->getID(), $e->getMessage()));
        }
    }

    private static function getNomeCampo(string $campo): string
    {
        return match ($campo) {
            'begin_date'          => __('Start date'),
            'end_date'            => __('End date'),
            'login_usuario'       => __('User network login', 'timeaccess'),
            'grupo_sharepoint'    => __('SharePoint group', 'timeaccess'),
            'caixa_compartilhada' => __('Shared mailbox', 'timeaccess'),
            'comment'             => __('Comments'),
            default               => $campo,
        };
    }

    private static function normalizeDate(mixed $value): ?string
    {
        if (!is_string($value) || trim($value) === '' || $value === 'NULL') {
            return null;
        }
        $date = DateTime::createFromFormat('!Y-m-d', substr(trim($value), 0, 10));
        return $date === false ? null : $date->format('Y-m-d');
    }

    private static function today(): string
    {
        return substr(Session::getCurrentTime() ?? date('Y-m-d H:i:s'), 0, 10);
    }

    /**
     * Data em que o chamado de revogação deve ser gerado para uma data fim.
     */
    public static function getDataGeracao(string $end_date): string
    {
        return (new DateTime($end_date))
            ->modify(sprintf('%+d days', Config::get()['deslocamento_dias']))
            ->format('Y-m-d');
    }

    // ---------------------------------------------------------------------
    // Ação automática: geração dos chamados de revogação
    // ---------------------------------------------------------------------

    /**
     * @return array<string, string>
     */
    public static function cronInfo($name)
    {
        if ($name === 'gerarRevogacoes') {
            return [
                'description' => __('Create the access revocation tickets for access schedules that reached their end date', 'timeaccess'),
            ];
        }
        return [];
    }

    /**
     * Executada pela ação automática "gerarRevogacoes" (a cada hora, dentro do horário configurado).
     *
     * @return int 1 = executou com trabalho realizado, 0 = nada a fazer, -1 = erro
     */
    public static function cronGerarRevogacoes(?CronTask $task = null): int
    {
        if (!Config::isDiaPermitido()) {
            $task?->log(__('Not a working day: no ticket created.', 'timeaccess'));
            return 0;
        }

        $resultado = self::gerarRevogacoes();

        if ($task !== null) {
            $task->addVolume($resultado['criados']);
            foreach ($resultado['mensagens'] as $mensagem) {
                $task->log($mensagem);
            }
        }

        if ($resultado['erros'] > 0) {
            return -1;
        }
        return $resultado['criados'] > 0 ? 1 : 0;
    }

    /**
     * Gera um chamado de revogação para cada agendamento cuja data de geração chegou.
     *
     * O chamado de origem NÃO precisa estar ativo: mesmo na lixeira (ou já removido),
     * o acesso liberado continua valendo e precisa ser revogado.
     *
     * @return array{criados: int, erros: int, mensagens: string[]}
     */
    public static function gerarRevogacoes(): array
    {
        /** @var \DBmysql $DB */
        global $DB;

        $config = Config::get();

        // Data de geração = data fim + deslocamento  =>  data fim <= hoje - deslocamento
        $limite = (new DateTime(self::today()))
            ->modify(sprintf('%+d days', -$config['deslocamento_dias']))
            ->format('Y-m-d');

        $iterator = $DB->request([
            'FROM'  => self::getTable(),
            'WHERE' => [
                // Inclui os que falharam antes: a ação automática continua tentando
                'status'   => self::STATUS_PENDENTES,
                'end_date' => ['<=', $limite],
            ],
            'ORDER' => ['end_date ASC', 'id ASC'],
        ]);

        return self::revogarLinhas($iterator, $config);
    }

    /**
     * Gera agora a revogação de todos os agendamentos pendentes de um chamado de origem.
     * Usada antes do expurgo do chamado, para que nenhum acesso fique sem revogação.
     *
     * @return array{criados: int, erros: int, mensagens: string[]}
     */
    public static function revogarPendentesDoChamado(int $tickets_id): array
    {
        /** @var \DBmysql $DB */
        global $DB;

        $iterator = $DB->request([
            'FROM'  => self::getTable(),
            'WHERE' => [
                'tickets_id' => $tickets_id,
                'status'     => self::STATUS_PENDENTES,
            ],
            'ORDER' => ['id ASC'],
        ]);

        return self::revogarLinhas($iterator, Config::get());
    }

    /**
     * @param iterable<array<string, mixed>> $linhas
     * @param array<string, mixed>           $config
     *
     * @return array{criados: int, erros: int, mensagens: string[]}
     */
    private static function revogarLinhas(iterable $linhas, array $config): array
    {
        $resultado = ['criados' => 0, 'erros' => 0, 'mensagens' => []];

        foreach ($linhas as $row) {
            $origem_id = (int) $row['tickets_id'];
            $motivo    = '';
            try {
                $novo_id = self::criarChamadoRevogacao($row, $config, $motivo);
            } catch (Throwable $e) {
                Toolbox::logInFile('timeaccess', sprintf("Erro ao gerar revogação do agendamento %d: %s\n", $row['id'], $e->getMessage()));
                $motivo  = $e->getMessage();
                $novo_id = 0;
            }

            if ($novo_id <= 0) {
                $resultado['erros']++;
                $resultado['mensagens'][] = sprintf(
                    __('Failed to create the revocation ticket for ticket %d', 'timeaccess'),
                    $origem_id
                ) . ($motivo !== '' ? ': ' . $motivo : '');
                self::registrarFalha($row, $motivo);
                continue;
            }

            if (!self::concluir((int) $row['id'], $novo_id)) {
                // O chamado foi criado, mas o agendamento não foi marcado: registra para conferência manual
                Toolbox::logInFile('timeaccess', sprintf(
                    "Chamado de revogação %d criado, mas o agendamento %d não foi marcado como concluído\n",
                    $novo_id,
                    $row['id']
                ));
                $resultado['erros']++;
            }

            $resultado['criados']++;
            $resultado['mensagens'][] = sprintf(
                __('Ticket %1$d created to revoke the accesses of %2$s (ticket %3$d)', 'timeaccess'),
                $novo_id,
                $row['login_usuario'],
                $origem_id
            );
        }

        return $resultado;
    }

    /**
     * Marca o agendamento como concluído, gravando o chamado de revogação gerado.
     * É o único caminho que altera os campos de controle (status / chamado de revogação).
     */
    private static function concluir(int $id, int $tickets_id_revogacao): bool
    {
        $agendamento = new self();
        if (!$agendamento->getFromDB($id)) {
            return false;
        }
        $agendamento->atualizacaoInterna = true;
        try {
            return (bool) $agendamento->update([
                'id'                   => $id,
                'status'               => self::STATUS_CONCLUIDO,
                'tickets_id_revogacao' => $tickets_id_revogacao,
                'date_revogacao'       => Session::getCurrentTime(),
                'ultimo_erro'          => '',
            ]);
        } finally {
            $agendamento->atualizacaoInterna = false;
        }
    }

    /**
     * Registra que a revogação não pôde ser gerada: o agendamento passa para "Falha na revogação"
     * (a ação automática continua tentando) e, na PRIMEIRA falha, um acompanhamento privado é
     * adicionado ao chamado de origem para avisar a fila responsável.
     *
     * @param array<string, mixed> $row
     */
    private static function registrarFalha(array $row, string $motivo): void
    {
        $motivo = trim($motivo) !== '' ? trim($motivo) : __('Unknown error, see the timeaccess log file.', 'timeaccess');
        $tentativas = (int) ($row['tentativas'] ?? 0) + 1;

        $agendamento = new self();
        if (!$agendamento->getFromDB((int) $row['id'])) {
            return;
        }
        $agendamento->atualizacaoInterna = true;
        try {
            $agendamento->update([
                'id'          => (int) $row['id'],
                'status'      => self::STATUS_FALHA,
                'tentativas'  => $tentativas,
                'ultimo_erro' => Toolbox::substr($motivo, 0, 1000),
            ]);
        } finally {
            $agendamento->atualizacaoInterna = false;
        }

        // Avisa no chamado de origem só na primeira falha (as tentativas seguintes não repetem o aviso)
        if ((int) $row['status'] === self::STATUS_FALHA) {
            return;
        }
        $origem = new Ticket();
        if (!$origem->getFromDB((int) $row['tickets_id'])) {
            return;
        }

        $linhas = [
            sprintf(
                __('It was not possible to create the revocation ticket for the access of %1$s, which ended on %2$s.', 'timeaccess'),
                $row['login_usuario'],
                Html::convDate($row['end_date'])
            ),
        ];
        if (trim((string) $row['grupo_sharepoint']) !== '') {
            $linhas[] = __('SharePoint group', 'timeaccess') . ': ' . $row['grupo_sharepoint'];
        }
        if (trim((string) $row['caixa_compartilhada']) !== '') {
            $linhas[] = __('Shared mailbox', 'timeaccess') . ': ' . $row['caixa_compartilhada'];
        }
        $linhas[] = __('Reason', 'timeaccess') . ': ' . $motivo;
        $linhas[] = __('The automatic action will try again on its next run. Revoke the access manually or fix the plugin configuration.', 'timeaccess');

        try {
            (new ITILFollowup())->add([
                'itemtype'   => Ticket::class,
                'items_id'   => (int) $origem->getID(),
                'content'    => '<p>' . implode('<br>', array_map('htmlescape', $linhas)) . '</p>',
                'is_private' => 1,
                // Não reabre o chamado de origem (normalmente já solucionado/fechado)
                '_no_reopen' => 1,
            ]);
        } catch (Throwable $e) {
            Toolbox::logInFile('timeaccess', sprintf("Agendamento %d: não foi possível adicionar o acompanhamento de falha: %s\n", $row['id'], $e->getMessage()));
        }
    }

    /**
     * Ponto de partida para capturar as mensagens de erro do GLPI.
     * Na ação automática (modo cron) o GLPI não guarda as mensagens na sessão: grava em files/_log/cron.log.
     *
     * @return array{cron: bool, sessao: int, log: int}
     */
    private static function marcarMensagensDeErro(): array
    {
        $log = GLPI_LOG_DIR . '/cron.log';
        clearstatcache(true, $log);
        return [
            'cron'   => Session::isCron(),
            'sessao' => count($_SESSION['MESSAGE_AFTER_REDIRECT'][ERROR] ?? []),
            'log'    => is_file($log) ? (int) filesize($log) : 0,
        ];
    }

    /**
     * Mensagens de erro registradas pelo GLPI desde marcarMensagensDeErro(), em texto simples.
     *
     * @param array{cron: bool, sessao: int, log: int} $marca
     */
    private static function lerMensagensDeErro(array $marca): string
    {
        if ($marca['cron']) {
            $log = GLPI_LOG_DIR . '/cron.log';
            clearstatcache(true, $log);
            $novo = is_file($log) ? (string) @file_get_contents($log, false, null, $marca['log']) : '';
            // Remove as linhas de data/usuário que o GLPI grava antes de cada mensagem
            $linhas = array_filter(
                preg_split('/\R/', $novo),
                static fn ($l) => trim($l) !== '' && !preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2} \[/', $l)
            );
        } else {
            $linhas = array_map('strval', array_slice($_SESSION['MESSAGE_AFTER_REDIRECT'][ERROR] ?? [], $marca['sessao']));
        }
        return trim(html_entity_decode(strip_tags(implode(' ', $linhas)), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
    }

    /**
     * Valores das variáveis dos modelos de título e descrição.
     *
     * @param array<string, mixed> $row
     * @param Ticket|null          $origem Chamado de origem (null se já não existir)
     *
     * @return array<string, string>
     */
    public static function getVariaveis(array $row, ?Ticket $origem): array
    {
        $usuario = (int) ($row['users_id_usuario'] ?? 0) > 0 ? getUserName((int) $row['users_id_usuario']) : '';

        return [
            '{login}'               => (string) $row['login_usuario'],
            '{usuario}'             => $usuario,
            '{grupo_sharepoint}'    => (string) $row['grupo_sharepoint'],
            '{caixa_compartilhada}' => (string) $row['caixa_compartilhada'],
            '{data_inicio}'         => (string) Html::convDate($row['begin_date']),
            '{data_fim}'            => (string) Html::convDate($row['end_date']),
            '{chamado_origem}'      => (string) (int) $row['tickets_id'],
            '{titulo_origem}'       => $origem !== null ? (string) $origem->fields['name'] : '',
            '{comentario}'          => trim((string) ($row['comment'] ?? '')),
        ];
    }

    /**
     * Aplica um modelo de texto. Linhas cujas variáveis estão todas vazias são removidas
     * (ex.: "Caixa compartilhada: {caixa_compartilhada}" some quando não há caixa).
     *
     * @param array<string, string> $variaveis
     */
    public static function aplicarModelo(string $modelo, array $variaveis): string
    {
        $linhas = [];
        foreach (preg_split('/\R/', $modelo) as $linha) {
            preg_match_all('/\{[a-z_]+\}/', $linha, $encontradas);
            $usadas = array_intersect($encontradas[0], array_keys($variaveis));
            if ($usadas !== []) {
                $preenchidas = array_filter($usadas, static fn ($v) => trim($variaveis[$v]) !== '');
                if ($preenchidas === []) {
                    continue;
                }
            }
            $linhas[] = strtr($linha, $variaveis);
        }
        return trim(implode("\n", $linhas));
    }

    /**
     * Converte o texto do modelo (texto simples) em HTML para a descrição do chamado.
     */
    public static function textoParaHtml(string $texto): string
    {
        $html = '';
        foreach (preg_split('/\n\s*\n/', $texto) as $paragrafo) {
            $paragrafo = trim($paragrafo);
            if ($paragrafo === '') {
                continue;
            }
            $html .= '<p>' . implode('<br>', array_map('htmlescape', preg_split('/\n/', $paragrafo))) . '</p>';
        }
        return $html;
    }

    /**
     * Cria o chamado de revogação de um agendamento e o relaciona ao chamado de origem.
     * Se o chamado de origem já não existir, o chamado é criado mesmo assim, com os dados do agendamento.
     *
     * @param array<string, mixed> $row
     * @param array<string, mixed> $config
     *
     * @return int ID do chamado criado (0 em caso de falha)
     */
    private static function criarChamadoRevogacao(array $row, array $config, string &$motivo = ''): int
    {
        $origem = new Ticket();
        if (!$origem->getFromDB((int) $row['tickets_id'])) {
            $origem = null;
            Toolbox::logInFile('timeaccess', sprintf(
                "Agendamento %d: chamado de origem %d não existe mais; a revogação será criada só com os dados do agendamento\n",
                $row['id'],
                $row['tickets_id']
            ));
        }

        $actors = ['requester' => [], 'observer' => [], 'assign' => []];
        if ($origem !== null) {
            // Requerentes: os mesmos do chamado de origem
            foreach ($origem->getUsers(CommonITILActor::REQUESTER) as $user) {
                $actors['requester'][] = [
                    'itemtype'          => User::class,
                    'items_id'          => (int) $user['users_id'],
                    'use_notification'  => (int) $user['use_notification'],
                    'alternative_email' => (string) $user['alternative_email'],
                ];
            }
            foreach ($origem->getGroups(CommonITILActor::REQUESTER) as $group) {
                $actors['requester'][] = ['itemtype' => Group::class, 'items_id' => (int) $group['groups_id']];
            }
        }

        // Atribuição: grupo configurado ou os mesmos grupos técnicos do chamado de origem
        if ($config['groups_id_revogacao'] > 0) {
            $actors['assign'][] = ['itemtype' => Group::class, 'items_id' => $config['groups_id_revogacao']];
        } elseif ($origem !== null) {
            foreach ($origem->getGroups(CommonITILActor::ASSIGN) as $group) {
                $actors['assign'][] = ['itemtype' => Group::class, 'items_id' => (int) $group['groups_id']];
            }
        }

        $variaveis = self::getVariaveis($row, $origem);
        $titulo    = preg_replace('/\s+/', ' ', self::aplicarModelo($config['modelo_titulo'], $variaveis));
        $descricao = self::aplicarModelo($config['modelo_descricao'], $variaveis);

        $input = [
            'name'              => Toolbox::substr($titulo, 0, 250),
            'content'           => self::textoParaHtml($descricao),
            'entities_id'       => $origem !== null ? (int) $origem->fields['entities_id'] : (int) $row['entities_id'],
            'type'              => Ticket::DEMAND_TYPE,
            'itilcategories_id' => $config['itilcategories_id_revogacao'],
            '_actors'           => $actors,
        ];
        if ($origem !== null) {
            $input += [
                'requesttypes_id' => (int) $origem->fields['requesttypes_id'],
                'urgency'         => (int) $origem->fields['urgency'],
                'impact'          => (int) $origem->fields['impact'],
                'priority'        => (int) $origem->fields['priority'],
            ];
        }

        // Guarda as mensagens de erro que o GLPI registrar durante a criação (campos obrigatórios,
        // regras de negócio, plugins...) para explicar a falha no agendamento e no chamado de origem
        $marca = self::marcarMensagensDeErro();

        $ticket  = new Ticket();
        $novo_id = (int) $ticket->add($input);
        if ($novo_id <= 0) {
            $motivo = self::lerMensagensDeErro($marca);
            if ($motivo === '') {
                $motivo = __('The GLPI refused to create the ticket.', 'timeaccess');
            }
            return 0;
        }

        // Relaciona o novo chamado ao chamado de origem
        if ($origem !== null) {
            (new Ticket_Ticket())->add([
                'tickets_id_1' => $novo_id,
                'tickets_id_2' => (int) $origem->getID(),
                'link'         => CommonITILObject_CommonITILObject::LINK_TO,
            ]);
        }

        return $novo_id;
    }
}
