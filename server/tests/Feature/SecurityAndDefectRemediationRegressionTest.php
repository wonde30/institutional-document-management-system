<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\ConfidentialityLevel;
use App\Models\Correspondence;
use App\Models\CorrespondenceType;
use App\Models\Document;
use App\Models\DocumentCategory;
use App\Models\DocumentMovement;
use App\Models\DocumentTextExtraction;
use App\Models\DocumentVersion;
use App\Models\FileObject;
use App\Models\OfficeProcedureVersion;
use App\Models\OrganizationUnit;
use App\Models\Permission;
use App\Models\Priority;
use App\Models\UnitType;
use App\Models\User;
use App\Models\VersionFile;
use App\Models\WorkflowDefinition;
use App\Models\WorkflowInstance;
use App\Models\WorkflowState;
use App\Models\WorkflowTask;
use App\Models\WorkflowTaskParticipant;
use App\Models\WorkflowTransition;
use App\Models\WorkflowVersion;
use Database\Seeders\BaselineReferenceVocabularySeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

class SecurityAndDefectRemediationRegressionTest extends TestCase
{
    use RefreshDatabase;

    protected OrganizationUnit $unitA;
    protected OrganizationUnit $unitB;
    protected DocumentCategory $category;
    protected ConfidentialityLevel $internalConf;
    protected ConfidentialityLevel $confidentialConf;
    protected User $superAdmin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(BaselineReferenceVocabularySeeder::class);

        $this->superAdmin = User::where('email', 'admin@wu.edu.et')->firstOrFail();
        $this->unitA = OrganizationUnit::firstOrFail();
        $unitType = UnitType::firstOrFail();
        $this->unitB = OrganizationUnit::where('id', '!=', $this->unitA->id)->first()
            ?? OrganizationUnit::create([
                'parent_id' => $this->unitA->id,
                'unit_type_id' => $unitType->id,
                'code' => 'REG_UNIT_B_' . Str::random(4),
                'name' => 'Regression Test Unit B',
                'active' => 1,
            ]);

        $this->category = DocumentCategory::firstOrFail();
        $this->internalConf = ConfidentialityLevel::where('code', 'internal')->firstOrFail();
        $this->confidentialConf = ConfidentialityLevel::where('code', 'confidential')->firstOrFail();
    }

    public function test_navigation_includes_inbox_and_gates_reference_data_on_system_configure(): void
    {
        $officer = User::factory()->create(['status' => 'active', 'authz_version' => 1]);
        $this->grantPermissionToUser($officer, 'documents.view', 'unit', $this->unitA->id);
        $this->grantPermissionToUser($officer, 'roles.view', 'global');

        $this->authenticateAs($officer);
        $res = $this->getJson('/api/v1/navigation');
        $res->assertOk();

        $items = collect($res->json('data'))->flatMap(fn ($s) => $s['items'] ?? []);
        $paths = $items->pluck('to')->all();

        $this->assertContains('/inbox', $paths);
        $this->assertNotContains('/admin/reference-data', $paths);

        $this->authenticateAs($this->superAdmin);
        $adminRes = $this->getJson('/api/v1/navigation');
        $adminRes->assertOk();
        $adminPaths = collect($adminRes->json('data'))->flatMap(fn ($s) => $s['items'] ?? [])->pluck('to')->all();
        $this->assertContains('/admin/reference-data', $adminPaths);
    }

    public function test_correspondence_routes_fail_closed_with_404_and_enforce_confidentiality_and_movement_ownership(): void
    {
        $corrOfficer = User::factory()->create(['status' => 'active', 'authz_version' => 1]);
        $this->grantPermissionToUser($corrOfficer, 'correspondence.view', 'unit', $this->unitA->id);
        $this->grantPermissionToUser($corrOfficer, 'correspondence.register', 'unit', $this->unitA->id);
        $this->grantPermissionToUser($corrOfficer, 'correspondence.forward', 'unit', $this->unitA->id);

        $otherDoc = Document::create([
            'reference_number' => 'WU/DOC/OTHER/' . Str::random(6),
            'title' => 'Other Doc',
            'category_id' => $this->category->id,
            'confidentiality_id' => $this->internalConf->id,
            'owner_unit_id' => $this->unitA->id,
            'created_by' => $this->superAdmin->id,
            'lifecycle' => 'active',
            'document_date' => now()->toDateString(),
            'registered_at' => now(),
        ]);
        $foreignMovement = DocumentMovement::create([
            'document_id' => $otherDoc->id,
            'from_unit_id' => $this->unitB->id,
            'to_unit_id' => $this->unitA->id,
            'sent_by' => $this->superAdmin->id,
            'sent_at' => now(),
            'instruction' => 'Foreign movement',
            'idempotency_key' => 'FOREIGN-' . Str::random(8),
        ]);

        $secretDoc = Document::create([
            'reference_number' => 'WU/DOC/CONF/' . Str::random(6),
            'title' => 'High Confidentiality Letter',
            'category_id' => $this->category->id,
            'confidentiality_id' => $this->confidentialConf->id,
            'owner_unit_id' => $this->unitA->id,
            'created_by' => $this->superAdmin->id,
            'lifecycle' => 'active',
            'document_date' => now()->toDateString(),
            'registered_at' => now(),
        ]);
        $corr = Correspondence::create([
            'document_id' => $secretDoc->id,
            'type_id' => CorrespondenceType::first()->id,
            'priority_id' => Priority::first()->id,
            'purpose_code' => 'directive',
            'correspondence_date' => now()->toDateString(),
            'registered_by' => $this->superAdmin->id,
            'registered_at' => now(),
        ]);

        $this->authenticateAs($corrOfficer);

        // Non-existent correspondence ID returns 404
        $this->getJson('/api/v1/correspondences/99999999')->assertStatus(404);

        // Confidential correspondence blocked without staff.view_sensitive
        $this->getJson("/api/v1/correspondences/{$corr->id}")->assertStatus(403);

        // Cross-document movement ID cannot be acknowledged under another correspondence
        $this->postJson("/api/v1/correspondences/{$corr->id}/acknowledge/{$foreignMovement->id}")->assertStatus(404);
    }

    public function test_correspondence_store_without_first_receiving_unit_on_via_registry_returns_422_not_500(): void
    {
        $officer = User::factory()->create(['status' => 'active', 'authz_version' => 1]);
        $this->grantPermissionToUser($officer, 'correspondence.register', 'unit', $this->unitA->id);

        $incomingType = CorrespondenceType::where('code', 'incoming')->first() ?? CorrespondenceType::first();
        OfficeProcedureVersion::create([
            'unit_id' => $this->unitA->id,
            'correspondence_type_id' => $incomingType->id,
            'purpose_code' => 'general',
            'version_number' => 99,
            'receipt_mode' => 'via_registry',
            'registry_unit_id' => $this->unitB->id,
            'issue_mode' => 'direct',
            'confirmation_source' => 'Regression Test Policy',
            'confirmed_by' => $this->superAdmin->id,
            'confirmed_at' => now(),
            'effective_from' => now()->toDateString(),
        ]);

        $this->authenticateAs($officer);

        $res = $this->postJson('/api/v1/correspondences', [
            'title' => 'Missing Receiving Unit Under Registry Policy',
            'category_id' => $this->category->id,
            'confidentiality_id' => $this->internalConf->id,
            'owner_unit_id' => $this->unitA->id,
            'type_id' => $incomingType->id,
            'priority_id' => Priority::first()->id,
            'purpose_code' => 'general',
            'correspondence_date' => now()->toDateString(),
        ]);

        $res->assertStatus(422);
    }

    public function test_correspondence_assign_validates_active_target_creates_event_and_participant(): void
    {
        $officer = User::factory()->create(['status' => 'active', 'authz_version' => 1]);
        $this->grantPermissionToUser($officer, 'correspondence.assign', 'unit', $this->unitA->id);

        $inactiveUser = User::factory()->create(['status' => 'inactive', 'authz_version' => 1]);
        $activeAssignee = User::factory()->create(['status' => 'active', 'authz_version' => 1]);

        $doc = Document::create([
            'reference_number' => 'WU/DOC/ASSGN/' . Str::random(6),
            'title' => 'Assignable Correspondence',
            'category_id' => $this->category->id,
            'confidentiality_id' => $this->internalConf->id,
            'owner_unit_id' => $this->unitA->id,
            'created_by' => $officer->id,
            'lifecycle' => 'active',
            'document_date' => now()->toDateString(),
            'registered_at' => now(),
        ]);
        $corr = Correspondence::create([
            'document_id' => $doc->id,
            'type_id' => CorrespondenceType::first()->id,
            'priority_id' => Priority::first()->id,
            'purpose_code' => 'directive',
            'correspondence_date' => now()->toDateString(),
            'registered_by' => $officer->id,
            'registered_at' => now(),
        ]);

        $this->authenticateAs($officer);

        $this->postJson("/api/v1/correspondences/{$corr->id}/assignments", [
            'assigned_user_id' => $inactiveUser->id,
            'assigned_unit_id' => $this->unitA->id,
            'instruction' => 'Should fail for inactive user',
        ])->assertStatus(422);

        $okRes = $this->postJson("/api/v1/correspondences/{$corr->id}/assignments", [
            'assigned_user_id' => $activeAssignee->id,
            'assigned_unit_id' => $this->unitA->id,
            'instruction' => 'Execute correspondence response',
        ]);
        $okRes->assertStatus(201);
        $assignmentId = $okRes->json('data.id');

        $this->assertDatabaseHas('assignment_events', [
            'assignment_id' => $assignmentId,
            'action' => 'assigned',
        ]);
        $this->assertDatabaseHas('assignment_participants', [
            'assignment_id' => $assignmentId,
            'user_id' => $activeAssignee->id,
            'role_code' => 'lead',
        ]);
    }

    public function test_quorum_return_votes_and_confidentiality_and_cross_unit_delegation_in_workflows(): void
    {
        $reviewer1 = User::factory()->create(['status' => 'active', 'authz_version' => 1]);
        $reviewer2 = User::factory()->create(['status' => 'active', 'authz_version' => 1]);
        $delegateInUnitB = User::factory()->create(['status' => 'active', 'authz_version' => 1]);

        $this->grantPermissionToUser($reviewer1, 'workflow.review', 'unit', $this->unitA->id);
        $this->grantPermissionToUser($reviewer1, 'workflow.view', 'unit', $this->unitA->id);
        $this->grantPermissionToUser($reviewer2, 'workflow.review', 'unit', $this->unitA->id);
        $this->grantPermissionToUser($delegateInUnitB, 'workflow.review', 'unit', $this->unitB->id);

        $doc = Document::create([
            'reference_number' => 'WU/DOC/QRM/' . Str::random(6),
            'title' => 'Quorum Return Test',
            'category_id' => $this->category->id,
            'confidentiality_id' => $this->internalConf->id,
            'owner_unit_id' => $this->unitA->id,
            'created_by' => $this->superAdmin->id,
            'lifecycle' => 'active',
            'document_date' => now()->toDateString(),
            'registered_at' => now(),
        ]);
        $ver = DocumentVersion::create([
            'document_id' => $doc->id,
            'version_number' => 1,
            'created_by' => $this->superAdmin->id,
        ]);

        $def = WorkflowDefinition::create(['code' => 'WF_QRM_' . uniqid(), 'name' => 'Quorum Flow', 'active' => 1]);
        $wfVer = WorkflowVersion::create([
            'definition_id' => $def->id,
            'version_number' => 1,
            'status' => 'published',
            'created_by' => $this->superAdmin->id,
            'created_at' => now(),
        ]);
        $stStart = WorkflowState::create(['workflow_version_id' => $wfVer->id, 'code' => 'start', 'name' => 'Start', 'is_initial' => 1, 'is_terminal' => 0]);
        $stReturned = WorkflowState::create(['workflow_version_id' => $wfVer->id, 'code' => 'returned', 'name' => 'Returned', 'is_initial' => 0, 'is_terminal' => 1]);
        $perm = Permission::where('code', 'workflow.review')->firstOrFail();

        WorkflowTransition::create([
            'from_state_id' => $stStart->id,
            'to_state_id' => $stReturned->id,
            'action_code' => 'return',
            'permission_id' => $perm->id,
            'approval_policy' => 'quorum',
            'quorum_count' => 2,
            'prohibit_self_approval' => 0,
        ]);

        $inst = WorkflowInstance::create([
            'workflow_version_id' => $wfVer->id,
            'document_version_id' => $ver->id,
            'current_state_id' => $stStart->id,
            'status' => 'running',
            'started_by' => $this->superAdmin->id,
            'started_at' => now(),
        ]);
        $task = WorkflowTask::create([
            'instance_id' => $inst->id,
            'state_id' => $stStart->id,
            'assigned_user_id' => $reviewer1->id,
            'assigned_unit_id' => $this->unitA->id,
            'created_at' => now(),
        ]);
        WorkflowTaskParticipant::create(['task_id' => $task->id, 'user_id' => $reviewer1->id, 'participation_role' => 'reviewer', 'status' => 'pending']);
        WorkflowTaskParticipant::create(['task_id' => $task->id, 'user_id' => $reviewer2->id, 'participation_role' => 'reviewer', 'status' => 'pending']);

        // Delegate reviewer1's task across units to unit B active delegate
        $this->authenticateAs($reviewer1);
        $this->postJson("/api/v1/workflows/tasks/{$task->id}/delegate", [
            'target_user_id' => $delegateInUnitB->id,
            'reason' => 'Unit B domain review',
        ])->assertOk();

        // Cross-unit delegate submits return vote -> pending_consensus
        $this->authenticateAs($delegateInUnitB);
        $v1 = $this->postJson("/api/v1/workflows/tasks/{$task->id}/decide", [
            'decision' => 'return',
            'reason' => 'Needs annex formatting',
        ]);
        $v1->assertStatus(202)->assertJsonPath('data.status', 'pending_consensus');

        // Reviewer 2 also votes return -> must transition via 'return' to stReturned (NOT reject!)
        $this->authenticateAs($reviewer2);
        $v2 = $this->postJson("/api/v1/workflows/tasks/{$task->id}/decide", [
            'decision' => 'return',
            'reason' => 'Confirm return for revision',
        ]);
        $v2->assertOk()->assertJsonPath('data.status', 'completed');
        $this->assertNotNull($task->fresh()->closed_at);
        $this->assertDatabaseHas('workflow_task_decisions', [
            'task_id' => $task->id,
            'decision' => 'return',
        ]);
        $retTransition = WorkflowTransition::where('from_state_id', $stStart->id)->where('to_state_id', $stReturned->id)->firstOrFail();
        $this->assertDatabaseHas('workflow_events', [
            'instance_id' => $inst->id,
            'transition_id' => $retTransition->id,
        ]);

        // High-confidentiality task must be filtered from workflow task list & blocked from decide without clearance
        $secretDoc = Document::create([
            'reference_number' => 'WU/DOC/WCONF/' . Str::random(6),
            'title' => 'Secret Task Doc',
            'category_id' => $this->category->id,
            'confidentiality_id' => $this->confidentialConf->id,
            'owner_unit_id' => $this->unitA->id,
            'created_by' => $this->superAdmin->id,
            'lifecycle' => 'active',
            'document_date' => now()->toDateString(),
            'registered_at' => now(),
        ]);
        $secretVer = DocumentVersion::create(['document_id' => $secretDoc->id, 'version_number' => 1, 'created_by' => $this->superAdmin->id]);
        $secretInst = WorkflowInstance::create([
            'workflow_version_id' => $wfVer->id,
            'document_version_id' => $secretVer->id,
            'current_state_id' => $stStart->id,
            'status' => 'running',
            'started_by' => $this->superAdmin->id,
            'started_at' => now(),
        ]);
        $secretTask = WorkflowTask::create([
            'instance_id' => $secretInst->id,
            'state_id' => $stStart->id,
            'assigned_unit_id' => $this->unitA->id,
            'created_at' => now(),
        ]);

        $this->authenticateAs($reviewer1);
        $listRes = $this->getJson('/api/v1/workflows/tasks?scope=office');
        $listRes->assertOk();
        $ids = collect($listRes->json('data'))->pluck('id')->all();
        $this->assertNotContains($secretTask->id, $ids);
        $this->postJson("/api/v1/workflows/tasks/{$secretTask->id}/decide", ['decision' => 'approve'])->assertStatus(403);
    }

    public function test_ocr_status_contract_and_failed_sync_process_status(): void
    {
        $officer = User::factory()->create(['status' => 'active', 'authz_version' => 1]);
        $this->grantPermissionToUser($officer, 'documents.view', 'unit', $this->unitA->id);
        $this->grantPermissionToUser($officer, 'documents.version', 'unit', $this->unitA->id);

        $this->authenticateAs($officer);

        $statusRes = $this->getJson('/api/v1/ocr/status');
        $statusRes->assertOk()->assertJsonStructure([
            'success',
            'data' => [
                'is_available',
                'tesseract_installed',
                'binary_path',
                'tesseract_path',
                'supported_languages',
                'languages_supported',
                'models_configured' => ['eng', 'amh'],
            ],
        ]);

        // Process OCR on a missing file in sync mode must fail closed with success=false and 422
        $doc = Document::create([
            'reference_number' => 'WU/DOC/OCR/' . Str::random(6),
            'title' => 'OCR Fail Test Doc',
            'category_id' => $this->category->id,
            'confidentiality_id' => $this->internalConf->id,
            'owner_unit_id' => $this->unitA->id,
            'created_by' => $officer->id,
            'lifecycle' => 'active',
            'document_date' => now()->toDateString(),
            'registered_at' => now(),
        ]);
        $ver = DocumentVersion::create(['document_id' => $doc->id, 'version_number' => 1, 'created_by' => $officer->id]);
        $file = FileObject::create([
            'storage_disk' => 'local',
            'storage_key' => 'documents/nonexistent-' . Str::random(8) . '.pdf',
            'original_filename' => 'missing.pdf',
            'detected_mime' => 'application/pdf',
            'byte_size' => 123,
            'sha256' => hash('sha256', 'missing'),
            'uploaded_by' => $officer->id,
            'uploaded_at' => now(),
            'scan_status' => 'clean',
            'storage_status' => 'ready',
        ]);
        VersionFile::create([
            'document_version_id' => $ver->id,
            'file_object_id' => $file->id,
            'purpose' => 'primary',
            'display_order' => 1,
        ]);

        $procRes = $this->postJson("/api/v1/documents/{$doc->id}/versions/{$ver->id}/extractions/process", [
            'sync' => true,
        ]);
        $procRes->assertStatus(202)
            ->assertJsonPath('success', false)
            ->assertJsonPath('data.processing_status', 'failed');
    }

    public function test_global_search_punctuation_term_does_not_match_unrelated_ocr_documents(): void
    {
        $officer = User::factory()->create(['status' => 'active', 'authz_version' => 1]);
        $this->grantPermissionToUser($officer, 'documents.view', 'unit', $this->unitA->id);

        $doc = Document::create([
            'reference_number' => 'WU/DOC/SRCH/' . Str::random(6),
            'title' => 'Curriculum Senate Report',
            'summary' => 'Academic quality assurance',
            'category_id' => $this->category->id,
            'confidentiality_id' => $this->internalConf->id,
            'owner_unit_id' => $this->unitA->id,
            'created_by' => $officer->id,
            'lifecycle' => 'active',
            'document_date' => now()->toDateString(),
            'registered_at' => now(),
        ]);
        $ver = DocumentVersion::create(['document_id' => $doc->id, 'version_number' => 1, 'created_by' => $officer->id]);
        $file = FileObject::create([
            'storage_disk' => 'local',
            'storage_key' => 'documents/srch-' . Str::random(8) . '.pdf',
            'original_filename' => 'srch.pdf',
            'detected_mime' => 'application/pdf',
            'byte_size' => 100,
            'sha256' => hash('sha256', 'srch'),
            'uploaded_by' => $officer->id,
            'uploaded_at' => now(),
            'scan_status' => 'clean',
            'storage_status' => 'ready',
        ]);
        DocumentTextExtraction::create([
            'document_version_id' => $ver->id,
            'file_object_id' => $file->id,
            'raw_text' => 'Totally unrelated academic text',
            'searchable_text' => 'totally unrelated academic text',
            'processing_status' => 'completed',
            'ocr_engine' => 'tesseract',
            'extracted_at' => now(),
        ]);

        $this->authenticateAs($officer);

        $res = $this->getJson('/api/v1/search/documents?q=' . urlencode('፡፡...'));
        $res->assertOk();
        $returnedIds = collect($res->json('data'))->pluck('id')->all();
        $this->assertNotContains($doc->id, $returnedIds);
    }

    public function test_official_letter_preview_derives_structured_recipients_when_display_name_omitted(): void
    {
        $officer = User::factory()->create(['status' => 'active', 'authz_version' => 1]);
        $this->grantPermissionToUser($officer, 'documents.create', 'unit', $this->unitA->id);

        $this->authenticateAs($officer);

        $res = $this->postJson('/api/v1/official-letters/preview', [
            'subject' => 'Structured Recipient Derivation',
            'body' => 'Official test body paragraph.',
            'recipients' => [
                ['recipient_type' => 'to', 'unit_id' => $this->unitB->id],
                ['recipient_type' => 'cc', 'unit_id' => $this->unitA->id],
            ],
        ]);
        $res->assertOk();
        $pdf = base64_decode((string) $res->json('data.pdf_base64'), true);
        $this->assertIsString($pdf);
        $this->assertStringStartsWith('%PDF-', $pdf);
    }

    public function test_due_dates_command_runs_cleanly_under_carbon_3(): void
    {
        $this->artisan('dms:check-due-dates --dry-run')->assertExitCode(0);
    }
}
