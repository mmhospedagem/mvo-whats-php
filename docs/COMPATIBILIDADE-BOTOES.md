# Botões no celular e no navegador

**Correção confirmada no navegador em 14/10/2026.** Após ajustar os metadados, preservar o contexto dos aparelhos da conta e remover a versão forçada do payload, o usuário confirmou que os botões apareceram no Web. O funcionamento no celular já havia sido confirmado. O ACK do servidor continua significando aceitação do envio; a exibição foi validada pelo usuário.

Foram testados, com autorização para o mesmo destinatário:

| Formato | Resultado informado no navegador |
|---|---|
| `buttonsMessage` legado | Aviso para acessar pelo celular |
| `interactiveMessage.nativeFlowMessage` com `quick_reply` | Mesmo aviso |
| Native flow dentro de `documentWithCaptionMessage` | Mesmo aviso |
| Envelope anterior com a marcação `bot/biz_bot` | Mesmo aviso |
| Metadados de compatibilidade com o payload anterior forçando `messageVersion=3` | Mesmo aviso |
| Metadados de compatibilidade, contexto preservado e payload sem versão forçada | Botões exibidos; confirmado pelo usuário |

A validação real cobre as respostas rápidas “Confirmar / Ajuda” na conta e no navegador testados. Pagamentos, carrosséis, fluxos especiais e respostas estruturadas têm testes locais das estruturas portadas; não foram todos enviados a contas reais. A confirmação obtida não é uma garantia universal para qualquer versão de cliente ou modalidade comercial.

## Metadados e envelopes

O envio combina os metadados do stanza com o contexto destinado aos outros aparelhos da conta:

- Mensagens `interactiveMessage` geralmente recebem `device_fanout=false` no stanza. Uma mensagem com um único botão `cta_copy` usa a distribuição padrão e o companion `mixed` versão 9, com `quality_control` identificado como envio de terceiros. O identificador é gerado para cada envio e preservado em um retry do mesmo stanza. [Referência do WhatsMeow](https://github.com/tulir/whatsmeow/pull/1235)
- Botões comuns, legados e carrosséis recebem `biz` com `actual_actors=2`, `host_storage=2` e `privacy_mode_ts` em segundos, além do native flow `mixed` versão 9.
- Pagamentos usam um único `biz` com `interactive` (`type=native_flow`, `v=1`) e `native_flow.name=order_details` para `review_and_pay`, ou `payment_info` para a ação homônima, sem versão forçada no nome; a ação `send_location` usa um único nó `biz`, com `interactive` versão 1 e `native_flow` de nome `location_request_message`, sem versão forçada e sem `quality_control`. O Android aceita esse alias da mensagem para o botão `send_location`; o teste real recebeu recibos de entrega após essa troca. Os demais fluxos especiais mantêm sua estrutura própria.
- Listas mantêm `type=media` e `enc.mediatype=list` também em conversas individuais; respostas de botões/listas recebem os companions correspondentes.
- O contexto `MessageContextInfo` é preservado dentro e fora do envelope `deviceSentMessage` destinado aos outros aparelhos da própria conta. Mensagens interativas recebem um segredo de 32 bytes, persistido com a outbox.
- O helper de respostas rápidas usa um payload mínimo, sem forçar `messageVersion=3` nem `messageParamsJson` vazio. A API `raw` permite campos adicionais quando necessários.

Os metadados, timestamp, ID e ciphertext são gravados juntos antes do envio. `retryMessage($id)` repete o nó original, sem recalcular os metadados nem avançar o ratchet novamente.

Em 18/12/2026, o teste controlado de `cta_copy` confirmou a exibição no celular e a cópia de um valor fictício. O envio passou por uma sessão vinculada.

## Cobranças e pagamentos (15/12/2026)

Foram observadas cobranças com PDF exibidas no Android remetente e como conteúdo incompatível no iPhone destinatário. A inspeção dos três stanzas persistidos mostrou somente `biz.native_flow_name=order_details`. A revisão substitui essa forma abreviada pelo envelope aninhado usado nas implementações atuais de [Zapo](https://github.com/vinikjkkj/zapo/blob/bcc917ef6d396bcf356e69d19ac8f1ee5bdceb23/src/transport/node/builders/message.ts) e [Baileys](https://github.com/WhiskeySockets/Baileys/blob/5224ba56b576a98435b1e8c5195a85aa5d22897d/packages/baileys/src/Utils/interactive-messages.ts).

A mudança fica limitada a `review_and_pay` e `payment_info`. Valores, itens, Pix, boleto, link, PDF, JSON e versão do conteúdo são preservados. Quatro testes de formato falhavam antes da correção e passaram depois dela; testes Signal verificam o conteúdo no destinatário e no aparelho próprio e o retry com os mesmos bytes. Os demais formatos de botão mantêm seus envelopes existentes.

Essas evidências confirmam a diferença de protocolo e a correção local. A confirmação de exibição no iPhone exige uma mensagem nova no aparelho afetado. O retorno `server_ack` e a renderização no aparelho do remetente não substituem essa homologação. Mensagens já aceitas não são reenviadas automaticamente.

## API de botões

`type=buttons` converte o corpo de botões para `interactiveMessage/nativeFlowMessage`, mantendo os IDs, rótulos, texto, rodapé, contexto e cabeçalho preparado. Os botões de resposta usam `quick_reply` e JSON com `display_text`/`id`. O envio usa os metadados descritos acima.

```php
$content = [
    'type'=>'buttons',
    'data'=>[
        'contentText'=>'Escolha uma opção:',
        'footerText'=>'Atendimento',
        'buttons'=>[
            ['buttonId'=>'confirmar', 'buttonText'=>['displayText'=>'Confirmar']],
            ['buttonId'=>'ajuda', 'buttonText'=>['displayText'=>'Ajuda']],
        ],
    ],
];
$client->sendMessage($to, $content);
```

Se precisar enviar exatamente `buttonsMessage`, use `type=legacy-buttons` com o mesmo corpo ou `type=raw` com `message.buttonsMessage`. Os campos Protobuf legados permanecem disponíveis.

## Menu em texto

Para uma conversa que precise ser legível sem renderização de botões, selecione explicitamente `buttonMode=text`:

```php
$client->sendMessage($to, [...$content, 'buttonMode'=>'text']);
```

Isso envia uma mensagem de texto comum:

```text
Escolha uma opção:

1. Confirmar
2. Ajuda

Responda com o número da opção.

Atendimento
```

As respostas serão texto (`1` ou `2`), não cliques nem IDs de botão; a aplicação deve associar o número à opção. A biblioteca não envia uma segunda mensagem automaticamente nem tenta identificar a plataforma de cada aparelho. Cabeçalhos de mídia e ações como abrir URL são rejeitados nesse modo para evitar perder sua função silenciosamente. Citações e menções continuam preservadas.

Teste pelo terminal, substituindo o destino:

```powershell
composer message:send -- --session=default --to=5511999999999 --payload-file=examples/payloads/test-buttons-text.json
```

O exemplo que foi validado no navegador está em `examples/payloads/test-buttons-web.json`. Reinicie um worker já aberto para carregar o código novo; a sessão continua válida.

## Validação e avisos

A confirmação de exibição cobre a combinação final descrita acima. Os envelopes anteriores da tabela não resolveram o caso observado e não são apresentados como alternativas validadas para Web. As atribuições e licenças dos componentes estão em [THIRD_PARTY_NOTICES.md](../THIRD_PARTY_NOTICES.md). O runtime permanece exclusivamente PHP.

## Listas, respostas e botões estruturados

A revisão adapta os pontos úteis do [Baileys PR #3031](https://github.com/WhiskeySockets/Baileys/pull/3031), fixados no commit `1c7724d094f1584537c1ebaad99853b588a03a10`. O mapeamento de listas por tipo está disponível somente por opção explícita `listCompanionMode=by-type`: `SINGLE_SELECT`/1 usa `single_select`, `PRODUCT_LIST`/2 usa `product_list`. O envio padrão preserva `product_list` no companion por compatibilidade com sessões QR, sem mudar o `listType` do payload. Respostas com `interactiveResponseMessage.nativeFlowResponseMessage.name` também recebem `enc.native_flow_name`, inclusive nos retries autorizados para um aparelho específico. O retry mantém companions e ciphertext preparado quando o resultado é incerto.

O envelope atual de botões/carrosséis e a omissão de versão forçada são preservados. Estas correções foram testadas por serialização e pares Signal locais; não constituem nova homologação visual em Web, Android ou iOS.

`ButtonsBuilder::build($body)` aceita, além do formato legado, botões estruturados `quick_reply`, `cta_url`, `cta_call`, `cta_copy`, `single_select` e `send_location`. Também aceita `{name, params}` ou `{name, buttonParamsJson}` como escape explícito para outros fluxos. `NativeFlowButton::build($button)` constrói um botão isolado. Os nomes camelCase do autor são convertidos aos campos nativos correspondentes.

```php
use MVO\Message\ButtonsBuilder;

$body = ['contentText' => 'Escolha uma ação:', 'buttons' => [
    ['type' => 'cta_url', 'text' => 'Abrir site', 'url' => 'https://example.com'],
    ['type' => 'cta_copy', 'text' => 'Copiar código', 'code' => '001234'],
    ['type' => 'cta_call', 'text' => 'Ligar', 'phoneNumber' => '+5511999999999'],
]];
$warnings = ButtonsBuilder::diagnostics($body);
// A aplicação decide como apresentar os avisos antes de enviar no seu loop.
$content = ['type' => 'buttons', 'data' => $body];
```

Os diagnósticos têm `code`, `count`, `limit` e `message`, sem expor IDs ou códigos dos botões. `mixed_button_groups` sinaliza mistura de respostas rápidas com outras ações; `button_count_exceeded` sinaliza mais de 10 respostas rápidas ou 3 outras ações. São avisos de compatibilidade, sem bloqueio novo do payload legado/raw pelo SDK. Conteúdo estruturalmente inválido continua sendo recusado antes do envio. `NativeFlowButton::diagnostics($nativeButtons)` também pode verificar os botões nativos de um cartão já preparado. A API REST mantém validação estrita dessas combinações.

`single_select` usa `title` e `sections`, cada seção com `rows` de `id`, `title`, `description`/`header` opcionais; `highlightLabel` é opcional na seção. O helper limita o autor a 100 seções e 100 linhas no total, sem IDs de linha repetidos. Textos de botão têm até 80 bytes, IDs/códigos até 256 bytes e parâmetros JSON até 256 KiB. Esses limites locais não garantem renderização. `send_location` permite `text` opcional. As ações de abrir URL, copiar e ligar não garantem o recebimento de um clique: o helper de resposta só interpreta os eventos que o cliente efetivamente envia.

O exemplo de envio estruturado está em `examples/payloads/test-buttons-structured.json`.

## Ler respostas recebidas

`ContentDecoder::interactiveResponse($message)` e `InteractiveResponse::parse($message)` aceitam WAProto.Message com wrappers ou WebMessageInfo. O retorno é `null` para outros conteúdos. Para respostas, retornam `type` (`buttons`, `list`, `template`, `native_flow`), `id`, `text`, `quotedId`, `quotedParticipant` e `quotedRemoteJid`; campos ausentes são `null`. IDs permanecem strings, inclusive `"0"` e zeros à esquerda.

Respostas de lista incluem `title` e `description`; templates incluem `index` e `carouselCardIndex`, preservando zero. Native flows incluem `name`, `version`, `paramsJson` e `params`. JSON válido é decodificado até 256 KiB/profundidade 32, com objetos preservados e inteiros grandes como strings. JSON inválido ou acima dos limites mantém `paramsJson` original e `params=null`; não são inventados IDs numéricos. `params` pode ser objeto, lista, escalar ou null. Os parsers existentes `flowResponse()` e `formResponse()` continuam separados.

```php
use MVO\Message\ContentDecoder;

$client->on('message', function (array $event): void {
    $reply = $event['interactiveResponse']
        ?? ContentDecoder::interactiveResponse($event['proto'] ?? []);
    if ($reply !== null) {
        // Enfileire a ação no loop externo, usando $reply['id'] e $reply['quotedId'].
        // O clique é dado recebido; a autorização da ação pertence à aplicação.
    }
});
```

`MessageCodec::decode()` inclui `interactiveResponse`. Eventos `message`, inclusive replays após falha do listener, e projeções de histórico recompõem o helper a partir do protobuf persistido; não gravam objetos JSON no codec binário de eventos. Os dados brutos permanecem disponíveis.

## Compatibilidade de listas em sessões conectadas por QR

Em 08/12/2026, a comparação dos registros de uma sessão real confirmou listas `listType=1` com companion `product_list` entregues/lidas e listas equivalentes com companion `single_select` recusadas pelo WhatsApp com código 405 após a atualização. O modo padrão foi restaurado para `compatibility`: o companion usa `type=product_list` e `v=2`; corpo, IDs, seções e `listType` original são preservados. Não é convertido para um menu de botões ou outro tipo de resposta.

`ContentBuilder::build($content, $to, ['listCompanionMode' => 'by-type'])` e o quarto argumento de `InteractiveStanza::build($proto, $timestamp, $isPrimary, 'by-type')` permitem o mapeamento experimental por tipo. Esse opt-in precisa de homologação na conta de destino e não é o padrão da API. JSON/protobuf e testes Signal locais não detectam sozinhos a política de aceitação do servidor. Os comandos já recusados permanecem recusados; a correção não os reenvia automaticamente.
