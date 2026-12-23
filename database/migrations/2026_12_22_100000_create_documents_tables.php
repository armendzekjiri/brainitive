<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
| Documents (v1.56.0): a paperless archive per workspace. A document is one stored file (PDF or picture) with
| the text read from it; it lives in a collection (which decides who sees it) or, without one, in its uploader's
| private inbox. Tags are workspace-wide. The files are on the private disk (App\Support\Documents\Documents).
*/
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('document_collections', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('workspace_id')->constrained()->cascadeOnDelete();
            // kept when the account goes (UserDeletion hands it to the workspace owner first)
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('name', 120);
            $table->text('description')->nullable();
            $table->string('color', 9)->nullable();
            // private: creator + invited people; workspace: every member. Workspace admins always see it.
            $table->string('visibility', 16)->default('private');
            $table->unsignedInteger('position')->default(0);
            $table->timestamps();

            $table->index(['workspace_id', 'position']);
        });

        Schema::create('document_collection_collaborators', function (Blueprint $table) {
            $table->id();
            $table->foreignId('document_collection_id')->constrained(indexName: 'document_collection_collaborators_collection_fk')->cascadeOnDelete();
            $table->foreignId('user_id')->constrained(indexName: 'document_collection_collaborators_user_fk')->cascadeOnDelete();
            $table->string('role', 16)->default('viewer'); // viewer | editor
            $table->timestamps();

            $table->unique(['document_collection_id', 'user_id'], 'document_collection_collaborators_unique');
            // "collections I am invited to" runs on every list and every search
            $table->index('user_id', 'document_collection_collaborators_user_index');
        });

        Schema::create('documents', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('workspace_id')->constrained()->cascadeOnDelete();
            // null = the uploader's inbox. Collections are emptied before they are deleted (Documents::deleteCollection)
            $table->foreignId('collection_id')->nullable()->constrained('document_collections')->nullOnDelete();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('title');
            $table->string('original_filename');
            $table->string('path');
            $table->string('mime_type', 120);
            $table->unsignedBigInteger('size');
            $table->char('sha256', 64);
            $table->unsignedInteger('page_count')->nullable();
            // what the paper says: its own date and who sent it
            $table->date('document_date')->nullable();
            $table->string('sender', 160)->nullable();
            $table->text('notes')->nullable();
            // the text read from the file (ExtractDocumentText): pending | ready | empty | unavailable | failed
            $table->longText('text')->nullable();
            $table->string('text_status', 16)->default('pending');
            $table->string('text_source', 16)->nullable(); // pdf | ocr
            $table->timestamps();

            $table->index(['workspace_id', 'collection_id']);
            $table->index('collection_id');
            $table->index(['workspace_id', 'created_by']);
            $table->index(['workspace_id', 'sha256']);
        });

        Schema::create('document_tags', function (Blueprint $table) {
            $table->id();
            $table->foreignId('workspace_id')->constrained()->cascadeOnDelete();
            $table->string('name', 60);
            $table->string('slug', 80);
            $table->string('color', 9);
            $table->timestamps();

            $table->unique(['workspace_id', 'slug']);
        });

        Schema::create('document_document_tag', function (Blueprint $table) {
            $table->foreignId('document_id')->constrained()->cascadeOnDelete();
            $table->foreignId('document_tag_id')->constrained()->cascadeOnDelete();

            $table->primary(['document_id', 'document_tag_id']);
            $table->index('document_tag_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('document_document_tag');
        Schema::dropIfExists('document_tags');
        Schema::dropIfExists('documents');
        Schema::dropIfExists('document_collection_collaborators');
        Schema::dropIfExists('document_collections');
    }
};
