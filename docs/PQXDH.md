# Criptografia pós-quântica: Signal e Noise

O SDK implementa PQXDH para sessões individuais de aparelhos LID: X25519/X3DH, ML-KEM-1024 e Double Ratchet. A adaptação segue o [commit e81eeded da Zapo](https://github.com/vinikjkkj/zapo/commit/e81eededaf21788d022dca9170971db34ce06a69). As sessões Signal v3 continuam disponíveis com o formato clássico.

## Requisitos e ativação

O caminho pós-quântico exige PHP FFI e uma biblioteca OpenSSL 3.5 ou posterior com ML-KEM-1024. Configure `MVO_MLKEM_LIBRARY` com o caminho da biblioteca nativa para o sistema do worker, por exemplo `/opt/mvo/native/libcrypto.so.3` no Linux ou `C:\mvo\native\libcrypto-3-x64.dll` no Windows. Use uma instalação confiável e mantenha suas dependências ao lado da biblioteca. Não substitua a biblioteca global usada pelo PHP ou por outros serviços. Depois de configurar ou atualizar o provedor, reinicie os workers para refazer a descoberta.

Sem essa variável, a descoberta usa `libcrypto.so.3` no Linux e `libcrypto-3-x64.dll` no Windows. Uma biblioteca que não implementa ML-KEM deixa o caminho PQ desabilitado. A extensão OpenSSL do PHP pode continuar usando sua versão existente; as operações KEM usam a biblioteca carregada por FFI. Não há processo Node.js nesse caminho.

As duas propriedades do servidor também precisam estar habilitadas:

| Propriedade | Código | Padrão |
| --- | --- | --- |
| `pq_keys_upload` | 21198 | `false` |
| `pq_1on1_message_enabled` | 24160 | `false` |
| `pq_batch_upload_size` | 21201 | `10` |
| `pq_max_keys_on_server` | 21200 | `200` |

O SDK lê essas propriedades sincronizadas pelo `AbPropsService`; não inventa habilitação para a conta. O upload é limitado a 1.000 chaves por lote e 10.000 no provisionamento, mesmo que o servidor anuncie valores superiores. Em uma conta autenticada, consulte somente o estado público:

```php
$state = $client->message()->postQuantum()->status();
// runtimeSupported, keyUploadEnabled, oneToOneEnabled, migrated
```

Mantenha `poll()` ou `run()` ativo. O primeiro upload pode ocorrer depois da sincronização das propriedades. O preenchimento posterior do pool espera o fim da retomada offline. Ausência de suporte KEM não anuncia `pqsupport`, não envia chaves Kyber e mantém a emissão clássica v3.

O cache das propriedades registra uma assinatura do catálogo reconhecido pela lib. Ao atualizar o catálogo, ou abrir um cache anterior a esse controle, a próxima consulta pede as propriedades completas, sem reaproveitar o hash de delta antigo. Os valores conhecidos e o cache durável são preservados se essa consulta falhar; nenhuma opção é habilitada por essa renovação.

## Sessões, chaves e recuperação

Os ratchets clássicos ficam em `signal.sessions`; os pós-quânticos, em `signal.pq.sessions`. Ambos verificam a mesma identidade confiável em `signal.identities`. O SDK não substitui uma identidade alterada automaticamente. O endereço de transporte continua sendo o JID real: não publique identificadores internos de armazenamento como destinos.

As chaves Kyber ficam em `signal.kyber-prekeys`. A assinatura cobre os 1.568 bytes da chave pública sem prefixo Signal. A chave privada é PKCS#8 opaca; somente a chave pública, a assinatura e o ID vão no protocolo. O estado usa as transações dos backends SQLite, PDO, Redis e Mongo existentes, sem uma nova tabela SQL específica.

O SDK persiste os pares antes do upload, envia `pq_last_resort_key` com `pq_list` e repõe lotes com `op mode="add"`. Notificações `pq_count` agendam trabalho para o loop. Um upload clássico completo invalida a marca de migração PQ e inicia um novo provisionamento posterior. Falhas e ACKs incertos mantêm os pares privados; um lote com resultado incerto não é reapresentado como se nunca tivesse sido usado. Um ACK negativo remove somente o lote recém-gerado.

Chaves de uso único só são consumidas na mesma transação da mensagem autenticada e da sessão persistida. Uma falha de MAC ou de persistência mantém o estado anterior. A chave de último recurso continua reutilizável; até oito gerações recentes são retidas.

O codec lê versões 3 e 4, preserva os bytes recebidos para verificar o MAC e exige os dois campos Kyber quando presentes. O envio usa a versão da sessão selecionada, inclusive depois de restaurá-la. A política de seleção continua obedecendo às propriedades do servidor. Quando qualquer portador `enc` da mensagem declara `session_type="pq"`, os seus portadores Signal usam o escopo PQ, conforme essa versão da Zapo.

O envio PQ não é selecionado para aparelhos da própria conta nem para o aparelho hospedado de ID 99. Em grupos, a distribuição individual de sender keys pode usar PQ; o conteúdo `skmsg` mantém seu protocolo. A distribuição de chaves de sinalização de chamadas continua clássica.

## Retries

Recibos de retry para outra conta podem incluir uma `pqkey` persistida. Uma resposta com chaves válidas renova a sessão apropriada; um bundle sem Kyber volta à sessão clássica. As chaves exatas de um reenvio já preparado são preservadas quando seu resultado é incerto.

A adaptação PHP rejeita uma assinatura Kyber inválida e mantém as sessões anteriores. Não usa esse erro de autenticação como autorização para um downgrade automático. A política existente de recusa de identidades alteradas também permanece ativa.

## Evidências e limites

Os testes decifram os vetores públicos do WhatsApp Web publicados pela Zapo, exercitam mensagens e respostas pelos serviços PHP, reabertura da sessão, adulteração, consumo atômico, uploads, retries e o caminho sem provedor opcional. O backend OpenSSL 3.5 é executado de fato nesses testes quando disponível; o teste falha se `MVO_MLKEM_LIBRARY` aponta para uma instalação configurada que não funciona.

Essas evidências locais não comprovam disponibilidade do recurso em uma conta real nem a resolução de um incidente específico de recebimento. A validação remota exige o provedor no worker, as propriedades da conta e uma mensagem nova recebida pelo WhatsApp.

## Noise pós-quântico da conexão

O [commit 6c90fc8 da Zapo](https://github.com/vinikjkkj/zapo/commit/6c90fc87894f61ea8617f6b72cb9d6781a02a837) adiciona ML-KEM-512 à camada Noise entre o worker e o servidor WhatsApp. Essa opção é independente do PQXDH/ML-KEM-1024 das mensagens: ativar uma não ativa a outra e não depende das propriedades Signal citadas acima. Os dois tamanhos de KEM têm interfaces PHP separadas para impedir seu uso acidental no protocolo errado.

```php
use MVO\WaClient;

$client = new WaClient(
    sessionId: 'cliente-123',
    authDirectory: __DIR__ . '/auth',
    noisePq: 'enable',
);
$client->on('noise_warning', static function (array $event): void {
    error_log($event['code'] . ': ' . $event['message']);
});
$client->connect();
$client->run();
```

| `noisePq` | Comportamento |
| --- | --- |
| `null` (padrão) | Conserva XX/IK/XXfallback clássico, sem carregar o provedor KEM para Noise. |
| `'enable'` | Tenta PQ. Se o handshake PQ falhar, as próximas tentativas usam o clássico até um handshake bem-sucedido. Depois disso, uma nova conexão pode tentar PQ novamente. Sem provedor, segue clássico e avisa uma vez. |
| `'enforce'` | Exige PQ e nunca faz downgrade. Sem provedor ML-KEM-512, `connect()` lança uma exceção antes de abrir qualquer socket. Erros seguem a política normal de reconexão quando aplicável. |

Configure FFI/OpenSSL 3.5+ e `MVO_MLKEM_LIBRARY` conforme os requisitos acima. `noise_warning` entrega `{code, message}`: `pq_unavailable`, `pq_companion` ou `pq_fallback`. No fallback, `type` e `reason` preservam a causa original para diagnóstico. A opção aceita sessões mobile e companions por QR/código. O cliente Web de referência não usa esse handshake PQ; optar por ele em uma sessão companion produz um transporte diferente, informado uma vez pelo aviso. O SDK mantém a verificação obrigatória dos certificados.

O primeiro handshake usa XXkem-FS; uma sessão registrada com as duas chaves estáticas salvas pode usar IKkem-FS. Se o servidor responder com uma chave estática no ServerHello, usa XXkem-FSfallback, ainda pós-quântico. Sem a chave PQ estática, faz XXkem-FS completo, mesmo se houver uma chave X25519 anterior.

A chave efêmera ML-KEM-512 do ServerHello serve somente ao handshake completo. A chave de reconexão vem exclusivamente de `success.attrs.static_pq_key`, base64 canônico com ou sem padding, decodificado em exatamente 800 bytes. Valores inválidos são ignorados e não apagam uma chave válida. Credenciais salvam `serverStaticPqKey` como bytes ao lado de `serverStaticKey`; mudar a chave X25519 descarta a PQ anterior. O contêiner binário de credenciais existente preserva esse campo sem migração SQL. Mantenha o diretório persistente e o lock exclusivo da sessão.

Para transporte personalizado, `sessionFactory` deve retornar uma `NoiseSession` conectada quando PQ for selecionado. `WaClient` aplica a política e as credenciais antes de `start()`. Um `NodeSession` arbitrário é recusado para evitar declarar `enforce` sem poder aplicá-lo. No uso direto, `NoiseSession` aceita `pqMode`, `serverStaticPqKey` e um provedor opcional `kem: MlKem512`; um `pqMode` definido sem provedor falha antes de enviar dados. `noiseKem` em `WaClient` permite injetar um provedor ML-KEM-512 compatível. Nenhum desses controles altera o pareamento ou as preferências de leitura/presença.

Os testes locais com OpenSSL 3.5 real cobrem os três handshakes, tráfego cifrado nos dois sentidos, frames fragmentados/agrupados, reconexão com chave persistida, fallback temporário, falta de provedor, ciphertext adulterado, certificado inválido e encerramento durante o handshake. A CI nativa exige esses testes sem skips; a suíte clássica verifica que o caminho padrão e o PQXDH de mensagens continuam funcionando. Isso não constitui homologação com os servidores ou aplicativos reais do WhatsApp.

### Homologação em conta real (2026-12-11)

Uma conta Business conectada por QR autenticou em `enforce` com XXkem-FS e, usando a chave estática PQ recebida no primeiro login, reconectou com IKkem-FS. Quatro mensagens de teste entre contas controladas foram recebidas nos dois sentidos pela API, com entrega dos webhooks em HTTP 2xx. A identidade e o vínculo foram preservados. Cada conexão foi observada por cerca de meio minuto; essa observação não comprova estabilidade prolongada nem disponibilidade em todas as contas. O fallback continua coberto pelos testes locais.

O encerramento controlado também revelou que `stream_select()` interrompido por sinal POSIX era tratado como erro de rede. A leitura agora devolve o controle ao loop sem desconectar o socket em EINTR; os demais erros continuam falhando. Um teste Linux com sinal real verifica a interrupção e a leitura seguinte no mesmo socket.
