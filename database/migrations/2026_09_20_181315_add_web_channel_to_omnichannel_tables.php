<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Database\Schema\Blueprint;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        if (DB::getDriverName() === 'sqlite') {
            foreach (['omnichannel_conversations', 'omnichannel_messages'] as $table) {
                Schema::table($table, function (Blueprint $blueprint) {
                    $blueprint->enum('channel', ['whatsapp', 'messenger', 'instagram', 'web'])->change();
                });
            }
        } else {
            DB::statement("ALTER TABLE omnichannel_conversations MODIFY COLUMN channel ENUM('whatsapp', 'messenger', 'instagram', 'web')");
            DB::statement("ALTER TABLE omnichannel_messages MODIFY COLUMN channel ENUM('whatsapp', 'messenger', 'instagram', 'web')");
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        // Preserve existing web conversations on rollback.
    }
};
