import { describe, expect, it, vi } from 'vitest'
import { defineComponent, h, nextTick, ref } from 'vue'
import { mountSuspended } from '@nuxt/test-utils/runtime'
import CodeInput from '../../layers/auth/components/CodeInput.vue'
import SignUpForm from '../../layers/auth/components/SignUpForm.vue'
import { useSessionStore } from '../../app/stores/session'

/** The sign-in pages' parts whose bugs only show once they are mounted. */
describe('SignUpForm', () => {
  it('finishes even when signing in takes the form off the page (an invitation)', async () => {
    const session = useSessionStore()
    session.$reset()
    // as the store does: the person is signed in first, their language follows a moment later
    const signUp = vi.spyOn(session, 'signUp').mockImplementation(async () => {
      session.user = { id: 'u', name: 'Hana', email: 'hana@example.test' } as never
      await new Promise((r) => setTimeout(r, 20))
    })
    const done = vi.fn()
    const Page = defineComponent(() => () => (session.user ? h('p', 'already in') : h(SignUpForm, { invitation: { token: 't', email: 'hana@example.test' }, done })))
    const w = await mountSuspended(Page)
    await w.find('input[autocomplete="name"]').setValue('Hana')
    await w.find('input[autocomplete="new-password"]').setValue('longpass1234')
    await w.find('form').trigger('submit')
    await vi.waitFor(() => expect(done).toHaveBeenCalledOnce())
    expect(signUp).toHaveBeenCalledOnce()
    expect(signUp.mock.calls[0]![0]).toMatchObject({ invitation: 't', password: 'longpass1234', password_confirmation: 'longpass1234' })
    w.unmount()
    session.$reset()
  })
})

describe('CodeInput', () => {
  it('holds what was filled at once, as Western digits (a password manager reads it back)', async () => {
    const code = ref('')
    const w = await mountSuspended(defineComponent(() => () => h(CodeInput, { label: 'Code', modelValue: code.value, 'onUpdate:modelValue': (v: string) => { code.value = v } })))
    const field = w.find('input').element as HTMLInputElement
    field.value = '٣٩١ 204'
    field.dispatchEvent(new Event('input', { bubbles: true }))
    expect(field.value).toBe('391204')
    await nextTick()
    expect([code.value, field.value]).toEqual(['391204', '391204'])
    expect([field.autocomplete, field.inputMode]).toEqual(['one-time-code', 'numeric'])
    w.unmount()
  })
})
