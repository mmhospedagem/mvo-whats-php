<?php
declare(strict_types=1);
namespace MVO\Tests;

use MVO\Message\ContentBuilder;
use MVO\Protocol\{BinaryCodec,BinaryNode};
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class PaymentStanzaCompatibilityTest extends TestCase
{
    public static function payments():iterable
    {
        foreach (['review_and_pay'=>'order_details','payment_info'=>'payment_info'] as $button=>$flow) {
            foreach ([false,true] as $primary) yield $button.($primary?' primary':' linked')=>[$button,$flow,$primary];
        }
    }

    /** Golden wire shape from Zapo buildButtonAddonNode and Baileys getBizNodeForMessage.
     * A successful ACK or an own-device rendering does not validate a receiver's parser. */
    #[DataProvider('payments')]
    public function testPaymentFlowIsDiscoverableAfterBinaryStanzaRoundTrip(string $button,string $flow,bool $primary):void
    {
        $params=json_encode(['reference_id'=>'TEST_PAYMENT','type'=>'digital-goods','payment_type'=>'br',
            'currency'=>'BRL','total_amount'=>['value'=>14580,'offset'=>100],
            'payment_settings'=>[['type'=>'payment_link','payment_link'=>['uri'=>'https://example.com/pay/test']]],
            'order'=>['status'=>'pending','items'=>[['retailer_id'=>'TEST_ITEM','name'=>'Serviço de teste',
                'amount'=>['value'=>14580,'offset'=>100],'quantity'=>1]],'subtotal'=>['value'=>14580,'offset'=>100]]],JSON_THROW_ON_ERROR);
        $interactive=['header'=>['hasMediaAttachment'=>true,'documentMessage'=>['mimetype'=>'application/pdf',
            'fileName'=>'Boleto de teste.pdf','fileLength'=>64,'mediaKey'=>str_repeat('k',32),
            'fileSha256'=>str_repeat('h',32),'fileEncSha256'=>str_repeat('e',32),'directPath'=>'/test-document']],
            'body'=>['text'=>'Cobrança de teste'],
            'nativeFlowMessage'=>['messageVersion'=>1,'messageParamsJson'=>'{"bottom_sheet":{"in_thread_buttons_limit":4,"divider_indices":[]}}',
                'buttons'=>[['name'=>$button,'buttonParamsJson'=>$params]]]];
        $built=ContentBuilder::build(['type'=>'raw','message'=>['interactiveMessage'=>$interactive]],
            '5511999999999@s.whatsapp.net',['nowMs'=>1797339600000,'senderIsPrimary'=>$primary]);
        $codec=new BinaryCodec();
        $stanza=$codec->decode($codec->encode(new BinaryNode('message',['to'=>'5511999999999@s.whatsapp.net',...$built['attrs']],
            [...$built['companionNodes'],new BinaryNode('enc',['v'=>'2','type'=>'msg'],'synthetic-ciphertext')])));
        $biz=$stanza->child('biz');
        self::assertNotNull($biz);
        self::assertSame([],$biz->attrs);
        self::assertSame(['type'=>'native_flow','v'=>'1'],$biz->child('interactive')?->attrs);
        self::assertSame(['name'=>$flow],$biz->child('interactive')?->child('native_flow')?->attrs);
        self::assertSame($interactive,$built['proto']['interactiveMessage']);
        self::assertSame($flow,$built['buttonAddonKind']);
        self::assertSame('false',$stanza->attrs['device_fanout']);
        self::assertSame('synthetic-ciphertext',$stanza->child('enc')?->content);
    }
}
