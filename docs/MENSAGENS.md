# Sessão persistente e mensagens

O cliente mantém credenciais, identidades, pré-chaves, sessões Signal e ratchets em `.auth/<sessao>/state.sqlite`. Parar o processo encerra o socket, mas mantém o vínculo e o estado criptográfico. Ao iniciar novamente com o mesmo nome de sessão, o cliente faz login sem QR enquanto o WhatsApp continuar reconhecendo esse aparelho.

## Manter o processo ativo

```powershell
composer worker -- --session=default
```

O worker continua ativo até Ctrl+C ou uma falha definitiva. O antigo limite padrão de 180 segundos foi removido. `--timeout=60` continua disponível para uma execução temporária; `--timeout=0` significa contínuo.

Depois de Ctrl+C, execute o mesmo comando para retomar. O cliente usa keepalive após o login e reconecta falhas transitórias com espera exponencial e jitter, limitada a 60 segundos entre tentativas. O lock da sessão permanece reservado durante a reconexão. A biblioteca não executa com a aplicação fechada; ela restaura o vínculo quando o processo volta a iniciar.

Para consultar a sessão sem interromper o worker:

```powershell
composer session:status -- --session=default
```

O diagnóstico informa vínculo, uso do lock e upload das pré-chaves, sem mostrar chaves privadas.

## Enviar pelo terminal

Com o worker aberto, use outro terminal:

```powershell
composer message:send -- --session=default --to=5511999999999 --text="Olá pelo PHP"
```

Substitua o destino pelo número desejado, com DDI/DDD. Se o worker está usando a sessão, o comando é entregue a ele por uma fila local privada: não é aberta uma segunda conexão concorrente. Se não há worker, o comando abre uma conexão temporária, envia e encerra mantendo as credenciais.

Para texto com múltiplas linhas, use arquivo UTF-8:

```powershell
composer message:send -- --session=default --to=5511999999999 --text-file=mensagem.txt
```

O resultado `server_ack` confirma que o servidor aceitou aquele ID. Não significa que o destinatário recebeu ou leu; esses estados chegam pelo evento `message_receipt`. Não há retransmissão automática de envios incertos para evitar duplicatas. O código persistido na outbox permite `retryMessage($id)`, explicitamente, reutilizando o mesmo ID e ciphertext.

Os recibos enviados pelo próprio protocolo usam uma fila separada: o nó exato e
seu prazo de retry são persistidos antes do transporte. Uma escrita concluída
remove o recibo da fila, sem aguardar um ACK de recibo que pode não chegar.
Falhas de escrita preservam o registro para nova tentativa; um ACK correspondente
também pode encerrar um registro ainda pendente. O dono da sessão reconstrói índices locais por páginas ao
retomar, encontra confirmações além da primeira página e consulta novamente o
registro antes de retransmitir. Enquanto os prazos não vencem, cada `poll()` evita
reler e decodificar toda essa fila. Os retries têm orçamento por ciclo; recibos
novos continuam sendo enviados imediatamente. Essa fila não autoriza reenvio de
mensagens de usuário nem confirma entrega ou leitura dessas mensagens. Completar
a escrita de um recibo não muda o significado de `server_ack` nem dos recibos
recebidos do contato.

Uma cópia autenticada de mensagem enviada por outro aparelho da própria conta
usa recibo `sender`. Em conversas individuais, o recibo conserva também
`recipient`, com a conversa de destino: sincronizar uma cópia entre seus
aparelhos não é uma entrega ao contato. Mensagens de outras contas continuam
usando o recibo de entrega comum; mensagens de protocolo `peer` usam `peer_msg`.

## Enviar para username

Com a sessão conectada, `sendText()` e `sendMessage()` também aceitam usernames do WhatsApp:

```php
$result = $client->sendText('cliente.exemplo', 'Olá pela MVO PHP!');
// Também aceita @cliente.exemplo e, quando exigido, cliente.exemplo:1234.
```

`$client->resolveRecipient('cliente.exemplo')` consulta o WhatsApp pela sessão atual e retorna o JID real do destinatário. O envio faz essa consulta automaticamente; não concatene `@lid` ou `@s.whatsapp.net` ao username. A consulta é renovada em cada envio, sem um cache permanente que possa apontar para um proprietário antigo do nome.

A mesma entrada funciona em `composer message:send -- --session=default --to=cliente.exemplo --text="Olá"`. Se o contato exigir uma chave de quatro dígitos, informe o username seguido de `:1234`, usando a chave real. `RecipientResolutionException::status` distingue `not-found`, `key-required` e `invalid-result`; nenhuma dessas falhas inicia envio. `ProfileService::parseUsername()` e `RecipientResolver::normalize()` validam a entrada sem consultar a rede. O envio direto por `MessageService` depende do resolver configurado pelo `WaClient`.

Se um comando ao worker atingir timeout, consulte o ID local mostrado no início antes de repetir:

```powershell
composer message:send -- --session=default --status=ID_DO_COMANDO_LOCAL
```

Comandos ainda não iniciados expiram no prazo solicitado. Um comando encontrado em processamento após uma queda permanece com resultado desconhecido e não é enviado novamente automaticamente. O ID local do comando é diferente do ID da mensagem WhatsApp.

## Receber no terminal

### Atualizações cifradas de mensagens próprias

Uma edição ou voto referente a uma mensagem própria pode depender do PN ou LID da conta, mesmo quando um registro antigo/importado guardou o contato como autor. O SDK tenta primeiro os pares de remetentes existentes e só depois acrescenta alternativas das credenciais próprias, sem repetições. A chave da mensagem original usa `fromMe` relativo ao remetente da atualização: em conversa individual, o original é nosso quando os dois indicadores `fromMe` coincidem. Em grupos e status/broadcasts, um alvo com `fromMe: true` pertence ao remetente da atualização; nos demais casos, `participant` identifica o autor. O sufixo de dispositivo é removido apenas para comparar a autoria, preservando a chave recebida.

Essa adaptação do [commit Zapo dbd6833](https://github.com/vinikjkkj/zapo/commit/dbd6833e3b77e97492d55c2fa89de740df5d088a) cobre votos de terceiros em enquetes próprias, edições sincronizadas de outros aparelhos da conta e atualizações em grupos/status. Uma edição que o contato faz na própria mensagem não acrescenta nossos JIDs como autores. Mensagens recebidas e seus segredos mantêm o mesmo autor autenticado, normalizado sem dispositivo; o JID da conversa continua separado do autor.

Cada alternativa precisa autenticar o mesmo conteúdo por AES-GCM. A recuperação não reescreve autores, segredos ou destinos persistidos. Falhas continuam informando `addon_authentication_failed` ou `parent_message_secret_unavailable`. Os testes usam pares Signal locais, sem homologação em conta real para esta alteração.

Na API criptográfica de baixo nível, `AddonCrypto::decryptWithSenderFallback()` aceita o oitavo argumento opcional `additionalSenderPairs`, uma lista de pares `[autorJid, remetenteJid]`. Eles são normalizados, deduplicados e tentados depois dos pares existentes; os sete argumentos anteriores permanecem compatíveis.

`AddonCrypto::senderPairs($parents, $senders, $ownParentCandidates = [], $ownModificationCandidates = [])` mantém as combinações originais primeiro e acrescenta somente as alternativas próprias dos papéis informados. `isParentOurs($targetKey, $addonFromMe, $isGroupOrBroadcast, $ownJids)` resolve essa autoria relativa; os JIDs próprios devem vir das credenciais da sessão.

O worker mostra o tipo e o resumo do conteúdo recebido depois da validação criptográfica, com remetente e horário. O evento `message` preserva `data`, `proto`, contexto e o descritor de mídia; `message_protocol` informa ações de protocolo. Falhas de descriptografia geram `message_error` e pedido limitado de retry. Veja [TIPOS-MENSAGENS.md](TIPOS-MENSAGENS.md) e [MIDIA.md](MIDIA.md) para os formatos e exemplos.

O mesmo processamento recebe envelopes `<status>` válidos fora de newsletters, inclusive Status pessoais e de grupo. Recibos de entrega usam `class=status` para `status@broadcast`, `<status>` de grupo e mensagens de grupo marcadas com `meta.is_group_status=true`; grupos comuns e `<status>` de usuário não recebem essa classe. A classe do ACK/NACK depende somente da tag recebida: `status` para `<status>`, `message` para `<message>`, inclusive no contexto de Status. Retries continuam sem classe adicional. A reentrega reaproveita o registro durável sem emitir uma segunda mensagem nem marcar o Status como visto. Veja [as regras de ACK e filtros](CONEXAO.md) e o [commit Zapo 63722dc](https://github.com/vinikjkkj/zapo/commit/63722dc091456dd94d907351de0aec77891a1635).

Portadores de distribuição de chaves acompanhados somente de `messageContextInfo` são controles internos, sem evento de mensagem vazia. Contexto sozinho, conteúdo real e campos futuros desconhecidos continuam seguindo o fluxo de recebimento. Em grupos, uma distribuição individual descriptografada não confirma o conteúdo `skmsg`: se esse conteúdo falhar, o retry continua limitado e persistente. Um portador individual inválido não impede receber um único `skmsg` autenticado por chave de grupo já estabelecida; cada tentativa usa uma transação separada, preservando o rollback das ratchets.

As atualizações do ratchet e o evento de entrada pendente são gravados na mesma transação. Se a aplicação cair antes de concluir o callback, o evento pendente pode ser reemitido com `replayed=true` após o reinício. Trate ações externas de forma idempotente pelo par `key.remoteJid`/`id`. Depois do callback concluído, o texto temporário do evento é descartado e fica um marcador de deduplicação; isso não é um arquivo completo do histórico de conversas.

Avisos sem conteúdo cifrado com `<unavailable/>` emitem `message_unavailable`, com `kind` igual a `bot`, `hosted`, `view_once`, `sender_drop` ou `other`. A classificação prioriza o filho `bot`, depois `hosted="true"` e então o atributo `type`. `type="hosted"` isolado é `other`. `sender_drop` identifica conteúdo de conversa restrita disponível apenas no celular principal.

O SDK também reconhece os subtipos `bot_unavailable_fanout`, `hosted_unavailable_fanout`, `view_once_unavailable_fanout` e `acp_unavailable_fanout` em placeholders sem o filho `unavailable`. O último corresponde a `sender_drop`. Esses avisos recebem ACK, inclusive em grupos, e o evento informa `key`, `id`, `from`, `chat`, `fromMe`, `timestamp`, `pushName`, `senderDevice` e `offline`. As identidades são metadados de roteamento fornecidos pelo servidor. Nesta revisão PHP, `resendRequested` é sempre `false`, inclusive para `other`.

```php
$client->on('message_unavailable', function (array $event): void {
    echo $event['key']['id'].' '.$event['kind'].PHP_EOL;
});
```

Um conteúdo cifrado recebido com o mesmo ID posteriormente continua elegível para o fluxo de mensagens autenticadas.

## API PHP

```php
<?php
require 'vendor/autoload.php';

use MVO\WaClient;

$client = new WaClient('default');
$client->on('message', function (array $event) {
    echo "{$event['from']}: {$event['text']}\n";
    // Use o ID do evento para evitar repetir ações externas em caso de replay.
});
$client->on('message_receipt', function (array $event) {
    echo "{$event['id']}: {$event['type']}\n";
});
$client->on('reconnect', function (array $event) {
    echo "Reconectando em {$event['delay']}s\n";
});
$client->on('logged_out', function (array $event) {
    echo "Vinculo recusado: {$event['reason']}\n";
});

try {
    $client->connect();
    while ($client->isRunning()) {
        $client->poll(0.5);
        // Quando isConnected() retornar true, sua aplicação pode chamar:
        // $result = $client->sendText('5511999999999', 'Olá');
        // $status = $client->getMessageStatus($result['id']);
    }
} finally {
    $client->disconnect();
}
```

`run()` é uma alternativa ao loop manual e mantém a conexão por tempo indeterminado. `disconnect()` e `stop()` encerram deliberadamente o processo lógico (`stopped`), liberando lock e SQLite. Não desvinculam a conta no celular. Falhas transitórias deixam o cliente em `reconnecting`; `401` e remoção do dispositivo deixam `logged_out`, preservando dados e impedindo loops de autenticação rejeitada.

## Aparelho removido no celular

Nenhuma biblioteca consegue restaurar um vínculo que o WhatsApp removeu. A sessão `default` anterior foi recusada com `401`, e o usuário confirmou que o aparelho não aparecia mais no celular. Ela foi arquivada em `.auth-backups/`; o novo vínculo foi criado e o usuário confirmou a retomada sem QR.

Para uma futura sessão marcada como revogada:

```powershell
composer session:relink -- --session=default
composer worker -- --session=default
```

O primeiro comando arquiva toda a pasta antiga e não sobrescreve vínculos válidos. Depois é necessário escanear o novo QR uma vez. Os backups contêm credenciais privadas e ficam ignorados pelo Git, junto com `.auth`.

## Cobertura atual

- `sendMessage` com texto, mídia, contatos, localização, reações, edição/exclusão, fixação/manutenção, enquetes/votos, eventos/respostas e conteúdo genérico WAProto.
- Conversas individuais PN/LID e grupos, descoberta de aparelhos e fanout para outros aparelhos da própria conta.
- Signal v3 com X3DH, Double Ratchet, `pkmsg`/`msg`, assinaturas, MACs, chaves fora de ordem e proteção contra replay/troca silenciosa de identidade.
- Upload de pré-chaves persistidas antes da publicação, reposição quando o servidor informa estoque baixo, ACKs e recibos.
- Outbox atômica com ciphertext/ID e inbox pendente recuperável.
- Sender Keys de grupos, distribuição autenticada, rotação após alteração de membros/aparelhos e persistência.
- Upload/download integrado de mídia com verificação de MAC/hashes, sidecars, pacotes de figurinhas e limites de tamanho.
- Schema WAProto completo para serializar/decodificar formatos estruturados, incluindo listas, botões, produtos e interativos via `raw`/`data`.

Histórico, app-state, status, listas de transmissão, canais e retry solicitado pelo destinatário possuem módulos próprios, com pré-condições e limites descritos em [PARIDADE.md](PARIDADE.md). Chamadas e mídia nativa são opcionais e ainda não tiveram validação em uma chamada WhatsApp real. O envio de mídia em memória tem limite padrão de 32 MiB; as APIs de stream usam arquivos temporários e memória limitada. Conversão de codecs exige configurar o `MediaProcessor` e os executáveis FFmpeg/ffprobe. Não há API HTTP pública de gerenciamento de sessões; o endpoint MCP opcional tem escopo próprio.

A validação local inclui comunicação Signal/Sender Keys entre partes, reinício do banco, mensagens fora de ordem, replay, adulteração, fanout e ACK, recuperação de callback, reconexão, transferência HTTP simulada e vetores criptográficos independentes. O vínculo e a retomada sem QR foram confirmados pelo usuário, que também relatou funcionamento de mensagens. Em testes posteriores autorizados, foram enviados botões, lista e imagem ao destino informado; os botões de resposta rápida foram confirmados no celular e no navegador após os ajustes de metadados, contexto e payload. Veja [COMPATIBILIDADE-BOTOES.md](COMPATIBILIDADE-BOTOES.md) para os formatos validados e as verificações restantes.

## Aviso de divergência de participantes e retries

Um ACK com `phash` diferente do hash enviado adiciona `participantHashMismatch: true` ao resultado persistido e emite `message_delivery_warning` com `reason: participant_hash_mismatch` e `retryWholeMessage: false`. O ACK continua sendo aceite pelo servidor; não comprova entrega a todos os aparelhos. A próxima publicação consulta os participantes/aparelhos e redistribui as chaves de grupo. A biblioteca não repete a mensagem inteira automaticamente.

Falhas Signal tipadas podem informar um código `error` no recibo de retry e `retryReason` em `message_error`: 1 (sessão ausente), 2 (chave assinada ausente), 3 (ID de prekey ausente), 4 (mensagem inválida), 5 (assinatura inválida), 6 (contador muito futuro) e 7 (MAC inválido). Falhas não classificadas continuam com motivo 0. Isso não autoriza trocar identidades confiadas ou reiniciar ratchets.
