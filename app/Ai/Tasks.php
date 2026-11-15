<?php

namespace App\Ai;

use InvalidArgumentException;

/**
 * The AI tasks of the platform (system plan 8.5) and their versioned prompt
 * files in resources/ai/tasks/<task>/<version>/: system.md, prompt.md,
 * schema.json and sample.json (the input "Try" sends).
 *
 * data: "public" tasks read public material only; "internal" tasks read
 * internal facts or staff input and run only on providers that may receive
 * internal knowledge (plan 8.4). A caller can mark one run internal; it can
 * never mark an internal task public.
 *
 * personal: a person uses the task directly (AI chat, Test, restating a
 * correction, splitting added text), so it runs with their model, effort and
 * budget (plan 8.7, TaskRunner::personal). Pipeline work keeps the routing.
 */
final class Tasks
{
    public const ALL = [
        'extract_statements' => [
            'label' => 'Extract statements',
            'about' => 'Reads one source, such as a datasheet, and lists what it states about the product, each with its exact quote.',
            'data' => 'public', 'version' => 'v2', 'inputs' => ['product', 'part', 'source'], 'max_output_tokens' => 6000, 'effort' => 'standard',
        ],
        'draft_selection_knowledge' => [
            'label' => 'Draft selection knowledge',
            'about' => 'Drafts two to four short answers to one family question (applications, limits, buyers, what customers ask) from the family\'s facts, each naming the facts it rests on.',
            'data' => 'internal', 'version' => 'v2', 'inputs' => ['family', 'products', 'question', 'facts'], 'max_output_tokens' => 2000, 'effort' => 'standard',
        ],
        'restate_correction' => [
            'label' => 'Restate a correction',
            'about' => 'Rewrites a statement with the correction a reviewer typed, in the same style, without adding anything.',
            'data' => 'internal', 'version' => 'v1', 'inputs' => ['statement', 'correction'], 'max_output_tokens' => 1500, 'effort' => 'light',
            'personal' => true,
        ],
        'split_added_text' => [
            'label' => 'Split added text',
            'about' => 'Splits what a person of the company wrote about a product family into separate statements, each with the exact words it comes from, its topic and its product.',
            'data' => 'internal', 'version' => 'v2', 'inputs' => ['family', 'about', 'question', 'products', 'topics', 'text'], 'max_output_tokens' => 4000, 'effort' => 'light',
            'personal' => true,
        ],
        'answer' => [
            'label' => 'Answer a question',
            'about' => 'Answers a question from the facts it is given only, naming the facts it used, or says what is missing.',
            'data' => 'public', 'version' => 'v1', 'inputs' => ['question', 'facts'], 'max_output_tokens' => 3000, 'effort' => 'standard',
            'personal' => true,
        ],
        'test_answer' => [
            'label' => 'Answer a test question',
            'about' => 'Answers a customer question a person of the company asks to test what the advisor would say, from the family\'s checked specifications and answers only, each sentence naming its sources.',
            'data' => 'internal', 'version' => 'v1', 'inputs' => ['family', 'about', 'question', 'sources'], 'max_output_tokens' => 2500, 'effort' => 'standard',
            'personal' => true,
        ],
        'chat_answer' => [
            'label' => 'Answer in Ask',
            'about' => 'Answers a question a person of the company asks in Ask, from the company\'s checked specifications and answers only, each sentence naming its sources, or says what is missing.',
            'data' => 'internal', 'version' => 'v1', 'inputs' => ['families', 'conversation', 'question', 'sources'], 'max_output_tokens' => 2500, 'effort' => 'standard',
            'personal' => true,
        ],
        'chat_general' => [
            'label' => 'General answer in Ask',
            'about' => 'Answers a question in Ask from general knowledge, when the company\'s knowledge has none and the company allows general answers. Shown as not from the knowledge base.',
            'data' => 'internal', 'version' => 'v1', 'inputs' => ['conversation', 'question'], 'max_output_tokens' => 2000, 'effort' => 'light',
            'personal' => true,
        ],
        // The public advisor (docs/ADVISOR.md): reads the public copy and a visitor's words only, on the system routing.
        'advisor_answer' => [
            'label' => 'Answer on the website',
            'about' => 'Answers a visitor\'s question on the company\'s website from the published product information only, each sentence naming its facts, and says when a colleague should take over.',
            'data' => 'public', 'version' => 'v1', 'inputs' => ['company', 'families', 'conversation', 'question', 'products', 'facts'], 'max_output_tokens' => 1500, 'effort' => 'light',
        ],
    ];

    public static function exists(string $task): bool
    {
        return isset(self::ALL[$task]);
    }

    /** @throws InvalidArgumentException for a task that is not in the list */
    public static function get(string $task): array
    {
        if (! self::exists($task)) {
            throw new InvalidArgumentException("Unknown AI task: {$task}");
        }

        return self::ALL[$task] + ['name' => $task];
    }

    /** @return array<string, array> the tasks a person uses directly, by name */
    public static function personal(): array
    {
        return array_filter(self::ALL, fn (array $task) => ! empty($task['personal']));
    }

    public static function internal(string $task): bool
    {
        return self::get($task)['data'] === 'internal';
    }

    public static function system(string $task): string
    {
        return self::file($task, 'system.md');
    }

    public static function schema(string $task): array
    {
        return json_decode(self::file($task, 'schema.json'), true, 64, JSON_THROW_ON_ERROR);
    }

    public static function sample(string $task): array
    {
        return json_decode(self::file($task, 'sample.json'), true, 64, JSON_THROW_ON_ERROR);
    }

    /**
     * The request text: the template with each {{input}} filled in (lists and
     * objects as JSON), then the schema the answer must follow.
     *
     * @throws InvalidArgumentException when an input is missing
     */
    public static function prompt(string $task, array $inputs): string
    {
        $definition = self::get($task);
        $fill = [];
        foreach ($definition['inputs'] as $name) {
            if (! array_key_exists($name, $inputs)) {
                throw new InvalidArgumentException("The {$task} task needs the input \"{$name}\".");
            }
            $value = $inputs[$name];
            $value = is_string($value) ? $value : json_encode($value, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            $fill['{{'.$name.'}}'] = trim((string) $value);
        }
        // One pass, so text inside an input is never filled in again.
        $text = strtr(self::file($task, 'prompt.md'), $fill);

        return rtrim($text)."\n\nAnswer with one JSON object only, no other text, that follows this JSON schema:\n"
            .json_encode(self::schema($task), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
    }

    public static function repair(): string
    {
        return (string) file_get_contents(resource_path('ai/repair.md'));
    }

    private static function file(string $task, string $name): string
    {
        $path = resource_path('ai/tasks/'.$task.'/'.self::get($task)['version'].'/'.$name);
        if (! is_file($path)) {
            throw new InvalidArgumentException("Missing prompt file: {$task}/{$name}");
        }

        return (string) file_get_contents($path);
    }
}
