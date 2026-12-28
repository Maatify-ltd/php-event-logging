<?php

declare(strict_types=1);

namespace Maatify\EventLogging\Tests\Support;

/** Key names that hold a one-time code or a session secret, and similar names that do not. */
final class SecretKeys
{
    /** @return iterable<string, array{string}> */
    public static function secret(): iterable
    {
        $keys = [
            'otp', 'OTP', 'otps', 'totp', 'hotp', 'user_otp', 'userOtp', 'otp1', 'otp_2', 'otp_code', 'otpCode', 'OTPCode',
            'pin', 'pins', 'card-pin', 'pin_code', 'pincode', 'passcode', 'passcodes', 'pass_code', 'totps', 'hotps',
            'one_time_code', 'one_time_codes', 'one_time_pins', 'oneTimeCode', 'onetimecode', 'one-time-pin', 'onetimepin', 'onetimepins', 'oneTimePass', 'one_time_passes',
            'verification_code', 'verificationCode', 'verificationcode', 'verify_code', 'confirmation_code', 'confirm_code',
            'authentication_code', 'auth_code', 'authorization_code', 'login_code', 'sign_in_code', 'signin_code', 'access_code', 'security_code',
            'recovery_codes', 'backupCodes', 'reset_code', 'activation_code', 'sms_code',
            'mfa_code', '2fa_code', 'tfa_code', '2FACode', 'twoFaCode', 'two_factor_code', 'twoFactorCode', 'twofa_code', 'step_up_code', 'stepup_code',
            'session', 'admin_session', 'HTTPSession', 'session_id', 'sessionId', 'sessionID', 'SESSION-ID', 'sessionid', 'session.id', 'session_ids',
            'session_key', 'session_cookie', 'session_cookies', 'sess_id', 'sess_key', 'sess_cookie', 'PHPSESSID', 'phpsession_id', 'jsess_id', 'JSESSIONID', 'ASP.NET_SessionId', 'sid', 'connect.sid', '_sid',
            'cookie', 'Set-Cookie', '-cookie',
        ];
        foreach ($keys as $key) {
            yield $key => [$key];
        }
    }

    /** @return iterable<string, array{string}> */
    public static function harmless(): iterable
    {
        $keys = [
            'footprint', 'hotpink', 'otp_channel', 'otp_attempts', 'otpSentAt',
            'shipping', 'spin', 'pinned', 'pin_length',
            'code', 'error_code', 'country_code', 'status_code', 'decode', 'barcode', 'login_code_length',
            'sessions', 'sessions_ended', 'session_count', 'sessionStartedAt', 'possession_id', 'obsession',
            'message_sid', 'inside', 'sidebar', 'request_id', 'correlation_id', 'ip_address', 'user_agent',
        ];
        foreach ($keys as $key) {
            yield $key => [$key];
        }
    }
}
