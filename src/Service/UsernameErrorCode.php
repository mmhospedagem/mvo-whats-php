<?php
declare(strict_types=1);
namespace MVO\Service;

/** Codes exposed by ServiceException::serverCode. */
enum UsernameErrorCode: string
{
    case NOT_AVAILABLE = '40601';
    case SET_OVER_LIMIT = '40602';
    case CHANGE_BLOCKED = '40603';
    case KEY_REQUESTOR_RATE_LIMITED = '42901';
    case KEY_REQUESTEE_RATE_LIMITED = '42902';
}
