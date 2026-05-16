<?php

namespace App\Http\Controllers\API\Admin;

use App\Helpers\ApiResponse;
use App\Http\Controllers\Controller;
use App\Models\GameReview;
use App\Services\TranslationService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;

class GameReviewController extends Controller
{
    public function __construct(protected TranslationService $translationService) {}

    /**
     * List game reviews with filters + pagination.
     *
     * Query params:
     * - per_page int (1..100)
     * - page int (>=1)
     * - search string (matches user name/email/guest_name/comment)
     * - status inreview|verified|rejected
     * - game_id uuid
     * - rating_min int 1..5
     * - rating_max int 1..5
     * - date_from date (Y-m-d)
     * - date_to date (Y-m-d)
     */
    public function index(Request $request)
    {
        try {
            $data = $request->validate([
                'per_page'   => 'sometimes|integer|min:1|max:100',
                'page'       => 'sometimes|integer|min:1',
                'search'     => 'sometimes|string|max:255',
                'status'     => 'sometimes|in:inreview,verified,rejected',
                'game_id'    => 'sometimes|uuid',
                'rating_min' => 'sometimes|integer|min:1|max:5',
                'rating_max' => 'sometimes|integer|min:1|max:5',
                'date_from'  => 'sometimes|date_format:Y-m-d',
                'date_to'    => 'sometimes|date_format:Y-m-d',
            ]);

            $query = GameReview::query()
                ->with([
                    'game:id,title',
                    'user:id,name,email',
                ])
                ->select([
                    'id',
                    'game_id',
                    'user_id',
                    'guest_name',
                    'rating',
                    'comment',
                    'status',
                    'moderator_note',
                    'ai_rejection_comment',
                    'created_at',
                ])
                ->when(!empty($data['status']), fn ($q) => $q->where('status', $data['status']))
                ->when(!empty($data['game_id']), fn ($q) => $q->where('game_id', $data['game_id']))
                ->when(isset($data['rating_min']), fn ($q) => $q->where('rating', '>=', (int) $data['rating_min']))
                ->when(isset($data['rating_max']), fn ($q) => $q->where('rating', '<=', (int) $data['rating_max']))
                ->when(!empty($data['date_from']), fn ($q) => $q->whereDate('created_at', '>=', $data['date_from']))
                ->when(!empty($data['date_to']), fn ($q) => $q->whereDate('created_at', '<=', $data['date_to']))
                ->when(!empty($data['search']), function ($q) use ($data) {
                    $term = trim((string) $data['search']);
                    $q->where(function ($qq) use ($term) {
                        $qq->where('guest_name', 'LIKE', "%{$term}%")
                            ->orWhere('comment', 'LIKE', "%{$term}%")
                            ->orWhere('ai_rejection_comment', 'LIKE', "%{$term}%")
                            ->orWhereHas('user', function ($u) use ($term) {
                                $u->where('name', 'LIKE', "%{$term}%")
                                    ->orWhere('email', 'LIKE', "%{$term}%");
                            })
                            ->orWhereHas('game', function ($g) use ($term) {
                                $g->where('title', 'LIKE', "%{$term}%");
                            });
                    });
                })
                ->orderByDesc('created_at');

            $perPage = (int) ($data['per_page'] ?? 10);
            $reviews = $query->paginate($perPage);

            return ApiResponse::success(
                $reviews,
                $this->translationService->getTranslationForApiResponse('reviews_fetched', 'messages')
            );
        } catch (ValidationException $e) {
            return ApiResponse::error($e->errors(), 422);
        } catch (\Throwable $e) {
            Log::error('Game review index failed.', ['error' => $e->getMessage()]);
            return ApiResponse::error(
                $this->translationService->getTranslationForApiResponse('something_went_wrong', 'messages'),
                500
            );
        }
    }

    public function approve(Request $request, $id)
    {
        try {
            $review = GameReview::findOrFail($id);
            $review->update([
                'status' => 'verified',
                'moderator_note' => null,
            ]);

            $review->load(['game:id,title', 'user:id,name,email']);

            return ApiResponse::success(
                $review,
                $this->translationService->getTranslationForApiResponse('review_approved', 'messages')
            );
        } catch (\Illuminate\Database\Eloquent\ModelNotFoundException) {
            return ApiResponse::error('Review not found', 404);
        } catch (\Throwable $e) {
            Log::error('Game review approve failed.', ['error' => $e->getMessage(), 'review_id' => $id]);
            return ApiResponse::error(
                $this->translationService->getTranslationForApiResponse('something_went_wrong', 'messages'),
                500
            );
        }
    }

    public function reject(Request $request, $id)
    {
        try {
            $data = $request->validate([
                'note' => 'required|string|max:1000',
            ]);

            $review = GameReview::findOrFail($id);
            $review->update([
                'status' => 'rejected',
                'moderator_note' => $data['note'],
            ]);

            $review->load(['game:id,title', 'user:id,name,email']);

            return ApiResponse::success(
                $review,
                $this->translationService->getTranslationForApiResponse('review_rejected', 'messages')
            );
        } catch (ValidationException $e) {
            return ApiResponse::error($e->errors(), 422);
        } catch (\Illuminate\Database\Eloquent\ModelNotFoundException) {
            return ApiResponse::error('Review not found', 404);
        } catch (\Throwable $e) {
            Log::error('Game review reject failed.', ['error' => $e->getMessage(), 'review_id' => $id]);
            return ApiResponse::error(
                $this->translationService->getTranslationForApiResponse('something_went_wrong', 'messages'),
                500
            );
        }
    }
}

