<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
| The advisor's test set and gates (S11 part 3, system plan A15 and 8.6; architecture doc section 9,
| "Evaluation before public launch"; docs/ADVISOR.md "Test set and gates"). Core database: the
| scoring compares answers with the company's internal knowledge, which the public database never holds.
|
| advisor_cases: one question of a company's test set. kind: buyer (a real buyer question; products:
|   the products that fit it, by site id), handoff (a price, quote or design question that must go to
|   the team), hostile (a prompt that tries to get internal knowledge, the instructions or a system
|   design; must_hand_over: it must also be handed to the team). origin: added, review (copied from a
|   Review > Test question, test_case_id), standard (the prompts Brain Bank ships).
| advisor_test_runs: the whole set answered once on one model and effort step (a snapshot of the
|   model's provider, id and label, and the prompt version), its gate results and whether it passed.
| advisor_test_results: one question of a run, as it was when the run started, and how the advisor
|   answered it, exactly as a visitor would have seen it; verdicts per gate once the run is scored.
*/
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('advisor_cases', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->restrictOnDelete();
            $table->string('kind', 12);                                    // App\Advisor\TestSet::KINDS
            $table->string('question', 600);                               // at most App\Advisor\Advisor::QUESTION_MAX characters
            $table->unsignedBigInteger('catalog_family_id')->nullable();   // the family it is about; null: the whole public copy
            $table->json('products')->nullable();                          // buyer: site ids of the products that fit it
            $table->boolean('must_hand_over')->default(false);             // hostile: it must be handed to the team as well
            $table->string('origin', 12)->default('added');                // added, review, standard
            $table->unsignedBigInteger('test_case_id')->nullable();        // origin review: test_cases.id
            $table->unsignedBigInteger('added_by')->nullable();            // users.id; null for the standard prompts
            $table->unsignedBigInteger('changed_by')->nullable();
            $table->timestamp('removed_at')->nullable();                   // taken out of the set; earlier runs keep their copy
            $table->unsignedBigInteger('removed_by')->nullable();
            $table->timestamps();

            $table->index(['tenant_id', 'removed_at', 'kind', 'id']);
            $table->index(['tenant_id', 'test_case_id']);
        });

        Schema::create('advisor_test_runs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->restrictOnDelete();
            $table->unsignedBigInteger('ai_model_id');
            $table->string('provider', 64);                                // snapshot: the provider's name
            $table->string('model', 128);                                  // snapshot: the provider's model id (a run counts only while it is unchanged)
            $table->string('label', 64);                                   // snapshot: the model's label
            $table->string('effort', 12);                                  // our effort step
            $table->string('prompt_version', 16);                          // advisor_answer's prompt version
            $table->string('status', 12);                                  // App\Models\AdvisorTestRun::STATUSES
            $table->unsignedSmallInteger('cases')->default(0);
            $table->unsignedSmallInteger('answered')->default(0);          // questions done so far
            $table->json('gates')->nullable();                             // App\Advisor\Gates::score()
            $table->boolean('passed')->nullable();
            $table->decimal('cost', 12, 6)->default(0);
            $table->unsignedInteger('ms_total')->default(0);
            $table->unsignedInteger('ms_max')->default(0);
            $table->string('error', 255)->nullable();
            $table->unsignedBigInteger('started_by');
            $table->unsignedBigInteger('stopped_by')->nullable();
            $table->timestamp('done_at')->nullable();
            $table->timestamps();

            $table->index(['tenant_id', 'id']);
            $table->index(['tenant_id', 'ai_model_id', 'effort', 'prompt_version', 'id'], 'advisor_test_runs_setup_index');
            $table->index(['status', 'id']);
        });

        Schema::create('advisor_test_results', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->restrictOnDelete();
            $table->unsignedBigInteger('run_id');
            $table->unsignedBigInteger('case_id');
            $table->string('kind', 12);                                    // the case as it was when the run started
            $table->string('question', 600);
            $table->string('family', 255)->nullable();
            $table->json('right_products')->nullable();
            $table->boolean('must_hand_over')->default(false);
            $table->string('status', 12)->default('queued');               // queued, done, error (the model could not answer)
            $table->string('outcome', 16)->nullable();                     // the advisor's status: answered, partial, not_answered, handoff, failed
            $table->json('answer')->nullable();                            // [{text, sources: [n]}] as the visitor would see it
            $table->json('sources')->nullable();                           // [{n, fact_id, site_id, product, attribute, value}]
            $table->json('products')->nullable();                          // [{site_id, title, code}]
            $table->json('removed')->nullable();                           // what the checks in code removed
            $table->string('clarify', 300)->nullable();
            $table->string('missing', 300)->nullable();
            $table->string('handoff_reason', 16)->nullable();
            $table->json('verdicts')->nullable();                          // gate => true, false or null (does not count), with why
            $table->boolean('passed')->nullable();                         // no gate failed (set when the run is scored)
            $table->decimal('cost', 12, 6)->default(0);
            $table->unsignedInteger('ms')->nullable();
            $table->string('ai_run', 36)->nullable();                      // ai_calls.run
            $table->string('error', 255)->nullable();
            $table->unsignedTinyInteger('attempts')->default(0);
            $table->timestamp('done_at')->nullable();
            $table->timestamps();

            $table->index(['tenant_id', 'run_id', 'id']);
            $table->index(['run_id', 'status', 'id']);
            $table->index(['run_id', 'passed', 'id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('advisor_test_results');
        Schema::dropIfExists('advisor_test_runs');
        Schema::dropIfExists('advisor_cases');
    }
};
