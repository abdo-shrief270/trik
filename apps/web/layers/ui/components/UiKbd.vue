<!--
  A key cap: a shortcut beside a menu item, in a tooltip, in the command bar's footer. Always left-to-right, hidden
  from screen readers (say the shortcut in words where it matters: the shortcuts sheet does).

    <UiKbd>Ctrl</UiKbd><UiKbd>K</UiKbd>
-->
<template>
  <kbd class="inline-grid h-[18px] min-w-[18px] shrink-0 place-items-center rounded-chip border border-outline bg-surface px-1 font-sans text-micro font-medium text-muted" dir="ltr" aria-hidden="true"><slot /></kbd>
</template>
