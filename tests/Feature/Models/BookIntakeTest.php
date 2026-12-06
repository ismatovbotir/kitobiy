<?php

namespace Tests\Feature\Models;

use App\Enums\BookIntakeStatus;
use App\Enums\BookPhotoKind;
use App\Enums\CorrectionStatus;
use App\Models\BookIntake;
use App\Models\BookIntakePhoto;
use App\Models\BookIntakeReading;
use App\Models\Copy;
use App\Models\EditionCorrection;
use App\Models\User;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class BookIntakeTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_new_intake_collects_photos_and_gets_a_lowercase_public_id(): void
    {
        $intake = BookIntake::factory()->create();

        $this->assertSame(BookIntakeStatus::Collecting, $intake->refresh()->status);
        $this->assertMatchesRegularExpression('/^[0-9a-z]{26}$/', $intake->public_id);
    }

    public function test_photos_come_in_their_order(): void
    {
        $intake = BookIntake::factory()->create();
        $back = BookIntakePhoto::factory()->for($intake, 'intake')->ofKind(BookPhotoKind::Back)->create(['position' => 1]);
        $cover = BookIntakePhoto::factory()->for($intake, 'intake')->create(['position' => 0]);

        $this->assertSame([$cover->id, $back->id], $intake->photos()->pluck('id')->all());
        $this->assertSame(BookPhotoKind::Back, $back->refresh()->kind);
    }

    public function test_open_scope_leaves_out_finished_intakes(): void
    {
        $collecting = BookIntake::factory()->create();
        $queued = BookIntake::factory()->queued()->create();
        BookIntake::factory()->failed()->create();
        BookIntake::factory()->create(['status' => BookIntakeStatus::Added]);
        BookIntake::factory()->create(['status' => BookIntakeStatus::Cancelled]);

        $this->assertEqualsCanonicalizing([$collecting->id, $queued->id], BookIntake::open()->pluck('id')->all());
        $this->assertFalse(BookIntakeStatus::Added->isOpen());
        $this->assertTrue(BookIntakeStatus::Asking->isOpen());
    }

    public function test_reading_cost_is_kept_in_millionths_of_a_dollar(): void
    {
        $reading = BookIntakeReading::factory()->create(['cost_micros' => 2_500]);

        $this->assertSame(0.0025, $reading->costInDollars());
    }

    public function test_deleting_the_user_deletes_their_intakes_with_photos_and_readings(): void
    {
        $intake = BookIntake::factory()->create();
        BookIntakePhoto::factory()->for($intake, 'intake')->create();
        BookIntakeReading::factory()->for($intake, 'intake')->create();

        $intake->user->delete();

        $this->assertDatabaseCount('book_intakes', 0);
        $this->assertDatabaseCount('book_intake_photos', 0);
        $this->assertDatabaseCount('book_intake_readings', 0);
    }

    public function test_deleting_the_added_copy_keeps_the_intake_for_monitoring(): void
    {
        $copy = Copy::factory()->create();
        $intake = BookIntake::factory()->create([
            'status' => BookIntakeStatus::Added,
            'library_id' => $copy->library_id,
            'edition_id' => $copy->edition_id,
            'copy_id' => $copy->id,
        ]);

        $copy->delete();

        $this->assertNull($intake->refresh()->copy_id);
        $this->assertSame($copy->edition_id, $intake->edition_id);
    }

    public function test_a_correction_starts_pending_and_keeps_both_values(): void
    {
        $correction = EditionCorrection::factory()->create();

        $this->assertSame(CorrectionStatus::Pending, $correction->refresh()->status);
        $this->assertSame(['2018', '2019'], [$correction->current_value, $correction->suggested_value]);
        $this->assertSame(1, $correction->edition->corrections()->count());
    }

    public function test_a_phone_number_belongs_to_one_account_and_stays_hidden(): void
    {
        $user = User::factory()->create();
        $user->forceFill(['phone' => '998901234567'])->save();

        $this->assertArrayNotHasKey('phone', $user->toArray());

        $this->expectException(UniqueConstraintViolationException::class);

        User::factory()->create()->forceFill(['phone' => '998901234567'])->save();
    }
}
