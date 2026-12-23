<script setup lang="ts">
/** Tick several of a short list, in one line the size of a select ("VIP, Regular"): a rule's tiers or governorates. */
const props = defineProps<{ label: string; options: { value: string; label: string }[]; disabled?: boolean }>()
const model = defineModel<string[]>({ default: () => [] })
const { t } = useI18n()
const shown = computed(() => model.value.map((v) => props.options.find((o) => o.value === v)?.label ?? v).join(t('customers.listJoin')))
</script>

<template>
  <UiMenu :label="label" class="w-full" width="w-56">
    <template #trigger="{ toggle, attrs }">
      <button type="button" class="flex h-9 w-full items-center gap-1.5 rounded-control border border-line-strong bg-surface ps-2.5 pe-2 text-start focus-visible:border-indigo disabled:cursor-not-allowed disabled:bg-surface-sunken disabled:text-muted max-md:h-11" :disabled="disabled" :aria-label="`${label}: ${shown || t('crm.segments.choose')}`" :title="shown || undefined" v-bind="attrs" @click="toggle">
        <span class="min-w-0 flex-1 truncate" :class="shown ? '' : 'text-muted'">{{ shown || t('crm.segments.choose') }}</span><UiIcon name="chevronDown" :size="14" class="shrink-0 text-muted" />
      </button>
    </template>
    <div class="relative max-h-64 overflow-y-auto">
      <button v-for="o in options" :key="o.value" type="button" role="menuitemcheckbox" :aria-checked="model.includes(o.value)" class="flex min-h-8 w-full items-center gap-2.5 rounded-control px-2.5 py-1.5 text-start hover:bg-surface-hover focus:bg-surface-hover focus:outline-none max-md:min-h-11" @click="model = toggleOne(model, o.value)">
        <span class="grid size-4 shrink-0 place-items-center rounded-chip border-[1.5px]" :class="model.includes(o.value) ? 'border-indigo bg-indigo text-white' : 'border-line-strong bg-surface'" aria-hidden="true"><UiIcon v-if="model.includes(o.value)" name="check" :size="12" :stroke="3" /></span>
        <span class="min-w-0 truncate"><bdi>{{ o.label }}</bdi></span>
      </button>
    </div>
  </UiMenu>
</template>
