<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class TenancySchemaTest extends TestCase
{
    use RefreshDatabase;

    public function test_tenant_owned_tables_carry_tenant_id_and_their_indexes_start_with_it(): void
    {
        foreach (['subscriptions', 'memberships', 'departments', 'activity_log', 'site_connectors', 'connector_nonces',
            'catalog_exports', 'catalog_export_chunks', 'catalog_items', 'catalog_item_bodies', 'catalog_families', 'catalog_defects',
            'source_hosts', 'catalog_sources', 'catalog_snapshots', 'source_texts', 'extractions', 'statements',
            'facts', 'fact_sources', 'fact_checks', 'attribute_synonyms', 'fact_events', 'drafts', 'cards', 'card_facts', 'gaps', 'review_sessions', 'reviews',
            'site_products', 'site_batches', 'site_batch_items', 'points_rules', 'points_ledger', 'pilots', 'pilot_feedback',
            'chat_conversations', 'chat_members', 'chat_messages', 'chat_mentions'] as $table) {
            $this->assertTrue(Schema::hasColumn($table, 'tenant_id'), "{$table}.tenant_id");

            foreach (Schema::getIndexes($table) as $index) {
                if ($index['primary'] || $index['columns'] === ['user_id'] || ($table === 'activity_log' && $index['columns'] === ['user_id', 'id'])
                    || ($table === 'site_connectors' && $index['columns'] === ['public_id'])) {
                    continue; // primary key; "my companies"; one account's timeline across companies (platform screens); finding a site's connector
                }
                $this->assertSame('tenant_id', $index['columns'][0], "{$table} index {$index['name']}");
            }
        }
    }

    public function test_ids_are_unsigned_bigint_and_text_is_utf8mb4(): void
    {
        foreach (['users', 'tenants', 'subscriptions', 'memberships', 'activity_log', 'ai_providers', 'ai_models'] as $table) {
            $id = collect(Schema::getColumns($table))->firstWhere('name', 'id');
            $this->assertMatchesRegularExpression('/^bigint(\(20\))? unsigned$/', $id['type'], "{$table}.id");
        }

        $collation = DB::selectOne("select table_collation as c from information_schema.tables where table_schema = database() and table_name = 'memberships'")->c;
        $this->assertStringStartsWith('utf8mb4', $collation);
    }
}
