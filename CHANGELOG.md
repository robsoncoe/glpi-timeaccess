# Changelog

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
