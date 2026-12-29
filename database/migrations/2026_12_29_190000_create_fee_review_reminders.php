<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('fee_review_recipients', function (Blueprint $t) {
            $t->engine = 'InnoDB';
            $t->id();
            $t->string('email',254)->unique();
            $t->boolean('enabled')->default(true);
            $t->foreignId('updated_by')->nullable()->constrained('users');
            $t->timestamps();
        });
        Schema::create('fee_review_deliveries', function (Blueprint $t) {
            $t->engine = 'InnoDB';
            $t->id();
            $t->foreignId('recipient_id')->constrained('fee_review_recipients');
            $t->foreignId('trimester_id')->constrained();
            $t->timestamp('sent_at')->nullable();
            $t->timestamp('claimed_at')->nullable();
            $t->unique(['recipient_id','trimester_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('fee_review_deliveries');
        Schema::dropIfExists('fee_review_recipients');
    }
};

