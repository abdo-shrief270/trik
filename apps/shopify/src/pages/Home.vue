<script setup lang="ts">
import { onBeforeUnmount, onMounted, ref } from 'vue'
import { api, type Summary } from '../api'
import Trouble from '../parts/Trouble.vue'
import Waiting from '../parts/Waiting.vue'
import Broken from './Broken.vue'
import Day from './Day.vue'
import FirstTime from './FirstTime.vue'

defineProps<{ shop: string }>()

const summary = ref<Summary | null>(null)
const failed = ref(false)

async function load() {
  try {
    summary.value = await api.summary()
    failed.value = false
  } catch {
    failed.value = summary.value === null // numbers a minute old are better than an error in their place
  }
}

// back from Trik's tab the page is right at once; a page left open keeps up, one nobody looks at asks nothing
const look = () => { if (document.visibilityState === 'visible') void load() }
let timer: ReturnType<typeof setInterval>
onMounted(() => {
  void load()
  document.addEventListener('visibilitychange', look)
  timer = setInterval(look, 60_000)
})
onBeforeUnmount(() => {
  document.removeEventListener('visibilitychange', look)
  clearInterval(timer)
})
</script>

<template>
  <Trouble v-if="failed" @retry="load" />
  <Waiting v-else-if="!summary" />
  <Broken v-else-if="summary.connection.whatsapp.status === 'disconnected'" :summary="summary" @changed="load" />
  <Day v-else-if="Object.values(summary.setup).every(Boolean)" :summary="summary" @changed="load" />
  <FirstTime v-else :summary="summary" :shop="shop" @changed="load" />
</template>
