# Compatibilidade e confiabilidade: revisão whatsmeow

Revisão de 7 de dezembro de 2026. Implementações PHP selecionadas a partir da análise de 49 PRs abertos e 14 correções incorporadas recentemente no projeto de referência. As fontes PHP e os contratos desta revisão determinam o comportamento disponível; um PR aberto não é garantia de interoperabilidade.

| Referência | Aplicação no PHP |
|---|---|
| [#1313](https://github.com/tulir/whatsmeow/pull/1313) | Backoff 429 persistido por coleção AppState; preserva mutações e outras coleções. |
| [#1338](https://github.com/tulir/whatsmeow/pull/1338) | Falha de integridade de mídia encerra download em memória e streaming. |
| [#1345](https://github.com/tulir/whatsmeow/pull/1345) | Evento estrito e deduplicado de troca de número, sem mesclar pessoas ou sessões. |
| [#1190](https://github.com/tulir/whatsmeow/pull/1190) | Diagnóstico de phash divergente e redistribuição na próxima publicação, sem repetir o envio inteiro. |
| [#998](https://github.com/tulir/whatsmeow/pull/998), [#1163](https://github.com/tulir/whatsmeow/pull/1163) | Pedidos de entrada e aprendizado de PN/LID comprovados pelo servidor. |
| [#1104](https://github.com/tulir/whatsmeow/pull/1104) | Fachada somente de leitura para cotas e restrição temporária de alcance. |
| [#1299](https://github.com/tulir/whatsmeow/pull/1299) | Usernames em mensagens, recibos, eventos de grupo, alterações MEX e metadados de chamadas. |
| [#956](https://github.com/tulir/whatsmeow/pull/956) | Motivos de retry tipados no ponto de falha criptográfica. |
| [#1352](https://github.com/tulir/whatsmeow/pull/1352) | Diagnóstico de upload limitado a metadados seguros, sem copiar o corpo privado. |
| [#1379](https://github.com/tulir/whatsmeow/pull/1379) | Chat geral solicitado por padrão para comunidade; preserva ausência dos nós de grupo comum. |
| [#1307](https://github.com/tulir/whatsmeow/pull/1307) | Regressão local de aparelhos hospedados 99 em ambos os namespaces. O PHP já normaliza consistentemente envio/recepção; nenhuma migração criptográfica foi necessária. |
| [#1343](https://github.com/tulir/whatsmeow/pull/1343), [#1353](https://github.com/tulir/whatsmeow/pull/1353), [#1337](https://github.com/tulir/whatsmeow/pull/1337) | Prazo absoluto de escrita e regressões TCP locais para peer sem leitura e EOF no upgrade; corridas entre goroutines não são copiadas para o loop PHP. |

## Uso e limites

Os contratos estão nos guias de [serviços](SERVICOS.md), [AppState](APPSTATE.md), [mensagens](MENSAGENS.md), [mídia](MIDIA.md), [identidades](IDENTIDADES.md), [comunidades](COMUNIDADES.md) e [chamadas](VOIP-GRUPOS.md). Nenhuma operação desta revisão altera a política de leitura automática das instâncias.

Recursos já presentes, como RSVP, interativos, grupos ocultos, edições de canais e imutabilidade de chaves AppState, permanecem cobertos pelas suítes existentes. Muse/WASA, substituições completas de VoIP, desativação de Signal e caches especulativos de ratchets não foram incorporados. São mudanças com pré-condições próprias ou sem benefício demonstrado para esta arquitetura. A consulta PN em lote já existe no serviço de perfil; não foi criado outro índice de armazenamento.

Os testes exercitam criptografia real com pares simulados, falhas HTTP/TCP, persistência, reconexão, contratos e isolamento da API. Não substituem uma homologação em contas reais. As novas consultas MEX podem ser recusadas ou não estar habilitadas para determinada conta; o retorno parcial preserva essa incerteza.
