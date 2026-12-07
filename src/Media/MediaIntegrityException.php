<?php
declare(strict_types=1);
namespace MVO\Media;

/** Authentication/integrity failure is terminal, regardless of alternate download hosts. */
final class MediaIntegrityException extends \UnexpectedValueException {}
