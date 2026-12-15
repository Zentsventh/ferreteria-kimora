<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('omnichannel_conversations') && ! Schema::hasColumn('omnichannel_conversations', 'context_memory')) {
            Schema::table('omnichannel_conversations', function (Blueprint $table): void {
                $table->json('context_memory')->nullable()->after('subject');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('omnichannel_conversations') && Schema::hasColumn('omnichannel_conversations', 'context_memory')) {
            Schema::table('omnichannel_conversations', function (Blueprint $table): void {
                $table->dropColumn('context_memory');
            });
        }
    }
};
