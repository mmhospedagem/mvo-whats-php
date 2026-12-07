<?php
declare(strict_types=1);
namespace MVO\Media;

/** Bounded diagnostics: never include server text, media tokens or URLs with credentials. */
final class MediaUploadException extends \RuntimeException
{
    public readonly ?int $serverCode;
    public readonly string $responseKind;
    public readonly int $responseBytes;
    public readonly bool $bodyTruncated;

    public function __construct(public readonly int $httpStatus,public readonly string $host,string $body)
    {
        $this->responseBytes=strlen($body);$this->bodyTruncated=$this->responseBytes>1024;
        $data=$this->bodyTruncated?null:json_decode($body,true,8);
        $code=is_array($data)?($data['error']['code']??$data['code']??null):null;
        $this->serverCode=is_int($code)&&$code>=0?$code:null;
        $this->responseKind=is_array($data)?'json':($body===''?'empty':'unstructured');
        parent::__construct('Media upload failed with HTTP '.$httpStatus.' (host '.$host.', response '.$this->responseKind.', bytes '.$this->responseBytes.($this->serverCode===null?'':', server code '.$this->serverCode).')');
    }
}
