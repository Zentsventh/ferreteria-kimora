<?php

namespace Tests\Feature;

use App\Jobs\Omnichannel\ProcessWhatsAppMessageJob;
use App\Models\Omnichannel\OmnichannelAgentConfig;
use App\Models\Omnichannel\OmnichannelContact;
use App\Models\Omnichannel\OmnichannelConversation;
use App\Models\Omnichannel\OmnichannelMessage;
use App\Models\Rol;
use App\Models\Usuario;
use App\Services\Analytics\AnalyticsService;
use App\Services\Chatbot\ChatbotService;
use App\Services\Chatbot\Tools\TransferToAgentTool;
use App\Services\Omnichannel\TicketAssignmentService;
use App\Services\Omnichannel\WhatsAppService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

class AuditCorrectionsTest extends TestCase
{
    use RefreshDatabase;

    private function conversation(string $status = 'bot_active', string $priority = 'normal'): OmnichannelConversation
    {
        $contact = OmnichannelContact::create(['name' => 'Cliente', 'phone_number' => '51987654321']);
        return OmnichannelConversation::create(['contact_id' => $contact->id, 'channel' => 'whatsapp', 'status' => $status, 'priority' => $priority]);
    }

    public function test_refunded_cancelled_orders_are_counted_once_and_return_rate_has_the_same_denominator(): void
    {
        $user = Usuario::factory()->create();
        $cancelled = DB::table('pedido')->insertGetId(['codigo' => 'REFUND-'.Str::uuid(), 'subtotal' => 100, 'total' => 100, 'estado' => 'cancelado']);
        DB::table('pedido')->insert(['codigo' => 'PAID-'.Str::uuid(), 'subtotal' => 100, 'total' => 100, 'estado' => 'pagado']);
        DB::table('refund_requests')->insert(['pedido_id' => $cancelled, 'request_key' => (string) Str::uuid(), 'amount' => 100, 'status' => 'confirmed', 'requested_by' => $user->id]);
        $metrics = app(AnalyticsService::class)->getDashboardMetrics();
        $this->assertSame(200.0, $metrics['kpis']['ingresosBrutos']);
        $this->assertSame(100.0, $metrics['kpis']['ventasNetas']);
        $this->assertSame(50.0, (float) $metrics['returnRates'][0]['porcentaje']);
    }

    public function test_urgent_queue_is_assigned_first_and_duplicate_entries_are_rejected(): void
    {
        $agent = Usuario::factory()->create();
        $agent->roles()->attach(Rol::firstOrCreate(['nombre' => 'admin']));
        OmnichannelAgentConfig::create(['usuario_id' => $agent->id, 'status' => 'online', 'max_chats' => 1]);
        $low = $this->conversation('waiting', 'low');
        $urgent = $this->conversation('waiting', 'urgent');
        DB::table('omnichannel_queues')->insert(['conversation_id' => $low->id, 'priority' => 'low']);
        // A supervisor may change priority after the queue record was created.
        DB::table('omnichannel_queues')->insert(['conversation_id' => $urgent->id, 'priority' => 'low']);
        app(TicketAssignmentService::class)->processQueueForAgent($agent);
        $this->assertSame($agent->id, $urgent->fresh()->assigned_user_id);
        $this->assertNull($low->fresh()->assigned_user_id);
        $this->assertDatabaseHas('omnichannel_queues', ['conversation_id' => $low->id]);
        $this->expectException(\Illuminate\Database\QueryException::class);
        DB::table('omnichannel_queues')->insert(['conversation_id' => $low->id, 'priority' => 'low']);
    }

    public function test_whatsapp_handoff_is_queued_when_no_agent_is_available(): void
    {
        DB::table('omnichannel_chatbot_config')->update(['is_bot_active' => true]);
        $conversation = $this->conversation();
        $message = OmnichannelMessage::create(['conversation_id' => $conversation->id, 'contact_id' => $conversation->contact_id, 'channel' => 'whatsapp', 'direction' => 'inbound', 'message_type' => 'text', 'content' => 'Quiero un asesor', 'status' => 'delivered']);
        $chatbot = $this->mock(ChatbotService::class);
        $chatbot->shouldReceive('generateReplyResult')->once()->andReturnUsing(function () use ($conversation) {
            (new TransferToAgentTool($conversation->id))->execute(['reason' => 'Solicita un asesor']);
            return ['reply' => 'Tu solicitud quedó en espera de un asesor.', 'tokens' => 0, 'duration_ms' => 0, 'provider' => 'local'];
        });
        $whatsapp = $this->mock(WhatsAppService::class);
        $whatsapp->shouldReceive('sendTextMessage')->once()->andReturn(['success' => true, 'data' => ['messages' => [['id' => 'reply-1']]]]);
        config(['broadcasting.default' => 'null']);
        (new ProcessWhatsAppMessageJob($message->id))->handle($chatbot, $whatsapp);
        $this->assertSame('waiting', $conversation->fresh()->status);
        $this->assertNotNull($conversation->fresh()->waiting_since);
        $this->assertDatabaseHas('omnichannel_queues', ['conversation_id' => $conversation->id]);
    }

    public function test_transfer_failure_does_not_report_success_or_write_a_note(): void
    {
        $actor = Usuario::factory()->create();
        $actor->roles()->attach(Rol::firstOrCreate(['nombre' => 'admin']));
        $target = Usuario::factory()->create();
        $target->roles()->attach(Rol::firstOrCreate(['nombre' => 'admin']));
        $conversation = $this->conversation('human_active');
        $conversation->update(['assigned_user_id' => $actor->id]);
        DB::table('omnichannel_assignment_lock')->delete();
        $this->actingAs($actor, 'admin')->postJson('/admin/api/omnichannel/conversations/'.$conversation->id.'/transfer', ['to_user_id' => $target->id])->assertStatus(500);
        $this->assertSame($actor->id, $conversation->fresh()->assigned_user_id);
        $this->assertDatabaseCount('omnichannel_messages', 0);
    }

    public function test_legacy_cleanup_preserves_populated_tables(): void
    {
        if (! Schema::hasTable('gastos')) Schema::create('gastos', function (Blueprint $table) { $table->id(); $table->string('concepto'); $table->decimal('monto'); $table->date('fecha_gasto'); });
        DB::table('gastos')->insert(['id' => 99, 'concepto' => 'Prueba', 'monto' => 1, 'fecha_gasto' => '2026-01-01']);
        $migration = require database_path('migrations/2026_11_29_000000_drop_excluded_modules.php');
        $migration->up();
        $this->assertDatabaseHas('gastos', ['id' => 99]);
        if (! Schema::hasTable('demo_seed_records')) Schema::create('demo_seed_records', function (Blueprint $table) { $table->id(); $table->string('batch'); $table->string('scenario'); $table->string('table_name'); $table->json('primary_key'); });
        DB::table('demo_seed_records')->insert(['id' => 99, 'batch' => 'test', 'scenario' => 'test', 'table_name' => 'products', 'primary_key' => '{}']);
        $migration = require database_path('migrations/2026_11_29_030000_finalize_kimora_clean_schema_and_bootstrap.php');
        $migration->up();
        $this->assertDatabaseHas('demo_seed_records', ['id' => 99]);
    }

    public function test_production_cannot_start_a_sandbox_payment_without_explicit_override(): void
    {
        $old = app()['env'];
        try {
            app()['env'] = 'production';
            config(['services.niubiz.env' => 'sandbox', 'services.niubiz.allow_sandbox_in_production' => false]);
            $this->withoutMiddleware(\Illuminate\Foundation\Http\Middleware\ValidateCsrfToken::class);
            $this->postJson('/api/checkout/niubiz/session', [])->assertStatus(503);
            $this->assertDatabaseCount('payment_reconciliations', 0);
        } finally {
            app()['env'] = $old;
        }
    }
}
