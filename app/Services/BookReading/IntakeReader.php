<?php

namespace App\Services\BookReading;

use App\Enums\BookIntakeStatus;
use App\Enums\BookPhotoKind;
use App\Models\BookIntake;
use App\Models\BookIntakePhoto;
use App\Services\Telegram;

/**
 * The background step of adding a book by photos (website and bot alike):
 * takes a queued intake, reads its photos, cuts out the cover, looks for the
 * book in the catalog and leaves either questions for the user or a draft.
 */
class IntakeReader
{
    /** Network problems, rate limits and overloads are retried this many times in all. */
    public const int MAX_ATTEMPTS = 3;

    /** A reading that has not finished in this time was cut off (e.g. the server restarted). */
    public const int STUCK_AFTER_MINUTES = 10;

    public function __construct(
        private Telegram $telegram,
        private BookPhotoReader $reader,
        private PhotoProcessor $processor,
        private CatalogMatcher $matcher,
        private IntakeQuestions $questions,
    ) {}

    /**
     * The oldest queued intake, marked as being read so no other run takes it.
     */
    public function claimNext(): ?BookIntake
    {
        $candidates = BookIntake::query()
            ->where('status', BookIntakeStatus::Queued)
            ->orderBy('queued_at')
            ->orderBy('id')
            ->limit(5)
            ->pluck('id');

        foreach ($candidates as $id) {
            $claimed = BookIntake::query()
                ->whereKey($id)
                ->where('status', BookIntakeStatus::Queued)
                ->update(['status' => BookIntakeStatus::Reading, 'updated_at' => now()]);

            if ($claimed === 1) {
                return BookIntake::find($id);
            }
        }

        return null;
    }

    /**
     * Puts readings that were cut off back in the queue.
     */
    public function requeueStuck(): int
    {
        return BookIntake::query()
            ->where('status', BookIntakeStatus::Reading)
            ->where('updated_at', '<', now()->subMinutes(self::STUCK_AFTER_MINUTES))
            ->update(['status' => BookIntakeStatus::Queued, 'updated_at' => now()]);
    }

    public function read(BookIntake $intake): void
    {
        $photos = $intake->photos()->get();
        $result = $this->reader->read($photos->map(fn (BookIntakePhoto $photo): array => [
            'bytes' => (string) $this->telegram->downloadFile($photo->file_id),
            'kind' => $photo->kind,
        ])->all());

        foreach ($result->answers as $answer) {
            $intake->readings()->create($answer->toReadingAttributes());
        }

        if (! $result->succeeded()) {
            $this->fail($intake, (string) $result->error, retry: $result->isTemporaryFailure);

            return;
        }

        $reading = $result->book;
        $this->sortPhotos($photos->values()->all(), $reading);
        $coverFileId = $this->storeCover($photos->values()->all(), $result, $reading);
        $match = $this->matcher->match($reading['book']);
        $questions = $this->questions->build($reading, $match);

        $intake->forceFill([
            'extracted' => $reading + [
                'model' => $result->model(),
                'cover_file_id' => $coverFileId,
                'candidate_ids' => $match['candidates']->pluck('id')->all(),
                'isbn_conflict_ids' => $match['isbn_conflicts']->pluck('id')->all(),
            ],
            'questions' => $questions,
            'edition_id' => $match['edition']?->id,
            'matched_by' => $match['matched_by'],
            'status' => $questions === [] ? BookIntakeStatus::Draft : BookIntakeStatus::Asking,
            'error' => null,
            'read_at' => now(),
        ])->save();
    }

    private function fail(BookIntake $intake, string $error, bool $retry): void
    {
        $tries = $intake->readings()->whereNotNull('error')->count();
        $retry = $retry && $tries < self::MAX_ATTEMPTS;

        $intake->forceFill([
            'status' => $retry ? BookIntakeStatus::Queued : BookIntakeStatus::Failed,
            'queued_at' => $retry ? now() : $intake->queued_at,
            'finished_at' => $retry ? null : now(),
            'error' => mb_substr($error, 0, 2000),
        ])->save();
    }

    /**
     * Photos sent without a side ("other") get the kind Claude saw on them.
     *
     * @param  list<BookIntakePhoto>  $photos
     * @param  array<string, mixed>  $reading
     */
    private function sortPhotos(array $photos, array $reading): void
    {
        foreach ($reading['photos'] as $seen) {
            $photo = $photos[$seen['index']] ?? null;

            if ($photo !== null && $photo->kind === BookPhotoKind::Other && $seen['kind'] !== BookPhotoKind::Other->value) {
                $photo->update(['kind' => $seen['kind']]);
            }
        }
    }

    /**
     * Cuts the cover out of its photo, turns it upright and sends it to the admin
     * group: the returned file id becomes the book's cover. Null when there is no
     * whole cover in the photos or no admin group to keep it in.
     *
     * @param  list<BookIntakePhoto>  $photos
     * @param  array<string, mixed>  $reading
     */
    private function storeCover(array $photos, BookReadResult $result, array $reading): ?string
    {
        $groupId = $this->telegram->adminGroupId();
        $cover = collect($reading['photos'])->first(fn (array $seen): bool => $seen['kind'] === BookPhotoKind::Cover->value && $seen['book_box'] !== null);

        if ($groupId === null || $cover === null || ! isset($photos[$cover['index']], $result->photos[$cover['index']])) {
            return null;
        }

        $jpeg = $this->processor->cropCover($result->photos[$cover['index']], $cover['book_box'], $cover['rotation']);
        $sent = $jpeg === null ? null : $this->telegram->sendPhoto($groupId, $jpeg, '📕 '.($reading['book']['title'] ?? '?'));

        if ($sent === null) {
            return null;
        }

        $photos[$cover['index']]->update(['processed_file_id' => $sent['file_id']]);

        return $sent['file_id'];
    }
}
