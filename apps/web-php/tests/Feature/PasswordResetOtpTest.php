<?php

namespace Tests\Feature;

use App\Mail\PasswordResetOtpMail;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

class PasswordResetOtpTest extends TestCase
{
    use RefreshDatabase;

    public function test_user_can_reset_password_with_email_otp(): void
    {
        Mail::fake();
        $user = User::factory()->create(['email' => 'viewer@example.com']);
        $otp = null;

        $this->post(route('password.email'), ['email' => $user->email])
            ->assertRedirect(route('password.reset'))
            ->assertSessionHas('status');

        Mail::assertSent(PasswordResetOtpMail::class, function (PasswordResetOtpMail $mail) use (&$otp, $user): bool {
            $otp = $mail->otp;

            return $mail->hasTo($user->email) && preg_match('/^\d{6}$/', $mail->otp) === 1;
        });
        $this->assertNotNull($otp);

        $reset = DB::table('password_reset_tokens')->where('email', $user->email)->first();
        $this->assertNotNull($reset);
        $this->assertNotSame($otp, $reset->token);
        $this->assertTrue(Hash::check($otp, $reset->token));

        $this->post(route('password.update'), [
            'email' => $user->email,
            'otp' => $otp,
            'password' => 'NewSecurePassword123!',
            'password_confirmation' => 'NewSecurePassword123!',
        ])->assertRedirect(route('login'))
            ->assertSessionHas('status');

        $this->assertTrue(Hash::check('NewSecurePassword123!', $user->fresh()->password));
        $this->assertDatabaseMissing('password_reset_tokens', ['email' => $user->email]);
    }

    public function test_unknown_email_receives_generic_recovery_response_without_sending_mail(): void
    {
        Mail::fake();

        $this->post(route('password.email'), ['email' => 'unknown@example.com'])
            ->assertRedirect(route('password.reset'))
            ->assertSessionHas('status');

        Mail::assertNothingSent();
        $this->assertDatabaseCount('password_reset_tokens', 0);
    }

    public function test_invalid_otp_does_not_change_password(): void
    {
        Mail::fake();
        $user = User::factory()->create(['email' => 'invalid-reset@example.com']);

        $this->post(route('password.email'), ['email' => $user->email]);
        $actualOtp = null;
        Mail::assertSent(PasswordResetOtpMail::class, function (PasswordResetOtpMail $mail) use (&$actualOtp): bool {
            $actualOtp = $mail->otp;

            return true;
        });
        $invalidOtp = $actualOtp === '000000' ? '000001' : '000000';

        $this->post(route('password.update'), [
            'email' => $user->email,
            'otp' => $invalidOtp,
            'password' => 'NewSecurePassword123!',
            'password_confirmation' => 'NewSecurePassword123!',
        ])->assertSessionHasErrors('otp');

        $this->assertFalse(Hash::check('NewSecurePassword123!', $user->fresh()->password));
        $this->assertDatabaseHas('password_reset_tokens', ['email' => $user->email]);
    }

    public function test_expired_otp_cannot_reset_password(): void
    {
        Mail::fake();
        $user = User::factory()->create(['email' => 'expired-reset@example.com']);

        $this->post(route('password.email'), ['email' => $user->email]);
        DB::table('password_reset_tokens')
            ->where('email', $user->email)
            ->update(['created_at' => now()->subMinutes(11)]);

        $this->post(route('password.update'), [
            'email' => $user->email,
            'otp' => '123456',
            'password' => 'NewSecurePassword123!',
            'password_confirmation' => 'NewSecurePassword123!',
        ])->assertSessionHasErrors('otp');

        $this->assertDatabaseMissing('password_reset_tokens', ['email' => $user->email]);
        $this->assertFalse(Hash::check('NewSecurePassword123!', $user->fresh()->password));
    }

    public function test_otp_cannot_be_guessed_after_five_invalid_attempts(): void
    {
        Mail::fake();
        $user = User::factory()->create(['email' => 'locked-reset@example.com']);

        $this->post(route('password.email'), ['email' => $user->email]);
        $actualOtp = null;
        Mail::assertSent(PasswordResetOtpMail::class, function (PasswordResetOtpMail $mail) use (&$actualOtp): bool {
            $actualOtp = $mail->otp;

            return true;
        });
        $invalidOtp = $actualOtp === '000000' ? '000001' : '000000';
        $payload = [
            'email' => $user->email,
            'otp' => $invalidOtp,
            'password' => 'NewSecurePassword123!',
            'password_confirmation' => 'NewSecurePassword123!',
        ];

        for ($attempt = 0; $attempt < 5; $attempt++) {
            $this->post(route('password.update'), $payload)->assertSessionHasErrors('otp');
        }

        $this->post(route('password.update'), [
            ...$payload,
            'otp' => $actualOtp,
        ])->assertSessionHasErrors('otp');

        $this->assertFalse(Hash::check('NewSecurePassword123!', $user->fresh()->password));
    }

    public function test_recovery_email_can_only_be_resent_once_per_minute(): void
    {
        Mail::fake();
        $user = User::factory()->create(['email' => 'resend-reset@example.com']);

        $this->post(route('password.email'), ['email' => $user->email]);
        $this->post(route('password.email'), ['email' => $user->email])
            ->assertSessionHas('status', 'Vui lòng đợi một phút trước khi yêu cầu mã mới.');

        Mail::assertSentTimes(PasswordResetOtpMail::class, 1);
    }
}
