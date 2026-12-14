import { describe, expect, it } from 'vitest'
import {
  canManageMember,
  choiceValue,
  parseChoice,
  PERMISSION_AREAS,
  permissionSummary,
  roleChoices,
  roleDescription,
  roleLabel,
  statusTone,
  whatsappShare,
  withinCeiling,
  type ApiRole,
} from '../../layers/settings/utils/team'
import arLocale from '../../i18n/locales/ar.json'
import enLocale from '../../i18n/locales/en.json'

/** Every permission the API registers (apps/api/modules/<Name>/src/<Name>ServiceProvider.php), 2026-12-14. */
const API_PERMISSIONS = [
  'analytics.reports.manage', 'analytics.reports.view', 'campaigns.campaigns.cancel', 'campaigns.campaigns.create', 'campaigns.campaigns.send', 'campaigns.campaigns.view',
  'commerce.stores.manage', 'commerce.stores.view', 'compliance.requests.export', 'compliance.requests.view', 'confirmation.settings.manage', 'confirmation.settings.view',
  'contacts.consent.manage', 'contacts.consent.view', 'contacts.contacts.view', 'couriers.settings.manage', 'couriers.settings.view', 'couriers.shipments.create',
  'inbox.conversations.assign', 'inbox.conversations.reply', 'inbox.conversations.view', 'orders.orders.confirm', 'orders.orders.create', 'orders.orders.update', 'orders.orders.view',
  'risk.settings.manage', 'risk.settings.view', 'whatsapp.messages.send', 'whatsapp.messages.view', 'whatsapp.numbers.manage', 'whatsapp.numbers.view',
  'whatsapp.templates.manage', 'whatsapp.templates.view', 'workspace.audit.view', 'workspace.members.manage', 'workspace.members.view', 'workspace.roles.manage',
  'workspace.workspace.delete', 'workspace.workspace.update',
]

const L = (ar: string, en: string) => ({ ar, en })
/** GET /workspace/roles, as the API sends it: built-in roles with their grants, then the workspace's own. */
const ROLES: ApiRole[] = [
  { id: 'owner', name: 'owner', built_in: true, permissions: ['*'], label: L('المالك', 'Owner'), descriptions: L('كل الصلاحيات.', 'Everything.') },
  { id: 'admin', name: 'admin', built_in: true, permissions: ['*', '!workspace.workspace.delete', '!billing.*'], label: L('مدير', 'Admin'), descriptions: L('كل الصلاحيات ما عدا الحذف والفواتير.', 'Everything except deleting the workspace and billing.') },
  { id: 'supervisor', name: 'supervisor', built_in: true, permissions: ['inbox.conversations.view', 'inbox.conversations.reply', 'inbox.conversations.assign', 'orders.orders.view', 'analytics.reports.view'], label: L('مشرف', 'Supervisor'), descriptions: L('يوزّع المحادثات.', 'Assigns conversations.') },
  { id: 'agent', name: 'agent', built_in: true, permissions: ['inbox.conversations.view', 'inbox.conversations.reply', 'orders.orders.view'], label: L('موظف', 'Agent'), descriptions: L('يرد على العملاء.', 'Replies to customers.') },
  { id: 'confirmation_agent', name: 'confirmation_agent', built_in: true, permissions: ['orders.orders.view', 'orders.orders.confirm'], label: L('موظف تأكيد', 'Confirmation agent'), descriptions: L('لوحة التأكيد.', 'The confirmation board.') },
  { id: 'marketer', name: 'marketer', built_in: true, permissions: ['campaigns.campaigns.view', 'campaigns.campaigns.send'], label: L('مسوّق', 'Marketer'), descriptions: L('الحملات.', 'Campaigns.') },
  { id: 'read_only', name: 'read_only', built_in: true, permissions: ['orders.orders.view', 'inbox.conversations.view', 'workspace.audit.view'], label: L('مشاهدة فقط', 'Read-only'), descriptions: L('يشوف كل حاجة.', 'Sees everything.') },
  { id: 'c1', name: 'Packer', description: 'Packs parcels', built_in: false, permissions: ['orders.orders.view'], label: null, descriptions: null },
]
const everything = () => true
const values = (me: Parameters<typeof roleChoices>[1], locale = 'en') => roleChoices(ROLES, me, locale).map((c) => c.value)

describe('roleChoices (#83)', () => {
  it('offers every built-in role to an owner, in the API\'s order, then the custom roles', () => {
    expect(values({ role: 'owner', can: everything })).toEqual(['owner', 'admin', 'supervisor', 'agent', 'confirmation_agent', 'marketer', 'read_only', 'custom:c1'])
  })

  it('never offers owner to anyone but an owner', () => {
    expect(values({ role: 'admin', can: everything })).toEqual(['admin', 'supervisor', 'agent', 'confirmation_agent', 'marketer', 'read_only', 'custom:c1'])
    expect(values({ role: 'custom', can: everything })).not.toContain('owner')
  })

  it('offers nothing above the chooser\'s own permissions (the grant ceiling)', () => {
    // a custom "team lead" who manages members but has no campaigns and no audit log
    const lead = { role: 'custom' as const, can: (p: string) => ['inbox.conversations.view', 'inbox.conversations.reply', 'orders.orders.view', 'orders.orders.confirm'].includes(p) }
    expect(values(lead)).toEqual(['agent', 'confirmation_agent', 'custom:c1'])
    expect(withinCeiling(ROLES[1]!, lead)).toBe(false) // admin: "everything" is out of reach
    expect(withinCeiling(ROLES[1]!, { role: 'admin', can: everything })).toBe(true)
    expect(values({ role: undefined, can: () => false })).toEqual(['custom:c1'])
  })

  it('names and describes each role in the reader\'s language, from the API', () => {
    const ar = roleChoices(ROLES, { role: 'owner', can: everything }, 'ar')
    expect(ar.find((c) => c.value === 'confirmation_agent')).toMatchObject({ label: 'موظف تأكيد', description: 'لوحة التأكيد.', role: 'confirmation_agent', customRoleId: null })
    const en = roleChoices(ROLES, { role: 'owner', can: everything }, 'en')
    expect(en.find((c) => c.value === 'read_only')).toMatchObject({ label: 'Read-only', description: 'Sees everything.' })
    expect(en.at(-1)).toMatchObject({ role: 'custom', customRoleId: 'c1', label: 'Packer', description: 'Packs parcels', permissions: ['orders.orders.view'] })
  })

  it('falls back to the app\'s own word, then the stored name, when the API sends no label', () => {
    const bare: ApiRole = { id: 'marketer', name: 'marketer', built_in: true, permissions: [] }
    expect(roleLabel(bare, 'en', (r) => (r === 'marketer' ? 'Marketer' : null))).toBe('Marketer')
    expect(roleLabel(bare, 'en', () => null)).toBe('marketer')
    expect(roleDescription(bare, 'ar')).toBe('')
  })

  it('the app has its own word for every built-in role, in both languages', () => {
    for (const r of ['owner', 'admin', 'supervisor', 'agent', 'confirmation_agent', 'marketer', 'read_only', 'custom']) {
      expect((arLocale.roles as Record<string, string>)[r], r).toBeTruthy()
      expect((enLocale.roles as Record<string, string>)[r], r).toBeTruthy()
    }
  })
})

describe('what a role can do (#83)', () => {
  it('says "everything" for an owner, and what an admin is missing', () => {
    expect(permissionSummary(['*'])).toEqual({ everything: true, except: [], areas: [] })
    expect(permissionSummary(['*', '!workspace.workspace.delete', '!billing.*'])).toEqual({ everything: true, except: ['workspace.workspace.delete', 'billing.*'], areas: [] })
  })

  it('groups the permissions by area, the daily work first', () => {
    const s = permissionSummary(['workspace.members.view', 'orders.orders.view', 'orders.orders.confirm', 'zeta.things.view', 'inbox.conversations.reply'])
    expect(s.everything).toBe(false)
    expect(s.areas).toEqual([
      { area: 'inbox', permissions: ['inbox.conversations.reply'] },
      { area: 'orders', permissions: ['orders.orders.view', 'orders.orders.confirm'] },
      { area: 'workspace', permissions: ['workspace.members.view'] },
      { area: 'zeta', permissions: ['zeta.things.view'] },
    ])
    expect(permissionSummary([]).areas).toEqual([])
  })

  it('has words in both languages for every area and every permission the API has today', () => {
    const get = (o: unknown, path: string) => path.split('.').reduce<unknown>((n, k) => (n && typeof n === 'object' ? (n as Record<string, unknown>)[k] : undefined), o)
    for (const area of PERMISSION_AREAS) {
      expect((arLocale.permAreas as Record<string, string>)[area], area).toBeTruthy()
      expect((enLocale.permAreas as Record<string, string>)[area], area).toBeTruthy()
    }
    for (const key of API_PERMISSIONS) {
      expect(get(arLocale.perms, key), key).toBeTypeOf('string')
      expect(get(enLocale.perms, key), key).toBeTypeOf('string')
      expect(PERMISSION_AREAS as readonly string[], key).toContain(key.split('.')[0])
    }
  })
})

describe('choices round-trip to what the API takes', () => {
  it('splits custom roles', () => {
    expect(parseChoice('agent')).toEqual({ role: 'agent', custom_role_id: null })
    expect(parseChoice('custom:0190-abc')).toEqual({ role: 'custom', custom_role_id: '0190-abc' })
    expect(choiceValue('custom', '0190-abc')).toBe('custom:0190-abc')
    expect(choiceValue('admin', null)).toBe('admin')
    expect(choiceValue('custom', null)).toBe('custom')
  })
})

describe('canManageMember', () => {
  const owner = { id: 'me', role: 'owner' as const, canManage: true }
  const admin = { id: 'me', role: 'admin' as const, canManage: true }
  it('mirrors the API: never yourself, owners only by owners, nothing without the permission', () => {
    expect(canManageMember(owner, { user_id: 'me', role: 'owner' })).toBe(false)
    expect(canManageMember(owner, { user_id: 'x', role: 'owner' })).toBe(true)
    expect(canManageMember(admin, { user_id: 'x', role: 'owner' })).toBe(false)
    expect(canManageMember(admin, { user_id: 'x', role: 'agent' })).toBe(true)
    expect(canManageMember({ ...admin, canManage: false }, { user_id: 'x', role: 'agent' })).toBe(false)
  })
})

describe('invitation helpers', () => {
  it('picks a tone per status', () => {
    expect(statusTone('pending')).toBe('neutral')
    expect(statusTone('expired')).toBe('warning')
    expect(statusTone('accepted')).toBe('success')
    expect(statusTone('revoked')).toBe('danger')
  })

  it('builds a WhatsApp share link with the text and the link encoded', () => {
    const link = whatsappShare('انضم لفريق نور على تريك:', 'https://app.trik.chat/invite/abc_-123')
    expect(link.startsWith('https://wa.me/?text=')).toBe(true)
    expect(decodeURIComponent(link.slice('https://wa.me/?text='.length))).toBe(
      'انضم لفريق نور على تريك:\nhttps://app.trik.chat/invite/abc_-123',
    )
  })
})
