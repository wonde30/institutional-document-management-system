<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Jobs\DistributeIssuedDocumentJob;
use App\Models\CommunicationParty;
use App\Models\ConfidentialityLevel;
use App\Models\Document;
use App\Models\DocumentCategory;
use App\Models\DocumentDistribution;
use App\Models\DocumentVersion;
use App\Models\NotificationEvent;
use App\Models\OrganizationUnit;
use App\Models\User;
use App\Models\UserNotification;
use Database\Seeders\BaselineReferenceVocabularySeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Symfony\Component\Process\Process;
use Tests\TestCase;

class ConcurrentDistributionIdempotencyTest extends TestCase
{
    protected ?OrganizationUnit $unit = null;
    protected ?User $issuer = null;
    protected ?User $recipient = null;
    protected ?CommunicationParty $party = null;
    protected ?Document $document = null;
    protected ?DocumentVersion $version = null;
    protected ?DocumentDistribution $distribution = null;
    protected string $marker = '';

    protected function setUp(): void
    {
        parent::setUp();

        // Exit TestCase's implicit transaction so independent queue worker processes see committed rows.
        while (DB::transactionLevel() > 0) {
            DB::rollBack();
        }

        $this->seed(BaselineReferenceVocabularySeeder::class);
        $this->marker = 'CONC-DIST-' . strtoupper(Str::random(8));

        $baseUnit = OrganizationUnit::firstOrFail();
        $this->unit = OrganizationUnit::create([
            'unit_type_id' => $baseUnit->unit_type_id,
            'code'         => $this->marker,
            'name'         => 'Concurrent Test Unit ' . $this->marker,
            'active'       => 1,
        ]);

        $this->issuer = User::create([
            'name'     => 'Concurrent Issuer ' . $this->marker,
            'email'    => strtolower($this->marker) . '.issuer@wu.edu.et',
            'password' => bcrypt('Secret123!'),
            'status'   => 'active',
        ]);

        $this->recipient = User::create([
            'name'     => 'Concurrent Recipient ' . $this->marker,
            'email'    => strtolower($this->marker) . '.recipient@wu.edu.et',
            'password' => bcrypt('Secret123!'),
            'status'   => 'active',
        ]);

        $this->party = CommunicationParty::create([
            'party_type'   => 'internal_user',
            'user_id'      => $this->recipient->id,
            'display_name' => $this->recipient->name,
        ]);

        $category = DocumentCategory::firstOrFail();
        $confidentiality = ConfidentialityLevel::where('code', 'public')->first()
            ?? ConfidentialityLevel::firstOrFail();

        $this->document = Document::create([
            'reference_number'   => 'WU/' . $this->marker . '/0001',
            'title'              => 'Concurrent Idempotency Test Document ' . $this->marker,
            'document_date'      => now()->toDateString(),
            'registered_at'      => now()->format('Y-m-d H:i:s.u'),
            'category_id'        => $category->id,
            'confidentiality_id' => $confidentiality->id,
            'owner_unit_id'      => $this->unit->id,
            'created_by'         => $this->issuer->id,
            'is_archived'        => false,
        ]);

        $this->version = DocumentVersion::create([
            'document_id'      => $this->document->id,
            'version_number'   => 1,
            'ingestion_method' => 'digital_upload',
            'created_by'       => $this->issuer->id,
            'created_at'       => now()->format('Y-m-d H:i:s.u'),
        ]);

        $this->distribution = DocumentDistribution::create([
            'document_version_id' => $this->version->id,
            'party_id'            => $this->party->id,
            'distribution_type'   => 'to',
            'status'              => 'pending',
            'issued_by'           => $this->issuer->id,
            'issued_at'           => now()->format('Y-m-d H:i:s.u'),
            'idempotency_key'     => hash('sha256', $this->marker . '|' . $this->version->id . '|' . $this->party->id),
        ]);
    }

    protected function tearDown(): void
    {
        DB::statement('SET FOREIGN_KEY_CHECKS = 0');

        if ($this->distribution) {
            $eventKey = 'distribution_event_' . $this->distribution->id;
            $eventIds = DB::table('notification_events')->where('idempotency_key', $eventKey)->pluck('id');
            if ($eventIds->isNotEmpty()) {
                DB::table('user_notifications')->whereIn('event_id', $eventIds)->delete();
                DB::table('notification_events')->whereIn('id', $eventIds)->delete();
            }
            DB::table('document_distributions')->where('id', $this->distribution->id)->delete();
        }

        foreach ([
            ['document_versions', $this->version?->id],
            ['documents', $this->document?->id],
            ['communication_parties', $this->party?->id],
            ['users', $this->issuer?->id],
            ['users', $this->recipient?->id],
            ['organization_units', $this->unit?->id],
        ] as [$table, $id]) {
            if ($id) {
                try {
                    DB::table($table)->where('id', $id)->delete();
                } catch (\Throwable) {
                    // Preserve immutable-trigger tables in wu_dms_phpunit without failing tearDown
                }
            }
        }

        DB::table('jobs')->where('queue', 'conc_test_' . $this->marker)->delete();
        DB::table('failed_jobs')->where('queue', 'conc_test_' . $this->marker)->delete();

        DB::statement('SET FOREIGN_KEY_CHECKS = 1');

        parent::tearDown();
    }

    public function test_two_concurrent_workers_processing_identical_distribution_jobs_are_idempotent(): void
    {
        $this->assertSame('wu_dms_phpunit', DB::connection()->getDatabaseName());

        $queueName = 'conc_test_' . $this->marker;
        config(['queue.default' => 'database']);

        // Record baseline counts for unrelated data
        $unrelatedDocCount = Document::where('id', '!=', $this->document->id)->count();
        $unrelatedNotifCount = NotificationEvent::where('idempotency_key', '!=', 'distribution_event_' . $this->distribution->id)->count();

        // Dispatch two identical delivery jobs for the same distribution ID simultaneously
        $job1 = (new DistributeIssuedDocumentJob(
            $this->distribution->id,
            $this->version->id,
            $this->issuer->id,
        ))->onConnection('database')->onQueue($queueName);

        $job2 = (new DistributeIssuedDocumentJob(
            $this->distribution->id,
            $this->version->id,
            $this->issuer->id,
        ))->onConnection('database')->onQueue($queueName);

        dispatch($job1);
        dispatch($job2);

        $this->assertSame(2, DB::table('jobs')->where('queue', $queueName)->count());

        $workerEnv = [
            'APP_ENV'          => 'testing',
            'DB_CONNECTION'    => 'mysql',
            'DB_HOST'          => (string) config('database.connections.mysql.host', '127.0.0.1'),
            'DB_PORT'          => (string) config('database.connections.mysql.port', '3306'),
            'DB_DATABASE'      => 'wu_dms_phpunit',
            'DB_USERNAME'      => (string) config('database.connections.mysql.username', 'root'),
            'DB_PASSWORD'      => (string) config('database.connections.mysql.password', ''),
            'QUEUE_CONNECTION' => 'database',
            'CACHE_STORE'      => 'array',
            'SystemRoot'       => getenv('SystemRoot') ?: 'C:\\Windows',
            'WINDIR'           => getenv('WINDIR') ?: 'C:\\Windows',
            'PATH'             => getenv('PATH') ?: '',
            'TEMP'             => getenv('TEMP') ?: sys_get_temp_dir(),
            'TMP'              => getenv('TMP') ?: sys_get_temp_dir(),
        ];

        $cmd = [
            PHP_BINARY,
            base_path('artisan'),
            'queue:work',
            'database',
            '--queue=' . $queueName,
            '--stop-when-empty',
            '--sleep=0',
            '--no-interaction',
            '--tries=1',
        ];

        $worker1 = new Process($cmd, base_path(), $workerEnv, null, 30);
        $worker2 = new Process($cmd, base_path(), $workerEnv, null, 30);

        $worker1->start();
        $worker2->start();

        $worker1->wait();
        $worker2->wait();

        $this->assertSame(0, $worker1->getExitCode(), 'Worker 1 failed: ' . $worker1->getErrorOutput() . $worker1->getOutput());
        $this->assertSame(0, $worker2->getExitCode(), 'Worker 2 failed: ' . $worker2->getErrorOutput() . $worker2->getOutput());

        // Queue drained cleanly
        $remainingJobs = DB::table('jobs')->where('queue', $queueName)->get()->toArray();
        $this->assertCount(
            0,
            $remainingJobs,
            'Remaining jobs: ' . json_encode($remainingJobs) .
            ' | PHP_BINARY=' . PHP_BINARY .
            ' | W1 out: [' . $worker1->getOutput() . '] err: [' . $worker1->getErrorOutput() . ']' .
            ' | W2 out: [' . $worker2->getOutput() . '] err: [' . $worker2->getErrorOutput() . ']'
        );
        $this->assertSame(0, DB::table('failed_jobs')->where('queue', $queueName)->count());

        // 1. Exactly one logical distribution exists
        $distCount = DocumentDistribution::where('document_version_id', $this->version->id)
            ->where('party_id', $this->party->id)
            ->where('distribution_type', 'to')
            ->count();
        $this->assertSame(1, $distCount);

        // 2. Distribution status is consistent and complete (no partial delivery state)
        $freshDist = $this->distribution->fresh();
        $this->assertNotNull($freshDist);
        $this->assertSame('delivered', $freshDist->status);
        $this->assertNotNull($freshDist->delivered_at);
        $this->assertNull($freshDist->last_error);

        // 3. Exactly one distribution notification event exists for the distribution idempotency key
        $eventKey = 'distribution_event_' . $this->distribution->id;
        $events = NotificationEvent::where('idempotency_key', $eventKey)->get();
        $this->assertCount(1, $events);

        // 4. No duplicate user notification is created
        $userNotifs = UserNotification::where('event_id', $events->first()->id)
            ->where('user_id', $this->recipient->id)
            ->get();
        $this->assertCount(1, $userNotifs);

        // 5. No unrelated test data modified
        $this->assertSame($unrelatedDocCount, Document::where('id', '!=', $this->document->id)->count());
        $this->assertSame($unrelatedNotifCount, NotificationEvent::where('idempotency_key', '!=', $eventKey)->count());
    }
}
