import { expect, test, type Page, type Route } from '@playwright/test'

/**
 * The inbox once the 24-hour window has closed (#60): the template picker, its values form and its errors, against a
 * mocked API (no backend needed). Invented data only. `SCREENSHOTS=<dir>` also saves screenshots of each state.
 */

const API = 'http://localhost:8080'
const WS = '7b0d6d9e-6a43-4c55-9f1e-2a8d4f8e0001'
const CONV = '7b0d6d9e-6a43-4c55-9f1e-2a8d4f8e0002'
const NUMBER = '7b0d6d9e-6a43-4c55-9f1e-2a8d4f8e0003'
const OWNER = '7b0d6d9e-6a43-4c55-9f1e-2a8d4f8e0004'

const hoursAgo = (h: number) => new Date(Date.now() - h * 3_600_000).toISOString()

function conversation(windowOpen: boolean) {
  const lastIn = windowOpen ? hoursAgo(1) : hoursAgo(26)
  return {
    id: CONV, status: 'open', assignee_id: OWNER, number_id: NUMBER, unread_count: 0,
    contact: { id: 'c-1', name: 'منى أحمد', phone: '201012345678' },
    last_message: { at: lastIn, direction: 'in', type: 'text', preview: 'هو الأوردر هيوصل إمتى؟' },
    last_inbound_at: lastIn,
    window: { open: windowOpen, closes_at: windowOpen ? new Date(Date.parse(lastIn) + 24 * 3_600_000).toISOString() : null, free_until: null, entry: null },
  }
}

const TEMPLATES = [
  { id: 't1', name: 'order_followup_en', language: 'en', status: 'approved', category: 'utility', components: [{ type: 'BODY', text: 'Hi {{1}}, your order {{2}} is ready. Shall we ship it?' }] },
  { id: 't2', name: 'order_followup', language: 'ar', status: 'approved', category: 'utility', components: [{ type: 'BODY', text: 'أهلاً {{1}} 👋 طلبك رقم {{2}} جاهز للشحن. نبعته النهارده؟' }, { type: 'BUTTONS', buttons: [{ type: 'QUICK_REPLY', text: 'أيوه' }, { type: 'QUICK_REPLY', text: 'لأ' }] }] },
  { id: 't3', name: 'summer_sale', language: 'ar', status: 'approved', category: 'marketing', components: [{ type: 'HEADER', format: 'IMAGE' }, { type: 'BODY', text: 'خصم {{1}} على كل حاجة' }] },
  { id: 't4', name: 'draft_offer', language: 'ar', status: 'pending', category: 'marketing', components: [{ type: 'BODY', text: 'x' }] },
]

interface Options {
  windowOpen?: boolean
  permissions?: string[]
  templates?: unknown[]
  /** Answers to POST …/messages, in order (status, body); the last one repeats. */
  sends?: { status: number; body?: unknown }[]
}

const OWNER_PERMS = ['inbox.conversations.view', 'inbox.conversations.reply', 'inbox.conversations.assign', 'whatsapp.templates.view', 'workspace.members.view', 'orders.orders.view']

async function mockApi(page: Page, opts: Options = {}) {
  const posts: { body: Record<string, unknown>; key: string | null }[] = []
  const counts = { templateLoads: 0 }
  let windowOpen = opts.windowOpen ?? false
  const json = (route: Route, status: number, body: unknown) => route.fulfill({ status, contentType: 'application/json', body: JSON.stringify(body) })

  await page.route(`${API}/**`, async (route) => {
    const req = route.request()
    const path = new URL(req.url()).pathname.replace(/^\/v1/, '')
    const method = req.method()

    if (path === '/sanctum/csrf-cookie') return route.fulfill({ status: 204 })
    if (path === '/auth/me') {
      return json(route, 200, {
        user: { id: OWNER, name: 'Nadine', email: 'owner@example.test', email_verified: true },
        workspaces: [{ id: WS, name: 'Mona Store', slug: 'mona-store', role: 'owner', badges: { unread: 0, assigned_to_me: 1 } }],
        organizations: [],
      })
    }
    if (path === '/workspace/permissions') return json(route, 200, { data: { permissions: opts.permissions ?? OWNER_PERMS } })
    if (path === '/workspace/members') return json(route, 200, { data: [{ user_id: OWNER, name: 'Nadine', role: 'owner' }] })
    if (path === '/inbox/conversations') return json(route, 200, { data: [conversation(windowOpen)], meta: { next_cursor: null } })
    if (path === `/inbox/conversations/${CONV}`) return json(route, 200, { data: conversation(windowOpen) })
    if (path === `/inbox/conversations/${CONV}/orders`) return json(route, 200, { data: [] })
    if (path === `/inbox/conversations/${CONV}/messages` && method === 'GET') {
      return json(route, 200, {
        data: [{ id: 'm1', direction: 'in', type: 'text', status: 'received', created_at: conversation(windowOpen).last_inbound_at, content: { text: 'هو الأوردر هيوصل إمتى؟' } }],
        meta: { next_cursor: null },
      })
    }
    if (path === `/inbox/conversations/${CONV}/messages` && method === 'POST') {
      posts.push({ body: req.postDataJSON(), key: req.headers()['idempotency-key'] ?? null })
      const answers = opts.sends ?? [{ status: 202 }]
      const answer = answers[Math.min(posts.length - 1, answers.length - 1)]!
      if (answer.status === 409) windowOpen = false
      const sent = { id: `m-out-${posts.length}`, direction: 'out', type: 'template', status: 'queued', created_at: new Date().toISOString(), content: { template: req.postDataJSON().template } }
      return json(route, answer.status, answer.body ?? { data: sent })
    }
    if (path === `/whatsapp/numbers/${NUMBER}/templates`) {
      counts.templateLoads++
      if (!(opts.permissions ?? OWNER_PERMS).includes('whatsapp.templates.view')) return json(route, 403, { code: 'forbidden', status: 403 })
      return json(route, 200, { data: opts.templates ?? TEMPLATES })
    }
    if (path === '/realtime/token') return json(route, 404, { code: 'not-found', status: 404 })
    return json(route, 200, { data: [] })
  })

  return { posts, counts, reopen: () => (windowOpen = true) }
}

async function openInbox(page: Page, locale: 'ar' | 'en') {
  await page.addInitScript(([ws, lang]) => {
    localStorage.setItem('trik.workspace', ws)
    document.cookie = `trik_locale=${lang}; path=/`
  }, [WS, locale] as const)
  await page.goto(`/inbox?c=${CONV}`)
  // the first load of a cold build can be slow: wait for the chat before the tests' own (short) expectations
  await expect(page.getByRole('log')).toBeVisible({ timeout: 30_000 })
}

async function shot(page: Page, name: string) {
  const dir = process.env.SCREENSHOTS
  if (dir) await page.screenshot({ path: `${dir}/${name}-${test.info().project.name || 'default'}.png`, fullPage: false })
}

for (const locale of ['ar', 'en'] as const) {
  test.describe(`closed window (${locale})`, () => {
    test('offers approved templates, the customer\'s language first, and sends one with its values', async ({ page }) => {
      const api = await mockApi(page)
      await openInbox(page, locale)

      const list = page.getByRole('list', { name: locale === 'ar' ? 'اختار قالب معتمد' : 'Pick an approved template' })
      await expect(list).toBeVisible()
      await expect(page.locator('textarea#reply')).toHaveCount(0)
      // the customer writes Arabic: the Arabic template first; pending ones never show; an image header isn't supported yet
      await expect(list.getByRole('button').first()).toContainText('order_followup')
      await expect(list.getByRole('button').first()).not.toContainText('order_followup_en')
      await expect(page.getByText('draft_offer')).toHaveCount(0)
      await expect(list.getByText('summer_sale')).toBeVisible()
      await shot(page, `picker-${locale}`)

      await list.getByRole('button').first().click()
      const send = page.getByRole('button', { name: locale === 'ar' ? 'ابعت القالب' : 'Send template' })
      await expect(send).toBeDisabled()
      const inputs = page.getByRole('textbox')
      await inputs.nth(0).fill('منى')
      await expect(page.getByText('أهلاً منى 👋 طلبك رقم {{2}} جاهز للشحن. نبعته النهارده؟')).toBeVisible()
      await expect(send).toBeDisabled()
      await inputs.nth(1).fill('1048')
      await expect(send).toBeEnabled()
      await shot(page, `variables-${locale}`)

      await send.click()
      await expect.poll(() => api.posts.length).toBe(1)
      expect(api.posts[0]!.body).toEqual({
        type: 'template',
        template: { name: 'order_followup', language: 'ar', components: [{ type: 'body', parameters: [{ type: 'text', text: 'منى' }, { type: 'text', text: '1048' }] }] },
      })
      expect(api.posts[0]!.key).toBeTruthy()
      // back to the list, the template in the chat
      await expect(list).toBeVisible()
    })

    test('keeps the same Idempotency-Key when trying again after an error', async ({ page }) => {
      const api = await mockApi(page, { sends: [{ status: 500, body: { code: 'server-error', status: 500 } }, { status: 202 }] })
      await openInbox(page, locale)
      await page.getByRole('button', { name: /order_followup/ }).first().click()
      await page.getByRole('textbox').nth(0).fill('Mona')
      await page.getByRole('textbox').nth(1).fill('1048')
      await page.getByRole('button', { name: locale === 'ar' ? 'ابعت القالب' : 'Send template' }).click()
      await expect(page.getByRole('alert')).toBeVisible()
      await shot(page, `error-${locale}`)

      await page.getByRole('button', { name: locale === 'ar' ? 'جرّب تاني' : 'Try again' }).click()
      await expect.poll(() => api.posts.length).toBe(2)
      expect(api.posts[1]!.key).toBe(api.posts[0]!.key)
    })
  })
}

async function fillAndSend(page: Page, locale: 'ar' | 'en' = 'en') {
  await page.getByRole('button', { name: /order_followup/ }).first().click()
  await page.getByRole('textbox').nth(0).fill('Mona')
  await page.getByRole('textbox').nth(1).fill('1048')
  await page.getByRole('button', { name: locale === 'ar' ? 'ابعت القالب' : 'Send template' }).click()
}

test('a template that is no longer approved: back to a fresh list, saying why', async ({ page }) => {
  const api = await mockApi(page, { sends: [{ status: 422, body: { code: 'template-not-approved', status: 422, template: { name: 'order_followup', language: 'ar', status: 'paused' } } }] })
  await openInbox(page, 'en')
  await expect.poll(() => api.counts.templateLoads).toBe(1)
  await fillAndSend(page)

  await expect(page.getByRole('alert')).toContainText('isn\'t approved on this number any more')
  await expect(page.getByRole('list', { name: 'Pick an approved template' })).toBeVisible()
  await expect.poll(() => api.counts.templateLoads).toBe(2) // asked again, past the picker's own cache
  expect(api.posts).toHaveLength(1)
  await shot(page, 'not-approved-en')
})

test('an authentication template is explained, not offered', async ({ page }) => {
  await mockApi(page, { templates: [...TEMPLATES, { id: 't5', name: 'login_code', language: 'ar', status: 'approved', category: 'authentication', components: [{ type: 'BODY', text: '{{1}} هو كود التحقق' }] }] })
  await openInbox(page, 'ar')
  await expect(page.getByText('login_code')).toBeVisible()
  await expect(page.getByText('قوالب الأكواد (التحقق) مينفعش تتبعت من الرسايل')).toBeVisible()
  await expect(page.getByRole('button', { name: /login_code/ })).toHaveCount(0)
})

test('the workspace sent too many templates: says how long to wait, and "Try again" keeps the key', async ({ page }) => {
  const api = await mockApi(page, { sends: [{ status: 429, body: { code: 'rate-limited', status: 429, retry_after: 42 } }, { status: 202 }] })
  await openInbox(page, 'ar')
  await fillAndSend(page, 'ar')

  // too long to wait on the seller's behalf: one request, then the message
  await expect(page.getByRole('alert')).toContainText('جرّب تاني بعد 42 ثانية')
  expect(api.posts).toHaveLength(1)
  await shot(page, 'rate-limited-ar')

  await page.getByRole('button', { name: 'جرّب تاني' }).click()
  await expect.poll(() => api.posts.length).toBe(2)
  expect(api.posts[1]!.key).toBe(api.posts[0]!.key)
})

test('a text send that meets a closed window turns into the picker, and the text waits as "Not sent"', async ({ page }) => {
  const api = await mockApi(page, { windowOpen: true, sends: [{ status: 409, body: { code: 'window-closed', status: 409 } }, { status: 202 }] })
  await openInbox(page, 'en')
  await page.locator('textarea#reply').fill('Your order ships today')
  await page.locator('textarea#reply').press('Enter')
  await expect(page.getByText('The 24-hour window just closed')).toBeVisible()
  await expect(page.locator('textarea#reply')).toHaveCount(0)
  // what they wrote is never lost: it stays in the chat, once, with a way to send it when the customer writes again
  const waiting = page.getByRole('log').getByRole('listitem').filter({ hasText: 'Your order ships today' })
  await expect(waiting).toHaveCount(1)
  await expect(waiting).toContainText('Not sent.')
  await expect(waiting.getByRole('button', { name: 'Discard' })).toBeVisible()
  expect(api.posts).toHaveLength(1)
  expect(api.posts[0]!.body).toEqual({ type: 'text', text: 'Your order ships today' })
  await shot(page, 'just-closed-en')

  api.reopen()
  await waiting.getByRole('button', { name: 'Try again' }).click()
  await expect.poll(() => api.posts.length).toBe(2)
  expect(api.posts[1]).toEqual(api.posts[0]) // the same message under the same key: never twice
  await expect(waiting.getByText('Not sent.')).toHaveCount(0)
})

test('a role without templates sees why, not an error', async ({ page }) => {
  await mockApi(page, { permissions: ['inbox.conversations.view', 'inbox.conversations.reply'] })
  await openInbox(page, 'en')
  await expect(page.getByText('Your role can\'t see message templates')).toBeVisible()
})

test('no approved templates: a way to settings', async ({ page }) => {
  await mockApi(page, { templates: [TEMPLATES[3]] })
  await openInbox(page, 'ar')
  await expect(page.getByText('مفيش قوالب معتمدة لسه')).toBeVisible()
  await expect(page.getByRole('link', { name: 'روح لإعدادات WhatsApp' })).toHaveAttribute('href', '/settings/whatsapp')
  await shot(page, 'empty-ar')
})

test('the customer writes while the picker is open: back to the text box, without a reload', async ({ page }) => {
  const api = await mockApi(page)
  await openInbox(page, 'en')
  await expect(page.getByRole('list', { name: 'Pick an approved template' })).toBeVisible()
  api.reopen() // the next poll (no live connection here) sees the customer's new message
  await expect(page.locator('textarea#reply')).toBeVisible({ timeout: 15_000 })
  await expect(page.getByText('The customer wrote again')).toBeVisible()
})
