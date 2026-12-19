<?php

namespace App\Http\Controllers;

use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use App\Http\Controllers\BaseController as BaseController;
use App\Mail\WelcomeEmail;
use App\Models\Roles;
use App\Models\Site;
use Illuminate\Support\Facades\Auth;
use Tymon\JWTAuth\Facades\JWTAuth;
use Illuminate\Support\Str;
use Illuminate\Support\Facades\File;
use DB;
use Carbon\Carbon;
use Hash;
use Illuminate\Support\Facades\Mail;
use App\Models\AppVersion;
use App\Models\BonusTypes;
use App\Models\Wallet;
use Illuminate\Support\Facades\Cache;
use Illuminate\Validation\Rule;
use Laravel\Socialite\Facades\Socialite;
use Illuminate\Support\Facades\Http;

class AuthController extends BaseController
{
    /**
     * Create a new AuthController instance.
     *
     * @return void
     */
    public function __construct()
    {
        $this->middleware('auth:api', 
        [
            'except' => 
            [
                'login', 'register', 'sendOtp', 'verifyOtp', 'updateEmail', 'isVerifiedEmail', 'deleteMyAccount', 'googleAuth', 'guest-login',
                // Renewing is for a token that has just run out, which this
                // middleware would refuse. refresh() checks the token itself:
                // signed by us, not blacklisted, and within JWT_REFRESH_TTL.
                'refresh',
            ]
        ]);
    }

    public function allUsers()
    {
        if (auth()->user()->hasRole('superadmin') || auth()->user()->hasRole('admin')) {
            $user = User::with('roles')
                ->paginateSafe();
            return $this->sendResponse($user, 'User successfully registered');
        } else {
            return $this->sendError('Unauthorized', '', 401);
        }
    }

    public function listUsers(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'apitype' => 'required|string|in:list,dropdown',
            'search'  => 'nullable|string|max:100',
            'per_page'=> 'nullable|integer|min:1|max:30',
        ]);

        if ($validator->fails()) {
            return $this->sendError($validator->errors(), '', 200);
        }

        $columns = $request->apitype === 'dropdown'
            ? ['id', 'name', 'mobile', 'email', 'profile_picture']
            : ['id', 'name', 'mobile', 'email', 'gender', 'dob', 'profile_picture', 'isVerified', 'registered_from', 'created_at'];

        $query = User::select($columns);

        if ($request->apitype === 'list') {
            $query->with('roles:id,name,code');
        }

        if ($request->filled('search')) {
            $hash = User::makeBlindIndex($request->search);
            $query->where(function ($q) use ($hash) {
                $q->where('name_hash', $hash)
                  ->orWhere('email_hash', $hash)
                  ->orWhere('mobile_hash', $hash);
            });
        }

        $users = $query->latest()->paginateSafe();

        return $this->sendResponse($users, 'Users retrieved successfully.');
    }

    /**
     * Get a JWT via given credentials.
     *
     * @return \Illuminate\Http\JsonResponse
     */
    public function login(Request $request)
    {
        $request->attributes->set('app_version', Cache::has('app_version') ? Cache::get('app_version')->version_number : optional(AppVersion::latest()->first())->version_number);

        $validator = Validator::make($request->all(), [
            'email' => 'required|email',
            'password' => 'required|string',
        ]);

        if ($validator->fails()) {
            return $this->sendError($validator->errors(), '', 200);
        }

        if (!$token = auth()->attempt($validator->validated(), ['exp' => null])) {
            return $this->sendError('invalid credentials', '', 200);
        }

        $user = Auth::user();

        $isAdmin = $user->hasRole('superadmin') || $user->hasRole('admin');

        if ($user && Str::startsWith($request->route()->getPrefix(), 'admin') && !$isAdmin) {
            return $this->sendError('Unauthorized', '', 401);
        }

        if ($user && !$user->isVerified && !$isAdmin) {
            return $this->sendError('Please verify your email for login', '', 200);
        }

        return $this->createNewToken($token, 'Logged In...!');
    }

    /**
     * Register a User.
     *
     * @return \Illuminate\Http\JsonResponse
     */
    public function register(Request $request)
    {
        try {
            // $prefix = $request->route()->getPrefix();
            // $prefixParts = explode('/', $request->route()->getPrefix());
            // $prefix = $prefixParts[0];

            // there is error in validation for superadmin role return error
            $isGuest = $request->input('is_guest', false);

            $rules = [
                'role_code' => 'sometimes|exists:roles,code',
                'language' => 'sometimes|required|in:mr,en',
                'name' => 'required|string|between:2,60',
                'email' => 'required_if:mobile,null|nullable|string|email|max:100',
                'mobile' => 'required_if:email,null|nullable|digits:10',
                'password' => 'sometimes|string|required_with:email|confirmed|min:6',
                'profile_picture' => 'nullable|string',
                'latitude' => 'sometimes|required_with:longitude',
                'longitude' => 'sometimes|required_with:latitude',
                'referral_code' => 'sometimes|nullable|exists:users,uid',
            ];

            // Modify rules if it's a guest registration
            if ($isGuest) {
                // Guest only needs a name (everything else optional)
                $rules = [
                    'name' => 'required|string|between:2,60',
                    'email' => 'nullable|string|email|max:100',
                    'mobile' => 'nullable|digits:10',
                    'password' => 'sometimes|nullable|string|min:6',
                    'latitude' => 'sometimes|required_with:longitude',
                    'longitude' => 'sometimes|required_with:latitude',
                ];
            }

            $validator = Validator::make($request->all(), $rules, [
                'referral_code.exists' => 'Invalid Referral Code...!',
            ]);


            if ($validator->fails()) {
                return $this->sendError($validator->errors(), [], 200);
            }

            // Uniqueness check via blind index (email/mobile are encrypted in DB)
            if ($request->filled('email')) {
                $existing = User::findByEmail($request->email);
                if ($existing) {
                    return $this->sendError(
                        ['email' => ['The email has already been taken.']],
                        ['isVerified' => $existing->isVerified],
                        200
                    );
                }
            }
            if ($request->filled('mobile')) {
                $existing = User::findByMobile($request->mobile);
                if ($existing) {
                    return $this->sendError(['mobile' => ['The mobile has already been taken.']], [], 200);
                }
            }

            if ($request->password == "") {
                $password = Str::random(10);
            } else {
                $password = $request->password;
            }

            $input = $validator->validated();
            $date = currentDate();
            Log::info("upload file starting");

            //upload profile Image      
            if (isValidReturn($input, 'profile_picture')) {

                $directory = config('constants.upload_path.profile_picture') . $request->name;

                $image_64 = $request->input('profile_picture');

                $extension = explode('/', explode(':', substr($image_64, 0, strpos($image_64, ';')))[1])[1];

                $replace = substr($image_64, 0, strpos($image_64, ',') + 1);

                $image = str_replace($replace, '', $image_64);

                $image = str_replace(' ', '+', $image);

                $imageName = Str::random(10) . '.' . $extension;

                Storage::put($directory . '/' . $imageName, base64_decode($image));

                $input['profile_picture'] = $directory . '/' . $imageName;

                Log::info("FILE STORED" . $input['profile_picture']);
            }

            $input['password'] = bcrypt($password);

            // Determine role to assign
            if (Str::startsWith($request->route()->getPrefix(), 'admin') && $request->filled('role_code')) {
                $assignRole = Roles::where('code', $request->role_code)->first();
            } else {
                $assignRole = Roles::where('code', 'tourist')->first();
            }
            unset($input['role_code']);

            #considering uid as coupon code
            $input['uid'] = Str::random(10);

            // Where did this signup come from — the Android app or the web. The app sends the
            // X-App-Source: mobile header; its native networking also puts "okhttp" in the
            // user agent. Anything else is the website. Stored once, at registration.
            $input['registered_from'] = $this->signupSource($request);

            $joiningBonus = BonusTypes::where(['code' => 'joining_bonus_coins'])->first();

            if (!$joiningBonus) {
                return $this->sendError('Something went wrong', '', 200);
            }

            $user = User::create($input);

            if ($assignRole) {
                $user->roles()->attach($assignRole->id);
            }

            $referrer = [];

            if (isValidReturn($input, 'referral_code')) {
                $referrer = User::where('uid', $input['referral_code'])->first();

                if (!$referrer) {
                    return $this->sendError('Invalid Referral Code...!', '', 200);
                }

                $referralBonus = BonusTypes::where(['code' => 'referral_bonus_coins'])->first();

                if (!$referralBonus) {
                    return $this->sendError('Something went wrong', '', 200);
                }

                $referrerWallet = new Wallet([
                    'user_id' => $referrer->id,
                    'bonus_id' => $referralBonus->id,
                    'amount' => $referralBonus->amount,
                    'description' => "Referral bonus on successful registration of a new user",
                    'referee_id' => $user->id
                ]);

                $referrer->wallets()->save($referrerWallet);
            }

            $newUserWallet = new Wallet([
                'user_id' => $user->id,
                'bonus_id' => $joiningBonus->id,
                'amount' => $joiningBonus->amount,
                'description' => "Joining bonus on successfull registration",
                'referrer_id' => isValidReturn($referrer, 'id')
            ]);

            $user->wallets()->save($newUserWallet);

            $user = User::with('roles:id,name,code')
                ->select('id', 'name', 'email', 'isVerified', 'profile_picture', 'gender', 'uid')
                ->find($user->id);

            if ($request->has(['latitude', 'longitude'])) {
                // Coordinates are kept even when reverse geocoding fails.
                $locationDetails = addressFromCoordinates($request->latitude, $request->longitude);

                if (is_array($locationDetails)) {
                    $user->address()->create($locationDetails);
                }
            }

            if (
                $user &&
                !empty($user->email) &&
                !Str::startsWith($request->route()->getPrefix(), 'admin') &&
                !($user->hasRole('superadmin') || $user->hasRole('admin'))
            ) {
                Mail::to($user->email)->send(new WelcomeEmail($user, $password));
            }

            if ($isGuest) {
                $user = User::find($user->id);

                $token = JWTAuth::fromUser($user);
                return $this->createNewToken($token, 'Logged In Successfully!', $isGuest);
            }

            return $this->sendResponse($user, 'User successfully registered');
        } catch (\Throwable $th) {
            Log::error($th->getMessage());
            throw $th;
        }
    }

    /**
     * Update the specified resource in storage.
     *
     * @param  \Illuminate\Http\Request  $request
     * @return \Illuminate\Http\Response
     */
    public function updateProfile(Request $request)
    {
        try {
            $user = auth()->user();

            // Validate the incoming request data
            $validator = Validator::make($request->all(), [
                'email' => 'sometimes|nullable|email',
                'password' => 'sometimes|nullable|string|confirmed|min:6',
                'profile_picture' => 'sometimes|nullable|string',
                'language' => 'sometimes|required|in:mr,en',
                // `sometimes|required`: editing only your name never touches mobile, but the
                // moment `mobile` is in the payload it must be a real 10-digit number —
                // sending it empty or null is rejected, so a vendor cannot blank out the
                // WhatsApp number buyers reach them on. See VendorMiddleware.
                'mobile' => 'sometimes|required|digits:10',
                'dob' => 'sometimes|nullable|date_format:Y-m-d',
                'gender' => 'sometimes|nullable|string',
                'latitude' => 'sometimes|nullable|numeric|required_with:longitude',
                'longitude' => 'sometimes|nullable|numeric|required_with:latitude',
            ], [
                'mobile.required' => 'WhatsApp mobile number is required.',
                'mobile.digits'   => 'WhatsApp mobile number must be 10 digits.',
            ]);

            if ($validator->fails()) {
                return $this->sendError($validator->errors(), '', 200);
            }

            // Uniqueness check via blind index (email/mobile are encrypted in DB)
            if ($request->filled('email')) {
                $existing = User::findByEmail($request->email);
                if ($existing && $existing->id !== $user->id) {
                    return $this->sendError(['email' => ['The email has already been taken.']], '', 200);
                }
            }
            if ($request->filled('mobile')) {
                $existing = User::findByMobile($request->mobile);
                if ($existing && $existing->id !== $user->id) {
                    return $this->sendError(['mobile' => ['The mobile has already been taken.']], '', 200);
                }
            }

            $input = $validator->validated();

            if ($request->has('password') && $request->password != "") {
                $input['password'] = bcrypt($request->password);
            }

            if (isset($input['profile_picture']) && $input['profile_picture']) {
                $rawOld = $user->getRawOriginal('profile_picture');
                if ($rawOld && !str_starts_with($rawOld, 'http') && Storage::exists($rawOld)) {
                    Storage::delete($rawOld);
                }
            }

            $updateData = array_filter($input, fn($v) => $v !== null && $v !== '');
            if ($request->has('dob')) $updateData['dob'] = $input['dob'];
            if ($request->has('gender')) $updateData['gender'] = $input['gender'];

            unset($updateData['latitude'], $updateData['longitude']);
            $user->update($updateData);

            if ($request->has('latitude') && $request->has('longitude')) {
                // Coordinates are kept even when reverse geocoding fails.
                $locationDetails = addressFromCoordinates($request->latitude, $request->longitude);

                if (is_array($locationDetails)) {
                    $user->address()->updateOrCreate(
                        ['addressable_id' => $user->id, 'addressable_type' => get_class($user)],
                        $locationDetails
                    );
                }
            }

            return $this->sendResponse($user, 'User successfully updated');
        } catch (\Throwable $th) {
            Log::error($th->getMessage());
            throw $th;
        }
    }

    /**
     * Update the specified resource in storage.
     *
     * @param  \Illuminate\Http\Request  $request
     * @return \Illuminate\Http\Response
     */
    public function isVerifiedEmail(Request $request)
    {
        try {
            $validator = Validator::make($request->all(), [
                'email' => 'required|email|unique:users,email',
            ]);

            if ($validator->fails()) {
                $errors = $validator->errors();
                $data = [];
                if ($errors->has('email') && $errors->get('email')[0] === 'The email has already been taken.')
                    $data = ['isVerified' => User::findByEmail($request->email)?->isVerified];

                return $this->sendResponse($data, $validator->errors());
            }

            return $this->sendResponse(true, 'Please register for login', false);
        } catch (\Throwable $th) {
            Log::error($th->getMessage());
            throw $th;
        }
    }

    /**
     * Update the specified resource in storage.
     *
     * @param  \Illuminate\Http\Request  $request
     * @return \Illuminate\Http\Response
     */
    public function updateEmail(Request $request)
    {
        try {
            $validator = Validator::make(
                $request->all(),
                [
                    'id' => 'required|exists:users,id,email,' . $request->email,
                    'email' => 'required|email',
                    'new_email' => 'required|email|different:email',
                    'uid' => 'required|string|exists:users,uid',
                ],
                [
                    'id.exists' => 'Unauthorized action.',
                    'uid.required' => 'The user id field is required.',
                    'uid.exists' => 'Invalid User Id...! Please check your email for user id..!'
                ]
            );

            if ($validator->fails()) {
                return $this->sendError($validator->errors(), '', 200);
            }

            $user = User::where('id', $request->id)->first();

            // Verify current email matches using blind index
            if (!$user || $user->email_hash !== User::makeBlindIndex($request->email)) {
                return $this->sendError('Unable to change email', '', 200);
            }

            $updated = $user->update([
                'email'      => $request->new_email,
                'email_hash' => User::makeBlindIndex($request->new_email),
            ]);

            if (!$updated) {
                return $this->sendError('Unable to change email', '', 200);
            }

            $user = User::where('id', $request->id)->first();

            $otp         = random_int(100000, 999999);
            $otpCreatedAt = Carbon::parse($user->otp_created_at);
            $now          = Carbon::now();

            if ($user->otp_created_at != null && $now->diffInMinutes($otpCreatedAt) < 5) {
                return $this->sendError('OTP has already been sent. Please wait 5 minutes before requesting a new one.', '', 200);
            }

            $user->update([
                'otp'            => $otp,
                'otp_created_at' => Carbon::now(),
            ]);

            $destination = array_key_first($request->all()) == 'email' ? 'email' : 'mobile';

            $otpSent = sendOTP($otp, $destination, $user);

            return $this->sendResponse($otpSent, 'Email successfully changed & OTP has been sent to your new email ..!');
        } catch (\Throwable $th) {
            Log::error($th->getMessage());
            throw $th;
        }
    }
    /**
     * Log the user out (Invalidate the token).
     *
     * @return \Illuminate\Http\JsonResponse
     */
    public function logout()
    {
        auth()->logout();

        return $this->sendResponse(null, 'User successfully signed out');

        // return response()->json(['message' => 'User successfully signed out']);
    }

    /**
     * Refresh a token.
     *
     * @return \Illuminate\Http\JsonResponse
     */
    /**
     * A new token for the one the app holds, even if that one has expired, as
     * long as it was issued within JWT_REFRESH_TTL (30 days). The old token is
     * blacklisted after JWT_BLACKLIST_GRACE_PERIOD, so requests already on
     * their way with it still go through.
     *
     * The library's refresh keeps the old token's issue time, and the 30 days
     * count from it, so a chain of renewals would still end a month after the
     * first sign-in. Its refresh is used only to check and retire the old
     * token; the token handed back is a fresh one, issued now.
     */
    public function refresh()
    {
        $checked = auth()->refresh();
        $user = JWTAuth::setToken($checked)->authenticate();
        JWTAuth::invalidate(true);

        return $this->createNewToken(JWTAuth::fromUser($user), 'Refreshed token...!');
    }

    /**
     * Get the authenticated User.
     *
     * @return \Illuminate\Http\JsonResponse
     */
    public function userProfile()
    {
        $user = auth()->user();

        $user->load(['favourites.favouritable', 'rating', 'commentsOfUser', 'commentsOnUser', 'contacts', 'addresses']);

        // The wallet total, as `wallets_sum_amount`. loadSum marks it as already in sync;
        // assigning the property instead left it dirty on the authenticated user, so a
        // later save of that same instance (updateProfile) tried to write it as a column.
        //
        // Coins only. AI trip credits are booked on the same `wallets` ledger
        // (CreditLedger, bonus type `trip_credit`) and are not points: summing every
        // row added a traveller's free plans to their "Wallet Points".
        $user->loadSum(['wallets' => fn ($q) => $q->whereNotIn(
            'bonus_id',
            fn ($types) => $types->select('id')->from('bonus_types')->where('code', 'trip_credit')
        )], 'amount');

        return $this->sendResponse($user, 'User Fetched..!');
    }

    /**
     * Where a signup originated: 'android' or 'web'.
     *
     * The app is identified by the X-App-Source: mobile header it sends, with the "okhttp"
     * user agent from React Native's native networking as a fallback. Everything else is the
     * website. Only Android ships today; when iOS lands, extend this rather than the callers.
     */
    private function signupSource(Request $request): string
    {
        $source = strtolower($request->header('X-App-Source', ''));
        $agent  = strtolower($request->userAgent() ?? '');

        $isApp = $source === 'mobile'
            || str_contains($agent, 'okhttp')
            || str_contains($agent, 'expo');

        return $isApp ? 'android' : 'web';
    }

    /**
     * Get the token array structure.
     *
     * @param  string $token
     *
     * @return \Illuminate\Http\JsonResponse
     */
    protected function createNewToken($token, $message, $isGuest = false, array $extra = [])
    {
        $user = JWTAuth::setToken($token)->authenticate();
        $user->load('roles:id,name,code');

        $response = [
            'access_token' => $token,
            'token_type'   => 'bearer',
            'expires_in'   => null,
            'isGuest'      => $isGuest,
            'user'         => $user,
        ] + $extra;

        return $this->sendResponse($response, $message);
    }

    public function sendOtp(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'email'  => 'sometimes|nullable|required_without:mobile|email|exists:users,email_hash,' . User::makeBlindIndex($request->email ?? ''),
            'mobile' => 'sometimes|nullable|required_without:email',
        ]);

        if ($validator->fails()) {
            return $this->sendError($validator->errors(), '', 200);
        }

        $otp = random_int(100000, 999999);

        $user = $request->filled('email')
            ? User::findByEmail($request->email)
            : User::findByMobile($request->mobile);

        if (!$user) {
            return $this->sendError('User not found', '', 200);
        }

        $otpCreatedAt = Carbon::parse($user->otp_created_at);
        $now = Carbon::now();

        if ($user->otp_created_at != null && $now->diffInMinutes($otpCreatedAt) < 5) {
            return $this->sendError('OTP has already been sent. Please wait 5 minutes before requesting a new one.', '', 200);
        }

        $user->update([
            'otp'            => User::hashOtp((string) $otp), // store hashed OTP
            'otp_created_at' => Carbon::now(),
        ]);

        $destination = array_key_first($request->all()) == 'email' ? 'email' : 'mobile';

        $data = sendOTP($otp, $destination, $user);

        return $this->sendResponse($data, 'OTP successfully sent!');
    }

    public function verifyOtp(Request $request)
    {
        try {
            $validator = Validator::make($request->all(), [
                'email'  => 'sometimes|nullable|required_without:mobile|email',
                'mobile' => 'sometimes|nullable|required_without:email',
                'otp'    => 'required',
                'delete' => 'nullable|boolean',
            ]);

            if ($validator->fails()) {
                return $this->sendError($validator->errors(), '', 200);
            }

            $delete = isValidReturn($request->all(), 'delete');

            // Find user by blind index
            $user = $request->filled('email')
                ? User::findByEmail($request->email)
                : User::findByMobile($request->mobile);

            if (!$user) {
                return $this->sendError('Invalid OTP', [], 200);
            }

            // Verify hashed OTP
            if (!User::verifyOtp((string) $request->otp, (string) $user->getRawOriginal('otp'))) {
                return $this->sendError('Invalid OTP', [], 200);
            }

            if ($delete) {
                Wallet::where('user_id', $user->id)->delete();
                $user->delete();
                return $this->sendResponse(null, 'Your account has been removed from our database.');
            }

            $user->update([
                'otp'        => null,
                'isVerified' => true,
            ]);
            // email_verified_at is deliberately NOT in User $fillable —
            // Laravel's own default User model leaves it out, because any
            // update($request->all()) path would then let a caller mark their
            // own email verified. Mass assignment therefore DROPS it silently,
            // which is why verified.email refused every trip. forceFill is the
            // explicit, non-mass-assignable write.
            $user->forceFill(['email_verified_at' => Carbon::now()])->save();

            $token = JWTAuth::fromUser($user);
            return $this->createNewToken($token, 'Logged In Successfully!');

        } catch (\Throwable $th) {
            Log::error($th->getMessage());
            return $this->sendError('An error occurred.', [], 500);
        }
    }


    public function getAllFavourites($id)
    {
        $user = User::with('favourites')->find($id);

        if (is_null($user)) {
            return $this->sendError('User not found', [], 404);
        }

        $favourites = $user->favourites;

        if ($favourites->isEmpty()) {
            return $this->sendError('Empty', [], 404);
        }

        return $this->sendResponse($favourites, 'Favourites successfully Retrieved...!');
    }

    public function deleteMyAccount(Request $request)
    {
        try {
            $req = $request->only('email');

            $validator = Validator::make($req, [
                'email' => [
                    'sometimes',
                    'required',
                    'email',
                    Rule::exists('users', 'email')->where(function ($query) {
                        $query->whereNull('deleted_at');
                    }),
                ],
            ]);

            if ($validator->fails()) {
                return $this->sendError($validator->errors(), '', 200);
            }

            $filter = [];

            if (isValidReturn($req, 'email')) {
                $filter = ['email' => $request->email];
            } else {
                logger("not yet develpped");
                $filter = ['email' => auth()->user()->email];
            }

            $otp =  random_int(100000, 999999);

            $user = User::where($filter)->first();

            $otpCreatedAt = Carbon::parse($user->otp_created_at);
            $now = Carbon::now();

            if ($user->otp_created_at != null && $now->diffInMinutes($otpCreatedAt) < 5) {
                return $this->sendError('OTP has already been sent. Please wait 5 minutes before requesting a new one.', '', 200);
            }

            $updateStatus =  array(
                'otp' => $otp,
                'otp_created_at' =>  Carbon::now(),
            );

            $user->update($updateStatus);

            $destination = array_key_first($filter) == 'email' ? 'email' : 'mobile';

            $data = sendOTP($otp, $destination, $user, 'account_delete');

            return $this->sendResponse($data, 'OTP successfully sent!');
        } catch (\Throwable $th) {
            Log::error($th->getMessage());
            return $this->sendError('Something went wrong', [], 500);
        }
    }

    public function googleAuth(Request $request)
    {
        $token = $request->input('token');

        Log::info('[googleAuth] Request received', [
            'ip'         => $request->ip(),
            'has_token'  => !empty($token),
            'user_email' => $request->input('userEmail'),
        ]);

        $validator = Validator::make(
            $request->all(),
            [
                'language' => 'sometimes|required|in:mr,en',
                'latitude' => 'sometimes|required_with:longitude',
                'longitude' => 'sometimes|required_with:latitude',
                // Not `exists`: a wrong code must never stop a sign-in. The app
                // keeps the code it was given and sends it every time, so
                // rejecting it locked people out until they cleared the app's
                // data. Whether it applied is reported in `referral` instead.
                'referral_code' => 'sometimes|nullable|string|max:64',
            ]
        );

        if ($validator->fails()) {
            Log::warning('[googleAuth] Validation failed', ['errors' => $validator->errors()->toArray()]);
            return $this->sendError($validator->errors(), [], 200);
        }

        if (empty($token)) {
            Log::warning('[googleAuth] No token provided in request');
            return $this->sendError('Google token is required.', '', 200);
        }

        // Decode the token locally (claims only, never the signature) to reveal WHY
        // Google might reject it: expired, wrong token type, or wrong audience.
        $segments = explode('.', $token);
        if (count($segments) !== 3) {
            // A JWT id_token has 3 segments; an opaque access_token (ya29.*) does not
            Log::warning('[googleAuth] Token is not a JWT id_token', [
                'segments'     => count($segments),
                'token_length' => strlen($token),
                'token_prefix' => substr($token, 0, 12),
            ]);
        } else {
            $claims = json_decode(base64_decode(strtr($segments[1], '-_', '+/')), true) ?? [];
            Log::info('[googleAuth] Token claims', [
                'iss'         => $claims['iss'] ?? null,
                'aud'         => $claims['aud'] ?? null,
                'azp'         => $claims['azp'] ?? null,
                'email'       => $claims['email'] ?? null,
                'iat'         => isset($claims['iat']) ? date('Y-m-d H:i:s', $claims['iat']) : null,
                'exp'         => isset($claims['exp']) ? date('Y-m-d H:i:s', $claims['exp']) : null,
                'is_expired'  => isset($claims['exp']) ? ($claims['exp'] < time()) : null,
                'server_time' => date('Y-m-d H:i:s'),
            ]);
        }

        try {
            $googleUser = Http::get('https://oauth2.googleapis.com/tokeninfo', [
                'id_token' => $token,
            ])->json() ?? [];
        } catch (\Throwable $th) {
            Log::error('[googleAuth] tokeninfo request failed: ' . $th->getMessage());
            return $this->sendError('Could not verify Google token. Please try again.', '', 200);
        }

        // Google returns {error, error_description} when the token is invalid/expired
        if (!isset($googleUser['sub'])) {
            $reason = $googleUser['error_description'] ?? $googleUser['error'] ?? 'Token verification failed';
            Log::warning('[googleAuth] Token rejected by Google', [
                'reason'   => $reason,
                'response' => $googleUser,
            ]);
            return $this->sendError('Google authentication failed: ' . $reason, '', 200);
        }

        // Google's tokeninfo only proves the token is a genuine, unexpired Google
        // id_token — not that it was minted for us. Without this check an
        // id_token issued to ANY other app would log its owner in here, so an
        // app that gets a user to sign in with Google could replay the token and
        // take over that account. Confirm the audience is one of our clients.
        $allowedAudiences = (array) config('services.google.allowed_audiences', []);
        $audience = $googleUser['aud'] ?? null;

        if (empty($allowedAudiences)) {
            // Misconfiguration — refuse rather than silently accept anything.
            Log::error('[googleAuth] No allowed audiences configured; rejecting', ['aud' => $audience]);
            return $this->sendError('Google authentication is not configured correctly.', '', 200);
        }

        if (!is_string($audience) || !in_array($audience, $allowedAudiences, true)) {
            // If a legitimate client id is missing here, it shows up in this log
            // line and can be added via GOOGLE_ALLOWED_AUDIENCES without a deploy.
            Log::warning('[googleAuth] Token rejected: audience is not one of ours', [
                'aud'     => $audience,
                'allowed' => $allowedAudiences,
                'email'   => $googleUser['email'] ?? null,
            ]);
            return $this->sendError('Google authentication failed: unrecognised client.', '', 200);
        }

        Log::info('[googleAuth] Token verified by Google', [
            'sub'   => $googleUser['sub'],
            'email' => $googleUser['email'] ?? null,
            'aud'   => $audience,
        ]);

        try {
                $user = User::findByEmail($googleUser['email']);

                if ($user) {
                    $user->update(['isVerified' => true]);
                    // email_verified_at is deliberately NOT in User $fillable —
                    // Laravel's own default User model leaves it out, because any
                    // update($request->all()) path would then let a caller mark their
                    // own email verified. Mass assignment therefore DROPS it silently,
                    // which is why verified.email refused every trip. forceFill is the
                    // explicit, non-mass-assignable write.
                    $user->forceFill(['email_verified_at' => Carbon::now()])->save();

                    Log::info('[googleAuth] Existing user logged in', ['user_id' => $user->id]);

                    // Only new accounts used to get a location, so an account
                    // that already existed never had one and its profile map
                    // said "No location set yet" forever. Save the one the app
                    // sent — but only when the account has none, so a location
                    // the traveller set themselves is never overwritten by
                    // wherever they happened to sign in. Geocoding is a network
                    // call to Google; nothing about it may stop the sign-in.
                    if ($request->filled(['latitude', 'longitude']) && ! $user->addresses()->exists()) {
                        try {
                            $locationDetails = addressFromCoordinates($request->latitude, $request->longitude);

                            if (is_array($locationDetails)) {
                                $user->address()->create($locationDetails);
                            } else {
                                Log::info('[googleAuth] No usable location for existing user', [
                                    'user_id' => $user->id,
                                    'result'  => $locationDetails,
                                ]);
                            }
                        } catch (\Throwable $th) {
                            Log::warning('[googleAuth] Saving location failed: ' . $th->getMessage(), [
                                'user_id' => $user->id,
                            ]);
                        }
                    }

                    // A referral only counts for a new account.
                    $token = JWTAuth::fromUser($user);
                    return $this->createNewToken($token, 'Logged In Successfully!', false, [
                        'referral' => $request->filled('referral_code') ? 'not_applicable' : null,
                    ]);
                } else {
                    Log::info('[googleAuth] New user — starting registration', ['email' => $googleUser['email']]);
                    $validator = Validator::make(
                        $request->all(),
                        [
                            'latitude' => 'required_with:longitude',
                            'longitude' => 'required_with:latitude',
                        ]
                    );
            
                    if ($validator->fails()) {
                        Log::warning('[googleAuth] Registration validation failed (lat/lng)', ['errors' => $validator->errors()->toArray()]);
                        return $this->sendError($validator->errors(), [], 200);
                    }

                    // Create a new user if not found
                    $password = Str::random(10);
                    $roles = Roles::where('code', 'tourist')->first();

                    if (!$roles) {
                        Log::error('[googleAuth] "tourist" role not found — cannot register user');
                        return $this->sendError('Role not found', '', 200);
                    }
    
                    $input = [
                        'name' => $googleUser['name'],
                        'email' => $googleUser['email'],
                        'password' => bcrypt($password),
                        // email_verified_at is set after create() — see below.
                        'isVerified' => true,
                        'profile_picture' => preg_replace('/=s\d+-c$/', '=s400-c', $googleUser['picture'] ?? ''),
                        'uid' => Str::random(10),
                    ];
                    
                    $joiningBonus = BonusTypes::where(['code' => 'joining_bonus_coins'])->first();

                    if (!$joiningBonus) {
                        Log::error('[googleAuth] "joining_bonus_coins" bonus type not found');
                        return $this->sendError('Something went wrong', '', 200);
                    }

                    // Looked up before the account exists, so a wrong code can
                    // no longer leave a half-made account behind: it used to
                    // return an error after create(), with no joining bonus.
                    $referrer = null;
                    $referral = null;
                    if ($request->filled('referral_code')) {
                        $referrer = User::where('uid', $request['referral_code'])->first();
                        $referral = $referrer ? 'applied' : 'not_found';
                        if (!$referrer) {
                            Log::info('[googleAuth] Referral code not found; signing up without it', ['referral_code' => $request['referral_code']]);
                        }
                    }

                    $user = User::create($input);
                    // Not fillable, so it cannot ride along in create($input).
                    $user->forceFill(['email_verified_at' => Carbon::now()])->save();
                    $user->roles()->attach($roles->id);

                    Log::info('[googleAuth] New user created', ['user_id' => $user->id]);

                    $referralBonus = $referrer ? BonusTypes::where(['code' => 'referral_bonus_coins'])->first() : null;
                    if ($referrer && !$referralBonus) {
                        // The account exists by now; a missing bonus type is ours
                        // to fix, not a reason to fail the sign-up.
                        Log::error('[googleAuth] "referral_bonus_coins" bonus type not found; referral not credited');
                    }

                    if ($referrer && $referralBonus) {
                        $referrerWallet = new Wallet([
                            'user_id' => $referrer->id,
                            'bonus_id' => $referralBonus->id,
                            'amount' => $referralBonus->amount,
                            'description' => "Referral bonus on successful registration of a new user",
                            'referee_id' => $user->id
                        ]);
        
                        $referrer->wallets()->save($referrerWallet);
                    }
        
                    $newUserWallet = new Wallet([
                        'user_id' => $user->id,
                        'bonus_id' => $joiningBonus->id,
                        'amount' => $joiningBonus->amount,
                        'description' => "Joining bonus on successfull registration",
                        'referrer_id' => $referrer?->id,
                    ]);
        
                    $user->wallets()->save($newUserWallet);
        
                    $user = User::with('roles:id,name,code')
                        ->select('id', 'name', 'email', 'isVerified', 'profile_picture', 'gender', 'uid')
                        ->find($user->id);

                    if ($request->has(['latitude', 'longitude'])) {
                        // Coordinates are kept even when reverse geocoding fails.
                        $locationDetails = addressFromCoordinates($request->latitude, $request->longitude);

                        if (is_array($locationDetails)) {
                            $user->address()->create($locationDetails);
                        } else {
                            Log::info('[googleAuth] No usable location — user created without address', [
                                'user_id' => $user->id,
                                'result'  => $locationDetails,
                            ]);
                        }
                    }

                    Log::info('[googleAuth] Registration completed', ['user_id' => $user->id]);

                    $token = JWTAuth::fromUser($user);
                    return $this->createNewToken($token, 'Account Created Successfully!', false, [
                        'referral' => $referral,
                    ]);
                }
            } catch (\Throwable $th) {
                Log::error('[googleAuth] Exception during auth', [
                    'message' => $th->getMessage(),
                    'file'    => $th->getFile(),
                    'line'    => $th->getLine(),
                ]);
                return $this->sendError('An error occurred.', [], 500);
            }
    }
}
