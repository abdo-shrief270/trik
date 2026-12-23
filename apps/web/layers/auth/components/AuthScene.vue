<script setup lang="ts">
/**
 * The drawing beside the sign-in form: one order confirmed in a chat, and the 3D mark in front of it. An illustration
 * with invented names (the approved drawing A1), never data; the layout hides it from screen readers.
 */
const { t } = useI18n()
</script>

<template>
  <div class="relative w-full max-w-[560px] pb-24">
    <div class="w-full max-w-[430px] overflow-hidden rounded-card border border-line bg-surface shadow-3">
      <div class="flex items-center gap-2.5 border-b border-line px-3.5 py-2.5">
        <UiAvatar :name="t('auth.scene.customer')" size="sm" />
        <div class="min-w-0 flex-1">
          <p class="flex items-center gap-1.5 truncate font-semibold">{{ t('auth.scene.customer') }}<UiIcon name="chat" :size="13" class="text-success" /></p>
          <p class="truncate text-caption text-muted">{{ t('auth.scene.channel') }}</p>
        </div>
        <UiChip tone="out"><span dir="ltr">#1052</span></UiChip>
        <UiChip tone="trik" icon="check">{{ t('order.trikd') }}</UiChip>
      </div>
      <div class="flex flex-col gap-3 p-3.5">
        <div>
          <p class="mb-1 text-caption"><strong class="font-semibold">{{ t('auth.scene.auto') }}</strong> <span class="text-muted">· <bdi>10:38</bdi></span></p>
          <div class="rounded-card border border-indigo/25 bg-surface-selected px-3 py-2">
            {{ t('auth.scene.message') }}
            <div class="mt-2 flex flex-wrap gap-1.5 text-caption font-medium">
              <span class="inline-flex items-center gap-1.5 rounded-control bg-indigo px-2.5 py-1 text-white"><UiIcon name="check" :size="13" />{{ t('auth.scene.confirm') }}</span>
              <span class="rounded-control border border-outline bg-surface px-2.5 py-1">{{ t('auth.scene.change') }}</span>
              <span class="rounded-control border border-outline bg-surface px-2.5 py-1">{{ t('auth.scene.cancel') }}</span>
            </div>
          </div>
        </div>
        <div>
          <p class="mb-1 text-caption"><strong class="font-semibold">{{ t('auth.scene.customer') }}</strong> <span class="text-muted">· <bdi>10:40</bdi></span></p>
          <p class="w-fit rounded-card border border-line bg-surface px-3 py-2">{{ t('auth.scene.confirm') }}</p>
        </div>
        <p class="flex items-center justify-center gap-1.5 text-caption text-muted"><UiIcon name="check" :size="13" class="text-success" />{{ t('auth.scene.done') }}</p>
      </div>
    </div>
    <div class="absolute end-0 bottom-0"><UiTrik3D scene="mark" :size="180" /></div>
  </div>
</template>
