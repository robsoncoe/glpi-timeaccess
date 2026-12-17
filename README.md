# TimeAccess — Agendamento de acessos para GLPI 11

Plugin que registra no próprio chamado os **acessos liberados por tempo determinado** (designações de membros, substituições, acessos temporários a caixas compartilhadas e ao SharePoint) e **abre automaticamente o chamado de revogação** depois da data fim, relacionado ao chamado original.

Com isso o chamado de liberação pode ser **solucionado logo após a liberação**, em vez de ficar pendente por meses. A liberação e a revogação passam a ser **dois chamados separados**, o que reflete melhor o trabalho feito nos indicadores.

![Aba Agendamento de acessos](docs/aba-agendamento.png)

## Funcionalidades

- **Aba "Agendamento de acessos" no chamado**, exibida:
  - somente nas categorias selecionadas (uma ou várias, com opção de incluir subcategorias), ou
  - em todas as categorias.
- **Campos do agendamento:** login de rede do usuário, data início, data fim, grupo do SharePoint (Active Directory), caixa compartilhada (Admin Center) e comentários. Um chamado pode ter vários agendamentos.
- **Proteção da categoria:** um chamado com agendamento registrado não pode ir para uma categoria que não exibe a aba. A troca entre categorias que exibem a aba continua livre.
- **Solução livre:** o chamado pode ser solucionado sem agendamento (quando nenhum acesso foi liberado).
- **Chamado de revogação automático**, um por agendamento:
  - gerado X dias antes da data fim, na data fim ou X dias depois (padrão: **1 dia após a data fim**);
  - gerado somente **dentro do horário configurado** (padrão: 08h às 12h) e em **dias úteis** (de segunda a sexta ou conforme um calendário do GLPI, que também pula feriados);
  - **título e descrição a partir de um texto padrão** configurável, com variáveis;
  - relacionado ao chamado de origem, mesmo que este já esteja fechado;
  - copia os requerentes do chamado de origem;
  - atribuído ao grupo técnico configurado ou aos mesmos grupos do chamado de origem.
- **Prorrogação:** enquanto a revogação não foi gerada, o agendamento pode ser editado (por exemplo, para mudar a data fim), mesmo com o chamado de origem fechado.
- **Assistência > Agendamento de acessos**, para consulta da gestão:
  - atalhos **Aguardando data fim**, **Concluídos** e **Todos**, com contadores;
  - busca padrão do GLPI, com filtros, ordenação e exportação para CSV/PDF;
  - coluna com o **status do chamado de revogação**, para saber se a revogação já foi feita.
- Todas as alterações ficam registradas no histórico do chamado.

![Lista para a gestão](docs/lista-agendamentos.png)

## Texto padrão do chamado de revogação

Configurado em **Configurar > Plugins > TimeAccess**. Variáveis disponíveis:

| Variável | Conteúdo |
|---|---|
| `{login}` | Login de rede do usuário |
| `{usuario}` | Nome do usuário no GLPI (quando o login existe no GLPI) |
| `{grupo_sharepoint}` | Grupo do SharePoint |
| `{caixa_compartilhada}` | Caixa compartilhada |
| `{data_inicio}` / `{data_fim}` | Período do acesso |
| `{chamado_origem}` | Número do chamado de origem |
| `{titulo_origem}` | Título do chamado de origem |
| `{comentario}` | Comentário do agendamento |

**Uma linha cujas variáveis estejam todas vazias é removida.** Por exemplo, `Caixa compartilhada: {caixa_compartilhada}` não aparece quando o agendamento não tem caixa compartilhada.

Texto padrão:

```
Título: Revogação de acesso - {login} - chamado {chamado_origem}

Revogação de acesso agendada no chamado {chamado_origem}.

Login de rede do usuário: {login}
Grupo do SharePoint: {grupo_sharepoint}
Caixa compartilhada: {caixa_compartilhada}
Período do acesso: {data_inicio} a {data_fim}
Observação: {comentario}

Revogar os acessos acima no Active Directory (SharePoint) e no Admin Center
(caixa compartilhada) e solucionar este chamado.
```

## Quando o chamado de revogação é gerado

1. **Dia:** data fim + o deslocamento configurado (padrão: o dia seguinte à data fim).
2. **Horário:** a ação automática `gerarRevogacoes` roda **a cada hora, somente dentro da janela configurada** (padrão 08h–12h). O chamado nasce no início do expediente, e não à meia-noite. Se a execução das 08h falhar, a das 09h recupera.
3. **Dias úteis:** fora dos dias úteis nada é gerado. O que venceu no fim de semana ou no feriado é gerado no próximo dia útil, às 08h.

Se as SLAs/OLAs do GLPI usam um calendário de expediente, a contagem dos prazos também só corre no horário útil.

## Configuração

| Opção | Descrição |
|---|---|
| Exibir a aba | Somente nas categorias selecionadas / Em todas as categorias |
| Categorias que exibem a aba | Seleção múltipla (detecta automaticamente a categoria `N2S-047` na instalação) |
| Exibir a aba também nas subcategorias | Padrão: Sim |
| Categoria do chamado de revogação | Opcional |
| Grupo técnico atribuído ao chamado de revogação | Vazio = copia os grupos do chamado de origem |
| Gerar o chamado de revogação | De 30 dias antes a 30 dias depois da data fim (padrão: 1 dia após) |
| A partir de / Até | Janela de horário da ação automática (padrão 08:00–12:00) |
| Calendário | Opcional: gera só nos dias úteis do calendário (feriados são pulados) |
| Sem calendário, gerar somente de segunda a sexta | Padrão: Sim |
| Título / Descrição | Texto padrão do chamado de revogação (botão "Restaurar textos padrão") |

![Configuração](docs/configuracao.png)

## Permissões

Usa os direitos de **Chamados** do perfil:

- **ver** agendamentos e a lista: quem pode ver chamados;
- **registrar, editar e excluir** agendamentos: quem tem o direito **Atualizar** em chamados.

## Estrutura

```
timeaccess/
├── setup.php                  # registro do plugin e dos hooks
├── hook.php                   # instalação / desinstalação
├── src/
│   ├── Agendamento.php        # agendamento, aba do chamado, validações, busca e ação automática
│   ├── Config.php             # configuração, categorias, horário, dias úteis e texto padrão
│   └── TicketHooks.php        # proteção da categoria e limpeza no expurgo
├── front/
│   ├── agendamento.php        # Assistência > Agendamento de acessos
│   ├── agendamento.form.php   # adicionar / editar / excluir
│   └── config.form.php        # configuração
├── templates/                 # Twig
├── locales/                   # pt_BR (.po / .mo)
├── tests/test_integracao.php  # testes de integração (somente ambiente de testes)
└── docs/                      # capturas de tela
```

Tabela criada: `glpi_plugin_timeaccess_agendamentos`.

## Testes

```bash
php plugins/timeaccess/tests/test_integracao.php /var/www/glpi glpi glpi
```

São 57 verificações: categorias, aba, validações, troca de categoria, geração, texto padrão, deslocamento, dias úteis/calendário, horário, filtros e expurgo.

> **Somente em ambiente de testes:** o script cria categorias, grupos, usuários e chamados e redefine a configuração do plugin.

## Compatibilidade

- GLPI 11.0.x (testado no 11.0.8 com MariaDB 10.11)
- PHP 8.2 ou superior

## Licença

GPLv2+. Veja [LICENSE](LICENSE).
