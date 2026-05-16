<?php

namespace App\Http\Controllers\API\Admin;

use App\Http\Controllers\Controller;
use App\Models\Badge;
use App\Models\User;
use App\Models\UserBadge;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use App\Helpers\ApiResponse;
use App\Services\Storage\S3StorageService;
use Illuminate\Http\UploadedFile;

class BadgeController extends Controller
{
    public function __construct(
        protected S3StorageService $storage
    ) {}

    public function index(Request $request)
    {
        Log::info('Admin fetching badges list');

        try {
            $badges = Badge::query()
                ->when($request->trigger, fn($q) => $q->where('trigger', $request->trigger))
                ->when($request->has('is_active'), fn($q) => $q->where('is_active', $request->boolean('is_active')))
                ->latest()
                ->get();

            $list = $badges->map(fn (Badge $b) => array_merge($b->toArray(), [
                'icon' => $this->iconToPresignedUrl($b->icon),
            ]));

            return ApiResponse::success($list);
        } catch (\Exception $e) {
            Log::error('Fetching badges failed', ['error' => $e->getMessage()]);
            return ApiResponse::error(__('messages.something_went_wrong'), 500);
        }
    }

    public function store(Request $request)
    {
        Log::info('Admin badge creation started');

        try {
            DB::beginTransaction();

            // If PHP reports an upload error, Laravel's validator shows a generic
            // "failed to upload" message. Return the real error to speed up debugging.
            if ($request->hasFile('icon')) {
                /** @var UploadedFile $icon */
                $icon = $request->file('icon');
                if ($icon && !$icon->isValid()) {
                    Log::warning('Badge icon upload invalid', [
                        'error_code' => $icon->getError(),
                        'error_message' => $icon->getErrorMessage(),
                        'original_name' => $icon->getClientOriginalName(),
                        'mime' => $icon->getClientMimeType(),
                        'size' => $icon->getSize(),
                    ]);

                    return ApiResponse::error([
                        'icon' => [$icon->getErrorMessage()],
                    ], 422);
                }
            }

            $data = $request->validate([
                'name'        => 'required|string|max:100',
                'description' => 'nullable|string',
                'icon'        => 'required|image|max:1024', // Max 1MB
                'trigger'     => 'required|in:topic_approved,comment_created,vote_received',
                'rules'       => 'required|array',
                'is_auto'     => 'boolean',
                'is_active'   => 'boolean',
            ]);

            if (Badge::where('name', $data['name'])->exists()) {
                throw ValidationException::withMessages([
                    'name' => [__('messages.badge_name_exists')],
                ]);
            }

            $key = $this->storage->putFile('forum/badges', $request->file('icon'));

            $data['rules'] = $this->validateAndNormalizeRules($data['trigger'], $data['rules']);

            $data['id'] = Str::uuid();
            $data['code'] = Str::snake(Str::lower($data['name']));
            $data['icon'] = $key;
            $data['is_auto'] = $data['is_auto'] ?? true;
            $data['is_active'] = $data['is_active'] ?? true;
            $data['created_at'] = now();
            $data['updated_at'] = now();
            $badge = Badge::create($data);

            DB::commit();

            Log::info('Admin badge created with ID: ' . $badge->id);

            $payload = array_merge($badge->toArray(), [
                'icon' => $this->iconToPresignedUrl($badge->icon),
            ]);
            return ApiResponse::success($payload, __('messages.badge_created'));
        } catch (ValidationException $e) {
            DB::rollBack();
            return ApiResponse::error($e->errors(), 422);
        } catch (\Exception $e) {
            DB::rollBack();
            Log::error('Badge creation failed', ['error' => $e->getMessage()]);
            return ApiResponse::error(__('messages.something_went_wrong'), 500);
        }
    }

    public function show(string $id)
    {
        Log::info('Admin fetching badge details', ['badge_id' => $id]);

        try {
            $badge = Badge::findOrFail($id);
            $badgeArray = $badge->toArray();
            $badgeArray['icon'] = $this->iconToPresignedUrl($badge->icon);

            return ApiResponse::success([
                'badge' => $badgeArray,
                'earned_count' => UserBadge::where('badge_id', $badge->id)->count(),
            ]);
        } catch (\Exception $e) {
            Log::error('Fetching badge failed', ['error' => $e->getMessage()]);
            return ApiResponse::error(__('messages.badge_not_found'), 404);
        }
    }

    public function update(Request $request, string $id)
    {
        Log::info('Admin badge update started', ['badge_id' => $id]);

        try {
            DB::beginTransaction();

            $badge = Badge::findOrFail($id);

            $data = $request->validate([
                'name'        => 'sometimes|string|max:100',
                'description' => 'nullable|string',
                'trigger'     => 'sometimes|in:topic_approved,comment_created,vote_received',
                'rules'       => 'sometimes|array',
                'is_active'   => 'boolean',
                'icon'        => 'sometimes|image|max:1024', // Max 1MB
            ]);

            if (isset($data['icon'])) {
                if ($badge->icon) {
                    $this->deleteIconFromStorage($badge->icon);
                }
                $key = $this->storage->putFile('forum/badges', $request->file('icon'));
                $data['icon'] = $key;
            }

            $triggerForRules = $data['trigger'] ?? $badge->trigger;
            if (isset($data['rules'])) {
                $data['rules'] = $this->validateAndNormalizeRules($triggerForRules, $data['rules']);
            }

            $data['code'] = Str::snake(Str::lower($data['name']));
            $data['is_auto'] = $data['is_auto'] ?? true;
            $data['is_active'] = $data['is_active'] ?? true;
            $data['updated_at'] = now();
            $badge->update($data);

            DB::commit();

            Log::info('Admin badge updated', [
                'badge_id' => $badge->id,
                'admin_id' => auth()->id(),
            ]);

            $payload = array_merge($badge->toArray(), [
                'icon' => $this->iconToPresignedUrl($badge->icon),
            ]);
            return ApiResponse::success($payload, __('messages.badge_updated'));
        } catch (ValidationException $e) {
            DB::rollBack();
            return ApiResponse::error($e->errors(), 422);
        } catch (\Exception $e) {
            DB::rollBack();
            Log::error('Badge update failed', ['error' => $e->getMessage()]);
            return ApiResponse::error(__('messages.something_went_wrong'), 500);
        }
    }

    public function destroy(string $id)
    {
        Log::info('Admin badge delete started', ['badge_id' => $id]);

        try {
            DB::beginTransaction();

            $badge = Badge::findOrFail($id);

            if (UserBadge::where('badge_id', $badge->id)->exists()) {
                return ApiResponse::error(__('messages.badge_already_assigned'), 422);
            }

            $badge->update(['is_active' => false]);

            DB::commit();

            Log::info('Admin badge deactivated', [
                'badge_id' => $badge->id,
                'admin_id' => auth()->id(),
            ]);

            return ApiResponse::success(null, __('messages.badge_deactivated'));
        } catch (\Exception $e) {
            DB::rollBack();
            Log::error('Badge delete failed', ['error' => $e->getMessage()]);
            return ApiResponse::error(__('messages.something_went_wrong'), 500);
        }
    }

    public function assign(Request $request, string $id)
    {
        Log::info('Admin badge manual assign started');

        try {
            DB::beginTransaction();

            $data = $request->validate([
                'user_id' => 'required|exists:users,id',
            ]);

            $badge = Badge::findOrFail($id);

            if (UserBadge::where([
                'badge_id' => $badge->id,
                'user_id'  => $data['user_id'],
            ])->exists()) {
                return ApiResponse::error(__('messages.badge_already_assigned'), 422);
            }

            UserBadge::create([
                'id'          => Str::uuid(),
                'user_id'     => $data['user_id'],
                'badge_id'    => $badge->id,
                'assigned_by' => auth()->id(),
                'assigned_at' => now(),
            ]);

            event(new \App\Events\NotifyBadgeEarned($data['user_id'], $badge));

            DB::commit();

            Log::info('Badge manually assigned', [
                'badge_id' => $badge->id,
                'user_id'  => $data['user_id'],
            ]);

            return ApiResponse::success(null, __('messages.badge_assigned'));
        } catch (ValidationException $e) {
            DB::rollBack();
            return ApiResponse::error($e->errors(), 422);
        } catch (\Exception $e) {
            DB::rollBack();
            Log::error('Manual badge assignment failed', ['error' => $e->getMessage()]);
            return ApiResponse::error(__('messages.something_went_wrong'), 500);
        }
    }

    public function revoke(string $badgeId, string $userId)
    {
        Log::info('Admin badge revoke started', compact('badgeId', 'userId'));

        try {
            DB::beginTransaction();

            $deleted = UserBadge::where([
                'badge_id' => $badgeId,
                'user_id'  => $userId,
            ])->delete();

            if (!$deleted) {
                return ApiResponse::error(__('messages.badge_not_assigned'), 404);
            }

            DB::commit();

            Log::info('Badge revoked successfully', compact('badgeId', 'userId'));

            return ApiResponse::success(null, __('messages.badge_revoked'));
        } catch (\Exception $e) {
            DB::rollBack();
            Log::error('Badge revoke failed', ['error' => $e->getMessage()]);
            return ApiResponse::error(__('messages.something_went_wrong'), 500);
        }
    }

    /**
     * Validate rules for the given trigger and return normalized array of rule items.
     * Accepts either a single object (e.g. ['count' => 5]) or array of objects.
     */
    protected function validateAndNormalizeRules(string $trigger, array $rules): array
    {
        $list = $this->normalizeRulesToArray($rules);
        $key = in_array($trigger, ['topic_approved', 'comment_created'], true) ? 'count' : 'votes';
        foreach ($list as $i => $item) {
            validator($item ?? [], [$key => 'required|integer|min:1'])->validate();
        }
        return $list;
    }

    /** Normalize rules to array of rule objects (single object becomes one-element array). */
    private function normalizeRulesToArray(array $rules): array
    {
        if (isset($rules['count']) || isset($rules['votes'])) {
            return [$rules];
        }
        return array_values($rules);
    }

    protected function validateRules(string $trigger, array $rules): void
    {
        $this->validateAndNormalizeRules($trigger, $rules);
    }

    /** Return presigned download URL for S3 icon (key). Legacy full URL returned as-is. */
    private function iconToPresignedUrl(?string $icon): ?string
    {
        if (empty($icon)) {
            return null;
        }
        if (str_contains($icon, '://')) {
            return $icon;
        }
        $url = $this->storage->presignedDownloadUrl(
            $icon,
            config('app.aws_temp_url_expires')
        );
        return $url ?: null;
    }

    /** Delete icon from S3. Accepts either S3 key or full URL (legacy). */
    private function deleteIconFromStorage(?string $iconKeyOrUrl): void
    {
        if (empty($iconKeyOrUrl)) {
            return;
        }

        try {
            $key = str_contains($iconKeyOrUrl, '://')
                ? ltrim(parse_url($iconKeyOrUrl, PHP_URL_PATH) ?? '', '/')
                : $iconKeyOrUrl;

            if ($key !== '') {
                $this->storage->delete($key);
            }
        } catch (\Throwable $e) {
            Log::warning('S3 deletion failed for icon: ' . $iconKeyOrUrl, [
                'error' => $e->getMessage(),
            ]);
        }
    }
}
