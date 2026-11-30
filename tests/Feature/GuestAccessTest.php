<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class GuestAccessTest extends TestCase
{
    use RefreshDatabase;

    public function test_guest_sees_the_sign_in_screen_at_the_root(): void
    {
        $this->get('/')
            ->assertOk()
            ->assertSee('Sign in')
            ->assertSee('action="'.url('/sign-in').'"', false)
            ->assertDontSee('<script', false)
            ->assertDontSee('Register');
    }

    public function test_every_other_address_sends_guests_back_to_the_root(): void
    {
        foreach (['/home', '/register', '/password/reset', '/dashboard', '/up', '/sign-in', '/storage/x', '/.env', '/vendor/autoload.php'] as $path) {
            $this->get($path)->assertRedirect('/');
        }
    }

    public function test_sign_out_needs_a_session(): void
    {
        $this->post('/sign-out')->assertRedirect('/');
    }

    public function test_api_answers_guests_with_401(): void
    {
        $this->getJson('/api/me')->assertUnauthorized();
        $this->get('/api/me')->assertUnauthorized();
        $this->get('/api/anything/else')->assertUnauthorized();
        $this->get('/api')->assertUnauthorized();
    }

    public function test_there_is_no_registration_route(): void
    {
        $uris = collect(app('router')->getRoutes()->getRoutes())->map->uri();

        $this->assertSame(
            ['/', 'account/password', 'account/security', 'account/sessions/end-others', 'account/trusted-browsers', 'account/trusted-browsers/{browser}', 'account/two-step', 'account/two-step',
                'account/two-step', 'account/two-step/move', 'account/two-step/move', 'account/two-step/move', 'account/two-step/move',
                'account/two-step/recovery-codes', 'account/two-step/recovery-codes',
                'activity', 'activity/export', 'activity/summary',
                'advisor', 'advisor/conversations/{conversation}', 'advisor/questions', 'advisor/settings', 'advisor/settings',
                'advisor/tests', 'advisor/tests/questions', 'advisor/tests/questions', 'advisor/tests/questions/from-review', 'advisor/tests/questions/standard',
                'advisor/tests/questions/{case}', 'advisor/tests/questions/{case}', 'advisor/tests/questions/{case}/edit', 'advisor/tests/runs', 'advisor/tests/runs/{run}', 'advisor/tests/runs/{run}/stop',
                'api', 'api/connector/advisor/conversations', 'api/connector/advisor/conversations/{handle}/brief', 'api/connector/advisor/conversations/{handle}/feedback',
                'api/connector/advisor/conversations/{handle}/lead',
                'api/connector/advisor/conversations/{handle}/messages', 'api/connector/advisor/status', 'api/connector/exports', 'api/connector/exports/{key}', 'api/connector/exports/{key}/chunks/{number}',
                'api/connector/exports/{key}/files', 'api/connector/exports/{key}/files/check',
                'api/connector/exports/{key}/finish', 'api/connector/ping', 'api/connector/site-batches', 'api/connector/site-batches/{number}',
                'api/connector/site-batches/{number}/finish', 'api/connector/site-batches/{number}/items', 'api/connector/site-batches/{number}/start', 'api/me', 'api/{fallbackPlaceholder}',
                'ask', 'ask', 'ask/answers/{message}/board', 'ask/answers/{message}/general', 'ask/answers/{message}/retry', 'ask/asked/{asked}/withdraw',
                'ask/setting', 'ask/{chat}', 'ask/{chat}', 'ask/{chat}/delete',
                'board', 'boosts', 'boosts', 'boosts/{boost}/decline', 'boosts/{boost}/grant', 'boosts/{boost}/revoke', 'departments', 'departments', 'departments/new', 'departments/{department}',
                'departments/{department}/edit', 'departments/{department}/restore', 'departments/{department}/retire',
                'design', 'discussions/comments/{comment}/remove', 'discussions/{type}/{id}', 'discussions/{type}/{id}', 'forgot-password', 'forgot-password', 'help', 'help/{page}',
                'invitation/{token}', 'invitation/{token}',
                'knowledge/facts', 'knowledge/facts/bulk-approve', 'knowledge/facts/bulk/{batch}/undo', 'knowledge/facts/{fact}',
                'knowledge/facts/{fact}/decision', 'knowledge/facts/{fact}/visibility',
                'knowledge/families', 'knowledge/families/{family}', 'knowledge/families/{family}/cards', 'knowledge/families/{family}/cards/build',
                'knowledge/families/{family}/cards/draft', 'knowledge/families/{family}/check', 'knowledge/families/{family}/defects.csv',
                'knowledge/families/{family}/extract', 'knowledge/families/{family}/live', 'knowledge/families/{family}/reading/pause', 'knowledge/families/{family}/reading/resume', 'knowledge/families/{family}/sources', 'knowledge/families/{family}/statements',
                'knowledge/gaps', 'knowledge/gaps/refresh', 'knowledge/gaps/{gap}/dismiss', 'knowledge/gaps/{gap}/reopen',
                'knowledge/queue', 'knowledge/queue/assign',
                'knowledge/sources', 'knowledge/sources/hosts', 'knowledge/sources/hosts/{host}', 'knowledge/sources/{source}',
                'knowledge/sources/{source}/fetch', 'knowledge/sources/{source}/snapshots/{snapshot}',
                'notifications', 'notifications/email/stop/{user}', 'notifications/email/stop/{user}', 'notifications/read', 'notifications/{notice}/open',
                'people', 'people/{membership}', 'people/{membership}/department', 'people/{membership}/disable',
                'people/{membership}/enable', 'people/{membership}/level', 'people/{membership}/permissions',
                'pilot', 'pilot', 'pilot/new', 'pilot/{pilot}', 'pilot/{pilot}', 'pilot/{pilot}/cancel', 'pilot/{pilot}/decision', 'pilot/{pilot}/edit', 'pilot/{pilot}/end',
                'pilot/{pilot}/feedback', 'pilot/{pilot}/feedback', 'pilot/{pilot}/report',
                'platform/accounts', 'platform/accounts/trusted-browsers', 'platform/accounts/{account}', 'platform/accounts/{account}/disable',
                'platform/accounts/{account}/enable', 'platform/accounts/{account}/reset-two-step',
                'platform/activity', 'platform/activity/export', 'platform/activity/summary',
                'platform/ai', 'platform/ai', 'platform/ai/accounts', 'platform/ai/accounts/when-used', 'platform/ai/accounts/{membership}', 'platform/ai/accounts/{membership}',
                'platform/ai/accounts/{membership}/try', 'platform/ai/calls', 'platform/ai/caps', 'platform/ai/caps', 'platform/ai/departments/{department}', 'platform/ai/departments/{department}', 'platform/ai/new', 'platform/ai/tasks', 'platform/ai/tasks/{task}',
                'platform/ai/tasks/{task}', 'platform/ai/tasks/{task}/try', 'platform/ai/usage', 'platform/ai/{provider}', 'platform/ai/{provider}',
                'platform/ai/{provider}/edit', 'platform/ai/{provider}/models', 'platform/ai/{provider}/models/new',
                'platform/ai/{provider}/models/{model}', 'platform/ai/{provider}/models/{model}/edit', 'platform/ai/{provider}/test',
                'platform/billing', 'platform/billing/settings', 'platform/billing/{company}', 'platform/billing/{company}/invoices', 'platform/billing/{company}/invoices/{invoice}',
                'platform/billing/{company}/invoices/{invoice}/cancel', 'platform/billing/{company}/invoices/{invoice}/csv', 'platform/billing/{company}/invoices/{invoice}/paid',
                'platform/companies', 'platform/companies', 'platform/companies/new', 'platform/companies/{company}',
                'platform/companies/{company}', 'platform/companies/{company}/ai-consent', 'platform/companies/{company}/attribute-names', 'platform/companies/{company}/attribute-names/{name}', 'platform/companies/{company}/contracts', 'platform/companies/{company}/contracts/new',
                'platform/companies/{company}/contracts/{contract}', 'platform/companies/{company}/contracts/{contract}/edit',
                'platform/companies/{company}/edit', 'platform/companies/{company}/families', 'platform/companies/{company}/families/{family}',
                'platform/companies/{company}/families/{family}/cards', 'platform/companies/{company}/families/{family}/cards/build', 'platform/companies/{company}/families/{family}/cards/draft', 'platform/companies/{company}/families/{family}/check', 'platform/companies/{company}/families/{family}/defects.csv',
                'platform/companies/{company}/families/{family}/extract', 'platform/companies/{company}/families/{family}/facts', 'platform/companies/{company}/families/{family}/facts/check', 'platform/companies/{company}/families/{family}/live', 'platform/companies/{company}/families/{family}/reading/pause', 'platform/companies/{company}/families/{family}/reading/resume', 'platform/companies/{company}/families/{family}/sources', 'platform/companies/{company}/families/{family}/statements', 'platform/companies/{company}/invitations', 'platform/companies/{company}/invitations/new',
                'platform/companies/{company}/invitations/{invitation}', 'platform/companies/{company}/invitations/{invitation}/resend',
                'platform/companies/{company}/site', 'platform/companies/{company}/site', 'platform/companies/{company}/site/exports/{export}',
                'platform/companies/{company}/site/secret',
                'platform/companies/{company}/sources', 'platform/companies/{company}/sources/hosts', 'platform/companies/{company}/sources/hosts/{host}',
                'platform/companies/{company}/sources/{source}', 'platform/companies/{company}/sources/{source}/fetch',
                'platform/companies/{company}/sources/{source}/snapshots/{snapshot}', 'platform/companies/{company}/trusted-browsers',
                'points', 'points/badges', 'points/values', 'points/{line}/take-back',
                'profile', 'profile/boost', 'profile/notifications', 'profile/weekly-email',
                'publish', 'publish/batches', 'publish/batches/{batch}', 'publish/batches/{batch}/discard', 'publish/batches/{batch}/retry',
                'publish/batches/{batch}/roll-back', 'publish/batches/{batch}/sign', 'publish/policy', 'publish/policy',
                'publish/policy/{policy}/discard', 'publish/policy/{policy}/sign', 'publish/preview', 'publish/preview/internal',
                'reset-password', 'reset-password/{token}',
                'review', 'review/added', 'review/added/{addition}', 'review/added/{addition}/again', 'review/added/{addition}/discard', 'review/added/{addition}/send',
                'review/answers/{run}/rate', 'review/answers/{run}/retry',
                'review/families', 'review/families/{family}', 'review/families/{family}/add', 'review/families/{family}/add', 'review/families/{family}/test', 'review/families/{family}/test',
                'review/sessions', 'review/sessions/{session}', 'review/sessions/{session}/cards/{card}', 'review/sessions/{session}/decisions/{review}/undo', 'review/sessions/{session}/end',
                'review/tests', 'review/tests/{case}', 'review/tests/{case}/again', 'review/tests/{case}/remove', 'sign-in', 'sign-in/code', 'sign-in/code',
                'sign-in/link/{token}', 'sign-in/link/{token}', 'sign-out', 'site-sync', 'site-sync/batches/{batch}', 'site-sync/full', 'tasks', 'tasks/{task}', 'tasks/{task}/assign', 'tasks/{task}/claim', 'tasks/{task}/forward', 'tasks/{task}/give-back', 'theme', 'usage', 'usage/invoices/{invoice}', 'usage/invoices/{invoice}/csv', 'weekly-email/stop/{user}', 'weekly-email/stop/{user}', 'workspace', '{fallbackPlaceholder}'],
            $uris->sort()->values()->all(),
        );
    }
}
