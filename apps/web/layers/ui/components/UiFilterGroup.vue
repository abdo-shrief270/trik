<script setup lang="ts">
/**
 * One field of a list's filters as real tick boxes (several values, a square mark) or radio buttons (one value, a round
 * mark that a second press takes off). `look="rows"` is the side panel's, with counts and a title that folds;
 * `look="chips"` is the phone sheet's. A `required` field shows its first option while nothing is chosen.
 *
 *   <UiFilterGroup :field="field" :chosen="chosen[field.id]" @press="(value) => toggle(field.id, value)" />
 *
 * - `limit`: a longer list starts with its first options and the chosen ones, and "Show all (27)".
 * - `#option` (`{ option }`) goes before an option's words: an avatar, a channel's icon.
 */
const props = withDefaults(defineProps<{ field: FilterField; chosen?: readonly string[]; look?: 'rows' | 'chips'; limit?: number }>(), { chosen: () => [], look: 'rows', limit: 6 })
const emit = defineEmits<{ press: [value: string] }>()
defineSlots<{ option?: (props: { option: FilterOption }) => unknown }>()
const { t, locale } = useI18n()
const id = useId()
const { folded, toggle } = useFolded(() => props.field.title, props.look === 'rows')
const all = ref(false)
const options = computed(() => (all.value ? props.field.options : shownOptions(props.field.options, props.chosen, props.field.limit ?? props.limit)))
const isOn = (o: FilterOption) => props.chosen.includes(o.value) || (!!props.field.required && !props.chosen.length && o === props.field.options[0])
const full = computed(() => props.field.many && !!props.field.max && props.chosen.length >= props.field.max)
/** A radio button says nothing when the chosen one is pressed again: here that takes it off (Space too, on key up like a click). */
const again = (o: FilterOption) => { if (!props.field.many && !props.field.required && isOn(o)) emit('press', o.value) }
</script>

<template>
  <section class="mt-3.5" :role="field.many ? 'group' : 'radiogroup'" :aria-labelledby="`${id}-title`" :data-filter="field.id">
    <h3 class="flex items-baseline gap-2 pb-1 text-muted" :class="look === 'rows' ? 'px-2 text-xs font-semibold' : 'pb-1.5 text-caption font-semibold !text-ink'">
      <button v-if="look === 'rows'" :id="`${id}-title`" type="button" class="relative -ms-1 flex min-w-0 flex-1 items-center gap-1 rounded-chip px-1 text-start hit-44 hover:text-ink" :aria-expanded="!folded" :aria-controls="`${id}-list`" @click="toggle">
        <UiIcon :name="folded ? 'chevronRight' : 'chevronDown'" :size="14" /><span class="truncate">{{ field.title }}</span>
        <span v-if="folded && chosen.length" class="ms-auto text-indigo tabular-nums">{{ formatNumber(chosen.length, locale) }}</span>
      </button>
      <template v-else><span :id="`${id}-title`">{{ field.title }}</span><span v-if="!field.many" class="font-normal text-muted">{{ t('ui.filters.one') }}</span></template>
    </h3>
    <UiSegmented v-if="look === 'chips' && field.required" :model-value="options.find(isOn)?.value ?? ''" block size="sm" class="h-9 [&>button]:h-8 [&>button]:px-1.5" :label="field.title" :options="field.options.map(({ value, label }) => ({ value, label }))" @update:model-value="emit('press', $event)" />
    <ul v-else v-show="!folded" :id="`${id}-list`" class="flex" :class="look === 'rows' ? 'flex-col gap-px' : 'flex-wrap gap-2'">
      <li v-for="o in options" :key="o.value">
        <label
          class="relative flex items-center transition-colors duration-fast has-focus-visible:outline-2 has-focus-visible:-outline-offset-2 has-focus-visible:outline-indigo"
          :class="[
            look === 'rows' ? ['min-h-[31px] w-full gap-2 rounded-control py-1 pe-2 hover:bg-surface-hover max-md:min-h-11', o.sub ? 'ps-7' : 'ps-2'] : 'h-9 gap-1.5 rounded-control border px-2.5 text-caption hit-44',
            look === 'chips' && (isOn(o) ? 'border-indigo-soft bg-indigo-soft text-indigo-strong' : 'border-outline bg-surface text-ink hover:bg-surface-hover'),
            isOn(o) ? 'font-medium' : '',
            full && !isOn(o) ? 'cursor-not-allowed opacity-55' : 'cursor-pointer',
          ]"
          :data-check="o.value"
        >
          <input
            :type="field.many ? 'checkbox' : 'radio'"
            :name="id"
            :value="o.value"
            :checked="isOn(o)"
            :disabled="full && !isOn(o)"
            class="outline-none"
            :class="look === 'chips' ? 'sr-only' : ['peer size-4 shrink-0 cursor-[inherit] appearance-none border-[1.5px] bg-surface transition-colors duration-fast', field.many ? 'rounded-chip checked:bg-indigo' : 'rounded-pill checked:border-[5px]', isOn(o) ? 'border-indigo' : 'border-line-strong']"
            @change="emit('press', o.value)"
            @click="again(o)"
            @keyup.space="isOn(o) && !field.many && ($event.preventDefault(), again(o))"
          >
          <UiIcon v-if="look === 'rows' && field.many" name="check" :size="12" :stroke="3" :class="['pointer-events-none absolute text-white opacity-0 peer-checked:opacity-100', o.sub ? 'start-[30px]' : 'start-2.5']" />
          <UiIcon v-if="look === 'chips' && isOn(o)" name="check" :size="14" :stroke="2.5" />
          <span v-if="o.dot && !(look === 'chips' && isOn(o))" class="size-2 shrink-0 rounded-pill" :class="o.dot" aria-hidden="true" />
          <slot name="option" :option="o" />
          <span :class="look === 'rows' ? 'min-w-0 flex-1 truncate' : 'max-w-56 truncate'"><bdi>{{ o.label }}</bdi></span>
          <template v-if="o.count !== null && o.count !== undefined">
            <UiChip v-if="o.tone === 'danger' && o.count" tone="bad" class="tabular-nums">{{ countText(o.count, locale) }}</UiChip>
            <span v-else class="text-caption font-normal tabular-nums" :class="look === 'chips' && isOn(o) ? '' : 'text-muted'">{{ countText(o.count, locale) }}</span>
          </template>
        </label>
      </li>
      <li v-if="field.options.length > options.length || all">
        <button type="button" class="relative flex items-center gap-1 px-2 text-caption font-medium text-indigo hover:underline max-md:min-h-9" :class="look === 'rows' ? 'min-h-7' : 'h-9'" :aria-expanded="all" @click="all = !all">
          {{ all ? t('ui.filters.less') : field.more ?? t('ui.filters.more', { n: formatNumber(field.options.length, locale) }) }}<UiIcon name="chevronDown" :size="14" :class="all ? 'rotate-180' : ''" />
        </button>
      </li>
    </ul>
    <p v-if="field.hint" v-show="!folded" class="px-2 pt-1 text-caption text-muted" :class="look === 'chips' ? '!px-0' : ''">{{ field.hint }}</p>
  </section>
</template>
