<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Document;
use App\Models\DocumentDistribution;
use App\Models\DocumentRecipient;
use App\Models\DocumentVersion;
use App\Models\OrganizationUnit;
use App\Models\User;
use App\Services\AuditService;
use App\Services\DocumentDistributionService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * DocumentDistributionController
 *
 * Manages the complete lifecycle of document recipients and distribution:
 *
 *  GET  /documents/{id}/recipients            — list structured recipients
 *  POST /documents/{id}/recipients            — save / sync recipients (ለ / ግልባጭ)
 *  DELETE /documents/{id}/recipients/{rid}    — remove one recipient
 *  POST /documents/{id}/versions/{vid}/issue  — officially issue a version
 *  GET  /documents/{id}/distributions         — list delivery status
 *  POST /documents/{id}/distributions/{did}/acknowledge — recipient acknowledgement
 *  POST /documents/{id}/distributions/{did}/retry       — retry failed delivery
 */
class DocumentDistributionController extends Controller
{
    public function __construct(
        protected DocumentDistributionService $service
    ) {}

    // -------------------------------------------------------------------------
    // Recipient Inbox (Unit & Personal)
    // -------------------------------------------------------------------------

    /**
     * List distributed documents in the authenticated user's unit or personal inbox.
     *
     * GET /documents/inbox?scope=all|unit|personal&unit_id=...&type=to|cc
     */
    public function inbox(Request $request): JsonResponse
    {
        $actor = $request->user();
        $scope = in_array($request->query('scope'), ['all', 'unit', 'personal'], true)
            ? (string) $request->query('scope')
            : 'all';
        $unitId = $request->filled('unit_id') ? (int) $request->query('unit_id') : null;
        $type = $request->filled('type') && in_array($request->query('type'), ['to', 'cc'], true)
            ? (string) $request->query('type')
            : null;
        $perPage = min(max((int) $request->query('per_page', 25), 1), 100);

        $paginator = $this->service->getInboxForUser($actor, $scope, $unitId, $type, $perPage);

        $items = collect($paginator->items())->map(function (DocumentDistribution $d) {
            $doc = $d->documentVersion?->document;
            return array_merge($this->formatDistribution($d), [
                'version_number' => $d->documentVersion?->version_number,
                'issued_by' => $d->issuedBy ? [
                    'id'    => $d->issuedBy->id,
                    'name'  => $d->issuedBy->name,
                    'email' => $d->issuedBy->email,
                ] : null,
                'document' => $doc ? [
                    'id'               => $doc->id,
                    'reference_number' => $doc->reference_number,
                    'title'            => $doc->title,
                    'summary'          => $doc->summary,
                    'lifecycle'        => $doc->lifecycle,
                    'document_date'    => $doc->document_date?->toDateString(),
                    'owner_unit'       => $doc->ownerUnit ? [
                        'id'   => $doc->ownerUnit->id,
                        'code' => $doc->ownerUnit->code,
                        'name' => $doc->ownerUnit->name,
                    ] : null,
                    'category'         => $doc->category ? [
                        'id'   => $doc->category->id,
                        'code' => $doc->category->code,
                        'name' => $doc->category->name,
                    ] : null,
                    'confidentiality'  => $doc->confidentiality ? [
                        'id'   => $doc->confidentiality->id,
                        'code' => $doc->confidentiality->code,
                        'name' => $doc->confidentiality->name,
                    ] : null,
                ] : null,
            ]);
        });

        return response()->json([
            'success' => true,
            'data'    => $items,
            'meta'    => [
                'current_page' => $paginator->currentPage(),
                'last_page'    => $paginator->lastPage(),
                'per_page'     => $paginator->perPage(),
                'total'        => $paginator->total(),
            ],
        ]);
    }

    // -------------------------------------------------------------------------
    // Recipients (ለ / ግልባጭ)
    // -------------------------------------------------------------------------

    /**
     * List all structured recipients for a document.
     */
    public function listRecipients(Request $request, int $id): JsonResponse
    {
        $document = Document::findOrFail($id);
        $actor    = $request->user();

        if (! $document->allowsUser($actor, 'documents.view')) {
            return response()->json(['success' => false, 'message' => 'Forbidden.'], 403);
        }

        $recipients = $this->service->getRecipients($document);

        return response()->json([
            'success' => true,
            'data'    => $recipients->map(fn ($r) => $this->formatRecipient($r)),
        ]);
    }

    /**
     * Sync (replace) all recipients of a given type.
     *
     * Body: { recipients: [ { recipient_type, unit_id?, user_id?, display_name? }, ... ] }
     */
    public function syncRecipients(Request $request, int $id): JsonResponse
    {
        $document = Document::findOrFail($id);
        $actor    = $request->user();

        if (! $actor->hasPermission('system.configure')
            && ! $actor->hasPermission('documents.update', (int) $document->owner_unit_id)) {
            return response()->json(['success' => false, 'message' => 'Forbidden: You cannot modify recipients on this document.'], 403);
        }

        if ($document->lifecycle === 'retired') {
            return response()->json(['success' => false, 'message' => 'Cannot modify recipients of a retired document.'], 422);
        }

        // Check the document has not been issued yet — cannot change recipients post-issuance
        $alreadyIssued = \App\Models\DocumentReleaseEvent::whereHas(
            'documentVersion',
            fn ($q) => $q->where('document_id', $document->id)
        )->where('action', 'release')->exists();

        if ($alreadyIssued) {
            return response()->json([
                'success' => false,
                'message' => 'Recipients cannot be modified after the document has been officially issued.',
            ], 422);
        }

        $validated = $request->validate([
            'recipients'                 => 'required|array',
            'recipients.*.recipient_type'=> 'required|in:to,cc',
            'recipients.*.unit_id'       => 'nullable|integer|exists:organization_units,id',
            'recipients.*.user_id'       => 'nullable|integer|exists:users,id',
            'recipients.*.display_name'  => 'nullable|string|max:320',
        ]);

        // Validate each has exactly one of unit_id / user_id, is active, and is not duplicated
        $seenKeys = [];
        foreach ($validated['recipients'] as $i => $r) {
            $hasUnit = ! empty($r['unit_id']);
            $hasUser = ! empty($r['user_id']);
            if (($hasUnit ? 1 : 0) + ($hasUser ? 1 : 0) !== 1) {
                return response()->json([
                    'success' => false,
                    'message' => "Recipient #{$i}: exactly one of unit_id or user_id must be provided.",
                ], 422);
            }

            if ($hasUnit) {
                $unitId = (int) $r['unit_id'];
                if (! OrganizationUnit::where('id', $unitId)->where('active', true)->exists()) {
                    return response()->json([
                        'success' => false,
                        'message' => "Recipient #{$i}: organizational unit #{$unitId} is inactive or does not exist.",
                    ], 422);
                }
                $dedupKey = $r['recipient_type'] . ':unit:' . $unitId;
            } else {
                $userId = (int) $r['user_id'];
                if (! User::where('id', $userId)->where('status', 'active')->exists()) {
                    return response()->json([
                        'success' => false,
                        'message' => "Recipient #{$i}: staff account #{$userId} is inactive or does not exist.",
                    ], 422);
                }
                $dedupKey = $r['recipient_type'] . ':user:' . $userId;
            }

            if (isset($seenKeys[$dedupKey])) {
                return response()->json([
                    'success' => false,
                    'message' => "Recipient #{$i}: duplicate recipient entry.",
                ], 422);
            }
            $seenKeys[$dedupKey] = true;
        }

        $this->service->syncRecipients($document, $validated['recipients'], $actor);

        $recipients = $this->service->getRecipients($document);

        return response()->json([
            'success' => true,
            'message' => 'Recipients saved successfully.',
            'data'    => $recipients->map(fn ($r) => $this->formatRecipient($r)),
        ]);
    }

    /**
     * Remove a single recipient.
     */
    public function removeRecipient(Request $request, int $id, int $recipientId): JsonResponse
    {
        $document  = Document::findOrFail($id);
        $actor     = $request->user();
        $recipient = DocumentRecipient::where('document_id', $document->id)
            ->where('id', $recipientId)
            ->firstOrFail();

        if (! $actor->hasPermission('system.configure')
            && ! $actor->hasPermission('documents.update', (int) $document->owner_unit_id)) {
            return response()->json(['success' => false, 'message' => 'Forbidden.'], 403);
        }

        $alreadyIssued = \App\Models\DocumentReleaseEvent::whereHas(
            'documentVersion',
            fn ($q) => $q->where('document_id', $document->id)
        )->where('action', 'release')->exists();

        if ($alreadyIssued) {
            return response()->json([
                'success' => false,
                'message' => 'Recipients cannot be removed after the document has been officially issued.',
            ], 422);
        }

        $recipient->delete();

        AuditService::recordDocumentEvent(
            action: 'document.recipient_removed',
            actorId: $actor->id,
            documentId: $document->id,
            details: ['recipient_id' => $recipientId]
        );

        return response()->json(['success' => true, 'message' => 'Recipient removed.']);
    }

    // -------------------------------------------------------------------------
    // Official Issuance
    // -------------------------------------------------------------------------

    /**
     * Officially issue a document version and trigger automatic distribution.
     *
     * POST /documents/{id}/versions/{vid}/issue
     *
     * Body: { reason?: string }
     */
    public function issueVersion(Request $request, int $id, int $vid): JsonResponse
    {
        $document = Document::findOrFail($id);
        $actor    = $request->user();

        // Authorization
        if (! $actor->hasPermission('system.configure')
            && ! $actor->hasPermission('documents.issue', (int) $document->owner_unit_id)
            && ! $actor->hasPermission('correspondence.dispatch', (int) $document->owner_unit_id)) {
            return response()->json(['success' => false, 'message' => 'Forbidden: You do not have permission to officially issue documents from this unit.'], 403);
        }

        $version = DocumentVersion::where('document_id', $document->id)
            ->where('id', $vid)
            ->firstOrFail();

        // Must have at least one recipient
        $recipientCount = DocumentRecipient::where('document_id', $document->id)->count();
        if ($recipientCount === 0) {
            return response()->json([
                'success' => false,
                'message' => 'Cannot issue a document with no recipients. Please add at least one primary recipient (ለ).',
            ], 422);
        }

        $validated = $request->validate([
            'reason' => 'nullable|string|max:1000',
        ]);

        // Check already issued (pre-flight, non-locking)
        $alreadyIssued = \App\Models\DocumentReleaseEvent::where('document_version_id', $version->id)
            ->where('action', 'release')
            ->exists();

        if ($alreadyIssued) {
            return response()->json([
                'success' => false,
                'message' => 'This document version has already been officially issued.',
                'data'    => [
                    'distributions' => DocumentDistribution::where('document_version_id', $version->id)
                        ->with(['party.unit', 'party.user'])
                        ->get(),
                ],
            ], 422);
        }

        $this->service->issueDocument($version, $actor, $validated['reason'] ?? null);

        $distributions = $this->service->getDistributions($version);

        return response()->json([
            'success' => true,
            'message' => 'Document officially issued. Distribution is being delivered to all recipients.',
            'data'    => [
                'document_id'         => $document->id,
                'document_version_id' => $version->id,
                'distribution_count'  => $distributions->count(),
                'distributions'       => $distributions->map(fn ($d) => $this->formatDistribution($d)),
            ],
        ], 201);
    }

    // -------------------------------------------------------------------------
    // Distribution Status
    // -------------------------------------------------------------------------

    /**
     * List all distribution records for a document.
     */
    public function listDistributions(Request $request, int $id): JsonResponse
    {
        $document = Document::findOrFail($id);
        $actor    = $request->user();

        if (! $document->allowsUser($actor, 'documents.view')) {
            return response()->json(['success' => false, 'message' => 'Forbidden.'], 403);
        }

        // Get the requested version, or latest released version, or latest version
        $versionId = $request->query('version_id');
        if ($versionId) {
            $version = DocumentVersion::where('document_id', $document->id)
                ->where('id', (int) $versionId)
                ->firstOrFail();
        } else {
            $version = DocumentVersion::where('document_id', $document->id)
                ->whereExists(function ($q) {
                    $q->select(DB::raw(1))
                      ->from('document_release_events')
                      ->whereColumn('document_release_events.document_version_id', 'document_versions.id')
                      ->where('document_release_events.action', 'release');
                })
                ->orderByDesc('version_number')
                ->first();

            if (! $version) {
                $version = DocumentVersion::where('document_id', $document->id)
                    ->orderByDesc('version_number')
                    ->first();
            }

            if (! $version) {
                return response()->json([
                    'success' => true,
                    'data'    => [],
                    'meta'    => ['issuance_readiness' => null],
                ]);
            }
        }

        $distributions = $this->service->getDistributions($version);
        $readiness = $this->service->evaluateIssuanceReadiness($version->loadMissing('document'));

        return response()->json([
            'success' => true,
            'data'    => $distributions->map(fn ($d) => $this->formatDistribution($d)),
            'meta'    => [
                'issuance_readiness' => $readiness,
            ],
        ]);
    }

    /**
     * Acknowledge receipt of a distributed document.
     *
     * POST /documents/{id}/distributions/{did}/acknowledge
     */
    public function acknowledge(Request $request, int $id, int $did): JsonResponse
    {
        $document = Document::with('confidentiality')->findOrFail($id);
        $dist     = DocumentDistribution::where('id', $did)
            ->whereHas('documentVersion', fn ($q) => $q->where('document_id', $document->id))
            ->firstOrFail();

        $actor = $request->user();
        if (! $actor || $actor->status !== 'active') {
            return response()->json(['success' => false, 'message' => 'Forbidden.'], 403);
        }

        $party = $dist->party()->with(['unit', 'user'])->first();
        if (! $party) {
            return response()->json(['success' => false, 'message' => 'Forbidden: Invalid distribution target.'], 403);
        }

        $authorized = false;

        if ($party->user_id) {
            // Personal distribution: must be the authenticated recipient identity and cleared to view
            $authorized = ((int) $party->user_id === (int) $actor->id)
                && $document->allowsUser($actor, 'documents.view');
        } elseif ($party->unit_id) {
            // Unit distribution: must have active membership in the target unit,
            // documents.view permission in that unit's scope, and document confidentiality clearance.
            $targetUnitId = (int) $party->unit_id;
            $hasActiveMembership = in_array($targetUnitId, $actor->getActiveMembershipUnitIds(), true);
            $hasUnitViewPerm = $actor->hasPermission('documents.view', $targetUnitId);
            $hasDocAccess = $document->allowsUser($actor, 'documents.view');

            $authorized = $hasActiveMembership && $hasUnitViewPerm && $hasDocAccess;
        }

        if (! $authorized) {
            return response()->json(['success' => false, 'message' => 'Forbidden: You are not authorized to acknowledge this distribution.'], 403);
        }

        if ($dist->status === 'acknowledged') {
            return response()->json(['success' => true, 'message' => 'Already acknowledged.', 'data' => $this->formatDistribution($dist)]);
        }

        $this->service->acknowledge($dist, $actor);

        return response()->json([
            'success' => true,
            'message' => 'Document receipt acknowledged.',
            'data'    => $this->formatDistribution($dist->fresh()),
        ]);
    }

    /**
     * Retry failed distribution for a single record.
     *
     * POST /documents/{id}/distributions/{did}/retry
     */
    public function retryDistribution(Request $request, int $id, int $did): JsonResponse
    {
        $document = Document::findOrFail($id);
        $actor    = $request->user();

        if (! $actor->hasPermission('system.configure')
            && ! $actor->hasPermission('documents.issue', (int) $document->owner_unit_id)
            && ! $actor->hasPermission('correspondence.dispatch', (int) $document->owner_unit_id)) {
            return response()->json(['success' => false, 'message' => 'Forbidden.'], 403);
        }

        $dist = DocumentDistribution::where('id', $did)
            ->whereHas('documentVersion', fn ($q) => $q->where('document_id', $document->id))
            ->firstOrFail();

        if ($dist->status !== 'failed') {
            return response()->json([
                'success' => false,
                'message' => 'Only failed distributions can be retried. Current status: ' . $dist->status,
            ], 422);
        }

        $dist->markRetry();

        \App\Jobs\DistributeIssuedDocumentJob::dispatch(
            $dist->id,
            $dist->document_version_id,
            $actor->id
        )->onQueue('notifications');

        AuditService::log(
            action: 'document.distribution_retry',
            targetType: 'document_distribution',
            targetId: (string) $dist->id,
            actorId: $actor->id,
            details: ['document_id' => $document->id]
        );

        return response()->json([
            'success' => true,
            'message' => 'Distribution retry queued.',
            'data'    => $this->formatDistribution($dist->fresh()),
        ]);
    }

    // -------------------------------------------------------------------------
    // Helpers
    // -------------------------------------------------------------------------

    private function formatRecipient(DocumentRecipient $r): array
    {
        return [
            'id'             => $r->id,
            'document_id'    => $r->document_id,
            'recipient_type' => $r->recipient_type,
            'unit_id'        => $r->unit_id,
            'user_id'        => $r->user_id,
            'display_name'   => $r->display_name ?? $r->getLabel(),
            'sort_order'     => $r->sort_order,
            'unit'           => $r->unit ? ['id' => $r->unit->id, 'code' => $r->unit->code, 'name' => $r->unit->name] : null,
            'user'           => $r->user ? ['id' => $r->user->id, 'name' => $r->user->name, 'email' => $r->user->email] : null,
        ];
    }

    private function formatDistribution(DocumentDistribution $d): array
    {
        $party = $d->relationLoaded('party') ? $d->party : $d->party()->with(['unit', 'user'])->first();

        return [
            'id'                  => $d->id,
            'document_version_id' => $d->document_version_id,
            'distribution_type'   => $d->distribution_type,
            'status'              => $d->status,
            'issued_at'           => $d->issued_at?->toISOString(),
            'delivered_at'        => $d->delivered_at?->toISOString(),
            'read_at'             => $d->read_at?->toISOString(),
            'acknowledged_at'     => $d->acknowledged_at?->toISOString(),
            'attempt_count'       => $d->attempt_count,
            'last_error'          => $d->last_error,
            'party'               => $party ? [
                'id'       => $party->id,
                'unit_id'  => $party->unit_id,
                'user_id'  => $party->user_id,
                'unit'     => $party->unit  ? ['id' => $party->unit->id,  'code' => $party->unit->code,  'name' => $party->unit->name]  : null,
                'user'     => $party->user  ? ['id' => $party->user->id,  'name' => $party->user->name,  'email' => $party->user->email]  : null,
            ] : null,
        ];
    }
}
