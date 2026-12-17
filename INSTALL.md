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
2. a categoria do chamado de revogação (sugestão: crie uma categoria própria, como "Revogação de acesso", para separar os indicadores);
3. o grupo técnico que recebe as revogações;
4. quando gerar (padrão: 1 dia após a data fim), o horário e os dias úteis/calendário;
5. o texto padrão do título e da descrição.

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

## Atualização

Substitua os arquivos de `plugins/timeaccess`, rode `php bin/console cache:clear` e, se o GLPI pedir, clique em **Atualizar** na lista de plugins.

## Desinstalação

**Configurar > Plugins > Desinstalar** remove a tabela de agendamentos, a configuração, a ação automática e o histórico do plugin. Os chamados de revogação já gerados continuam no GLPI.
