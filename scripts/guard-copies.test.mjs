// The sync delivers guard scripts under `.claude/skills/`. A second copy in `scripts/` drifts,
// and then `composer ci` and the remote chain disagree (UAMS-Web/statamic-addon-template#195).

import { existsSync, readdirSync, readFileSync } from 'node:fs'
import { basename } from 'node:path'
import { describe, expect, it } from 'vitest'

const root = new URL('../', import.meta.url)

// Every script a skill delivers, by file name
const delivered = readdirSync(new URL('.claude/skills/', root), { recursive: true })
    .map((path) => String(path).replaceAll('\\', '/'))
    .filter((path) => /\/scripts\/[^/]+\.(mjs|php)$/.test(path))

// The files that run a guard by path
const callers = ['composer.json', '.githooks/pre-commit', '.github/workflows/ci.yml']

describe('guard scripts', () => {
    it('finds the delivered scripts it compares against', () => {
        expect(delivered.map((path) => basename(path))).toContain('check-no-emoji.mjs')
    })

    it('keeps no second copy of a delivered script in scripts/', () => {
        const names = new Set(delivered.map((path) => basename(path)))
        const own = readdirSync(new URL('scripts/', root))

        expect(own.filter((name) => names.has(name))).toEqual([])
    })

    it.each(callers)('runs only guard scripts that exist, from %s', (caller) => {
        const text = readFileSync(new URL(caller, root), 'utf8')
        const paths = text.match(/(?:\.claude\/skills\/[\w.-]+\/)?scripts\/[\w.-]+\.(?:mjs|php)/g) ?? []

        expect(paths.length).toBeGreaterThan(0)
        expect(paths.filter((path) => !existsSync(new URL(path, root)))).toEqual([])
    })
})
