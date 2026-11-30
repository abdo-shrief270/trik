import { readFileSync } from 'node:fs'
import { DatabaseSync } from 'node:sqlite'

/**
 * Enough of D1 for the tests, on Node's built-in SQLite (D1 is SQLite too), with the real migrations applied, so
 * the Worker's own SQL runs as it would on Cloudflare.
 */
type Param = string | number | null

class Statement {
  constructor(private readonly db: DatabaseSync, readonly sql: string, private readonly params: Param[] = []) {}
  bind(...params: Param[]): Statement { return new Statement(this.db, this.sql, params) }
  async run() { const r = this.db.prepare(this.sql).run(...this.params); return { success: true, meta: { changes: Number(r.changes) } } }
  async all<T>() { return { success: true, results: this.db.prepare(this.sql).all(...this.params) as T[] } }
  async first<T>() { return (this.db.prepare(this.sql).get(...this.params) as T | undefined) ?? null }
}

export function fakeD1(): D1Database {
  const db = new DatabaseSync(':memory:')
  db.exec(readFileSync(new URL('../migrations/0001_init.sql', import.meta.url), 'utf8'))
  return {
    prepare: (sql: string) => new Statement(db, sql),
    batch: async (stmts: Statement[]) => {
      const out = []
      for (const s of stmts) out.push(await s.run())
      return out
    },
  } as unknown as D1Database
}
