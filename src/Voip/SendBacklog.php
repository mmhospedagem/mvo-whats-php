<?php
declare(strict_types=1);
namespace MVO\Voip;

/** Optional send-side queue measurement for a data channel or relay transport. */
interface SendBacklog
{
    /** Bytes accepted by the selected transport but not yet sent. */
    public function sendBacklog():int;
}
