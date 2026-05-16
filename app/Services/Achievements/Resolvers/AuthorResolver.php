<?php

// app/Services/Achievements/Resolvers/AuthorResolver.php

namespace App\Services\Achievements\Resolvers;

use App\Models\Blog;
use Illuminate\Support\Facades\DB;

class AuthorResolver implements AchievementResolverInterface
{
    public function resolve(string $userId, string $actionType, array $context = []): int|string|null
    {
        return match ($actionType) {
            'post'  => Blog::where('created_by', $userId)->where('status', 'published')->count(),
            'view'  => Blog::where('created_by', $userId)->where('status', 'published')->sum('list_view') + Blog::where('created_by', $userId)->where('status', 'published')->sum('detail_view'),
            default => null,
        };
    }

    public function bulkResolve(array $userIds, string $actionType): array
    {
        return match ($actionType) {

            'post' => DB::table('blogs')
                ->whereIn('created_by', $userIds)
                ->where('status', 'published')
                ->groupBy('created_by')
                ->select('created_by as user_id', DB::raw('COUNT(*) as value'))
                ->get()
                ->pluck('value', 'user_id')
                ->toArray(),

            // Sum both view columns in one query using COALESCE to handle NULLs
            'view' => DB::table('blogs')
                ->whereIn('created_by', $userIds)
                ->where('status', 'published')
                ->groupBy('created_by')
                ->select(
                    'created_by as user_id',
                    DB::raw('SUM(COALESCE(list_view, 0) + COALESCE(detail_view, 0)) as value')
                )
                ->get()
                ->pluck('value', 'user_id')
                ->toArray(),

            default => [],
        };
    }
}
