{{--
    One activity log entry as a sentence, with the changed fields before and after.
    A field in "before" shows as before → after; permission lists show what was added and removed.
    :company adds the company name; :details adds the network address and device (full log screens).
--}}
@props(['entry', 'company' => false, 'details' => false])
@php
    $what = [
        'access.signed_in' => 'signed in',
        'access.signed_out' => 'signed out',
        'access.link_used' => 'used the sign-in link of a weekly email',
        'account.weekly_email_changed' => 'changed their weekly email',
        'company.created' => 'added the company',
        'company.updated' => 'changed the company',
        'contract.created' => 'added a contract',
        'contract.updated' => 'changed a contract',
        'workspace.opened' => 'opened the workspace as Super Admin',
        'access.sign_in_failed' => 'failed to sign in',
        'access.locked_out' => 'was locked out of sign-in for 15 minutes',
        'access.two_step_failed' => 'entered a wrong verification code',
        'access.two_step_enabled' => 'turned on two-step verification',
        'access.two_step_disabled' => 'turned off two-step verification',
        'access.two_step_moved' => 'moved two-step verification to a new phone',
        'access.two_step_reset' => 'reset two-step verification',
        'access.recovery_codes_replaced' => 'made new recovery codes',
        'access.password_set' => 'set their password',
        'access.password_changed' => 'changed their password',
        'access.password_reset' => 'set a new password from an emailed link',
        'access.password_link_sent' => 'asked for a password link',
        'access.password_link_created' => 'created a password link',
        'access.sessions_ended' => 'signed out of their other sessions',
        'access.browser_trusted' => 'trusted a browser',
        'access.browser_forgotten' => 'stopped trusting a browser',
        'access.browsers_forgotten' => 'stopped trusting all their browsers',
        'access.trusted_browser_reused' => 'used an old copy of a trusted browser key, so that browser is no longer trusted',
        'access.trusted_days_updated' => 'changed how long a browser can stay trusted',
        'company.trusted_browsers_updated' => "changed whether the company's people can trust browsers",
        'invitation.sent' => 'sent an invitation',
        'invitation.resent' => 'sent an invitation again',
        'invitation.cancelled' => 'cancelled an invitation',
        'invitation.accepted' => 'joined the company from an invitation',
        'membership.created' => 'gave an existing account access',
        'membership.updated' => "changed a person's access",
        'membership.disabled' => 'disabled a person in the company',
        'membership.enabled' => 'enabled a person in the company',
        'department.created' => 'added a department',
        'department.updated' => 'changed a department',
        'department.retired' => 'retired a department',
        'department.restored' => 'brought back a department',
        'account.disabled' => 'disabled an account',
        'account.enabled' => 'enabled an account',
        'activity.opened' => 'opened the activity log',
        'activity.exported' => 'exported the activity log',
        'ai.provider_created' => 'added an AI provider',
        'ai.provider_updated' => 'changed an AI provider',
        'ai.provider_tested' => 'tested the connection to an AI provider',
        'ai.model_created' => 'added an AI model',
        'ai.model_updated' => 'changed an AI model',
        'ai.route_updated' => 'changed the routing of an AI task',
        'ai.consent_updated' => 'changed which AI providers may receive internal knowledge',
        'ai.caps_updated' => 'changed the monthly AI spending caps',
        'ai.cap_alert' => 'warned that an AI spending cap is nearly used',
        'ai.cap_reached' => 'stopped new AI requests: a spending cap is reached',
        'ai.account_updated' => "changed a person's AI model, effort or budget",
        'ai.department_updated' => "changed a department's AI defaults",
        'ai.budget_mode_updated' => 'changed what happens when an AI budget is used',
        'ai.budget_reached' => "noted that a person's monthly AI budget is used",
        'ai.account_tried' => "tried a person's AI settings on the sample question",
        'ai.boost_requested' => 'asked for an AI effort boost',
        'ai.boost_granted' => 'granted an AI effort boost',
        'ai.boost_declined' => 'declined a request for an AI effort boost',
        'ai.boost_revoked' => 'ended an AI effort boost early',
        'connector.updated' => 'changed the site connection',
        'connector.secret_made' => 'made the site connection secret',
        'connector.secret_replaced' => 'replaced the site connection secret',
        'catalog.export_received' => 'received a catalog export',
        'catalog.export_failed' => 'marked a catalog export as failed',
        'catalog.family_checked' => 'made the defect report of a product family',
        'catalog.check_requested' => 'asked for the defect report of a product family',
        'catalog.report_exported' => 'downloaded the defect report of a product family',
        'catalog.sources_requested' => 'asked to list the sources of a product family',
        'catalog.source_refetch_requested' => 'asked to fetch a source again',
        'catalog.snapshot_downloaded' => 'downloaded a source snapshot',
        'catalog.source_host_added' => 'added a host to the allowed source list',
        'catalog.source_host_removed' => 'removed a host from the allowed source list',
        'knowledge.extraction_requested' => 'asked to read the sources of a product family',
        'knowledge.crosscheck_requested' => 'asked to cross-check the facts of a product family again',
        'knowledge.attribute_name_added' => 'added an attribute name to the company\'s list',
        'knowledge.attribute_name_removed' => 'removed an attribute name from the company\'s list',
        'knowledge.drafting_requested' => 'asked AI to draft the family questions of a product family',
        'knowledge.cards_built' => 'built the review cards of a product family again',
        'knowledge.fact_approved' => 'approved a fact',
        'knowledge.fact_corrected' => 'corrected a fact',
        'knowledge.fact_rejected' => 'rejected a fact',
        'knowledge.fact_back_to_draft' => 'sent a fact back for review',
        'knowledge.fact_made_public' => 'made a fact public',
        'knowledge.fact_made_internal' => 'kept a fact internal',
        'knowledge.facts_bulk_approved' => 'approved manufacturer specs in bulk',
        'knowledge.facts_bulk_undone' => 'undid a bulk approval of manufacturer specs',
        'knowledge.card_assigned' => 'gave a review card to a person',
        'knowledge.cards_assigned' => 'gave review cards to a person',
        'knowledge.gap_dismissed' => 'marked a gap as not a gap',
        'knowledge.gap_reopened' => 'opened a gap again',
        'knowledge.gaps_checked' => 'looked for gaps again',
        'knowledge.card_approved' => 'approved a drafted answer',
        'knowledge.card_corrected' => 'corrected a drafted answer',
        'knowledge.card_rejected' => 'marked a drafted answer as not true',
        'knowledge.card_internal' => 'kept a drafted answer internal',
        'knowledge.card_forwarded' => 'forwarded a review card to a person',
        'knowledge.text_added' => 'added knowledge in their own words',
        'knowledge.text_sent' => 'sent added statements for review',
        'knowledge.text_discarded' => 'discarded a text they added',
        'knowledge.added_approved' => 'approved a statement a colleague added',
        'knowledge.added_corrected' => 'corrected a statement a colleague added',
        'knowledge.added_rejected' => 'marked a statement a colleague added as not true',
        'knowledge.added_internal' => 'kept a statement a colleague added internal',
        'knowledge.card_decision_undone' => 'undid a review decision',
        'publish.policy_proposed' => 'proposed a version of the policy table',
        'publish.policy_signed' => 'signed the policy table',
        'publish.policy_discarded' => 'discarded a proposal for the policy table',
        'publish.batch_prepared' => 'prepared a publish batch',
        'publish.batch_signed' => 'signed a publish batch',
        'publish.batch_discarded' => 'discarded a publish batch',
        'publish.batch_retried' => 'tried a failed publish batch again',
        'publish.batch_stale' => 'marked a publish batch out of date, because the knowledge or the policy changed',
        'publish.batch_published' => 'published a batch to the public copy',
        'publish.batch_failed' => 'could not publish a batch',
        'publish.batch_rolling_back' => 'rolled back a publish batch',
        'publish.batch_rolled_back' => 'finished rolling back a publish batch',
        'publish.rollback_failed' => 'could not roll back a publish batch',
        'publish.facts_withdrawn' => 'took facts out of the public copy that may no longer be shown',
        'sync.batch_ready' => 'prepared a change batch for the site',
        'sync.batch_applying' => 'started applying a change batch on the site',
        'sync.batch_applied' => 'applied a change batch on the site',
        'sync.batch_undoing' => 'started undoing a change batch on the site',
        'sync.batch_undone' => 'undid a change batch on the site',
        'task.opened' => 'put an open question on the open board',
        'task.forwarded' => 'forwarded a task',
        'task.sent_to_board' => 'sent a task to the open board',
        'task.escalated' => 'forwarded a task a second time without an answer, so it went to the open board',
        'task.assigned' => 'gave a task to someone',
        'task.due_changed' => 'changed the due date of a task',
        'task.claimed' => 'claimed a task',
        'task.returned' => 'gave a task back to the open board',
        'task.expired' => 'sent a claimed task back to the open board after '.\App\Work\Tasks::CLAIM_DAYS.' days without an answer',
        'task.flagged' => 'flagged a task that waited too long',
        'task.done' => 'finished a task',
        'task.cancelled' => 'ended a task that is no longer needed',
        'discussion.commented' => 'wrote in a discussion',
        'discussion.comment_removed' => 'removed a comment in a discussion',
        'discussion.comment_added' => 'added a comment of theirs to the knowledge, for review',
        'review.session_started' => 'started a review session',
        'review.session_ended' => 'ended a review session',
        'review.test_asked' => 'asked a test question',
        'review.test_rated' => 'rated a test answer',
        'review.test_removed' => 'took a question out of the test set',
        'rewards.values_updated' => 'changed the point values',
        'rewards.points_taken_back' => 'took back points',
        'rewards.badge_earned' => 'gave a badge',
        'rewards.badges_updated' => 'changed the badge thresholds or the ranking switch',
        'ask.sent_to_board' => 'sent a question from Ask to the open board',
        'ask.withdrawn' => 'took a question back from the open board',
        'ask.general_changed' => 'changed whether Ask may give answers from outside the knowledge base',
        'advisor.settings_changed' => 'changed the website advisor\'s settings',
        'advisor.cap_reached' => 'stopped the website advisor for the rest of the day: a daily limit was reached',
        'advisor.case_added' => 'added a question to the advisor\'s test set',
        'advisor.case_changed' => 'changed a question of the advisor\'s test set',
        'advisor.case_removed' => 'took a question out of the advisor\'s test set',
        'advisor.cases_imported' => 'added questions to the advisor\'s test set',
        'advisor.test_started' => 'started a test run of the website advisor',
        'advisor.test_stopped' => 'stopped a test run of the website advisor',
        'advisor.test_finished' => 'finished a test run of the website advisor',
        'advisor.test_failed' => 'stopped a test run of the website advisor: it could not go on',
        'pilot.planned' => 'planned a pilot',
        'pilot.changed' => 'changed a pilot',
        'pilot.ended' => 'ended a pilot early',
        'pilot.cancelled' => 'cancelled a pilot',
        'pilot.decided' => 'decided on a pilot',
        'pilot.decision_changed' => 'changed the decision on a pilot',
        'pilot.feedback_given' => 'gave feedback on a pilot',
        'pilot.feedback_changed' => 'changed their feedback on a pilot',
        'chat.switched' => 'switched Messages on or off',
        'chat.message_removed' => 'removed a message of someone else in the room',
    ][$entry->action] ?? $entry->action;
    $labels = ['name' => 'Name', 'slug' => 'Short name', 'plan' => 'Plan', 'starts_on' => 'Starts on', 'ends_on' => 'Ends on',
        'status' => 'Status', 'source' => 'Source', 'contract_ref' => 'Reference', 'notes' => 'Notes',
        'email' => 'Email', 'account' => 'Account', 'level' => 'Level', 'method' => 'With', 'sessions' => 'Sessions',
        'device' => 'Browser', 'lock' => 'Locked', 'days' => 'Days', 'browsers' => 'Trusted browsers', 'trusted_browsers' => 'Can trust browsers',
        'department' => 'Department', 'permissions' => 'Permissions', 'scope' => 'Showing', 'person' => 'Person', 'area' => 'Area',
        'from' => 'From', 'to' => 'To', 'company' => 'Company',
        'kind' => 'Type', 'base_url' => 'Address', 'api_key' => 'Key', 'options' => 'Request options', 'internal_knowledge' => 'May receive internal knowledge',
        'active' => 'In use', 'ok' => 'Connected', 'note' => 'Result', 'model' => 'Model', 'label' => 'Label', 'input_price' => 'Input price',
        'cached_input_price' => 'Cached input price', 'output_price' => 'Output price', 'max_output_tokens' => 'Output limit', 'effort' => 'Effort',
        'task' => 'Task', 'main' => 'Main model', 'fallback' => 'Fallback', 'internal_providers' => 'Providers allowed internal knowledge',
        'cap' => 'Cap', 'month' => 'Month', 'spent' => 'Spent', 'limit' => $entry->action === 'ai.cap_reached' || $entry->action === 'ai.cap_alert' ? 'Cap' : 'Limit',
        'ceiling' => 'Effort ceiling', 'budget' => 'Monthly budget', 'when_used' => 'When a budget is used', 'until' => 'Until', 'reason' => 'Reason',
        'site_url' => 'Site address', 'secret' => 'Secret', 'family' => 'Family', 'items' => 'Products', 'site_user' => 'Sent by', 'products' => 'Products', 'defects' => 'Defects', 'on' => 'On', 'told' => 'People told', 'written_by' => 'Written by',
        'characters' => 'Characters', 'question' => 'Question', 'statements' => 'Statements',
        'queued' => 'Queued', 'busy' => 'Already in the queue', 'read' => 'Already read', 'sources' => 'Sources', 'same_as' => 'Same as',
        'questions' => 'Questions', 'changed' => match (true) { $entry->action === 'knowledge.gaps_checked' => 'Gaps changed', str_starts_with($entry->action, 'publish.') => 'Changed', default => 'Cards changed' },
        'number' => 'Batch', 'added' => 'Added', 'removed' => 'Removed', 'more' => 'Left for the next batch', 'skipped' => 'Left out',
        'rules' => 'Rules', 'version' => 'Version', 'because' => 'Because', 'undone' => 'Taken back', 'restored' => 'Put back',
        'left_out' => 'Not put back', 'reasons' => 'Why', 'facts' => 'Facts',
        'set' => 'Products updated', 'cleared' => 'Products cleared', 'full' => 'Every product', 'replaces' => 'Replaces batch',
        'written' => 'Facts written', 'missing' => 'No longer on the site', 'on_site_by' => 'On the site by',
        'assignee' => 'Given to', 'with_note' => 'With a note', 'cards' => 'Cards', 'gap' => 'Gap', 'families' => 'Families',
        'card' => 'Card', 'session' => 'Session', 'on_behalf' => 'On the company\'s behalf', 'minutes' => 'Minutes', 'ended' => 'Ended',
        'decision' => 'Decision', 'with_reason' => 'With a reason', 'outcome' => 'Outcome',
        'rating' => 'Rating', 'wrong_or_missing' => 'What is wrong or missing', 'answer' => 'Answer',
        'owner' => 'With', 'why' => 'Why', 'by' => 'By', 'forwards' => 'Forwards', 'asked_for' => 'Asked for', 'due_on' => 'Due',
        'state' => 'State',
        'weekly_email' => 'Weekly email', 'day' => 'Day', 'hour' => 'From', 'timezone' => 'Time zone', 'link' => 'Link',
        'fast' => 'Decided in under '.\App\Knowledge\Review::FAST_SECONDS.' seconds', 'line' => 'Line', 'rule' => 'For', 'points' => 'Points', 'badge' => 'Badge',
        'general_answers' => 'Answers from outside the knowledge base', 'answers' => 'Answers the question',
        'test runs' => 'Test runs', 'override' => 'Override, because', 'without a passing run' => 'Without a passing run'];
    if (str_starts_with((string) $entry->action, 'pilot.')) {
        $labels = ['pilot' => 'Pilot', 'family' => 'Family', 'from' => 'First day', 'to' => 'Last day', 'people' => 'People',
            'targets' => 'Targets', 'aim' => 'What it wants to learn', 'ended' => 'Ended', 'decision' => 'Decision', 'reason' => 'Why',
            'feedback' => 'Feedback'] + $labels;
    }
    if (str_starts_with((string) $entry->action, 'chat.')) {
        $labels = ['messages' => 'Messages', 'in' => 'In'] + $labels;
    }
    if (str_starts_with((string) $entry->action, 'advisor.')) {
        $labels = ['enabled' => 'Answers on the site'] + array_map(fn (array $limit) => $limit[3], \App\Advisor\Settings::LIMITS)
            + ['cap' => 'Limit', 'limit' => 'Limit', 'used' => 'Used', 'test runs' => 'Test runs', 'override' => 'Override, because',
                'without a passing run' => 'Without a passing run', 'run' => 'Run', 'result' => 'Result', 'products' => 'Right products',
                'must hand over' => 'Must be handed over', 'questions' => 'Questions', 'model' => 'Setup'] + $labels;
    }
    if ($entry->action === 'rewards.values_updated') {
        $labels = array_map(fn (array $rule) => $rule[0], \App\Rewards\Points::RULES + \App\Rewards\Points::LIMITS) + $labels;
    }
    if ($entry->action === 'rewards.badges_updated') {
        $labels = array_map(fn (string $key) => \App\Rewards\Badges::name($key, [$key => 'N']).' needs', array_combine(array_keys(\App\Rewards\Badges::BADGES), array_keys(\App\Rewards\Badges::BADGES)))
            + [\App\Rewards\Badges::RANKING => 'Ranking of people shown to everyone'] + $labels;
    }
    $levels = \App\Models\Membership::LEVELS;
    $show = fn ($value, $field = null) => match (true) {
        $value === null || $value === '' || $value === [] => 'empty',
        $field === 'level' => $levels[$value] ?? (string) $value,
        $field === 'scope' => ['all' => 'everything in the company', 'department' => 'their department', 'own' => 'their own', 'platform' => 'the whole platform'][$value] ?? (string) $value,
        $field === 'area' => \App\Activity\LogFilter::AREAS[$value][0] ?? (string) $value,
        is_array($value) && array_is_list($value) => implode(', ', array_map('strval', $value)),
        is_bool($value) => $value ? 'yes' : 'no',
        is_scalar($value) => (string) $value,
        default => json_encode($value),
    };
    $before = (array) ($entry->before ?? []);
@endphp
<div class="event">
    <span @class(['avatar', 'avatar-system' => ! $entry->user]) aria-hidden="true">{{ $entry->user?->initials() ?? 'S' }}</span>
    <div class="row-main">
        <span><strong>{{ $entry->user?->name ?? (['guest' => 'Someone', 'connector' => 'The site connector'][$entry->actor] ?? 'System') }}</strong> {{ $what }}</span>
        @if ($entry->after)
            <span class="change">
                @foreach ($entry->after as $field => $value)
                    @if ($field === 'permissions' && array_key_exists($field, $before) && is_array($value))
                        @php($diff = array_filter([
                            ($added = array_diff($value, (array) $before[$field])) ? 'added '.implode(', ', $added) : null,
                            ($removed = array_diff((array) $before[$field], $value)) ? 'removed '.implode(', ', $removed) : null,
                        ]))
                        <b>{{ $labels[$field] }}</b> {{ $diff ? implode('; ', $diff) : 'unchanged' }}@if (! $loop->last) · @endif
                    @elseif (array_key_exists($field, $before))
                        <b>{{ $labels[$field] ?? $field }}</b> {{ $show($before[$field], $field) }} → {{ $show($value, $field) }}@if (! $loop->last) · @endif
                    @elseif ($value !== null && $field !== 'source')
                        <b>{{ $labels[$field] ?? $field }}</b> {{ $show($value, $field) }}@if (! $loop->last) · @endif
                    @endif
                @endforeach
            </span>
        @endif
        <span class="row-meta"><time datetime="{{ $entry->created_at->toIso8601String() }}">{{ $entry->created_at->format('j M Y, H:i') }} UTC</time>@if ($company) · {{ $entry->tenant?->name ?? 'Platform' }}@endif @if ($details && $entry->ip_address) · {{ $entry->ip_address }}@endif @if ($details && $entry->device) · {{ \App\Http\Controllers\Account\SecurityController::device($entry->device) }}@endif</span>
    </div>
</div>
