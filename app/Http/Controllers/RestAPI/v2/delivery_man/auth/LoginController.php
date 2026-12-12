<?php

namespace App\Http\Controllers\RestAPI\v2\delivery_man\auth;

use App\Events\DeliverymanPasswordResetEvent;
use App\Http\Controllers\Controller;
use App\Models\DeliveryMan;
use App\Models\PasswordReset;
use App\Utils\Helpers;
use App\Utils\SMSModule;
use App\Utils\DeliveryPhoneNumber;
use Illuminate\Validation\ValidationException;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Modules\Gateways\Traits\SmsGateway;

class LoginController extends Controller
{
    public function login(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'phone' => 'required',
            'password' => 'required|min:8'
        ]);

        if ($validator->fails()) {
            return response()->json(['errors' => Helpers::validationErrorProcessor($validator)], 403);
        }

        /**
         * checking if existing delivery man has a country code or not
         */

        $d_man = $this->findDeliveryMan($request);

        if (isset($d_man) && $d_man['is_active'] == 1 && Hash::check($request->password, $d_man->password)) {
            $token = Str::random(50);
            $d_man->auth_token = $token;
            $d_man->save();
            return response()->json(['token' => $token], 200);
        } else {
            $errors = [];
            array_push($errors, ['code' => 'auth-001', 'message' => 'Invalid credential or account suspended']);
            return response()->json([
                'errors' => $errors
            ], 401);
        }
    }

    public function reset_password_request(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'phone' => 'required',
        ]);

        if ($validator->fails()) {
            return response()->json(['errors' => Helpers::validationErrorProcessor($validator)], 403);
        }
        /**
         * Delete previous unused reset request
         */
        $delivery_man = $this->findDeliveryMan($request);

        if (isset($delivery_man)) {
            PasswordReset::where(['user_type' => 'delivery_man', 'identity' => $delivery_man->phone])->delete();
            $otp = (env('APP_MODE') == 'live') ? random_int(1000, 9999) : 1234;

            PasswordReset::insert([
                'identity' => $delivery_man->phone,
                'token' => $otp,
                'user_type' => 'delivery_man',
                'created_at' => now(),
            ]);

            $verification_by = getWebConfig(name: 'deliveryman_forgot_password_method') ?? 'phone';
            if ($verification_by == 'email') {
                $emailServices_smtp = getWebConfig(name: 'mail_config');

                if ($emailServices_smtp['status'] == 0) {
                    $emailServices_smtp = getWebConfig(name: 'mail_config_sendgrid');
                }
                if ($emailServices_smtp['status'] == 1) {
                    try {

                        $data = [
                            'userType' => 'delivery-man',
                            'templateName' => 'reset-password-verification',
                            'deliveryManName' => $delivery_man['f_name'],
                            'subject' => translate('OTP_Verification_for_password_reset'),
                            'title' => translate('OTP_Verification'),
                            'verificationCode' => $otp,
                        ];
                        event(new DeliverymanPasswordResetEvent(email: $delivery_man['email'], data: $data));
                    } catch (\Exception $ex) {
                        PasswordReset::where(['identity' => $delivery_man->phone, 'token' => $otp, 'user_type' => 'delivery_man'])->delete();
                        return response()->json(['message' => translate('email_send_failed'), 'verification_method' => 'email'], 503);
                    }
                    return response()->json(['message' => translate('OTP_sent_successfully.') . ' ' . translate('Please_check_your_email'), 'verification_method' => 'email'], 200);
                } else {
                    PasswordReset::where(['identity' => $delivery_man->phone, 'token' => $otp, 'user_type' => 'delivery_man'])->delete();
                    return response()->json(['message' => 'Email verification is selected, but the mail gateway is not enabled. Ask your administrator to configure email or select Phone (OTP).', 'verification_method' => 'email'], 503);
                }
            } elseif ($verification_by == 'phone') {
                $normalized = DeliveryPhoneNumber::normalize(
                    $delivery_man->phone,
                    $delivery_man->country_code ?: $request->country_code ?: '255'
                );
                $sent = SMSModule::sendCentralizedSMS($normalized['international'], $otp);
                if ($sent !== 'success') {
                    PasswordReset::where(['identity' => $delivery_man->phone, 'token' => $otp, 'user_type' => 'delivery_man'])->delete();
                    return response()->json(['errors' => [[
                        'code' => 'sms-send-failed',
                        'message' => 'The SMS gateway could not accept the verification code. Please retry or contact your shop administrator.',
                    ]], 'verification_method' => 'phone'], 503);
                }
                return response()->json(['message' => 'Verification code submitted to the SMS gateway. Please check your phone.', 'verification_method' => 'phone'], 200);
            }
            PasswordReset::where(['identity' => $delivery_man->phone, 'token' => $otp, 'user_type' => 'delivery_man'])->delete();
            return response()->json(['message' => 'The delivery password-reset verification method is not configured.'], 503);
        }

        return response()->json(['errors' => [
            ['code' => 'not-found', 'message' => translate('user_not_found')]
        ]], 403);
    }

    private function findDeliveryMan(Request $request): ?DeliveryMan
    {
        $country = $request->country_code;
        if (empty($country) && getWebConfig(name: 'country_code') === 'TZ') {
            $country = '255';
        }
        try {
            $number = DeliveryPhoneNumber::normalize((string) $request->phone, $country);
        } catch (\InvalidArgumentException $exception) {
            throw ValidationException::withMessages(['phone' => $exception->getMessage()]);
        }
        $query = DeliveryMan::whereIn('phone', $number['phone_candidates']);
        $query->where(function ($query) use ($number) {
            if ($number['country_candidates']) {
                $query->whereIn('country_code', $number['country_candidates'])->orWhereNull('country_code')->orWhere('country_code', '');
            } else {
                $query->whereNull('country_code')->orWhere('country_code', '');
            }
        });
        $matches = $query->limit(2)->get();
        if ($matches->count() > 1) {
            throw ValidationException::withMessages(['phone' => 'Multiple delivery accounts match this number in different formats. Ask your administrator to remove the duplicate.']);
        }
        return $matches->first();
    }

    public function otp_verification_submit(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'otp' => 'required',
        ]);

        if ($validator->fails()) {
            return response()->json(['errors' => Helpers::validationErrorProcessor($validator)], 403);
        }

        $data = PasswordReset::where(['token' => $request['otp'], 'user_type' => 'delivery_man'])->first();

        if (!$data) {
            return response()->json(['message' => translate('Invalid_OTP')], 403);
        }

        $time_diff = $data->created_at->diffInMinutes(Carbon::now());

        if ($time_diff > 2) {
            PasswordReset::where(['token' => $request['otp'], 'user_type' => 'delivery_man'])->delete();

            return response()->json(['message' => translate('OTP_expired')], 403);
        }

        $phone = DeliveryMan::where(['phone' => $data->identity])->pluck('phone')->first();

        return response()->json(['message' => translate('OTP_verified_successfully'), 'phone' => $phone], 200);
    }


    public function reset_password_submit(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'phone' => 'required',
            'password' => 'required|same:confirm_password|min:8',
        ]);

        if ($validator->fails()) {
            return response()->json(['errors' => Helpers::validationErrorProcessor($validator)], 403);
        }

        DeliveryMan::where(['phone' => $request['phone']])
            ->update(['password' => bcrypt(str_replace(' ', '', $request['password']))]);

        PasswordReset::where(['identity' => $request['phone'], 'user_type' => 'delivery_man'])->delete();

        return response()->json(['message' => translate('Password_changed_successfully')], 200);

    }
}
