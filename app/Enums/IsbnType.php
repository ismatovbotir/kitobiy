<?php

namespace App\Enums;

/**
 * Why an ISBN is printed in a book. A book may carry several, and in real data
 * one ISBN is sometimes printed in different books, so none of them is unique.
 */
enum IsbnType: string
{
    /** The book's own ISBN (the one on the barcode). */
    case Own = 'own';

    /** The ISBN of the whole multi-volume set the book belongs to. */
    case Set = 'set';

    /** The ISBN of one volume, printed in a set's book. */
    case Volume = 'volume';

    /** The ISBN given by a second publisher of the same book. */
    case CoPublisher = 'co_publisher';

    public function label(): string
    {
        return match ($this) {
            self::Own => __('ISBN'),
            self::Set => __('ISBN of the set'),
            self::Volume => __('ISBN of a volume'),
            self::CoPublisher => __('ISBN of the co-publisher'),
        };
    }
}
