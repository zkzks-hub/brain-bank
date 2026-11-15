<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
| The review app, part 3 (S7, system plan B6, switch R3; architecture doc section 7, step 7
| "Test me"; docs/KNOWLEDGE.md "Review app, part 3").
| test_cases: a customer question a person of the company asked about a product family (or one of
|   its products). It stays as a regression case for the advisor (S11): each later run answers it
|   again from what the company knows then. rating / note: the latest rated run's verdict.
| test_runs: one answer to a case: the sources it was given (a snapshot: which facts and answers,
|   their words, public or staff only), the sentences that passed the check in code with the
|   sources they cite, the ones removed and why, and the person's rating: right, wrong, incomplete.
|   status: queued, running, done, failed, waiting (AI cannot take the task now).
| gaps gain test_case_id: a case whose latest rating is wrong or incomplete is a gap (kind "test")
|   until a later run of it is rated right.
*/
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('test_cases', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->restrictOnDelete();
            $table->unsignedBigInteger('catalog_family_id');
            $table->unsignedBigInteger('site_id')->nullable();             // one product of the family, or the whole family
            $table->string('question', 600);                               // at most App\Knowledge\Testing::QUESTION_MAX characters
            $table->unsignedBigInteger('asked_by');                        // users.id
            $table->string('rating', 12)->nullable();                      // the latest rated run: right, wrong, incomplete
            $table->string('note', 600)->nullable();                       // what was wrong or missing, as the person said
            $table->unsignedBigInteger('rated_run_id')->nullable();
            $table->timestamp('rated_at')->nullable();
            $table->unsignedSmallInteger('runs')->default(0);
            $table->unsignedBigInteger('last_run_id')->nullable();
            $table->timestamp('removed_at')->nullable();                   // taken out of the test set
            $table->unsignedBigInteger('removed_by')->nullable();
            $table->timestamps();

            $table->index(['tenant_id', 'catalog_family_id', 'id']);
            $table->index(['tenant_id', 'asked_by', 'id']);
        });

        Schema::create('test_runs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->restrictOnDelete();
            $table->unsignedBigInteger('test_case_id');
            $table->unsignedBigInteger('user_id');                         // who asked this time (AI settings and budget)
            $table->string('status', 12);                                  // App\Models\TestRun::STATUSES
            $table->boolean('answered')->nullable();                       // the knowledge answers the question
            $table->boolean('handoff')->nullable();                        // the advisor would hand it to a person
            $table->json('sentences')->nullable();                         // [{text, sources: [refs]}] that passed the check
            $table->json('removed')->nullable();                           // [{text, reason}] that did not
            $table->json('sources')->nullable();                           // [{ref, type, id, site_id, label, text, public}] it was given
            $table->string('missing', 600)->nullable();                    // what would be needed, as the AI said
            $table->string('rating', 12)->nullable();                      // right, wrong, incomplete
            $table->string('note', 600)->nullable();
            $table->unsignedBigInteger('rated_by')->nullable();
            $table->timestamp('rated_at')->nullable();
            $table->decimal('cost', 12, 6)->default(0);
            $table->string('last_run', 36)->nullable();                    // ai_calls.run
            $table->string('prompt_version', 16)->nullable();
            $table->unsignedTinyInteger('attempts')->default(0);
            $table->timestamp('next_at')->nullable();
            $table->string('error', 255)->nullable();
            $table->timestamp('done_at')->nullable();
            $table->timestamps();

            $table->index(['tenant_id', 'test_case_id', 'id']);
            $table->index(['tenant_id', 'user_id', 'id']);
            $table->index(['tenant_id', 'status', 'id']);
        });

        Schema::table('gaps', function (Blueprint $table) {
            $table->unsignedBigInteger('test_case_id')->nullable()->after('fact_id');
        });
    }

    public function down(): void
    {
        DB::table('gaps')->where('kind', 'test')->delete();
        Schema::table('gaps', function (Blueprint $table) {
            $table->dropColumn('test_case_id');
        });
        Schema::dropIfExists('test_runs');
        Schema::dropIfExists('test_cases');
    }
};
