<?php

namespace App\Models;

// use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;

class User extends Authenticatable
{
    use HasFactory, Notifiable;

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    /** Account statuses. Only 'active' can sign in or use credentials at the door. */
    public const STATUS_ACTIVE   = 'active';
    public const STATUS_INACTIVE = 'inactive'; // suspended by an admin
    public const STATUS_PENDING  = 'pending';  // faculty self-registration awaiting admin approval
    public const STATUS_REJECTED = 'rejected'; // faculty self-registration an admin turned down

    protected $fillable = [
        'employee_student_id',
        'first_name',
        'middle_name',
        'last_name',
        'photo',
        'name',
        'email',
        'password',
        'role',
        'status',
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
            'approved_at' => 'datetime',
            'rejected_at' => 'datetime',
            'terms_accepted_at' => 'datetime',
            'password' => 'hashed',
        ];
    }

    /** The admin who approved this faculty registration. */
    public function approver()
    {
        return $this->belongsTo(User::class, 'approved_by');
    }

    /** Faculty registrations waiting on the Manage Faculty page. */
    public function scopePendingFaculty($query)
    {
        return $query->where('role', 'faculty')->where('status', self::STATUS_PENDING);
    }

    /** Holds all three factors the door asks for: card, fingerprint and PIN. */
    public function hasFullDoorAccess(): bool
    {
        return $this->activeRfidCard && $this->activePin && $this->activeFingerprints->isNotEmpty();
    }

    /** Status changes for pending / rejected accounts go through Manage Faculty only. */
    public function awaitsApprovalDecision(): bool
    {
        return in_array($this->status, [self::STATUS_PENDING, self::STATUS_REJECTED], true);
    }

    /**
     * Emails are stored lowercase: Postgres compares case-sensitively, so mixed-case
     * copies would miss sign-in and password-reset lookups. See NormalizeEmailInput.
     */
    public function setEmailAttribute(?string $value): void
    {
        $this->attributes['email'] = $value === null ? null : mb_strtolower(trim($value));
    }

    public function getFullNameAttribute(): string
    {
        if ($this->first_name || $this->last_name) {
            // Skip blank parts - no double space when there's no middle name
            return implode(' ', array_filter(array_map('trim', [$this->first_name ?? '', $this->middle_name ?? '', $this->last_name ?? ''])));
        }
        return $this->name ?? 'Unknown User';
    }

    /**
     * Public URL for the user's photo, resolved against whichever disk
     * FILESYSTEM_DISK points to (local for a single instance, S3 when
     * running multiple app instances behind a load balancer).
     */
    public function getPhotoUrlAttribute(): ?string
    {
        if (!$this->photo) {
            return null;
        }

        if (str_starts_with($this->photo, 'http://') || str_starts_with($this->photo, 'https://')) {
            return $this->photo;
        }

        return \Illuminate\Support\Facades\Storage::url($this->photo);
    }

    public function rfidCards()
    {
        return $this->hasMany(RfidCard::class);
    }

    public function activeRfidCard()
    {
        return $this->hasOne(RfidCard::class)->where('status', 'active');
    }

    public function fingerprints()
    {
        return $this->hasMany(Fingerprint::class);
    }

    public function activeFingerprint()
    {
        return $this->hasOne(Fingerprint::class)->where('status', 'active');
    }

    /**
     * Every user enrolls two fingers (Fingerprint::PER_USER), each in its own sensor
     * slot - either one unlocks as that user's fingerprint factor.
     */
    public function activeFingerprints()
    {
        return $this->hasMany(Fingerprint::class)->where('status', 'active')->orderBy('fingerprint_id');
    }

    public function accessPins()
    {
        return $this->hasMany(AccessPin::class);
    }

    public function activePin()
    {
        return $this->hasOne(AccessPin::class)->where('status', 'active');
    }

    public function accessLogs()
    {
        return $this->hasMany(AccessLog::class);
    }
}
