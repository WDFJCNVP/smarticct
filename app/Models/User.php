<?php

namespace App\Models;

// use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasManyThrough;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Str;

class User extends Authenticatable
{

    /** @use HasFactory<\Database\Factories\UserFactory> */
    use HasFactory, Notifiable, SoftDeletes;

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = [
        'name',
        'user_code',
        'role',
        'address',
        'email_address',
        'commuter_type',
        'phone_number',
        'age',
        'password',
        'type',
        'last_feed_viewed_at',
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
            'last_feed_viewed_at' => 'datetime',
            'login_locked_until' => 'datetime',
            'login_blocked_at' => 'datetime',
        ];
    }

    /**
     * The mobile number is the login identifier. Whatever format it arrives in,
     * it is always stored as 09XXXXXXXXX; blank becomes NULL (imported operators
     * may have no number, and NULLs don't collide in the unique index).
     */
    protected function phoneNumber(): Attribute
    {
        return Attribute::make(
            set: fn (?string $value) => filled($value) ? static::normalizePhoneNumber($value) : null,
        );
    }

    /**
     * Normalise 09XXXXXXXXX / 9XXXXXXXXX / 639XXXXXXXXX / +639XXXXXXXXX
     * (spaces, dashes and brackets ignored) to 09XXXXXXXXX. Input that is not a
     * PH mobile number is returned trimmed, so validation can reject it.
     */
    public static function normalizePhoneNumber(string $number): string
    {
        $cleaned = preg_replace('/[\s\-().]/', '', $number);

        if (preg_match('/^(?:\+?63|0)?(9\d{9})$/', $cleaned, $matches)) {
            return '0' . $matches[1];
        }

        return trim($number);
    }

    public function userStatus()
    {
        return $this->hasOne(UserStatus::class);
    }

    /**
     * An operator imported from the terminal's old records has no account:
     * no password was ever set, so they cannot log in. This is the single
     * source of truth for the "No account" label and for blocking login.
     * (Needs the password column to be loaded on the model.)
     */
    public function hasAccount(): bool
    {
        return filled($this->password);
    }

    public function scopeWithAccount(Builder $query): Builder
    {
        return $query->whereNotNull('password');
    }

    public function scopeWithoutAccount(Builder $query): Builder
    {
        return $query->whereNull('password');
    }

    public function isSuspended(): bool
    {
        return $this->userStatus?->status === 'suspended';
    }

    /**
     * True once a commuter has permanently deleted their own account via
     * UserService::deleteOwnAccount(). Their PII has already been wiped;
     * this flag exists purely to block login/session access, since the
     * row is intentionally kept (not soft-deleted) so historical records
     * belonging to other users can still resolve this user's relation
     * and display it as "Deleted User".
     */
    public function isDeleted(): bool
    {
        return (bool) $this->userStatus?->is_deleted;
    }

    public function postInterests() {
        return $this->hasMany(PostInterest::class);
    }

    public function posts() {
        return $this->hasMany(Post::class);
    }

    public function travelRecords() {
        return $this->hasMany(TravelRecord::class);
    }

    public function queues() {
        return $this->hasOne(Queue::class);
    }

    public function card() {
        return $this->hasOne(Card::class)->latestOfMany();
    }

    public function vehicles() {
        return $this->hasMany(Vehicle::class);
    }

    /** Rental requests this user made as a passenger. */
    public function rentalRequests(): HasMany
    {
        return $this->hasMany(RentalRequest::class, 'passenger_id');
    }

    /** Rental requests received for this operator's vehicles. */
    public function incomingRentalRequests(): HasManyThrough
    {
        return $this->hasManyThrough(RentalRequest::class, Vehicle::class);
    }

    public function cardReports()
    {
        return $this->hasMany(CardReport::class);
    }

    public function approvedCardReports()
    {
        return $this->hasMany(CardReport::class, 'approved_by');
    }

    public function initials(): string
    {
        return Str::of($this->name)
            ->explode(' ')
            ->take(2)
            ->map(fn ($word) => Str::substr($word, 0, 1))
            ->implode('');
    }

    protected static function booted(): void
    {
        static::creating(function (User $user) {
            $latest = static::max('id') ?? 0;
            $user->user_code = 'USR-' . str_pad($latest + 1, 4, '0', STR_PAD_LEFT);
        });

        static::created(function (User $user) {
            $user->userStatus()->create(['status' => 'active']);
        });
    }

    public function accessBlockReason(): ?string
    {
        if ($this->isDeleted())          return 'deleted';
        if ($this->isSuspended())        return 'suspended';
        if ($this->login_blocked_at)     return 'blocked';

        return null;
    }
}