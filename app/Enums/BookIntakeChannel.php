<?php

namespace App\Enums;

/**
 * Where a book was sent in by photos.
 */
enum BookIntakeChannel: string
{
    case Web = 'web';
    case Telegram = 'telegram';
}
