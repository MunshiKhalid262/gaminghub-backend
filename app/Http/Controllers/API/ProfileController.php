<?php

namespace App\Http\Controllers\API;

use App\Constants\Role;
use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use App\Helpers\{ApiResponse, TranslationHelper};
use App\Models\ForumComment;
use App\Models\ForumTopic;
use App\Models\ForumVote;
use Illuminate\Validation\ValidationException;
use App\Services\Storage\S3StorageService;
use App\Services\TranslationService;
use App\Services\ImageService;
use App\Models\ReferralCode;
use App\Models\User;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

class ProfileController extends Controller
{
    protected S3StorageService $storage;
    protected TranslationService $translationService;
    protected ImageService $imageService;

    public function __construct(S3StorageService $storage, TranslationService $translationService, ImageService $imageService)
    {
        $this->storage = $storage;
        $this->translationService = $translationService;
        $this->imageService = $imageService;
    }
    // Fetch user profile details
    public function fetchProfile(Request $request)
    {
        Log::info(__METHOD__ . "(" . __LINE__ . "): Fetch profile process started...");
        try {
            $authUser = auth('sanctum')->user(); // may be null (public)
            $requestedUserId = $request->get('user_id');

            // ------------------------------
            // CASE A: user_id provided => fetch another user's profile
            // ------------------------------
            if ($requestedUserId) {

                $user = User::with(['translations', 'tags', 'level', 'league', 'roles', 'badges'])
                    ->withCount(['posts', 'followers', 'following'])
                    ->findOrFail($requestedUserId);

                // is_self logic
                $isSelf = $authUser && $authUser->id == $requestedUserId;

                // follow check only if authUser exists
                $isFollowed = false;
                if ($authUser) {
                    $isFollowed = DB::table('user_follows')
                        ->where('user_id', $authUser->id)
                        ->where('creator_id', $requestedUserId)
                        ->exists();
                }
            }
            // ------------------------------
            // CASE B: No user_id => fetch auth user profile
            // ------------------------------
            else {
                if (!$authUser) {
                    // cannot fetch self if not authenticated
                    return ApiResponse::error($this->translationService->getTranslationForApiResponse('authentication_required', 'messages'), 401);
                }

                $user = $authUser->load(['translations', 'tags', 'level', 'league', 'roles', 'badges'])
                    ->loadCount(['posts', 'followers', 'following']);

                $isSelf = true;
                $isFollowed = false;
            }

            // translation
            $user = TranslationHelper::applyToModels($user);

            $user->is_author     = $user->hasRole(Role::AUTHOR);
            $user->is_influencer = $user->hasRole(Role::INFLUENCER);
            $user->is_creator    = $user->hasRole(Role::CREATOR);

            // avatar URL
            if ($user->avatar) {
                $user->avatar_url = $this->storage->presignedDownloadUrl(
                    $user->avatar,
                    config('app.aws_temp_url_expires')
                );
            }

            // cover URL
            if ($user->cover) {
                $user->cover_url = $this->storage->presignedDownloadUrl(
                    $user->cover,
                    config('app.aws_temp_url_expires')
                );
            }

            // check Twitch linked
            $social = $user->socialAccounts()
                ->where('provider', 'twitch')
                ->first();

            $user->can_live = $social && $social->provider_id ? true : false;

            $user->setRelation('badges', $user->badges->map(function ($badge) {
                return [
                    'icon' => $badge->icon
                        ? $this->storage->presignedDownloadUrl(
                            $badge->icon,
                            config('app.aws_temp_url_expires')
                        )
                        : null,
                    'name' => $badge->name,
                    'description' => $badge->description,
                    'code' => $badge->code,
                ];
            }));

            // Get level information
            $levelInfo = $user->getLevelInfo();
            $userData = $user->toArray();
            if ($levelInfo) {
                $userData['level'] = $levelInfo;
            }

            // Include user's referral code with full details (first one if multiple)
            $referralCode = ReferralCode::where('owner_user_id', $user->id)->first();
            if ($referralCode) {
                $userData['referral_code'] = $referralCode->code;
                $userData['referral_code_type'] = $referralCode->type;
                $userData['referral_code_details'] = [
                    'code'       => $referralCode->code,
                    'type'       => $referralCode->type,
                    'max_usage'  => $referralCode->max_usage,
                    'used_count' => $referralCode->used_count,
                    'expires_at' => $referralCode->expires_at?->format('c'),
                    'is_usable'  => $referralCode->isUsable(),
                ];
            } else {
                $userData['referral_code'] = null;
                $userData['referral_code_type'] = null;
                $userData['referral_code_details'] = null;
            }

            // forum topics, votes (given + received), comments — all scoped to this user
            $userData['community_stats'] = [

                // Forum topics created by this user (approved + visible only)
                'posts' => ForumTopic::where('user_id', $user->id)
                    ->where('status', 'approved')
                    ->where('is_hidden', false)
                    ->count(),

                // Forum comments made by this user (visible, top-level + replies)
                'comments' => ForumComment::where('user_id', $user->id)
                    ->where('is_hidden', false)
                    ->count(),

                // Total votes cast by this user across topics and comments
                'votes_cast_count' => ForumVote::where('user_id', $user->id)->count(),

                // Total votes received on this user's topics and comments
                'votes_received_count' => ForumVote::where('votable_type', 'topic')
                    ->whereIn(
                        'votable_id',
                        ForumTopic::where('user_id', $user->id)->pluck('id')
                    )->count()
                    +
                    ForumVote::where('votable_type', 'comment')
                    ->whereIn(
                        'votable_id',
                        ForumComment::where('user_id', $user->id)->pluck('id')
                    )->count(),
            ];

            Log::info(__METHOD__ . "(" . __LINE__ . "): Profile fetched successfully.");

            return ApiResponse::success([
                'user' => $userData,
                'is_self' => $isSelf,
                'is_followed' => $isFollowed
            ], $this->translationService->getTranslationForApiResponse('fetch_profile_success', 'messages'));
        } catch (\Throwable $e) {
            Log::error(__METHOD__ . "(" . __LINE__ . "): Fetch profile error.", [
                'error' => $e->getMessage()
            ]);
            return ApiResponse::error($this->translationService->getTranslationForApiResponse('something_went_wrong', 'messages'), 500);
        }
    }

    // Update profile
    public function updateProfile(Request $request)
    {
        Log::info(__METHOD__ . "(" . __LINE__ . "): Update profile process started...");

        try {
            DB::beginTransaction();

            $user = $request->user('sanctum')->load(['translations', 'tags', 'level']);

            /*
        |--------------------------------------------------------------------------
        | 1. Validate Request
        |--------------------------------------------------------------------------
        */

            $validated = $request->validate([
                'name' => 'nullable|string|max:255',
                'username' => 'nullable|string|max:255|unique:users,username,' . $user->id,
                'dob' => 'nullable|date',
                'country' => 'nullable|string|max:255',
                'bio' => 'nullable|string',
                'phone' => 'nullable|string|max:15',
                'avatar' => 'nullable|image|mimes:jpeg,png,jpg|max:2048',
                'cover' => 'nullable|image|mimes:jpeg,png,jpg|max:4096',
                'website' => 'nullable|url|max:255',
                'discord_url' => 'nullable|url|max:255',
                'twitter_url' => 'nullable|url|max:255',
                'instagram_url' => 'nullable|url|max:255',
                'tags' => 'nullable|array|min:1|max:5',
                'tags.*' => 'uuid|exists:tags,id',
            ]);

            Log::debug(__METHOD__ . "(" . __LINE__ . "): Validation successful.");

            /*
        |--------------------------------------------------------------------------
        | 2. Upload Files
        |--------------------------------------------------------------------------
        */

            $data = collect($validated)->only([
                'name',
                'username',
                'dob',
                'country',
                'bio',
                'phone',
                'website',
                'discord_url',
                'twitter_url',
                'instagram_url'
            ])->toArray();

            if ($request->hasFile('avatar')) {

                $file = $request->file('avatar');

                // 2. Optimize the image to WebP (hitting the ~20KB target)
                $optimizedContent = $this->imageService->optimize(
                    $file,
                    config('media.profiles.width'),
                    config('media.profiles.height'),
                    config('media.profiles.quality')
                );

                // 3. Generate a new, secure filename
                $filename = 'avatars/' . Str::uuid() . '.webp';

                $uploadSuccess = $this->storage->put($filename, $optimizedContent);
                if (!$uploadSuccess) {
                    throw new \Exception("Failed to upload avatar to S3");
                }

                if (!empty($user->avatar)) {
                    try {
                        $this->storage->delete($user->avatar);
                    } catch (\Throwable $e) {
                        Log::warning(__METHOD__ . "(" . __LINE__ . "): Failed to delete old avatar.", [
                            'user_id' => $user->id,
                            'avatar' => $user->avatar,
                            'error' => $e->getMessage()
                        ]);
                    }
                }

                $data['avatar'] = $filename;
            }

            if ($request->hasFile('cover')) {

                $file = $request->file('cover');

                // 2. Optimize the image to WebP (hitting the ~150KB target)
                $optimizedContent = $this->imageService->optimize(
                    $file,
                    config('media.covers.width'),
                    config('media.covers.height'),
                    config('media.covers.quality')
                );

                // 3. Generate a new, secure filename
                $filename = 'covers/' . Str::uuid() . '.webp';

                $uploadSuccess = $this->storage->put($filename, $optimizedContent);
                if (!$uploadSuccess) {
                    throw new \Exception("Failed to upload cover to S3");
                }

                if (!empty($user->cover)) {
                    try {
                        $this->storage->delete($user->cover);
                    } catch (\Throwable $e) {
                        Log::warning(__METHOD__ . "(" . __LINE__ . "): Failed to delete old cover.", [
                            'user_id' => $user->id,
                            'cover' => $user->cover,
                            'error' => $e->getMessage()
                        ]);
                    }
                }

                $data['cover'] = $filename;
            }

            /*
        |--------------------------------------------------------------------------
        | 3. Update Users Table
        |--------------------------------------------------------------------------
        */

            $user->update($data);

            /*
        |--------------------------------------------------------------------------
        | 4. Update Translations
        |--------------------------------------------------------------------------
        */

            TranslationHelper::updateLiteralsFromConfig($user, $validated);

            /*
        |--------------------------------------------------------------------------
        | Sync Tags
        |--------------------------------------------------------------------------
        */

            if (isset($validated['tags'])) {
                $user->tags()->sync($validated['tags']);

                Log::info(__METHOD__ . "(" . __LINE__ . "): Tags updated successfully.", [
                    'user_id' => $user->id,
                    'tags' => $validated['tags']
                ]);
            }

            /*
        |--------------------------------------------------------------------------
        | 5. Reload Model Relations
        |--------------------------------------------------------------------------
        */

            $user->refresh()->load(['translations', 'tags', 'level']);

            /*
        |--------------------------------------------------------------------------
        | 6. Prepare Response
        |--------------------------------------------------------------------------
        */

            $responseUser = TranslationHelper::applyToModels($user);

            if (!empty($user->avatar)) {
                $responseUser['avatar_url'] = $this->storage->presignedDownloadUrl(
                    $user->avatar,
                    config('app.aws_temp_url_expires')
                );
            }

            if (!empty($user->cover)) {
                $responseUser['cover_url'] = $this->storage->presignedDownloadUrl(
                    $user->cover,
                    config('app.aws_temp_url_expires')
                );
            }

            $levelInfo = $user->getLevelInfo();
            if ($levelInfo) {
                $responseUser['level'] = $levelInfo;
            }

            DB::commit();

            Log::info(__METHOD__ . "(" . __LINE__ . "): Profile updated successfully.");

            return ApiResponse::success([
                'user' => $responseUser
            ], $this->translationService->getTranslationForApiResponse('profile_update_success', 'messages'));
        } catch (ValidationException $e) {

            Log::warning(__METHOD__ . "(" . __LINE__ . "): Validation failed during profile update.", [
                'errors' => $e->errors()
            ]);

            return ApiResponse::error($e->errors(), 422);
        } catch (\Throwable $e) {

            DB::rollBack();

            Log::error(__METHOD__ . "(" . __LINE__ . "): Profile update error.", [
                'error' => $e->getMessage()
            ]);

            return ApiResponse::error(
                $this->translationService->getTranslationForApiResponse('something_went_wrong', 'messages'),
                500
            );
        }
    }
}
