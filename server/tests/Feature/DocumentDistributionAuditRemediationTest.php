<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Jobs\DistributeIssuedDocumentJob;
use App\Models\ConfidentialityLevel;
use App\Models\DigitalSignature;
use App\Models\Document;
use App\Models\DocumentCategory;
use App\Models\DocumentDistribution;
use App\Models\DocumentMovement;
use App\Models\DocumentRecipient;
use App\Models\DocumentReleaseEvent;
use App\Models\DocumentVersion;
use App\Models\NotificationEvent;
use App\Models\OrganizationMembership;
use App\Models\OrganizationUnit;
use App\Models\PrimaryMembership;
use App\Models\SignatureRequest;
use App\Models\SignatureVerification;
use App\Models\SigningIdentity;
use App\Models\User;
use App\Models\UserNotification;
use App\Models\WorkflowDefinition;
use App\Models\WorkflowEvent;
use App\Models\WorkflowInstance;
use App\Models\WorkflowState;
use App\Models\WorkflowTask;
use App\Models\WorkflowTaskDecision;
use App\Models\WorkflowTransition;
use App\Models\WorkflowVersion;
use App\Services\DocumentDistributionService;
use Database\Seeders\BaselineReferenceVocabularySeeder;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class DocumentDistributionAuditRemediationTest extends TestCase
{
    use DatabaseTransactions;

    protected OrganizationUnit $issuingUnit;
    protected OrganizationUnit $receivingUnit;
    protected OrganizationUnit $forwardTargetUnit;
    protected OrganizationUnit $unrelatedUnit;
    protected OrganizationUnit $inactiveUnit;

    protected User $issuer;
    protected User $receivingForwarder;
    protected User $receivingViewerOnly;
    protected User $unrelatedForwarder;
    protected User $expiredMember;
    protected User $futureMember;
    protected User $personalRecipient;
    protected User $otherUser;

    protected DocumentCategory $standardCategory;
    protected DocumentCategory $governedCategory;
    protected ConfidentialityLevel $internalConf;
    protected ConfidentialityLevel $restrictedConf;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(BaselineReferenceVocabularySeeder::class);

        $baseUnit = OrganizationUnit::firstOrFail();
        $unitTypeId = $baseUnit->unit_type_id;

        $this->issuingUnit = OrganizationUnit::create([
            'unit_type_id' => $unitTypeId,
            'code'         => 'REM-ISSUING',
            'name'         => 'Remediation Issuing Unit',
            'active'       => 1,
        ]);

        $this->receivingUnit = OrganizationUnit::create([
            'unit_type_id' => $unitTypeId,
            'code'         => 'REM-RECEIVING',
            'name'         => 'Remediation Receiving Unit',
            'active'       => 1,
        ]);

        $this->forwardTargetUnit = OrganizationUnit::create([
            'unit_type_id' => $unitTypeId,
            'code'         => 'REM-TARGET',
            'name'         => 'Remediation Forward Target Unit',
            'active'       => 1,
        ]);

        $this->unrelatedUnit = OrganizationUnit::create([
            'unit_type_id' => $unitTypeId,
            'code'         => 'REM-UNRELATED',
            'name'         => 'Remediation Unrelated Unit',
            'active'       => 1,
        ]);

        $this->inactiveUnit = OrganizationUnit::create([
            'unit_type_id' => $unitTypeId,
            'code'         => 'REM-INACTIVE',
            'name'         => 'Remediation Inactive Unit',
            'active'       => 0,
        ]);

        $this->issuer = $this->createUnitUser('rem.issuer@wu.edu.et', $this->issuingUnit, [
            'documents.create', 'documents.view', 'documents.update', 'documents.issue', 'correspondence.dispatch', 'correspondence.forward',
        ]);

        $this->receivingForwarder = $this->createUnitUser('rem.recv.fwd@wu.edu.et', $this->receivingUnit, [
            'documents.view', 'documents.download', 'correspondence.forward',
        ]);

        $this->receivingViewerOnly = $this->createUnitUser('rem.recv.view@wu.edu.et', $this->receivingUnit, [
            'documents.view', 'documents.download',
        ]);

        $this->unrelatedForwarder = $this->createUnitUser('rem.unrel.fwd@wu.edu.et', $this->unrelatedUnit, [
            'documents.view', 'correspondence.forward',
        ]);

        $this->expiredMember = $this->createUnitUser(
            'rem.expired@wu.edu.et',
            $this->receivingUnit,
            ['documents.view', 'correspondence.forward'],
            startsAt: now()->subDays(30),
            endsAt: now()->subDay()
        );

        $this->futureMember = $this->createUnitUser(
            'rem.future@wu.edu.et',
            $this->receivingUnit,
            ['documents.view', 'correspondence.forward'],
            startsAt: now()->addDays(5),
            endsAt: null
        );

        $this->personalRecipient = $this->createUnitUser('rem.personal@wu.edu.et', $this->unrelatedUnit, [
            'documents.view',
        ]);

        $this->otherUser = $this->createUnitUser('rem.other@wu.edu.et', $this->unrelatedUnit, [
            'documents.view',
        ]);

        $this->standardCategory = DocumentCategory::where('active', true)->firstOrFail();
        $this->governedCategory = DocumentCategory::create([
            'code'        => 'rem_governed_' . uniqid(),
            'name'        => 'Governed Policy Category',
            'description' => 'Requires approval workflow',
            'active'      => 1,
        ]);

        $this->internalConf = ConfidentialityLevel::where('code', 'internal')->firstOrFail();
        $this->restrictedConf = ConfidentialityLevel::where('code', 'restricted')->firstOrFail();
    }

    private function createUnitUser(
        string $email,
        OrganizationUnit $unit,
        array $permissions,
        ?\Carbon\CarbonInterface $startsAt = null,
        ?\Carbon\CarbonInterface $endsAt = null,
        string $status = 'active'
    ): User {
        $user = User::create([
            'name'          => $email,
            'email'         => $email,
            'password'      => bcrypt('Password123!'),
            'status'        => $status,
            'authz_version' => 1,
        ]);

        $membership = OrganizationMembership::create([
            'user_id'    => $user->id,
            'unit_id'    => $unit->id,
            'starts_at'  => ($startsAt ?? now()->subDay())->format('Y-m-d H:i:s.u'),
            'ends_at'    => $endsAt?->format('Y-m-d H:i:s.u'),
            'created_by' => $user->id,
            'created_at' => now()->format('Y-m-d H:i:s.u'),
        ]);

        PrimaryMembership::updateOrCreate(
            ['user_id' => $user->id],
            [
                'membership_id' => $membership->id,
                'selected_at'   => now()->format('Y-m-d H:i:s.u'),
                'selected_by'   => $user->id,
            ]
        );

        foreach ($permissions as $perm) {
            $this->grantPermissionToUser($user, $perm, 'unit', $unit->id);
        }

        return $user;
    }

    private function createDraftDocument(
        DocumentCategory $category,
        ?ConfidentialityLevel $conf = null,
        ?OrganizationUnit $toUnit = null
    ): array {
        $doc = Document::create([
            'reference_number'   => 'WU/REM/' . uniqid(),
            'title'              => 'Remediation Test Document',
            'category_id'        => $category->id,
            'confidentiality_id' => ($conf ?? $this->internalConf)->id,
            'owner_unit_id'      => $this->issuingUnit->id,
            'created_by'         => $this->issuer->id,
            'document_date'      => now()->toDateString(),
            'registered_at'      => now()->format('Y-m-d H:i:s.u'),
            'lifecycle'          => 'active',
            'lock_version'       => 0,
        ]);

        $version = DocumentVersion::create([
            'document_id'    => $doc->id,
            'version_number' => 1,
            'created_by'     => $this->issuer->id,
            'change_note'    => 'Initial draft',
            'created_at'     => now()->format('Y-m-d H:i:s.u'),
        ]);

        $targetUnit = $toUnit ?? $this->receivingUnit;
        DocumentRecipient::create([
            'document_id'    => $doc->id,
            'recipient_type' => 'to',
            'unit_id'        => $targetUnit->id,
            'display_name'   => $targetUnit->name,
            'sort_order'     => 0,
            'added_by'       => $this->issuer->id,
            'added_at'       => now()->format('Y-m-d H:i:s.u'),
        ]);

        return [$doc, $version];
    }

    private function createCategoryWorkflowDefinition(DocumentCategory $category, bool $requiresSignature = false): array
    {
        $def = WorkflowDefinition::create([
            'code'                 => 'wf_' . uniqid(),
            'name'                 => 'Category Approval Workflow',
            'document_category_id' => $category->id,
            'active'               => 1,
        ]);

        $wfVersion = WorkflowVersion::create([
            'definition_id'  => $def->id,
            'version_number' => 1,
            'published_at'   => now()->format('Y-m-d H:i:s.u'),
            'created_by'     => $this->issuer->id,
            'created_at'     => now()->format('Y-m-d H:i:s.u'),
        ]);

        $draft = WorkflowState::create([
            'workflow_version_id' => $wfVersion->id,
            'code'                => 'under_review',
            'name'                => 'Under Review',
            'is_initial'          => 1,
            'is_terminal'         => 0,
        ]);

        $approved = WorkflowState::create([
            'workflow_version_id' => $wfVersion->id,
            'code'                => 'approved',
            'name'                => 'Approved',
            'is_initial'          => 0,
            'is_terminal'         => 1,
        ]);

        $rejected = WorkflowState::create([
            'workflow_version_id' => $wfVersion->id,
            'code'                => 'rejected',
            'name'                => 'Rejected',
            'is_initial'          => 0,
            'is_terminal'         => 1,
        ]);

        $permId = DB::table('permissions')->where('code', 'workflow.approve')->value('id') ?? 1;

        $approveTransition = WorkflowTransition::create([
            'from_state_id'      => $draft->id,
            'to_state_id'        => $approved->id,
            'action_code'        => 'approve',
            'permission_id'      => $permId,
            'requires_signature' => $requiresSignature,
        ]);

        $rejectTransition = WorkflowTransition::create([
            'from_state_id' => $draft->id,
            'to_state_id'   => $rejected->id,
            'action_code'   => 'reject',
            'permission_id' => $permId,
        ]);

        return [$def, $wfVersion, $draft, $approved, $rejected, $approveTransition, $rejectTransition];
    }

    public function test_h1_required_workflow_missing_blocks_issuance(): void
    {
        $this->createCategoryWorkflowDefinition($this->governedCategory);
        [$doc, $version] = $this->createDraftDocument($this->governedCategory);

        $this->authenticateAs($this->issuer);
        $this->postJson("/api/v1/documents/{$doc->id}/versions/{$version->id}/issue")
            ->assertStatus(422)
            ->assertJsonFragment(['message' => 'Cannot issue document: required approval workflow has not been initiated.']);

        $this->assertDatabaseMissing('document_release_events', ['document_version_id' => $version->id]);
    }

    public function test_h1_workflow_not_terminal_approved_blocks_issuance(): void
    {
        [, $wfVersion, $draft, , , , $rejectTransition] = $this->createCategoryWorkflowDefinition($this->governedCategory);
        [$doc, $version] = $this->createDraftDocument($this->governedCategory);

        $instance = WorkflowInstance::create([
            'document_version_id' => $version->id,
            'workflow_version_id' => $wfVersion->id,
            'started_by'          => $this->issuer->id,
            'started_at'          => now()->format('Y-m-d H:i:s.u'),
        ]);

        $task = WorkflowTask::create([
            'instance_id'      => $instance->id,
            'state_id'         => $draft->id,
            'assigned_user_id' => $this->issuer->id,
            'created_at'       => now()->format('Y-m-d H:i:s.u'),
            'closed_at'        => now()->format('Y-m-d H:i:s.u'),
        ]);

        WorkflowTaskDecision::create([
            'task_id'    => $task->id,
            'decided_by' => $this->issuer->id,
            'decision'   => 'reject',
            'reason'     => 'Incomplete policy annex',
            'decided_at' => now()->format('Y-m-d H:i:s.u'),
        ]);

        WorkflowEvent::create([
            'instance_id'     => $instance->id,
            'sequence_number' => 1,
            'transition_id'   => $rejectTransition->id,
            'actor_id'        => $this->issuer->id,
            'event_kind'      => 'transition',
            'occurred_at'     => now()->format('Y-m-d H:i:s.u'),
            'idempotency_key' => (string) Str::uuid(),
        ]);

        $this->authenticateAs($this->issuer);
        $this->postJson("/api/v1/documents/{$doc->id}/versions/{$version->id}/issue")
            ->assertStatus(422)
            ->assertJsonFragment(['message' => 'Cannot issue document: the approval workflow was rejected, returned, or cancelled.']);
    }

    public function test_h1_required_signature_missing_even_without_signature_request_blocks_issuance(): void
    {
        [, $wfVersion, $draft, , , $approveTransition] = $this->createCategoryWorkflowDefinition($this->governedCategory, requiresSignature: true);
        [$doc, $version] = $this->createDraftDocument($this->governedCategory);

        $instance = WorkflowInstance::create([
            'document_version_id' => $version->id,
            'workflow_version_id' => $wfVersion->id,
            'started_by'          => $this->issuer->id,
            'started_at'          => now()->format('Y-m-d H:i:s.u'),
        ]);

        $task = WorkflowTask::create([
            'instance_id'      => $instance->id,
            'state_id'         => $draft->id,
            'assigned_user_id' => $this->issuer->id,
            'created_at'       => now()->format('Y-m-d H:i:s.u'),
            'closed_at'        => now()->format('Y-m-d H:i:s.u'),
        ]);

        WorkflowTaskDecision::create([
            'task_id'    => $task->id,
            'decided_by' => $this->issuer->id,
            'decision'   => 'approve',
            'reason'     => 'Approved',
            'decided_at' => now()->format('Y-m-d H:i:s.u'),
        ]);

        WorkflowEvent::create([
            'instance_id'     => $instance->id,
            'sequence_number' => 1,
            'transition_id'   => $approveTransition->id,
            'actor_id'        => $this->issuer->id,
            'event_kind'      => 'transition',
            'occurred_at'     => now()->format('Y-m-d H:i:s.u'),
            'idempotency_key' => (string) Str::uuid(),
        ]);

        $this->authenticateAs($this->issuer);
        $this->postJson("/api/v1/documents/{$doc->id}/versions/{$version->id}/issue")
            ->assertStatus(422)
            ->assertJsonFragment(['message' => 'Cannot issue document: a verified digital signature is required before issuance.']);

        // Also test unverified DigitalSignature on a SignatureRequest
        $sigReq = SignatureRequest::create([
            'document_version_id' => $version->id,
            'requested_by'        => $this->issuer->id,
            'signer_id'           => $this->issuer->id,
            'purpose'             => 'Approval Sign-off',
            'requested_at'        => now()->format('Y-m-d H:i:s.u'),
        ]);

        $identity = SigningIdentity::create([
            'user_id'                     => $this->issuer->id,
            'provider_code'               => 'internal',
            'provider_identity_reference' => 'CERT-' . uniqid(),
            'valid_from'                  => now()->subDay()->format('Y-m-d H:i:s.u'),
            'valid_until'                 => now()->addYear()->format('Y-m-d H:i:s.u'),
        ]);

        $fileObj = \App\Models\FileObject::create([
            'storage_disk'      => 'local',
            'storage_key'       => 'test/sig_' . uniqid() . '.pdf',
            'original_filename' => 'sig.pdf',
            'detected_mime'     => 'application/pdf',
            'byte_size'         => 1024,
            'sha256'            => hash('sha256', uniqid()),
            'uploaded_by'       => $this->issuer->id,
            'uploaded_at'       => now()->format('Y-m-d H:i:s.u'),
            'scan_status'       => 'clean',
            'scanned_at'        => now()->format('Y-m-d H:i:s.u'),
            'storage_status'    => 'ready',
        ]);

        $signedFileObj = \App\Models\FileObject::create([
            'storage_disk'      => 'local',
            'storage_key'       => 'test/signed_' . uniqid() . '.pdf',
            'original_filename' => 'signed.pdf',
            'detected_mime'     => 'application/pdf',
            'byte_size'         => 1024,
            'sha256'            => hash('sha256', uniqid()),
            'uploaded_by'       => $this->issuer->id,
            'uploaded_at'       => now()->format('Y-m-d H:i:s.u'),
            'scan_status'       => 'clean',
            'scanned_at'        => now()->format('Y-m-d H:i:s.u'),
            'storage_status'    => 'ready',
        ]);

        DigitalSignature::create([
            'request_id'          => $sigReq->id,
            'signing_identity_id' => $identity->id,
            'source_file_id'      => $fileObj->id,
            'signed_file_id'      => $signedFileObj->id,
            'signature_format'    => 'PAdES',
            'signed_at'           => now()->format('Y-m-d H:i:s.u'),
            'verification_status' => 'invalid',
            'trust_tier'          => 'institutional',
        ]);

        $this->postJson("/api/v1/documents/{$doc->id}/versions/{$version->id}/issue")
            ->assertStatus(422)
            ->assertJsonFragment(['message' => 'Cannot issue document: digital signature verification has not passed.']);
    }

    public function test_h1_legitimate_policy_exception_without_workflow_or_signature_issues(): void
    {
        [$doc, $version] = $this->createDraftDocument($this->standardCategory);

        $this->authenticateAs($this->issuer);
        $this->postJson("/api/v1/documents/{$doc->id}/versions/{$version->id}/issue")
            ->assertCreated()
            ->assertJsonPath('success', true);

        $this->assertDatabaseHas('document_release_events', [
            'document_version_id' => $version->id,
            'action'              => 'release',
        ]);
    }

    public function test_h2_receiving_unit_can_forward_and_unrelated_or_view_only_cannot(): void
    {
        [$doc, $version] = $this->createDraftDocument($this->standardCategory, $this->internalConf, $this->receivingUnit);

        $this->authenticateAs($this->issuer);
        $this->postJson("/api/v1/documents/{$doc->id}/versions/{$version->id}/issue")->assertCreated();

        // 1. Receiving unit member with correspondence.forward can forward from receivingUnit
        $this->authenticateAs($this->receivingForwarder);
        $this->postJson("/api/v1/documents/{$doc->id}/movements", [
            'from_unit_id' => $this->receivingUnit->id,
            'to_unit_id'   => $this->forwardTargetUnit->id,
            'instruction'  => 'Action required by target unit',
        ])->assertCreated();

        $this->assertDatabaseHas('document_movements', [
            'document_id'  => $doc->id,
            'from_unit_id' => $this->receivingUnit->id,
            'to_unit_id'   => $this->forwardTargetUnit->id,
        ]);

        // Original issued version remains preserved
        $this->assertDatabaseHas('document_release_events', [
            'document_version_id' => $version->id,
            'action'              => 'release',
        ]);

        // 2. User with documents.view only (no correspondence.forward) receives 403
        $this->authenticateAs($this->receivingViewerOnly);
        $this->postJson("/api/v1/documents/{$doc->id}/movements", [
            'from_unit_id' => $this->receivingUnit->id,
            'to_unit_id'   => $this->forwardTargetUnit->id,
        ])->assertForbidden();

        // 3. Unrelated unit with correspondence.forward receives 403
        $this->authenticateAs($this->unrelatedForwarder);
        $this->postJson("/api/v1/documents/{$doc->id}/movements", [
            'from_unit_id' => $this->unrelatedUnit->id,
            'to_unit_id'   => $this->forwardTargetUnit->id,
        ])->assertForbidden();

        // 4. Expired member of receiving unit receives 403
        $this->authenticateAs($this->expiredMember);
        $this->postJson("/api/v1/documents/{$doc->id}/movements", [
            'from_unit_id' => $this->receivingUnit->id,
            'to_unit_id'   => $this->forwardTargetUnit->id,
        ])->assertForbidden();
    }

    public function test_h3_expired_and_future_memberships_cannot_receive_view_inbox_or_acknowledge(): void
    {
        [$doc, $version] = $this->createDraftDocument($this->standardCategory, $this->internalConf, $this->receivingUnit);

        $this->authenticateAs($this->issuer);
        $this->postJson("/api/v1/documents/{$doc->id}/versions/{$version->id}/issue")->assertCreated();

        $dist = DocumentDistribution::where('document_version_id', $version->id)->firstOrFail();

        // Active member received notification; expired & future members did not
        $this->assertTrue(UserNotification::where('user_id', $this->receivingForwarder->id)->exists());
        $this->assertFalse(UserNotification::where('user_id', $this->expiredMember->id)->exists());
        $this->assertFalse(UserNotification::where('user_id', $this->futureMember->id)->exists());

        // Expired member cannot see document in unit inbox or acknowledge
        $this->authenticateAs($this->expiredMember);
        $inbox = $this->getJson('/api/v1/documents/inbox?scope=unit')->assertOk();
        $this->assertCount(0, $inbox->json('data'));

        $this->postJson("/api/v1/documents/{$doc->id}/distributions/{$dist->id}/acknowledge")
            ->assertForbidden();

        $this->assertSame('delivered', $dist->fresh()->status);

        // Future member also cannot acknowledge
        $this->authenticateAs($this->futureMember);
        $this->postJson("/api/v1/documents/{$doc->id}/distributions/{$dist->id}/acknowledge")
            ->assertForbidden();

        $this->assertSame('delivered', $dist->fresh()->status);
    }

    public function test_m1_unauthorized_unit_and_personal_acknowledgement_rejected_without_db_mutation(): void
    {
        [$doc, $version] = $this->createDraftDocument($this->standardCategory, $this->restrictedConf, $this->receivingUnit);

        DocumentRecipient::create([
            'document_id'    => $doc->id,
            'recipient_type' => 'cc',
            'user_id'        => $this->personalRecipient->id,
            'display_name'   => $this->personalRecipient->name,
            'sort_order'     => 1,
            'added_by'       => $this->issuer->id,
            'added_at'       => now()->format('Y-m-d H:i:s.u'),
        ]);

        // Give issuer confidential clearance so they can issue
        $this->grantPermissionToUser($this->issuer, 'staff.view_sensitive', 'unit', $this->issuingUnit->id);

        $this->authenticateAs($this->issuer);
        $this->postJson("/api/v1/documents/{$doc->id}/versions/{$version->id}/issue")->assertCreated();

        $unitDist = DocumentDistribution::where('document_version_id', $version->id)
            ->where('distribution_type', 'to')
            ->firstOrFail();

        $personalDist = DocumentDistribution::where('document_version_id', $version->id)
            ->where('distribution_type', 'cc')
            ->firstOrFail();

        // 1. Receiving unit member WITHOUT staff.view_sensitive clearance cannot acknowledge restricted doc
        $this->authenticateAs($this->receivingForwarder);
        $this->postJson("/api/v1/documents/{$doc->id}/distributions/{$unitDist->id}/acknowledge")
            ->assertForbidden();
        $this->assertNull($unitDist->fresh()->acknowledged_at);

        // 2. Another user cannot acknowledge personal distribution
        $this->authenticateAs($this->otherUser);
        $this->postJson("/api/v1/documents/{$doc->id}/distributions/{$personalDist->id}/acknowledge")
            ->assertForbidden();
        $this->assertNull($personalDist->fresh()->acknowledged_at);
    }

    public function test_m2_recipient_persistence_failure_rolls_back_issuance(): void
    {
        [$doc, $version] = $this->createDraftDocument($this->standardCategory, $this->internalConf, $this->receivingUnit);

        DocumentDistribution::creating(function () {
            throw new \RuntimeException('Simulated DB constraint failure');
        });

        try {
            $this->expectException(\RuntimeException::class);
            app(DocumentDistributionService::class)->issueDocument($version, $this->issuer);
        } finally {
            DocumentDistribution::flushEventListeners();
        }

        $this->assertDatabaseMissing('document_release_events', ['document_version_id' => $version->id]);
        $this->assertDatabaseMissing('document_distributions', ['document_version_id' => $version->id]);
        $this->assertSame(0, $doc->fresh()->lock_version);
    }

    public function test_m2_queue_notification_failure_is_isolated_and_retryable(): void
    {
        [$doc, $version] = $this->createDraftDocument($this->standardCategory, $this->internalConf, $this->receivingUnit);

        NotificationEvent::creating(function () {
            throw new \RuntimeException('Simulated transient notification failure');
        });

        try {
            app(DocumentDistributionService::class)->issueDocument($version, $this->issuer);
            $this->fail('Expected queue delivery exception was not thrown.');
        } catch (\RuntimeException $e) {
            $this->assertSame('Simulated transient notification failure', $e->getMessage());
        } finally {
            NotificationEvent::flushEventListeners();
        }

        // Issuance itself remained committed, distribution marked failed
        $this->assertDatabaseHas('document_release_events', ['document_version_id' => $version->id, 'action' => 'release']);
        $dist = DocumentDistribution::where('document_version_id', $version->id)->firstOrFail();
        $this->assertSame('failed', $dist->status);

        // Retry succeeds cleanly
        $this->authenticateAs($this->issuer);
        $this->postJson("/api/v1/documents/{$doc->id}/distributions/{$dist->id}/retry")
            ->assertOk();

        $this->assertSame('delivered', $dist->fresh()->status);
    }

    public function test_m3_more_than_50_eligible_unit_members_receive_notifications(): void
    {
        $largeUnit = OrganizationUnit::create([
            'unit_type_id' => $this->receivingUnit->unit_type_id,
            'code'         => 'REM-LARGE-UNIT',
            'name'         => 'Large Academic Department',
            'active'       => 1,
        ]);

        $eligibleUsers = [];
        for ($i = 1; $i <= 55; $i++) {
            $eligibleUsers[] = $this->createUnitUser("large.member.{$i}@wu.edu.et", $largeUnit, ['documents.view']);
        }

        $expiredInLarge = $this->createUnitUser(
            'large.expired@wu.edu.et',
            $largeUnit,
            ['documents.view'],
            startsAt: now()->subDays(10),
            endsAt: now()->subDay()
        );
        $noPermInLarge = $this->createUnitUser('large.noperm@wu.edu.et', $largeUnit, []);

        [$doc, $version] = $this->createDraftDocument($this->standardCategory, $this->internalConf, $largeUnit);

        $this->authenticateAs($this->issuer);
        $this->postJson("/api/v1/documents/{$doc->id}/versions/{$version->id}/issue")->assertCreated();

        $event = NotificationEvent::where('document_id', $doc->id)->firstOrFail();
        $notifiedUserIds = UserNotification::where('event_id', $event->id)->pluck('user_id')->all();

        $this->assertCount(55, $notifiedUserIds);
        $this->assertNotContains($expiredInLarge->id, $notifiedUserIds);
        $this->assertNotContains($noPermInLarge->id, $notifiedUserIds);
    }

    public function test_l1_inactive_unit_and_inactive_staff_and_duplicates_rejected_with_422(): void
    {
        [$doc] = $this->createDraftDocument($this->standardCategory);

        $inactiveStaff = $this->createUnitUser(
            'rem.inactive.staff@wu.edu.et',
            $this->receivingUnit,
            ['documents.view'],
            status: 'inactive'
        );

        $this->authenticateAs($this->issuer);

        // 1. Inactive unit -> 422
        $this->postJson("/api/v1/documents/{$doc->id}/recipients", [
            'recipients' => [
                ['recipient_type' => 'to', 'unit_id' => $this->inactiveUnit->id],
            ],
        ])->assertStatus(422);

        // 2. Inactive staff -> 422
        $this->postJson("/api/v1/documents/{$doc->id}/recipients", [
            'recipients' => [
                ['recipient_type' => 'cc', 'user_id' => $inactiveStaff->id],
            ],
        ])->assertStatus(422);

        // 3. Duplicate recipient -> 422
        $this->postJson("/api/v1/documents/{$doc->id}/recipients", [
            'recipients' => [
                ['recipient_type' => 'to', 'unit_id' => $this->receivingUnit->id],
                ['recipient_type' => 'to', 'unit_id' => $this->receivingUnit->id],
            ],
        ])->assertStatus(422);
    }

    public function test_h1_unused_signature_required_branch_does_not_block_issuance(): void
    {
        [, $wfVersion, $draft, $approved, , $approveTransition] = $this->createCategoryWorkflowDefinition($this->governedCategory, requiresSignature: false);

        $permId = DB::table('permissions')->where('code', 'workflow.approve')->value('id') ?? 1;
        $execState = WorkflowState::create([
            'workflow_version_id' => $wfVersion->id,
            'code'                => 'executive_review',
            'name'                => 'Executive Review',
            'is_initial'          => 0,
            'is_terminal'         => 0,
        ]);

        // Unused branch that requires a signature
        WorkflowTransition::create([
            'from_state_id'      => $execState->id,
            'to_state_id'        => $approved->id,
            'action_code'        => 'executive_approve',
            'permission_id'      => $permId,
            'requires_signature' => true,
        ]);

        [$doc, $version] = $this->createDraftDocument($this->governedCategory);

        $instance = WorkflowInstance::create([
            'document_version_id' => $version->id,
            'workflow_version_id' => $wfVersion->id,
            'started_by'          => $this->issuer->id,
            'started_at'          => now()->format('Y-m-d H:i:s.u'),
        ]);

        $task = WorkflowTask::create([
            'instance_id'      => $instance->id,
            'state_id'         => $draft->id,
            'assigned_user_id' => $this->issuer->id,
            'created_at'       => now()->format('Y-m-d H:i:s.u'),
            'closed_at'        => now()->format('Y-m-d H:i:s.u'),
        ]);

        WorkflowTaskDecision::create([
            'task_id'    => $task->id,
            'decided_by' => $this->issuer->id,
            'decision'   => 'approve',
            'reason'     => 'Standard approval path',
            'decided_at' => now()->format('Y-m-d H:i:s.u'),
        ]);

        WorkflowEvent::create([
            'instance_id'     => $instance->id,
            'sequence_number' => 1,
            'transition_id'   => $approveTransition->id,
            'actor_id'        => $this->issuer->id,
            'event_kind'      => 'transition',
            'occurred_at'     => now()->format('Y-m-d H:i:s.u'),
            'idempotency_key' => (string) Str::uuid(),
        ]);

        $readiness = app(DocumentDistributionService::class)->evaluateIssuanceReadiness($version->fresh(['document']));
        $this->assertFalse($readiness['requires_signature']);
        $this->assertTrue($readiness['can_issue']);

        $this->authenticateAs($this->issuer);
        $this->postJson("/api/v1/documents/{$doc->id}/versions/{$version->id}/issue")
            ->assertCreated()
            ->assertJsonPath('success', true);
    }

    public function test_h1_executed_signature_branch_requires_verification_evidence_and_valid_certificate_window(): void
    {
        [, $wfVersion, $draft, , , $approveTransition] = $this->createCategoryWorkflowDefinition($this->governedCategory, requiresSignature: true);
        [$doc, $version] = $this->createDraftDocument($this->governedCategory);

        $instance = WorkflowInstance::create([
            'document_version_id' => $version->id,
            'workflow_version_id' => $wfVersion->id,
            'started_by'          => $this->issuer->id,
            'started_at'          => now()->format('Y-m-d H:i:s.u'),
        ]);

        $task = WorkflowTask::create([
            'instance_id'      => $instance->id,
            'state_id'         => $draft->id,
            'assigned_user_id' => $this->issuer->id,
            'created_at'       => now()->format('Y-m-d H:i:s.u'),
            'closed_at'        => now()->format('Y-m-d H:i:s.u'),
        ]);

        WorkflowTaskDecision::create([
            'task_id'    => $task->id,
            'decided_by' => $this->issuer->id,
            'decision'   => 'approve',
            'reason'     => 'Executive sign-off',
            'decided_at' => now()->format('Y-m-d H:i:s.u'),
        ]);

        WorkflowEvent::create([
            'instance_id'     => $instance->id,
            'sequence_number' => 1,
            'transition_id'   => $approveTransition->id,
            'actor_id'        => $this->issuer->id,
            'event_kind'      => 'transition',
            'occurred_at'     => now()->format('Y-m-d H:i:s.u'),
            'idempotency_key' => (string) Str::uuid(),
        ]);

        $sigReq = SignatureRequest::create([
            'document_version_id' => $version->id,
            'requested_by'        => $this->issuer->id,
            'signer_id'           => $this->issuer->id,
            'purpose'             => 'Approval Sign-off',
            'requested_at'        => now()->format('Y-m-d H:i:s.u'),
        ]);

        // Identity not yet valid at signing time (valid_from in the future)
        $identity = SigningIdentity::create([
            'user_id'                     => $this->issuer->id,
            'provider_code'               => 'internal',
            'provider_identity_reference' => 'CERT-' . uniqid(),
            'valid_from'                  => now()->addDay()->format('Y-m-d H:i:s.u'),
            'valid_until'                 => now()->addYear()->format('Y-m-d H:i:s.u'),
        ]);

        $fileObj = \App\Models\FileObject::create([
            'storage_disk'      => 'local',
            'storage_key'       => 'test/sig2_' . uniqid() . '.pdf',
            'original_filename' => 'sig2.pdf',
            'detected_mime'     => 'application/pdf',
            'byte_size'         => 1024,
            'sha256'            => hash('sha256', uniqid()),
            'uploaded_by'       => $this->issuer->id,
            'uploaded_at'       => now()->format('Y-m-d H:i:s.u'),
            'scan_status'       => 'clean',
            'scanned_at'        => now()->format('Y-m-d H:i:s.u'),
            'storage_status'    => 'ready',
        ]);

        $signedFileObj = \App\Models\FileObject::create([
            'storage_disk'      => 'local',
            'storage_key'       => 'test/signed2_' . uniqid() . '.pdf',
            'original_filename' => 'signed2.pdf',
            'detected_mime'     => 'application/pdf',
            'byte_size'         => 1024,
            'sha256'            => hash('sha256', uniqid()),
            'uploaded_by'       => $this->issuer->id,
            'uploaded_at'       => now()->format('Y-m-d H:i:s.u'),
            'scan_status'       => 'clean',
            'scanned_at'        => now()->format('Y-m-d H:i:s.u'),
            'storage_status'    => 'ready',
        ]);

        $sig = DigitalSignature::create([
            'request_id'          => $sigReq->id,
            'signing_identity_id' => $identity->id,
            'source_file_id'      => $fileObj->id,
            'signed_file_id'      => $signedFileObj->id,
            'signature_format'    => 'PAdES',
            'signed_at'           => now()->format('Y-m-d H:i:s.u'),
            'verification_status' => 'valid',
            'trust_tier'          => 'institutional',
        ]);

        $this->authenticateAs($this->issuer);

        // 1. Missing SignatureVerification record -> blocked 422
        $this->postJson("/api/v1/documents/{$doc->id}/versions/{$version->id}/issue")
            ->assertStatus(422)
            ->assertJsonFragment(['message' => 'Cannot issue document: digital signature verification evidence is missing, invalid, or untrusted.']);

        // Add valid SignatureVerification evidence
        SignatureVerification::create([
            'signature_id'       => $sig->id,
            'verified_at'        => now()->format('Y-m-d H:i:s.u'),
            'outcome'            => 'valid',
            'certificate_status' => 'valid',
            'timestamp_status'   => 'valid',
        ]);

        // 2. Identity valid_from > signed_at -> blocked 422
        $this->postJson("/api/v1/documents/{$doc->id}/versions/{$version->id}/issue")
            ->assertStatus(422)
            ->assertJsonFragment(['message' => 'Cannot issue document: signing identity is not valid at signing time or is revoked.']);

        // 3. Fix valid_from <= signed_at -> issuance succeeds
        $identity->update(['valid_from' => now()->subDay()->format('Y-m-d H:i:s.u')]);

        $this->postJson("/api/v1/documents/{$doc->id}/versions/{$version->id}/issue")
            ->assertCreated()
            ->assertJsonPath('success', true);
    }

    public function test_m2_partial_unit_notification_failure_retry_does_not_duplicate_events_or_user_notifications(): void
    {
        $unit = OrganizationUnit::create([
            'unit_type_id' => $this->receivingUnit->unit_type_id,
            'code'         => 'REM-RETRY-UNIT',
            'name'         => 'Retry Deduplication Unit',
            'active'       => 1,
        ]);

        $u1 = $this->createUnitUser('retry.u1@wu.edu.et', $unit, ['documents.view']);
        $u2 = $this->createUnitUser('retry.u2@wu.edu.et', $unit, ['documents.view']);
        $u3 = $this->createUnitUser('retry.u3@wu.edu.et', $unit, ['documents.view']);

        [$doc, $version] = $this->createDraftDocument($this->standardCategory, $this->internalConf, $unit);

        // Fail on the 3rd UserNotification creation (after NotificationEvent and 2 UserNotifications are written)
        $attempts = 0;
        UserNotification::creating(function () use (&$attempts) {
            $attempts++;
            if ($attempts === 3) {
                throw new \RuntimeException('Simulated mid-batch notification failure');
            }
        });

        try {
            app(DocumentDistributionService::class)->issueDocument($version, $this->issuer);
            $this->fail('Expected mid-batch notification exception was not thrown.');
        } catch (\RuntimeException $e) {
            $this->assertSame('Simulated mid-batch notification failure', $e->getMessage());
        } finally {
            UserNotification::flushEventListeners();
        }

        $dist = DocumentDistribution::where('document_version_id', $version->id)->firstOrFail();
        $this->assertSame('failed', $dist->status);
        $this->assertSame(1, NotificationEvent::where('document_id', $doc->id)->count());
        $event = NotificationEvent::where('document_id', $doc->id)->firstOrFail();
        $this->assertSame(2, UserNotification::where('event_id', $event->id)->count());

        // Retry via API -> must reuse the same NotificationEvent and create only the missing 3rd UserNotification
        $this->authenticateAs($this->issuer);
        $this->postJson("/api/v1/documents/{$doc->id}/distributions/{$dist->id}/retry")
            ->assertOk();

        $this->assertSame('delivered', $dist->fresh()->status);
        $this->assertSame(1, NotificationEvent::where('document_id', $doc->id)->count());
        $this->assertSame(3, UserNotification::where('event_id', $event->id)->count());
        $this->assertTrue(UserNotification::where('event_id', $event->id)->where('user_id', $u1->id)->exists());
        $this->assertTrue(UserNotification::where('event_id', $event->id)->where('user_id', $u2->id)->exists());
        $this->assertTrue(UserNotification::where('event_id', $event->id)->where('user_id', $u3->id)->exists());
    }

    public function test_m2_distinct_distributions_get_distinct_events_and_null_idempotency_keys_coexist(): void
    {
        $ccUnit = OrganizationUnit::create([
            'unit_type_id' => $this->receivingUnit->unit_type_id,
            'code'         => 'REM-CC-DISTINCT',
            'name'         => 'Distinct Event CC Unit',
            'active'       => 1,
        ]);
        $this->createUnitUser('cc.distinct@wu.edu.et', $ccUnit, ['documents.view']);

        [$doc, $version] = $this->createDraftDocument($this->standardCategory, $this->internalConf, $this->receivingUnit);
        DocumentRecipient::create([
            'document_id'    => $doc->id,
            'recipient_type' => 'cc',
            'unit_id'        => $ccUnit->id,
            'display_name'   => $ccUnit->name,
            'sort_order'     => 1,
            'added_by'       => $this->issuer->id,
            'added_at'       => now()->format('Y-m-d H:i:s.u'),
        ]);

        $this->authenticateAs($this->issuer);
        $this->postJson("/api/v1/documents/{$doc->id}/versions/{$version->id}/issue")->assertCreated();

        $dists = DocumentDistribution::where('document_version_id', $version->id)->get();
        $this->assertCount(2, $dists);

        $events = NotificationEvent::where('document_id', $doc->id)->orderBy('id')->get();
        $this->assertCount(2, $events);
        $this->assertEqualsCanonicalizing(
            $dists->map(fn ($d) => 'distribution_event_' . $d->id)->all(),
            $events->pluck('idempotency_key')->all()
        );

        // Calling createOrFirst again with the same distribution key returns the existing event (no duplicate)
        $reused = NotificationEvent::createOrFirst(
            ['idempotency_key' => 'distribution_event_' . $dists->first()->id],
            [
                'type_code'   => 'document.distributed',
                'document_id' => $doc->id,
                'actor_id'    => $this->issuer->id,
                'occurred_at' => now()->format('Y-m-d H:i:s.u'),
            ]
        );
        $this->assertSame($events->firstWhere('idempotency_key', 'distribution_event_' . $dists->first()->id)->id, $reused->id);

        // Multiple NULL idempotency_key rows (legacy EmailNotificationService / WorkflowEngineService callers) coexist
        $null1 = NotificationEvent::create([
            'type_code'   => 'workflow.task_assigned',
            'document_id' => $doc->id,
            'actor_id'    => $this->issuer->id,
            'occurred_at' => now()->format('Y-m-d H:i:s.u'),
        ]);
        $null2 = NotificationEvent::create([
            'type_code'   => 'workflow.task_assigned',
            'document_id' => $doc->id,
            'actor_id'    => $this->issuer->id,
            'occurred_at' => now()->format('Y-m-d H:i:s.u'),
        ]);
        $this->assertNotSame($null1->id, $null2->id);
        $this->assertNull($null1->idempotency_key);
        $this->assertNull($null2->idempotency_key);

        // DB unique constraint rejects raw duplicate non-null idempotency_key
        $this->expectException(\Illuminate\Database\UniqueConstraintViolationException::class);
        NotificationEvent::create([
            'type_code'       => 'document.distributed',
            'document_id'     => $doc->id,
            'actor_id'        => $this->issuer->id,
            'occurred_at'     => now()->format('Y-m-d H:i:s.u'),
            'idempotency_key' => 'distribution_event_' . $dists->first()->id,
        ]);
    }

    public function test_h1_certificate_status_allowlist_rejects_untrusted_or_missing_statuses_and_accepts_trusted_valid(): void
    {
        [, $wfVersion, $draft, , , $approveTransition] = $this->createCategoryWorkflowDefinition($this->governedCategory, requiresSignature: true);
        [$doc, $version] = $this->createDraftDocument($this->governedCategory);

        $instance = WorkflowInstance::create([
            'document_version_id' => $version->id,
            'workflow_version_id' => $wfVersion->id,
            'started_by'          => $this->issuer->id,
            'started_at'          => now()->format('Y-m-d H:i:s.u'),
        ]);

        $task = WorkflowTask::create([
            'instance_id'      => $instance->id,
            'state_id'         => $draft->id,
            'assigned_user_id' => $this->issuer->id,
            'created_at'       => now()->format('Y-m-d H:i:s.u'),
            'closed_at'        => now()->format('Y-m-d H:i:s.u'),
        ]);

        WorkflowTaskDecision::create([
            'task_id'    => $task->id,
            'decided_by' => $this->issuer->id,
            'decision'   => 'approve',
            'reason'     => 'Approved',
            'decided_at' => now()->format('Y-m-d H:i:s.u'),
        ]);

        WorkflowEvent::create([
            'instance_id'     => $instance->id,
            'sequence_number' => 1,
            'transition_id'   => $approveTransition->id,
            'actor_id'        => $this->issuer->id,
            'event_kind'      => 'transition',
            'occurred_at'     => now()->format('Y-m-d H:i:s.u'),
            'idempotency_key' => (string) Str::uuid(),
        ]);

        $sigReq = SignatureRequest::create([
            'document_version_id' => $version->id,
            'requested_by'        => $this->issuer->id,
            'signer_id'           => $this->issuer->id,
            'purpose'             => 'Approval Sign-off',
            'requested_at'        => now()->format('Y-m-d H:i:s.u'),
        ]);

        $identity = SigningIdentity::create([
            'user_id'                     => $this->issuer->id,
            'provider_code'               => 'internal',
            'provider_identity_reference' => 'CERT-' . uniqid(),
            'valid_from'                  => now()->subDay()->format('Y-m-d H:i:s.u'),
            'valid_until'                 => now()->addYear()->format('Y-m-d H:i:s.u'),
        ]);

        $fileObj = \App\Models\FileObject::create([
            'storage_disk'      => 'local',
            'storage_key'       => 'test/sig3_' . uniqid() . '.pdf',
            'original_filename' => 'sig3.pdf',
            'detected_mime'     => 'application/pdf',
            'byte_size'         => 1024,
            'sha256'            => hash('sha256', uniqid()),
            'uploaded_by'       => $this->issuer->id,
            'uploaded_at'       => now()->format('Y-m-d H:i:s.u'),
            'scan_status'       => 'clean',
            'scanned_at'        => now()->format('Y-m-d H:i:s.u'),
            'storage_status'    => 'ready',
        ]);

        $signedFileObj = \App\Models\FileObject::create([
            'storage_disk'      => 'local',
            'storage_key'       => 'test/signed3_' . uniqid() . '.pdf',
            'original_filename' => 'signed3.pdf',
            'detected_mime'     => 'application/pdf',
            'byte_size'         => 1024,
            'sha256'            => hash('sha256', uniqid()),
            'uploaded_by'       => $this->issuer->id,
            'uploaded_at'       => now()->format('Y-m-d H:i:s.u'),
            'scan_status'       => 'clean',
            'scanned_at'        => now()->format('Y-m-d H:i:s.u'),
            'storage_status'    => 'ready',
        ]);

        $sig = DigitalSignature::create([
            'request_id'          => $sigReq->id,
            'signing_identity_id' => $identity->id,
            'source_file_id'      => $fileObj->id,
            'signed_file_id'      => $signedFileObj->id,
            'signature_format'    => 'PAdES',
            'signed_at'           => now()->format('Y-m-d H:i:s.u'),
            'verification_status' => 'valid',
            'trust_tier'          => 'institutional',
        ]);

        $this->authenticateAs($this->issuer);

        foreach (['untrusted_ca', 'not_present', 'missing', null] as $badStatus) {
            SignatureVerification::create([
                'signature_id'       => $sig->id,
                'verified_at'        => now()->format('Y-m-d H:i:s.u'),
                'outcome'            => 'valid',
                'certificate_status' => $badStatus,
                'timestamp_status'   => 'valid',
            ]);

            $this->postJson("/api/v1/documents/{$doc->id}/versions/{$version->id}/issue")
                ->assertStatus(422)
                ->assertJsonFragment(['message' => 'Cannot issue document: digital signature verification evidence is missing, invalid, or untrusted.']);
        }

        SignatureVerification::create([
            'signature_id'       => $sig->id,
            'verified_at'        => now()->format('Y-m-d H:i:s.u'),
            'outcome'            => 'valid',
            'certificate_status' => 'trusted_valid',
            'timestamp_status'   => 'valid',
        ]);

        $this->postJson("/api/v1/documents/{$doc->id}/versions/{$version->id}/issue")
            ->assertCreated()
            ->assertJsonPath('success', true);
    }

    public function test_forwarding_authorization_matrix_enforces_scope_membership_clearance_and_status(): void
    {
        [$doc, $version] = $this->createDraftDocument($this->standardCategory, $this->internalConf, $this->receivingUnit);
        [$restrictedDoc, $restrictedVersion] = $this->createDraftDocument($this->standardCategory, $this->restrictedConf, $this->receivingUnit);

        $this->grantPermissionToUser($this->issuer, 'staff.view_sensitive', 'unit', $this->issuingUnit->id);
        $this->authenticateAs($this->issuer);
        $this->postJson("/api/v1/documents/{$doc->id}/versions/{$version->id}/issue")->assertCreated();
        $this->postJson("/api/v1/documents/{$restrictedDoc->id}/versions/{$restrictedVersion->id}/issue")->assertCreated();

        // 1. Global correspondence.forward holder can forward non-confidential doc from receiving unit
        $globalForwarder = User::create([
            'name' => 'Global Forwarder',
            'email' => 'rem.global.fwd@wu.edu.et',
            'password' => bcrypt('Password123!'),
            'status' => 'active',
            'authz_version' => 1,
        ]);
        $this->grantPermissionToUser($globalForwarder, 'documents.view', 'global', null);
        $this->grantPermissionToUser($globalForwarder, 'correspondence.forward', 'global', null);

        $this->authenticateAs($globalForwarder);
        $this->postJson("/api/v1/documents/{$doc->id}/movements", [
            'from_unit_id' => $this->receivingUnit->id,
            'to_unit_id'   => $this->forwardTargetUnit->id,
        ])->assertCreated();

        // Global forwarder WITHOUT staff.view_sensitive cannot forward restricted doc
        $this->postJson("/api/v1/documents/{$restrictedDoc->id}/movements", [
            'from_unit_id' => $this->receivingUnit->id,
            'to_unit_id'   => $this->forwardTargetUnit->id,
        ])->assertForbidden();

        // 4. Future-dated member cannot forward
        $this->authenticateAs($this->futureMember);
        $this->postJson("/api/v1/documents/{$doc->id}/movements", [
            'from_unit_id' => $this->receivingUnit->id,
            'to_unit_id'   => $this->forwardTargetUnit->id,
        ])->assertForbidden();

        // 8. Receiving unit member whose correspondence.forward permission is revoked cannot forward
        $revokedForwarder = $this->createUnitUser('rem.revoked.fwd@wu.edu.et', $this->receivingUnit, [
            'documents.view', 'correspondence.forward',
        ]);
        $forwardPermId = \App\Models\Permission::where('code', 'correspondence.forward')->value('id');
        \App\Models\UserPermission::where('user_id', $revokedForwarder->id)
            ->where('permission_id', $forwardPermId)
            ->delete();
        $revokedForwarder->clearGrantsCache();

        $this->authenticateAs($revokedForwarder);
        $this->postJson("/api/v1/documents/{$doc->id}/movements", [
            'from_unit_id' => $this->receivingUnit->id,
            'to_unit_id'   => $this->forwardTargetUnit->id,
        ])->assertForbidden();

        // 10. Inactive user cannot forward
        $inactiveForwarder = $this->createUnitUser('rem.inactive.fwd@wu.edu.et', $this->receivingUnit, [
            'documents.view', 'correspondence.forward',
        ], status: 'inactive');
        $this->authenticateAs($inactiveForwarder);
        $this->postJson("/api/v1/documents/{$doc->id}/movements", [
            'from_unit_id' => $this->receivingUnit->id,
            'to_unit_id'   => $this->forwardTargetUnit->id,
        ])->assertForbidden();
    }
}
