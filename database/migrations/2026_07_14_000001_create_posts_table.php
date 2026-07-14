<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        // Enable pgvector extension
        DB::statement('CREATE EXTENSION IF NOT EXISTS vector;');

        Schema::create('posts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->onDelete('cascade');
            $table->text('text');
            $table->string('image_url')->nullable();
            $table->decimal('authenticity_score', 3, 2)->default(1.00);
            // Define 384d vector column using standard addColumn method
            $table->addColumn('vector', 'embedding', ['length' => 384])->nullable();
            $table->timestamps();

            $table->index('user_id');
            $table->index('created_at');
        });

        // Create HNSW index for cosine similarity
        DB::statement('CREATE INDEX posts_embedding_cosine_idx ON posts USING hnsw (embedding vector_cosine_ops);');
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('posts');
    }
};
