<script setup lang="ts">
/** The closing band. On the home page it carries the 3D mark and its own headline. */
defineProps<{ home?: boolean }>()
const { t } = useI18n()
</script>

<template>
  <section class="on-indigo bg-indigo text-white">
    <div class="wrap flex flex-wrap items-center gap-x-10 gap-y-7 py-12 md:py-15">
      <TrikMark3D v-if="home" tone="indigo" :size="208" class="max-md:hidden" />
      <div class="min-w-0 flex-[1_1_420px]">
        <TrikMark3D v-if="home" tone="indigo" :size="104" still class="mb-3 md:hidden" />
        <h2 v-reveal class="max-w-[16em] font-display text-[29px] leading-[1.2] font-bold md:text-[38px] md:leading-[1.12]">{{ home ? t('ctaBand.homeTitle') : t('ctaBand.title') }}</h2>
        <p v-reveal="80" class="mt-3 max-w-[34em] text-white/85">{{ t('ctaBand.sub') }}</p>
      </div>
      <div v-reveal="160" class="flex flex-none flex-col items-start gap-2.5 max-md:w-full">
        <StartButton variant="light" size="lg" magnetic class="max-md:w-full" />
        <p class="text-[14.5px] text-white/85">{{ t('ctaBand.note') }}</p>
      </div>
    </div>
  </section>
</template>
