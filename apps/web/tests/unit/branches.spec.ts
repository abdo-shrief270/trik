import { describe, expect, it } from 'vitest'
import { afterDelete, branchBody, branchErrorKey, branchFor, branchForm, districtsByRegion, openRegions, type Branch } from '../../layers/settings/utils/branches'

const branch = (id: string, over: Partial<Branch> = {}): Branch => ({ id, name: id, team_id: null, regions: [], districts: [], fallback: false, created_at: null, updated_at: null, ...over }) as Branch
const giza = branch('giza', { regions: ['GZ', 'FYM'] })
const dokki = branch('dokki', { districts: ['GZ.dokki', 'C.maadi'] })
const rest = branch('rest', { fallback: true })

describe('which branch serves a place, as the API decides', () => {
  it('the district, else the governorate, else the one that takes the rest', () => {
    const all = [rest, giza, dokki]
    expect(branchFor(all, 'GZ', 'GZ.dokki')).toEqual({ branch: dokki, why: 'district' })
    expect(branchFor(all, 'GZ', 'GZ.haram')).toEqual({ branch: giza, why: 'region' })
    expect(branchFor(all, 'ALX', '')).toEqual({ branch: rest, why: 'rest' })
    expect(branchFor([giza], 'ALX', '')).toEqual({ branch: null, why: 'none' })
  })
  it('says when only some districts of the governorate have a branch', () => {
    expect(branchFor([dokki, rest], 'C', '')).toEqual({ branch: rest, why: 'part' })
    expect(branchFor([dokki], 'C', '')).toEqual({ branch: null, why: 'partNone' })
    expect(branchFor([dokki], 'C', 'C.shubra')).toEqual({ branch: null, why: 'none' })
  })
  it('says where the places of a deleted branch go', () => {
    const whole = branch('whole', { regions: ['C'] })
    expect(afterDelete([giza, dokki, rest], dokki)).toEqual({ names: ['giza', 'rest'], open: false })
    expect(afterDelete([giza, whole, dokki], dokki)).toEqual({ names: ['giza', 'whole'], open: false }) // nobody takes the rest, and nothing is left out
    expect(afterDelete([giza, dokki], dokki)).toEqual({ names: ['giza'], open: true })
    expect(afterDelete([giza, dokki, rest], rest)).toEqual({ names: [], open: true })
    expect(afterDelete([giza, rest, branch('new')], branch('new'))).toEqual({ names: ['rest'], open: false })
  })
  it('groups districts by governorate, and names the governorates nobody serves', () => {
    expect(districtsByRegion(['GZ.dokki', 'C.maadi', 'GZ.6-october'])).toEqual([['GZ', ['GZ.dokki', 'GZ.6-october']], ['C', ['C.maadi']]])
    expect(openRegions([giza, dokki], ['C', 'GZ', 'FYM', 'ALX'])).toEqual(['ALX'])
  })
})

describe('the form of a branch', () => {
  it('sends a new one whole, and only the changes of one that is there', () => {
    const form = { ...branchForm(giza), name: ' Giza ', team: 't1' }
    expect(branchBody(form, null)).toEqual({ name: 'Giza', team_id: 't1', regions: ['GZ', 'FYM'], districts: [], fallback: false })
    expect(branchBody(form, branchForm(giza))).toEqual({ name: 'Giza', team_id: 't1' })
    expect(branchBody({ ...branchForm(giza), regions: [] }, branchForm(giza))).toEqual({ regions: [] })
    expect(branchBody(branchForm(giza), branchForm(giza))).toEqual({})
    expect(branchBody({ ...branchForm(giza), team: '' }, { ...branchForm(giza), team: 't1' })).toEqual({ team_id: null })
  })
  it('keeps the places a teammate added or took out meanwhile', () => {
    const was = branchForm(giza)
    const now = { ...was, name: 'Theirs', regions: ['GZ', 'BNS'], districts: ['C.maadi'] } // BNS and Maadi in, Fayoum out
    expect(branchBody({ ...was, regions: ['GZ', 'FYM', 'ALX'] }, was, now)).toEqual({ regions: ['GZ', 'BNS', 'ALX'] })
    expect(branchBody({ ...was, regions: ['FYM'], districts: ['GZ.dokki'] }, was, now)).toEqual({ regions: ['BNS'], districts: ['C.maadi', 'GZ.dokki'] })
    expect(branchBody({ ...was, name: 'Mine' }, was, now)).toEqual({ name: 'Mine' })
  })
  it('never shares its lists with the branch it was opened from', () => {
    branchForm(giza).regions.push('C')
    expect(giza.regions).toEqual(['GZ', 'FYM'])
  })
  it('has words for what may have changed since it was opened', () => {
    expect(['branch-overlap', 'too-many-branches', 'boom'].map((code) => branchErrorKey({ code }))).toEqual(['branches.errors.overlap', 'branches.errors.many', null])
    expect(branchErrorKey({ code: 'validation-failed', errors: { team_id: ['No such team'] } })).toBe('branches.errors.team')
  })
})
