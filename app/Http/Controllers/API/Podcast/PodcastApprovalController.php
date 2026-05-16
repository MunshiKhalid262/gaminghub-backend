<?php

namespace App\Http\Controllers\API\Podcast;

use App\Helpers\ApiResponse;
use App\Http\Controllers\Controller;
use App\Models\Podcast;
use App\Models\PodcastApprovalLog;
use App\Services\TranslationService;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;

class PodcastApprovalController extends Controller
{
    protected TranslationService $translationService;

    public function __construct(TranslationService $translationService)
    {
        $this->translationService = $translationService;
    }

    /**
     * POST  /admin/podcasts/{podcast}/approve
     * Approve a pending podcast and publish it.
     */
    public function approve(Request $request, $id)
    {
        try {
            DB::beginTransaction();

            $podcast = Podcast::findOrFail($id);

            if (! $podcast->isPending()) {
                return ApiResponse::error('Only pending podcasts can be approved.', 422);
            }

            $data = $request->validate([
                'note' => 'nullable|string|max:1000',
            ]);

            $podcast->update([
                'status'    => Podcast::STATUS_APPROVED,
                'is_active' => true,
            ]);

            PodcastApprovalLog::create([
                'podcast_id'  => $podcast->id,
                'reviewed_by' => $request->user()->id,
                'action'      => 'approved',
                'note'        => $data['note'] ?? null,
                'reviewed_at' => now(),
            ]);

            DB::commit();

            Log::info(__METHOD__ . '(' . __LINE__ . '): Podcast approved', [
                'podcast_id'  => $podcast->id,
                'reviewed_by' => $request->user()->id,
            ]);

            $podcast->load(['creator:id,name', 'categories']);

            return ApiResponse::success(
                $podcast,
                $this->translationService->getTranslationForApiResponse('podcast_approved', 'messages')
            );
        } catch (ModelNotFoundException $e) {
            return ApiResponse::error('Podcast not found', 404);
        } catch (ValidationException $e) {
            DB::rollBack();
            return ApiResponse::error('Validation failed', 422, $e->errors());
        } catch (\Exception $e) {
            DB::rollBack();
            Log::error(__METHOD__ . '(' . __LINE__ . '): ' . $e->getMessage());
            return ApiResponse::error(
                $this->translationService->getTranslationForApiResponse('something_went_wrong', 'messages'),
                500
            );
        }
    }

    /**
     * POST  /admin/podcasts/{podcast}/reject
     * Reject a pending podcast — note is mandatory.
     */
    public function reject(Request $request, $id)
    {
        try {
            DB::beginTransaction();

            $podcast = Podcast::findOrFail($id);

            if (! $podcast->isPending()) {
                return ApiResponse::error('Only pending podcasts can be rejected.', 422);
            }

            $data = $request->validate([
                'note' => 'required|string|min:10|max:1000',
            ], [
                'note.required' => 'A rejection reason is required.',
                'note.min'      => 'Please provide a meaningful rejection reason (at least 10 characters).',
            ]);

            $podcast->update([
                'status'    => Podcast::STATUS_REJECTED,
                'is_active' => false,
            ]);

            PodcastApprovalLog::create([
                'podcast_id'  => $podcast->id,
                'reviewed_by' => $request->user()->id,
                'action'      => 'rejected',
                'note'        => $data['note'],
                'reviewed_at' => now(),
            ]);

            DB::commit();

            Log::info(__METHOD__ . '(' . __LINE__ . '): Podcast rejected', [
                'podcast_id'  => $podcast->id,
                'reviewed_by' => $request->user()->id,
            ]);

            $podcast->load(['creator:id,name', 'categories']);

            return ApiResponse::success(
                $podcast,
                $this->translationService->getTranslationForApiResponse('podcast_rejected', 'messages')
            );
        } catch (ModelNotFoundException $e) {
            return ApiResponse::error('Podcast not found', 404);
        } catch (ValidationException $e) {
            DB::rollBack();
            return ApiResponse::error('Validation failed', 422, $e->errors());
        } catch (\Exception $e) {
            DB::rollBack();
            Log::error(__METHOD__ . '(' . __LINE__ . '): ' . $e->getMessage());
            return ApiResponse::error(
                $this->translationService->getTranslationForApiResponse('something_went_wrong', 'messages'),
                500
            );
        }
    }

    /**
     * PATCH  /admin/podcasts/{podcast}/toggle-active
     * Toggle visibility without changing approval status.
     * Also strips featured flag when deactivating.
     */
    public function toggleActive(Request $request, $id)
    {
        try {
            DB::beginTransaction();

            $podcast = Podcast::findOrFail($id);

            if ($podcast->status !== Podcast::STATUS_APPROVED) {
                return ApiResponse::error('Only approved podcasts can be toggled.', 422);
            }

            $newActive = ! $podcast->is_active;

            $podcast->update([
                'is_active'   => $newActive,
                'is_featured' => $newActive ? $podcast->is_featured : false, // strip featured on deactivate
            ]);

            DB::commit();

            Log::info(__METHOD__ . '(' . __LINE__ . '): Podcast active toggled', [
                'podcast_id' => $podcast->id,
                'is_active'  => $newActive,
            ]);

            return ApiResponse::success(
                $podcast->fresh(),
                $this->translationService->getTranslationForApiResponse('podcast_updated', 'messages')
            );
        } catch (ModelNotFoundException $e) {
            return ApiResponse::error('Podcast not found', 404);
        } catch (\Exception $e) {
            DB::rollBack();
            Log::error(__METHOD__ . '(' . __LINE__ . '): ' . $e->getMessage());
            return ApiResponse::error(
                $this->translationService->getTranslationForApiResponse('something_went_wrong', 'messages'),
                500
            );
        }
    }

    /**
     * PATCH  /admin/podcasts/{podcast}/toggle-featured
     * Toggle featured flag — only allowed on published (approved + active) podcasts.
     */
    public function toggleFeatured(Request $request, $id)
    {
        try {
            DB::beginTransaction();

            $podcast = Podcast::findOrFail($id);

            if (! $podcast->isPublished()) {
                return ApiResponse::error(
                    'Only published (approved + active) podcasts can be featured.',
                    422
                );
            }

            $podcast->update(['is_featured' => ! $podcast->is_featured]);

            DB::commit();

            Log::info(__METHOD__ . '(' . __LINE__ . '): Podcast featured toggled', [
                'podcast_id'  => $podcast->id,
                'is_featured' => $podcast->is_featured,
            ]);

            return ApiResponse::success(
                $podcast->fresh(),
                $this->translationService->getTranslationForApiResponse('podcast_updated', 'messages')
            );
        } catch (ModelNotFoundException $e) {
            return ApiResponse::error('Podcast not found', 404);
        } catch (\Exception $e) {
            DB::rollBack();
            Log::error(__METHOD__ . '(' . __LINE__ . '): ' . $e->getMessage());
            return ApiResponse::error(
                $this->translationService->getTranslationForApiResponse('something_went_wrong', 'messages'),
                500
            );
        }
    }

    /**
     * PATCH  /admin/podcasts/{podcast}/toggle-live
     * Toggle live flag — only for livestream-type podcasts.
     */
    public function toggleLive(Request $request, $id)
    {
        try {
            DB::beginTransaction();

            $podcast = Podcast::findOrFail($id);

            if ($podcast->type !== Podcast::TYPE_LIVESTREAM) {
                return ApiResponse::error('Only livestream-type podcasts can be marked as live.', 422);
            }

            $podcast->update(['is_live' => ! $podcast->is_live]);

            DB::commit();

            Log::info(__METHOD__ . '(' . __LINE__ . '): Podcast live toggled', [
                'podcast_id' => $podcast->id,
                'is_live'    => $podcast->is_live,
            ]);

            return ApiResponse::success(
                $podcast->fresh(),
                $this->translationService->getTranslationForApiResponse('podcast_updated', 'messages')
            );
        } catch (ModelNotFoundException $e) {
            return ApiResponse::error('Podcast not found', 404);
        } catch (\Exception $e) {
            DB::rollBack();
            Log::error(__METHOD__ . '(' . __LINE__ . '): ' . $e->getMessage());
            return ApiResponse::error(
                $this->translationService->getTranslationForApiResponse('something_went_wrong', 'messages'),
                500
            );
        }
    }

    /**
     * GET  /admin/podcasts/{podcast}/approval-logs
     * View full approval/rejection history for a podcast.
     */
    public function approvalLogs(Request $request, $id)
    {
        try {
            $podcast = Podcast::findOrFail($id);

            $logs = $podcast->approvalLogs()
                ->with('reviewer:id,name')
                ->get();

            return ApiResponse::success(
                $logs,
                $this->translationService->getTranslationForApiResponse('podcast_approval_logs_fetched', 'messages')
            );
        } catch (ModelNotFoundException $e) {
            return ApiResponse::error('Podcast not found', 404);
        } catch (\Exception $e) {
            Log::error(__METHOD__ . '(' . __LINE__ . '): ' . $e->getMessage());
            return ApiResponse::error(
                $this->translationService->getTranslationForApiResponse('something_went_wrong', 'messages'),
                500
            );
        }
    }
}
