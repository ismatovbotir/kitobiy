<?php

namespace App\Enums;

/**
 * The steps of adding a book by photos, the same on the website and in the bot.
 */
enum BookIntakeStatus: string
{
    /** The user is still sending photos. */
    case Collecting = 'collecting';

    /** All photos are in; waiting for the background reader. */
    case Queued = 'queued';

    /** The background reader is reading the photos. */
    case Reading = 'reading';

    /** Read; the user answers questions about missing or uncertain details. */
    case Asking = 'asking';

    /** Ready for the user to check and add. */
    case Draft = 'draft';

    /** Added: a copy is in the user's library. */
    case Added = 'added';

    case Cancelled = 'cancelled';

    /** Reading did not work; the user may fill the book in by hand. */
    case Failed = 'failed';

    /**
     * Whether the user can still finish the book.
     */
    public function isOpen(): bool
    {
        return ! in_array($this, [self::Added, self::Cancelled, self::Failed], true);
    }

    public function label(): string
    {
        return match ($this) {
            self::Collecting => __('Waiting for photos'),
            self::Queued, self::Reading => __('Reading'),
            self::Asking => __('Waiting for your answers'),
            self::Draft => __('Ready to check'),
            self::Added => __('Added'),
            self::Cancelled => __('Cancelled'),
            self::Failed => __('Could not read'),
        };
    }
}
