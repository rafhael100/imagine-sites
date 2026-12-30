# AGENTS.md — Imagine Sites Engine

Escopo: motor independente para Onepages e Landing Pages, produzidos e gerenciados pela Imagine. Cliente continua no Portal, sem editor self-service.

## Privacidade em todo site entregue pela Imagine

Inclua a estrutura de privacidade desde o modelo inicial de cada site completo, One Page, Landing Page ou loja virtual. Aplique o [padrão de privacidade e checklist de entrega](docs/SITES-LGPD-01-ENTREGA.md) em todas as páginas e em cada versão candidata à entrega. A regra vale também para novos formatos.

Adapte a política e o painel de cookies ao cliente e às integrações reais. Mantenha opcionais desligados até a escolha, preserve as funções essenciais e permita recusar, configurar e revogar pelo rodapé. Se houver apenas recursos necessários, explique isso sem pedir uma permissão fictícia.

Antes de recomendar a entrega, confira a rede e o armazenamento, teste em computador e celular e registre o resultado na revisão da versão. Se faltar evidência ou algum item aplicável falhar, mantenha a revisão pendente e indique a correção. O Portal mantém a responsabilidade pelo aceite e pela entrega oficial.

## Gates obrigatórios
1. Trabalhar em branch isolada com PR draft. Sem merges/deploys automáticos, gastos, VPS, Cloudflare/DNS, APIs reais, segredos ou dados de clientes sem gate específico.
2. Preservar legado Node/SQLite do Portal; extrair regras/casos de teste sem copiar SQL ou acoplar runtime legado.
3. Cada produto mantém banco próprio. APIs versionadas e autenticadas com autorização por recurso; tenant informado por usuário/IA nunca constitui autorização.
4. Portal possui contrato, aceite expresso do cliente e evento oficial ENTREGUE; Sites possui release e publicação técnica; CRM possui confirmação de lead.
5. Os booleanos do domínio sintético não verificam assinaturas, identidade, RLS ou revogação: não podem ser usados como autorização real.
6. AI Agents não autoaprovam publicação. AGI-11-RB01 rollback automático permanece DESABILITADO. Ações críticas seguem alçadas específicas.
7. Captação requer vínculo validado nas duas APIs, storage independente por rota, T0 durável, prazo inicial 72h e total 432h sem reset; não reenviar após vencimento.
8. Nunca enviar PII, briefing privado, tokens, segredos e artefatos confidenciais ao GitHub público ou a logs.
9. Testes negativos: cross-tenant, revogação, release diferente da aprovada, replay, provider 202 sem release observada, restore com dados expirados.
10. P0-DOC01..14, RF-PEND-01, RF-PEND-04 permanecem abertos até evidência própria.

Código PHP 8.3+ em src/Domain é **somente laboratório**. Laravel/PostgreSQL entram em fase posterior controlada; usar php tests/run.php. Registrar SHAs/evidência e pendências no STATUS-ATUAL.md.
