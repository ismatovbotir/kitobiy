<?php

namespace App\Enums;

/**
 * Which side or page of a book a photo shows.
 */
enum BookPhotoKind: string
{
    case Cover = 'cover';

    /** The back cover, usually with the ISBN barcode. */
    case Back = 'back';

    /** The page with the publisher, year, ISBN and classification (выходные данные). */
    case Imprint = 'imprint';

    case TitlePage = 'title_page';

    /** A page of the table of contents (mundarija). */
    case Contents = 'contents';

    /** Not known yet (sent before it was sorted) or not a book page. */
    case Other = 'other';

    public function label(): string
    {
        return match ($this) {
            self::Cover => __('Front cover'),
            self::Back => __('Back cover'),
            self::Imprint => __('Imprint page'),
            self::TitlePage => __('Title page'),
            self::Contents => __('Contents'),
            self::Other => __('Other photo'),
        };
    }
}
