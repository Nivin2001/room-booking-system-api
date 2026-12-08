<?php

namespace App\Models;

use Database\Factories\UserFactory;
use App\Notifications\VerifyEmailNotification;
use Illuminate\Auth\MustVerifyEmail as MustVerifyEmailBehavior;
use Illuminate\Contracts\Auth\MustVerifyEmail as MustVerifyEmailContract;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Laravel\Sanctum\HasApiTokens;

class User extends Authenticatable implements MustVerifyEmailContract
{
    /** @use HasFactory<UserFactory> */

    use HasApiTokens, HasFactory, MustVerifyEmailBehavior, Notifiable;

    public function sendEmailVerificationNotification(): void
    {
        $this->notify(new VerifyEmailNotification());
    }

    public function isDemoAccount(): bool
    {
        if (! config('demo.enabled')) {
            return false;
        }

        $email = strtolower((string) $this->email);

        return str_starts_with($email, 'demo-')
            && str_ends_with($email, '@'.strtolower((string) config('demo.account_email_domain')));
    }

    public function isDemoOwner(): bool
    {
        $ownerEmail = strtolower(trim((string) config('demo.owner_email')));

        return config('demo.enabled')
            && $this->role === 'admin'
            && $ownerEmail !== ''
            && hash_equals($ownerEmail, strtolower(trim((string) $this->email)));
    }

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = [
        'name',
        'email',
        'password',
        'role',
    ];

    /**
     * The attributes that should be hidden for serialization.
     *
     * @var list<string>
     */
    protected $hidden = [
        'password',
        'remember_token',
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
        ];
    }
    public function bookings()
{
    return $this->hasMany(Booking::class,'user_id');
}

public function approvedBookings()
{
    return $this->hasMany(Booking::class, 'approved_by');
}

public function refundOperations()
{
    return $this->hasMany(RefundOperation::class, 'requested_by');
}

public function createdSpaces()
{
    return $this->hasMany(Space::class, 'created_by');
}

public function assignedSpaces()
{
    return $this->hasMany(Space::class, 'staff_id');
}
}
