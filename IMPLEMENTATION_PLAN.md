# Kopere Helpdesk — plano de implementação (15 etapas)

Data da auditoria: 2026-12-11. Branch: `master`. Base auditada: `48b9b015f7826f2ab4071bef19ea25ed9b6da51c`. Release 3.0.6, versão 2026120200, Moodle mínimo 4.5. Escopo desta entrega: somente documentação da etapa 01; nenhuma alteração funcional, versão, workflow, tag, release ou PR.

## Escopo e restrições

Evoluir o plugin existente sem perder chamados, respostas, anexos, identificadores, configurações, categorias, permissões ou integrações. Excluídos do roadmap: SLA, dashboard operacional independente, novos campos personalizados, recebimento de e-mails, base de conhecimento, webhooks e API REST. Preservar campos de perfil, notificações de saída, lembretes, encerramento automático, AJAX nativo existente e MCP. Relatórios exclusivamente pelo Kopere BI; não criar novas dependências obrigatórias. Dashboard e BI já são dependências obrigatórias de version.php; AI Bridge e MCP são opcionais.

Seguir [diretrizes do validador](https://github.com/EduardoKrausME/moodle-plugin-validate/blob/master/.chatgpt/INSTRUCTIONS.md): master, Mustache via OUTPUT, AMD com JS nativo, classes focadas, sem locallib ou renderer, inglês em código e comentários, traduções en/pt_br, aspas conforme tipo de arquivo, sem promoção de propriedades no construtor, @covers significativo, compatibilidade Moodle 4.5/5.x, sem alterações de workflows e sem alteração de version.php sem autorização explícita. Migrações futuras exigem autorização para incremento de version e savepoint correspondente; release permanece inalterada. Revisar diff, preservar commits concorrentes com atualização fast-forward condicionada ao HEAD.

## 01 — Auditoria técnica e preparação

### Inventário e evidências

Árvore recursiva da base listada sem truncamento; leitura estática dirigida a modelos, controladores, endpoints, esquema, upgrade, permissões, campos do perfil, notificações, tarefas, integrações, privacidade e CI. Não é execução integral de todos os caminhos nem revisão linha a linha de cada asset, idioma ou teste.

| Área | Evidência no repositório | Situação e decisão |
|---|---|---|
| Banco | db/install.xml, db/upgrade.php | Quatro tabelas; preservar IDs e dados; nenhuma migração nesta etapa. |
| Categorias | categories.php, classes/model/category.php, classes/form/category_controller.php, classes/model/category_users.php | CRUD, vínculo único categoria/usuário, seletores de membros; reutilizar. Não existem departamentos ou equipes independentes. |
| Autorizações | db/access.php, classes/access.php, classes/capabilities_provider.php | view, viewall, ticketmanage, categorymanage, categorydelete; viewall somente leitura quando não há ticketmanage. ticketmanage concede acesso geral no contexto autorizado, não isolamento por categoria. |
| Chamados | classes/model/ticket.php, classes/form/ticket_controller.php, ticket.php | Criação própria e por atendente em nome de usuário; curso opcional; estados open/progress/resolved/closed e prioridades low/medium/high/urgent; idkey único; timestamps de resposta/resolução/fechamento/lembrete. |
| Conversas | classes/model/response.php, classes/form/response_controller.php | Respostas, registros de status/info e anexos; não há visibilidade privada de notas internas identificada. |
| Listagem | index.php, classes/util/filter.php, templates/index.mustache, amd/src/index.js | Busca em assunto/descrição, filtros de curso, usuário, categoria, estado, prioridade e perfil; ordenação por prioridade/estado; carregamento e filtragem em memória sem paginação de servidor identificada. |
| Campos personalizados | classes/local/profile_fields.php, classes/form/ticket_form.php, templates/profile-fields-form.mustache, tests/profile_fields_test.php | Seleção de campos existentes de perfil, leitura dos valores atuais com controles de visibilidade, colunas e filtros de seleção. Não armazenar cópias por chamado nem criar novo sistema de campos. |
| Anexos | lib.php (pluginfile), classes/util/files.php, controladores de ticket e resposta | File API, acesso ao chamado na entrega; revalidar visibilidade de mensagens e contexto quando houver notas privadas. |
| Exportação | export.php | Exportação de chamados e respostas, exige ticketmanage; futuramente filtrar pelo escopo e omitir notas internas por padrão. |
| Notificações | classes/mail/ticket_mail.php, classes/mail/send_message.php | Notifica responsáveis da categoria e solicitante em abertura/resposta; usa infraestrutura Kopere Dashboard e message_send. Preservar entrega de saída. |
| Tarefas | db/tasks.php, classes/task/response_tickets.php, classes/task/close_tickets.php | Lembrete de chamados abertos/em atendimento sem resposta após três dias, uma vez; fechamento após 48h em resolvido. Preservar sem introduzir SLA. |
| Kopere Dashboard | classes/output/page.php, classes/navigation.php, classes/menu.php, lib.php, tests/dashboard_integration_test.php | Navegação integrada e suporte à página convencional; dependência obrigatória atual. |
| Kopere BI | classes/util/reports.php, db/install.php, db/files/page-*.json, report.php | Cinco grupos de relatórios: chamados, categorias, status/prioridade, usuários e atividade de atendimento. Ampliar os relatórios existentes, sem painel separado. |
| AI Bridge | classes/local/ai_bridge.php, classes/external/ai.php, templates/response-form-ia.mustache | Sugestão de resposta via purpose helpdesk-ticket-response, detecção de versão/classe, revisão humana. |
| MCP | classes/mcp/provider.php, read_tool.php, write_tool.php, docs/mcp.md | Quatro ferramentas de leitura (list_tickets, get_ticket, list_categories, ticket_stats) e três de escrita (create_ticket, reply_ticket, update_ticket); preview/execução e verificação de identidade. Reutilizar em vez de criar API REST. |
| AJAX | db/services.php, classes/external/ticket.php, classes/external/ai.php | Dois serviços AJAX existentes, atualização de coluna e sugestão de IA; preservar contratos. |
| Privacidade | classes/privacy/provider.php | Provedor existe, mas possui problemas concretos descritos abaixo; corrigir em mudança funcional futura autorizada. |
| Testes | tests/dashboard_integration_test.php, mcp_provider_test.php, navigation_test.php, profile_fields_test.php, send_message_test.php, viewall_access_test.php | Seis arquivos PHPUnit; não há features Behat na árvore auditada. |

### Modelo atual

- local_helpdesk_category: id, name, description, createdat.
- local_helpdesk_category_user: id, categoryid, userid, createdat; índice único categoryid+userid.
- local_helpdesk_ticket: id, idkey único, userid, courseid opcional, categoryid, subject, description, status, priority, createdat, updatedat, answeredat, resolvedat, closedat, remindedat.
- local_helpdesk_response: id, ticketid, userid, type, message, createdat.
- Categoria 1:N chamados; categoria N:M usuários; chamado 1:N respostas. Anexos na File API; perfil nas estruturas nativas de usuário. Não reatribuir IDs, não copiar perfil, não converter categorias em departamentos automaticamente.

### Achados e riscos

1. Alta — Escopo global de atendimento: classes/access.php usa ticketmanage/viewall para acesso geral; category_users representa responsáveis da categoria, mas não ACL por categoria. classes/model/category.php cria/reutiliza papel helpdesk global e insere role_capabilities diretamente; category_controller.php insere/remove role_assignments diretamente, sem proveniência específica e sem API nativa de atribuição. Risco de ampliar acesso ou remover atribuição independente; não afirmar exploração demonstrada. Migrar com APIs assign_capability/role_assign/role_unassign, preservar papéis legados, evitar revogação silenciosa, separar gestor global de atendente restrito e testar escopo em todos os canais. Etapas 02–04, antes de ativar restrições.
2. Alta — Privacy API: provider.php export_user_data exporta solicitações de tool_dataprivacy em vez dos dados do Helpdesk; get_contexts_for_userid faz join por instanceid sem contextlevel; get_users_in_context seleciona ctx.id e compara instanceid com context.id; delete_data_for_user e delete_data_for_users chamam get_context em listas aprovadas e não iteram os usuários/contextos conforme contrato. Exclusão direta de tickets antes das respostas pode deixar referências/anexos órfãos e afetar terceiros. Revisar metadados, contexto, exportação, exclusão/anonymização e arquivos com testes antes de ampliar dados pessoais (etapas 02–04 e 15). Nenhuma correção nesta etapa documental.
3. Média/alta — Listagem index.php carrega tickets e consulta perfil, usuário e curso por item; filtros de perfil em memória. Paginar e aplicar ACL/filtros antes da leitura, resolver dados em lote, medir consultas e garantir contagem correta (etapa 06).
4. Média — categories.php exige require_admin e ticketmanage; categorymanage não é condição suficiente para administração delegada. Definir relação entre capacidades e escopo sem abrir endpoints indevidamente (02–04).
5. Média — db/upgrade.php contém SQL histórico com LIMIT e interpolação de strings, além de acesso a tabelas BI; validar atualização desde versões suportadas em PostgreSQL/MariaDB e evitar SQL dependente de idioma em novos backfills. Não alterar migrações antigas sem teste específico (15).
6. Média — Notificações, AI, MCP, exportação, arquivos, relatórios e AJAX devem compartilhar as mesmas decisões de autorização e visibilidade, evitando vazamento por canal alternativo. Novos recursos de notas exigem matriz de testes negativa (07–08,14).
7. Média — Transições são distribuídas por controladores, modelos, AJAX, MCP e cron. Consolidar serviço de transição/atribuição, timestamps, histórico, concorrência e efeitos posteriores à confirmação da transação (05,09,11).
8. Cobertura — CI verde não demonstra inexistência de falhas; faltam testes específicos de departamentos, atribuição concorrente, privacidade, notas privadas e regressão de escopo. Não há contagem de testes executados confirmada apenas pelos passos da CI.

### Validação observada

[CI da base](https://github.com/EduardoKrausME/moodle-local_helpdesk/actions/runs/46999525483): concluída com sucesso; quatro jobs MariaDB/PostgreSQL, Moodle 4.5 PHP 8.1 e Moodle 5.3 PHP 8.3. Em todos: PHP lint, PHPMD, validador Moodle, PHPCS, validate, savepoints, PHPUnit e etapa Behat marcados success. Não equivale a execução local nem demonstra cenários Behat próprios. Validação local bloqueada: PHP disponível, checkout completo do validador indisponível; tentativa única de acesso Git retornou Could not resolve host: github.com. Não executar normalizadores mutantes. Documento validado por estrutura, sequência das 15 etapas, escopo, revisão do conteúdo e diff de um arquivo antes do commit. Nova CI somente após publicação; não declarar sucesso antecipado.

## 02 — Departamentos (implementação autorizada)

Entrega: administração de departamentos e associações com categorias, com interface separada de confirmação acessível a partir das categorias. Nenhum chamado é regravado e nenhuma permissão de atendimento é concedida. A confirmação compara o departamento e a contagem apresentados com os valores atuais; criação de chamados legados não participa do lock de administração, portanto a contagem é um retrato no momento da validação, não um bloqueio da criação de novos chamados. A homologação depende dos resultados reais da CI.

Objetivo: adicionar organização institucional opcional sem transformar categorias em departamentos ou alterar autorização existente silenciosamente. Dependência: 01. A etapa deve habilitar gestão global de departamentos e vínculo categoria/departamento, não equipes, atribuição individual ou novos status.

Modelo proposto: tabela local_helpdesk_department (id, name char 255, description text opcional, active int padrão 1, sortorder int, timecreated, timemodified; PK id, índice active+sortorder). Adicionar departmentid nullable à tabela de categorias (FK e índice; um departamento por categoria nesta fase; um departamento tem várias categorias). Não alterar tickets nem criar tabela de membros nesta etapa; tickets legados continuam associados à categoria original e sem departamento quando não houver vínculo. O departamento exibido é derivado da categoria; mudança de associação exige confirmação com número de chamados afetados e registro de evento, não reescreve tickets. Quando houver histórico de transferências, etapa 05 definirá snapshot explícito no ticket e migração sem inferir histórico não existente. Decisão proposta: sem exclusão física de departamentos; desativação reversível, sem ocultar histórico nem bloquear respostas em chamados existentes. Impedir novas associações a departamento inativo; manter fluxo de abertura das categorias existentes até regra de roteamento posterior autorizada. Nome obrigatório, comprimento validado; definir unicidade case-insensitive no serviço com lock e teste cross-DB, sem depender de collation.

Gestão inicial: capacidade proposta local/helpdesk:departmentmanage, contexto sistema, sem concessão automática a papéis de atendente/auditor; exigir autorização de administração global (site admin ou capacidade explicitamente atribuída conforme política aprovada). Gestores e membros departamentais ficam para 03–04. Nenhum papel global legado perde acesso nesta fase; mostrar claramente que vínculo não é ACL. Se isolamento for requisito de ativação, liberar apenas gestão global até etapa 04. Não conceder acesso a chamados por possuir departmentmanage isoladamente. Revalidar categoria e departamento no servidor, sesskey para escrita, sem mutações por GET, transações e locks para conflitos de alteração/ordenação. Eventos de criação, edição, ativação/desativação e associação (sem conteúdo pessoal nos eventos); usar API de eventos Moodle e histórico apropriado. Não modificar workflows nem version.php sem autorização; alteração de esquema requer autorização explícita de incremento de versão e savepoint antes de implantação.

UX: menu Departamentos junto a Categorias, lista com pesquisa, situação, quantidade de categorias, ordenação, paginação se necessária, botão Novo departamento, edição e ativação/desativação com confirmação. Na categoria, seletor opcional de departamento (inclui Sem departamento), preservar responsáveis e estado. Navegação Dashboard existente e página Moodle convencional quando aplicável, Mustache, traduções en/pt_br, teclado, contraste, dark mode, estados vazios e mensagens claras.

Arquivos candidatos (adaptar ao código real): departments.php, classes/model/department.php, classes/local/department_service.php, classes/form/department_form.php, classes/form/department_controller.php, classes/event/department_*.php, templates/departments.mustache, classes/model/category.php, classes/form/category_form.php, classes/form/category_controller.php, categories.php, classes/menu.php, classes/navigation.php, db/install.xml, db/upgrade.php, db/access.php, lang/en/local_helpdesk.php, lang/pt_br/local_helpdesk.php, classes/privacy/provider.php se necessário, tests/department_test.php, tests/department_access_test.php. Não criar arquivos se solução existente puder ser reutilizada. Nenhuma mudança nesta lista foi aplicada na etapa 01.

Aceite: instalação limpa e upgrade não destrutivo; categorias legadas sem departamento continuam utilizáveis; associação, troca, remoção e desativação reversíveis; proteção de departamento inativo; sem grants ou alterações em tickets/perfil; admin autorizado versus usuário, atendente e auditor; CSRF e IDs inválidos; eventos sem dados privados; concorrência e rollback; paginação/ordenação; compatibilidade MariaDB/PostgreSQL e Moodle 4.5/5.x; regressão de notificações, anexos, MCP e acesso legado. PHPUnit com @covers e Behat relevante. Encerrar após publicar e validar somente etapa 02 mediante aprovação, sem iniciar etapa 03.

## 03 — Equipes de atendimento (implementação autorizada)

A autorização mais recente manteve três tabelas e capability `teammanage`. As equipes têm departamento imutável; nomes são únicos dentro do departamento. A desativação do departamento torna suas equipes indisponíveis sem alterar o estado armazenado. Vínculos de membros são desativados e reativados; vínculos de categoria são removidos explicitamente com evento, sem regravar tickets ou destinatários legados. O lock de departamentos também protege associações e exclusão de categorias; categorias vinculadas devem ser desvinculadas antes de transferência/exclusão. Não há concessão de papéis, notificações ou roteamento de chamados. Os vínculos pessoais novos são tratados na Privacy API no contexto de sistema; a revisão integral da privacidade legada permanece na etapa 04. A correção das URLs Mustache da etapa 02 foi publicada separadamente; CI deve ser verificada antes de homologar.

Depende de 02. Equipe pertence a departamento, membros N:M com usuários e associação a categorias coerentes com departamento. Preservar category_user e mapear vínculos explicitamente, sem inventar equipes ou duplicar notificações. Definir serviço de membros com status e integridade; impedir associação cross-department inválida; testar múltiplas equipes, usuário suspenso e desativação com histórico. Não conceder acesso global automaticamente. Aceite: cadastro, alteração, vínculo, desativação e migração reversível com contagens de membros/chamados intactas.

## 04 — Gestão de atendentes e autorização (implementação autorizada)

Decisões: `ticketmanage` e `viewall` permanecem permissões globais; `ticketassist` exige concessão nativa explícita e associação ativa de categoria, equipe ou departamento. `agentmanage` administra designações; concessão/revogação de papéis e migração legada são exclusivas do administrador do site, com prévia e confirmação das atribuições exatas. Supervisor é uma designação na equipe, sem administração global; gestor possui vínculo departamental explícito. Novas associações de categoria não concedem papel global. Relatórios institucionais do Kopere BI exigem `reportall`, inicialmente clonado de `ticketmanage`, com proteção nativa por página, sem substituir consultas personalizadas ou restrições existentes. Usuários com `viewall` mantêm leitura de chamados, mas relatórios globais exigem `reportall` separado. BI antigo sem autorização por página deve ser atualizado; relatórios personalizados e administradores independentes do BI são fronteiras de confiança. A migração de papel de origem manual/indeterminada exige confirmação explícita e não remove grants independentes. MCP mantém as ferramentas e schemas: a capacidade comum `view` permite a entrada no gateway de capacidade única, e cada operação revalida o escopo e autoridade específica. A privacidade usa contextos aprovados, remove arquivos dos registros excluídos e limita papéis removidos aos vínculos do plugin. A exclusão autorizada de um chamado próprio remove seus filhos, conforme a regra já existente de exclusão de conversas. A CI remota deverá homologar a entrega.

Depende de 02–03. Gestão global, supervisores e atendentes restritos por associação explícita. Política central de autorização com usuário/identidade e contexto, aplicada a páginas, AJAX, arquivos, exportação, BI, AI e MCP. Preservar viewall somente leitura e acesso legado explicitamente classificado; migrar papel helpdesk e atribuições via APIs nativas, identificar grants independentes e não revogar por suposição. Corrigir Privacy API e testar exportação/exclusão de usuários, arquivos e referências. Aceite: matriz de escopo positivo/negativo em todos os canais, usuários suspensos, troca de departamento, revogação, sem acesso cruzado.

## 05 — Fluxo de chamados (implementação autorizada)

Decisões: os campos operacionais são opcionais e os chamados antigos não recebem atribuição retroativa. A categoria continua determinando a ACL; equipe e responsável não ampliam permissões. Transferência exige autoridade na origem e no destino, equipe ativa vinculada à categoria e agente elegível. Sem equipe nem agente, o departamento operacional é derivado da categoria; a atribuição explícita persiste o departamento. Transferências por interfaces legadas limpam a atribuição anterior. Reabertura de resolvido/fechado retorna a progress, com motivo explícito, mantendo a primeira resposta e registrando as datas anteriores de resolução e fechamento no histórico estruturado. Chamados fechados podem ter o roteamento limpo sem reabertura; novas atribuições e transferências exigem reabertura. Pending retorna a progress com resposta do solicitante; onhold não se altera automaticamente. Cron preserva 48 horas e três dias apenas nos estados legados elegíveis. Histórico estruturado é restrito a atendentes, exportação e exclusão via Privacy API; não replica conteúdo de mensagens. O lock de topologia precede o lock por chamado para operações de transferência. Não há SLA ou distribuição automática.

Depende de 04. Preservar open/progress/resolved/closed e quatro prioridades, adicionar pending/onhold, responsável opcional e departamento/equipe operacional conforme política de migração. Serviço de transição e transferência, reabertura, timestamps, histórico de responsáveis, motivos e eventos. Não modificar histórico retroativamente; definir regra para lembretes e fechamento dos estados novos sem SLA. Aceite: transições permitidas e negadas, reabertura, cron, notificações e contratos AJAX/MCP, concorrência e migração de registros existentes.

## 06 — Central de chamados (implementação autorizada)

A central utiliza predicados SQL por contexto real de cada chamado, com as mesmas capacidades nativas da ACL, antes das contagens, das opções de filtro e da paginação. O departamento efetivo é derivado da categoria quando não existe atribuição operacional. As abas não ampliam a autorização. As abas e os filtros operacionais excluem chamados somente de leitura; os filtros de leitura e a aba Todos respeitam a ACL de visualização. Índices de curso/situação, situação/criação e responsável/situação apoiam as consultas. Perfis usam a API nativa com dados carregados em lote; campos de menu exigem resolver os titulares autorizados antes da consulta paginada. Visualizações são privadas, limitadas a 50 por usuário e revalidadas ao carregar. Seleção atua somente sobre os chamados gerenciáveis da página atual, sem executar ações em lote. A exportação existente mantém seu fluxo e contempla os novos estados.

Depende de 04–05. Abas autorizadas todos/meus/não atribuídos/meus departamentos, pesquisa e filtros existentes mais período, departamento, equipe, responsável; visualizações pessoais salvas e seleção múltipla. Paginação e ordenação estáveis no servidor, ACL antes de contagem, consultas parametrizadas, perfil via API nativa com resolução em lote e sem vazamento de opções, preservar filtros na navegação. Aceite: testes de combinação de filtros, paginação, escopo, performance com volume, acessibilidade e mobile.

## 07 — Tela de atendimento (implementação autorizada)

A conversa utiliza páginas de 25 respostas com ordenação estável e snapshot por ID, autores resolvidos em lote e anexos da página. O painel de anexos possui paginação independente, incluindo os arquivos originais e os arquivos das respostas legadas. Mantém mensagens e status legados na conversa, com histórico estruturado exclusivo de atendentes na página de fluxo, evitando duplicação simultânea. Registros info não passam a ser exibidos. O retorno carrega somente filtros normalizados e página; nenhuma URL externa ou concessão de acesso. Os formulários nativos permanecem visíveis sem depender de JavaScript próprio, e as alterações de situação e prioridade revalidam ACL e assinatura sob lock. Não há alteração de schema nem de versão.

Depende de 05–06. Conversa principal e propriedades laterais, histórico, anexos e informações acadêmicas autorizadas, estado vazio e mobile. Reutilizar formulários, File API e integrações existentes. Não antecipar notas privadas nesta etapa; mostrar apenas dados acadêmicos permitidos pelas capacidades nativas do curso/atividade. Aceite: respostas, propriedades, anexos, navegação, teclado e privacidade, sem alterações acadêmicas.

## 08 — Notas internas (implementação autorizada)

Tipo internal separado, sem alteração de datas operacionais, notificações, estados ou primeira resposta. A visibilidade exige gerenciamento do chamado, capability específica e não ser o solicitante. Criação exige também addinternalnotes, sob lock e transação. Formulário privado distinto, anexos protegidos pelo tipo da resposta. MCP e exportação pública excluem notas inclusive das contagens; AI utiliza somente message. A Privacy API exporta a nota no contexto aprovado do autor e exclui seus arquivos. O relatório BI original de respostas por atendente exclui internal; SQL personalizado que referencia a tabela de respostas bloqueia a criação até ser revisado e substituído pelo relatório padrão seguro ou removido; nenhuma consulta personalizada é sobrescrita. Administradores com acesso SQL arbitrário continuam responsáveis pela proteção de consultas criadas posteriormente.

Depende de 04,05,07. Visibilidade explicitamente privada em respostas/arquivos; não confundir com registros info/status existentes. Serviço central de filtragem em conversa, download, exportação, notificação, BI, MCP e AI. Sem envio ao solicitante; anexos com ACL no pluginfile; histórico auditável. Aceite: testes negativos de acesso direto e indireto por solicitante, auditor não autorizado e outra equipe, inclusive cache e links antigos.

## 09 — Distribuição de chamados (implementação autorizada)

Política por equipe, manual por padrão, com limite zero ilimitado e cursor circular não pessoal. A criação pela UI e MCP usa o mesmo serviço transacional; a distribuição só é feita no instante de criação, se exatamente uma equipe automática ativa estiver associada à categoria. Ambiguidade ou ausência de candidato mantém o chamado sem responsável. A carga conta open, progress, pending e onhold em todas as equipes; o desempate usa o último ID de histórico de atribuição e o ID do usuário. O limite é uma regra de admissão de novas atribuições, não uma redistribuição de chamados existentes nem uma restrição de reabertura. Assumir exige membro ativo, ACL atual, chamado ativo sem responsável e confirmação da versão do fluxo. O histórico de routing e os eventos existentes preservam o ator real e registram claim ou automatic:<estratégia>. Nenhuma tabela com novos dados pessoais é criada.

Depende de 04–05. Atribuição manual, assumir chamado e opcional round-robin/menor carga por equipe/categoria. Elegibilidade por membro ativo, capacidade e escopo; locks e transação para concorrência, revalidar antes da escrita, registrar motivo e ator. Sem atribuição automática retroativa. Aceite: concorrência de duas atribuições, nenhuma pessoa elegível, usuário suspenso, transferência e rollback.

## 10 — Produtividade

Depende de 06–09. Respostas prontas pessoais/equipe/global, variáveis permitidas e sanitizadas, revisão humana. Ações em lote de status, prioridade, categoria, departamento, equipe e responsável, com confirmação, autorização por chamado, resultado individual e prevenção de reenvio. Aceite: lote misto, falha parcial, escopo, XSS, substituição segura de variáveis, sem envio automático.

## 11 — Automações

Depende de 05,09–10. Regras evento/condições/ações para criação, respostas públicas e transições; regras simples de categoria/prioridade/encaminhamento. Reutilizar lembrete e fechamento existentes sem duplicação. Ordem determinística, logs sem conteúdo sensível, simulação, idempotência, limite de recursão, locks, execução pós-transação. Aceite: ciclos, duplicatas, retries, regras conflitantes, desativação e preservação do cron legado.

## 12 — Pesquisa de satisfação

Depende de 05. Avaliação 1–5 e comentário opcional após resolução/fechamento, apenas solicitante autorizado; unicidade por chamado/ciclo conforme política explícita de reabertura, prazo e consentimento claros, nenhum envio duplicado. Indicadores e tamanho da amostra no Kopere BI, sem painel operacional separado. Aceite: acesso, duplicação, reabertura, privacidade e agregação correta.

## 13 — Relacionamento e mesclagem

Depende de 05,08. Vínculos entre chamados e consolidação reversível; preservar IDs, autoria, anexos, mensagens e escopos originais. Preferir vínculo/alias e log a mover ou apagar conteúdo; restringir mesclagem a escopos compatíveis, não ampliar acesso entre solicitantes. Aceite: tentativa cross-user/cross-department negada, reversão, concorrência, notificações e integridade de histórico.

## 14 — Integrações existentes

Depende de 04–13 conforme recurso. Kopere BI: métricas por equipe/departamento/responsável, demanda, tempos observados e satisfação, com escopo e denominadores corretos; não criar dashboard. AI Bridge: resumo, classificação, tradução, sugestão e detecção de duplicidade com revisão humana e conteúdo mínimo autorizado. MCP: expandir ferramentas de domínio com validação de identidade, preview/confirm e revalidação no execute; sem nova API REST. Dashboard: navegação e apresentação. Aceite: funcionamento sem AI/MCP opcionais, versões compatíveis, testes de escopo e regressão de ferramentas existentes.

## 15 — Homologação final

Depende de 01–14. Instalação e upgrade desde versões suportadas, MariaDB/PostgreSQL, Moodle 4.5 e 5.x, segurança/CSRF/XSS/IDOR, concorrência, Privacy API, desempenho, acessibilidade, dark mode, i18n, documentação e testes PHPUnit/Behat. Executar runner completo --check quando houver checkout, CI existente, revisar jobs e logs; relatar falhas e impedimentos, sem modificar workflows. Não declarar homologação sem evidência; nenhum release/tag/version sem autorização. 

## Matriz de autorização alvo (proposta para 02–04)

| Operação | Solicitante | Auditor viewall legado | Atendente restrito | Supervisor restrito | Gestor global autorizado |
|---|---|---|---|---|---|
| Ver chamados | Próprios | Leitura conforme concessão existente | Escopo atribuído | Escopo supervisionado | Global quando autorizado |
| Criar/responder | Próprios, estado permitido | Não | Conforme capacidade e escopo | Conforme capacidade e escopo | Conforme capacidade |
| Notas internas | Não | Não por padrão; capacidade específica futura | Escopo | Escopo | Capacidade específica |
| Atribuir/transferir | Não | Não | Assumir se autorizado | Escopo permitido | Conforme capacidade |
| Administrar departamentos | Não | Não | Não | Não na etapa 02 | Capacidade específica |
| Exportação/BI/MCP | Apenas operações autorizadas | Sem exportação administrativa por viewall isolado | Escopo | Escopo | Conforme capacidade |

A matriz não é alteração de permissões nesta entrega. Acesso legado viewall e ticketmanage precisa ser reconciliado antes de ativar novos escopos; não presumir que categoria já representa ACL.

## Critérios transversais

Cada etapa exige aprovação independente, revisão do HEAD, inventário de funcionalidades já existentes, migração não destrutiva, autorização no servidor, testes de regressão e relatório de hash/arquivos/testes reais. Dados pessoais e segredos não entram em logs. Evitar queries N+1, usar DML parametrizado, índices, File API e locks nativos; preservar notificações e contratos existentes. Alterações de esquema e version exigem autorização explícita. Não iniciar etapa seguinte automaticamente. 
