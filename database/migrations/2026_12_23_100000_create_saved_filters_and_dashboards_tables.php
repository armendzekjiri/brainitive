<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
| Filters and dashboards (v1.56.0). A saved filter is a named query in the filter language
| (App\Support\Filters), private or shared with the workspace; its results are always computed with the
| reader's own access. A dashboard is one person's page of widgets in one workspace: the widgets (type, size,
| settings) are one JSON list, validated by App\Support\Dashboard\DashboardWidgets.
*/
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('saved_filters', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('workspace_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('name', 120);
            $table->text('query');
            $table->string('visibility', 16)->default('private'); // private | workspace
            $table->timestamps();

            $table->index(['workspace_id', 'user_id']);
            $table->index(['workspace_id', 'visibility']);
        });

        Schema::create('dashboards', function (Blueprint $table) {
            $table->id();
            $table->foreignId('workspace_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->json('widgets');
            $table->timestamps();

            $table->unique(['workspace_id', 'user_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('dashboards');
        Schema::dropIfExists('saved_filters');
    }
};
