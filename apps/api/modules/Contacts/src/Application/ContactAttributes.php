<?php

declare(strict_types=1);

namespace Modules\Contacts\Application;

use App\Support\Http\Problem;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Modules\Contacts\Domain\AttributeType;
use Modules\Contacts\Infrastructure\Models\AttributeDefinition;

/**
 * The workspace's custom contact attributes (#73): a small schema (text, number, date, select) and the values checked
 * against it. Values live on the contact (`attributes` jsonb); a key removed from the schema keeps its stored values
 * hidden, and they come back if the key is added again.
 */
final class ContactAttributes
{
    public function __construct(private readonly ContactActivity $activity) {}

    /** @return list<array{key: string, label: string, type: string, options: list<string>}> */
    public function definitions(): array
    {
        return array_values(AttributeDefinition::query()->orderBy('position')->orderBy('key')->get()
            ->map(fn (AttributeDefinition $d): array => ['key' => $d->key, 'label' => $d->label, 'type' => $d->type->value, 'options' => array_values($d->options)])
            ->all());
    }

    /** @return array<string, array{key: string, label: string, type: string, options: list<string>}> key => definition */
    public function byKey(): array
    {
        $out = [];
        foreach ($this->definitions() as $d) {
            $out[$d['key']] = $d;
        }

        return $out;
    }

    /** @return array<string, mixed> request rules for the whole list */
    public static function rules(): array
    {
        return [
            'attributes' => ['present', 'array', 'max:'.(int) config('contacts.attributes.max', 50)],
            'attributes.*' => ['array:key,label,type,options'],
            'attributes.*.key' => ['required', 'string', 'regex:/^[a-z][a-z0-9_]{0,39}$/', 'distinct'],
            'attributes.*.label' => ['required', 'string', 'max:80'],
            'attributes.*.type' => ['required', Rule::enum(AttributeType::class)],
            'attributes.*.options' => ['sometimes', 'array', 'max:50'],
            'attributes.*.options.*' => ['string', 'min:1', 'max:80', 'distinct'],
        ];
    }

    /**
     * Replaces the schema with this list (its order is the display order).
     *
     * @param  list<array{key: string, label: string, type: string, options?: list<string>}>  $list
     * @return list<array{key: string, label: string, type: string, options: list<string>}>
     */
    public function replace(array $list, ?string $actorId): array
    {
        foreach ($list as $i => $d) {
            if ($d['type'] === AttributeType::Select->value && ($d['options'] ?? []) === []) {
                throw Problem::invalid(["attributes.{$i}.options" => ['A select needs at least one option.']]);
            }
        }

        return DB::transaction(function () use ($list, $actorId): array {
            $before = AttributeDefinition::query()->lockForUpdate()->get()->keyBy('key');
            $keep = [];
            foreach ($list as $position => $d) {
                $keep[] = $d['key'];
                $values = [
                    'label' => trim($d['label']),
                    'type' => $d['type'],
                    'options' => $d['type'] === AttributeType::Select->value ? array_values(array_map('trim', $d['options'] ?? [])) : [],
                    'position' => $position,
                ];
                $existing = $before->get($d['key']);
                if ($existing instanceof AttributeDefinition) {
                    $existing->fill($values)->save();
                } else {
                    AttributeDefinition::query()->create(['key' => $d['key'], ...$values]);
                }
            }
            AttributeDefinition::query()->whereNotIn('key', $keep)->delete();
            $this->activity->audit('contacts.attributes_updated', $actorId, ['keys' => $keep]);

            return $this->definitions();
        });
    }

    /**
     * Checks a change of attribute values against the schema. A null (or empty) value removes the key.
     *
     * @param  array<array-key, mixed>  $values  key => value
     * @param  array<string, array{key: string, label: string, type: string, options: list<string>}>|null  $schema
     * @return array{set: array<string, string|int|float>, unset: list<string>}
     *
     * @throws Problem 422 with an error per bad key
     */
    public function check(array $values, ?array $schema = null): array
    {
        $schema ??= $this->byKey();
        $set = [];
        $unset = [];
        $errors = [];
        foreach ($values as $key => $value) {
            $key = (string) $key;
            $definition = $schema[$key] ?? null;
            if ($definition === null) {
                $errors["attributes.{$key}"] = ['Not one of the workspace\'s contact attributes.'];

                continue;
            }
            if ($value === null || $value === '') {
                $unset[] = $key;

                continue;
            }
            $normalized = AttributeType::from($definition['type'])->normalize($value, $definition['options']);
            if ($normalized === null) {
                $errors["attributes.{$key}"] = [match ($definition['type']) {
                    'number' => 'Must be a number.',
                    'date' => 'Must be a date (YYYY-MM-DD).',
                    'select' => 'Must be one of: '.implode(', ', $definition['options']).'.',
                    default => 'Must be text of at most '.AttributeType::MAX_TEXT.' characters.',
                }];

                continue;
            }
            $set[$key] = $normalized;
        }
        if ($errors !== []) {
            throw Problem::invalid($errors);
        }

        return ['set' => $set, 'unset' => $unset];
    }

    /**
     * The values to show: only the keys of the current schema.
     *
     * @param  array<string, string|int|float>  $stored
     * @param  array<string, mixed>  $schema
     * @return array<string, string|int|float>
     */
    public static function visible(array $stored, array $schema): array
    {
        return array_intersect_key($stored, $schema);
    }
}
