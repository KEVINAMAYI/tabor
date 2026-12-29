<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        // MySQL DDL may persist across a failed migration on MyISAM-default hosts.
        if (Schema::hasTable('enrollment_fee_rules') && Schema::getConnection()->getDriverName() === 'mysql') {
            $db = Schema::getConnection();
            $engine = $db->selectOne("SELECT ENGINE AS engine FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = 'enrollment_fee_rules'");
            if ($engine->engine === 'MyISAM') {
                $db->statement('ALTER TABLE enrollment_fee_rules ENGINE=InnoDB');
            }
            foreach (['enrollment_id' => 'enrollments', 'fee_definition_id' => 'fee_definitions', 'created_by' => 'users', 'ended_by' => 'users'] as $key => $parent) {
                if (!collect(Schema::getForeignKeys('enrollment_fee_rules'))->contains('columns', [$key])) {
                    Schema::table('enrollment_fee_rules', fn (Blueprint $table) => $table->foreign($key)->references('id')->on($parent));
                }
            }
        } else {
            $this->createRules();
        }
        if (!Schema::hasColumn('student_fee_items', 'fee_rule_id')) {
            Schema::table('student_fee_items', function (Blueprint $table) {
                $table->foreignId('fee_rule_id')->nullable()->constrained('enrollment_fee_rules');
            });
        } elseif (!collect(Schema::getForeignKeys('student_fee_items'))->contains('columns', ['fee_rule_id'])) {
            Schema::table('student_fee_items', fn (Blueprint $table) => $table->foreign('fee_rule_id')->references('id')->on('enrollment_fee_rules'));
        }
        if (!Schema::hasIndex('student_fee_items', 'one_rule_per_progression')) {
            Schema::table('student_fee_items', fn (Blueprint $table) => $table->unique(['enrollment_progression_id', 'fee_rule_id'], 'one_rule_per_progression'));
        }
    }

    private function createRules(): void
    {
        Schema::create('enrollment_fee_rules', function (Blueprint $table) {
            $table->engine = 'InnoDB';
            $table->id();
            $table->foreignId('enrollment_id')->constrained();
            $table->foreignId('fee_definition_id')->constrained();
            $table->string('kind', 24);
            $table->decimal('value', 12, 2);
            $table->unsignedSmallInteger('first_term');
            $table->unsignedSmallInteger('last_term')->nullable();
            $table->json('terms')->nullable();
            $table->string('reason');
            $table->foreignId('created_by')->constrained('users');
            $table->foreignId('ended_by')->nullable()->constrained('users');
            $table->timestamps();
        });

    }

    public function down(): void
    {
        Schema::table('student_fee_items', function (Blueprint $table) {
            $table->dropUnique('one_rule_per_progression');
            $table->dropConstrainedForeignId('fee_rule_id');
        });
        Schema::dropIfExists('enrollment_fee_rules');
    }
};
