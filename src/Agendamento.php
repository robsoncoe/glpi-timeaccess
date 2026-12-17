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
use Group;
use Html;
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

    /** Flag interna usada pela ação automática para alterar campos protegidos. */
    private const INTERNAL_FLAG = '_timeaccess_internal';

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

    public static function canView(): bool
    {
        return Ticket::canView();
    }

    public static function canCreate(): bool
    {
        return Session::haveRight('ticket', UPDATE);
    }

    public static function canUpdate(): bool
    {
        return Session::haveRight('ticket', UPDATE);
    }

    public static function canPurge(): bool
    {
        return Session::haveRight('ticket', UPDATE);
    }

    public static function canDelete(): bool
    {
        // Sem lixeira: o agendamento é removido (expurgado) diretamente
        return false;
    }

    public function canUpdateItem(): bool
    {
        // Depois que o chamado de revogação é gerado, o agendamento fica somente leitura
        return $this->isAguardando() && parent::canUpdateItem();
    }

    public function canPurgeItem(): bool
    {
        return $this->isAguardando() && parent::canPurgeItem();
    }

    public function isAguardando(): bool
    {
        return (int) ($this->fields['status'] ?? self::STATUS_AGUARDANDO) === self::STATUS_AGUARDANDO;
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
        ];

        $tab[] = [
            'id'       => (string) self::SO_DATA_FIM,
            'table'    => self::getTable(),
            'field'    => 'end_date',
            'name'     => __('End date'),
            'datatype' => 'date',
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

        return [
            [
                'label' => __('Waiting for end date', 'timeaccess'),
                'url'   => $url(self::STATUS_AGUARDANDO),
                'icon'  => 'ti ti-hourglass',
                'count' => countElementsInTable(self::getTable(), ['status' => self::STATUS_AGUARDANDO] + getEntitiesRestrictCriteria(self::getTable())),
            ],
            [
                'label' => __('Completed', 'timeaccess'),
                'url'   => $url(self::STATUS_CONCLUIDO),
                'icon'  => 'ti ti-circle-check',
                'count' => countElementsInTable(self::getTable(), ['status' => self::STATUS_CONCLUIDO] + getEntitiesRestrictCriteria(self::getTable())),
            ],
            [
                'label' => __('All'),
                'url'   => $url(null),
                'icon'  => 'ti ti-list',
                'count' => countElementsInTable(self::getTable(), getEntitiesRestrictCriteria(self::getTable())),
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
                'status_label'         => self::getStatusName((int) $data['status']),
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
            'quando'      => Config::getDescricaoDeslocamento(Config::get()['deslocamento_dias']),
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
            'ticket_url'  => Ticket::getFormURL() . '?id=',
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
        // Campos controlados pelo plugin
        if (!isset($input[self::INTERNAL_FLAG])) {
            unset($input['status'], $input['tickets_id_revogacao'], $input['date_revogacao']);
        }
        unset($input[self::INTERNAL_FLAG]);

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
        $internal = isset($input[self::INTERNAL_FLAG]);
        unset($input[self::INTERNAL_FLAG]);

        if ($internal) {
            // Atualização feita pela ação automática: não revalida os dados
            return parent::prepareInputForUpdate($input);
        }

        // O chamado de origem e os campos de controle não podem ser alterados pelo formulário
        unset(
            $input['tickets_id'],
            $input['entities_id'],
            $input['status'],
            $input['tickets_id_revogacao'],
            $input['date_revogacao'],
            $input['users_id'],
            $input['users_id_usuario']
        );

        if (!$this->isAguardando()) {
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

        return parent::prepareInputForUpdate($input);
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

        $table = self::getTable();
        $iterator = $DB->request([
            'SELECT'     => ["$table.*"],
            'FROM'       => $table,
            'INNER JOIN' => [
                Ticket::getTable() => [
                    'ON' => [
                        Ticket::getTable() => 'id',
                        $table             => 'tickets_id',
                    ],
                ],
            ],
            'WHERE'      => [
                "$table.status"                    => self::STATUS_AGUARDANDO,
                "$table.end_date"                  => ['<=', $limite],
                Ticket::getTable() . '.is_deleted' => 0,
            ],
            'ORDER'      => ["$table.end_date ASC", "$table.id ASC"],
        ]);

        $resultado = ['criados' => 0, 'erros' => 0, 'mensagens' => []];

        foreach ($iterator as $row) {
            $origem_id = (int) $row['tickets_id'];
            try {
                $novo_id = self::criarChamadoRevogacao($row, $config);
            } catch (Throwable $e) {
                Toolbox::logInFile('timeaccess', sprintf("Erro ao gerar revogação do agendamento %d: %s\n", $row['id'], $e->getMessage()));
                $novo_id = 0;
            }

            if ($novo_id <= 0) {
                $resultado['erros']++;
                $resultado['mensagens'][] = sprintf(
                    __('Failed to create the revocation ticket for ticket %d', 'timeaccess'),
                    $origem_id
                );
                continue;
            }

            (new self())->update([
                'id'                   => $row['id'],
                'status'               => self::STATUS_CONCLUIDO,
                'tickets_id_revogacao' => $novo_id,
                'date_revogacao'       => Session::getCurrentTime(),
                self::INTERNAL_FLAG    => true,
            ]);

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
     * Valores das variáveis dos modelos de título e descrição.
     *
     * @param array<string, mixed> $row
     *
     * @return array<string, string>
     */
    public static function getVariaveis(array $row, Ticket $origem): array
    {
        $usuario = (int) ($row['users_id_usuario'] ?? 0) > 0 ? getUserName((int) $row['users_id_usuario']) : '';

        return [
            '{login}'               => (string) $row['login_usuario'],
            '{usuario}'             => $usuario,
            '{grupo_sharepoint}'    => (string) $row['grupo_sharepoint'],
            '{caixa_compartilhada}' => (string) $row['caixa_compartilhada'],
            '{data_inicio}'         => (string) Html::convDate($row['begin_date']),
            '{data_fim}'            => (string) Html::convDate($row['end_date']),
            '{chamado_origem}'      => (string) $origem->getID(),
            '{titulo_origem}'       => (string) $origem->fields['name'],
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
     *
     * @param array<string, mixed> $row
     * @param array<string, mixed> $config
     *
     * @return int ID do chamado criado (0 em caso de falha)
     */
    private static function criarChamadoRevogacao(array $row, array $config): int
    {
        $origem = new Ticket();
        if (!$origem->getFromDB((int) $row['tickets_id'])) {
            return 0;
        }

        // Requerentes: os mesmos do chamado de origem
        $actors = ['requester' => [], 'observer' => [], 'assign' => []];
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

        // Atribuição: grupo configurado ou os mesmos grupos técnicos do chamado de origem
        if ($config['groups_id_revogacao'] > 0) {
            $actors['assign'][] = ['itemtype' => Group::class, 'items_id' => $config['groups_id_revogacao']];
        } else {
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
            'entities_id'       => (int) $origem->fields['entities_id'],
            'type'              => Ticket::DEMAND_TYPE,
            'itilcategories_id' => $config['itilcategories_id_revogacao'],
            'requesttypes_id'   => (int) $origem->fields['requesttypes_id'],
            'urgency'           => (int) $origem->fields['urgency'],
            'impact'            => (int) $origem->fields['impact'],
            'priority'          => (int) $origem->fields['priority'],
            '_actors'           => $actors,
        ];

        $ticket  = new Ticket();
        $novo_id = (int) $ticket->add($input);
        if ($novo_id <= 0) {
            return 0;
        }

        // Relaciona o novo chamado ao chamado de origem
        (new Ticket_Ticket())->add([
            'tickets_id_1' => $novo_id,
            'tickets_id_2' => (int) $origem->getID(),
            'link'         => CommonITILObject_CommonITILObject::LINK_TO,
        ]);

        return $novo_id;
    }
}
