<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
| Filters and the dashboard (v1.56.0) ask two questions the tables had no index for: "what is assigned to me"
| (the default filter and two default widgets) and "which issues carry this label".
*/
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('items', function (Blueprint $table) {
            $table->index('assigned_to', 'items_assigned_to_index');
        });
        Schema::table('item_label', function (Blueprint $table) {
            $table->index('label_id', 'item_label_label_id_index');
        });
    }

    public function down(): void
    {
        Schema::table('item_label', function (Blueprint $table) {
            $table->dropIndex('item_label_label_id_index');
        });
        Schema::table('items', function (Blueprint $table) {
            $table->dropIndex('items_assigned_to_index');
        });
    }
};
