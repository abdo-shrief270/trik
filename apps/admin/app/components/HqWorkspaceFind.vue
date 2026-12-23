<script setup lang="ts">
/** Find a workspace by name, id, a member's email or a number's digits, and pick it. `taken` are already chosen. */
const props = withDefaults(defineProps<{ label: string; hint?: string; taken?: string[]; hideLabel?: boolean }>(), { hint: undefined, taken: () => [], hideLabel: false })
const emit = defineEmits<{ pick: [workspace: { id: string; name: string }] }>()
const { t } = useI18n()
const q = ref('')
const found = ref<{ id: string; name: string; owner: string | null }[]>([])
const state = ref<'idle' | 'loading' | 'done' | 'failed'>('idle')
let run = 0
async function search() {
  const mine = ++run
  const term = q.value.trim()
  if (term.length < 2) { found.value = []; state.value = 'idle'; return }
  state.value = 'loading'
  try {
    const res = await adminCall(() => useAdminApi().GET('/admin/workspaces', { params: { query: { q: term, per_page: 6 } } }))
    if (mine !== run) return
    found.value = res.data.map((w) => ({ id: w.id, name: w.name, owner: w.owner_name ?? w.owner_email ?? null }))
    state.value = 'done'
  } catch {
    if (mine === run) state.value = 'failed'
  }
}
function pick(w: { id: string; name: string }) {
  emit('pick', { id: w.id, name: w.name })
  q.value = ''
  found.value = []
  state.value = 'idle'
}
</script>

<template>
  <div>
    <UiSearchField v-model="q" :label="label" :hint="hint" :show-label="!hideLabel" :placeholder="t('find.placeholder')" :debounce="300" @search="search" />
    <p v-if="state === 'loading'" class="mt-1.5 text-caption text-muted">{{ t('ui.loading') }}</p>
    <p v-else-if="state === 'failed'" class="mt-1.5 text-caption text-danger">{{ t('find.failed') }}</p>
    <p v-else-if="state === 'done' && !found.length" class="mt-1.5 text-caption text-muted">{{ t('workspaces.none') }}</p>
    <ul v-if="found.length" class="mt-1.5 overflow-hidden rounded-card border border-line" :aria-label="t('find.results')">
      <li v-for="w in found" :key="w.id" class="border-b border-line-soft last:border-0">
        <button type="button" class="flex min-h-9 w-full items-center gap-2 px-2.5 py-1.5 text-start hover:bg-surface-hover disabled:opacity-55 max-md:min-h-11" :disabled="props.taken.includes(w.id)" @click="pick(w)">
          <UiIcon :name="props.taken.includes(w.id) ? 'check' : 'plus'" :size="14" class="shrink-0 text-muted" /><span class="min-w-0 truncate"><bdi>{{ w.name }}</bdi><span v-if="w.owner" class="text-caption text-muted"> · <bdi>{{ w.owner }}</bdi></span></span>
        </button>
      </li>
    </ul>
  </div>
</template>
