<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Jobs\Omnichannel\ProcessWebChatbotMessageJob;
use App\Models\ConfiguracionSitio;
use App\Models\Omnichannel\OmnichannelContact;
use App\Models\Omnichannel\OmnichannelConversation;
use App\Models\Omnichannel\OmnichannelMessage;
use App\Models\Pedido;
use App\Models\Producto;
use App\Models\Usuario;
use App\Services\Catalog\CatalogQueryService;
use App\Services\Catalog\CommercialProductDataService;
use App\Services\Chatbot\ChatbotService;
use App\Services\Chatbot\Tools\OrderStatusTool;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class ChatbotCommercialSafetyTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['audit.enabled' => false]);
        session()->start();
    }

    public function test_chatbot_prices_and_stock_match_storefront_and_refresh_after_changes(): void
    {
        $warehouse = DB::table('almacenes')->insertGetId(['nombre' => 'Prueba', 'activo' => true]);
        ConfiguracionSitio::establecer('almacen_ecommerce_id', $warehouse);
        $product = DB::table('producto')->insertGetId(['nombre' => 'Amoladora DWT 4 1/2 600W', 'slug' => 'amoladora-dwt-4-1-2-600w', 'sku_base' => 'DWT-1', 'activo' => true]);
        $variant = DB::table('variante')->insertGetId(['producto_id' => $product, 'sku' => 'DWT-1-A', 'precio' => 100, 'precio_compra' => 50, 'activo' => true, 'stock' => 9]);
        $promo = DB::table('promociones')->insertGetId(['nombre' => 'Oferta', 'activa' => true, 'tipo_descuento' => 'porcentaje', 'valor_descuento' => 20, 'fecha_fin' => now()->toDateString()]);
        DB::table('producto_promocion')->insert(['producto_id' => $product, 'promocion_id' => $promo]);

        $catalog = app(CommercialProductDataService::class);
        $chat = $catalog->findOne($product);
        $store = app(CatalogQueryService::class)->formatProducts(Producto::with('variantes', 'imagenes', 'marca', 'categorias', 'productoEspecificaciones')->whereKey($product)->get())->first();
        $this->assertSame(80.0, $chat['precio_actual']);
        $this->assertEquals($store->precio_actual, $chat['precio_actual']);
        $this->assertSame(100.0, $chat['precio_anterior']);
        $this->assertSame(20, $chat['descuento_porcentaje']);
        $this->assertSame(0, $chat['stock_disponible']);
        $this->assertEquals($store->stock, $chat['stock_disponible']);
        $search = $catalog->search(['query' => 'moladora']);
        $this->assertSame($product, $search['productos'][0]['id']);

        DB::table('stock_almacen')->insert(['almacen_id' => $warehouse, 'variante_id' => $variant, 'cantidad' => 4]);
        DB::table('promociones')->where('id', $promo)->update(['fecha_fin' => now()->subDay()->toDateString()]);
        $updated = $catalog->findOne($product);
        $this->assertSame(100.0, $updated['precio_actual']);
        $this->assertFalse($updated['tiene_descuento']);
        $this->assertNull($updated['promocion_vigente']);
        $this->assertSame(4, $updated['stock_disponible']);
    }

    public function test_order_lookup_requires_authentication_and_order_ownership(): void
    {
        $owner = Usuario::factory()->create();
        $other = Usuario::factory()->create();
        $order = Pedido::create(['usuario_id' => $owner->id, 'codigo' => 'PED-TEST', 'estado' => 'pendiente', 'subtotal' => 100, 'total' => 100, 'costo_envio' => 0, 'direccion_envio_snapshot' => ['email' => 'buyer@example.com']]);
        $args = ['codigo_pedido' => $order->codigo, 'correo_o_celular' => 'buyer@example.com'];
        $this->assertFalse((new OrderStatusTool())->execute($args)['verificado']);
        $this->assertFalse((new OrderStatusTool($other->id))->execute($args)['verificado']);
        $this->assertTrue((new OrderStatusTool($owner->id))->execute($args)['verificado']);
    }

    public function test_greeting_and_provider_failure_return_controlled_responses(): void
    {
        config(['services.gemini.key' => null, 'services.gemini.secondary_key' => null, 'services.groq.key' => null, 'services.groq.secondary_key' => null]);
        $service = app(ChatbotService::class);
        $greeting = $service->generateReplyResult([['role' => 'user', 'text' => 'Hola mundo']]);
        $this->assertSame('fast_social', $greeting['provider']);
        $this->assertNotSame('', $greeting['reply']);
        $failed = $service->generateReplyResult([['role' => 'user', 'text' => '¿Cuánto cuesta una amoladora?']]);
        $this->assertSame('fallback', $failed['provider']);
        $this->assertNotSame('', $failed['reply']);
        $this->assertFalse($failed['is_ai_generated']);
    }

    public function test_web_retry_deduplicates_per_inbound_message_without_suppressing_other_turns(): void
    {
        $contact = OmnichannelContact::create(['name' => 'Visitante']);
        $conversation = OmnichannelConversation::create(['contact_id' => $contact->id, 'channel' => 'web', 'status' => 'bot_active', 'priority' => 'normal']);
        $makeInbound = fn ($text) => OmnichannelMessage::create(['conversation_id' => $conversation->id, 'contact_id' => $contact->id, 'channel' => 'web', 'direction' => 'inbound', 'message_type' => 'text', 'content' => $text, 'status' => 'delivered']);
        $first = $makeInbound('Primero');
        $second = $makeInbound('Segundo');
        $service = \Mockery::mock(ChatbotService::class);
        $service->shouldReceive('getReply')->twice()->andReturn('Respuesta');
        (new ProcessWebChatbotMessageJob($conversation->id, $contact->id, [], $first->id))->handle($service);
        (new ProcessWebChatbotMessageJob($conversation->id, $contact->id, [], $second->id))->handle($service);
        (new ProcessWebChatbotMessageJob($conversation->id, $contact->id, [], $first->id))->handle($service);
        $this->assertSame(2, OmnichannelMessage::where('conversation_id', $conversation->id)->where('direction', 'outbound')->count());
    }
}
