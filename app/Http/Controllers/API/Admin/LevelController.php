<?php

namespace App\Http\Controllers\API\Admin;

use App\Http\Controllers\Controller;
use App\Models\Level;
use App\Models\User;
use App\Services\TranslationService;
use App\Helpers\ApiResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;

class LevelController extends Controller
{
    public function __construct(protected TranslationService $translationService) {}

    // --------------------------------------------------
    // INDEX (List Levels)
    // --------------------------------------------------
    public function index(Request $request)
    {
        Log::info(__METHOD__ . "(" . __LINE__ . "): Fetch level list started...");

        try {
            $perPage = $request->input('per_page', 10);
            $search  = $request->input('search');
            $sortBy  = $request->input('sort_by', 'level'); // level | from_points | to_points
            $order   = $request->input('order', 'asc');     // asc | desc

            $query = Level::query()
                ->withCount('users'); // requires relationship

            // Search (by level number or points)
            if ($search) {
                $query->where(function ($q) use ($search) {
                    $q->where('level', 'like', "%{$search}%")
                        ->orWhere('from_points', 'like', "%{$search}%")
                        ->orWhere('to_points', 'like', "%{$search}%");
                });
            }

            // Sorting (safe whitelist)
            if (!in_array($sortBy, ['level', 'from_points', 'to_points'])) {
                $sortBy = 'level';
            }

            if (!in_array($order, ['asc', 'desc'])) {
                $order = 'asc';
            }

            $levels = $query
                ->orderBy($sortBy, $order)
                ->paginate($perPage);

            Log::info(__METHOD__ . "(" . __LINE__ . "): Level list fetched.", [
                'total' => $levels->total()
            ]);

            return ApiResponse::success(
                $levels,
                $this->translationService->getTranslationForApiResponse('level_list_success', 'messages')
            );
        } catch (\Throwable $e) {
            Log::error(__METHOD__ . "(" . __LINE__ . "): Fetch level list error.", [
                'error' => $e->getMessage()
            ]);

            return ApiResponse::error(
                $this->translationService->getTranslationForApiResponse('something_went_wrong', 'messages'),
                500
            );
        }
    }

    // --------------------------------------------------
    // CREATE
    // --------------------------------------------------
    public function store(Request $request)
    {
        Log::info(__METHOD__ . "(" . __LINE__ . "): Create level process started...");
        try {
            $validator = Validator::make($request->all(), [
                'level'       => 'required|integer|min:1',
                'from_points' => 'required|integer|min:0',
                'to_points'   => 'required|integer|gt:from_points',
            ]);

            if ($validator->fails()) {
                return ApiResponse::error($validator->errors()->first(), 422);
            }

            // Duplicate level number check
            $levelExists = Level::where('level', $request->level)->exists();
            if ($levelExists) {
                return ApiResponse::error(
                    $this->translationService->getTranslationForApiResponse('level_number_already_exists', 'messages'),
                    422
                );
            }

            // Overlapping points range check
            $overlapping = Level::where(function ($query) use ($request) {
                $query->whereBetween('from_points', [$request->from_points, $request->to_points - 1])
                    ->orWhereBetween('to_points', [$request->from_points + 1, $request->to_points])
                    ->orWhere(function ($q) use ($request) {
                        $q->where('from_points', '<=', $request->from_points)
                            ->where('to_points', '>=', $request->to_points);
                    });
            })->exists();

            if ($overlapping) {
                return ApiResponse::error(
                    $this->translationService->getTranslationForApiResponse('level_points_range_overlap', 'messages'),
                    422
                );
            }

            $level = Level::create([
                'level'       => $request->level,
                'from_points' => $request->from_points,
                'to_points'   => $request->to_points,
            ]);

            Log::info(__METHOD__ . "(" . __LINE__ . "): Level created successfully.", ['level_id' => $level->id]);

            return ApiResponse::success(
                ['level' => $level],
                $this->translationService->getTranslationForApiResponse('level_created_success', 'messages')
            );
        } catch (\Throwable $e) {
            Log::error(__METHOD__ . "(" . __LINE__ . "): Create level error.", ['error' => $e->getMessage()]);
            return ApiResponse::error(
                $this->translationService->getTranslationForApiResponse('something_went_wrong', 'messages'),
                500
            );
        }
    }

    // --------------------------------------------------
    // UPDATE
    // --------------------------------------------------
    public function update(Request $request, string $id)
    {
        Log::info(__METHOD__ . "(" . __LINE__ . "): Update level process started...", ['level_id' => $id]);
        try {
            $level = Level::find($id);
            if (!$level) {
                return ApiResponse::error(
                    $this->translationService->getTranslationForApiResponse('level_not_found', 'messages'),
                    404
                );
            }

            $validator = Validator::make($request->all(), [
                'level'       => 'sometimes|required|integer|min:1',
                'from_points' => 'sometimes|required|integer|min:0',
                'to_points'   => 'sometimes|required|integer',
            ]);

            if ($validator->fails()) {
                return ApiResponse::error($validator->errors()->first(), 422);
            }

            $newLevel      = $request->input('level', $level->level);
            $newFromPoints = $request->input('from_points', $level->from_points);
            $newToPoints   = $request->input('to_points', $level->to_points);

            // to_points must always be greater than from_points (after merging)
            if ($newToPoints <= $newFromPoints) {
                return ApiResponse::error(
                    $this->translationService->getTranslationForApiResponse('level_to_points_must_exceed_from_points', 'messages'),
                    422
                );
            }

            // Duplicate level number check — exclude current row
            if ($request->has('level')) {
                $duplicateLevel = Level::where('level', $newLevel)
                    ->where('id', '!=', $id)
                    ->exists();

                if ($duplicateLevel) {
                    return ApiResponse::error(
                        $this->translationService->getTranslationForApiResponse('level_number_already_exists', 'messages'),
                        422
                    );
                }
            }

            // Overlapping points range check — exclude current row
            $overlapping = Level::where('id', '!=', $id)
                ->where(function ($query) use ($newFromPoints, $newToPoints) {
                    $query->whereBetween('from_points', [$newFromPoints, $newToPoints - 1])
                        ->orWhereBetween('to_points', [$newFromPoints + 1, $newToPoints])
                        ->orWhere(function ($q) use ($newFromPoints, $newToPoints) {
                            $q->where('from_points', '<=', $newFromPoints)
                                ->where('to_points', '>=', $newToPoints);
                        });
                })->exists();

            if ($overlapping) {
                return ApiResponse::error(
                    $this->translationService->getTranslationForApiResponse('level_points_range_overlap', 'messages'),
                    422
                );
            }

            $level->update([
                'level'       => $newLevel,
                'from_points' => $newFromPoints,
                'to_points'   => $newToPoints,
            ]);

            // Re-evaluate users whose level_id matches this level
            // in case the points range has changed and they no longer qualify
            $this->syncAffectedUsers($level);

            Log::info(__METHOD__ . "(" . __LINE__ . "): Level updated successfully.", ['level_id' => $id]);

            return ApiResponse::success(
                ['level' => $level->fresh()],
                $this->translationService->getTranslationForApiResponse('level_updated_success', 'messages')
            );
        } catch (\Throwable $e) {
            Log::error(__METHOD__ . "(" . __LINE__ . "): Update level error.", ['error' => $e->getMessage()]);
            return ApiResponse::error(
                $this->translationService->getTranslationForApiResponse('something_went_wrong', 'messages'),
                500
            );
        }
    }

    // --------------------------------------------------
    // SHOW (Level Detail)
    // --------------------------------------------------
    public function show(string $id)
    {
        Log::info(__METHOD__ . "(" . __LINE__ . "): Fetch level detail started...", [
            'level_id' => $id
        ]);

        try {
            $level = Level::withCount('users')->find($id);

            if (!$level) {
                return ApiResponse::error(
                    $this->translationService->getTranslationForApiResponse('level_not_found', 'messages'),
                    404
                );
            }

            // Optional: add computed fields
            $level->range = "{$level->from_points} - {$level->to_points}";

            Log::info(__METHOD__ . "(" . __LINE__ . "): Level detail fetched.", [
                'level_id' => $id
            ]);

            return ApiResponse::success(
                ['level' => $level],
                $this->translationService->getTranslationForApiResponse('level_detail_success', 'messages')
            );
        } catch (\Throwable $e) {
            Log::error(__METHOD__ . "(" . __LINE__ . "): Fetch level detail error.", [
                'error' => $e->getMessage()
            ]);

            return ApiResponse::error(
                $this->translationService->getTranslationForApiResponse('something_went_wrong', 'messages'),
                500
            );
        }
    }

    // --------------------------------------------------
    // DELETE
    // --------------------------------------------------
    public function destroy(string $id)
    {
        Log::info(__METHOD__ . "(" . __LINE__ . "): Delete level process started...", ['level_id' => $id]);
        try {
            $level = Level::find($id);
            if (!$level) {
                return ApiResponse::error(
                    $this->translationService->getTranslationForApiResponse('level_not_found', 'messages'),
                    404
                );
            }

            // Safety check: do not allow deleting a level that users are currently assigned to
            $assignedUsersCount = User::where('level_id', $id)->count();
            if ($assignedUsersCount > 0) {
                return ApiResponse::error(
                    $this->translationService->getTranslationForApiResponse('level_has_assigned_users', 'messages') .
                        " ({$assignedUsersCount} " .
                        $this->translationService->getTranslationForApiResponse('users', 'messages') . ")",
                    422
                );
            }

            $level->delete();

            Log::info(__METHOD__ . "(" . __LINE__ . "): Level deleted successfully.", ['level_id' => $id]);

            return ApiResponse::success(
                [],
                $this->translationService->getTranslationForApiResponse('level_deleted_success', 'messages')
            );
        } catch (\Throwable $e) {
            Log::error(__METHOD__ . "(" . __LINE__ . "): Delete level error.", ['error' => $e->getMessage()]);
            return ApiResponse::error(
                $this->translationService->getTranslationForApiResponse('something_went_wrong', 'messages'),
                500
            );
        }
    }

    // --------------------------------------------------
    // PRIVATE: Re-evaluate users after a level's range changes
    // --------------------------------------------------
    private function syncAffectedUsers(Level $level): void
    {
        // Cache all levels once (avoid DB hit per user)
        $levels = Level::orderBy('level')->get();

        // Lowest level fallback
        $lowestLevel = $levels->first();

        User::where('level_id', $level->id)
            ->where(function ($query) use ($level) {
                $query->where('reward_points', '<', $level->from_points)
                    ->orWhere('reward_points', '>=', $level->to_points);
            })
            ->chunkById(500, function ($users) use ($levels, $lowestLevel) {

                foreach ($users as $user) {

                    // Find correct level based on reward_points
                    $correctLevel = $levels->first(function ($lvl) use ($user) {
                        return $user->reward_points >= $lvl->from_points
                            && $user->reward_points < $lvl->to_points;
                    });

                    // Fallback to lowest level if nothing matched
                    $finalLevel = $correctLevel ?? $lowestLevel;

                    // Update only if changed (avoid unnecessary queries)
                    if ($user->level_id !== $finalLevel->id) {
                        $user->update([
                            'level_id' => $finalLevel->id
                        ]);
                    }
                }
            });

        Log::info(__METHOD__ . ": Synced users after level range update.", [
            'level_id' => $level->id
        ]);
    }
}
