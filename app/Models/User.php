<?php

namespace App\Models;

use App\Notifications\ResetAccountPassword;
use App\Notifications\VerifyAccountEmail;
use Database\Factories\UserFactory;
use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;

#[Fillable(['name', 'email', 'password'])]
#[Hidden(['password', 'remember_token', 'stripe_customer_id', 'auth_version', 'two_factor_secret', 'two_factor_confirmed_at',
    'two_factor_last_step', 'two_factor_recovery_codes', 'two_factor_pending_secret', 'two_factor_pending_nonce', 'two_factor_pending_expires_at'])]
class User extends Authenticatable implements MustVerifyEmail
{
    /** @use HasFactory<UserFactory> */
    use HasFactory, Notifiable;

    protected $attributes = ['auth_version' => 0, 'operational_email_enabled' => false, 'operational_email_min_severity' => 'critical',
        'admin_copy_paused' => false, 'admin_copy_pause_version' => 0];

    public function sendEmailVerificationNotification(): void
    {
        $this->notify(new VerifyAccountEmail);
    }

    public function sendPasswordResetNotification(#[\SensitiveParameter] mixed $token): void
    {
        $this->notify(new ResetAccountPassword($token));
    }

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'auth_version' => 'integer',
            'operational_email_enabled' => 'boolean',
            'two_factor_secret' => 'encrypted',
            'two_factor_confirmed_at' => 'immutable_datetime',
            'two_factor_last_step' => 'integer',
            'two_factor_recovery_codes' => 'array',
            'two_factor_pending_secret' => 'encrypted',
            'two_factor_pending_expires_at' => 'immutable_datetime',
            'is_admin' => 'boolean',
            'copy_paused' => 'boolean',
            'admin_copy_paused' => 'boolean',
            'admin_copy_pause_version' => 'integer',
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
        ];
    }
}
