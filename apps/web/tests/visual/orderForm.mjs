/**
 * The order form inside a chat (#112) for the visual run: a small catalogue with invented products, a price for whatever is in
 * the form (the same sums as the API's), and what the agent taps to get to each state.
 *
 *   orderFormPack(pathname, method, state, body, locale)  the API's answers
 *   orderFormSteps(page, state, locale)                   the taps
 */
const id = (n) => `00000000-6a43-4c55-9f1e-0000000c${String(n).padStart(4, '0')}`
const L = (locale, ar, en) => (locale === 'en' ? en : ar)

const draw = (bg, inner) => `data:image/svg+xml;utf8,${encodeURIComponent(`<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 48 48"><rect width="48" height="48" fill="${bg}"/>${inner}</svg>`)}`
const dress = (a, b) => `<g stroke="${b}" stroke-width=".9" stroke-linejoin="round"><path fill="${a}" d="M19 8c1 3 9 3 10 0l3 2-2 8c0 2 1 3 2 5l6 18c-8 3-20 3-28 0l6-18c1-2 2-3 2-5l-2-8z"/><path fill="none" d="M18 21h12M20 26l-4 15M28 26l4 15M24 24v18"/></g>`
const PICTURES = {
  [id(1)]: draw('#efe3d3', dress('#c9a87c', '#a88457')),
  [id(2)]: draw('#dfe0ec', dress('#3c3f63', '#262845')),
  [id(3)]: draw('#f3dfe0', '<g stroke="#b06d75" stroke-width=".9" stroke-linejoin="round"><path fill="#cf8f95" d="M12 14c4-6 20-6 24 0 2 4-3 8-7 9l5 17-9 2-4-17c-6 0-12-6-9-11z"/><path fill="none" d="M15 16c5 5 13 6 18 0M24 24l5 17"/></g>'),
  [id(4)]: draw('#e2e9dd', '<g stroke="#66764d" stroke-width="1.1" stroke-linejoin="round"><path fill="none" d="M17 20c0-13 14-13 14 0"/><path fill="#8a9a6f" d="M11 19h26l2 21H9z"/><path fill="none" d="M10 34h28"/></g>'),
}

function products(state, locale) {
  const v = (n, ar, en, stock, price = null) => ({ id: `v${n}`, title: L(locale, ar, en), sku: null, price, stock })
  const p = (n, ar, en, price, stock, variants = []) => ({
    id: id(n), source: 'store', store_id: id(90), title: L(locale, ar, en), description: null, status: 'active', sku: `SKU-${n}`, price, currency: 'EGP', stock, in_stock: stock === null || stock > 0,
    weight_grams: 400, image_url: null, media_id: null, url: null, variants, editable: false, created_at: '2026-12-01T10:00:00Z', updated_at: '2026-12-20T10:00:00Z',
  })
  const medium = state === 'ordersoldout' ? 0 : 6
  return [
    p(1, 'فستان كتان', 'Linen dress', 119000, 6 + medium, [v(1, 'بيج · S', 'Beige · S', 4), v(2, 'بيج · M', 'Beige · M', medium), v(3, 'بيج · L', 'Beige · L', 0), v(4, 'أسود · M', 'Black · M', 2)]),
    p(3, 'طرحة شيفون', 'Chiffon scarf', 18000, 24),
    p(4, 'شنطة قماش', 'Canvas bag', 32000, 3),
    p(5, 'قميص قطن', 'Cotton shirt', 54000, null),
    p(2, 'فستان سهرة ستان', 'Satin evening dress', 245000, 0),
  ]
}

const DISTRICTS = [['C-MAADI', 'C', 'المعادي', 'Maadi'], ['C-NASR', 'C', 'مدينة نصر', 'Nasr City'], ['C-ZAMALEK', 'C', 'الزمالك', 'Zamalek'], ['MT-SIWA', 'MT', 'سيوة', 'Siwa'], ['MT-MARSA', 'MT', 'مرسى مطروح', 'Marsa Matrouh']]
  .map(([code, governorate, name_ar, name_en]) => ({ code, governorate, kind: 'district', name_ar, name_en }))
const ADDRESS = (state, locale) => {
  if (state === 'ordernew') return null
  const far = state === 'ordernorate'
  const street = far ? L(locale, 'شارع السوق', 'Market Street') : L(locale, 'شارع 9', 'Street 9')
  return {
    raw: null, governorate: far ? 'MT' : 'C', area: far ? 'سيوة' : 'المعادي', street, building: far ? '6' : '14', floor: far ? null : '3', apartment: null, landmark: far ? L(locale, 'جنب الجامع الكبير', 'by the big mosque') : null,
    line: street, confidence: 92, order_id: id(80), order_number: '#1041',
  }
}
const bare = (state) => state === 'ordertyped' || state === 'orderplain'

function quote(state, body, locale) {
  const list = products(state, locale)
  const lines = (body.items ?? []).map((i) => {
    if (!i.product_id) return { product_id: null, variant_id: null, title: i.title, variant: i.variant ?? null, sku: null, source: 'typed', quantity: i.quantity, unit_price: i.unit_price, total: i.unit_price * i.quantity, stock: null, short: 0, problem: null, swaps: [] }
    const p = list.find((x) => x.id === i.product_id) ?? list[0]
    const v = p.variants.find((x) => x.id === i.variant_id)
    const price = (v?.price ?? p.price) + (state === 'orderchanged' && body.version ? 5000 : 0)
    const stock = v ? v.stock : p.stock
    const short = stock === null ? 0 : Math.max(0, i.quantity - stock)
    return { product_id: p.id, variant_id: v?.id ?? null, title: p.title, variant: v?.title ?? null, sku: null, source: 'store', quantity: i.quantity, unit_price: price, total: price * i.quantity, stock, short, problem: null,
      swaps: short ? p.variants.filter((x) => x !== v && x.stock > 0).map((x) => ({ variant_id: x.id, title: x.title, price: x.price ?? p.price, stock: x.stock })) : [] }
  })
  const subtotal = lines.reduce((n, l) => n + l.total, 0)
  const place = body.address?.governorate
  const rate = !bare(state) && place === 'C'
  const shipping = rate ? { source: 'rate', reason: null, fee: 6000, min_days: 1, max_days: 2 }
    : { source: body.shipping === null ? 'missing' : 'typed', reason: state === 'orderplain' ? 'off' : bare(state) ? 'no-rates' : place ? 'not-covered' : 'no-address', fee: body.shipping, min_days: null, max_days: null }
  const total = Math.max(0, subtotal + (shipping.fee ?? 0) - (body.discount ?? 0))
  const suggested = Math.ceil(total * 0.2 / 100) * 100
  const deposit = body.payment === 'deposit' ? { amount: body.deposit ?? suggested, rest: total - (body.deposit ?? suggested), suggested, method: 'manual', instructions: true } : null
  const problems = [...(lines.length ? [] : ['no-items']), ...(shipping.fee === null ? ['needs-fee'] : [])]
  const risky = state === 'orderdeposit' || state === 'ordersaveddeposit'
  return {
    version: `v${total}`, currency: 'EGP', lines, subtotal, shipping, discount: body.discount ?? 0, total, payment: body.payment, deposit, collect: body.payment === 'paid' ? 0 : deposit ? deposit.rest : total,
    risk: body.payment === 'paid' || !lines.length || state === 'orderplain' ? null : { score: risky ? 72 : 18, threshold: 60, flagged: risky }, short: lines.some((l) => l.short), problems, ready: !problems.length,
  }
}

export function orderFormPack(pathname, method, state, body, locale, sample, url) {
  const asked = new URL(url).searchParams
  const ok = (data, status = 200) => ({ status, body: { data } })
  if (pathname === '/catalog/pictures' && state.startsWith('order')) return { status: 200, body: { data: Object.fromEntries(asked.get('ids')?.split(',').map((i) => [i, { state: PICTURES[i] ? 'ready' : 'none', src: PICTURES[i] ?? null }]) ?? []) } }
  if (pathname === '/addresses/districts' && state.startsWith('order')) return ok(DISTRICTS.filter((d) => d.governorate === asked.get('governorate')))
  if (!/\/order-form(\/quote)?$/.test(pathname)) return pathname === '/catalog/products' && state.startsWith('order') ? { status: 200, body: { data: products(state, locale).filter((p) => p.title.toLowerCase().includes(asked.get('q') ?? '')), meta: { next_cursor: null, prev_cursor: null, per_page: 20 } } } : null
  if (pathname.endsWith('/quote')) return ok(quote(state, body, locale))
  if (method === 'GET') {
    return ok({
      customer_name: L(locale, 'منى أحمد', 'Mona Ahmed'), customer_phone: '201000000187', address: ADDRESS(state, locale), address_source: state === 'ordernew' ? null : 'previous_order', currency: 'EGP',
      catalogue: { available: state !== 'orderplain', has_products: !bare(state), can_add: state !== 'orderplain' }, rates: { available: state !== 'orderplain', can_add: state !== 'orderplain' },
      payments: state === 'orderplain' ? ['cod', 'paid'] : ['cod', 'deposit', 'paid'], confirmation: state === 'orderplain' ? { asks: false, reason: 'off' } : { asks: true, reason: null },
    })
  }
  if (state === 'orderlost') return { status: 503, body: { code: 'unavailable', status: 503, title: 'Unavailable' } }
  const q = quote(state, body, locale)
  if (state === 'orderchanged') return { status: 409, body: { code: 'order-form-changed', status: 409, title: 'Conflict', quote: q } }
  const money = (amount) => ({ amount, currency: 'EGP' })
  const at = (hours) => new Date(Date.now() + hours * 3_600_000).toISOString()
  const paid = body.payment === 'paid'
  const order = {
    ...sample, id: id(70), number: '1052', status: q.deposit ? 'awaiting_deposit' : 'new', stage: 'new', needs_call: null, hold: null, change_request: null, checks: q.short ? ['sold_without_stock'] : [], customer: { name: L(locale, 'منى أحمد', 'Mona Ahmed'), phone: '201000000187' },
    payment_method: paid ? 'prepaid' : 'cod', deposit: q.deposit ? { status: 'requested', due: money(q.deposit.amount), paid: null } : null, risk_score: null,
    subtotal: money(q.subtotal), shipping: money(q.shipping.fee ?? 0), discount: money(q.discount), total: money(q.total), cod_amount: money(paid ? 0 : q.total), placed_at: at(0),
    items: q.lines.map((l) => ({ title: l.title, variant: l.variant, sku: null, quantity: l.quantity, unit_price: money(l.unit_price), total: money(l.total) })),
  }
  return ok({
    order, repeated: false, deposit_failed: false, deposit: q.deposit ? { id: id(71), order_id: order.id, amount: money(q.deposit.amount), status: 'requested', method: 'manual', message: 'sent', expires_at: at(24), created_at: at(0) } : null,
    confirmation: { asks: !paid && !q.deposit, reason: null, reminder_at: !paid && !q.deposit ? at(2) : null, call_at: !paid && !q.deposit ? at(4) : null },
  }, 201)
}

/** What the agent does to get to a state; every one of them starts from the open form. */
export async function orderFormSteps(page, state, locale) {
  const form = page.locator('[data-order-form]')
  const press = (name, exact = false) => form.getByRole('button', { name, exact }).first().click()
  await form.waitFor()
  await page.waitForTimeout(400)
  if (state === 'orderempty' || state === 'ordernew') return
  const search = async (text) => {
    await form.locator('[data-order-search]').click()
    const box = form.locator('input[type=search]')
    await box.fill(text)
    await page.waitForTimeout(700)
  }
  if (state === 'ordertyped' || state === 'orderplain') {
    const fields = form.locator('[data-order-items] input')
    await fields.nth(0).fill(L(locale, 'فستان كتان بيج', 'Beige linen dress'))
    await fields.nth(1).fill('M')
    await fields.nth(2).fill('1190')
    if (state === 'ordertyped') return page.waitForTimeout(300)
    await form.locator('[data-order-items] [role=group] button').first().click()
    await form.locator('[data-order-fee] input, input[data-order-fee]').first().fill('60').catch(() => {})
    return page.waitForTimeout(700)
  }
  await search(L(locale, 'فستان', 'dress'))
  await press(L(locale, 'بيج · M', 'Beige · M'))
  if (state === 'ordersearch') return page.waitForTimeout(300)
  await form.locator('input[type=search]').fill('')
  await page.waitForTimeout(600)
  await press(L(locale, 'ضيف طرحة شيفون', 'Add Chiffon scarf'))
  await form.locator('footer button').click()
  await form.locator('[data-order-line]').nth(1).getByRole('button', { name: L(locale, 'زوّد واحد', 'One more') }).click()
  await form.locator('[data-order-summary] input').first().fill('50')
  const pay = (label) => form.locator('[data-order-payment]').getByText(label, { exact: true }).click()
  if (state === 'orderdeposit' || state === 'ordersaveddeposit') await pay(L(locale, 'عربون', 'Deposit'))
  if (state === 'orderpaid' || state === 'ordersavedpaid') await pay(L(locale, 'مدفوع', 'Paid'))
  if (state === 'orderaddress') await form.locator('[data-order-delivery] button').first().click()
  await page.waitForTimeout(900)
  if (state.startsWith('ordersaved') || state === 'orderchanged' || state === 'orderlost') {
    await form.locator('[data-order-send]').click()
    await page.waitForTimeout(900)
  }
}

/** Every state of the form, in the order the pictures are looked at. */
export const ORDER_FORM_STATES = ['orderempty', 'ordersearch', 'orderchosen', 'orderdeposit', 'ordersoldout', 'ordernorate', 'orderaddress', 'orderpaid', 'ordertyped', 'orderplain', 'ordernew', 'orderchanged', 'orderlost', 'ordersaved', 'ordersaveddeposit', 'ordersavedpaid']
