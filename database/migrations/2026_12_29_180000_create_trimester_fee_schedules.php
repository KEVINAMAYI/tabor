<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('trimester_fee_schedules', function (Blueprint $t) {
            $t->engine = 'InnoDB';
            $t->id();
            $t->foreignId('trimester_id')->constrained();
            $t->foreignId('course_id')->constrained();
            $t->string('name');
            $t->timestamps();
            $t->unique(['trimester_id','course_id'], 'one_course_schedule');
        });
        Schema::create('trimester_fee_schedule_rules', function (Blueprint $t) {
            $t->engine = 'InnoDB';
            $t->id();
            $t->foreignId('schedule_id')->constrained('trimester_fee_schedules');
            $t->foreignId('fee_definition_id')->constrained();
            $t->foreignId('cohort_id')->nullable()->constrained('trimesters');
            $t->unsignedSmallInteger('sequence')->nullable();
            $t->string('decision', 16);
            $t->decimal('amount',12,2)->nullable();
            $t->string('status',16)->default('draft');
            $t->string('source')->nullable();
            $t->string('import_key')->nullable()->unique();
            $t->foreignId('created_by')->nullable()->constrained('users');
            $t->foreignId('approved_by')->nullable()->constrained('users');
            $t->timestamp('approved_at')->nullable();
            $t->timestamps();
        });
        Schema::create('trimester_fee_schedule_components', function (Blueprint $t) {
            $t->engine = 'InnoDB';
            $t->id();
            $t->foreignId('rule_id')->constrained('trimester_fee_schedule_rules');
            $t->string('name');
            $t->decimal('amount',12,2);
        });
        Schema::table('student_fee_items', function (Blueprint $t) {
            $t->foreignId('schedule_rule_id')->nullable()->constrained('trimester_fee_schedule_rules');
            $t->string('billing_source')->nullable();
        });
        Schema::create('fee_schedule_reconciliations', function (Blueprint $t) {
            $t->engine = 'InnoDB';
            $t->id();
            $t->foreignId('rule_id')->constrained('trimester_fee_schedule_rules');
            $t->foreignId('student_fee_item_id')->constrained();
            $t->foreignId('user_id')->constrained();
            $t->foreignId('journal_entry_id')->nullable()->constrained();
            $t->decimal('before_amount',12,2);
            $t->decimal('after_amount',12,2);
            $t->timestamps();
            $t->unique(['rule_id','student_fee_item_id'],'one_fee_revision');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('fee_schedule_reconciliations');
        Schema::table('student_fee_items', function (Blueprint $t) {
            $t->dropConstrainedForeignId('schedule_rule_id');
            $t->dropColumn('billing_source');
        });
        Schema::dropIfExists('trimester_fee_schedule_components');
        Schema::dropIfExists('trimester_fee_schedule_rules');
        Schema::dropIfExists('trimester_fee_schedules');
    }
};

