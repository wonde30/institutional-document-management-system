<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Jobs\DistributeIssuedDocumentJob;
use App\Models\AuditEvent;
use App\Models\Document;
use App\Models\DocumentAssignment;
use App\Models\DocumentDistribution;
use App\Models\DocumentMovement;
use App\Models\DocumentRecipient;
use App\Models\DocumentReleaseEvent;
use App\Models\DocumentVersion;
use App\Models\OrganizationMembership;
use App\Models\OrganizationUnit;
use App\Models\PrimaryMembership;
use App\Models\SignatureRequest;
use App\Models\User;
use App\Models\UserNotification;
use App\Models\WorkflowDefinition;
use App\Models\WorkflowInstance;
use App\Models\WorkflowState;
use App\Models\WorkflowTask;
use App\Models\WorkflowTransition;
use App\Models\WorkflowVersion;
use App\Services\DocumentDistributionService;
use Database\Seeders\BaselineReferenceVocabularySeeder;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class DocumentDistributionEndToEndTest extends TestCase
{
    use DatabaseTransactions;

    protected OrganizationUnit $issuingUnit;
    protected OrganizationUnit $primaryUnit;
    protected OrganizationUnit $ccUnitA;
    protected OrganizationUnit $ccUnitB;
    protected OrganizationUnit $unrelatedUnit;

    protected User $author;
    protected User $issuer;
    protected User $primaryUnitMember;
    protected User $ccUnitAMember;
    protected User $ccUnitBMember;
    protected User $personalCcUser;
    protected User $unauthorizedUser;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(BaselineReferenceVocabularySeeder::class);

        $baseUnit = OrganizationUnit::firstOrFail();
        $unitTypeId = $baseUnit->unit_type_id;

        $this->issuingUnit = OrganizationUnit::create([
            'unit_type_id' => $unitTypeId,
            'code'         => 'DIST-ISSUING',
            'name'         => 'Issuing Directorate',
            'active'       => 1,
        ]);

        $this->primaryUnit = OrganizationUnit::create([
            'unit_type_id' => $unitTypeId,
            'code'         => 'DIST-PRIMARY',
            'name'         => 'Informatics College (Primary)',
            'active'       => 1,
        ]);

        $this->ccUnitA = OrganizationUnit::create([
            'unit_type_id' => $unitTypeId,
            'code'         => 'DIST-CC-A',
            'name'         => 'Registrar Office (CC A)',
            'active'       => 1,
        ]);

        $this->ccUnitB = OrganizationUnit::create([
            'unit_type_id' => $unitTypeId,
            'code'         => 'DIST-CC-B',
            'name'         => 'Quality Assurance Office (CC B)',
            'active'       => 1,
        ]);

        $this->unrelatedUnit = OrganizationUnit::create([
            'unit_type_id' => $unitTypeId,
            'code'         => 'DIST-UNRELATED',
            'name'         => 'Unrelated Campus Unit',
            'active'       => 1,
        ]);

        $this->author = $this->createUnitUser('author.dist@wu.edu.et', 'Author Officer', $this->issuingUnit, [
            'documents.create', 'documents.view', 'documents.update', 'documents.version',
        ]);

        $this->issuer = $this->createUnitUser('issuer.dist@wu.edu.et', 'Issuing Director', $this->issuingUnit, [
            'documents.create', 'documents.view', 'documents.update', 'documents.issue', 'correspondence.dispatch', 'correspondence.forward',
        ]);

        $this->primaryUnitMember = $this->createUnitUser('primary.member@wu.edu.et', 'Primary Unit Member', $this->primaryUnit, [
            'documents.view', 'documents.download', 'correspondence.forward',
        ]);

        $this->ccUnitAMember = $this->createUnitUser('cca.member@wu.edu.et', 'CC Unit A Member', $this->ccUnitA, [
            'documents.view', 'documents.download',
        ]);

        $this->ccUnitBMember = $this->createUnitUser('ccb.member@wu.edu.et', 'CC Unit B Member', $this->ccUnitB, [
            'documents.view', 'documents.download',
        ]);

        $this->personalCcUser = $this->createUnitUser('personal.cc@wu.edu.et', 'Personal CC Staff', $this->unrelatedUnit, [
            'documents.view', 'documents.download',
        ]);

        $this->unauthorizedUser = $this->createUnitUser('unauth.user@wu.edu.et', 'Unauthorized Staff', $this->unrelatedUnit, [
            'documents.view', 'documents.download',
        ]);
    }

    private function createUnitUser(string $email, string $name, OrganizationUnit $unit, array $permissions): User
    {
        $user = User::create([
            'name'          => $name,
            'email'         => $email,
            'password'      => bcrypt('Password123!'),
            'status'        => 'active',
            'authz_version' => 1,
        ]);

        $membership = OrganizationMembership::create([
            'user_id'    => $user->id,
            'unit_id'    => $unit->id,
            'starts_at'  => now()->subDay()->format('Y-m-d H:i:s.u'),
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

    private function createOfficialLetterWithRecipients(bool $submitForApproval = false): array
    {
        $this->authenticateAs($this->author);

        $response = $this->postJson('/api/v1/official-letters', [
            'subject'             => 'Official Distribution Directive 2026',
            'body'                => 'Please implement the updated academic calendar across all departments.',
            'owner_unit_id'       => $this->issuingUnit->id,
            'submit_for_approval' => $submitForApproval,
            'recipients'          => [
                [
                    'recipient_type' => 'to',
                    'unit_id'        => $this->primaryUnit->id,
                    'display_name'   => $this->primaryUnit->name,
                ],
                [
                    'recipient_type' => 'cc',
                    'unit_id'        => $this->ccUnitA->id,
                    'display_name'   => $this->ccUnitA->name,
                ],
                [
                    'recipient_type' => 'cc',
                    'unit_id'        => $this->ccUnitB->id,
                    'display_name'   => $this->ccUnitB->name,
                ],
                [
                    'recipient_type' => 'cc',
                    'user_id'        => $this->personalCcUser->id,
                    'display_name'   => $this->personalCcUser->name,
                ],
            ],
        ]);

        $response->assertCreated();
        $docId = (int) $response->json('data.id');
        $doc = Document::with('versions')->findOrFail($docId);
        $version = $doc->versions->firstOrFail();

        return [$doc, $version];
    }

    public function test_01_prepared_draft_does_not_distribute_documents(): void
    {
        [$doc, $version] = $this->createOfficialLetterWithRecipients(false);

        $this->assertDatabaseCount('document_recipients', 4);
        $this->assertDatabaseMissing('document_release_events', ['document_version_id' => $version->id]);
        $this->assertDatabaseMissing('document_distributions', ['document_version_id' => $version->id]);

        // Recipient cannot access unissued draft
        $this->authenticateAs($this->primaryUnitMember);
        $this->getJson("/api/v1/documents/{$doc->id}")->assertForbidden();
    }

    public function test_02_incomplete_approval_workflow_and_unsigned_signature_request_block_issuance(): void
    {
        [$doc, $version] = $this->createOfficialLetterWithRecipients(false);

        // Create an open workflow instance & task on this version
        $def = WorkflowDefinition::create([
            'code'        => 'test_dist_wf_' . uniqid(),
            'name'        => 'Test Distribution Workflow',
            'description' => 'Test',
            'active'      => 1,
        ]);
        $wfVersion = WorkflowVersion::create([
            'definition_id'  => $def->id,
            'version_number' => 1,
            'published_at'   => now()->format('Y-m-d H:i:s.u'),
            'created_by'     => $this->author->id,
            'created_at'     => now()->format('Y-m-d H:i:s.u'),
        ]);
        $state = WorkflowState::create([
            'workflow_version_id' => $wfVersion->id,
            'code'                => 'pending_review',
            'name'                => 'Pending Review',
            'is_initial'          => 1,
            'is_terminal'         => 0,
        ]);
        $instance = WorkflowInstance::create([
            'document_version_id' => $version->id,
            'workflow_version_id' => $wfVersion->id,
            'started_by'          => $this->author->id,
            'started_at'          => now()->format('Y-m-d H:i:s.u'),
        ]);
        $task = WorkflowTask::create([
            'instance_id'      => $instance->id,
            'state_id'         => $state->id,
            'assigned_user_id' => $this->issuer->id,
            'created_at'       => now()->format('Y-m-d H:i:s.u'),
        ]);

        // Attempt issuance while workflow task is open -> 422
        $this->authenticateAs($this->issuer);
        $this->postJson("/api/v1/documents/{$doc->id}/versions/{$version->id}/issue")
            ->assertStatus(422)
            ->assertJsonFragment(['message' => 'Cannot issue document: the approval workflow is still incomplete (open tasks remain).']);

        $this->assertDatabaseMissing('document_distributions', ['document_version_id' => $version->id]);

        // Close task without terminal approval -> still blocked (closed tasks alone do not prove approval)
        $task->update(['closed_at' => now()->format('Y-m-d H:i:s.u')]);

        $this->postJson("/api/v1/documents/{$doc->id}/versions/{$version->id}/issue")
            ->assertStatus(422)
            ->assertJsonFragment(['message' => 'Cannot issue document: the approval workflow has not reached an approved terminal state.']);

        // Transition workflow to approved terminal state, then add an unsigned SignatureRequest -> blocked by signature gate
        $approvedState = WorkflowState::create([
            'workflow_version_id' => $wfVersion->id,
            'code'                => 'approved',
            'name'                => 'Approved',
            'is_initial'          => 0,
            'is_terminal'         => 1,
        ]);
        $permId = DB::table('permissions')->where('code', 'workflow.approve')->value('id') ?? 1;
        $transition = WorkflowTransition::create([
            'from_state_id' => $state->id,
            'to_state_id'   => $approvedState->id,
            'action_code'   => 'approve',
            'permission_id' => $permId,
        ]);
        \App\Models\WorkflowTaskDecision::create([
            'task_id'    => $task->id,
            'decided_by' => $this->issuer->id,
            'decision'   => 'approve',
            'reason'     => 'Approved',
            'decided_at' => now()->format('Y-m-d H:i:s.u'),
        ]);
        \App\Models\WorkflowEvent::create([
            'instance_id'     => $instance->id,
            'sequence_number' => 1,
            'transition_id'   => $transition->id,
            'actor_id'        => $this->issuer->id,
            'event_kind'      => 'transition',
            'occurred_at'     => now()->format('Y-m-d H:i:s.u'),
            'idempotency_key' => (string) \Illuminate\Support\Str::uuid(),
        ]);

        SignatureRequest::create([
            'document_version_id' => $version->id,
            'requested_by'        => $this->author->id,
            'signer_id'           => $this->issuer->id,
            'purpose'             => 'Official Issuance Sign-off',
            'requested_at'        => now()->format('Y-m-d H:i:s.u'),
        ]);

        $this->postJson("/api/v1/documents/{$doc->id}/versions/{$version->id}/issue")
            ->assertStatus(422)
            ->assertJsonFragment(['message' => 'Cannot issue document: required digital signatures are still pending.']);
    }

    public function test_03_to_09_end_to_end_issuance_distribution_inboxes_read_tracking_and_rbac(): void
    {
        [$doc, $version] = $this->createOfficialLetterWithRecipients(false);

        $this->authenticateAs($this->issuer);
        $issueRes = $this->postJson("/api/v1/documents/{$doc->id}/versions/{$version->id}/issue", [
            'reason' => 'Approved for institutional release',
        ]);

        $issueRes->assertCreated()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.distribution_count', 4);

        // 3 & 4 & 5: Primary + all CC recipients received separate delivery records
        $distributions = DocumentDistribution::where('document_version_id', $version->id)->get();
        $this->assertCount(4, $distributions);
        $this->assertCount(1, $distributions->where('distribution_type', 'to'));
        $this->assertCount(3, $distributions->where('distribution_type', 'cc'));

        // Queue sync driver executes DistributeIssuedDocumentJob -> status = delivered
        foreach ($distributions as $dist) {
            $this->assertSame('delivered', $dist->status);
            $this->assertNotNull($dist->delivered_at);
            // Must NOT be marked read merely because notification was sent
            $this->assertNull($dist->read_at);
        }

        // 8: CC recipients must NOT automatically become workflow approvers or assignments
        $this->assertSame(0, WorkflowTask::where('assigned_user_id', $this->personalCcUser->id)->count());
        $this->assertSame(0, WorkflowTask::where('assigned_unit_id', $this->ccUnitA->id)->count());
        $this->assertSame(0, DocumentAssignment::where('document_id', $doc->id)->count());

        // 6: Unit recipients see document in Unit Inbox
        $this->authenticateAs($this->ccUnitAMember);
        $unitInbox = $this->getJson('/api/v1/documents/inbox?scope=unit');
        $unitInbox->assertOk();
        $this->assertCount(1, $unitInbox->json('data'));
        $this->assertSame($doc->id, $unitInbox->json('data.0.document.id'));
        $this->assertSame('cc', $unitInbox->json('data.0.distribution_type'));

        // 7: Individual recipient sees document in Personal Inbox
        $this->authenticateAs($this->personalCcUser);
        $personalInbox = $this->getJson('/api/v1/documents/inbox?scope=personal');
        $personalInbox->assertOk();
        $this->assertCount(1, $personalInbox->json('data'));
        $this->assertSame($doc->id, $personalInbox->json('data.0.document.id'));

        // Read tracking: opening the document marks it 'read'
        $this->getJson("/api/v1/documents/{$doc->id}")->assertOk();
        $personalDist = DocumentDistribution::where('document_version_id', $version->id)
            ->whereHas('party', fn ($q) => $q->where('user_id', $this->personalCcUser->id))
            ->firstOrFail();
        $this->assertSame('read', $personalDist->status);
        $this->assertNotNull($personalDist->read_at);

        // Acknowledge receipt
        $this->postJson("/api/v1/documents/{$doc->id}/distributions/{$personalDist->id}/acknowledge")
            ->assertOk()
            ->assertJsonPath('data.status', 'acknowledged');

        // 9: Unauthorized user cannot access the document or distributions
        $this->authenticateAs($this->unauthorizedUser);
        $this->getJson("/api/v1/documents/{$doc->id}")->assertForbidden();
        $this->getJson("/api/v1/documents/{$doc->id}/distributions")->assertForbidden();
        $unauthInbox = $this->getJson('/api/v1/documents/inbox');
        $unauthInbox->assertOk();
        $this->assertCount(0, $unauthInbox->json('data'));
    }

    public function test_10_forwarding_creates_institutional_movement_preserving_history(): void
    {
        [$doc, $version] = $this->createOfficialLetterWithRecipients(false);

        $this->authenticateAs($this->issuer);
        $this->postJson("/api/v1/documents/{$doc->id}/versions/{$version->id}/issue")->assertCreated();

        // Issuing unit forwards the issued document to another unit via DocumentMovement
        $this->authenticateAs($this->issuer);
        $moveRes = $this->postJson("/api/v1/documents/{$doc->id}/movements", [
            'from_unit_id' => $this->issuingUnit->id,
            'to_unit_id'   => $this->unrelatedUnit->id,
            'instruction'  => 'For departmental implementation',
        ]);

        $moveRes->assertCreated();
        $this->assertDatabaseHas('document_movements', [
            'document_id'  => $doc->id,
            'from_unit_id' => $this->issuingUnit->id,
            'to_unit_id'   => $this->unrelatedUnit->id,
        ]);

        // Distribution history remains intact alongside movement
        $this->assertCount(4, DocumentDistribution::where('document_version_id', $version->id)->get());
    }

    public function test_11_and_12_duplicate_issuance_and_queue_retries_are_idempotent(): void
    {
        [$doc, $version] = $this->createOfficialLetterWithRecipients(false);

        $this->authenticateAs($this->issuer);
        $this->postJson("/api/v1/documents/{$doc->id}/versions/{$version->id}/issue")->assertCreated();

        // Second issuance call via API -> rejected 422, no duplicate distributions
        $this->postJson("/api/v1/documents/{$doc->id}/versions/{$version->id}/issue")->assertStatus(422);

        // Direct service call (simulating duplicate event) -> idempotent no-op
        app(DocumentDistributionService::class)->issueDocument($version, $this->issuer);

        $distributions = DocumentDistribution::where('document_version_id', $version->id)->get();
        $this->assertCount(4, $distributions);

        // Simulate queue job retry on an already-delivered distribution
        $notifCountBefore = UserNotification::count();
        $firstDist = $distributions->first();
        (new DistributeIssuedDocumentJob($firstDist->id, $version->id, $this->issuer->id))
            ->handle(app(DocumentDistributionService::class));

        $this->assertSame($notifCountBefore, UserNotification::count());
        $this->assertCount(4, DocumentDistribution::where('document_version_id', $version->id)->get());
    }

    public function test_13_revised_version_does_not_replace_previously_issued_version(): void
    {
        [$doc, $v1] = $this->createOfficialLetterWithRecipients(false);

        $this->authenticateAs($this->issuer);
        $this->postJson("/api/v1/documents/{$doc->id}/versions/{$v1->id}/issue")->assertCreated();

        // Create v2 directly on the document
        $v2 = DocumentVersion::create([
            'document_id'    => $doc->id,
            'version_number' => 2,
            'created_by'     => $this->author->id,
            'change_note'    => 'Revised addendum',
            'created_at'     => now()->format('Y-m-d H:i:s.u'),
        ]);

        // v1 distributions remain untouched and bound to v1
        $this->assertCount(4, DocumentDistribution::where('document_version_id', $v1->id)->get());
        $this->assertCount(0, DocumentDistribution::where('document_version_id', $v2->id)->get());

        // Attempting to issue a superseded draft (e.g. unissued v1 when v2 exists) is blocked
        [$doc2, $doc2v1] = $this->createOfficialLetterWithRecipients(false);
        DocumentVersion::create([
            'document_id'    => $doc2->id,
            'version_number' => 2,
            'created_by'     => $this->author->id,
            'change_note'    => 'Superseding v2',
            'created_at'     => now()->format('Y-m-d H:i:s.u'),
        ]);

        $this->authenticateAs($this->issuer);
        $this->postJson("/api/v1/documents/{$doc2->id}/versions/{$doc2v1->id}/issue")
            ->assertStatus(422)
            ->assertJsonFragment(['message' => 'Cannot issue a superseded document version. Please issue the latest version.']);
    }

    public function test_14_and_15_failed_delivery_retry_and_audit_history(): void
    {
        [$doc, $version] = $this->createOfficialLetterWithRecipients(false);

        $this->authenticateAs($this->issuer);
        $this->postJson("/api/v1/documents/{$doc->id}/versions/{$version->id}/issue")->assertCreated();

        $dist = DocumentDistribution::where('document_version_id', $version->id)->firstOrFail();
        $dist->markFailed('Simulated transient mail/queue outage');
        $this->assertSame('failed', $dist->fresh()->status);

        // Retry failed distribution via API
        $this->postJson("/api/v1/documents/{$doc->id}/distributions/{$dist->id}/retry")
            ->assertOk()
            ->assertJsonPath('success', true);

        $this->assertSame('delivered', $dist->fresh()->status);

        // Verify audit history
        $this->assertTrue(
            AuditEvent::where('target_type', 'document')
                ->where('target_id', (string) $doc->id)
                ->where('action', 'document.issued')
                ->exists()
        );
        $this->assertTrue(
            AuditEvent::where('target_type', 'document_distribution')
                ->where('target_id', (string) $dist->id)
                ->where('action', 'document.distributed')
                ->exists()
        );
        $this->assertTrue(
            AuditEvent::where('target_type', 'document_distribution')
                ->where('target_id', (string) $dist->id)
                ->where('action', 'document.distribution_retry')
                ->exists()
        );
    }

    public function test_invalid_or_inactive_recipient_is_rejected(): void
    {
        $inactiveUser = User::create([
            'name'          => 'Inactive Staff',
            'email'         => 'inactive.dist@wu.edu.et',
            'password'      => bcrypt('Password123!'),
            'status'        => 'inactive',
            'authz_version' => 1,
        ]);

        $this->authenticateAs($this->author);
        $res = $this->postJson('/api/v1/official-letters', [
            'subject'       => 'Invalid Recipient Test',
            'body'          => 'Body text',
            'owner_unit_id' => $this->issuingUnit->id,
            'recipients'    => [
                [
                    'recipient_type' => 'cc',
                    'user_id'        => $inactiveUser->id,
                    'display_name'   => $inactiveUser->name,
                ],
            ],
        ]);

        $res->assertStatus(422);
    }
}
