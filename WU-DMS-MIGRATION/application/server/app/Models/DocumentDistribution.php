<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Post-issuance delivery record per intended recipient.
 *
 * Created inside a DB transaction after DocumentReleaseEvent(action='release').
 * One row per (document_version_id, party_id, distribution_type).
 *
 * @property int         $id
 * @property int         $document_version_id
 * @property int         $party_id
 * @property string      $distribution_type   'to' | 'cc'
 * @property string      $status              pending|delivered|read|acknowledged|failed
 * @property int         $issued_by
 * @property \Carbon\Carbon $issued_at
 * @property \Carbon\Carbon|null $delivered_at
 * @property \Carbon\Carbon|null $read_at
 * @property \Carbon\Carbon|null $acknowledged_at
 * @property int|null    $acknowledged_by
 * @property int         $attempt_count
 * @property string|null $last_error
 * @property string      $idempotency_key
 */
class DocumentDistribution extends Model
{
    use HasFactory;

    protected $table = 'document_distributions';
    public $timestamps = false;

    protected $fillable = [
        'document_version_id',
        'party_id',
        'distribution_type',
        'status',
        'issued_by',
        'issued_at',
        'delivered_at',
        'read_at',
        'acknowledged_at',
        'acknowledged_by',
        'attempt_count',
        'last_error',
        'idempotency_key',
    ];

    protected function casts(): array
    {
        return [
            'issued_at'       => 'datetime',
            'delivered_at'    => 'datetime',
            'read_at'         => 'datetime',
            'acknowledged_at' => 'datetime',
            'attempt_count'   => 'integer',
        ];
    }

    // -------------------------------------------------------------------------
    // Relations
    // -------------------------------------------------------------------------

    /** @return BelongsTo<DocumentVersion, $this> */
    public function documentVersion(): BelongsTo
    {
        return $this->belongsTo(DocumentVersion::class, 'document_version_id');
    }

    /** @return BelongsTo<CommunicationParty, $this> */
    public function party(): BelongsTo
    {
        return $this->belongsTo(CommunicationParty::class, 'party_id');
    }

    /** @return BelongsTo<User, $this> */
    public function issuedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'issued_by');
    }

    /** @return BelongsTo<User, $this> */
    public function acknowledgedByUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'acknowledged_by');
    }

    // -------------------------------------------------------------------------
    // Helpers
    // -------------------------------------------------------------------------

    public function isPending(): bool
    {
        return $this->status === 'pending';
    }

    public function isDelivered(): bool
    {
        return in_array($this->status, ['delivered', 'read', 'acknowledged'], true);
    }

    public function markDelivered(\Carbon\Carbon $at): void
    {
        $this->update([
            'status'       => 'delivered',
            'delivered_at' => $at->format('Y-m-d H:i:s.u'),
        ]);
    }

    public function markRead(\Carbon\Carbon $at): void
    {
        if ($this->status !== 'acknowledged') {
            $this->update([
                'status'  => 'read',
                'read_at' => $at->format('Y-m-d H:i:s.u'),
            ]);
        }
    }

    public function markAcknowledged(int $byUserId, \Carbon\Carbon $at): void
    {
        $this->update([
            'status'          => 'acknowledged',
            'acknowledged_at' => $at->format('Y-m-d H:i:s.u'),
            'acknowledged_by' => $byUserId,
        ]);
    }

    public function markFailed(string $error): void
    {
        $this->update([
            'status'        => 'failed',
            'attempt_count' => $this->attempt_count + 1,
            'last_error'    => substr($error, 0, 2000),
        ]);
    }

    public function markRetry(): void
    {
        $this->update([
            'status'        => 'pending',
            'attempt_count' => $this->attempt_count + 1,
            'last_error'    => null,
        ]);
    }
}
