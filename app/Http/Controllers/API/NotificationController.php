<?php

namespace App\Http\Controllers\API;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use App\Services\TranslationService;
use App\Helpers\ApiResponse;

class NotificationController extends Controller
{
    protected TranslationService $translationService;

    public function __construct(TranslationService $translationService)
    {
        $this->translationService = $translationService;
    }

    public function index(Request $request)
    {
        $user = $request->user('sanctum');

        try {
            $perPage = $request->get('per_page', 10);

            $notifications = DB::table('notifications')
                ->where('notifiable_type', \App\Models\User::class)
                ->where('notifiable_id', $user->id)
                ->orderByDesc('created_at')
                ->paginate($perPage);

            // Transform data
            $notifications->getCollection()->transform(function ($item) {
                $data = json_decode($item->data, true);

                return [
                    'id' => $item->id,
                    'type' => $item->type,
                    'message' => $data['message'] ?? null,
                    'data' => $data,
                    'read_at' => $item->read_at,
                    'is_read' => !is_null($item->read_at),
                    'created_at' => $item->created_at,
                ];
            });

            // Unread count
            $unreadCount = DB::table('notifications')
                ->where('notifiable_type', \App\Models\User::class)
                ->where('notifiable_id', $user->id)
                ->whereNull('read_at')
                ->count();

            return ApiResponse::success([
                'notifications' => $notifications,
                'unread_count' => $unreadCount,
            ], $this->translationService->getTranslationForApiResponse('notifications_fetched', 'messages'));
        } catch (\Throwable $e) {
            Log::error(__METHOD__ . '(' . __LINE__ . '): Failed to fetch notifications.', [
                'error' => $e->getMessage()
            ]);

            return ApiResponse::error(
                $this->translationService->getTranslationForApiResponse('something_went_wrong', 'messages'),
                500
            );
        }
    }

    public function markAsRead(Request $request, $id)
    {
        $user = $request->user('sanctum');

        try {
            $notification = DB::table('notifications')
                ->where('id', $id)
                ->where('notifiable_type', \App\Models\User::class)
                ->where('notifiable_id', $user->id)
                ->first();

            if (!$notification) {
                return ApiResponse::error(
                    $this->translationService->getTranslationForApiResponse('notification_not_found', 'messages'),
                    404
                );
            }

            if (!$notification->read_at) {
                DB::table('notifications')
                    ->where('id', $id)
                    ->update(['read_at' => now()]);
            }

            return ApiResponse::success(
                [],
                $this->translationService->getTranslationForApiResponse('notification_marked_read', 'messages')
            );
        } catch (\Throwable $e) {
            Log::error(__METHOD__ . '(' . __LINE__ . '): Mark as read failed.', [
                'error' => $e->getMessage()
            ]);

            return ApiResponse::error(
                $this->translationService->getTranslationForApiResponse('something_went_wrong', 'messages'),
                500
            );
        }
    }

    public function markAllAsRead(Request $request)
    {
        $user = $request->user('sanctum');

        try {
            DB::table('notifications')
                ->where('notifiable_type', \App\Models\User::class)
                ->where('notifiable_id', $user->id)
                ->whereNull('read_at')
                ->update(['read_at' => now()]);

            return ApiResponse::success(
                [],
                $this->translationService->getTranslationForApiResponse('all_notifications_marked_read', 'messages')
            );
        } catch (\Throwable $e) {
            Log::error(__METHOD__ . '(' . __LINE__ . '): Mark all as read failed.', [
                'error' => $e->getMessage()
            ]);

            return ApiResponse::error(
                $this->translationService->getTranslationForApiResponse('something_went_wrong', 'messages'),
                500
            );
        }
    }
}
