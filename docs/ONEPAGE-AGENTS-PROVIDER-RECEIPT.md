# OnePage: do recibo AI Agents à prévia do pedido

03/12/2026. Candidata sobre Sites R44, `985cae7d48e3b59c3c835fd1ad93b02357de7731`, com AI Agents #492 fixado em `b0e821fbe49d259a507908d3371c2ce8b426a15e`.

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

As closures são dependências privadas do serviço, não campos enviados pelo cliente. A produção deverá ligá-las ao serviço autenticado com a identidade e o orçamento apropriados. O consumidor não cria credenciais nem autentica o transporte pela aparência do JSON.

| Retorno | Uso |
| --- | --- |
| `taskJson` | Tarefa exata, com referência estável para reenvios do mesmo snapshot. |
| `acceptedCopyJson` | Cinco campos validados de `sites.ai-copy.v1`. |
| `editorialJson` | Seis campos editoriais; marca e produto vêm do Sites, não do modelo. |
| `artifact` | HTML inerte e digest gerados pelo renderer existente. |
| `evidence` | Vínculos do pedido, hashes e metadados técnicos, sem autorização comercial. |

Os bytes editoriais e do HTML alimentam o `OnepageReviewHandoffCandidate` já existente. Os componentes R44 de prévia, releitura, CAS e aceite não foram substituídos.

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
```

## Limite operacional concreto

`executionMode=validated-provider-receipt` declara a validação do recibo. Ele isoladamente não comprova uma chamada real à OpenAI. A evidência conserva `privatePreviewOnly=true`, `clientFinalAccepted=false`, `publicationAuthorized=false`, `canPublish=false` e `canAcceptRealOrders=false`.

A fonte de briefing aprovado e a testemunha de aprovação do Portal permanecem dependências próprias. A candidata Portal R42 #1117 (`eb72b42ffac188d79dcfafce8dc78685ba5daf14`) ainda usa fontes negadoras por padrão; o leitor de direitos do comprador é de laboratório e não implementa a fonte editorial operacional. `sourceState=approved` e os hashes do manifesto são dados do contrato, não credenciais de autorização.

O próximo passo operacional é ligar o host autenticado ao worker privado e à fonte oficial de briefing, validar uma execução autorizada e então submeter a prévia ao fluxo de revisão/aceite existente. Essa etapa exige o ambiente operacional; este incremento não instalou serviços, não efetuou chamada paga nem publicou um site.
