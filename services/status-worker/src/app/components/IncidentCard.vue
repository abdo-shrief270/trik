<script setup lang="ts">
import { computed } from 'vue'
import { shown } from '../../shared/i18n'
import type { Incident } from '../../shared/status'
import { affectsLine, edge, kindLabel, kindTone, statusLabel, statusTone, updatesOf, windowLine } from '../../shared/view'
import { href, store } from '../state'
import UpdateList from './UpdateList.vue'

/** One incident or planned maintenance on the home page: its two newest updates, Cairo times. Text is plain. */
const props = defineProps<{ incident: Incident }>()
const i = computed(() => props.incident)
const status = computed(() => statusLabel(i.value.status, store.lang))
const line = computed(() => windowLine(i.value, store.lang, store.now))
const affects = computed(() => affectsLine(i.value, store.lang))
</script>

<template>
  <article :class="`card inc edge edge-${edge(i)}`">
    <div class="inc-h">
      <h3 class="h2 inc-t"><a :href="href(`/incidents/${i.id}`)">{{ shown(i.title[store.lang], store.lang) }}</a></h3>
      <span class="chips"><span :class="`chip ${kindTone(i)}`">{{ kindLabel(i, store.lang) }}</span><span v-if="status" :class="`chip ${statusTone(i.status)}`">{{ status }}</span></span>
    </div>
    <p v-if="line" class="small muted inc-w">{{ line }}</p>
    <UpdateList :updates="updatesOf(i, store.lang, store.now, 2)" />
    <p v-if="affects" class="small muted inc-a">{{ affects }}</p>
  </article>
</template>
