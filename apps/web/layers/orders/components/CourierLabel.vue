<script setup lang="ts">
import { fitMm, type Label } from '../utils/labels'

/**
 * One courier label (C6), 100 × 150 mm: always black on white, whatever the theme, and the same size on screen and on
 * paper. The words around the values are in both languages: the courier's people read either.
 */
const props = defineProps<{ label: Label; index: number; total: number; shop: string; shopPhone: string | null; governorate: string | null; date: string }>()
const { t } = useI18n()
const money = computed(() => formatMoney(props.label.cod ? props.label.amount : { amount: 0, currency: props.label.amount?.currency ?? 'EGP' }, 'en'))
const number = computed(() => `#${orderNo(props.label.number)}`)
const size = (text: string, width: number, base: number) => ({ fontSize: `${fitMm(text, width, base)}mm` })
/** A very long address is set smaller, so its end (the landmark, the apartment) is not cut off. */
const long = computed(() => props.label.lines.join('').length + props.label.name.length > 260)
</script>

<template>
  <section class="courier-label" data-theme="light" :aria-label="t('board.rowLabel', { n: orderNo(label.number) })">
    <div class="row head">
      <strong class="courier"><bdi>{{ label.courier || shop }}</bdi></strong>
      <span class="tag">{{ label.cod ? 'COD' : 'PREPAID' }}</span>
      <span class="tag plain" dir="ltr">{{ index }} / {{ total }}</span>
    </div>
    <div class="row code">
      <div class="bars"><LabelBarcode :value="label.tracking!" :label="t('labels.barcode', { n: label.tracking })" /></div>
      <p class="tracking" dir="ltr" :style="size(label.tracking ?? '', 88, 5)">{{ label.tracking }}</p>
    </div>
    <div class="row place"><strong><bdi>{{ label.area || governorate }}</bdi></strong> <span v-if="label.area && governorate"><bdi>{{ governorate }}</bdi></span></div>
    <dl class="row to">
      <dt>العميل · Customer</dt>
      <dd class="name"><bdi>{{ label.name || '—' }}</bdi></dd>
      <dd class="phone"><bdi dir="ltr">{{ formatPhone(label.phone) }}</bdi></dd>
      <dt>العنوان · Address</dt>
      <dd v-for="(line, i) in label.lines" :key="i" class="line" :class="{ long }" dir="auto">{{ line }}</dd>
    </dl>
    <dl class="cells">
      <div class="cell wide"><dt>المطلوب تحصيله · COD</dt><dd class="money" :style="size(money, 36, 6.6)"><bdi dir="ltr">{{ money }}</bdi></dd></div>
      <div class="cell"><dt>رقم الطلب · Order</dt><dd class="number" :style="size(number, 22, 5.2)"><bdi dir="ltr">{{ number }}</bdi></dd></div>
      <div class="cell"><dt>القطع · Pieces</dt><dd><bdi>{{ label.pieces }}</bdi></dd></div>
    </dl>
    <p class="foot"><span><strong><bdi>{{ shop }}</bdi></strong><template v-if="shopPhone"> · <bdi dir="ltr">{{ formatPhone(shopPhone) }}</bdi></template></span><span dir="ltr">{{ date }}</span></p>
  </section>
</template>

<style scoped>
/* Millimetres and pure black: this is paper (a thermal printer has no greys), not a themed surface. */
.courier-label { box-sizing: border-box; display: flex; flex: none; flex-direction: column; width: 100mm; height: 150mm; overflow: hidden; border: 1px solid black; background: white; color: black; line-height: 1.35; print-color-adjust: exact; -webkit-print-color-adjust: exact; }
.row { border-block-end: 1px solid black; padding: 2mm 3mm; }
.head { display: flex; align-items: center; gap: 2.5mm; }
.courier { flex: 1; min-width: 0; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; font-size: 6mm; font-weight: 700; }
.tag { border: 1.5px solid black; padding: 0 1.5mm; font-size: 3.2mm; font-weight: 600; }
.plain { border: 0; padding: 0; }
.code { padding: 2.5mm 3mm 1.5mm; text-align: center; }
.bars { height: 17mm; }
.tracking { font-family: ui-monospace, Menlo, Consolas, monospace; font-size: 5mm; font-weight: 700; letter-spacing: .05em; }
.place { font-size: 4.2mm; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
.place strong { font-size: 7mm; font-weight: 700; }
.to { flex: 1; min-height: 0; overflow: hidden; }
dt { font-size: 2.9mm; font-weight: 500; }
.name { font-size: 4.6mm; font-weight: 600; }
.phone { margin-block-end: 1.5mm; font-family: ui-monospace, Menlo, Consolas, monospace; font-size: 4mm; font-weight: 700; text-align: start; }
.line { font-size: 4mm; font-weight: 500; overflow-wrap: anywhere; }
.long { font-size: 3.2mm; }
.cells { display: flex; border-block-end: 1px solid black; }
.cell { flex: 1; min-width: 0; padding: 2mm 3mm; font-size: 5.2mm; font-weight: 700; }
.cell + .cell { border-inline-start: 1px solid black; }
.wide { flex: 1.5; }
.money, .number { white-space: nowrap; }
.cell dd { text-align: start; }
.foot { display: flex; justify-content: space-between; gap: 3mm; padding: 1.5mm 3mm; font-size: 3mm; white-space: nowrap; overflow: hidden; }
</style>
