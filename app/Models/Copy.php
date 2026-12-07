<?php

namespace App\Models;

use App\Enums\BookCondition;
use App\Enums\CopyStatus;
use App\Enums\LabelElement;
use App\Enums\ListingKind;
use App\Enums\ListingStatus;
use App\Support\SearchKey;
use Database\Factories\CopyFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Facades\DB;

/**
 * One physical book in one library.
 */
#[Fillable(['library_id', 'edition_id', 'added_by', 'notes', 'condition', 'status'])]
class Copy extends Model
{
    /** @use HasFactory<CopyFactory> */
    use HasFactory, HasUlids;

    public const int SHORT_BOOK_ID_LENGTH = 7;

    /** Crockford Base32: no I, L, O or U, so a typed code is hard to misread. */
    public const string SHORT_CODE_ALPHABET = '0123456789ABCDEFGHJKMNPQRSTVWXYZ';

    /**
     * The Book ID: the public link and QR code of this physical book. It can't be
     * guessed and moves with the book. The integer primary key stays as it is.
     *
     * @return list<string>
     */
    public function uniqueIds(): array
    {
        return ['public_id'];
    }

    /**
     * Besides the ULID, every new book gets its short code. Runs right before
     * the insert, also when model events are off (e.g. in seeders).
     */
    public function setUniqueIds(): void
    {
        parent::setUniqueIds();

        $this->short_code ??= static::newShortCode();
    }

    /**
     * @return HasMany<Loan, $this>
     */
    public function loans(): HasMany
    {
        return $this->hasMany(Loan::class);
    }

    public function activeLoan(): ?Loan
    {
        return $this->loans()->active()->latest('id')->first();
    }

    public function pendingLoanLink(): ?Loan
    {
        return $this->loans()->pendingLink()->latest('id')->first();
    }

    /**
     * Lend this book to someone without an account.
     */
    public function lendToPerson(User $lender, string $name, ?string $phone, ?string $dueOn): Loan
    {
        return DB::transaction(function () use ($lender, $name, $phone, $dueOn): Loan {
            static::query()->whereKey($this->getKey())->lockForUpdate()->firstOrFail();

            return $this->activeLoan() ?? $this->loans()->create([
                'lent_by' => $lender->getKey(),
                'borrower_name' => $name,
                'borrower_phone' => $phone,
                'due_on' => $dueOn,
            ]);
        });
    }

    /**
     * Start lending to another library, or return the link already open, so one
     * book never has two links that could send it to two places.
     */
    public function offerLoan(User $lender, ?string $dueOn): Loan
    {
        return DB::transaction(function () use ($lender, $dueOn): Loan {
            static::query()->whereKey($this->getKey())->lockForUpdate()->firstOrFail();

            return $this->pendingLoanLink() ?? $this->loans()->create([
                'lent_by' => $lender->getKey(),
                'due_on' => $dueOn,
                ...Loan::newLinkAttributes(),
            ]);
        });
    }

    /**
     * @return HasMany<FoundReport, $this>
     */
    public function foundReports(): HasMany
    {
        return $this->hasMany(FoundReport::class);
    }

    public function foundPageUrl(): string
    {
        return route('copies.found', $this->public_id);
    }

    /**
     * The Book ID as printed on a label, short enough to type on kitobiy.uz/t.
     * The QR code holds the full public ID.
     */
    public function shortBookId(): string
    {
        return (string) $this->short_code;
    }

    /**
     * The line for finders on a label, e.g. "Found it? kitobiy.uz/t · A1B2C3D".
     */
    public static function finderText(string $code): string
    {
        return __('Found it? :address · :code', [
            'address' => preg_replace('#^https?://(www\.)?#', '', route('copies.lookup')),
            'code' => $code,
        ]);
    }

    /**
     * A random short code no other book has.
     */
    public static function newShortCode(): string
    {
        do {
            $code = '';

            for ($index = 0; $index < self::SHORT_BOOK_ID_LENGTH; $index++) {
                $code .= self::SHORT_CODE_ALPHABET[random_int(0, strlen(self::SHORT_CODE_ALPHABET) - 1)];
            }
        } while (static::query()->where('short_code', $code)->exists());

        return $code;
    }

    /**
     * A typed code as stored, forgiving case, spaces, dashes and the letters
     * people mix up with digits (O → 0, I and L → 1). Null when it cannot be one.
     */
    public static function normalizeShortCode(string $typed): ?string
    {
        $code = strtr(strtoupper((string) preg_replace('/[\s\-]+/', '', $typed)), ['O' => '0', 'I' => '1', 'L' => '1']);

        return preg_match('/^['.self::SHORT_CODE_ALPHABET.']{'.self::SHORT_BOOK_ID_LENGTH.'}$/', $code) === 1 ? $code : null;
    }

    /**
     * The book with this typed code, if any.
     */
    public static function findByShortCode(string $typed): ?self
    {
        $code = static::normalizeShortCode($typed);

        return $code === null ? null : static::query()->where('short_code', $code)->first();
    }

    /**
     * The book behind a scanned label QR code (".../c/{public id}") or a typed
     * or linked Book ID ("A1B2C3D", ".../t/A1B2C3D").
     */
    public static function findByScan(string $scanned): ?self
    {
        $scanned = trim($scanned);

        if (preg_match('#/c/([0-9a-z]{26})(?:[/?\#]|$)#i', $scanned, $match)) {
            return static::query()->where('public_id', strtolower($match[1]))->first();
        }

        if (preg_match('#/t/([0-9a-z\-]{1,20})(?:[/?\#]|$)#i', $scanned, $match)) {
            $scanned = $match[1];
        }

        return mb_strlen($scanned) > 20 ? null : static::findByShortCode($scanned);
    }

    /**
     * What a label shows for this book.
     */
    public function labelValue(LabelElement $element): ?string
    {
        return match ($element) {
            LabelElement::Title => $this->edition->title,
            LabelElement::Authors => $this->edition->authors->pluck('name')->join(', '),
            LabelElement::Library => $this->library->name,
            LabelElement::InventoryCode => $this->shortBookId(),
            LabelElement::FinderCode => self::finderText($this->shortBookId()),
            LabelElement::Isbn => $this->edition->isbn_13 ?? $this->edition->isbn_10,
            LabelElement::Genres => $this->edition->genres->pluck('name')->join(', '),
            default => null,
        };
    }

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'hidden_from_gift_page' => 'boolean',
            'condition' => BookCondition::class,
            'status' => CopyStatus::class,
        ];
    }

    /**
     * The status column has a database default, which a freshly created model
     * would not know about until it is reloaded.
     *
     * @var array<string, string>
     */
    protected $attributes = [
        'status' => 'available',
    ];

    /**
     * A deleted book can't be sold. The listing itself stays, so its conversations
     * and reports survive.
     */
    protected static function booted(): void
    {
        static::deleting(fn (Copy $copy) => $copy->closeListings());
    }

    public function isLost(): bool
    {
        return $this->status === CopyStatus::Lost;
    }

    /**
     * @return HasMany<Listing, $this>
     */
    public function listings(): HasMany
    {
        return $this->hasMany(Listing::class);
    }

    public function activeListing(): ?Listing
    {
        return $this->listings()->where('status', ListingStatus::Active)->latest('id')->first();
    }

    /**
     * Offer this book, or return the listing already open for it, so one book
     * is never on offer twice.
     */
    public function createListing(User $seller, ListingKind $kind, ?int $price, ?string $note): Listing
    {
        return DB::transaction(function () use ($seller, $kind, $price, $note): Listing {
            static::query()->whereKey($this->getKey())->lockForUpdate()->firstOrFail();

            return $this->activeListing() ?? $this->listings()->create([
                'seller_id' => $seller->getKey(),
                'title' => $this->edition->title,
                'kind' => $kind,
                'price' => $kind === ListingKind::Sell ? $price : null,
                'note' => $note,
            ]);
        });
    }

    public function closeListings(): void
    {
        $this->listings()
            ->where('status', ListingStatus::Active)
            ->update(['status' => ListingStatus::Closed, 'closed_at' => now()]);
    }

    /**
     * Start giving this book away, or return the link already open for it, so
     * one book never has two links that could send it to two libraries.
     */
    public function offerTransfer(User $user): CopyTransfer
    {
        return DB::transaction(function () use ($user): CopyTransfer {
            static::query()->whereKey($this->getKey())->lockForUpdate()->firstOrFail();

            return $this->pendingTransfer() ?? $this->transfers()->create(['offered_by' => $user->getKey()]);
        });
    }

    public function pendingTransfer(): ?CopyTransfer
    {
        return $this->transfers()->pending()->latest('id')->first();
    }

    /**
     * @return HasMany<CopyTransfer, $this>
     */
    public function transfers(): HasMany
    {
        return $this->hasMany(CopyTransfer::class);
    }

    /**
     * The libraries this book came from, oldest first.
     *
     * @return HasMany<CopyTransfer, $this>
     */
    public function transferHistory(): HasMany
    {
        return $this->transfers()->whereNotNull('accepted_at')->oldest('accepted_at')->oldest('id');
    }

    /**
     * Friends see editions, not copies, so hiding counts for the whole edition
     * in this library: one hidden copy keeps the book off the gift page.
     */
    public function isHiddenFromGiftPage(): bool
    {
        return $this->library->copies()
            ->where('edition_id', $this->edition_id)
            ->where('hidden_from_gift_page', true)
            ->exists();
    }

    public function setHiddenFromGiftPage(bool $hidden): void
    {
        $this->library->copies()
            ->where('edition_id', $this->edition_id)
            ->update(['hidden_from_gift_page' => $hidden]);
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
     * @return BelongsTo<User, $this>
     */
    public function addedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'added_by');
    }

    /**
     * @return BelongsToMany<Tag, $this>
     */
    public function tags(): BelongsToMany
    {
        return $this->belongsToMany(Tag::class);
    }

    /**
     * Copies that share their edition with another copy in the same library.
     * Correlated EXISTS backed by the (library_id, edition_id) index.
     *
     * @param  Builder<Copy>  $query
     */
    #[Scope]
    protected function exactDuplicates(Builder $query): void
    {
        $query->whereExists(fn (QueryBuilder $other) => $other
            ->selectRaw('1')
            ->from('copies as other_copies')
            ->whereColumn('other_copies.library_id', $this->qualifyColumn('library_id'))
            ->whereColumn('other_copies.edition_id', $this->qualifyColumn('edition_id'))
            ->whereColumn('other_copies.id', '!=', $this->qualifyColumn('id')));
    }

    /**
     * Copies whose edition belongs to a work that the same library also holds
     * in a different edition (e.g. original and translation). Editions without
     * a work never match.
     *
     * @param  Builder<Copy>  $query
     */
    #[Scope]
    protected function sameWorkDuplicates(Builder $query): void
    {
        $query->whereExists(fn (QueryBuilder $other) => $other
            ->selectRaw('1')
            ->from('copies as other_copies')
            ->join('editions as other_editions', 'other_editions.id', '=', 'other_copies.edition_id')
            ->join('editions as own_editions', 'own_editions.work_id', '=', 'other_editions.work_id')
            ->whereColumn('own_editions.id', $this->qualifyColumn('edition_id'))
            ->whereColumn('other_copies.library_id', $this->qualifyColumn('library_id'))
            ->whereColumn('other_copies.edition_id', '!=', $this->qualifyColumn('edition_id')));
    }

    /**
     * Copies whose edition matches the search term by title, subtitle, any
     * contributor (author, translator…, also by alias) or ISBN, or whose label
     * shows this short Book ID. Text is compared as folded SearchKeys, so case,
     * apostrophes and Latin/Cyrillic don't matter.
     *
     * @param  Builder<Copy>  $query
     */
    #[Scope]
    protected function matching(Builder $query, string $term): void
    {
        $term = trim($term);

        if ($term === '') {
            return;
        }

        $pattern = SearchKey::containsPattern($term);

        $query->where(function (Builder $matches) use ($term, $pattern): void {
            $matches->whereHas('edition', fn (Builder $edition) => $edition
                ->whereLike('search_text', $pattern ?? '')
                ->orWhereIsbn($term)
                ->orWhereHas('contributors', fn (Builder $person) => $person->nameOrAliasContains($term))
                ->orWhereHas('contents', fn (Builder $content) => $content
                    ->whereLike('search_text', $pattern ?? '')
                    ->orWhereHas('contributors', fn (Builder $person) => $person->nameOrAliasContains($term))));

            if (($code = self::normalizeShortCode($term)) !== null) {
                $matches->orWhere('copies.short_code', $code);
            }
        });
    }
}
