<script setup lang="ts">
/** The line icons of the product pictures (the same drawings as the seller app's). Decoration only. */
const PATHS = {
  home: 'M3 11l9-8 9 8M5 10v10h14V10M10 20v-6h4v6',
  chat: 'M4 5h16v11H8l-4 4z',
  board: 'M5 4h14a1 1 0 0 1 1 1v14a1 1 0 0 1-1 1H5a1 1 0 0 1-1-1V5a1 1 0 0 1 1-1zM8.5 12l2.5 2.5 4.5-5',
  orders: 'M4 9h16l-1.5 11h-13zM8 9l3-5M16 9l-3-5',
  people: 'M9 11a3.5 3.5 0 1 0 0-7 3.5 3.5 0 0 0 0 7zM2.5 20c0-3.6 2.9-6 6.5-6s6.5 2.4 6.5 6M16 4.5a3.5 3.5 0 0 1 0 6.5M18 14.5c2.2.8 3.5 2.8 3.5 5.5',
  bolt: 'M13 2 4 14h7l-1 8 9-12h-7z',
  chart: 'M5 20V10M12 20V4M19 20v-7',
  search: 'M11 18a7 7 0 1 0 0-14 7 7 0 0 0 0 14zM20 20l-3.5-3.5',
  clock: 'M12 21a9 9 0 1 0 0-18 9 9 0 0 0 0 18zM12 7v5l3 2',
  check: 'M20 6 9 17l-5-5',
  bell: 'M6 16V11a6 6 0 1 1 12 0v5l2 2H4zM10 21h4',
  phone: 'M5 3h4l2 5-2.5 1.5a11 11 0 0 0 6 6L16 13l5 2v4a2 2 0 0 1-2 2A16 16 0 0 1 3 5a2 2 0 0 1 2-2z',
  card: 'M3 6h18v12H3zM3 10h18',
  pen: 'M4 20l1-4L16 5l3 3L8 19z',
  down: 'M6 9l6 6 6-6',
  plus: 'M12 5v14M5 12h14',
} as const
defineProps<{ name: keyof typeof PATHS }>()
</script>

<template>
  <svg class="size-4 flex-none" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path :d="PATHS[name]" /></svg>
</template>
