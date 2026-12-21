<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Mail\PasswordResetOtpMail;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\View\View;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;

class PasswordResetOtpController extends Controller
{
    private const OTP_TTL_MINUTES = 10;

    private const OTP_RESEND_SECONDS = 60;

    private const OTP_MAX_ATTEMPTS = 5;

    public function create(): View
    {
        return view('auth.forgot-password');
    }

    public function send(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'email' => ['required', 'email', 'max:255'],
        ]);
        $normalizedEmail = mb_strtolower($validated['email']);
        $emailKey = 'password-reset-otp:'.hash('sha256', $normalizedEmail);
        $status = 'Nếu địa chỉ này đã đăng ký, mã xác thực sẽ được gửi trong giây lát.';

        if (RateLimiter::tooManyAttempts($emailKey, 1)) {
            return redirect()->route('password.reset')
                ->with('recovery_email', $validated['email'])
                ->with('status', 'Vui lòng đợi một phút trước khi yêu cầu mã mới.');
        }

        RateLimiter::hit($emailKey, self::OTP_RESEND_SECONDS);

        $user = User::query()
            ->whereRaw('LOWER(email) = ?', [$normalizedEmail])
            ->first();

        if ($user) {
            $otp = str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);

            DB::table('password_reset_tokens')->updateOrInsert(
                ['email' => $user->email],
                [
                    'token' => Hash::make($otp),
                    'created_at' => now(),
                ],
            );

            try {
                Mail::to($user->email)->send(new PasswordResetOtpMail($otp));
            } catch (TransportExceptionInterface $exception) {
                DB::table('password_reset_tokens')->where('email', $user->email)->delete();
                RateLimiter::clear($emailKey);

                throw $exception;
            }

            RateLimiter::clear('password-reset-otp-attempt:'.hash('sha256', $normalizedEmail));
        }

        return redirect()->route('password.reset')
            ->with('recovery_email', $validated['email'])
            ->with('status', $status);
    }

    public function edit(Request $request): View
    {
        return view('auth.reset-password', [
            'email' => $request->session()->get('recovery_email', ''),
        ]);
    }

    public function update(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'email' => ['required', 'email', 'max:255'],
            'otp' => ['required', 'digits:6'],
            'password' => ['required', 'string', 'min:10', 'confirmed'],
        ]);
        $normalizedEmail = mb_strtolower($validated['email']);
        $attemptKey = 'password-reset-otp-attempt:'.hash('sha256', $normalizedEmail);

        if (RateLimiter::tooManyAttempts($attemptKey, self::OTP_MAX_ATTEMPTS)) {
            return back()
                ->withErrors(['otp' => 'Bạn đã nhập sai quá nhiều lần. Hãy yêu cầu mã OTP mới.'])
                ->onlyInput('email');
        }

        $reset = DB::table('password_reset_tokens')
            ->whereRaw('LOWER(email) = ?', [$normalizedEmail])
            ->first();

        if (! $reset || Carbon::parse($reset->created_at)->addMinutes(self::OTP_TTL_MINUTES)->isPast()) {
            if ($reset) {
                DB::table('password_reset_tokens')->where('email', $reset->email)->delete();
            }

            return back()
                ->withErrors(['otp' => 'Mã OTP không hợp lệ hoặc đã hết hạn.'])
                ->onlyInput('email');
        }

        if (! Hash::check($validated['otp'], $reset->token)) {
            RateLimiter::hit($attemptKey, self::OTP_TTL_MINUTES * 60);

            return back()
                ->withErrors(['otp' => 'Mã OTP không hợp lệ hoặc đã hết hạn.'])
                ->onlyInput('email');
        }

        $user = User::query()->where('email', $reset->email)->first();
        if (! $user) {
            DB::table('password_reset_tokens')->where('email', $reset->email)->delete();

            return back()
                ->withErrors(['otp' => 'Mã OTP không hợp lệ hoặc đã hết hạn.'])
                ->onlyInput('email');
        }

        $completed = DB::transaction(function () use ($user, $reset, $validated): bool {
            $lockedReset = DB::table('password_reset_tokens')
                ->where('email', $reset->email)
                ->lockForUpdate()
                ->first();

            if (
                ! $lockedReset
                || Carbon::parse($lockedReset->created_at)->addMinutes(self::OTP_TTL_MINUTES)->isPast()
                || ! Hash::check($validated['otp'], $lockedReset->token)
            ) {
                return false;
            }

            $lockedUser = User::query()->whereKey($user->getKey())->lockForUpdate()->first();
            if (! $lockedUser) {
                DB::table('password_reset_tokens')->where('email', $reset->email)->delete();

                return false;
            }

            $lockedUser->forceFill([
                'password' => $validated['password'],
                'remember_token' => Str::random(60),
            ])->save();
            DB::table('sessions')->where('user_id', $lockedUser->getKey())->delete();
            DB::table('password_reset_tokens')->where('email', $reset->email)->delete();

            return true;
        });

        if (! $completed) {
            RateLimiter::hit($attemptKey, self::OTP_TTL_MINUTES * 60);

            return back()
                ->withErrors(['otp' => 'Mã OTP không hợp lệ hoặc đã hết hạn.'])
                ->onlyInput('email');
        }

        RateLimiter::clear($attemptKey);

        return redirect()->route('login')
            ->with('status', 'Mật khẩu đã được đặt lại. Vui lòng đăng nhập bằng mật khẩu mới.');
    }
}
