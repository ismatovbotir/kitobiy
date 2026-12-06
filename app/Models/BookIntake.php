<?php

namespace App\Models;

use App\Enums\BookIntakeChannel;
use App\Enums\BookIntakeStatus;
use Database\Factories\BookIntakeFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A book being added by photos, from the website or the Telegram bot: the photos,
 * what was read from them, the user's answers, and the book it became.
 */
#[Fillable(['channel', 'status'])]
class BookIntake extends Model
{
    /** @use HasFactory<BookIntakeFactory> */
    use HasFactory, HasUlids;

    /**
     * The model's default values for attributes.
     *
     * @var array<string, mixed>
     */
    protected $attributes = [
        'status' => 'collecting',
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'channel' => BookIntakeChannel::class,
            'status' => BookIntakeStatus::class,
            'extracted' => 'array',
            'questions' => 'array',
            'corrections' => 'array',
            'queued_at' => 'datetime',
            'read_at' => 'datetime',
            'finished_at' => 'datetime',
        ];
    }

    /**
     * The id in links (website drafts, bot buttons). It can't be guessed; the
     * integer primary key stays as it is.
     *
     * @return list<string>
     */
    public function uniqueIds(): array
    {
        return ['public_id'];
    }

    /**
     * Books the user can still finish.
     *
     * @param  Builder<BookIntake>  $query
     */
    #[Scope]
    protected function open(Builder $query): void
    {
        $query->whereNotIn('status', [
            BookIntakeStatus::Added,
            BookIntakeStatus::Cancelled,
            BookIntakeStatus::Failed,
        ]);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * @return BelongsTo<Library, $this>
     */
    public function library(): BelongsTo
    {
        return $this->belongsTo(Library::class);
    }

    /**
     * @return BelongsTo<Edition, $this>
     */
    public function edition(): BelongsTo
    {
        return $this->belongsTo(Edition::class);
    }

    /**
     * @return BelongsTo<Copy, $this>
     */
    public function copy(): BelongsTo
    {
        return $this->belongsTo(Copy::class);
    }

    /**
     * @return HasMany<BookIntakePhoto, $this>
     */
    public function photos(): HasMany
    {
        return $this->hasMany(BookIntakePhoto::class)->orderBy('position')->orderBy('id');
    }

    /**
     * @return HasMany<BookIntakeReading, $this>
     */
    public function readings(): HasMany
    {
        return $this->hasMany(BookIntakeReading::class);
    }
}
