<?php

declare(strict_types=1);

namespace Modules\Automations\Domain;

/**
 * An automation's definition (#245): a trigger, entry conditions, an optional exit, settings and steps. Stored as jsonb,
 * checked here on every save (a draft may be incomplete: `problems($raw, draft: true)` only refuses what could never be
 * valid) and fully on publish.
 *
 * ```
 * {"trigger": {"type": "keyword", "keywords": ["السعر", "price"], "match": "word"},
 *  "conditions": [{"field": "contact.tier", "op": "neq", "value": "vip"}],
 *  "exit": {"on_order": true},
 *  "settings": {"purpose": "utility", "cooldown_minutes": 60, "once_per_contact": false},
 *  "steps": [{"id": "answer", "type": "send_text", "text": {"ar": "…", "en": "…"}}, …]}
 * ```
 *
 * Steps run in order unless a step names its `next` (a step id, or null to end); a branch names `then` and `else`.
 * The graph must have no cycle (a run takes each step at most once: that is what makes a step idempotent), and every
 * step must be reachable from the first.
 */
final readonly class Definition
{
    public const int MAX_STEPS = 50;

    public const int MAX_BYTES = 65536;

    public const int MAX_CONDITIONS = 10;

    public const int MAX_KEYWORDS = 30;

    public const int MAX_WAIT_MINUTES = 129_600; // 90 days

    public const int MAX_TEXT = 1024;

    /** @param array<string, mixed> $raw a definition problems() accepted */
    private function __construct(public array $raw) {}

    /** @param array<string, mixed> $raw */
    public static function of(array $raw): self
    {
        return new self($raw);
    }

    public function trigger(): TriggerType
    {
        return TriggerType::from((string) $this->triggerParams()['type']);
    }

    /** @return array<string, mixed> */
    public function triggerParams(): array
    {
        return is_array($this->raw['trigger'] ?? null) ? $this->raw['trigger'] : [];
    }

    /** @return list<array{field: string, op: string, value?: mixed}> */
    public function conditions(): array
    {
        /** @var list<array{field: string, op: string, value?: mixed}> */
        return array_values(is_array($this->raw['conditions'] ?? null) ? $this->raw['conditions'] : []);
    }

    public function exitsOnOrder(): bool
    {
        return (bool) ($this->raw['exit']['on_order'] ?? false);
    }

    /** marketing or utility: how free-form texts count for consent and quiet hours (templates go by their category) */
    public function purpose(): string
    {
        return ($this->raw['settings']['purpose'] ?? 'utility') === 'marketing' ? 'marketing' : 'utility';
    }

    public function cooldownMinutes(): int
    {
        return (int) ($this->raw['settings']['cooldown_minutes'] ?? 0);
    }

    public function oncePerContact(): bool
    {
        return (bool) ($this->raw['settings']['once_per_contact'] ?? false);
    }

    /** @return list<array<string, mixed>> */
    public function steps(): array
    {
        return array_values(is_array($this->raw['steps'] ?? null) ? $this->raw['steps'] : []);
    }

    public function firstStepId(): ?string
    {
        $first = $this->steps()[0]['id'] ?? null;

        return is_string($first) ? $first : null;
    }

    /** @return array<string, mixed>|null */
    public function step(string $id): ?array
    {
        foreach ($this->steps() as $step) {
            if (($step['id'] ?? null) === $id) {
                return $step;
            }
        }

        return null;
    }

    /** The step after `$id` when it doesn't branch: its `next` (null ends), else the following one in the list. */
    public function nextAfter(string $id): ?string
    {
        $steps = $this->steps();
        foreach ($steps as $i => $step) {
            if (($step['id'] ?? null) !== $id) {
                continue;
            }
            if (array_key_exists('next', $step)) {
                return is_string($step['next']) ? $step['next'] : null;
            }
            $following = $steps[$i + 1]['id'] ?? null;

            return is_string($following) ? $following : null;
        }

        return null;
    }

    /** @return list<StepType> */
    public function stepTypes(): array
    {
        $out = [];
        foreach ($this->steps() as $step) {
            $type = StepType::tryFrom((string) ($step['type'] ?? ''));
            if ($type !== null) {
                $out[] = $type;
            }
        }

        return $out;
    }

    /**
     * What is wrong, by path ("steps.2.text": ["…"]). A draft is only held to the shape and the limits (an empty step
     * list, a missing trigger or a dangling `next` are fine while editing).
     *
     * @return array<string, list<string>>
     */
    public static function problems(mixed $raw, bool $draft = false): array
    {
        if (! is_array($raw)) {
            return ['definition' => ['The definition is an object.']];
        }
        $encoded = json_encode($raw, JSON_UNESCAPED_UNICODE);
        if ($encoded === false || strlen($encoded) > self::MAX_BYTES) {
            return ['definition' => ['The definition is too big (64 KB at most).']];
        }
        $errors = [];
        $add = function (string $path, string $message) use (&$errors): void {
            $errors[$path][] = $message;
        };

        $trigger = $raw['trigger'] ?? null;
        if ($trigger === null) {
            if (! $draft) {
                $add('trigger', 'Choose what starts the automation.');
            }
        } else {
            self::checkTrigger($trigger, $add);
        }

        $conditions = $raw['conditions'] ?? [];
        if (! is_array($conditions) || ! array_is_list($conditions) || count($conditions) > self::MAX_CONDITIONS) {
            $add('conditions', 'Up to '.self::MAX_CONDITIONS.' conditions, as a list.');
        } else {
            foreach ($conditions as $i => $c) {
                foreach (Condition::problems($c) as $p) {
                    $add("conditions.{$i}", $p);
                }
            }
        }

        $exit = $raw['exit'] ?? [];
        if (! is_array($exit) || (isset($exit['on_order']) && ! is_bool($exit['on_order'])) || array_diff(array_keys($exit), ['on_order']) !== []) {
            $add('exit', 'The exit is {"on_order": true|false}.');
        }

        $settings = $raw['settings'] ?? [];
        if (! is_array($settings) || array_diff(array_keys($settings), ['purpose', 'cooldown_minutes', 'once_per_contact']) !== []) {
            $add('settings', 'Settings are purpose, cooldown_minutes and once_per_contact.');
        } else {
            if (isset($settings['purpose']) && ! in_array($settings['purpose'], ['utility', 'marketing'], true)) {
                $add('settings.purpose', 'utility or marketing.');
            }
            if (isset($settings['cooldown_minutes']) && (! is_int($settings['cooldown_minutes']) || $settings['cooldown_minutes'] < 0 || $settings['cooldown_minutes'] > 43_200)) {
                $add('settings.cooldown_minutes', 'From 0 to 43,200 minutes (30 days).');
            }
            if (isset($settings['once_per_contact']) && ! is_bool($settings['once_per_contact'])) {
                $add('settings.once_per_contact', 'true or false.');
            }
        }

        $steps = $raw['steps'] ?? [];
        if (! is_array($steps) || ! array_is_list($steps)) {
            $add('steps', 'Steps are a list.');

            return $errors;
        }
        if (count($steps) > self::MAX_STEPS) {
            $add('steps', 'Up to '.self::MAX_STEPS.' steps.');

            return $errors;
        }
        if ($steps === [] && ! $draft) {
            $add('steps', 'Add at least one step.');
        }

        $ids = [];
        foreach ($steps as $i => $step) {
            $id = is_array($step) ? ($step['id'] ?? null) : null;
            if (! is_string($id) || preg_match('/^[a-z0-9_-]{1,32}$/', $id) !== 1) {
                $add("steps.{$i}.id", 'A step id is 1 to 32 lower case letters, digits, _ or -.');
            } elseif (isset($ids[$id])) {
                $add("steps.{$i}.id", "Two steps are called \"{$id}\".");
            } else {
                $ids[$id] = $i;
            }
            if (is_array($step)) {
                self::checkStep($step, "steps.{$i}", $add);
            }
        }

        if (! $draft && $errors === []) {
            self::checkGraph($steps, $ids, $add);
        }

        return $errors;
    }

    /** @param callable(string, string): void $add */
    private static function checkTrigger(mixed $trigger, callable $add): void
    {
        $type = is_array($trigger) ? TriggerType::tryFrom((string) ($trigger['type'] ?? '')) : null;
        if (! is_array($trigger) || $type === null) {
            $add('trigger.type', 'Unknown trigger. One of: '.implode(', ', TriggerType::values()).'.');

            return;
        }
        $allowed = ['type'];
        switch ($type) {
            case TriggerType::Keyword:
                $allowed = ['type', 'keywords', 'match'];
                $keywords = $trigger['keywords'] ?? null;
                if (! is_array($keywords) || ! array_is_list($keywords) || $keywords === [] || count($keywords) > self::MAX_KEYWORDS) {
                    $add('trigger.keywords', 'From 1 to '.self::MAX_KEYWORDS.' keywords.');
                } else {
                    foreach ($keywords as $i => $k) {
                        if (! is_string($k) || TextNormalizer::fold($k) === '' || mb_strlen($k) > 100) {
                            $add("trigger.keywords.{$i}", 'A keyword is 1 to 100 characters with a letter or digit.');
                        }
                    }
                }
                if (isset($trigger['match']) && ! in_array($trigger['match'], KeywordMatcher::MODES, true)) {
                    $add('trigger.match', 'exact, word or contains.');
                }
                break;
            case TriggerType::ButtonReply:
                $allowed = ['type', 'reply_ids'];
                $ids = $trigger['reply_ids'] ?? null;
                if ($ids !== null && (! is_array($ids) || ! array_is_list($ids) || count($ids) > self::MAX_KEYWORDS
                    || array_filter($ids, fn (mixed $id): bool => ! is_string($id) || $id === '' || mb_strlen($id) > 256) !== [])) {
                    $add('trigger.reply_ids', 'Up to '.self::MAX_KEYWORDS.' button or row ids (1 to 256 characters each); none for any reply.');
                }
                break;
            case TriggerType::MessageReceived:
                $allowed = ['type', 'new_conversation_only'];
                if (isset($trigger['new_conversation_only']) && ! is_bool($trigger['new_conversation_only'])) {
                    $add('trigger.new_conversation_only', 'true or false.');
                }
                break;
            case TriggerType::CampaignReply:
                $allowed = ['type', 'within_hours'];
                self::intIn($trigger, 'within_hours', 1, 168, 'trigger', $add);
                break;
            case TriggerType::CartAbandoned:
                $allowed = ['type', 'after_minutes'];
                self::intIn($trigger, 'after_minutes', 15, 10_080, 'trigger', $add);
                break;
            case TriggerType::ContactTagged:
                $allowed = ['type', 'tag_id'];
                if (! is_string($trigger['tag_id'] ?? null) || Condition::problems(['field' => 'contact.tag', 'op' => 'has', 'value' => $trigger['tag_id']]) !== []) {
                    $add('trigger.tag_id', 'Choose a tag.');
                }
                break;
            case TriggerType::CustomerInactive:
                $allowed = ['type', 'days'];
                if (! isset($trigger['days'])) {
                    $add('trigger.days', 'How many days without an order (7 to 365).');
                }
                self::intIn($trigger, 'days', 7, 365, 'trigger', $add);
                break;
            default:
                break;
        }
        $extra = array_diff(array_keys($trigger), $allowed);
        if ($extra !== []) {
            $add('trigger', 'Unknown field(s) for this trigger: '.implode(', ', $extra).'.');
        }
    }

    /**
     * @param  array<mixed>  $step
     * @param  callable(string, string): void  $add
     */
    private static function checkStep(array $step, string $path, callable $add): void
    {
        $type = StepType::tryFrom((string) ($step['type'] ?? ''));
        if ($type === null) {
            $add("{$path}.type", 'Unknown step. One of: '.implode(', ', StepType::values()).'.');

            return;
        }
        $common = ['id', 'type', 'next'];
        $allowed = match ($type) {
            StepType::SendText => ['text', 'number_id'],
            StepType::SendTemplate => ['template', 'number_id'],
            StepType::Wait => ['minutes'],
            StepType::Branch => ['condition', 'then', 'else'],
            StepType::Tag => ['tag_id', 'action'],
            StepType::Assign => ['user_id', 'team_id'],
            StepType::Handoff => ['user_id', 'team_id', 'note'],
            StepType::SetField => ['key', 'value'],
            StepType::CreateNote => ['text'],
            StepType::Webhook => ['url'],
            StepType::Stop => [],
        };
        $extra = array_diff(array_keys($step), [...$common, ...$allowed]);
        if ($extra !== []) {
            $add($path, 'Unknown field(s) for a '.$type->value.' step: '.implode(', ', $extra).'.');
        }
        if (array_key_exists('next', $step) && $step['next'] !== null && ! is_string($step['next'])) {
            $add("{$path}.next", 'The next step\'s id, or null to end.');
        }
        if ($type === StepType::Branch && array_key_exists('next', $step)) {
            $add("{$path}.next", 'A branch goes on through then and else.');
        }
        if (in_array($type, [StepType::Stop, StepType::Handoff], true) && ($step['next'] ?? null) !== null) {
            $add("{$path}.next", 'This step ends the run: nothing comes after it.');
        }

        switch ($type) {
            case StepType::SendText:
                $text = $step['text'] ?? null;
                if (! is_array($text) || array_diff(array_keys($text), ['ar', 'en']) !== []
                    || array_filter($text, fn (mixed $t): bool => is_string($t) && trim($t) !== '') === []) {
                    $add("{$path}.text", 'The text in Arabic, English or both: {"ar": "…", "en": "…"}.');
                } else {
                    foreach ($text as $lang => $t) {
                        self::checkText($t, "{$path}.text.{$lang}", self::MAX_TEXT, $add, nullable: true);
                    }
                }
                self::optionalUuid($step, 'number_id', $path, $add);
                break;
            case StepType::SendTemplate:
                $template = $step['template'] ?? null;
                if (! is_array($template) || ! is_string($template['name'] ?? null) || preg_match('/^[a-z0-9_]{1,512}$/', $template['name']) !== 1
                    || ! is_string($template['language'] ?? null) || preg_match('/^[a-zA-Z]{2,3}([_-][a-zA-Z0-9]{2,8})?$/', $template['language']) !== 1
                    || array_diff(array_keys($template), ['name', 'language', 'params']) !== []) {
                    $add("{$path}.template", 'An approved template: {"name": "…", "language": "ar", "params": ["{{contact.name}}"]}.');
                } else {
                    $params = $template['params'] ?? [];
                    if (! is_array($params) || ! array_is_list($params) || count($params) > 10) {
                        $add("{$path}.template.params", 'Up to 10 body parameters, as a list.');
                    } else {
                        foreach ($params as $i => $p) {
                            self::checkText($p, "{$path}.template.params.{$i}", 200, $add);
                        }
                    }
                }
                self::optionalUuid($step, 'number_id', $path, $add);
                break;
            case StepType::Wait:
                self::intIn($step, 'minutes', 1, self::MAX_WAIT_MINUTES, $path, $add, required: true);
                break;
            case StepType::Branch:
                foreach (Condition::problems($step['condition'] ?? null) as $p) {
                    $add("{$path}.condition", $p);
                }
                foreach (['then', 'else'] as $k) {
                    if (! array_key_exists($k, $step) || ($step[$k] !== null && ! is_string($step[$k]))) {
                        $add("{$path}.{$k}", 'A step id, or null to end.');
                    }
                }
                break;
            case StepType::Tag:
                self::optionalUuid($step, 'tag_id', $path, $add, required: true);
                if (! in_array($step['action'] ?? 'add', ['add', 'remove'], true)) {
                    $add("{$path}.action", 'add or remove.');
                }
                break;
            case StepType::Assign:
            case StepType::Handoff:
                self::optionalUuid($step, 'user_id', $path, $add);
                self::optionalUuid($step, 'team_id', $path, $add);
                if ($type === StepType::Assign && ! isset($step['user_id']) && ! isset($step['team_id'])) {
                    $add($path, 'Assign to a person (user_id), a team (team_id) or both.');
                }
                if (isset($step['note'])) {
                    self::checkText($step['note'], "{$path}.note", 500, $add);
                }
                break;
            case StepType::SetField:
                if (! is_string($step['key'] ?? null) || preg_match('/^[a-z0-9_]{1,40}$/', $step['key']) !== 1) {
                    $add("{$path}.key", 'A custom field\'s key.');
                }
                self::checkText($step['value'] ?? null, "{$path}.value", 500, $add, nullable: true);
                break;
            case StepType::CreateNote:
                self::checkText($step['text'] ?? null, "{$path}.text", 1000, $add);
                break;
            case StepType::Webhook:
                $url = $step['url'] ?? null;
                if (! is_string($url) || strlen($url) > 2048 || ! str_starts_with(strtolower($url), 'https://')) {
                    $add("{$path}.url", 'An https address.');
                }
                break;
            case StepType::Stop:
                break;
        }
    }

    /**
     * @param  list<mixed>  $steps
     * @param  array<string, int>  $ids
     * @param  callable(string, string): void  $add
     */
    private static function checkGraph(array $steps, array $ids, callable $add): void
    {
        $edges = [];
        foreach ($steps as $i => $step) {
            if (! is_array($step) || ! is_string($step['id'] ?? null)) {
                continue;
            }
            $id = $step['id'];
            $targets = [];
            if (($step['type'] ?? null) === StepType::Branch->value) {
                $targets = ['then' => $step['then'] ?? null, 'else' => $step['else'] ?? null];
            } elseif (($step['type'] ?? null) !== StepType::Stop->value && ($step['type'] ?? null) !== StepType::Handoff->value) {
                $targets = ['next' => array_key_exists('next', $step) ? $step['next'] : ($steps[$i + 1]['id'] ?? null)];
            }
            $edges[$id] = [];
            foreach ($targets as $key => $target) {
                if ($target === null) {
                    continue;
                }
                if (! is_string($target) || ! isset($ids[$target])) {
                    $add("steps.{$i}.{$key}", 'No step is called "'.(is_string($target) ? $target : '?').'".');

                    continue;
                }
                $edges[$id][] = $target;
            }
        }

        // a cycle would take a step twice; every step must be reachable from the first
        $state = [];
        $cycle = false;
        $visit = function (string $id) use (&$visit, &$state, &$cycle, $edges): void {
            $state[$id] = 1;
            foreach ($edges[$id] ?? [] as $to) {
                if (($state[$to] ?? 0) === 1) {
                    $cycle = true;
                } elseif (($state[$to] ?? 0) === 0) {
                    $visit($to);
                }
            }
            $state[$id] = 2;
        };
        $first = array_key_first($ids);
        if ($first !== null) {
            $visit($first);
        }
        if ($cycle) {
            $add('steps', 'The steps loop back: a run takes each step at most once.');
        }
        foreach ($ids as $id => $i) {
            if (! isset($state[$id])) {
                $add("steps.{$i}", "No path reaches the step \"{$id}\" from the first step.");
            }
        }
    }

    /** @param callable(string, string): void $add */
    private static function checkText(mixed $text, string $path, int $max, callable $add, bool $nullable = false): void
    {
        if ($text === null && $nullable) {
            return;
        }
        if (! is_string($text) || trim($text) === '' || mb_strlen($text) > $max) {
            $add($path, "A text of 1 to {$max} characters.");

            return;
        }
        $unknown = Placeholders::unknown($text);
        if ($unknown !== []) {
            $add($path, 'Unknown variable(s): '.implode(', ', $unknown).'. Allowed: '.implode(', ', Placeholders::ALLOWED).'.');
        }
    }

    /**
     * @param  array<mixed>  $data
     * @param  callable(string, string): void  $add
     */
    private static function intIn(array $data, string $key, int $min, int $max, string $path, callable $add, bool $required = false): void
    {
        if (! array_key_exists($key, $data)) {
            if ($required) {
                $add("{$path}.{$key}", "From {$min} to {$max}.");
            }

            return;
        }
        if (! is_int($data[$key]) || $data[$key] < $min || $data[$key] > $max) {
            $add("{$path}.{$key}", "From {$min} to {$max}.");
        }
    }

    /**
     * @param  array<mixed>  $data
     * @param  callable(string, string): void  $add
     */
    private static function optionalUuid(array $data, string $key, string $path, callable $add, bool $required = false): void
    {
        $value = $data[$key] ?? null;
        if ($value === null && ! $required) {
            return;
        }
        if (! is_string($value) || preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i', $value) !== 1) {
            $add("{$path}.{$key}", 'An id.');
        }
    }
}
