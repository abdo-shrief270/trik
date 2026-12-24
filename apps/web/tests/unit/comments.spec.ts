import { describe, expect, it } from 'vitest'
import {
  commentChips, commentErrorKey, commentQuery, filtersFromQuery, filtersToQuery, mergeComments, moveRule, nextPosition, pickMode, postIds, postsOf, postTitle, privateWindow, replyModes, replyText,
  ruleBody, ruleOutcome, ruleServerErrors, ruleToForm, splitList, suggestedReplies, validateRule, emptyRuleForm, type ChannelComment, type CommentRule,
} from '../../layers/inbox/utils/comments'

const NOW = Date.parse('2026-12-23T10:00:00Z')
const c = (id: string, over: Partial<ChannelComment> = {}): ChannelComment => ({ id, status: 'open', commented_at: `2026-12-2${id}T09:00:00Z`, ...over })
const reply = { at: '2026-12-23T09:00:00Z', by: null, text: 'x', automatic: true }

describe('comments: the queue', () => {
  it('keeps the filters in the address, dropping what is not a filter', () => {
    expect(filtersFromQuery({ s: 'nope', ch: 'whatsapp', acc: ' a ', post: '' })).toEqual({ status: 'open', channel: null, account: 'a', post: null })
    const f = { status: 'done' as const, channel: 'instagram' as const, account: null, post: '12' }
    expect(filtersFromQuery(filtersToQuery(f))).toEqual(f)
    expect(commentQuery(f)).toEqual({ status: 'done', channel: 'instagram', post_id: '12' })
  })
  it('merges a refresh: answered rows leave, later pages and the open one stay', () => {
    const merged = mergeComments([c('3')], [c('3'), c('2'), c('1')], null)
    expect(merged.map((x) => x.id)).toEqual(['3', '2', '1'])
    expect(mergeComments([c('1')], [c('3'), c('2'), c('1')], '3').map((x) => x.id)).toEqual(['3', '1'])
    expect(mergeComments([], [c('3'), c('2')], '2').map((x) => x.id)).toEqual(['2'])
  })
  it('reads what a rule did, also when the API cut the text', () => {
    expect(ruleOutcome(null).state).toBe('pending')
    expect(ruleOutcome('no-match').state).toBe('none')
    expect(ruleOutcome('private-sent,public-sent')).toMatchObject({ state: 'matched', private: 'sent', public: 'sent' })
    expect(ruleOutcome('private-reply-rate')).toMatchObject({ private: 'failed', privateReason: 'rate-limited' })
    expect(ruleOutcome('private-sent,public-')).toMatchObject({ private: 'sent', public: null })
  })
  it('says what still needs a person', () => {
    expect(commentChips(c('1', { private_reply: reply, rule_outcome: 'private-sent' })).map((x) => x.key)).toEqual(['privateSent', 'needsPublic'])
    expect(commentChips(c('1', { rule_outcome: 'no-match' })).map((x) => x.key)).toEqual(['noRule'])
    expect(commentChips(c('1', { rule_outcome: 'blocked' }))[0]).toMatchObject({ key: 'blocked', tone: 'bad' })
  })
})

describe('comments: answering', () => {
  it('allows one of each, the private one within 7 days', () => {
    expect(privateWindow('2026-12-20T10:00:00Z', NOW)).toMatchObject({ open: true, days: 4 })
    expect(privateWindow('2026-12-16T09:59:00Z', NOW).open).toBe(false)
    expect(replyModes(c('1', { commented_at: '2026-12-01T00:00:00Z', public_reply: reply }), NOW)).toEqual({ public: 'sent', private: 'closed' })
    expect(pickMode({ public: 'sent', private: 'open' })).toBe('private')
    expect(pickMode({ public: 'sent', private: 'closed' })).toBeNull()
  })
  it('sends 1 to 1,000 characters', () => {
    expect(replyText('  ')).toBeNull()
    expect(replyText('🌟'.repeat(1000))).not.toBeNull()
    expect(replyText('a'.repeat(1001))).toBeNull()
  })
  it('offers the rule\'s own texts and knows the refusals', () => {
    const rule: CommentRule = { id: 'r', private_reply: 'p', public_replies: ['a', 'b'] }
    expect(suggestedReplies(rule, 'public')).toEqual(['a', 'b'])
    expect(suggestedReplies(null, 'private')).toEqual([])
    expect(commentErrorKey('comment-replied')).toBe('comments.errors.comment-replied')
    expect(commentErrorKey('other')).toBeNull()
  })
})

describe('comments: rules', () => {
  const rules: CommentRule[] = [{ id: 'a', position: 0 }, { id: 'b', position: 1 }, { id: 'd', position: 5 }]
  it('moves a rule with the fewest writes, and never off the ends', () => {
    expect(moveRule(rules, 'b', -1)?.patches).toEqual([{ id: 'b', position: 0 }, { id: 'a', position: 1 }, { id: 'd', position: 2 }])
    expect(moveRule(rules, 'a', -1)).toBeNull()
    expect(nextPosition(rules)).toBe(6)
  })
  it('reads typed lists (Arabic commas and digits too) and checks them as the API does', () => {
    expect(splitList('بكام، السعر, بكام\nprice')).toEqual(['بكام', 'السعر', 'price'])
    expect(postIds('١٢٣_٤\n99')).toEqual(['123_4', '99'])
    expect(validateRule(emptyRuleForm())).toEqual({ name: 'required', privateReply: 'noAction' })
    expect(validateRule({ ...emptyRuleForm(), name: 'x', privateReply: 'y', posts: 'abc' })).toEqual({ posts: 'invalid' })
  })
  it('leaves the account alone when the accounts could not be listed', () => {
    const form = ruleToForm({ id: 'a', name: 'n', account_id: 'acc', private_reply: 'p' })
    expect(ruleBody(form)).toMatchObject({ account_id: 'acc' })
    expect(ruleBody(form, true)).not.toHaveProperty('account_id')
    expect(ruleServerErrors({ 'keywords.3': ['too long'], other: ['x'] })).toEqual({ keywords: 'invalid' })
  })
})

describe('posts', () => {
  const post = { id: 'p1', caption: '\n  Winter drop \nsecond line', picture_url: null, permalink_url: null, posted_at: null, comments: 9, open: 2 }
  it('are called by the first line of their caption, and offered once each', () => {
    expect(postTitle(post)).toBe('Winter drop')
    expect([postTitle({ caption: '  \n ' }), postTitle(null)]).toEqual([null, null])
    const list = [{ id: 'a', post_id: 'p1', post: null }, { id: 'b', post_id: 'p1', post }, { id: 'c', post_id: 'p2', post: null }] as ChannelComment[]
    expect(postsOf(list, 'p3')).toEqual([{ id: 'p3', caption: null, open: null }, { id: 'p1', caption: 'Winter drop', open: 2 }, { id: 'p2', caption: null, open: null }])
  })
})
