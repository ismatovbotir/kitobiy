<?php

namespace App\Mcp\Tools;

use App\Models\Author;
use App\Models\BookIntake;
use App\Models\Copy;
use App\Models\Edition;
use App\Models\EditionContent;
use App\Models\Library;
use App\Models\Publisher;
use App\Models\User;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\JsonSchema\Types\Type;
use Illuminate\Support\Facades\DB;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[IsReadOnly]
#[Description('Counts about the catalog on this server, with no names, emails or notes: users, libraries, books (copies) and editions, how editions were added, editions missing authors/year/pages/language/publisher/cover/genre/ISBN, editions sharing an ISBN, contents, photo intakes by status, and activity in the last 7 days.')]
class CatalogSummaryTool extends Tool
{
    public function handle(Request $request): Response
    {
        $weekAgo = now()->subDays(7);

        return Response::json([
            'totals' => [
                'users' => User::count(),
                'users_confirmed' => User::whereNotNull('confirmed_at')->count(),
                'users_with_telegram' => User::whereNotNull('telegram_chat_id')->count(),
                'super_admins' => User::where('is_super_admin', true)->count(),
                'libraries' => Library::count(),
                'copies' => Copy::count(),
                'editions' => Edition::count(),
                'people' => Author::count(),
                'people_verified' => Author::where('is_verified', true)->count(),
                'publishers' => Publisher::count(),
                'contents_items' => EditionContent::count(),
                'editions_with_contents' => Edition::has('contents')->count(),
            ],
            'editions_by_source' => Edition::query()
                ->select('source', DB::raw('count(*) as total'))
                ->groupBy('source')
                ->toBase()
                ->pluck('total', 'source')
                ->all(),
            'editions_missing' => [
                'authors' => Edition::doesntHave('authors')->count(),
                'published_year' => Edition::whereNull('published_year')->count(),
                'page_count' => Edition::whereNull('page_count')->count(),
                'language' => Edition::whereNull('language')->count(),
                'publisher' => Edition::whereNull('publisher_id')->count(),
                'isbn' => Edition::whereNull('isbn_13')->whereNull('isbn_10')->count(),
                'genre' => Edition::doesntHave('genres')->count(),
                'cover' => Edition::query()->whereNull('cover_path')->whereNull('cover_url')->whereNull('cover_file_id')->count(),
            ],
            'isbns_on_several_editions' => DB::table('edition_isbns')
                ->select('isbn')
                ->groupBy('isbn')
                ->havingRaw('count(*) > 1')
                ->get()
                ->count(),
            'copies_per_library' => [
                'max' => (int) Copy::query()->select(DB::raw('count(*) as total'))->groupBy('library_id')->get()->max('total'),
                'libraries_without_books' => Library::doesntHave('copies')->count(),
            ],
            'photo_intakes_by_status' => BookIntake::query()
                ->select('status', DB::raw('count(*) as total'))
                ->groupBy('status')
                ->toBase()
                ->pluck('total', 'status')
                ->all(),
            'last_7_days' => [
                'new_users' => User::where('created_at', '>=', $weekAgo)->count(),
                'new_copies' => Copy::where('created_at', '>=', $weekAgo)->count(),
                'new_editions' => Edition::where('created_at', '>=', $weekAgo)->count(),
                'new_editions_by_source' => Edition::query()
                    ->where('created_at', '>=', $weekAgo)
                    ->select('source', DB::raw('count(*) as total'))
                    ->groupBy('source')
                    ->toBase()
                    ->pluck('total', 'source')
                    ->all(),
                'libraries_that_added_books' => Copy::query()
                    ->where('created_at', '>=', $weekAgo)
                    ->distinct()
                    ->count('library_id'),
                'editions_added_without_authors' => Edition::query()
                    ->where('created_at', '>=', $weekAgo)
                    ->where(fn (Builder $query) => $query->doesntHave('authors'))
                    ->count(),
            ],
        ]);
    }

    /**
     * @return array<string, Type>
     */
    public function schema(JsonSchema $schema): array
    {
        return [];
    }
}
