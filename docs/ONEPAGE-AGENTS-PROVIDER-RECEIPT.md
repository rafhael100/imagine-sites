# OnePage: do recibo AI Agents à prévia do pedido

Base inicial de 03/12/2026 sobre Sites R44, `985cae7d48e3b59c3c835fd1ad93b02357de7731`, com AI Agents #492 (`b0e821fbe49d259a507908d3371c2ce8b426a15e`). A atualização de recuperação de 04/12/2026 parte da Sites #650 e exige [Agents #493](https://github.com/rafhael100/imagine-ai-agents/pull/493), fixado em `cbfdc23589b5c5acd29cff7b42e33448b9ad153a` na sua CI.

## Implementação

O novo consumidor `OnepageProviderCopyCandidate` recebe o retorno separado `sites.onepage-provider-response.v1`. Reconstrói no Sites a tarefa determinística do mesmo snapshot, prepara a requisição por uma dependência confiável e compara esse hash independente com o recibo. Depois valida tarefa, modelo, revisão, hashes, uso de tokens e copy antes de renderizar.

A fábrica `OnepageAgentTaskCandidate` conserva os bytes da tarefa originalmente implementada na PR Sites #579. O vínculo inclui empresa, pedido, site, contrato e revisão, snapshot, versões, hashes e versão do agente. O modelo continua recebendo somente os hints fictícios do contrato atual, sem os campos ricos ou identificadores privados do Portal.

O consumidor chama o preparador e o worker uma vez cada. Falhas são devolvidas como `ONEPAGE_PROVIDER_COPY_DENIED`, sem diagnóstico bruto e sem retry. A prevenção persistente de chamadas repetidas é responsabilidade do ledger Agents: reabrir o mesmo banco com a mesma tarefa devolve o recibo salvo.

## Uso no host confiável

```php
$result = OnepageProviderCopyCandidate::execute(
    $manifestBytes,
    $sourceBytes,
    $officialBrand,
    $expectedModel,
    $prepareRequest, // (taskJson, model): JSON da Boundary Agents
    $providerWorker, // (taskJson, model): recibo do worker
);
```

As closures são dependências privadas do serviço, não campos enviados pelo cliente. O executor descrito abaixo fornece a chamada do worker para um host que instale os dois componentes. O serviço operacional ainda precisa fornecer identidade, autorização e orçamento próprios. O consumidor não cria credenciais nem autentica o transporte pela aparência do JSON.

| Retorno | Uso |
| --- | --- |
| `taskJson` | Tarefa exata, com referência estável para reenvios do mesmo snapshot. |
| `acceptedCopyJson` | Cinco campos validados de `sites.ai-copy.v1`. |
| `editorialJson` | Seis campos editoriais; marca e produto vêm do Sites, não do modelo. |
| `artifact` | HTML inerte e digest gerados pelo renderer existente. |
| `evidence` | Vínculos do pedido, hashes e metadados técnicos, sem autorização comercial. |

Os bytes editoriais e do HTML alimentam o `OnepageReviewHandoffCandidate` já existente. Os componentes R44 de prévia, releitura, CAS e aceite não foram substituídos.

## Executor de subprocesso no host confiável

`OnepageProviderProcessCandidate` liga a closure do consumidor ao executável fixo `tools/onepage_responses_process_worker.php`. A configuração vem do serviço, nunca do briefing ou de parâmetros da requisição do cliente. O host deve instalar uma revisão verificada do Agents em diretório protegido e fornecer um executável PHP absoluto e confiável.

```php
use Imagine\Agents\Integration\OnepageResponsesStructuredBoundary as Boundary;
use Imagine\Sites\Production\OnepageProviderProcessCandidate as ProviderProcess;

// Caminhos, ambiente e modelo são configuração privada já validada pelo host.
require_once $trustedAgentsCheckout.'/src/Integration/OnepageResponsesStructuredBoundary.php';

$prepareRequest = static fn(string $task, string $model): string =>
    Boundary::request($task, $model);
$providerWorker = static fn(string $task, string $model): string =>
    ProviderProcess::run($task, $model, $trustedAgentsCheckout,
        $trustedPhpExecutable, $trustedWorkerEnvironment);
```

O array de ambiente exige exatamente quatro nomes; nomes adicionais são recusados. Nenhuma variável do processo pai é herdada pelo worker.

| Variável privada | Contrato |
| --- | --- |
| `IMAGINE_ONEPAGE_PROVIDER_ENABLED` | `0` ou `1` explícito. O adaptador nunca habilita implicitamente. |
| `IMAGINE_ONEPAGE_PROVIDER_MODEL` | Deve coincidir com o modelo esperado pelo consumidor. |
| `IMAGINE_ONEPAGE_PROVIDER_DB` | Caminho absoluto para o ledger persistente privado do Agents; necessário quando habilitado. |
| `IMAGINE_ONEPAGE_PROVIDER_API_KEY` | Segredo exclusivo do worker; necessário quando habilitado, nunca incluído na tarefa ou nos logs. |

O processo recebe a tarefa pelo stdin, com no máximo 2.048 bytes. O stdout aceita até 8.192 bytes; stderr é limitado a 256 bytes. O comando usa vetor de argumentos, sem interpolação em shell. O prazo monotônico padrão é 45 segundos, acomodando os 30 segundos máximos do transporte e as esperas SQLite. O host pode selecionar entre 50 e 60.000 ms; encurtar esse prazo pode interromper uma chamada cujo resultado ficará pendente de reconciliação.

O executor só devolve conteúdo após saída zero, stdout não vazio e stderr vazio. Preserva apenas as recusas canônicas `ONEPAGE_PROVIDER_DISABLED` e `ONEPAGE_PROVIDER_RECONCILIATION_REQUIRED`, com o código de saída e a combinação de streams correspondentes. As demais falhas são `ONEPAGE_PROVIDER_PROCESS_DENIED`, sem stderr bruto, payload ou exceção anterior. Em timeout, limite excedido ou interrupção, encerra o filho e não repete a execução. O ledger pertence ao Agents; uma claim iniciada sem recibo concluído exige reconciliação.

Esse adaptador não implementa autenticação de rede, isolamento do kernel, pin criptográfico do checkout nem configuração de serviços. O executável, seu carregador PHP e a árvore instalada pertencem ao host confiável. Se o host precisar de configuração especial de PHP, deve fornecê-la em um executável/wrapper confiável explícito; `PHPRC`, `PHP_INI_SCAN_DIR` e variáveis do carregador não são herdadas do Sites. O wrapper deve substituir seu processo com `exec`, sem filhos ou processos em segundo plano: o supervisor controla o PID direto, não uma árvore arbitrária de processos.

## Recuperação de resultado sem chave do provedor

Atualização de 04/12/2026 sobre Sites #650: `OnepageProviderProcessCandidate::recover` fornece uma segunda porta para o mesmo consumidor. Ela executa apenas `tools/onepage_responses_read_result.php receipt`, usando o leitor de ledger do Agents. Essa operação não chama o executável de geração.

```php
$trustedReadEnvironment = [
    'IMAGINE_ONEPAGE_PROVIDER_MODEL' => $expectedModel,
    'IMAGINE_ONEPAGE_PROVIDER_DB' => $trustedLedgerPath,
];

$providerWorker = static fn(string $task, string $model): string =>
    ProviderProcess::recover($task, $model, $trustedAgentsCheckout,
        $trustedPhpExecutable, $trustedReadEnvironment);
```

A closure substitui a porta de worker no mesmo `OnepageProviderCopyCandidate::execute`; o preparador continua usando a Boundary do Agents fixado. O consumidor ainda confere todos os vínculos e gera o mesmo HTML a partir do recibo recuperado. Não precisa receber chave nem flag de habilitação para essa operação.

O ambiente de recuperação aceita exatamente modelo e caminho absoluto do banco, sem herança do processo pai. O supervisor compartilhado conserva os limites de entrada/saída e o encerramento em falha, com prazo padrão de cinco segundos para leitura. A recuperação exige os bytes da tarefa original e o mesmo ledger persistente.

`recover` devolve os bytes exatos do recibo concluído. Propaga somente as combinações canônicas de `ONEPAGE_PROVIDER_RECONCILIATION_REQUIRED`/saída 2 e `ONEPAGE_PROVIDER_RESULT_NOT_FOUND`/saída 3; outras falhas viram `ONEPAGE_PROVIDER_PROCESS_DENIED`. O consumidor externo continua convertendo falhas de qualquer porta em sua recusa uniforme `ONEPAGE_PROVIDER_COPY_DENIED`.

Ausência ou falha de recuperação nunca inicia `run`, muda a referência de tarefa ou cria outro ledger. Uma eventual nova geração é uma operação distinta do host, sujeita à autorização e ao orçamento próprios. Tentativas incertas continuam exigindo reconciliação; o leitor não inventa resultados nem apaga claims.

## Verificação

O teste `onepage-provider-copy-offline.php` verifica **94 condições** do consumidor, incluindo chaves duplicadas, tarefa trocada, revisão alterada, hash do pedido divergente, modelo incorreto, excesso de tokens, copy imprópria e preflight antes do worker.

O teste `onepage-provider-agents-integration.php` verifica **19 condições** na cadeia concreta:

1. Snapshot fictício existente do Sites → tarefa → preparador Agents.
2. Processo PHP separado → worker Agents real → SQLite persistente → resposta fictícia do provedor.
3. Recibo validado → renderer Sites → handoff de revisão do mesmo pedido.
4. Leitura HTTP independente em `127.0.0.1`, comparando bytes e SHA do HTML.
5. Segundo processo sobre o mesmo banco → mesmo recibo e HTML, com apenas uma chamada ao transporte fictício.

A fixture de HTTP usa sessões fictícias e nega a sessão incorreta. O transporte do provedor é substituído por resposta gravada no teste; o teste não carrega o cliente HTTP de produção nem usa chave. A CI fixa a versão Agents acima e verifica PHP 8.3/8.4, além da regressão do handoff existente.

```sh
php tests/onepage-provider-copy-offline.php
IMAGINE_AGENTS_CHECKOUT=/caminho/do/checkout-pinado php tests/onepage-provider-agents-integration.php
php tests/onepage-review-handoff-offline.php
IMAGINE_AGENTS_CHECKOUT=/caminho/do/checkout-pinado php tests/onepage-provider-process-offline.php
IMAGINE_AGENTS_CHECKOUT=/caminho/do/checkout-pinado php tests/onepage-provider-recovery-offline.php
```

O teste específico do executor passou localmente em PHP 8.4.27 com **23 verificações e sete subprocessos**: ambiente isolado, timeout com PID encerrado e recolhido, stdout/stderr excessivos, reconciliação sem retry, código de saída incorreto e CLI Agents verdadeiro desabilitado com ledger intacto. Também verifica preflights sem iniciar processos e ocultação de tarefa/ambiente nos argumentos de exceções. Os casos de sucesso e falha controlada usam scripts fictícios temporários. Não chama a API nem habilita o transporte real; não substitui a prova anterior de renderer, ledger e HTTP. A CI específica executa o mesmo teste em PHP 8.3 e 8.4.

A verificação de recuperação usa o reader CLI real do Agents sobre um resultado preparado pelo worker existente com transporte fictício, e compara o recibo/HTML com os originais. Em PHP 8.4.27 local passaram **23 verificações novas e 23 da regressão do supervisor**. O teste do executor é reexecutado porque ambos os caminhos compartilham o supervisor; as demais verificações anteriores não precisam ser repetidas para esse recorte. A CI de recuperação fixa o commit Agents que contém o leitor, e seus resultados são registrados na PR.

## Limite operacional concreto

`executionMode=validated-provider-receipt` declara a validação do recibo. Ele isoladamente não comprova uma chamada real à OpenAI. A evidência conserva `privatePreviewOnly=true`, `clientFinalAccepted=false`, `publicationAuthorized=false`, `canPublish=false` e `canAcceptRealOrders=false`.

A fonte de briefing aprovado e a testemunha de aprovação do Portal permanecem dependências próprias. A candidata Portal R42 #1117 (`eb72b42ffac188d79dcfafce8dc78685ba5daf14`) ainda usa fontes negadoras por padrão; o leitor de direitos do comprador é de laboratório e não implementa a fonte editorial operacional. `sourceState=approved` e os hashes do manifesto são dados do contrato, não credenciais de autorização.

O próximo passo operacional é ligar o host autenticado ao worker privado e à fonte oficial de briefing, validar uma execução autorizada e então submeter a prévia ao fluxo de revisão/aceite existente. Essa etapa exige o ambiente operacional; este incremento não instalou serviços, não efetuou chamada paga nem publicou um site.
