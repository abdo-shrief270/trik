<script setup lang="ts">
defineProps<{ size?: number }>()
</script>

<template>
  <svg class="trik-mark" viewBox="0 0 32 32" :width="size ?? 34" :height="size ?? 34" aria-hidden="true">
    <rect width="32" height="32" rx="8" fill="#4F3BF0" />
    <g transform="translate(3.4 9.6) scale(0.45)" fill="none" stroke-width="7" stroke-linecap="round" stroke-linejoin="round">
      <path d="M3 19 L11 27 L27 9" stroke="rgba(255,255,255,.42)" /><path d="M15 19 L23 27 L39 9" stroke="rgba(255,255,255,.78)" /><path d="M27 19 L35 27 L51 9" stroke="#B8F25B" />
    </g>
  </svg>
</template>
