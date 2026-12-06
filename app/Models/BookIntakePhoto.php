<?php

namespace App\Models;

use App\Enums\BookPhotoKind;
use Database\Factories\BookIntakePhotoFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A photo of a book side or page. The image itself stays in Telegram (the admin
 * group); only its file ids are kept, and they work only with our bot.
 */
#[Fillable(['kind', 'position', 'file_id', 'file_unique_id', 'processed_file_id', 'width', 'height'])]
class BookIntakePhoto extends Model
{
    /** @use HasFactory<BookIntakePhotoFactory> */
    use HasFactory;

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'kind' => BookPhotoKind::class,
            'position' => 'integer',
            'width' => 'integer',
            'height' => 'integer',
        ];
    }

    /**
     * @return BelongsTo<BookIntake, $this>
     */
    public function intake(): BelongsTo
    {
        return $this->belongsTo(BookIntake::class, 'book_intake_id');
    }
}
