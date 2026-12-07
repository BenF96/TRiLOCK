<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class Fingerprint extends Model
{
    use HasFactory;

    /**
     * Fingers enrolled per user. Each is its own template in its own sensor slot (the
     * sensor has 127), and a scan of either one satisfies the fingerprint factor.
     */
    public const PER_USER = 2;

    protected $fillable = [
        'user_id',
        'fingerprint_id',
        'status',
        'registered_at',
    ];

    protected $casts = [
        'registered_at' => 'datetime',
    ];

    public function user()
    {
        return $this->belongsTo(User::class);
    }
}
