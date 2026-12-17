# Changelog

## 1.1.1

Segundo pente-fino de segurança. Não altera o banco de dados, mas o GLPI pede para atualizar o plugin (Configurar > Plugins > Atualizar).

- A lista Assistência > Agendamento de acessos (e os contadores) não abre para perfis fora da lista de perfis permitidos.
- Os campos de controle (status, tentativas, último erro, autor, datas de registro) não podem mais ser informados por nenhum caminho, inclusive pela API REST; antes só o formulário era protegido.
- Alterar o login, o grupo do SharePoint ou a caixa compartilhada também exige motivo (antes só as datas), registrado no chamado de origem com o valor antigo e o novo.
- Excluir um agendamento pendente exige motivo e fica registrado no chamado de origem, porque a revogação deixa de ser gerada.
- Motivo e número do chamado da solicitação em formato inválido são recusados.
- Testes: casos novos em `test_seguranca.php` e `test_datas.php`.

## 1.1.0

Revisão de segurança e integridade dos dados. **Requer atualização do banco** (Configurar > Plugins > Atualizar).

Segurança

- Os campos de controle do agendamento (status, chamado de revogação, autor) não podem mais ser alterados pelo formulário. Antes, um campo extra na requisição permitia marcar um agendamento como "Concluído" sem gerar a revogação.
- O formulário só aceita os campos editáveis (lista fechada).
- A lista Assistência > Agendamento de acessos e os contadores mostram só os agendamentos dos chamados que o usuário pode ver (filas, observador, requerente etc.), pelas regras de visibilidade de chamados do GLPI.
- Novo campo na configuração: perfis que podem ver os agendamentos. A interface simplificada (solicitantes) nunca vê a aba, a lista ou o menu.
- Limite de tamanho nos campos (login: 100 caracteres, sem espaços; grupo e caixa: 255; comentário: 5.000), com mensagem clara em vez de erro de banco.
- Os scripts de teste só rodam pela linha de comando, com a confirmação `--ambiente-de-teste`, e não vão no pacote gerado.

Testes

- Novos: `test_seguranca.php`, `test_falha.php` e `test_datas.php` (ver INSTALL.md).

Integridade

- Chamado de origem na lixeira não impede mais a revogação.
- Antes de expurgar um chamado com agendamento pendente, o chamado de revogação é gerado na hora. Se não for possível, o expurgo é cancelado.
- Os agendamentos são mantidos após o expurgo do chamado de origem (trilha de auditoria).
- Alterar a data início ou fim de um agendamento exige um **motivo**. A alteração fica registrada em um acompanhamento privado no chamado de origem (quem alterou, de quanto para quanto e por quê). Opcionalmente, o técnico informa o **chamado da solicitação** (ex.: pedido de prorrogação), que é relacionado ao chamado de origem. As datas não podem mais ser alteradas por ação em massa.
- Novo status **Falha na revogação**: quando a ação automática não consegue gerar o chamado de revogação, o agendamento fica marcado (com número de tentativas e motivo), aparece no filtro rápido em vermelho, e um acompanhamento privado é adicionado ao chamado de origem na primeira falha. A ação automática continua tentando.

Documentação

- INSTALL.md: aviso sobre a perda do histórico na desinstalação, como exportar os dados antes e como rodar os testes.

## 1.0.0

Primeira versão do **TimeAccess**, que substitui o plugin "designacoes" e amplia o uso para qualquer acesso temporário (não só designações).

- Plugin renomeado para `timeaccess`; aba e menu "Agendamento de acessos".
- "Login de rede do membro" passa a ser "Login de rede do usuário".
- Aba exibida em várias categorias selecionadas ou em todas as categorias.
- Proteção da categoria: o chamado com agendamento só não pode ir para uma categoria sem a aba.
- Chamado de revogação com título e descrição a partir de um texto padrão configurável, com variáveis.
- Um chamado de revogação por agendamento.
- Momento da geração configurável: de 30 dias antes a 30 dias depois da data fim (padrão: 1 dia após).
- Ação automática a cada hora, dentro de uma janela de horário (padrão 08h–12h), apenas em dias úteis ou conforme um calendário do GLPI (pula feriados).
- Assistência > Agendamento de acessos: atalhos "Aguardando data fim", "Concluídos" e "Todos", e coluna com o status do chamado de revogação.
- Testes de integração em `tests/test_integracao.php`.
