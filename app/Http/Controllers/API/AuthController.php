<?php

namespace App\Http\Controllers\API;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use App\Models\{League, ReferralCode, Referral, ReferralEvent, User, Level, VerificationToken, RefreshToken, Role as ModelsRole, Tag};
use App\Constants\{Role, Status, EmailTemplate as EmailTemplateConst};
use Illuminate\Support\Facades\{Auth, Hash, DB};
use App\Helpers\{ApiResponse, FrontendRedirectResolver, RefreshTokenManager as RTM, TranslationHelper};
use Illuminate\Validation\ValidationException;
use Illuminate\Support\Str;
use App\Services\Mail\MailerContract;
use App\Services\ReferralCodeService;
use App\Services\TranslationService;
use Illuminate\Support\Facades\Log;
use Laravel\Socialite\Facades\Socialite;

class AuthController extends Controller
{
    protected MailerContract $mailer;
    protected TranslationService $translationService;

    public function __construct(MailerContract $mailer, TranslationService $translationService)
    {
        $this->mailer = $mailer;
        $this->translationService = $translationService;
    }

    /**
     * User registration
     *
     * @param Request $request
     * @return \Illuminate\Http\Response
     */
    public function register(Request $request)
    {
        Log::info(__METHOD__ . "(" . __LINE__ . "): Registration process started...");
        try {
            DB::beginTransaction();
            $validated = $request->validate([
                'name' => 'required|string|max:100',
                'email' => 'required|email',
                'password' => 'required|min:6|confirmed',
                'tags' => 'required|array|min:1|max:5',
                'tags.*' => 'uuid|exists:tags,id',
                'referral_code' => 'nullable|string|max:50',
            ]);
            Log::debug(__METHOD__ . "(" . __LINE__ . "): Validation successful.");

            $user = User::where('email', $validated['email'])->first();

            if ($user) {
                if ($user->email_verified_at) {
                    Log::warning(__METHOD__ . "(" . __LINE__ . "): Email already registered.", ['email' => $user->email,]);
                    // Already verified → block
                    return ApiResponse::error($this->translationService->getTranslationForApiResponse('email_already_registered', 'messages'), 400);
                }

                Log::info(__METHOD__ . "(" . __LINE__ . "): Updating unverified user.", ['email' => $user->email,]);

                // User exists but not verified, update user info
                $user->update([
                    'name' => $validated['name'],
                    'password' => Hash::make($validated['password']),
                ]);

                // Remove old tokens
                VerificationToken::where('user_id', $user->id)->delete();
                Log::debug(__METHOD__ . "(" . __LINE__ . "): Old verification tokens deleted.");
            } else {

                $user = User::create([
                    'id' => (string) Str::uuid(),
                    'name' => $validated['name'],
                    'email' => $validated['email'],
                    'password' => Hash::make($validated['password']),
                    'role' => Role::USER,
                    'level_id' => Level::where('from_points', 0)->value('id') ?? null,
                ]);
                Log::info(__METHOD__ . "(" . __LINE__ . "): New user created.", ['email' => $user->email,]);
            }

            // sync tags
            if (isset($validated['tags'])) {
                $user->tags()->sync($validated['tags']);
            }

            // Apply optional referral code (someone's code who referred this user)
            $referralResult = null;
            if (!empty(trim($validated['referral_code'] ?? ''))) {
                $referralResult = app(ReferralCodeService::class)->applyCodeForUser(
                    $validated['referral_code'],
                    $user->id,
                    false
                );
            }

            // generate 6-digit OTP
            $otp = rand(100000, 999999);

            VerificationToken::create([
                'id' => (string) Str::uuid(),
                'user_id' => $user->id,
                'token' => $otp,
                'expires_at' => now()->addMinutes((int) env('OTP_EXPIRATION', 15)),
            ]);
            Log::info(__METHOD__ . "(" . __LINE__ . "): OTP generated.");

            DB::commit();

            // Load level relationship and get level info
            $user->load('level');
            $levelInfo = $user->getLevelInfo();
            $userData = $user->toArray();
            if ($levelInfo) {
                $userData['level'] = $levelInfo;
            }

            // Build success payload; include referral_code_applied and message when referral was sent
            $successPayload = [
                'user' => $userData,
            ];
            if ($referralResult !== null) {
                $successPayload['referral_code_applied'] = $referralResult['applied'];
                if (!$referralResult['applied']) {
                    $successPayload['referral_code_message'] = $this->translationService->getTranslationForApiResponse('referral_code_invalid_or_limit', 'messages');
                }
            }
            if (config('app.test_mode')) {
                $successPayload['otp'] = $otp;
            }

            // Return OTP in response if in test mode
            if (config('app.test_mode')) {
                Log::debug(__METHOD__ . "(" . __LINE__ . "): Returning OTP in response (test mode).");
                return ApiResponse::success($successPayload, $this->translationService->getTranslationForApiResponse('registration_success', 'messages'));
            }

            // Send OTP via SES
            $this->mailer->send($user->email, EmailTemplateConst::REGISTRATION_SUCESS, [
                'name' => $user->name,
                'otp' => $otp,
                'expiry' => env('OTP_EXPIRATION', 15),
            ]);
            Log::info(__METHOD__ . "(" . __LINE__ . "): Registration OTP email sent.", ['email' => $user->email,]);

            return ApiResponse::success($successPayload, $this->translationService->getTranslationForApiResponse('registration_success', 'messages'));
        } catch (ValidationException $e) {
            Log::warning(__METHOD__ . "(" . __LINE__ . "): Validation failed.", ['errors' => $e->errors()]);
            return ApiResponse::error($this->translationService->getTranslationForApiResponse('validation_failed', 'messages') ?? 'Validation failed', 422, $e->errors());
        } catch (\Throwable $e) {
            DB::rollBack();
            Log::error(__METHOD__ . "(" . __LINE__ . "): Registration failed with exception.", ['error' => $e->getMessage(),]);
            return ApiResponse::error($this->translationService->getTranslationForApiResponse('registration_failed', 'messages'), 500);
        }
    }

    /**
     * User Email verification
     *
     * @param Request $request
     * @return \Illuminate\Http\Response
     */
    public function verifyEmail(Request $request)
    {
        Log::info(__METHOD__ . "(" . __LINE__ . "): Email Verification process started...");
        try {
            DB::beginTransaction();
            $request->validate([
                'email' => 'required|email',
                'token' => 'required|string',
                'referral_code' => 'nullable|string|max:50',
            ]);
            Log::debug(__METHOD__ . "(" . __LINE__ . "): Validation successful.");

            $user = User::where('email', $request->email)->firstOrFail();
            $record = VerificationToken::where('user_id', $user->id)
                ->where('token', $request->token)
                ->where('expires_at', '>=', now())
                ->first();

            if (!$record) {
                Log::warning(__METHOD__ . "(" . __LINE__ . "): Invalid OTP attempt.", ['user_id' => $user->id, 'otp' => $request->token,]);
                return ApiResponse::error($this->translationService->getTranslationForApiResponse('invalid_otp', 'messages'), 400);
            }

            $user->update(['email_verified_at' => now()]);

            // Remove used token
            $record->delete();

            // If referral_code in params: create signup_completed event (get referral code id from ReferralCode table)
            $referralCodeParam = isset($request->referral_code) ? trim((string) $request->referral_code) : '';
            if ($referralCodeParam !== '') {
                $normalizedCode = Str::upper(Str::replace(' ', '', $referralCodeParam));
                $referralCode = ReferralCode::where('code', $normalizedCode)->first();
                if (!$referralCode) {
                    $result = app(ReferralCodeService::class)->applyCodeForUser($referralCodeParam, $user->id, true);
                    $referralCode = isset($result['referral']) ? $result['referral']->referralCode : null;
                }
                if ($referralCode) {
                    $referral = Referral::where('referred_user_id', $user->id)->where('referral_code_id', $referralCode->id)->first();
                    if (!$referral) {
                        $result = app(ReferralCodeService::class)->applyCodeForUser($referralCodeParam, $user->id, true);
                        $referral = $result['referral'] ?? null;
                    }
                    if ($referral) {
                        $referral->update(['is_otp_verified' => true]);
                    }
                    $device = ReferralEvent::resolveDeviceFromRequest($request);
                    ReferralEvent::create([
                        'referral_code_id' => $referralCode->id,
                        'event_type'       => ReferralEvent::TYPE_SIGNUP_COMPLETED,
                        'device'           => $device,
                        'meta_json'        => null,
                    ]);
                    Log::info(__METHOD__ . "(" . __LINE__ . "): Referral signup_completed event captured.", ['referral_code_id' => $referralCode->id]);
                    // Reward referrer (user/influencer) when registration is complete
                    app(ReferralCodeService::class)->rewardUserBasedOnReferralJoining($referralCode->owner_user_id);
                    // Reward the user who used the referral code (referred user)
                    app(ReferralCodeService::class)->rewardReferredUserForSignup($user->id);
                }
            }

            DB::commit();
            Log::info(__METHOD__ . "(" . __LINE__ . "): Email verified successfully.", ['email' => $request->email,]);
            return ApiResponse::success([], $this->translationService->getTranslationForApiResponse('email_verification_success', 'messages'));
        } catch (ValidationException $e) {
            Log::warning(__METHOD__ . "(" . __LINE__ . "): Validation failed.", ['errors' => $e->errors()]);
            return ApiResponse::error($this->translationService->getTranslationForApiResponse('validation_failed', 'messages') ?? 'Validation failed', 422, $e->errors());
        } catch (\Throwable $e) {
            DB::rollBack();
            Log::error(__METHOD__ . "(" . __LINE__ . "): Email verification failed with exception.", ['error' => $e->getMessage(),]);
            return ApiResponse::error($this->translationService->getTranslationForApiResponse('email_verification_failed', 'messages'), 500);
        }
    }

    public function verifyAuthorEmail(Request $request)
    {
        $request->validate([
            'token' => 'required|string'
        ]);

        $hashedToken = hash('sha256', $request->token);

        $record = VerificationToken::where('token', $hashedToken)
            ->where('expires_at', '>=', now())
            ->first();

        if (!$record) {
            return ApiResponse::error('Invalid or expired token', 400);
        }

        $user = User::where('id', $record->user_id)
            ->where('role', 'Author')
            ->first();

        if (!$user) {
            return ApiResponse::error('Invalid user', 400);
        }

        $user->update([
            'email_verified_at' => now()
        ]);

        // delete token after use
        $record->delete();

        // Generate NEW token for password setup
        $passwordToken = Str::random(64);

        VerificationToken::create([
            'id' => (string) Str::uuid(),
            'user_id' => $user->id,
            'token' => hash('sha256', $passwordToken),
            'expires_at' => now()->addMinutes((int) env('OTP_EXPIRATION', 15)),
        ]);

        return ApiResponse::success([
            'password_token' => $passwordToken
        ], 'Email verified successfully');
    }

    public function resendAuthorVerification(Request $request)
    {
        $request->validate([
            'email' => 'required|email'
        ]);

        $user = User::where('email', $request->email)
            ->where('role', 'Author')
            ->first();

        if (!$user) {
            return ApiResponse::error('Invalid user', 404);
        }

        if (!is_null($user->email_verified_at)) {
            return ApiResponse::error('Email already verified', 400);
        }

        // delete old tokens
        VerificationToken::where('user_id', $user->id)->delete();

        $rawToken = Str::random(64);

        VerificationToken::create([
            'id' => (string) Str::uuid(),
            'user_id' => $user->id,
            'token' => hash('sha256', $rawToken),
            'expires_at' => now()->addMinutes((int) env('OTP_EXPIRATION', 15)),
        ]);

        $verificationLink = config('app.rov_frontend_url')
            . '/author/verify-email?token=' . $rawToken;

        $this->mailer->send(
            $user->email,
            EmailTemplateConst::AUTHOR_EMAIL_VERIFICATION,
            [
                'name' => $user->name,
                'verification_link' => $verificationLink,
            ]
        );

        return ApiResponse::success([], 'Verification email resent successfully');
    }

    /**
     * Forgot password
     *
     * @param Request $request
     * @return \Illuminate\Http\Response
     */
    public function forgotPassword(Request $request)
    {
        Log::info(__METHOD__ . "(" . __LINE__ . "): Forgot password process started...");
        try {
            DB::beginTransaction();

            $request->validate(['email' => 'required|email']);
            Log::debug(__METHOD__ . "(" . __LINE__ . "): Validation successful.");

            $user = User::where('email', $request->email)->first();
            if (!$user) {
                return ApiResponse::error($this->translationService->getTranslationForApiResponse('invalid_user', 'messages'), 404);
            }

            $otp = rand(100000, 999999);
            VerificationToken::updateOrCreate(
                ['user_id' => $user->id],
                ['token' => $otp, 'expires_at' => now()->addMinutes((int) env('OTP_EXPIRATION', 15))]
            );

            DB::commit();

            if (config('app.test_mode')) {
                return ApiResponse::success(['otp' => $otp], $this->translationService->getTranslationForApiResponse('forgot_password_success', 'messages'));
            }

            // Send OTP via SES
            $this->mailer->send($user->email, EmailTemplateConst::FORGOT_PASSWORD, [
                'name' => $user->name,
                'otp' => $otp,
                'expiry' => env('OTP_EXPIRATION', 15),
            ]);

            Log::info(__METHOD__ . "(" . __LINE__ . "): Forgot password OTP sent successfully.", ['email' => $user->email,]);
            return ApiResponse::success([], $this->translationService->getTranslationForApiResponse('forgot_password_success', 'messages'));
        } catch (ValidationException $e) {
            Log::warning(__METHOD__ . "(" . __LINE__ . "): Validation failed.", ['errors' => $e->errors()]);
            return ApiResponse::error($this->translationService->getTranslationForApiResponse('validation_failed', 'messages') ?? 'Validation failed', 422, $e->errors());
        } catch (\Throwable $e) {
            DB::rollBack();
            Log::error(__METHOD__ . "(" . __LINE__ . "): Forgot password failed with exception.", ['error' => $e->getMessage(),]);
            return ApiResponse::error($this->translationService->getTranslationForApiResponse('something_went_wrong', 'messages'), 500);
        }
    }

    /**
     * Author Forgot password (different flow)
     *
     * @param Request $request
     * @return \Illuminate\Http\Response
     */
    public function authorForgotPassword(Request $request)
    {
        $request->validate([
            'email' => 'required|email'
        ]);

        $user = User::where('email', $request->email)->first();

        // Always return success (avoid email enumeration)
        if (!$user) {
            return ApiResponse::success([], 'If the email exists, a reset link has been sent.');
        }

        // Optional: prevent Google users
        if ($user->auth_type === 'google') {
            return ApiResponse::error(
                'This account uses Google login. Please continue with Google.',
                400
            );
        }

        // Delete old reset tokens
        VerificationToken::where('user_id', $user->id)->delete();

        $rawToken = Str::random(64);
        $hashedToken = hash('sha256', $rawToken);

        VerificationToken::create([
            'id' => (string) Str::uuid(),
            'user_id' => $user->id,
            'token' => $hashedToken,
            'expires_at' => now()->addMinutes(30),
        ]);

        $resetLink = config('app.rov_admin_url')
            . '/author/reset-password?token=' . $rawToken;

        $this->mailer->send(
            $user->email,
            EmailTemplateConst::AUTHOR_FORGOT_PASSWORD,
            [
                'name' => $user->name,
                'reset_link' => $resetLink,
                'expiry_minutes' => 30,
            ]
        );

        return ApiResponse::success([], 'If the email exists, a reset link has been sent.');
    }

    /**
     * Reset Password
     *
     * @param Request $request
     * @return \Illuminate\Http\Response
     */
    public function resetPassword(Request $request)
    {
        Log::info(__METHOD__ . "(" . __LINE__ . "): Reset password process started...");
        try {
            DB::beginTransaction();

            $request->validate([
                'email' => 'required|email',
                'otp' => 'required|string',
                'password' => 'required|string|min:6|confirmed',
            ]);
            Log::debug(__METHOD__ . "(" . __LINE__ . "): Validation successful.");

            $user = User::where('email', $request->email)->first();
            if (!$user) {
                return ApiResponse::error($this->translationService->getTranslationForApiResponse('invalid_user', 'messages'), 404);
            }

            $record = VerificationToken::where('user_id', $user->id)
                ->where('token', $request->otp)
                ->where('expires_at', '>=', now())
                ->first();

            if (!$record) {
                return ApiResponse::error($this->translationService->getTranslationForApiResponse('invalid_otp', 'messages'), 400);
            }

            // Update password
            $user->password = Hash::make($request->password);

            // If not verified yet, mark as verified
            if (is_null($user->email_verified_at)) {
                $user->email_verified_at = now();
            }

            $user->save();

            // Remove OTP after successful reset
            $record->delete();

            DB::commit();

            Log::info(__METHOD__ . "(" . __LINE__ . "): Password reset successfully.", ['email' => $request->email,]);
            return ApiResponse::success([], $this->translationService->getTranslationForApiResponse('reset_password_success', 'messages'));
        } catch (\Throwable $e) {
            DB::rollBack();
            Log::error(__METHOD__ . "(" . __LINE__ . "): Reset password failed with exception.", ['error' => $e->getMessage(),]);
            return ApiResponse::error($this->translationService->getTranslationForApiResponse('something_went_wrong', 'messages'), 500);
        }
    }


    /**
     * Login (User)
     *
     * @param Request $request
     * @return \Illuminate\Http\Response
     */
    public function loginUser(Request $request)
    {
        Log::info(__METHOD__ . "(" . __LINE__ . "): User login process started...");
        try {
            $credentials = $request->validate([
                'email' => 'required|email',
                'password' => 'required',
            ]);
            Log::debug(__METHOD__ . "(" . __LINE__ . "): Validation successful.");

            $user = User::where('email', $credentials['email'])->first();

            // Restrict normal login for Google-auth users
            if ($user && $user->auth_type === 'google') {
                Log::warning("Email-password login blocked for Google-auth user: " . $user->email);

                return ApiResponse::error(
                    'This account is registered using Google login. Please continue with Google.',
                    401
                );
            }

            if (!Auth::attempt($credentials)) {
                return ApiResponse::error($this->translationService->getTranslationForApiResponse('login_invalid', 'messages'), 401);
            }

            $user = Auth::user()->load(['translations', 'level', 'roles']);
            $user = TranslationHelper::applyToModels($user);

            // Check if soft deleted
            if ($user->trashed()) {
                return ApiResponse::error($this->translationService->getTranslationForApiResponse('account_deleted', 'messages'), 403);
            }
            // Check if inactive
            if ($user->status !== Status::ACTIVE) {
                return ApiResponse::error($this->translationService->getTranslationForApiResponse('account_inactive', 'messages'), 403);
            }
            if (!$user->hasAnyRole([Role::USER, Role::INFLUENCER, Role::AUTHOR])) {
                return ApiResponse::error(
                    $this->translationService->getTranslationForApiResponse('login_not_allowed', 'messages'),
                    403
                );
            }

            // Check if email verified
            if (is_null($user->email_verified_at)) {
                // generate 6-digit OTP
                $otp = rand(100000, 999999);

                VerificationToken::create([
                    'id' => (string) Str::uuid(),
                    'user_id' => $user->id,
                    'token' => $otp,
                    'expires_at' => now()->addMinutes((int) env('OTP_EXPIRATION', 15)),
                ]);

                if (config('app.test_mode')) {
                    return ApiResponse::error($this->translationService->getTranslationForApiResponse('email_not_verified', 'messages'), 403, ['otp' => $otp]);
                }

                // Send OTP via SES
                $this->mailer->send($user->email, EmailTemplateConst::EMAIL_VERIFICATION, [
                    'name' => $user->name,
                    'otp' => $otp,
                    'expiry' => env('OTP_EXPIRATION', 15),
                ]);

                return ApiResponse::error($this->translationService->getTranslationForApiResponse('email_not_verified', 'messages'), 403);
            }

            // Create auto-generated referral code (user type) if user has none
            if (!ReferralCode::where('owner_user_id', $user->id)->exists()) {
                app(ReferralCodeService::class)->generate($user->id, 'user', null, 0, null);
            }

            User::where('id', $user->id)->update(['last_logged_in' => now()]);

            $token = $user->createToken('app-token')->plainTextToken;
            [$refreshModel, $refreshCookie] = RTM::issue($user, $request);

            // Get level information
            $levelInfo = $user->getLevelInfo();
            $userData = $user->toArray();
            if ($levelInfo) {
                $userData['level'] = $levelInfo;
            }

            Log::info(__METHOD__ . "(" . __LINE__ . "): User Logged in successfully.", ['user_id' => $user->id,]);
            return ApiResponse::success([
                'token' => $token,
                'expires_in' => now()->addMinutes((int) config('sanctum.expiration'))->timestamp,
                'user' => $userData
            ], $this->translationService->getTranslationForApiResponse('login_success', 'messages'))->withCookie($refreshCookie);
        } catch (ValidationException $e) {
            Log::warning(__METHOD__ . "(" . __LINE__ . "): Validation failed.", ['errors' => $e->errors()]);
            return ApiResponse::error($this->translationService->getTranslationForApiResponse('validation_failed', 'messages') ?? 'Validation failed', 422, $e->errors());
        } catch (\Throwable $e) {
            Log::error(__METHOD__ . "(" . __LINE__ . "): User login failed with exception.", ['error' => $e->getMessage(),]);
            return ApiResponse::error($this->translationService->getTranslationForApiResponse('login_failed', 'messages') ?? 'Login failed', 500);
        }
    }

    /**
     * Login (Admin)
     *
     * @param Request $request
     * @return \Illuminate\Http\Response
     */
    public function loginAdmin(Request $request)
    {
        Log::info(__METHOD__ . "(" . __LINE__ . "): Admin login process started...");
        try {
            $credentials = $request->validate([
                'email' => 'required|email',
                'password' => 'required',
            ]);
            Log::debug(__METHOD__ . "(" . __LINE__ . "): Validation successful.");

            if (!Auth::attempt($credentials)) {
                return ApiResponse::error($this->translationService->getTranslationForApiResponse('login_invalid', 'messages'), 401);
            }

            $user = Auth::user()->load(['translations', 'level', 'roles']);
            $user = TranslationHelper::applyToModels($user);
            $allowedAdminRoles = [Role::SUPER_ADMIN, Role::INFLUENCER];
            if (!$user->hasAnyRole($allowedAdminRoles)) {
                return ApiResponse::error(
                    $this->translationService->getTranslationForApiResponse('login_not_allowed', 'messages'),
                    403
                );
            }

            $token = $user->createToken('admin-token')->plainTextToken;
            [$refreshModel, $refreshCookie] = RTM::issue($user, $request);

            // Get level information
            $levelInfo = $user->getLevelInfo();
            $adminData = $user->toArray();
            if ($levelInfo) {
                $adminData['level'] = $levelInfo;
            }

            Log::info(__METHOD__ . "(" . __LINE__ . "): Email verified successfully.", ['email' => $request->email,]);
            Log::info(__METHOD__ . "(" . __LINE__ . "): Admin logged in successfully.", ['email' => $request->email,]);
            return ApiResponse::success([
                'token' => $token,
                'expires_in' => now()->addMinutes((int) config('sanctum.expiration'))->timestamp,
                'admin' => $adminData
            ], $this->translationService->getTranslationForApiResponse('login_success', 'messages'))->withCookie($refreshCookie);
        } catch (ValidationException $e) {
            Log::warning(__METHOD__ . "(" . __LINE__ . "): Validation failed.", ['errors' => $e->errors()]);
            return ApiResponse::error($this->translationService->getTranslationForApiResponse('validation_failed', 'messages') ?? 'Validation failed', 422, $e->errors());
        } catch (\Throwable $e) {
            Log::error(__METHOD__ . "(" . __LINE__ . "): Admin login failed with exception.", ['error' => $e->getMessage(),]);
            return ApiResponse::error($this->translationService->getTranslationForApiResponse('login_failed', 'messages') ?? 'Login failed', 500);
        }
    }

    /**
     * Login (Author)
     *
     * @param Request $request
     * @return \Illuminate\Http\Response
     */
    public function loginAuthor(Request $request)
    {
        Log::info(__METHOD__ . "(" . __LINE__ . "): Author login process started...");

        try {

            $credentials = $request->validate([
                'email' => 'required|email',
                'password' => 'required',
            ]);

            Log::debug(__METHOD__ . "(" . __LINE__ . "): Validation successful.");

            // Get user
            $user = User::where('email', $credentials['email'])->first();

            if (!$user) {
                return ApiResponse::error(
                    $this->translationService->getTranslationForApiResponse('login_invalid', 'messages'),
                    401
                );
            }

            // Google check
            if ($user->auth_type === 'google') {
                Log::warning("Email-password login blocked for Google-auth Author: " . $user->email);

                return ApiResponse::error(
                    'This account is registered using Google login. Please continue with Google.',
                    401
                );
            }

            // Soft deleted check
            if ($user->trashed()) {
                return ApiResponse::error(
                    $this->translationService->getTranslationForApiResponse('account_deleted', 'messages'),
                    403
                );
            }

            // Status check
            if ($user->status !== Status::ACTIVE) {
                return ApiResponse::error(
                    $this->translationService->getTranslationForApiResponse('account_inactive', 'messages'),
                    403
                );
            }

            // Role check
            if (!$user->hasRole(Role::AUTHOR)) {
                return ApiResponse::error(
                    $this->translationService->getTranslationForApiResponse('login_not_allowed', 'messages'),
                    403
                );
            }

            // Email verification check
            if (is_null($user->email_verified_at)) {

                // Delete old tokens
                VerificationToken::where('user_id', $user->id)->delete();

                $rawToken = Str::random(64);

                VerificationToken::create([
                    'id' => (string) Str::uuid(),
                    'user_id' => $user->id,
                    'token' => hash('sha256', $rawToken),
                    'expires_at' => now()->addMinutes((int) env('OTP_EXPIRATION', 15)),
                ]);

                $verificationLink = config('app.rov_frontend_url')
                    . '/author/verify-email?token=' . $rawToken;

                // Send email
                $this->mailer->send(
                    $user->email,
                    EmailTemplateConst::EMAIL_VERIFICATION,
                    [
                        'name' => $user->name,
                        'verification_link' => $verificationLink,
                    ]
                );

                return ApiResponse::error(
                    $this->translationService->getTranslationForApiResponse('email_not_verified', 'messages'),
                    403,
                    [
                        'verification_link' => $verificationLink,
                    ]
                );
            }

            // Password set check
            if (is_null($user->password)) {
                // Generate NEW token for password setup
                $passwordToken = Str::random(64);

                VerificationToken::create([
                    'id' => (string) Str::uuid(),
                    'user_id' => $user->id,
                    'token' => hash('sha256', $passwordToken),
                    'expires_at' => now()->addMinutes((int) env('OTP_EXPIRATION', 15)),
                ]);
                return ApiResponse::error(
                    'Password not set. Please complete account setup.',
                    403,
                    [
                        'requires_password_setup' => true,
                        'password_token' => $passwordToken,
                    ]
                );
            }

            // 8️⃣ Attempt authentication
            if (!Auth::attempt($credentials)) {
                return ApiResponse::error(
                    $this->translationService->getTranslationForApiResponse('login_invalid', 'messages'),
                    401
                );
            }

            $user = Auth::user()->load(['roles']);

            // 🔥 Generate Sanctum token
            $token = $user->createToken('author-token')->plainTextToken;
            [$refreshModel, $refreshCookie] = RTM::issue($user, $request);

            Log::info(__METHOD__ . "(" . __LINE__ . "): Author logged in successfully.", [
                'author_id' => $user->id,
            ]);

            return ApiResponse::success([
                'token' => $token,
                'expires_in' => now()->addMinutes((int) config('sanctum.expiration'))->timestamp,
                'author' => $user->toArray(),
            ], $this->translationService->getTranslationForApiResponse('login_success', 'messages'))
                ->withCookie($refreshCookie);
        } catch (ValidationException $e) {

            Log::warning(__METHOD__ . "(" . __LINE__ . "): Validation failed.", [
                'errors' => $e->errors()
            ]);

            return ApiResponse::error(
                $this->translationService->getTranslationForApiResponse('validation_failed', 'messages') ?? 'Validation failed',
                422,
                $e->errors()
            );
        } catch (\Throwable $e) {

            Log::error(__METHOD__ . "(" . __LINE__ . "): Author login failed.", [
                'error' => $e->getMessage(),
            ]);

            return ApiResponse::error(
                $this->translationService->getTranslationForApiResponse('login_failed', 'messages') ?? 'Login failed',
                500
            );
        }
    }

    public function loginPodcastCreator(Request $request)
    {
        Log::info(__METHOD__ . "(" . __LINE__ . "): Podcast Creator login process started...");

        try {

            $credentials = $request->validate([
                'email' => 'required|email',
                'password' => 'required',
            ]);

            Log::debug(__METHOD__ . "(" . __LINE__ . "): Validation successful.");

            // Get user
            $user = User::where('email', $credentials['email'])->first();

            if (!$user) {
                return ApiResponse::error(
                    $this->translationService->getTranslationForApiResponse('login_invalid', 'messages'),
                    401
                );
            }

            // Google check
            if ($user->auth_type === 'google') {
                Log::warning("Email-password login blocked for Google-auth Podcast Creator: " . $user->email);

                return ApiResponse::error(
                    'This account is registered using Google login. Please continue with Google.',
                    401
                );
            }

            // Soft deleted check
            if ($user->trashed()) {
                return ApiResponse::error(
                    $this->translationService->getTranslationForApiResponse('account_deleted', 'messages'),
                    403
                );
            }

            // Status check
            if ($user->status !== Status::ACTIVE) {
                return ApiResponse::error(
                    $this->translationService->getTranslationForApiResponse('account_inactive', 'messages'),
                    403
                );
            }

            // 🔥 Role check (changed)
            if (!$user->hasRole(Role::PODCAST_CREATOR)) {
                return ApiResponse::error(
                    $this->translationService->getTranslationForApiResponse('login_not_allowed', 'messages'),
                    403
                );
            }

            // Email verification check
            if (is_null($user->email_verified_at)) {

                // Delete old tokens
                VerificationToken::where('user_id', $user->id)->delete();

                $rawToken = Str::random(64);

                VerificationToken::create([
                    'id' => (string) Str::uuid(),
                    'user_id' => $user->id,
                    'token' => hash('sha256', $rawToken),
                    'expires_at' => now()->addMinutes((int) env('OTP_EXPIRATION', 15)),
                ]);

                $verificationLink = config('app.rov_frontend_url')
                    . '/podcast/verify-email?token=' . $rawToken;

                // Send email
                $this->mailer->send(
                    $user->email,
                    EmailTemplateConst::EMAIL_VERIFICATION,
                    [
                        'name' => $user->name,
                        'verification_link' => $verificationLink,
                    ]
                );

                return ApiResponse::error(
                    $this->translationService->getTranslationForApiResponse('email_not_verified', 'messages'),
                    403,
                    [
                        'verification_link' => $verificationLink,
                    ]
                );
            }

            // Password set check
            if (is_null($user->password)) {

                $passwordToken = Str::random(64);

                VerificationToken::create([
                    'id' => (string) Str::uuid(),
                    'user_id' => $user->id,
                    'token' => hash('sha256', $passwordToken),
                    'expires_at' => now()->addMinutes((int) env('OTP_EXPIRATION', 15)),
                ]);

                return ApiResponse::error(
                    'Password not set. Please complete account setup.',
                    403,
                    [
                        'requires_password_setup' => true,
                        'password_token' => $passwordToken,
                    ]
                );
            }

            // Attempt authentication
            if (!Auth::attempt($credentials)) {
                return ApiResponse::error(
                    $this->translationService->getTranslationForApiResponse('login_invalid', 'messages'),
                    401
                );
            }

            $user = Auth::user()->load(['roles']);

            // 🔥 Generate Sanctum token
            $token = $user->createToken('podcast-creator-token')->plainTextToken;
            [$refreshModel, $refreshCookie] = RTM::issue($user, $request);

            Log::info(__METHOD__ . "(" . __LINE__ . "): Podcast Creator logged in successfully.", [
                'podcast_creator_id' => $user->id,
            ]);

            return ApiResponse::success([
                'token' => $token,
                'expires_in' => now()->addMinutes((int) config('sanctum.expiration'))->timestamp,
                'podcast_creator' => $user->toArray(),
            ], $this->translationService->getTranslationForApiResponse('login_success', 'messages'))
                ->withCookie($refreshCookie);
        } catch (ValidationException $e) {

            Log::warning(__METHOD__ . "(" . __LINE__ . "): Validation failed.", [
                'errors' => $e->errors()
            ]);

            return ApiResponse::error(
                $this->translationService->getTranslationForApiResponse('validation_failed', 'messages') ?? 'Validation failed',
                422,
                $e->errors()
            );
        } catch (\Throwable $e) {

            Log::error(__METHOD__ . "(" . __LINE__ . "): Podcast Creator login failed.", [
                'error' => $e->getMessage(),
            ]);

            return ApiResponse::error(
                $this->translationService->getTranslationForApiResponse('login_failed', 'messages') ?? 'Login failed',
                500
            );
        }
    }

    /**
     * Refresh access token
     *
     * @param Request $request
     * @return \Illuminate\Http\Response
     */
    public function refresh(Request $request)
    {
        Log::info(__METHOD__ . "(" . __LINE__ . "): Refresh token process started...");
        $parts = RTM::parseFromRequest($request);
        if (!$parts) {
            return ApiResponse::error($this->translationService->getTranslationForApiResponse('refresh_token_missing', 'messages'), 401);
        }

        $token = RTM::validate($parts['public'], $parts['secret']);
        if (!$token) {
            return ApiResponse::error($this->translationService->getTranslationForApiResponse('invalid_or_expired_refresh_token', 'messages'), 401);
        }

        $user = $token->user->load(['translations', 'level']);
        $user = TranslationHelper::applyToModels($user);

        // Optional binding checks:
        // if ($token->ip_address !== $request->ip()) { return ApiResponse::error('Suspicious refresh attempt', 401); }

        // Rotate
        [$newModel, $newCookie] = RTM::rotate($token, $user, $request);

        // Issue fresh access token
        $access = $user->createToken('app-token')->plainTextToken;

        // Get level information
        $levelInfo = $user->getLevelInfo();
        $userData = $user->toArray();
        if ($levelInfo) {
            $userData['level'] = $levelInfo;
        }

        Log::info(__METHOD__ . "(" . __LINE__ . "): Refresh token generated successfully.", ['user_id' => $user->id,]);
        return ApiResponse::success(['access_token' => $access, 'user' => $userData], $this->translationService->getTranslationForApiResponse('token_refreshed', 'messages'))
            ->withCookie($newCookie);
    }

    /**
     * Logout user
     *
     * @param Request $request
     * @return \Illuminate\Http\Response
     */
    public function logout(Request $request)
    {
        Log::info(__METHOD__ . "(" . __LINE__ . "): Logout process started...");
        // Revoke current access token
        $request->user('sanctum')->currentAccessToken()?->delete();

        // Revoke current refresh token (if present)
        $parts = RTM::parseFromRequest($request);
        if ($parts) {
            $rt = RefreshToken::where('public_id', $parts['public'])->first();
            if ($rt)
                $rt->update(['revoked' => true]);
        }

        Log::info(__METHOD__ . "(" . __LINE__ . "): Logged out successfully.");
        return ApiResponse::success([], $this->translationService->getTranslationForApiResponse('logged_out', 'messages'))->withCookie(RTM::clearCookie());
    }

    /**
     * Get or create referral code for the logged-in user.
     * GET request: returns existing code if any; otherwise creates one and returns it.
     *
     * @param Request $request
     * @return \Illuminate\Http\Response
     */
    public function getOrCreateMyReferralCode(Request $request)
    {
        $user = $request->user('sanctum');
        $referralCode = ReferralCode::where('owner_user_id', $user->id)->first();

        if ($referralCode) {
            return ApiResponse::success([
                'referral_code' => $referralCode->code,
                'created'       => false,
                'details'       => [
                    'code'       => $referralCode->code,
                    'type'       => $referralCode->type,
                    'max_usage'  => $referralCode->max_usage,
                    'used_count' => $referralCode->used_count,
                    'expires_at' => $referralCode->expires_at?->format('c'),
                    'is_usable'  => $referralCode->isUsable(),
                ],
            ]);
        }

        $referralCode = app(ReferralCodeService::class)->generate($user->id, 'user', null, 0, null);
        return ApiResponse::success([
            'referral_code' => $referralCode->code,
            'created'       => true,
            'details'       => [
                'code'       => $referralCode->code,
                'type'       => $referralCode->type,
                'max_usage'  => $referralCode->max_usage,
                'used_count' => $referralCode->used_count,
                'expires_at' => $referralCode->expires_at?->format('c'),
                'is_usable'  => $referralCode->isUsable(),
            ],
        ]);
    }

    /**
     * Logout from all devices
     *
     * @param Request $request
     * @return \Illuminate\Http\Response
     */
    public function logoutAll(Request $request)
    {
        Log::info(__METHOD__ . "(" . __LINE__ . "): logout from all device process started...");
        // Revoke all access tokens
        $request->user('sanctum')->tokens()->delete();

        // Revoke all refresh tokens
        RefreshToken::where('user_id', $request->user('sanctum')->id)->update(['revoked' => true]);

        Log::info(__METHOD__ . "(" . __LINE__ . "): Logged out from all device successfully.");
        return ApiResponse::success([], $this->translationService->getTranslationForApiResponse('logged_out_all_devices', 'messages'))->withCookie(RTM::clearCookie());
    }

    /**
     * Change Password
     *
     * @param Request $request
     * @return \Illuminate\Http\Response
     */
    public function changePassword(Request $request)
    {
        Log::info(__METHOD__ . "(" . __LINE__ . "): Change password process started...");
        try {
            $request->validate([
                'current_password' => 'required',
                'new_password' => 'required|min:6|confirmed',
            ]);
            Log::debug(__METHOD__ . "(" . __LINE__ . "): Validation successful.");

            $user = $request->user('sanctum');

            if (!Hash::check($request->current_password, $user->password)) {
                return ApiResponse::error($this->translationService->getTranslationForApiResponse('invalid_current_password', 'messages'), 401);
            }

            $user->update([
                'password' => Hash::make($request->new_password),
            ]);

            Log::info(__METHOD__ . "(" . __LINE__ . "): Password changed successfully.");
            return ApiResponse::success([], $this->translationService->getTranslationForApiResponse('change_password_success', 'messages'));
        } catch (ValidationException $e) {
            Log::warning(__METHOD__ . "(" . __LINE__ . "): Validation failed.", ['errors' => $e->errors()]);
            return ApiResponse::error($this->translationService->getTranslationForApiResponse('validation_failed', 'messages') ?? 'Validation failed', 422, $e->errors());
        } catch (\Throwable $e) {
            Log::error(__METHOD__ . "(" . __LINE__ . "): Change password failed with exception.", ['error' => $e->getMessage(),]);
            return ApiResponse::error($this->translationService->getTranslationForApiResponse('something_went_wrong', 'messages'), 500);
        }
    }

    /**
     * Redirect to Google OAuth
     * Query params: platform (mobile|desktop, default desktop), redirect_uri (used when platform=mobile for post-login redirect)
     *
     * @param Request $request
     * @return \Illuminate\Http\Response
     */
    public function redirectToGoogle(Request $request)
    {
        try {
            $role = $request->query('role');
            $platform = $request->query('platform');
            $platform = is_string($platform) ? strtolower(trim($platform)) : 'desktop';

            // Allowed values
            if (!in_array($platform, ['mobile', 'desktop', 'rov_web'], true)) {
                $platform = 'desktop';
            }

            $redirectUri = $request->query('redirect_uri');
            $redirectUri = is_string($redirectUri) ? trim($redirectUri) : '';

            $statePayload = [
                'role' => $role ?? '',
                'platform' => $platform,
                'redirect_uri' => in_array($platform, ['mobile', 'rov_web'], true) && $redirectUri !== ''
                    ? $redirectUri
                    : null,
            ];
            $state = base64_encode(json_encode($statePayload));

            $builder = Socialite::driver('google')
                ->stateless()
                ->with(['state' => $state]);

            $redirectUrl = $builder->redirect()->getTargetUrl();

            return ApiResponse::success(['url' => $redirectUrl]);
        } catch (\Throwable $e) {
            Log::error(__METHOD__ . "(" . __LINE__ . "): google login failed with exception.", ['error' => $e->getMessage(),]);
            return ApiResponse::error($this->translationService->getTranslationForApiResponse('something_went_wrong', 'messages'), 500);
        }
    }

    /**
     * Handle Google OAuth callback
     *
     * @param Request $request
     * @return \Illuminate\Http\Response
     */
    public function handleGoogleCallback(Request $request)
    {
        $stateRaw = $request->query('state');
        $platform = 'desktop';
        $requestedRole = null;
        $nativeRedirectUri = '';
        if (is_string($stateRaw) && $stateRaw !== '') {
            $decoded = @json_decode(base64_decode($stateRaw), true);
            if (is_array($decoded)) {
                $requestedRole = $decoded['role'] && $decoded['role'] !== '' ? $decoded['role'] : null;
                $platform = $decoded['platform'] ?? 'desktop';
                $nativeRedirectUri = isset($decoded['redirect_uri']) && is_string($decoded['redirect_uri']) ? trim($decoded['redirect_uri']) : '';
            }
        }

        try {
            Log::info(__METHOD__ . "(" . __LINE__ . "): Google callback triggered.");

            // Fetch user info from Google
            $googleUser = Socialite::driver('google')->stateless()->user();

            // Step 1: Check if a user already exists
            $email = strtolower(trim($googleUser->getEmail()));

            $existingUser = User::whereRaw('LOWER(email) = ?', [$email])->first();

            if ($existingUser) {
                if ($requestedRole && !$existingUser->hasRole($requestedRole)) {
                    Log::warning("Google login attempt blocked due to role mismatch. Email: " . $existingUser->email . ", Requested Role: " . $requestedRole);
                    $redirectBase = FrontendRedirectResolver::resolve($request);
                    if (in_array($platform, ['mobile', 'rov_web']) && $nativeRedirectUri !== '') {
                        $redirectBase = $nativeRedirectUri;
                    }
                    $sep = str_contains($redirectBase, '?') ? '&' : '?';
                    $url = $redirectBase . $sep . 'error=role_mismatch&platform=' . urlencode($platform);
                    if (in_array($platform, ['mobile', 'rov_web']) && $nativeRedirectUri !== '') {
                        $url .= '&redirect_uri=' . urlencode($nativeRedirectUri);
                    }
                    return redirect()->to($url);
                }
                // Restrict if user originally registered via email-password
                if (
                    !is_null($existingUser->email_verified_at) &&
                    !is_null($existingUser->password) &&
                    $existingUser->auth_type !== 'google'
                ) {
                    Log::warning("Google login attempt blocked for email-registered user: " . $existingUser->email);
                    $redirectBase = FrontendRedirectResolver::resolve($request);
                    if (in_array($platform, ['mobile', 'rov_web']) && $nativeRedirectUri !== '') {
                        $redirectBase = $nativeRedirectUri;
                    }
                    $sep = str_contains($redirectBase, '?') ? '&' : '?';
                    $url = $redirectBase . $sep . 'error=use_email_login&platform=' . urlencode($platform);
                    if (in_array($platform, ['mobile', 'rov_web']) && $nativeRedirectUri !== '') {
                        $url .= '&redirect_uri=' . urlencode($nativeRedirectUri);
                    }
                    return redirect()->to($url);
                }
                // Step 2: Handle first-time Google link (if no google_id yet)
                $updateData = [];

                if (empty($existingUser->google_id)) {
                    $updateData['google_id'] = $googleUser->getId();
                    $updateData['auth_type'] = 'google';
                }

                // Only set verified_at if not already verified
                if (is_null($existingUser->email_verified_at)) {
                    $updateData['email_verified_at'] = now();
                }

                if (!empty($updateData)) {
                    $existingUser->update($updateData);
                }

                $user = $existingUser;
                Log::info("Existing Google user logged in: " . $user->email);
            } else {
                if ($requestedRole) {
                    Log::warning("Google login attempt blocked due to requested role for new user. Email: " . $googleUser->getEmail() . ", Requested Role: " . $requestedRole);
                    $redirectBase = FrontendRedirectResolver::resolve($request);
                    if (in_array($platform, ['mobile', 'rov_web']) && $nativeRedirectUri !== '') {
                        $redirectBase = $nativeRedirectUri;
                    }
                    $sep = str_contains($redirectBase, '?') ? '&' : '?';
                    $url = $redirectBase . $sep . 'error=user_not_found&platform=' . urlencode($platform);
                    if (in_array($platform, ['mobile', 'rov_web']) && $nativeRedirectUri !== '') {
                        $url .= '&redirect_uri=' . urlencode($nativeRedirectUri);
                    }
                    return redirect()->to($url);
                }
                // Step 3: Create new user if not exists
                $user = User::create([
                    'name' => $googleUser->getName(),
                    'email' => $email,
                    'password' => Hash::make(Str::random(16)), // random for safety
                    'google_id' => $googleUser->getId(),
                    'email_verified_at' => now(),
                    'status' => Status::ACTIVE,
                    'role' => Role::USER,
                    'auth_type' => 'google',
                ]);

                Log::info("New Google user created: " . $user->email);
            }

            // Step 4: Generate tokens
            $token = $user->createToken('app-token')->plainTextToken;
            [$refreshModel, $refreshCookie] = RTM::issue($user, $request);

            // Step 5: Redirect with token and expires_in as before, plus platform and redirect_uri (state)
            $token_expiry = now()->addMinutes((int) config('sanctum.expiration'))->timestamp;
            $frontend = FrontendRedirectResolver::resolve($request);
            if (in_array($platform, ['mobile', 'rov_web'], true) && $nativeRedirectUri !== '') {
                $frontend = $nativeRedirectUri;
                Log::info(__METHOD__ . "(" . __LINE__ . "): Mobile redirect_uri from state: " . $frontend);
            }

            $url = $frontend . '?token=' . $token . '&expires_in=' . $token_expiry . '&platform=' . urlencode($platform);
            if ($platform === 'mobile' && $nativeRedirectUri !== '') {
                $url .= '&redirect_uri=' . urlencode($nativeRedirectUri);
            }
            Log::info(__METHOD__ . "(" . __LINE__ . "): Redirecting to URL: " . preg_replace('/token=[^&]+/', 'token=****', $url));
            return redirect()->to($url)->withCookie($refreshCookie);
        } catch (\Throwable $e) {
            Log::error(__METHOD__ . "(" . __LINE__ . "): Google login failed.", [
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString(),
            ]);
            $frontend = FrontendRedirectResolver::resolve($request);
            if ($platform === 'mobile' && $nativeRedirectUri !== '') {
                $frontend = $nativeRedirectUri;
            }
            $url = $frontend . '?error=google_login_failed&platform=' . urlencode($platform);
            if ($platform === 'mobile' && $nativeRedirectUri !== '') {
                $url .= '&redirect_uri=' . urlencode($nativeRedirectUri);
            }
            return redirect()->to($url);
        }
    }

    /**
     * Guest login
     *
     * @param Request $request
     * @return \Illuminate\Http\Response
     */
    public function guestLogin(Request $request)
    {
        if ($request->filled('guest_id')) {
            Log::info('Guest login process started for Guest ID: ' . $request->guest_id);
        }
        Log::info('Guest login process started for new user...');

        try {
            $guest = null;

            // If frontend sends an existing guest_uuid, try to reuse it
            if ($request->filled('guest_id')) {
                $guest = User::where('id', $request->guest_id)
                    ->where('is_guest', true)
                    ->first();
            }

            // If no guest found, create a new one
            if (!$guest) {
                $guest = User::create([
                    'id' => Str::uuid(),
                    'name' => 'Guest-' . Str::random(6),
                    'email' => 'guest_' . Str::uuid() . '@guest.local',
                    'password' => Hash::make(Str::random(16)),
                    'auth_type' => 'guest',
                    'is_guest' => true,
                    'status' => Status::ACTIVE,
                    'role' => Role::USER,
                ]);
                $userRole = ModelsRole::where('name', Role::USER)->first();
                if ($userRole) {
                    $guest->roles()->syncWithoutDetaching([$userRole->id]);
                }
            }

            // Load level relationship and get level info
            $guest->load('level');
            $levelInfo = $guest->getLevelInfo();
            $guestData = $guest->toArray();
            if ($levelInfo) {
                $guestData['level'] = $levelInfo;
            }

            // Generate Sanctum token
            $token = $guest->createToken('app-token')->plainTextToken;

            return ApiResponse::success([
                'token' => $token,
                'expires_in' => now()->addMinutes((int) config('sanctum.expiration'))->timestamp,
                'user' => $guestData,
            ], $this->translationService->getTranslationForApiResponse('guest_login_success', 'messages'));
        } catch (\Throwable $e) {
            Log::error('Guest login failed: ' . $e->getMessage());
            return ApiResponse::error($this->translationService->getTranslationForApiResponse('login_failed', 'messages') ?? 'Login failed', 500);
        }
    }

    /**
     * Set Author Password
     *
     * @param Request $request
     * @return \Illuminate\Http\Response
     */
    public function setAuthorPassword(Request $request)
    {
        Log::info(__METHOD__ . "(" . __LINE__ . "): Author set password started...");

        try {
            DB::beginTransaction();

            $request->validate([
                'token' => 'required|string',
                'password' => 'required|string|min:6|confirmed',
            ]);

            $hashedToken = hash('sha256', $request->token);
            $record = VerificationToken::where('token', $hashedToken)
                ->where('expires_at', '>=', now())
                ->first();

            if (!$record) {
                return ApiResponse::error('Invalid or expired token', 400);
            }

            $user = User::where('id', $record->user_id)
                ->where('role', 'Author')
                ->first();

            if (!$user) {
                return ApiResponse::error('Invalid user', 400);
            }

            // Update password
            $user->password = Hash::make($request->password);
            $user->save();

            // Delete token after success
            $record->delete();

            DB::commit();

            Log::info(__METHOD__ . "(" . __LINE__ . "): Author password set successfully.", [
                'user_id' => $user->id
            ]);

            return ApiResponse::success(
                [],
                'Password set successfully. Please login.'
            );
        } catch (\Throwable $e) {

            DB::rollBack();

            Log::error(__METHOD__ . "(" . __LINE__ . "): Failed.", [
                'error' => $e->getMessage()
            ]);

            return ApiResponse::error('Something went wrong', 500);
        }
    }

    public function loginPublisher(Request $request)
    {
        Log::info(__METHOD__ . "(" . __LINE__ . "): Publisher login process started...");

        try {

            $credentials = $request->validate([
                'email' => 'required|email',
                'password' => 'required',
            ]);

            Log::debug(__METHOD__ . "(" . __LINE__ . "): Validation successful.");

            // Get user
            $user = User::where('email', $credentials['email'])->first();

            if (!$user) {
                return ApiResponse::error(
                    $this->translationService->getTranslationForApiResponse('login_invalid', 'messages'),
                    401
                );
            }

            // Google check
            if ($user->auth_type === 'google') {
                Log::warning("Email-password login blocked for Google-auth Publisher: " . $user->email);

                return ApiResponse::error(
                    'This account is registered using Google login. Please continue with Google.',
                    401
                );
            }

            // Soft deleted check
            if ($user->trashed()) {
                return ApiResponse::error(
                    $this->translationService->getTranslationForApiResponse('account_deleted', 'messages'),
                    403
                );
            }

            // Status check
            if ($user->status !== Status::ACTIVE) {
                return ApiResponse::error(
                    $this->translationService->getTranslationForApiResponse('account_inactive', 'messages'),
                    403
                );
            }

            // Role check
            if (
                !$user->hasRole(Role::PUBLISHER) &&
                !$user->hasRole(Role::ADMIN) &&
                !$user->hasRole(Role::SUPER_ADMIN)
            ) {
                return ApiResponse::error(
                    $this->translationService->getTranslationForApiResponse('login_not_allowed', 'messages'),
                    403
                );
            }

            // Email verification check
            if (is_null($user->email_verified_at)) {

                // Delete old tokens
                VerificationToken::where('user_id', $user->id)->delete();

                $rawToken = Str::random(64);

                VerificationToken::create([
                    'id' => (string) Str::uuid(),
                    'user_id' => $user->id,
                    'token' => hash('sha256', $rawToken),
                    'expires_at' => now()->addMinutes((int) env('OTP_EXPIRATION', 15)),
                ]);

                $verificationLink = config('app.rov_frontend_url')
                    . '/publisher/verify-email?token=' . $rawToken;

                // Send email
                $this->mailer->send(
                    $user->email,
                    EmailTemplateConst::EMAIL_VERIFICATION,
                    [
                        'name' => $user->name,
                        'verification_link' => $verificationLink,
                    ]
                );

                return ApiResponse::error(
                    $this->translationService->getTranslationForApiResponse('email_not_verified', 'messages'),
                    403,
                    [
                        'verification_link' => $verificationLink,
                    ]
                );
            }

            // Password set check
            if (is_null($user->password)) {

                // Generate NEW token for password setup
                $passwordToken = Str::random(64);

                VerificationToken::create([
                    'id' => (string) Str::uuid(),
                    'user_id' => $user->id,
                    'token' => hash('sha256', $passwordToken),
                    'expires_at' => now()->addMinutes((int) env('OTP_EXPIRATION', 15)),
                ]);

                return ApiResponse::error(
                    'Password not set. Please complete account setup.',
                    403,
                    [
                        'requires_password_setup' => true,
                        'password_token' => $passwordToken,
                    ]
                );
            }

            // Attempt authentication
            if (!Auth::attempt($credentials)) {
                return ApiResponse::error(
                    $this->translationService->getTranslationForApiResponse('login_invalid', 'messages'),
                    401
                );
            }

            $user = Auth::user()->load(['roles']);

            // Generate Sanctum token
            $token = $user->createToken('publisher-token')->plainTextToken;

            [$refreshModel, $refreshCookie] = RTM::issue($user, $request);

            Log::info(__METHOD__ . "(" . __LINE__ . "): Publisher logged in successfully.", [
                'publisher_id' => $user->id,
            ]);

            return ApiResponse::success([
                'token' => $token,
                'expires_in' => now()->addMinutes((int) config('sanctum.expiration'))->timestamp,
                'publisher' => $user->toArray(),
            ], $this->translationService->getTranslationForApiResponse('login_success', 'messages'))
                ->withCookie($refreshCookie);
        } catch (ValidationException $e) {

            Log::warning(__METHOD__ . "(" . __LINE__ . "): Validation failed.", [
                'errors' => $e->errors()
            ]);

            return ApiResponse::error(
                $this->translationService->getTranslationForApiResponse('validation_failed', 'messages') ?? 'Validation failed',
                422,
                $e->errors()
            );
        } catch (\Throwable $e) {

            Log::error(__METHOD__ . "(" . __LINE__ . "): Publisher login failed.", [
                'error' => $e->getMessage(),
            ]);

            return ApiResponse::error(
                $this->translationService->getTranslationForApiResponse('login_failed', 'messages') ?? 'Login failed',
                500
            );
        }
    }
}
