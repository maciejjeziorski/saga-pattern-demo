<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class () extends Migration {
    public function up(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            // When the order became PENDING: the start of the time the customer has to pay.
            $table->timestamp('pending_at')->nullable();
            // The timeouts look for old orders in one status.
            $table->index('status');
        });

        DB::table('orders')->where('status', 'PENDING')->update(['pending_at' => DB::raw('updated_at')]);
    }

    public function down(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->dropIndex(['status']);
            $table->dropColumn('pending_at');
        });
    }
};
