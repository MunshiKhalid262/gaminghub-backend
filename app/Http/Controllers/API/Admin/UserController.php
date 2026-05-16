<?php

namespace App\Http\Controllers\API\Admin;

use App\Http\Controllers\Controller;
use App\Constants\EmailTemplate;
use App\Constants\Role;
use App\Services\Mail\MailerContract;
use App\Models\User;
use App\Models\Level;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\{DB, Log, Hash};
use Illuminate\Validation\ValidationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Str;
use App\Helpers\ApiResponse;
use App\Helpers\DbHelper;
use App\Models\Role as ModelsRole;
use App\Models\VerificationToken;
use App\Services\TranslationService;

class UserController extends Controller
{
    protected TranslationService $translationService;
    protected MailerContract $mailer;

    public function __construct(TranslationService $translationService, MailerContract $mailer)
    {
        $this->translationService = $translationService;
        $this->mailer = $mailer;
    }
    public function index(Request $request)
    {
        Log::info(__METHOD__ . "(" . __LINE__ . "): Fetching user list...");
        try {
            // ✅ Validate query params
            $request->validate([
                'per_page' => 'sometimes|integer|min:1|max:100',
                'page' => 'sometimes|integer|min:1',
                'search' => 'sometimes|string|max:255',
                'status' => 'sometimes|in:active,inactive',
                'role' => 'sometimes|in:Super Admin,User,Author,Creator,Podcast Creator, Publisher',
            ]);
            Log::debug(__METHOD__ . "(" . __LINE__ . "): Validation successful for list request.");

            $query = User::with('roles')->whereDoesntHave('roles', function ($q) {
                $q->where('name', Role::SUPER_ADMIN); // exclude Super Admins from list
            });;

            // 🔍 Apply search on name or email
            if ($request->filled('search')) {
                $search = $request->get('search');
                $query->where(function ($q) use ($search) {
                    $q->where('name', 'LIKE', "%{$search}%")
                        ->orWhere('email', 'LIKE', "%{$search}%");
                });
            }

            // 📌 Filter by status or role if provided
            if ($request->filled('status')) {
                $query->where('status', $request->status);
            }
            if ($request->filled('role')) {
                $query->whereHas('roles', function ($q) use ($request) {
                    $q->where('name', $request->role);
                });
            }

            // 📄 Paginate
            $perPage = $request->get('per_page', 10);
            $users = $query->paginate($perPage);

            $users->getCollection()->transform(function ($user) {
                $user->is_author     = $user->hasRole(Role::AUTHOR);
                $user->is_influencer = $user->hasRole(Role::INFLUENCER);
                $user->is_creator    = $user->hasRole(Role::CREATOR);
                $user->is_podcast_creator = $user->hasRole(Role::PODCAST_CREATOR);
                $user->is_publisher    = $user->hasRole(Role::PUBLISHER);
                return $user;
            });

            Log::info(__METHOD__ . "(" . __LINE__ . "): User list fetched successfully.", [
                'count' => $users->total()
            ]);

            return ApiResponse::success($users, $this->translationService->getTranslationForApiResponse('user_list_fetched', 'messages'));
        } catch (ValidationException $e) {
            Log::warning(__METHOD__ . "(" . __LINE__ . "): Validation failed for user list.", ['errors' => $e->errors()]);
            return ApiResponse::error($this->translationService->getTranslationForApiResponse('something_went_wrong', 'messages'), 422, $e->errors()); // Validation errors are in the array

        } catch (\Throwable $e) {
            Log::error(__METHOD__ . "(" . __LINE__ . "): Failed to fetch user list.", ['error' => $e->getMessage()]);
            return ApiResponse::error($this->translationService->getTranslationForApiResponse('something_went_wrong', 'messages'), 500);
        }
    }

    // Create user
    public function store(Request $request)
    {
        Log::info(__METHOD__ . "(" . __LINE__ . "): Creating user...");
        try {
            DB::beginTransaction();

            $validated = $request->validate([
                'name' => 'required|string|max:100',
                'email' => 'required|email|unique:users,email',
                'password' => 'nullable|min:6|confirmed',
                'role' => 'required|in:Super Admin,User,Influencer,Author,Publisher',
                'level_id' => 'nullable|uuid|exists:levels,id',
                'status' => 'nullable|in:active,inactive',
            ]);
            Log::debug(__METHOD__ . "(" . __LINE__ . "): Validation successful.", ['email' => $validated['email']]);

            // Special logic for Author
            $password = null;
            $emailVerifiedAt = null;

            if ($validated['role'] !== 'Author') {

                if (empty($validated['password'])) {
                    throw ValidationException::withMessages([
                        'password' => ['Password is required for this role.']
                    ]);
                }

                $password = Hash::make($validated['password']);
                $emailVerifiedAt = now();
            }

            $user = User::create([
                'id' => (string) Str::uuid(),
                'name' => $validated['name'],
                'email' => $validated['email'],
                'password' => $password,
                'role' => $validated['role'],
                'level_id' => Level::where('from_points', 0)->value('id') ?? null,
                'status' => $validated['status'] ?? 'active',
                'email_verified_at' => $emailVerifiedAt,
            ]);

            // attach role
            $role = ModelsRole::where('name', $validated['role'])->first();
            if ($role) {
                $user->roles()->attach($role->id);
            }

            // If Author → Send Invitation OTP
            if ($validated['role'] === 'Author') {

                $rawToken = Str::random(64);

                VerificationToken::create([
                    'id' => (string) Str::uuid(),
                    'user_id' => $user->id,
                    'token' => hash('sha256', $rawToken),
                    'expires_at' => now()->addMinutes((int) env('OTP_EXPIRATION', 15)),
                ]);

                $verificationLink = config('app.rov_admin_url')
                    . '/author/verify-email?token=' . $rawToken;

                $this->mailer->send(
                    $user->email,
                    EmailTemplate::AUTHOR_INVITATION,
                    [
                        'name' => $user->name,
                        'verification_link' => $verificationLink,
                    ]
                );
            }

            DB::commit();
            Log::info(__METHOD__ . "(" . __LINE__ . "): User created.", ['id' => $user->id, 'email' => $user->email]);

            return ApiResponse::success($user, $this->translationService->getTranslationForApiResponse('user_created', 'messages'), 201);
        } catch (ValidationException $e) {
            Log::warning(__METHOD__ . "(" . __LINE__ . "): Validation failed.", ['errors' => $e->errors()]);
            return ApiResponse::error($e->errors(), 422);
        } catch (\Throwable $e) {
            DB::rollBack();
            Log::error(__METHOD__ . "(" . __LINE__ . "): User creation failed.", ['error' => $e->getMessage()]);
            return ApiResponse::error($this->translationService->getTranslationForApiResponse('something_went_wrong', 'messages'), 500);
        }
    }

    // Update user
    public function update(Request $request, $id)
    {
        Log::info(__METHOD__ . "(" . __LINE__ . "): Updating user...", ['id' => $id]);
        try {
            $user = User::findOrFail($id);

            $validated = $request->validate([
                'name' => 'sometimes|string|max:100',
                'email' => 'sometimes|email|unique:users,email,' . $user->id,
                'password' => 'nullable|min:6|confirmed',
                'role' => 'sometimes|in:Super Admin,User,Influencer,Author,Publisher',
                'level_id' => 'nullable|uuid|exists:levels,id',
                'status' => 'sometimes|in:active,inactive',
            ]);
            Log::debug(__METHOD__ . "(" . __LINE__ . "): Validation successful for update.", ['id' => $id]);

            DB::beginTransaction();

            if (!empty($validated['password'])) {
                $validated['password'] = Hash::make($validated['password']);
            }

            $user->update($validated);

            // Attach role
            $role = ModelsRole::where('name', $validated['role'])->first();
            if ($role) {
                $user->roles()->attach($role->id);
            }

            DB::commit();
            Log::info(__METHOD__ . "(" . __LINE__ . "): User updated.", ['id' => $user->id]);

            return ApiResponse::success($user, $this->translationService->getTranslationForApiResponse('user_updated', 'messages'));
        } catch (ModelNotFoundException $e) {
            Log::warning(__METHOD__ . "(" . __LINE__ . "): User not found.", ['id' => $id]);
            return ApiResponse::error($this->translationService->getTranslationForApiResponse('invalid_user', 'messages'), 404);
        } catch (ValidationException $e) {
            Log::warning(__METHOD__ . "(" . __LINE__ . "): Validation failed.", ['errors' => $e->errors()]);
            return ApiResponse::error($e->errors(), 422);
        } catch (\Throwable $e) {
            DB::rollBack();
            Log::error(__METHOD__ . "(" . __LINE__ . "): Update failed.", ['error' => $e->getMessage()]);
            return ApiResponse::error($this->translationService->getTranslationForApiResponse('something_went_wrong', 'messages'), 500);
        }
    }

    // User details
    public function show($id)
    {
        Log::info(__METHOD__ . "(" . __LINE__ . "): Fetching user...", ['id' => $id]);
        try {
            $user = User::findOrFail($id);
            Log::debug(__METHOD__ . "(" . __LINE__ . "): User fetched.", ['id' => $id]);
            return ApiResponse::success($user, $this->translationService->getTranslationForApiResponse('user_details_fetched', 'messages'));
        } catch (ModelNotFoundException $e) {
            Log::warning(__METHOD__ . "(" . __LINE__ . "): User not found.", ['id' => $id]);
            return ApiResponse::error($this->translationService->getTranslationForApiResponse('invalid_user', 'messages'), 404);
        } catch (\Throwable $e) {
            Log::error(__METHOD__ . "(" . __LINE__ . "): Fetch user failed.", ['error' => $e->getMessage()]);
            return ApiResponse::error($this->translationService->getTranslationForApiResponse('something_went_wrong', 'messages'), 500);
        }
    }

    // Delete user (soft delete)
    public function destroy($id)
    {
        Log::info(__METHOD__ . "(" . __LINE__ . "): Deleting user...", ['id' => $id]);
        try {
            $user = User::findOrFail($id);

            DB::beginTransaction();
            DbHelper::cleanupUserRelations($user);
            $user->forceDelete();
            DB::commit();

            Log::info(__METHOD__ . "(" . __LINE__ . "): User deleted (soft).", ['id' => $id]);
            return ApiResponse::success(null, $this->translationService->getTranslationForApiResponse('user_deleted', 'messages'));
        } catch (ModelNotFoundException $e) {
            Log::warning(__METHOD__ . "(" . __LINE__ . "): User not found for deletion.", ['id' => $id]);
            return ApiResponse::error($this->translationService->getTranslationForApiResponse('invalid_user', 'messages'), 404);
        } catch (\Throwable $e) {
            DB::rollBack();
            Log::error(__METHOD__ . "(" . __LINE__ . "): Deletion failed.", ['error' => $e->getMessage()]);
            return ApiResponse::error($this->translationService->getTranslationForApiResponse('something_went_wrong', 'messages'), 500);
        }
    }

    // Toggle status
    public function toggleStatus($id)
    {
        Log::info(__METHOD__ . "(" . __LINE__ . "): Toggling user status...", ['id' => $id]);
        try {
            $user = User::findOrFail($id);

            DB::beginTransaction();
            $user->status = $user->status === 'active' ? 'inactive' : 'active';
            $user->save();
            DB::commit();

            Log::info(__METHOD__ . "(" . __LINE__ . "): Status toggled.", ['id' => $id, 'status' => $user->status]);
            return ApiResponse::success($user, $this->translationService->getTranslationForApiResponse('user_status_updated', 'messages'));
        } catch (ModelNotFoundException $e) {
            Log::warning(__METHOD__ . "(" . __LINE__ . "): User not found for toggle.", ['id' => $id]);
            return ApiResponse::error($this->translationService->getTranslationForApiResponse('invalid_user', 'messages'), 404);
        } catch (\Throwable $e) {
            DB::rollBack();
            Log::error(__METHOD__ . "(" . __LINE__ . "): Toggle failed.", ['error' => $e->getMessage()]);
            return ApiResponse::error($this->translationService->getTranslationForApiResponse('something_went_wrong', 'messages'), 500);
        }
    }

    // Toggle verification
    public function toggleVerify($id)
    {
        Log::info(__METHOD__ . "(" . __LINE__ . "): Toggling user verification...", ['id' => $id]);
        try {
            $user = User::findOrFail($id);
            DB::beginTransaction();
            $user->is_verified = !$user->is_verified;
            $user->save();
            DB::commit();
            return ApiResponse::success([
                'user_id' => $user->id,
                'is_verified' => $user->is_verified
            ], 'User verification status updated successfully');
        } catch (\Exception $e) {
            DB::rollBack();
            Log::error(__METHOD__ . "(" . __LINE__ . "): Toggle verification failed.", ['error' => $e->getMessage()]);
            return ApiResponse::error($e->getMessage(), 500);
        }
    }

    // Toggle User ↔ Author
    public function toggleAuthor($id)
    {
        Log::info(__METHOD__ . "(" . __LINE__ . "): Toggling user role (Author/User) for userID: {$id}...");

        try {
            DB::beginTransaction();

            $user = User::findOrFail($id);
            $user->loadMissing('roles');

            // Super Admins cannot be assigned other roles
            if ($user->hasRole(Role::SUPER_ADMIN)) {
                return ApiResponse::error(
                    $this->translationService->getTranslationForApiResponse('action_not_allowed', 'messages'),
                    403
                );
            }

            // Resolve role model once — used for both attach and detach paths
            $authorRole = ModelsRole::where('name', Role::AUTHOR)->firstOrFail();
            $isAuthor   = $user->hasRole(Role::AUTHOR);

            Log::debug(__METHOD__ . "(" . __LINE__ . "): Role toggle calculated.", [
                'current_role' => $user->role,
                'new_role'     => $isAuthor ? Role::USER : Role::AUTHOR,
            ]);

            if (!$isAuthor) {
                // User → Author
                $user->roles()->syncWithoutDetaching([$authorRole->id]);
                $user->role = Role::AUTHOR;
                $user->save();

                if ($user->email_verified_at && !empty($user->password)) {
                    // CASE 1: Already verified — send reminder
                    $this->mailer->send($user->email, EmailTemplate::AUTHOR_ROLE_ASSIGNED, [
                        'name' => $user->name,
                    ]);

                    Log::info(__METHOD__ . "(" . __LINE__ . "): Author reminder email sent.", [
                        'user_id' => $user->id,
                    ]);
                } else {
                    // CASE 2: Not verified / no password — send invitation
                    VerificationToken::where('user_id', $user->id)->delete();

                    $rawToken = Str::random(64);

                    VerificationToken::create([
                        'id'         => (string) Str::uuid(),
                        'user_id'    => $user->id,
                        'token'      => hash('sha256', $rawToken),
                        'expires_at' => now()->addMinutes((int) env('OTP_EXPIRATION', 15)),
                    ]);

                    $verificationLink = config('app.rov_admin_url')
                        . '/author/verify-email?token=' . $rawToken;

                    $this->mailer->send($user->email, EmailTemplate::AUTHOR_INVITATION, [
                        'name'              => $user->name,
                        'verification_link' => $verificationLink,
                    ]);

                    Log::info(__METHOD__ . "(" . __LINE__ . "): Author invitation email sent.", [
                        'user_id' => $user->id,
                    ]);
                }
            } else {
                // Author → User
                $user->roles()->detach($authorRole->id);
                $user->role = Role::USER;
                $user->save();

                Log::info(__METHOD__ . "(" . __LINE__ . "): Author converted to User.", [
                    'user_id' => $user->id,
                ]);
            }

            DB::commit();

            // Refresh roles relationship so response reflects actual state
            $user->load('roles');

            return ApiResponse::success(
                $user,
                $this->translationService->getTranslationForApiResponse('user_role_updated', 'messages')
            );
        } catch (ModelNotFoundException $e) {
            Log::warning(__METHOD__ . "(" . __LINE__ . "): User not found.", ['id' => $id]);

            return ApiResponse::error(
                $this->translationService->getTranslationForApiResponse('invalid_user', 'messages'),
                404
            );
        } catch (\Throwable $e) {
            DB::rollBack();

            Log::error(__METHOD__ . "(" . __LINE__ . "): Role toggle failed.", [
                'error' => $e->getMessage(),
            ]);

            return ApiResponse::error(
                $this->translationService->getTranslationForApiResponse('something_went_wrong', 'messages'),
                500
            );
        }
    }

    // Toggle User ↔ Creator
    public function toggleCreator($id)
    {
        Log::info(__METHOD__ . "(" . __LINE__ . "): Toggling user role (Creator/User) for userID: {$id}...");

        try {
            DB::beginTransaction();

            $user = User::findOrFail($id);
            $user->loadMissing('roles');

            if ($user->hasRole(Role::SUPER_ADMIN)) {
                return ApiResponse::error(
                    $this->translationService->getTranslationForApiResponse('action_not_allowed', 'messages'),
                    403
                );
            }

            $creatorRole     = ModelsRole::where('name', Role::CREATOR)->firstOrFail();
            $influencerRole  = ModelsRole::where('name', Role::INFLUENCER)->firstOrFail();

            $isCreator = $user->hasRole(Role::CREATOR);

            Log::debug(__METHOD__ . "(" . __LINE__ . "): Role toggle calculated.", [
                'current_role' => $user->role,
                'new_role'     => $isCreator ? Role::USER : Role::CREATOR,
            ]);

            if (!$isCreator) {
                // ✅ Attach BOTH Creator + Influencer
                $user->roles()->syncWithoutDetaching([
                    $creatorRole->id,
                    $influencerRole->id
                ]);

                $user->save();

                $this->mailer->send($user->email, EmailTemplate::CREATOR_ROLE_ASSIGNED, [
                    'name'       => $user->name,
                    'login_link' => config('app.url') . '/login',
                ]);

                Log::info(__METHOD__ . "(" . __LINE__ . "): Creator + Influencer roles assigned.", [
                    'user_id' => $user->id,
                ]);
            } else {
                // ❌ Detach BOTH roles
                $user->roles()->detach([
                    $creatorRole->id,
                    $influencerRole->id
                ]);

                $user->role = Role::USER;
                $user->save();

                Log::info(__METHOD__ . "(" . __LINE__ . "): Creator & Influencer roles removed.", [
                    'user_id' => $user->id,
                ]);
            }

            DB::commit();

            $user->load('roles');

            return ApiResponse::success(
                $user,
                $this->translationService->getTranslationForApiResponse('user_role_updated', 'messages')
            );
        } catch (ModelNotFoundException $e) {
            Log::warning(__METHOD__ . "(" . __LINE__ . "): User not found.", ['id' => $id]);

            return ApiResponse::error(
                $this->translationService->getTranslationForApiResponse('invalid_user', 'messages'),
                404
            );
        } catch (\Throwable $e) {
            DB::rollBack();

            Log::error(__METHOD__ . "(" . __LINE__ . "): Creator role toggle failed.", [
                'error' => $e->getMessage(),
            ]);

            return ApiResponse::error(
                $this->translationService->getTranslationForApiResponse('something_went_wrong', 'messages'),
                500
            );
        }
    }

    public function togglePodcastCreator($id)
    {
        Log::info(__METHOD__ . "(" . __LINE__ . "): Toggling user role (Podcast Creator/User) for userID: {$id}...");

        try {
            DB::beginTransaction();

            $user = User::findOrFail($id);
            $user->loadMissing('roles');

            // Super Admins cannot be assigned other roles
            if ($user->hasRole(Role::SUPER_ADMIN)) {
                return ApiResponse::error(
                    $this->translationService->getTranslationForApiResponse('action_not_allowed', 'messages'),
                    403
                );
            }

            // Resolve role model once
            $podcastRole = ModelsRole::where('name', Role::PODCAST_CREATOR)->firstOrFail();
            $isPodcastCreator = $user->hasRole(Role::PODCAST_CREATOR);

            Log::debug(__METHOD__ . "(" . __LINE__ . "): Role toggle calculated.", [
                'current_role' => $user->role,
                'new_role'     => $isPodcastCreator ? Role::USER : Role::PODCAST_CREATOR,
            ]);

            if (!$isPodcastCreator) {
                // User → Podcast Creator
                $user->roles()->syncWithoutDetaching([$podcastRole->id]);

                if ($user->email_verified_at && !empty($user->password)) {
                    // CASE 1: Already verified — send reminder
                    $this->mailer->send($user->email, EmailTemplate::PODCAST_CREATOR_ROLE_ASSIGNED, [
                        'name' => $user->name,
                    ]);

                    Log::info(__METHOD__ . "(" . __LINE__ . "): Podcast Creator reminder email sent.", [
                        'user_id' => $user->id,
                    ]);
                } else {
                    return ApiResponse::success(
                        $user,
                        'User role updated to Podcast Creator. Please ask the user to set up their account by verifying their email and setting a password.'
                    );
                }
            } else {
                // Podcast Creator → User
                $user->roles()->detach($podcastRole->id);
                $user->role = Role::USER;
                $user->save();

                Log::info(__METHOD__ . "(" . __LINE__ . "): Podcast Creator converted to User.", [
                    'user_id' => $user->id,
                ]);
            }

            DB::commit();

            // Refresh roles
            $user->load('roles');

            return ApiResponse::success(
                $user,
                $this->translationService->getTranslationForApiResponse('user_role_updated', 'messages')
            );
        } catch (ModelNotFoundException $e) {
            Log::warning(__METHOD__ . "(" . __LINE__ . "): User not found.", ['id' => $id]);

            return ApiResponse::error(
                $this->translationService->getTranslationForApiResponse('invalid_user', 'messages'),
                404
            );
        } catch (\Throwable $e) {
            DB::rollBack();

            Log::error(__METHOD__ . "(" . __LINE__ . "): Role toggle failed.", [
                'error' => $e->getMessage(),
            ]);

            return ApiResponse::error(
                $this->translationService->getTranslationForApiResponse('something_went_wrong', 'messages'),
                500
            );
        }
    }

    public function authorList(Request $request)
    {
        Log::info(__METHOD__ . "(" . __LINE__ . "): Fetching author list...");

        try {
            // Validate query params
            $request->validate([
                'per_page' => 'sometimes|integer|min:1|max:100',
                'page'     => 'sometimes|integer|min:1',
                'search'   => 'sometimes|string|max:255',
            ]);

            $query = User::query()
                ->select(['id', 'name', 'email']) // 🎯 only required fields
                ->whereHas('roles', function ($q) {
                    $q->where('name', Role::AUTHOR);
                });

            // Search (name/email)
            if ($request->filled('search')) {
                $search = $request->get('search');
                $query->where(function ($q) use ($search) {
                    $q->where('name', 'LIKE', "%{$search}%")
                        ->orWhere('email', 'LIKE', "%{$search}%");
                });
            }

            // Pagination
            $perPage = $request->get('per_page', 10);
            $authors = $query->paginate($perPage);

            Log::info(__METHOD__ . "(" . __LINE__ . "): Author list fetched successfully.", [
                'count' => $authors->total()
            ]);

            return ApiResponse::success(
                $authors,
                $this->translationService->getTranslationForApiResponse('author_list_fetched', 'messages')
            );
        } catch (ValidationException $e) {
            Log::warning(__METHOD__ . "(" . __LINE__ . "): Validation failed for author list.", [
                'errors' => $e->errors()
            ]);

            return ApiResponse::error(
                $this->translationService->getTranslationForApiResponse('something_went_wrong', 'messages'),
                422,
                $e->errors()
            );
        } catch (\Throwable $e) {
            Log::error(__METHOD__ . "(" . __LINE__ . "): Failed to fetch author list.", [
                'error' => $e->getMessage()
            ]);

            return ApiResponse::error(
                $this->translationService->getTranslationForApiResponse('something_went_wrong', 'messages'),
                500
            );
        }
    }

    public function togglePublisher($id)
    {
        Log::info(__METHOD__ . "(" . __LINE__ . "): Toggling Publisher role for userID: {$id}...");

        try {
            DB::beginTransaction();

            $user = User::findOrFail($id);
            $user->loadMissing('roles');

            if ($user->hasRole(Role::SUPER_ADMIN)) {
                return ApiResponse::error(
                    $this->translationService->getTranslationForApiResponse('action_not_allowed', 'messages'),
                    403
                );
            }

            $publisherRole = ModelsRole::where('name', Role::PUBLISHER)->firstOrFail();

            $hasRole = $user->hasRole(Role::PUBLISHER);

            Log::debug(__METHOD__ . "(" . __LINE__ . "): Role toggle calculated.", [
                'user_id' => $user->id,
                'role'    => Role::PUBLISHER,
                'action'  => $hasRole ? 'detach' : 'attach',
            ]);

            if (!$hasRole) {

                // Attach Publisher role
                $user->roles()->syncWithoutDetaching([
                    $publisherRole->id
                ]);

                Log::info(__METHOD__ . "(" . __LINE__ . "): Publisher role assigned.", [
                    'user_id' => $user->id,
                ]);
            } else {

                // Remove Publisher role
                $user->roles()->detach([
                    $publisherRole->id
                ]);

                Log::info(__METHOD__ . "(" . __LINE__ . "): Publisher role removed.", [
                    'user_id' => $user->id,
                ]);
            }

            DB::commit();

            $user->load('roles');

            return ApiResponse::success(
                $user,
                $this->translationService->getTranslationForApiResponse('user_role_updated', 'messages')
            );
        } catch (ModelNotFoundException $e) {

            Log::warning(__METHOD__ . "(" . __LINE__ . "): User not found.", [
                'id' => $id
            ]);

            return ApiResponse::error(
                $this->translationService->getTranslationForApiResponse('invalid_user', 'messages'),
                404
            );
        } catch (\Throwable $e) {

            DB::rollBack();

            Log::error(__METHOD__ . "(" . __LINE__ . "): Publisher role toggle failed.", [
                'error' => $e->getMessage(),
            ]);

            return ApiResponse::error(
                $this->translationService->getTranslationForApiResponse('something_went_wrong', 'messages'),
                500
            );
        }
    }

    public function bulkUpdateUsers(Request $request)
    {
        Log::info(__METHOD__ . "(" . __LINE__ . "): Bulk user update initiated.");

        try {
            $validated = $request->validate([
                'users' => ['required', 'array', 'min:1'],
                'users.*' => ['required', 'uuid', 'exists:users,id'],

                'values' => ['required', 'array'],

                'values.is_author' => ['nullable', 'boolean'],
                'values.is_publisher' => ['nullable', 'boolean'],
                'values.is_creator' => ['nullable', 'boolean'],
                'values.is_podcast_creator' => ['nullable', 'boolean'],
                'values.is_verified' => ['nullable', 'boolean'],
                'values.status' => ['nullable', 'in:active,inactive'],
            ]);

            DB::beginTransaction();

            $users = User::with('roles')
                ->whereIn('id', $validated['users'])
                ->get();

            $roleMap = [
                'is_author' => Role::AUTHOR,
                'is_publisher' => Role::PUBLISHER,
                'is_creator' => Role::CREATOR,
                'is_podcast_creator' => Role::PODCAST_CREATOR,
            ];

            // preload all required roles
            $roles = ModelsRole::whereIn('name', array_values($roleMap))
                ->get()
                ->keyBy('name');

            foreach ($users as $user) {

                if ($user->hasRole(Role::SUPER_ADMIN)) {

                    Log::warning(__METHOD__ . "(" . __LINE__ . "): Skipping Super Admin.", [
                        'user_id' => $user->id,
                    ]);

                    continue;
                }

                /**
                 * Role Updates
                 */
                foreach ($roleMap as $field => $roleName) {

                    $value = $validated['values'][$field] ?? null;

                    // null = unchanged
                    if ($value === null) {
                        continue;
                    }

                    $role = $roles[$roleName] ?? null;

                    if (!$role) {
                        continue;
                    }

                    $hasRole = $user->hasRole($roleName);

                    // true => attach
                    if ($value === true && !$hasRole) {

                        $user->roles()->syncWithoutDetaching([
                            $role->id
                        ]);

                        Log::info(__METHOD__ . "(" . __LINE__ . "): Role attached.", [
                            'user_id' => $user->id,
                            'role' => $roleName,
                        ]);
                    }

                    // false => detach
                    if ($value === false && $hasRole) {

                        $user->roles()->detach([
                            $role->id
                        ]);

                        Log::info(__METHOD__ . "(" . __LINE__ . "): Role detached.", [
                            'user_id' => $user->id,
                            'role' => $roleName,
                        ]);
                    }
                }

                /**
                 * Verification Update
                 */
                if (
                    array_key_exists('is_verified', $validated['values']) &&
                    $validated['values']['is_verified'] !== null
                ) {

                    $user->is_verified = $validated['values']['is_verified'];
                }

                /**
                 * Status Update
                 */
                if (
                    array_key_exists('status', $validated['values']) &&
                    $validated['values']['status'] !== null
                ) {

                    $user->status = $validated['values']['status'];
                }

                $user->save();
            }

            DB::commit();

            return ApiResponse::success(
                [],
                $this->translationService->getTranslationForApiResponse(
                    'user_role_updated',
                    'messages'
                )
            );
        } catch (ValidationException $e) {

            Log::warning(__METHOD__ . "(" . __LINE__ . "): Validation failed.", [
                'errors' => $e->errors(),
            ]);

            return ApiResponse::error(
                $e->errors(),
                422
            );
        } catch (\Throwable $e) {

            DB::rollBack();

            Log::error(__METHOD__ . "(" . __LINE__ . "): Bulk user update failed.", [
                'error' => $e->getMessage(),
            ]);

            return ApiResponse::error(
                $this->translationService->getTranslationForApiResponse(
                    'something_went_wrong',
                    'messages'
                ),
                500
            );
        }
    }

    public function bulkDeleteUsers(Request $request)
    {
        Log::info(__METHOD__ . "(" . __LINE__ . "): Bulk user delete initiated.");

        try {

            $validated = $request->validate([
                'users' => ['required', 'array', 'min:1'],
                'users.*' => ['required', 'uuid', 'exists:users,id'],
            ]);

            DB::beginTransaction();

            $users = User::with('roles')
                ->whereIn('id', $validated['users'])
                ->get();

            $deletedUsers = [];
            $skippedUsers = [];

            foreach ($users as $user) {

                /**
                 * Prevent Super Admin deletion
                 */
                if ($user->hasRole(Role::SUPER_ADMIN) || $user->hasRole(Role::ADMIN)) {

                    $skippedUsers[] = [
                        'id' => $user->id,
                        'reason' => 'Super Admin or Admin cannot be deleted',
                    ];

                    Log::warning(__METHOD__ . "(" . __LINE__ . "): Super Admin or Admin delete skipped.", [
                        'user_id' => $user->id,
                    ]);

                    continue;
                }

                Log::info(__METHOD__ . "(" . __LINE__ . "): Deleting user.", [
                    'user_id' => $user->id,
                ]);

                /**
                 * Cleanup relations before deletion
                 */
                DbHelper::cleanupUserRelations($user);

                /**
                 * force Delete user
                 */
                $user->forceDelete();

                $deletedUsers[] = $user->id;
            }

            DB::commit();

            return ApiResponse::success([
                'deleted_users' => $deletedUsers,
                'skipped_users' => $skippedUsers,
            ], 'Users deleted successfully.');
        } catch (ValidationException $e) {

            Log::warning(__METHOD__ . "(" . __LINE__ . "): Validation failed.", [
                'errors' => $e->errors(),
            ]);

            return ApiResponse::error(
                $e->errors(),
                422
            );
        } catch (\Throwable $e) {

            DB::rollBack();

            Log::error(__METHOD__ . "(" . __LINE__ . "): Bulk user delete failed.", [
                'error' => $e->getMessage(),
            ]);

            return ApiResponse::error(
                $this->translationService->getTranslationForApiResponse(
                    'something_went_wrong',
                    'messages'
                ),
                500
            );
        }
    }
}
