<?php namespace App\Models;

use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Database\Eloquent\SoftDeletes;
use App\Traits\HasSmartDecryption;
use Illuminate\Support\Str;
use Laravel\Sanctum\HasApiTokens;

class Member extends Authenticatable
{
    use HasApiTokens, SoftDeletes, HasSmartDecryption, Notifiable;

    protected static function boot()
    {
        parent::boot();
        static::creating(function ($model) {
            if (empty($model->guid)) {
                $model->guid = (string) Str::uuid();
            }
        });
    }
    
    protected $table = 'members';

    protected $fillable = [
        'guid', 'title', 'full_name', 'email', 'password', 'mobile_number', 'photo', 'family_photo', 
        'dob', 'marital_status', 'spouse_name', 'spouse_mobile', 'spouse_dob', 
        'emergency_name', 'emergency_mobile', 'post_code', 'house_details', 
        'residing_area', 'membership_type', 'status', 'expiry_date', 
        'membership_id_assigned', 'prev_membership_no', 'payment_amount', 
        'transaction_ref', 'payment_proof', 'payment_date', 'bank_account_holder', 
        'consent_given', 'children_below_18', 'children_above_18',
        'privacy_anonymized_at', 'privacy_hold', 'privacy_notes',
        'two_factor_secret', 'two_factor_enabled', 'two_factor_recovery_codes', 'two_factor_confirmed_at'
    ];

    protected $hidden = [
        'password', 'remember_token', 'two_factor_secret', 'two_factor_recovery_codes'
    ];

    protected $casts = [
        'consent_given'           => 'boolean',
        'privacy_hold'            => 'boolean',
        'privacy_anonymized_at'   => 'datetime',
        'password'                => 'hashed',
        'two_factor_enabled'      => 'boolean',
        'two_factor_confirmed_at' => 'datetime',
    ];

    public array $encryptable = [
        'title', 'full_name', 'email', 'mobile_number', 'dob', 'marital_status',
        'spouse_name', 'spouse_mobile', 'spouse_dob', 'emergency_name',
        'emergency_mobile', 'post_code', 'house_details', 'residing_area',
        'photo', 'family_photo', 'bank_account_holder', 'transaction_ref',
        'payment_proof', 'privacy_notes', 'two_factor_secret'
    ];

    protected $appends = ['photo_url', 'family_photo_url'];

    public function privacyRequests()
    {
        return $this->hasMany(PrivacyRequest::class, 'member_id')->orderBy('received_at', 'desc');
    }

    public function consents()
    {
        return $this->hasMany(MemberConsent::class, 'member_id');
    }

    public function children()
    {
        return $this->hasMany(MemberChild::class, 'member_id');
    }

    public function renewalRequests()
    {
        return $this->hasMany(RenewalRequest::class, 'member_id');
    }

    public function payments()
    {
        return $this->hasMany(PaymentHistory::class, 'member_id');
    }

    public function getPhotoUrlAttribute()
    {
        // $this->photo is already intercepted and decrypted by the trait!
        $photo = $this->photo;
        if (!$photo) return 'https://placehold.co/400x400?text=No+Photo';
        if (str_starts_with($photo, 'http')) return $photo;
        
        $path = $photo;
        if (!str_contains($path, '/')) $path = 'photos/' . $path;
        return url('img?p=' . ltrim($path, '/'));
    }

    public function getFamilyPhotoUrlAttribute()
    {
        $photo = $this->family_photo;
        if (!$photo) return null;
        if (str_starts_with($photo, 'http')) return $photo;
        
        $path = $photo;
        if (!str_contains($path, '/')) $path = 'photos/' . $path;
        return url('img?p=' . ltrim($path, '/'));
    }

    public function isActive(): bool
    {
        $status = strtolower($this->status ?? '');
        if (!in_array($status, ['active', 'approved'])) {
            return false;
        }
        if (!empty($this->expiry_date)) {
            try {
                return \Carbon\Carbon::parse($this->expiry_date)->endOfDay()->isFuture();
            } catch (\Throwable $e) {
                return false;
            }
        }
        return true;
    }

    public function getMembershipStatusLabel(): string
    {
        if (!empty($this->expiry_date) && \Carbon\Carbon::parse($this->expiry_date)->endOfDay()->isPast()) {
            return 'EXPIRED';
        }
        $status = strtolower($this->status ?? '');
        if ($status === 'active' || $status === 'approved') {
            return 'ACTIVE';
        }
        return strtoupper($status ?: 'INACTIVE');
    }
}
