<script setup lang="ts">
import { computed } from 'vue'
import { ago, cairoTime } from '../../shared/i18n'
import type { Incident } from '../../shared/status'
import { href, store, t } from '../state'

/** One incident or planned maintenance: newest update first, Cairo times. Text is plain: never rendered as HTML. */
const props = defineProps<{ incident: Incident; full?: boolean }>()
const i = computed(() => props.incident)
const updates = computed(() => (props.full ? i.value.updates : i.value.updates.slice(0, 2)))
const tone = computed(() => (i.value.kind === 'maintenance' ? 'maintenance' : i.value.resolved_at ? 'operational' : i.value.impact === 'minor' || i.value.impact === 'none' ? 'degraded' : 'outage'))
</script>

<template>
  <article class="card incident" :class="`edge-${tone}`">
    <h3><a :href="href(`/incidents/${i.id}`)">{{ i.title[store.lang] }}</a></h3>
    <p v-if="i.scheduled_start && i.scheduled_end" class="muted small">{{ t('window', { from: cairoTime(i.scheduled_start, store.lang), to: cairoTime(i.scheduled_end, store.lang) }) }}</p>
    <ol class="timeline">
      <li v-for="(u, n) in updates" :key="n">
        <strong>{{ t(`status.${u.status}`) }}</strong> · <span class="pre">{{ u.body[store.lang] }}</span>
        <time class="muted small" :datetime="u.at">{{ cairoTime(u.at, store.lang) }} · {{ ago(u.at, store.lang) }}</time>
      </li>
    </ol>
    <p v-if="i.components.length" class="muted small">{{ t('affects', { list: i.components.map((c) => t(`component.${c}`)).join(store.lang === 'ar' ? '، ' : ', ') }) }}</p>
  </article>
</template>
