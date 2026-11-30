<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Structured recipient captured at document preparation time.
 *
 * recipient_type: 'to' (ለ — primary) | 'cc' (ግልባጭ — informational copy)
 *
 * @property int         $id
 * @property int         $document_id
 * @property string      $recipient_type   'to' | 'cc'
 * @property int|null    $unit_id
 * @property int|null    $user_id
 * @property string|null $display_name
 * @property int         $sort_order
 * @property int         $added_by
 * @property \Carbon\Carbon $added_at
 */
class DocumentRecipient extends Model
{
    use HasFactory;

    protected $table = 'document_recipients';
    public $timestamps = false;

    protected $fillable = [
        'document_id',
        'recipient_type',
        'unit_id',
        'user_id',
        'display_name',
        'sort_order',
        'added_by',
        'added_at',
    ];

    protected function casts(): array
    {
        return [
            'added_at'   => 'datetime',
            'sort_order' => 'integer',
        ];
    }

    // -------------------------------------------------------------------------
    // Relations
    // -------------------------------------------------------------------------

    /** @return BelongsTo<Document, $this> */
    public function document(): BelongsTo
    {
        return $this->belongsTo(Document::class, 'document_id');
    }

    /** @return BelongsTo<OrganizationUnit, $this> */
    public function unit(): BelongsTo
    {
        return $this->belongsTo(OrganizationUnit::class, 'unit_id');
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    /** @return BelongsTo<User, $this> */
    public function addedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'added_by');
    }

    // -------------------------------------------------------------------------
    // Helpers
    // -------------------------------------------------------------------------

    /**
     * Resolve or create the CommunicationParty row for this recipient.
     */
    public function resolveOrCreateParty(): CommunicationParty
    {
        if ($this->unit_id) {
            return CommunicationParty::firstOrCreate(['unit_id' => $this->unit_id]);
        }

        return CommunicationParty::firstOrCreate(['user_id' => $this->user_id]);
    }

    /**
     * Human-readable label for display.
     */
    public function getLabel(): string
    {
        if ($this->display_name) {
            return $this->display_name;
        }

        if ($this->unit_id && $this->relationLoaded('unit') && $this->unit) {
            return $this->unit->name;
        }

        if ($this->user_id && $this->relationLoaded('user') && $this->user) {
            return $this->user->name;
        }

        return "Recipient #{$this->id}";
    }
}
