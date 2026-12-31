<?php

namespace App\Models;

use Database\Factories\CampaignImportFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\Storage;

#[Fillable(['filename', 'stored_path', 'total_rows', 'rows_imported', 'rows_skipped', 'status', 'user_id'])]
class CampaignImport extends Model
{
    public const STATUS_IMPORTING = 'importing';

    public const STATUS_SUCCESS = 'success';

    public const STATUS_FAILED = 'failed';

    /** @use HasFactory<CampaignImportFactory> */
    use HasFactory;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'total_rows' => 'integer',
            'rows_imported' => 'integer',
            'rows_skipped' => 'integer',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function deleteStoredFile(): void
    {
        if ($this->stored_path !== null && Storage::disk('local')->exists($this->stored_path)) {
            Storage::disk('local')->delete($this->stored_path);
        }
    }
}
