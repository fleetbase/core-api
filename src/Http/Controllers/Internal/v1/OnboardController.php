<?php

namespace Fleetbase\Http\Controllers\Internal\v1;

use Fleetbase\Events\AccountCreated;
use Fleetbase\Http\Controllers\Controller;
use Fleetbase\Http\Requests\OnboardRequest;
use Fleetbase\Jobs\RegisterHostedRouting;
use Fleetbase\Models\Company;
use Fleetbase\Models\User;
use Fleetbase\Models\VerificationCode;
use Fleetbase\Services\FirstAccountService;
use Fleetbase\Support\HostedRouting;
use Fleetbase\Support\OAuth;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Str;

class OnboardController extends Controller
{
    /**
     * Checks to see if this is the first time Fleetbase is being used by checking if any organizations exists.
     *
     * @return \Illuminate\Http\Response
     */
    public function shouldOnboard()
    {
        return response()->json(
            [
                'should_onboard' => $shouldOnboard = Company::doesntExist(),
                // Offer the first admin a free Fleetbase Hosted Routing key.
                'hosted_routing' => $shouldOnboard && HostedRouting::isAvailable(),
            ]
        );
    }

    /**
     * Onboard a new account and send send to verify email.
     *
     * @return \Illuminate\Http\Response
     */
    public function createAccount(OnboardRequest $request)
    {
        // if first user make admin
        $isAdmin = !User::exists();

        // Get user properties
        $name        = $request->input('name');
        $email       = $request->input('email');
        $phone       = $request->input('phone');
        $timezone    = $request->input('timezone', date_default_timezone_get());
        $username    = Str::slug($name . '_' . Str::random(4), '_');

        // Prepare user attributes
        $attributes = User::applyUserInfoFromRequest($request, [
            'name'       => $name,
            'email'      => $email,
            'phone'      => $phone,
            'username'   => $username,
            'ip_address' => $request->ip(),
            'timezone'   => $timezone,
            'status'     => 'active',
            'last_login' => $isAdmin ? now() : null,
        ]);

        // The company, then the user as its owner and Administrator. Shared with fleetbase:create-admin.
        // An OAuth signup has no password: AuthController::login treats a passwordless account as
        // un-loginable by password, which is what keeps it from being guessable.
        [$user, $company] = app(FirstAccountService::class)->build(
            $attributes,
            $request->input('organization_name'),
            $request->filled('password') ? $request->input('password') : null,
            $isAdmin
        );

        // Link the provider identity, if this signup started from one. Placed after the
        // account is fully built and before AccountCreated fires, so the listener sees
        // an already-verified email and skips the redundant verification code.
        OAuth::redeemRegistrationIntent($request->input('oauth_intent'), $user);

        // send account created event
        event(new AccountCreated($user, $company));

        // The first admin chose "Use Fleetbase hosted routing (free)": register
        // for a key once the response is sent, so signup never waits on Cloud.
        if ($isAdmin && $request->boolean('hosted_routing') && HostedRouting::isEnabled() && $user->email) {
            RegisterHostedRouting::afterResponse($user->email, $request->getSchemeAndHttpHost());
        }

        // create auth token
        $token = $user->createToken($user->uuid);

        // Nothing to verify when the provider already vouched for this exact address:
        // redeemRegistrationIntent() marked it verified above, and AccountCreated sends
        // no code for a verified account. Sending the console to the verification step
        // anyway would leave the user waiting for an email that never comes.
        $skipVerification = $isAdmin || !empty($user->email_verified_at);

        return response()->json([
            'status'           => 'success',
            'session'          => base64_encode($user->uuid),
            'token'            => $skipVerification ? $token->plainTextToken : null,
            'skipVerification' => $skipVerification,
        ]);
    }

    /**
     * Send/Resend verification email.
     *
     * @param \\Illuminate\Http\Request $request
     *
     * @return \Illuminate\Http\Response $response
     */
    public function sendVerificationEmail(Request $request)
    {
        $email        = $request->input('email');
        $session      = $this->resolveSession($request->input('session'));

        // Get user using id
        $user = $session ? User::where('uuid', $session)->first() : null;
        if ($user && $user->email !== $email) {
            return response()->error('Email address provided does not match for this verification session.');
        }

        if ($user) {
            // create verification code
            VerificationCode::generateEmailVerificationFor($user);
        } else {
            return response()->error('No user found with provided email address.');
        }

        return response()->json([
            'status' => 'ok',
        ]);
    }

    /**
     * Send/Resend verification SMS.
     *
     * @param \\Illuminate\Http\Request $request
     *
     * @return \Illuminate\Http\Response $response
     */
    public function sendVerificationSms(Request $request)
    {
        $phone        = $request->input('phone');
        $session      = $this->resolveSession($request->input('session'));

        // Get user using id
        $user = $session ? User::where('uuid', $session)->first() : null;
        if (!$user) {
            return response()->error('This verification session has expired. Sign in again to get a new one.');
        }

        if ($user->phone !== $phone) {
            return response()->error('Phone number provided does not match for this verification session.');
        }

        if ($user) {
            // create verification code
            VerificationCode::generateSmsVerificationFor($user);
        }

        return response()->json([
            'status' => 'ok',
        ]);
    }

    /**
     * Verfiy and validate an email address with code.
     *
     * @param \\Illuminate\Http\Request $request
     *
     * @return \Illuminate\Http\Response $response
     */
    public function verifyEmail(Request $request)
    {
        $code = $request->input('code');

        // users uuid as session, if not valid check session
        $session = $this->resolveSession($request->input('session')) ?? session('user');

        // make sure session is found
        if (!$session || !is_string($session)) {
            return response()->error('No session to verify email for.');
        }

        // The account the code belongs to, never the caller: a code verifies its own subject
        $user = User::where('uuid', $session)->first();

        // Handle no user
        if (!$user) {
            return response()->error('No user found using this email.');
        }

        // A verified account signs in with its credentials. Issuing a token here would make
        // a verification code a second way into an account that no longer needs one.
        if ($user->isVerified()) {
            return response()->error('This account is already verified. Sign in with your email and password.');
        }

        // Wrong codes count against the code under a row lock, and lock it after
        // MAX_ATTEMPTS. An email code is tried first, then a code sent by SMS.
        $verifyCode = null;
        $locked     = false;
        foreach (['email_verification', 'phone_verification'] as $for) {
            $verifyCode = VerificationCode::attempt(VerificationCode::activeForSubjectQuery($for, $user->uuid, true), $code, VerificationCode::MAX_ATTEMPTS, $outcome);
            if ($verifyCode) {
                break;
            }
            $locked = $locked || $outcome === VerificationCode::CHECK_LOCKED;
        }

        // no verification code found
        if (!$verifyCode) {
            return response()->error($locked ? 'Too many wrong codes. Request a new code.' : 'Invalid verification code.');
        }

        // get verify time
        $verifiedAt = Carbon::now();

        // verify users email address or phone depending
        if ($verifyCode->for === 'email_verification') {
            $user->email_verified_at = $verifiedAt;
        } elseif ($verifyCode->for === 'phone_verification') {
            $user->phone_verified_at = $verifiedAt;
        }

        $user->status = 'active';
        $user->save();
        $verifyCode->consume();

        // Drivers and customers verify here too, but can't hold a console session
        $token = $user->canHoldConsoleSession() ? $user->updateLastLogin()->createToken($user->uuid)->plainTextToken : null;

        // Mark company onboarding as complete (email verification is final step)
        $company = $user->company;
        if ($company && $company->onboarding_completed_at === null) {
            $company->update([
                'onboarding_completed_at'      => $verifiedAt,
                'onboarding_completed_by_uuid' => $user->uuid,
            ]);
        }

        return response()->json([
            'status'      => 'ok',
            'verified_at' => $verifiedAt,
            'token'       => $token,
        ]);
    }

    /**
     * The user uuid behind a session param: a uuid, as is or base64 encoded (account signup),
     * or the base64 encoded token of a verification session (AuthController).
     */
    private function resolveSession($session): ?string
    {
        if (!is_string($session) || $session === '') {
            return null;
        }

        if (Str::isUuid($session)) {
            return $session;
        }

        $decoded = base64_decode($session, true);
        if (!is_string($decoded)) {
            return null;
        }

        if (Str::isUuid($decoded)) {
            return $decoded;
        }

        // Only the shape of a session token reaches Redis, not any key a caller names
        if (!preg_match('/^[A-Za-z0-9]{40}$/', $decoded)) {
            return null;
        }

        $userUuid = data_get(json_decode((string) Redis::get($decoded), true), 'user_uuid');

        return is_string($userUuid) ? $userUuid : null;
    }
}
