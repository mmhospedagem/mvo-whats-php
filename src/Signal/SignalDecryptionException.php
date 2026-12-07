<?php
declare(strict_types=1);
namespace MVO\Signal;

/** Protocol retry codes are carried by the originating failure, never guessed from error text. */
final class SignalDecryptionException extends \UnexpectedValueException
{
    public const NO_SESSION=1, INVALID_KEY=2, INVALID_KEY_ID=3, INVALID_MESSAGE=4,
        INVALID_SIGNATURE=5, FUTURE_MESSAGE=6, BAD_MAC=7;
    public function __construct(string $message,public readonly int $retryReason){parent::__construct($message);}
}
