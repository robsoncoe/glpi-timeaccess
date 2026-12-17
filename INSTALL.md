# Instalação — plugin TimeAccess

## Requisitos

- GLPI 11.0.x
- PHP 8.2+
- Ações automáticas do GLPI funcionando (de preferência pelo cron do sistema, veja o passo 4)

## Se você instalou a versão anterior ("designacoes")

O TimeAccess substitui o plugin **designacoes** e usa uma tabela nova. Antes de instalar:

1. **Configurar > Plugins > Designações > Desinstalar** (os agendamentos de teste registrados nele são apagados);
2. remova a pasta `plugins/designacoes`.

## 1. Copiar o plugin

```bash
cp -r timeaccess /var/www/glpi/plugins/
chown -R www-data:www-data /var/www/glpi/plugins/timeaccess
```

> O nome da pasta precisa ser exatamente `timeaccess`.

### Ambiente Docker (docker-compose do repositório)

```yaml
services:
  glpi:
    volumes:
      - ./timeaccess:/var/www/glpi/plugins/timeaccess
```

## 2. Instalar e ativar

Pela interface: **Configurar > Plugins**, depois **Instalar** e **Ativar** no plugin "TimeAccess".

Ou pelo console:

```bash
php bin/console plugin:install timeaccess -u glpi
php bin/console plugin:activate timeaccess
php bin/console cache:clear
```

A instalação:

- cria a tabela `glpi_plugin_timeaccess_agendamentos`;
- registra a ação automática `gerarRevogacoes` (a cada hora, das 08h às 12h);
- define as colunas padrão da lista Assistência > Agendamento de acessos;
- tenta localizar automaticamente a categoria cujo nome contém `N2S-047`;
- grava o texto padrão do chamado de revogação.

## 3. Configurar

Em **Configurar > Plugins > TimeAccess**, confira:

1. em quais categorias a aba aparece (ou em todas);
2. quais perfis podem ver os agendamentos (ex.: N1, N2, N3). Vazio = todos os perfis da interface padrão. Solicitantes (interface simplificada) nunca veem a aba nem a lista;
3. a categoria do chamado de revogação (sugestão: crie uma categoria própria, como "Revogação de acesso", para separar os indicadores);
4. o grupo técnico que recebe as revogações;
5. quando gerar (padrão: 1 dia após a data fim), o horário e os dias úteis/calendário;
6. o texto padrão do título e da descrição.

## 4. Conferir a ação automática

Em **Configurar > Ações automáticas**, procure `gerarRevogacoes`:

- **Frequência:** 1 hora
- **Intervalo de execução:** 08:00–12:00 (alterado pela tela de configuração do plugin)
- **Modo de execução:** CLI (recomendado)

No modo CLI, o cron do servidor precisa chamar o GLPI a cada minuto:

```cron
* * * * * www-data /usr/bin/php /var/www/glpi/front/cron.php
```

Para testar na hora, ignorando o horário configurado:

```bash
php front/cron.php --force gerarRevogacoes
```

O resultado aparece na aba **Logs** da ação automática e em `files/_log/cron.log`.

### Alterar, prorrogar ou excluir um agendamento

Abra o agendamento (ícone de lápis na aba do chamado ou em Assistência > Agendamento de acessos), faça a alteração e preencha:

- **Motivo da alteração ou exclusão**: obrigatório ao alterar o login, as datas, o grupo do SharePoint ou a caixa compartilhada, e ao excluir o agendamento (botão Excluir permanentemente). Alterar só o comentário não pede motivo;
- **Chamado da solicitação** (opcional): o número do chamado que pediu a alteração, por exemplo uma prorrogação. Ele é relacionado ao chamado de origem.

Um acompanhamento privado é adicionado ao chamado de origem com quem alterou, o valor antigo e o novo de cada campo e o motivo, sem reabrir o chamado. Na exclusão, o acompanhamento registra o que seria revogado e avisa que o chamado de revogação não será gerado.

### Quando a revogação falha

Se a ação automática não conseguir abrir o chamado de revogação (por exemplo: campo obrigatório no modelo de chamado, regra de negócio ou categoria inválida):

- o agendamento passa para **Falha na revogação**, com o número de tentativas e o motivo;
- o atalho **Falha na revogação** fica em vermelho em Assistência > Agendamento de acessos;
- na primeira falha, um **acompanhamento privado** é adicionado ao chamado de origem (sem reabri-lo);
- a ação automática continua tentando a cada execução; quando conseguir, o agendamento passa para "Concluído".

Detalhes técnicos ficam em `files/_log/timeaccess.log`.

## Atualização

Substitua os arquivos de `plugins/timeaccess`, rode `php bin/console cache:clear` e, se o GLPI pedir, clique em **Atualizar** na lista de plugins.

**1.0.0 → 1.1.0:** a atualização adiciona duas colunas à tabela (`tentativas` e `ultimo_erro`) e não apaga dados. Até clicar em **Atualizar** (ou rodar `php bin/console plugin:install timeaccess -u glpi --force` e `plugin:activate timeaccess`), o plugin fica desativado. Faça backup do banco antes, como em qualquer atualização.

## Desinstalação

> ⚠️ **A desinstalação apaga o histórico de acessos.** É esse histórico que mostra quem teve acesso a quê e até quando (útil em auditorias). **Exporte os dados antes.**

**Configurar > Plugins > Desinstalar** remove, sem possibilidade de recuperação:

- a tabela `glpi_plugin_timeaccess_agendamentos` (todos os agendamentos: login, grupo do SharePoint, caixa compartilhada, datas, comentário, quem registrou);
- o histórico de alterações dos agendamentos (`glpi_logs`);
- a configuração do plugin e a ação automática `gerarRevogacoes`.

Os chamados de liberação e os chamados de revogação já gerados **continuam no GLPI**, mas perdem o vínculo com o agendamento.

> **Desativar** o plugin (em vez de desinstalar) não apaga nada: a aba e a ação automática param de funcionar, mas os dados ficam preservados.

### Exportar os dados antes de desinstalar

**Opção 1: pela interface.** Em **Assistência > Agendamento de acessos**, filtre por **Todos** e exporte a lista (ícone de exportação: CSV, PDF ou planilha). A lista mostra apenas o que o seu perfil pode ver, então faça isso com um perfil que veja todos os chamados.

**Opção 2: backup das tabelas (recomendado).** No servidor do banco:

```bash
# Agendamentos
mysqldump -u <usuario> -p <banco_glpi> glpi_plugin_timeaccess_agendamentos > timeaccess_agendamentos_$(date +%F).sql

# Histórico de alterações dos agendamentos
mysqldump -u <usuario> -p <banco_glpi> glpi_logs \
  --where="itemtype='GlpiPlugin\\\\Timeaccess\\\\Agendamento'" > timeaccess_historico_$(date +%F).sql
```

Guarde os arquivos de acordo com a política de retenção da empresa.

## Testes (somente ambiente de testes)

Os testes **criam categorias, grupos, usuários, chamados e agendamentos e alteram a configuração do plugin**. Nunca rode em produção: faça um backup do banco antes e restaure depois. Eles só funcionam pela linha de comando e exigem a confirmação `--ambiente-de-teste`.

| Teste | O que verifica |
|---|---|
| `test_integracao.php` | Funcionamento geral: configuração, aba, validações, geração das revogações, deslocamentos, calendário, telas e expurgo |
| `test_seguranca.php` | Ataques conhecidos: campos de controle forjados (formulário e chamada direta/API), lixeira/expurgo, lista vazando chamados de outras filas, solicitante, perfis permitidos e limites dos campos |
| `test_falha.php` | Status "Falha na revogação": tentativas, motivo (também no modo cron), acompanhamento sem reabrir o chamado e conclusão quando o problema é resolvido |
| `test_datas.php` | Motivo obrigatório ao alterar ou excluir o agendamento, acompanhamento com o autor, chamado da solicitação e bloqueio na ação em massa |

```bash
# Integração (faz login com usuário e senha)
php plugins/timeaccess/tests/test_integracao.php --ambiente-de-teste /var/www/glpi <usuario> <senha>

# Segurança, falha e datas (usam os usuários de exemplo do GLPI: glpi, tech, normal e post-only)
php plugins/timeaccess/tests/test_seguranca.php --ambiente-de-teste /var/www/glpi
php plugins/timeaccess/tests/test_falha.php --ambiente-de-teste /var/www/glpi
php plugins/timeaccess/tests/test_datas.php --ambiente-de-teste /var/www/glpi
```

Cada teste termina com código de saída 0 quando tudo passa. Os testes de segurança, falha e datas abrem a sessão dos usuários de exemplo pelo nome, sem senha (`tests/bootstrap.php`); isso só funciona pela linha de comando.

O teste de integração supõe uma base sem agendamentos e com o horário padrão da ação automática (08h–12h). Em uma base com dados, algumas verificações de contagem podem falhar sem indicar defeito.

A pasta `tests/` não é acessível pelo navegador (o GLPI 11 só serve scripts de `front/`, `ajax/` e `report/`) e não vai no pacote gerado pelo GitHub (`export-ignore`).
