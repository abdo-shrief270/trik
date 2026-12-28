import fs from 'node:fs'
import type { FullResult, Reporter, Suite, TestCase, TestError, TestResult } from '@playwright/test/reporter'

/** The steps as they happen, and as a table: in the terminal, and in the run's summary on GitHub. */
export default class Steps implements Reporter {
  private all: TestCase[] = []
  private done = new Map<TestCase, TestResult>()
  /** What went wrong outside any step: a file that can't be read, a missing setting. */
  private outside = ''
  onError(e: TestError) {
    this.outside ||= plain(e.message ?? '')
    console.log(e.stack ?? e.message ?? '')
  }

  onBegin(_: unknown, suite: Suite) { this.all = suite.allTests() }
  onTestEnd(test: TestCase, result: TestResult) {
    if (result.status === 'skipped') return
    this.done.set(test, result)
    console.log(`${result.status === 'passed' ? 'ok    ' : 'BROKEN'} ${test.title} (${seconds(result.duration)})`)
    for (const e of result.errors) console.log(e.stack ?? e.message ?? '', e.cause?.message ?? '')
  }

  onEnd(result: FullResult) {
    const broken = this.all.find((t) => this.done.has(t) && this.done.get(t)!.status !== 'passed')
    const rows = this.all.map((t) => {
      const r = this.done.get(t)
      return `| ${!r ? 'not run' : r.status === 'passed' ? 'ok' : '**broken**'} | ${t.title} | ${r ? seconds(r.duration) : ''} |`
    })
    const why = broken ? plain(this.done.get(broken)!.errors[0]?.message ?? '').split('\n').slice(0, 12).join('\n') : this.outside
    const said = [
      broken ? `## The journey broke at step ${broken.title}` : result.status === 'passed' ? `## The journey: all ${this.all.length} steps work` : '## The journey did not finish', '',
      '| | Step | Time |', '|---|---|---|', ...rows, '', ...(why ? ['```', why, '```', ''] : []),
    ].join('\n')
    console.log(`\n${said}`)
    if (process.env.GITHUB_STEP_SUMMARY) fs.appendFileSync(process.env.GITHUB_STEP_SUMMARY, said)
  }

  printsToStdio() { return true }
}
const seconds = (ms: number) => `${(ms / 1000).toFixed(1)} s`
// eslint-disable-next-line no-control-regex
const plain = (s: string) => s.replace(/\u001B\[\d+m/g, '')
