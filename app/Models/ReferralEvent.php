<?php

namespace App\Models;

use App\Models\Traits\HasUuid;
use Illuminate\Database\Eloquent\Model;

class ReferralEvent extends Model
{
    use HasUuid;

    const UPDATED_AT = null;

    protected $table = 'referral_events';

    protected $fillable = [
        'referral_code_id',
        'event_type',
        'device',
        'meta_json',
    ];

    protected $casts = [
        'meta_json' => 'array',
    ];

    /** Device enum: where the event originated (request param from frontend). */
    public const DEVICE_UNKNOWN = 'unknown';
    public const DEVICE_WEB = 'web';
    public const DEVICE_ANDROID = 'android';
    public const DEVICE_IOS = 'ios';

    public const DEVICES = [
        self::DEVICE_UNKNOWN,
        self::DEVICE_WEB,
        self::DEVICE_ANDROID,
        self::DEVICE_IOS,
    ];

    /**
     * Resolve device from request (query or body). Returns one of DEVICE_* constants.
     */
    public static function resolveDeviceFromRequest(\Illuminate\Http\Request $request): string
    {
        $raw = $request->input('device');
        if ($raw === null || $raw === '') {
            return self::DEVICE_UNKNOWN;
        }
        $normalized = strtolower(trim((string) $raw));
        $map = [
            'web'     => self::DEVICE_WEB,
            'android' => self::DEVICE_ANDROID,
            'ios'     => self::DEVICE_IOS,
        ];
        return $map[$normalized] ?? self::DEVICE_UNKNOWN;
    }

    /**
     * Event type constants for convenience.
     */
    public const TYPE_CLICKED = 'clicked';
    public const TYPE_SIGNUP_COMPLETED = 'signup_completed';
    public const TYPE_ACTIVATED = 'activated';
    public const TYPE_PURCHASED = 'purchased';
    public const TYPE_REWARDED = 'rewarded';

    /**
     * The referral code this event belongs to.
     */
    public function referralCode()
    {
        return $this->belongsTo(ReferralCode::class, 'referral_code_id');
    }
}
