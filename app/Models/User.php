<?php

namespace App\Models;

use App\Mail\ConfirmEmail;
use Database\Factories\UserFactory;
use Illuminate\Auth\MustVerifyEmail as MustVerifyEmailTrait;
use Illuminate\Auth\Passwords\CanResetPassword;
use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Facades\Mail;

#[Fillable(['name', 'email', 'password', 'role', 'disabled_at'])]
#[Hidden(['password', 'remember_token'])]
class User extends Authenticatable implements MustVerifyEmail
{
    /** @use HasFactory<UserFactory> */
    use CanResetPassword, HasFactory, MustVerifyEmailTrait, Notifiable;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'disabled_at' => 'datetime',
            'password' => 'hashed',
        ];
    }

    public function isDisabled(): bool
    {
        return $this->disabled_at !== null;
    }

    public function sendEmailVerificationNotification(): void
    {
        Mail::to($this)->send(new ConfirmEmail($this));
    }

    public function categories(): HasMany
    {
        return $this->hasMany(Category::class);
    }

    public function groups(): HasMany
    {
        return $this->hasMany(Group::class);
    }

    public function domains(): HasMany
    {
        return $this->hasMany(Domain::class);
    }

    public function imports(): HasMany
    {
        return $this->hasMany(Import::class);
    }

    public function batches(): HasMany
    {
        return $this->hasMany(Batch::class);
    }

    public function links(): HasMany
    {
        return $this->hasMany(Link::class);
    }

    public function batchDomains(): HasMany
    {
        return $this->hasMany(BatchDomain::class);
    }

    public function campaignCategories(): HasMany
    {
        return $this->hasMany(CampaignCategory::class);
    }

    public function campaignGroups(): HasMany
    {
        return $this->hasMany(CampaignGroup::class);
    }

    public function campaignDomains(): HasMany
    {
        return $this->hasMany(CampaignDomain::class);
    }

    public function campaignImports(): HasMany
    {
        return $this->hasMany(CampaignImport::class);
    }

    public function campaigns(): HasMany
    {
        return $this->hasMany(Campaign::class);
    }

    public function wpCategories(): HasMany
    {
        return $this->hasMany(WpCategory::class);
    }

    public function wpGroups(): HasMany
    {
        return $this->hasMany(WpGroup::class);
    }

    public function wpDomains(): HasMany
    {
        return $this->hasMany(WpDomain::class);
    }

    public function wpImports(): HasMany
    {
        return $this->hasMany(WpImport::class);
    }

    public function wpBatches(): HasMany
    {
        return $this->hasMany(WpBatch::class);
    }

    public function wpLinks(): HasMany
    {
        return $this->hasMany(WpLink::class);
    }

    public function wpBatchDomains(): HasMany
    {
        return $this->hasMany(WpBatchDomain::class);
    }

    public function webhook(): HasOne
    {
        return $this->hasOne(UserWebhook::class);
    }

    public function webhookEvents(): HasMany
    {
        return $this->hasMany(WebhookEvent::class);
    }
}
