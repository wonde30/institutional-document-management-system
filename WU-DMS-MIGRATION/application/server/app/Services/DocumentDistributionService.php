<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\AuditEvent;
use App\Models\CommunicationParty;
use App\Models\Correspondence;
use App\Models\CorrespondenceDispatch;
use App\Models\CorrespondenceParticipant;
use App\Models\Document;
use App\Models\DocumentCategory;
use App\Models\DocumentDistribution;
use App\Models\DocumentRecipient;
use App\Models\DocumentReleaseEvent;
use App\Models\DocumentVersion;
use App\Models\NotificationEvent;
use App\Models\OrganizationUnit;
use App\Models\SignatureRequest;
use App\Models\User;
use App\Models\UserNotification;
use App\Models\WorkflowDefinition;
use App\Models\WorkflowInstance;
use App\Models\WorkflowTask;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * DocumentDistributionService
 *
 * Handles the complete lifecycle of institutional document distribution:
 *
 *   1. Saving structured draft recipients (ለ / ግልባጭ) at preparation time.
 *   2. Official issuance — write DocumentReleaseEvent, freeze the version.
 *   3. Post-issuance automatic distribution — create DocumentDistribution
 *      rows, Correspondence + CorrespondenceParticipant rows, in-app
 *      UserNotifications, and audit events.
 *
 * All database writes inside issue() are wrapped in a transaction.
 * The actual notification delivery (email, inbox visibility grants)
 * is performed by DistributeIssuedDocumentJob dispatched AFTER the
 * commit, so a failed notification never rolls back the issuance.
 */
class DocumentDistributionService
{
    // -------------------------------------------------------------------------
    // A. Draft recipient management
    // -------------------------------------------------------------------------

    /**
     * Replace all recipients of a given type on a document.
     *
     * @param array<array{recipient_type:string,unit_id?:int|null,user_id?:int|null,display_name?:string|null}> $recipients
     */
    public function syncRecipients(Document $document, array $recipients, User $actor): void
    {
        $now = now()->format('Y-m-d H:i:s.u');
        $normalized = [];
        $seenKeys = [];

        foreach ($recipients as $index => $r) {
            $type = $r['recipient_type'] ?? null;
            if (! in_array($type, ['to', 'cc'], true)) {
                throw ValidationException::withMessages([
                    "recipients.{$index}.recipient_type" => ["Recipient #{$index}: recipient_type must be 'to' or 'cc'."],
                ]);
            }

            $unitId = isset($r['unit_id']) && $r['unit_id'] !== '' ? (int) $r['unit_id'] : null;
            $userId = isset($r['user_id']) && $r['user_id'] !== '' ? (int) $r['user_id'] : null;
            $displayName = isset($r['display_name']) ? trim((string) $r['display_name']) : null;
            if ($displayName === '') {
                $displayName = null;
            }

            // Exactly one of unit_id / user_id must be set
            if (($unitId ? 1 : 0) + ($userId ? 1 : 0) !== 1) {
                throw ValidationException::withMessages([
                    "recipients.{$index}" => ["Recipient #{$index}: exactly one of unit_id or user_id must be provided."],
                ]);
            }

            if ($unitId) {
                $unit = OrganizationUnit::where('id', $unitId)->where('active', true)->first();
                if (! $unit) {
                    throw ValidationException::withMessages([
                        "recipients.{$index}.unit_id" => ["Recipient #{$index}: organizational unit #{$unitId} is inactive or does not exist."],
                    ]);
                }
                $displayName ??= $unit->name;
                $dedupKey = "{$type}:unit:{$unitId}";
            } else {
                $user = User::where('id', $userId)->where('status', 'active')->first();
                if (! $user) {
                    throw ValidationException::withMessages([
                        "recipients.{$index}.user_id" => ["Recipient #{$index}: staff account #{$userId} is inactive or does not exist."],
                    ]);
                }
                $displayName ??= $user->name;
                $dedupKey = "{$type}:user:{$userId}";
            }

            if (isset($seenKeys[$dedupKey])) {
                throw ValidationException::withMessages([
                    "recipients.{$index}" => ["Recipient #{$index}: duplicate recipient entry."],
                ]);
            }
            $seenKeys[$dedupKey] = true;

            $normalized[] = [
                'recipient_type' => $type,
                'unit_id'        => $unitId,
                'user_id'        => $userId,
                'display_name'   => $displayName,
                'sort_order'     => $index,
            ];
        }

        DB::transaction(function () use ($document, $normalized, $actor, $now) {
            // Delete existing recipients so removed items (including clearing all CCs) are persisted
            DocumentRecipient::where('document_id', $document->id)->delete();

            foreach ($normalized as $r) {
                DocumentRecipient::updateOrCreate(
                    [
                        'document_id'    => $document->id,
                        'recipient_type' => $r['recipient_type'],
                        'unit_id'        => $r['unit_id'],
                        'user_id'        => $r['user_id'],
                    ],
                    [
                        'display_name' => $r['display_name'],
                        'sort_order'   => $r['sort_order'],
                        'added_by'     => $actor->id,
                        'added_at'     => $now,
                    ]
                );
            }

            AuditService::recordDocumentEvent(
                action: 'document.recipients_updated',
                actorId: $actor->id,
                documentId: $document->id,
                details: [
                    'recipient_count' => count($normalized),
                    'types'           => collect($normalized)->pluck('recipient_type')->unique()->values()->all(),
                ]
            );
        });
    }

    /**
     * Return all document recipients, ordered by type (to first) then sort_order.
     *
     * @return \Illuminate\Database\Eloquent\Collection<int, DocumentRecipient>
     */
    public function getRecipients(Document $document)
    {
        return DocumentRecipient::with(['unit', 'user'])
            ->where('document_id', $document->id)
            ->orderByRaw("FIELD(recipient_type, 'to', 'cc')")
            ->orderBy('sort_order')
            ->get();
    }

    // -------------------------------------------------------------------------
    // B. Official issuance
    // -------------------------------------------------------------------------

    /**
     * Officially issue a document version.
     *
     * 1. Verifies the actor has authority.
     * 2. Verifies no prior release event exists for this version (idempotent).
     * 3. Writes DocumentReleaseEvent(action='release').
     * 4. Creates or updates the Correspondence header and CorrespondenceParticipant rows.
     * 5. Creates DocumentDistribution rows (pending) for all recipients.
     * 6. Writes audit event.
     * 7. After the transaction commits, dispatches DistributeIssuedDocumentJob
     *    for each recipient (notification + inbox delivery).
     *
     * @throws \Symfony\Component\HttpKernel\Exception\HttpException
     */
    /**
     * Evaluate whether a document version satisfies all institutional issuance gates.
     *
     * @return array{
     *     can_issue: bool,
     *     already_issued: bool,
     *     reasons: list<string>,
     *     has_open_workflow_tasks: bool,
     *     workflow_status: string|null,
     *     requires_signature: bool,
     *     signature_satisfied: bool
     * }
     */
    public function evaluateIssuanceReadiness(DocumentVersion $version): array
    {
        $document = $version->document;
        $reasons = [];
        $hasOpenTasks = false;
        $workflowStatus = null;
        $requiresSignature = false;
        $signatureSatisfied = true;

        $alreadyIssued = DocumentReleaseEvent::where('document_version_id', $version->id)
            ->where('action', 'release')
            ->exists();

        if (! $document) {
            $reasons[] = 'Cannot issue: document version is orphaned.';
            return [
                'can_issue' => false,
                'already_issued' => $alreadyIssued,
                'reasons' => $reasons,
                'has_open_workflow_tasks' => false,
                'workflow_status' => null,
                'requires_signature' => false,
                'signature_satisfied' => false,
            ];
        }

        if (in_array($document->lifecycle, ['retired', 'tombstoned'], true)) {
            $reasons[] = 'Cannot issue a retired document.';
        }

        $hasNewerVersion = DocumentVersion::where('document_id', $document->id)
            ->where('version_number', '>', $version->version_number)
            ->exists();

        if ($hasNewerVersion) {
            $reasons[] = 'Cannot issue a superseded document version. Please issue the latest version.';
        }

        // Category policy check
        $category = $document->category_id ? DocumentCategory::find($document->category_id) : null;
        if (! $category || ! $category->active) {
            $reasons[] = 'Cannot issue document: document category policy is missing or inactive.';
        }

        $requiredWorkflowDef = $category
            ? WorkflowDefinition::where('document_category_id', $category->id)->where('active', true)->first()
            : null;

        // Workflow completion & terminal approval gate
        $instances = WorkflowInstance::with([
            'workflowVersion.definition',
            'tasks',
            'events.transition.toState',
        ])->where('document_version_id', $version->id)->get();

        if ($requiredWorkflowDef) {
            $hasRequiredInstance = $instances->contains(
                fn ($inst) => (int) ($inst->workflowVersion?->definition_id) === (int) $requiredWorkflowDef->id
            );

            if (! $hasRequiredInstance) {
                $workflowStatus = 'missing';
                $reasons[] = 'Cannot issue document: required approval workflow has not been initiated.';
            }
        }

        foreach ($instances as $instance) {
            if ($instance->tasks->contains(fn ($t) => $t->closed_at === null)) {
                $hasOpenTasks = true;
                $workflowStatus = 'in_progress';
                $reasons[] = 'Cannot issue document: the approval workflow is still incomplete (open tasks remain).';
                continue;
            }

            $latestTransitionEvent = $instance->events
                ->whereNotNull('transition_id')
                ->sortByDesc('id')
                ->sortByDesc('sequence_number')
                ->first();

            $transition = $latestTransitionEvent?->transition;
            $toState = $transition?->toState;
            $actionCode = strtolower((string) ($transition?->action_code ?? ''));
            $stateCode = strtolower((string) ($toState?->code ?? ''));

            if (! $latestTransitionEvent || ! $toState || ! $toState->is_terminal) {
                $workflowStatus = 'incomplete';
                $reasons[] = 'Cannot issue document: the approval workflow has not reached an approved terminal state.';
                continue;
            }

            if (in_array($actionCode, ['reject', 'return', 'cancel'], true)
                || str_contains($stateCode, 'reject')
                || str_contains($stateCode, 'cancel')
                || str_contains($stateCode, 'return')
                || str_contains($stateCode, 'retire')) {
                $workflowStatus = 'rejected';
                $reasons[] = 'Cannot issue document: the approval workflow was rejected, returned, or cancelled.';
                continue;
            }

            $taskIds = $instance->tasks->pluck('id')->all();
            $hasApprovalDecision = ! empty($taskIds) && DB::table('workflow_task_decisions')
                ->whereIn('task_id', $taskIds)
                ->whereIn(DB::raw('LOWER(decision)'), ['approve', 'approved', 'complete'])
                ->exists();

            if (! $hasApprovalDecision) {
                $workflowStatus = 'unapproved';
                $reasons[] = 'Cannot issue document: no approval decision recorded for the completed workflow.';
                continue;
            }

            $workflowStatus ??= 'approved';
        }

        // Signature policy gate
        $sigRequests = SignatureRequest::with([
            'digitalSignature.verifications',
            'digitalSignature.signingIdentity',
        ])->where('document_version_id', $version->id)->get();

        $workflowRequiresSignature = false;
        foreach ($instances as $instance) {
            $executedTransitionRequiresSig = $instance->events
                ->whereNotNull('transition_id')
                ->contains(fn ($ev) => (bool) ($ev->transition?->requires_signature));

            if ($executedTransitionRequiresSig) {
                $workflowRequiresSignature = true;
                break;
            }
        }

        if ($sigRequests->isNotEmpty() || $workflowRequiresSignature) {
            $requiresSignature = true;

            if ($sigRequests->isEmpty()) {
                $signatureSatisfied = false;
                $reasons[] = 'Cannot issue document: a verified digital signature is required before issuance.';
            } else {
                foreach ($sigRequests as $sigReq) {
                    $sig = $sigReq->digitalSignature;
                    if (! $sig) {
                        $signatureSatisfied = false;
                        $reasons[] = 'Cannot issue document: required digital signatures are still pending.';
                        break;
                    }

                    if (! in_array($sig->verification_status, ['valid', 'verified'], true)) {
                        $signatureSatisfied = false;
                        $reasons[] = 'Cannot issue document: digital signature verification has not passed.';
                        break;
                    }

                    $latestVerification = $sig->verifications->sortByDesc('id')->first();
                    if (! $latestVerification
                        || $latestVerification->outcome !== 'valid'
                        || ! in_array($latestVerification->certificate_status, ['valid', 'trusted_valid'], true)) {
                        $signatureSatisfied = false;
                        $reasons[] = 'Cannot issue document: digital signature verification evidence is missing, invalid, or untrusted.';
                        break;
                    }

                    $identity = $sig->signingIdentity;
                    if (! $identity) {
                        $signatureSatisfied = false;
                        $reasons[] = 'Cannot issue document: signing identity is missing.';
                        break;
                    }

                    $signedAt = $sig->signed_at ?? now();
                    if (($identity->revoked_at !== null && $identity->revoked_at <= $signedAt)
                        || ($identity->valid_from !== null && $identity->valid_from > $signedAt)
                        || ($identity->valid_until !== null && $identity->valid_until < $signedAt)) {
                        $signatureSatisfied = false;
                        $reasons[] = 'Cannot issue document: signing identity is not valid at signing time or is revoked.';
                        break;
                    }
                }
            }
        }

        $reasons = array_values(array_unique($reasons));

        return [
            'can_issue' => ! $alreadyIssued && empty($reasons),
            'already_issued' => $alreadyIssued,
            'reasons' => $reasons,
            'has_open_workflow_tasks' => $hasOpenTasks,
            'workflow_status' => $workflowStatus,
            'requires_signature' => $requiresSignature,
            'signature_satisfied' => $signatureSatisfied,
        ];
    }

    public function issueDocument(DocumentVersion $version, User $actor, ?string $reason = null): void
    {
        $document = $version->document;

        if (! $document) {
            abort(422, 'Cannot issue: document version is orphaned.');
        }

        // Check actor has permission on the owner unit
        if (! $actor->hasPermission('system.configure')
            && ! $actor->hasPermission('documents.issue', (int) $document->owner_unit_id)
            && ! $actor->hasPermission('correspondence.dispatch', (int) $document->owner_unit_id)) {
            abort(403, 'Forbidden: You do not have permission to officially issue documents from this unit.');
        }

        $now = now()->format('Y-m-d H:i:s.u');

        DB::transaction(function () use ($version, $document, $actor, $reason, $now) {
            // Lock document row to serialize concurrent issuance attempts
            $lockedDocument = Document::where('id', $document->id)->lockForUpdate()->firstOrFail();

            // ----------------------------------------------------------------
            // Idempotency guard: do not issue twice
            // ----------------------------------------------------------------
            $alreadyReleased = DocumentReleaseEvent::where('document_version_id', $version->id)
                ->where('action', 'release')
                ->lockForUpdate()
                ->exists();

            if ($alreadyReleased) {
                // Not an error — the job may retry; return silently.
                Log::info("DocumentDistributionService: version {$version->id} already released — skipping duplicate issue.");
                return;
            }

            // Re-evaluate all institutional issuance gates inside the lock
            $readiness = $this->evaluateIssuanceReadiness($version->fresh(['document']));
            if (! empty($readiness['reasons'])) {
                abort(422, $readiness['reasons'][0]);
            }

            // ----------------------------------------------------------------
            // 3. Load and validate all recipients before writing release event
            // ----------------------------------------------------------------
            $recipients = DocumentRecipient::where('document_id', $lockedDocument->id)
                ->orderByRaw("FIELD(recipient_type,'to','cc')")
                ->orderBy('sort_order')
                ->get();

            if ($recipients->isEmpty()) {
                Log::info("DocumentDistributionService: no recipients defined for document {$lockedDocument->id} — distribution skipped.");
            }

            foreach ($recipients as $recipient) {
                if (! in_array($recipient->recipient_type, ['to', 'cc'], true)) {
                    abort(422, "Cannot issue document: invalid recipient type for recipient #{$recipient->id}.");
                }
                if ($recipient->unit_id) {
                    $unitActive = OrganizationUnit::where('id', $recipient->unit_id)->where('active', true)->exists();
                    if (! $unitActive) {
                        abort(422, "Cannot issue document: recipient unit #{$recipient->unit_id} is inactive or missing.");
                    }
                } elseif ($recipient->user_id) {
                    $userActive = User::where('id', $recipient->user_id)->where('status', 'active')->exists();
                    if (! $userActive) {
                        abort(422, "Cannot issue document: recipient user #{$recipient->user_id} is inactive or missing.");
                    }
                } else {
                    abort(422, "Cannot issue document: recipient #{$recipient->id} has no target unit or user.");
                }
            }

            // ----------------------------------------------------------------
            // 1. Write DocumentReleaseEvent
            // ----------------------------------------------------------------
            $releaseEvent = DocumentReleaseEvent::create([
                'document_version_id' => $version->id,
                'action'              => 'release',
                'actor_id'            => $actor->id,
                'reason'              => $reason,
                'occurred_at'         => $now,
            ]);

            // ----------------------------------------------------------------
            // 2. Update document lifecycle to active (issued)
            // ----------------------------------------------------------------
            $lockedDocument->update([
                'lifecycle'     => 'active',
                'registered_at' => $lockedDocument->registered_at ?? $now,
                'lock_version'  => $lockedDocument->lock_version + 1,
            ]);

            // ----------------------------------------------------------------
            // 4. Create or find the Correspondence header
            //    (one correspondence per document; first_receiving_unit_id = first 'to' unit)
            // ----------------------------------------------------------------
            $firstToUnit = $recipients->where('recipient_type', 'to')->first();
            $defaultTypeId = DB::table('correspondence_types')->value('id') ?? 1;
            $defaultPriorityId = DB::table('priorities')->value('id') ?? 1;

            $correspondence = Correspondence::where('document_id', $lockedDocument->id)->first();
            if (! $correspondence) {
                $correspondence = Correspondence::create([
                    'document_id'             => $lockedDocument->id,
                    'type_id'                 => $defaultTypeId,
                    'priority_id'             => $defaultPriorityId,
                    'purpose_code'            => 'official_letter',
                    'correspondence_date'     => $lockedDocument->document_date ?? now()->toDateString(),
                    'first_receiving_unit_id' => $firstToUnit?->unit_id,
                    'received_at'             => $firstToUnit ? $now : null,
                    'registered_by'           => $actor->id,
                    'registered_at'           => $now,
                ]);
            }

            // ----------------------------------------------------------------
            // 5. Create distribution records + correspondence participants atomically
            // ----------------------------------------------------------------
            $distributions = [];

            foreach ($recipients as $recipient) {
                $party = $recipient->resolveOrCreateParty();

                // Upsert CorrespondenceParticipant
                $participationType = $recipient->recipient_type; // 'to' | 'cc'
                CorrespondenceParticipant::firstOrCreate([
                    'correspondence_id'  => $correspondence->id,
                    'party_id'           => $party->id,
                    'participation_type' => $participationType,
                ]);

                // Create DocumentDistribution (idempotent via unique index)
                $idempKey = 'dist_' . $version->id . '_' . $party->id . '_' . $recipient->recipient_type;

                $dist = DocumentDistribution::firstOrCreate(
                    [
                        'document_version_id' => $version->id,
                        'party_id'            => $party->id,
                        'distribution_type'   => $recipient->recipient_type,
                    ],
                    [
                        'status'           => 'pending',
                        'issued_by'        => $actor->id,
                        'issued_at'        => $now,
                        'attempt_count'    => 0,
                        'idempotency_key'  => hash('sha256', $idempKey),
                    ]
                );

                $distributions[] = $dist;
            }

            if (count($distributions) !== $recipients->count()) {
                throw new \RuntimeException('Failed to persist all intended distribution records.');
            }

            // ----------------------------------------------------------------
            // 6. Audit the issuance
            // ----------------------------------------------------------------
            AuditService::recordDocumentEvent(
                action: 'document.issued',
                actorId: $actor->id,
                documentId: $lockedDocument->id,
                details: [
                    'document_version_id' => $version->id,
                    'release_event_id'    => $releaseEvent->id,
                    'correspondence_id'   => $correspondence->id,
                    'recipient_count'     => $recipients->count(),
                    'distributions_created' => count($distributions),
                    'reason'              => $reason,
                ]
            );

            // ----------------------------------------------------------------
            // 7. Dispatch delivery job after commit
            //    Uses DB::afterCommit to avoid job processing before the
            //    transaction is fully persisted.
            // ----------------------------------------------------------------
            DB::afterCommit(function () use ($distributions, $version, $actor) {
                foreach ($distributions as $dist) {
                    \App\Jobs\DistributeIssuedDocumentJob::dispatch($dist->id, $version->id, $actor->id)
                        ->onQueue('notifications');
                }
            });
        });
    }

    // -------------------------------------------------------------------------
    // C. Delivery tracking
    // -------------------------------------------------------------------------

    /**
     * Mark a distribution record as delivered and update in-app notification.
     */
    public function markDelivered(DocumentDistribution $dist): void
    {
        if (! $dist->isPending()) {
            return; // already delivered or failed
        }

        $at = now();
        $dist->markDelivered($at);

        AuditService::log(
            action: 'document.distributed',
            targetType: 'document_distribution',
            targetId: (string) $dist->id,
            details: [
                'document_version_id' => $dist->document_version_id,
                'party_id'            => $dist->party_id,
                'distribution_type'   => $dist->distribution_type,
            ]
        );
    }

    /**
     * Record that a user accessed a distributed document (marks as 'read').
     */
    public function recordRead(DocumentDistribution $dist, User $reader): void
    {
        if ($reader->status !== 'active') {
            return;
        }

        // Resolve which party the reader belongs to
        $party = $dist->party()->with(['unit', 'user'])->first();
        if (! $party) {
            return;
        }

        $authorized = false;
        if ($party->user_id && $party->user_id === $reader->id) {
            $authorized = true;
        } elseif ($party->unit_id) {
            // Check reader is an active member of the recipient unit
            $authorized = in_array((int) $party->unit_id, $reader->getActiveMembershipUnitIds(), true);
        }

        if (! $authorized) {
            return;
        }

        $dist->markRead(now());
    }

    /**
     * Record read access across all delivered distributions for a document when
     * an authorized recipient user opens or downloads the document.
     */
    public function recordReadForDocument(Document $document, ?User $reader): void
    {
        if (! $reader || $reader->status !== 'active') {
            return;
        }

        $unitIds = $reader->getActiveMembershipUnitIds();

        $distributions = DocumentDistribution::query()
            ->whereHas('documentVersion', fn ($q) => $q->where('document_id', $document->id))
            ->where('status', 'delivered')
            ->whereHas('party', function ($pq) use ($reader, $unitIds) {
                $pq->where('user_id', $reader->id);
                if (! empty($unitIds)) {
                    $pq->orWhereIn('unit_id', $unitIds);
                }
            })
            ->get();

        $now = now();
        foreach ($distributions as $dist) {
            $dist->markRead($now);
        }
    }

    /**
     * Query inbox items (delivered/read/acknowledged distributions) for a user.
     *
     * @param string      $scope            'all' | 'unit' | 'personal'
     * @param int|null    $unitId           optional specific unit filter
     * @param string|null $distributionType optional 'to' | 'cc'
     */
    public function getInboxForUser(
        User $user,
        string $scope = 'all',
        ?int $unitId = null,
        ?string $distributionType = null,
        int $perPage = 25
    ) {
        $activeMembershipUnitIds = $user->getActiveMembershipUnitIds();
        $permittedUnitIds = $user->getPermittedUnitIds('documents.view');
        $userUnitIds = $permittedUnitIds === null
            ? $activeMembershipUnitIds
            : array_values(array_intersect($activeMembershipUnitIds, $permittedUnitIds));

        $query = DocumentDistribution::query()
            ->with([
                'documentVersion.document.ownerUnit',
                'documentVersion.document.category',
                'documentVersion.document.confidentiality',
                'documentVersion.document.creator',
                'party.unit',
                'party.user',
                'issuedBy',
                'acknowledgedByUser',
            ])
            ->whereIn('status', ['delivered', 'read', 'acknowledged'])
            ->whereHas('documentVersion.document', fn ($dq) => $dq->accessibleBy($user, 'documents.view'));

        if ($distributionType && in_array($distributionType, ['to', 'cc'], true)) {
            $query->where('distribution_type', $distributionType);
        }

        $query->whereHas('party', function ($pq) use ($user, $scope, $unitId, $userUnitIds) {
            if ($scope === 'personal') {
                $pq->where('user_id', $user->id);
            } elseif ($scope === 'unit') {
                if ($unitId) {
                    $allowed = in_array($unitId, $userUnitIds, true) ? [$unitId] : [0];
                    $pq->whereIn('unit_id', $allowed);
                } else {
                    $pq->whereIn('unit_id', ! empty($userUnitIds) ? $userUnitIds : [0]);
                }
            } else {
                $pq->where('user_id', $user->id);
                if (! empty($userUnitIds)) {
                    $pq->orWhereIn('unit_id', $userUnitIds);
                }
            }
        });

        return $query->orderByDesc('issued_at')->paginate($perPage);
    }

    /**
     * Acknowledge receipt of a distributed document.
     */
    public function acknowledge(DocumentDistribution $dist, User $actor): void
    {
        $dist->markAcknowledged($actor->id, now());

        AuditService::log(
            action: 'document.distribution_acknowledged',
            targetType: 'document_distribution',
            targetId: (string) $dist->id,
            actorId: $actor->id,
            details: [
                'document_version_id' => $dist->document_version_id,
                'distribution_type'   => $dist->distribution_type,
            ]
        );
    }

    /**
     * Return all distribution records for a document version, with related data.
     *
     * @return \Illuminate\Database\Eloquent\Collection<int, DocumentDistribution>
     */
    public function getDistributions(DocumentVersion $version)
    {
        return DocumentDistribution::with([
            'party.unit',
            'party.user',
            'issuedBy',
            'acknowledgedByUser',
        ])
            ->where('document_version_id', $version->id)
            ->orderByRaw("FIELD(distribution_type,'to','cc')")
            ->orderBy('issued_at')
            ->get();
    }

    // -------------------------------------------------------------------------
    // D. Notify recipients (called from DistributeIssuedDocumentJob)
    // -------------------------------------------------------------------------

    /**
     * Send in-app notification and grant inbox visibility for one distribution record.
     *
     * This is called inside the queue job, NOT inside the main transaction.
     */
    public function deliverToRecipient(DocumentDistribution $dist): void
    {
        $version  = $dist->documentVersion()->with('document.confidentiality')->first();
        $document = $version?->document;

        if (! $document) {
            Log::error("DocumentDistributionService::deliverToRecipient: document not found for dist #{$dist->id}");
            $dist->markFailed('Document or version not found');
            return;
        }

        $party = $dist->party()->with(['unit', 'user'])->first();
        if (! $party) {
            $dist->markFailed('CommunicationParty not found');
            return;
        }

        $now = now()->format('Y-m-d H:i:s.u');

        try {
            $event = null;
            $notifiedCount = 0;

            $typeCode = $dist->distribution_type === 'cc'
                ? 'document.cc_distributed'
                : 'document.distributed';
            $occurredAt = $dist->issued_at
                ? $dist->issued_at->format('Y-m-d H:i:s.u')
                : $now;
            $eventIdempotencyKey = 'distribution_event_' . $dist->id;

            $ensureEvent = function () use (&$event, $typeCode, $document, $dist, $occurredAt, $eventIdempotencyKey): NotificationEvent {
                if (! $event) {
                    $event = NotificationEvent::createOrFirst(
                        ['idempotency_key' => $eventIdempotencyKey],
                        [
                            'type_code'   => $typeCode,
                            'document_id' => $document->id,
                            'actor_id'    => $dist->issued_by,
                            'occurred_at' => $occurredAt,
                        ]
                    );
                }

                return $event;
            };

            $confCode = $document->confidentiality?->code;
            if (! $confCode && $document->confidentiality_id) {
                $confCode = DB::table('confidentiality_levels')->where('id', $document->confidentiality_id)->value('code');
            }
            $isHighConfidentiality = in_array($confCode, ['confidential', 'restricted', 'secret', 'top_secret'], true);
            $ownerUnitId = (int) $document->owner_unit_id;

            if ($party->user_id) {
                // Personal recipient — must be active (and cleared if high confidentiality)
                $u = User::where('id', $party->user_id)->where('status', 'active')->first();
                if ($u && (! $isHighConfidentiality || $document->hasConfidentialClearance($u, $ownerUnitId) || $document->allowsUser($u, 'documents.view'))) {
                    $ev = $ensureEvent();
                    UserNotification::firstOrCreate(
                        [
                            'event_id' => $ev->id,
                            'user_id'  => $u->id,
                        ],
                        [
                            'created_at' => $now,
                        ]
                    );
                    $notifiedCount++;
                }
            } elseif ($party->unit_id) {
                // Unit recipient — notify all active unit members with active membership,
                // documents.view in that unit, and confidentiality clearance.
                $nowDt = now();
                $unitId = (int) $party->unit_id;

                User::where('status', 'active')
                    ->whereHas('memberships', function ($q) use ($unitId, $nowDt) {
                        $q->where('unit_id', $unitId)
                            ->where('starts_at', '<=', $nowDt)
                            ->where(function ($eq) use ($nowDt) {
                                $eq->whereNull('ends_at')->orWhere('ends_at', '>', $nowDt);
                            });
                    })
                    ->orderBy('id')
                    ->chunkById(100, function ($users) use ($unitId, $document, $isHighConfidentiality, $ownerUnitId, $ensureEvent, $now, &$notifiedCount) {
                        foreach ($users as $u) {
                            if (! $u->hasPermission('documents.view', $unitId)) {
                                continue;
                            }
                            if ($isHighConfidentiality && ! $document->hasConfidentialClearance($u, $ownerUnitId)) {
                                continue;
                            }

                            $ev = $ensureEvent();
                            UserNotification::firstOrCreate(
                                [
                                    'event_id' => $ev->id,
                                    'user_id'  => $u->id,
                                ],
                                [
                                    'created_at' => $now,
                                ]
                            );
                            $notifiedCount++;
                        }
                    });
            }

            if ($notifiedCount === 0) {
                Log::info("DocumentDistributionService: no eligible active users to notify for dist #{$dist->id}");
            }

            // Mark the distribution record as delivered
            $this->markDelivered($dist);
        } catch (\Throwable $e) {
            Log::error("DocumentDistributionService::deliverToRecipient failed for dist #{$dist->id}: " . $e->getMessage());
            $dist->markFailed($e->getMessage());
            throw $e; // rethrow so the queue can retry
        }
    }
}
