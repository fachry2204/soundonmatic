<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ui_change_proposals', function (Blueprint $table) {
            $table->id();
            $table->string('platform', 20);
            $table->string('step', 120);
            $table->text('message');
            $table->string('page_url', 500)->nullable();
            $table->string('status', 20)->default('pending')->index();
            $table->json('candidates')->nullable();
            $table->json('visible_controls')->nullable();
            $table->unsignedInteger('occurrences')->default(1);
            $table->foreignUuid('release_job_id')->nullable()->constrained('release_jobs')->nullOnDelete();
            $table->timestamp('decided_at')->nullable();
            $table->timestamps();
            $table->index(['platform', 'step', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ui_change_proposals');
    }
};
