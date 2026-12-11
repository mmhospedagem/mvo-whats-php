<?php
declare(strict_types=1);
namespace MVO\Tests;

use PHPUnit\Framework\TestCase;
use MVO\Message\{AddonCrypto,ContentBuilder,ContentDecoder};

final class AddonCryptoTest extends TestCase
{
    public function testParentOwnershipUsesBothRelativeFromMeFlagsAndGroupParticipants():void
    {
        $own=['111@lid','5511000000000@s.whatsapp.net'];
        foreach([false,true]as$targetFromMe)foreach([false,true]as$addonFromMe){
            self::assertSame($targetFromMe===$addonFromMe,AddonCrypto::isParentOurs(
                ['fromMe'=>$targetFromMe],$addonFromMe,false,$own));
        }
        self::assertTrue(AddonCrypto::isParentOurs([],false,false,$own));
        foreach([
            [true,true,null,true],[true,false,'111@lid',false],
            [false,false,'111:7@lid',true],[false,true,'5511000000000:2@s.whatsapp.net',true],
            [false,false,'222@lid',false],[false,true,'222@lid',false],
            [false,false,'',false],[false,false,null,false],[false,false,'bad jid',false],
        ]as[$target,$addon,$participant,$expected]){
            self::assertSame($expected,AddonCrypto::isParentOurs(
                ['fromMe'=>$target,'participant'=>$participant],$addon,true,$own));
        }
    }

    public function testOwnSenderPairsAreAppendedWithoutChangingOrDuplicatingExistingPairs():void
    {
        $peer=['222@lid','5522000000000@s.whatsapp.net'];$own=['111@lid','5511000000000@s.whatsapp.net'];
        $base=AddonCrypto::senderPairs($peer,$own);
        self::assertSame([[$peer[0],$own[0]],[$peer[1],$own[1]]],$base);
        self::assertSame([...$base,[$own[0],$own[0]],[$own[1],$own[1]]],AddonCrypto::senderPairs($peer,$own,$own,$own));
        self::assertSame(AddonCrypto::senderPairs($own,$own),AddonCrypto::senderPairs($own,$own,$own,$own));
        self::assertSame([[$peer[0],$peer[0]],[$own[0],$peer[0]]],AddonCrypto::senderPairs([$peer[0]],$peer,[$own[0]]));
        self::assertSame($base,AddonCrypto::senderPairs($peer,$own,[],[]));
        self::assertSame($base,AddonCrypto::senderPairs($peer,$own,['100@g.us','status@broadcast'],[]));
    }

    public function testCiphertextMatchesIndependentPythonCryptographyVector(): void
    {
        $v = json_decode(file_get_contents(dirname(__DIR__).'/fixtures/addon-crypto.json'),true,512,JSON_THROW_ON_ERROR);
        $secret = hex2bin($v['secret']); $iv = hex2bin($v['iv']); $plain = hex2bin($v['plaintext']);
        self::assertSame($v['key'],bin2hex(AddonCrypto::key($secret,$v['parentId'],$v['author'],$v['sender'],$v['type'])));
        $encrypted = AddonCrypto::encrypt($secret,$v['parentId'],$v['author'],$v['sender'],$v['type'],$plain,$iv);
        self::assertSame($v['ciphertext'],bin2hex($encrypted['encPayload']));
        self::assertSame($plain,AddonCrypto::decrypt($secret,$v['parentId'],$v['author'],$v['sender'],$v['type'],$encrypted['encPayload'],$iv));
    }

    public function testWrongSenderParentAndUseCaseCannotAuthenticate(): void
    {
        $secret = str_repeat('s',32); $cipher = AddonCrypto::encrypt($secret,'PARENT','author@lid','voter@lid','Poll Vote','payload');
        foreach ([['OTHER','author@lid','voter@lid','Poll Vote'],['PARENT','other@lid','voter@lid','Poll Vote'],['PARENT','author@lid','other@lid','Poll Vote'],['PARENT','author@lid','voter@lid','Event Response']] as [$parent,$author,$sender,$type]) {
            try { AddonCrypto::decrypt($secret,$parent,$author,$sender,$type,$cipher['encPayload'],$cipher['encIv']); self::fail('Accepted wrong addon identity'); }
            catch (\UnexpectedValueException $e) { self::assertSame('Addon authentication failed',$e->getMessage()); }
        }
    }

    public function testBuiltPollVoteAndEventResponseDecryptToTheirActualPayloads(): void
    {
        $parent = ['id'=>'PARENT','fromMe'=>false,'authorJid'=>'123:4@lid','messageSecret'=>str_repeat('s',32)];
        foreach ([
            ['type'=>'poll-vote','poll'=>$parent,'selectedOptionNames'=>['A','B']],
            ['type'=>'event-response','event'=>$parent,'response'=>'maybe','extraGuestCount'=>2],
        ] as $content) {
            $built = ContentBuilder::build($content,'456@lid',['meJid'=>'456:2@lid','outgoingId'=>'OUT','nowMs'=>1000]);
            $decoded = ContentDecoder::decode($built['bytes']); $addon = $decoded['encryptedAddon'];
            self::assertSame($content['type'],$addon['kind']);
            $plain = AddonCrypto::decrypt($parent['messageSecret'],'PARENT','123@lid','456@lid',$addon['modificationType'],$addon['encPayload'],$addon['encIv']);
            $body = AddonCrypto::decodePlaintext($addon['kind'],$plain);
            if ($content['type'] === 'poll-vote') self::assertSame([hash('sha256','A',true),hash('sha256','B',true)],$body['selectedOptions']);
            else self::assertSame(['response'=>3,'timestampMs'=>1000,'extraGuestCount'=>2],$body);
        }
    }

    public function testMalformedSecretAndIvAreRejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        AddonCrypto::encrypt('short','PARENT','a@lid','b@lid','Poll Vote','payload');
    }

    public function testAdditionalSenderPairsKeepStoredPairsAndCanAuthenticateMixedPnLidIdentities():void
    {
        $secret=str_repeat('s',32);$parents=['peer@lid'];$senders=['sender@lid'];
        $extra=[['own:4@s.whatsapp.net','sender:2@lid'],['own@s.whatsapp.net','sender@lid']];
        foreach([['peer@lid','sender@lid'],['own@s.whatsapp.net','sender@lid']]as[$author,$sender]){
            $cipher=AddonCrypto::encrypt($secret,'PARENT',$author,$sender,'Poll Vote','payload');
            self::assertSame('payload',AddonCrypto::decryptWithSenderFallback($secret,'PARENT',$parents,$senders,'Poll Vote',$cipher['encPayload'],$cipher['encIv'],$extra));
        }
    }
    public function testAdditionalCandidatesCannotBypassASecretMismatch():void
    {
        $cipher=AddonCrypto::encrypt(str_repeat('s',32),'PARENT','own@lid','sender@lid','Poll Vote','payload');
        $this->expectException(\UnexpectedValueException::class);
        AddonCrypto::decryptWithSenderFallback(str_repeat('x',32),'PARENT',['peer@lid'],['sender@lid'],'Poll Vote',$cipher['encPayload'],$cipher['encIv'],[['own@lid','sender@lid']]);
    }
    public function testAdditionalCandidatesStillExcludeGroupAuthors():void
    {
        $secret=str_repeat('s',32);$cipher=AddonCrypto::encrypt($secret,'PARENT','123@g.us','sender@lid','Poll Vote','payload');
        $this->expectException(\UnexpectedValueException::class);
        AddonCrypto::decryptWithSenderFallback($secret,'PARENT',['peer@lid'],['sender@lid'],'Poll Vote',$cipher['encPayload'],$cipher['encIv'],[['123@g.us','sender@lid']]);
    }
    public function testMalformedAdditionalPairsAreRejectedExplicitly():void
    {
        $this->expectException(\InvalidArgumentException::class);
        AddonCrypto::decryptWithSenderFallback(str_repeat('s',32),'PARENT',['peer@lid'],['sender@lid'],'Poll Vote',str_repeat('c',16),str_repeat('i',12),[['incomplete@lid']]);
    }

    public function testSenderFallbackAuthenticatesLidOrPhoneIdentityAndExcludesChatJids(): void
    {
        $secret = str_repeat('s',32);
        $parents = ['123@g.us','111@s.whatsapp.net','999:2@lid'];
        $senders = ['123@g.us','222@s.whatsapp.net','888:3@lid'];
        self::assertSame([['999@lid','888@lid'],['111@s.whatsapp.net','222@s.whatsapp.net']],AddonCrypto::senderPairs($parents,$senders));
        foreach ([['999@lid','888@lid'],['111@s.whatsapp.net','222@s.whatsapp.net']] as [$author,$sender]) {
            $cipher = AddonCrypto::encrypt($secret,'PARENT',$author,$sender,'Poll Vote','payload');
            self::assertSame('payload',AddonCrypto::decryptWithSenderFallback($secret,'PARENT',$parents,$senders,'Poll Vote',$cipher['encPayload'],$cipher['encIv']));
        }
    }
}
