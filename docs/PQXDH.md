# Signal v4 e criptografia híbrida PQXDH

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
